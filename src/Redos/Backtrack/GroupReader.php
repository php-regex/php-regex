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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * Reads, before any state is built, what a reference or a call reads again:
 * the texts of the group, where they are a few, and the characters it starts
 * with, where the model does not read it.
 *
 * @internal
 *
 * @phpstan-type Text array{list<CharSet>, array<int, list<CharSet>>}
 */
final class GroupReader
{
    /**
     * The texts read at most of a group a reference reads again.
     */
    private const MAX_TEXTS = 8;

    /**
     * @var array<int, int|null> the number of the group each reference reads,
     *                           null for more than one or none, by object id
     */
    private readonly array $referenced;

    /**
     * @var array<int, array{int, list<int>}> the number of each group a
     *                                        reference reads and where those
     *                                        references start, by where the
     *                                        group does
     */
    private readonly array $readAgain;

    /**
     * @var list<int> where the groups a reference reads start, in order
     */
    private readonly array $starts;

    /**
     * The groups of the pattern, read once a call or a reference needs them.
     */
    private ?GroupIndex $groups = null;

    /**
     * @var array<string, CharSet|null> what each node may read first, by
     *                                  object id and options in force
     */
    private array $firsts = [];

    /**
     * Whether what a call or a reference reads first is being read.
     */
    private bool $readingFirst = false;

    /**
     * @param list<BackrefNode>          $references       those the pattern holds
     * @param array<int, QuantifierNode> $possessedRepeats the repeats PCRE2 makes possessive, by object id
     */
    public function __construct(
        private readonly NodeInterface $pattern,
        private readonly AtomReader $atoms,
        array $references,
        private readonly array $possessedRepeats,
    ) {
        $referenced = [];
        $readAgain = [];
        foreach ($references as $reference) {
            $groups = $this->groups ??= GroupIndex::of($pattern);
            $numbers = [];
            foreach ($groups->groupsReferencedBy($reference) as $group) {
                $number = $groups->numberOf($group);
                if (null !== $number) {
                    $numbers[$number] = true;
                    $start = $group->getStartPosition();
                    $readAgain[$start] ??= [$number, []];
                    $readAgain[$start][1][] = $reference->getStartPosition();
                }
            }

            $referenced[spl_object_id($reference)] = 1 === \count($numbers) ? array_key_first($numbers) : null;
        }

        $this->referenced = $referenced;
        ksort($readAgain);
        $this->readAgain = $readAgain;
        $this->starts = array_keys($readAgain);
    }

    /**
     * The number of the group the reference reads, null for more than one or
     * none.
     */
    public function numberReadBy(BackrefNode $reference): ?int
    {
        return $this->referenced[spl_object_id($reference)] ?? null;
    }

    /**
     * The groups the child at the index holds that the ones after it refer
     * to.
     *
     * @param list<NodeInterface> $children
     *
     * @return list<int>
     */
    public function readAfter(array $children, int $index): array
    {
        if ([] === $this->readAgain || !isset($children[$index + 1])) {
            return [];
        }

        $numbers = [];
        $end = $children[$index]->getEndPosition();
        $from = $children[$index + 1]->getStartPosition();
        $to = $children[\count($children) - 1]->getEndPosition();
        $count = \count($this->starts);
        for ($at = $this->firstFrom($children[$index]->getStartPosition()); $at < $count && $this->starts[$at] < $end; $at++) {
            [$number, $references] = $this->readAgain[$this->starts[$at]];
            foreach ($references as $reference) {
                if ($reference >= $from && $reference < $to) {
                    $numbers[$number] = $number;

                    break;
                }
            }
        }

        return array_values($numbers);
    }

    /**
     * What a call runs, the whole pattern for "(?R)", or the groups whose
     * text a reference reads, each with the options in force where it stands.
     *
     * @return list<array{NodeInterface, int}>
     */
    public function readAgainBy(BackrefNode|SubroutineNode $node): array
    {
        if ($node instanceof SubroutineNode && $node->callsWholePattern()) {
            return [[$this->pattern, $this->atoms->startFlags]];
        }

        $groups = [];
        $index = $this->groups ??= GroupIndex::of($this->pattern);
        foreach ($node instanceof SubroutineNode ? $index->groupsCalledBy($node) : $index->groupsReferencedBy($node) as $group) {
            $groups[] = [$group->child, $this->optionsAt($group->getStartPosition(), $this->pattern, $this->atoms->startFlags)];
        }

        return $groups;
    }

    /**
     * The characters one of which the node reads first; more where it is not
     * known which. Null where that may be any, or none.
     *
     * @throws ModelLimitException
     */
    public function first(NodeInterface $node, int $flags): ?CharSet
    {
        $key = spl_object_id($node).' '.$flags;
        if (!\array_key_exists($key, $this->firsts)) {
            $this->firsts[$key] = $this->firstRead($node, $flags, null);
        }

        return $this->firsts[$key];
    }

    /**
     * The texts the node reads, one for each way through it, in the order
     * PCRE tries them, each as the characters it reads, with those each
     * group read: a character read in either case is the set of its cases.
     * Null where it reads more than a few, or anything but characters.
     *
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    public function texts(NodeInterface $node, int $flags): ?array
    {
        if ($node instanceof SequenceNode) {
            $texts = [[[], []]];
            foreach ($node->children as $child) {
                $then = $this->texts($child, $flags);
                if (null !== $then && 1 === \count($then)) {
                    // One text is written at the end of each: joined to a
                    // copy, a long run of characters would cost its square.
                    [$rest, $after] = $then[0];
                    foreach (array_keys($texts) as $way) {
                        array_push($texts[$way][0], ...$rest);
                        foreach ($after as $number => $read) {
                            $texts[$way][1][$number] = $read;
                        }
                    }
                } else {
                    $texts = self::followedBy($texts, $then);
                }

                if (null === $texts) {
                    return null;
                }

                $flags = $this->atoms->flagsAfter($child, $flags);
            }

            return $texts;
        }

        if ($node instanceof AlternationNode) {
            $texts = [];
            foreach ($node->alternatives as $alternative) {
                $read = $this->texts($alternative, $flags);
                if (null === $read || \count($texts) + \count($read) > self::MAX_TEXTS) {
                    return null;
                }

                $texts = [...$texts, ...$read];
                $flags = $this->atoms->flagsAfter($alternative, $flags);
            }

            return $texts;
        }

        if ($node instanceof GroupNode) {
            return $this->textsOfGroup($node, $flags);
        }

        if ($node instanceof QuantifierNode) {
            return $this->textsOfRepeat($node, $flags);
        }

        if ($node instanceof CommentNode || $node instanceof DefineNode) {
            return [[[], []]];
        }

        if ($node instanceof LiteralNode) {
            $text = [];
            foreach (Utf8::decode($node->value, $this->atoms->unicode) ?? throw ModelLimitException::outOfModel('A literal that is not UTF-8') as $codePoint) {
                $text[] = $this->atoms->characterSet($codePoint, $flags);
            }

            return [[$text, []]];
        }

        $characters = AtomReader::isCharacter($node) && !$this->atoms->readsLineCharacter($node, $flags) ? $this->atoms->runSet($node, $flags) : null;
        if (null === $characters) {
            return null;
        }

        $texts = [];
        foreach ($characters->ranges as [$from, $to]) {
            for ($codePoint = $from; $codePoint <= $to; $codePoint++) {
                if (\count($texts) >= self::MAX_TEXTS) {
                    return null;
                }

                $set = $this->atoms->characterSet($codePoint, $flags);
                $texts[$set->key()] = [[$set], []];
            }
        }

        return array_values($texts);
    }

    /**
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    private function textsOfGroup(GroupNode $node, int $flags): ?array
    {
        if (!\in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::BranchReset, GroupType::InlineFlags], true)) {
            return null;
        }

        if ($this->atoms->compilesToNothing($node)) {
            return [[[], []]];
        }

        $texts = $this->texts($node->child, $this->atoms->innerFlags($node, $flags));
        if (null === $texts) {
            return null;
        }

        $number = $this->readAgain[$node->getStartPosition()][0] ?? null;

        return null === $number ? $texts : array_map(static fn (array $text): array => [$text[0], [$number => $text[0]] + $text[1]], $texts);
    }

    /**
     * The index of the first of the starts at the position or past it.
     */
    private function firstFrom(int $position): int
    {
        [$low, $high] = [0, \count($this->starts)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $this->starts[$middle] < $position ? [$middle + 1, $high] : [$low, $middle];
        }

        return $low;
    }

    /**
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    private function textsOfRepeat(QuantifierNode $node, int $flags): ?array
    {
        $bounds = $node->bounds;
        if (null === $bounds || null === $bounds->max || $bounds->max > self::MAX_TEXTS || QuantifierType::Possessive === $node->type || isset($this->possessedRepeats[spl_object_id($node)])) {
            return null;
        }

        $body = $this->texts($node->node, $flags);
        $texts = [[[], []]];
        for ($copy = $bounds->max; $copy > 0 && null !== $texts; $copy--) {
            $texts = null === $body ? null : self::followedBy($body, $texts);
            if ($copy > $bounds->min && null !== $texts) {
                $texts = $this->atoms->isLazy($node, $flags) ? [[[], []], ...$texts] : [...$texts, [[], []]];
            }
        }

        return null === $texts || \count($texts) > self::MAX_TEXTS ? null : $texts;
    }

    /**
     * Each of the first texts followed by each of the others.
     *
     * @param list<Text>      $first
     * @param list<Text>|null $then
     *
     * @return list<Text>|null
     */
    private static function followedBy(array $first, ?array $then): ?array
    {
        if (null === $then || \count($first) * \count($then) > self::MAX_TEXTS) {
            return null;
        }

        $texts = [];
        foreach ($first as [$text, $read]) {
            foreach ($then as [$rest, $after]) {
                $texts[] = [[...$text, ...$rest], $after + $read];
            }
        }

        return $texts;
    }

    /**
     * first(), or, where the node may read nothing, what follows it. The
     * bytes CharSetAnalyzer::firstChars() gives are not enough: it reads
     * neither a call nor a reference, the nodes asked about first of all.
     *
     * @throws ModelLimitException
     */
    private function firstRead(NodeInterface $node, int $flags, ?CharSet $then): ?CharSet
    {
        if ($node instanceof SequenceNode) {
            $states = [];
            foreach ($node->children as $index => $child) {
                $states[$index] = $flags;
                $flags = $this->atoms->flagsAfter($child, $flags);
            }

            for ($index = \count($node->children) - 1; $index >= 0; $index--) {
                $then = $this->firstRead($node->children[$index], $states[$index], $then);
            }

            return $then;
        }

        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            $first = CharSet::empty();
            foreach ($node instanceof AlternationNode ? $node->alternatives : [$node->yes, $node->no] as $branch) {
                $read = $this->firstRead($branch, $flags, $then);
                if (null === $read) {
                    return null;
                }

                $first = $first->union($read);
                $flags = $this->atoms->flagsAfter($branch, $flags);
            }

            return $first;
        }

        if ($node instanceof QuantifierNode) {
            $first = $this->firstRead($node->node, $flags, $then);
            if (0 !== ($node->bounds->min ?? 0)) {
                return $first;
            }

            return null === $first || null === $then ? null : $first->union($then);
        }

        if ($node instanceof GroupNode) {
            return $this->atoms->isBareOptionSetting($node) || AtomReader::isLookaround($node) ? $then : $this->firstRead($node->child, $this->atoms->innerFlags($node, $flags), $then);
        }

        if ($node instanceof SubroutineNode || $node instanceof BackrefNode) {
            return $this->firstReadAgain($node, $flags, $then);
        }

        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->atoms->unicode);

            return [] === $characters ? $then : (null === $characters ? null : $this->atoms->characterSet($characters[0], $flags));
        }

        if ($node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode || $node instanceof CommentNode || $node instanceof DefineNode) {
            return $then;
        }

        if ($node instanceof CharTypeNode && 'R' === $node->value) {
            return $this->atoms->newlines();
        }

        return $this->atoms->runSet($node, $flags);
    }

    /**
     * firstRead() of what a call runs or a reference reads, in either case
     * where the reference is under i. Null where that starts with a call or
     * a reference in turn.
     *
     * @throws ModelLimitException
     */
    private function firstReadAgain(BackrefNode|SubroutineNode $node, int $flags, ?CharSet $then): ?CharSet
    {
        if ($this->readingFirst) {
            return null;
        }

        $first = CharSet::empty();
        $this->readingFirst = true;

        try {
            foreach ($this->readAgainBy($node) as [$group, $options]) {
                $read = $this->firstRead($group, $node instanceof BackrefNode ? ($options | ($flags & AtomReader::CASELESS)) & ~AtomReader::RESTRICT : $options, $then);
                $first = null === $read ? null : $first?->union($read);
            }
        } finally {
            $this->readingFirst = false;
        }

        return $first?->isEmpty() ? null : $first;
    }

    /**
     * The options in force where the group at the offset stands, read from a
     * node around it.
     */
    private function optionsAt(int $offset, NodeInterface $node, int $flags): int
    {
        while ($offset !== $node->getStartPosition() || !$node instanceof GroupNode) {
            $flags = $node instanceof GroupNode ? $this->atoms->innerFlags($node, $flags) : $flags;
            foreach ($node->getChildren() as $child) {
                if ($offset < $child->getEndPosition() && $offset >= $child->getStartPosition()) {
                    $node = $child;

                    continue 2;
                }

                $flags = $this->atoms->flagsAfter($child, $flags);
            }

            break;
        }

        return $flags;
    }
}
