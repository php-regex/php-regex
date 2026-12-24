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

namespace PHPRegex\Linter\Formatter;

use PHPRegex\Linter\IssueKey;
use PHPRegex\Linter\LintReport;

/**
 * The fingerprint of each finding of a report: a hash of its IssueKey, and
 * of its rank among the findings that share it, so that no two of a report
 * have the same one.
 *
 * One object serves one report: it counts the findings it has named.
 *
 * @internal
 *
 * @phpstan-import-type LintResult from LintReport
 */
final class FindingFingerprints
{
    /**
     * How many findings were named under each key.
     *
     * @var array<string, int>
     */
    private array $named = [];

    /**
     * @param LintResult $result the result that holds the finding
     */
    public function next(string $id, array $result): string
    {
        $key = IssueKey::of($id, $result['file'], IssueKey::patternHash($result));
        $this->named[$key] = ($this->named[$key] ?? 0) + 1;

        return hash('xxh128', $key."\0".$this->named[$key]);
    }
}
