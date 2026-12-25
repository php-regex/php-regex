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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\LookbehindLength;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * The lookbehinds of a pattern that the JIT and PCRE2's interpreter, which
 * alone is given a drawn string, may read otherwise.
 *
 * From PCRE2 10.43 a lookbehind may match texts of several lengths. The JIT
 * matches such a one as if the subject ended where it stands, and the
 * interpreter reads on past that place: on "aa", the repeat of
 * "(?<=a{1,2}+)a" takes both letters under the interpreter, gives none back
 * and fails, and takes one under the JIT, which matches. What the JIT finds
 * at a place is so what the interpreter finds there once the text is cut.
 *
 * Whether a lookbehind holds then depends on the place alone, unless it
 * shares a captured group with the rest of the pattern: nothing tells what
 * the JIT makes of that one.
 *
 * @internal
 */
final class LookbehindsUnderTheJit
{
    /**
     * How many bytes the interpreter searches in the time a call takes.
     */
    private const CALL_BYTES = 2048;

    /**
     * For each, a pattern that matches where it holds at the end of a text,
     * for sprintf(), whose arguments are the places of those before it:
     * those inside it, and in what it calls. Null where nothing tells what
     * the JIT makes of one.
     *
     * @var list<string>|null
     */
    private readonly ?array $asked;

    /**
     * The pattern on() gives, for sprintf(), whose arguments are the places
     * of each.
     */
    private string $read = '';

    private readonly GroupIndex $groups;

    /**
     * Each lookbehind of the pattern, with the options set before it.
     *
     * @var list<array{GroupNode, string}>
     */
    private array $lookbehinds = [];

    /**
     * @var list<GroupNode>
     */
    private array $captures = [];

    /**
     * @var list<BackrefNode>
     */
    private array $references = [];

    /**
     * @var list<SubroutineNode>
     */
    private array $calls = [];

    /**
     * @var list<QuantifierNode>
     */
    private array $repeats = [];

    /**
     * @var list<NodeInterface>
     */
    private array $conditions = [];

    /**
     * @var list<PcreVerbNode>
     */
    private array $verbs = [];

    /**
     * The pattern with "\G" written "\A": both hold where a search starts,
     * and a lookbehind asked alone is searched for from the same start.
     */
    private string $source;

    private function __construct(private readonly PcreEngine $engine, private readonly RegexNode $tree)
    {
        $this->groups = GroupIndex::of($tree->pattern);
        $this->source = (string) $tree->source;
        $this->collect($tree->pattern, '');
        $this->asked = $this->asked();
    }

    /**
     * The lookbehinds the two may read otherwise; null where there is none.
     */
    public static function of(RegexNode $tree, PcreEngine $engine): ?self
    {
        $lookbehinds = new self($engine, $tree);

        return [] === $lookbehinds->asked ? null : $lookbehinds;
    }

    /**
     * Whether what the JIT makes of each of them is told, on any text.
     */
    public function areTold(): bool
    {
        return null !== $this->asked;
    }

    /**
     * The pattern the interpreter matches the text with where the JIT
     * matches it with the one given: each lookbehind asks for the places of
     * the text it holds at under the JIT. Null where that is not told.
     */
    public function on(string $text): ?string
    {
        if (null === $this->asked) {
            return null;
        }

        $places = [];
        foreach ($this->asked as $alone) {
            $held = $this->placesOf(\sprintf($alone, ...$places), $text);
            if (null === $held) {
                return null;
            }
            $places[] = $held;
        }
        $read = \sprintf($this->read, ...$places);

        // PCRE2 compiles no lookbehind of some thousands of places. Under
        // the "A" modifier, as CheckedPattern::of() asks it.
        return null === $this->engine->compile($read.'A') ? $read : null;
    }

    /**
     * What on() costs for the text, counted in bytes read: each place is
     * asked for in a call of its own, given the text up to there.
     */
    public function reads(string $text): int
    {
        return \count($this->asked ?? []) * (\strlen($text) + 1) * (self::CALL_BYTES + \strlen($text));
    }

    /**
     * An assertion that asks for the places of the text where the lookbehind
     * holds once the text is cut there, or for none of the others where
     * those are fewer; null where the engine gives up.
     */
    private function placesOf(string $alone, string $text): ?string
    {
        $unicode = $this->tree->isUnicode();
        $places = ['=' => [], '!' => []];
        for ($at = 0, $place = 0; $at <= \strlen($text); $at += StartsPastTheFirst::widthAt($text, $at, $unicode), $place++) {
            $held = $this->engine->match($alone, substr($text, 0, $at))->matched;
            if (null === $held) {
                return null;
            }
            $places[$held ? '=' : '!'][] = '\\A(?s:.{'.$place.'})';
        }

        $sign = \count($places['=']) > \count($places['!']) ? '!' : '=';
        if ([] === $places[$sign]) {
            return '=' === $sign ? '(?!)' : '(?=)';
        }

        return '(?<'.$sign.implode('|', $places[$sign]).')';
    }

    /**
     * @return list<string>|null
     */
    private function asked(): ?array
    {
        // The character that delimits what is written.
        if (str_contains($this->source, "\x01")) {
            return null;
        }

        $apart = array_values(array_filter($this->lookbehinds, fn (array $lookbehind): bool => $this->looksAtItsEnd($lookbehind[0])));
        // One inside another starts past it, and one in a group another
        // calls is asked before that one, which calls.
        usort($apart, fn (array $one, array $other): int => [$this->calls($one[0]), $other[0]->startPosition] <=> [$this->calls($other[0]), $one[0]->startPosition]);

        $asked = [];
        $texts = [];
        foreach ($apart as $index => [$lookbehind, $options]) {
            foreach ($this->calls($lookbehind) ? \array_slice($apart, $index) : [] as [$left]) {
                if ([] !== array_filter($this->groups->subroutineTargets(), static fn (GroupNode $called): bool => self::holds($called, $left))) {
                    return null;
                }
            }
            $alone = $this->standsAlone($lookbehind) ? $this->alone($lookbehind, $options, $texts) : null;
            if (null === $alone || null !== $this->engine->compile(\sprintf($alone, ...array_fill(0, \count($asked), '')))) {
                return null;
            }
            $asked[] = $alone;
            // A lookahead, as a condition asks for one, whose branch that
            // never matches keeps the groups with their numbers.
            $texts[$lookbehind->startPosition] = [$lookbehind->endPosition, '(?=%'.\count($asked).'$s|(?!)'.$this->written($lookbehind->startPosition, $lookbehind->endPosition, $texts).')'];
        }
        $this->read = "\x01".$this->written(0, \strlen($this->source), $texts)."\x01".$this->tree->flags;

        return $asked;
    }

    /**
     * Whether a branch of the lookbehind matches texts of several lengths,
     * and an item of it may look at what follows it. One whose branches
     * have a length each is matched back from where it stands, the subject
     * whole.
     */
    private function looksAtItsEnd(GroupNode $lookbehind): bool
    {
        $lengths = new LookbehindLength($this->groups, $this->tree->isUnicode(), true);
        $varies = false;
        foreach ($lookbehind->child instanceof AlternationNode ? $lookbehind->child->alternatives : [$lookbehind->child] as $branch) {
            [[$fewest, $most]] = $lengths->branch($branch);
            $varies = $varies || $fewest !== $most;
        }

        // The interpreter of PCRE2 10.44 ends one a condition asks at the
        // wrong place.
        return $varies && (!self::givesBackWhatIsPast($lookbehind->child) || \in_array($lookbehind, $this->conditions, true));
    }

    /**
     * Whether the item only takes characters, and gives them back in turn:
     * what it takes past the end of the lookbehind leads to no match.
     */
    private static function givesBackWhatIsPast(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof LiteralNode,
            $node instanceof CharLiteralNode,
            $node instanceof ControlCharNode,
            $node instanceof DotNode,
            $node instanceof CharClassNode,
            $node instanceof UnicodePropNode,
            $node instanceof BackrefNode,
            $node instanceof CommentNode => true,
            $node instanceof CharTypeNode => !\in_array($node->value, ['R', 'X'], true),
            $node instanceof QuantifierNode => QuantifierType::Possessive !== $node->type && self::givesBackWhatIsPast($node->node),
            $node instanceof SequenceNode => [] === array_filter($node->children, static fn (NodeInterface $child): bool => !self::givesBackWhatIsPast($child)),
            $node instanceof GroupNode => \in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::InlineFlags], true) && self::givesBackWhatIsPast($node->child),
            $node instanceof ConditionalNode => $node->condition instanceof BackrefNode && self::givesBackWhatIsPast($node->yes) && self::givesBackWhatIsPast($node->no),
            // The interpreter of PCRE2 10.44 makes a repeat that ends the
            // last of several branches possessive.
            default => false,
        };
    }

    /**
     * Whether the lookbehind holds by the place it stands at alone: no
     * reference in it names a group outside, and none outside a group in
     * it. A group it calls may hold one, and where the lookbehind runs
     * more than once, one in it may read what its group took before. Past
     * a verb, as "(*COMMIT)", the two try the other lengths otherwise.
     */
    private function standsAlone(GroupNode $lookbehind): bool
    {
        $calls = $this->calls($lookbehind);
        if ([] !== array_filter($this->verbs, static fn (PcreVerbNode $verb): bool => $calls || self::holds($lookbehind, $verb))) {
            return false;
        }

        $runsAgain = [] !== $this->calls || [] !== array_filter($this->repeats, static fn (QuantifierNode $repeat): bool => self::holds($repeat, $lookbehind));
        foreach ($this->references as $reference) {
            $inside = self::holds($lookbehind, $reference);
            foreach ($this->groups->groupsReferencedBy($reference) as $group) {
                if ($calls || ($inside && $runsAgain) || $inside !== self::holds($lookbehind, $group)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function calls(GroupNode $lookbehind): bool
    {
        return [] !== array_filter($this->calls, static fn (SubroutineNode $call): bool => self::holds($lookbehind, $call));
    }

    private static function holds(GroupNode|QuantifierNode $around, NodeInterface $node): bool
    {
        return $node->getStartPosition() >= $around->startPosition && $node->getEndPosition() <= $around->endPosition && $node !== $around;
    }

    /**
     * A pattern that asks the lookbehind alone, under the options set
     * before it, as on() asks it. Its groups keep their numbers, past as
     * many empty ones; where it calls a group, the whole pattern stands
     * before it, where no match comes. Null where it cannot be written.
     *
     * @param array<int, array{int, string}> $texts what stands in place of those asked before it, as written() takes it
     */
    private function alone(GroupNode $lookbehind, string $options, array $texts): ?string
    {
        $calls = false;
        foreach ($this->calls as $call) {
            if (self::holds($lookbehind, $call)) {
                $called = $this->groups->groupsCalledBy($call)[0] ?? null;
                $number = null === $called ? null : $this->groups->numberOf($called);
                if (null === $number) {
                    // The condition "(?(R)" calls none.
                    return null;
                }
                $calls = true;
                $texts[$call->startPosition] = [$call->endPosition, '(?'.$number.')'];
            }
        }

        $before = 0;
        foreach ($this->captures as $capture) {
            if (self::holds($lookbehind, $capture)) {
                $before = (int) $this->groups->numberOf($capture) - 1;

                break;
            }
        }
        $opening = StartOptions::of($this->source);

        return "\x01".$opening.'\\A(?(DEFINE)'
            .($calls
                ? '(?J)(?:'.$this->written(\strlen($opening), \strlen($this->source), $texts)."\\E\r\n)"
                : '(?-n:'.str_repeat('()', $before).')')
            .')(?s:.*+)'.$options.$this->written($lookbehind->startPosition, $lookbehind->endPosition, $texts)
            ."\x01".$this->tree->flags;
    }

    /**
     * A part of the pattern with the texts put in it, for sprintf().
     *
     * @param array<int, array{int, string}> $texts the text to put in, by where it starts, with where it ends
     */
    private function written(int $from, int $to, array $texts): string
    {
        ksort($texts);
        $written = '';
        foreach ($texts as $start => [$end, $text]) {
            if ($start >= $from && $end <= $to) {
                $written .= str_replace('%', '%%', substr($this->source, $from, $start - $from)).$text;
                $from = $end;
            }
        }

        return $written.str_replace('%', '%%', substr($this->source, $from, $to - $from));
    }

    /**
     * The lookbehinds, the references and the calls of the pattern.
     *
     * @param string $options the options set before the node, in the groups around it
     *
     * @return string those in force past it
     */
    private function collect(NodeInterface $node, string $options): string
    {
        if ($node instanceof AssertionNode && 'G' === $node->value) {
            $this->source = substr_replace($this->source, '\\A', $node->startPosition, 2);
        } elseif ($node instanceof BackrefNode) {
            $this->references[] = $node;
        } elseif ($node instanceof SubroutineNode) {
            $this->calls[] = $node;
        } elseif ($node instanceof QuantifierNode) {
            $this->repeats[] = $node;
        } elseif ($node instanceof ConditionalNode) {
            $this->conditions[] = $node->condition;
        } elseif ($node instanceof PcreVerbNode && 'FAIL' !== $node->name) {
            $this->verbs[] = $node;
        } elseif ($node instanceof GroupNode) {
            if (GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type) {
                $this->lookbehinds[] = [$node, $options];
            } elseif (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
                $this->captures[] = $node;
            }
            $set = GroupType::InlineFlags === $node->type ? '(?'.($node->flags ?? '').')' : '';
            $this->collect($node->child, $options.$set);

            // "(?i)" sets its options for the rest of the group it stands
            // in, the branches after it with it.
            return $node->endPosition - $node->startPosition === \strlen($set) ? $options.$set : $options;
        }

        $inside = $options;
        foreach ($node->getChildren() as $child) {
            $inside = $this->collect($child, $inside);
        }

        return $node instanceof SequenceNode || $node instanceof AlternationNode ? $inside : $options;
    }
}
