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

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Hir\ClassMemberSets;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * The classes of a pattern the PCRE2 of a version may read otherwise than
 * their members each alone (see ClassMemberSets::areReadApart()), which the
 * automata read as they are written.
 *
 * @internal
 */
final class MisreadClasses
{
    /**
     * The options of "a" an option set inside a pattern may be.
     */
    private const ASCII_OPTIONS = ['aD', 'aS', 'aW', 'aP'];

    private function __construct() {}

    /**
     * What says how the version reads the members of the classes of a
     * pattern together. Where the pattern sets an option inside it, any of
     * them may be in force where a class stands.
     *
     * @param string $inForce    the modifiers in force at the start of the pattern
     * @param bool   $setsOption whether an option is set inside the pattern
     */
    public static function reader(RegexNode $pattern, string $inForce, bool $setsOption, PcreTarget $target): ClassMemberSets
    {
        $source = $pattern->source ?? '';

        return new ClassMemberSets($source, $pattern->flags, $inForce, str_contains($pattern->flags, 'u') || StartOptions::turnUtfOn($source), $target, $setsOption ? self::ASCII_OPTIONS : [], $setsOption);
    }

    /**
     * Whether the pattern or the rewrite holds such a class, and the two are
     * not written alike: "/x(?:\d|\x{100}|[\x{3F4}-\x{520}])b/iu" finds
     * nothing in "xab", and "/x[\d\x{100}\x{3F4}-\x{520}]b/iu" finds it where
     * the interpreter of PCRE2 10.45 and later runs it. The other way round,
     * a rewrite that leaves none loses what the class took. The same classes
     * in both prove nothing: PCRE2 studies the whole pattern for what a
     * match may open with, which hides what the class takes or shows it.
     */
    public static function areOthers(RegexNode $original, RegexNode $rewritten, PcreTarget $target): bool
    {
        return $original->source !== $rewritten->source && (self::holdsOne($original, $target) || self::holdsOne($rewritten, $target));
    }

    private static function holdsOne(RegexNode $pattern, PcreTarget $target): bool
    {
        if (!str_contains($pattern->source ?? '', '[')) {
            return false;
        }

        $reader = null;
        $pending = [$pattern->pattern];
        while (null !== $node = array_pop($pending)) {
            if (!$node instanceof CharClassNode || !$node->expression instanceof AlternationNode) {
                array_push($pending, ...$node->getChildren());

                continue;
            }

            $reader ??= self::reader($pattern, CharSetAnalyzer::forRegex($pattern)->flagsAtTheStart($pattern->flags), (new FlagRewrites())->containsInlineFlags($pattern->pattern), $target);
            if (!$reader->areReadApart($node->expression->alternatives)) {
                return true;
            }
        }

        return false;
    }
}
