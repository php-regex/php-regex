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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan\Fixtures;

final class OffsetCallFixture
{
    public function verdicts(string $subject, int $offset, array $rest): void
    {
        while (preg_match('/^\s*|\s+$/', $subject, $matches, \PREG_OFFSET_CAPTURE, $offset)) { // each call past the start reads the rest of the run
            $offset = $matches[0][1] + max(1, \strlen($matches[0][0]));
        }
        preg_match('/^\s*|\s+$/', $subject, $matches, 0, 1);
        preg_match('/^\s*|\s+$/', $subject, $matches, 0, 0); // the search starts at the subject's start
        preg_match('/^\s*|\s+$/', $subject); // the search starts at the subject's start
        preg_match('/^\s*|x/', $subject, $matches, 0, $offset); // the search from the offset finds the "x" or ends
        preg_match_all('/\G\B(?:a+\d)?/', $subject, $matches, 0, $offset); // the loop from the offset retries after each empty match
        preg_match_all('/\G\B(?:a+\d)?/', $subject); // the loop from the start ends at once
        preg_match('/^\s*|\s+$/', $subject, ...$rest, offset: 1); // the offset is named after the spread
        preg_match('/^\s*|\s+$/', $subject, ...$rest); // the spread may hold an offset
        preg_match('/^\s*|\s+$/', $subject, offset: -1); // the search reads the last byte alone
        preg_match('/^\s*|\s+$/', $subject, offset: -(0)); // the search starts at the subject's start
        preg_match('/^\s*|\s+$/', $subject, $matches, 0, (0)); // the search starts at the subject's start
        preg_match('/^\s*|\s+$/', $subject, offset: -(1)); // the search reads the last byte alone
        preg_match_all('/\G\B(?:a+\d)?/', $subject, offset: -(1)); // the loop reads the last byte alone
    }
}
