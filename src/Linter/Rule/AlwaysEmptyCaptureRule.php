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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\Rule\Support\CaptureWitness;
use PHPRegex\Linter\Rule\Support\Continuation;
use PHPRegex\Linter\Rule\Support\EndOfLineTail;
use PHPRegex\Linter\Rule\Support\GroupLabel;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuestionBudget;
use PHPRegex\Parser\Analysis\GroupIndex as PcreGroups;
use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects a capturing group that captures "" wherever it takes part: in
 * "/a+(a*)/" the greedy "a+" takes every "a", and $1 is always empty.
 *
 * The proof: the pattern with the group's body removed writes the same
 * $matches on every subject. That pattern keeps exactly the paths through
 * an empty group, in the same order, so the first path that matches is the
 * same in both exactly when it went through an empty group. It is asked of
 * every call: after an empty match, preg_match_all() tries again for a
 * non-empty one, where another path may fill the group.
 *
 * A group right after an end anchor, "/^.*$(.*)/", needs no proof: nothing
 * is left to read there but the newline that ends the subject.
 *
 * The automata are asked only when no subject shows otherwise: a subject
 * built from the pattern on which the engine fills the group is a subject
 * where the two patterns write different $matches (CaptureWitness). What
 * they answered is kept per pattern, flags and target.
 *
 * @internal
 */
final class AlwaysEmptyCaptureRule extends AbstractLintRule
{
    public const ID = 'regex.lint.group.alwaysEmptyCapture';

    private readonly QuestionBudget $questions;

    /**
     * Whether the group always stays empty, by target, pattern and group.
     *
     * @var array<string, bool>
     */
    private static array $answers = [];

    public function __construct()
    {
        $this->questions = new QuestionBudget();
    }

    public function begin(LintContext $context): void
    {
        $this->questions->reset();
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [GroupNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof GroupNode || !\in_array($node->type, [GroupType::Capturing, GroupType::Named], true)) {
            return [];
        }

        // A body that reads nothing is a marker, "()", not a capture gone
        // wrong; one that must read a character captures it.
        $body = LanguageQuestions::text($node->child, $context);
        if ('' === $body || !NodePredicates::isConsuming($node->child) || !NodePredicates::canBeEmpty($node->child)) {
            return [];
        }

        // In a branch reset another alternative fills the same slot, which
        // is all the proof reads.
        $inBranchReset = array_filter($context->parents(), static fn (NodeInterface $parent): bool => $parent instanceof GroupNode && GroupType::BranchReset === $parent->type);
        if ([] !== $inBranchReset) {
            return [];
        }

        if (self::anotherRuleExplains($node, $context)) {
            return [];
        }

        $ended = self::standsAtTheEnd($node, $context);
        if (!$ended && (!$this->questions->allows() || !self::alwaysEmpty($node, $context))) {
            return [];
        }

        $after = ' never captures any text: it is empty or unset wherever the pattern matches.';
        // Before PCRE2 10.43 the JIT may lose a match of a repeat after the
        // group once it is gone.
        $hint = match (true) {
            $context->jitMayMisread($node) => $ended
                ? 'Move the group before the end anchor: nothing is left to read after it.'
                : 'Check what precedes the group: a greedy repeat may take everything it could read.',
            $ended => 'Remove the group, or move it before the end anchor: nothing is left to read after it.',
            default => 'Remove the group, or check what precedes it: a greedy repeat may take everything the group could read.',
        };
        $label = GroupLabel::of($node, $context);
        if (null === $label) {
            // A group whose number is not known is quoted where it starts.
            return [RuleViolation::at(self::ID, \sprintf('Capturing group "%s"', LanguageQuestions::text($node, $context)), $node->getStartPosition(), $after, $hint, end: $node->getEndPosition())];
        }

        return [new RuleViolation(self::ID, Ascii::upperFirst($label).$after, $node->getStartPosition(), $hint, end: $node->getEndPosition())];
    }

    /**
     * Whether the pattern with the group's body removed writes the same
     * $matches as the pattern, from any offset: never where the engine
     * fills the group on a subject built from the pattern.
     */
    private static function alwaysEmpty(GroupNode $group, LintContext $context): bool
    {
        $pattern = $context->pattern;
        $key = $context->target->cacheKey()."\0".$pattern->delimiter.$pattern->flags."\0".$group->getStartPosition().':'.$group->getEndPosition()."\0".$pattern->source;
        if (isset(self::$answers[$key])) {
            return self::$answers[$key];
        }

        $answer = !CaptureWitness::fills($context, $group)
            && true === LanguageQuestions::matchTheSameFromAnyOffset($context, $group->child->getStartPosition(), $group->child->getEndPosition(), '');

        StaticCaches::register(self::class, static function (): void {
            self::$answers = [];
        });
        self::$answers = StaticCaches::makeRoom(self::$answers);

        return self::$answers[$key] = $answer;
    }

    /**
     * Whether the group stands right after an end anchor and cannot read the
     * newline "$" and "\Z" also match before. One that is called runs
     * elsewhere too; one that holds an assertion may fail there, and one a
     * reference may read cannot be removed: neither is judged so.
     */
    private static function standsAtTheEnd(GroupNode $group, LintContext $context): bool
    {
        $parents = $context->parents();
        $sequence = array_pop($parents);
        $place = $sequence instanceof SequenceNode ? array_search($group, $sequence->children, true) : false;
        $anchor = $sequence instanceof SequenceNode && \is_int($place) ? $sequence->children[$place - 1] ?? null : null;
        if (null === $anchor || $anchor instanceof GroupNode || !NodePredicates::isEndAnchorNode($anchor) || $context->groups->recurses || [] !== $context->groups->subroutineTargets
            || !Continuation::alwaysMatchesEmptyFirst($group->child) || $context->readsACapture($group)
        ) {
            return false;
        }

        if ('z' === $anchor->value) {
            return true;
        }

        $flags = $context->activeFlags();
        if (('$' === $anchor->value && str_contains($flags, 'm')) || 'LF' !== $context->newline()) {
            return false;
        }

        return !(new EndOfLineTail($context->charSetAnalyzer, "\n", $context->groups->pcre ?? PcreGroups::empty()))->canMatchTheLastNewline([$group->child], str_contains($flags, 's'));
    }

    /**
     * Whether quantifier.zero ("{0}" around the group) or quantifier.lazyEnd
     * (a lazy quantifier in or around the group that nothing able to fail
     * follows) already says why the group stays empty.
     */
    private static function anotherRuleExplains(GroupNode $group, LintContext $context): bool
    {
        $ungreedy = str_contains($context->activeFlags(), 'U');
        $quantifiers = array_filter($context->parents(), static fn (NodeInterface $parent): bool => $parent instanceof QuantifierNode);
        foreach ($quantifiers as $quantifier) {
            if (0 === $quantifier->bounds?->max) {
                return true;
            }
        }

        if (!self::nothingFollows($group, $context)) {
            return false;
        }

        foreach ([...$quantifiers, ...self::quantifiersIn($group->child)] as $quantifier) {
            if ((QuantifierType::Lazy === $quantifier->type) !== $ungreedy) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether only comments follow the node up to the end of the pattern,
     * through the sequences, alternatives, groups and quantifiers that hold
     * it.
     *
     * The node's ancestors are read from the traversal cursor.
     */
    private static function nothingFollows(NodeInterface $node, LintContext $context): bool
    {
        $child = $node;
        foreach (array_reverse($context->parents()) as $parent) {
            if ($parent instanceof SequenceNode) {
                if (!$context->onlyCommentsFollowIn($parent, $child)) {
                    return false;
                }
            } elseif ($parent instanceof GroupNode && !NodePredicates::isTransparentGroup($parent->type)) {
                return false;
            } elseif (!$parent instanceof AlternationNode && !$parent instanceof QuantifierNode && !$parent instanceof GroupNode) {
                return false;
            }

            $child = $parent;
        }

        return true;
    }

    /**
     * @return list<QuantifierNode>
     */
    private static function quantifiersIn(NodeInterface $node): array
    {
        $found = $node instanceof QuantifierNode ? [$node] : [];
        foreach ($node->getChildren() as $child) {
            array_push($found, ...self::quantifiersIn($child));
        }

        return $found;
    }
}
