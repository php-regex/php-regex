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

/**
 * What names an issue from one run to the next: its identifier, its file
 * and the exact bytes of its pattern, or the argument as the source writes
 * it when it holds no pattern. Neither the line nor the message counts, so
 * an issue keeps its key when either changes.
 *
 * A baseline file and the fingerprints of the SARIF and GitLab reports hold
 * it, and every 2.x reads them: neither the key nor the hash may change.
 *
 * @internal
 *
 * @phpstan-import-type LintResult from LintReport
 */
final class IssueKey
{
    private function __construct() {}

    /**
     * @param string $patternHash the one patternHash() gives, or the one a baseline holds
     */
    public static function of(string $issueId, string $file, string $patternHash): string
    {
        return $issueId."\0".$file."\0".$patternHash;
    }

    /**
     * @param LintResult $result the result that holds the issue
     */
    public static function patternHash(array $result): string
    {
        return hash('xxh128', $result['pattern'] ?? $result['expression'] ?? '');
    }
}
