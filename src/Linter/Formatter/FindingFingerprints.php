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

use PHPRegex\Linter\LintReport;

/**
 * What names a finding of a report from one run to the next: its
 * identifier, its file and the exact bytes of its pattern, as a baseline
 * names it, or the argument as the source writes it when it holds no
 * pattern. Neither the line nor the message counts, so the name holds when
 * either changes. Findings alike in the three are told apart by their rank
 * in the report, so a name is unique in one.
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
        $key = $id."\0".$result['file']."\0".hash('xxh128', $result['pattern'] ?? $result['expression'] ?? '');
        $this->named[$key] = ($this->named[$key] ?? 0) + 1;

        return hash('xxh128', $key."\0".$this->named[$key]);
    }
}
