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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Target\InsideACharacter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Without u PCRE reads bytes, and "\B" holds between the two bytes of "é",
 * where a target that reads characters never stands; so does a negative
 * lookaround whose body finds nothing there. The engine reads the pattern
 * as the target does under "(*UTF)", which reads characters and keeps "\w"
 * to ASCII.
 *
 * The two are compared by the first match from the start of each character.
 * After a match of nothing preg_match_all() and preg_replace() go on one
 * byte further without u, whatever the pattern: no warning says so.
 */
final class InsideACharacterWarningTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param int $at where the "\B" stands in the pattern
     */
    #[Test]
    #[DataProvider('provideBoundariesInsideACharacter')]
    public function test_a_boundary_that_may_hold_inside_a_character_is_warned_of(string $pattern, string $subject, int $at): void
    {
        $this->assertNotSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject));

        $this->assertWarnsOf('\B', $at, $pattern);
    }

    /**
     * @param int $at where the lookaround stands in the pattern
     */
    #[Test]
    #[DataProvider('provideLookaroundsInsideACharacter')]
    public function test_a_negative_lookaround_that_may_hold_inside_a_character_is_warned_of(string $pattern, string $subject, string $lookaround, int $at): void
    {
        $this->assertNotSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject));

        $this->assertWarnsOf($lookaround, $at, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, lookaround: string, at: int}>
     */
    public static function provideLookaroundsInsideACharacter(): iterable
    {
        yield 'a lookahead that refuses the start' => ['pattern' => '/(?!^)/', 'subject' => 'é', 'lookaround' => '(?!^)', 'at' => 0];
        yield 'a lookahead that refuses the character' => ['pattern' => '/(?!é)/', 'subject' => 'é', 'lookaround' => '(?!é)', 'at' => 0];
        yield 'a lookbehind that refuses the start' => ['pattern' => '/(?<!^)-?/', 'subject' => 'é', 'lookaround' => '(?<!^)', 'at' => 0];
        yield 'a lookahead that refuses a word boundary' => ['pattern' => '/(?!\b)/', 'subject' => 'aé', 'lookaround' => '(?!\b)', 'at' => 0];
        yield 'a lookbehind that refuses a letter' => ['pattern' => '/(?<!b)/', 'subject' => 'bé', 'lookaround' => '(?<!b)', 'at' => 0];
        yield 'the first of two' => ['pattern' => '/(?<![a-z])(?![a-z])/', 'subject' => 'bé', 'lookaround' => '(?<![a-z])', 'at' => 0];
        yield 'a lookahead of two characters' => ['pattern' => '/(?!éa)b?/', 'subject' => 'éa', 'lookaround' => '(?!éa)', 'at' => 0];
        yield 'two conditions on one place, asked twice' => ['pattern' => '/(?!(?:(?=é)\B){2})-?/', 'subject' => 'é', 'lookaround' => '(?!(?:(?=é)\B){2})', 'at' => 0];
        yield 'around another lookahead' => ['pattern' => '/(?!(?=é))b?/', 'subject' => 'é', 'lookaround' => '(?!(?=é))', 'at' => 0];
        yield 'around a negative one' => ['pattern' => '/(?!(?!a)é)/', 'subject' => 'é', 'lookaround' => '(?!(?!a)é)', 'at' => 0];
        yield 'in a lookahead' => ['pattern' => '/(?=(?!é))b?/', 'subject' => 'é', 'lookaround' => '(?!é)', 'at' => 3];
        yield 'in the second alternative' => ['pattern' => '/a(?!b)|(?!^)/', 'subject' => 'é', 'lookaround' => '(?!^)', 'at' => 7];
        yield 'in a repeated group' => ['pattern' => '/(?:-?(?!é))+/', 'subject' => 'é', 'lookaround' => '(?!é)', 'at' => 5];
        yield 'after one that may be skipped' => ['pattern' => '/(?<!b)?(?!é)/', 'subject' => 'é', 'lookaround' => '(?!é)', 'at' => 7];
        yield 'after a character PCRE keeps, before a digit' => ['pattern' => '/(?:é)?+(?!1)/', 'subject' => 'é1', 'lookaround' => '(?!1)', 'at' => 8];
        yield 'after a character an atomic group keeps' => ['pattern' => '/(?>é|)(?!1)/', 'subject' => 'é1', 'lookaround' => '(?!1)', 'at' => 7];
        yield 'under m, at the start of a line' => ['pattern' => '/(?!^)/m', 'subject' => 'é', 'lookaround' => '(?!^)', 'at' => 0];
        yield 'of alternatives, which Python writes apart' => ['pattern' => '/(?<!a|b)/', 'subject' => 'aé', 'lookaround' => '(?<!a|b)', 'at' => 0];
        yield 'in a lookahead, before what may match nothing' => ['pattern' => '/(?=(?<!a))-?/', 'subject' => 'aé', 'lookaround' => '(?<!a)', 'at' => 3];
        yield 'before a boundary' => ['pattern' => '/(?<!b)\B/', 'subject' => 'aé', 'lookaround' => '(?<!b)', 'at' => 0];
        yield 'before another boundary' => ['pattern' => '/(?!^)\B/', 'subject' => 'aé', 'lookaround' => '(?!^)', 'at' => 0];
        yield 'after a lookbehind that holds there' => ['pattern' => '/(?<=(?<!a))(?!é)/', 'subject' => 'aéé', 'lookaround' => '(?<!a)', 'at' => 4];
    }

    /**
     * A lookaround whose body always finds something inside a character
     * fails there, one that holds before the character too starts the match
     * where the target does, and none is asked there beside a whole
     * character.
     */
    #[Test]
    #[DataProvider('provideLookaroundsBetweenCharacters')]
    public function test_a_negative_lookaround_that_holds_between_characters_alone_is_not_warned_of(string $pattern): void
    {
        foreach (self::subjectsFor($pattern) as $subject) {
            $this->assertSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject), $subject);
        }

        foreach (self::dialectsThatCarry($pattern) as $dialect) {
            $this->assertSame([], preg_grep('/outside ASCII/', Regex::create()->transpile($pattern, $dialect)->warnings), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaroundsBetweenCharacters(): iterable
    {
        yield 'before a letter' => ['pattern' => '/(?!^)a/'];
        yield 'before a letter outside ASCII' => ['pattern' => '/(?<!a)é/'];
        yield 'after a letter' => ['pattern' => '/a(?!é)/'];
        yield 'after a letter outside ASCII' => ['pattern' => '/é(?!é)/'];
        yield 'around a letter' => ['pattern' => '/(?<![a-z1])a(?![a-z1])/'];
        yield 'after a digit, with what may match nothing' => ['pattern' => '/1+(?!1)b?/'];
        yield 'at the start' => ['pattern' => '/^(?!é)-?/'];
        yield 'at the end' => ['pattern' => '/-?(?<!é)$/'];
        yield 'at a word boundary' => ['pattern' => '/\b(?!é)/'];
        yield 'before the letter that opens a word' => ['pattern' => '/(?<!^)(?=[ab])/'];
        yield 'before groups of digits' => ['pattern' => '/(?!^)(?=(?:1{3})+$)/'];
        yield 'a lookahead that holds before the character too' => ['pattern' => '/(?!a)b?/'];
        yield 'a lookahead of a class of ASCII' => ['pattern' => '/(?![a-z\s])-?/'];
        yield 'a boundary a letter must follow' => ['pattern' => '/(?!\Ba)b?/'];
        yield 'an end, which no character follows' => ['pattern' => '/(?!$)-?/'];
        yield 'after a character that has no case, under i' => ['pattern' => '/漢(?!漢)/i'];
        yield 'one that may be skipped' => ['pattern' => '/(?!é)?-?/'];
        yield 'in a group that may be skipped' => ['pattern' => '/(?:(?!^)-?)*/'];
        yield 'beside an alternative that matches nothing' => ['pattern' => '/(?:(?!^)|-?)/'];
        yield 'beside an alternative that holds before the character too' => ['pattern' => '/(?:(?!^)|(?!a)|b)/'];
        yield 'after a character PCRE may give back' => ['pattern' => '/(?:é)?(?!1)/'];
        yield 'after a letter PCRE keeps' => ['pattern' => '/a?+(?!1)/'];
        yield 'around one that always fails' => ['pattern' => '/(?!(?!))-?/'];
        yield 'an empty body' => ['pattern' => '/(?!)/'];
        yield 'a body that may match nothing' => ['pattern' => '/(?!b*)-?/'];
        yield 'an alternative that may' => ['pattern' => '/(?<!a|)-?/'];
        yield 'a group that may, taken whole' => ['pattern' => '/(?!(a|b?))-?/'];
        yield 'a boundary, which holds there' => ['pattern' => '/(?<!\B)-?/'];
        yield 'a boundary asked twice' => ['pattern' => '/(?!\B(?:\B)+)-?/'];
        yield 'a boundary in a group asked twice' => ['pattern' => '/(?!(?:\B){2})-?/'];
        yield 'a boundary in a group asked twice, behind' => ['pattern' => '/(?<!(?:(\B)){2})-?/'];
        yield 'what may match nothing, asked twice' => ['pattern' => '/(?!(?:b?|\B){2})-?/'];
        yield 'a lookahead that holds there, asked twice' => ['pattern' => '/(?!(?:a?(?=\B)){2})-?/'];
        yield 'a letter that may be left out, kept, asked twice' => ['pattern' => '/(?!(?:a?+){2})-?/'];
        yield 'a letter that may be left out, taken whole, asked three times' => ['pattern' => '/(?!(?:(?>a?)){3})b?/'];
        yield 'a boundary past a letter taken whole' => ['pattern' => '/(?!(?>a?)\B)-?/'];
        yield 'a boundary past what may match nothing' => ['pattern' => '/(?!a?\B)-?/'];
        yield 'a lookahead asked to fail twice' => ['pattern' => '/(?!(?!a))b?/'];
        yield 'a lookahead that holds there' => ['pattern' => '/(?!(?=\B))-?/'];
        yield 'a lookbehind that holds there' => ['pattern' => '/(?!(?<!a)\B)-?/'];
        yield 'after one that fails there' => ['pattern' => '/(?!\B)(?!é)/'];
        yield 'in a lookahead before a letter' => ['pattern' => '/(?=(?!^))[a-z]+/'];
        yield 'behind, in a lookahead before a digit' => ['pattern' => '/(?=(?<!1))1{2}/'];
        yield 'in a lookbehind before a letter' => ['pattern' => '/(?<=(?<!a))b/'];
        yield 'in a lookahead of a lookahead before a letter' => ['pattern' => '/(?=(?=(?!^)))b/'];
        yield 'in a search held to its start' => ['pattern' => '/(?!é)-?/A'];
    }

    #[Test]
    public function test_a_negative_lookaround_under_u_is_not_warned_of(): void
    {
        $this->assertSame(1, preg_match('/(?!^)/u', 'é', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([['', 2]], $matches);

        $this->assertSame([], Regex::create()->transpile('/(?!^)/u', 'javascript')->warnings);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, at: int}>
     */
    public static function provideBoundariesInsideACharacter(): iterable
    {
        yield 'alone' => ['pattern' => '/\B/', 'subject' => 'aé', 'at' => 0];
        yield 'before what may match nothing' => ['pattern' => '/\Ba*/', 'subject' => 'aé', 'at' => 0];
        yield 'before a group repeated no time' => ['pattern' => '/\B(?:a){0}/', 'subject' => 'aé', 'at' => 0];
        yield 'before a class that takes no byte of one' => ['pattern' => '/\B[^"\x80-\xFF]*/', 'subject' => 'aé', 'at' => 0];
        yield 'after what may match nothing' => ['pattern' => '/(a|)\B/', 'subject' => 'xéx', 'at' => 4];
        yield 'in a group, the second of two' => ['pattern' => '/a\B|(?:\B)/', 'subject' => 'xé', 'at' => 7];
        yield 'in a repeated group' => ['pattern' => '/(?:-?\B)+/', 'subject' => 'aé', 'at' => 5];
        yield 'in a lookahead' => ['pattern' => '/(?=\B)b?/', 'subject' => 'aéb', 'at' => 3];
        yield 'before a lookahead that refuses a character' => ['pattern' => '/\B(?!a)/', 'subject' => 'aé', 'at' => 0];
        yield 'before a property, which JavaScript reads under u' => ['pattern' => '/\B-?(?:\p{Nd}x)?/', 'subject' => 'aé', 'at' => 0];
        yield 'before a lookahead that refuses the start' => ['pattern' => '/\B(?!^)/', 'subject' => 'aé', 'at' => 0];
    }

    /**
     * Beside a character of ASCII, a whole character, a word boundary or an
     * end, "\B" is asked between two characters alone.
     */
    #[Test]
    #[DataProvider('provideBoundariesBetweenCharacters')]
    public function test_a_boundary_that_holds_between_characters_alone_is_not_warned_of(string $pattern): void
    {
        foreach (self::subjectsFor($pattern) as $subject) {
            $this->assertSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject), $subject);
        }

        foreach (self::dialectsThatCarry($pattern) as $dialect) {
            $this->assertSame([], preg_grep('/outside ASCII/', Regex::create()->transpile($pattern, $dialect)->warnings), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideBoundariesBetweenCharacters(): iterable
    {
        yield 'before a letter' => ['pattern' => '/\Ba/'];
        yield 'before a letter outside ASCII' => ['pattern' => '/\Bé/'];
        yield 'after a letter' => ['pattern' => '/a\B/'];
        yield 'after a letter and what may match nothing' => ['pattern' => '/a+(?:b)?\B/'];
        yield 'after a letter outside ASCII' => ['pattern' => '/é\B/'];
        yield 'after a character that has no case, under i' => ['pattern' => '/漢\B/i'];
        yield 'one that may be skipped' => ['pattern' => '/(?:\B-?)*/'];
        yield 'before digits' => ['pattern' => '/\B\d{1,3}/'];
        yield 'between a letter and what may match nothing' => ['pattern' => '/a\Bb*/'];
        yield 'a separator of thousands' => ['pattern' => '/\B(?=(\d{3})+(?!\d))/'];
        yield 'after a letter behind' => ['pattern' => '/(?<=a)\B/'];
        yield 'at the start' => ['pattern' => '/^\B-?/'];
        yield 'at the end' => ['pattern' => '/-?\B$/'];
        yield 'in a lookahead that must fail' => ['pattern' => '/(?!\B)a?/'];
        yield 'each branch beside a letter' => ['pattern' => '/(?:a\B|\Bb)/'];
        yield 'in a lookahead before a letter' => ['pattern' => '/(?=\B)a/'];
        yield 'in a lookbehind before a letter' => ['pattern' => '/(?<=\B)a/'];
        yield 'in a search held to its start' => ['pattern' => '/\B-?/A'];
    }

    /**
     * A set that takes one byte of a character, a "\B" and a negative
     * lookaround give the same advice: a pattern has one warning, on the
     * first of them as it is written. The pattern attribute, which says no
     * more than whether there is a match, has rows of its own below.
     */
    #[Test]
    #[DataProvider('provideWhatIsNamedFirst')]
    public function test_one_warning_names_the_first_that_reads_bytes(string $pattern, string $subject, string $named, int $at): void
    {
        $this->assertNotSame(self::found(self::byCharacters($pattern), $subject), self::found($pattern, $subject));

        foreach (array_diff(self::dialectsThatCarry($pattern), ['html_pattern']) as $dialect) {
            $warnings = self::warningsPastAscii($pattern, $dialect);

            $this->assertCount(1, $warnings, $dialect);
            $this->assertStringStartsWith('Without the u flag "'.$named.'" at offset '.$at.' ', implode('', $warnings), $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, named: string, at: int}>
     */
    public static function provideWhatIsNamedFirst(): iterable
    {
        yield 'a set before a boundary' => ['pattern' => '/.\B/', 'subject' => 'é', 'named' => '.', 'at' => 0];
        yield 'a boundary before a set' => ['pattern' => '/\B.?/', 'subject' => 'aé', 'named' => '\B', 'at' => 0];
        yield 'the first of two boundaries' => ['pattern' => '/\B\B/', 'subject' => 'aé', 'named' => '\B', 'at' => 0];
        yield 'a lookaround before the set in it' => ['pattern' => '/(?!.b)-?/', 'subject' => 'éb', 'named' => '(?!.b)', 'at' => 0];
        yield 'a lookaround on the start before the set in it' => ['pattern' => '/(?!^.)-?/', 'subject' => 'é', 'named' => '(?!^.)', 'at' => 0];
        yield 'a lookbehind before the set in it' => ['pattern' => '/(?<!a.)-?/', 'subject' => 'abé', 'named' => '(?<!a.)', 'at' => 0];
        yield 'a lookaround before the set it asks twice' => ['pattern' => '/(?!(?:.){2})-?/', 'subject' => 'é', 'named' => '(?!(?:.){2})', 'at' => 0];
        yield 'a lookaround before the set it repeats twice' => ['pattern' => '/(?!(?:(?:.)+){2})-?/', 'subject' => 'é', 'named' => '(?!(?:(?:.)+){2})', 'at' => 0];
        yield 'a lookaround before the set it asks twice, with what may match nothing' => ['pattern' => '/(?!(?:.b?){2})-?/', 'subject' => 'é', 'named' => '(?!(?:.b?){2})', 'at' => 0];
        yield 'a lookaround before the set it asks twice, in a group' => ['pattern' => '/(?!(?:(.)){2})-?/', 'subject' => 'é', 'named' => '(?!(?:(.)){2})', 'at' => 0];
        yield 'a lookaround before the set it asks twice, in an alternative' => ['pattern' => '/(?!(?:.|a){2})-?/', 'subject' => 'é', 'named' => '(?!(?:.|a){2})', 'at' => 0];
        yield 'a lookaround before the character it keeps, asked twice' => ['pattern' => '/(?!(?:(?>.?)\B){2})-?/', 'subject' => '-éa', 'named' => '(?!(?:(?>.?)\B){2})', 'at' => 0];
        yield 'a lookaround before a set' => ['pattern' => '/(?!^)[^a]?/', 'subject' => 'é', 'named' => '(?!^)', 'at' => 0];
        yield 'a set before a lookaround' => ['pattern' => '/[^a]?(?!^)/', 'subject' => 'é', 'named' => '[^a]', 'at' => 0];
        yield 'a boundary before a lookaround' => ['pattern' => '/\B(?!é)/', 'subject' => 'aé', 'named' => '\B', 'at' => 0];
    }

    /**
     * The pattern attribute says whether the value is accepted, and nothing
     * of where: the answers differ only where no match stands beside a
     * character.
     */
    #[Test]
    #[DataProvider('provideAnswersOfTheAttribute')]
    public function test_the_pattern_attribute_is_warned_of_where_its_answer_may_differ(string $pattern, ?string $subject, ?string $named, int $at): void
    {
        $differs = [];
        foreach (self::subjectsFor($pattern) as $word) {
            if (preg_match($pattern, $word) !== preg_match(self::byCharacters($pattern), $word)) {
                $differs[] = $word;
            }
        }

        $this->assertSame($subject, $differs[0] ?? null);
        $warnings = self::warningsPastAscii($pattern, 'html_pattern');
        if (null === $named) {
            $this->assertSame([], $warnings);

            return;
        }

        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('Without the u flag "'.$named.'" at offset '.$at.' also holds between two bytes of a character in PCRE, where this target never stands, so the two may differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. ', implode('', $warnings));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string|null, named: string|null, at: int}>
     */
    public static function provideAnswersOfTheAttribute(): iterable
    {
        yield 'a boundary' => ['pattern' => '/\B/', 'subject' => 'aéa', 'named' => '\B', 'at' => 0];
        yield 'neither the start nor the end' => ['pattern' => '/(?!^)(?!$)/', 'subject' => 'é', 'named' => '(?!^)', 'at' => 0];
        yield 'the end refused behind a letter' => ['pattern' => '/(?<!a)(?!$)(?!^)/', 'subject' => 'é', 'named' => '(?<!a)', 'at' => 0];
        yield 'a possessive repeat past the character' => ['pattern' => '/(?!^)(?<!a)b?+(?!$)(?!a)/', 'subject' => 'é', 'named' => '(?!^)', 'at' => 0];
        yield 'a letter refused behind and ahead' => ['pattern' => '/(?<!b)(?!b)(?!^)/', 'subject' => 'éb', 'named' => '(?<!b)', 'at' => 0];
        yield 'the start refused, met at the end' => ['pattern' => '/(?!^)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the start refused behind' => ['pattern' => '/(?<!^)-?/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the start refused under m' => ['pattern' => '/(?!^)/m', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the start refused in an alternative' => ['pattern' => '/a|(?!^)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the character refused, met at the end' => ['pattern' => '/(?!é)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the character refused at the start' => ['pattern' => '/(?!^é)-?/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'two characters refused' => ['pattern' => '/(?!éa)b?/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the character refused behind, met at the start' => ['pattern' => '/(?<!é)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'at the start, a character refused behind' => ['pattern' => '/^(?<!é)(?:\B|)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'at the start or past it' => ['pattern' => '/(?!^)(?<!é)/', 'subject' => 'é', 'named' => '(?!^)', 'at' => 0];
        yield 'a letter refused behind, met past the character' => ['pattern' => '/(?<!a)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'letters refused behind, in alternatives' => ['pattern' => '/(?<!a|b)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'the start and a letter refused behind' => ['pattern' => '/(?!^)(?<!a)/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'at the end, a letter refused ahead' => ['pattern' => '/(?!b)(?!^)$/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'in a group that captures, before what may be left out' => ['pattern' => '/((?!^))(?:b|c)*/', 'subject' => null, 'named' => null, 'at' => 0];
        yield 'in a lookahead, in an atomic group' => ['pattern' => '/(?>(?=(?!^)))/', 'subject' => null, 'named' => null, 'at' => 0];
    }

    #[Test]
    public function test_a_boundary_under_u_is_not_warned_of(): void
    {
        $this->assertSame(1, preg_match('/\B/u', 'aé', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([['', 1]], $matches);

        $this->assertSame([], Regex::create()->transpile('/\B/u', 'javascript')->warnings);
    }

    #[Test]
    public function test_the_cost_stays_linear_in_the_pattern(): void
    {
        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 1_000_000]);
        $shapes = [
            'lookarounds one in the other' => static fn (int $n): string => str_repeat(str_repeat('(?=(?<=(?!', 61).'a'.str_repeat(')))', 61), intdiv($n, 61)),
            'groups one in the other' => static fn (int $n): string => str_repeat(str_repeat('(?:(?!b)|', 200).'b'.str_repeat(')+', 200), intdiv($n, 200)),
            'lookarounds in a row' => static fn (int $n): string => str_repeat('(?!a)', $n),
            'alternatives' => static fn (int $n): string => '(?!'.str_repeat('a|', $n).'a)',
        ];
        foreach ($shapes as $name => $shape) {
            $written = $shape(4_000);
            $regex = $parser->parse('/'.$written.'(?!^)/');
            $held = null;
            $this->assertLinearTime(static function () use ($regex, &$held): void {
                $held = InsideACharacter::firstHeld($regex, null);
            }, 1_000, $name);

            $this->assertSame(\strlen($written), $held, $name);
        }
    }

    private function assertWarnsOf(string $written, int $at, string $pattern): void
    {
        foreach (array_diff(self::dialectsThatCarry($pattern), ['html_pattern']) as $dialect) {
            $result = Regex::create()->transpile($pattern, $dialect);
            $warnings = $result->warnings;

            $this->assertCount(1, preg_grep('/outside ASCII/', $warnings) ?: [], $dialect);
            // JavaScript reads UTF-16 units without its u or v flag, and a property asks for u.
            $stands = 'javascript' === $dialect && !str_contains($result->flags, 'u') ? 'stands inside one past U+FFFF alone' : 'never stands';
            $warning = \sprintf('Without the u flag "%s" at offset %d also holds between two bytes of a character in PCRE, where this target %s, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. ', $written, $at, $stands);
            $this->assertStringContainsString($warning, implode("\n", $warnings), $dialect);
        }
    }

    /**
     * Go and Rust have no lookaround.
     *
     * @return list<string>
     */
    private static function dialectsThatCarry(string $pattern): array
    {
        return ['javascript', 'html_pattern', 'python', ...(1 === preg_match('/\(\?<?[=!]/', $pattern) ? [] : ['go', 'rust'])];
    }

    /**
     * @return list<string>
     */
    private static function warningsPastAscii(string $pattern, string $dialect): array
    {
        return array_values(array_filter(Regex::create()->transpile($pattern, $dialect)->warnings, static fn (string $warning): bool => str_contains($warning, 'outside ASCII')));
    }

    private static function byCharacters(string $pattern): string
    {
        return $pattern[0].'(*UTF)'.substr($pattern, 1);
    }

    /**
     * The first match from the start of each character and from the end, with
     * the offset of each group: false where the engine gives up.
     *
     * @return list<array<array{string|null, int}>|false>
     */
    private static function found(string $pattern, string $subject): array
    {
        $found = [];
        for ($at = 0, $length = \strlen($subject); $at <= $length; $at++) {
            if ($at < $length && 0x80 === (\ord($subject[$at]) & 0xC0)) {
                continue;
            }

            $found[] = false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $at) ? false : $matches;
        }

        return $found;
    }

    /**
     * Every word of four characters at most, one of them past ASCII.
     *
     * @return list<string>
     */
    private static function subjectsFor(string $pattern): array
    {
        $pastAscii = str_contains($pattern, '漢') ? '漢' : 'é';
        $subjects = $last = [''];
        for ($length = 1; $length <= 4; $length++) {
            $longer = [];
            foreach ($last as $subject) {
                foreach (['a', 'b', '-', '1', $pastAscii] as $character) {
                    $longer[] = $subject.$character;
                }
            }

            array_push($subjects, ...$longer);
            $last = $longer;
        }

        return $subjects;
    }
}
