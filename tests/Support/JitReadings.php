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

namespace PHPRegex\Tests\Support;

/**
 * The releases of PCRE2 whose JIT remembers the repeats of a pattern in the
 * same way, each group named by one of them, as the last PHP to bundle it
 * holds it: "10.35" stands for the 10.35 of PHP 8.0, "10.37" for that of PHP
 * 8.1.0, "10.42" for 10.38 to 10.42, "10.44" for 10.43 and 10.44, "10.49" for
 * 10.45 to 10.49 and "10.50" for 10.50 and later, which lose none that way.
 * The 10.38 to 10.40 that PCRE2 published, and those of PHP before 8.1.25 and
 * 8.2.12, read as 10.37 does: the later ones hold what 10.41 corrected, and
 * read as 10.42 does. "10.47" names those of "10.49" that count a class the
 * match may skip, 10.45 to 10.47: 10.48 corrected it, and a build of an
 * earlier release may hold that correction, as Debian's of 10.46 does.
 */
trait JitReadings
{
    /**
     * A PHP version for each release a test names, with releases of every
     * group: the one PHP bundles, but for 10.37 (PHP 8.1.0), 10.43, 10.45,
     * 10.46, 10.48 and 10.50, which a build may link.
     *
     * @return array<string, string>
     */
    private static function targets(): array
    {
        return [
            '10.35' => '8.0',
            '10.37' => '8.1',
            '10.39' => '8.1',
            '10.40' => '8.2',
            '10.42' => '8.3',
            '10.43' => '8.3',
            '10.44' => '8.4',
            '10.45' => '8.5',
            '10.46' => '8.5',
            '10.48' => '8.5',
            '10.50' => '8.5',
        ];
    }

    /**
     * Whether what the JIT of the groups named misreads counts for a target
     * of the release: before 10.41 what the JIT of 10.35 or that of 10.37
     * misreads does. PHP's own 10.39 and 10.40 may hold what 10.41 corrected.
     * A release answered apart from its group is named itself: the library
     * reads an atomic group for 10.43 as for 10.42.
     *
     * @param list<string> $groups
     */
    private static function countsFor(string $release, array $groups): bool
    {
        $group = self::readingOf($release);

        return \in_array($group, $groups, true) || \in_array($release, $groups, true)
            || (\in_array('10.47', $groups, true) && self::isOf1045To1047($release))
            || (version_compare($release, '10.41', '<') && [] !== array_intersect(['10.35', '10.37'], $groups));
    }

    /**
     * The group of a release.
     */
    private static function readingOf(string $release): string
    {
        foreach (['10.37' => '10.35', '10.38' => '10.37', '10.43' => '10.42', '10.45' => '10.44', '10.50' => '10.49'] as $next => $reading) {
            if (version_compare($release, $next, '<')) {
                return $reading;
            }
        }

        return '10.50';
    }

    private static function isOf1045To1047(string $release): bool
    {
        return version_compare($release, '10.45', '>=') && version_compare($release, '10.48', '<');
    }

    /**
     * Whether the PCRE2 that runs the test is of one of the groups.
     *
     * @param list<string> $groups
     */
    private static function runsOneOf(array $groups): bool
    {
        $release = explode(' ', \PCRE_VERSION)[0];

        return \in_array(self::readingOf($release), $groups, true) || (\in_array('10.47', $groups, true) && self::isOf1045To1047($release));
    }

    /**
     * Whether that answer holds for the PCRE2 that runs the test: a release
     * after 10.50 may correct what 10.50 still misreads, and a build of 10.45
     * to 10.47 hold what 10.48 corrected, or one of 10.38 to 10.40 lack what
     * 10.41 did, which counts where 10.37 and 10.42 read otherwise.
     *
     * @param list<string> $groups
     */
    private static function isKnownFor(array $groups): bool
    {
        $release = explode(' ', \PCRE_VERSION)[0];
        $mayLackTheCorrection = version_compare($release, '10.38', '>=') && version_compare($release, '10.41', '<');

        return (!\in_array('10.50', $groups, true) || self::runsAReleaseRead())
            && (!\in_array('10.47', $groups, true) || !self::isOf1045To1047($release))
            && (!$mayLackTheCorrection || \in_array('10.37', $groups, true) === \in_array('10.42', $groups, true));
    }

    /**
     * Whether the PCRE2 that runs the test is 10.50 or older. PCRE_VERSION
     * ends with a date, past which "10.51 2027-01-01" compares below "10.51".
     */
    private static function runsAReleaseRead(): bool
    {
        return version_compare(explode(' ', \PCRE_VERSION)[0], '10.51', '<');
    }
}
