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
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A near miss is a string the pattern refuses, one edit away from a string
 * it matches: a character removed, added or changed, or two neighbours
 * swapped. It is what a negative test case is made of: close enough to a
 * match that only the rule under test refuses it.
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
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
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
        $this->expectExceptionMessageIsOrContains('No near miss of /^a?$/ was found: it matches every string');

        (new SampleGenerator(seed: 1))->generateNearMiss('/^a?$/', 0, 0);
    }

    /**
     * Oracle: "/^(?!.*zz).*$/s" refuses a string that holds "zz" and no
     * other, and "z" is no character its samples hold: no single edit of
     * a sample is refused. A string of the pattern's own characters that
     * the engine refuses is given then.
     */
    #[Test]
    public function test_a_refused_string_of_the_patterns_characters_where_no_edit_is_refused(): void
    {
        $this->assertSame(0, preg_match('/^(?!.*zz).*$/s', 'azzb'));
        $this->assertSame(1, preg_match('/^(?!.*zz).*$/s', 'azb'));

        for ($seed = 1; $seed <= 10; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^(?!.*zz).*$/s');

            $this->assertSame(0, preg_match('/^(?!.*zz).*$/s', $nearMiss), var_export($nearMiss, true));
            $this->assertStringContainsString('zz', $nearMiss);
            $this->assertSame($nearMiss, (new SampleGenerator(seed: $seed))->generateNearMiss('/^(?!.*zz).*$/s'));
        }

        $bounded = (new SampleGenerator(seed: 1))->generateNearMiss('/^(?!.*zz).*$/s', 6, 6);
        $this->assertSame(6, \strlen($bounded));
        $this->assertStringContainsString('zz', $bounded);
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

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('does not compile it, and nothing else tells what it refuses.');

        (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
    }

    /**
     * Oracle: "/^abc$/" matches three characters and no other number of
     * them, so no edit of its sample holds ten: a string of ten characters
     * that the engine refuses is given in its place.
     */
    #[Test]
    public function test_a_length_no_edit_of_a_sample_holds_gives_a_refused_string_of_that_length(): void
    {
        $this->assertSame(1, preg_match('/^abc$/', 'abc'));
        $this->assertSame(0, preg_match('/^abc$/', 'abcabcabca'));

        for ($seed = 1; $seed <= 5; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss('/^abc$/', 10, 10);

            $this->assertSame(10, \strlen($nearMiss), var_export($nearMiss, true));
            $this->assertSame(0, preg_match('/^abc$/', $nearMiss));
            $this->assertSame($nearMiss, (new SampleGenerator(seed: $seed))->generateNearMiss('/^abc$/', 10, 10));
        }
    }

    #[Test]
    public function test_wrong_bounds_are_the_callers_mistake(): void
    {
        try {
            (new SampleGenerator())->generateNearMiss('/a+/', 3, 1);
            $this->fail('Wrong bounds were taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
        }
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
