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
     * The same letter is the set of its two cases to the lock of 1.13.0,
     * whose tables are of Unicode 16, whatever the running PCRE2 knows of
     * its capital. Under "(?i)" in one alternative, and with the class of
     * the two cases in the other, that lock reads the same set twice and
     * what follows it once for both, where the lock of 1.9.6 reads a
     * character and a set: the pattern left as it is finds another match
     * in the lock of 1.13.0 alone, and written for regex 1.9 the same in
     * all.
     */
    #[Test]
    public function test_a_folded_letter_of_unicode_16_is_its_two_cases_to_a_lock_of_unicode_16(): void
    {
        $pattern = "/(?i:\u{19B})x*x|[\u{19B}\u{A7DC}]x*y/u";
        $subject = "\u{19B}xy";
        // Oracle: PCRE stops at the first alternative, on the letter and an "x".
        $this->assertSame([[0, 2]], self::spans($pattern, $subject));

        $regex = Regex::create(['cache' => null]);
        $asItIs = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));
        $this->assertSame("(?:(?i:\u{19B}))x*x|[\u{19B}\u{A7DC}]x*y", $asItIs->pattern);
        $this->assertSame("(?:(?i:\u{19B}))(?:x+)?x|[\u{19B}\u{A7DC}]x*y", $written->pattern);

        $cases = [
            ['pattern' => $asItIs->pattern, 'flags' => $asItIs->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
            ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
        ];
        foreach (['1.9.6' => [[0, 2]], '1.13.0' => [[0, 3]], 'newest' => [[0, 2]]] as $lock => $found) {
            $outcomes = $this->engine((string) $lock)->run($cases);

            $this->assertSame([null, null], [$outcomes[0]['error'], $outcomes[1]['error']], (string) $lock);
            $this->assertSame($found, $outcomes[0]['results'][0], 'Left as it is, in the lock of '.$lock);
            $this->assertSame([[0, 2]], $outcomes[1]['results'][0], 'Written for regex 1.9, in the lock of '.$lock);
        }
    }

    /**
     * Read with tables older than the crate's, a pattern has an item
     * written another way where a character past ASCII under "(?i)" may
     * have, there, a case the tables do not know; and alternatives the
     * crate may read in two ways are written so that it reads them in one.
     * As the reader leaves it with such tables, and as it leaves it with
     * tables that know every case, the pattern finds in every lock what
     * preg_match() finds.
     */
    #[Test]
    public function test_a_pattern_read_with_older_tables_matches_what_preg_match_matches(): void
    {
        $patterns = [];
        $subjects = [];
        $cases = [];
        foreach ([...RustRegexVersionTest::provideCasesOlderTablesDoNotKnow(), ...RustRegexVersionTest::provideAlternativesReadInTwoWays()] as $row) {
            // An item is written another way, or the alternatives are left as they are.
            foreach (array_unique([$row['older'] ?? $row['alternatives'], $row['current'] ?? $row['alternatives']]) as $written) {
                $patterns[] = '/'.$row['alternatives'].'/u'.$row['flags'];
                $subjects[] = self::subjects($row['subjects']);
                $cases[] = ['pattern' => $written, 'flags' => $row['flags'], 'whole' => false, 'subjects' => array_map(static fn (string $subject): array => [$subject, 0], self::subjects($row['subjects']))];
            }
        }

        $compared = 0;
        foreach (['1.9.6', '1.13.0', 'newest'] as $lock) {
            foreach ($this->engine($lock)->run($cases) as $index => $outcome) {
                $label = \sprintf('%s written "%s", run by the lock of %s', $patterns[$index], $cases[$index]['pattern'], $lock);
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
        }

        $this->assertGreaterThan(3000, $compared);
    }

    /**
     * Alternatives that start each of two others, one of them a class
     * that leaves one character, are the same alternatives to every lock:
     * written with one that never matches they are taken out no more, and
     * the repeat the alternatives around them start with is written
     * another way in its turn. Left as it is, the locks before 1.13.2 read
     * that repeat once for both and find a longer match; written for regex
     * 1.9, every lock finds what preg_match() finds.
     */
    #[Test]
    public function test_a_repeat_before_alternatives_that_stay_one_set_is_written_another_way(): void
    {
        $pattern = '/[a\x{2028}]*((?:\x{2028}|[ab])x|(?:[^\P{Zl}]|[ab])y)|[a\x{2028}]*xq/u';
        $subject = "\u{2028}\u{2028}xq";
        // Oracle: PCRE stops at the first alternative, on a separator, then the group of one more and an "x".
        $this->assertSame([[0, 3], [1, 3]], self::spans($pattern, $subject));

        $regex = Regex::create(['cache' => null]);
        $asItIs = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));
        $this->assertSame('[a\x{2028}]*((?:\x{2028}|[ab])x|(?:[^\P{Zl}]|[ab])y)|[a\x{2028}]*xq', $asItIs->pattern);
        $this->assertSame('(?:[a\x{2028}]+)?((?:\x{2028}|[ab]|[^\x00-\x{10FFFF}]{2})x|(?:[^\P{Zl}]|[ab])y)|[a\x{2028}]*xq', $written->pattern);

        $cases = [
            ['pattern' => $asItIs->pattern, 'flags' => $asItIs->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
            ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => array_map(static fn (string $drawn): array => [$drawn, 0], self::subjects([$subject, 'aby']))],
        ];
        foreach (['1.9.6' => [[0, 4]], '1.13.0' => [[0, 4]], 'newest' => [[0, 3], [1, 3]]] as $lock => $found) {
            $outcomes = $this->engine((string) $lock)->run($cases);

            $this->assertSame([null, null], [$outcomes[0]['error'], $outcomes[1]['error']], (string) $lock);
            $this->assertSame($found, self::found($outcomes[0]['results'][0]), 'Left as it is, in the lock of '.$lock);

            $differing = [];
            foreach (self::subjects([$subject, 'aby']) as $at => $drawn) {
                // Oracle: what preg_match() finds in the subject.
                if (self::found($outcomes[1]['results'][$at]) !== self::spans($pattern, $drawn)) {
                    $differing[] = $drawn;
                }
            }

            $this->assertSame([], \array_slice($differing, 0, 5), 'Written for regex 1.9, in the lock of '.$lock);
        }
    }

    /**
     * Alternatives the crate may read in two ways are, to the locks before
     * 1.13.2, what stands beside them: taken up by others they start as
     * the next alternative does, with a class under "(?i)" they are the
     * alternatives written with the class of every case, and after an
     * assertion their start taken out is the start of the next. Left as
     * they are, those locks read once what follows and find a longer
     * match; written for regex 1.9, every lock finds what preg_match()
     * finds.
     */
    #[Test]
    public function test_alternatives_read_in_two_ways_are_written_so_that_every_lock_reads_them_in_one(): void
    {
        $regex = Regex::create(['cache' => null]);
        foreach ([
            ['/(?:(?:(?i:é)a*|(?i:é)b)|(?i:é)(?:a*|b)c)(?:a|d)/u', 'éaacd', [[0, 3]], [[0, 5]]],
            ['/(?:[éü][0-9]1|(?i:[éü])[0-9]2)x*x|(?:[éü][0-9]1|[éüÉÜ][0-9]2)x*y/u', 'ü01xxy', [[0, 5]], [[0, 6]]],
            ['/(?:\\A(?i:é)1|\\A(?i:é)2)x*x|\\A[éÉ][12]x*y/u', 'é1xxy', [[0, 4]], [[0, 5]]],
        ] as [$pattern, $subject, $expected, $once]) {
            // Oracle: PCRE stops at the first alternative that matches.
            $this->assertSame($expected, self::spans($pattern, $subject), $pattern);

            $asItIs = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
            $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));
            $this->assertStringNotContainsString('[^\x00-\x{10FFFF}]{2}', $asItIs->pattern, $pattern);
            $this->assertStringContainsString('|[^\x00-\x{10FFFF}]{2})', $written->pattern, $pattern);

            $cases = [
                ['pattern' => $asItIs->pattern, 'flags' => $asItIs->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
                ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => array_map(static fn (string $drawn): array => [$drawn, 0], self::subjects([$subject]))],
            ];
            foreach (['1.9.6' => $once, '1.13.0' => $once, 'newest' => $expected] as $lock => $found) {
                $outcomes = $this->engine((string) $lock)->run($cases);

                $this->assertSame([null, null], [$outcomes[0]['error'], $outcomes[1]['error']], $pattern.' in the lock of '.$lock);
                $this->assertSame($found, self::found($outcomes[0]['results'][0]), $pattern.' left as it is, in the lock of '.$lock);

                $differing = [];
                foreach (self::subjects([$subject]) as $at => $drawn) {
                    // Oracle: what preg_match() finds in the subject.
                    if (self::found($outcomes[1]['results'][$at]) !== self::spans($pattern, $drawn)) {
                        $differing[] = $drawn;
                    }
                }

                $this->assertSame([], \array_slice($differing, 0, 5), $pattern.' written for regex 1.9, in the lock of '.$lock);
            }
        }
    }

    /**
     * What a property holds is what the tables of each lock say: a script
     * and its extensions are one set to the lock of 1.9.6, of Unicode 15,
     * and the Newa ones to the lock of 1.13.0 as well, where PCRE2 reads
     * two; a character Unicode 16 assigned is still among the unassigned
     * ones in the lock of 1.9.6. Left as they are, such alternatives start
     * with the same class in those locks, which read once what follows
     * and find a longer match; written for regex 1.9, every lock finds
     * what preg_match() finds.
     */
    #[Test]
    public function test_a_property_is_what_the_tables_of_each_lock_make_of_it(): void
    {
        $regex = Regex::create(['cache' => null]);
        foreach ([
            ['/\p{sc:Thai}x*x|\p{scx:Thai}x*y/u', "\u{E01}xy", '\p{sc=Thai}(?:x+)?x|\p{scx=Thai}x*y', ['1.9.6' => [[0, 3]], '1.13.0' => [[0, 2]], 'newest' => [[0, 2]]]],
            ['/\p{sc:Newa}x*x|\p{scx:Newa}x*y/u', "\u{11400}xy", '\p{sc=Newa}(?:x+)?x|\p{scx=Newa}x*y', ['1.9.6' => [[0, 3]], '1.13.0' => [[0, 3]], 'newest' => [[0, 2]]]],
            ['/\p{Cn}x*x|[\p{Cn}\x{A7DC}]x*y/u', "\u{378}xy", '\p{Cn}(?:x+)?x|[\p{Cn}\x{A7DC}]x*y', ['1.9.6' => [[0, 3]], '1.13.0' => [[0, 2]], 'newest' => [[0, 2]]]],
        ] as [$pattern, $subject, $expected, $locks]) {
            // Oracle: PCRE stops at the first alternative, on the character and an "x".
            $this->assertSame([[0, 2]], self::spans($pattern, $subject), $pattern);

            $asItIs = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
            $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));
            $this->assertStringNotContainsString('(?:x+)?', $asItIs->pattern, $pattern);
            $this->assertSame($expected, $written->pattern, $pattern);

            $cases = [
                ['pattern' => $asItIs->pattern, 'flags' => $asItIs->flags, 'whole' => false, 'subjects' => [[$subject, 0]]],
                ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => array_map(static fn (string $drawn): array => [$drawn, 0], self::subjects([$subject]))],
            ];
            foreach ($locks as $lock => $found) {
                $outcomes = $this->engine((string) $lock)->run($cases);

                $this->assertSame([null, null], [$outcomes[0]['error'], $outcomes[1]['error']], $pattern.' in the lock of '.$lock);
                $this->assertSame($found, self::found($outcomes[0]['results'][0]), $pattern.' left as it is, in the lock of '.$lock);

                $differing = [];
                foreach (self::subjects([$subject]) as $at => $drawn) {
                    // Oracle: what preg_match() finds in the subject.
                    if (self::found($outcomes[1]['results'][$at]) !== self::spans($pattern, $drawn)) {
                        $differing[] = $drawn;
                    }
                }

                $this->assertSame([], \array_slice($differing, 0, 5), $pattern.' written for regex 1.9, in the lock of '.$lock);
            }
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
     * A quantifier after "[[:<:]]" or "[[:>:]]" repeats the lookaround
     * PCRE2 reads there. Asked once or more, the edge is the edge, which
     * the crate reads from 1.10; where the match may skip it, the word
     * boundary alone is left, which the oldest lock reads too.
     */
    #[Test]
    public function test_a_quantified_word_edge_takes_what_pcre_takes(): void
    {
        $asked = [['/[[:<:]]+a/', 'ba a'], ['/[[:<:]]{2,3}a/', 'ba a'], ['/a[[:>:]]+?/', 'ab a']];
        $skipped = [['/a[[:<:]]*/', 'ab a b'], ['/[[:>:]]?b/', 'ab b'], ['/a[[:>:]]{0,2}/', 'ab a']];

        // Oracle: where PCRE finds each.
        $this->assertSame([[[3, 4]], [[3, 4]], [[3, 4]]], array_map(static fn (array $row): ?array => self::spans($row[0], $row[1]), $asked));
        $this->assertSame([[[3, 4]], [[3, 4]], [[3, 4]]], array_map(static fn (array $row): ?array => self::spans($row[0], $row[1]), $skipped));

        $regex = Regex::create(['cache' => null]);
        $cases = static function (array $rows, string $version) use ($regex): array {
            $cases = [];
            foreach ($rows as [$pattern, $subject]) {
                $written = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));
                $cases[] = ['pattern' => $written->pattern, 'flags' => $written->flags, 'whole' => false, 'subjects' => [[$subject, 0]]];
            }

            return $cases;
        };

        foreach (['1.9.6' => '1.9', '1.13.0' => '1.13.0', 'newest' => '1.13.2'] as $lock => $version) {
            foreach ($this->engine((string) $lock)->run($cases($skipped, $version)) as $index => $outcome) {
                $this->assertNull($outcome['error'], $skipped[$index][0].' in '.$lock);
                $this->assertSame([[3, 4]], $outcome['results'][0], $skipped[$index][0].' in '.$lock);
            }
        }

        foreach (['1.13.0' => '1.10', 'newest' => '1.13.2'] as $lock => $version) {
            foreach ($this->engine((string) $lock)->run($cases($asked, $version)) as $index => $outcome) {
                $this->assertNull($outcome['error'], $asked[$index][0].' in '.$lock);
                $this->assertSame([[3, 4]], $outcome['results'][0], $asked[$index][0].' in '.$lock);
            }
        }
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
