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

/**
 * The engines that match in a time linear in the subject, and so have no
 * lookaround, no backreference and nothing that commits: Go's regexp
 * package and Rust's regex crate. They read the same syntax, RE2's, and
 * differ in what "\d", "\w", "\s" and "\b" take, in the names of a group,
 * in what a class holds and in how often an item repeats.
 *
 * @internal
 */
enum LinearTimeEngine
{
    case Go;
    case Rust;

    /**
     * The engine as a refusal names it.
     */
    public function label(): string
    {
        return match ($this) {
            self::Go => 'Go regexp',
            self::Rust => 'Rust regex',
        };
    }

    /**
     * The language as a flag refusal names it.
     */
    public function language(): string
    {
        return match ($this) {
            self::Go => 'Go',
            self::Rust => 'Rust',
        };
    }

    /**
     * Whether "\d", "\w" and "\b" read ASCII, as PCRE reads them without
     * u: Go's do, Rust's read Unicode.
     */
    public function readsTypesInAscii(): bool
    {
        return self::Go === $this;
    }

    /**
     * Whether a class holds another, "[a[^b]]": Rust's does.
     */
    public function nestsClasses(): bool
    {
        return self::Rust === $this;
    }

    /**
     * Whether a group takes a name outside ASCII: Rust's does.
     */
    public function namesGroupsPastAscii(): bool
    {
        return self::Rust === $this;
    }

    /**
     * How many times an item repeats at most, the counts of the repeats it
     * stands in multiplied, null for no bound of the syntax: Go refuses
     * more than 1000, as RE2 does.
     */
    public function repeatLimit(): ?int
    {
        return self::Go === $this ? 1000 : null;
    }
}
