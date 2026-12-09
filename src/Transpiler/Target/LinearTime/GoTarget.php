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
 * Transpile target for Go's regexp package.
 *
 * @internal
 */
final class GoTarget extends LinearTimeTarget
{
    public function getDefaultDelimiter(): string
    {
        return '`';
    }

    public function formatLiteral(string $pattern, string $flags, TranspileContext $context): string
    {
        return self::quote(self::withFlags($pattern, $flags));
    }

    public function formatConstructor(string $pattern, string $flags, TranspileContext $context): string
    {
        return 'regexp.MustCompile('.self::quote(self::withFlags($pattern, $flags)).')';
    }

    #[\Override]
    protected function engine(): LinearTimeEngine
    {
        return LinearTimeEngine::Go;
    }

    /**
     * Spell a pattern as a Go string literal.
     *
     * A raw string, between back quotes, leaves the backslashes alone and
     * is what a regex wants, but it cannot hold a back quote: a pattern
     * with one is an interpreted string, its backslashes and its double
     * quotes escaped.
     */
    private static function quote(string $pattern): string
    {
        if (!str_contains($pattern, '`')) {
            return '`'.$pattern.'`';
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $pattern).'"';
    }
}
