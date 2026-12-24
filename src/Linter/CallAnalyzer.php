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
use PHPRegex\Linter\Extraction\CallFact;
use PHPRegex\Linter\Rule\RuleCatalog;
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
        $issues = [];
        foreach ($calls as $call) {
            $fact = $call->call;
            $found = match ($fact?->kind) {
                CallFact::QUOTING => [$this->missingDelimiter($call, $fact->delimiter)],
                CallFact::REPLACEMENT => $this->undefinedGroups($call, $fact),
                default => [],
            };

            foreach ($found as $issue) {
                if (RuleCatalog::enables($this->rules, $issue->id())) {
                    $issues[] = $issue;
                }
            }
        }

        return $issues;
    }

    private function missingDelimiter(PatternOccurrence $call, string $delimiter): LintIssue
    {
        return LintIssue::at(
            $call,
            LintSeverity::Warning,
            \sprintf('preg_quote() does not escape "%s", the delimiter of the pattern: a text that holds "%1$s" ends the pattern early.', $delimiter),
            RuleCatalog::QUOTE_MISSING_DELIMITER,
            hint: \sprintf('Pass the delimiter as its second argument: preg_quote($text, %s).', "'" === $delimiter ? '"\'"' : "'".$delimiter."'"),
        );
    }

    /**
     * The references of a replacement to a group none of its patterns has,
     * told against the one with the most groups: which pattern a run reads
     * is not known, and any that cannot be read may have the group.
     *
     * @return list<LintIssue>
     */
    private function undefinedGroups(PatternOccurrence $call, CallFact $fact): array
    {
        $most = null;
        foreach ($fact->patterns as $pattern) {
            if (!$this->regex->validate($pattern)->isValid) {
                return [];
            }

            $numbering = (new GroupNumberingCollector())->collect($this->regex->parse($pattern));
            if (null === $most || $numbering->maxGroupNumber > $most[1]->maxGroupNumber) {
                $most = [$pattern, $numbering];
            }
        }

        $issues = [];
        foreach (null === $most ? [] : ReplacementReferences::mistakes($fact->replacement, [$most], false, $call->source) as [$message, $hint]) {
            $issues[] = LintIssue::at($call, LintSeverity::Warning, $message, RuleCatalog::REPLACEMENT_UNDEFINED_GROUP, hint: $hint);
        }

        return $issues;
    }
}
