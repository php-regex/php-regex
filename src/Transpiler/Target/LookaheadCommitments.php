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

namespace PHPRegex\Transpiler\Target;

use PHPRegex\Parser\Analysis\InertCommitments;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\Greed;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\Properties;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\InlineFlags;

/**
 * The tree of a pattern with its possessive quantifiers and atomic groups
 * written for an engine that has neither, but has lookaheads: no group is
 * added, so the pattern keeps its numbers.
 *
 * A possessive quantifier or an atomic group keeps the first way its
 * content matches, and the form written here matches that way alone:
 *
 * - "X++" is "X+(?!X)" where X matches one way at most from any place: only
 *   the longest repeat stops where X does not match. "X?+" is
 *   "(?:X|(?!X))", and "X{2,4}+" is "(?:X{4}|X{2,3}(?!X))";
 * - "(?>A|B)" is "(?:A|(?!A)B)", and "(?:A|B)" where the two start with
 *   other characters;
 * - a sequence keeps the first way of its last item where each item before
 *   it matches one way, or where all that follows it always matches.
 *
 * Where X matches several ways, X is written in that form first: "(?:a|ab)++"
 * repeats "a|(?!a)ab". The copy in the lookahead only says whether X
 * matches: it holds no group, and stops at the least of a repeat X ends
 * with.
 *
 * What has no such form is left as it is, for the printer to refuse: a
 * repeat that gives back to what follows it inside an atomic group,
 * "(?>a*ab)", an item repeated that may match nothing, a copy that would
 * read a group of its own or write one twice, an option set inside. So is
 * what stands in a lookbehind, where PCRE2's interpreter and its JIT do not
 * read a commitment alike.
 *
 * What follows an item is known by the characters it starts with, null
 * where it may be the end of what is read, or anything.
 *
 * @internal
 */
final class LookaheadCommitments
{
    /**
     * The nodes copied into lookaheads, at most: a nest of repeats doubles
     * them at each level.
     */
    private const MAX_COPIED_NODES = 2000;

    /**
     * The ranges the alternatives of a group may start with, all of them
     * together, at most: a group that holds more is refused.
     */
    private const MAX_START_RANGES = 100000;

    /**
     * What heldBy() finds in a node.
     */
    private const HOLDS_A_CAPTURE = 1;

    private const HOLDS_A_REFERENCE = 2;

    private const HOLDS_AN_OPTION = 4;

    /**
     * What was written in another form, as the result's notes name it.
     *
     * @var array<string, true>
     */
    private array $written = [];

    private int $copied = 0;

    /**
     * The flags in force where the walk stands.
     */
    private string $flags;

    /**
     * @var \SplObjectStorage<NodeInterface, Properties>
     */
    private readonly \SplObjectStorage $properties;

    /**
     * What startsAfterEach() says of each sequence read.
     *
     * @var \SplObjectStorage<SequenceNode, array<int, array{CharSet|null, bool}>>
     */
    private readonly \SplObjectStorage $following;

    /**
     * What matchesOneWay() says of each node with anything after it: asked
     * of a group again at each level it stands under.
     *
     * @var \SplObjectStorage<NodeInterface, bool>
     */
    private readonly \SplObjectStorage $oneWay;

    /**
     * What alwaysMatches() says of each node.
     *
     * @var \SplObjectStorage<NodeInterface, bool>
     */
    private readonly \SplObjectStorage $alwaysMatches;

    /**
     * What heldBy() finds in each node.
     *
     * @var \SplObjectStorage<NodeInterface, int>
     */
    private readonly \SplObjectStorage $held;

    /**
     * The nodes withoutCommitments() found no form for.
     *
     * @var \SplObjectStorage<NodeInterface, null>
     */
    private readonly \SplObjectStorage $formless;

    private readonly HirTranslator $translator;

    private function __construct(
        private readonly RegexNode $regex,
        private readonly InertCommitments $inert,
        ?PcreTarget $target
    ) {
        $this->flags = $regex->flags;
        $this->properties = new \SplObjectStorage();
        $this->following = new \SplObjectStorage();
        $this->oneWay = new \SplObjectStorage();
        $this->alwaysMatches = new \SplObjectStorage();
        $this->held = new \SplObjectStorage();
        $this->formless = new \SplObjectStorage();
        $this->translator = new HirTranslator($target);
    }

    /**
     * The tree to print for the pattern, and what was written in another
     * form in it: "the possessive quantifier", "the atomic group". The inert
     * commitments are left in place, as those without a form are.
     *
     * @param PcreTarget|null $target the PCRE2 the pattern is read for, which says what each item
     *                                starts with; the running one when null
     *
     * @return array{NodeInterface, list<string>}
     */
    public static function rewrite(RegexNode $regex, InertCommitments $inert, ?PcreTarget $target = null): array
    {
        $commitments = new self($regex, $inert, $target);
        $pattern = $commitments->rewriteNode($regex->pattern);

        return [$pattern, array_keys($commitments->written)];
    }

    /**
     * The node with each commitment under it that has a form written so.
     */
    private function rewriteNode(NodeInterface $node): NodeInterface
    {
        if ($node instanceof SequenceNode) {
            return new SequenceNode(array_map($this->rewriteNode(...), $node->children), $node->startPosition, $node->endPosition);
        }

        if ($node instanceof AlternationNode) {
            return new AlternationNode(array_map($this->rewriteNode(...), $node->alternatives), $node->startPosition, $node->endPosition);
        }

        if ($node instanceof QuantifierNode) {
            $form = QuantifierType::Possessive === $node->type && !$this->inert->isInertPossessive($node->startPosition)
                ? $this->rewriteCommitment('the possessive quantifier', $node)
                : null;

            return $form ?? new QuantifierNode($this->rewriteNode($node->node), $node->quantifier, $node->type, $node->startPosition, $node->endPosition);
        }

        if (!$node instanceof GroupNode || self::isLookbehind($node)) {
            return $node;
        }

        if (AbstractTargetPrinter::isBareOptionSetting($node)) {
            $this->applyOptions($node);

            return $node;
        }

        $form = GroupType::Atomic === $node->type && !$this->inert->isInertAtomic($node->startPosition)
            ? $this->rewriteCommitment('the atomic group', $node)
            : null;

        return $form ?? $this->withContent($node, $this->rewriteNode(...), $node->type);
    }

    private function rewriteCommitment(string $what, QuantifierNode|GroupNode $node): ?NodeInterface
    {
        // What a copy reads must not depend on an option set on the way.
        $form = 0 !== ($this->heldBy($node) & self::HOLDS_AN_OPTION) ? null : $this->withoutCommitments($node, null);
        if (null !== $form) {
            $this->written[$what] = true;
        }

        return $form;
    }

    /**
     * The node with each commitment under it written so that it keeps what
     * it matched, whatever the pattern holds after $follow, or null where
     * one has no such form.
     *
     * A commitment is written plain where the first way it tries is the only
     * way that a character of $follow can come after: "[^}]*+}" is "[^}]*}".
     * One way alone is not enough: in "(?>a??)c" only "a" leads to the c of
     * "ac", and PCRE keeps the empty match it tried first.
     *
     * A node with no such form is not read again: rewriteNode() asks about
     * the commitments inside one that has none, where more may follow each,
     * and a form is no easier to find.
     */
    private function withoutCommitments(NodeInterface $node, ?CharSet $follow): ?NodeInterface
    {
        $written = $this->formless->offsetExists($node) ? null : $this->writtenBefore($node, $follow);
        if (null === $written) {
            $this->formless[$node] = null;
        }

        return $written;
    }

    private function writtenBefore(NodeInterface $node, ?CharSet $follow): ?NodeInterface
    {
        if ($node instanceof SequenceNode) {
            $children = [];
            foreach ($node->children as $index => $child) {
                $written = $this->withoutCommitments($child, $this->followOf($node, $index, $follow));
                if (null === $written) {
                    return null;
                }

                $children[] = $written;
            }

            return new SequenceNode($children, $node->startPosition, $node->endPosition);
        }

        if ($node instanceof AlternationNode) {
            $branches = [];
            foreach ($node->alternatives as $alternative) {
                $written = $this->withoutCommitments($alternative, $follow);
                if (null === $written) {
                    return null;
                }

                $branches[] = $written;
            }

            return new AlternationNode($branches, $node->startPosition, $node->endPosition);
        }

        if ($node instanceof QuantifierNode) {
            $possessive = QuantifierType::Possessive === $node->type;
            if ($possessive && (!$this->repeatsOneWay($node, $follow) || $this->mayTryAShorterWayFirst($node->node))) {
                return $this->firstRepeat($node);
            }

            $item = $this->withoutCommitments($node->node, $this->followOfItem($node, $follow));

            return null === $item ? null : new QuantifierNode($item, $node->quantifier, $possessive ? $this->greedy() : $node->type, $node->startPosition, $node->endPosition);
        }

        if (!$node instanceof GroupNode || self::isLookbehind($node)) {
            return $node;
        }

        return $this->withContent(
            $node,
            fn (NodeInterface $child): ?NodeInterface => match (true) {
                self::isAssertion($node) => $this->withoutCommitments($child, null),
                GroupType::Atomic === $node->type && (!$this->matchesOneWay($child, $follow) || $this->mayTryAShorterWayFirst($child)) => $this->firstWay($child),
                default => $this->withoutCommitments($child, $follow),
            },
        );
    }

    /**
     * A node that matches the first way this one does, and no other, or null
     * where none is known.
     */
    private function firstWay(NodeInterface $node): ?NodeInterface
    {
        if ($this->matchesOneWay($node, null)) {
            return $this->withoutCommitments($node, null);
        }

        if ($node instanceof SequenceNode) {
            $settled = \count($node->children);
            while ($settled > 0 && $this->alwaysMatches($node->children[$settled - 1])) {
                $settled--;
            }

            $children = [];
            foreach ($node->children as $index => $child) {
                $follow = $this->followOf($node, $index, null);
                $written = match (true) {
                    $this->matchesOneWay($child, $follow) => $this->withoutCommitments($child, $follow),
                    $index + 1 >= $settled => $this->firstWay($child),
                    default => null,
                };
                if (null === $written) {
                    return null;
                }

                $children[] = $written;
            }

            return new SequenceNode($children, $node->startPosition, $node->endPosition);
        }

        return match (true) {
            $node instanceof AlternationNode => $this->firstAlternative($node),
            $node instanceof QuantifierNode => $this->firstRepeat($node),
            $node instanceof GroupNode => $this->withContent($node, $this->firstWay(...)),
            default => null,
        };
    }

    /**
     * Each alternative where none before it matches: "a|ab" is "a|(?!a)ab".
     */
    private function firstAlternative(AlternationNode $node): ?AlternationNode
    {
        $sharing = self::earlierSharingAStart(array_map($this->startOf(...), $node->alternatives));
        if (null === $sharing) {
            return null;
        }

        $branches = [];
        foreach ($node->alternatives as $index => $alternative) {
            $branch = $this->firstWay($alternative);
            if (null === $branch) {
                return null;
            }

            $earlier = [];
            foreach ($sharing[$index] ?? [] as $other) {
                $copy = $this->copy($node->alternatives[$other]);
                if (null === $copy) {
                    return null;
                }

                $earlier[] = $copy;
            }

            $branches[] = [] === $earlier ? $branch : self::sequence([self::notAhead(1 === \count($earlier) ? $earlier[0] : new AlternationNode($earlier, $node->startPosition, $node->endPosition)), $branch], $alternative);
        }

        return new AlternationNode($branches, $node->startPosition, $node->endPosition);
    }

    /**
     * For each alternative that shares a start with an earlier one, those
     * earlier ones, in their order: one that may start with anything shares
     * its start with every other. The ranges are read once, in order, each
     * beside those that reach it.
     *
     * Null where there are more pairs than nodes may be copied, each pair
     * being a copy of a node at least, or too many ranges to read.
     *
     * @param array<int, CharSet|null> $starts what each alternative starts with, null for anything
     *
     * @return array<int, list<int>>|null
     */
    private static function earlierSharingAStart(array $starts): ?array
    {
        $ranges = [];
        $unknown = [];
        foreach ($starts as $index => $start) {
            if (null === $start) {
                $unknown[$index] = true;
            }

            foreach ($start->ranges ?? [] as [$from, $to]) {
                $ranges[] = [$from, $to, $index];
            }

            if (\count($ranges) > self::MAX_START_RANGES) {
                return null;
            }
        }

        $pairs = 0;
        $sharing = [];
        if ([] !== $unknown) {
            foreach ($starts as $index => $start) {
                $sharing[$index] = null === $start ? array_fill(0, $index, true) : [];
                foreach (null === $start ? [] : $unknown as $other => $_) {
                    if ($other < $index) {
                        $sharing[$index][$other] = true;
                    }
                }

                $pairs += \count($sharing[$index]);
                if ($pairs > self::MAX_COPIED_NODES) {
                    return null;
                }
            }
        }

        usort($ranges, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        $reaching = [];
        foreach ($ranges as [$from, $to, $index]) {
            foreach ($reaching as $other => $end) {
                if ($end < $from) {
                    unset($reaching[$other]);

                    continue;
                }

                [$earlier, $later] = [min($index, $other), max($index, $other)];
                if (!isset($sharing[$later][$earlier])) {
                    $sharing[$later][$earlier] = true;
                    if (++$pairs > self::MAX_COPIED_NODES) {
                        return null;
                    }
                }
            }

            $reaching[$index] = $to;
        }

        return array_map(static function (array $earlier): array {
            ksort($earlier);

            return array_keys($earlier);
        }, array_filter($sharing));
    }

    /**
     * The longest repeat a greedy or a possessive quantifier tries first, or
     * the shortest of a lazy one.
     */
    private function firstRepeat(QuantifierNode $node): ?NodeInterface
    {
        $bounds = $node->bounds;
        if (null === $bounds) {
            return null;
        }

        // The first way of an item leads to the most repeats where any
        // count will do: a repeat of at least two may have to try another.
        // PCRE stops a repeat after a turn that matches nothing.
        $item = $node->node;
        if (($bounds->min > 1 && !$this->matchesOneWay($item, null)) || (1 !== $bounds->max && false !== $this->propertiesOf($item)->nullable)) {
            return null;
        }

        $body = $this->firstWay($item);
        if (null === $body) {
            return null;
        }

        if ($this->isLazy($node) || $bounds->min === $bounds->max) {
            return $this->repeat($body, $bounds->min, $bounds->min, $node);
        }

        // A bounded repeat is written twice, and a group has one number.
        if (null !== $bounds->max && $bounds->max > 1 && 0 !== ($this->heldBy($item) & self::HOLDS_A_CAPTURE)) {
            return null;
        }

        $copy = $this->copy($item);
        if (null === $copy) {
            return null;
        }

        $stop = self::notAhead($copy);
        if (null === $bounds->max) {
            return self::sequence([$this->repeat($body, $bounds->min, null, $node), $stop], $node);
        }

        $longest = $this->repeat($body, $bounds->max, $bounds->max, $node);
        $shorter = $bounds->max > 1 ? self::sequence([$this->repeat($body, $bounds->min, $bounds->max - 1, $node), $stop], $node) : $stop;

        return new GroupNode(new AlternationNode([$longest, $shorter], $node->startPosition, $node->endPosition), GroupType::NonCapturing, null, null, $node->startPosition, $node->endPosition);
    }

    /**
     * Whether the node matches one way at most from any place, one text and
     * one capture for each of its groups, where a character of $follow must
     * come after it.
     */
    private function matchesOneWay(NodeInterface $node, ?CharSet $follow): bool
    {
        if (null !== $follow) {
            return $this->readsOneWay($node, $follow);
        }

        return $this->oneWay[$node] ??= $this->readsOneWay($node, null);
    }

    private function readsOneWay(NodeInterface $node, ?CharSet $follow): bool
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $index => $child) {
                if (!$this->matchesOneWay($child, $this->followOf($node, $index, $follow))) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof AlternationNode) {
            $starts = [];
            foreach ($node->alternatives as $alternative) {
                $start = $this->startBefore($alternative, $follow);
                if (null === $start || !$this->matchesOneWay($alternative, $follow)) {
                    return false;
                }

                $starts[] = $start;
            }

            return [] === self::earlierSharingAStart($starts);
        }

        if ($node instanceof QuantifierNode) {
            return QuantifierType::Possessive === $node->type || $this->repeatsOneWay($node, $follow);
        }

        if ($node instanceof GroupNode) {
            if (GroupType::Atomic === $node->type || self::isAssertion($node)) {
                return true;
            }

            $flags = $this->flags;
            $this->applyOptions($node);
            $oneWay = $this->matchesOneWay($node->child, $follow);
            $this->flags = $flags;

            return $oneWay;
        }

        return $node instanceof LiteralNode || $node instanceof CharLiteralNode || $node instanceof ControlCharNode
            || $node instanceof CharTypeNode || $node instanceof DotNode || $node instanceof CharClassNode
            || $node instanceof UnicodePropNode || $node instanceof AnchorNode || $node instanceof AssertionNode
            || $node instanceof BackrefNode || $node instanceof CommentNode;
    }

    /**
     * Whether a repeat read as a greedy one matches one way at most: where
     * it stops before its longest, its item matches, and what follows starts
     * with no character the item starts with.
     */
    private function repeatsOneWay(QuantifierNode $node, ?CharSet $follow): bool
    {
        // An assertion repeated is tried once, or never.
        if (self::isAssertion($node->node)) {
            return true;
        }

        $counted = null !== $node->bounds && $node->bounds->min === $node->bounds->max;

        return ($counted || self::areApart($this->startOf($node->node), $follow)) && $this->matchesOneWay($node->node, $this->followOfItem($node, $follow));
    }

    /**
     * Whether the node may try a way that what follows it cannot come after
     * before the one it can: a lazy repeat stops early, and an empty branch
     * goes on without the ones after it. What the node itself holds after a
     * repeat or a branch makes it go on to the next way.
     */
    private function mayTryAShorterWayFirst(NodeInterface $node): bool
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $index => $child) {
                if (null === $this->followOf($node, $index, null) && $this->mayTryAShorterWayFirst($child)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof AlternationNode) {
            $last = \count($node->alternatives) - 1;
            foreach ($node->alternatives as $index => $alternative) {
                if (($index < $last && false !== $this->propertiesOf($alternative)->nullable) || $this->mayTryAShorterWayFirst($alternative)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof QuantifierNode) {
            return QuantifierType::Possessive !== $node->type
                && (($this->isLazy($node) && (null === $node->bounds || $node->bounds->min !== $node->bounds->max)) || $this->mayTryAShorterWayFirst($node->node));
        }

        if (!$node instanceof GroupNode || GroupType::Atomic === $node->type || self::isAssertion($node)) {
            return false;
        }

        $flags = $this->flags;
        $this->applyOptions($node);
        $shorter = $this->mayTryAShorterWayFirst($node->child);
        $this->flags = $flags;

        return $shorter;
    }

    /**
     * The characters that may come after the child of a sequence at $index,
     * where $follow comes after the sequence.
     */
    private function followOf(SequenceNode $node, int $index, ?CharSet $follow): ?CharSet
    {
        [$starts, $mayEnd] = ($this->following[$node] ??= $this->startsAfterEach($node))[$index];

        return $mayEnd ? self::union($starts, $follow) : $starts;
    }

    /**
     * For each child of a sequence, the characters those after it may start
     * with, and whether they may all match nothing.
     *
     * @return array<int, array{CharSet|null, bool}>
     */
    private function startsAfterEach(SequenceNode $node): array
    {
        $after = [CharSet::empty(), true];
        $following = [];
        for ($index = \count($node->children) - 1; $index >= 0; $index--) {
            $following[$index] = $after;
            $properties = $this->propertiesOf($node->children[$index]);
            $after = false === $properties->nullable
                ? [$properties->first, false]
                : [self::union($properties->first, $after[0]), $after[1]];
        }

        return $following;
    }

    /**
     * The characters that may come after the item of a repeat: those that
     * follow the repeat, and those the next turn starts with.
     */
    private function followOfItem(QuantifierNode $node, ?CharSet $follow): ?CharSet
    {
        return 1 === $node->bounds?->max ? $follow : self::union($follow, $this->startOf($node->node));
    }

    /**
     * The characters a match of the node starts with, or null where it may
     * be empty, or where they are not known.
     */
    private function startOf(NodeInterface $node): ?CharSet
    {
        return $this->startBefore($node, null);
    }

    /**
     * The characters that may come where the node stands before $follow.
     */
    private function startBefore(NodeInterface $node, ?CharSet $follow): ?CharSet
    {
        $properties = $this->propertiesOf($node);

        return false === $properties->nullable ? $properties->first : self::union($properties->first, $follow);
    }

    private static function union(?CharSet $one, ?CharSet $other): ?CharSet
    {
        return null === $one || null === $other ? null : $one->union($other);
    }

    private static function areApart(?CharSet $one, ?CharSet $other): bool
    {
        return null !== $one && null !== $other && $one->intersect($other)->isEmpty();
    }

    /**
     * Whether the node matches wherever it stands, as a repeat that may be
     * left out does.
     */
    private function alwaysMatches(NodeInterface $node): bool
    {
        return $this->alwaysMatches[$node] ??= match (true) {
            $node instanceof QuantifierNode => 0 === $node->bounds?->min || $this->alwaysMatches($node->node),
            $node instanceof SequenceNode => \count($node->children) === \count(array_filter($node->children, $this->alwaysMatches(...))),
            $node instanceof AlternationNode => [] !== array_filter($node->alternatives, $this->alwaysMatches(...)),
            $node instanceof GroupNode => !self::isAssertion($node) && $this->alwaysMatches($node->child),
            default => $node instanceof CommentNode,
        };
    }

    /**
     * A node that matches where the item does, for a lookahead: it holds no
     * group. Null where the item reads a group of its own, or where the
     * copies grew too many.
     */
    private function copy(NodeInterface $item): ?NodeInterface
    {
        $both = self::HOLDS_A_CAPTURE | self::HOLDS_A_REFERENCE;
        if ($this->copied > self::MAX_COPIED_NODES || $both === ($this->heldBy($item) & $both)) {
            return null;
        }

        $copy = $this->withoutCaptures($item);
        if ($this->copied > self::MAX_COPIED_NODES) {
            return null;
        }

        $copy = $this->whereMatches($copy);
        while ($copy instanceof GroupNode && GroupType::NonCapturing === $copy->type) {
            $copy = $copy->child;
        }

        return $copy;
    }

    /**
     * The least of a node that ends a copy: it matches where the node does,
     * and nothing reads where it ends. "ab*" is "a" there.
     */
    private function whereMatches(NodeInterface $node): ?NodeInterface
    {
        if ($node instanceof SequenceNode) {
            $children = [];
            for ($index = \count($node->children) - 1; $index >= 0; $index--) {
                $child = $node->children[$index];
                $written = [] === $children ? $this->whereMatches($child) : $this->withoutCommitments($child, $this->followOf($node, $index, null));
                if (null === $written) {
                    return null;
                }

                if (!$written instanceof SequenceNode || [] !== $written->children) {
                    array_unshift($children, $written);
                }
            }

            return new SequenceNode($children, $node->startPosition, $node->endPosition);
        }

        if ($node instanceof AlternationNode) {
            $branches = [];
            foreach ($node->alternatives as $alternative) {
                $written = $this->whereMatches($alternative);
                if (null === $written) {
                    return null;
                }

                $branches[] = $written;
            }

            return new AlternationNode($branches, $node->startPosition, $node->endPosition);
        }

        if ($node instanceof GroupNode && !self::isAssertion($node)) {
            return $this->withContent($node, $this->whereMatches(...));
        }

        if (!$node instanceof QuantifierNode || self::isAssertion($node->node) || null === $node->bounds) {
            return $this->withoutCommitments($node, null);
        }

        $least = $node->bounds->min;
        if (0 === $least) {
            return new SequenceNode([], $node->startPosition, $node->endPosition);
        }

        $item = 1 === $least ? $this->whereMatches($node->node) : $this->withoutCommitments($node->node, null);

        return null === $item ? null : $this->repeat($item, $least, $least, $node);
    }

    private function withoutCaptures(NodeInterface $node): NodeInterface
    {
        $this->copied++;

        return match (true) {
            $node instanceof SequenceNode => new SequenceNode(array_map($this->withoutCaptures(...), $node->children), $node->startPosition, $node->endPosition),
            $node instanceof AlternationNode => new AlternationNode(array_map($this->withoutCaptures(...), $node->alternatives), $node->startPosition, $node->endPosition),
            $node instanceof QuantifierNode => new QuantifierNode($this->withoutCaptures($node->node), $node->quantifier, $node->type, $node->startPosition, $node->endPosition),
            $node instanceof GroupNode => new GroupNode($this->withoutCaptures($node->child), self::isCapture($node) ? GroupType::NonCapturing : $node->type, null, $node->flags, $node->startPosition, $node->endPosition),
            default => $node,
        };
    }

    /**
     * The group with its content rewritten under the options it sets: an
     * atomic group whose content keeps what it matched groups alone.
     *
     * @template T of NodeInterface|null
     *
     * @param \Closure(NodeInterface): T $rewrite
     *
     * @return (T is null ? null : GroupNode)
     */
    private function withContent(GroupNode $node, \Closure $rewrite, ?GroupType $type = null): ?GroupNode
    {
        $flags = $this->flags;
        $this->applyOptions($node);
        $child = $rewrite($node->child);
        $this->flags = $flags;
        $type ??= GroupType::Atomic === $node->type ? GroupType::NonCapturing : $node->type;

        return null === $child ? null : new GroupNode($child, $type, $node->name, $node->flags, $node->startPosition, $node->endPosition, $node->usePythonSyntax, $node->scannedGroups);
    }

    private static function notAhead(NodeInterface $node): GroupNode
    {
        return new GroupNode($node, GroupType::LookaheadNegative, null, null, $node->getStartPosition(), $node->getEndPosition());
    }

    /**
     * @param list<NodeInterface> $children
     */
    private static function sequence(array $children, NodeInterface $at): SequenceNode
    {
        return new SequenceNode($children, $at->getStartPosition(), $at->getEndPosition());
    }

    private function repeat(NodeInterface $item, int $min, ?int $max, QuantifierNode $at): NodeInterface
    {
        if (1 === $min && 1 === $max) {
            return $item;
        }

        $quantifier = match (true) {
            null === $max => [0 => '*', 1 => '+'][$min] ?? '{'.$min.',}',
            $min === $max => '{'.$min.'}',
            default => '{'.$min.','.$max.'}',
        };

        return new QuantifierNode($item, $quantifier, $this->greedy(), $at->startPosition, $at->endPosition);
    }

    /**
     * The type a quantifier has to be greedy where the walk stands.
     */
    private function greedy(): QuantifierType
    {
        return $this->isUngreedy() ? QuantifierType::Lazy : QuantifierType::Greedy;
    }

    /**
     * Whether a repeat tries its shortest first where the walk stands.
     */
    private function isLazy(QuantifierNode $node): bool
    {
        return QuantifierType::Possessive !== $node->type && (QuantifierType::Lazy === $node->type) !== $this->isUngreedy();
    }

    private function isUngreedy(): bool
    {
        return str_contains($this->flags, 'U');
    }

    private function applyOptions(GroupNode $node): void
    {
        if (GroupType::InlineFlags === $node->type) {
            $this->flags = InlineFlags::read((string) $node->flags)?->applyTo($this->flags) ?? $this->flags;
        }
    }

    /**
     * What every match of the node has in common, under the flags in force:
     * whether it may read nothing, and what it starts with. Made of what
     * the nodes it holds have in common, each read once: a nest translated
     * again at each level it is asked about would be read as many times as
     * it is deep.
     */
    private function propertiesOf(NodeInterface $node): Properties
    {
        return $this->properties[$node] ??= match (true) {
            $node instanceof SequenceNode => Properties::concat(array_map($this->propertiesOf(...), $node->children)),
            $node instanceof AlternationNode => [] === $node->alternatives ? Properties::empty() : Properties::alternation(array_map($this->propertiesOf(...), $node->alternatives)),
            $node instanceof QuantifierNode && null !== $node->bounds => Properties::repetition($this->propertiesOf($node->node), $node->bounds->min, $node->bounds->max, Greed::Greedy),
            $node instanceof GroupNode && self::isAssertion($node) => Properties::zeroWidth(),
            $node instanceof GroupNode && GroupType::ScanSubstring !== $node->type => $this->propertiesOfContent($node),
            default => $this->translator->translate(new RegexNode($node, $this->flags, $this->regex->delimiter, $node->getStartPosition(), $node->getEndPosition(), $this->regex->source))->properties,
        };
    }

    private function propertiesOfContent(GroupNode $node): Properties
    {
        $flags = $this->flags;
        $this->applyOptions($node);
        $properties = $this->propertiesOf($node->child);
        $this->flags = $flags;

        return $properties;
    }

    private static function isCapture(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && (GroupType::Capturing === $node->type || GroupType::Named === $node->type);
    }

    private static function isLookbehind(GroupNode $node): bool
    {
        return GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type;
    }

    private static function isAssertion(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && (self::isLookbehind($node) || GroupType::LookaheadPositive === $node->type || GroupType::LookaheadNegative === $node->type);
    }

    /**
     * What the node holds, itself included, of what a copy or a second
     * writing of it cannot have.
     */
    private function heldBy(NodeInterface $node): int
    {
        if ($this->held->offsetExists($node)) {
            return $this->held[$node];
        }

        $held = match (true) {
            self::isCapture($node) => self::HOLDS_A_CAPTURE,
            $node instanceof BackrefNode => self::HOLDS_A_REFERENCE,
            AbstractTargetPrinter::isBareOptionSetting($node) => self::HOLDS_AN_OPTION,
            default => 0,
        };
        foreach ($node->getChildren() as $child) {
            $held |= $this->heldBy($child);
        }

        return $this->held[$node] = $held;
    }
}
