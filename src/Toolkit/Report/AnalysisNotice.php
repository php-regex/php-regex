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

namespace PHPRegex\Toolkit\Report;

/**
 * @internal
 */
final class AnalysisNotice
{
    private const MOST_NAMED = 5;

    public function __construct(public readonly CheckOutcome $severity, public readonly string $message) {}

    /**
     * A warning that counts what it is about and names it: the first five,
     * and how many more there are.
     *
     * @param string                 $format what is said of them, "%d" being how many there are
     * @param non-empty-list<string> $names
     * @param int|null               $count  how many there are, where the names are the first of a longer list
     */
    public static function naming(string $format, array $names, ?int $count = null): self
    {
        $count ??= \count($names);
        $message = \sprintf($format, $count).': '.implode(', ', \array_slice($names, 0, self::MOST_NAMED));

        return new self(CheckOutcome::Warn, $count > self::MOST_NAMED ? \sprintf('%s and %d more.', $message, $count - self::MOST_NAMED) : $message.'.');
    }
}
