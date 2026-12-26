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

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
use PHPRegex\Parser\Hir\ConditionalHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\LookKind;
use PHPRegex\Parser\Hir\OpaqueHir;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

/**
 * A lookbehind whose body the JIT and the interpreter of PCRE2 read apart.
 *
 * Since PCRE2 10.43 a branch of a lookbehind may match more than one length.
 * The JIT then takes the subject as ending where the lookbehind stands,
 * while it runs any of its branches: "\b", "\B", an end anchor, "^" under
 * "m" and a lookahead read nothing further on. "/(?<=(?:\b|xy))a/" finds
 * nothing in "a" with the JIT, and the "a" without it; "/(?<=\b|xy)a/",
 * whose branches have one length each, finds it either way. Checked on
 * 10.44 and 10.50. On 10.44 what follows a non-atomic one reads that end too:
 * "/(*naplb:\w{0,2})(?!a)/" finds "a" in "aa" at 1, and the empty match at 2
 * without the JIT; such a lookbehind is never read.
 *
 * The interpreter of 10.43 and 10.44 misreads a branch of more than one
 * length after a first one of one length: "/(?<=x|b{1,2})b/" finds nothing
 * in "bb" without the JIT, where "/(?<=b{1,2}|x)b/" finds the second "b", as
 * does "/(?<=(?:x|b{1,2}))b/", the group being one branch.
 *
 * @internal
 */
final class VaryingLookbehind
{
    public const MESSAGE = 'In a lookbehind with a branch of more than one length, the JIT of PCRE2 takes the subject as ending where it stands: a boundary, an end anchor or a lookahead in it, or after a non-atomic one, finds nothing further on, which the solvers do not read.';

    public const AFTER_ONE_LENGTH_MESSAGE = 'Before PCRE2 10.46, without the JIT, a lookbehind branch of more than one length may read nothing after a first branch of one length: "/(?<=x|b{1,2})b/" finds nothing in "bb", which the solvers do not read.';

    /**
     * The first lookbehind of the pattern the interpreter of the PCRE2
     * judged misreads, or null.
     */
    public static function misread(RegexNode $regex, PcreTarget $target): ?GroupNode
    {
        if (!$target->supports(PcreFeature::VariableLengthLookbehind) || $target->supports(PcreFeature::LookbehindBranchReadAfterOneOfOneLength)) {
            return null;
        }

        $lengths = new LengthRangeCalculator($regex->isUnicode());
        $pending = [$regex->pattern];
        while (null !== $node = array_pop($pending)) {
            if (self::isLookbehind($node)) {
                $branches = self::branches($node);
                $first = array_shift($branches);
                if (!self::varies($first, $lengths) && array_filter($branches, static fn (NodeInterface $branch): bool => self::varies($branch, $lengths))) {
                    return $node;
                }
            }

            array_push($pending, ...array_reverse($node->getChildren()));
        }

        return null;
    }

    /**
     * The first such lookbehind of the pattern that reads past where it
     * stands, or that is not atomic, or null. What it may call reads
     * anything.
     *
     * @param Hir ...$forms the normal form of the pattern, and of what only a call of it runs
     */
    public static function readingAhead(RegexNode $regex, Hir ...$forms): ?LookHir
    {
        return array_values(self::find($regex, $forms))[0] ?? null;
    }

    /**
     * Whether the engine runs each lookbehind of two patterns of one shape
     * alike, however their groups are written: such a one stands in both at
     * the same places, or in neither.
     */
    public static function readAlike(RegexNode $left, Hir $leftForm, RegexNode $right, Hir $rightForm): bool
    {
        return array_keys(self::find($left, [$leftForm])) === array_keys(self::find($right, [$rightForm]));
    }

    /**
     * Those lookbehinds, by how many stand before each in the walk.
     *
     * @param array<Hir> $forms
     *
     * @return array<int, LookHir>
     */
    private static function find(RegexNode $regex, array $forms): array
    {
        $varying = [];
        self::collectVarying($regex->pattern, new LengthRangeCalculator($regex->isUnicode()), $varying);

        // The form does not keep the group that makes "(?:\b|xy)" one
        // branch: the tree tells which lookbehinds vary, the form what the
        // options in force make of what they hold.
        $found = [];
        $met = 0;
        $pending = [] === $varying ? [] : $forms;
        while (null !== $hir = array_pop($pending)) {
            if ($hir instanceof LookHir && self::looksBehind($hir)) {
                if (isset($varying[$hir->startPosition]) && (!$hir->atomic || self::readsAhead($hir->body))) {
                    $found[$met] = $hir;
                }
                $met++;
            }

            array_push($pending, ...$hir->children());
        }

        return $found;
    }

    /**
     * @param array<int, true> $varying the lookbehinds with a branch of more than one length, by the offset each starts at
     */
    private static function collectVarying(NodeInterface $node, LengthRangeCalculator $lengths, array &$varying): void
    {
        if (self::isLookbehind($node)) {
            foreach (self::branches($node) as $branch) {
                if (self::varies($branch, $lengths)) {
                    $varying[$node->startPosition] = true;

                    break;
                }
            }
        }

        foreach ($node->getChildren() as $child) {
            self::collectVarying($child, $lengths, $varying);
        }
    }

    /**
     * @phpstan-assert-if-true GroupNode $node
     */
    private static function isLookbehind(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && \in_array($node->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }

    /**
     * @return non-empty-list<NodeInterface>
     */
    private static function branches(GroupNode $lookbehind): array
    {
        return $lookbehind->child instanceof AlternationNode && [] !== $lookbehind->child->alternatives ? array_values($lookbehind->child->alternatives) : [$lookbehind->child];
    }

    /**
     * Whether the branch may match more than one length.
     */
    private static function varies(NodeInterface $branch, LengthRangeCalculator $lengths): bool
    {
        [$shortest, $longest] = $branch->accept($lengths);

        return $shortest !== $longest;
    }

    private static function readsAhead(Hir $hir): bool
    {
        if (($hir instanceof LookHir && !self::looksBehind($hir))
            || ($hir instanceof AssertionHir && AssertionKind::SubjectStart !== $hir->kind)
            || $hir instanceof OpaqueHir
            || $hir instanceof ConditionalHir) {
            return true;
        }

        foreach ($hir->children() as $child) {
            if (self::readsAhead($child)) {
                return true;
            }
        }

        return false;
    }

    private static function looksBehind(LookHir $hir): bool
    {
        return LookKind::Behind === $hir->kind || LookKind::NegativeBehind === $hir->kind;
    }
}
