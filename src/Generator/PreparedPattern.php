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

use PHPRegex\Parser\Analysis\GroupNumberingCollector;
use PHPRegex\Parser\Analysis\LengthRangeCalculator;
use PHPRegex\Parser\Analysis\PatternInfoAnalyzer;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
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
use PHPRegex\Parser\PcreTarget;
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
     * Whether the pattern reads its subject as UTF-8: the "u" flag, or a
     * "(*UTF)" among the options it opens with.
     */
    public readonly bool $unicode;

    /**
     * The first group PCRE gives each number.
     *
     * @var array<int, GroupNode>
     */
    public readonly array $groupsByNumber;

    /**
     * The first group of each name: a call to a name several groups share
     * runs it.
     *
     * @var array<string, GroupNode>
     */
    public readonly array $groupsByName;

    /**
     * The number PCRE gives each capturing group, by the group's object id.
     *
     * @var array<int, int>
     */
    public readonly array $groupNumbers;

    /**
     * The numbers of the groups each name is given, as they open.
     *
     * @var array<string, array<int>>
     */
    public readonly array $groupNumbersByName;

    /**
     * The bodies each group's capture is scanned with, by group number.
     *
     * @var array<int, list<NodeInterface>>
     */
    public readonly array $scansByGroup;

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
     * @param RegexNode                       $tree       the pattern, as the parser read it, each class the target reads otherwise
     *                                                    than the running engine written as the characters both put in it
     * @param string|null                     $regex      the pattern as generate() was given it; null for a tree visited on its own
     * @param string|null                     $checked    the pattern the engine checks each sample with, spelled as it reads what
     *                                                    the target means; null for a tree visited on its own
     * @param bool                            $compiles   whether the running engine compiles the checked pattern
     * @param PcreTarget|null                 $target     the PCRE2 the samples are drawn for; null for a tree visited on its own,
     *                                                    read as the running engine reads it
     * @param string|null                     $asWritten  the pattern as given, which the running engine checks each sample with
     *                                                    too, where a class of it was written for the target; null otherwise
     * @param array<string, SkipsUnderTheJit> $skips      how the JIT reads the skips of each of the two patterns the
     *                                                    samples are checked with; none where both read them alike
     * @param bool                            $targetRuns whether the target is the release that runs, which then reads
     *                                                    each set as it is written
     */
    public function __construct(
        public readonly RegexNode $tree,
        public readonly ?string $regex = null,
        public readonly ?string $checked = null,
        public readonly bool $compiles = false,
        public readonly ?PcreTarget $target = null,
        public readonly ?string $asWritten = null,
        public readonly array $skips = [],
        public readonly bool $targetRuns = true,
    ) {
        $this->unicode = str_contains($tree->flags, 'u')
            || 1 === LibraryPcre::match('/^(?:\(\*[A-Z_=0-9]+\))*\(\*UTF8?\)/', $tree->source ?? '');
        $this->lengths = new LengthRangeCalculator($this->unicode);
        $this->lengthRanges = new \WeakMap();
        $this->minLengths = new \WeakMap();
        $this->layouts = new \WeakMap();
        $this->texts = new \WeakMap();

        // The groups in the order they open, then the numbers PCRE gives
        // them: in "(?|(b)|(q))" both are group 2, and a call to 2 runs the
        // first. Both walks read the tree in the same order, a group before
        // what it holds.
        $groups = [];
        $scans = [];
        $byName = [];
        self::collect($tree->pattern, $groups, $scans, $byName);
        $numbering = (new GroupNumberingCollector())->collect($tree);

        $byNumber = [];
        $numbers = [];
        foreach ($groups as $order => $group) {
            $number = $numbering->captureSequence[$order] ?? $order + 1;
            $numbers[spl_object_id($group)] = $number;
            $byNumber[$number] ??= $group;
        }

        $scansByGroup = [];
        foreach ($scans as $scan) {
            foreach ($scan->scannedGroups as $scanned) {
                $read = Ascii::isDigit($scanned) ? [(int) $scanned] : ($numbering->namedGroups[trim($scanned, "<>'")] ?? []);
                foreach ($read as $number) {
                    $scansByGroup[$number][] = $scan->child;
                }
            }
        }

        $this->groupsByNumber = $byNumber;
        $this->groupsByName = $byName;
        $this->groupNumbers = $numbers;
        $this->groupNumbersByName = $numbering->namedGroups;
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
     * What a call runs: the whole pattern, or the group it names, by
     * number, by a count of the groups opened before it, or by name. Null
     * when it names no group of the pattern.
     */
    public function called(SubroutineNode $call): ?NodeInterface
    {
        $reference = $call->reference;
        if ('R' === $reference || '0' === $reference) {
            return $this->tree->pattern;
        }

        if (Ascii::isDigit($reference)) {
            return $this->groupsByNumber[(int) $reference] ?? null;
        }

        // "(?-1)" and "(?+1)" count the groups opened before the call.
        if (1 === LibraryPcre::match('/^([+-])(\d++)$/', $reference, $matches)) {
            $opened = $this->openedBefore($call->getStartPosition());
            $number = '-' === $matches[1] ? $opened - (int) $matches[2] + 1 : $opened + (int) $matches[2];

            return $this->groupsByNumber[$number] ?? null;
        }

        return $this->groupsByName[$reference] ?? null;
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
        $written = $reference->ref;
        if (1 === LibraryPcre::match('/^\\\\?(\d++)$/', $written, $matches)) {
            return [(int) $matches[1]];
        }

        // "\g1", "\g{1}", and relative "\g-1", "\g{-1}", "\g{+1}", or the
        // "-1" and "+1" of a condition: relative ones count the groups
        // opened before the reference.
        if (1 === LibraryPcre::match('/^(?|\\\\g\{?([+-]?)(\d++)\}?|([+-])(\d++))$/', $written, $matches)) {
            $number = (int) $matches[2];
            if ('' === $matches[1]) {
                return [$number];
            }

            $opened = $this->openedBefore($reference->getStartPosition());

            return ['-' === $matches[1] ? $opened - $number + 1 : $opened + $number];
        }

        // "\k<name>", "\k{name}", "\k'name'", or the name alone.
        $name = 1 === LibraryPcre::match('/^\\\\k[<{\']([^>}\']++)[>}\']$/', $written, $matches) ? $matches[1] : $written;

        return array_values($this->groupNumbersByName[$name] ?? []);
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
        if (\count($this->groupNumbers) !== \count($this->groupsByNumber)) {
            return [];
        }

        $groups = [];
        foreach ($this->numbersReferenced($reference) as $number) {
            if (isset($this->groupsByNumber[$number])) {
                $groups[] = $this->groupsByNumber[$number];
            }
        }

        return $groups;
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
     * How many numbered groups the pattern opens before a position in it.
     */
    public function openedBefore(int $position): int
    {
        $opened = 0;
        foreach ($this->groupsByNumber as $group) {
            if ($group->startPosition < $position) {
                $opened++;
            }
        }

        return $opened;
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
        if ($node instanceof GroupNode && !\in_array($node->type, [GroupType::Capturing, GroupType::Named, GroupType::NonCapturing, GroupType::Atomic, GroupType::BranchReset, GroupType::InlineFlags], true)) {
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
     * The capturing groups in the order they open, the substring scans,
     * and the first group of each name.
     *
     * @param list<GroupNode>          $groups
     * @param list<GroupNode>          $scans
     * @param array<string, GroupNode> $byName
     */
    private static function collect(NodeInterface $node, array &$groups, array &$scans, array &$byName): void
    {
        if ($node instanceof GroupNode) {
            if (GroupType::ScanSubstring === $node->type) {
                $scans[] = $node;
            }

            if (GroupType::Capturing === $node->type || GroupType::Named === $node->type) {
                $groups[] = $node;
                if (null !== $node->name) {
                    $byName[$node->name] ??= $node;
                }
            }

            self::collect($node->child, $groups, $scans, $byName);

            return;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                self::collect($child, $groups, $scans, $byName);
            }

            return;
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                self::collect($alternative, $groups, $scans, $byName);
            }

            return;
        }

        if ($node instanceof QuantifierNode) {
            self::collect($node->node, $groups, $scans, $byName);

            return;
        }

        if ($node instanceof ConditionalNode) {
            self::collect($node->condition, $groups, $scans, $byName);
            self::collect($node->yes, $groups, $scans, $byName);
            self::collect($node->no, $groups, $scans, $byName);

            return;
        }

        if ($node instanceof DefineNode) {
            self::collect($node->content, $groups, $scans, $byName);
        }

        if ($node instanceof ScriptRunNode && null !== $node->content) {
            self::collect($node->content, $groups, $scans, $byName);
        }
    }
}
