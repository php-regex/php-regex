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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;

/**
 * Detects a lazy quantifier nothing follows: the match ends as soon as it
 * may, so the quantifier matches its minimum and "/a\d+?/" matches "a1" of
 * "a123". The same holds when only items that may match nothing, and hold
 * no anchor, lookaround or other test, follow it: "a+?b*" on "aab"
 * matches "a", the "b*" matching nothing after the first "a".
 *
 * After an empty match, preg_match_all(), preg_replace() and preg_split()
 * try again at the same offset for a non-empty one, and there the
 * quantifier takes more than its minimum: "/x|b*?/" finds "", "b", "",
 * "b", "" in "bb" where "/x|/" finds "", "", "". The rule cannot know the
 * call, so it reports the quantifier only where every match that runs it
 * has read a character once it has matched its minimum, or where an
 * atomic group holds it, which the engine never enters again. What to write
 * instead is not said of a pattern the JIT of the target may misread (see
 * LintContext::jitMayMisread()).
 *
 * @internal
 */
final class LazyEndRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.lazyEnd';

    /**
     * What each run has measured, by its context: the lengths of the nodes
     * of the pattern, and whether each node around a quantifier reads a
     * character. A node is read once, however many quantifiers it holds.
     *
     * @var \WeakMap<LintContext, array{LengthRangeCalculator, \WeakMap<NodeInterface, bool>}>
     */
    private \WeakMap $measured;

    public function __construct()
    {
        $this->measured = new \WeakMap();
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [QuantifierNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof QuantifierNode || QuantifierType::Possessive === $node->type) {
            return [];
        }

        $lazy = (QuantifierType::Lazy === $node->type) !== str_contains($context->activeFlags(), 'U');
        $bounds = $node->bounds;
        // A subroutine call runs the quantifier again where something may
        // follow it, and there it takes more than its minimum.
        if (!$lazy || null === $bounds || $bounds->min === $bounds->max) {
            return [];
        }

        $endsThePattern = $context->endsThePatternForEveryCall($node);
        if (!$endsThePattern && !$context->onlyEmptyMatchesFollowForEveryCall($node)) {
            return [];
        }

        [$lengths, $reads] = $this->measured[$context] ??= [new LengthRangeCalculator(), new \WeakMap()];
        if (!self::noEmptyMatchRetriesIt($node, $context->parents(), $lengths, $reads)) {
            return [];
        }

        $where = $endsThePattern ? 'ends the pattern' : 'is followed only by what may match nothing';

        $lazy = QuantifierType::Lazy === $node->type;

        return [RuleViolation::at(
            self::ID,
            \sprintf($lazy ? 'Lazy quantifier "%s?" in "%s"' : 'Quantifier "%s" in "%s"', $node->quantifier, SourceQuote::of($node, $context)),
            $node->getStartPosition(),
            $lazy
                ? \sprintf(' %s, so it always matches its minimum.', $where)
                : \sprintf(' is lazy under the U flag and %s, so it always matches its minimum.', $where),
            match (true) {
                $context->jitMayMisread($node) => null,
                0 === $bounds->min => 'Remove the quantified item, make the quantifier greedy, or anchor what must follow it.',
                default => 'Write the minimum count, make the quantifier greedy, or anchor what must follow it.',
            },
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Whether the retry after an empty match leaves the quantifier at its
     * minimum: the quantifier, or a node around it, reads at least one
     * character wherever it matches, or an atomic group holds it. Only
     * sequences, alternatives and groups that end with their child stand
     * around a quantifier the rule reads, and only what may match nothing
     * follows it there: a node around it that reads a character has read
     * one by the end of the quantifier's minimum. A reference or a call
     * may match nothing.
     *
     * @param list<NodeInterface>           $parents
     * @param \WeakMap<NodeInterface, bool> $reads   whether each node read so far reads a character
     */
    private static function noEmptyMatchRetriesIt(QuantifierNode $node, array $parents, LengthRangeCalculator $lengths, \WeakMap $reads): bool
    {
        foreach ([$node, ...$parents] as $around) {
            if ($around instanceof GroupNode && GroupType::Atomic === $around->type) {
                return true;
            }

            if ($reads[$around] ??= $around->accept($lengths)[0] > 0) {
                return true;
            }
        }

        return false;
    }
}
