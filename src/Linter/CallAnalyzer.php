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

use PHPRegex\Linter\Rule\RuleCatalog;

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
    public function __construct(private readonly array $rules = []) {}

    /**
     * @param list<PatternOccurrence> $calls each a fact of a call
     *
     * @return list<LintIssue>
     */
    public function analyze(array $calls): array
    {
        $issues = [];
        foreach ($calls as $call) {
            $issue = null === $call->call ? null : $this->missingDelimiter($call, $call->call->delimiter);
            if (null !== $issue && RuleCatalog::enables($this->rules, $issue->id())) {
                $issues[] = $issue;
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
}
