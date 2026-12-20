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

use PHPRegex\Linter\PatternUse;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Parser\Lexer;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Token\TokenType;

/**
 * An anchor binds tighter than "|": "/^a|b|c$/" is "^a" or "b" or "c$".
 * A rule about intent, never a claim the pattern is wrong: it speaks when
 * the first or the last alternative of the pattern is anchored and some
 * alternative is anchored on neither side, or when the first opens with an
 * anchor and the last closes with one, "/^a|b$/", each piece free on its
 * other side. It leaves alone two such alternatives that are the same
 * piece written the same way apart from the anchor, as the trim idiom
 * "/^\s+|\s+$/", and any two where the call replaces or splits: there
 * "/^<|>$/" strips, or cuts at, either end as meant. Where the call
 * matches, or is unknown, it speaks.
 *
 * An alternative is anchored when it opens with "^", "\A" or "\G", past
 * the options, verbs and comments before it, or closes with "$", "\z" or
 * "\Z", before the ones after it; the anchor may sit in a group that
 * changes nothing about where the alternative matches, or be all a
 * lookaround asserts: "(?:b$)", "b(?=$)". An alternative of verbs and
 * comments only, "(*FAIL)" or "(?#...)", is no bare alternative: it never
 * matches, or matches nothing, which alternation.empty reports.
 *
 * @internal
 */
final class AlternationPrecedenceRule extends AbstractLintRule
{
    public const ID = 'regex.lint.anchor.alternationPrecedence';

    /**
     * Groups an alternative matches through as if they were not there; a
     * branch reset group holding several alternatives is no anchor, its
     * child being an alternation.
     */
    private const TRANSPARENT_GROUPS = [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named, GroupType::Atomic, GroupType::BranchReset, GroupType::InlineFlags];

    /**
     * Verbs that end the match attempt when the engine backtracks into
     * them, that accept at once, or that fail.
     */
    private const CUTTING_VERBS = ['COMMIT', 'PRUNE', 'SKIP', 'ACCEPT', 'FAIL'];

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [AlternationNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof AlternationNode || [] !== $context->parents() || \count($node->alternatives) < 2) {
            return [];
        }

        $alternatives = $node->alternatives;
        $first = $alternatives[0];
        $last = $alternatives[\count($alternatives) - 1];
        // An alternative that is the anchor alone, as in "a|$", means "or
        // the end": the anchor is the alternative, not one that slipped.
        $start = self::isOnlyAnAnchor($first) ? null : self::anchor($first, true);
        $end = self::isOnlyAnAnchor($last) ? null : self::anchor($last, false);
        // Under A every alternative starts at the start of the subject.
        if (null === $start && null === $end || str_contains($context->pattern->flags, 'A')) {
            return [];
        }

        // An anchor anywhere but the start of the first alternative and the
        // end of the last shows the anchors are placed alternative by
        // alternative, as in "^ +| +$|,": SonarPHP stays silent, and so does
        // the rule.
        $lastIndex = \count($alternatives) - 1;
        foreach ($alternatives as $index => $alternative) {
            if ((0 !== $index && null !== self::anchor($alternative, true)) || ($lastIndex !== $index && null !== self::anchor($alternative, false))) {
                return [];
            }
        }

        // A verb that cuts the match or fails, in an alternative that reads
        // something, leaves the rule silent; one of verbs and comments only,
        // as "(*F)" in "^a|(*F)|b", is passed over.
        $marks = self::marks($node);
        foreach ($alternatives as $alternative) {
            if ([] !== self::items($alternative) && self::holdsACuttingVerb($alternative, $marks)) {
                return [];
            }
        }

        $bare = null;
        foreach ($alternatives as $alternative) {
            if ([] !== self::items($alternative) && null === self::anchor($alternative, true) && null === self::anchor($alternative, false)) {
                $bare = $alternative;

                break;
            }
        }

        // With no bare alternative, the first opens with an anchor and the
        // last closes with one: two pieces, each free on its other side, a
        // slip where the pattern tests a subject; a replacement or a split
        // strips, or cuts at, either end as meant.
        if (null === $bare && (null === $start || null === $end || PatternUse::Replace === $context->pattern->use || PatternUse::Split === $context->pattern->use)) {
            return [];
        }

        $source = $context->pattern->source;
        $quotes = self::quotes($source, $context->pattern->flags);
        if (null === $bare) {
            // The trim idiom "^\s+|\s+$" anchors one piece at either end.
            if (self::branchText($first, $start, true, $source, $quotes) === self::branchText($last, $end, false, $source, $quotes)) {
                return [];
            }

            $message = \sprintf(
                'An anchor holds for its own alternative only: "%s" matches whatever follows it, and "%s" whatever precedes it.',
                self::branchText($first, null, true, $source, $quotes),
                self::branchText($last, null, true, $source, $quotes),
            );
        } else {
            $message = \sprintf('An anchor holds for its own alternative only: "%s" matches anywhere in the subject.', self::branchText($bare, null, true, $source, $quotes));
        }

        $texts = [];
        foreach ($alternatives as $index => $alternative) {
            $opening = 0 === $index && null !== $start;
            $closing = \count($alternatives) - 1 === $index && null !== $end;
            $texts[] = self::branchText($alternative, $opening ? $start : ($closing ? $end : null), $opening, $source, $quotes);
        }

        $grouped = (null === $start ? '' : self::around($first, true, $source).self::text($start[0], $source))
            .'(?:'.implode('|', $texts).')'
            .(null === $end ? '' : self::text($end[0], $source).self::around($last, false, $source));
        $keepsOptions = (null === $start || self::keepsItsOptions($alternatives, $start, true, true))
            && (null === $end || self::keepsItsOptions($alternatives, $end, false, null !== $start));

        return [new RuleViolation(
            self::ID,
            $message,
            $node->getStartPosition(),
            $keepsOptions ? \sprintf('If the anchors are meant for every alternative, group them: "%s".', $grouped) : null,
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Whether the anchor the tip moves out of its alternative keeps the
     * options it holds under: "^" and "$" hold at every line under m, and
     * a setting of m, or a reset, inside the alternative reaches the
     * anchor where it stands, not where the tip puts it. A setting carries
     * on into the later branches, so "$" also holds under one an earlier
     * branch makes; a setting on the outer level of the first branch,
     * before its start anchor, goes out with the anchor.
     *
     * @param list<NodeInterface>                 $alternatives
     * @param array{NodeInterface, NodeInterface} $anchor
     */
    private static function keepsItsOptions(array $alternatives, array $anchor, bool $start, bool $startMoves): bool
    {
        $moved = $anchor[0];
        $alternative = $start ? $alternatives[0] : $alternatives[\count($alternatives) - 1];
        $path = self::pathTo($alternative, $moved);
        if (!$moved instanceof AnchorNode || null === $path) {
            return true;
        }

        foreach ($path as $depth => $ancestor) {
            if ($ancestor instanceof GroupNode && GroupType::InlineFlags === $ancestor->type && self::setsMultiline($ancestor)) {
                return false;
            }

            if (!$ancestor instanceof SequenceNode || (0 === $depth && $start)) {
                continue;
            }

            $next = $path[$depth + 1] ?? $moved;
            foreach ($ancestor->children as $child) {
                if ($child === $next) {
                    break;
                }

                if (NodePredicates::isStandaloneInlineFlagsGroup($child) && $child instanceof GroupNode && self::setsMultiline($child)) {
                    return false;
                }
            }
        }

        if ($start) {
            return true;
        }

        $edge = null;
        foreach (\array_slice($alternatives, 0, -1) as $index => $before) {
            if (0 === $index && $startMoves) {
                $items = self::items($before);
                $edge = [] === $items ? null : $items[0]->getStartPosition();
            }

            foreach ($before instanceof SequenceNode ? $before->children : [$before] as $child) {
                $carried = 0 === $index && null !== $edge && $child->getEndPosition() <= $edge;
                if (!$carried && NodePredicates::isStandaloneInlineFlagsGroup($child) && $child instanceof GroupNode && self::setsMultiline($child)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The nodes from $node down to the parent of $target, or null when
     * $target is not inside $node.
     *
     * @return list<NodeInterface>|null
     */
    private static function pathTo(NodeInterface $node, NodeInterface $target): ?array
    {
        if ($node === $target) {
            return [];
        }

        foreach ($node->getChildren() as $child) {
            $path = self::pathTo($child, $target);
            if (null !== $path) {
                return [$node, ...$path];
            }
        }

        return null;
    }

    /**
     * Whether the options the group sets turn m on or off, or reset them.
     */
    private static function setsMultiline(GroupNode $group): bool
    {
        $flags = (string) $group->flags;

        return str_contains($flags, 'm') || str_starts_with($flags, '^');
    }

    /**
     * The anchor the node opens ($start) or closes with, and the node the
     * grouped form leaves out of its alternative: the anchor itself, the
     * lookaround asserting it, or a group holding nothing else, which would
     * be left empty. A capturing group stays, as its number does. A group
     * setting m or resetting the options moves with the anchor as written,
     * since they change where "^" and "$" hold.
     *
     * @return array{NodeInterface, NodeInterface}|null
     */
    private static function anchor(NodeInterface $node, bool $start): ?array
    {
        $items = self::items($node);
        if ([] === $items) {
            return null;
        }

        $item = $start ? $items[0] : $items[\count($items) - 1];
        if (self::isAnchor($item, $start)) {
            return [$item, $item];
        }

        if (!$item instanceof GroupNode) {
            return null;
        }

        if (\in_array($item->type, self::TRANSPARENT_GROUPS, true)) {
            $inner = self::anchor($item->child, $start);
            if (null === $inner || GroupType::Capturing === $item->type || GroupType::Named === $item->type || !self::holdsOnly($item->child, $inner[1])) {
                return $inner;
            }

            $flags = (string) $item->flags;
            $moves = GroupType::InlineFlags === $item->type && (str_contains($flags, 'm') || str_starts_with($flags, '^'));

            return [$moves ? $item : $inner[0], $item];
        }

        $asserted = self::isPositiveLookaround($item) && self::isOnlyAnAnchor($item->child) ? self::anchor($item->child, $start) : null;

        return null === $asserted ? null : [$asserted[0], $item];
    }

    /**
     * The names the marks of the node set.
     *
     * @return array<string, true>
     */
    private static function marks(NodeInterface $node): array
    {
        $marks = [];
        if ($node instanceof PcreVerbNode && 'MARK' === $node->name && null !== $node->argument) {
            $marks[$node->argument] = true;
        }

        foreach ($node->getChildren() as $child) {
            $marks += self::marks($child);
        }

        return $marks;
    }

    /**
     * Whether the node is the hole, alone or beside comments.
     */
    private static function holdsOnly(NodeInterface $node, NodeInterface $hole): bool
    {
        foreach ($node instanceof SequenceNode ? $node->children : [$node] as $child) {
            if ($child !== $hole && !$child instanceof CommentNode && !($child instanceof LiteralNode && '' === $child->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a verb that ends the match attempt, accepts or fails sits
     * anywhere in the node: "(*COMMIT)^a|b" and "^(*COMMIT)a|b" never match
     * "b" in "xb", and the grouped form of "(*F)^a|b" matches nothing.
     * "(*MARK:m)" and "(*THEN)" leave the bare alternative free, and so does
     * a "(*SKIP:n)" no "(*MARK:n)" of the pattern names, which the engine
     * ignores.
     *
     * @param array<string, true> $marks
     */
    private static function holdsACuttingVerb(NodeInterface $node, array $marks): bool
    {
        if ($node instanceof PcreVerbNode) {
            $verb = $node->name;
            $name = $node->argument ?? '';
            if (\in_array($verb, self::CUTTING_VERBS, true) && ('SKIP' !== $verb || '' === $name || isset($marks[$name]))) {
                return true;
            }
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsACuttingVerb($child, $marks)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the node reads nothing but an anchor, through the groups and
     * lookarounds that leave it in force.
     */
    private static function isOnlyAnAnchor(NodeInterface $node): bool
    {
        $items = self::items($node);
        if (1 !== \count($items)) {
            return false;
        }

        $item = $items[0];
        if ($item instanceof GroupNode && (\in_array($item->type, self::TRANSPARENT_GROUPS, true) || self::isPositiveLookaround($item))) {
            return self::isOnlyAnAnchor($item->child);
        }

        return self::isAnchor($item, true) || self::isAnchor($item, false);
    }

    private static function isAnchor(NodeInterface $node, bool $start): bool
    {
        if ($node instanceof AnchorNode) {
            return ($start ? '^' : '$') === $node->value;
        }

        return $node instanceof AssertionNode && \in_array($node->value, $start ? ['A', 'G'] : ['z', 'Z'], true);
    }

    private static function isPositiveLookaround(GroupNode $group): bool
    {
        return GroupType::LookaheadPositive === $group->type || GroupType::LookbehindPositive === $group->type;
    }

    /**
     * The items of the node that read or assert something: its comments,
     * verbs, option settings and empty text left out.
     *
     * @return list<NodeInterface>
     */
    private static function items(NodeInterface $node): array
    {
        return array_values(array_filter(
            $node instanceof SequenceNode ? $node->children : [$node],
            static fn (NodeInterface $item): bool => !$item instanceof CommentNode
                && !$item instanceof PcreVerbNode
                && !($item instanceof LiteralNode && '' === $item->value)
                && !NodePredicates::isStandaloneInlineFlagsGroup($item),
        ));
    }

    /**
     * The alternative as written, without the comments at its ends (under
     * /x a "#" comment would swallow what the grouped form puts after it);
     * when the grouped form takes its anchor from it ($start: the one it
     * opens with), without the anchor, nor the verbs and options on the
     * anchor's side, which the grouped form keeps outside.
     *
     * Text quoted with \Q...\E keeps its quotes, which the positions of
     * the nodes inside leave out: "\Qb)\E" is not "b)". No alternative, no
     * anchor and no comment starts or ends inside a quote, so the text
     * stretched over the quotes it starts or ends in is still the
     * alternative's alone; a quote left open to the end is closed.
     *
     * @param array{NodeInterface, NodeInterface}|null $anchor
     * @param list<array{int, int, int, int}>          $quotes
     */
    private static function branchText(NodeInterface $alternative, ?array $anchor, bool $start, string $source, array $quotes): string
    {
        $children = $alternative instanceof SequenceNode ? $alternative->children : [$alternative];
        $hole = null;
        if (null !== $anchor) {
            [, $hole] = $anchor;
            $items = self::items($alternative);
            $edge = $start ? $items[0] : $items[\count($items) - 1];
            $at = (int) array_search($edge, $children, true);
            $children = $start ? \array_slice($children, $at) : \array_slice($children, 0, $at + 1);
            if ($edge === $hole) {
                $children = $start ? \array_slice($children, 1) : \array_slice($children, 0, -1);
            }
        }

        while ([] !== $children && $children[0] instanceof CommentNode) {
            array_shift($children);
        }
        while ([] !== $children && $children[\count($children) - 1] instanceof CommentNode) {
            array_pop($children);
        }

        if ([] === $children) {
            return '';
        }

        $from = $children[0]->getStartPosition();
        $to = $children[\count($children) - 1]->getEndPosition();
        $close = '';
        foreach ($quotes as [$opener, $content, $closer, $end]) {
            if ($from >= $content && $from < $closer) {
                $from = $opener;
            }
            if ($to > $content && $to <= $closer) {
                $to = $end;
                $close = $closer === $end ? '\\E' : '';
            }
        }

        if (null !== $hole && $hole->getStartPosition() >= $from && $hole->getEndPosition() <= $to) {
            return substr($source, $from, $hole->getStartPosition() - $from).substr($source, $hole->getEndPosition(), $to - $hole->getEndPosition()).$close;
        }

        return substr($source, $from, $to - $from).$close;
    }

    /**
     * The \Q...\E quotes of the source, as PCRE reads them: not in a
     * comment, which under the x flag runs from "#" to the end of the line.
     * Each is the offset of its "\Q", of the text it quotes, of the end of
     * that text, and of the end of its "\E"; a quote left open runs to the
     * end of the source, its text and itself ending there.
     *
     * @return list<array{int, int, int, int}>
     */
    private static function quotes(string $source, string $flags): array
    {
        $quotes = [];
        $opener = null;
        foreach ((new Lexer())->tokenize($source, $flags)->getTokens() as $token) {
            if (TokenType::QuoteModeStart === $token->type) {
                $opener = $token->position;
            } elseif (null !== $opener && TokenType::QuoteModeEnd === $token->type) {
                $quotes[] = [$opener, $opener + 2, $token->position, $token->position + 2];
                $opener = null;
            }
        }

        if (null !== $opener) {
            $quotes[] = [$opener, $opener + 2, \strlen($source), \strlen($source)];
        }

        return $quotes;
    }

    /**
     * The verbs and options before the first item of the alternative
     * ($start), or after its last one, as written.
     */
    private static function around(NodeInterface $alternative, bool $start, string $source): string
    {
        $items = self::items($alternative);
        $edge = $start ? $items[0]->getStartPosition() : $items[\count($items) - 1]->getEndPosition();
        $text = '';
        foreach ($alternative instanceof SequenceNode ? $alternative->children : [] as $child) {
            if (!$child instanceof CommentNode && ($start ? $child->getEndPosition() <= $edge : $child->getStartPosition() >= $edge)) {
                $text .= self::text($child, $source);
            }
        }

        return $text;
    }

    private static function text(NodeInterface $node, string $source): string
    {
        return substr($source, $node->getStartPosition(), max(0, $node->getEndPosition() - $node->getStartPosition()));
    }
}
