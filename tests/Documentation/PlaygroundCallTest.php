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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Call from PlaygroundDriver
 * @phpstan-import-type Matches from PlaygroundDriver
 *
 * The "call" of an answer whose visitor's call ran: the keys of the call,
 * none nullable but the lists.
 *
 * @phpstan-type VisitorCall array{function: string, flags: list<string>, returned: string, count: int|null, dump: string, dumpCut: bool, error: ?string, spelled: bool, text: string|null, replaced: list<array{string, int, int}>|null, replacedShown: int|null, replacedTotal: int|null, pieces: list<array{text: string, offset: int, captured: bool}>|null, piecesShown: int|null, piecesTotal: int|null, kept: list<array{key: int, text: string}>|null, keptShown: int|null, keptTotal: int|null, lines: list<array{start: int, end: int, unit: int, kept: bool}>|null, linesShown: int|null, linesTotal: int|null}
 *
 * The other keys of a request, as it sends them: no key is forced, and a
 * limit that is no integer is one of them on purpose.
 * @phpstan-type CallFields array{replacement?: string, flags?: list<string>, limit?: int|string}
 *
 * The match op with the visitor's call asked for: which of the five preg_*
 * functions runs, under which flags, with which replacement and which limit.
 * "call" answers what PHP returned and "callError" what the driver refused
 * to run; the sets of the match keep their shape, whatever function ran.
 * The calls of the data providers are run by PHP itself on this engine,
 * and compared answer for answer; each other expectation was read from PHP
 * before it was written.
 *
 * The `u` flag on a subject that is not UTF-8 is not asked here: such
 * bytes cannot travel in a JSON request (the helper substitutes them), so
 * bin/playground-check pins what the three functions then return on the
 * engine itself.
 *
 * Every row runs on the tree's driver over src/ and on the bundled driver
 * over the bundle's own files.
 */
#[Group('documentation')]
final class PlaygroundCallTest extends TestCase
{
    /**
     * The flags each function runs under when the request names none, in
     * the order the table of flags lists them.
     */
    private const DEFAULT_FLAGS = [
        'preg_match' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL'],
        'preg_match_all' => ['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL', 'PREG_SET_ORDER'],
        'preg_replace' => [],
        'preg_split' => [],
        'preg_grep' => [],
    ];

    /**
     * The keys only one function fills: null under the four others.
     */
    private const LISTS = [
        'preg_replace' => ['text', 'replaced', 'replacedShown', 'replacedTotal'],
        'preg_split' => ['pieces', 'piecesShown', 'piecesTotal'],
        'preg_grep' => ['kept', 'keptShown', 'keptTotal', 'lines', 'linesShown', 'linesTotal'],
    ];

    /**
     * @return iterable<string, array{driver: string, root: string}>
     */
    public static function provideDrivers(): iterable
    {
        yield from PlaygroundDriver::drivers();
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_match_without_a_function_answers_exactly_as_before(string $driver, string $root): void
    {
        $plain = PlaygroundDriver::call($driver, $root, '/(?<n>\d)(x)?/', 'a1b2');

        // The keys of today and the two the call adds: none other.
        $this->assertEqualsCanonicalizing(['protocol', 'notices', 'engine', 'input', 'engineError', 'matches', 'call', 'callError'], array_keys(self::withoutTiming($plain)));
        $this->assertSame(3, $plain['protocol']);
        $this->assertSame([], $plain['notices']);
        $this->assertSame(\PHP_VERSION, $plain['engine']['php']);
        $this->assertSame(['regexBytes' => 14, 'subjectBytes' => 4, 'truncated' => false], $plain['input']);
        $this->assertNull($plain['engineError']);

        // The sets are what the match op gives, and one key of more: an
        // absent group is no null one, each offset comes in both counts,
        // and "found" says how many occurrences the engine found.
        preg_match_all('/(?<n>\d)(x)?/', 'a1b2', $sets, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        $this->assertSame([
            'count' => 2,
            'found' => 2,
            'error' => preg_last_error_msg(),
            'shown' => 2,
            'cap' => 500,
            'names' => ['1' => 'n'],
            'sets' => [
                ['0' => ['1', 1, 1], '1' => ['1', 1, 1]],
                ['0' => ['2', 3, 3], '1' => ['2', 3, 3]],
            ],
            'marks' => [null, null],
        ], $plain['matches']);

        // The call is today's: preg_match_all under its three flags.
        $call = self::callOf($plain);
        $this->assertSame('preg_match_all', $call['function']);
        $this->assertEqualsCanonicalizing(['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL', 'PREG_SET_ORDER'], $call['flags']);
        $this->assertSame('array', $call['returned']);
        $this->assertSame(2, $call['count']);
        $this->assertSame(var_export($sets, true), $call['dump']);
        $this->assertFalse($call['dumpCut']);
        self::assertNoLists($call);
        $this->assertNull(self::callErrorOf($plain));

        // The cap of five hundred sets is where it was, and the dump of six
        // hundred sets is cut.
        $capped = PlaygroundDriver::call($driver, $root, '/a|(x)/', str_repeat('a', 600));
        $matches = self::matchesOf($capped);
        $this->assertSame(600, $matches['count']);
        $this->assertSame(500, $matches['shown']);
        $this->assertSame(500, $matches['cap']);
        $this->assertSame([], $matches['names']);
        $this->assertSame(array_map(static fn (int $at): array => [['a', $at, $at]], range(0, 499)), $matches['sets']);
        $this->assertSame(array_fill(0, 500, null), $matches['marks']);
        $cappedCall = self::callOf($capped);
        $this->assertSame('preg_match_all', $cappedCall['function']);
        $this->assertSame(600, $cappedCall['count']);
        $this->assertTrue($cappedCall['dumpCut']);

        // A pattern past its cap asks the engine for nothing, the visitor's
        // call included.
        $huge = PlaygroundDriver::call($driver, $root, '/'.str_repeat('a', 1999).'/', 'a', ['function' => 'preg_replace', 'replacement' => 'x']);
        $this->assertArrayNotHasKey('fatal', $huge);
        $this->assertNull($huge['engineError']);
        $this->assertNull($huge['matches']);
        self::assertNoCall($huge);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_preg_match_shows_the_first_set_only(string $driver, string $root): void
    {
        $payload = PlaygroundDriver::call($driver, $root, '/(?<n>\d)(x)?/', 'a1b2', ['function' => 'preg_match']);

        // preg_match_all() finds two sets in this text; the page marks the first.
        $matches = self::matchesOf($payload);
        $this->assertSame(1, $matches['count']);
        $this->assertSame(1, $matches['shown']);
        $this->assertSame(500, $matches['cap']);
        $this->assertSame(['1' => 'n'], $matches['names']);
        $this->assertSame([['0' => ['1', 1, 1], '1' => ['1', 1, 1]]], $matches['sets']);
        $this->assertSame([null], $matches['marks']);

        $call = self::callOf($payload);
        $this->assertSame('preg_match', $call['function']);
        $this->assertEqualsCanonicalizing(['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL'], $call['flags']);
        $this->assertSame('array', $call['returned']);
        $this->assertSame(1, $call['count']);
        preg_match('/(?<n>\d)(x)?/', 'a1b2', $php, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        $this->assertSame(var_export($php, true), $call['dump'], 'What preg_match() fills itself: the unmatched group null, at -1.');
        $this->assertFalse($call['dumpCut']);
        self::assertNoLists($call);
        $this->assertNull(self::callErrorOf($payload));

        // Without an occurrence: no set to mark, and the empty array PHP fills.
        $none = PlaygroundDriver::call($driver, $root, '/(?<n>\d)(x)?/', 'ab', ['function' => 'preg_match']);
        $this->assertSame(0, self::matchesOf($none)['count']);
        $this->assertSame([], self::matchesOf($none)['sets']);
        $this->assertSame([], self::matchesOf($none)['marks']);
        $call = self::callOf($none);
        $this->assertSame(0, $call['count']);
        $this->assertSame('array', $call['returned']);
        $this->assertSame(var_export([], true), $call['dump']);

        // The sets come from the match's own call, whatever flags the visitor chose.
        $bare = PlaygroundDriver::call($driver, $root, '/(?<n>\d)(x)?/', 'a1b2', ['function' => 'preg_match', 'flags' => []]);
        $this->assertSame([], self::callOf($bare)['flags']);
        $this->assertSame($matches, self::matchesOf($bare));
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_preg_replace_gives_the_text_and_the_replaced_spans(string $driver, string $root): void
    {
        $payload = PlaygroundDriver::call($driver, $root, '/(\d{4})-(\d{2})/', '2026-11-28', ['function' => 'preg_replace', 'replacement' => '$2/$1']);

        $call = self::callOf($payload);
        $this->assertSame('preg_replace', $call['function']);
        $this->assertSame([], $call['flags']);
        $this->assertSame('string', $call['returned']);
        $this->assertSame(1, $call['count']);
        $this->assertSame(var_export('11/2026-28', true), $call['dump']);
        $this->assertFalse($call['dumpCut']);
        $this->assertSame('11/2026-28', $call['text']);
        // The text inserted, where it starts in the resulting text in bytes,
        // and the same offset in UTF-16 units.
        $this->assertSame([['11/2026', 0, 0]], $call['replaced']);
        $this->assertSame(1, $call['replacedShown']);
        $this->assertSame(1, $call['replacedTotal']);
        self::assertNoLists($call, 'preg_split', 'preg_grep');
        $this->assertNull(self::callErrorOf($payload));
        // The sets stay the match's own: one occurrence, as with no function asked.
        $this->assertSame(1, self::matchesOf($payload)['count']);

        // A four-byte character before the spans: byte 4 is unit 2, and the
        // second span starts at byte 8, unit 5.
        $units = PlaygroundDriver::call($driver, $root, '/a/', '😀a a', ['function' => 'preg_replace', 'replacement' => 'é$0']);
        $call = self::callOf($units);
        $this->assertSame('😀éa éa', $call['text']);
        $this->assertSame([['éa', 4, 2], ['éa', 8, 5]], $call['replaced']);
        $this->assertSame(2, $call['replacedShown']);
        $this->assertSame(2, $call['replacedTotal']);
        $this->assertSame(2, $call['count']);

        // The limit says how many occurrences are touched; the sets stay every
        // occurrence's.
        $touched = PlaygroundDriver::call($driver, $root, '/a/', '😀a a', ['function' => 'preg_replace', 'replacement' => 'é$0', 'limit' => 1]);
        $this->assertSame(2, self::matchesOf($touched)['count']);
        $one = self::callOf($touched);
        $this->assertSame('😀éa a', $one['text']);
        $this->assertSame([['éa', 4, 2]], $one['replaced']);
        $this->assertSame(1, $one['replacedShown']);
        $this->assertSame(1, $one['replacedTotal']);
        $this->assertSame(1, $one['count']);

        // Zero replaces nothing: PHP's $count is 0.
        $zero = self::callOf(PlaygroundDriver::call($driver, $root, '/a/', '😀a a', ['function' => 'preg_replace', 'replacement' => 'é$0', 'limit' => 0]));
        $this->assertSame('😀a a', $zero['text']);
        $this->assertSame([], $zero['replaced']);
        $this->assertSame(0, $zero['replacedShown']);
        $this->assertSame(0, $zero['replacedTotal']);
        $this->assertSame(0, $zero['count']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_preg_split_gives_the_pieces_with_their_offsets(string $driver, string $root): void
    {
        $payload = PlaygroundDriver::call($driver, $root, '/(\d{4})-(\d{2})/', 'a2026-11-28b', ['function' => 'preg_split']);

        $call = self::callOf($payload);
        $this->assertSame('preg_split', $call['function']);
        $this->assertSame([], $call['flags']);
        $this->assertSame('array', $call['returned']);
        $this->assertSame(2, $call['count']);
        $this->assertSame(var_export(['a', '-28b'], true), $call['dump']);
        $this->assertFalse($call['dumpCut']);
        $this->assertSame([
            ['text' => 'a', 'offset' => 0, 'captured' => false],
            ['text' => '-28b', 'offset' => 8, 'captured' => false],
        ], $call['pieces'], 'The offsets are bytes in the subject.');
        $this->assertSame(2, $call['piecesShown']);
        $this->assertSame(2, $call['piecesTotal']);
        self::assertNoLists($call, 'preg_replace', 'preg_grep');
        $this->assertNull(self::callErrorOf($payload));
        // The sets are the separators: one here.
        $this->assertSame(1, self::matchesOf($payload)['count']);

        // The captures of the separator are pieces of their own.
        $captured = PlaygroundDriver::call($driver, $root, '/(\d{4})-(\d{2})/', 'a2026-11-28b', ['function' => 'preg_split', 'flags' => ['PREG_SPLIT_DELIM_CAPTURE']]);
        $call = self::callOf($captured);
        $this->assertEqualsCanonicalizing(['PREG_SPLIT_DELIM_CAPTURE'], $call['flags']);
        $this->assertSame(4, $call['count']);
        $this->assertSame(var_export(['a', '2026', '11', '-28b'], true), $call['dump']);
        $this->assertSame([
            ['text' => 'a', 'offset' => 0, 'captured' => false],
            ['text' => '2026', 'offset' => 1, 'captured' => true],
            ['text' => '11', 'offset' => 6, 'captured' => true],
            ['text' => '-28b', 'offset' => 8, 'captured' => false],
        ], $call['pieces']);
        $this->assertSame(4, $call['piecesShown']);
        $this->assertSame(4, $call['piecesTotal']);

        // A limit of 2 leaves one separator to mark: the sets stop at limit - 1.
        $two = PlaygroundDriver::call($driver, $root, '/,/', 'a,b,c,d,e', ['function' => 'preg_split', 'limit' => 2]);
        $call = self::callOf($two);
        $this->assertSame(2, $call['count']);
        $this->assertSame([
            ['text' => 'a', 'offset' => 0, 'captured' => false],
            ['text' => 'b,c,d,e', 'offset' => 2, 'captured' => false],
        ], $call['pieces']);
        $this->assertSame(2, $call['piecesTotal']);
        $matches = self::matchesOf($two);
        $this->assertSame(1, $matches['count']);
        $this->assertSame(1, $matches['shown']);
        $this->assertSame([[[',', 1, 1]]], $matches['sets'], 'The first separator only: the comma at byte 1.');
        $this->assertSame([null], $matches['marks']);

        // A limit of 1 is the whole text in one piece: no separator to mark.
        $whole = PlaygroundDriver::call($driver, $root, '/,/', 'a,b,c,d,e', ['function' => 'preg_split', 'limit' => 1]);
        $call = self::callOf($whole);
        $this->assertSame([['text' => 'a,b,c,d,e', 'offset' => 0, 'captured' => false]], $call['pieces']);
        $this->assertSame(1, $call['piecesTotal']);
        $this->assertSame(0, self::matchesOf($whole)['count']);
        $this->assertSame([], self::matchesOf($whole)['sets']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_preg_grep_reads_the_lines_of_the_text_and_keeps_the_keys(string $driver, string $root): void
    {
        // The text ends with a newline: its last line is empty, as in PHP.
        $payload = PlaygroundDriver::call($driver, $root, '/an/', "apple\nbanana\ncherry\n", ['function' => 'preg_grep']);

        $call = self::callOf($payload);
        $this->assertSame('preg_grep', $call['function']);
        $this->assertSame([], $call['flags']);
        $this->assertSame('array', $call['returned']);
        $this->assertSame(1, $call['count']);
        $this->assertSame(var_export([1 => 'banana'], true), $call['dump'], 'The key is the line\'s: 1, not 0.');
        $this->assertFalse($call['dumpCut']);
        $this->assertSame([['key' => 1, 'text' => 'banana']], $call['kept']);
        $this->assertSame(1, $call['keptShown']);
        $this->assertSame(1, $call['keptTotal']);
        // Each line of the text: its bytes in the subject, its start in
        // UTF-16 units, and whether preg_grep() kept it.
        $this->assertSame([
            ['start' => 0, 'end' => 5, 'unit' => 0, 'kept' => false],
            ['start' => 6, 'end' => 12, 'unit' => 6, 'kept' => true],
            ['start' => 13, 'end' => 19, 'unit' => 13, 'kept' => false],
            ['start' => 20, 'end' => 20, 'unit' => 20, 'kept' => false],
        ], $call['lines']);
        $this->assertSame(4, $call['linesShown']);
        $this->assertSame(4, $call['linesTotal']);
        self::assertNoLists($call, 'preg_replace', 'preg_split');
        $this->assertNull(self::callErrorOf($payload));

        // What the pattern leaves out, the last empty line included.
        $inverted = self::callOf(PlaygroundDriver::call($driver, $root, '/an/', "apple\nbanana\ncherry\n", ['function' => 'preg_grep', 'flags' => ['PREG_GREP_INVERT']]));
        $this->assertEqualsCanonicalizing(['PREG_GREP_INVERT'], $inverted['flags']);
        $this->assertSame(3, $inverted['count']);
        $this->assertSame(var_export([0 => 'apple', 2 => 'cherry', 3 => ''], true), $inverted['dump']);
        $this->assertSame([
            ['key' => 0, 'text' => 'apple'],
            ['key' => 2, 'text' => 'cherry'],
            ['key' => 3, 'text' => ''],
        ], $inverted['kept']);
        $this->assertSame(3, $inverted['keptShown']);
        $this->assertSame(3, $inverted['keptTotal']);
        $lines = $inverted['lines'];
        $this->assertNotNull($lines);
        $this->assertSame([true, false, true, true], array_map(static fn (array $line): bool => $line['kept'], $lines));
        $this->assertSame(4, $inverted['linesShown']);
        $this->assertSame(4, $inverted['linesTotal']);

        // Two-byte characters: byte 3 is unit 2.
        $utf8 = self::callOf(PlaygroundDriver::call($driver, $root, '/é/u', "é\nà\n", ['function' => 'preg_grep']));
        $this->assertSame([['key' => 0, 'text' => 'é']], $utf8['kept']);
        $this->assertSame([
            ['start' => 0, 'end' => 2, 'unit' => 0, 'kept' => true],
            ['start' => 3, 'end' => 5, 'unit' => 2, 'kept' => false],
            ['start' => 6, 'end' => 6, 'unit' => 4, 'kept' => false],
        ], $utf8['lines']);

        // An empty text is one empty line, which nothing matching "a" keeps.
        $empty = self::callOf(PlaygroundDriver::call($driver, $root, '/a/', '', ['function' => 'preg_grep']));
        $this->assertSame(0, $empty['count']);
        $this->assertSame(var_export([], true), $empty['dump']);
        $this->assertSame([], $empty['kept']);
        $this->assertSame(0, $empty['keptShown']);
        $this->assertSame(0, $empty['keptTotal']);
        $this->assertSame([['start' => 0, 'end' => 0, 'unit' => 0, 'kept' => false]], $empty['lines']);
        $this->assertSame(1, $empty['linesShown']);
        $this->assertSame(1, $empty['linesTotal']);

        // preg_grep() reads the lines; the sets stay the match's own over the
        // whole text: a pattern across a newline keeps no line, and is found.
        $across = PlaygroundDriver::call($driver, $root, "/e\nb/", "apple\nbanana\n", ['function' => 'preg_grep']);
        $this->assertSame(0, self::callOf($across)['count']);
        $this->assertSame(1, self::matchesOf($across)['count']);
    }

    /**
     * A flag of another function, on both drivers.
     *
     * @return iterable<string, array{driver: string, root: string, function: string, flags: list<string>, flag: string, fields: array<string, mixed>}>
     */
    public static function provideFlagsNotTakenOnDrivers(): iterable
    {
        foreach (PlaygroundDriver::drivers() as $driverLabel => $driver) {
            foreach (self::provideFlagsNotTaken() as $label => $row) {
                yield $label.' on the '.$driverLabel => $driver + $row;
            }
        }
    }

    /**
     * @return iterable<string, array{function: string, flags: list<string>, flag: string, fields: array<string, mixed>}>
     */
    public static function provideFlagsNotTaken(): iterable
    {
        // preg_match() refuses PREG_SET_ORDER with a ValueError, on every
        // release; preg_replace()'s fourth argument is its limit, where
        // PREG_GREP_INVERT would read as 1.
        yield 'PREG_SET_ORDER on preg_match' => ['function' => 'preg_match', 'flags' => ['PREG_OFFSET_CAPTURE', 'PREG_SET_ORDER'], 'flag' => 'PREG_SET_ORDER', 'fields' => []];
        yield 'PREG_GREP_INVERT on preg_replace' => ['function' => 'preg_replace', 'flags' => ['PREG_GREP_INVERT'], 'flag' => 'PREG_GREP_INVERT', 'fields' => ['replacement' => 'b']];
        yield 'PREG_OFFSET_CAPTURE on preg_split' => ['function' => 'preg_split', 'flags' => ['PREG_OFFSET_CAPTURE'], 'flag' => 'PREG_OFFSET_CAPTURE', 'fields' => []];
        yield 'PREG_SET_ORDER on preg_grep' => ['function' => 'preg_grep', 'flags' => ['PREG_SET_ORDER'], 'flag' => 'PREG_SET_ORDER', 'fields' => []];
        yield 'PREG_SPLIT_NO_EMPTY on preg_match_all' => ['function' => 'preg_match_all', 'flags' => ['PREG_UNMATCHED_AS_NULL', 'PREG_SPLIT_NO_EMPTY'], 'flag' => 'PREG_SPLIT_NO_EMPTY', 'fields' => []];
        yield 'a name no function takes' => ['function' => 'preg_split', 'flags' => ['PREG_NOPE'], 'flag' => 'PREG_NOPE', 'fields' => []];
    }

    /**
     * @param list<string>         $flags
     * @param array<string, mixed> $fields
     */
    #[Test]
    #[DataProvider('provideFlagsNotTakenOnDrivers')]
    public function test_a_flag_the_function_does_not_take_is_a_call_error_not_a_fatal(string $driver, string $root, string $function, array $flags, string $flag, array $fields): void
    {
        $refused = PlaygroundDriver::call($driver, $root, '/a/', 'a a a', ['function' => $function, 'flags' => $flags] + $fields);

        $this->assertArrayNotHasKey('fatal', $refused);
        $this->assertSame(sprintf('"%s" is not a flag of %s().', $flag, $function), self::callErrorOf($refused));
        self::assertNoCall($refused);
        $this->assertNull($refused['engineError']);
        // The sets answer as they do with no function asked: three, in both counts.
        $matches = self::matchesOf($refused);
        $this->assertSame(3, $matches['count']);
        $this->assertSame([
            [['a', 0, 0]],
            [['a', 2, 2]],
            [['a', 4, 4]],
        ], $matches['sets']);
        $this->assertSame([null, null, null], $matches['marks']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_two_order_flags_at_once_are_a_call_error_not_a_fatal(string $driver, string $root): void
    {
        // Each order flag is preg_match_all()'s, so the table lets both
        // through: the engine alone refuses them together, with a ValueError.
        $refused = null;

        try {
            self::engineCall('preg_match_all', ['PREG_SET_ORDER', 'PREG_PATTERN_ORDER'], '/a/', 'a a a', '', -1);
        } catch (\ValueError $e) {
            $refused = $e->getMessage();
        }
        $this->assertSame('preg_match_all(): Argument #4 ($flags) must be a PREG_* constant', $refused);

        $payload = PlaygroundDriver::call($driver, $root, '/a/', 'a a a', ['function' => 'preg_match_all', 'flags' => ['PREG_SET_ORDER', 'PREG_PATTERN_ORDER']]);

        $this->assertArrayNotHasKey('fatal', $payload);
        $this->assertSame($refused, self::callErrorOf($payload), 'The engine\'s own words.');
        self::assertNoCall($payload);
        $this->assertNull($payload['engineError']);
        // The sets answer as they do with no function asked.
        $matches = self::matchesOf($payload);
        $this->assertSame(3, $matches['count']);
        $this->assertSame([
            [['a', 0, 0]],
            [['a', 2, 2]],
            [['a', 4, 4]],
        ], $matches['sets']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_an_unknown_function_reads_as_match_all(string $driver, string $root): void
    {
        $plain = PlaygroundDriver::call($driver, $root, '/(?<n>\d)/', 'a1b2');
        $this->assertSame('preg_match_all', self::callOf($plain)['function']);
        $this->assertEqualsCanonicalizing(['PREG_OFFSET_CAPTURE', 'PREG_UNMATCHED_AS_NULL', 'PREG_SET_ORDER'], self::callOf($plain)['flags']);
        $this->assertSame(2, self::matchesOf($plain)['count']);

        // A preg_* function the page does not serve, an empty name, and a
        // name that is no string: the answer is the one of no function.
        foreach (['preg_filter', '', 42] as $unknown) {
            $answer = PlaygroundDriver::call($driver, $root, '/(?<n>\d)/', 'a1b2', ['function' => $unknown]);
            $this->assertSame(self::withoutTiming($plain), self::withoutTiming($answer), var_export($unknown, true).' reads as preg_match_all.');
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_replacement_over_the_cap_and_a_result_over_the_cap_are_refused_before_the_engine(string $driver, string $root): void
    {
        $overTheReplacement = 'The replacement is over 2000 bytes.';
        $overTheResult = 'The replacement would produce more than 1000000 bytes: lower the limit.';

        // 2000 bytes is the cap of the replacement, bytes and not
        // characters: one more is refused.
        $this->assertSame([2001, 2002], [\strlen(str_repeat('b', 2001)), \strlen(str_repeat('é', 1001))]);
        foreach ([str_repeat('b', 2001), str_repeat('é', 1001)] as $over) {
            $this->assertRefused($driver, $root, '/a/', 'a', ['function' => 'preg_replace', 'replacement' => $over], $overTheReplacement);
        }
        $atTheCap = PlaygroundDriver::call($driver, $root, '/a/', 'a', ['function' => 'preg_replace', 'replacement' => str_repeat('é', 1000)]);
        $this->assertNull(self::callErrorOf($atTheCap));
        $call = self::callOf($atTheCap);
        $this->assertSame(str_repeat('é', 1000), $call['text']);
        $this->assertSame([[str_repeat('é', 1000), 0, 0]], $call['replaced']);

        // The result is bounded before the engine is asked, from the sets the
        // match already gathered: /(?=(.*))/ replaced by X$1 returns 2 005 001
        // bytes for a subject of 2 000, as PHP itself answers here.
        $subject = str_repeat('a', 2000);
        $this->assertSame(2005001, \strlen((string) preg_replace('/(?=(.*))/', 'X$1', $subject)));
        $measured = $this->assertRefused($driver, $root, '/(?=(.*))/', $subject, ['function' => 'preg_replace', 'replacement' => 'X$1'], $overTheResult);
        $this->assertSame(2001, self::matchesOf($measured)['count'], 'The match ran: its sets are what the bound is made of.');

        // Lowering the limit is what the sentence proposes: the bound counts
        // the occurrences the replacement will touch.
        $lowered = PlaygroundDriver::call($driver, $root, '/(?=(.*))/', $subject, ['function' => 'preg_replace', 'replacement' => 'X$1', 'limit' => 10]);
        $call = self::callOf($lowered);
        $this->assertNull(self::callErrorOf($lowered));
        $this->assertSame(10, $call['count']);
        $this->assertIsString($call['text']);
        $this->assertSame(21965, \strlen($call['text']), 'PHP itself returns 21 965 bytes for the same call.');
        $this->assertSame(10, $call['replacedShown']);
        $this->assertSame(10, $call['replacedTotal']);

        // 1 000 000 bytes is the cap of the result: a look-ahead inserts
        // nothing of the subject, so the text is exactly what was bounded.
        $thousand = str_repeat('a', 1000);
        $this->assertSame(1000000, \strlen((string) preg_replace('/(?=a)/', str_repeat('x', 999), $thousand)));
        $exact = PlaygroundDriver::call($driver, $root, '/(?=a)/', $thousand, ['function' => 'preg_replace', 'replacement' => str_repeat('x', 999)]);
        $call = self::callOf($exact);
        $this->assertNull(self::callErrorOf($exact));
        $this->assertIsString($call['text']);
        $this->assertSame(1000000, \strlen($call['text']));
        $this->assertSame(1000, $call['count']);
        $this->assertSame(1000, $call['replacedTotal']);
        $this->assertSame(500, $call['replacedShown']);
        $this->assertTrue($call['dumpCut']);
        $this->assertLessThanOrEqual(20000, \strlen($call['dump']), 'A dump is cut at 20 000 bytes.');
        $this->assertSame(1001000, \strlen((string) preg_replace('/(?=a)/', str_repeat('x', 1000), $thousand)));
        $this->assertRefused($driver, $root, '/(?=a)/', $thousand, ['function' => 'preg_replace', 'replacement' => str_repeat('x', 1000)], $overTheResult);

        // A replacement that repeats its captures goes past what the bound
        // estimated: the text PHP returned is checked all the same.
        $repeated = str_repeat('$1', 100).'x';
        $this->assertSame(1000100, \strlen((string) preg_replace('/(.{100})/s', $repeated, str_repeat('a', 10000))));
        $this->assertRefused($driver, $root, '/(.{100})/s', str_repeat('a', 10000), ['function' => 'preg_replace', 'replacement' => $repeated], $overTheResult);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_warning_php_prints_is_the_engine_error(string $driver, string $root): void
    {
        // What PHP does of it: null, and a warning naming the function.
        $regex = '/foo/g';
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning ??= $message;

            return true;
        });

        try {
            $returned = self::engineCall('preg_replace', [], $regex, 'foo foo', 'x', -1)['dumped'];
        } finally {
            restore_error_handler();
        }
        $this->assertNull($returned);
        $this->assertNotNull($warning);
        $this->assertStringStartsWith('preg_replace(): ', $warning);

        $payload = PlaygroundDriver::call($driver, $root, $regex, 'foo foo', ['function' => 'preg_replace', 'replacement' => 'x']);

        $this->assertArrayNotHasKey('fatal', $payload);
        // The warning's text, without the frame of the function: never the
        // "Internal error" of preg_last_error_msg().
        $this->assertSame(substr($warning, \strlen('preg_replace(): ')), $payload['engineError']);
        $this->assertSame("Unknown modifier 'g'", $payload['engineError']);
        $this->assertNull($payload['matches']);
        self::assertNoCall($payload);
        $this->assertNull(self::callErrorOf($payload));
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_shown_lists_are_capped_at_five_hundred(string $driver, string $root): void
    {
        // The empty pattern splits 600 bytes into 602 pieces.
        $split = self::callOf(PlaygroundDriver::call($driver, $root, '//', str_repeat('a', 600), ['function' => 'preg_split']));
        $this->assertSame(602, $split['count']);
        $this->assertSame(602, $split['piecesTotal']);
        $this->assertSame(500, $split['piecesShown']);
        $pieces = $split['pieces'];
        $this->assertNotNull($pieces);
        $this->assertCount(500, $pieces);
        $this->assertSame(['text' => '', 'offset' => 0, 'captured' => false], $pieces[0]);
        $this->assertSame(['text' => 'a', 'offset' => 498, 'captured' => false], $pieces[499], 'The first five hundred are the ones shown.');
        $this->assertTrue($split['dumpCut'], 'Past the hundred elements a level of the dump shows.');
        $this->assertLessThanOrEqual(20000, \strlen($split['dump']));

        $replaced = self::callOf(PlaygroundDriver::call($driver, $root, '/a/', str_repeat('a', 600), ['function' => 'preg_replace', 'replacement' => 'b']));
        $this->assertSame(600, $replaced['count']);
        $this->assertSame(600, $replaced['replacedTotal']);
        $this->assertSame(500, $replaced['replacedShown']);
        $spans = $replaced['replaced'];
        $this->assertNotNull($spans);
        $this->assertCount(500, $spans);
        $this->assertSame(['b', 499, 499], $spans[499]);
        $this->assertSame(str_repeat('b', 600), $replaced['text'], 'The text itself is whole.');
        $this->assertFalse($replaced['dumpCut'], 'A string of 600 bytes is under the 20 000 bytes of the dump.');

        // 600 lines, and the empty one the last newline leaves.
        $grep = self::callOf(PlaygroundDriver::call($driver, $root, '/a/', str_repeat("a\n", 600), ['function' => 'preg_grep']));
        $this->assertSame(600, $grep['count']);
        $this->assertSame(600, $grep['keptTotal']);
        $this->assertSame(500, $grep['keptShown']);
        $kept = $grep['kept'];
        $this->assertNotNull($kept);
        $this->assertCount(500, $kept);
        $this->assertSame(['key' => 499, 'text' => 'a'], $kept[499]);
        $this->assertSame(601, $grep['linesTotal']);
        $this->assertSame(500, $grep['linesShown']);
        $lines = $grep['lines'];
        $this->assertNotNull($lines);
        $this->assertCount(500, $lines);
        $this->assertSame(['start' => 998, 'end' => 999, 'unit' => 998, 'kept' => true], $lines[499]);
        $this->assertTrue($grep['dumpCut']);
        $this->assertLessThanOrEqual(20000, \strlen($grep['dump']));
    }

    /**
     * The visitor's calls on both drivers.
     *
     * @return iterable<string, array{driver: string, root: string, function: string, flags: list<string>, regex: string, subject: string, fields: CallFields, phpLimit: int, ini: list<string>}>
     */
    public static function provideCallsOnDrivers(): iterable
    {
        foreach (PlaygroundDriver::drivers() as $driverLabel => $driver) {
            foreach (self::provideCalls() as $label => $row) {
                yield $label.' on the '.$driverLabel => $driver + $row;
            }
        }
    }

    /**
     * @return iterable<string, array{function: string, flags: list<string>, regex: string, subject: string, fields: CallFields, phpLimit: int, ini: list<string>}>
     */
    public static function provideCalls(): iterable
    {
        $named = '/(?<n>\d)(x)?/';
        $both = self::DEFAULT_FLAGS['preg_match'];
        $three = self::DEFAULT_FLAGS['preg_match_all'];

        // The five functions, as the page asks for them.
        yield 'preg_match, its two flags by default' => self::visitorCall('preg_match', $both, $named, 'a1b2');
        yield 'preg_match_all, its three flags by default' => self::visitorCall('preg_match_all', $three, $named, 'a1b2');
        yield 'preg_replace, no flag by default' => self::visitorCall('preg_replace', [], '/\d/', 'a1b22', ['replacement' => '[$0]']);
        yield 'preg_split, no flag by default' => self::visitorCall('preg_split', [], '/,\s*/', 'a, b,c');
        yield 'preg_grep, no flag by default' => self::visitorCall('preg_grep', [], '/a/', "a\nb\nab");

        // The flags: asked, or none at all.
        yield 'preg_match, no flag at all' => self::visitorCall('preg_match', [], $named, 'a1b2', ['flags' => []]);
        yield 'preg_match_all, in pattern order' => self::visitorCall('preg_match_all', ['PREG_PATTERN_ORDER', ...$both], $named, 'a1b2', ['flags' => ['PREG_PATTERN_ORDER', ...$both]]);
        yield 'preg_match_all, on the empty pattern' => self::visitorCall('preg_match_all', $three, '//', 'ab');
        yield 'preg_split, without the empty pieces' => self::visitorCall('preg_split', ['PREG_SPLIT_NO_EMPTY'], '/,\s*/', 'a, b,,c', ['flags' => ['PREG_SPLIT_NO_EMPTY']]);
        yield 'preg_split, its pieces with their offsets' => self::visitorCall('preg_split', ['PREG_SPLIT_OFFSET_CAPTURE'], '/,/', 'a,b', ['flags' => ['PREG_SPLIT_OFFSET_CAPTURE']]);

        // The limit: -1, 0, 1, a huge one, and what is not an integer. The
        // seventh argument is the limit PHP itself receives.
        yield 'preg_replace, with limit -1' => self::visitorCall('preg_replace', [], '/\d/', 'a1b22', ['replacement' => '[$0]', 'limit' => -1], -1);
        yield 'preg_replace, with limit 0' => self::visitorCall('preg_replace', [], '/\d/', 'a1b22', ['replacement' => '[$0]', 'limit' => 0], 0);
        yield 'preg_replace, with limit 1' => self::visitorCall('preg_replace', [], '/\d/', 'a1b22', ['replacement' => '[$0]', 'limit' => 1], 1);
        yield 'preg_replace, with a limit below -1' => self::visitorCall('preg_replace', [], '/\d/', 'a1b22', ['replacement' => '[$0]', 'limit' => -5], -1);
        yield 'preg_replace, with a limit that is not an integer' => self::visitorCall('preg_replace', [], '/\d/', 'a1b22', ['replacement' => '[$0]', 'limit' => '2'], -1);
        yield 'preg_split, with limit 0' => self::visitorCall('preg_split', [], '/,/', 'a,b,c,d,e', ['limit' => 0], 0);
        yield 'preg_split, with limit 1' => self::visitorCall('preg_split', [], '/,/', 'a,b,c,d,e', ['limit' => 1], 1);
        yield 'preg_split, with a huge limit' => self::visitorCall('preg_split', [], '/,/', 'a,b,c,d,e', ['limit' => 1000000000], 1000000000);
        yield 'preg_match, with a limit it does not take' => self::visitorCall('preg_match', $both, $named, 'a1b2', ['limit' => 3], -1);

        // The empty pattern, its empty pieces, and a text without an occurrence.
        yield 'preg_replace, on the empty pattern' => self::visitorCall('preg_replace', [], '//', 'ab', ['replacement' => '-']);
        yield 'preg_split, on the empty pattern' => self::visitorCall('preg_split', [], '//', 'ab');
        yield 'preg_split, before every character' => self::visitorCall('preg_split', [], '/(?=.)/', 'ab');
        yield 'preg_split, that finds nothing' => self::visitorCall('preg_split', [], '/,/', 'abc');

        // A subject in UTF-8: the offsets stay bytes.
        yield 'preg_split, on a subject in UTF-8' => self::visitorCall('preg_split', [], '/,/', 'é,à');

        // The references of a replacement are the engine's: $1, ${1} and \1
        // refer, \\1 writes \1, \$1 writes $1, ${1}0 writes 70, $10 past the
        // groups writes nothing, ${nom} and $nom stay as written.
        $forms = <<<'REPLACEMENT'
            $1|${1}|\1|\\1|\$1|${1}0|$10|${nom}|$nom
            REPLACEMENT;
        yield 'preg_replace, on every form of a reference' => self::visitorCall('preg_replace', [], '/(\d)/', '7', ['replacement' => $forms]);

        // A run the engine gives up on: PHP returns false or null, and the
        // count is null, whatever PHP put in its $count.
        $givesUp = ['pcre.backtrack_limit=100000', 'pcre.jit=0'];
        $hostile = '/(a+)+$/';
        $attacked = str_repeat('a', 30).'b';
        yield 'preg_match, a run the engine gives up on' => self::visitorCall('preg_match', $both, $hostile, $attacked, [], -1, $givesUp);
        yield 'preg_match_all, a run the engine gives up on' => self::visitorCall('preg_match_all', $three, $hostile, $attacked, [], -1, $givesUp);
        yield 'preg_replace, a run the engine gives up on' => self::visitorCall('preg_replace', [], $hostile, $attacked, ['replacement' => 'x'], -1, $givesUp);
        yield 'preg_split, a run the engine gives up on' => self::visitorCall('preg_split', [], $hostile, $attacked, [], -1, $givesUp);
        yield 'preg_grep, a run the engine gives up on' => self::visitorCall('preg_grep', [], $hostile, $attacked, [], -1, $givesUp);
    }

    /**
     * @param list<string> $flags  the names, as the engine applies them
     * @param CallFields   $fields the other keys of the request, as it sends them
     * @param list<string> $ini    the PCRE settings of the request
     */
    #[Test]
    #[DataProvider('provideCallsOnDrivers')]
    public function test_every_function_runs_with_its_own_flags_and_returns_what_php_returns(string $driver, string $root, string $function, array $flags, string $regex, string $subject, array $fields, int $phpLimit, array $ini): void
    {
        $replacement = $fields['replacement'] ?? '';
        $engine = self::underIni($ini, static fn (): array => self::engineCall($function, $flags, $regex, $subject, $replacement, $phpLimit));
        $payload = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => $function] + $fields, $ini);

        $this->assertArrayNotHasKey('fatal', $payload);
        $this->assertNull($payload['engineError']);
        $this->assertNull(self::callErrorOf($payload));

        $call = self::callOf($payload);
        $this->assertSame($function, $call['function']);
        $this->assertEqualsCanonicalizing($flags, $call['flags']);
        $this->assertSame(self::nature($engine['dumped']), $call['returned'], '"returned" names what "dump" shows.');
        $this->assertSame($engine['count'], $call['count']);
        $this->assertSame(var_export($engine['dumped'], true), $call['dump']);
        $this->assertFalse($call['dumpCut']);

        // Only the function that owns a list fills it.
        foreach (self::LISTS as $owner => $keys) {
            if ($owner === $function) {
                continue;
            }
            foreach ($keys as $key) {
                $this->assertNull($call[$key], sprintf('"%s" is %s\'s.', $key, $owner));
            }
        }

        if ('preg_replace' === $function && null !== $engine['count']) {
            $this->assertSame($engine['dumped'], $call['text']);
            $this->assertSame($engine['count'], $call['replacedTotal']);
            $this->assertSame(min($engine['count'], 500), $call['replacedShown']);
            $shown = $call['replaced'];
            $this->assertNotNull($shown);
            $this->assertCount(min($engine['count'], 500), $shown);
        }

        // The pieces are the split with its offsets, as PHP gives them
        // under PREG_SPLIT_OFFSET_CAPTURE.
        if ('preg_split' === $function && null !== $engine['pieces']) {
            $pieces = $call['pieces'];
            $this->assertNotNull($pieces);
            $this->assertSame(\count($engine['pieces']), $call['piecesTotal']);
            $this->assertSame(min(\count($engine['pieces']), 500), $call['piecesShown']);
            $this->assertCount(min(\count($engine['pieces']), 500), $pieces);
            foreach (array_slice($engine['pieces'], 0, 500) as $at => [$text, $offset]) {
                $this->assertSame(['text' => $text, 'offset' => $offset, 'captured' => false], $pieces[$at], 'piece '.$at);
            }
        }

        // The kept lines are preg_grep()'s array, its keys kept; the lines
        // are those of explode("\n", $text), the last empty one included.
        if ('preg_grep' === $function && null !== $engine['kept']) {
            $kept = [];
            foreach (array_slice($engine['kept'], 0, 500, true) as $key => $text) {
                $kept[] = ['key' => $key, 'text' => $text];
            }
            $shown = $call['kept'];
            $this->assertNotNull($shown);
            $this->assertSame($kept, $shown);
            $this->assertSame(\count($engine['kept']), $call['keptTotal']);
            $this->assertSame(min(\count($engine['kept']), 500), $call['keptShown']);
            $lines = explode("\n", $subject);
            $this->assertSame(\count($lines), $call['linesTotal']);
            $this->assertSame(min(\count($lines), 500), $call['linesShown']);
        }
    }

    /**
     * The bound taken before preg_replace() must hold whatever the
     * replacement writes: a reference repeats a capture, so the bound
     * counts every reference, not each capture once. Measured: under a
     * memory limit of 128M, the engine died building 480 010 000 bytes
     * while the bound had counted 970 000.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_bound_before_a_replacement_counts_every_reference(string $driver, string $root): void
    {
        $payload = PlaygroundDriver::call($driver, $root, '/(?=(.{2000}))(?<!.{240})/', str_repeat('a', 10000), ['function' => 'preg_replace', 'replacement' => str_repeat('$1', 1000)], ['memory_limit=128M']);

        $this->assertArrayNotHasKey('fatal', $payload, 'The bound refuses before the engine builds the text: no memory limit is hit.');
        $this->assertNull($payload['engineError']);
        $this->assertNull($payload['call']);
        $this->assertSame('The replacement would produce more than 1000000 bytes: lower the limit.', $payload['callError']);
    }

    /**
     * The bound before preg_replace() is the size of the result, not more:
     * the bytes a match takes out of the text are not counted twice. Each
     * row is a result that fits the cap, the first by exactly its size.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_replacement_whose_result_fits_the_cap_is_not_refused(string $driver, string $root): void
    {
        foreach ([
            'exactly the cap' => ['/a/', str_repeat('a', 1000), str_repeat('x', 1000)],
            '999 bytes under the cap' => ['/a/', str_repeat('a', 1000).'b', str_repeat('x', 999)],
            'one byte under the cap' => ['/a/', str_repeat('a', 1000).str_repeat('b', 999), str_repeat('x', 999)],
        ] as $label => [$regex, $subject, $replacement]) {
            $expected = preg_replace($regex, $replacement, $subject);
            $this->assertIsString($expected);
            $this->assertLessThanOrEqual(1000000, \strlen($expected), $label.': the oracle itself, the result fits.');

            $payload = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_replace', 'replacement' => $replacement]);
            $this->assertNull($payload['callError'], $label.': PHP returns '.\strlen($expected).' bytes for this call, and the cap is 1 000 000; refused by: '.(string) $payload['callError']);
            $call = $payload['call'];
            $this->assertIsArray($call);
            $this->assertSame($expected, $call['text']);
        }
    }

    /**
     * The sets say how many occurrences the engine found, whatever the
     * function then shows: the first alone for preg_match, the separators
     * of a split. A check made elsewhere on the page (the translation of a
     * pattern into JavaScript, tried in the browser) counts every
     * occurrence, and read the number of the sets shown.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_sets_say_how_many_occurrences_the_engine_found_whatever_the_function(string $driver, string $root): void
    {
        foreach ([
            'preg_match, the first set alone' => ['function' => 'preg_match', 'count' => 1],
            'preg_match_all, every set' => ['function' => 'preg_match_all', 'count' => 3],
            'preg_replace, every occurrence' => ['function' => 'preg_replace', 'fields' => ['replacement' => 'b'], 'count' => 3],
            'preg_split, no separator cut on under the limit 1' => ['function' => 'preg_split', 'fields' => ['limit' => 1], 'count' => 0],
        ] as $label => $row) {
            $matches = self::matchesOf(PlaygroundDriver::call($driver, $root, '/a/', 'aaa', ['function' => $row['function']] + ($row['fields'] ?? [])));
            $this->assertSame(3, $matches['found'], $label.': the occurrences the engine found.');
            $this->assertSame($row['count'], $matches['count'], $label.': what the function shows.');
        }

        // The engine giving up finds nothing worth saying; a refused pattern has no sets.
        $givesUp = PlaygroundDriver::call($driver, $root, '/^(a+)+$/', str_repeat('a', 40).'!', ['function' => 'preg_match'], ['pcre.backtrack_limit=100']);
        $this->assertNull(self::matchesOf($givesUp)['found'], 'A run the engine gives up on counts nothing.');
        $this->assertArrayNotHasKey('found', (array) PlaygroundDriver::call($driver, $root, '/a(/', 'aaa')['matches'], 'A refused pattern has no sets at all, and no count in them.');
    }

    /**
     * The separators marked are the ones PHP cut on. Under
     * PREG_SPLIT_NO_EMPTY a dropped empty piece does not count toward the
     * limit, so PHP cuts on more separators than "limit - 1": the offsets
     * below are the ones preg_split() gives on this engine.
     *
     * @return iterable<string, array{regex: string, subject: string, limit: int, flags: list<string>, cuts: list<int>}>
     */
    public static function provideSplitsAndTheirCuts(): iterable
    {
        yield 'no empty pieces: the limit counts the kept ones, so the whole text is cut' => ['regex' => '/(,)/', 'subject' => ',a,,b,', 'limit' => 3, 'flags' => ['PREG_SPLIT_NO_EMPTY', 'PREG_SPLIT_DELIM_CAPTURE'], 'cuts' => [0, 2, 3, 5]];
        yield 'no empty pieces, the limit reached' => ['regex' => '/(,)/', 'subject' => ',a,,b,', 'limit' => 2, 'flags' => ['PREG_SPLIT_NO_EMPTY', 'PREG_SPLIT_DELIM_CAPTURE'], 'cuts' => [0, 2]];
        yield 'no empty pieces, one piece' => ['regex' => '/(,)/', 'subject' => ',a,,b,', 'limit' => 1, 'flags' => ['PREG_SPLIT_NO_EMPTY', 'PREG_SPLIT_DELIM_CAPTURE'], 'cuts' => []];
        yield 'empty pieces kept, the limit reached' => ['regex' => '/(,)/', 'subject' => ',a,,b,', 'limit' => 2, 'flags' => [], 'cuts' => [0]];
        yield 'empty pieces kept, no limit' => ['regex' => '/(,)/', 'subject' => ',a,,b,', 'limit' => -1, 'flags' => [], 'cuts' => [0, 2, 3, 5]];
        yield 'an empty match separates too' => ['regex' => '//', 'subject' => 'ab', 'limit' => -1, 'flags' => [], 'cuts' => [0, 1, 2]];
        yield 'a match at the end of the text' => ['regex' => '/a/', 'subject' => 'ba', 'limit' => -1, 'flags' => [], 'cuts' => [1]];
    }

    /**
     * A split and its cuts, on both drivers.
     *
     * @return iterable<string, array{driver: string, root: string, regex: string, subject: string, limit: int, flags: list<string>, cuts: list<int>}>
     */
    public static function provideSplitsAndTheirCutsOnDrivers(): iterable
    {
        foreach (PlaygroundDriver::drivers() as $driverLabel => $driver) {
            foreach (self::provideSplitsAndTheirCuts() as $label => $row) {
                yield $label.' on the '.$driverLabel => $driver + $row;
            }
        }
    }

    /**
     * @param list<string> $flags
     * @param list<int>    $cuts
     */
    #[Test]
    #[DataProvider('provideSplitsAndTheirCutsOnDrivers')]
    public function test_preg_split_marks_the_separators_php_cut_on(string $driver, string $root, string $regex, string $subject, int $limit, array $flags, array $cuts): void
    {
        // The engine first: what it splits on this runtime, under the
        // request's flags and limit, with where each element starts.
        $bits = 0;
        foreach ($flags as $flag) {
            $bit = \constant($flag);
            $this->assertIsInt($bit);
            $bits |= $bit;
        }
        $engine = \preg_split($regex, $subject, $limit, $bits | \PREG_SPLIT_OFFSET_CAPTURE);
        $this->assertIsArray($engine);

        $payload = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_split', 'limit' => $limit, 'flags' => $flags]);

        $this->assertNull($payload['callError']);
        $call = self::callOf($payload);
        $this->assertSame(\count($engine), $call['count'], 'The count is what the engine split.');
        // …the pieces are the engine's, where it put them.
        $this->assertIsArray($call['pieces']);
        foreach ($call['pieces'] as $piece) {
            $this->assertContains([$piece['text'], $piece['offset']], $engine, 'A piece the driver shows is one the engine split, at its offset.');
        }
        // …and every separator marked is one the engine cut on: an
        // element of its result starts there, or a piece ends there —
        // the one before the separator, unless PREG_SPLIT_NO_EMPTY dropped it empty at the start.
        $starts = [];
        $ends = [0];
        foreach ($engine as $element) {
            $starts[] = $element[1];
            $ends[] = $element[1] + \strlen($element[0]);
        }
        $sets = self::matchesOf($payload)['sets'];
        $this->assertIsArray($sets);
        $this->assertSame($cuts, array_map(static fn (array $set): int => $set['0'][1], $sets), 'The marked separators are the ones PHP cut on.');
        $this->assertSame(\count($cuts), self::matchesOf($payload)['count']);
        foreach ($cuts as $cut) {
            $this->assertTrue(\in_array($cut, $starts, true) || \in_array($cut, $ends, true), 'The separator at '.$cut.' is one the engine cut on.');
        }
    }

    /**
     * A split is bounded before the engine builds it. Under
     * PREG_SPLIT_DELIM_CAPTURE every separator brings itself and its
     * captures into the result: a separator of 99 empty groups makes a
     * million and one elements of a text of 10 000 commas, and the
     * 400-group one of bin/playground-check four millions — six seconds in
     * the browser's engine, where the page gives a request four. The bound
     * is what the engine would build exactly, so nothing within it is
     * refused: a limit caps the result, and PREG_SPLIT_NO_EMPTY drops every
     * empty capture.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_split_that_would_build_too_many_elements_is_refused_before_the_engine_builds_them(string $driver, string $root): void
    {
        $regex = '/,'.\str_repeat('()', 99).'/';
        $subject = \str_repeat(',', 10000);

        // The engine first: what the bound refuses is what it would build.
        // A limit caps the separators cut on, not the elements; under
        // PREG_SPLIT_NO_EMPTY every empty capture and piece is left out.
        $whole = \preg_split($regex, $subject, -1, \PREG_SPLIT_DELIM_CAPTURE);
        $capped = \preg_split($regex, $subject, 5, \PREG_SPLIT_DELIM_CAPTURE);
        $none = \preg_split($regex, $subject, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($whole);
        $this->assertIsArray($capped);
        $this->assertIsArray($none);
        $this->assertCount(10000 * 99 + 10001, $whole);
        $this->assertCount(4 * 99 + 5, $capped);
        $this->assertCount(0, $none);

        self::assertRefused($driver, $root, $regex, $subject, ['function' => 'preg_split', 'flags' => ['PREG_SPLIT_DELIM_CAPTURE']], 'The split would build more than 1000000 elements: lower the limit.');

        $limited = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_split', 'flags' => ['PREG_SPLIT_DELIM_CAPTURE'], 'limit' => 5]);
        $this->assertNull($limited['callError'], 'A limit caps the separators cut on.');
        $this->assertSame(4 * 99 + 5, self::callOf($limited)['count']);

        $noEmpty = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_split', 'flags' => ['PREG_SPLIT_DELIM_CAPTURE', 'PREG_SPLIT_NO_EMPTY']]);
        $this->assertNull($noEmpty['callError'], 'The empty captures PREG_SPLIT_NO_EMPTY leaves out are not counted.');
        $this->assertSame(0, self::callOf($noEmpty)['count']);
    }

    /**
     * Under PREG_SPLIT_NO_EMPTY the limit counts the pieces PHP keeps: an
     * empty piece does not use it up, and the separators that follow are
     * cut on, with their captures. Counted as limit - 1 separators, a
     * separator of 200 captured look-aheads over 10 000 bytes under a limit
     * of 2 read as 201 elements, and the engine built two million.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_split_under_preg_split_no_empty_is_bounded_past_its_limit_of_pieces(string $driver, string $root): void
    {
        $flags = \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY;

        // The engine first: every piece between two separators is empty, so the limit of 2 is never reached.
        $small = \preg_split('/(?=(a))(?=(a))(?=(a))a/', 'aaaa', 2, $flags);
        $this->assertSame(\array_fill(0, 12, 'a'), $small);
        $regex = '/'.\str_repeat('(?=(a))', 200).'a/';
        $subject = \str_repeat('a', 10000);
        $large = \preg_split($regex, $subject, 2, $flags);
        $this->assertIsArray($large);
        $this->assertCount(2000000, $large);
        unset($large);

        $within = PlaygroundDriver::call($driver, $root, '/(?=(a))(?=(a))(?=(a))a/', 'aaaa', ['function' => 'preg_split', 'limit' => 2, 'flags' => ['PREG_SPLIT_DELIM_CAPTURE', 'PREG_SPLIT_NO_EMPTY']]);
        $this->assertNull($within['callError']);
        $this->assertSame(12, self::callOf($within)['count'], 'Within the bound, the split runs as PHP splits.');

        self::assertRefused($driver, $root, $regex, $subject, ['function' => 'preg_split', 'limit' => 2, 'flags' => ['PREG_SPLIT_DELIM_CAPTURE', 'PREG_SPLIT_NO_EMPTY']], 'The split would build more than 1000000 elements: lower the limit.');
    }

    /**
     * The search over the whole text may give up where the split does not
     * go: under a limit the split stops at its first kept piece, and the
     * rest of the text is no separator to find. The count read from the
     * sets was skipped then, and the engine built the split whole: the
     * separators are walked one by one instead, as far as the bound.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_split_is_bounded_when_the_search_over_the_whole_text_gave_up(string $driver, string $root): void
    {
        $ini = ['pcre.jit=0', 'pcre.backtrack_limit=100000'];
        $regex = '/'.\str_repeat('(?=(a))', 200).'a|(?:b+b+)+c/';
        $subject = \str_repeat('a', 5001).'xa'.\str_repeat('b', 30);

        // The engine first: the search gives up on the b, the split never reads them.
        [$searched, $searchError, $split] = self::underIni($ini, static function () use ($regex, $subject): array {
            $searched = @\preg_match_all($regex, $subject, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
            $searchError = \preg_last_error_msg();
            $split = \preg_split($regex, $subject, 2, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY);

            return [$searched, $searchError, \is_array($split) ? \count($split) : $split];
        });
        $this->assertFalse($searched);
        $this->assertSame('Backtrack limit exhausted', $searchError);
        $this->assertSame(1000402, $split, 'Past the bound: 5 002 separators of 200 captures, and two pieces.');

        $payload = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_split', 'limit' => 2, 'flags' => ['PREG_SPLIT_DELIM_CAPTURE', 'PREG_SPLIT_NO_EMPTY']], $ini);
        $this->assertArrayNotHasKey('fatal', $payload);
        $this->assertSame('The split would build more than 1000000 elements: lower the limit.', self::callErrorOf($payload));
        self::assertNoCall($payload);

        // …and within the bound, the split still runs, as the engine splits it.
        $short = \str_repeat('a', 400).'xa'.\str_repeat('b', 30);
        $native = self::underIni($ini, static fn (): int|false => \is_array($split = \preg_split($regex, $short, 2, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY)) ? \count($split) : false);
        $this->assertSame(401 * 200 + 2, $native);
        $within = PlaygroundDriver::call($driver, $root, $regex, $short, ['function' => 'preg_split', 'limit' => 2, 'flags' => ['PREG_SPLIT_DELIM_CAPTURE', 'PREG_SPLIT_NO_EMPTY']], $ini);
        $this->assertNull($within['callError']);
        $this->assertSame($native, self::callOf($within)['count']);
    }

    /**
     * preg_grep() keeps the lines it read before the engine gave up, and
     * returns them with a PCRE error of its own (before PHP 8.6, which
     * returns false instead): the search over the whole text finds nothing
     * and says nothing of it. The call's answer carries that error beside
     * what PHP returned, so a partial list is never read as a whole one.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_pcre_error_of_a_grep_that_returned_a_partial_list_is_answered_with_its_array(string $driver, string $root): void
    {
        $lines = ['ok', \str_repeat('a', 40).'!', 'ok'];

        // The engine first, under the limit the request runs under: a partial
        // array, and the error read right after it.
        [$engine, $error] = self::underIni(['pcre.backtrack_limit=1000'], static function () use ($lines): array {
            $kept = \preg_grep('/\A(?:ok|(a+)+)\z/', $lines);

            return [$kept, \preg_last_error_msg()];
        });
        $this->assertSame('Backtrack limit exhausted', $error);

        $payload = PlaygroundDriver::call($driver, $root, '/\A(?:ok|(a+)+)\z/', \implode("\n", $lines), ['function' => 'preg_grep'], ['pcre.backtrack_limit=1000']);

        $this->assertNull($payload['callError']);
        $this->assertNull($payload['engineError'], 'The search over the whole text found nothing wrong: it found nothing.');
        $call = self::callOf($payload);
        if (false === $engine) {
            // From PHP 8.6 on, preg_grep() returns false where the engine gave up: no list, partial or not.
            $this->assertSame('false', $call['returned']);
            $this->assertNull($call['count']);
            $this->assertNull($call['kept']);
        } else {
            $this->assertSame([0 => 'ok'], $engine, 'The first line kept, the third never read.');
            $this->assertSame(1, $call['count']);
            $this->assertSame([['key' => 0, 'text' => 'ok']], $call['kept']);
        }
        $this->assertSame('Backtrack limit exhausted', $call['error'], 'The error is the call\'s own, read right after it.');

        // A grep that read every line carries no error, empty or not.
        foreach (['/ok/', '/nothing/'] as $regex) {
            $whole = self::callOf(PlaygroundDriver::call($driver, $root, $regex, "ok\nok", ['function' => 'preg_grep']));
            $this->assertNull($whole['error'], $regex);
        }
    }

    /**
     * The flags of a request are a list, or the key is left out: a map —
     * what JSON makes of an object — is no list, and reads as no flags
     * named, the defaults of the function.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_flags_that_are_no_list_read_as_no_flags_named(string $driver, string $root): void
    {
        self::assertRefused($driver, $root, '/a/', 'aaa', ['function' => 'preg_match', 'flags' => ['PREG_SET_ORDER']], '"PREG_SET_ORDER" is not a flag of preg_match().');

        $mapped = PlaygroundDriver::call($driver, $root, '/a/', 'aaa', ['function' => 'preg_match', 'flags' => ['one' => 'PREG_OFFSET_CAPTURE']]);
        $this->assertNull($mapped['callError']);
        $this->assertSame(self::DEFAULT_FLAGS['preg_match'], self::callOf($mapped)['flags']);

        // The request is JSON: an object is no list, even empty, even keyed
        // 0, 1, … as a list is — what the request wrote is read, not the
        // array PHP decodes both into. An array, even empty, is a list.
        foreach (['an empty object' => new \stdClass(), 'an object keyed as a list' => (object) ['PREG_OFFSET_CAPTURE']] as $label => $object) {
            $this->assertNotSame('[]', \json_encode($object), $label.' is written as a JSON object.');
            $read = PlaygroundDriver::call($driver, $root, '/a/', 'aaa', ['function' => 'preg_match', 'flags' => $object]);
            $this->assertNull($read['callError'], $label);
            $this->assertSame(self::DEFAULT_FLAGS['preg_match'], self::callOf($read)['flags'], $label.' reads as the defaults.');
        }
        $none = PlaygroundDriver::call($driver, $root, '/a/', 'aaa', ['function' => 'preg_match', 'flags' => []]);
        $this->assertSame([], self::callOf($none)['flags'], 'An empty array is no flag.');
    }

    /**
     * A call without u may cut a character in two, and PHP returns a byte
     * that is no UTF-8: the JSON envelope substitutes such a byte with
     * U+FFFD, and the page would show a character PHP never wrote. In every
     * string of an answer such a byte is spelled "\xHH", as a pattern's are;
     * a text so spelled is not PHP's text any more, so nothing is located
     * in it. What is valid UTF-8 stands as it is.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_byte_of_an_answer_that_is_no_utf8_is_spelled_never_substituted(string $driver, string $root): void
    {
        // The engine first: half a character is left, and a split cuts one.
        $this->assertSame("\xA9", \preg_replace('/^./', '', 'é'));
        $this->assertSame([0 => '', 1 => "\xA9"], \preg_split('/\xC3/', 'é'));

        $replaced = PlaygroundDriver::call($driver, $root, '/^./', 'é', ['function' => 'preg_replace', 'replacement' => '']);
        $this->assertNull($replaced['callError']);
        $call = self::callOf($replaced);
        $this->assertSame('\\xA9', $call['text'], 'The byte is spelled, as PHP\'s own escape writes it.');
        $this->assertSame("'\\xA9'", $call['dump']);
        $this->assertTrue($call['spelled']);
        $this->assertNull($call['replaced'], 'Nothing is located in a text that is not PHP\'s bytes.');
        $this->assertNull($call['replacedTotal']);

        $pieces = self::callOf(PlaygroundDriver::call($driver, $root, '/\xC3/', 'é', ['function' => 'preg_split']));
        $this->assertIsArray($pieces['pieces']);
        $this->assertSame(['', '\\xA9'], \array_map(static fn (array $piece): string => $piece['text'], $pieces['pieces']));
        $this->assertSame([0, 1], \array_map(static fn (array $piece): int => $piece['offset'], $pieces['pieces']), 'The offsets are the ones of the text, which is UTF-8.');
        $this->assertTrue($pieces['spelled'], 'And the answer says that a piece is spelled.');

        $whole = self::callOf(PlaygroundDriver::call($driver, $root, '/é/', 'é', ['function' => 'preg_replace', 'replacement' => 'à']));
        $this->assertFalse($whole['spelled'], 'A result that is UTF-8 stands as PHP wrote it.');
        $this->assertSame('à', $whole['text']);
        $this->assertIsArray($whole['replaced']);
    }

    /**
     * The search over the whole text and the visitor's call are two calls.
     * The second match of /a|(?=b\K)/ is a reversed one, which
     * preg_match_all() cannot list; preg_match() answers the first and is
     * done. A pattern that compiled is asked for the call all the same: the
     * page shows what PHP returned to the visitor, and why the search over
     * the whole text could not finish. A pattern that does not compile
     * fails both alike, and the call is not asked — and from PCRE2 10.45 on,
     * \K in a look-ahead is one: the engine says which case it is.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_call_is_answered_when_only_the_search_over_the_whole_text_fails(string $driver, string $root): void
    {
        $reversed = '/a|(?=b\K)/';

        // The engine first: what each call returns, and the warning it prints.
        $warnings = [];
        \set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $found = self::engineMatch($reversed, 'ab');
            $listed = self::engineMatchAll($reversed, 'ab');
            $this->assertFalse(self::engineMatch('/a{2,1}/', 'ab'));
        } finally {
            \restore_error_handler();
        }
        $payload = PlaygroundDriver::call($driver, $root, $reversed, 'ab', ['function' => 'preg_match']);
        $this->assertNull($payload['callError']);

        if (false === $found) {
            // \K is not allowed in a look-ahead on this engine: the pattern does not compile, and fails both alike.
            $this->assertFalse($listed);
            $this->assertCount(3, $warnings);
            $this->assertStringContainsString('\K is not allowed in lookarounds', $warnings[0]);
            self::assertNoCall($payload);
            $this->assertStringContainsString('\K is not allowed in lookarounds', (string) $payload['engineError']);
        } else {
            $this->assertSame(1, $found);
            $this->assertFalse($listed);
            $this->assertCount(2, $warnings);
            $this->assertStringContainsString('Get subpatterns list failed', $warnings[0]);
            $this->assertStringContainsString('Compilation failed', $warnings[1]);

            $this->assertStringContainsString('Get subpatterns list failed', (string) $payload['engineError'], 'The search over the whole text says why it could not finish.');
            $this->assertNull($payload['matches'], 'And answers no sets.');
            $call = self::callOf($payload);
            $this->assertSame('preg_match', $call['function']);
            $this->assertSame(1, $call['count'], 'What PHP returned to the call.');
            // The matches of the two functions of search are dumped as an array, as ever.
            $this->assertSame('array', $call['returned']);
            $this->assertStringContainsString("'a'", $call['dump']);
        }

        $notCompiled = PlaygroundDriver::call($driver, $root, '/a{2,1}/', 'ab', ['function' => 'preg_match']);
        self::assertNoCall($notCompiled);
        $this->assertStringContainsString('Compilation failed', (string) $notCompiled['engineError']);
    }

    /**
     * The search over the whole text may give up after it found
     * occurrences — a backtrack limit hit on a later one —, while the
     * visitor's call answers with the first: preg_match() finds its match,
     * and preg_replace() under a limit replaces the occurrences before the
     * hard one. The page then read « No match » and marked nothing (found
     * on the real page): the occurrences the call acted on are kept for the
     * marks, as PHP answered them, and the search still says it gave up.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_occurrences_the_call_acted_on_are_kept_when_only_the_search_gave_up(string $driver, string $root): void
    {
        $regex = '/\b(?:ok|((a+)+b))\b/';
        $subject = 'ok ok ok '.\str_repeat('a', 40).'c';
        $ini = 'pcre.backtrack_limit=100000';

        // The engine first, under the limit the request runs under; read
        // with the limit back, as an assertion may run a regex of its own.
        $before = \ini_set('pcre.backtrack_limit', '100000');

        try {
            $all = \preg_match_all($regex, $subject, $ignored);
            $allError = \preg_last_error();
            $one = \preg_match($regex, $subject, $first, \PREG_OFFSET_CAPTURE);
            $limited = \preg_replace($regex, 'X', $subject, 2, $replaced);
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $before);
        }

        $this->assertFalse($all, 'The search over the whole text gives up.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $allError);
        $this->assertSame(1, $one, 'The first occurrence is found all the same.');
        $this->assertSame(['ok', 0], $first[0]);
        $this->assertSame('X X ok '.\str_repeat('a', 40).'c', $limited, 'And a limit stops the replacement before the hard occurrence.');
        $this->assertSame(2, $replaced);

        $match = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_match'], [$ini]);
        $matches = self::matchesOf($match);
        $this->assertNull($matches['found'], 'The search over the whole text still says it found nothing worth saying.');
        $this->assertSame('Backtrack limit exhausted', $matches['error']);
        $this->assertSame(1, $matches['count'], 'And the count follows the call: one match, marked.');
        $this->assertSame([[['ok', 0, 0]]], $matches['sets']);
        $this->assertSame(1, self::callOf($match)['count']);

        $replaced = PlaygroundDriver::call($driver, $root, $regex, $subject, ['function' => 'preg_replace', 'replacement' => 'X', 'limit' => 2], [$ini]);
        $matches = self::matchesOf($replaced);
        $this->assertNull($matches['found']);
        $this->assertSame(2, $matches['count'], 'The two occurrences replaced are the ones marked.');
        $call = self::callOf($replaced);
        $this->assertSame(2, $call['count']);
        $this->assertSame('X X ok '.\str_repeat('a', 40).'c', $call['text']);
        $this->assertIsArray($call['replaced']);
        $this->assertCount(2, $call['replaced'], 'And located in the text PHP returned.');
    }

    /**
     * A match without u may cut a character in two. Its text is spelled
     * "\xHH" on the way to the page — four units where PHP's byte was one
     * —, and a mark sized on the spelled text underlined half the text
     * (found on the real page). Such a set says how many units its match
     * takes in the field: the character it cuts, whole.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_match_that_cuts_a_character_says_how_many_units_it_takes(string $driver, string $root): void
    {
        // The engine first: five matches of one byte each, two of them halves of a character.
        $this->assertSame(5, \preg_match_all('/./', 'é à', $engine, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE));
        $this->assertSame([["\xC3", 0], ["\xA9", 1], [' ', 2], ["\xC3", 3], ["\xA0", 4]], \array_map(static fn (array $set): array => $set[0], $engine));

        $sets = self::matchesOf(PlaygroundDriver::call($driver, $root, '/./', 'é à'))['sets'];
        $this->assertSame(['\\xC3', '\\xA9', ' ', '\\xC3', '\\xA0'], \array_map(static fn (array $set): string => $set['0'][0], $sets));
        $this->assertSame([[0, 0, 1], [1, 0, 1], [2, 1], [3, 2, 1], [4, 2, 1]], \array_map(static fn (array $set): array => \array_slice($set['0'], 1), $sets), 'Each half of a character underlines its character: the units the match takes come with it, fourth.');
        // A match of whole characters carries no such count: its text says it.
        $whole = self::matchesOf(PlaygroundDriver::call($driver, $root, '/./', 'ab'))['sets'];
        $this->assertSame([['a', 0, 0], ['b', 1, 1]], \array_map(static fn (array $set): array => $set['0'], $whole));
    }

    /**
     * One visitor's call: the function, the names of the flags as the engine
     * applies them, the other keys of the request as it sends them, the
     * limit PHP really receives (-1 unless it is an integer of -1 or more),
     * and the PCRE settings the request runs under.
     *
     * @param list<string> $flags
     * @param CallFields   $fields
     * @param list<string> $ini
     *
     * @return array{function: string, flags: list<string>, regex: string, subject: string, fields: CallFields, phpLimit: int, ini: list<string>}
     */
    private static function visitorCall(string $function, array $flags, string $regex, string $subject, array $fields = [], int $phpLimit = -1, array $ini = []): array
    {
        return ['function' => $function, 'flags' => $flags, 'regex' => $regex, 'subject' => $subject, 'fields' => $fields, 'phpLimit' => $phpLimit, 'ini' => $ini];
    }

    /**
     * A request the driver refuses to run: the sentence in "callError", no
     * call, no fatal, and the sets of the match still answered. The answer
     * is returned for what it still says.
     *
     * @param array<string, mixed> $fields
     *
     * @return Call
     */
    private function assertRefused(string $driver, string $root, string $regex, string $subject, array $fields, string $sentence): array
    {
        $payload = PlaygroundDriver::call($driver, $root, $regex, $subject, $fields);

        $this->assertArrayNotHasKey('fatal', $payload);
        $this->assertSame($sentence, self::callErrorOf($payload));
        self::assertNoCall($payload);
        $this->assertNull($payload['engineError']);
        $this->assertNotNull($payload['matches'], 'The match itself ran: its sets are answered.');

        return $payload;
    }

    /**
     * What the engine answers for a pattern written to fail to compile: the
     * pattern reaches preg_match() as a string the analysis does not fold.
     */
    private static function engineMatch(string $regex, string $subject): int|false
    {
        return \preg_match($regex, $subject);
    }

    /**
     * What preg_match_all() answers under the three flags of the match's own
     * call, for a pattern the analysis must not compile with its own engine.
     */
    private static function engineMatchAll(string $regex, string $subject): int|false
    {
        return \preg_match_all($regex, $subject, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
    }

    /**
     * The visitor's call of an answer that ran one.
     *
     * @param Call $payload
     *
     * @return VisitorCall
     */
    private static function callOf(array $payload): array
    {
        self::assertArrayHasKey('call', $payload, 'The match op answers "call".');
        $call = $payload['call'];
        self::assertNotNull($call, 'The visitor\'s call did not run: read "callError" or "engineError".');

        return $call;
    }

    /**
     * What the driver refused, null when it refused nothing.
     *
     * @param Call $payload
     */
    private static function callErrorOf(array $payload): ?string
    {
        self::assertArrayHasKey('callError', $payload, 'The match op answers "callError", null when nothing was refused.');

        return $payload['callError'];
    }

    /**
     * An answer that ran no call of the visitor: the key is there, and null.
     *
     * @param Call $payload
     */
    private static function assertNoCall(array $payload): void
    {
        self::assertArrayHasKey('call', $payload, 'The match op answers "call".');
        self::assertNull($payload['call']);
    }

    /**
     * None of the lists the named functions own; of none when no function
     * is named: only the function that owns a list fills it.
     *
     * @param VisitorCall $call
     */
    private static function assertNoLists(array $call, string ...$owners): void
    {
        $lists = self::LISTS;
        foreach ([] === $owners ? array_keys($lists) : $owners as $owner) {
            $keys = $lists[$owner] ?? null;
            self::assertNotNull($keys, $owner.' owns no list.');
            foreach ($keys as $key) {
                self::assertNull($call[$key], '"'.$key.'" belongs to '.$owner.'.');
            }
        }
    }

    /**
     * An answer without its timings: two requests that ran the same compare
     * equal.
     *
     * @param Call $payload
     *
     * @return array<string, mixed>
     */
    private static function withoutTiming(array $payload): array
    {
        unset($payload['timing']);

        return $payload;
    }

    /**
     * @param Call $payload
     *
     * @return Matches
     */
    private static function matchesOf(array $payload): array
    {
        self::assertNotNull($payload['matches'], 'The engine refused the pattern.');

        return $payload['matches'];
    }

    /**
     * The visitor's call, run by PHP itself: what "dump" shows, the count
     * the answer carries (null once PHP returned false or null, whatever it
     * put in its $count), and for preg_split() and preg_grep() the array the
     * lists are read from.
     *
     * @param list<string> $flags the names, as the request spells them
     *
     * @return array{dumped: mixed, count: int|null, pieces: list<array{string, int}>|null, kept: array<int, string>|null}
     */
    private static function engineCall(string $function, array $flags, string $regex, string $subject, string $replacement, int $limit): array
    {
        $bits = 0;
        foreach ($flags as $flag) {
            $value = \constant($flag);
            \assert(\is_int($value));
            $bits |= $value;
        }
        $none = ['pieces' => null, 'kept' => null];

        switch ($function) {
            case 'preg_match':
                // Its two flags only, as the table of flags says.
                \assert(\in_array($bits, [0, \PREG_OFFSET_CAPTURE, \PREG_UNMATCHED_AS_NULL, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL], true));
                $matches = null;
                $returned = preg_match($regex, $subject, $matches, $bits);

                // The dump shows the matches: an array, whatever was returned.
                return ['dumped' => $matches, 'count' => false === $returned ? null : $returned] + $none;

            case 'preg_match_all':
                $matches = null;
                $returned = preg_match_all($regex, $subject, $matches, $bits);

                return ['dumped' => $matches, 'count' => false === $returned ? null : $returned] + $none;

            case 'preg_replace':
                $count = 0;
                $returned = preg_replace($regex, $replacement, $subject, $limit, $count);

                return ['dumped' => $returned, 'count' => null === $returned ? null : $count] + $none;

            case 'preg_split':
                $split = preg_split($regex, $subject, $limit, $bits | \PREG_SPLIT_OFFSET_CAPTURE);
                if (false === $split) {
                    return ['dumped' => false, 'count' => null] + $none;
                }
                $pieces = [];
                foreach ($split as $piece) {
                    $pieces[] = [$piece[0], $piece[1]];
                }
                if (0 !== ($bits & \PREG_SPLIT_OFFSET_CAPTURE)) {
                    return ['dumped' => $pieces, 'count' => \count($pieces), 'pieces' => $pieces, 'kept' => null];
                }
                $dumped = preg_split($regex, $subject, $limit, $bits);
                \assert(false !== $dumped);

                return ['dumped' => $dumped, 'count' => \count($dumped), 'pieces' => $pieces, 'kept' => null];

            case 'preg_grep':
                $kept = preg_grep($regex, explode("\n", $subject), $bits);
                if (false === $kept) {
                    return ['dumped' => false, 'count' => null] + $none;
                }
                // The lines kept, strings under the key of their line.
                $lines = [];
                foreach ($kept as $key => $line) {
                    \assert(\is_int($key) && \is_string($line));
                    $lines[$key] = $line;
                }

                return ['dumped' => $lines, 'count' => \count($lines), 'pieces' => null, 'kept' => $lines];

            default:
                throw new \InvalidArgumentException(\sprintf('"%s" is not one of the five functions.', $function));
        }
    }

    /**
     * What "returned" says of a dumped value.
     */
    private static function nature(mixed $value): string
    {
        if (false === $value) {
            return 'false';
        }

        // PHP spells the type of null in capitals; the contract says "null".
        $nature = \gettype($value);

        return 'NULL' === $nature ? 'null' : $nature;
    }

    /**
     * What $work answers under PCRE settings given as "name=value", each put
     * back after.
     *
     * @template T
     *
     * @param list<string>  $ini
     * @param \Closure(): T $work
     *
     * @return T
     */
    private static function underIni(array $ini, \Closure $work): mixed
    {
        $before = [];
        foreach ($ini as $setting) {
            $equal = strpos($setting, '=');
            \assert(false !== $equal);
            $name = substr($setting, 0, $equal);
            $before[$name] = ini_set($name, substr($setting, $equal + 1));
        }

        try {
            return $work();
        } finally {
            foreach ($before as $name => $value) {
                if (false !== $value) {
                    ini_set($name, $value);
                }
            }
        }
    }
}
