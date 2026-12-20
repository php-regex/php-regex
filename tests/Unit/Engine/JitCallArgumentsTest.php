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

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.47 to 10.49 sizes the frame of a possessive
 * capturing group wrongly when a call inside it returns that group, and
 * writes out of bounds on it (advisory GHSA-xp6h-2mfg-88g9, fixed in 10.50 by
 * PCRE2Project/pcre2@b8457cc); the interpreter is safe. The library keeps
 * any pattern holding a call that returns groups off the JIT of those
 * releases, whatever its shape.
 */
final class JitCallArgumentsTest extends TestCase
{
    use PcreGates;

    private const CRASHING = '/(a(?R(1)))*+b/';

    /**
     * The oracle runs on the release of its row alone: PHP 8.4 links
     * 10.49 where it does not bundle its own.
     *
     * @return iterable<string, array{release: string, expected: bool, oracle: bool}>
     */
    public static function provideReleases(): iterable
    {
        yield 'PCRE2 10.46, which reads no call that returns groups' => ['release' => '10.46', 'expected' => false, 'oracle' => false];
        yield 'PCRE2 10.47, the first release that reads one' => ['release' => '10.47', 'expected' => true, 'oracle' => false];
        yield 'PCRE2 10.48' => ['release' => '10.48', 'expected' => true, 'oracle' => false];
        yield 'PCRE2 10.49' => ['release' => '10.49', 'expected' => true, 'oracle' => true];
        yield 'PCRE2 10.50, which carries the fix' => ['release' => '10.50', 'expected' => false, 'oracle' => false];
    }

    #[Test]
    #[DataProvider('provideReleases')]
    public function test_the_jit_of_pcre2_10_47_to_10_49_is_kept_from_a_call_that_returns_groups(string $release, bool $expected, bool $oracle): void
    {
        // Oracle, on the running engine when it is the release of the row:
        // the JIT brings PHP down on the pattern, the interpreter matches.
        if ($oracle && PcreTarget::runtime()->pcreVersion === $release && self::runsTheJit()) {
            $this->assertFalse(JitInAFreshProcess::answers(self::CRASHING, 'aaab'), 'Oracle: the JIT brings PHP down.');
            $this->assertSame(1, preg_match('/(*NO_JIT)(a(?R(1)))*+b/', 'aaab', $matches));
            $this->assertSame(['b'], $matches);
        }

        $tree = RegexParser::create(['cache' => null, 'pcre_version' => '10.49'])->parse(self::CRASHING);

        $this->assertSame($expected, (new PcreTarget(80400, $release))->jitMayWriteOutOfBounds($tree));

        // The oracle needs the release of the row, with the JIT on.
        if ($oracle) {
            $this->requiresPcre2Release($release, self::CRASHING);
            $this->requiresJit(self::CRASHING);
        }
    }

    /**
     * Any call that returns groups keeps the pattern off the JIT, where
     * the fault needs a possessive group the call returns: the shapes that
     * fault are few, and a pattern holding such a call rare.
     *
     * @return iterable<string, array{pattern: string, expected: bool}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a recursion returning the possessive group it stands in' => ['pattern' => '/(a(?R(1)))*+b/', 'expected' => true];
        yield 'a call returning a group, nothing possessive' => ['pattern' => '/(a)(?1(1))b/', 'expected' => true];
        yield 'a call by name returning a group by name' => ['pattern' => '/(?<n>a(?&n(<n>))?b)c/', 'expected' => true];
        yield 'a call deep in a lookahead' => ['pattern' => '/(a)(?=(?:x|(?1(1))))/', 'expected' => true];
        yield 'a recursion returning nothing' => ['pattern' => '/(a(?R)?)*+b/', 'expected' => false];
        yield 'a call returning nothing' => ['pattern' => '/(a)(?1)b/', 'expected' => false];
    }

    #[Test]
    #[DataProvider('providePatterns')]
    public function test_any_call_that_returns_groups_is_kept_off_the_jit(string $pattern, bool $expected): void
    {
        $tree = RegexParser::create(['cache' => null, 'pcre_version' => '10.49'])->parse($pattern);

        $this->assertSame($expected, (new PcreTarget(80400, '10.49'))->jitMayWriteOutOfBounds($tree));
    }
}
