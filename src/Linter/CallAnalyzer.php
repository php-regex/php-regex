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
     * @var array<string, array{string, int, array{string, GroupNumbering|null}}> pattern => what tells its groups
     *                                                                            from others, its rank among the
     *                                                                            patterns read, then the pattern as a
     *                                                                            report shows it with its groups,
     *                                                                            null when it cannot be read
     */
    private array $groups = [];

    /**
     * @var array<string, ReplacementReferences>
     */
    private array $references = [];

    /**
     * @var array<string, array<string, list<array{string, string|null}>>> replacement => the call and the ranks of
     *                                                                     the patterns it goes with => its mistakes
     */
    private array $mistakes = [];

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
            $found = match (true) {
                $fact instanceof QuotedTextFact => [self::missingDelimiter($call, $fact->delimiter)],
                $fact instanceof ReplacementFact => $this->undefinedGroups($call, $fact),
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
        $issues = [];
        foreach ($fact->pairs as [$patterns, $texts]) {
            $read = $this->byTheirGroups($patterns);
            $with = $call->source.' '.implode(' ', array_column($read, 0));
            $found = [];
            foreach ($texts as $text) {
                $mistakes = $this->mistakes[$text][$with] ??= array_values(array_column(
                    ($this->references[$text] ??= ReplacementReferences::of($text))->mistakesWith(array_column($read, 1), true, $call->source),
                    0,
                ));
                if ([] === $mistakes) {
                    continue 2;
                }

                array_push($found, ...$mistakes);
            }

            foreach ($found as [$message, $hint]) {
                $issues[$message] ??= LintIssue::at($call, LintSeverity::Warning, $message, RuleCatalog::REPLACEMENT_UNDEFINED_GROUP, hint: $hint);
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
     * @return list<array{int, array{string, GroupNumbering|null}}> each with its rank among the patterns read
     */
    private function byTheirGroups(array $patterns): array
    {
        $read = [];
        foreach ($patterns as $pattern) {
            [$groups, $rank, $shown] = $this->groups[$pattern] ??= $this->readGroups($pattern);
            $read[$groups] ??= [$rank, $shown];
        }

        usort($read, static fn (array $one, array $other): int => ($other[1][1]->maxGroupNumber ?? 0) <=> ($one[1][1]->maxGroupNumber ?? 0));

        return $read;
    }

    /**
     * @return array{string, int, array{string, GroupNumbering|null}}
     */
    private function readGroups(string $pattern): array
    {
        $numbering = $this->regex->validate($pattern)->isValid ? (new GroupNumberingCollector())->collect($this->regex->parse($pattern)) : null;

        return [null === $numbering ? '' : serialize([$numbering->maxGroupNumber, $numbering->namedGroups]), \count($this->groups), [RedosFinding::displayPattern($pattern), $numbering]];
    }
}
