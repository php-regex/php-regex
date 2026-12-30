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

namespace PHPRegex\Optimizer;

use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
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
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\WordEdge;

/**
 * Transforms the AST to apply optimizations, returning a new, simplified AST.
 *
 * The rewriter walks the tree and decides where each rewrite applies; a
 * part for each family of rewrites does the work: ClassRewrites for the
 * character classes, MemberRewrites for the members of one and the branches
 * of one character, RepeatRewrites for counted runs and quantifiers,
 * AlternationRewrites for duplicate and shared alternatives,
 * PossessiveRewrites for possessive repeats, FlagRewrites for the flags of
 * the pattern. They are built once, with the options, and share one
 * RewriteState, the modes of the pattern visited and the rewrites made.
 *
 * @extends AbstractNodeVisitor<Node\NodeInterface>
 *
 * @internal
 */
final class Rewriter extends AbstractNodeVisitor
{
    /*
     * The kinds of rewrite, as OptimizationResult::$changes names them.
     */
    public const DIGITS = 'Wrote [0-9] as \\d.';
    public const CLASS_MEMBERS = 'Sorted and merged the members of a class.';
    public const ALTERNATION_TO_CLASS = 'Wrote an alternation of single characters as a class.';
    public const MERGED_CLASSES = 'Merged the classes of an alternation into one.';
    public const DUPLICATE_ALTERNATIVE = 'Removed an alternative written twice.';
    public const FACTORED_PREFIX = 'Factored out the start the alternatives share.';
    public const FACTORED_SUFFIX = 'Factored out the end the alternatives share.';
    public const GROUP_REMOVED = 'Removed a group that changes nothing.';
    public const RUN_COUNTED = 'Wrote a run of the same item as a count.';
    public const SHORT_QUANTIFIER = 'Wrote a quantifier in its short form.';
    public const COUNT_OF_ONE = 'Removed a quantifier that repeats once.';
    public const REPEAT_OF_ZERO = 'Removed an item repeated zero times.';
    public const POSSESSIVE = 'Made a quantifier possessive where nothing after it takes back what it matched.';
    public const UNUSED_FLAG = 'Removed a flag nothing in the pattern reads.';
    public const RESPELLED = 'Wrote a character without a backslash it does not need.';
    public const COVERED_MEMBER = 'Removed a member of a class the others hold.';
    public const CLASS_OF_ONE = 'Wrote a class of one member without its brackets.';

    /**
     * The groups whose branches say more than what to match.
     */
    private const GROUPS_THAT_READ_THEIR_BRANCHES = [GroupType::BranchReset, GroupType::LookbehindPositive, GroupType::LookbehindNegative, GroupType::ScanSubstring];

    private bool $isInsideQuantifier = false;

    /**
     * Whether a quantifier may be made possessive here: the option is on,
     * and no "U" makes a plain quantifier lazy, as
     * PossessiveRewrites::keepsRepeatsGreedy() reads it.
     */
    private bool $possessify = false;

    private readonly RewriteState $state;

    private readonly ClassRewrites $classRewrites;

    private readonly AlternationRewrites $alternationRewrites;

    private readonly RepeatRewrites $repeatRewrites;

    private readonly PossessiveRewrites $possessiveRewrites;

    private readonly FlagRewrites $flagRewrites;

    private readonly MemberRewrites $memberRewrites;

    private readonly bool $simplifies;

    /**
     * Whether the class visited next is an alternative, which keeps its
     * brackets until the classes beside it are merged with it.
     */
    private bool $isAlternative = false;

    /**
     * Whether the group visited next is all that the pattern, a branch or a
     * group holds: its own branches are then theirs.
     */
    private bool $isWhole = false;

    /**
     * Whether the group visited next, or the one its repeat holds, stands
     * after a reference a digit would go on.
     */
    private bool $followsAReference = false;

    /**
     * Whether the alternation visited next is what a group in
     * GROUPS_THAT_READ_THEIR_BRANCHES holds: a branch that is a group keeps
     * its brackets, "(?|(?:(a)|(b))|(c))" having two branches.
     */
    private bool $branchesAreRead = false;

    /**
     * The sequences rewritten, and the words they became, their items read
     * with those beside them: once out of their group, the first and the last
     * stand beside others alone.
     *
     * @var \WeakMap<NodeInterface, true>
     */
    private \WeakMap $itemsRead;

    /**
     * @param int             $minQuantifierCount how many repetitions of an item become a
     *                                            count, at least 2, as OptimizerOptions
     *                                            checks
     * @param bool            $skippableGroups    whether a group repeated from zero may be
     *                                            made possessive, as any other repeat: the
     *                                            check of the result refuses one after a
     *                                            repeated character that gives back, and
     *                                            the rewrite is then made again without
     * @param bool            $simplify           whether what says nothing goes, for a target that is named: a
     *                                            member of a class the others hold, a class around one member,
     *                                            an "i" no letter reads, an item before its own repeat,
     *                                            a group that holds nothing together
     * @param PcreTarget|null $target             what the pattern is read for, null where that is not known
     */
    public function __construct(
        bool $optimizeDigits = true,
        bool $ranges = true,
        bool $canonicalizeCharClasses = true,
        /**
         * Whether to automatically convert greedy quantifiers to possessive
         * when followed by a disjoint character set. This is safe in most cases
         * but can change semantics when backreferences are involved.
         * Default is false to ensure semantic preservation.
         */
        private readonly bool $possessive = false,
        /**
         * Whether to perform string-based alternation factorization.
         * This can make verbose (/x) patterns harder to read.
         */
        private readonly bool $factorize = false,
        int $minQuantifierCount = 4,
        bool $skippableGroups = true,
        bool $simplify = false,
        ?PcreTarget $target = null,
    ) {
        $this->simplifies = $simplify && null !== $target;
        $this->state = new RewriteState();
        $this->classRewrites = new ClassRewrites($this->state, $optimizeDigits, $ranges, $canonicalizeCharClasses);
        $this->memberRewrites = new MemberRewrites($this->state, $this->simplifies, $target);
        $this->alternationRewrites = new AlternationRewrites($this->state);
        $this->repeatRewrites = new RepeatRewrites($this->state, $minQuantifierCount, $this->simplifies);
        $this->possessiveRewrites = new PossessiveRewrites($this->state, $this->repeatRewrites, $skippableGroups);
        $this->flagRewrites = new FlagRewrites();
        $this->itemsRead = new \WeakMap();
        // Read again from the flags of each pattern visited whole.
        $this->possessify = $possessive;
    }

    #[\Override]
    public function visitRegex(RegexNode $node): NodeInterface
    {
        $this->state->start($node, $this->flagRewrites->containsInlineFlags($node->pattern));
        $this->possessiveRewrites->start($node);
        $this->memberRewrites->start($node);
        $this->isAlternative = false;
        $this->isWhole = self::mayLeaveAGroup($node->pattern);
        $this->branchesAreRead = false;
        $this->possessify = $this->possessive && !$this->state->lazyByDefault && !PossessiveRewrites::keepsRepeatsGreedy($node->pattern);
        $optimizedPattern = $node->pattern->accept($this);

        // Remove useless flags
        $optimizedFlags = $this->flagRewrites->removeUselessFlags($node->flags, $optimizedPattern, $this->simplifies);
        if ($optimizedFlags !== $node->flags) {
            $this->state->changed(self::UNUSED_FLAG);
        }

        if ($optimizedPattern === $node->pattern && $optimizedFlags === $node->flags) {
            return $node;
        }

        return new RegexNode($optimizedPattern, $optimizedFlags, $node->delimiter, $node->startPosition, $node->endPosition, WordEdge::sourceOf($node));
    }

    /**
     * The kinds of rewrite the last pattern visited went through, each
     * once, in the order first made.
     *
     * @return list<string>
     */
    public function changes(): array
    {
        return $this->state->changes();
    }

    /**
     * Whether the rewrite of the last pattern visited made a group
     * repeated from zero possessive, which the engine may then skip
     * without backtracking into it.
     */
    public function madeSkippableGroup(): bool
    {
        return $this->possessiveRewrites->madeSkippableGroup();
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): NodeInterface
    {
        $optimizedAlts = [];
        $hasChanged = false;
        $branchesAreRead = $this->branchesAreRead;
        $this->branchesAreRead = false;

        foreach ($node->alternatives as $alt) {
            $this->isAlternative = $alt instanceof CharClassNode;
            $this->isWhole = !$branchesAreRead && self::mayLeaveAGroup($alt);
            $optimizedAlt = $alt->accept($this);

            if ($optimizedAlt instanceof AlternationNode) {
                array_push($optimizedAlts, ...$optimizedAlt->alternatives);
                $hasChanged = true;
            } else {
                $optimizedAlts[] = $optimizedAlt;
            }

            if ($optimizedAlt !== $alt) {
                $hasChanged = true;
            }
        }

        // A class of all but one type is the other type, "[^\d]" being "\D",
        // which the branches beside it are read with.
        $bareAlts = array_map(fn (NodeInterface $alternative): NodeInterface => $alternative instanceof CharClassNode && $alternative->isNegated ? $this->memberRewrites->alone($alternative) : $alternative, $optimizedAlts);
        if ($bareAlts !== $optimizedAlts) {
            $hasChanged = true;
            $optimizedAlts = $bareAlts;
        }

        // Alternatives written alike go before the classes are merged, and
        // once more after: "\d|\d" is "\d", and "[a]|[b]|[ab]" holds "[ab]"
        // twice only once the first two are merged.
        $optimizedAlts = $this->withoutDuplicates($optimizedAlts, $hasChanged);

        // Try to merge adjacent character class nodes
        $mergedAlts = $this->classRewrites->mergeAdjacentCharClasses($optimizedAlts, $this->memberRewrites->areReadApart(...), $this->memberRewrites->staysAlone(...));
        if ($mergedAlts !== $optimizedAlts) {
            $this->state->changed(self::MERGED_CLASSES);
            $hasChanged = true;
            // One may hold what another did: "[ab]|[a-c]" is "[a-c]".
            $mergedAlts = $this->simplifies ? $this->rewrittenClasses($mergedAlts) : $mergedAlts;
            $optimizedAlts = $this->withoutDuplicates($mergedAlts, $hasChanged);
        }

        // Branches of one character each are one class, tried once:
        // "\s|\n" is "[\s\n]", then "\s".
        $joinedAlts = $this->memberRewrites->joined($optimizedAlts);
        if (\count($joinedAlts) < \count($optimizedAlts)) {
            $this->state->changed(self::ALTERNATION_TO_CLASS);
            $hasChanged = true;
            $optimizedAlts = $this->rewrittenClasses($joinedAlts);
        }

        // A class of one character no other class was merged with leaves its
        // brackets, "a|[b]" being "a|b", then "[ab]".
        $alone = array_map(fn (NodeInterface $alternative): NodeInterface => $alternative instanceof CharClassNode ? $this->memberRewrites->alone($alternative) : $alternative, $optimizedAlts);
        if ($alone !== $optimizedAlts) {
            $hasChanged = true;
            $optimizedAlts = $this->withoutDuplicates($alone, $hasChanged);
        }

        // Alternatives all written alike leave one: "(a|a)" is "(a)", not
        // a class of one character.
        if (1 === \count($optimizedAlts)) {
            return $optimizedAlts[0];
        }

        if ($this->classRewrites->canAlternationBeCharClass($optimizedAlts) && [] === array_filter($optimizedAlts, $this->memberRewrites->isReadAlone(...))) {
            $this->state->changed(self::ALTERNATION_TO_CLASS);
            $expression = new AlternationNode($optimizedAlts, $node->startPosition, $node->endPosition);

            // The class is rewritten as any other is, in the same pass:
            // "[abc]" becomes "[a-c]" now, not on the next call.
            return (new CharClassNode($expression, false, $node->startPosition, $node->endPosition))->accept($this);
        }

        if (!$hasChanged) {
            return $node;
        }

        if ($this->factorize) {
            $factoredAlts = $this->alternationRewrites->factorizeAlternation($optimizedAlts);

            if ($factoredAlts !== $optimizedAlts) {
                $this->state->changed(self::FACTORED_PREFIX);
                $optimizedAlts = $factoredAlts;
            }

            $suffixFactoredAlts = $this->alternationRewrites->factorizeSuffix($optimizedAlts);

            if ($suffixFactoredAlts !== $optimizedAlts) {
                $this->state->changed(self::FACTORED_SUFFIX);

                return new AlternationNode($suffixFactoredAlts, $node->startPosition, $node->endPosition);
            }
        }

        return new AlternationNode($optimizedAlts, $node->startPosition, $node->endPosition);
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): NodeInterface
    {
        // Each item stands beside others: none is all the sequence holds,
        // until the others go.
        $isWhole = $this->isWhole;
        $this->isWhole = false;
        $optimizedChildren = [];
        $hasChanged = false;

        foreach ($node->children as $i => $child) {
            // The possessive rewrite inside the child reads what follows it:
            // the items after it here, then what follows this sequence.
            $this->possessiveRewrites->enter($node->children, $i + 1);
            $this->followsAReference = [] !== $optimizedChildren
                && ($child instanceof GroupNode || $child instanceof QuantifierNode)
                && self::endsOnAReference($optimizedChildren[array_key_last($optimizedChildren)]);

            try {
                $optimizedChild = $child->accept($this);
            } finally {
                $this->possessiveRewrites->leave();
                $this->followsAReference = false;
            }

            if ($optimizedChild instanceof SequenceNode) {
                array_push($optimizedChildren, ...$optimizedChild->children);
                $hasChanged = true;

                continue;
            }

            if ($optimizedChild instanceof LiteralNode && '' === $optimizedChild->value) {
                $hasChanged = true;

                continue;
            }

            if ($optimizedChild !== $child) {
                $hasChanged = true;
            }

            $optimizedChildren[] = $optimizedChild;
        }

        // Sequence compaction (before merging adjacent literals)
        $originalCount = \count($optimizedChildren);
        $optimizedChildren = $this->repeatRewrites->compactSequence($optimizedChildren);
        if (\count($optimizedChildren) !== $originalCount) {
            $this->state->changed(self::RUN_COUNTED);
            $hasChanged = true;
        }

        // The groups left hold what no quantifier repeats: "a(?:b\d)c" is
        // "ab\dc", once "(?:a\d)(?:a\d)*" is "(?:a\d)+".
        $runs = $this->inRuns($optimizedChildren, $hasChanged);
        $optimizedChildren = [];
        $read = [];
        foreach ($runs as $place => $run) {
            $before = \count($optimizedChildren);
            self::append($optimizedChildren, 0 === $place % 2 ? $this->readTogether($run, $hasChanged) : $run);
            if (1 === $place % 2 && \count($optimizedChildren) > $before) {
                $read += array_fill($before, \count($optimizedChildren) - $before, true);
            }
        }

        // Auto-possessivization (opt-in, conservative by default)
        // This optimization is opt-in because it can change semantics with backreferences
        if ($this->possessify) {
            $possessiveChildren = $this->possessiveRewrites->possessify($optimizedChildren, $node, $read);
            if ($possessiveChildren !== $optimizedChildren) {
                $hasChanged = true;
                $optimizedChildren = $possessiveChildren;
            }
        }

        if (!$hasChanged) {
            return $node;
        }

        $optimizedChildren = $this->possessiveRewrites->regroupBeforeOptionalPossessiveGroups($optimizedChildren);

        if (1 === \count($optimizedChildren)) {
            $left = $optimizedChildren[0];
            if ($left instanceof LiteralNode) {
                $this->itemsRead[$left] = true;
            }
            if (!$isWhole || !$this->simplifies || !$left instanceof GroupNode || !$this->mayGo($left) || FlagRewrites::setsOption($left->child)) {
                return $left;
            }

            $this->state->changed(self::GROUP_REMOVED);

            return $left->child;
        }

        if (0 === \count($optimizedChildren)) {
            return new LiteralNode('', $node->startPosition, $node->endPosition);
        }

        $sequence = new SequenceNode($optimizedChildren, $node->startPosition, $node->endPosition);
        $this->itemsRead[$sequence] = true;

        return $sequence;
    }

    #[\Override]
    public function visitGroup(GroupNode $node): NodeInterface
    {
        $isWhole = $this->isWhole;
        $followsAReference = $this->followsAReference;
        $this->followsAReference = false;
        // The branches of a branch reset number its groups, those of a
        // lookbehind have a length each, and a list of groups has none.
        $readsItsBranches = \in_array($node->type, self::GROUPS_THAT_READ_THEIR_BRANCHES, true);
        $this->isWhole = self::mayLeaveAGroup($node->child) && !$readsItsBranches;
        $this->branchesAreRead = $node->child instanceof AlternationNode && $readsItsBranches;
        $this->possessiveRewrites->enterGroup($node);

        try {
            $optimizedChild = $node->child->accept($this);
        } finally {
            $this->possessiveRewrites->leaveGroup($node);
        }

        // "\1(?:2)" has nothing shorter, and "\1(?:[2])" is "\1[2]".
        if ($followsAReference && GroupType::NonCapturing === $node->type && self::opensOnADigit($optimizedChild)) {
            if ($node->child instanceof CharClassNode) {
                $this->state->changed(self::GROUP_REMOVED);

                return $node->child;
            }

            return $node->child === $optimizedChild ? $node : new GroupNode($optimizedChild, $node->type, $node->name, $node->flags, $node->startPosition, $node->endPosition);
        }

        // Enhanced Group Unwrapping: (?:x) -> x
        // If the group is non-capturing and contains a single atomic node, remove the group.
        // But do not unwrap if we are inside a quantifier and the original child was a sequence or alternation,
        // as unwrapping changes semantics when the group has a quantifier.
        if (
            GroupType::NonCapturing === $node->type
            // The child as optimized decides: branches turned into one class
            // leave a group of one character, unwrapped in this pass.
            && !($this->isInsideQuantifier && ($optimizedChild instanceof SequenceNode || $optimizedChild instanceof AlternationNode))
            // A quantifier repeats one character only: "(?:)*", "(?:^)*" or
            // "(?:\b)+" keep their group.
            && !($this->isInsideQuantifier && !$this->repeatRewrites->isSingleCharacter($optimizedChild))
            // PCRE2 makes "\N" repeated right before "\R" possessive, though
            // both match "\r": "\N*\R" misses "a\r\x0Bb\r", "(?:\N)*\R" does not.
            && !($this->isInsideQuantifier && $optimizedChild instanceof CharTypeNode && 'N' === $optimizedChild->value)
            && (
                $optimizedChild instanceof LiteralNode
                || $optimizedChild instanceof CharLiteralNode
                || $optimizedChild instanceof CharTypeNode
                || $optimizedChild instanceof DotNode
                || $optimizedChild instanceof CharClassNode
                || $optimizedChild instanceof AnchorNode
                || $optimizedChild instanceof AssertionNode
                || $optimizedChild instanceof UnicodePropNode
            )
        ) {
            $this->state->changed(self::GROUP_REMOVED);

            return $optimizedChild;
        }

        // An alternation that leaves one alternative leaves a group that
        // changes nothing where no quantifier repeats it: "(?:a*|a*)b" is
        // "a*b". A group written around a repeat goes with what holds
        // nothing together, and one that ends the option set in it stays,
        // "(?:(?i)a|(?i)a)b".
        if (
            GroupType::NonCapturing === $node->type
            && !$this->isInsideQuantifier
            && $node->child instanceof AlternationNode
            && ($optimizedChild instanceof QuantifierNode || $optimizedChild instanceof SequenceNode)
            && !FlagRewrites::setsOption($optimizedChild)
        ) {
            $this->state->changed(self::GROUP_REMOVED);

            return $optimizedChild;
        }

        // A group that is all its branch, its group or its pattern holds
        // gives them its own branches: "((?:a\d|b))" is "(a\d|b)".
        if ($isWhole && $this->simplifies && $this->mayGo($node) && !FlagRewrites::setsOption($optimizedChild)) {
            $this->state->changed(self::GROUP_REMOVED);

            return $optimizedChild;
        }

        if ($optimizedChild !== $node->child) {
            return new GroupNode($optimizedChild, $node->type, $node->name, $node->flags, $node->startPosition, $node->endPosition, $node->usePythonSyntax, $node->scannedGroups);
        }

        return $node;
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): NodeInterface
    {
        // An item taken once may be all that holds it; one repeated is not.
        $this->isWhole = $this->isWhole && $this->repeatRewrites->isCountOfOne($node);

        // An item that goes is not rewritten first: the changes made in it
        // would be named with nothing of them left, "/(?:[0-9]+b){0}c/"
        // being "/c/".
        if ($this->repeatRewrites->isRemovedRepeat($node)) {
            return $this->repeatRewrites->normalizeQuantifier($node);
        }

        // An item taken once is rewritten as if nothing repeated it: its
        // group goes with the quantifier, "(?:ab){1}c" being "abc".
        if ($this->repeatRewrites->isCountOfOne($node)) {
            $optimizedNode = $node->node->accept($this);
            $this->state->changed(self::COUNT_OF_ONE);

            return $optimizedNode;
        }

        $written = $node;
        // The group a quantifier repeats keeps its parentheses however deep
        // a quantifier of its own sits inside it: the flag comes back to
        // what the enclosing item set, never to false.
        $wasInsideQuantifier = $this->isInsideQuantifier;
        $this->isInsideQuantifier = true;
        // The possessive rewrite inside the body reads its next run where
        // the body must run again.
        $this->possessiveRewrites->enterRepeat($node);

        try {
            $optimizedNode = $node->node->accept($this);
        } finally {
            $this->isInsideQuantifier = $wasInsideQuantifier;
            $this->possessiveRewrites->leaveRepeat($node);
        }

        $ungrouped = $node->node instanceof GroupNode && !$optimizedNode instanceof GroupNode;
        if ($optimizedNode !== $node->node) {
            $node = new QuantifierNode($this->repeatRewrites->repeatable($optimizedNode), $node->quantifier, $node->type, $node->startPosition, $node->endPosition);
        }

        $normalized = $this->repeatRewrites->normalizeQuantifier($node);
        // A repeat no sequence holds reads what follows the group, the
        // branch or the pattern it stands alone in.
        if ($this->possessify && $normalized instanceof QuantifierNode) {
            $normalized = $this->possessiveRewrites->possessifyAlone($written, $normalized);
        }

        if ($ungrouped && $normalized instanceof QuantifierNode) {
            $this->possessiveRewrites->ungrouped($normalized);
        }

        return $normalized;
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): NodeInterface
    {
        $isAlternative = $this->isAlternative;
        $this->isAlternative = false;
        $parts = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];

        $shorthand = $this->classRewrites->shorthand($node, $parts);
        if (null !== $shorthand) {
            return $shorthand;
        }

        if ($this->memberRewrites->holdOneLetterReadAlone($parts) || $this->memberRewrites->isMisreadWrittenOnce($node, $parts)) {
            return $node;
        }

        $optimizedParts = [];
        $hasChanged = false;
        foreach ($parts as $part) {
            $optimizedPart = $part->accept($this);
            $optimizedParts[] = $optimizedPart;
            if ($optimizedPart !== $part) {
                $hasChanged = true;
            }
        }

        $kept = $this->memberRewrites->withoutCovered($optimizedParts, $node->isNegated);
        if (\count($kept) < \count($optimizedParts)) {
            $optimizedParts = $kept;
            $hasChanged = true;
        }

        [$optimizedParts, $normalizedChanged] = $this->classRewrites->canonicalized($node, $optimizedParts);
        $hasChanged = $hasChanged || $normalizedChanged;

        if ($hasChanged) {
            // Its members merged, "[90-9]" is a class of the digits too.
            $shorthand = $this->classRewrites->shorthand($node, $optimizedParts);
            if (null !== $shorthand) {
                return $shorthand;
            }

            if (1 === \count($optimizedParts)) {
                $expression = $optimizedParts[0];
            } else {
                $expression = new AlternationNode($optimizedParts, $node->startPosition, $node->endPosition);
            }

            $node = new CharClassNode($expression, $node->isNegated, $node->startPosition, $node->endPosition);
        }

        return $isAlternative ? $node : $this->memberRewrites->alone($node);
    }

    #[\Override]
    public function visitRange(RangeNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): NodeInterface
    {
        $optimizedCond = $node->condition->accept($this);
        $optimizedYes = $node->yes->accept($this);
        $optimizedNo = $node->no->accept($this);

        if ($optimizedCond !== $node->condition || $optimizedYes !== $node->yes || $optimizedNo !== $node->no) {
            // With no "|" written, the "no" branch stays empty where the
            // "yes" branch ends: in a lookbehind, "(?(c)X|)" may be empty
            // where "(?(c)X)" may not.
            if (!PatternPrinter::writesNoBranch($node)) {
                $optimizedNo = new LiteralNode('', $optimizedYes->getEndPosition(), $optimizedYes->getEndPosition());
            }

            return new ConditionalNode($optimizedCond, $optimizedYes, $optimizedNo, $node->startPosition, $node->endPosition);
        }

        return $node;
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitDot(DotNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitKeep(KeepNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitComment(CommentNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitDefine(DefineNode $node): NodeInterface
    {
        // Its groups run where a call runs them, not where they stand.
        $this->possessiveRewrites->enterDefine($node);

        try {
            $content = $node->content->accept($this);
        } finally {
            $this->possessiveRewrites->leaveDefine($node);
        }

        if ($content === $node->content) {
            return $node;
        }

        return new DefineNode($content, $node->startPosition, $node->endPosition);
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): NodeInterface
    {
        return $node;
    }

    /**
     * The characters of a literal, which may each go on a run, or the node
     * alone. They stand where the literal writes them, or at its two ends
     * where it writes one otherwise.
     *
     * @return non-empty-list<NodeInterface>
     */
    private static function characters(NodeInterface $node): array
    {
        if (!$node instanceof LiteralNode || $node->isRaw) {
            return [$node];
        }

        $characters = mb_str_split($node->value, 1, mb_check_encoding($node->value, 'UTF-8') ? 'UTF-8' : '8bit');
        if (\count($characters) < 2) {
            return [$node];
        }

        $asWritten = \strlen($node->value) === $node->endPosition - $node->startPosition;
        $last = array_pop($characters);
        $literals = [];
        $at = $node->startPosition;
        foreach ($characters as $character) {
            $end = $asWritten ? $at + \strlen($character) : $at;
            $literals[] = new LiteralNode($character, $at, $end);
            $at = $end;
        }
        $literals[] = new LiteralNode($last, $asWritten ? $at : $node->endPosition, $node->endPosition);

        return $literals;
    }

    /**
     * The alternatives, their classes rewritten once they are merged.
     *
     * @param array<NodeInterface> $alternatives
     *
     * @return array<NodeInterface>
     */
    private function rewrittenClasses(array $alternatives): array
    {
        return array_map(fn (NodeInterface $alternative): NodeInterface => $alternative instanceof CharClassNode ? $alternative->accept($this) : $alternative, $alternatives);
    }

    /**
     * Whether the node is a group, or one taken once, "(?:a|b){1}", or may
     * leave one: the items of "x{0}(?:a|b)" that go.
     */
    private static function mayLeaveAGroup(NodeInterface $node): bool
    {
        return $node instanceof GroupNode || $node instanceof SequenceNode || ($node instanceof QuantifierNode && $node->node instanceof GroupNode);
    }

    /**
     * Whether the brackets of a group may say nothing: they name, set and
     * hold nothing, and the pattern writes them. "[[:<:]]" is read as a
     * "\b" and a lookahead in a group, and has none.
     */
    private function mayGo(GroupNode $node): bool
    {
        return GroupType::NonCapturing === $node->type && null === $node->flags && !$this->state->isWordEdge($node);
    }

    /**
     * The items of a sequence in runs, one to read together, then one read
     * already, and so on: nested groups would have each item read once more
     * at every level. Where the pattern is simplified, those of a group that
     * holds nothing together stand in its place: no branches, which it keeps
     * from what stands beside it, and no option, which ends with it.
     *
     * @param array<NodeInterface> $items
     *
     * @return list<list<NodeInterface>>
     */
    private function inRuns(array $items, bool &$hasChanged): array
    {
        $runs = [];
        $together = [];
        $items = array_values($items);
        foreach ($items as $index => $item) {
            if ($this->simplifies && $item instanceof GroupNode && $this->mayGo($item) && !$item->child instanceof AlternationNode
                && !($this->state->inlineFlags && FlagRewrites::setsOption($item->child))
                && !$this->endsBeforeItsDigits($item->child, $items[$index + 1] ?? null)
                && !(0 < $index && $this->endsBeforeItsDigits($items[$index - 1], $item->child))) {
                $this->state->changed(self::GROUP_REMOVED);
                $hasChanged = true;
                $item = $item->child;
            }

            $inner = $item instanceof SequenceNode ? array_values($item->children) : [$item];
            if ([] === $inner || !isset($this->itemsRead[$item])) {
                array_push($together, ...$inner);

                continue;
            }

            $last = \count($inner) - 1;
            $inner = 0 === $last ? self::ends($inner[0]) : [...self::ends($inner[0]), ...\array_slice($inner, 1, -1), ...self::ends($inner[$last])];
            // The items written alike at each end may go on beside it.
            $opens = $this->repeatRewrites->runLength($inner, false);
            $closes = $this->repeatRewrites->runLength($inner, true);
            if ($opens + $closes >= \count($inner)) {
                array_push($together, ...$inner);

                continue;
            }

            array_push($together, ...\array_slice($inner, 0, $opens));
            array_push($runs, $together, \array_slice($inner, $opens, -$closes));
            $together = \array_slice($inner, -$closes);
        }

        return [...$runs, $together];
    }

    /**
     * Whether an item ends on a reference the digit after it would go on:
     * "(?:\1)2" and "\1(?:2)" have nothing shorter, an empty group written
     * between the two in place of the brackets.
     */
    private function endsBeforeItsDigits(NodeInterface $item, ?NodeInterface $next): bool
    {
        if (!self::endsOnAReference($item)) {
            return false;
        }

        while (null !== $next && !$next instanceof LiteralNode) {
            $next = match (true) {
                $next instanceof SequenceNode => $next->children[0] ?? null,
                $next instanceof GroupNode && $this->mayGo($next) => $next->child,
                $next instanceof QuantifierNode && !$next->node instanceof GroupNode => $next->node,
                default => null,
            };
        }

        return self::opensOnADigit($next);
    }

    /**
     * Whether an item ends on a reference by number no brace closes.
     */
    private static function endsOnAReference(NodeInterface $item): bool
    {
        while ($item instanceof SequenceNode && [] !== $item->children) {
            $item = $item->children[array_key_last($item->children)];
        }

        return $item instanceof BackrefNode && 1 === LibraryPcre::match('/^\\\\?g?[+-]?[0-9]++\z/', $item->ref);
    }

    private static function opensOnADigit(?NodeInterface $item): bool
    {
        return $item instanceof LiteralNode && 1 === LibraryPcre::match('/^[0-9]/', $item->value);
    }

    /**
     * A word read already, in the parts that may go on what stands beside
     * it: the run of one character it opens on, the rest, and the run it
     * ends on. Any other item is one part.
     *
     * @return non-empty-list<NodeInterface>
     */
    private static function ends(NodeInterface $item): array
    {
        if (!$item instanceof LiteralNode || $item->isRaw || '' === $item->value) {
            return [$item];
        }

        $word = $item->value;
        $encoding = mb_check_encoding($word, 'UTF-8') ? 'UTF-8' : '8bit';
        [$first, $last] = [mb_substr($word, 0, 1, $encoding), mb_substr($word, -1, 1, $encoding)];
        $length = \strlen($word);
        $opens = \strlen($first);
        while ($opens < $length && 0 === substr_compare($word, $first, $opens, \strlen($first))) {
            $opens += \strlen($first);
        }
        $closes = $length - \strlen($last);
        while ($closes > $opens && 0 === substr_compare($word, $last, $closes - \strlen($last), \strlen($last))) {
            $closes -= \strlen($last);
        }
        if ($closes <= $opens) {
            return [$item];
        }

        [$from, $to] = $length === $item->endPosition - $item->startPosition
            ? [$item->startPosition + $opens, $item->startPosition + $closes]
            : [$item->startPosition, $item->endPosition];

        return [
            new LiteralNode(substr($word, 0, $opens), $item->startPosition, $from),
            new LiteralNode(substr($word, $opens, $closes - $opens), $from, $to),
            new LiteralNode(substr($word, $closes), $to, $item->endPosition),
        ];
    }

    /**
     * Adds to the items those after them, a word that goes on the last of
     * them joined to it.
     *
     * @param list<NodeInterface> $items
     * @param list<NodeInterface> $after
     */
    private static function append(array &$items, array $after): void
    {
        $last = array_key_last($items);
        $word = null === $last ? null : $items[$last];
        $next = $after[0] ?? null;
        if (null !== $last && $word instanceof LiteralNode && $next instanceof LiteralNode && !$word->isRaw && !$next->isRaw) {
            $items[$last] = new LiteralNode($word->value.$next->value, $word->startPosition, $next->endPosition);
            $after = \array_slice($after, 1);
        }

        array_push($items, ...$after);
    }

    /**
     * Items that stand beside each other, their words joined and the runs
     * they make counted.
     *
     * @param list<NodeInterface> $items
     *
     * @return list<NodeInterface>
     */
    private function readTogether(array $items, bool &$hasChanged): array
    {
        if ($hasChanged) {
            // A word out of its group may start or end on the run beside it,
            // "a{2}(?:ab)" being "a{3}b", once the words are counted whole.
            $characters = array_merge(...array_map(self::characters(...), $items));
            $counted = $this->repeatRewrites->compactSequence($characters);
            if (\count($counted) !== \count($characters)) {
                $this->state->changed(self::RUN_COUNTED);
                $items = $counted;
            }
        }

        // Merge adjacent literal nodes
        $merged = [];
        foreach ($items as $item) {
            $previous = [] === $merged ? null : $merged[\count($merged) - 1];
            if ($item instanceof LiteralNode && $previous instanceof LiteralNode) {
                $merged[\count($merged) - 1] = new LiteralNode($previous->value.$item->value, $previous->startPosition, $item->endPosition);
                $hasChanged = true;
            } else {
                $merged[] = $item;
            }
        }

        // Compact repeated literal sequences (only when beneficial)
        $counted = $this->repeatRewrites->countLiteralRuns($merged);
        $hasChanged = $hasChanged || $counted !== $merged;

        return $counted;
    }

    /**
     * The alternatives without those written as an earlier one is.
     *
     * @param array<NodeInterface> $alternatives
     *
     * @return array<NodeInterface>
     */
    private function withoutDuplicates(array $alternatives, bool &$hasChanged): array
    {
        $deduplicated = $this->alternationRewrites->deduplicateAlternation($alternatives);
        if (\count($deduplicated) === \count($alternatives)) {
            return $alternatives;
        }

        $this->state->changed(self::DUPLICATE_ALTERNATIVE);
        $hasChanged = true;

        return $deduplicated;
    }
}
