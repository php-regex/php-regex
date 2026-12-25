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

use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * The branches of an alternation tried by the engine on a string of one of
 * them, in the order given: the one that wins there is the only one worth a
 * question to the automata. It proves nothing by itself.
 *
 * @internal
 */
final class BranchRace
{
    /**
     * How much the runs of one pattern may read, in bytes of the race each
     * runs, its start options included: some tens of milliseconds, and well
     * above what a pattern of the corpus takes.
     */
    public const BYTES_PER_PATTERN = 2_000_000;

    /**
     * What the engine may spend on one run: a branch that backtracks more
     * than that on a string of another names no winner.
     */
    private const STEPS_PER_RUN = 10_000;

    /**
     * The flags each branch is read under.
     *
     * @var array<string>
     */
    public readonly array $flags;

    /**
     * The case each literal branch is read in, "i" or "-", then its text,
     * folded where it is read caselessly; null for a branch that is no
     * literal.
     *
     * @var array<int, string|null>
     */
    public readonly array $texts;

    /**
     * The branches a run tries, null when there is none to try.
     */
    private readonly ?string $pattern;

    private readonly PcreEngine $engine;

    /**
     * @param list<int> $order the index of each branch that runs
     */
    public function __construct(
        private readonly AlternationNode $node,
        private readonly LintContext $context,
        array $order,
        private readonly bool $nothingFails,
    ) {
        $this->engine = new PcreEngine();
        $this->flags = $context->flagsAtEachChild($node);
        $texts = [];
        foreach ($node->alternatives as $index => $branch) {
            $texts[$index] = self::literalText($branch, $this->flags[$index], $context);
        }

        $this->texts = $texts;
        $this->pattern = $this->pattern($order);
    }

    /**
     * What wins on a string built from the branch, literal branches aside:
     * the string, the index of the branch that wins, null without one, and
     * whether it reads the string whole. Null where no string can be built,
     * where the branch may not match all its strings, or where the runs of
     * the pattern have read all they may.
     *
     * @return ?array{string, int|null, bool}
     */
    public function run(int $index, QuestionBudget $bytes): ?array
    {
        $branch = $this->node->alternatives[$index];
        if (null === $this->pattern || $bytes->isSpent() || !self::givesBackEveryString($branch, $this->context)) {
            return null;
        }

        $string = CaptureWitness::textOf($branch, $this->context->pattern->unicodeMode);
        if (null === $string || !$bytes->allows(\strlen($this->pattern))) {
            return null;
        }

        $match = $this->engine->match($this->pattern, $string, limits: new PcreLimits(self::STEPS_PER_RUN, self::STEPS_PER_RUN));
        // Where ini_set() is disabled the pattern sets the limits itself.
        if (PcreEngine::limitsWereNotSet($match)) {
            $limited = self::limited($this->pattern);
            if (null === $limited) {
                return null;
            }

            $match = $this->engine->match($limited, $string);
        }

        $groups = $match->groups;
        $marked = $groups['MARK'] ?? null;

        return [$string, \is_string($marked) ? (int) $marked : null, ($groups[0] ?? null) === $string];
    }

    /**
     * Whether matching the start of a string is enough for the branch to win
     * there: nothing can fail after it, and it reads something. An empty
     * match is refused where preg_match_all() goes on after one.
     */
    public function winsByItsStart(int $index): bool
    {
        return $this->nothingFails && !NodePredicates::canBeEmpty($this->node->alternatives[$index]);
    }

    /**
     * The branch as written, under its flags. A "# ..." comment that ends it
     * under x ends at the line break added.
     */
    public function scoped(int $index, string $spelled): string
    {
        $flags = $this->flags[$index];

        return LanguageQuestions::scoped(LanguageQuestions::text($this->node->alternatives[$index], $this->context).(str_contains($flags, 'x') ? "\n" : ''), $flags, $spelled);
    }

    /**
     * The branches that are no literal, each marked with its index; null
     * without one.
     *
     * @param list<int> $order
     */
    private function pattern(array $order): ?string
    {
        // The race runs under PCRE2's own tables: those of another locale
        // may let another branch win.
        $spelled = \in_array(null, $this->texts, true) && CharacterTables::BUILT_IN === $this->context->target->locale ? LanguageQuestions::spelledFlags($this->context, $this->node) : null;
        if (null === $spelled) {
            return null;
        }

        $branches = [];
        foreach ($order as $index) {
            if (null === $this->texts[$index] && self::givesBackEveryString($this->node->alternatives[$index], $this->context)) {
                $branches[] = $this->scoped($index, $spelled).($this->winsByItsStart($index) ? '' : '\z').'(*:'.$index.')';
            }
        }

        return [] === $branches ? null : LanguageQuestions::pattern($this->context, '\A(?:'.implode('|', $branches).')', '', $spelled);
    }

    /**
     * The pattern with the limits of a run written in it, between other
     * delimiters where they hold its own: "=" or "_". Null where the
     * pattern holds every other one.
     */
    private static function limited(string $pattern): ?string
    {
        $limits = \sprintf('(*LIMIT_MATCH=%1$d)(*LIMIT_DEPTH=%1$d)', self::STEPS_PER_RUN);
        $parts = NoJit::split($pattern);
        if (null === $parts) {
            return null;
        }

        [$open, $body, $close, $flags] = $parts;
        if ($open !== $close || !str_contains($limits, $open)) {
            return $open.$limits.$body.$close.$flags;
        }

        $other = NoJit::delimiterOutside($body);

        return null === $other ? null : $other.$limits.$body.$other.$flags;
    }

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
            return 'CRLF' !== $context->newline();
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
}
