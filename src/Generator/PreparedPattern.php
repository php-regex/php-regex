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
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

/**
 * What the sample generator knows of one pattern before it draws from it,
 * read once and kept while samples of that pattern are asked for: its
 * groups as PCRE numbers them, the substring scans that read them, the
 * lengths its nodes match, and the parts of it the generator writes back
 * as patterns of their own. None of it depends on a draw.
 *
 * What it keeps for a node it holds weakly: what is kept for a node built
 * for one draw goes with that node.
 *
 * @internal
 */
final class PreparedPattern
{
    /**
     * How a match of a node may end: past the node, or with the whole match,
     * at an "(*ACCEPT)".
     */
    private const MATCHED = 1;
    private const ACCEPTED = 2;

    /**
     * The groups that match text where they stand, as a lookaround or a
     * substring scan does not.
     */
    private const GROUPS_OF_THE_MATCH = [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::Atomic, GroupType::BranchReset, GroupType::InlineFlags];

    /**
     * Whether the pattern reads its subject as UTF-8: the "u" flag, or a
     * "(*UTF)" among the options it opens with.
     */
    public readonly bool $unicode;

    /**
     * The groups with the numbers PCRE gives them.
     */
    public readonly GroupIndex $groups;

    /**
     * The first group PCRE gives each number.
     *
     * @var array<int, GroupNode>
     */
    public readonly array $groupsByNumber;

    /**
     * The bodies each group's capture is scanned with, by group number.
     *
     * @var array<int, list<NodeInterface>>
     */
    public readonly array $scansByGroup;

    /**
     * Whether two groups have one number, as in a branch reset.
     */
    private readonly bool $sharesNumbers;

    /**
     * @var \WeakMap<NodeInterface, array{0: int, 1: int|null}> the fewest and most characters each node matches
     */
    private \WeakMap $lengthRanges;

    /**
     * @var \WeakMap<NodeInterface, int> the fewest characters each node matches, a call counting what it runs
     */
    private \WeakMap $minLengths;

    /**
     * @var \WeakMap<NodeInterface, array{0: list<NodeInterface>, 1: list<int>}> each node as it is laid out
     */
    private \WeakMap $layouts;

    /**
     * Texts kept for a node, by a key the generator chooses.
     *
     * @var \WeakMap<NodeInterface, array<string, string|null>>
     */
    private \WeakMap $texts;

    /**
     * @var \WeakMap<NodeInterface, int> how a match of each node may end, once asked
     */
    private \WeakMap $ends;

    /**
     * Whether the ends of the groups called are read; they are first.
     */
    private bool $callsAreRead = false;

    /**
     * What the inline settings of the pattern turn on and off, as written.
     */
    private readonly string $inlineSettings;

    private readonly LengthRangeCalculator $lengths;

    /**
     * Whether the pattern reads text around its match; null until asked.
     */
    private ?bool $readsAround = null;

    /**
     * The fewest bytes a character of its samples takes; null until asked.
     */
    private ?int $narrowest = null;

    /**
     * Whether the pattern runs "(*COMMIT)" or "(*SKIP)"; null until asked.
     */
    private ?bool $endsTheSearch = null;

    private ?bool $skipsToAName = null;

    /**
     * Whether every attempt is tied to the start of the search; null until asked.
     */
    private ?bool $startsAnchored = null;

    /**
     * @param RegexNode           $tree    what the samples are drawn from
     * @param string|null         $regex   the pattern as generate() was given it; null for a tree visited on its own
     * @param CheckedPattern|null $checked what the engine checks each sample with; null for a tree visited on its own
     * @param PcreTarget|null     $target  the PCRE2 the samples are drawn for; null for a tree visited on its own, read as
     *                                     the running engine reads it
     */
    public function __construct(
        public readonly RegexNode $tree,
        public readonly ?string $regex = null,
        public readonly ?CheckedPattern $checked = null,
        public readonly ?PcreTarget $target = null,
    ) {
        $this->unicode = str_contains($tree->flags, 'u')
            || 1 === LibraryPcre::match('/^(?:\(\*[A-Z_=0-9]+\))*\(\*UTF8?\)/', $tree->source ?? '');
        $this->lengths = new LengthRangeCalculator($this->unicode);
        $this->lengthRanges = new \WeakMap();
        $this->minLengths = new \WeakMap();
        $this->layouts = new \WeakMap();
        $this->texts = new \WeakMap();
        $this->ends = new \WeakMap();

        $this->groups = GroupIndex::of($tree->pattern);
        $groups = [];
        $scans = [];
        $settings = [];
        self::collect($tree->pattern, $groups, $scans, $settings);
        $this->inlineSettings = implode(' ', array_keys($settings));

        // In "(?|(b)|(q))" both groups are group 1, and a call to 1 runs the
        // first.
        $byNumber = [];
        foreach ($groups as $group) {
            $byNumber[(int) $this->groups->numberOf($group)] ??= $group;
        }

        $scansByGroup = [];
        foreach ($scans as $scan) {
            foreach ($scan->scannedGroups as $scanned) {
                $read = Ascii::isDigit($scanned) ? [(int) $scanned] : $this->groups->numbersNamed(trim($scanned, "<>'"));
                foreach ($read as $number) {
                    $scansByGroup[$number][] = $scan->child;
                }
            }
        }

        $this->groupsByNumber = $byNumber;
        $this->sharesNumbers = \count($groups) !== \count($byNumber);
        $this->scansByGroup = $scansByGroup;
    }

    /**
     * The fewest and most characters a node matches; a call or a reference
     * reads as unbounded from zero.
     *
     * @return array{0: int, 1: int|null}
     */
    public function lengthRange(NodeInterface $node): array
    {
        return $this->lengthRanges[$node] ??= $node->accept($this->lengths);
    }

    /**
     * The fewest characters a node matches. A call counts what it runs; a
     * reference, or a call inside another node, counts none.
     */
    public function minLength(NodeInterface $node): int
    {
        return $this->minLengths[$node] ??= $this->lengthRange($node instanceof SubroutineNode ? ($this->called($node) ?? $node) : $node)[0];
    }

    /**
     * Whether no text matches a node of the pattern: a set that holds no
     * character, "(*FAIL)" or "(?!)", and what needs one of them, as a
     * sequence, every branch of an alternation, a repeat, a group or a
     * call. One that may meet an "(*ACCEPT)" before it matches what comes
     * before that. A reference is taken to match.
     *
     * @param \Closure(NodeInterface): bool $holdsNothing whether a set, or a property, holds no character
     */
    public function matchesNothing(NodeInterface $node, \Closure $holdsNothing): bool
    {
        if (!$this->callsAreRead) {
            // A group that calls itself is taken to match while it is read:
            // those called are read first, in one order, for what is kept
            // not to depend on the node asked about first.
            $this->callsAreRead = true;
            $called = $this->groups->subroutineTargets();
            foreach ($this->groups->recursesWhole() ? [...$called, $this->tree->pattern] : $called as $group) {
                $this->endOf($group, $holdsNothing);
            }
        }

        return 0 === $this->endOf($node, $holdsNothing);
    }

    /**
     * Whether no character matches a set of the pattern, as it reads there:
     * under the options the pattern opens with and its modifiers, both with
     * "i" and without where an inline setting is met. False where nothing
     * tells, as where one makes "\d" match the digits of ASCII alone.
     */
    public function holdsNothing(string $set, CharactersOfASet $characters): bool
    {
        if (false !== strpbrk($this->inlineSettings, '^ar')) {
            return false;
        }

        $opening = StartOptions::of((string) $this->tree->source);
        $modifiers = implode('', array_filter(['r', 'u'], fn (string $modifier): bool => str_contains($this->tree->flags, $modifier)));
        $caseless = str_contains($this->tree->flags, 'i');
        foreach (str_contains($this->inlineSettings, 'i') ? [$caseless, !$caseless] : [$caseless] as $either) {
            if (!$characters->holdsNothing($set, $opening, ($either ? 'i' : '').$modifiers, $this->unicode)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a call runs: the whole pattern, or the group it names, by
     * number, by a count of the groups opened before it, or by name. Null
     * when it names no group of the pattern.
     */
    public function called(SubroutineNode $call): ?NodeInterface
    {
        return $call->callsWholePattern()
            ? $this->tree->pattern
            : $this->groups->groupsCalledBy($call)[0] ?? null;
    }

    /**
     * The numbers of the groups a reference may repeat: one for a number,
     * counted from the reference for a relative one, each group of the
     * name for a named one. None for a reference that names no group of
     * the pattern.
     *
     * @return list<int>
     */
    public function numbersReferenced(BackrefNode $reference): array
    {
        $numbers = [];
        foreach ($this->groups->groupsReferencedBy($reference) as $group) {
            $numbers[] = (int) $this->groups->numberOf($group);
        }

        return array_values(array_unique($numbers));
    }

    /**
     * The groups a reference may repeat. None where it names no group, or
     * where groups of the pattern share a number, as in a branch reset:
     * which of them a number names is known as the sample is drawn only.
     *
     * @return list<GroupNode>
     */
    public function groupsReferenced(BackrefNode $reference): array
    {
        return $this->sharesNumbers ? [] : $this->groups->groupsReferencedBy($reference);
    }

    /**
     * Whether the pattern reads text around what it matches, with a
     * lookaround, a substring scan or a word boundary: a subject it matches
     * may then hold more than the match does.
     */
    public function readsAround(): bool
    {
        return $this->readsAround ??= self::readsTextAround($this->tree->pattern);
    }

    /**
     * Whether the pattern runs "(*COMMIT)" or "(*SKIP)", with a name or
     * not: a search that passes one at a start and then fails ends there,
     * or goes on past that start. A comment or a quoted run that spells
     * one is text, and runs none.
     */
    public function mayEndTheSearch(): bool
    {
        return $this->endsTheSearch ??= self::runsAVerb($this->tree->pattern, '/^(?:COMMIT|SKIP)(?::|$)/');
    }

    /**
     * Whether the pattern runs "(*SKIP:NAME)": a search that finds no such
     * mark there starts the attempt again. A comment or a quoted run that
     * spells one is text, and runs none.
     */
    public function skipsToAName(): bool
    {
        return $this->skipsToAName ??= self::runsAVerb($this->tree->pattern, '/^SKIP:/');
    }

    /**
     * Whether every attempt of the pattern is tied to where the search
     * starts, as the core's analysis proves it: through the groups around
     * the anchor, and with the options set before it, as the "(?m)" that
     * makes the "^" of the next branch match after a newline.
     */
    public function startsAnchored(): bool
    {
        return $this->startsAnchored ??= (new PatternInfoAnalyzer($this->target))->analyze($this->tree)->anchoredStart;
    }

    /**
     * The fewest bytes a character of a sample takes, as far as the
     * pattern tells: under "u", a pattern whose samples hold the
     * characters it writes and no other, as "/^é+$/u", takes two bytes or
     * more for each. One byte wherever a sample may hold another
     * character: one a set, a dot, an escape, a reference or a call
     * gives, a letter in the other case, or the text an assertion reads
     * around the match.
     */
    public function fewestBytesOfACharacter(): int
    {
        return $this->narrowest ??= $this->unicode && !str_contains($this->tree->flags, 'i') && !$this->readsAround()
            ? self::narrowest($this->tree->pattern) ?? 1
            : 1;
    }

    /**
     * How many groups PCRE numbers before those of a part of the pattern:
     * told by the first group, reference or call in it, and null where it
     * holds none of them.
     */
    public function openedBefore(NodeInterface $part): ?int
    {
        $next = ($part instanceof GroupNode ? $this->groups->numberOf($part) : null) ?? $this->groups->nextNumberAt($part);
        if (null !== $next) {
            return $next - 1;
        }

        foreach ($part->getChildren() as $child) {
            $opened = $this->openedBefore($child);
            if (null !== $opened) {
                return $opened;
            }
        }

        return null;
    }

    /**
     * A node as the generator laid it out, as a sequence of its children
     * or of itself: the nodes it draws in turn, and for each the fewest
     * characters the nodes after it add. Null until it is laid out.
     *
     * @return array{0: list<NodeInterface>, 1: list<int>}|null
     */
    public function layout(NodeInterface $node): ?array
    {
        return $this->layouts[$node] ?? null;
    }

    /**
     * Keeps the layout of a node for as long as the node lives.
     *
     * @param array{0: list<NodeInterface>, 1: list<int>} $layout
     *
     * @return array{0: list<NodeInterface>, 1: list<int>}
     */
    public function laidOut(NodeInterface $node, array $layout): array
    {
        return $this->layouts[$node] = $layout;
    }

    /**
     * A text the generator writes for a node, as the node written back as a
     * pattern: written once, by $write, and kept under $key for as long as
     * the node lives.
     *
     * @param \Closure(): (string|null) $write
     */
    public function text(NodeInterface $node, string $key, \Closure $write): ?string
    {
        $kept = $this->texts[$node] ?? [];
        if (!\array_key_exists($key, $kept)) {
            $kept[$key] = $write();
            $this->texts[$node] = $kept;
        }

        return $kept[$key];
    }

    /**
     * How a match of the node may end: MATCHED, ACCEPTED, either, or neither
     * where no text matches it. Read once for each node.
     *
     * @param \Closure(NodeInterface): bool $holdsNothing
     */
    private function endOf(NodeInterface $node, \Closure $holdsNothing): int
    {
        if (!isset($this->ends[$node])) {
            $this->ends[$node] = self::MATCHED;
            $this->ends[$node] = $this->readEndOf($node, $holdsNothing);
        }

        return $this->ends[$node];
    }

    /**
     * @param \Closure(NodeInterface): bool $holdsNothing
     */
    private function readEndOf(NodeInterface $node, \Closure $holdsNothing): int
    {
        if ($node instanceof SequenceNode) {
            $accepted = 0;
            foreach ($node->children as $child) {
                $end = $this->endOf($child, $holdsNothing);
                $accepted |= $end & self::ACCEPTED;
                if (0 === ($end & self::MATCHED)) {
                    // Nothing goes past it.
                    return $accepted;
                }
            }

            return self::MATCHED | $accepted;
        }

        if ($node instanceof AlternationNode || $node instanceof ConditionalNode || $node instanceof ScriptRunNode) {
            $end = $node instanceof AlternationNode ? 0 : self::MATCHED;
            foreach ($node->getChildren() as $child) {
                $end |= $this->endOf($child, $holdsNothing);
            }

            return $end;
        }

        if ($node instanceof GroupNode) {
            if (GroupType::LookaheadNegative === $node->type || GroupType::LookbehindNegative === $node->type) {
                return $node->child instanceof LiteralNode && '' === $node->child->value ? 0 : self::MATCHED;
            }
            $end = $this->endOf($node->child, $holdsNothing);

            // An "(*ACCEPT)" in a lookaround ends the lookaround alone.
            return 0 === $end || \in_array($node->type, self::GROUPS_OF_THE_MATCH, true) ? $end : self::MATCHED;
        }

        if ($node instanceof SubroutineNode) {
            // And one in a group called, the call.
            $called = $this->called($node);

            return null === $called || 0 !== $this->endOf($called, $holdsNothing) ? self::MATCHED : 0;
        }

        return match (true) {
            $node instanceof QuantifierNode => $this->endOf($node->node, $holdsNothing) | (0 < ($node->bounds->min ?? 0) ? 0 : self::MATCHED),
            $node instanceof CharClassNode && !$node->isNegated => $this->endOf($node->expression, $holdsNothing),
            $node instanceof CharClassNode, $node instanceof UnicodePropNode => $holdsNothing($node) ? 0 : self::MATCHED,
            $node instanceof PcreVerbNode && 'FAIL' === $node->name => 0,
            $node instanceof PcreVerbNode && 'ACCEPT' === $node->name => self::ACCEPTED,
            default => self::MATCHED,
        };
    }

    /**
     * The fewest bytes of a character the tree writes as a literal; null
     * where it writes none, and 1 where a node of it may give a character
     * it does not write.
     */
    private static function narrowest(NodeInterface $node): ?int
    {
        if ($node instanceof LiteralNode) {
            return '' === $node->value ? null : min(array_map(strlen(...), mb_str_split($node->value, 1, 'UTF-8')));
        }

        // The nodes that give no text of their own, and those that give
        // what their children give: a group that sets options may set "i".
        if ($node instanceof AnchorNode || $node instanceof AssertionNode) {
            return null;
        }

        $holds = $node instanceof SequenceNode || $node instanceof AlternationNode || $node instanceof QuantifierNode
            || ($node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::Atomic, GroupType::BranchReset], true));
        if (!$holds) {
            return 1;
        }

        $fewest = null;
        foreach ($node->getChildren() as $child) {
            $bytes = self::narrowest($child);
            if (null !== $bytes) {
                $fewest = min($fewest ?? $bytes, $bytes);
            }
        }

        return $fewest;
    }

    private static function readsTextAround(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && !\in_array($node->type, self::GROUPS_OF_THE_MATCH, true)) {
            return true;
        }

        if ($node instanceof AssertionNode && ('b' === $node->value || 'B' === $node->value)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::readsTextAround($child)) {
                return true;
            }
        }

        return false;
    }

    private static function runsAVerb(NodeInterface $node, string $verb): bool
    {
        if ($node instanceof PcreVerbNode && 1 === LibraryPcre::match($verb, $node->verb)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::runsAVerb($child, $verb)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The capturing groups in the order they open, the substring scans, and
     * what the inline settings set, by its text.
     *
     * @param list<GroupNode>     $groups
     * @param list<GroupNode>     $scans
     * @param array<string, true> $settings
     */
    private static function collect(NodeInterface $node, array &$groups, array &$scans, array &$settings): void
    {
        if ($node instanceof GroupNode) {
            if (GroupType::ScanSubstring === $node->type) {
                $scans[] = $node;
            } elseif (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
                $groups[] = $node;
            } elseif (GroupType::InlineFlags === $node->type) {
                $settings[$node->flags ?? ''] = true;
            }
        }

        foreach ($node->getChildren() as $child) {
            self::collect($child, $groups, $scans, $settings);
        }
    }
}
