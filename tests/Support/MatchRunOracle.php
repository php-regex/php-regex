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

use PHPRegex\Automata\Match\MatchRun;

/**
 * What the engine writes for a pattern in one run of the match solver, on
 * the subjects the letters spell: from the start of the subject, from each
 * offset past it, and in the retry that refuses an empty match, which PCRE
 * makes with "\G(?:...)(?!\G)". Each run is made with the JIT as pcre.jit
 * says and without it.
 */
final class MatchRunOracle
{
    /**
     * The first subject, the shortest first, the run treats differently, or
     * null when there is none of up to so many letters.
     */
    public static function apart(MatchRun $run, string $left, string $right, string $letters, int $length): ?string
    {
        foreach (self::subjects($letters, $length) as $subject) {
            if (self::differ($run, $left, $right, $subject)) {
                return $subject;
            }
        }

        return null;
    }

    /**
     * Whether the run treats the two patterns differently on the subject,
     * for a run past the start from some offset.
     */
    public static function differ(MatchRun $run, string $left, string $right, string $subject): bool
    {
        foreach ($run->atSubjectStart() ? [0] : range(1, max(1, \strlen($subject))) as $offset) {
            foreach (['', '(*NO_JIT)'] as $verb) {
                if (self::written($run, $verb, $left, $subject, $offset) !== self::written($run, $verb, $right, $subject, $offset)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return iterable<string>
     */
    public static function subjects(string $letters, int $length): iterable
    {
        yield '';
        $layer = [''];
        for ($size = 1; $size <= $length; $size++) {
            $next = [];
            foreach ($layer as $prefix) {
                for ($index = 0, $count = \strlen($letters); $index < $count; $index++) {
                    yield $next[] = $prefix.$letters[$index];
                }
            }
            $layer = $next;
        }
    }

    /**
     * @return array{int|false, array<array-key, mixed>}
     */
    private static function written(MatchRun $run, string $verb, string $pattern, string $subject, int $offset): array
    {
        $close = (int) strrpos($pattern, '/');
        $body = substr($pattern, 1, $close - 1);
        $flags = substr($pattern, $close + 1);
        $matches = [];
        $answer = preg_match('/'.$verb.($run->isRetry() ? '\G(?:'.$body.')(?!\G)' : $body).'/'.$flags, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $offset);

        return [$answer, $matches];
    }
}
