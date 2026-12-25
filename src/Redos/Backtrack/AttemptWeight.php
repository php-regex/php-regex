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
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Redos\ConfirmationOptions;

/**
 * What a step of the engine and a call to it cost for one pattern, read from
 * the pattern alone: the match limit counts neither.
 *
 * PCRE2 counts a step where it saves a frame to come back to, at an
 * alternative, a round of a loop, a capturing group. Between two of them it
 * walks items that count for nothing, "(?:)", "\B", "\1" of an empty group,
 * each item of a class, and at each it copies the captures the frame holds:
 * a thousand empty groups make a step fifty times as long. A run that a
 * possessive repeat or a lookahead reads is one step too, whatever its
 * length. Each call hashes the pattern, reads its options and copies its
 * captures out.
 *
 * The lengths below are those of PCRE2 10.39 to 10.50 in the interpreter, in
 * nanoseconds, where a step that reads one character lasts 16: the analysis
 * counts with them, and never looks at a clock.
 *
 * @internal
 */
final class AttemptWeight
{
    /**
     * What a step may walk before it counts for one more; what a character
     * takes in a reference, compared at once, and in a run PCRE2 may have
     * made possessive by itself, which few steps read whole.
     */
    private const WALK = 32.0;

    private const COMPARED = self::WALK / 1_024;

    private const RUN = self::WALK / 128;

    /**
     * What a frame takes to copy, for each capture it holds: 3.4 ns in the
     * PHP of the official Docker images (PCRE2 10.39 to 10.44), where
     * another build takes a tenth of that.
     */
    private const COPY = 3.0;

    /**
     * What the items take: a character, a group entered or left, a
     * reference, each other group its name may stand for, and each item of
     * a class the engine compares one by one.
     */
    private const CHARACTER = 2.0;

    private const GROUP = 3.0;

    private const REFERENCE = 4.0;

    private const NAMESAKE = 0.4;

    private const CLASS_ITEM = 0.9;

    /**
     * What a character takes in a run one step reads, about twice what it
     * was measured at, since a walk counts for one more step where it lasts
     * two: a literal; a byte the engine looks up in a table; any other atom,
     * the dot, a property, whatever reads UTF-8; and one of a reference
     * without its case, of "\X", of a script run.
     */
    private const LITERAL_RUN = 1.0;

    private const TABLED_RUN = 1.2;

    private const ATOM_RUN = 3.0;

    /**
     * The most characters of a repeat whose run is walked through like
     * items: past them the subject bounds what it reads.
     */
    private const SHORT_RUN = 128;

    /**
     * What one question may take at most, in steps of the analysis, where
     * fewer steps of the engine answer it as well (affordable()).
     */
    private const AFFORDED = 40_000;

    /**
     * How much of a pattern, how many of its captures and how much of a
     * subject a call reads in the time of a step of the analysis.
     */
    private const CALL_PATTERN = 64;

    private const CALL_CAPTURES = 8;

    private const CALL_SUBJECT = 2_048;

    /**
     * The bytes of a frame, without its captures and for each. The frames of
     * one run take together, at most, what as many as PHP allows by default
     * take without captures, 14 MB: PCRE2 doubles the block that holds them,
     * up to three times that while it copies it.
     */
    private const FRAME = 144;

    private const FRAME_CAPTURE = 16;

    private const FRAMES = WitnessCheck::RECURSION_LIMIT * self::FRAME;

    /**
     * Past these a weight says "too long" as well as it could: no budget
     * holds it.
     */
    private const MOST = 1.0e9;

    private const MOST_TIMES = 10_000.0;

    /**
     * @param int   $captures     how many groups a frame holds the place of
     * @param float $walk         the longest walk between two steps
     * @param float $lookedAt     what a character takes in a run a lookaround or an atomic group reads
     *                            at once, where the attempt gets there more than once
     * @param float $possessed    the same, for a possessive repeat
     * @param float $compared     the same, for what the engine reads at once however it is written: a
     *                            reference, "\X", a script run
     * @param int   $patternBytes the length of the pattern
     * @param int   $reach        the most characters the counts of the pattern name, a loop read once
     *                            and a call as the group it names: "(?=.{1,2048}$)" reaches 2,048
     * @param bool  $unicode      whether a character is more than a byte
     */
    public function __construct(
        private readonly int $captures = 0,
        private readonly float $walk = 0.0,
        private readonly float $lookedAt = 0.0,
        private readonly float $possessed = 0.0,
        private readonly float $compared = 0.0,
        private readonly int $patternBytes = 0,
        public readonly int $reach = 0,
        public readonly bool $unicode = false,
    ) {}

    /**
     * @param string $pattern the pattern as the engine is given it, delimiters included
     */
    public static function of(RegexNode $regex, string $pattern): self
    {
        $facts = ['captures' => 0, 'longest' => 0.0, 'lookedAt' => 0.0, 'possessed' => 0.0, 'compared' => 0.0, 'called' => false, 'tabled' => !$regex->isUnicode() && !str_contains($pattern, '(*UCP)'), 'groups' => GroupIndex::of($regex->pattern)];
        $caseless = str_contains($regex->flags, 'i') || self::ignoresCase($regex->pattern);
        [$head, $tail] = self::walk($regex->pattern, $caseless, false, false, $facts);
        // A call walks into a group written elsewhere, whose own walk is
        // among those read.
        $walk = max($facts['longest'], $head, $tail) * ($facts['called'] ? 2.0 : 1.0);
        $read = [];
        [$reach, $references, $group] = self::reach($regex->pattern, $facts['groups'], $read);

        return new self(
            $facts['captures'],
            min(self::MOST, $walk + self::COPY * $facts['captures']),
            $facts['lookedAt'],
            $facts['possessed'],
            $facts['compared'],
            \strlen($pattern),
            (int) min(self::MOST, $reach + $references * $group),
            $regex->isUnicode(),
        );
    }

    /**
     * How many times as long as one that reads a character a step of the
     * attempt may last, on a subject of so many bytes.
     *
     * @param bool $possesses whether a repeat may run possessive, in the pattern as PHP runs it: not
     *                        in one where each read is counted
     * @param bool $looks     whether a lookaround may read a run at once: not where each read is
     *                        counted
     */
    public function times(int $bytes, bool $possesses = true, bool $looks = true): int
    {
        $read = max($this->compared, $possesses ? $this->possessed : 0.0, $looks ? $this->lookedAt : 0.0);

        return 1 + (int) min(self::MOST_TIMES, floor($this->walk / self::WALK) + floor($bytes * $read / self::WALK));
    }

    /**
     * The match limit to ask an attempt on so many bytes under: the one
     * given, or a lower one where each step may last so long that a
     * question would take most of what the analysis asks the engine.
     */
    public function affordable(int $limit, int $bytes): int
    {
        return min($limit, intdiv(self::AFFORDED * Budget::ENGINE_STEPS, $this->times($bytes)));
    }

    /**
     * What a call costs besides its steps, in steps of the analysis, on a
     * subject of so many bytes.
     */
    public function call(int $bytes): int
    {
        return intdiv($this->patternBytes, self::CALL_PATTERN) + intdiv($this->captures, self::CALL_CAPTURES) + intdiv($bytes, self::CALL_SUBJECT);
    }

    /**
     * The recursion limit an attempt runs under: the one PHP sets by
     * default, or as many frames as may be held at once, where each holds
     * many captures. PCRE2 counts how deep an attempt goes, so the same
     * one stops at the same place on every machine; what it cost past it is
     * not known.
     */
    public function recursionLimit(int $most = WitnessCheck::RECURSION_LIMIT): int
    {
        return max(1, min($most, intdiv(self::FRAMES, self::FRAME + self::FRAME_CAPTURE * $this->captures)));
    }

    /**
     * The options of a replay, whose recursion limit leaves its frames the
     * memory of those of an attempt of the proof: 10,000 of a pattern with a
     * thousand groups take 160 MB. The same options where theirs does.
     */
    public function replayed(ConfirmationOptions $options): ConfirmationOptions
    {
        $limit = $this->recursionLimit($options->recursionLimit);

        return $limit === $options->recursionLimit ? $options : new ConfirmationOptions(
            $options->minInputLength,
            $options->maxInputLength,
            $options->steps,
            $options->iterations,
            $options->timeoutMs,
            $options->backtrackLimit,
            $limit,
            $options->previewLength,
        );
    }

    /**
     * Whether an option set inside the pattern has an item read either case.
     */
    private static function ignoresCase(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && str_contains((string) $node->flags, 'i')) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::ignoresCase($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the walk through the node takes, up to its first step and from
     * its last one, the same where it makes none, and whether it makes one;
     * the longest between two steps inside it is noted.
     *
     * @param bool                                                                                                                                     $repeated whether the attempt may get to the node more than once
     * @param bool                                                                                                                                     $kept     whether a run read there is read at once, nothing given back
     * @param array{captures: int, longest: float, lookedAt: float, possessed: float, compared: float, called: bool, tabled: bool, groups: GroupIndex} $facts
     *
     * @param-out array{captures: int, longest: float, lookedAt: float, possessed: float, compared: float, called: bool, tabled: bool, groups: GroupIndex} $facts
     *
     * @return array{float, float, bool}
     */
    private static function walk(NodeInterface $node, bool $caseless, bool $repeated, bool $kept, array &$facts): array
    {
        if ($node instanceof SequenceNode) {
            $walked = [0.0, 0.0, false];
            foreach ($node->children as $child) {
                $walked = self::then($walked, self::walk($child, $caseless, $repeated, $kept, $facts), $facts);
                $repeated = $repeated || self::comesBack($child);
            }

            return $walked;
        }

        if ($node instanceof AlternationNode) {
            $tail = 0.0;
            foreach ($node->alternatives as $branch) {
                [$head, $left] = self::walk($branch, $caseless, $repeated, $kept, $facts);
                $facts['longest'] = max($facts['longest'], self::GROUP + $head);
                $tail = max($tail, self::GROUP + $left);
            }

            return [self::GROUP, $tail, true];
        }

        if ($node instanceof QuantifierNode) {
            return self::walkRepeat($node, $caseless, $repeated, $kept, $facts);
        }

        if ($node instanceof GroupNode) {
            $looks = !\in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::BranchReset, GroupType::InlineFlags], true);
            // One the attempt enters once reads at most one run it gives
            // nothing of back.
            [$head, $tail, $steps] = self::walk($node->child, $caseless, $repeated, $kept || ($looks && $repeated), $facts);
            if (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
                $facts['captures']++;
                $facts['longest'] = max($facts['longest'], self::GROUP + $head);

                return [self::GROUP, self::GROUP + $tail, true];
            }

            if ($looks) {
                $facts['longest'] = max($facts['longest'], self::GROUP + $head, $tail);

                return [self::GROUP, self::GROUP, true];
            }

            return [self::GROUP + $head, self::GROUP + $tail, $steps];
        }

        if ($node instanceof ConditionalNode) {
            $walked = self::walk($node->condition, $caseless, $repeated, $kept, $facts);
            [$head, $tail, $steps] = self::walk($node->yes, $caseless, $repeated, $kept, $facts);
            [$otherHead, $otherTail, $otherSteps] = self::walk($node->no, $caseless, $repeated, $kept, $facts);
            $facts['longest'] = max($facts['longest'], $head, $tail, $otherHead, $otherTail);

            return self::then($walked, [self::GROUP + max($head, $otherHead), self::GROUP + max($tail, $otherTail), $steps && $otherSteps], $facts);
        }

        if ($node instanceof ScriptRunNode && null !== $node->content) {
            [$head, $tail] = self::walk($node->content, $caseless, $repeated, $kept || $node->isAtomic, $facts);
            $facts['longest'] = max($facts['longest'], self::GROUP + $head, $tail);
            $facts['compared'] = max($facts['compared'], self::ATOM_RUN);

            return [self::GROUP, self::GROUP, true];
        }

        if ($node instanceof DefineNode) {
            self::walk($node->content, $caseless, true, $kept, $facts);

            return [self::GROUP, self::GROUP, false];
        }

        if ($node instanceof SubroutineNode) {
            $facts['called'] = true;

            return [self::GROUP, self::GROUP, true];
        }

        if ($node instanceof BackrefNode && $caseless && $repeated) {
            $facts['compared'] = max($facts['compared'], self::ATOM_RUN);
        } elseif ($node instanceof BackrefNode) {
            $facts['compared'] = max($facts['compared'], self::COMPARED);
        } elseif ($node instanceof CharTypeNode && 'X' === $node->value) {
            $facts['compared'] = max($facts['compared'], self::LITERAL_RUN);
        }

        $cost = self::item($node, $caseless);
        if ($node instanceof BackrefNode) {
            $cost = min(self::MOST, $cost + self::NAMESAKE * self::namesakes($facts['groups']->groupsReferencedBy($node), $facts['groups']));
        }

        return [$cost, $cost, false];
    }

    /**
     * The walk through a repeat: its least rounds, which no step parts, then
     * a step for each other of a group. One of a single character reads its
     * run at once, and gives it back a step at a time where it may.
     *
     * @param array{captures: int, longest: float, lookedAt: float, possessed: float, compared: float, called: bool, tabled: bool, groups: GroupIndex} $facts
     *
     * @param-out array{captures: int, longest: float, lookedAt: float, possessed: float, compared: float, called: bool, tabled: bool, groups: GroupIndex} $facts
     *
     * @return array{float, float, bool}
     */
    private static function walkRepeat(QuantifierNode $node, bool $caseless, bool $repeated, bool $kept, array &$facts): array
    {
        $least = $node->bounds->min ?? 0;
        $most = $node->bounds?->max;
        $atom = $node->node;
        $isPossessive = QuantifierType::Possessive === $node->type;
        if (self::isSingle($atom)) {
            [$item] = self::walk($atom, $caseless, $repeated, $kept, $facts);
            $isShort = null !== $most && $most <= self::SHORT_RUN;
            if ($repeated && $most !== $least && !$isShort) {
                $run = match (true) {
                    $atom instanceof LiteralNode => self::LITERAL_RUN,
                    $facts['tabled'] && self::isTabled($atom) => self::TABLED_RUN,
                    default => self::ATOM_RUN + max(0.0, $item - self::CHARACTER),
                };
                $facts['lookedAt'] = $kept ? max($facts['lookedAt'], $run) : $facts['lookedAt'];
                $facts['possessed'] = max($facts['possessed'], $isPossessive || $kept ? $run : self::RUN);
            }

            // One that may read nothing still compares a character with each
            // item of its class to know it.
            $read = $isShort && ($isPossessive || $kept) ? $most : $least;
            $cost = min(self::MOST, self::GROUP + (0 === $read && 0 !== $most ? max(0.0, $item - self::CHARACTER) : $read * $item));

            return [$cost, $cost, false];
        }

        $again = $repeated || $most !== $least || $least > 1;
        [$head, $tail, $steps] = self::walk($atom, $caseless, $again, $kept || $isPossessive, $facts);
        $facts['longest'] = max($facts['longest'], $tail + $head);
        $walked = match (true) {
            0 === $least => [0.0, 0.0, false],
            $steps => [$head, $tail, true],
            default => [min(self::MOST, $least * $head), min(self::MOST, $least * $tail), false],
        };
        if ($most !== $least) {
            $walked = self::then($walked, [self::GROUP, self::GROUP + $tail, true], $facts);
        }

        return $isPossessive ? self::then($walked, [self::GROUP, self::GROUP, true], $facts) : $walked;
    }

    /**
     * @param array{float, float, bool}                                                                                                                $first
     * @param array{float, float, bool}                                                                                                                $next
     * @param array{captures: int, longest: float, lookedAt: float, possessed: float, compared: float, called: bool, tabled: bool, groups: GroupIndex} $facts
     *
     * @param-out array{captures: int, longest: float, lookedAt: float, possessed: float, compared: float, called: bool, tabled: bool, groups: GroupIndex} $facts
     *
     * @return array{float, float, bool}
     */
    private static function then(array $first, array $next, array &$facts): array
    {
        $between = min(self::MOST, $first[1] + $next[0]);
        $facts['longest'] = max($facts['longest'], $between);

        return [$first[2] ? $first[0] : $between, $next[2] ? $next[1] : $between, $first[2] || $next[2]];
    }

    /**
     * Whether the engine may try the item more than one way, and so get
     * again to what follows it: nothing goes back into a lookaround or an
     * atomic group.
     */
    private static function comesBack(NodeInterface $node): bool
    {
        if ($node instanceof QuantifierNode) {
            $bounds = $node->bounds;

            return (QuantifierType::Possessive !== $node->type && (null === $bounds || $bounds->min !== $bounds->max)) || self::comesBack($node->node);
        }

        if ($node instanceof GroupNode && !\in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::BranchReset, GroupType::InlineFlags], true)) {
            return false;
        }

        if ($node instanceof AlternationNode || $node instanceof SubroutineNode || $node instanceof ConditionalNode) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::comesBack($child)) {
                return true;
            }
        }

        return false;
    }

    private static function isSingle(NodeInterface $node): bool
    {
        return ($node instanceof LiteralNode && \strlen($node->value) < 5) || $node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof DotNode
            || $node instanceof CharTypeNode || $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode || $node instanceof UnicodePropNode || $node instanceof BackrefNode;
    }

    /**
     * Whether the engine looks a byte up in a table for the atom, where
     * neither u nor "(*UCP)" is set: a type, or a class without a property.
     */
    private static function isTabled(NodeInterface $node): bool
    {
        if ($node instanceof CharClassNode) {
            return !self::holdsProperty($node->expression);
        }

        return $node instanceof CharTypeNode && !\in_array($node->value, ['R', 'X'], true);
    }

    private static function holdsProperty(NodeInterface $node): bool
    {
        if ($node instanceof UnicodePropNode) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsProperty($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an item that makes no step takes.
     */
    private static function item(NodeInterface $node, bool $caseless): float
    {
        return match (true) {
            $node instanceof CommentNode => 0.0,
            $node instanceof LiteralNode => 1.0 + \strlen($node->value) / ($caseless ? 1 : 4),
            $node instanceof BackrefNode => self::REFERENCE,
            $node instanceof CharClassNode => self::CHARACTER + self::CLASS_ITEM * self::classItems($node->expression, $caseless),
            $node instanceof ExtendedCharClassNode => self::CHARACTER + 2 * self::CLASS_ITEM * self::classItems($node->expression, $caseless),
            default => self::CHARACTER,
        };
    }

    /**
     * How many items of a class the engine may compare one by one: its
     * properties, and the characters past the 256 its table holds, which
     * have other cases beside them without case.
     */
    private static function classItems(NodeInterface $node, bool $caseless): int
    {
        if ($node instanceof UnicodePropNode || $node instanceof CharTypeNode) {
            return 1;
        }

        if ($node instanceof RangeNode) {
            return self::classItems($node->end, $caseless);
        }

        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return $node->codePoint > 0x7F ? ($caseless ? 4 : 1) : 0;
        }

        if ($node instanceof LiteralNode) {
            return '' !== $node->value && \ord($node->value[0]) > 0x7F ? ($caseless ? 4 : 1) : 0;
        }

        $items = $node instanceof ClassSetOperationNode ? 1 : 0;
        foreach ($node->getChildren() as $child) {
            $items += self::classItems($child, $caseless);
        }

        return $items;
    }

    /**
     * How many groups a reference looks at besides the first one: those that
     * bear its name, tried in turn until one is set. A number stands for one
     * place, whichever branch of a branch reset fills it.
     *
     * @param list<GroupNode> $groups the groups it may stand for
     */
    private static function namesakes(array $groups, GroupIndex $index): int
    {
        $last = \count($groups) - 1;

        return $last < 1 || $index->numberOf($groups[0]) === $index->numberOf($groups[$last]) ? 0 : $last;
    }

    /**
     * The most characters the counts of the node name, a loop read once, a
     * call or a reference as the group it names; how many of those stand
     * there besides inside the group they name, or name none, as "(?R)"
     * does; and the most a group of it reads, which is what each of these
     * may stand for.
     *
     * @param array<int|string, array{float, float, float}|null> $read what each group read so far
     *                                                                 reaches, null for one being read
     *
     * @param-out array<int|string, array{float, float, float}|null> $read
     *
     * @return array{float, float, float}
     */
    private static function reach(NodeInterface $node, GroupIndex $groups, array &$read): array
    {
        if ($node instanceof QuantifierNode) {
            [$characters, $references, $group] = self::reach($node->node, $groups, $read);
            $times = $node->bounds->max ?? max(1, $node->bounds->min ?? 0);

            return [min(self::MOST, $characters * $times), min(self::MOST, $references * $times), $group];
        }

        if ($node instanceof BackrefNode || $node instanceof SubroutineNode) {
            $named = $node instanceof BackrefNode ? $groups->groupsReferencedBy($node) : $groups->groupsCalledBy($node);

            return self::reachOfGroups($named, $groups, $read);
        }

        if ($node instanceof LiteralNode) {
            return [(float) \strlen($node->value), 0.0, 0.0];
        }

        $children = $node->getChildren();
        if ([] === $children || $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode) {
            return [1.0, 0.0, 0.0];
        }

        $key = $node instanceof GroupNode ? spl_object_id($node) : null;
        if (null !== $key) {
            if (isset($read[$key])) {
                return $read[$key];
            }

            $read[$key] = null;
        }

        $characters = 0.0;
        $references = 0.0;
        $most = 0.0;
        foreach ($children as $child) {
            [$reached, $named, $group] = self::reach($child, $groups, $read);
            $most = max($most, $group);
            if ($node instanceof AlternationNode) {
                $characters = max($characters, $reached);
                $references = max($references, $named);
            } else {
                $characters = min(self::MOST, $characters + $reached);
                $references = min(self::MOST, $references + $named);
            }
        }

        if (null === $key) {
            return [$characters, $references, $most];
        }

        return $read[$key] = [$characters, $references, max($most, $characters)];
    }

    /**
     * What the groups a call or a reference names reach, the most of them:
     * one read for the first time is read here, and one being read stands
     * for the most a group reads.
     *
     * @param list<GroupNode>                                    $named
     * @param array<int|string, array{float, float, float}|null> $read
     *
     * @param-out array<int|string, array{float, float, float}|null> $read
     *
     * @return array{float, float, float}
     */
    private static function reachOfGroups(array $named, GroupIndex $groups, array &$read): array
    {
        if ([] === $named) {
            return [0.0, 1.0, 0.0];
        }

        // The groups that bear one name, or one number, are always the same
        // ones, however many references name them.
        $last = \count($named) - 1;
        $key = spl_object_id($named[0]).' '.spl_object_id($named[$last]).' '.$last;
        if (isset($read[$key])) {
            return $read[$key];
        }

        $most = [0.0, 0.0, 0.0];
        foreach ($named as $group) {
            $id = spl_object_id($group);
            $reached = \array_key_exists($id, $read) && null === $read[$id] ? [0.0, 1.0, 0.0] : self::reach($group, $groups, $read);
            foreach ($reached as $at => $value) {
                $most[$at] = max($most[$at], $value);
            }
        }

        return $read[$key] = $most;
    }
}
