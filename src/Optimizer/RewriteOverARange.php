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

namespace PHPRegex\Optimizer;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Transform\JitMisreading;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Syntax\Delimiters;

/**
 * Whether a rewrite made for the lowest version of a range holds on the
 * later ones: a release reads a class otherwise than the one before, and its
 * JIT misses matches of its own. "[\p{L}\p{N}\p{Pc}\w]" loses its "\w" on
 * PCRE2 10.42, where "\w" holds letters, digits and "_" alone, and not on
 * 10.43, where it holds the marks.
 *
 * @internal
 */
final class RewriteOverARange
{
    /**
     * @param list<RegexParser> $later   a parser for each version after the one the rewrite was made for
     * @param bool              $checked whether the automata check a rewrite, as OptimizerOptions says: one they
     *                                   cannot decide holds where they do not
     */
    public static function holds(OptimizationResult $rewrite, array $later, bool $checked = true): bool
    {
        foreach ($later as $parser) {
            if (!self::holdsFor($rewrite, $parser, $checked || $rewrite->proven)) {
                return false;
            }
        }

        return true;
    }

    private static function holdsFor(OptimizationResult $rewrite, RegexParser $parser, bool $checked): bool
    {
        // A version that refuses the pattern has no match of it to lose.
        if (!$parser->validate($rewrite->original)->isValid) {
            return true;
        }

        if (!$parser->validate($rewrite->optimized)->isValid) {
            return false;
        }

        try {
            $original = $parser->parse($rewrite->original);
            $optimized = $parser->parse($rewrite->optimized);
            if (JitMisreading::mayLoseAMatch($original, static fn (): RegexNode => $optimized, $parser->target())) {
                return false;
            }

            // A flag nothing reads and a backslash no one needs went without
            // a check for the lowest version too. "i" alone has a version look
            // for the letter of "[aA]{2}" in both cases.
            $kinds = array_filter($rewrite->kinds, static fn (RewriteKind $kind): bool => !\in_array($kind, [RewriteKind::UnusedFlag, RewriteKind::Respelled], true));
            if ([] === $kinds && str_contains($original->flags, 'i') === str_contains($optimized->flags, 'i')) {
                return true;
            }

            // The automata refuse a repeat whose letter the version looks for
            // in one case, "[aA]{2}": where nothing is checked too.
            if (RewriteHazards::mayMissACase($original, $optimized, $parser->target())) {
                return false;
            }

            if ([] === $kinds) {
                return true;
            }

            // The automata read a class as it is written, which the version
            // may not.
            if (MisreadClasses::areOthers($original, $optimized, $parser->target())) {
                return false;
            }

            // Where nothing is checked, the version is asked what the lowest
            // one is: a rewrite that changes what PCRE2 makes possessive is
            // proven all the same.
            if (!$checked && RewriteHazards::mayMissAnAssertedCharacter($original, $optimized, $parser->target())) {
                return false;
            }
            $checked = $checked || RewriteHazards::mayMoveAutoPossession($original, $optimized, $parser->target());

            $check = new RewriteCheck(new LanguageSolver($parser));
            // The flags a rewrite without a proof lost are its caller's word:
            // the rest of it is compared under those that are left.
            $read = $rewrite->proven ? $rewrite->original : self::withFlags($original, $optimized->flags);

            return $checked ? $check->verify($read, $rewrite->optimized) : false !== $check->matchCheck($read, $rewrite->optimized);
        } catch (ComplexityException) {
            return !$checked;
        } catch (ExceptionInterface) {
            return false;
        }
    }

    private static function withFlags(RegexNode $pattern, string $flags): string
    {
        return $pattern->delimiter.($pattern->source ?? '').Delimiters::closing($pattern->delimiter).$flags;
    }
}
