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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * From PCRE2 10.34 to 10.39 a class of the two cases of a letter repeated twice
 * or more has PCRE2 look for the case the class names first: "/[Aa]{2}/" finds
 * nothing in "aa", where every target finds it. "(*NO_START_OPT)" has PCRE2
 * find it, as in the lookaheads of LookaheadStartWarningTest.
 *
 * The rows were measured on PCRE2 10.35, 10.39, 10.40, 10.42, 10.44 and
 * 10.50, with the JIT and without. PHP 7.3.33 (10.32) and 7.4.0 (10.33) find
 * "aa" with "/[Aa]{2}/".
 */
final class RepeatedLetterWarningTest extends TestCase
{
    #[Test]
    #[DataProvider('provideRepeatsReadInOneCase')]
    public function test_a_repeat_read_in_one_case_is_warned_of_from_pcre2_10_34_to_10_39(string $pattern, string $subject, string $repeat, int $at, string $letter): void
    {
        $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.40') ? 1 : 0, 1], self::soughtAndNot($pattern, $subject));
        $inAGroup = substr_replace($pattern, '(?:'.substr($repeat, 0, 4).')', 1 + $at, 4);
        $this->assertSame([1, 1], self::soughtAndNot($inAGroup, $subject), $inAGroup);

        $warning = \sprintf('PCRE2 10.34 to 10.39 looks for the "%s" of "%s" at offset %d in that case alone, and this target reads either: it finds a match PCRE2 may miss, one that holds the other case. PCRE2 finds it too in a pattern that opens with "(*NO_START_OPT)", or that repeats "(?:%s)".', $letter, $repeat, $at, substr($repeat, 0, 4));
        foreach (str_contains($pattern, '(?=') ? ['javascript', 'html_pattern', 'python'] : ['javascript', 'html_pattern', 'python', 'go', 'rust'] as $dialect) {
            foreach (['10.32' => false, '10.33' => false, '10.34' => true, '10.39' => true, '10.40' => false] as $release => $missed) {
                $this->assertSame($missed ? [$warning] : [], self::warningsFor($pattern, $dialect, $release), $dialect.' '.$release);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, repeat: string, at: int, letter: string}>
     */
    public static function provideRepeatsReadInOneCase(): iterable
    {
        yield 'the capital first' => ['pattern' => '/[Aa]{2}/', 'subject' => 'aa', 'repeat' => '[Aa]{2}', 'at' => 0, 'letter' => 'A'];
        yield 'the capital first, once in the subject' => ['pattern' => '/[Aa]{2}/', 'subject' => 'Aa', 'repeat' => '[Aa]{2}', 'at' => 0, 'letter' => 'A'];
        yield 'the small letter first' => ['pattern' => '/[aA]{2}/', 'subject' => 'AA', 'repeat' => '[aA]{2}', 'at' => 0, 'letter' => 'a'];
        yield 'from two on' => ['pattern' => '/[Aa]{2,}/', 'subject' => 'aa', 'repeat' => '[Aa]{2,}', 'at' => 0, 'letter' => 'A'];
        yield 'under u' => ['pattern' => '/[Aa]{2}/u', 'subject' => 'éaa', 'repeat' => '[Aa]{2}', 'at' => 0, 'letter' => 'A'];
        yield 'behind a letter' => ['pattern' => '/b[Aa]{2}/', 'subject' => 'baa', 'repeat' => '[Aa]{2}', 'at' => 1, 'letter' => 'A'];
        yield 'behind the letter of that case, which starts the match' => ['pattern' => '/A[Aa]{2}/', 'subject' => 'Aaa', 'repeat' => '[Aa]{2}', 'at' => 1, 'letter' => 'A'];
        yield 'before a digit' => ['pattern' => '/[Aa]{2}\d/', 'subject' => 'aa1', 'repeat' => '[Aa]{2}', 'at' => 0, 'letter' => 'A'];
        yield 'before a letter that may be left out' => ['pattern' => '/[Bb]{2}c?/', 'subject' => 'bb', 'repeat' => '[Bb]{2}', 'at' => 0, 'letter' => 'B'];
        yield 'in a group' => ['pattern' => '/(?:[Aa]{2}\d)+/', 'subject' => 'aa1', 'repeat' => '[Aa]{2}', 'at' => 3, 'letter' => 'A'];
        yield 'beside an alternative that holds the letter' => ['pattern' => '/(?:[Aa]{2}|\dA)/', 'subject' => 'aa', 'repeat' => '[Aa]{2}', 'at' => 3, 'letter' => 'A'];
        yield 'in a lookahead' => ['pattern' => '/(?=[Aa]{2})\w/', 'subject' => 'aa', 'repeat' => '[Aa]{2}', 'at' => 3, 'letter' => 'A'];
        yield 'behind a lookahead' => ['pattern' => '/(?=a)b?[Aa]{2}/', 'subject' => 'aa', 'repeat' => '[Aa]{2}', 'at' => 7, 'letter' => 'A'];
        yield 'past the start, behind an item of any length' => ['pattern' => '/^b?[Aa]{2}/', 'subject' => 'aa', 'repeat' => '[Aa]{2}', 'at' => 3, 'letter' => 'A'];
    }

    /**
     * Something else is looked for, or each match holds the letter in that
     * case.
     */
    #[Test]
    #[DataProvider('provideRepeatsReadInEitherCase')]
    public function test_a_repeat_whose_matches_are_all_found_is_not_warned_of(string $pattern): void
    {
        foreach (self::words() as $subject) {
            [$sought, $not] = self::soughtAndNot($pattern, $subject);
            $this->assertSame($not, $sought, $subject);
        }

        $this->assertSame([], preg_grep('/may miss/', self::warningsFor($pattern, 'javascript', '10.39')));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRepeatsReadInEitherCase(): iterable
    {
        yield 'under i' => ['pattern' => '/[Aa]{2}/i'];
        yield 'from one on' => ['pattern' => '/[Aa]{1,2}/'];
        yield 'before a letter' => ['pattern' => '/[Aa]{2}b/'];
        yield 'before the letter in the same case' => ['pattern' => '/[Aa]{2}A/'];
        yield 'behind the letter in the same case, past the start' => ['pattern' => '/\dA[Aa]{2}/'];
        yield 'before the class, read once' => ['pattern' => '/[Aa]{2}[Aa]/'];
        yield 'in a group read twice' => ['pattern' => '/(?:[Aa]){2}/'];
        yield 'in a group that may be left out' => ['pattern' => '/(?:[Aa]{2}\d)?/'];
        yield 'beside the class of the other order' => ['pattern' => '/[Aa]{2}|[aA]{2}/'];
        yield 'of a class of three members' => ['pattern' => '/[AaA]{2}/'];
        yield 'of a class it leaves out' => ['pattern' => '/[^Aa]{2}/'];
        yield 'of a letter of three cases' => ['pattern' => '/[Kk]{2}/u'];
        yield 'at the start of the subject' => ['pattern' => '/^[Aa]{2}$/'];
        yield 'under A' => ['pattern' => '/[Aa]{2,}/A'];
        yield 'in a negative lookahead' => ['pattern' => '/(?![Aa]{2})\w/'];
    }

    /**
     * What preg_match() finds as it is and under "(*NO_START_OPT)", by the
     * JIT, where it runs, and by the interpreter, which agree here.
     *
     * @return array{int|false, int|false}
     */
    private static function soughtAndNot(string $pattern, string $subject): array
    {
        $anywhere = $pattern[0].'(*NO_START_OPT)'.substr($pattern, 1);
        $interpreted = [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($anywhere), $subject)];
        self::assertSame($interpreted, [preg_match($pattern, $subject), preg_match($anywhere, $subject)]);

        return $interpreted;
    }

    /**
     * @return array<int, string>
     */
    private static function warningsFor(string $pattern, string $dialect, string $release): array
    {
        return (new Transpiler(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->transpile($pattern, $dialect)->warnings;
    }

    /**
     * @return list<string> the texts of at most four of the characters the patterns read
     */
    private static function words(): array
    {
        $words = $longest = [''];
        for ($length = 1; $length <= 4; $length++) {
            $longer = [];
            foreach ($longest as $word) {
                array_push($longer, $word.'a', $word.'A', $word.'b', $word.'k', $word.'1');
            }

            $words = [...$words, ...$longest = $longer];
        }

        return $words;
    }
}
