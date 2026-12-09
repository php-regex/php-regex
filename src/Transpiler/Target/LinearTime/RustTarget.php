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

use PHPRegex\Transpiler\TranspileContext;

/**
 * Transpile target for Rust's regex crate.
 *
 * @internal
 */
final class RustTarget extends LinearTimeTarget
{
    public function getDefaultDelimiter(): string
    {
        return '"';
    }

    public function formatLiteral(string $pattern, string $flags, TranspileContext $context): string
    {
        return self::quote(self::withFlags($pattern, $flags));
    }

    public function formatConstructor(string $pattern, string $flags, TranspileContext $context): string
    {
        return 'Regex::new('.self::quote(self::withFlags($pattern, $flags)).').unwrap()';
    }

    #[\Override]
    protected function engine(): LinearTimeEngine
    {
        return LinearTimeEngine::Rust;
    }

    /**
     * Spell a pattern as a Rust raw string literal, which leaves the
     * backslashes alone: r"..." for a pattern without a double quote, and
     * otherwise with as many "#" on each side as it takes for no quote of
     * the pattern to end the string, r#"..."#.
     */
    private static function quote(string $pattern): string
    {
        $hashes = '';
        while (str_contains($pattern, '"'.$hashes)) {
            $hashes .= '#';
        }

        return 'r'.$hashes.'"'.$pattern.'"'.$hashes;
    }
}
