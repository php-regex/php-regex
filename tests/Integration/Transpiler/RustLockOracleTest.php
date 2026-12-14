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

namespace PHPRegex\Tests\Integration\Transpiler;

use PHPRegex\Tests\Integration\Transpiler\Oracle\TargetEngine;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Unit\Transpiler\RustRegexVersionTest;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the release of the regex crate changes in a pattern written for
 * Rust, checked in the releases themselves: Oracle/rust-1.9.6/Cargo.lock
 * and Oracle/rust-1.13.0/Cargo.lock name regex 1.9.6 and 1.13.0 with
 * regex-syntax and regex-automata at the lowest versions each asks for,
 * the oldest crates a project locked on that release may run, and
 * Oracle/rust/Cargo.lock names the newest.
 *
 * Each pattern the release changes is written for the release of a lock,
 * run by that lock on every short subject over a few characters, and
 * compared with preg_match(): the match and the groups, subject by
 * subject. The same patterns written for regex 1.13.2 are then run by the
 * older locks, where each must differ from preg_match() on a subject at
 * least: a rewrite an older release does not need would be noise.
 *
 * The engines are Cargo's, as for the transpiler oracle
 * (TRANSPILER_ORACLE_CARGO names another binary), and the test runs with
 * it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class RustLockOracleTest extends TestCase
{
    use PcreGates;

    /**
     * The longest subject drawn over the characters of a pattern's
     * subjects, five characters at most: longer over fewer characters.
     */
    private const LENGTHS = [1 => 8, 2 => 8, 3 => 6, 4 => 5, 5 => 4];

    #[Test]
    #[DataProvider('provideLocks')]
    public function test_a_pattern_written_for_a_release_matches_what_preg_match_matches_there(string $lock, string $version): void
    {
        $engine = $this->engine($lock);
        $regex = Regex::create(['cache' => null]);

        $patterns = [];
        $subjects = [];
        foreach (RustRegexVersionTest::provideSharedLeadingItems() as $row) {
            $patterns[] = $row['pattern'];
            $subjects[] = self::subjects($row['subjects']);
        }

        foreach (RustRegexVersionTest::provideLettersTheCrateMayReadAlone() as $row) {
            $patterns[] = $row['pattern'];
            $subjects[] = self::subjects([$row['subject']]);
        }

        if ('1.9.6' !== $lock) {
            foreach (RustRegexVersionTest::provideWordEdges() as $row) {
                $patterns[] = $row['pattern'];
                $subjects[] = self::subjects(['ab _-']);
            }
        }

        $cases = [];
        foreach ($patterns as $index => $pattern) {
            $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));
            $cases[] = ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => array_map(static fn (string $subject): array => [$subject, 0], $subjects[$index])];
        }

        $compared = 0;
        foreach ($engine->run($cases) as $index => $outcome) {
            $label = \sprintf('%s written "%s" for regex %s, run by the lock of %s', $patterns[$index], $cases[$index]['pattern'], $version, $lock);
            $this->assertNull($outcome['error'], $label);
            $this->assertFalse($outcome['timedOut'] ?? false, $label);

            $differing = [];
            foreach ($subjects[$index] as $at => $subject) {
                $compared++;
                // Oracle: what preg_match() finds in the subject.
                if (self::found($outcome['results'][$at]) !== self::spans($patterns[$index], $subject)) {
                    $differing[] = $subject;
                }
            }

            $this->assertSame([], \array_slice($differing, 0, 5), $label);
        }

        $this->assertGreaterThan(10000, $compared);
    }

    /**
     * Before 1.13.2 the crate reads an item every alternative starts with
     * once for all of them: the pattern as regex 1.13.2 takes it finds
     * another match there, on a subject at least, which is what the
     * rewrite is for.
     */
    #[Test]
    #[DataProvider('provideOlderLocks')]
    public function test_a_pattern_written_for_1_13_2_matches_otherwise_before(string $lock): void
    {
        $engine = $this->engine($lock);
        $regex = Regex::create(['cache' => null]);

        $patterns = [];
        $subjects = [];
        $cases = [];
        foreach (RustRegexVersionTest::provideSharedLeadingItems() as $row) {
            $written = $regex->transpile($row['pattern'], 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
            $this->assertSame([], $written->notes, $row['pattern']);

            $patterns[] = $row['pattern'];
            $subjects[] = self::subjects($row['subjects']);
            $cases[] = ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => array_map(static fn (string $subject): array => [$subject, 0], self::subjects($row['subjects']))];
        }

        $this->assertGreaterThanOrEqual(30, \count($cases));
        foreach ($engine->run($cases) as $index => $outcome) {
            $label = \sprintf('%s written "%s" for regex 1.13.2, run by the lock of %s', $patterns[$index], $cases[$index]['pattern'], $lock);
            $this->assertNull($outcome['error'], $label);

            $differing = 0;
            foreach ($subjects[$index] as $at => $subject) {
                // Oracle: what preg_match() finds in the subject.
                $differing += self::found($outcome['results'][$at]) === self::spans($patterns[$index], $subject) ? 0 : 1;
            }

            $this->assertGreaterThan(0, $differing, $label);
        }
    }

    /**
     * A letter that got its other case with Unicode 16 is one character to
     * the lock of 1.9.6, whose tables are of Unicode 15, and the set of
     * its two cases to the lock of 1.13.0. Under "(?i)" in one alternative
     * and without it in the other, the first lock reads the same character
     * twice and what follows it once for both, where the second reads a
     * set and a character: the pattern left as it is finds another match
     * in the first alone, and written for regex 1.9 the same in all.
     */
    #[Test]
    public function test_a_folded_letter_of_unicode_16_is_one_character_to_the_oldest_lock(): void
    {
        $pattern = "/(?i:\u{19B})1*1|\u{19B}1*2/u";
        $subject = "\u{19B}112";
        // Oracle: PCRE stops at the first alternative, on the letter and two digits.
        $this->assertSame([[0, 3]], self::spans($pattern, $subject));

        $regex = Regex::create(['cache' => null]);
        $asItIs = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));
        $this->assertSame("(?:(?i:\u{19B}))1*1|\u{19B}1*2", $asItIs->pattern);
        $this->assertSame("(?:(?i:\u{19B}))(?:1+)?1|\u{19B}1*2", $written->pattern);

        $cases = [
            ['pattern' => $asItIs->pattern, 'flags' => $asItIs->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
            ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
        ];
        foreach (['1.9.6' => [[0, 4]], '1.13.0' => [[0, 3]], 'newest' => [[0, 3]]] as $lock => $found) {
            $outcomes = $this->engine((string) $lock)->run($cases);

            $this->assertSame([null, null], [$outcomes[0]['error'], $outcomes[1]['error']], (string) $lock);
            $this->assertSame($found, $outcomes[0]['results'][0], 'Left as it is, in the lock of '.$lock);
            $this->assertSame([[0, 3]], $outcomes[1]['results'][0], 'Written for regex 1.9, in the lock of '.$lock);
        }
    }

    /**
     * The match the note of a pattern written for a release before 1.13.1
     * tells of: the older releases start it a character late, whatever
     * the pattern is written as.
     */
    #[Test]
    public function test_the_releases_before_1_13_1_start_a_match_late(): void
    {
        // Oracle: PCRE finds "baa".
        $this->assertSame([[1, 4], [1, 4]], self::spans('/(baa|a+)/', 'xbaax'));

        $written = Regex::create(['cache' => null])->transpile('/(baa|a+)/', 'rust', new TranspileOptions(rustRegexVersion: '1.9'));
        $this->assertSame('(baa|a+)', $written->pattern);
        $this->assertStringContainsString('"(baa|a+)" finds "aa" in "xbaax"', implode("\n", $written->notes));

        $cases = [['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => [['xbaax', 0]]]];
        foreach (['1.9.6' => [[2, 4], [2, 4]], '1.13.0' => [[2, 4], [2, 4]], 'newest' => [[1, 4], [1, 4]]] as $lock => $found) {
            $outcome = $this->engine((string) $lock)->run($cases)[0];

            $this->assertNull($outcome['error'], (string) $lock);
            $this->assertSame($found, $outcome['results'][0], (string) $lock);
        }
    }

    /**
     * The start and the end of a word, refused before regex 1.10, and a
     * script of Unicode 16, refused before 1.11, do not compile in the
     * lock of 1.9.6 and are read by the lock of 1.13.0 and by the newest
     * crate. A script of Unicode 17 compiles in none of the three.
     */
    #[Test]
    public function test_a_release_does_not_read_what_is_refused_for_it(): void
    {
        $cases = [
            ['pattern' => '(?-u:\b{start})a', 'flags' => '', 'whole' => false, 'subjects' => [['b a', 0]]],
            ['pattern' => 'a(?-u:\b{end})', 'flags' => '', 'whole' => false, 'subjects' => [['ab a', 0]]],
            ['pattern' => '\p{sc=Garay}', 'flags' => '', 'whole' => false, 'subjects' => [["a\u{10D40}", 0]]],
            ['pattern' => '\p{sc=Sidetic}', 'flags' => '', 'whole' => false, 'subjects' => [['a', 0]]],
        ];

        $oldest = $this->engine('1.9.6')->run($cases);
        foreach ($cases as $index => $case) {
            $this->assertNotNull($oldest[$index]['error'], $case['pattern'].' in regex 1.9.6');
        }

        foreach (['1.13.0', 'newest'] as $lock) {
            $outcomes = $this->engine($lock)->run($cases);

            $this->assertSame([null, null, null], [$outcomes[0]['error'], $outcomes[1]['error'], $outcomes[2]['error']], $lock);
            $this->assertSame([[[2, 3]], [[3, 4]], [[1, 2]]], [$outcomes[0]['results'][0], $outcomes[1]['results'][0], $outcomes[2]['results'][0]], $lock);
            // No released regex reads the scripts of Unicode 17.
            $this->assertNotNull($outcomes[3]['error'], $lock);
        }

        // Oracle: where PCRE reads the start and the end of a word.
        $this->assertSame([[[2, 3]], [[3, 4]]], [self::spans('/[[:<:]]a/', 'b a'), self::spans('/a[[:>:]]/', 'ab a')]);
    }

    /**
     * The scripts Unicode 16 added, which PCRE2 reads from 10.45 and the
     * crate from regex 1.11: a character of each is found by both.
     */
    #[Test]
    public function test_a_script_of_unicode_16_takes_what_pcre_takes(): void
    {
        $this->requiresCompile('/\p{sc:Garay}/u');

        // Oracle: U+10D40 is the Garay digit zero, U+16D40 the Kirat Rai sign anusvara, each the third and the second character.
        $this->assertSame([[[2, 3]], null, [[1, 2]]], [self::spans('/\p{sc:Garay}/u', "a \u{10D40}"), self::spans('/\p{sc:Garay}/u', 'a b'), self::spans('/\p{sc:Kirat_Rai}/u', "a\u{16D40}")]);

        $regex = Regex::create(['cache' => null]);
        $garay = $regex->transpile('/\p{sc:Garay}/u', 'rust', new TranspileOptions(rustRegexVersion: '1.11'));
        $kiratRai = $regex->transpile('/\p{sc:Kirat_Rai}/u', 'rust', new TranspileOptions(rustRegexVersion: '1.11'));
        $cases = [
            ['pattern' => $garay->pattern, 'flags' => $garay->flags, 'whole' => false, 'subjects' => [["a \u{10D40}", 0], ['a b', 0]]],
            ['pattern' => $kiratRai->pattern, 'flags' => $kiratRai->flags, 'whole' => false, 'subjects' => [["a\u{16D40}", 0]]],
        ];

        foreach (['1.13.0', 'newest'] as $lock) {
            $outcomes = $this->engine($lock)->run($cases);

            $this->assertSame([null, [[[2, 3]], null]], [$outcomes[0]['error'], $outcomes[0]['results']], $lock);
            $this->assertSame([null, [[[1, 2]]]], [$outcomes[1]['error'], $outcomes[1]['results']], $lock);
        }
    }

    /**
     * @return iterable<string, array{lock: string, version: string}>
     */
    public static function provideLocks(): iterable
    {
        yield 'regex 1.9.6' => ['lock' => '1.9.6', 'version' => '1.9'];
        yield 'regex 1.13.0' => ['lock' => '1.13.0', 'version' => '1.13'];
        yield 'the newest regex' => ['lock' => 'newest', 'version' => '1.13.2'];
    }

    /**
     * @return iterable<string, array{lock: string}>
     */
    public static function provideOlderLocks(): iterable
    {
        yield 'regex 1.9.6' => ['lock' => '1.9.6'];
        yield 'regex 1.13.0' => ['lock' => '1.13.0'];
    }

    /**
     * The engine of a lock, built: an engine missing, or one that cannot
     * build the lock, fails the run with what the toolchain said.
     */
    private function engine(string $lock): TargetEngine
    {
        $engine = 'newest' === $lock ? TargetEngine::rust() : TargetEngine::rustLocked($lock);
        $this->assertTrue($engine->isAvailable(), 'The Rust oracle needs Cargo: TRANSPILER_ORACLE_CARGO names another binary.');
        $this->assertNull($engine->buildError(), \sprintf('The Rust oracle of the lock %s does not build with the Cargo installed here.', $lock));

        return $engine;
    }

    /**
     * The subjects of a pattern, then every string over their characters
     * up to a length.
     *
     * @param list<string> $subjects
     *
     * @return list<string>
     */
    private static function subjects(array $subjects): array
    {
        $characters = array_values(array_unique(preg_split('//u', implode('', $subjects), -1, \PREG_SPLIT_NO_EMPTY) ?: []));
        $characters = \array_slice($characters, 0, 5);

        $drawn = [''];
        $longest = [''];
        for ($length = 1; $length <= self::LENGTHS[\count($characters)]; $length++) {
            $longer = [];
            foreach ($longest as $subject) {
                foreach ($characters as $character) {
                    $longer[] = $subject.$character;
                }
            }

            array_push($drawn, ...$longer);
            $longest = $longer;
        }

        return array_values(array_unique([...$subjects, ...$drawn]));
    }

    /**
     * Where preg_match() finds the pattern in the subject and each of its
     * groups, in characters, null where it finds nothing or a group is
     * unset.
     *
     * @return list<array{int, int}|null>|null
     */
    private static function spans(string $pattern, string $subject): ?array
    {
        if (1 !== preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        // The crate counts characters, where PHP counts bytes.
        $characters = static fn (int $bytes): int => mb_strlen(substr($subject, 0, $bytes), 'UTF-8');
        $spans = [];
        foreach ($matches as $group => [$text, $offset]) {
            if (\is_int($group)) {
                $spans[] = null === $text ? null : [$characters($offset), $characters($offset + \strlen($text))];
            }
        }

        return self::found($spans);
    }

    /**
     * What an engine found, without the groups after the last one that
     * took part: the crate lists no group for one repeated no time, as
     * "(a){0}", when no group follows it.
     *
     * @param list<array{int, int}|null>|null $found
     *
     * @return list<array{int, int}|null>|null
     */
    private static function found(?array $found): ?array
    {
        while (null !== $found && null === end($found)) {
            array_pop($found);
        }

        return $found;
    }
}
