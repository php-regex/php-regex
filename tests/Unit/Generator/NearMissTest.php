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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A near miss is a string the pattern refuses, one edit away from a string
 * it matches: a character removed, added or changed, or two neighbours
 * swapped. It is what a negative test case is made of: close enough to a
 * match that only the rule under test refuses it. A pattern that has none
 * says so: no other string is given in its place.
 */
final class NearMissTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    /**
     * @param list<string> $alphabet characters an edit may put back, beside those of the near miss
     */
    #[Test]
    #[DataProvider('provideNearMisses')]
    public function test_a_near_miss_is_refused_one_edit_from_a_match(string $pattern, array $alphabet): void
    {
        $this->requiresCompile($pattern);
        $unicode = str_contains(substr($pattern, (int) strrpos($pattern, $pattern[0])), 'u');

        for ($seed = 1; $seed <= 15; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);

            // The oracle: the engine refuses it, and matches a string one edit away.
            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s, which matches.', $seed, var_export($nearMiss, true)));
            $this->assertTrue(self::isOneEditFromAMatch($pattern, $nearMiss, $alphabet, $unicode), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, var_export($nearMiss, true)));
            $this->assertSame($nearMiss, (new SampleGenerator(seed: $seed))->generateNearMiss($pattern), 'A seed draws the same near miss.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, alphabet: list<string>}>
     */
    public static function provideNearMisses(): iterable
    {
        $digits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $letters = ['a', 'b', 'c', 'e', 'f', 'o', 'x', 'z', 'A', 'Z'];

        yield 'a fixed count' => ['pattern' => '/^\d{4}$/', 'alphabet' => $digits];
        yield 'a rule with edges' => ['pattern' => '/^[a-z][a-z0-9_]{2,15}$/', 'alphabet' => [...$letters, ...$digits, '_']];
        yield 'a literal' => ['pattern' => '/^abc$/', 'alphabet' => $letters];
        yield 'no anchor' => ['pattern' => '/foo/', 'alphabet' => $letters];
        yield 'an optional character' => ['pattern' => '/^a?$/', 'alphabet' => $letters];
        yield 'branches' => ['pattern' => '/^(?:yes|no|maybe)$/', 'alphabet' => ['y', 'e', 's', 'n', 'o', 'm', 'a', 'b']];
        yield 'an address' => ['pattern' => '/^[a-z]+@[a-z]+\.(?:com|org)$/', 'alphabet' => [...$letters, '@', '.', 'c', 'o', 'm', 'r', 'g']];
        yield 'a reference' => ['pattern' => '/^([\'"])[a-z]+\1$/', 'alphabet' => [...$letters, '"', '\'']];
        yield 'a date' => ['pattern' => '/^\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])$/', 'alphabet' => [...$digits, '-']];
        yield 'under u' => ['pattern' => '/^\p{Lu}\p{Ll}+$/u', 'alphabet' => [...$letters, 'É', 'é']];
        yield 'a line that takes any character but a newline' => ['pattern' => '/^.+$/', 'alphabet' => [...$letters, ' ', '1']];
        yield 'a lookahead' => ['pattern' => '/^(?=.*\d)[a-z0-9]{6,}$/', 'alphabet' => [...$letters, ...$digits]];
        yield 'the start of the match moved past its end' => ['pattern' => '/(?(DEFINE)(?<sneaky>b\K))a(?=(?&sneaky))/', 'alphabet' => $letters];
        yield 'word characters' => ['pattern' => '/^\w+$/', 'alphabet' => [...$letters, ...$digits, '_']];
        yield 'one more character alone is refused' => ['pattern' => '/^.{0,5}$/s', 'alphabet' => $letters];
        yield 'one fewer alone is refused' => ['pattern' => '/^.{2,}$/s', 'alphabet' => $letters];
        yield 'a class that refuses what the pattern writes' => ['pattern' => '/^[^@,;]+$/', 'alphabet' => $letters];
        yield 'a word the rule forbids' => ['pattern' => '/^(?!.*admin)[a-z]{3,}$/', 'alphabet' => [...$letters, 'd', 'm', 'i', 'n']];
    }

    /**
     * A rule that takes every character but a few has those few as its
     * near misses: a character outside each class, character type and
     * property of the pattern is tried first, then the control characters
     * and, without "u", a high byte. Oracle: the engine answers 0 for the
     * near miss, not false with an error, and under "u" it is UTF-8; the
     * character named changed back to "a" gives a string it matches.
     */
    #[Test]
    #[DataProvider('provideRulesThatRefuseAFewCharacters')]
    public function test_a_rule_that_refuses_a_few_characters_has_them_as_near_misses(string $pattern, string $refused): void
    {
        $this->requiresCompile($pattern);
        $unicode = str_ends_with($pattern, 'u');
        $this->assertSame([1, 0], [preg_match($pattern, 'a b'), preg_match($pattern, 'a'.$refused.'b')], 'The engine refuses the character named, and it alone.');

        for ($seed = 1; $seed <= 10; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);

            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s.', $seed, bin2hex($nearMiss)));
            $this->assertSame(\PREG_NO_ERROR, preg_last_error(), \sprintf('Seed %d drew %s.', $seed, bin2hex($nearMiss)));
            if ($unicode) {
                $this->assertTrue(mb_check_encoding($nearMiss, 'UTF-8'), \sprintf('Seed %d drew %s.', $seed, bin2hex($nearMiss)));
            }
            $this->assertTrue(self::isOneEditFromAMatch($pattern, $nearMiss, ['a', ' '], $unicode), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, bin2hex($nearMiss)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, refused: string}>
     */
    public static function provideRulesThatRefuseAFewCharacters(): iterable
    {
        yield 'ASCII alone' => ['pattern' => '/^[\x00-\x7F]*$/', 'refused' => "\xC3"];
        yield 'no null byte' => ['pattern' => '/^[^\x00]*$/', 'refused' => "\x00"];
        yield 'printable ASCII and a line break' => ['pattern' => '/^[\x20-\x7E\n]*$/', 'refused' => "\t"];
        yield 'no delete character' => ['pattern' => '/^[^\x7f]*$/', 'refused' => "\x7f"];
        yield 'no high byte' => ['pattern' => '/^[^\x80-\xff]*$/', 'refused' => "\x80"];
        yield 'what prints and white space' => ['pattern' => '/^[[:print:]\s]*$/', 'refused' => "\x00"];
        yield 'no control character named by its letter' => ['pattern' => '/^[^\cA]*$/', 'refused' => "\x01"];
        yield 'no format character' => ['pattern' => '/^\P{Cf}*$/u', 'refused' => "\u{200B}"];
        yield 'no no-break space' => ['pattern' => '/^[^\x{00A0}]*$/u', 'refused' => "\u{A0}"];
        yield 'letters, numbers, punctuation, separators, symbols' => ['pattern' => '/^[\p{L}\p{N}\p{P}\p{Z}\p{S}\n]*$/u', 'refused' => "\t"];
        yield 'no character of a script' => ['pattern' => '/^[^\p{Han}]*$/u', 'refused' => '中'];
        yield 'no emoji named by its code point' => ['pattern' => '/^[^\x{1F600}]*$/u', 'refused' => "\u{1F600}"];
        yield 'a type with a few characters outside' => ['pattern' => '/^\N*$/', 'refused' => "\n"];
        yield 'more characters than are asked of the engine' => ['pattern' => '/^[^<>&"=\/{}()\[\];:,!?#%*+|~^$@`.]*$/', 'refused' => '<'];
    }

    /**
     * A string the engine gave up checking is not said to match, and
     * sixteen of them end the search: each cost what the engine's limit
     * lets it. Oracle: the interpreter gives up on a run of "a" with
     * another character after it, where an edit in the middle or at the
     * end of a sample puts one, and matches the run after the character.
     */
    #[Test]
    public function test_the_edits_the_engine_gave_up_on_are_told(): void
    {
        $this->assertFalse(@preg_match('/(*NO_JIT)(?:a+)+$/', str_repeat('a', 40).'!'));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        $this->assertSame(1, preg_match('/(*NO_JIT)(?:a+)+$/', '!'.str_repeat('a', 40)));

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss('/(?:a+)+$/', 40, 40);
            $this->fail('A near miss was given.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No near miss of /(?:a+)+$/ was found: the engine gave up checking 16 of the strings holding 40 bytes that were tried (Backtrack limit exhausted).', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * The strings the engine gave up on are counted beside the ones it
     * matches, when they are fewer than end the search: the message says
     * both. Oracle: the engine matches a run of "a", gives up on the run
     * with a delete character after it, and matches the two with any
     * other character among them.
     */
    #[Test]
    public function test_the_edits_the_engine_gave_up_on_are_counted_beside_the_ones_it_matches(): void
    {
        $pattern = '/^(?:a*|[\s\S]*[^a\x7f][\s\S]*|[\s\S]*\x7f[\s\S]+|(?:a+)+\x7fb)$/';
        $run = str_repeat('a', 29);
        $this->assertSame([1, 1, 1], [preg_match($pattern, $run.'a'), preg_match($pattern, $run.'!'), preg_match($pattern, "\x7f".$run)]);
        $this->assertFalse(@preg_match($pattern, $run."\x7f"));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 30, 30);
            self::fail('A string was given as a near miss of a pattern that refuses none of the strings tried.');
        } catch (SampleGenerationException $e) {
            $this->assertSame('No near miss of '.$pattern.' was found: the engine gave up checking 2 of the strings holding 30 bytes that were tried (Backtrack limit exhausted), and matches the others.', $e->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $e->errorCode);
        }
    }

    /**
     * The shortest length a pattern is planned to hold may be one no
     * sample has, as none for a lookahead that asks for two characters:
     * the other samples are edited. Oracle: the pattern matches any two
     * characters or more, so a near miss holds one; the seeds are those
     * whose first sample holds three, no edit of which is refused.
     */
    #[Test]
    public function test_a_shortest_length_no_sample_holds_leaves_the_others_to_edit(): void
    {
        $pattern = '/^(?=..).*$/s';
        $this->assertSame([0, 0, 1, 1], [preg_match($pattern, ''), preg_match($pattern, 'a'), preg_match($pattern, "a\n"), preg_match($pattern, 'abc')]);

        foreach ([4, 6, 7, 11] as $seed) {
            $this->assertSame(3, \strlen((new SampleGenerator(seed: $seed))->generate($pattern)), \sprintf('Seed %d.', $seed));

            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);
            $this->assertSame(1, \strlen($nearMiss), \sprintf('Seed %d drew %s.', $seed, bin2hex($nearMiss)));
            $this->assertSame(0, preg_match($pattern, $nearMiss));
        }
    }

    /**
     * A later sample that cannot be drawn ends the search with the
     * samples it had: here every string tried matches. The first branch
     * matches nothing and the engine gives up checking what is drawn for
     * it, which ends the draw of a sample: the seeds are those whose first
     * sample is drawn from the other branch. Oracle: the interpreter
     * gives up on the text of the first branch, and matches any other.
     */
    #[Test]
    public function test_a_later_sample_that_cannot_be_drawn_ends_the_search(): void
    {
        $pattern = '/^(?:(?=(?:a+)+b)a{30}c|[\s\S]*)$/';
        $this->assertSame([1, 1], [preg_match($pattern, ''), preg_match($pattern, "b\n!")]);
        $this->assertFalse(@preg_match('/(*NO_JIT)^(?:(?=(?:a+)+b)a{30}c|[\s\S]*)$/', str_repeat('a', 30).'c'));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        foreach ([1, 5, 7, 8, 10] as $seed) {
            try {
                (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);
                self::fail('A string was given as a near miss of a pattern that matches every string tried.');
            } catch (SampleGenerationException $e) {
                $this->assertSame('No near miss of '.$pattern.' was found: it matches every string that was tried.', $e->getMessage(), \sprintf('Seed %d.', $seed));
            }
        }
    }

    /**
     * The shortest match of a quoted string is two quotes, and one quote
     * alone is one edit away: the near miss is never the empty string,
     * two edits away. Oracle: the engine matches the two quotes and
     * refuses one, and the empty string is no edit of a match.
     */
    #[Test]
    public function test_a_near_miss_is_one_edit_from_the_shortest_match_too(): void
    {
        $pattern = "/'([^']*(?:''[^']*)*)'/";
        $this->assertSame([1, 0, 0], [preg_match($pattern, "''"), preg_match($pattern, "'"), preg_match($pattern, '')]);
        $this->assertFalse(self::isOneEditFromAMatch($pattern, '', ['a'], false), 'One character added to the empty string is no match.');

        foreach ([4, 40, ...range(1, 30)] as $seed) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);

            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s.', $seed, var_export($nearMiss, true)));
            $this->assertTrue(self::isOneEditFromAMatch($pattern, $nearMiss, ['a', "'"], false), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, var_export($nearMiss, true)));
        }
    }

    /**
     * A near miss of a long exact length is found for every seed, as one
     * of a short one is: one character of the sample changed for one the
     * pattern refuses. Oracle: the character that is none of the
     * pattern's, changed back to "a", gives a string the engine matches.
     */
    #[Test]
    #[DataProvider('provideLongExactLengths')]
    public function test_a_near_miss_of_a_long_exact_length_is_found_for_every_seed(string $pattern, int $length): void
    {
        for ($seed = 1; $seed <= 20; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern, $length, $length);

            $this->assertSame($length, \strlen($nearMiss), \sprintf('Seed %d.', $seed));
            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d, %d characters.', $seed, $length));
            $this->assertSame(1, preg_match($pattern, (string) preg_replace('/[^a-z]/', 'a', $nearMiss, 1)), \sprintf('Seed %d, %d characters: more than one edit from a match.', $seed, $length));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int}>
     */
    public static function provideLongExactLengths(): iterable
    {
        foreach ([128, 512, 2048] as $length) {
            yield 'a class repeated '.$length.' times' => ['pattern' => '/^[a-z]{'.$length.'}$/', 'length' => $length];
            yield 'a letter repeated, at '.$length => ['pattern' => '/^a+$/', 'length' => $length];
        }
    }

    /**
     * Oracle: "/^.{0,5}$/s" matches every string of five characters or
     * fewer, so the one string it refuses near a match holds six: a
     * sample of five with a character added. "/^.{2,}$/s" refuses one
     * character alone, a sample of two with one removed.
     */
    #[Test]
    public function test_the_shortest_and_the_longest_samples_are_edited(): void
    {
        $this->assertSame([1, 0], [preg_match('/^.{0,5}$/s', "ab\n !"), preg_match('/^.{0,5}$/s', 'abcdef')]);
        $this->assertSame([1, 0], [preg_match('/^.{2,}$/s', "a\n"), preg_match('/^.{2,}$/s', 'a')]);

        for ($seed = 1; $seed <= 20; $seed++) {
            $this->assertSame(6, \strlen((new SampleGenerator(seed: $seed))->generateNearMiss('/^.{0,5}$/s')), \sprintf('Seed %d.', $seed));
            $this->assertSame(1, \strlen((new SampleGenerator(seed: $seed))->generateNearMiss('/^.{2,}$/s')), \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * A near miss of an exact length is a sample of that length with one
     * character changed for one the pattern refuses, however long the
     * sample: the character put in is none of the sample's own. Oracle:
     * the one character that is no word character, changed back to a
     * letter, gives a string the engine matches.
     */
    #[Test]
    public function test_a_near_miss_of_a_long_exact_length_is_one_edit_from_a_match(): void
    {
        foreach ([64, 1000, 4000] as $length) {
            for ($seed = 1; $seed <= 40; $seed++) {
                $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^\w+$/', $length, $length);

                $this->assertSame($length, \strlen($nearMiss), \sprintf('Seed %d.', $seed));
                $this->assertSame(0, preg_match('/^\w+$/', $nearMiss), \sprintf('Seed %d, %d characters.', $seed, $length));
                $this->assertSame(1, preg_match('/^\w+$/', (string) preg_replace('/\W/', 'a', $nearMiss, 1)), \sprintf('Seed %d, %d characters: more than one edit from a match.', $seed, $length));
            }
        }
    }

    /**
     * Oracle: "/^[a-z]{3,8}$/" refuses "ab1de", five characters.
     */
    #[Test]
    public function test_a_near_miss_holds_the_length_asked_for(): void
    {
        $this->assertSame(0, preg_match('/^[a-z]{3,8}$/', 'ab1de'));

        foreach ([[5, 5], [3, 3], [8, 8], [9, 9], [2, 2], [0, 4], [6, null]] as [$min, $max]) {
            for ($seed = 1; $seed <= 8; $seed++) {
                $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^[a-z]{3,8}$/', $min, $max);

                $this->assertSame(0, preg_match('/^[a-z]{3,8}$/', $nearMiss), var_export($nearMiss, true));
                $this->assertGreaterThanOrEqual($min, \strlen($nearMiss), var_export($nearMiss, true));
                $this->assertLessThanOrEqual($max ?? \PHP_INT_MAX, \strlen($nearMiss), var_export($nearMiss, true));
                $this->assertTrue(self::isOneEditFromAMatch('/^[a-z]{3,8}$/', $nearMiss, ['a', 'm', 'z'], false), var_export($nearMiss, true));
            }
        }
    }

    /**
     * Under "u" a near miss is counted in characters, and stays UTF-8.
     */
    #[Test]
    public function test_a_near_miss_under_u_is_counted_in_characters(): void
    {
        for ($seed = 1; $seed <= 8; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^[é-ü]{4}$/u', 4, 4);

            $this->assertSame(1, preg_match('//u', $nearMiss), 'Valid UTF-8.');
            $this->assertSame(0, preg_match('/^[é-ü]{4}$/u', $nearMiss));
            $this->assertSame(4, mb_strlen($nearMiss, 'UTF-8'));
        }
    }

    /**
     * Oracle: each pattern matches the empty string and a string of any
     * characters, a newline and a NUL among them: no string is refused,
     * and none is a near miss.
     */
    #[Test]
    #[DataProvider('providePatternsThatMatchEveryString')]
    public function test_a_pattern_that_matches_every_string_has_no_near_miss(string $pattern, int $min, ?int $max): void
    {
        $this->assertSame(1, preg_match($pattern, ''));
        $this->assertSame(1, preg_match($pattern, "a\n\x00é"));

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss($pattern, $min, $max);
            $this->fail('A near miss was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString('it matches every string', $exception->getMessage());
            $this->assertStringStartsWith('No near miss of '.$pattern.' was found', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
            $this->assertSame('regex.generate.noNearMiss', $exception->errorCode->value);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, min: int, max: int|null}>
     */
    public static function providePatternsThatMatchEveryString(): iterable
    {
        yield 'any text' => ['pattern' => '/.*/s', 'min' => 0, 'max' => null];
        yield 'any text, anchored' => ['pattern' => '/\A.*\z/s', 'min' => 0, 'max' => null];
        yield 'the empty pattern' => ['pattern' => '//', 'min' => 0, 'max' => null];
        yield 'an optional character, no anchor' => ['pattern' => '/a?/', 'min' => 0, 'max' => null];
        yield 'any text of a length' => ['pattern' => '/.*/s', 'min' => 3, 'max' => 5];
    }

    /**
     * Oracle: "/^a?$/" matches the empty string, the only one that holds
     * no character: within that length nothing is refused. One character
     * that is not "a" is refused.
     */
    #[Test]
    public function test_no_near_miss_within_a_length_where_every_string_matches(): void
    {
        $this->assertSame(1, preg_match('/^a?$/', ''));
        $this->assertSame(0, preg_match('/^a?$/', 'b'));

        $nearMiss = (new SampleGenerator(seed: 1))->generateNearMiss('/^a?$/', 1, 1);
        $this->assertSame(1, \strlen($nearMiss));
        $this->assertSame(0, preg_match('/^a?$/', $nearMiss));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No near miss of /^a?$/ was found: it matches every string holding 0 bytes that was tried.');

        (new SampleGenerator(seed: 1))->generateNearMiss('/^a?$/', 0, 0);
    }

    /**
     * A rule that forbids a word refuses no single edit of a sample that
     * holds none of it: the near miss is the word itself, put in a sample,
     * and the string it is one edit away from holds the word less one
     * character. Oracle: "/^(?!.*zz).*$/s" refuses "azzb" and matches
     * "azb".
     */
    #[Test]
    public function test_a_rule_that_forbids_a_word_has_the_word_one_edit_from_a_match(): void
    {
        $this->assertSame(0, preg_match('/^(?!.*zz).*$/s', 'azzb'));
        $this->assertSame(1, preg_match('/^(?!.*zz).*$/s', 'azb'));

        for ($seed = 1; $seed <= 10; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^(?!.*zz).*$/s');

            $this->assertSame(0, preg_match('/^(?!.*zz).*$/s', $nearMiss), var_export($nearMiss, true));
            $this->assertStringContainsString('zz', $nearMiss);
            $this->assertTrue(self::isOneEditFromAMatch('/^(?!.*zz).*$/s', $nearMiss, ['a', 'z'], false), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, var_export($nearMiss, true)));
            $this->assertSame($nearMiss, (new SampleGenerator(seed: $seed))->generateNearMiss('/^(?!.*zz).*$/s'));

            $bounded = (new SampleGenerator(seed: $seed))->generateNearMiss('/^(?!.*zz).*$/s', 6, 6);
            $this->assertSame(6, \strlen($bounded), var_export($bounded, true));
            $this->assertSame(0, preg_match('/^(?!.*zz).*$/s', $bounded), var_export($bounded, true));
            $this->assertTrue(self::isOneEditFromAMatch('/^(?!.*zz).*$/s', $bounded, ['a', 'z'], false), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, var_export($bounded, true)));
        }
    }

    /**
     * A near miss is made of characters that print where one of them is
     * refused: a line break is put in a sample only once the edits that
     * print were all matched, as for a pattern that refuses nothing else.
     * Oracle: "/^.{3}$/" matches any three characters but a line break.
     */
    #[Test]
    public function test_a_line_break_is_the_last_character_tried(): void
    {
        $this->assertSame(1, preg_match('/^.{3}$/', 'a!Z'));
        $this->assertSame(0, preg_match('/^.{3}$/', "a\nZ"));

        for ($seed = 1; $seed <= 40; $seed++) {
            $printable = (new SampleGenerator(seed: $seed))->generateNearMiss('/^[a-z]{3}-\d{4}$/');
            $this->assertStringNotContainsString("\n", $printable, \sprintf('Seed %d.', $seed));
            $this->assertSame(0, preg_match('/^[a-z]{3}-\d{4}$/', $printable));
        }

        for ($seed = 1; $seed <= 5; $seed++) {
            $broken = (new SampleGenerator(seed: $seed))->generateNearMiss('/^.{3}$/', 3, 3);
            $this->assertSame(0, preg_match('/^.{3}$/', $broken), var_export($broken, true));
            $this->assertStringContainsString("\n", $broken);
            $this->assertSame(3, \strlen($broken));
        }
    }

    /**
     * A pattern with no sample has no near miss: the failure is
     * generate()'s own.
     */
    #[Test]
    public function test_a_pattern_with_no_sample_has_no_near_miss(): void
    {
        $this->assertSame(0, preg_match('/a^b/', 'ab'));

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss('/a^b/', 2, 2);
            $this->fail('A near miss was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString('No sample matching /a^b/ was found', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No sample matching /a^b/ was found');

        (new SampleGenerator(seed: 1))->generateNearMiss('/a^b/');
    }

    /**
     * A near miss is a string the engine refuses: of a pattern the running
     * engine does not compile, nothing tells what is refused. Oracle: from
     * 10.45 PCRE2 refuses the pattern as too large, and the library reads
     * it.
     */
    #[Test]
    public function test_a_pattern_the_engine_does_not_compile_has_no_near_miss(): void
    {
        $pattern = self::tooLargeForTheEngine();
        $this->requiresPcre2('10.45', $pattern);
        $this->assertFalse(@preg_match($pattern, ''));

        $draws = [
            static fn (SampleGenerator $generator): string => $generator->generateNearMiss($pattern),
            static fn (SampleGenerator $generator): array => $generator->generateNearMisses($pattern, 2),
        ];
        foreach ($draws as $draw) {
            try {
                $draw(new SampleGenerator(seed: 1));
                $this->fail('A near miss was drawn.');
            } catch (SampleGenerationException $exception) {
                $this->assertStringContainsString('does not compile it, and nothing else tells what it refuses.', $exception->getMessage());
                // The code of a pattern PHP refuses to compile, as validate() gives it.
                $this->assertSame(ErrorCode::PcreRuntime, $exception->errorCode);
            }
        }
    }

    /**
     * The most may be any number, the largest an integer holds included:
     * past the longest sample it is that sample's length, and named so.
     */
    #[Test]
    public function test_the_most_of_a_near_miss_may_be_any_number(): void
    {
        $generator = new SampleGenerator(seed: 1);

        $nearMiss = $generator->generateNearMiss('/^a+$/', 2, \PHP_INT_MAX);
        $this->assertSame(0, preg_match('/^a+$/', $nearMiss));
        $this->assertGreaterThanOrEqual(2, \strlen($nearMiss));

        try {
            $generator->generateNearMiss('/^abc$/', 10, \PHP_INT_MAX);
            $this->fail('No string of ten bytes or more is one edit away from "abc".');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No near miss of /^abc$/ holding 10 to 1048576 bytes was found: it is one edit away from a sample, and no sample holding 9 to 1048577 bytes was found.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * Oracle: "/^abc$/" matches three characters and no other number of
     * them, so a string one edit away holds two to four: none holds ten,
     * and no other string of ten characters is given in its place.
     */
    #[Test]
    public function test_a_length_no_edit_of_a_sample_holds_has_no_near_miss(): void
    {
        $this->assertSame(1, preg_match('/^abc$/', 'abc'));
        $this->assertSame(0, preg_match('/^abc$/', 'abcabcabca'));

        foreach ([2, 3, 4] as $length) {
            $nearMiss = (new SampleGenerator(seed: 1))->generateNearMiss('/^abc$/', $length, $length);
            $this->assertSame($length, \strlen($nearMiss));
            $this->assertSame(0, preg_match('/^abc$/', $nearMiss));
        }

        foreach ([[10, 10, '10 bytes', '9 to 11 bytes'], [5, null, '5 bytes or more', '4 bytes or more'], [0, 1, '0 to 1 byte', '0 to 2 bytes']] as [$min, $max, $asked, $around]) {
            try {
                (new SampleGenerator(seed: 1))->generateNearMiss('/^abc$/', $min, $max);
                $this->fail('A string that is no near miss was given.');
            } catch (SampleGenerationException $exception) {
                $this->assertSame(\sprintf('No near miss of /^abc$/ holding %s was found: it is one edit away from a sample, and no sample holding %s was found.', $asked, $around), $exception->getMessage());
                $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
            }
        }
    }

    /**
     * Without "u" the pattern reads bytes, and an edit is of one byte: it
     * may cut a character of several bytes in two. Oracle: one edit of a
     * byte of the near miss gives the five bytes the engine matches.
     */
    #[Test]
    public function test_without_u_an_edit_is_of_one_byte(): void
    {
        $cut = 0;
        for ($seed = 1; $seed <= 30; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^café$/');

            $this->assertSame(0, preg_match('/^café$/', $nearMiss));
            $this->assertTrue(self::isOneEditFromAMatch('/^café$/', $nearMiss, ['c', 'a', 'f', "\xc3", "\xa9"], false), bin2hex($nearMiss));
            $cut += mb_check_encoding($nearMiss, 'UTF-8') ? 0 : 1;

            $this->assertTrue(mb_check_encoding((new SampleGenerator(seed: $seed))->generateNearMiss('/^café$/u'), 'UTF-8'), 'Under "u" a near miss is UTF-8.');
        }

        $this->assertGreaterThan(0, $cut);
    }

    #[Test]
    public function test_wrong_bounds_are_the_callers_mistake(): void
    {
        $draws = [
            static fn (SampleGenerator $generator): string => $generator->generateNearMiss('/a+/', 3, 1),
            static fn (SampleGenerator $generator): array => $generator->generateNearMisses('/a+/', 2, 3, 1),
        ];
        foreach ($draws as $draw) {
            try {
                $draw(new SampleGenerator());
                $this->fail('Wrong bounds were taken.');
            } catch (SampleGenerationException $exception) {
                $this->assertSame('The most a near miss of /a+/ holds cannot be below the fewest: 3 to 1 was asked for.', $exception->getMessage());
                $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
            }
        }
    }

    /**
     * @param list<string> $alphabet characters an edit may put back, beside those of the near misses
     */
    #[Test]
    #[DataProvider('provideNearMissCounts')]
    public function test_the_near_misses_are_as_many_as_asked_and_no_two_alike(string $pattern, int $count, array $alphabet): void
    {
        $nearMisses = (new SampleGenerator(seed: 11))->generateNearMisses($pattern, $count);

        $this->assertCount($count, $nearMisses);
        $this->assertSame(range(0, $count - 1), array_keys($nearMisses), 'A list.');
        $this->assertCount($count, array_unique($nearMisses));
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(0, preg_match($pattern, $nearMiss), var_export($nearMiss, true));
            $this->assertTrue(self::isOneEditFromAMatch($pattern, $nearMiss, $alphabet, false), var_export($nearMiss, true));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count: int, alphabet: list<string>}>
     */
    public static function provideNearMissCounts(): iterable
    {
        $digits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        yield 'one' => ['pattern' => '/^\d{4}$/', 'count' => 1, 'alphabet' => $digits];
        yield 'a data set' => ['pattern' => '/^[A-Z]{3}-\d{4}$/', 'count' => 30, 'alphabet' => [...$digits, 'A', 'M', 'Z', '-']];
        yield 'of a pattern with one sample' => ['pattern' => '/^abc$/', 'count' => 12, 'alphabet' => ['a', 'b', 'c']];
        yield 'digits alone, which are numbers as keys' => ['pattern' => '/^\d{5}$/', 'count' => 40, 'alphabet' => $digits];
    }

    /**
     * The first is the near miss generateNearMiss() draws for the seed,
     * and the others go on from it: the same seed draws the same list.
     */
    #[Test]
    public function test_a_seed_draws_the_same_near_misses(): void
    {
        $generator = new SampleGenerator(seed: 5);
        $nearMisses = $generator->generateNearMisses('/^[a-z]{3}-\d{2}$/', 10);

        $this->assertSame($nearMisses, $generator->generateNearMisses('/^[a-z]{3}-\d{2}$/', 10));
        $this->assertSame($nearMisses, (new SampleGenerator(seed: 5))->generateNearMisses('/^[a-z]{3}-\d{2}$/', 10));
        $this->assertSame($nearMisses[0], (new SampleGenerator(seed: 5))->generateNearMiss('/^[a-z]{3}-\d{2}$/'));
        $this->assertSame(\array_slice($nearMisses, 0, 4), (new SampleGenerator(seed: 5))->generateNearMisses('/^[a-z]{3}-\d{2}$/', 4), 'A shorter list is the start of a longer one.');
        $this->assertNotSame($nearMisses, (new SampleGenerator(seed: 6))->generateNearMisses('/^[a-z]{3}-\d{2}$/', 10));

        // Seeds next to one another draw other strings, not the same ones in another order.
        $sets = [];
        foreach ([0, 1, 2, 3] as $seed) {
            $drawn = (new SampleGenerator(seed: $seed))->generateNearMisses('/^[a-z]{3}-\d{2}$/', 4);
            sort($drawn);
            $sets[] = implode("\n", $drawn);
        }
        $this->assertCount(4, array_unique($sets));
    }

    #[Test]
    public function test_the_near_misses_hold_the_length_asked_for(): void
    {
        $nearMisses = (new SampleGenerator(seed: 2))->generateNearMisses('/^[a-z]{3,8}$/', 12, minLength: 8, maxLength: 9);

        $this->assertCount(12, array_unique($nearMisses));
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(0, preg_match('/^[a-z]{3,8}$/', $nearMiss), var_export($nearMiss, true));
            $this->assertContains(\strlen($nearMiss), [8, 9]);
        }
    }

    /**
     * Oracle: "/^[ab]?$/" matches the empty string, "a", "b" and each of
     * them before a line break: of the strings of one character at most,
     * it refuses those of one character that is neither. The edits put in
     * a handful of characters, so a handful of near misses are found, and
     * the search ends whatever the count.
     */
    #[Test]
    public function test_fewer_near_misses_than_asked_for_says_how_many_were_found(): void
    {
        $this->assertSame([1, 1, 1, 0, 0], [preg_match('/^[ab]?$/', ''), preg_match('/^[ab]?$/', 'a'), preg_match('/^[ab]?$/', "\n"), preg_match('/^[ab]?$/', '!'), preg_match('/^[ab]?$/', 'c')]);

        foreach ([400, 100000, \PHP_INT_MAX] as $count) {
            try {
                (new SampleGenerator(seed: 1))->generateNearMisses('/^[ab]?$/', $count, 0, 1);
                $this->fail('That many near misses were drawn.');
            } catch (SampleGenerationException $exception) {
                $this->assertMatchesRegularExpression('{^Only [2-9] different near misses of /\^\[ab\]\?\$/ were found, '.$count.' were asked for\.$}', $exception->getMessage());
                $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);
                $this->assertSame('regex.generate.tooFew', $exception->errorCode->value);
            }
        }
    }

    /**
     * A later near miss that cannot be drawn ends the list with those
     * found, and the message counts them. The second branch holds more
     * than half the longest sample and matches nothing, so two draws of
     * it in a row are all a sample may take: the seed is one whose third
     * sample ends so.
     */
    #[Test]
    public function test_a_later_near_miss_that_cannot_be_drawn_ends_the_list(): void
    {
        $pattern = '/^(?:(?:a{60000}){10}|(?:b{60000}){10}(*FAIL))$/';
        $this->assertSame([1, 0], [preg_match($pattern, str_repeat('a', 600000)), preg_match($pattern, str_repeat('b', 600000))]);

        try {
            (new SampleGenerator(seed: 2))->generateNearMisses($pattern, 6);
            self::fail('Six near misses were given where the third sample could not be drawn.');
        } catch (SampleGenerationException $e) {
            $this->assertSame('Only 2 different near misses of '.$pattern.' were found, 6 were asked for.', $e->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $e->errorCode);
        }
    }

    /**
     * A pattern with no near miss says so, however many are asked for.
     */
    #[Test]
    public function test_no_near_miss_at_all_is_not_too_few(): void
    {
        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('No near miss of /.*/s was found: it matches every string that was tried.');

        (new SampleGenerator(seed: 1))->generateNearMisses('/.*/s', 3);
    }

    /**
     * No near miss is asked for with a count of none; a negative count is
     * the caller's mistake, as a negative length is. The pattern and the
     * bounds are judged first, whatever the count.
     */
    #[Test]
    public function test_the_count_of_near_misses_is_none_or_more(): void
    {
        $this->assertSame([], (new SampleGenerator())->generateNearMisses('/^a+$/', 0));

        try {
            (new SampleGenerator())->generateNearMisses('/^a+$/', -4);
            $this->fail('A negative count was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('The count of near misses of /^a+$/ cannot be negative: -4 was asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateInvalidCount, $exception->errorCode);
        }

        try {
            (new SampleGenerator())->generateNearMisses('/^a+$/', 0, minLength: 4, maxLength: 2);
            $this->fail('Wrong bounds were taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
        }

        $this->expectException(ParserException::class);

        (new SampleGenerator())->generateNearMisses('/(/', 0);
    }

    /**
     * Whether one edit of the string, a character removed, added, changed
     * or swapped with its neighbour, gives a string the pattern matches.
     *
     * @param list<string> $alphabet
     */
    private static function isOneEditFromAMatch(string $pattern, string $text, array $alphabet, bool $unicode): bool
    {
        $characters = $unicode ? mb_str_split($text, 1, 'UTF-8') : ('' === $text ? [] : str_split($text));
        $alphabet = array_values(array_unique([...$alphabet, ...$characters, "\n"]));
        $count = \count($characters);
        $candidates = [];
        for ($index = 0; $index <= $count; $index++) {
            foreach ($alphabet as $character) {
                $candidates[] = [...\array_slice($characters, 0, $index), $character, ...\array_slice($characters, $index)];
                if ($index < $count) {
                    $candidates[] = [...\array_slice($characters, 0, $index), $character, ...\array_slice($characters, $index + 1)];
                }
            }
            if ($index < $count) {
                $candidates[] = [...\array_slice($characters, 0, $index), ...\array_slice($characters, $index + 1)];
            }
            if ($index + 1 < $count) {
                $candidates[] = [...\array_slice($characters, 0, $index), $characters[$index + 1], $characters[$index], ...\array_slice($characters, $index + 2)];
            }
        }

        foreach ($candidates as $candidate) {
            if (1 === preg_match($pattern, implode('', $candidate))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Too large for PCRE2 from 10.45, judged valid by the library.
     */
    private static function tooLargeForTheEngine(): string
    {
        return '/(?:a[\\x{100}-\\x{10FFFF}\\pL]{0}){1900}/u';
    }
}
