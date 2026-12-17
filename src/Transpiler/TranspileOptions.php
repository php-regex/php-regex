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

namespace PHPRegex\Transpiler;

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Transpiler\Target\LinearTime\RustRegexRelease;

/**
 * Configuration for regex transpilation.
 */
final class TranspileOptions
{
    /**
     * @param bool        $allowLookbehind  whether the JavaScript targets may write a lookbehind
     * @param string|null $pythonVersion    the oldest Python the pattern runs on, as "3.11" or "3.11.4": from
     *                                      3.11 atomic groups and possessive quantifiers are written; before
     *                                      it, or with null, which assumes none, they are refused
     * @param string|null $rustRegexVersion the oldest release of Rust's regex crate the pattern runs on, as
     *                                      "1.10" or "1.13.2", from 1.9 on: what an older release reads
     *                                      otherwise is written another way for it, and what only a newer one
     *                                      reads is refused before it. Null reads as 1.9, the oldest accepted,
     *                                      and a release past the newest known as the newest known
     *
     * @throws InvalidRegexOptionException when the Python version is no release number, or the Rust regex
     *                                     version no release of the crate from 1.9 on
     */
    public function __construct(
        public readonly bool $allowLookbehind = true,
        public readonly ?string $pythonVersion = null,
        public readonly ?string $rustRegexVersion = null
    ) {
        if (null !== $pythonVersion && 1 !== LibraryPcre::match('/^\d+\.\d+(?:\.\d+)?$/D', $pythonVersion)) {
            throw new InvalidRegexOptionException(\sprintf('"pythonVersion" must be a Python release, as "3.11" or "3.11.4", "%s" given.', $pythonVersion));
        }

        if (null !== $rustRegexVersion && !RustRegexRelease::accepts($rustRegexVersion)) {
            throw new InvalidRegexOptionException(\sprintf('"rustRegexVersion" must be a release of the regex crate from 1.9 on, as "1.10" or "1.13.2", "%s" given.', $rustRegexVersion));
        }
    }
}
