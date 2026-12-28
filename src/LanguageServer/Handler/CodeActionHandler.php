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

namespace PHPRegex\LanguageServer\Handler;

use PHPRegex\LanguageServer\Converter\PatternSpan;
use PHPRegex\LanguageServer\Converter\PositionConverter;
use PHPRegex\LanguageServer\Document\DocumentManager;
use PHPRegex\LanguageServer\Document\PatternVersions;
use PHPRegex\LanguageServer\Document\RegexOccurrence;
use PHPRegex\LanguageServer\Exception\InvalidParamsException;
use PHPRegex\LanguageServer\Protocol\Message;
use PHPRegex\LanguageServer\Protocol\Params;
use PHPRegex\LanguageServer\Protocol\Transport;
use PHPRegex\Linter\Config\JudgedRange;
use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\ConstraintsByLine;
use PHPRegex\Linter\Extraction\PhpStringLiteral;
use PHPRegex\Linter\Extraction\TargetMarkers;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Optimizer\RewriteOverARange;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\FormattingException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Printer\FormatResult;
use PHPRegex\Parser\Printer\PatternFormatter;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Parser\Text\Utf8;
use PHPRegex\Toolkit\Regex;

/**
 * Handles textDocument/codeAction requests.
 *
 * A code action: a rewrite of the literal, or the quick fix of the
 * diagnostics it answers.
 *
 * @phpstan-type RewriteAction array{
 *     title: string,
 *     kind: 'refactor.rewrite',
 *     edit: array{changes: array<string, list<array{range: Range, newText: string}>>},
 * }
 * @phpstan-type CodeAction RewriteAction|array{
 *     title: string,
 *     kind: 'quickfix',
 *     diagnostics: list<array{code?: int|string|null, range?: Range}>,
 *     isPreferred: true,
 *     edit: array{changes: array<string, list<array{range: Range, newText: string}>>},
 * }
 *
 * @phpstan-import-type Position from RegexOccurrence
 * @phpstan-import-type Range from RegexOccurrence
 *
 * @internal
 */
final class CodeActionHandler
{
    /**
     * Unicode-related lint IDs that can be fixed by adding /u flag.
     */
    private const UNICODE_LINT_IDS = [
        'regex.lint.unicode.shorthandWithoutU',
        'regex.lint.unicode.propertyWithoutU',
        'regex.lint.unicode.bracedHexWithoutU',
        'regex.lint.unicode.multibyteInClassWithoutU',
        'regex.lint.unicode.quantifiedMultibyteWithoutU',
    ];

    /**
     * What a continuation line of a formatted pattern gets on top of the
     * indentation of the line the literal starts on.
     */
    private const CONTINUATION_INDENT = '    ';

    /**
     * The bytes a modifier of a pattern is spelled with.
     */
    private const MODIFIERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private readonly PatternFormatter $formatter;

    private readonly PatternVersions $versions;

    /**
     * @param array<string, bool> $lintRules the lint rules regex.json turns on or off, by id
     * @param JudgedRange|null    $judged    the versions the project is judged for: a rewrite is offered for all
     *                                       those that run the pattern
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly DocumentManager $documents,
        private readonly Regex $regex,
        private readonly array $lintRules = [],
        ?JudgedRange $judged = null
    ) {
        $this->formatter = new PatternFormatter(target: $regex->target());
        $this->versions = new PatternVersions($regex, $judged);
    }

    /**
     * Handle textDocument/codeAction request.
     */
    public function handle(Message $message): void
    {
        $params = $message->params ?? [];
        /** @var array{uri?: string} $textDocument */
        $textDocument = $params['textDocument'] ?? [];
        $uri = isset($textDocument['uri']) && \is_string($textDocument['uri']) ? $textDocument['uri'] : null;

        // A notification is never answered; a request always is, with no
        // action when it names no document or no range, and Invalid params
        // when its range or its context's diagnostics are malformed.
        if (null === $message->id) {
            return;
        }

        /** @var array{diagnostics?: list<array{code?: int|string|null, range?: Range}>} $context checked below */
        $context = $params['context'] ?? [];

        try {
            $range = Params::range($message, 'range');
            Params::checkContext($message);
        } catch (InvalidParamsException $e) {
            $this->transport->error($message->id, Params::INVALID_PARAMS, $e->getMessage());

            return;
        }

        if (null === $uri || null === $range) {
            $this->transport->success($message->id, []);

            return;
        }

        $codeActions = [];

        // Find regex occurrences that overlap with the requested range
        $occurrences = $this->findOccurrencesInRange($uri, $range);

        $diagnostics = $this->unicodeDiagnosticsByOccurrence($occurrences, $context['diagnostics'] ?? []);

        // Several calls may read one literal, each its own pattern: the
        // readings of each literal, in the order of the source.
        $literals = [];
        foreach ($occurrences as $i => $occurrence) {
            $literals[$occurrence->byteOffset][$i] = $occurrence;
        }

        $content = $this->documents->getContent($uri) ?? '';
        $marked = ConstraintsByLine::of([] === $literals ? [] : TargetMarkers::read($content));
        [$elsewhere, $unsure] = [] === $literals ? [[], []] : $this->documents->patternsReadElsewhere($uri);
        foreach ($literals as $readings) {
            foreach ($readings as $i => $occurrence) {
                foreach ($this->getUnicodeFixActions($occurrence, $uri, $content, $diagnostics[$i] ?? []) as $action) {
                    $codeActions[] = $action;
                }
            }

            // A call that reads the literal with something known at run
            // time only may read any rewrite of it otherwise.
            $literal = reset($readings);
            if (\in_array(self::valueOf($literal), $unsure[$literal->line] ?? [], true)) {
                continue;
            }
            foreach ($this->getRewriteActions(self::withReadingsElsewhere($readings, $elsewhere), $uri, $marked) as $action) {
                $codeActions[] = $action;
            }
        }

        $this->transport->success($message->id, $codeActions);
    }

    /**
     * Find occurrences that overlap with the given range.
     *
     * @param Range $range
     *
     * @return list<RegexOccurrence>
     */
    private function findOccurrencesInRange(string $uri, array $range): array
    {
        $occurrences = [];

        foreach ($this->documents->getOccurrences($uri) as $occurrence) {
            // Each action edits the literal: an argument naming a pattern
            // another file writes holds none.
            if (null === $occurrence->writtenElsewhere && $this->rangesOverlap($occurrence->start, $occurrence->end, $range['start'], $range['end'])) {
                $occurrences[] = $occurrence;
            }
        }

        return $occurrences;
    }

    /**
     * Check if two ranges overlap.
     *
     * @param Position $start1
     * @param Position $end1
     * @param Position $start2
     * @param Position $end2
     */
    private function rangesOverlap(array $start1, array $end1, array $start2, array $end2): bool
    {
        // Check if range1 ends before range2 starts
        if ($end1['line'] < $start2['line']
            || ($end1['line'] === $start2['line'] && $end1['character'] < $start2['character'])) {
            return false;
        }

        // Check if range2 ends before range1 starts
        if ($end2['line'] < $start1['line']
            || ($end2['line'] === $start1['line'] && $end2['character'] < $start1['character'])) {
            return false;
        }

        return true;
    }

    /**
     * Assign each Unicode diagnostic to at most one containing literal.
     * Occurrences are in source order (RegexFinder), so a binary search
     * avoids scanning every diagnostic for every action. Diagnostics may
     * cover a node inside the literal rather than the whole literal.
     *
     * @param list<RegexOccurrence>                              $occurrences
     * @param list<array{code?: int|string|null, range?: Range}> $diagnostics
     *
     * @return array<int, list<array{code?: int|string|null, range?: Range}>>
     */
    private function unicodeDiagnosticsByOccurrence(array $occurrences, array $diagnostics): array
    {
        $indexed = [];
        foreach ($diagnostics as $diagnostic) {
            $range = $diagnostic['range'] ?? null;
            if (null === $range || !\in_array($diagnostic['code'] ?? null, self::UNICODE_LINT_IDS, true)) {
                continue;
            }
            $start = [$range['start']['line'], $range['start']['character']];
            $end = [$range['end']['line'], $range['end']['character']];
            if ($end < $start) {
                continue;
            }

            $low = 0;
            $high = \count($occurrences);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                $position = $occurrences[$middle]->start;
                if ([$position['line'], $position['character']] <= $start) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $i = $low - 1;
            if ($i >= 0) {
                $position = $occurrences[$i]->end;
                if ($end <= [$position['line'], $position['character']]) {
                    $indexed[$i][] = $diagnostic;
                }
            }
        }

        return $indexed;
    }

    /**
     * Get code actions for fixing Unicode lint issues: the flag inserted
     * after the closing delimiter, the rest of the literal as it is
     * spelled, its escapes included.
     *
     * @param list<array{code?: int|string|null, range?: Range}> $diagnostics
     *
     * @return list<CodeAction>
     */
    private function getUnicodeFixActions(RegexOccurrence $occurrence, string $uri, string $content, array $diagnostics): array
    {
        $actions = [];

        // PCRE refuses a pattern under u that holds a byte no UTF-8
        // character takes.
        if (!mb_check_encoding($occurrence->pattern, 'UTF-8')) {
            return [];
        }

        // Null when the flags already hold u: a "/u" in the body, as in
        // "#/users/\p{L}+#", is no flag. The flag goes where the literal
        // spells the byte after the closing delimiter, which the literal
        // holds even when the call adds modifiers of its own.
        $fixed = $this->addUnicodeFlag($occurrence->pattern);
        if (null === $fixed) {
            return [];
        }

        // The issues u leaves: a shorthand an option of "a" keeps to ASCII,
        // "(?aW)" for \w, which UCP does not lift. The flag is added after
        // the body, so each stands at the offset it has without u.
        $kept = $this->unicodeIssues($fixed, ['unicode.shorthandWithoutU' => true]);
        if (null === $kept) {
            return [];
        }

        if ([] !== $diagnostics) {
            // The fix names the diagnostics it lifts, and only those.
            $starts = self::startsByRule($kept, PatternSpan::of($occurrence, new PositionConverter($content)));
            $diagnostics = array_values(array_filter(
                $diagnostics,
                static fn (array $diagnostic): bool => !self::holdsAny($diagnostic, $starts),
            ));
            $hasUnicodeIssue = [] !== $diagnostics;
        } else {
            // Without a diagnostic from the client, the linter is asked.
            $issues = $this->unicodeIssues($occurrence->pattern, $this->lintRules);
            if (null === $issues) {
                return [];
            }
            $hasUnicodeIssue = [] !== array_diff_key($issues, $kept);
        }

        if (!$hasUnicodeIssue) {
            return [];
        }

        // The first byte the two patterns differ at is the flag.
        $at = strspn($occurrence->pattern ^ $fixed, "\0");
        $spelling = PhpStringLiteral::spellingOffsets($occurrence->literal);
        if (null !== $spelling && isset($spelling[$at])) {
            $position = PositionConverter::positionIn($content, $occurrence->byteOffset + $spelling[$at]);
            $actions[] = [
                'title' => 'Add /u flag for Unicode support',
                'kind' => 'quickfix',
                'diagnostics' => $diagnostics,
                'isPreferred' => true,
                'edit' => [
                    'changes' => [
                        $uri => [
                            [
                                'range' => [
                                    'start' => $position,
                                    'end' => $position,
                                ],
                                'newText' => 'u',
                            ],
                        ],
                    ],
                ],
            ];
        }

        return $actions;
    }

    /**
     * The Unicode issues the linter finds in a pattern, by rule and offset;
     * null when the parser refuses the pattern.
     *
     * @param array<string, bool> $rules
     *
     * @return array<string, array{id: string, offset: int, end: int|null}>|null
     */
    private function unicodeIssues(string $pattern, array $rules): ?array
    {
        try {
            $issues = (new PatternLinter($this->regex->target(), $rules))->analyze($this->regex->parse($pattern));
        } catch (LexerException|LimitException|ParserException) {
            return null;
        }

        $found = [];
        foreach ($issues as $issue) {
            if (\in_array($issue->id, self::UNICODE_LINT_IDS, true)) {
                $offset = $issue->offset ?? 0;
                $found[$issue->id.'@'.$offset] = ['id' => $issue->id, 'offset' => $offset, 'end' => $issue->end];
            }
        }

        return $found;
    }

    /**
     * Where the issues start in the document, line and character, by rule
     * and in order: each is placed once, whatever the number of diagnostics
     * read against them.
     *
     * @param array<string, array{id: string, offset: int, end: int|null}> $issues
     *
     * @return array<string, list<array{int, int}>>
     */
    private static function startsByRule(array $issues, PatternSpan $span): array
    {
        $starts = [];
        foreach ($issues as $issue) {
            $start = $span->range($issue['offset'], $issue['end'])['start'];
            $starts[$issue['id']][] = [$start['line'], $start['character']];
        }

        foreach ($starts as &$ofTheRule) {
            sort($ofTheRule);
        }

        return $starts;
    }

    /**
     * Whether the diagnostic is one of the issues: of its rule, its range
     * holding the start of the issue's. The first start the range does not
     * leave behind tells, found by a binary search.
     *
     * @param array{code?: int|string|null, range?: Range} $diagnostic
     * @param array<string, list<array{int, int}>>         $starts
     */
    private static function holdsAny(array $diagnostic, array $starts): bool
    {
        $range = $diagnostic['range'] ?? null;
        $ofTheRule = $starts[$diagnostic['code'] ?? ''] ?? [];
        if (null === $range) {
            return false;
        }

        $from = [$range['start']['line'], $range['start']['character']];
        $low = 0;
        $high = \count($ofTheRule);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($ofTheRule[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return isset($ofTheRule[$low]) && $ofTheRule[$low] < [$range['end']['line'], $range['end']['character']];
    }

    /**
     * What the literal of an occurrence spells: the pattern without what
     * the call adds. The quoted literal the finder read always decodes.
     */
    private static function valueOf(RegexOccurrence $occurrence): string
    {
        return PhpStringLiteral::decode($occurrence->literal) ?? $occurrence->pattern;
    }

    /**
     * The readings of a literal, with those of the calls of the open
     * documents that read it through a name, each pattern once: the
     * literal's value, and what the call adds to it. Two literals of one
     * line spelled alike count for each other.
     *
     * @param non-empty-array<int, RegexOccurrence> $readings  the readings of one literal in its own document
     * @param array<int, list<string>>              $elsewhere the patterns read elsewhere, by the line of their literal
     *
     * @return non-empty-list<RegexOccurrence>
     */
    private static function withReadingsElsewhere(array $readings, array $elsewhere): array
    {
        $literal = reset($readings);
        $value = self::valueOf($literal);
        $read = array_map(static fn (RegexOccurrence $reading): string => $reading->pattern, $readings);
        $all = array_values($readings);
        foreach (array_diff(array_unique($elsewhere[$literal->line] ?? []), $read) as $pattern) {
            if (str_starts_with($pattern, $value) && \strlen($pattern) === \strlen($value) + strspn($pattern, self::MODIFIERS, \strlen($value))) {
                $all[] = new RegexOccurrence($pattern, $literal->start, $literal->end, $literal->byteOffset, $literal->literal);
            }
        }

        return $all;
    }

    /**
     * The rewrites of a literal: each offered once, and only when every
     * call reading the literal reads the same new literal. A call that
     * adds modifiers to the pattern ("u" for Nette's utf8: true) reads the
     * rewrite of its pattern; the literal is written without them.
     *
     * @param non-empty-array<int, RegexOccurrence> $readings the readings of one literal
     * @param ConstraintsByLine                     $marked   what the "@regex-target" markers of the document keep
     *
     * @return list<RewriteAction>
     */
    private function getRewriteActions(array $readings, string $uri, ConstraintsByLine $marked): array
    {
        $agreed = null;
        foreach ($readings as $occurrence) {
            $rewrites = [];
            $value = self::valueOf($occurrence);
            foreach ([...$this->optimization($occurrence, PatternVersions::constraintOn($occurrence, $marked)), ...$this->layouts($occurrence, $uri)] as $title => $pattern) {
                $written = self::withoutAddedModifiers($pattern, substr($occurrence->pattern, \strlen($value)));
                if (null !== $written && $written !== $value) {
                    $rewrites[$title] = $written;
                }
            }

            $agreed = null === $agreed ? $rewrites : array_intersect_assoc($agreed, $rewrites);
        }

        $occurrence = reset($readings);
        $actions = [];
        foreach ($agreed as $title => $pattern) {
            $actions[] = $this->rewriteAction($title, $occurrence, $uri, $pattern);
        }

        return $actions;
    }

    /**
     * The pattern written without the modifiers a call adds to the one its
     * literal spells, one of each taken from its flags; null when its flags
     * do not hold them all.
     */
    private static function withoutAddedModifiers(string $pattern, string $added): ?string
    {
        $length = \strlen($pattern) - strspn(strrev($pattern), self::MODIFIERS);
        $flags = substr($pattern, $length);
        foreach (Bytes::split($added) as $modifier) {
            $at = strrpos($flags, $modifier);
            if (false === $at) {
                return null;
            }

            $flags = substr_replace($flags, '', $at, 1);
        }

        return substr($pattern, 0, $length).$flags;
    }

    /**
     * The optimized pattern, by the title of its action, when the
     * optimizer changes it for the lowest version that runs the pattern and
     * the rewrite holds on the others. None when the code around the pattern
     * keeps no version.
     *
     * @return array<string, string>
     */
    private function optimization(RegexOccurrence $occurrence, ?TargetConstraint $constraint): array
    {
        $regex = $this->versions->regexFor($constraint);
        if (null === $regex) {
            return [];
        }

        try {
            // The automata prove every other rewrite: a flag nothing reads
            // and a backslash no one needs go along with one, and are no
            // reason to offer one.
            $result = $regex->optimize($occurrence->pattern);
            $kinds = array_filter($result->kinds, static fn (RewriteKind $kind): bool => !\in_array($kind, [RewriteKind::UnusedFlag, RewriteKind::Respelled], true));

            return [] === $kinds || !RewriteOverARange::holds($result, $this->versions->rangeFor($constraint)) ? [] : ['Apply regex optimization' => $result->optimized];
        } catch (ExceptionInterface) {
            // A pattern that does not parse, or one PCRE refuses, has no
            // rewrite to offer, nor has one the library gives up on: the
            // other actions of the literal are offered all the same.
            return [];
        }
    }

    /**
     * The pattern laid out over lines and put back on one line, by the
     * title of their actions.
     *
     * Each is offered only when it would change the literal's text: a
     * literal the format action wrote carries the extra indentation of its
     * continuation lines, so the formatter alone would call it changed.
     *
     * @return array<string, string>
     */
    private function layouts(RegexOccurrence $occurrence, string $uri): array
    {
        try {
            $ast = $this->regex->parse($occurrence->pattern);
        } catch (LexerException|LimitException|ParserException) {
            return [];
        }

        $layouts = [];

        $formatted = $this->layout(fn (RegexNode $ast): FormatResult => $this->formatter->format($ast), $ast);
        if (null !== $formatted) {
            // Every line break of a formatted pattern is layout, so shifting
            // the continuation lines does not change what it matches. A blank
            // line stays blank.
            $indent = $this->lineIndentation($occurrence, $uri).self::CONTINUATION_INDENT;
            $lines = explode("\n", $formatted);
            foreach ($lines as $i => $line) {
                if ($i > 0 && '' !== $line) {
                    $lines[$i] = $indent.$line;
                }
            }
            $layouts['Format pattern over lines'] = implode("\n", $lines);
        }

        $compacted = $this->layout(fn (RegexNode $ast): FormatResult => $this->formatter->compact($ast), $ast);
        if (null !== $compacted) {
            $layouts['Compact pattern to one line'] = $compacted;
        }

        return $layouts;
    }

    /**
     * The pattern the formatter writes, or null when it refuses to or
     * cannot write one that reads back as the same pattern.
     *
     * @param \Closure(RegexNode): FormatResult $layout
     */
    private function layout(\Closure $layout, RegexNode $ast): ?string
    {
        try {
            $result = $layout($ast);
        } catch (FormattingException) {
            return null;
        }

        return null === $result->refusal ? $result->pattern : null;
    }

    /**
     * The spaces and tabs the literal's first line starts with, as written.
     */
    private function lineIndentation(RegexOccurrence $occurrence, string $uri): string
    {
        $content = $this->documents->getContent($uri) ?? '';
        $before = substr($content, 0, $occurrence->byteOffset);
        // Behind a leading line break, the last one sits where the line starts.
        $lineStart = (int) strrpos("\n".$before, "\n");

        return substr($before, $lineStart, strspn($before, " \t", $lineStart));
    }

    /**
     * A refactor.rewrite action replacing the literal with the pattern.
     *
     * @return RewriteAction
     */
    private function rewriteAction(string $title, RegexOccurrence $occurrence, string $uri, string $pattern): array
    {
        return [
            'title' => $title,
            'kind' => 'refactor.rewrite',
            'edit' => [
                'changes' => [
                    $uri => [
                        [
                            'range' => [
                                'start' => $occurrence->start,
                                'end' => $occurrence->end,
                            ],
                            'newText' => $this->asPhpString($pattern),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The pattern as a PHP string literal, ready to replace the one in the
     * source.
     *
     * A pattern is free to hold a quote — "/it's/" is a fine regex — and
     * wrapping it in quotes without escaping produced source the editor
     * could not parse. One holding a byte no UTF-8 character takes is
     * written between double quotes, that byte as \xHH: the edit travels as
     * JSON, which holds UTF-8 only.
     */
    private function asPhpString(string $pattern): string
    {
        if (mb_check_encoding($pattern, 'UTF-8')) {
            return var_export($pattern, true);
        }

        $literal = '';
        $length = \strlen($pattern);
        for ($i = 0; $i < $length;) {
            $character = substr($pattern, $i, Utf8::width($pattern, $i));
            if (mb_check_encoding($character, 'UTF-8')) {
                $literal .= strtr($character, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']);
                $i += \strlen($character);
            } else {
                $literal .= \sprintf('\\x%02X', \ord($pattern[$i++]));
            }
        }

        return '"'.$literal.'"';
    }

    /**
     * Add /u flag to a regex pattern.
     */
    private function addUnicodeFlag(string $pattern): ?string
    {
        if (\strlen($pattern) < 2) {
            return null;
        }

        $delimiter = $pattern[0];
        $closingDelimiters = ['/' => '/', '#' => '#', '~' => '~', '@' => '@', '!' => '!', '%' => '%',
            '(' => ')', '[' => ']', '{' => '}', '<' => '>'];

        $closingDelimiter = $closingDelimiters[$delimiter] ?? $delimiter;

        // Find the last occurrence of the closing delimiter
        $lastDelimPos = strrpos($pattern, $closingDelimiter);
        if (false === $lastDelimPos || 0 === $lastDelimPos) {
            return null;
        }

        // Extract existing flags
        $flags = substr($pattern, $lastDelimPos + 1);

        // Already has /u
        if (str_contains($flags, 'u')) {
            return null;
        }

        // Add /u flag
        return substr($pattern, 0, $lastDelimPos + 1).'u'.$flags;
    }
}
