<?php

declare(strict_types=1);

/*
 * This file is part of the PHPRegex package.
 *
 * (c) Younes ENNAJI <younes.ennaji.pro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PHPRegex\Tests\Unit\Engine;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\JitBackrefRangeRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.48 and 10.49 may leave out the room for the count of
 * a back reference repeated possessively with a count range, and write
 * past its memory (advisory GHSA-q9x7-hgmq-fm6m, fixed in 10.50); the
 * interpreter is safe. The library keeps such a pattern off the JIT of
 * those releases, on the same reading as the lint rule that warns of it.
 *
 * Oracle: PHP 8.4.29 linked to PCRE2 10.47, 10.48, 10.49 and 10.50 built
 * with the JIT; on 10.48 and 10.49 a PHP of its own dies on the pattern
 * and "aaab" (exit 139), on 10.47 and 10.50 it answers.
 */
final class JitReferenceRangeTest extends TestCase
{
    use PcreGates;

    private const CRASHING = '/(*NO_START_OPT)(a+)\1{2,}+\x00a/iu';

    /**
     * @return iterable<string, array{release: string, expected: bool}>
     */
    public static function provideReleases(): iterable
    {
        yield 'PCRE2 10.47, which wraps the reference in an atomic group' => ['release' => '10.47', 'expected' => false];
        yield 'PCRE2 10.48, the first release that repeats it in place' => ['release' => '10.48', 'expected' => true];
        yield 'PCRE2 10.49' => ['release' => '10.49', 'expected' => true];
        yield 'PCRE2 10.50, which carries the fix' => ['release' => '10.50', 'expected' => false];
    }

    #[Test]
    #[DataProvider('provideReleases')]
    public function test_the_jit_of_pcre2_10_48_and_10_49_is_kept_from_a_possessive_reference_range(string $release, bool $expected): void
    {
        // Oracle, on the running engine when it is the release of the row:
        // the JIT brings PHP down where the library keeps it off, and
        // answers elsewhere; the interpreter finds no match.
        if (PcreTarget::runtime()->pcreVersion === $release && self::runsTheJit()) {
            $this->assertSame(!$expected, JitInAFreshProcess::answers(self::CRASHING, 'aaab'), 'Oracle: a PHP of its own answers under the JIT.');
        }
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr(self::CRASHING, 1), 'aaab'));

        $tree = RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse(self::CRASHING);

        $this->assertSame($expected, (new PcreTarget(80400, $release))->jitMayWriteOutOfBounds($tree));
    }

    /**
     * The runs keep off the JIT every pattern the rule warns of, and only
     * those: the two read the same predicate.
     *
     * @return iterable<string, array{pattern: string, expected: bool}>
     */
    public static function providePatterns(): iterable
    {
        yield 'from two, without an upper bound' => ['pattern' => '/(a+)\1{2,}+b/', 'expected' => true];
        yield 'two bounds' => ['pattern' => '/(a+)\1{2,5}+b/', 'expected' => true];
        yield 'from one to two' => ['pattern' => '/(a+)\1{1,2}+b/', 'expected' => true];
        yield 'by name, in a lookahead' => ['pattern' => '/(?<n>a+)(?=\k<n>{3,}+)/', 'expected' => true];
        yield 'a plus' => ['pattern' => '/(a+)\1++b/', 'expected' => false];
        yield 'from one, without an upper bound' => ['pattern' => '/(a+)\1{1,}+b/', 'expected' => false];
        yield 'a single count' => ['pattern' => '/(a+)\1{2}+b/', 'expected' => false];
        yield 'a greedy range' => ['pattern' => '/(a+)\1{2,}b/', 'expected' => false];
        yield 'a group around the reference' => ['pattern' => '/(a+)(?:\1){2,}+b/', 'expected' => false];
    }

    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_runs_and_the_rule_read_the_same_ranges(string $pattern, bool $expected): void
    {
        $this->assertNotFalse(preg_match('/(*NO_JIT)'.substr($pattern, 1), 'aaaab'), 'Oracle: the interpreter compiles '.$pattern.'.');

        $tree = RegexParser::create(['cache' => null, 'pcre_version' => '10.49'])->parse($pattern);
        $target = new PcreTarget(80400, '10.49');
        $warned = array_filter(
            (new PatternLinter($target))->analyze($tree),
            static fn (RuleViolation $issue): bool => JitBackrefRangeRule::ID === $issue->id,
        );

        $this->assertSame($expected, $target->jitMayWriteOutOfBounds($tree));
        $this->assertSame($expected, [] !== $warned);
    }

    /**
     * The redos command names what keeps the pattern off the JIT: a call
     * that returns groups first, on 10.47 to 10.49, then a reference range,
     * on 10.48 and 10.49.
     *
     * @return iterable<string, array{pattern: string, release: string, expected: ?string}>
     */
    public static function provideCauses(): iterable
    {
        yield 'a reference range on 10.49' => ['pattern' => '/(a+)\1{2,}+b/', 'release' => '10.49', 'expected' => 'a back reference repeated with a possessive count range'];
        yield 'a reference range on 10.50' => ['pattern' => '/(a+)\1{2,}+b/', 'release' => '10.50', 'expected' => null];
        yield 'a call that returns groups on 10.47' => ['pattern' => '/(a(?R(1)))*+b/', 'release' => '10.47', 'expected' => 'a call that returns groups'];
        yield 'both on 10.49' => ['pattern' => '/(a(?R(1)))*+\1{2,}+b/', 'release' => '10.49', 'expected' => 'a call that returns groups'];
        yield 'neither on 10.49' => ['pattern' => '/(a+)\1++b/', 'release' => '10.49', 'expected' => null];
    }

    #[Test]
    #[DataProvider('provideCauses')]
    public function test_the_cause_kept_off_the_jit_is_named(string $pattern, string $release, ?string $expected): void
    {
        $tree = RegexParser::create(['cache' => null, 'pcre_version' => '10.49'])->parse($pattern);

        $this->assertSame($expected, (new PcreTarget(80400, $release))->jitOutOfBoundsCause($tree));
    }
}
