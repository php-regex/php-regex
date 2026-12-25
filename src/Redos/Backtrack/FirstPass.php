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

use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SubroutineNode;

/**
 * The first way an attempt goes through a text, before it comes back to try
 * another, read from the pattern alone.
 *
 * What the engine keeps to come back to grows on that way, for each round of
 * a loop that goes round a group, until it may have no room for it: the
 * attempt is then stopped before the cost shows. An attempt given as many
 * steps as that way takes, and still going, has the room it needs, unless
 * the ways it tries next go round such a loop many more times.
 *
 * PCRE2 takes a step for a round of a loop, for a branch, and to get into a
 * group and out of it.
 *
 * @phpstan-type Way array{once: float, each: float, keptOnce: float, keptEach: float, back: float, fails: bool, runs: bool, whole: bool, gone: bool}
 * @phpstan-type Facts array{keeps: bool, chained: bool, nested: bool}
 *
 * @internal
 */
final class FirstPass
{
    /**
     * What a run gives back at most without a loop that follows it going
     * round many more times.
     */
    private const FEW = 32.0;

    /**
     * What read() tells of a node that takes no step.
     */
    private const NOTHING = ['once' => 0.0, 'each' => 0.0, 'keptOnce' => 0.0, 'keptEach' => 0.0, 'back' => 0.0, 'fails' => false, 'runs' => false, 'whole' => false, 'gone' => false];

    /**
     * @param bool  $keepsRounds whether the engine may keep something for each round of a loop: one
     *                           round a group, a reference, a call, or an item it reads as one, "\R"
     *                           and "\X"
     * @param float $once        the steps taken once, at most
     * @param float $each        the steps taken for each character, at most; infinite where a round of a
     *                           loop may go over a run again
     * @param float $keptOnce    the steps taken once that are kept to come back to, at most
     * @param float $keptEach    those taken for each character
     * @param bool  $isChained   whether such a loop follows a run that may be given back: each way tried
     *                           next may go round it once more
     * @param bool  $isNested    whether a round of such a loop may read fewer characters another way,
     *                           and leave them to more rounds
     */
    public function __construct(
        public readonly bool $keepsRounds = true,
        private readonly float $once = 0.0,
        private readonly float $each = \INF,
        private readonly float $keptOnce = 0.0,
        private readonly float $keptEach = \INF,
        private readonly bool $isChained = true,
        private readonly bool $isNested = true,
    ) {}

    public static function of(RegexNode $regex): self
    {
        $facts = ['keeps' => false, 'chained' => false, 'nested' => false];
        $way = self::read($regex->pattern, 0.0, new LengthRangeCalculator($regex->isUnicode()), $facts);

        return new self($facts['keeps'], $way['once'], $way['each'], $way['keptOnce'], $way['keptEach'], $facts['chained'], $facts['nested']);
    }

    /**
     * The most steps of the way through so many characters.
     */
    public function steps(int $characters): float
    {
        return $this->once + $this->each * max(1, $characters);
    }

    /**
     * The most steps any way through so many characters keeps at once.
     */
    public function kept(int $characters): float
    {
        return $this->keptOnce + $this->keptEach * max(1, $characters);
    }

    /**
     * Whether a round of a loop may go over a run again, which the JIT
     * counts no step for.
     */
    public function goesOverRuns(): bool
    {
        return \INF === $this->each;
    }

    /**
     * Whether the ways tried next may go round a loop many more times than
     * the first one: not where the steps are multiplied with each character,
     * for the attempt then stays at the end of the text, as long as nothing
     * before the loop is given back.
     */
    public function deepens(bool $doubles): bool
    {
        return $this->isChained || ($this->isNested && !$doubles);
    }

    /**
     * The steps the node takes, how many characters the engine may give back
     * in it, whether it may fail after a run it read, whether it holds a
     * loop without a bound, whether a loop around it would go over a run
     * again, and whether it reads one it gives nothing back of.
     *
     * @param float $given how many characters what stands before the node may give back
     * @param Facts $facts
     *
     * @param-out Facts $facts
     *
     * @return Way
     */
    private static function read(NodeInterface $node, float $given, LengthRangeCalculator $lengths, array &$facts): array
    {
        $way = self::NOTHING;
        if ($node instanceof CharClassNode || $node instanceof ExtendedCharClassNode || $node instanceof DefineNode) {
            return $way;
        }

        if ($node instanceof SubroutineNode) {
            $facts['keeps'] = $facts['chained'] = true;

            return ['each' => \INF, 'keptEach' => \INF, 'back' => \INF, 'fails' => true, 'runs' => true, 'whole' => true] + $way;
        }

        if ($node instanceof BackrefNode || self::isSequenceType($node)) {
            return ['back' => \INF] + $way;
        }

        if ($node instanceof QuantifierNode) {
            return self::readRepeat($node, $given, $lengths, $facts);
        }

        $isBranched = $node instanceof AlternationNode || $node instanceof ConditionalNode;
        foreach ($node->getChildren() as $child) {
            $read = self::read($child, $isBranched ? $given : $given + $way['back'], $lengths, $facts);
            $way['once'] += $read['once'] + ($isBranched ? 1.0 : 0.0);
            $way['each'] += $read['each'];
            $way['keptOnce'] = $isBranched ? max($way['keptOnce'], 1.0 + $read['keptOnce']) : $way['keptOnce'] + $read['keptOnce'];
            $way['keptEach'] = max($way['keptEach'], $read['keptEach']);
            if (!$isBranched && !$way['fails'] && !self::isOptional($child) && ($way['gone'] || $way['back'] > self::FEW)) {
                $way['fails'] = true;
                $way['each'] += 1.0;
            }

            // A branch that fails after a run leaves it to the next one, and
            // to the next round.
            $way['whole'] = $way['whole'] || $read['whole'] || ($isBranched && $read['fails']);
            $way['fails'] = $way['fails'] || $read['fails'];
            $way['back'] += $read['back'];
            $way['runs'] = $way['runs'] || $read['runs'];
            $way['gone'] = $way['gone'] || $read['gone'];
        }

        if ($isBranched) {
            $way['back'] = max($way['back'], self::spread($node, $lengths));
        }

        if ($node instanceof GroupNode || $node instanceof ScriptRunNode) {
            $way['once'] += 2.0;
            $way['keptOnce'] += 2.0;
            $looks = $node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
            if ($looks || ($node instanceof ScriptRunNode ? $node->isAtomic : GroupType::Atomic === $node->type)) {
                $way['back'] = 0.0;
                $way['gone'] = $way['runs'];
                $way['whole'] = $way['whole'] || ($looks && $way['runs']);
            }
        }

        return $way;
    }

    /**
     * @param Facts $facts
     *
     * @param-out Facts $facts
     *
     * @return Way
     */
    private static function readRepeat(QuantifierNode $node, float $given, LengthRangeCalculator $lengths, array &$facts): array
    {
        $min = $node->bounds->min ?? 0;
        $max = $node->bounds?->max;
        $item = $node->node;
        $before = $facts['keeps'];
        $facts['keeps'] = false;
        $way = self::read($item, $given, $lengths, $facts);
        $isGroup = $item instanceof GroupNode || $item instanceof BackrefNode || $item instanceof ScriptRunNode || self::isSequenceType($item);
        if (1 !== $max && $isGroup) {
            // A round may give back what a loop in the next one reads.
            $facts['chained'] = $facts['chained'] || ($facts['keeps'] && $way['back'] > self::FEW);
            if (null === $max || $max - $min > self::FEW) {
                $facts['chained'] = $facts['chained'] || $given > self::FEW;
                $facts['nested'] = $facts['nested'] || $way['back'] > 0.0;
            }

            $facts['keeps'] = true;
        }

        $facts['keeps'] = $facts['keeps'] || $before;
        $way['runs'] = $way['runs'] || null === $max;
        if (!$isGroup) {
            // A run of single characters is read in a step, or in one for
            // each where the repeat is lazy.
            $way['each'] = QuantifierType::Lazy === $node->type ? 1.0 : 0.0;
        } elseif (null === $max) {
            $least = max(1, $item->accept($lengths)[0]);
            $way['each'] = $way['whole'] ? \INF : $way['each'] + ($way['once'] + 2.0) / $least;
            $way['keptEach'] += ($way['keptOnce'] + 2.0) / $least;
        } else {
            $way['each'] = $max > 1 && $way['whole'] ? \INF : $way['each'];
        }

        $rounds = $isGroup ? $max ?? $min : 1;
        $way['once'] = $rounds * ($way['once'] + 2.0) + 2.0;
        $way['keptOnce'] = $rounds * ($way['keptOnce'] + 2.0) + 2.0;
        if (QuantifierType::Possessive === $node->type) {
            $way['back'] = 0.0;
            $way['gone'] = $way['runs'];
        } else {
            $way['back'] = $min === $max ? (0 === $max ? 0.0 : $max * $way['back']) : max($way['back'], self::spread($node, $lengths));
        }

        return $way;
    }

    /**
     * Whether the node never fails where it stands.
     */
    private static function isOptional(NodeInterface $node): bool
    {
        return $node instanceof CommentNode || $node instanceof KeepNode || ($node instanceof QuantifierNode && 0 === ($node->bounds->min ?? 0));
    }

    /**
     * Whether the engine reads the item as one, of a character or more.
     */
    private static function isSequenceType(NodeInterface $node): bool
    {
        return $node instanceof CharTypeNode && \in_array($node->value, ['R', 'X'], true);
    }

    /**
     * How many characters more the longest text the node reads holds than
     * the shortest one.
     */
    private static function spread(NodeInterface $node, LengthRangeCalculator $lengths): float
    {
        [$least, $most] = $node->accept($lengths);

        return null === $most ? \INF : (float) ($most - $least);
    }
}
