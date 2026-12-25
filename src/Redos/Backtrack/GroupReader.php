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
 * Each is read once for a node and the options in force, and the answer
 * kept, a null too: a pattern may ask for the same group as many times as
 * it has references, or groups around it. What is walked or copied is
 * charged to the budget, one step for a node, a character or a range.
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
     * @var array<int, array{int, list<string>}> the number of each group a
     *                                           reference reads and the lists
     *                                           of references that read it,
     *                                           by where the group starts
     */
    private readonly array $readAgain;

    /**
     * @var array<string, list<int>> where the references that read the same
     *                               groups start, in order (targetOf())
     */
    private readonly array $readers;

    /**
     * @var list<int> where the groups a reference reads start, in order
     */
    private readonly array $starts;

    /**
     * The groups of the pattern, read once a call or a reference needs them.
     */
    private ?GroupIndex $groups = null;

    /**
     * @var array<int, int>|null the options in force where each group of the
     *                           pattern stands, by object id, read once a
     *                           call or a reference needs them
     */
    private ?array $options = null;

    /**
     * @var array<string, list<Text>|null> the texts of each node that holds
     *                                     others (keyOf())
     */
    private array $texts = [];

    /**
     * @var array<string, array{CharSet|null, bool}> what each node that
     *                                               holds others starts with
     *                                               and whether it may match
     *                                               nothing (keyOf())
     */
    private array $firsts = [];

    /**
     * @var array<string, array{CharSet|null, bool}> the same for the groups
     *                                               a reference reads or a
     *                                               call runs, by target
     */
    private array $targets = [];

    /**
     * @var array<int, array<int, CharSet>> what each character reads, by
     *                                      options in force
     */
    private array $characters = [];

    /**
     * Whether what a call or a reference reads first is being read.
     */
    private bool $readingAgain = false;

    /**
     * @param list<BackrefNode>          $references       those the pattern holds
     * @param array<int, QuantifierNode> $possessedRepeats the repeats PCRE2 makes possessive, by object id
     * @param Budget|null                $budget           what the walk is charged to: nothing, when null
     */
    public function __construct(
        private readonly NodeInterface $pattern,
        private readonly AtomReader $atoms,
        array $references,
        private readonly array $possessedRepeats,
        private readonly ?Budget $budget = null,
    ) {
        $referenced = [];
        $readAgain = [];
        $readers = [];
        $numbers = [];
        foreach ($references as $reference) {
            $index = $this->groups ??= GroupIndex::of($pattern);
            $groups = $index->groupsReferencedBy($reference);
            $referenced[spl_object_id($reference)] = null;
            if ([] === $groups) {
                continue;
            }

            // The groups of a name or a number are looked at once, however
            // many references read them.
            $target = self::targetOf($reference, $groups[0], $index);
            if (!\array_key_exists($target, $numbers)) {
                $distinct = [];
                foreach ($groups as $group) {
                    $distinct[$index->numberOf($group) ?? 0] = true;
                }

                $numbers[$target] = 1 === \count($distinct) && !isset($distinct[0]) ? array_key_first($distinct) : null;
                if (null !== $numbers[$target]) {
                    foreach ($groups as $group) {
                        $readAgain[$group->getStartPosition()] ??= [$numbers[$target], []];
                        $readAgain[$group->getStartPosition()][1][] = $target;
                    }
                }
            }

            $referenced[spl_object_id($reference)] = $numbers[$target];
            $readers[$target][] = $reference->getStartPosition();
        }

        ksort($readAgain);
        foreach ($readers as $target => $positions) {
            sort($positions);
            $readers[$target] = $positions;
        }

        $this->referenced = $referenced;
        $this->readAgain = $readAgain;
        $this->readers = $readers;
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
     * @throws ModelLimitException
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
        for ($at = self::firstFrom($this->starts, $children[$index]->getStartPosition()); $at < $count && $this->starts[$at] < $end; $at++) {
            $this->budget?->step();
            [$number, $targets] = $this->readAgain[$this->starts[$at]];
            foreach ($targets as $target) {
                $reader = $this->readers[$target][self::firstFrom($this->readers[$target], $from)] ?? $to;
                if ($reader < $to) {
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
     * @throws ModelLimitException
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
            $groups[] = [$group->child, $this->optionsAt($group)];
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
        [$first, $empty] = $this->startOf($node, $flags);

        return $empty || null === $first || $first->isEmpty() ? null : $first;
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
        if (!$node instanceof SequenceNode && !$node instanceof AlternationNode && !$node instanceof GroupNode && !$node instanceof QuantifierNode) {
            return $this->textsOfItem($node, $flags);
        }

        // Asked for by each group around the node in turn.
        $key = self::keyOf($node, $flags);
        if (!\array_key_exists($key, $this->texts)) {
            $this->budget?->step();
            $this->texts[$key] = match (true) {
                $node instanceof SequenceNode => $this->textsInOrder($node, $flags),
                $node instanceof AlternationNode => $this->textsOfEach($node, $flags),
                $node instanceof GroupNode => $this->textsOfGroup($node, $flags),
                $node instanceof QuantifierNode => $this->textsOfRepeat($node, $flags),
            };
        }

        return $this->texts[$key];
    }

    /**
     * What the node is kept under, with the options in force. Its place is
     * part of it: a repeat the build writes for copies side by side does not
     * outlive it, and leaves its object id to another.
     */
    private static function keyOf(NodeInterface $node, int $flags): string
    {
        return spl_object_id($node).' '.$node->getStartPosition().' '.$node->getEndPosition().' '.$flags;
    }

    /**
     * What the groups the reference reads are kept under, the same for each
     * reference to them: every group of a number, or every group of a name,
     * which its first one tells.
     */
    private static function targetOf(BackrefNode $reference, GroupNode $first, GroupIndex $index): string
    {
        $named = str_starts_with($reference->ref, '\k') || 1 !== strspn($reference->ref, '\\+-0123456789', 0, 1);

        return $named ? 'name '.spl_object_id($first) : 'number '.($index->numberOf($first) ?? 0);
    }

    /**
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    private function textsInOrder(SequenceNode $node, int $flags): ?array
    {
        $nothing = [[[], []]];
        $texts = $nothing;
        foreach ($node->children as $child) {
            $then = $this->texts($child, $flags);
            if (null === $then) {
                return null;
            }

            if ($nothing === $texts) {
                // Nothing before it: its texts, not a copy of them.
                $texts = $then;
            } elseif (1 === \count($then)) {
                // One text is written at the end of each: joined to a copy,
                // a long run of characters would cost its square.
                [$rest, $after] = $then[0];
                $this->budget?->step(\count($texts) * (\count($rest) + \count($after)));
                foreach (array_keys($texts) as $way) {
                    array_push($texts[$way][0], ...$rest);
                    foreach ($after as $number => $read) {
                        $texts[$way][1][$number] = $read;
                    }
                }
            } else {
                $texts = $this->followedBy($texts, $then);
                if (null === $texts) {
                    return null;
                }
            }

            $flags = $this->atoms->flagsAfter($child, $flags);
        }

        return $texts;
    }

    /**
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    private function textsOfEach(AlternationNode $node, int $flags): ?array
    {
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
        $number = $this->readAgain[$node->getStartPosition()][0] ?? null;
        if (null === $texts || null === $number) {
            return $texts;
        }

        $read = [];
        foreach ($texts as [$text, $groups]) {
            $this->budget?->step(1 + \count($groups));
            $read[] = [$text, [$number => $text] + $groups];
        }

        return $read;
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
        for ($copy = $bounds->max; $copy > 0; $copy--) {
            $texts = null === $body ? null : $this->followedBy($body, $texts);
            if (null === $texts) {
                return null;
            }

            if ($copy > $bounds->min) {
                $texts = $this->atoms->isLazy($node, $flags) ? [[[], []], ...$texts] : [...$texts, [[], []]];
            }
        }

        return \count($texts) > self::MAX_TEXTS ? null : $texts;
    }

    /**
     * The texts of a node that holds no other: characters, or nothing.
     *
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    private function textsOfItem(NodeInterface $node, int $flags): ?array
    {
        if ($node instanceof CommentNode || $node instanceof DefineNode) {
            return [[[], []]];
        }

        if ($node instanceof LiteralNode) {
            $codePoints = Utf8::decode($node->value, $this->atoms->unicode) ?? throw ModelLimitException::outOfModel('A literal that is not UTF-8');
            $this->budget?->step(\count($codePoints));
            $text = [];
            foreach ($codePoints as $codePoint) {
                $text[] = $this->character($codePoint, $flags);
            }

            return [[$text, []]];
        }

        $this->budget?->step();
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

                $set = $this->character($codePoint, $flags);
                $texts[$set->key()] = [[$set], []];
            }
        }

        return array_values($texts);
    }

    /**
     * What a character written alone matches, asked once.
     *
     * @throws ModelLimitException
     */
    private function character(int $codePoint, int $flags): CharSet
    {
        return $this->characters[$flags][$codePoint] ??= $this->atoms->characterSet($codePoint, $flags);
    }

    /**
     * The index of the first of the positions, in order, at the one given or
     * past it.
     *
     * @param list<int> $positions
     */
    private static function firstFrom(array $positions, int $position): int
    {
        [$low, $high] = [0, \count($positions)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            [$low, $high] = $positions[$middle] < $position ? [$middle + 1, $high] : [$low, $middle];
        }

        return $low;
    }

    /**
     * Each of the first texts followed by each of the others.
     *
     * @param list<Text> $first
     * @param list<Text> $then
     *
     * @throws ModelLimitException
     *
     * @return list<Text>|null
     */
    private function followedBy(array $first, array $then): ?array
    {
        if (\count($first) * \count($then) > self::MAX_TEXTS) {
            return null;
        }

        $texts = [];
        foreach ($first as [$text, $read]) {
            foreach ($then as [$rest, $after]) {
                $this->budget?->step(\count($text) + \count($rest) + \count($read) + \count($after));
                $texts[] = [[...$text, ...$rest], $after + $read];
            }
        }

        return $texts;
    }

    /**
     * The characters one of which the node starts with, where it reads any,
     * null where they are not known, and whether it may read nothing. The
     * bytes CharSetAnalyzer::firstChars() gives are not enough: it reads
     * neither a call nor a reference, the nodes asked about first of all.
     *
     * @throws ModelLimitException
     *
     * @return array{CharSet|null, bool}
     */
    private function startOf(NodeInterface $node, int $flags): array
    {
        if ($node instanceof SubroutineNode || $node instanceof BackrefNode) {
            return $this->startOfTarget($node, $flags);
        }

        if (!$node instanceof SequenceNode && !$node instanceof AlternationNode && !$node instanceof ConditionalNode && !$node instanceof QuantifierNode && !$node instanceof GroupNode) {
            $this->budget?->step();

            return $this->startOfItem($node, $flags);
        }

        $key = self::keyOf($node, $flags).($this->readingAgain ? ' again' : '');
        if (!isset($this->firsts[$key])) {
            $this->budget?->step();
            $this->firsts[$key] = match (true) {
                $node instanceof SequenceNode => $this->startInOrder($node, $flags),
                $node instanceof AlternationNode => $this->startOfEach($node->alternatives, $flags),
                $node instanceof ConditionalNode => $this->startOfEach([$node->yes, $node->no], $flags),
                $node instanceof QuantifierNode => $this->startOfRepeat($node, $flags),
                $node instanceof GroupNode => $this->atoms->isBareOptionSetting($node) || AtomReader::isLookaround($node)
                    ? [CharSet::empty(), true]
                    : $this->startOf($node->child, $this->atoms->innerFlags($node, $flags)),
            };
        }

        return $this->firsts[$key];
    }

    /**
     * What a sequence starts with, read no further than the first item that
     * always reads a character.
     *
     * @throws ModelLimitException
     *
     * @return array{CharSet|null, bool}
     */
    private function startInOrder(SequenceNode $node, int $flags): array
    {
        $sets = [];
        foreach ($node->children as $child) {
            [$set, $empty] = $this->startOf($child, $flags);
            if (null === $set) {
                return [null, true];
            }

            $sets[] = $set;
            if (!$empty) {
                return [$this->union($sets), false];
            }

            $flags = $this->atoms->flagsAfter($child, $flags);
        }

        return [$this->union($sets), true];
    }

    /**
     * What any of the branches starts with: an option set in one holds in
     * the ones after it.
     *
     * @param array<NodeInterface> $branches
     *
     * @throws ModelLimitException
     *
     * @return array{CharSet|null, bool}
     */
    private function startOfEach(array $branches, int $flags): array
    {
        $sets = [];
        $empty = false;
        foreach ($branches as $branch) {
            [$set, $nothing] = $this->startOf($branch, $flags);
            if (null === $set) {
                return [null, true];
            }

            $sets[] = $set;
            $empty = $empty || $nothing;
            $flags = $this->atoms->flagsAfter($branch, $flags);
        }

        return [$this->union($sets), $empty];
    }

    /**
     * @throws ModelLimitException
     *
     * @return array{CharSet|null, bool}
     */
    private function startOfRepeat(QuantifierNode $node, int $flags): array
    {
        if (0 === ($node->bounds->max ?? 1)) {
            return [CharSet::empty(), true];
        }

        [$set, $empty] = $this->startOf($node->node, $flags);

        return [$set, $empty || 0 === ($node->bounds->min ?? 0)];
    }

    /**
     * startOf() of a node that holds no other.
     *
     * @throws ModelLimitException
     *
     * @return array{CharSet|null, bool}
     */
    private function startOfItem(NodeInterface $node, int $flags): array
    {
        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->atoms->unicode);

            return [] === $characters ? [CharSet::empty(), true] : (null === $characters ? [null, true] : [$this->character($characters[0], $flags), false]);
        }

        if ($node instanceof AnchorNode || $node instanceof AssertionNode || $node instanceof KeepNode || $node instanceof CommentNode || $node instanceof DefineNode) {
            return [CharSet::empty(), true];
        }

        $set = $node instanceof CharTypeNode && 'R' === $node->value ? $this->atoms->newlines() : $this->atoms->runSet($node, $flags);

        return [$set, null === $set];
    }

    /**
     * startOf() of what a call runs or a reference reads, in either case
     * where the reference is under i: the same for each reference to a
     * group, and read once. Not known where that starts with a call or a
     * reference in turn.
     *
     * @throws ModelLimitException
     *
     * @return array{CharSet|null, bool}
     */
    private function startOfTarget(BackrefNode|SubroutineNode $node, int $flags): array
    {
        $this->budget?->step();
        if ($this->readingAgain) {
            return [null, true];
        }

        $index = $this->groups ??= GroupIndex::of($this->pattern);
        if ($node instanceof SubroutineNode) {
            $called = $index->groupsCalledBy($node);
            $key = 'call '.([] === $called ? 'whole' : spl_object_id($called[0]));
            if ([] === $called && !$node->callsWholePattern()) {
                return [null, true];
            }
        } else {
            $read = $index->groupsReferencedBy($node);
            if ([] === $read) {
                return [null, true];
            }

            $key = self::targetOf($node, $read[0], $index).' '.($flags & AtomReader::CASELESS);
        }

        if (isset($this->targets[$key])) {
            return $this->targets[$key];
        }

        $sets = [];
        $empty = false;
        $this->readingAgain = true;

        try {
            foreach ($this->readAgainBy($node) as [$group, $options]) {
                [$set, $nothing] = $this->startOf($group, $node instanceof BackrefNode ? ($options | ($flags & AtomReader::CASELESS)) & ~AtomReader::RESTRICT : $options);
                if (null === $set) {
                    return $this->targets[$key] = [null, true];
                }

                $sets[] = $set;
                $empty = $empty || $nothing;
            }
        } finally {
            $this->readingAgain = false;
        }

        return $this->targets[$key] = [$this->union($sets), $empty];
    }

    /**
     * The characters of every set, joined in one pass: one after the other,
     * a thousand of them would cost their square.
     *
     * @param list<CharSet> $sets
     *
     * @throws ModelLimitException
     */
    private function union(array $sets): CharSet
    {
        if (1 === \count($sets)) {
            return $sets[0];
        }

        $ranges = [];
        foreach ($sets as $set) {
            $this->budget?->step(\count($set->ranges));
            array_push($ranges, ...$set->ranges);
        }

        return CharSet::fromRanges($ranges);
    }

    /**
     * The options in force where the group stands, those of every group
     * read in one walk of the pattern.
     *
     * @throws ModelLimitException
     */
    private function optionsAt(GroupNode $group): int
    {
        if (null === $this->options) {
            $this->options = [];
            $this->readOptions($this->pattern, $this->atoms->startFlags);
        }

        return $this->options[spl_object_id($group)] ?? $this->atoms->startFlags;
    }

    /**
     * @throws ModelLimitException
     */
    private function readOptions(NodeInterface $node, int $flags): void
    {
        $this->budget?->step();
        if ($node instanceof GroupNode) {
            $this->options[spl_object_id($node)] = $flags;
            $flags = $this->atoms->innerFlags($node, $flags);
        }

        // A class holds no group.
        if (AtomReader::isCharacter($node)) {
            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->readOptions($child, $flags);
            $flags = $this->atoms->flagsAfter($child, $flags);
        }
    }
}
