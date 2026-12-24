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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

/**
 * The branches of an alternation PCRE never takes, a branch before each
 * always matching first. Two proofs, both on the strings the branches match:
 *
 * - every string of the branch starts with one the earlier branch matches,
 *   and nothing after the alternation can fail: "templates" in
 *   "(temp|templates)". The earlier branch matches, and the match ends;
 * - every string of the branch is one the earlier branch matches too, as
 *   "\t" in "(?:\s|\t)+x": what follows failed after that string already.
 *
 * The earlier branch must give back every string it matches, wherever it
 * stands: one that holds an anchor, a lookaround, an atomic group or a
 * possessive repeat proves nothing.
 *
 * Two literal branches are compared as text. For any other pair the automata
 * are asked, only where the running engine sees the earlier branch win on a
 * string built from the later one.
 *
 * @internal
 */
final class UnreachableBranches
{
    /**
     * What each run has read of its pattern: two rules ask about the same
     * alternation.
     *
     * @var \WeakMap<LintContext, self>|null
     */
    private static ?\WeakMap $perPattern = null;

    private readonly QuestionBudget $questions;

    /**
     * Whether something in the pattern reads what a group captured, and
     * whether PCRE2 runs one of its repeats otherwise than written: asked
     * once for the pattern, null until then.
     */
    private ?bool $readsAGroup = null;

    private ?bool $runsARepeatOtherwise = null;

    /**
     * The alternation read last, and its branches never taken.
     */
    private ?AlternationNode $node = null;

    /**
     * @var array<int, array{int, bool}>
     */
    private array $found = [];

    private function __construct()
    {
        $this->questions = new QuestionBudget();
    }

    /**
     * The index of each branch never taken, with that of the branch that wins
     * before it, and whether the winner matches the start only of a string of
     * the branch. A branch written twice is one of them.
     *
     * @return array<int, array{int, bool}>
     */
    public static function in(AlternationNode $node, LintContext $context): array
    {
        $proofs = self::of($context);
        if ($node !== $proofs->node) {
            $proofs->node = $node;
            $proofs->found = $proofs->search($node, $context);
        }

        return $proofs->found;
    }

    /**
     * Whether the winner of a branch in() names would never be taken itself
     * once the branch stands before it.
     */
    public static function winsFromBefore(AlternationNode $node, int $branch, int $winner, LintContext $context): bool
    {
        $nothingFails = self::nothingFails($node, $context);
        $race = new BranchRace($node, $context, [], $nothingFails);
        if (null !== $race->texts[$branch] && null !== $race->texts[$winner]) {
            return str_starts_with($race->texts[$winner], $race->texts[$branch]);
        }

        return self::matches($node, $winner, $branch, $nothingFails, $race, $context);
    }

    /**
     * Whether the node holds a group that captures.
     */
    public static function holdsACapture(NodeInterface $node): bool
    {
        return self::holds($node, static fn (NodeInterface $node): bool => $node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named], true));
    }

    private static function of(LintContext $context): self
    {
        self::$perPattern ??= new \WeakMap();

        return self::$perPattern[$context] ??= new self();
    }

    private static function nothingFails(AlternationNode $node, LintContext $context): bool
    {
        return $context->onlyEmptyMatchesFollowForEveryCall($node) || $context->isTheTailOfAnAtomicGroup($node);
    }

    /**
     * @return array<int, array{int, bool}>
     */
    private function search(AlternationNode $node, LintContext $context): array
    {
        if ($context->readsTurkishCases()) {
            return [];
        }

        $nothingFails = self::nothingFails($node, $context);
        $race = new BranchRace($node, $context, array_keys($node->alternatives), $nothingFails);
        $found = $places = $lengths = [];
        foreach ($node->alternatives as $index => $branch) {
            $text = $race->texts[$index];
            // An option set in the branch holds in the branches after it,
            // which then read otherwise without it.
            $setsNoOption = ($race->flags[$index + 1] ?? $race->flags[$index]) === $race->flags[$index];
            if ($index > 0 && $setsNoOption && !self::holdsACalledGroup($branch, $context) && !self::movesTheSearch($branch, $context)) {
                $winner = null === $text ? null : self::startingText($text, $places, $lengths, $nothingFails);
                $found[$index] = null === $winner
                    ? $this->provenWinner($node, $index, $race, $places, $lengths, $nothingFails, $context)
                    : [$winner, $race->texts[$winner] !== $text];
            }

            if (null !== $text) {
                $places[$text] ??= $index;
                $lengths[\strlen($text)] = true;
            }
        }

        return array_filter($found);
    }

    /**
     * The earlier literal branch that is the same text or, where nothing can
     * fail after it, the shortest one the text starts with.
     *
     * @param array<string, int> $places  the texts and the index of their branch
     * @param array<int, true>   $lengths the lengths of the texts
     */
    private static function startingText(string $text, array $places, array $lengths, bool $nothingFails): ?int
    {
        if ($nothingFails) {
            ksort($lengths);
            foreach (array_keys($lengths) as $length) {
                $place = $length < \strlen($text) ? $places[substr($text, 0, $length)] ?? null : null;
                if (null !== $place) {
                    return $place;
                }
            }
        }

        return $places[$text] ?? null;
    }

    /**
     * The earlier branch that wins on a string built from the branch, when
     * it is proven to match every string of it, or the start of each where
     * nothing can fail after it.
     *
     * @param array<string, int> $places  the earlier literal texts and the index of their branch
     * @param array<int, true>   $lengths the lengths of those texts
     *
     * @return ?array{int, bool}
     */
    private function provenWinner(AlternationNode $node, int $index, BranchRace $race, array $places, array $lengths, bool $nothingFails, LintContext $context): ?array
    {
        $run = $this->questions->isSpent() ? null : $race->run($index);
        if (null === $run) {
            return null;
        }

        [$string, $winner, $whole] = $run;
        if (null === $winner || $winner >= $index) {
            $whole = false;
            $winner = self::startingText('-'.$string, $places, $lengths, $nothingFails) ?? self::startingText('i'.Ascii::lower($string), $places, $lengths, $nothingFails);
        }

        if (null === $winner || !$this->readsAsWritten($node, $index, $winner, $nothingFails, $context)) {
            return null;
        }

        // The whole string first, where the earlier branch read it whole.
        foreach ($nothingFails ? ($whole ? [false, true] : [true]) : [false] as $byItsStart) {
            if ($this->questions->allows() && self::matches($node, $index, $winner, $byItsStart, $race, $context)) {
                return [$winner, $byItsStart];
            }
        }

        return null;
    }

    /**
     * Whether the winner is proven to match every string of the branch, or
     * the start of each.
     */
    private static function matches(AlternationNode $node, int $branch, int $winner, bool $byItsStart, BranchRace $race, LintContext $context): bool
    {
        $spelled = LanguageQuestions::spelledFlags($context, $node);
        if (null === $spelled || ($byItsStart && !$race->winsByItsStart($winner))) {
            return false;
        }

        return true === LanguageQuestions::isSubset(
            LanguageQuestions::pattern($context, $race->scoped($branch, $spelled), '', $spelled),
            LanguageQuestions::pattern($context, $race->scoped($winner, $spelled).($byItsStart ? '[\s\S]*' : ''), '', $spelled),
            $context->dfas,
            $context->target,
        );
    }

    /**
     * Whether what follows the alternation, tried after the earlier branch,
     * would do no better after this one: it reads no group of theirs, and
     * PCRE2 makes no repeat possessive that is not written so.
     */
    private function readsAsWritten(AlternationNode $node, int $branch, int $winner, bool $nothingFails, LintContext $context): bool
    {
        if ($nothingFails) {
            return true;
        }

        $root = $context->parents()[0] ?? $node;
        if ((self::holdsACapture($node->alternatives[$branch]) || self::holdsACapture($node->alternatives[$winner]))
            && ($this->readsAGroup ??= self::holds($root, static fn (NodeInterface $node): bool => $node instanceof BackrefNode || $node instanceof ConditionalNode || ($node instanceof GroupNode && GroupType::ScanSubstring === $node->type)))
        ) {
            return false;
        }

        return !($this->runsARepeatOtherwise ??= AutoPossession::runsARepeatOtherwise(
            new RegexNode($root, $context->pattern->flags, $context->pattern->delimiter, $root->getStartPosition(), $root->getEndPosition(), source: $context->pattern->source),
            $context->target,
        ));
    }

    /**
     * Whether the branch may decide where a search goes on without ever being
     * taken: where "\r\n" is one line break, a search goes past the "\n" after
     * a "\r" unless the pattern writes one of the two.
     */
    private static function movesTheSearch(NodeInterface $branch, LintContext $context): bool
    {
        return \in_array(StartOptions::newline($context->pattern->source), ['CRLF', 'ANYCRLF', 'ANY'], true)
            && self::holds($branch, static fn (NodeInterface $node): bool => ($node instanceof LiteralNode && false !== strpbrk($node->value, "\r\n"))
                || (($node instanceof CharLiteralNode || $node instanceof ControlCharNode) && \in_array($node->codePoint, [0x0A, 0x0D], true)));
    }

    private static function holdsACalledGroup(NodeInterface $branch, LintContext $context): bool
    {
        return ($context->groups->recurses || [] !== $context->groups->subroutineTargets) && self::holdsACapture($branch);
    }

    /**
     * @param \Closure(NodeInterface): bool $test
     */
    private static function holds(NodeInterface $node, \Closure $test): bool
    {
        if ($test($node)) {
            return true;
        }

        foreach ($node->getChildren() as $child) {
            if (self::holds($child, $test)) {
                return true;
            }
        }

        return false;
    }
}
