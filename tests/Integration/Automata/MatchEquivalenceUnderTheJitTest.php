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

    /**
     * 10.33 is judged as 10.35 is: PHP 7.4 bundles the one, then the other.
     */
    private const RELEASES = ['10.33' => '7.4', '10.35' => '8.0', '10.37' => '8.1', '10.42' => '8.3', '10.44' => '8.4', '10.47' => '8.5', '10.49' => '8.4', '10.50' => '8.4'];

    private const BEFORE_10_41 = ['10.35', '10.37'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    private const BEFORE_10_50 = [...self::BEFORE_10_43, '10.44', '10.49'];

    private const EVERY_RELEASE = [...self::BEFORE_10_50, '10.50'];

    /**
     * @param string       $subject one the interpreter finds with both, and the JIT of those releases with the first alone
     * @param list<string> $apart   the releases whose JIT reads the two apart (JitReadings)
     * @param list<string> $lost    those among them whose JIT finds the subject with neither
     */
    #[Test]
    #[DataProvider('providePatternsTheJitReadsApart')]
    public function test_two_patterns_the_jit_of_the_target_reads_apart_are_not_proven_alike(string $left, string $right, string $subject, array $apart, array $lost = []): void
    {
        // Oracle: the interpreter reads the two alike, the JIT of those releases does not.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($left), $subject), preg_match(PcreInterpreter::pattern($right), $subject)]);
        if (self::runsTheJit() && self::isKnownFor($apart)) {
            $this->assertSame([self::runsOneOf($lost) ? 0 : 1, self::runsOneOf($apart) ? 0 : 1], [JitInAFreshProcess::matched($left, $subject), JitInAFreshProcess::matched($right, $subject)], 'PCRE2 '.\PCRE_VERSION);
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
     * @return iterable<string, array{left: string, right: string, subject: string, apart: list<string>, lost?: list<string>}>
     */
    public static function providePatternsTheJitReadsApart(): iterable
    {
        yield 'a property in bytes after four characters alike' => ['left' => '/aaaa(?:[\pL])?/', 'right' => '/aaaa[\pL]?/', 'subject' => 'aaaa', 'apart' => self::EVERY_RELEASE];
        yield 'a property beside a type in a class' => ['left' => '/aaaa(?:[\pL\d])?/', 'right' => '/aaaa[\pL\d]?/', 'subject' => 'aaaa', 'apart' => self::EVERY_RELEASE];
        yield 'a counted capture that holds another' => ['left' => '/(?:(aa|(a))){2,}+/', 'right' => '/(aa|(a)){2,}+/', 'subject' => 'aa', 'apart' => self::EVERY_RELEASE];
        yield 'a counted capture' => ['left' => '/(?:(aa|a)){2,}+/', 'right' => '/(aa|a){2,}+/', 'subject' => 'aa', 'apart' => self::BEFORE_10_50];
        yield 'a repeat after alternatives of two lengths' => ['left' => '/(?:19|1)(?:\d)+99/', 'right' => '/(?:19|1)\d+99/', 'subject' => '1999', 'apart' => self::BEFORE_10_43];
        yield 'a repeat after a choice of an atomic group, which a later start leaves earlier' => ['left' => '/(?>ab|)(?:b)*b/', 'right' => '/(?>ab|)b*b/', 'subject' => 'ab', 'apart' => self::BEFORE_10_43];
        yield 'a repeat after a choice left once it matched, three characters or one' => ['left' => '/(?>aba|b)(?:a)*a/', 'right' => '/(?>aba|b)a*a/', 'subject' => 'aba', 'apart' => self::BEFORE_10_43];
        yield 'a repeat after a choice counted once possessively' => ['left' => '/(?:ab|){1}+(?:b)*b/', 'right' => '/(?:ab|){1}+b*b/', 'subject' => 'ab', 'apart' => self::BEFORE_10_43];
        yield 'one start or one a line' => ['left' => '/^(?<!\n)aaaa[\pL]?/', 'right' => '/^(?<!\n)aaaa[\pL]?/m', 'subject' => 'aaaa', 'apart' => self::EVERY_RELEASE];
        yield 'one start or one a line, in a group a call runs' => ['left' => '/(?(DEFINE)(?<n>a|^))x?(?=aaa)(?&n)(aa|(a)){2,}+/m', 'right' => '/(?(DEFINE)(?<n>a|^))x?(?=aaa)(?&n)(aa|(a)){2,}+/', 'subject' => "\naaa", 'apart' => self::EVERY_RELEASE];
        yield 'a repeat U makes lazy' => ['left' => '/-?\w+a\b/U', 'right' => '/-?\w+a\b/', 'subject' => 'a aa', 'apart' => self::BEFORE_10_41];
        yield 'a group that holds nothing but an option, and the option alone' => ['left' => '/(?:19|1)(((((?s:)))))\d+99/', 'right' => '/(?:19|1)(((((?s)))))\d+99/', 'subject' => '1999', 'apart' => self::BEFORE_10_43, 'lost' => ['10.35']];
        yield 'a class counted from none, before an alternative' => ['left' => '/abcd(?:[ef]){0,2}|wxyz/', 'right' => '/abcd[ef]{0,2}|wxyz/', 'subject' => 'wxyz', 'apart' => ['10.47']];
        yield 'digits counted from none, as a type and as a class' => ['left' => '/https\d{0,2}|ftp:/', 'right' => '/https[0-9]{0,2}|ftp:/', 'subject' => 'ftp:', 'apart' => ['10.47']];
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
        $read = self::matchesOf(PcreInterpreter::pattern($left), $subject) ?: [];
        $this->assertNotSame([], $read);
        $this->assertSame($alike, $read === self::matchesOf(PcreInterpreter::pattern($right), $subject));
        if (self::runsTheJit() && $alike) {
            $this->assertSame(JitInAFreshProcess::matches($left, $subject), JitInAFreshProcess::matches($right, $subject), 'PCRE2 '.\PCRE_VERSION);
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
        yield 'a start under an option, before the choice and the repeat' => ['left' => '/(?i)^(?:19|1)(?:\d)+99/', 'right' => '/(?i)^(?:19|1)\d+99/', 'subject' => '1999', 'alike' => true];
        yield 'two spaces before a run' => ['left' => '/  (?:\w)+a/', 'right' => '/  \w+a/', 'subject' => '  a  aa', 'alike' => true];
        yield 'a property written another way' => ['left' => '/aaaa[\p{L}]?/', 'right' => '/aaaa[\pL]?/', 'subject' => 'aaaa', 'alike' => true];
        // Only a class that holds a property is misread.
        yield 'a property in no class, after four characters alike' => ['left' => '/aaaa(?:\pL)?/', 'right' => '/aaaa\pL?/', 'subject' => 'aaaa', 'alike' => true];
        yield 'a property in no class, before an optional character' => ['left' => '/\pL{1,}(?:-|)/', 'right' => '/\pL+-?/', 'subject' => 'aaaa-', 'alike' => true];
        yield 'a property in no class, beside a class that holds none' => ['left' => '/aaaa\pL?(?:[b-d])?/', 'right' => '/aaaa\pL?[b-d]?/', 'subject' => 'aaaa', 'alike' => true];
        yield 'a class counted from one, before an alternative' => ['left' => '/abcd(?:[ef]){1,2}|wxyz/', 'right' => '/abcd[ef]{1,2}|wxyz/', 'subject' => 'wxyz', 'alike' => true];
        yield 'digits counted from none in brackets, before an alternative' => ['left' => '/abcd(?:\d){0,2}|wxyz/', 'right' => '/abcd\d{0,2}|wxyz/', 'subject' => 'wxyz', 'alike' => true];
        yield 'another character' => ['left' => '/(?:19|1)\d+99/', 'right' => '/(?:19|1)\d+98/', 'subject' => '19999', 'alike' => false];
    }

    /**
     * An extended class is a class: one that holds a property, and one
     * counted from none up to 10.47. The solver reads what such a class
     * holds on the engine that runs, which knows none before 10.45.
     */
    #[Test]
    public function test_an_extended_class_the_match_may_skip_gives_no_proof(): void
    {
        [$property, $inBrackets] = ['/aaaa(?[ \p{L} + \d ])?/', '/aaaa(?:(?[ \p{L} + \d ]))?/'];
        [$counted, $countedInBrackets] = ['/abcd(?[ [ef] + [gz] ]){0,2}|wxyz/', '/abcd(?:(?[ [ef] + [gz] ])){0,2}|wxyz/'];
        $this->requiresPcre2('10.45', 'extended classes');

        // Oracle: the interpreter finds the subject with each of the four.
        foreach ([[$property, 'aaaa'], [$inBrackets, 'aaaa'], [$counted, 'wxyz'], [$countedInBrackets, 'wxyz']] as [$pattern, $subject]) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject), $pattern);
        }
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame([0, 1], [JitInAFreshProcess::matched($property, 'aaaa'), JitInAFreshProcess::matched($inBrackets, 'aaaa')], 'PCRE2 '.\PCRE_VERSION);
            // PCRE2 10.45 and 10.47 as released find nothing with the first.
            if (self::isKnownFor(['10.47'])) {
                $this->assertSame([1, 1], [JitInAFreshProcess::matched($counted, 'wxyz'), JitInAFreshProcess::matched($countedInBrackets, 'wxyz')], 'PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (['10.47', '10.49', '10.50'] as $release) {
            $this->assertNull(self::provenAlike($property, $inBrackets, $release), 'PCRE2 '.$release);
            $this->assertSame('10.47' === $release ? null : true, self::provenAlike($counted, $countedInBrackets, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($property);
    }

    /**
     * PCRE2 compiles a character otherwise under "i", one without a case
     * included, so no proof is given without one. No JIT was seen to read
     * this pair apart: the refusal is wider than what is lost, which was
     * seen beside a verb alone, on 10.44 (RewritesTheJitMisreadsTest).
     */
    #[Test]
    public function test_an_i_nothing_reads_leaves_no_proof_where_the_jit_may_misread(): void
    {
        [$left, $right] = ['/(?:19|1)\d+99/i', '/(?:19|1)\d+99/'];
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($left), '1999'), preg_match(PcreInterpreter::pattern($right), '1999')]);
        if (self::runsTheJit() && self::isKnownFor(self::BEFORE_10_43)) {
            $found = self::runsOneOf(self::BEFORE_10_43) ? 0 : 1;
            $this->assertSame([$found, $found], [JitInAFreshProcess::matched($left, '1999'), JitInAFreshProcess::matched($right, '1999')], 'PCRE2 '.\PCRE_VERSION);
        }

        $this->assertNull(self::provenAlike($left, $right, '10.42'));
        $this->assertTrue(self::provenAlike($left, $right, '10.50'));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($right);
    }

    /**
     * A choice left once it matched counts where a later start may leave it
     * earlier than the one before did, as in "(?>aba|b)", told by the lengths
     * alone: they are two characters apart, or have no bound, in these too,
     * and no JIT was seen to read them apart.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideAtomicChoicesToldByTheirLengths')]
    public function test_an_atomic_choice_of_lengths_two_characters_apart_gives_no_proof_before_10_43(string $left, string $right, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $read = preg_match(PcreInterpreter::pattern($left), $subject, $matches);
            $this->assertSame([$read, $matches], [preg_match(PcreInterpreter::pattern($right), $subject, $matches), $matches], $subject);
            if (self::runsTheJit()) {
                $this->assertSame([$read, $read], [JitInAFreshProcess::matched($left, $subject), JitInAFreshProcess::matched($right, $subject)], $subject.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        $this->assertNull(self::provenAlike($left, $right, '10.42'));
        $this->assertTrue(self::provenAlike($left, $right, '10.44'));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($right);
    }

    /**
     * @return iterable<string, array{left: string, right: string, subjects: list<string>}>
     */
    public static function provideAtomicChoicesToldByTheirLengths(): iterable
    {
        yield 'two characters apart' => ['left' => '/(?1){2}+b+|(?!)(ab|a)/', 'right' => '/(?>(?:ab|a)(?:ab|a))b+|(?!)(ab|a)/', 'subjects' => ['ababb', 'aabb', 'aab', 'aaab', 'abaabb']];
        yield 'with no bound' => ['left' => '/(?>(?:aba|b)(?:cd)*)(?:a)*a/', 'right' => '/(?>(?:aba|b)(?:cd)*)a*a/', 'subjects' => ['abaa', 'aba', 'bcdcdaa', 'abacda', 'ababcda']];
    }

    /**
     * The match and its groups, each with its offset.
     *
     * @return array<int|string, array{string|null, int}>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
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
            // Two repeats are refused before the patterns are compared: a
            // capture counted possessively, which may stay set up to 10.42,
            // and "{1}+", ignored by 10.33.
            self::assertStringStartsWith(match (true) {
                str_contains($left, '){1}+') && version_compare($release, '10.34', '<') => 'Before PCRE2 10.34 a possessive "{1}+" on a group is ignored',
                str_contains($left, '){2,}+') && version_compare($release, '10.43', '<') => 'Before PCRE2 10.44 the JIT may leave a group of a possessive repeat set',
                default => 'The JIT of the PCRE2 judged may miss a match of one of these patterns',
            }, $refusal->getMessage());

            return null;
        }
    }
}
