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

namespace PHPRegex\Linter;

use PHPRegex\Linter\Advice\ReplacementReferences;
use PHPRegex\Linter\Extraction\QuotedTextFact;
use PHPRegex\Linter\Extraction\ReplacementFact;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Parser\Analysis\GroupNumbering;
use PHPRegex\Parser\Analysis\GroupNumberingCollector;
use PHPRegex\Parser\RegexParser;

/**
 * The mistakes of a call around the pattern it reads, from the facts the
 * extraction read of it.
 *
 * @internal
 */
final class CallAnalyzer
{
    /**
     * How many references of the replacements are kept, some 6 MB of them:
     * the next call past that starts again from none.
     */
    private const KEPT_REFERENCES = 65_536;

    /**
     * Kept for the whole run: a pattern read again takes its time again,
     * and leaves more memory behind than its groups weigh where the cycle
     * collector is off, as bin/regex has it.
     *
     * @var array<string, array{string, array{string, GroupNumbering|null}}> pattern => what tells its groups from
     *                                                                       others, then the pattern as a report
     *                                                                       shows it with its groups, null when it
     *                                                                       cannot be read
     */
    private array $groups = [];

    /**
     * For the calls that share a list of texts: nothing else in a run
     * weighs what a text writes, so that it is not kept for all of them.
     *
     * @var array<string, ReplacementReferences> by the replacement that writes them
     */
    private array $references = [];

    private int $keptReferences = 0;

    /**
     * @param array<string, bool> $rules the rules map, as regex.json's checks.lint.rules writes it
     */
    public function __construct(private readonly RegexParser $regex, private readonly array $rules = []) {}

    /**
     * @param list<PatternOccurrence> $calls each a fact of a call
     *
     * @return list<LintIssue>
     */
    public function analyze(array $calls): array
    {
        $quotes = RuleCatalog::enables($this->rules, RuleCatalog::QUOTE_MISSING_DELIMITER);
        $replaces = RuleCatalog::enables($this->rules, RuleCatalog::REPLACEMENT_UNDEFINED_GROUP);
        $issues = [];
        foreach ($calls as $call) {
            $fact = $call->call;
            if ($quotes && $fact instanceof QuotedTextFact) {
                $issues[] = self::missingDelimiter($call, $fact->delimiter);
            } elseif ($replaces && $fact instanceof ReplacementFact) {
                array_push($issues, ...$this->undefinedGroups($call, $fact));
            }
        }

        return $issues;
    }

    private static function missingDelimiter(PatternOccurrence $call, string $delimiter): LintIssue
    {
        // A control character or a byte of no character is spelled as PHP
        // reads it in double quotes.
        $spelled = $delimiter >= ' ' && $delimiter <= '~' ? $delimiter : \sprintf('\x%02X', \ord($delimiter));
        $named = '"' === $delimiter ? "'\"'" : '"'.$spelled.'"';

        return LintIssue::at(
            $call,
            LintSeverity::Warning,
            \sprintf('preg_quote() does not escape %s, the delimiter of the pattern: a text that holds %1$s ends the pattern early.', $named),
            RuleCatalog::QUOTE_MISSING_DELIMITER,
            hint: \sprintf('Pass the delimiter as its second argument: preg_quote($text, %s).', $spelled === $delimiter && "'" !== $delimiter ? "'".$delimiter."'" : $named),
        );
    }

    /**
     * The references of a replacement to a group none of its patterns has:
     * which pattern a run reads is not known, and one that cannot be read
     * may have the group. Each is told once, against the pattern with the
     * most groups, the one the reference comes closest to. And the names it
     * writes that a group of one of its patterns has: PHP leaves them in the
     * result whichever runs. Of several texts, one with no mistake may be
     * the one the code gives these patterns: nothing is said of the others.
     *
     * @return list<LintIssue>
     */
    private function undefinedGroups(PatternOccurrence $call, ReplacementFact $fact): array
    {
        if ($this->keptReferences > self::KEPT_REFERENCES) {
            $this->references = [];
            $this->keptReferences = 0;
        }

        $issues = [];
        foreach ($fact->pairs as [$patterns, $texts]) {
            $read = $this->byTheirGroups($patterns);
            $wrong = [];
            foreach ($texts as $text) {
                $references = $this->references[$text] ?? $this->readReferences($text);
                if (!$references->areWrongWith($read)) {
                    continue 2;
                }

                $wrong[] = $references;
            }

            foreach ($wrong as $references) {
                foreach ($references->mistakesWith($read, true, $call->source) as [[$message, $hint]]) {
                    $issues[$message] ??= LintIssue::at($call, LintSeverity::Warning, $message, RuleCatalog::REPLACEMENT_UNDEFINED_GROUP, hint: $hint);
                }
            }
        }

        return array_values($issues);
    }

    /**
     * One pattern for each set of groups the patterns have, the one with
     * the most groups first: those that have the same take the same
     * references.
     *
     * @param list<string> $patterns
     *
     * @return list<array{string, GroupNumbering|null}>
     */
    private function byTheirGroups(array $patterns): array
    {
        $read = [];
        foreach ($patterns as $pattern) {
            [$groups, $shown] = $this->groups[$pattern] ??= $this->readGroups($pattern);
            $read[$groups] ??= $shown;
        }

        usort($read, static fn (array $one, array $other): int => ($other[1]->maxGroupNumber ?? 0) <=> ($one[1]->maxGroupNumber ?? 0));

        return $read;
    }

    /**
     * A text counts for one more than its references: it is kept too.
     */
    private function readReferences(string $text): ReplacementReferences
    {
        $references = ReplacementReferences::of($text);
        $this->keptReferences += 1 + $references->size();

        return $this->references[$text] = $references;
    }

    /**
     * @return array{string, array{string, GroupNumbering|null}}
     */
    private function readGroups(string $pattern): array
    {
        $numbering = $this->regex->validate($pattern)->isValid ? (new GroupNumberingCollector())->collect($this->regex->parse($pattern)) : null;

        return [null === $numbering ? '' : serialize([$numbering->maxGroupNumber, $numbering->namedGroups]), [RedosFinding::displayPattern($pattern), $numbering]];
    }
}
