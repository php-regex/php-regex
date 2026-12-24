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

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Parser\Analysis\InertCommitments;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\InlineFlags;

/**
 * Whether a pattern finds the same match, with the same groups, when its
 * possessive quantifiers, its atomic groups and "\R" are read plain.
 *
 * What a commitment holds may go on in several ways, tried in order: once
 * more round a repeat or on past it, one alternative or the next. Read
 * plain, the engine turns to a later way where the first one fails further
 * on. It finds what the commitment refuses only on a subject where the
 * later way leads to a match and the first one, which can be taken to the
 * end of the commitment, does not: the automata say whether there is one,
 * reading each way with all that follows it, to the end of the pattern.
 * "/\d*+\.?+(\d*+)$/" has none, and "/\d++5/" has "55".
 *
 * @internal
 */
final class PlainCommitments
{
    /**
     * Each question builds an automaton for a part of the pattern: past
     * these the answer is no.
     */
    private const MAX_QUESTIONS = 40;

    private int $questions = 0;

    /**
     * @var list<GroupNode> the groups that set options around the node read
     */
    private array $scopes = [];

    private readonly LanguageSolver $solver;

    private readonly SolverOptions $options;

    private function __construct(private readonly RegexNode $regex, private readonly InertCommitments $inert)
    {
        $this->solver = new LanguageSolver();
        $this->options = new SolverOptions(matchMode: MatchMode::Partial, maxNfaStates: 1000, maxDfaStates: 1000, maxTransitionsProcessed: 20000);
    }

    /**
     * No means that no proof was found. What $inert names is not read
     * again.
     */
    public static function matchAlike(RegexNode $regex, InertCommitments $inert): bool
    {
        // A start option, such as "(*ANYCRLF)", an option set for what
        // follows it and "U" are left out: each reads the parts otherwise
        // than their own text does.
        $source = $regex->source ?? '';
        if (str_contains($regex->flags, 'U') || str_starts_with($source, '(*') || self::holds($regex->pattern, static fn (NodeInterface $node): bool => $node instanceof GroupNode && GroupType::InlineFlags === $node->type && (str_contains((string) $node->flags, 'U') || InlineFlags::setOptionsOnly($source, $node->startPosition)))) {
            return false;
        }

        try {
            return (new self($regex, $inert))->read($regex->pattern, [], null);
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * @param list<NodeInterface>|null $after  what follows the node, to the end of the pattern, or null when it reads the text before it
     * @param list<NodeInterface>|null $within what follows it to the end of the commitment that holds it, or null when none does
     */
    private function read(NodeInterface $node, ?array $after, ?array $within): bool
    {
        if ($node instanceof SequenceNode) {
            foreach (array_reverse($node->children) as $child) {
                if (!$this->read($child, $after, $within)) {
                    return false;
                }

                $plain = $this->plain($child);
                $after = null === $after || self::looksBehind($child) ? null : [$plain, ...$after];
                $within = null === $within ? null : [$plain, ...$within];
            }

            return true;
        }

        if ($node instanceof AlternationNode) {
            return $this->readAlternatives($node->alternatives, $after, $within);
        }

        if ($node instanceof QuantifierNode) {
            return $this->readRepeat($node, $after, $within);
        }

        if ($node instanceof CharTypeNode && 'R' === $node->value && !$this->inert->isInertAtomic($node->startPosition)) {
            return $this->readAlternatives(self::lineBreaks($node)->alternatives, $after, []);
        }

        if (!$node instanceof GroupNode) {
            return $node instanceof CharClassNode || [] === $node->getChildren();
        }

        if (!\in_array($node->type, [GroupType::NonCapturing, GroupType::Capturing, GroupType::Named, GroupType::Atomic, GroupType::InlineFlags], true)) {
            return false;
        }

        if (GroupType::Atomic === $node->type && !$this->inert->isInertAtomic($node->startPosition)) {
            $within = [];
        }

        if (GroupType::InlineFlags !== $node->type) {
            return $this->read($node->child, $after, $within);
        }

        $this->scopes[] = $node;
        $alike = $this->read($node->child, $after, $within);
        array_pop($this->scopes);

        return $alike;
    }

    /**
     * @param list<NodeInterface>      $alternatives
     * @param list<NodeInterface>|null $after
     * @param list<NodeInterface>|null $within
     */
    private function readAlternatives(array $alternatives, ?array $after, ?array $within): bool
    {
        foreach ($alternatives as $later => $alternative) {
            if (!$this->read($alternative, $after, $within)) {
                return false;
            }

            for ($first = 0; null !== $within && $first < $later; $first++) {
                if (!$this->firstWayLeadsWhereALaterOneDoes([$this->plain($alternatives[$first])], [$this->plain($alternative)], $after, $within)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<NodeInterface>|null $after
     * @param list<NodeInterface>|null $within
     */
    private function readRepeat(QuantifierNode $node, ?array $after, ?array $within): bool
    {
        if (QuantifierType::Possessive === $node->type && !$this->inert->isInertPossessive($node->startPosition)) {
            $within = [];
        }

        if (null === $within && !self::holds($node->node, self::commits(...))) {
            return true;
        }

        if (null === $node->bounds) {
            return false;
        }

        [$min, $max] = [$node->bounds->min, $node->bounds->max];
        if (1 !== $max && $this->mayMatchNothing($node->node)) {
            return false;
        }

        $item = $this->plain($node->node);
        $rounds = null === $max ? [new QuantifierNode($item, '*', QuantifierType::Greedy, 0, 0)] : [];
        // A lazy repeat tries to stop first.
        if (null !== $within && $min !== $max && (QuantifierType::Lazy === $node->type || !$this->firstWayLeadsWhereALaterOneDoes([$item, ...$rounds], [], $after, $within))) {
            return false;
        }

        if (1 === $max || (null === $max && $min <= 1)) {
            return $this->read($node->node, null === $after ? null : [...$rounds, ...$after], null === $within ? null : [...$rounds, ...$within]);
        }

        // What follows a round depends on how many came before it: only an
        // item with one way to go is read.
        return !self::holds($node->node, static fn (NodeInterface $inside): bool => self::commits($inside) || $inside instanceof AlternationNode || ($inside instanceof QuantifierNode && $inside->bounds?->min !== $inside->bounds?->max));
    }

    /**
     * Whether, wherever the first way can be taken to the end of the
     * commitment and the later one leads to a match, the first one leads to
     * a match.
     *
     * @param list<NodeInterface>      $first
     * @param list<NodeInterface>      $later
     * @param list<NodeInterface>|null $after
     * @param list<NodeInterface>      $within
     */
    private function firstWayLeadsWhereALaterOneDoes(array $first, array $later, ?array $after, array $within): bool
    {
        if ([] === $after) {
            return true;
        }

        if (null === $after || [] !== array_filter([...$first, ...$within], self::looksBehind(...)) || ++$this->questions > self::MAX_QUESTIONS) {
            return false;
        }

        $canBeTaken = new GroupNode(new SequenceNode([...$first, ...$within], 0, 0), GroupType::LookaheadPositive, null, null, 0, 0);

        return $this->solver->subsetOf($this->fromTheStart([$canBeTaken, ...$later, ...$after]), $this->fromTheStart([...$first, ...$after]), $this->options)->isSubset;
    }

    /**
     * @param list<NodeInterface> $items
     */
    private function fromTheStart(array $items): string
    {
        $pattern = new SequenceNode([new AssertionNode('A', 0, 0), ...$items], 0, 0);

        // The solver reads no "A", which "\A" says already.
        return (new RegexNode($pattern, str_replace('A', '', $this->regex->flags), $this->regex->delimiter, 0, 0))->accept(PatternPrinter::asWritten());
    }

    /**
     * The node without its commitments and its captures, under the options
     * in force for it.
     */
    private function plain(NodeInterface $node): GroupNode
    {
        $plain = new GroupNode(self::withoutCommitments($node), GroupType::NonCapturing, null, null, 0, 0);
        foreach (array_reverse($this->scopes) as $scope) {
            $plain = new GroupNode($plain, GroupType::InlineFlags, null, $scope->flags, 0, 0);
        }

        return $plain;
    }

    private static function withoutCommitments(NodeInterface $node): NodeInterface
    {
        return match (true) {
            $node instanceof SequenceNode => new SequenceNode(array_map(self::withoutCommitments(...), $node->children), 0, 0),
            $node instanceof AlternationNode => new AlternationNode(array_map(self::withoutCommitments(...), $node->alternatives), 0, 0),
            $node instanceof QuantifierNode => new QuantifierNode(self::withoutCommitments($node->node), $node->quantifier, QuantifierType::Lazy === $node->type ? QuantifierType::Lazy : QuantifierType::Greedy, 0, 0),
            $node instanceof GroupNode => new GroupNode(self::withoutCommitments($node->child), \in_array($node->type, [GroupType::Atomic, GroupType::Capturing, GroupType::Named], true) ? GroupType::NonCapturing : $node->type, null, $node->flags, 0, 0),
            $node instanceof CharTypeNode && 'R' === $node->value => new GroupNode(self::lineBreaks($node), GroupType::NonCapturing, null, null, 0, 0),
            default => $node,
        };
    }

    private static function lineBreaks(CharTypeNode $node): AlternationNode
    {
        return new AlternationNode([
            new SequenceNode([new LiteralNode("\r", 0, 0), new LiteralNode("\n", 0, 0)], 0, 0),
            new CharTypeNode('v', 0, 0),
        ], $node->startPosition, $node->endPosition);
    }

    private function mayMatchNothing(NodeInterface $node): bool
    {
        return false !== (new HirTranslator())->translate(new RegexNode($node, $this->regex->flags, $this->regex->delimiter, $node->getStartPosition(), $node->getEndPosition(), $this->regex->source))->properties->nullable;
    }

    private static function looksBehind(NodeInterface $node): bool
    {
        return self::holds($node, static fn (NodeInterface $inside): bool => match (true) {
            $inside instanceof AnchorNode => '$' !== $inside->value,
            $inside instanceof AssertionNode => !\in_array($inside->value, ['z', 'Z'], true),
            $inside instanceof GroupNode => GroupType::LookbehindPositive === $inside->type || GroupType::LookbehindNegative === $inside->type,
            default => false,
        });
    }

    private static function commits(NodeInterface $node): bool
    {
        return ($node instanceof QuantifierNode && QuantifierType::Possessive === $node->type)
            || ($node instanceof GroupNode && GroupType::Atomic === $node->type)
            || ($node instanceof CharTypeNode && 'R' === $node->value);
    }

    /**
     * @param \Closure(NodeInterface): bool $is
     */
    private static function holds(NodeInterface $node, \Closure $is): bool
    {
        if ($is($node)) {
            return true;
        }

        foreach ($node instanceof CharClassNode ? [] : $node->getChildren() as $child) {
            if (self::holds($child, $is)) {
                return true;
            }
        }

        return false;
    }
}
