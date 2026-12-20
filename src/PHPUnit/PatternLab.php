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

namespace PHPRegex\PHPUnit;

use PHPRegex\Parser\Analysis\PatternInfo;
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;

/**
 * The machinery every regex assertion leans on: one lazily created parser
 * held for the process, the no-JIT guarded spelling each match attempt runs
 * under, the capture-expectation vocabulary, and the memoized ReDoS
 * verdicts.
 *
 * The parser is held once because its cache is per instance, so a fresh
 * parser per assertion would parse every pattern again. ReDoS verdicts are
 * memoized per pattern; the analyzer is deterministic per release, so the
 * memoization cannot be observed, only the budget spent twice is saved.
 *
 * @internal the assertions and their constraints are the public doors
 */
final class PatternLab
{
    /**
     * What a reader sees as written past ASCII: the well-formed UTF-8
     * sequences, no overlong form, no surrogate. Each lead byte range with
     * the range its second byte takes; the bytes after it are continuation
     * bytes, 0x80 to 0xBF.
     *
     * @var list<array{int, int, int, int}> first lead byte, last lead byte, lowest and highest second byte
     */
    private const UTF8_LEADS = [
        [0xC2, 0xDF, 0x80, 0xBF],
        [0xE0, 0xE0, 0xA0, 0xBF],
        [0xE1, 0xEC, 0x80, 0xBF],
        [0xED, 0xED, 0x80, 0x9F],
        [0xEE, 0xEF, 0x80, 0xBF],
        [0xF0, 0xF0, 0x90, 0xBF],
        [0xF1, 0xF3, 0x80, 0xBF],
        [0xF4, 0xF4, 0x80, 0x8F],
    ];

    /**
     * The controls written with a letter; another is "\xHH".
     */
    private const LETTER_ESCAPES = ["\0" => '\0', "\t" => '\t', "\n" => '\n', "\r" => '\r'];

    private static ?RegexParser $parser = null;

    private static ?PcreEngine $engine = null;

    /**
     * @var array<string, array{string|null, string|null}> the memoized failure texts, the one of the search of preg_match() then the one of every match; a missing key an unrun verdict
     *
     * Uncapped by design: it grows one entry per distinct pattern a suite
     * asserts linearity on (measured at roughly a kilobyte each), so it is
     * bounded by the suite itself — a ceiling, never a leak
     */
    private static array $linearFailures = [];

    /**
     * The export in progress: set by the outermost export() call, read by
     * the calls it makes for an array's keys and values.
     */
    private static bool $exporting = false;

    private static int $exportBudget = 0;

    private static string $exportOutput = '';

    private static bool $exportCut = false;

    /**
     * The parser every assertion reads patterns through, created on the
     * first call and held for the process.
     */
    public static function parser(): RegexParser
    {
        return self::$parser ??= RegexParser::create();
    }

    /**
     * One guarded match attempt of the pattern against the subject, judged
     * against the expectation vocabulary before any value is compared: a
     * pattern that does not parse, an expectation key no group of the
     * pattern answers to, or an engine refusal each answer as a failure
     * text, never as a match result.
     *
     * @param array<int|string, mixed> $expected the capture expectation: true, false, a string value, or [value, byte offset], keyed by group number or name
     */
    public static function run(string $pattern, string $subject, array $expected): MatchAttempt
    {
        try {
            $node = self::parser()->parse($pattern);
        } catch (RegexException $e) {
            return new MatchAttempt(null, [], [], self::libraryFailure($e));
        }

        $expectation = null;
        if ([] !== $expected) {
            try {
                $info = PatternInfoAnalyzer::analyzePattern(self::parser(), $pattern);
            } catch (RegexException $e) {
                return new MatchAttempt(null, [], [], self::libraryFailure($e));
            }

            // The trailing flags carry the whole-pattern n; an inline (?n)
            // only narrows the message wording (the generic unknown-group
            // refusal), never the numbers, which the views already model.
            $judged = self::judge($expected, $info, str_contains($node->flags, 'n'));
            if (\is_string($judged)) {
                return new MatchAttempt(null, [], [], $judged);
            }

            $expectation = $judged;
        }

        $attempt = self::match($pattern, $subject);
        if (false === $attempt['result']) {
            return new MatchAttempt(null, [], [], $attempt['error']);
        }

        if (1 !== $attempt['result']) {
            return new MatchAttempt(false, [], [], null);
        }

        // An empty expectation asks only whether the pattern matched, so
        // nothing is judged and nothing is compared.
        $actual = [];
        if (null !== $expectation) {
            foreach ($expected as $key => $spelling) {
                [$value, $offset] = $attempt['groups'][$expectation->numbers[$key]] ?? [null, -1];
                // Both boolean spellings read the one comparable fact,
                // whether the group participated: 'false' expects it not to.
                $actual[$key] = \is_bool($spelling) ? null !== $value
                    : (\is_string($spelling) ? $value : [$value, $offset]);
            }
        }

        return new MatchAttempt(true, $expected, $actual, null);
    }

    /**
     * Why the running engine refuses the pattern, or null when it compiles
     * it: the truth of assertPatternCompiles() is the engine's alone.
     */
    public static function compileFailure(string $pattern): ?string
    {
        self::$engine ??= new PcreEngine();

        $error = self::$engine->compile($pattern);

        return $error?->message;
    }

    /**
     * Why the pattern cannot be called linear, or null when one match
     * attempt is proven linear and the unanchored search was read and
     * carries no quadratic-cost witness. For every match, the search of
     * the functions that look for every match must have been read too,
     * and carry none either. The first line of a failure carries the
     * verdict's stable prefix: "proven unsafe:" for a held witness or a
     * quadratic search, "could not analyze:" for an unproven verdict or a
     * search that was not read. A held witness leads what was not read:
     * for every match, the witness of the attempt or of the search of
     * preg_match(), then the one of the search of every match, then the
     * search of preg_match() left unread, then the one of every match.
     *
     * Memoized per pattern for the process, both answers from the one
     * analysis: the analyzer is deterministic per release, so the second
     * call answers what the first did.
     *
     * @param bool $everyMatch whether the pattern must be linear for the functions that look for every match too
     */
    public static function linearFailure(string $pattern, bool $everyMatch = false): ?string
    {
        if (!\array_key_exists($pattern, self::$linearFailures)) {
            $verdict = (new RedosAnalyzer(self::parser()))->analyze($pattern);
            $failure = self::verdictFailure($verdict);
            self::$linearFailures[$pattern] = [$failure, self::everyMatchFailure($verdict, $failure)];
        }

        return self::$linearFailures[$pattern][$everyMatch ? 1 : 0];
    }

    /**
     * A value as the failure messages show it. All children share a work
     * budget and an 8192-byte output ceiling, including the truncation
     * marker. Depth alone cannot bound expansion of shared or cyclic arrays:
     * the outermost call holds the budget and the output, and an array's
     * keys and values are exported by calling it again.
     */
    public static function export(mixed $value, int $depth = 0): string
    {
        $outermost = !self::$exporting;
        if ($outermost) {
            self::$exporting = true;
            self::$exportBudget = 256;
            self::$exportOutput = '';
            self::$exportCut = false;
        }

        try {
            if (self::$exportCut) {
                // Past the ceiling: nothing more is spelled.
            } elseif (self::$exportBudget <= 0) {
                self::$exportCut = true;
            } else {
                self::$exportBudget--;
                if (\is_string($value)) {
                    self::appendString($value);
                } elseif (!\is_array($value)) {
                    self::appendExport(null === $value || \is_scalar($value) ? self::exportScalar($value) : get_debug_type($value));
                } elseif ($depth >= 8) {
                    self::appendExport('[…]');
                } else {
                    self::appendExport('[');
                    $list = array_is_list($value);
                    $first = true;
                    foreach ($value as $key => $part) {
                        if (!$first) {
                            self::appendExport(', ');
                        }
                        $first = false;
                        if (!$list) {
                            // A key is a scalar: no depth to carry.
                            self::export($key);
                            self::appendExport(' => ');
                        }
                        self::export($part, $depth + 1);
                        if (self::$exportCut) {
                            break;
                        }
                    }
                    self::appendExport(']');
                }
            }

            return $outermost ? self::$exportOutput.(self::$exportCut ? '…' : '') : '';
        } finally {
            if ($outermost) {
                self::$exporting = false;
                self::$exportOutput = '';
            }
        }
    }

    private static function exportScalar(bool|int|float|null $value): string
    {
        return match (true) {
            null === $value => 'null',
            \is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }

    /**
     * A string between single quotes, a backslash and a quote escaped, and
     * what a reader cannot see written as an escape, "\n", "\t", "\r", "\0",
     * or "\xHH" for another C0 control, DEL and a byte that is no UTF-8:
     * "x\0z" never reads as "x z". Valid UTF-8 is written as it is. Only the
     * first 8192 bytes are read, so a large string or key creates no
     * unbounded temporary string: they already fill the ceiling.
     */
    private static function appendString(string $value): void
    {
        $value = substr($value, 0, 8192);
        self::appendExport("'");
        for ($at = 0, $length = \strlen($value); $at < $length && !self::$exportCut;) {
            $run = self::visibleRunAt($value, $at);
            if (null === $run) {
                self::appendExport(self::escapeByte($value[$at]), true);
                $at++;

                continue;
            }

            // A backslash and a quote are doubled or escaped whole, never
            // cut in two; the text between them is cut between characters.
            for ($from = 0, $runLength = \strlen($run); $from < $runLength && !self::$exportCut;) {
                $plain = strcspn($run, "\\'", $from);
                if ($plain > 0) {
                    self::appendExport(substr($run, $from, $plain));
                    $from += $plain;
                }
                if ($from < $runLength) {
                    self::appendExport('\\'.$run[$from], true);
                    $from++;
                }
            }
            $at += \strlen($run);
        }
        self::appendExport("'");
    }

    /**
     * The run of characters a reader sees as written from the offset, null
     * when the byte there is none. Read byte by byte, with no regex: it
     * holds whatever limits or settings the caller runs under.
     */
    private static function visibleRunAt(string $value, int $at): ?string
    {
        $end = $at;
        while (0 < $width = self::visibleWidthAt($value, $end)) {
            $end += $width;
        }

        return $end > $at ? substr($value, $at, $end - $at) : null;
    }

    /**
     * The bytes of the character a reader sees as written at the offset:
     * one for printable ASCII, the length of a well-formed UTF-8 sequence,
     * 0 for any other byte and past the end.
     */
    private static function visibleWidthAt(string $value, int $at): int
    {
        if (!isset($value[$at])) {
            return 0;
        }

        $lead = \ord($value[$at]);
        if ($lead >= 0x20 && $lead <= 0x7E) {
            return 1;
        }

        foreach (self::UTF8_LEADS as [$first, $last, $low, $high]) {
            if ($lead < $first || $lead > $last) {
                continue;
            }

            $length = $lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4);
            $second = isset($value[$at + 1]) ? \ord($value[$at + 1]) : -1;
            if ($second < $low || $second > $high) {
                return 0;
            }
            for ($next = 2; $next < $length; $next++) {
                $byte = isset($value[$at + $next]) ? \ord($value[$at + $next]) : -1;
                if ($byte < 0x80 || $byte > 0xBF) {
                    return 0;
                }
            }

            return $length;
        }

        return 0;
    }

    /**
     * A byte a reader cannot see, written as an escape.
     */
    private static function escapeByte(string $byte): string
    {
        return self::LETTER_ESCAPES[$byte] ?? \sprintf('\x%02X', \ord($byte));
    }

    /**
     * The caret snippet of a library error with the invisible bytes of its
     * line escaped as export() escapes them, the caret moved to stay under
     * the character it points at. The snippet counts the columns before the
     * caret as a terminal draws them, a wide character two, or in bytes when
     * those characters are no UTF-8: the character it points at is found
     * the same way, then the caret is set by the escaped text before it.
     */
    private static function readableSnippet(string $snippet): string
    {
        $lines = explode("\n", $snippet);
        $labelEnd = strpos($lines[0], ': ');
        if (2 !== \count($lines) || false === $labelEnd || '^' !== ltrim($lines[1], ' ')) {
            return $snippet;
        }

        $label = substr($lines[0], 0, $labelEnd + 2);
        $line = substr($lines[0], $labelEnd + 2);
        if ('' === $line || $line === self::visibleRunAt($line, 0)) {
            return $snippet;
        }

        // Each character of the line: its bytes, as it is written, the
        // columns it takes as written and once escaped.
        $characters = [];
        for ($at = 0, $length = \strlen($line); $at < $length;) {
            $run = self::visibleRunAt($line, $at);
            if (null === $run) {
                $characters[] = [$line[$at], self::escapeByte($line[$at]), 1, \strlen(self::escapeByte($line[$at]))];
                $at++;

                continue;
            }

            foreach (mb_str_split($run, 1, 'UTF-8') as $character) {
                $width = mb_strwidth($character, 'UTF-8');
                $characters[] = [$character, $character, $width, $width];
            }
            $at += \strlen($run);
        }

        $caret = \strlen($lines[1]) - 1 - \strlen($label);
        $before = self::charactersBefore($characters, $caret, false);
        if (!mb_check_encoding(implode('', array_column(\array_slice($characters, 0, $before[0]), 0)), 'UTF-8')) {
            $before = self::charactersBefore($characters, $caret, true);
        }

        $shown = 0;
        foreach (\array_slice($characters, 0, $before[0]) as $character) {
            $shown += $character[3];
        }

        return $label.implode('', array_column($characters, 1))."\n".str_repeat(' ', \strlen($label) + $shown + $before[1]).'^';
    }

    /**
     * How many characters stand before the caret, and the columns it stands
     * past the end of the line: counted by their columns, or by their bytes.
     *
     * @param list<array{string, string, int, int}> $characters
     *
     * @return array{int, int}
     */
    private static function charactersBefore(array $characters, int $caret, bool $inBytes): array
    {
        $count = 0;
        foreach ($characters as $character) {
            $width = $inBytes ? \strlen($character[0]) : $character[2];
            if ($caret < $width) {
                return [$count, 0];
            }
            $caret -= $width;
            $count++;
        }

        return [$count, $caret];
    }

    /**
     * @param bool $whole an escape: written whole or not at all, never cut
     */
    private static function appendExport(string $part, bool $whole = false): void
    {
        if (self::$exportCut) {
            return;
        }

        if ($whole && \strlen($part) > 8192 - 3 - \strlen(self::$exportOutput)) {
            self::$exportCut = true;

            return;
        }

        // Reserve three bytes for the UTF-8 ellipsis even on exact fits, and
        // cut between characters.
        $available = 8192 - 3 - \strlen(self::$exportOutput);
        if (\strlen($part) > $available) {
            // Back from a continuation byte (10xxxxxx) to the start of its
            // character, so the cut keeps whole characters. The output never
            // passes the ceiling, so what is available is never negative.
            // A character has three continuation bytes at most: a longer run
            // is no UTF-8, and stepping further would drop it all.
            $end = $available;
            $floor = max(0, $available - 3);
            while ($end > $floor && 0x80 === (\ord($part[$end]) & 0xC0)) {
                $end--;
            }
            self::$exportOutput .= substr($part, 0, $end);
            self::$exportCut = true;

            return;
        }
        self::$exportOutput .= $part;
    }

    /**
     * The one guarded match attempt, under PREG_UNMATCHED_AS_NULL and
     * PREG_OFFSET_CAPTURE, so a participating group is [string value, int
     * byte offset] and a non-participating one a null value at offset -1.
     * A pattern the engine answers false for is an error, carried as one.
     *
     * @return array{result: int|false, groups: array<int|string, array{string|null, int}>, error: string|null}
     */
    private static function match(string $pattern, string $subject): array
    {
        self::$engine ??= new PcreEngine();
        $outcome = self::$engine->match($pattern, $subject, \PREG_UNMATCHED_AS_NULL | \PREG_OFFSET_CAPTURE);

        if (null === $outcome->matched) {
            return ['result' => false, 'groups' => [], 'error' => $outcome->error];
        }

        /** @var array<int|string, array{string|null, int}> $groups */
        $groups = $outcome->groups;

        return ['result' => true === $outcome->matched ? 1 : 0, 'groups' => $groups, 'error' => null];
    }

    /**
     * The expectation judged against the pattern's own groups: every key
     * resolved to the group number it names, or the refusal that names what
     * the pattern really has.
     *
     * @param array<int|string, mixed> $expected
     *
     * @return Expectation|string the expectation read, or the refusal text
     */
    private static function judge(array $expected, PatternInfo $info, bool $noAutoCapture): Expectation|string
    {
        // Under n the engine keeps the NAMED groups capturing, renumbered
        // from 1, and drops the un-named ones — and these views model
        // exactly that, so names and numbers alike are judged against them.
        $numbers = [];
        foreach ($expected as $key => $spelling) {
            if (\is_int($key) || ('' !== ($digitable = (string) $key) && \strlen($digitable) === strspn($digitable, '0123456789'))) {
                $number = (int) $key;
                if (0 > $number || $number > $info->captureCount) {
                    if ($noAutoCapture) {
                        return sprintf(
                            'the pattern has no group %d under the n modifier; only named groups capture under it, renumbered from 1. Its groups are %s.',
                            $number,
                            self::groupList($info),
                        );
                    }

                    return sprintf('the pattern has no group %d; its groups are %s.', $number, self::groupList($info));
                }

                $numbers[$key] = $number;

                continue;
            }

            $owned = $info->names[$key] ?? null;
            if (null === $owned) {
                return sprintf("the pattern has no group named '%s'; its groups are %s.", $key, self::groupList($info));
            }

            if (\count($owned) > 1) {
                return sprintf(
                    "the group name '%s' owns several group numbers (%s); assert by number instead.",
                    $key,
                    implode(', ', $owned),
                );
            }

            $numbers[$key] = $owned[0];
        }

        foreach ($expected as $key => $spelling) {
            if (true === $spelling || \is_string($spelling)) {
                continue;
            }

            if (false === $spelling) {
                if (0 === $numbers[$key]) {
                    return 'group 0 is the whole match: it participates whenever the pattern matches, so expecting it not to contradicts the match.';
                }

                continue;
            }

            if (\is_array($spelling)
                && 2 === \count($spelling)
                && \array_key_exists(0, $spelling)
                && \array_key_exists(1, $spelling)
                && \is_string($spelling[0])
                && \is_int($spelling[1])
            ) {
                continue;
            }

            return sprintf(
                'unknown expectation for %s: %s. Expected true (participated), false (did not participate), a string value, or [value, byte offset].',
                \is_int($key) ? "group {$key}" : "group '{$key}'",
                self::export($spelling),
            );
        }

        return new Expectation($numbers, $expected);
    }

    /**
     * The pattern's groups as a refusal lists them: the whole match, then
     * every capture group by number, its names beside it when it has any.
     */
    private static function groupList(PatternInfo $info): string
    {
        $names = [];
        foreach ($info->names as $name => $owned) {
            foreach ($owned as $number) {
                $names[$number][] = $name;
            }
        }

        $groups = ['0 (the whole match)'];
        for ($number = 1; $number <= $info->captureCount; $number++) {
            $groups[] = isset($names[$number])
                ? sprintf("%d '%s'", $number, implode('/', $names[$number]))
                : (string) $number;
        }

        return implode(', ', $groups);
    }

    /**
     * The failure text for a library exception: its own message, and the
     * caret snippet it carries when it carries one.
     */
    private static function libraryFailure(RegexException $e): string
    {
        $snippet = $e->caretSnippet ?? '';

        return '' === $snippet ? $e->getMessage() : $e->getMessage()."\n".self::readableSnippet($snippet);
    }

    /**
     * The failure text for the ReDoS verdict: nothing when one attempt is
     * proven linear and its search read with no quadratic witness, else
     * the verdict in the assertion's own words, led by its stable prefix.
     */
    private static function verdictFailure(RedosAnalysis $verdict): ?string
    {
        if (RedosProof::Proven === $verdict->proof && RedosComplexity::Linear === $verdict->complexity && null === $verdict->searchCost) {
            // No witness found is no search read: one the analyzer could
            // not read may be quadratic all the same.
            return $verdict->isSearchRead()
                ? null
                : 'could not analyze: unanchored search not read exactly. One match attempt is proven linear, but the analyzer could not read the unanchored search that retries it at each offset: that search may be quadratic.';
        }

        if (null !== $verdict->searchCost) {
            return sprintf(
                'proven unsafe: quadratic unanchored search. One match attempt is linear, but an unanchored search retries it at every start of a run of %s, a cost the analyzer holds a degree-%d witness for.',
                self::export($verdict->searchCost->run),
                $verdict->searchCost->degree,
            );
        }

        if (null !== $verdict->witness) {
            return sprintf('proven unsafe: %s. A witness input is %s.', $verdict->headline(), $verdict->witness->render());
        }

        if (null !== $verdict->error) {
            return sprintf('could not analyze: the analyzer returned an error: %s', self::cleanError($verdict->error));
        }

        if (RedosProof::BudgetExceeded === $verdict->proof) {
            return 'could not analyze: the analysis budget was exceeded before any verdict was reached.';
        }

        return sprintf("could not analyze: %s; the pattern sits outside the analyzer's model.", $verdict->headline());
    }

    /**
     * What the assertion for every match says of a verdict, given what
     * the one for preg_match() says of it: the quadratic cost of the
     * search of every match first, then that failure, then the search of
     * every match left unread. Nothing when both pass.
     */
    private static function everyMatchFailure(RedosAnalysis $verdict, ?string $failure): ?string
    {
        // The analysis looks for this cost where it holds no witness
        // against the attempt or the search of preg_match(), and may find
        // one where it could not read that search: what is proven leads
        // what was not read.
        if (null !== $verdict->everyMatchSearchCost) {
            return sprintf(
                'proven unsafe: quadratic search of every match. One match attempt is linear, but preg_match_all(), preg_replace(), preg_split() and the other functions that look for every match read the rest of a run of %s again at each match, a cost the analyzer holds a degree-%d witness for.',
                self::export($verdict->everyMatchSearchCost->run),
                $verdict->everyMatchSearchCost->degree,
            );
        }

        if (null !== $failure || $verdict->isEveryMatchSearchRead()) {
            return $failure;
        }

        return 'could not analyze: search of every match not read exactly. One match attempt is proven linear, but the analyzer could not read what preg_match_all(), preg_replace(), preg_split() and the other functions that look for every match add to its search: their search may be quadratic.';
    }

    /**
     * The analyzer's error text without its exception class name, which the
     * verdict carries in front of the message itself.
     */
    private static function cleanError(string $error): string
    {
        $cut = strpos($error, ': ');

        return false === $cut || !str_contains(substr($error, 0, $cut), '\\') ? $error : substr($error, $cut + 2);
    }
}
