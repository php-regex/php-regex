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
use PHPRegex\Parser\Engine\NoJit;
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
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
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
 * the JIT makes of that one, nor, up to PCRE2 10.47, of a non-atomic one,
 * "(?<*...)", which it may enter again.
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
     * The groups a call runs, by the number of their object.
     *
     * @var array<int, GroupNode>
     */
    private readonly array $called;

    /**
     * Each with the options set before it, the captures, the references and
     * the calls it holds, as the place of the first among those of the
     * pattern and their count, and with where it stands. One inside another
     * comes before it.
     *
     * @var list<array{node: GroupNode, options: string, captures: array{int, int}, references: array{int, int}, calls: array{int, int}, verbs: bool, scans: bool, repeated: bool, called: bool, condition: bool}>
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
     * What a condition asks, by the number of its object.
     *
     * @var array<int, true>
     */
    private array $conditions = [];

    /**
     * How many verbs the pattern holds, but for "(*FAIL)" and those it
     * opens with.
     */
    private int $verbs = 0;

    /**
     * How many substring scans it holds.
     */
    private int $scans = 0;

    /**
     * How many repeats, and how many of the groups called, stand around the
     * node collect() is at.
     */
    private int $repeatsAround = 0;

    private int $calledAround = 0;

    /**
     * The pattern with "\G" written "\A": both hold where a search starts,
     * and a lookbehind asked alone is searched for from the same start.
     */
    private string $source;

    private function __construct(private readonly PcreEngine $engine, private readonly RegexNode $tree)
    {
        $this->groups = GroupIndex::of($tree->pattern);
        $this->called = $this->groups->subroutineTargets();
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
        $apart = $this->readApart();
        if (null === $apart || [] === $apart) {
            return $apart;
        }

        // What delimits the patterns written, which hold a "!" and, for
        // sprintf(), a "%" of their own.
        $delimiter = NoJit::delimiterOutside('!%'.$this->source);
        if (null === $delimiter) {
            return null;
        }

        // One inside another stays before it, and one in a group another
        // calls is asked before that one, which calls.
        usort($apart, fn (int $one, int $other): int => (0 < $this->lookbehinds[$one]['calls'][1]) <=> (0 < $this->lookbehinds[$other]['calls'][1]));

        // Each once, with its place among the arguments of sprintf().
        $asked = [];
        $texts = [];
        $groupsCalled = null;
        $referenced = $this->referenced();
        foreach ($apart as $index) {
            if (!$this->standsAlone($index, $referenced)) {
                return null;
            }

            $lookbehind = $this->lookbehinds[$index];
            $node = $lookbehind['node'];
            if (0 < $lookbehind['calls'][1]) {
                // None of those left stands in a group called: what a call
                // runs is written once for all of them.
                $groupsCalled ??= '(?J)(?:'.$this->written(\strlen(StartOptions::of($this->source)), \strlen($this->source), $texts)."\\E\r\n)";
            }
            $alone = $this->alone($index, $groupsCalled, $texts);
            if (null === $alone) {
                return null;
            }
            $alone = $delimiter.$alone.$delimiter.$this->tree->flags;
            if (!isset($asked[$alone])) {
                if (null !== $this->engine->compile(\sprintf($alone, ...array_fill(0, \count($asked), '')))) {
                    return null;
                }
                $asked[$alone] = \count($asked) + 1;
            }
            // A lookahead, as a condition asks for one, whose branch that
            // never matches keeps the groups with their numbers.
            $texts[$node->startPosition] = [$node->endPosition, '(?=%'.$asked[$alone].'$s'
                .(0 < $lookbehind['captures'][1] ? '|(?!)'.$this->written($node->startPosition, $node->endPosition, $texts) : '').')'];
        }
        $this->read = $delimiter.$this->written(0, \strlen($this->source), $texts).$delimiter.$this->tree->flags;

        return array_keys($asked);
    }

    /**
     * The lookbehinds the two may read otherwise, by their index. One whose
     * branches have a length each is matched back from where it stands, the
     * subject whole. Null where the pattern holds one the running engine's
     * JIT may read otherwise whatever it asks for: up to PCRE2 10.47, a
     * non-atomic one entered again with another length.
     *
     * @return list<int>|null
     */
    private function readApart(): ?array
    {
        $apart = [];
        $lengths = new LookbehindLength($this->groups, $this->tree->isUnicode(), true);
        foreach ($this->lookbehinds as $index => $lookbehind) {
            $node = $lookbehind['node'];
            $varies = false;
            foreach ($node->child instanceof AlternationNode ? $node->child->alternatives : [$node->child] as $branch) {
                [[$fewest, $most]] = $lengths->branch($branch);
                $varies = $varies || $fewest !== $most;
            }

            if ($varies && '*' === $node->flags && !PcreTarget::runtime()->supports(PcreFeature::JitReadsANonAtomicLookbehindEnteredAgain)) {
                return null;
            }
            // The interpreter of PCRE2 10.44 ends one a condition asks at
            // the wrong place.
            if ($varies && ($lookbehind['condition'] || !self::givesBackWhatIsPast($node->child))) {
                $apart[] = $index;
            }
        }

        return $apart;
    }

    /**
     * The first and the last of the references that name each group, by the
     * number of its object.
     *
     * @return array<int, array{int, int}>
     */
    private function referenced(): array
    {
        $referenced = [];
        foreach ($this->references as $index => $reference) {
            foreach ($this->groups->groupsReferencedBy($reference) as $group) {
                $id = spl_object_id($group);
                $referenced[$id] = [$referenced[$id][0] ?? $index, $index];
            }
        }

        return $referenced;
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
     * more than once, one in it may read what its group took before. A
     * substring scan reads groups as a reference does. Past a verb, as
     * "(*COMMIT)", the two try the other lengths otherwise.
     *
     * @param array<int, array{int, int}> $referenced what referenced() gives
     */
    private function standsAlone(int $index, array $referenced): bool
    {
        $lookbehind = $this->lookbehinds[$index];
        if (0 < $lookbehind['calls'][1]) {
            return !$lookbehind['called'] && [] === $referenced && 0 === $this->verbs && 0 === $this->scans;
        }
        if ($lookbehind['verbs'] || $lookbehind['scans'] || (0 < $this->scans && 0 < $lookbehind['captures'][1])) {
            return false;
        }

        $runsAgain = $lookbehind['repeated'] || [] !== $this->calls;
        foreach (\array_slice($this->references, ...$lookbehind['references']) as $reference) {
            foreach ($this->groups->groupsReferencedBy($reference) as $group) {
                if ($runsAgain || $group->startPosition < $lookbehind['node']->startPosition || $group->endPosition > $lookbehind['node']->endPosition) {
                    return false;
                }
            }
        }

        [$first, $count] = $lookbehind['references'];
        foreach (\array_slice($this->captures, ...$lookbehind['captures']) as $capture) {
            $naming = $referenced[spl_object_id($capture)] ?? null;
            if (null !== $naming && ($naming[0] < $first || $naming[1] >= $first + $count)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A pattern that asks the lookbehind alone, under the options set
     * before it, as on() asks it, without its delimiters. Its groups keep
     * their numbers, past as many empty ones; where it calls a group, the
     * whole pattern stands before it, where no match comes. Null where it
     * cannot be written.
     *
     * @param string|null                    $groupsCalled the whole pattern, for one that calls a group
     * @param array<int, array{int, string}> $texts        what stands in place of those asked before it, as written()
     *                                                     takes it
     */
    private function alone(int $index, ?string $groupsCalled, array $texts): ?string
    {
        $lookbehind = $this->lookbehinds[$index];
        foreach (\array_slice($this->calls, ...$lookbehind['calls']) as $call) {
            $called = $this->groups->groupsCalledBy($call)[0] ?? null;
            $number = null === $called ? null : $this->groups->numberOf($called);
            if (null === $number) {
                // The condition "(?(R)" calls none.
                return null;
            }
            $texts[$call->startPosition] = [$call->endPosition, '(?'.$number.')'];
        }

        // The references in it, if any, name the groups it holds.
        $first = 0 < $lookbehind['references'][1] && 0 < $lookbehind['captures'][1] ? (int) $this->groups->numberOf($this->captures[$lookbehind['captures'][0]]) : 1;

        // Its match is empty at the start of a text: the options that refuse
        // one are left out.
        $opening = '';
        foreach (StartOptions::items($this->source) as $option) {
            $opening .= 'NOTEMPTY' === $option || 'NOTEMPTY_ATSTART' === $option ? '' : '(*'.$option.')';
        }

        return $opening.'\\A(?(DEFINE)'.($groupsCalled ?? '(?-n:'.str_repeat('()', $first - 1).')').')(?s:.*+)'
            .$lookbehind['options'].$this->written($lookbehind['node']->startPosition, $lookbehind['node']->endPosition, $texts);
    }

    /**
     * A part of the pattern with the texts put in it, for sprintf().
     *
     * @param array<int, array{int, string}> $texts the text to put in, by where it starts, with where it ends
     */
    private function written(int $from, int $to, array $texts): string
    {
        $within = [];
        foreach ($texts as $start => $text) {
            if ($start >= $from && $text[0] <= $to) {
                $within[$start] = $text;
            }
        }
        ksort($within);

        $written = '';
        foreach ($within as $start => [$end, $text]) {
            // One inside another is written with that one.
            if ($start >= $from) {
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
        if ($node instanceof GroupNode) {
            return $this->collectGroup($node, $options);
        }

        if ($node instanceof AssertionNode && 'G' === $node->value) {
            $this->source = substr_replace($this->source, '\\A', $node->startPosition, 2);
        } elseif ($node instanceof BackrefNode) {
            $this->references[] = $node;
        } elseif ($node instanceof SubroutineNode) {
            $this->calls[] = $node;
        } elseif ($node instanceof ConditionalNode) {
            $this->conditions[spl_object_id($node->condition)] = true;
        } elseif ($node instanceof PcreVerbNode && 'FAIL' !== $node->name && !isset(StartOptions::NAMES[$node->name])) {
            $this->verbs++;
        }

        $repeats = $node instanceof QuantifierNode ? 1 : 0;
        $this->repeatsAround += $repeats;
        $inside = $options;
        foreach ($node->getChildren() as $child) {
            $inside = $this->collect($child, $inside);
        }
        $this->repeatsAround -= $repeats;

        return $node instanceof SequenceNode || $node instanceof AlternationNode ? $inside : $options;
    }

    /**
     * A group, and what is told of it by where it stands, if it is a
     * lookbehind, and by what it holds: read as the tree is walked, not
     * again for each lookbehind.
     */
    private function collectGroup(GroupNode $node, string $options): string
    {
        $captures = \count($this->captures);
        $references = \count($this->references);
        $calls = \count($this->calls);
        [$verbs, $scans] = [$this->verbs, $this->scans];
        if (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
            $this->captures[] = $node;
        } elseif (GroupType::ScanSubstring === $node->type) {
            $this->scans++;
        }

        $called = isset($this->called[spl_object_id($node)]) ? 1 : 0;
        $this->calledAround += $called;
        $set = GroupType::InlineFlags === $node->type ? '(?'.($node->flags ?? '').')' : '';
        $this->collect($node->child, $options.$set);
        $this->calledAround -= $called;

        if (GroupType::LookbehindPositive === $node->type || GroupType::LookbehindNegative === $node->type) {
            $this->lookbehinds[] = [
                'node' => $node,
                'options' => $options,
                'captures' => [$captures, \count($this->captures) - $captures],
                'references' => [$references, \count($this->references) - $references],
                'calls' => [$calls, \count($this->calls) - $calls],
                'verbs' => $verbs !== $this->verbs,
                'scans' => $scans !== $this->scans,
                'repeated' => 0 < $this->repeatsAround,
                'called' => 0 < $this->calledAround,
                'condition' => isset($this->conditions[spl_object_id($node)]),
            ];
        }

        // "(?i)" sets its options for the rest of the group it stands in,
        // the branches after it with it.
        return $node->endPosition - $node->startPosition === \strlen($set) ? $options.$set : $options;
    }
}
