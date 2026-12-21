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

namespace PHPRegex\Parser\Analysis;

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;

/**
 * Reads, from the tree alone, what a successful preg_match() writes into
 * $matches: which groups every match sets, which some matches leave unset,
 * which none sets, and the strings each can hold.
 *
 * Every answer is sound: when the pattern alone cannot tell, a group may be
 * unset, its values are unknown and its facts are false.
 *
 * An alternation holding capturing groups, reached from the root through
 * sequences and groups that do not repeat, splits the answer into one case
 * per branch, plus one where no branch is taken when that group is
 * optional; a conditional group holding capturing groups splits it the
 * same way, a case per branch; and an optional group holding two capturing
 * groups or more splits it into the case where the group runs and the case
 * where it is skipped. Every such node splits, the cases multiplying, as
 * long as they stay within 16. Each case reads the pattern in its own
 * option flow.
 *
 *     $shape = (new CaptureShapeAnalyzer())->analyze($parser->parse('/(a)(b)?/'));
 *     $shape->matchShape(); // "array{0: 'a'|'ab', 1: 'a', 2?: 'b'}"
 *
 * @phpstan-import-type Facts from CaptureFacts
 */
final class CaptureShapeAnalyzer
{
    /**
     * Rises in any release that changes an answer: a fact, or either string
     * CaptureShape writes, the matchShape() one or the matchAllShape() one.
     */
    public const ANALYSIS_VERSION = '24';

    private const MAX_CASES = 16;

    /**
     * Past this many arms, a group keeps only the join of their facts.
     */
    private const MAX_ARMS = 8;

    /**
     * Groups a split reaches through: they run whenever their parent does,
     * and a capturing one is set in every case.
     *
     * @var list<GroupType>|null
     */
    private static ?array $PATH_GROUPS = null;

    /**
     * @return list<GroupType>
     */
    private static function PATH_GROUPS(): array
    {
        return self::$PATH_GROUPS ??= [GroupType::NonCapturing(), GroupType::Atomic(), GroupType::InlineFlags(), GroupType::Capturing(), GroupType::Named()];
    }

    private const MARK_VERBS = ['MARK', 'PRUNE', 'THEN', 'ACCEPT', 'COMMIT', 'FAIL'];

    /**
     * @var list<GroupType>|null
     */
    private static ?array $TRANSPARENT_GROUPS = null;

    /**
     * @return list<GroupType>
     */
    private static function TRANSPARENT_GROUPS(): array
    {
        return self::$TRANSPARENT_GROUPS ??= [GroupType::NonCapturing(), GroupType::Atomic(), GroupType::InlineFlags(), GroupType::LookaheadPositive(), GroupType::LookbehindPositive()];
    }

    /**
     * @var list<GroupType>|null
     */
    private static ?array $NEGATIVE_LOOKAROUNDS = null;

    /**
     * @return list<GroupType>
     */
    private static function NEGATIVE_LOOKAROUNDS(): array
    {
        return self::$NEGATIVE_LOOKAROUNDS ??= [GroupType::LookaheadNegative(), GroupType::LookbehindNegative()];
    }

    /**
     * @var list<GroupType>|null
     */
    private static ?array $POSITIVE_LOOKAROUNDS = null;

    /**
     * @return list<GroupType>
     */
    private static function POSITIVE_LOOKAROUNDS(): array
    {
        return self::$POSITIVE_LOOKAROUNDS ??= [GroupType::LookaheadPositive(), GroupType::LookbehindPositive()];
    }

    /**
     * The groups an (*ACCEPT) ends, not the match, past the negative
     * lookarounds, which keep nothing.
     *
     * @var list<GroupType>|null
     */
    private static ?array $ASSERTIONS = null;

    /**
     * @return list<GroupType>
     */
    private static function ASSERTIONS(): array
    {
        return self::$ASSERTIONS ??= [GroupType::LookaheadPositive(), GroupType::LookbehindPositive(), GroupType::ScanSubstring()];
    }

    /**
     * What a pattern splits on, in the order the analyzer takes them while
     * the product of the cases stays within MAX_CASES.
     */
    private const SPLIT_KINDS = [AlternationNode::class, ConditionalNode::class, QuantifierNode::class];

    /**
     * Groups an anchor pins the subject through: they read what their
     * content reads, where it reads it.
     *
     * @var list<GroupType>|null
     */
    private static ?array $ANCHOR_GROUPS = null;

    /**
     * @return list<GroupType>
     */
    private static function ANCHOR_GROUPS(): array
    {
        return self::$ANCHOR_GROUPS ??= [GroupType::Capturing(), GroupType::Named(), GroupType::NonCapturing(), GroupType::Atomic(), GroupType::BranchReset(), GroupType::InlineFlags()];
    }

    /**
     * The verbs that set the newline convention; the last one holds.
     */
    private const NEWLINE_VERBS = ['CR', 'LF', 'CRLF', 'ANYCRLF', 'ANY', 'NUL'];

    /**
     * @var int<1, max>
     */
    private int $next = 1;

    /**
     * @var array<int<1, max>, list<array{name: ?string, never: bool, after_accept: bool, open_at_accept: bool, min: int, max: int|null, values: list<string>|null, nonFalsy: bool, digitsOnly: bool, decimalInt: bool, lowercase: bool, uppercase: bool, arms: list<Facts>}>>
     */
    private array $occurrences = [];

    /**
     * The groups a call that may run returns, "(?&r(2))", by number: the
     * interpreter of PCRE2 10.47 to 10.49 may count them unset. Left empty
     * for a target of 10.50 or later.
     *
     * @var array<int, true>
     */
    private array $returned = [];

    /**
     * @var list<string>
     */
    private array $marks = [];

    /**
     * An (*ACCEPT) the match runs may end it: the whole match is cut short.
     */
    private bool $accepts = false;

    /**
     * How many (*ACCEPT) the walk met that may end the match: a group
     * walked while the count rose holds what it read before the cut.
     */
    private int $acceptsMet = 0;

    /**
     * An (*ACCEPT) before this point may have ended the match, or the
     * assertion the walk stands in: what follows may not run.
     */
    private bool $cut = false;

    /**
     * Depth of the assertions the walk stands in: an (*ACCEPT) there ends
     * the assertion, not the match.
     */
    private int $assertionDepth = 0;

    private bool $keeps = false;

    /**
     * \d and [[:digit:]] match non-ASCII digits: /u, or (*UCP).
     */
    private bool $ucp = false;

    /**
     * A subroutine call or a recursion may run a branch the case left out.
     */
    private bool $hasCalls = false;

    /**
     * The newline convention a verb sets, null for the default: LF, as
     * PHP's bundled PCRE2 is built.
     */
    private ?string $newline = null;

    /**
     * "$" matches at the very end only: /D.
     */
    private bool $dollarEndOnly = false;

    private bool $unicode = false;

    /**
     * Anchors the engine reads in multiline mode, by object id.
     *
     * @var array<int, true>
     */
    private array $multiline = [];

    /**
     * The case under analysis: for each node it splits (an alternation, a
     * conditional group, or an optional group alone), the branch it takes
     * (null for none: the optional group is skipped) and the optional
     * quantifier around it, keyed by the object id of the node and of that
     * quantifier; and the nodes between the root and the nodes it splits.
     *
     * @var array{nodes: array<int, array{choice: AlternationNode|ConditionalNode|QuantifierNode, branch: NodeInterface|null, optional: QuantifierNode|null}>, path: array<int, true>}|null
     */
    private ?array $selection = null;

    /**
     * Depth of the branches the case leaves out: a verb or \K there never runs.
     */
    private int $discardedDepth = 0;

    /**
     * What each node reads, measured once per analysis: a capturing group's
     * body never holds the split node, so it reads the same in every
     * case.
     */
    private CaptureFacts $facts;

    private GroupIndex $groups;

    /**
     * The PCRE2 release the pattern runs on, null when it is read for every
     * release (forEveryRelease()).
     */
    private ?PcreTarget $target;

    /**
     * @param PcreTarget|null $target the PCRE2 release the pattern runs on: a
     *                                "(?(VERSION>=10.4)" condition keeps the
     *                                arm that release takes; the running
     *                                engine when null, as the parser reads it
     */
    public function __construct(?PcreTarget $target = null)
    {
        $this->target = $target ?? PcreTarget::runtime();
        $this->facts = new CaptureFacts();
        $this->groups = GroupIndex::empty();
    }

    /**
     * An analyzer that reads the pattern for every PCRE2 release at once:
     * a "(?(VERSION>=10.4)" condition keeps both arms.
     */
    public static function forEveryRelease(): self
    {
        $analyzer = new self();
        $analyzer->target = null;

        return $analyzer;
    }

    public function analyze(RegexNode $ast): CaptureShape
    {
        $this->ucp = false !== strpos($ast->flags, 'u');
        $this->hasCalls = false;
        $this->newline = null;
        $this->dollarEndOnly = false !== strpos($ast->flags, 'D');
        $this->unicode = $ast->isUnicode();
        $this->multiline = [];
        $this->scan($ast->pattern);
        // a conditional that reads the same on every path keeps the arm the engine runs
        $groups = GroupIndex::of($ast->pattern);
        $pattern = ConditionalFolding::fold($ast->pattern, $groups, $this->target);
        $this->groups = $pattern === $ast->pattern ? $groups : GroupIndex::of($pattern);
        $this->facts = new CaptureFacts($ast->isUnicode(), $this->ucp, $this->groups);
        // options are read on the pattern as written: a bare "(?i)" ending
        // the arm a fold drops still holds in the other one, and the fold
        // keeps the nodes the options mark
        $this->collectOption($ast->pattern, false !== strpos($ast->flags, 'i'), 'i', \Closure::fromCallable([$this->facts, 'markCaseless']));
        $this->collectOption($ast->pattern, false !== strpos($ast->flags, 'm'), 'm', function (NodeInterface $node): void {
            $this->multiline[spl_object_id($node)] = true;
        });
        $this->selection = null;

        $merged = $this->shape($pattern);

        $splits = $this->split($pattern);
        if ([] === $splits) {
            return $merged;
        }

        // one case per way of taking a branch of each node the pattern splits
        $selections = [['nodes' => [], 'path' => []]];
        foreach ($splits as $split) {
            $taken = [];
            foreach ($selections as $selection) {
                foreach (array_merge(self::branches($split['choice']), null === $split['optional'] ? [] : [null]) as $branch) {
                    $selected = ['choice' => $split['choice'], 'branch' => $branch, 'optional' => $split['optional']];
                    $nodes = $selection['nodes'];
                    $nodes[spl_object_id($split['choice'])] = $selected;
                    if (null !== $split['optional']) {
                        $nodes[spl_object_id($split['optional'])] = $selected;
                    }
                    $taken[] = ['nodes' => $nodes, 'path' => $selection['path'] + $split['path']];
                }
            }
            $selections = $taken;
        }

        $cases = [];
        foreach ($selections as $selection) {
            $this->selection = $selection;
            $cases[] = $this->shape($pattern);
        }
        $this->selection = null;

        // the merged view keeps the whole a scan reads: preg_match_all()
        // writes it under PREG_PATTERN_ORDER, and a scan's row past the budget
        return new CaptureShape($merged->whole, $merged->groups, $merged->marks, $cases, $merged->scanWhole, $merged->subject);
    }

    /**
     * The shape of every match, or of the matches of the selected case.
     */
    private function shape(NodeInterface $pattern): CaptureShape
    {
        $this->reset();
        $this->facts->forgetMarks();
        $this->collectAtStart($pattern);
        $this->collectAtEnd($pattern);

        $guaranteed = $this->walk($pattern, false);

        ksort($this->occurrences);
        $groups = [];
        foreach ($this->occurrences as $number => $occurrences) {
            $groups[$number] = $this->group($number, $occurrences, isset($guaranteed[$number]), isset($this->returned[$number]));
        }

        $wholePattern = $this->rebuild($pattern) ?? self::nothing($pattern);
        $this->collectAtStart($wholePattern);
        $this->collectAtEnd($wholePattern);
        $whole = $this->facts->of($wholePattern);
        // read as a group's are, with no zero-width first branch winning:
        // the arms hold for every match of a scan too
        $arms = $this->facts->arms($wholePattern, true);

        // (*ACCEPT) may end the match before the end anchor; \K moves the
        // start of the match, not what the pattern read from the subject
        $subject = $this->accepts ? null : $this->subject($wholePattern, $whole, $arms);

        // \K starts the whole match at the last reset run; (*ACCEPT) cuts it
        // short, and so does a \K the analysis cannot place: only its
        // presence is known then.
        $kept = $this->keeps && !$this->accepts ? $this->keptWhole($wholePattern) : null;
        if (null !== $kept) {
            return new CaptureShape(self::record(0, null, Participation::Always(), $this->facts->of($kept, true), $this->facts->arms($kept, true)), $groups, $this->marks, [], null, $subject);
        }

        if ($this->keeps || $this->accepts) {
            return new CaptureShape(new CaptureGroupShape(0, null, Participation::Always(), 0, null, null), $groups, $this->marks, [], null, $subject);
        }

        // a zero-width first branch wins every single match and not the
        // scan: the whole a scan reads joins the later branches' values
        $scanWhole = null;
        if ([''] === $whole['values']) {
            $scan = $this->facts->of($wholePattern, true);
            if ($scan['values'] !== ['']) {
                $scanWhole = self::record(0, null, Participation::Always(), $scan);
            }
        }

        return new CaptureShape(self::record(0, null, Participation::Always(), $whole, $arms), $groups, $this->marks, [], $scanWhole, $subject);
    }

    /**
     * What the subject holds when a match proves the pattern read all of
     * it: every match starts at the start of the subject and ends at its
     * end, or before a final newline where the end anchor lets one through.
     * Null when the pattern does not pin both ends.
     *
     * @param Facts       $whole what the pattern reads
     * @param list<Facts> $arms  what each of its branches reads
     */
    private function subject(NodeInterface $pattern, array $whole, array $arms): ?CaptureGroupShape
    {
        $end = $this->endOfSubject($pattern);
        if (null === $end || !$this->startsAtSubjectStart($pattern)) {
            return null;
        }

        $newlines = 'end' === $end ? [] : $this->newlines();

        return self::record(0, null, Participation::Always(), $this->followedBy($whole, $newlines), array_map(fn (array $arm): array => $this->followedBy($arm, $newlines), $arms));
    }

    /**
     * What a value reads followed by nothing or by one of the newlines: the
     * newlines hold no letter and no digit, and keep a value truthy.
     *
     * @param Facts        $facts
     * @param list<string> $newlines
     *
     * @return Facts
     */
    private function followedBy(array $facts, array $newlines): array
    {
        if ([] === $newlines) {
            return $facts;
        }

        $values = $facts['values'];
        if (null !== $values) {
            foreach ($facts['values'] as $value) {
                foreach ($newlines as $newline) {
                    $values[] = $value.$newline;
                }
            }
            $values = CaptureFacts::bounded($values);
        }

        $longest = max(array_map(fn (string $newline): int => $this->unicode ? mb_strlen($newline, 'UTF-8') : \strlen($newline), $newlines));

        // a length past PHP_INT_MAX reads as unbounded
        $max = null === $facts['max'] || $facts['max'] > \PHP_INT_MAX - $longest ? null : $facts['max'] + $longest;

        return ['values' => $values, 'max' => $max, 'digitsOnly' => false, 'decimalInt' => false] + $facts;
    }

    /**
     * What $matches[0] holds for a pattern holding \K: the text from the
     * last \K run to the end, on the paths that run one, and the whole span
     * on those that run none. Backtracking past a \K takes its reset back:
     * preg_match('/(?:a\Kb|a)c/', 'ac') writes "ac". Null where a \K sits
     * out of reach of the reading: in a lookaround, in a condition, or in a
     * group a call runs.
     */
    private function keptWhole(NodeInterface $pattern): ?NodeInterface
    {
        $read = $this->kept($pattern);

        return null === $read ? null : self::union(array_values(array_filter($read)), $pattern);
    }

    /**
     * How the node reads where \K moves the start of the match: the text
     * from the last \K it runs to its end, on the paths that run one (null
     * when none does), and what it reads on the paths that run none (null
     * when every path runs one). Null where a \K sits out of reach.
     *
     * @return array{0: NodeInterface|null, 1: NodeInterface|null}|null
     */
    private function kept(NodeInterface $node): ?array
    {
        if (!$this->mayKeep($node)) {
            return [null, $node];
        }

        switch (true) {
            case true === $node instanceof KeepNode:
                return [self::nothing($node), null];
            case true === $node instanceof SequenceNode:
                return $this->keptSequence($node);
            case true === $node instanceof AlternationNode:
                return $this->keptBranches($node->alternatives, $node);
            case true === $node instanceof GroupNode:
                return \in_array($node->type, self::ANCHOR_GROUPS(), true) ? $this->kept($node->child) : null;
            case true === $node instanceof QuantifierNode:
                return $this->keptRepeat($node);
            case true === $node instanceof ConditionalNode:
                return $node->condition instanceof SubroutineNode || !$this->mayKeep($node->condition) ? $this->keptBranches([$node->yes, $node->no], $node) : null;
            case true === ($node instanceof ScriptRunNode && null !== $node->content):
                return $this->kept($node->content);
            default:
                return null;
        }
    }

    /**
     * The last child that runs a \K starts the match; every child after it
     * runs none.
     *
     * @return array{0: NodeInterface|null, 1: NodeInterface|null}|null
     */
    private function keptSequence(SequenceNode $node): ?array
    {
        $reads = [];
        foreach ($node->children as $child) {
            $read = $this->kept($child);
            if (null === $read) {
                return null;
            }
            $reads[] = $read;
        }

        $tails = [];
        // what the children after the one at hand read without a \K
        $after = [];
        for ($index = \count($reads) - 1; $index >= 0; --$index) {
            [$tail, $passing] = $reads[$index];
            if (null !== $tail) {
                array_unshift($tails, new SequenceNode(array_merge([$tail], $after), $node->startPosition, $node->endPosition));
            }

            // a child that always runs a \K hides every earlier one
            if (null === $passing) {
                return [self::union($tails, $node), null];
            }
            array_unshift($after, $passing);
        }

        return [self::union($tails, $node), new SequenceNode($after, $node->startPosition, $node->endPosition)];
    }

    /**
     * @param list<NodeInterface> $branches
     *
     * @return array{0: NodeInterface|null, 1: NodeInterface|null}|null
     */
    private function keptBranches(array $branches, NodeInterface $node): ?array
    {
        $tails = [];
        $passing = [];
        foreach ($branches as $branch) {
            $read = $this->kept($branch);
            if (null === $read) {
                return null;
            }

            [$tails[], $passing[]] = $read;
        }

        return [self::union(array_values(array_filter($tails)), $node), self::union(array_values(array_filter($passing)), $node)];
    }

    /**
     * The last iteration that runs a \K starts the match; every later one
     * runs none. A repeat that never runs reads nothing.
     *
     * @return array{0: NodeInterface|null, 1: NodeInterface|null}|null
     */
    private function keptRepeat(QuantifierNode $node): ?array
    {
        $min = $node->bounds->min ?? 1;
        $max = null === $node->bounds ? 1 : $node->bounds->max;
        if (0 === $max) {
            return [null, self::nothing($node)];
        }

        $read = $this->kept($node->node);
        if (null === $read) {
            return null;
        }

        [$tail, $passing] = $read;
        $start = $node->getStartPosition();
        $end = $node->getEndPosition();

        if (null !== $tail && null !== $passing && 1 !== $max) {
            $tail = new SequenceNode([$tail, new QuantifierNode($passing, null === $max ? '*' : '{0,'.($max - 1).'}', $node->type, $start, $end)], $start, $end);
        }

        switch (true) {
            case true === (null !== $passing):
                $passing = new QuantifierNode($passing, $node->quantifier, $node->type, $start, $end);
                break;
            case true === (0 === $min):
                $passing = self::nothing($node);
                break;
            default:
                $passing = null;
                break;
        }

        return [$tail, $passing];
    }

    /**
     * Whether the node may run a \K: one it holds, or one in a group a call
     * it holds runs. A call of the whole pattern may; (DEFINE) runs nothing
     * by itself, and a recursion test calls nothing.
     *
     * @param array<int, true> $called the groups already followed
     */
    private function mayKeep(NodeInterface $node, array &$called = []): bool
    {
        if ($node instanceof KeepNode) {
            return true;
        }

        if ($node instanceof DefineNode) {
            return false;
        }

        if ($node instanceof SubroutineNode) {
            $groups = $this->groups->groupsCalledBy($node);
            foreach ($groups as $group) {
                if (!isset($called[$id = spl_object_id($group)])) {
                    $called[$id] = true;
                    if ($this->mayKeep($group->child, $called)) {
                        return true;
                    }
                }
            }

            return [] === $groups;
        }

        $children = $node instanceof ConditionalNode && $node->condition instanceof SubroutineNode ? [$node->yes, $node->no] : $node->getChildren();
        foreach ($children as $child) {
            if ($this->mayKeep($child, $called)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The node that reads what any of the nodes reads, null for none.
     *
     * @param list<NodeInterface> $nodes
     */
    private static function union(array $nodes, NodeInterface $at): ?NodeInterface
    {
        $matchSubject610 = \count($nodes);
        switch (true) {
            case 0 === $matchSubject610:
                return null;
            case 1 === $matchSubject610:
                return $nodes[0];
            default:
                return new AlternationNode($nodes, $at->getStartPosition(), $at->getEndPosition());
        }
    }

    /**
     * The newlines "$" and "\Z" match before at the end of the subject,
     * under the newline convention of the pattern.
     *
     * @return non-empty-list<string>
     */
    private function newlines(): array
    {
        switch (true) {
            case 'CR' === $this->newline:
                return ["\r"];
            case 'CRLF' === $this->newline:
                return ["\r\n"];
            case 'ANYCRLF' === $this->newline:
                return ["\r", "\n", "\r\n"];
            case 'ANY' === $this->newline:
                return array_merge(["\r", "\n", "\r\n", "\x0b", "\x0c"], $this->unicode ? ["\u{85}", "\u{2028}", "\u{2029}"] : ["\x85"]);
            case 'NUL' === $this->newline:
                return ["\0"];
            default:
                return ["\n"];
        }
    }

    /**
     * Whether every match of the node starts at the start of the subject:
     * "\A", or "^" without multiline, first on every path. What reads
     * nothing before the anchor leaves the match where it starts. "\G"
     * stands at the offset, and so does /A.
     */
    private function startsAtSubjectStart(NodeInterface $node): bool
    {
        switch (true) {
            case true === $node instanceof AnchorNode:
                return '^' === $node->value && !isset($this->multiline[spl_object_id($node)]);
            case true === $node instanceof AssertionNode:
                return 'A' === $node->value;
            case true === $node instanceof SequenceNode:
                return $this->firstPinned($node->children, \Closure::fromCallable([$this, 'startsAtSubjectStart']));
            case true === $node instanceof AlternationNode:
                return self::every($node->alternatives, \Closure::fromCallable([$this, 'startsAtSubjectStart']));
            case true === $node instanceof GroupNode:
                return \in_array($node->type, self::ANCHOR_GROUPS(), true) && $this->startsAtSubjectStart($node->child);
            case true === $node instanceof QuantifierNode:
                return ($node->bounds->min ?? 0) >= 1 && $this->startsAtSubjectStart($node->node);
            case true === $node instanceof ConditionalNode:
                return $this->startsAtSubjectStart($node->yes) && $this->startsAtSubjectStart($node->no);
            default:
                return false;
        }
    }

    /**
     * Where every match of the node ends: at the end of the subject ('end'),
     * there or before a final newline ('newline'), or anywhere (null). "\z",
     * and "$" under /D, end it; "\Z", and "$" without /D, may leave a
     * newline; under multiline "$" ends a line. What reads nothing after the
     * anchor leaves the match where it ends.
     *
     * @return 'end'|'newline'|null
     */
    private function endOfSubject(NodeInterface $node): ?string
    {
        switch (true) {
            case true === $node instanceof AnchorNode:
                return '$' !== $node->value || isset($this->multiline[spl_object_id($node)]) ? null : ($this->dollarEndOnly ? 'end' : 'newline');
            case true === $node instanceof AssertionNode:
                switch (true) {
                    case 'z' === $node->value:
                        return 'end';
                    case 'Z' === $node->value:
                        return 'newline';
                    default:
                        return null;
                }
                // no break
            case true === $node instanceof SequenceNode:
                return $this->lastPinned(array_reverse($node->children));
            case true === $node instanceof AlternationNode:
                return self::joinEnds(array_map(\Closure::fromCallable([$this, 'endOfSubject']), $node->alternatives));
            case true === $node instanceof GroupNode:
                return \in_array($node->type, self::ANCHOR_GROUPS(), true) ? $this->endOfSubject($node->child) : null;
            case true === $node instanceof QuantifierNode:
                return ($node->bounds->min ?? 0) >= 1 ? $this->endOfSubject($node->node) : null;
            case true === $node instanceof ConditionalNode:
                return self::joinEnds([$this->endOfSubject($node->yes), $this->endOfSubject($node->no)]);
            default:
                return null;
        }
    }

    /**
     * Whether the first child that is pinned, past those that read nothing,
     * comes before any child that reads a character.
     *
     * @param list<NodeInterface>           $children
     * @param callable(NodeInterface): bool $pinned
     */
    private function firstPinned(array $children, callable $pinned): bool
    {
        foreach ($children as $child) {
            if ($pinned($child)) {
                return true;
            }

            if (0 !== $this->facts->lengths($child)[1]) {
                return false;
            }
        }

        return false;
    }

    /**
     * Where the last child that pins the end does, past those that read
     * nothing, read from the last child back.
     *
     * @param list<NodeInterface> $children from the last
     *
     * @return 'end'|'newline'|null
     */
    private function lastPinned(array $children): ?string
    {
        foreach ($children as $child) {
            $end = $this->endOfSubject($child);
            if (null !== $end) {
                return $end;
            }

            if (0 !== $this->facts->lengths($child)[1]) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param list<'end'|'newline'|null> $ends
     *
     * @return 'end'|'newline'|null
     */
    private static function joinEnds(array $ends): ?string
    {
        if ([] === $ends || \in_array(null, $ends, true)) {
            return null;
        }

        return \in_array('newline', $ends, true) ? 'newline' : 'end';
    }

    /**
     * array_all() of PHP 8.4.
     *
     * @param list<NodeInterface>           $nodes
     * @param callable(NodeInterface): bool $test
     */
    private static function every(array $nodes, callable $test): bool
    {
        foreach ($nodes as $node) {
            if (!$test($node)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The record of a group, or of the whole match, from what it reads.
     *
     * @param Facts       $facts
     * @param list<Facts> $arms  what each way it is set reads
     */
    private static function record(int $number, ?string $name, Participation $participation, array $facts, array $arms = []): CaptureGroupShape
    {
        return new CaptureGroupShape(
            $number,
            $name,
            $participation,
            $facts['min'],
            $facts['max'],
            $facts['values'],
            $facts['nonFalsy'],
            $facts['digitsOnly'],
            $facts['decimalInt'],
            $facts['lowercase'],
            $facts['uppercase'],
            self::arms($number, $name, $participation, $facts, $arms),
        );
    }

    /**
     * Marks the nodes the scan reaches before any part of the pattern may
     * have read a character: everything below a node, and past a sibling
     * only while every earlier sibling reads nothing.
     */
    private function collectAtStart(NodeInterface $node): void
    {
        $this->facts->markAtStart($node);

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $this->collectAtStart($child);
                if (0 !== ($this->facts->lengths($child)[1] ?? 1)) {
                    return;
                }
            }

            return;
        }

        foreach ($node->getChildren() as $child) {
            $this->collectAtStart($child);
        }
    }

    /**
     * Marks the nodes nothing in the pattern follows: the last child of a
     * sequence, every branch of an alternation, the child of a group. A
     * repeated node may be followed by its own next iteration.
     */
    private function collectAtEnd(NodeInterface $node): void
    {
        $this->facts->markAtEnd($node);

        if ($node instanceof SequenceNode) {
            if ([] !== $node->children) {
                $this->collectAtEnd($node->children[array_key_last($node->children)]);
            }

            return;
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                $this->collectAtEnd($alternative);
            }

            return;
        }

        if ($node instanceof GroupNode) {
            $this->collectAtEnd($node->child);
        }
    }

    private function reset(): void
    {
        $this->next = 1;
        $this->occurrences = [];
        $this->returned = [];
        $this->marks = [];
        $this->accepts = false;
        $this->acceptsMet = 0;
        $this->cut = false;
        $this->assertionDepth = 0;
        $this->keeps = false;
        $this->discardedDepth = 0;
    }

    /**
     * Reads what the whole pattern turns on: UCP, calls, the newline
     * convention.
     */
    private function scan(NodeInterface $node): void
    {
        if ($node instanceof PcreVerbNode && 'UCP' === $node->name) {
            $this->ucp = true;
        }

        if ($node instanceof PcreVerbNode && \in_array($node->name, self::NEWLINE_VERBS, true)) {
            $this->newline = $node->name;
        }

        if ($node instanceof SubroutineNode) {
            $this->hasCalls = true;
        }

        foreach ($node->getChildren() as $child) {
            $this->scan($child);
        }
    }

    /**
     * Marks the nodes the engine reads under an option, "i" or "m", and
     * returns whether the option holds after the node. As in PCRE, a bare
     * "(?i)" holds to the end of its group, the following branches
     * included; a scoped "(?i:...)" holds inside; any group, like a
     * conditional, gives back at its end what held at its start.
     *
     * @param \Closure(NodeInterface): void $mark
     */
    private function collectOption(NodeInterface $node, bool $on, string $option, \Closure $mark): bool
    {
        if ($node instanceof GroupNode && GroupType::InlineFlags() === $node->type && null !== $node->flags) {
            $inside = self::optionAfter($on, $node->flags, $option);
            // a bare "(?i)" spans its flags and three bytes, a scoped "(?i:)" one more
            if ($node->getEndPosition() - $node->getStartPosition() === \strlen($node->flags) + 3) {
                return $inside;
            }

            $this->collectOption($node->child, $inside, $option, $mark);

            return $on;
        }

        if ($on) {
            $mark($node);
        }

        $carried = $on;
        foreach ($node->getChildren() as $child) {
            $carried = $this->collectOption($child, $carried, $option, $mark);
        }

        return $node instanceof SequenceNode || $node instanceof AlternationNode ? $carried : $on;
    }

    /**
     * Whether an option holds after inline flags such as "i", "-i", "^" or
     * "i-i", when it held before them.
     */
    private static function optionAfter(bool $on, string $flags, string $option): bool
    {
        if (0 === strncmp($flags, '^', strlen('^'))) {
            $on = false;
            $flags = (string) substr($flags, 1);
        }

        [$set, $unset] = explode('-', $flags, 2) + [1 => ''];

        return false === strpos($unset, $option) && ($on || false !== strpos($set, $option));
    }

    /**
     * What the root splits on, in pattern order: the alternations holding
     * capturing groups that it reaches through sequences and groups that
     * neither capture nor repeat, a `?` on one of them making it optional,
     * then the conditional groups holding capturing groups reached the same
     * way, then the optional groups holding two capturing groups or more,
     * each as long as the product of their cases stays within MAX_CASES.
     * An alternation or a conditional group that shares its `?` with
     * another node splits on none. Empty when a branch reset is in the way.
     *
     * @return list<array{choice: AlternationNode|ConditionalNode|QuantifierNode, optional: QuantifierNode|null, path: array<int, true>}>
     */
    private function split(NodeInterface $pattern): array
    {
        $reached = self::reach($pattern, null, []);
        if ($reached['blocked']) {
            return [];
        }

        // a `?` two nodes share is run or skipped for both: neither splits alone
        $optionals = [];
        foreach ($reached['found'] as $split) {
            if (null !== $split['optional']) {
                $optionals[spl_object_id($split['optional'])] = ($optionals[spl_object_id($split['optional'])] ?? 0) + 1;
            }
        }

        $chosen = [];
        $cases = 1;
        foreach (self::SPLIT_KINDS as $kind) {
            foreach ($reached['found'] as $index => $split) {
                $count = \count(self::branches($split['choice'])) + (null === $split['optional'] ? 0 : 1);
                if ($split['choice'] instanceof $kind && 1 === ($optionals[spl_object_id($split['optional'] ?? $split['choice'])] ?? 1) && $cases * $count <= self::MAX_CASES) {
                    $chosen[$index] = $split;
                    $cases *= $count;
                }
            }
        }
        ksort($chosen);

        return array_values($chosen);
    }

    /**
     * The nodes holding capturing groups that the node reaches through
     * sequences and groups that do not repeat: alternations,
     * conditional groups, and optional groups holding two capturing groups
     * or more, those holding neither an alternation nor a conditional group
     * reached the same way; blocked when a branch reset holding capturing
     * groups is on the way, which prevents the split.
     *
     * @param array<int, true> $path
     *
     * @return array{blocked: bool, found: list<array{choice: AlternationNode|ConditionalNode|QuantifierNode, optional: QuantifierNode|null, path: array<int, true>}>}
     */
    private static function reach(NodeInterface $node, ?QuantifierNode $optional, array $path): array
    {
        $path[spl_object_id($node)] = true;

        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            return ['blocked' => false, 'found' => self::captures($node) ? [['choice' => $node, 'optional' => $optional, 'path' => $path]] : []];
        }

        if ($node instanceof GroupNode && GroupType::BranchReset() === $node->type) {
            return ['blocked' => self::captures($node), 'found' => []];
        }

        if ($node instanceof GroupNode && \in_array($node->type, self::PATH_GROUPS(), true)) {
            return self::reach($node->child, $optional, $path);
        }

        if (null === $optional && $node instanceof QuantifierNode && $node->node instanceof GroupNode && self::isOptional($node)) {
            if (\in_array($node->node->type, self::PATH_GROUPS(), true)) {
                // A branch reset inside blocks a split there, not the one on the group itself.
                $reached = self::reach($node->node, $node, $path);
                if (!$reached['blocked'] && [] !== $reached['found']) {
                    return $reached;
                }
            }

            // Run or skipped, the group sets its groups together: split when it holds more than one.
            $splits = \in_array($node->node->type, self::PATH_GROUPS(), true) && self::countCaptures($node->node) > 1;

            return ['blocked' => false, 'found' => $splits ? [['choice' => $node, 'optional' => $node, 'path' => $path]] : []];
        }

        $found = [];
        foreach ($node instanceof SequenceNode ? $node->children : [] as $child) {
            $reached = self::reach($child, $optional, $path);
            if ($reached['blocked']) {
                return $reached;
            }

            $found = array_merge($found, $reached['found']);
        }

        return ['blocked' => false, 'found' => $found];
    }

    /**
     * The branches a split node gives a case each: the alternatives of an
     * alternation, the two branches of a conditional group, the group of
     * an optional quantifier (the case where it runs).
     *
     * @param AlternationNode|ConditionalNode|QuantifierNode $node
     *
     * @return list<NodeInterface>
     */
    private static function branches($node): array
    {
        switch (true) {
            case true === $node instanceof AlternationNode:
                return $node->alternatives;
            case true === $node instanceof ConditionalNode:
                return [$node->yes, $node->no];
            default:
                return [$node->node];
        }
    }

    private static function isOptional(QuantifierNode $node): bool
    {
        $bounds = $node->bounds;

        return null !== $bounds && 0 === $bounds->min && 1 === $bounds->max;
    }

    private static function countCaptures(NodeInterface $node): int
    {
        $count = $node instanceof GroupNode && (GroupType::Capturing() === $node->type || GroupType::Named() === $node->type) ? 1 : 0;
        foreach ($node->getChildren() as $child) {
            $count += self::countCaptures($child);
        }

        return $count;
    }

    private static function captures(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode && (GroupType::Capturing() === $node->type || GroupType::Named() === $node->type)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::captures($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The node as the selected case reads it: each split node replaced by
     * the branch the case takes (a conditional group by its branch alone,
     * its condition left out, which only widens what the case reads), its
     * optional quantifier by its group, or dropped (null) when the case
     * takes no branch. Only the nodes between the root and the split nodes
     * are rebuilt.
     */
    private function rebuild(NodeInterface $node): ?NodeInterface
    {
        $selection = $this->selection;
        if (null === $selection || !isset($selection['path'][$id = spl_object_id($node)])) {
            return $node;
        }

        $selected = $selection['nodes'][$id] ?? null;
        if (null !== $selected && $node === $selected['optional']) {
            return null === $selected['branch'] ? null : $this->rebuild($selected['optional']->node);
        }

        if (null !== $selected && $node === $selected['choice']) {
            return $selected['branch'];
        }

        switch (true) {
            case true === $node instanceof SequenceNode:
                return new SequenceNode(array_filter(array_map(\Closure::fromCallable([$this, 'rebuild']), $node->children), static fn (?NodeInterface $child): bool => null !== $child), $node->startPosition, $node->endPosition);
            case true === $node instanceof GroupNode:
                return new GroupNode($this->rebuild($node->child) ?? self::nothing($node->child), $node->type, $node->name, $node->flags, $node->startPosition, $node->endPosition, $node->usePythonSyntax, $node->scannedGroups);
            default:
                return $node;
        }
    }

    /**
     * An empty sequence where the node stood: what a case reads in place of
     * the optional group it skips.
     */
    private static function nothing(NodeInterface $node): SequenceNode
    {
        return new SequenceNode([], $node->getStartPosition(), $node->getStartPosition());
    }

    /**
     * @param int<1, max>                                                                                                                                                                                                                                    $number
     * @param list<array{name: ?string, never: bool, after_accept: bool, open_at_accept: bool, min: int, max: int|null, values: list<string>|null, nonFalsy: bool, digitsOnly: bool, decimalInt: bool, lowercase: bool, uppercase: bool, arms: list<Facts>}> $occurrences
     * @param bool                                                                                                                                                                                                                                           $returned    a call that may run returns the group
     */
    private function group(int $number, array $occurrences, bool $guaranteed, bool $returned): CaptureGroupShape
    {
        // A branch reset number takes the name any of its branches gives:
        // PCRE refuses two different names for one number.
        $name = null;
        foreach ($occurrences as $occurrence) {
            $name ??= $occurrence['name'];
        }

        $set = array_values(array_filter($occurrences, static fn (array $occurrence): bool => false === $occurrence['never']));

        $beforeAnyAccept = [] !== $set && !\in_array(true, array_map(
            static fn (array $occurrence): bool => $occurrence['after_accept'],
            $set,
        ), true);

        switch (true) {
            case true === ([] === $set):
                $participation = Participation::Never();
                break;
            case true === ($guaranteed && $beforeAnyAccept):
                $participation = Participation::Always();
                break;
            default:
                $participation = Participation::MayBeUnset();
                break;
        }

        $join = ['min' => null, 'max' => 0, 'values' => [], 'nonFalsy' => [] !== $set, 'digitsOnly' => [] !== $set, 'decimalInt' => [] !== $set, 'lowercase' => [] !== $set, 'uppercase' => [] !== $set];
        foreach ([] === $set ? $occurrences : $set as $occurrence) {
            $join = [
                'min' => null === $join['min'] ? $occurrence['min'] : min($join['min'], $occurrence['min']),
                'max' => null === $join['max'] || null === $occurrence['max'] ? null : max($join['max'], $occurrence['max']),
                // Joined one branch at a time, so a reset of many branches
                // stops at the first join past the bounds.
                'values' => null === $join['values'] || null === $occurrence['values'] ? null : CaptureFacts::bounded(array_values(array_unique(array_merge($join['values'], $occurrence['values'])))),
                'nonFalsy' => $join['nonFalsy'] && $occurrence['nonFalsy'],
                'digitsOnly' => $join['digitsOnly'] && $occurrence['digitsOnly'],
                'decimalInt' => $join['decimalInt'] && $occurrence['decimalInt'],
                'lowercase' => $join['lowercase'] && $occurrence['lowercase'],
                'uppercase' => $join['uppercase'] && $occurrence['uppercase'],
            ];
        }

        $values = $join['values'];

        if (\in_array(true, array_column($occurrences, 'open_at_accept'), true)) {
            // A group (*ACCEPT) leaves open holds what it read so far: any
            // string, '' among them, which covers a group a call returns
            // written unset.
            return new CaptureGroupShape($number, $name, $participation, 0, null, null);
        }

        $arms = [];
        foreach ($set as $occurrence) {
            $arms = array_merge($arms, $occurrence['arms']);
        }

        $record = self::record($number, $name, $participation, ['min' => $join['min'] ?? 0, 'values' => [] === $set ? null : $values] + $join, $arms);

        // A group a call returns may be written unset (see walkReturned()).
        return $returned
            ? new CaptureGroupShape($number, $name, $participation, $record->minLength, $record->maxLength, $record->values, $record->nonFalsy, $record->digitsOnly, $record->decimalInt, $record->lowercase, $record->uppercase, $record->arms, true)
            : $record;
    }

    /**
     * The shape of each arm, when their join loses what they say: the join
     * holds no value set, and an arm holds one, or the digit fact the join
     * lacks; or an arm holds a decimal or a letter-case fact the join
     * lacks. Arms that read the same count once; past MAX_ARMS, the join
     * stands.
     *
     * @param Facts       $join what every arm reads together
     * @param list<Facts> $arms
     *
     * @return list<CaptureGroupShape>
     */
    private static function arms(int $number, ?string $name, Participation $participation, array $join, array $arms): array
    {
        if (null !== $join['values']) {
            return [];
        }

        $shapes = [];
        $telling = false;
        foreach ($arms as $arm) {
            $telling = $telling
                || (!$join['digitsOnly'] && (null !== $arm['values'] || $arm['digitsOnly']))
                || ($arm['decimalInt'] && !$join['decimalInt'])
                || ($arm['lowercase'] && !$join['lowercase'])
                || ($arm['uppercase'] && !$join['uppercase']);
            $shapes[serialize($arm)] = self::record($number, $name, $participation, $arm);
        }

        return $telling && \count($shapes) > 1 && \count($shapes) <= self::MAX_ARMS ? array_values($shapes) : [];
    }

    /**
     * Walks the tree in the order PCRE numbers groups, and returns the
     * numbers of the groups set whenever the node matches.
     *
     * @return array<int, true>
     */
    private function walk(NodeInterface $node, bool $never): array
    {
        $selected = null === $this->selection ? null : $this->selection['nodes'][spl_object_id($node)] ?? null;
        if (null !== $selected && ($node === $selected['choice'] || $node === $selected['optional'])) {
            return $this->walkSelected($node, $selected, $never);
        }

        // A verb or \K in a branch the case leaves out never runs, unless a call runs it.
        $runs = 0 === $this->discardedDepth || $this->hasCalls;

        if ($runs && $node instanceof PcreVerbNode) {
            $this->readVerb($node, $never);
        }

        if ($runs && $node instanceof KeepNode) {
            $this->keeps = true;
        }

        if ($node instanceof DefineNode) {
            $this->walk($node->content, true);
        }

        switch (true) {
            case true === $node instanceof GroupNode:
                return $this->walkGroup($node, $never);
            case true === $node instanceof AlternationNode:
                return self::intersect(array_map(fn (NodeInterface $branch): array => $this->walk($branch, $never), $node->alternatives));
            case true === $node instanceof SequenceNode:
                return array_replace([], ...array_map(fn (NodeInterface $child): array => $this->walk($child, $never), $node->children));
            case true === $node instanceof QuantifierNode:
                return $this->walkQuantifier($node, $never);
            case true === $node instanceof ConditionalNode:
                return $this->walkConditional($node, $never);
            case true === ($node instanceof ScriptRunNode && null !== $node->content):
                return $this->walk($node->content, $never);
            case true === $node instanceof SubroutineNode:
                return $this->walkReturned($node, $never);
            case true === $node instanceof BackrefNode:
                return $this->walkReference($node, $never);
            default:
                return [];
        }
    }

    /**
     * A back reference that matched proves its group set: a reference to
     * an unset group never matches, preg_match('/(a)?b\1/', 'b') is 0. Not
     * past an (*ACCEPT) that may have ended the match first, nor for a
     * name several groups share.
     *
     * @return array<int, true>
     */
    private function walkReference(BackrefNode $node, bool $never): array
    {
        $numbers = [];
        foreach ($this->groups->groupsReferencedBy($node) as $group) {
            $numbers[$this->groups->numberOf($group) ?? 0] = true;
        }

        $number = array_key_first($numbers);

        return $never || $this->cut || 1 !== \count($numbers) || null === $number || 0 === $number ? [] : [$number => true];
    }

    /**
     * Walks the split node, or the optional quantifier around it, in the
     * selected case: the branch it takes as usual, the others numbered but
     * never set. The condition of a conditional group runs in every case,
     * and holds in the case of its yes branch.
     *
     * @param array{choice: AlternationNode|ConditionalNode|QuantifierNode, branch: NodeInterface|null, optional: QuantifierNode|null} $selection
     * @param AlternationNode|ConditionalNode|QuantifierNode                                                                           $node
     *
     * @return array<int, true>
     */
    private function walkSelected($node, array $selection, bool $never): array
    {
        $taken = $node === $selection['optional'] && null !== $selection['branch'] ? $selection['optional']->node : $selection['branch'];
        $guaranteed = $node instanceof ConditionalNode ? $this->walkCondition($node, $never, $node->yes === $taken) : [];

        // In order: the branches before the one taken number their groups first.
        foreach (self::branches($node) as $branch) {
            if ($branch === $taken) {
                $guaranteed += $this->walk($branch, $never);

                continue;
            }

            ++$this->discardedDepth;
            $this->walk($branch, true);
            --$this->discardedDepth;
        }

        return $guaranteed;
    }

    /**
     * @return array<int, true>
     */
    private function walkGroup(GroupNode $node, bool $never): array
    {
        if (GroupType::BranchReset() === $node->type) {
            // Each branch numbers its groups from the same base.
            $base = $this->next;
            $end = $base;
            $sets = [];
            foreach ($node->child instanceof AlternationNode ? $node->child->alternatives : [$node->child] as $branch) {
                $this->next = $base;
                $sets[] = $this->walk($branch, $never);
                $end = max($end, $this->next);
            }
            $this->next = $end;

            return self::intersect($sets);
        }

        if (GroupType::Capturing() === $node->type || GroupType::Named() === $node->type) {
            $number = $this->next++;
            if ($never) {
                // A group no match sets holds no value: its lengths are all it says.
                [$min, $max] = $this->facts->lengths($node->child);
                $read = ['min' => $min, 'max' => $max, 'values' => null, 'nonFalsy' => false, 'digitsOnly' => false, 'decimalInt' => false, 'lowercase' => false, 'uppercase' => false, 'arms' => []];
            } else {
                $read = $this->facts->of($node->child, true);
                // each way the group is set: each branch of what it reads, or the group as a whole
                $read += ['arms' => $this->facts->arms($node->child, true) ?: [$read]];
            }
            $occurrence = \count($this->occurrences[$number] ?? []);
            $this->occurrences[$number][$occurrence] = ['name' => $node->name, 'never' => $never, 'after_accept' => $this->cut, 'open_at_accept' => false] + $read;

            $met = $this->acceptsMet;
            $guaranteed = [$number => true] + $this->walk($node->child, $never);
            // an (*ACCEPT) inside that may end the match leaves the group open
            $this->occurrences[$number][$occurrence]['open_at_accept'] = $this->acceptsMet > $met;

            return $guaranteed;
        }

        if (\in_array($node->type, self::NEGATIVE_LOOKAROUNDS(), true)) {
            // PCRE discards what a negative assertion captured.
            $this->walk($node->child, true);

            return [];
        }

        $guaranteed = \in_array($node->type, self::ASSERTIONS(), true) ? $this->walkAssertion($node->child, $never) : $this->walk($node->child, $never);

        return \in_array($node->type, self::TRANSPARENT_GROUPS(), true) ? $guaranteed : [];
    }

    /**
     * A call that returns groups, "(?1(2))" in PCRE2 10.47, sets them as the
     * group it runs does: in /(?(DEFINE)((Sat)urday))(?1(2)),\2/ group 2
     * holds 'Sat'. No match is sure to set them.
     *
     * Where the interpreter of the target keeps what a call captured in the
     * groups inside the called one, every call returns those groups: the
     * JIT gives them back, so they may hold what their body reads, or keep
     * what they held. The called group itself is set by no call.
     *
     * The interpreter of PCRE2 10.47 to 10.49 counts a group the call
     * returns once the call set a later group, the returned one set or not:
     * PHP then writes it unset where no later group is set (PCRE2#1048).
     * From 10.50 it counts the group only where it is set, as the JIT does:
     * judged for such a release, the group is never written unset.
     *
     * @return array<int, true>
     */
    private function walkReturned(SubroutineNode $node, bool $never): array
    {
        $returned = $this->groups->groupsReturnedBy($node);
        if (!$never && true !== (($nullsafeVariable1 = $this->target) ? $nullsafeVariable1->supports(PcreFeature::ReturnedGroupsCountedWhereSet()) : null)) {
            foreach ($returned as ['number' => $number]) {
                $this->returned[$number] = true;
            }
        }

        if (true === (($nullsafeVariable2 = $this->target) ? $nullsafeVariable2->keepsCallCaptures() : null)) {
            foreach ($this->groups->groupsCalledBy($node) as $called) {
                foreach (self::capturingGroupsIn($called->child) as $group) {
                    $number = $this->groups->numberOf($group);
                    if (null !== $number && $number > 0) {
                        $returned[] = ['number' => $number, 'group' => $group];
                    }
                }
            }
        }

        foreach ($returned as ['number' => $number, 'group' => $group]) {
            $read = $this->facts->of($group->child, true);
            $read += ['arms' => $this->facts->arms($group->child, true) ?: [$read]];
            $this->occurrences[$number][] = ['name' => $group->name, 'never' => $never, 'after_accept' => $this->cut, 'open_at_accept' => false] + $read;
        }

        return [];
    }

    /**
     * The capturing groups a node holds, at any depth.
     *
     * @return list<GroupNode>
     */
    private static function capturingGroupsIn(NodeInterface $node): array
    {
        $groups = $node instanceof GroupNode && (GroupType::Capturing() === $node->type || GroupType::Named() === $node->type) ? [$node] : [];
        foreach ($node->getChildren() as $child) {
            $groups = array_merge($groups, self::capturingGroupsIn($child));
        }

        return $groups;
    }

    /**
     * @return array<int, true>
     */
    private function walkQuantifier(QuantifierNode $node, bool $never): array
    {
        $bounds = $node->bounds;
        if (null !== $bounds && 0 === $bounds->max) {
            $this->walk($node->node, true);

            return [];
        }

        $guaranteed = $this->walk($node->node, $never);

        return null !== $bounds && $bounds->min > 0 ? $guaranteed : [];
    }

    /**
     * @return array<int, true>
     */
    private function walkConditional(ConditionalNode $node, bool $never): array
    {
        $this->walkCondition($node, $never, null);

        return self::intersect([$this->walk($node->yes, $never), $this->walk($node->no, $never)]);
    }

    /**
     * Walks the condition of a conditional group, read as holding, failing,
     * or either (null), and returns the groups it sets whenever it reads so.
     * An assertion keeps what it captured when its body matched: a positive
     * one where it holds, a negative one where it fails, as in
     * preg_match('/(?(?!(a))x|a)/', 'a') -> ["a","a"].
     *
     * @return array<int, true>
     */
    private function walkCondition(ConditionalNode $node, bool $never, ?bool $holds): array
    {
        $assertion = self::assertionOf($node->condition);
        if (null === $assertion) {
            $this->walk($node->condition, $never);

            return [];
        }

        if (null === $holds) {
            $this->walkAssertion($assertion->child, $never);

            return [];
        }

        if ($holds !== \in_array($assertion->type, self::POSITIVE_LOOKAROUNDS(), true)) {
            // Its body did not match: PCRE discards what it captured.
            $this->walkAssertion($assertion->child, true);

            return [];
        }

        return $this->walkAssertion($assertion->child, $never);
    }

    /**
     * Walks the body of an assertion: an (*ACCEPT) there ends the
     * assertion, and leaves unset only the groups after it inside.
     *
     * @return array<int, true>
     */
    private function walkAssertion(NodeInterface $body, bool $never): array
    {
        $cut = $this->cut;
        ++$this->assertionDepth;
        $guaranteed = $this->walk($body, $never);
        --$this->assertionDepth;
        $this->cut = $cut;

        return $guaranteed;
    }

    /**
     * The assertion a condition tests, after the callouts the parser lets
     * come before it, as in (?(?C1)(?=a)...); null for a condition that is
     * no assertion, such as a group number.
     */
    private static function assertionOf(NodeInterface $condition): ?GroupNode
    {
        $assertion = $condition instanceof SequenceNode && [] !== $condition->children ? $condition->children[array_key_last($condition->children)] : $condition;

        return $assertion instanceof GroupNode && \in_array($assertion->type, array_merge(self::POSITIVE_LOOKAROUNDS(), self::NEGATIVE_LOOKAROUNDS()), true) ? $assertion : null;
    }

    /**
     * Reads a verb the walk meets. An (*ACCEPT) in a part no match runs
     * there, (DEFINE), {0}, a branch the case leaves out, a negative
     * assertion, ends nothing the match sees, even when a call runs it: it
     * then ends the call. One in a positive assertion ends the assertion.
     */
    private function readVerb(PcreVerbNode $node, bool $never): void
    {
        $verb = $node->name;
        $name = $node->argument;

        if ('ACCEPT' === $verb && !$never) {
            $this->cut = true;
            if (0 === $this->assertionDepth) {
                $this->accepts = true;
                ++$this->acceptsMet;
            }
        }

        if (null !== $name && '' !== $name && \in_array($verb, self::MARK_VERBS, true) && !\in_array($name, $this->marks, true)) {
            $this->marks[] = $name;
        }
    }

    /**
     * @param array<array<int, true>> $sets
     *
     * @return array<int, true>
     */
    private static function intersect(array $sets): array
    {
        return [] === $sets ? [] : (1 === \count($sets) ? $sets[\array_key_first($sets)] : \array_intersect_key(...$sets));
    }
}
