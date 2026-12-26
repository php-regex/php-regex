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

namespace PHPRegex\Tests\Integration\Automata;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * matchEquivalent() says what preg_match() writes, and PHP runs a pattern
 * with the JIT: two patterns the interpreter reads alike are not proven alike
 * for a release whose JIT may read one of them otherwise.
 */
final class MatchEquivalenceUnderTheJitTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    private const RELEASES = ['10.35' => '8.0', '10.37' => '8.1', '10.42' => '8.3', '10.44' => '8.4', '10.49' => '8.4', '10.50' => '8.4'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    private const BEFORE_10_50 = [...self::BEFORE_10_43, '10.44', '10.49'];

    private const EVERY_RELEASE = [...self::BEFORE_10_50, '10.50'];

    /**
     * @param string       $subject one the interpreter finds with both, and the JIT of those releases with the first alone
     * @param list<string> $apart   the releases whose JIT reads the two apart (JitReadings)
     */
    #[Test]
    #[DataProvider('providePatternsTheJitReadsApart')]
    public function test_two_patterns_the_jit_of_the_target_reads_apart_are_not_proven_alike(string $left, string $right, string $subject, array $apart): void
    {
        // Oracle: the interpreter reads the two alike, the JIT of those releases does not.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($left), $subject), preg_match(PcreInterpreter::pattern($right), $subject)]);
        if (self::runsTheJit() && self::isKnownFor($apart)) {
            $this->assertSame([1, self::runsOneOf($apart) ? 0 : 1], [JitInAFreshProcess::matched($left, $subject), JitInAFreshProcess::matched($right, $subject)], 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::RELEASES) as $release) {
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $this->assertSame(self::countsFor($release, $apart) ? null : true, self::provenAlike($one, $other, $release), 'PCRE2 '.$release.', '.$one);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($right);
    }

    /**
     * @return iterable<string, array{left: string, right: string, subject: string, apart: list<string>}>
     */
    public static function providePatternsTheJitReadsApart(): iterable
    {
        yield 'a property in bytes after four characters alike' => ['left' => '/aaaa(?:[\pL])?/', 'right' => '/aaaa[\pL]?/', 'subject' => 'aaaa', 'apart' => self::EVERY_RELEASE];
        yield 'a counted capture that holds another' => ['left' => '/(?:(aa|(a))){2,}+/', 'right' => '/(aa|(a)){2,}+/', 'subject' => 'aa', 'apart' => self::EVERY_RELEASE];
        yield 'a counted capture' => ['left' => '/(?:(aa|a)){2,}+/', 'right' => '/(aa|a){2,}+/', 'subject' => 'aa', 'apart' => self::BEFORE_10_50];
        yield 'a repeat after alternatives of two lengths' => ['left' => '/(?:19|1)(?:\d)+99/', 'right' => '/(?:19|1)\d+99/', 'subject' => '1999', 'apart' => self::BEFORE_10_43];
        yield 'a type counted under u after alternatives' => ['left' => '/(?:ab|b)(?:\w){2}/u', 'right' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'apart' => ['10.49']];
    }

    /**
     * Another spelling of a pattern the JIT misreads is misread as it is, and
     * a difference the interpreter shows is one whatever the JIT reads.
     *
     * @param bool $alike whether the interpreter reads the two alike
     */
    #[Test]
    #[DataProvider('providePatternsTheJitReadsAsTheOther')]
    public function test_what_the_jit_reads_as_the_other_is_answered_for_every_release(string $left, string $right, string $subject, bool $alike): void
    {
        $found = [preg_match(PcreInterpreter::pattern($left), $subject), preg_match(PcreInterpreter::pattern($right), $subject)];
        $this->assertSame($alike ? [1, 1] : [1, 0], $found);
        if (self::runsTheJit() && $alike) {
            $this->assertSame(JitInAFreshProcess::matched($left, $subject), JitInAFreshProcess::matched($right, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::RELEASES) as $release) {
            $this->assertSame($alike, self::provenAlike($left, $right, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($right);
    }

    /**
     * @return iterable<string, array{left: string, right: string, subject: string, alike: bool}>
     */
    public static function providePatternsTheJitReadsAsTheOther(): iterable
    {
        yield 'three characters before the property' => ['left' => '/aaa(?:b)[\pL]/', 'right' => '/aaab[\pL]/', 'subject' => 'aaabc', 'alike' => true];
        yield 'the pattern itself' => ['left' => '/aaaa[\pL]?/', 'right' => '/aaaa[\pL]?/', 'subject' => 'aaaa', 'alike' => true];
        yield 'a class of one character' => ['left' => '/(?:19|1)[9]+99/', 'right' => '/(?:19|1)9+99/', 'subject' => '1999', 'alike' => true];
        yield 'a modifier nothing reads' => ['left' => '/(?:19|1)\d+99/s', 'right' => '/(?:19|1)\d+99/', 'subject' => '1999', 'alike' => true];
        yield 'a choice no try comes back to' => ['left' => '/(?>19|1)(?:\d)*99/', 'right' => '/(?>19|1)\d*99/', 'subject' => '19999', 'alike' => true];
        yield 'another character' => ['left' => '/(?:19|1)\d+99/', 'right' => '/(?:19|1)\d+98/', 'subject' => '19999', 'alike' => false];
    }

    /**
     * PCRE2 compiles a character otherwise under "i", one without a case
     * included: beside a verb the JIT of 10.44 loses a match for want of it
     * (RewritesTheJitMisreadsTest), so no proof is given without one.
     */
    #[Test]
    public function test_an_i_nothing_reads_leaves_no_proof_where_the_jit_may_misread(): void
    {
        [$left, $right] = ['/(?:19|1)\d+99/i', '/(?:19|1)\d+99/'];
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($left), '1999'), preg_match(PcreInterpreter::pattern($right), '1999')]);

        $this->assertNull(self::provenAlike($left, $right, '10.42'));
        $this->assertTrue(self::provenAlike($left, $right, '10.50'));
    }

    /**
     * Whether the two are proven alike, null where no answer is given for
     * what the JIT may read.
     */
    private static function provenAlike(string $left, string $right, string $release): ?bool
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => self::RELEASES[$release], 'pcre_version' => $release]));

        try {
            return $solver->matchEquivalent($left, $right)->isEquivalent;
        } catch (ComplexityException $refusal) {
            self::assertStringContainsString('JIT', $refusal->getMessage());

            return null;
        }
    }
}
