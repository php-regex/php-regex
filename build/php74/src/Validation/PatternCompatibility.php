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

namespace PHPRegex\Parser\Validation;

use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\ParserOptions;

/**
 * On which PHP versions and PCRE2 releases a pattern is valid: one verdict
 * per point of the matrix the library knows, ordered by PHP version, then
 * by PCRE2 release.
 *
 * Validity is not monotone: "\K" in a lookaround is valid up to PHP 8.4 and
 * refused from 8.5. The matrix widens with each PHP or PCRE2 release the
 * library learns, so its length, and isValidEverywhere(), may change in a
 * minor release.
 */
final class PatternCompatibility
{
    /**
     * @var list<TargetVerdict>
     *
     */
    public array $verdicts;

    /**
     * @internal built by CompatibilityChecker::check()
     *
     * @param list<TargetVerdict> $verdicts one verdict per point of the
     *                                      matrix, by PHP version, then by
     *                                      PCRE2 release
     */
    public function __construct(array $verdicts)
    {
        $this->verdicts = $verdicts;
    }

    /**
     * The verdicts, as $verdicts holds them.
     *
     * @return list<TargetVerdict>
     */
    public function verdicts(): array
    {
        return $this->verdicts;
    }

    /**
     * The verdicts that refuse the pattern, in the same order.
     *
     * @return list<TargetVerdict>
     */
    public function invalidVerdicts(): array
    {
        return array_values(array_filter(
            $this->verdicts,
            static fn (TargetVerdict $verdict): bool => !$verdict->validation->isValid,
        ));
    }

    public function isValidEverywhere(): bool
    {
        return [] === $this->invalidVerdicts();
    }

    /**
     * The PCRE2 release the pattern needs on a PHP version: the oldest
     * verdict of that PHP from which every later release accepts the
     * pattern, null when the newest refuses it, as each does for "\K" in a
     * lookaround on PHP 8.5. The verdict just before it in $verdicts, when
     * it judges the same PHP, says why an older release does not.
     *
     * The version is read as the "php_version" option reads it, "8.4" or
     * "8.4.25", and judged at the highest PHP of the matrix at or below
     * it, no rule changing between two of them: "8.4.30" at PHP 8.4.25. A
     * PHP older than the oldest of the matrix is judged there.
     *
     * @throws InvalidRegexOptionException when $phpVersion is no version the option takes
     */
    public function validSince(string $phpVersion): ?TargetVerdict
    {
        $phpVersionId = ParserOptions::fromArray(['php_version' => $phpVersion])->target->phpVersionId;

        $point = null;
        $since = null;
        foreach ($this->verdicts as $verdict) {
            $php = $verdict->target->phpVersionId;
            if ($php !== $point) {
                // By PHP version: a point past the one asked judges a later
                // PHP, and so does every point after it.
                if (null !== $point && $php > $phpVersionId) {
                    break;
                }
                [$point, $since] = [$php, null];
            }

            if (!$verdict->validation->isValid) {
                $since = null;
            } elseif (null === $since) {
                $since = $verdict;
            }
        }

        return $since;
    }
}
