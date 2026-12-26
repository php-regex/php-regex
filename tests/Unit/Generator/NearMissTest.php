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
use PHPRegex\Tests\Support\ProcessPipes;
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
     * @param string|null  $matched  a subject the engine matches, for a pattern some engines answer with an internal error
     */
    #[Test]
    #[DataProvider('provideNearMisses')]
    public function test_a_near_miss_is_refused_one_edit_from_a_match(string $pattern, array $alphabet, ?string $matched = null): void
    {
        $this->requiresCompile($pattern);
        if (null !== $matched && false === @preg_match($pattern, $matched) && \PREG_INTERNAL_ERROR === preg_last_error()) {
            // A match whose start a "\K" moved past its end may be answered
            // with an internal error, as the PHP 8.6 linked to Ubuntu 26.04's
            // PCRE2 10.46 answers it: no string can be checked there, and the
            // generator says so.
            $this->expectException(SampleGenerationException::class);
            $this->expectExceptionMessageIsOrContains('the engine gave up checking');

            (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
        }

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
     * @return iterable<string, array{pattern: string, alphabet: list<string>, matched?: string}>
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
        yield 'the start of the match moved past its end' => ['pattern' => '/(?(DEFINE)(?<sneaky>b\K))a(?=(?&sneaky))/', 'alphabet' => $letters, 'matched' => 'ab'];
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
     * Where no length is asked, an edit is searched as a sample past its
     * first two draws is: at its first start under the caller's limits,
     * then at every other start under a share of 1,048,576 backtracking
     * steps. A search that reads the string again from each start costs
     * the square of its length, and the edits of a sample of a few
     * thousand bytes took seconds each, those of a million bytes minutes.
     * Oracle: the interpreter refuses a run of "a" with another character
     * after it, and gives up on it within the share of a start.
     */
    #[Test]
    public function test_an_edit_is_searched_under_a_share_of_the_steps_where_no_length_is_asked(): void
    {
        $pattern = '/(a{1,100})\1{1,100}$/';
        $run = str_repeat('a', 3000).'!';
        $this->assertSame(0, preg_match('/(*NO_JIT)(a{1,100})\1{1,100}$/', $run));
        $this->assertFalse(@preg_match('/(*NO_JIT)(*LIMIT_MATCH=349)(a{1,100})\1{1,100}$/', $run));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss($pattern);
            $this->fail('A near miss was given.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No near miss of /(a{1,100})\1{1,100}$/ was found: the engine gave up checking 16 of the strings that were tried (Backtrack limit exhausted).', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * The engine does not count the characters one step reads: each start
     * of an edit of a sample of a hundred thousand "a" reads up to 65,535
     * of them within two steps. Where no length is asked, the bytes the
     * other starts of the edits may read are counted, and an edit past a
     * gigabyte of them is given up on. Oracle: the interpreter refuses
     * the run past its first start within two steps of each start.
     */
    #[Test]
    public function test_an_edit_whose_other_starts_may_read_too_much_is_given_up_on(): void
    {
        $this->assertSame(0, @preg_match('/(*NO_JIT)(*LIMIT_MATCH=2)(?:a{100}){1000}/', str_repeat('a', 99999), $matches, 0, 1));
        $this->assertSame(\PREG_NO_ERROR, preg_last_error());

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss('/(?:a{100}){1000}/');
            $this->fail('A near miss was given.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No near miss of /(?:a{100}){1000}/ was found: the search of the other starts of 16 of the strings that were tried would read more than 1073741824 bytes.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * A backtrack limit set lower than the share of each string leaves the
     * other starts under the caller's limits, and their bytes are counted
     * all the same: the limit does not bound them, as the engine counts
     * none of the characters "a{100}" reads. Oracle: under a backtrack
     * limit of 2, the interpreter matches the sample of a hundred thousand
     * "a", and refuses one fewer from its 34,000th byte without an error,
     * each of the 465 starts it tries there reading some 65,000 of them.
     */
    #[Test]
    public function test_an_edit_whose_other_starts_may_read_too_much_is_given_up_on_under_a_low_backtrack_limit(): void
    {
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '2');

        try {
            $sample = preg_match('/(*NO_JIT)(?:a{100}){1000}/', str_repeat('a', 100000));
            $edit = preg_match('/(*NO_JIT)(?:a{100}){1000}/', str_repeat('a', 99999), $matches, 0, 34000);
            $error = preg_last_error();
            $exception = null;

            try {
                $given = \strlen((new SampleGenerator(seed: 1))->generateNearMiss('/(?:a{100}){1000}/'));
            } catch (SampleGenerationException $caught) {
                $exception = $caught;
                $given = null;
            }
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        $this->assertSame([1, 0, \PREG_NO_ERROR], [$sample, $edit, $error]);
        $this->assertNull($given, 'A near miss of that many bytes was given.');
        $this->assertInstanceOf(SampleGenerationException::class, $exception);
        $this->assertSame('No near miss of /(?:a{100}){1000}/ was found: the search of the other starts of 16 of the strings that were tried would read more than 1073741824 bytes.', $exception->getMessage());
        $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
    }

    /**
     * A near miss asked for a length counts the same bytes: an edit of
     * a hundred thousand "a" refused where it starts is searched again from
     * each of the 34,466 starts that leave a match room, each reading up
     * to a hundred thousand bytes, past the gigabyte one near miss may
     * read. Oracle: the interpreter refuses the edit where it starts, and
     * the run it was made from matches.
     */
    #[Test]
    public function test_an_edit_of_a_length_asked_whose_other_starts_may_read_too_much_is_given_up_on(): void
    {
        $pattern = '/(?:a{100}){1000}/';
        $edit = substr_replace(str_repeat('a', 100000), '!', 50000, 1);
        $this->assertSame(0, preg_match('/(*NO_JIT)(?:a{100}){1000}/A', $edit));
        $this->assertSame(1, preg_match('/(*NO_JIT)(?:a{100}){1000}/A', str_repeat('a', 100000)));

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 100000, 100000);
            $this->fail('A near miss was given.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No near miss of /(?:a{100}){1000}/ was found: the search of the other starts of 16 of the strings holding 100000 bytes that were tried would read more than 1073741824 bytes.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * The edits the search stopped at are told apart from those the
     * engine gave up on, and from those it matches: only a "!" put first
     * is refused where it starts, and the third pattern gives up there on
     * it after a few edits, its repeat in a repeat failing on every way
     * through the run. Oracle: the interpreter, at the first start.
     */
    #[Test]
    public function test_the_edits_the_search_stopped_at_are_told_beside_the_others(): void
    {
        $run = str_repeat('a', 99999);
        $this->assertSame([0, 1], [preg_match('/(*NO_JIT)(?:a{100}){1000}|^[^!]/A', '!'.$run), preg_match('/(*NO_JIT)(?:a{100}){1000}|^[^!]/A', ' '.$run)]);
        $this->assertFalse(@preg_match('/(*NO_JIT)(?:a{100}){1000}|^a+[^a]|^!(?:a+)+b/A', '!'.$run));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        $said = [];
        foreach (['/(?:a{100}){1000}|^[^!]/', '/(?:a{100}){1000}|^a+[^a]|^!(?:a+)+b/'] as $pattern) {
            try {
                (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 100000, 100000);
                $this->fail('A near miss of '.$pattern.' was given.');
            } catch (SampleGenerationException $exception) {
                $said[] = $exception->getMessage();
            }
        }

        $this->assertSame([
            'No near miss of /(?:a{100}){1000}|^[^!]/ was found: the search of the other starts of 10 of the strings holding 100000 bytes that were tried would read more than 1073741824 bytes, and the engine matches the others.',
            'No near miss of /(?:a{100}){1000}|^a+[^a]|^!(?:a+)+b/ was found: the engine gave up checking 1 of the strings holding 100000 bytes that were tried (Backtrack limit exhausted), the search of the other starts of 15 others would read more than 1073741824 bytes.',
        ], $said);
    }

    /**
     * A long near miss is still found where the other starts read little:
     * a pattern "^" or "\A" anchors has none, and the engine tries no start
     * that leaves fewer bytes than a match holds, up to 65,535. Oracle:
     * the interpreter refuses the near miss, and matches a run of "a" of
     * the length of the sample.
     */
    #[Test]
    #[DataProvider('provideLongPatternsWithFewOtherStarts')]
    public function test_a_long_near_miss_is_found_where_the_other_starts_read_little(string $pattern, int $length): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)'.substr($pattern, 1), str_repeat('a', $length)));

        $nearMiss = (new SampleGenerator(seed: 1))->generateNearMiss($pattern);

        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($pattern, 1), $nearMiss));
        $this->assertLessThanOrEqual(1, abs(\strlen($nearMiss) - $length));
    }

    /**
     * A "^" that an option set before it in the pattern turns multiline
     * matches after a newline, at other starts than the first: the edit
     * is searched there too, and no string the search matches is given.
     * Oracle: the engine matches "\na" from its second start alone.
     */
    #[Test]
    public function test_a_caret_an_earlier_option_makes_multiline_is_searched_at_the_other_starts(): void
    {
        $pattern = '/^a(?m)|^[^\n]/';
        $this->assertSame(1, preg_match($pattern, "\na"), 'Oracle: the search matches.');
        $this->assertSame(0, preg_match($pattern.'A', "\na"), 'Oracle: the first start does not.');

        for ($seed = 1; $seed <= 4; $seed++) {
            try {
                $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern, 2, 2);
            } catch (SampleGenerationException $e) {
                // No near miss is no wrong one: the strings tried all match.
                $this->assertStringContainsString('it matches every string holding 2 bytes that was tried', $e->getMessage());

                continue;
            }

            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s.', $seed, json_encode($nearMiss)));
        }
    }

    /**
     * An edit that leaves no byte has no other start to search: from the
     * offset past its end, the engine answers an error, not a refusal.
     */
    #[Test]
    public function test_an_edit_that_leaves_no_byte_is_a_near_miss(): void
    {
        $this->assertSame(0, preg_match('/a/', ''), 'Oracle: the empty string is refused.');
        $this->assertFalse(@preg_match('/a/', '', offset: 1), 'Oracle: a search past the end is an error.');

        $this->assertSame('', (new SampleGenerator(seed: 1))->generateNearMiss('/a/', 0, 0));
    }

    /**
     * Where no length is asked, the other starts of an edit are searched
     * as preg_match() searches them: "\G" holds at the first alone, the
     * "A" modifier tries it alone, a verb may end the search or move it
     * past a start, "\K" may move a match past its end, and under "u" the
     * next start is the next character. Oracle: the interpreter refuses
     * the near miss, searched from its first start.
     */
    #[Test]
    #[DataProvider('provideSearchesPastTheFirstStart')]
    public function test_the_other_starts_of_an_edit_are_searched_as_the_engine_searches_them(string $pattern): void
    {
        // PHP 8.5 refuses "\K" in a lookaround.
        $this->requiresCompile($pattern);

        for ($seed = 1; $seed <= 4; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);

            $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($pattern, 1), $nearMiss), \sprintf('Seed %d drew %s.', $seed, json_encode($nearMiss)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSearchesPastTheFirstStart(): iterable
    {
        yield '"\G"' => ['pattern' => '/\Ga+b/'];
        yield 'the "A" modifier' => ['pattern' => '/a+b/A'];
        yield '"(*COMMIT)"' => ['pattern' => '/a(*COMMIT)b|xc/'];
        yield '"(*SKIP)"' => ['pattern' => '/aa(*SKIP)b|ac/'];
        yield '"\K" in a lookahead' => ['pattern' => '/x(?=ab\K)/'];
        yield 'a lookahead' => ['pattern' => '/a(?=bc)/'];
        yield 'a character of two bytes under "u"' => ['pattern' => '/é+x/u'];
        yield '"(*ACCEPT)"' => ['pattern' => '/a(*ACCEPT)bcd/'];
    }

    /**
     * @return iterable<string, array{pattern: string, length: int}>
     */
    public static function provideLongPatternsWithFewOtherStarts(): iterable
    {
        yield 'a million bytes after "^"' => ['pattern' => '/^(?:a{1000}){1000}$/', 'length' => 1000000];
        yield 'a million bytes after "\A"' => ['pattern' => '/\A(?:a{1000}){1000}/', 'length' => 1000000];
        yield 'a million bytes after "^" in a group' => ['pattern' => '/(?:^(?:a{1000}){1000}$)/', 'length' => 1000000];
        yield 'the longest shortest match the engine keeps' => ['pattern' => '/a{65535}/', 'length' => 65535];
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
     * A near miss of a million bytes is searched among the edits of one
     * sample: the samples edited in vain are bounded in bytes as the
     * strings given to the engine for a sample are, at 524,288, where six
     * samples of a million bytes were drawn and two hundred strings tried.
     * The failure counts the strings tried. Oracle: each pattern matches
     * every string.
     */
    #[Test]
    #[DataProvider('providePatternsThatMatchEveryLongString')]
    public function test_a_long_near_miss_is_searched_among_the_edits_of_one_sample(string $pattern, string $unit): void
    {
        $this->assertSame(1, preg_match($pattern, ''));
        $this->assertSame(1, preg_match($pattern, str_repeat("a\n\x00é", 200000)));

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 1000000, 1000000);
            $this->fail('A near miss was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(1, preg_match('/^No near miss of (.+) was found: it matches every string holding 1000000 (\w+) that was tried, and the search ended at (\d+) of them\.$/', $exception->getMessage(), $said), $exception->getMessage());
            $this->assertSame([$pattern, $unit], [$said[1], $said[2]]);
            // The edits of one sample: eight drawn, and those of the list.
            $this->assertGreaterThan(8, (int) $said[3]);
            $this->assertLessThan(64, (int) $said[3]);
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * A long sample edited alone is one that holds the length asked for:
     * the sample drawn first may hold a character more, each edit then
     * takes one away, and a letter repeated is matched whichever is
     * taken. One sample more is drawn then, of the length asked for,
     * where a character is changed, before the search says the pattern
     * matches every string tried. Seeds 5 and 6 draw the longer sample
     * first. Oracle: the engine matches the letter repeated, and refuses
     * each near miss, which holds one other character.
     */
    #[Test]
    public function test_a_long_near_miss_is_sought_in_a_sample_of_the_length_asked_for(): void
    {
        $pattern = '/^é+$/u';
        $this->assertSame(1, preg_match($pattern, str_repeat('é', 262200)));
        $this->assertSame(1, preg_match($pattern, str_repeat('é', 262201)));

        foreach ([4, 5, 6] as $seed) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern, 262200, 262200);

            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew a string the engine matches.', $seed));
            $this->assertSame([262200, 262199], [mb_strlen($nearMiss, 'UTF-8'), substr_count($nearMiss, 'é')], \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * Where no sample holds the length asked for, the long samples that
     * hold a character less are the ones edited, and the search ends with
     * them: the pattern below matches every string, its samples hold
     * 525,000 bytes or none, and a near miss of 525,001 is a character
     * put in one of them, which the engine matches wherever it is put.
     * Oracle: the engine matches the strings named, and generate() has no
     * sample of that length.
     */
    #[Test]
    public function test_a_long_search_ends_where_no_sample_holds_the_length_asked_for(): void
    {
        $pattern = '/(?:a{52500}){10}|^/';
        $this->assertSame([1, 1, 1], [preg_match($pattern, ''), preg_match($pattern, str_repeat('a', 525000)), preg_match($pattern, str_repeat('a', 262500).'!'.str_repeat('a', 262500))]);

        try {
            (new SampleGenerator(seed: 1))->generate($pattern, 525001, 525001);
            $this->fail('A sample of 525,001 bytes was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertStringContainsString('its matches hold 0 to 525000 bytes', $exception->getMessage());
        }

        try {
            (new SampleGenerator(seed: 1))->generateNearMiss($pattern, 525001, 525001);
            $this->fail('A near miss was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(1, preg_match('/^No near miss of (.+) was found: it matches every string holding 525001 bytes that was tried, and the search ended at (\d+) of them\.$/', $exception->getMessage(), $said), $exception->getMessage());
            $this->assertSame($pattern, $said[1]);
            // The edits of two samples: the one drawn first, and the longest the pattern has.
            $this->assertGreaterThan(16, (int) $said[2]);
            $this->assertLessThan(128, (int) $said[2]);
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function providePatternsThatMatchEveryLongString(): iterable
    {
        yield 'any text' => ['pattern' => '/.*/s', 'unit' => 'bytes'];
        yield 'any characters, anchored' => ['pattern' => '/^[\s\S]*$/u', 'unit' => 'characters'];
    }

    /**
     * Under a most, every draw of a near miss stays under it: where no
     * sample one edit away from the length is found, the failure is told
     * from what those draws and the lengths of the matches say, and no
     * sample is drawn without bounds to tell it. The pattern was drawn at
     * random: at this seed a sample of it drawn without bounds holds
     * 250,135 bytes, one check of which takes the engine minutes. The
     * engine is watched in a PHP of its own, where preg_match() is a
     * function of the engine's namespace that notes each subject.
     */
    #[Test]
    public function test_under_a_most_no_draw_of_a_near_miss_is_without_bounds(): void
    {
        $pattern = '/(?|1{2}|(?>(?:[a-c]{1}?[^a]{0,2}.{3,}[^\d\s]{3,}|\B[a-c]{1,3}?|\D.)){1}(?=foo {0}\N{2}(?|foo{4,9}|c\d{4,9}?)){0}|((?>[a-c]){1,3}|(?=\1{2,5}?)){3,}[a-z0-9_-]((?=.{1,3}+)ab{2,5}[a-z0-9_-]{0,2}+)*\b)(?(1)(?<n1636>(?<n6912>[a-c]\.[a-c]|\d\d\g{-1}{2,5}){4,9}c{1,3})\x41 |1\b){3,}(?:\S[\x80-\xff]{0}+|(?(3).{2,5}(?(1)[a-c]*|\d)(?i:a{1}?.{0}\.++|_{4,9}+\xff|1[^\w-]{3,}a\B)|\s{4,9}[^\d\s]*(?<!\w{2}){2})+\R{0})?\g{-1}{2}?/';
        $this->requiresCompile($pattern);
        $this->assertSame('318f317a925db61e65bf2d0e908ff4fc', md5($pattern));

        try {
            (new SampleGenerator(seed: 7))->generateNearMiss($pattern, 0, 500);
            $this->fail('A near miss was drawn.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No near miss of '.$pattern.' holding 0 to 500 bytes was found: it is one edit away from a sample, and no sample holding 0 to 501 bytes was found.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $exception->errorCode);
            $this->assertInstanceOf(SampleGenerationException::class, $exception->getPrevious());
        }

        $watched = self::watched($pattern, 7, 'generateNearMiss', [0, 500]);
        $this->assertSame('regex.generate.noNearMiss', $watched['code']);
        $this->assertNotSame([], $watched['given']);
        $this->assertLessThanOrEqual(501, max($watched['given']), 'The longest subject the engine was given.');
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
     * The word a rule forbids is the near miss its author tests it with:
     * where a negative lookahead writes a word, the sample that holds the
     * word is tried first, and is the near miss where the engine refuses
     * it one edit away from a string it matches, as it checks every near
     * miss. An edit of a character alone is refused too, and came first.
     * Oracle: each pattern refuses the string named and matches the one
     * next to it, one edit away.
     */
    #[Test]
    #[DataProvider('provideRulesThatForbidAWord')]
    public function test_the_word_a_negative_lookahead_forbids_is_tried_first(string $pattern, string $word, string $refused, string $matched): void
    {
        $this->assertSame([0, 1], [preg_match($pattern, $refused), preg_match($pattern, $matched)]);
        $this->assertSame(1, levenshtein($refused, $matched));

        for ($seed = 1; $seed <= 30; $seed++) {
            $nearMiss = (new SampleGenerator(seed: $seed))->generateNearMiss($pattern);

            $this->assertStringContainsString($word, $nearMiss, \sprintf('Seed %d drew %s.', $seed, var_export($nearMiss, true)));
            $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s, which matches.', $seed, var_export($nearMiss, true)));
            $this->assertTrue(self::isOneEditFromAMatch($pattern, $nearMiss, ['a', 'b', 'z', '0', '_'], false), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, var_export($nearMiss, true)));

            // The first of a list is that near miss, and the others are not the word again and again.
            $list = (new SampleGenerator(seed: $seed))->generateNearMisses($pattern, 4);
            $this->assertSame($nearMiss, $list[0]);
            $this->assertCount(4, array_unique($list));
            foreach ($list as $entry) {
                $this->assertSame(0, preg_match($pattern, $entry), var_export($entry, true));
                $this->assertTrue(self::isOneEditFromAMatch($pattern, $entry, ['a', 'b', 'z', '0', '_'], false), var_export($entry, true));
            }
            $this->assertNotSame([], array_filter($list, static fn (string $entry): bool => !str_contains($entry, $word)), 'An edit of one character is among the four.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, word: string, refused: string, matched: string}>
     */
    public static function provideRulesThatForbidAWord(): iterable
    {
        yield 'a word anywhere, among word characters' => ['pattern' => '/^(?!.*admin)\w+$/', 'word' => 'admin', 'refused' => 'xadmin', 'matched' => 'xadmn'];
        yield 'a word anywhere, among any characters' => ['pattern' => '/^(?!.*admin).*$/', 'word' => 'admin', 'refused' => 'admin', 'matched' => 'admix'];
        yield 'a whole word of the length' => ['pattern' => '/^(?!root$)[a-z]{4}$/', 'word' => 'root', 'refused' => 'root', 'matched' => 'rood'];
        yield 'a whole word, of any length' => ['pattern' => '/^(?!admin$)\w+$/', 'word' => 'admin', 'refused' => 'admin', 'matched' => 'admix'];
    }

    /**
     * A list of near misses that stalls draws wider, as a list of samples
     * does: once eight draws in a row bring nothing new, the near misses
     * found are passed over, each sample drawn is edited whole, and any
     * printable character is put in it, then the control characters and,
     * without "u", the high bytes. The entries drawn before it stalls are
     * those generateNearMiss() draws one after the other. Each row asks
     * for more near misses than the edits tried first give: seven of
     * "/\d+/", nineteen of "/^a$/". Oracle: the engine refuses each
     * entry, and matches a string one edit away.
     */
    #[Test]
    #[DataProvider('provideNearMissListsThatStall')]
    public function test_a_list_of_near_misses_that_stalls_draws_wider(string $pattern, int $count, int $min, ?int $max): void
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            $nearMisses = (new SampleGenerator(seed: $seed))->generateNearMisses($pattern, $count, $min, $max);

            $this->assertCount($count, $nearMisses, \sprintf('Seed %d.', $seed));
            $this->assertCount($count, array_unique($nearMisses), \sprintf('Seed %d.', $seed));
            $this->assertSame((new SampleGenerator(seed: $seed))->generateNearMiss($pattern, $min, $max), $nearMisses[0], 'The first is the near miss drawn alone.');
            foreach ($nearMisses as $nearMiss) {
                $this->assertSame(0, preg_match($pattern, $nearMiss), \sprintf('Seed %d drew %s, which matches.', $seed, var_export($nearMiss, true)));
                $this->assertGreaterThanOrEqual($min, \strlen($nearMiss));
                $this->assertLessThanOrEqual($max ?? \PHP_INT_MAX, \strlen($nearMiss));
                $this->assertTrue(self::isOneEditFromAMatch($pattern, $nearMiss, ['a', 'z', '0', '7'], false), \sprintf('Seed %d drew %s, which no edit turns into a match.', $seed, var_export($nearMiss, true)));
            }
            $this->assertSame(\array_slice($nearMisses, 0, 3), (new SampleGenerator(seed: $seed))->generateNearMisses($pattern, 3, $min, $max), 'A shorter list is the start of a longer one.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, count: int, min: int, max: int|null}>
     */
    public static function provideNearMissListsThatStall(): iterable
    {
        yield 'digits, no anchor' => ['pattern' => '/\d+/', 'count' => 10, 'min' => 0, 'max' => null];
        yield 'a letter, no anchor' => ['pattern' => '/[a-z]/', 'count' => 10, 'min' => 0, 'max' => null];
        yield 'a word character, no anchor' => ['pattern' => '/\w/', 'count' => 10, 'min' => 0, 'max' => null];
        yield 'one character' => ['pattern' => '/^a$/', 'count' => 50, 'min' => 0, 'max' => null];
        yield 'two word characters' => ['pattern' => '/^\w+$/', 'count' => 50, 'min' => 2, 'max' => 2];
    }

    /**
     * Nor does the search for them end before that where the pattern is
     * very long: a comment takes nothing from the list. Oracle: the engine
     * refuses each entry.
     */
    #[Test]
    public function test_a_comment_as_long_as_may_be_takes_no_near_miss_from_a_list(): void
    {
        $long = '/(?#'.str_repeat('x', 60000).')^[^\x00]*$/';
        foreach ([1 => 9, 2 => 6, 6 => 8] as $seed => $count) {
            $nearMisses = (new SampleGenerator(seed: $seed))->generateNearMisses($long, $count);

            foreach ($nearMisses as $nearMiss) {
                $this->assertSame(0, preg_match($long, $nearMiss), var_export($nearMiss, true));
            }
            $this->assertSame((new SampleGenerator(seed: $seed))->generateNearMisses('/^[^\x00]*$/', $count), $nearMisses, \sprintf('Seed %d.', $seed));
        }
    }

    /**
     * A list of long near misses is not ended by the draws that bring
     * nothing new: the first of them that is long makes the list pass
     * over the near misses it holds, as eight short ones in a row do, so
     * that each draw that follows brings another. A character removed
     * from "a" 300,000 times is one string wherever it is removed, and
     * two such draws held the bytes that end a search; one draw of
     * 525,000 bytes holds them alone. Oracle: the engine matches the "a"
     * repeated and refuses each near miss, which holds one character
     * more or less, or one that is not "a".
     */
    #[Test]
    #[DataProvider('provideLongNearMissListsWithADrawThatBringsNothingNew')]
    public function test_a_list_of_long_near_misses_passes_over_those_it_holds(string $pattern, int $length): void
    {
        $this->assertSame(1, preg_match($pattern, str_repeat('a', $length)));

        $nearMisses = (new SampleGenerator(seed: 1))->generateNearMisses($pattern, 6);

        $this->assertCount(6, array_unique($nearMisses));
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(0, preg_match($pattern, $nearMiss));
            $others = \strlen($nearMiss) - substr_count($nearMiss, 'a');
            $this->assertContains([\strlen($nearMiss) - $length, $others], [[-1, 0], [0, 1], [1, 0], [1, 1]]);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, length: int}>
     */
    public static function provideLongNearMissListsWithADrawThatBringsNothingNew(): iterable
    {
        yield 'two such draws hold the bytes that end a search' => ['pattern' => '/^(?:a{50000}){6}$/', 'length' => 300000];
        yield 'one such draw holds them' => ['pattern' => '/^(?:a{52500}){10}$/', 'length' => 525000];
    }

    /**
     * Every near miss of a length is found where they are few: the 255
     * bytes that are not "a", each one edit from it. Oracle: the engine
     * matches "a" and refuses each of them.
     */
    #[Test]
    public function test_a_list_drawn_wider_finds_every_near_miss_of_one_byte(): void
    {
        $this->assertSame([1, 0, 0], [preg_match('/^a$/', 'a'), preg_match('/^a$/', 'b'), preg_match('/^a$/', "\n")]);

        $nearMisses = (new SampleGenerator(seed: 1))->generateNearMisses('/^a$/', 255, 1, 1);
        $this->assertCount(255, array_unique($nearMisses));
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(1, \strlen($nearMiss));
            $this->assertSame(0, preg_match('/^a$/', $nearMiss));
        }

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 255 different near misses of /^a$/ were found, 256 were asked for.');

        (new SampleGenerator(seed: 1))->generateNearMisses('/^a$/', 256, 1, 1);
    }

    /**
     * Under "u" a list drawn wider puts a few characters past ASCII in a
     * sample, after those of ASCII: the 127 of them that are not "a" and
     * seven others are the near misses of one character it finds, where
     * the pattern refuses every character but one. Oracle: the engine
     * refuses each, and matches "a" alone.
     */
    #[Test]
    public function test_a_list_drawn_wider_under_u_puts_a_few_characters_past_ascii(): void
    {
        $this->assertSame([1, 0, 0], [preg_match('/^a$/u', 'a'), preg_match('/^a$/u', 'é'), preg_match('/^a$/u', '😀')]);

        $nearMisses = (new SampleGenerator(seed: 1))->generateNearMisses('/^a$/u', 134, 1, 1);
        $this->assertCount(134, array_unique($nearMisses));
        $ascii = 0;
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(1, mb_strlen($nearMiss, 'UTF-8'), var_export($nearMiss, true));
            $this->assertSame(0, preg_match('/^a$/u', $nearMiss));
            $ascii += (int) (1 === \strlen($nearMiss));
        }
        $this->assertSame(127, $ascii);
        $this->assertContains('é', $nearMisses);
        $this->assertContains('😀', $nearMisses);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Only 134 different near misses of /^a$/u were found, 135 were asked for.');

        (new SampleGenerator(seed: 1))->generateNearMisses('/^a$/u', 135, 1, 1);
    }

    /**
     * A list that ends before the count tells what ended the search for
     * another near miss: the failure of the draw that found none comes
     * with the exception, as the one before it. A list drawn wider puts
     * every character at each place of a sample, and the strings tried
     * for one near miss are bounded in bytes, at 67,108,864: a pattern
     * that takes any character but one in 66,000 has the search end
     * there, at the first string past that many bytes, where every
     * character at every place was thousands of strings. Oracle: the
     * engine matches 66,000 characters that are not "b", and refuses
     * them where one is.
     */
    #[Test]
    public function test_a_list_that_ends_tells_what_ended_the_search_for_another(): void
    {
        $pattern = '/^(?:[^b]{33000}){2}$/';
        $this->assertSame([1, 0], [preg_match($pattern, str_repeat('a', 66000)), preg_match($pattern, str_repeat('a', 65999).'b')]);

        try {
            (new SampleGenerator(seed: 1))->generateNearMisses($pattern, 50, 66000, 66000);
            $this->fail('Fifty near misses were found.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('Only 5 different near misses of /^(?:[^b]{33000}){2}$/ were found, 50 were asked for.', $exception->getMessage());
            $this->assertSame(ErrorCode::GenerateTooFew, $exception->errorCode);

            $ended = $exception->getPrevious();
            $this->assertInstanceOf(SampleGenerationException::class, $ended);
            $this->assertSame(ErrorCode::GenerateNoNearMiss, $ended->errorCode);
            $this->assertSame(1, preg_match('/^No near miss of .+ was found: it matches every string holding 66000 bytes that was tried, and the search ended at (\d+) of them\.$/', $ended->getMessage(), $said), $ended->getMessage());
            $this->assertSame(intdiv(67108864, 66000) + 1, (int) $said[1]);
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
                $this->assertStringContainsString('does not compile it, and nothing else tells what it matches.', $exception->getMessage());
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
     * it refuses those of one character that is none of the three, 253
     * bytes. The list stalls at a handful of them, then puts every byte
     * in: each is found, and the search ends whatever the count.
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
                $this->assertSame('Only 253 different near misses of /^[ab]?$/ were found, '.$count.' were asked for.', $exception->getMessage());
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
     * the caller's mistake, as a negative length is. The count is judged
     * first, then the bounds, then the pattern: a count of none still has
     * wrong bounds told, and a pattern that does not parse.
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

        // The count before the bounds, and the bounds before the pattern.
        try {
            (new SampleGenerator())->generateNearMisses('/(/', -4, minLength: 4, maxLength: 2);
            $this->fail('A negative count was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidCount, $exception->errorCode);
        }

        try {
            (new SampleGenerator())->generateNearMisses('/(/', 0, minLength: 4, maxLength: 2);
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
     * A call of the generator made in a PHP of its own, where the engine
     * is watched: preg_match() is declared in the engine's namespace
     * before the engine runs, and notes the length of each subject the
     * engine gives it.
     *
     * @param list<int|null> $arguments what follows the pattern
     *
     * @return array{given: list<int>, code: string, message: string}
     */
    private static function watched(string $pattern, int $seed, string $method, array $arguments): array
    {
        $code = <<<'CHILD'
            namespace PHPRegex\Parser\Engine {
                function preg_match(string $pattern, string $subject, &$matches = null, int $flags = 0, int $offset = 0): int|false
                {
                    if (PcreEngine::class === (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['class'] ?? null)) {
                        $GLOBALS['given'][] = \strlen($subject);
                    }

                    return \preg_match($pattern, $subject, $matches, $flags, $offset);
                }
            }

            namespace {
                require $argv[1];
                $GLOBALS['given'] = [];
                $said = ['code' => '', 'message' => ''];
                try {
                    (new PHPRegex\Generator\SampleGenerator(seed: (int) $argv[3]))->{$argv[4]}(base64_decode($argv[2]), ...json_decode($argv[5], true));
                } catch (PHPRegex\Generator\Exception\SampleGenerationException $exception) {
                    $said = ['code' => $exception->errorCode->value, 'message' => $exception->getMessage()];
                }
                echo json_encode(['given' => $GLOBALS['given']] + $said, \JSON_INVALID_UTF8_SUBSTITUTE);
            }
            CHILD;
        $process = proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-r', $code, '--', \dirname(__DIR__, 3).'/vendor/autoload.php', base64_encode($pattern), (string) $seed, $method, (string) json_encode($arguments)], ProcessPipes::descriptors(), $pipes);
        self::assertIsResource($process);
        [$output, $error] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $answer = json_decode($output, true);
        self::assertIsArray($answer, 'No answer from the child: '.$output.$error);
        self::assertIsArray($answer['given'] ?? null);
        self::assertIsString($answer['code'] ?? null);
        self::assertIsString($answer['message'] ?? null);
        $given = [];
        foreach ($answer['given'] as $length) {
            self::assertIsInt($length);
            $given[] = $length;
        }

        return ['given' => $given, 'code' => $answer['code'], 'message' => $answer['message']];
    }

    /**
     * Too large for PCRE2 from 10.45, judged valid by the library.
     */
    private static function tooLargeForTheEngine(): string
    {
        return '/(?:a[\\x{100}-\\x{10FFFF}\\pL]{0}){1900}/u';
    }
}
