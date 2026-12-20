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

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;

/**
 * A character of the byte 0xFF and the other case the tables of the
 * target's locale give it, which PCRE2 may look for in its own case alone.
 *
 * Without UTF, PCRE2 compiles the byte read caselessly, and a class of it
 * and its other case, to one character, and looks for the first byte of a
 * match and the last one a match must hold in either case below 0xFF only:
 * under ru_RU.KOI8-R, whose tables pair 0xFF with 0xDF, the interpreter
 * finds no match of "/\xFF/i" in "\xDF", where the JIT, which looks for
 * either case of a first byte, finds one, and "/a\xFF/i" finds none in
 * "a\xDF" on either. The language of such a pattern holds every match the
 * engine finds, and some it may miss. Where 0xFF stands is not read: a
 * pattern that holds such a character anywhere is one whose matches may
 * be missed.
 *
 * @internal
 */
final class LastByteLookedForAlone
{
    public const MESSAGE = 'Without "u", PCRE2 looks for the byte 0xFF in its own case alone where a match starts with it or must hold it, though the tables of the target\'s locale give it another case: "/\xFF/i" finds no "\xDF" under ru_RU.KOI8-R without the JIT, and "/a\xFF/i" none in "a\xDF" with it, which the solvers do not read.';

    /**
     * The first character of 0xFF and of the other case the tables give it
     * the form holds; null where it holds none, under UTF, and where the
     * tables give 0xFF no other byte.
     */
    public static function in(Hir $form, PcreTarget $target, bool $unicode): ?ClassHir
    {
        if ($unicode) {
            return null;
        }

        $tables = CharacterTables::forLocale($target->locale);
        $other = $tables->otherCase(0xFF, $target);
        if (0xFF === $other) {
            return null;
        }

        return self::find($form, CharSet::single(0xFF)->union(CharSet::single($other))->key());
    }

    /**
     * The first item of the pattern that names the byte 0xFF, however it is
     * spelled, where the tables of the target give it another case and the
     * pattern is read as bytes: null elsewhere. Read before the pattern is
     * translated, wider than in(): "[\xFE-\xFF]" and "\xFF" read in its own
     * case name it too. A rewrite of such a pattern is not proven: PCRE2
     * compiles "[\xFF\xDF]" as 0xFF looked for alone under ru_RU.KOI8-R,
     * and "[\xDF\xFF]", the same set, as 0xDF looked for in either case.
     */
    public static function named(RegexNode $regex, PcreTarget $target): ?NodeInterface
    {
        if ($regex->isUnicode() || 0xFF === CharacterTables::forLocale($target->locale)->otherCase(0xFF, $target)) {
            return null;
        }

        return self::naming($regex);
    }

    private static function naming(NodeInterface $node): ?NodeInterface
    {
        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return 0xFF === $node->codePoint ? $node : null;
        }

        if ($node instanceof LiteralNode && str_contains($node->value, "\xFF")) {
            return $node;
        }

        foreach ($node->getChildren() as $child) {
            $found = self::naming($child);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    private static function find(Hir $hir, string $pair): ?ClassHir
    {
        if ($hir instanceof ClassHir) {
            return $pair === $hir->set->key() ? $hir : null;
        }

        foreach ($hir->children() as $child) {
            $found = self::find($child, $pair);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }
}
