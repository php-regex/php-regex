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

namespace PHPRegex\Transpiler\Target\LinearTime;

use PHPRegex\Parser\Engine\LibraryPcre;

/**
 * A release of Rust's regex crate, the oldest one a pattern runs on, read
 * for what it changes in the pattern written.
 *
 * A release is taken as a project locked it on its day, with regex-syntax
 * and regex-automata at the lowest versions it asks for: that is the
 * oldest state a project naming the release can be in, and where the two
 * crates had their faults.
 *
 *     1.9     the oldest accepted: "(?-u:\B)", Unicode 15
 *     1.10    "\b{start}" and "\b{end}"
 *     1.11    Unicode 16
 *     1.13.1  a match no longer reported as starting too late
 *     1.13.2  an item every alternative starts with no longer read once
 *             for all of them; the newest release known
 *
 * @internal
 */
final class RustRegexRelease
{
    /**
     * The oldest release a pattern is written for, and the one read when
     * none is named.
     */
    private const OLDEST_MINOR = 9;

    /**
     * The newest release known: a later one of the same major is read as
     * this one, and taken to keep what it fixed.
     */
    private const NEWEST = [13, 2];

    private function __construct(private readonly int $minor, private readonly int $patch) {}

    /**
     * Whether the version names a release a pattern is written for: "1.x"
     * or "1.x.y", from 1.9 on. A number is written as the crate writes it,
     * without a leading zero: "1.09" is no 1.9, nor "1.010" a 1.10.
     */
    public static function accepts(string $version): bool
    {
        return 1 === LibraryPcre::match('/^1\.(0|[1-9]\d*)(?:\.(?:0|[1-9]\d*))?$/D', $version, $numbers) && (int) $numbers[1] >= self::OLDEST_MINOR;
    }

    /**
     * The release a version names, 1.9 for none; one past the newest known
     * is the newest known.
     *
     * @param string|null $version a version accepts() takes, or null
     */
    public static function of(?string $version): self
    {
        $numbers = explode('.', $version ?? '1.'.self::OLDEST_MINOR);
        $release = [(int) ($numbers[1] ?? self::OLDEST_MINOR), (int) ($numbers[2] ?? 0)];
        if ($release > self::NEWEST) {
            $release = self::NEWEST;
        }

        return new self($release[0], $release[1]);
    }

    /**
     * Whether the release reads "\b{start}" and "\b{end}": from 1.10.
     */
    public function readsWordStartAndEnd(): bool
    {
        return $this->isFrom(10, 0);
    }

    /**
     * Whether the release reads the scripts Unicode 16 added: from 1.11.
     */
    public function readsUnicode16(): bool
    {
        return $this->isFrom(11, 0);
    }

    /**
     * Whether the release may report a match that starts later than the
     * leftmost one, when it looks for a literal of the pattern first:
     * before 1.13.1, which asks for the regex-automata that fixed it.
     */
    public function mayStartAMatchLate(): bool
    {
        return !$this->isFrom(13, 1);
    }

    /**
     * Whether the release reads an item every alternative starts with once
     * for all of them, "ab*b|ab*c" as "ab*(?:b|c)", whatever the item:
     * before 1.13.2, which asks for the regex-syntax that keeps to the
     * items matching one way.
     */
    public function liftsASharedRepeat(): bool
    {
        return !$this->isFrom(13, 2);
    }

    private function isFrom(int $minor, int $patch): bool
    {
        return [$this->minor, $this->patch] >= [$minor, $patch];
    }
}
