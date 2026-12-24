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

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\NewlineSequencePossession;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\Rule\Support\CaptureWitness;
use PHPRegex\Linter\Rule\Support\LanguageQuestions;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuestionBudget;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Node\AlternationNode;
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
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects an alternation branch that does nothing. First one PCRE never
 * takes, a branch before it always matching first. Two proofs, both on the
 * strings the branches match:
 *
 * - every string of the branch starts with one the earlier branch matches,
 *   and nothing after the alternation can fail: "templates" in
 *   "(temp|templates)". The earlier branch matches, and the match ends;
 * - every string of the branch is one the earlier branch matches too, as
 *   "\t" in "(?:\s|\t)+x": what follows failed after that string already.
 *
 * The earlier branch must give back every string it matches, wherever it
 * stands: one that holds an anchor, a lookaround, an atomic group or a
 * possessive repeat proves nothing. A branch written twice is
 * DuplicateDisjunctionRule's.
 *
 * Two literal branches are compared as text. For any other pair the automata
 * are asked, only where the running engine sees the earlier branch win on a
 * string built from the later one.
 *
 * Then a branch the pattern matches alike without, as "core" in
 * "^(core|[a-z]+)$": PCRE takes it, and a later branch would write the same
 * $matches. The pattern and the one without the branch are compared in every
 * call. Such a branch is often there for the reader: that finding is off by
 * default.
 *
 * @internal
 */
final class UselessBranchRule extends AbstractLintRule
{
    public const ID_UNREACHABLE = 'regex.lint.alternation.unreachable';

    public const ID_REDUNDANT = 'regex.lint.alternation.redundant';

    private readonly QuestionBudget $questions;

    private readonly PcreEngine $engine;

    /**
     * Whether something in the pattern reads what a group captured, and
     * whether PCRE2 runs its repeats as they are written: asked once for the
     * pattern, null until then.
     */
    private ?bool $readsAGroup = null;

    private ?bool $repeatsAsWritten = null;

    public function __construct()
    {
        $this->questions = new QuestionBudget();
        $this->engine = new PcreEngine();
    }

    public function begin(LintContext $context): void
    {
        $this->questions->reset();
        $this->readsAGroup = $this->repeatsAsWritten = null;
    }

    public function getRuleIds(): array
    {
        return [self::ID_UNREACHABLE, self::ID_REDUNDANT];
    }

    public function getNodeTypes(): array
    {
        return [AlternationNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof AlternationNode || $context->readsTurkishCases()) {
            return [];
        }

        $nothingFails = $context->onlyEmptyMatchesFollowForEveryCall($node) || $context->isTheTailOfAnAtomicGroup($node);
        $flags = $context->flagsAtEachChild($node);
        $texts = [];
        foreach ($node->alternatives as $index => $branch) {
            $texts[] = self::literalText($branch, $flags[$index], $context);
        }

        $race = self::race($node, array_keys($node->alternatives), $flags, $texts, $nothingFails, $context);
        $issues = $places = $lengths = $written = [];
        foreach ($node->alternatives as $index => $branch) {
            $source = $flags[$index]."\0".LanguageQuestions::text($branch, $context);
            // An option set in the branch holds in the branches after it,
            // which then read otherwise without it.
            $setsNoOption = ($flags[$index + 1] ?? $flags[$index]) === $flags[$index];
            if ($index > 0 && $setsNoOption && !isset($written[$source]) && !self::holdsACalledGroup($branch, $context) && !self::movesTheSearch($branch, $context)) {
                $winner = null === $texts[$index] ? null : self::startingText($texts[$index], $places, $lengths, $nothingFails);
                $winner = null === $winner
                    ? $this->provenWinner($node, $index, $flags, $race, $places, $lengths, $nothingFails, $context)
                    : [$winner, $texts[$winner] !== $texts[$index]];

                if (null !== $winner) {
                    $issues[] = self::unreachable($branch, $node->alternatives[$winner[0]], $winner[1], $context);
                }
            }

            $written[self::holdsACapture($branch) ? $index : $source] = true;

            if (null !== $texts[$index]) {
                $places[$texts[$index]] ??= $index;
                $lengths[\strlen($texts[$index])] = true;
            }
        }

        // A branch never taken, or written twice, is named by that alone.
        return [] === $issues && \count($written) === \count($node->alternatives) && $context->isRuleEnabled(self::ID_REDUNDANT)
            ? $this->redundantBranches($node, $flags, $texts, $context)
            : $issues;
    }

    /**
     * The branches a later one makes useless, asked only where the running
     * engine sees a later one match a string of the branch whole.
     *
     * @param array<string>      $flags the flags each branch is read under
     * @param array<string|null> $texts the text of each branch
     *
     * @return list<RuleViolation>
     */
    private function redundantBranches(AlternationNode $node, array $flags, array $texts, LintContext $context): array
    {
        // Run backwards, the race names the last branch that matches.
        $race = self::race($node, array_reverse(array_keys($node->alternatives)), $flags, $texts, false, $context);
        if (null === $race) {
            return [];
        }

        $issues = [];
        foreach ($node->alternatives as $index => $branch) {
            $string = ($flags[$index + 1] ?? null) === $flags[$index] ? CaptureWitness::textOf($branch, $context->pattern->unicodeMode) : null;
            $marked = null === $string ? null : $this->engine->match($race, $string)->groups['MARK'] ?? null;
            if (\is_string($marked) && (int) $marked > $index && $this->questions->allows()
                && true === LanguageQuestions::matchTheSameInEveryCall($context, $branch->getStartPosition(), $node->alternatives[$index + 1]->getStartPosition(), '')
            ) {
                $issues[] = RuleViolation::at(
                    self::ID_REDUNDANT,
                    \sprintf('Alternation branch "%s"', SourceQuote::of($branch, $context)),
                    $branch->getStartPosition(),
                    ' changes nothing: without it the pattern gives the same matches.',
                    'Remove it, unless it is there for the reader.',
                    LintSeverity::Style,
                    end: $branch->getEndPosition(),
                );
            }
        }

        return $issues;
    }

    /**
     * The case a literal branch is read in, "i" or "-", then its text, folded
     * where it is read caselessly; null for a branch that is no literal.
     */
    private static function literalText(NodeInterface $branch, string $flags, LintContext $context): ?string
    {
        $caseless = str_contains($flags, 'i');
        // The tables of another locale pair the letters otherwise.
        if ($caseless && CharacterTables::BUILT_IN !== $context->target->locale) {
            return null;
        }

        $text = '';
        foreach ($branch instanceof SequenceNode ? $branch->children : [$branch] as $item) {
            if (!$item instanceof LiteralNode) {
                return null;
            }

            $text .= $item->value;
        }

        if ('' === $text) {
            return null;
        }

        return $caseless ? 'i'.Ascii::lower($text) : '-'.$text;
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
     * The branches that are no literal, in the order given, each marked with
     * its index: run on a string of another branch, it names the first that
     * wins there. Null without one.
     *
     * @param list<int>          $order the index of each branch
     * @param array<string>      $flags the flags each branch is read under
     * @param array<string|null> $texts the text of each branch
     */
    private static function race(AlternationNode $node, array $order, array $flags, array $texts, bool $nothingFails, LintContext $context): ?string
    {
        // The race runs under PCRE2's own tables: those of another locale
        // may let another branch win.
        $spelled = \in_array(null, $texts, true) && CharacterTables::BUILT_IN === $context->target->locale ? LanguageQuestions::spelledFlags($context, $node) : null;
        if (null === $spelled) {
            return null;
        }

        $branches = [];
        foreach ($order as $index) {
            $branch = $node->alternatives[$index];
            if (null === $texts[$index] && self::givesBackEveryString($branch, $context)) {
                $branches[] = self::scoped($branch, $flags[$index], $spelled, $context)
                    .(self::winsByItsStart($branch, $nothingFails) ? '' : '\z')
                    .'(*:'.$index.')';
            }
        }

        return [] === $branches ? null : LanguageQuestions::pattern($context, '\A(?:'.implode('|', $branches).')', '', $spelled);
    }

    /**
     * The earlier branch that wins on a string built from the branch, when
     * it is proven to match every string of it, or the start of each where
     * nothing can fail after it.
     *
     * @param array<string>      $flags   the flags each branch is read under
     * @param array<string, int> $places  the earlier literal texts and the index of their branch
     * @param array<int, true>   $lengths the lengths of those texts
     *
     * @return ?array{int, bool} the index of the branch, and whether it matches the start only
     */
    private function provenWinner(AlternationNode $node, int $index, array $flags, ?string $race, array $places, array $lengths, bool $nothingFails, LintContext $context): ?array
    {
        $branch = $node->alternatives[$index];
        $string = null === $race || $this->questions->isSpent() || !self::givesBackEveryString($branch, $context) ? null : CaptureWitness::textOf($branch, $context->pattern->unicodeMode);
        if (null === $string) {
            return null;
        }

        $match = $this->engine->match($race, $string);
        $marked = $match->groups['MARK'] ?? null;
        $winner = \is_string($marked) && (int) $marked < $index ? (int) $marked : null;
        $winner ??= self::startingText('-'.$string, $places, $lengths, $nothingFails) ?? self::startingText('i'.Ascii::lower($string), $places, $lengths, $nothingFails);
        if (null === $winner || !$this->readsAsWritten($node, $branch, $node->alternatives[$winner], $nothingFails, $context)) {
            return null;
        }

        // The whole string first, where the earlier branch read it whole.
        foreach (array_unique([$nothingFails && ($match->groups[0] ?? null) !== $string, $nothingFails]) as $byItsStart) {
            if ($this->provesTheWinner($branch, $flags[$index], $node->alternatives[$winner], $flags[$winner], $byItsStart, $context)) {
                return [$winner, $byItsStart];
            }
        }

        return null;
    }

    private function provesTheWinner(NodeInterface $branch, string $flags, NodeInterface $winner, string $winnerFlags, bool $byItsStart, LintContext $context): bool
    {
        $spelled = LanguageQuestions::spelledFlags($context, $branch);
        if (null === $spelled || ($byItsStart && !self::winsByItsStart($winner, true)) || !$this->questions->allows()) {
            return false;
        }

        return true === LanguageQuestions::isSubset(
            LanguageQuestions::pattern($context, self::scoped($branch, $flags, $spelled, $context), '', $spelled),
            LanguageQuestions::pattern($context, self::scoped($winner, $winnerFlags, $spelled, $context).($byItsStart ? '[\s\S]*' : ''), '', $spelled),
            $context->dfas,
            $context->target,
        );
    }

    /**
     * Whether matching the start of a string is enough for the branch to win
     * there: nothing can fail after it, and it reads something. An empty
     * match is refused where preg_match_all() goes on after one.
     */
    private static function winsByItsStart(NodeInterface $branch, bool $nothingFails): bool
    {
        return $nothingFails && !NodePredicates::canBeEmpty($branch);
    }

    /**
     * The branch as written, under its flags. A "# ..." comment that ends it
     * under x ends at the line break added.
     */
    private static function scoped(NodeInterface $branch, string $flags, string $spelled, LintContext $context): string
    {
        return LanguageQuestions::scoped(LanguageQuestions::text($branch, $context).(str_contains($flags, 'x') ? "\n" : ''), $flags, $spelled);
    }

    /**
     * Whether the engine tries every string the node matches, whatever
     * stands around it, when what follows fails: characters, repeats that
     * give back, and groups of them. "\R" and "\X" give nothing back, and
     * under (*CRLF) a dot reads a "\r" but where a "\n" follows.
     */
    private static function givesBackEveryString(NodeInterface $node, LintContext $context): bool
    {
        if ($node instanceof LiteralNode || $node instanceof CharLiteralNode || $node instanceof CharClassNode
            || $node instanceof UnicodePropNode || $node instanceof CommentNode
        ) {
            return true;
        }

        if ($node instanceof DotNode || ($node instanceof CharTypeNode && 'N' === $node->value)) {
            return 'CRLF' !== StartOptions::newline($context->pattern->source);
        }

        if ($node instanceof CharTypeNode) {
            return !\in_array($node->value, ['R', 'X', 'C'], true);
        }

        $structure = $node instanceof SequenceNode
            || $node instanceof AlternationNode
            || ($node instanceof QuantifierNode && QuantifierType::Possessive !== $node->type)
            || ($node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::InlineFlags, GroupType::BranchReset], true));
        if (!$structure) {
            return false;
        }

        foreach ($node->getChildren() as $child) {
            if (!self::givesBackEveryString($child, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether what follows the alternation, tried after the earlier branch,
     * would do no better after this one: it reads no group of theirs, and
     * PCRE2 makes no repeat possessive that is not written so.
     */
    private function readsAsWritten(AlternationNode $node, NodeInterface $branch, NodeInterface $winner, bool $nothingFails, LintContext $context): bool
    {
        if ($nothingFails) {
            return true;
        }

        $root = $context->parents()[0] ?? $node;
        if ((self::holdsACapture($branch) || self::holdsACapture($winner))
            && ($this->readsAGroup ??= self::holds($root, static fn (NodeInterface $node): bool => $node instanceof BackrefNode || $node instanceof ConditionalNode || ($node instanceof GroupNode && GroupType::ScanSubstring === $node->type)))
        ) {
            return false;
        }

        return $this->repeatsAsWritten ??= self::repeatsAsWritten($root, $context);
    }

    private static function repeatsAsWritten(NodeInterface $root, LintContext $context): bool
    {
        $regex = new RegexNode($root, $context->pattern->flags, $context->pattern->delimiter, $root->getStartPosition(), $root->getEndPosition(), source: $context->pattern->source);

        return null === AutoPossession::repeatBeforeSkippableGroup($root)
            && null === AutoPossession::repeatMadePossessiveBesideLastByte($regex, $context->target)
            && null === AutoPossession::repeatMadePossessiveBesideNonSpace($regex, $context->target)
            && null === NewlineSequencePossession::repeat($regex);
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

    private static function holdsACapture(NodeInterface $node): bool
    {
        return self::holds($node, static fn (NodeInterface $node): bool => $node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named], true));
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

    private static function unreachable(NodeInterface $branch, NodeInterface $winner, bool $byItsStart, LintContext $context): RuleViolation
    {
        [$quote, $before] = SourceQuote::apart($branch, $winner, $context);
        // Moved before the winner, the branch would match more, or fill its
        // own group: unless both are the same text.
        $moves = ($byItsStart || self::holdsACapture($branch)) && LanguageQuestions::text($branch, $context) !== LanguageQuestions::text($winner, $context);

        return RuleViolation::at(
            self::ID_UNREACHABLE,
            \sprintf('Alternation branch "%s"', $quote),
            $branch->getStartPosition(),
            \sprintf(' is never taken: "%s" before it %s.', $before, $byItsStart ? 'always matches first' : 'matches all it matches'),
            $moves ? \sprintf('Put "%s" before "%s", or remove it.', $quote, $before) : 'Remove it.',
            end: $branch->getEndPosition(),
        );
    }
}
