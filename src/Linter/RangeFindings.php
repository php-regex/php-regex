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

namespace PHPRegex\Linter;

use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleId;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\UselessDFlagRule;
use PHPRegex\Linter\Rule\UselessIFlagRule;
use PHPRegex\Linter\Rule\UselessMFlagRule;
use PHPRegex\Linter\Rule\UselessSFlagRule;
use PHPRegex\Linter\Rule\UselessXFlagRule;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\RangeDiff;
use PHPRegex\Parser\Validation\TargetVerdict;

/**
 * What the later PHP versions of a range find in a pattern the floor
 * accepts, decided once for the lint and the language server: the lowest
 * version that refuses it; else the lowest that reads it into another
 * tree; else, when the trees are compared, a change of meaning that keeps
 * the tree. One finding at most: a refusal hides what a later version
 * reads otherwise, and either hides a change of meaning. And what they
 * take from the findings of the floor: a flag they read is no useless one.
 *
 * @internal
 */
final class RangeFindings
{
    private const USELESS_FLAG_RULES = [
        UselessDFlagRule::ID,
        UselessIFlagRule::ID,
        UselessMFlagRule::ID,
        UselessSFlagRule::ID,
        UselessXFlagRule::ID,
    ];

    /**
     * @param TargetVerdict|null       $refusedBy      the verdict of the lowest later version that refuses the pattern
     * @param string                   $refusedOn      the versions that refuse it, "PHP 8.5 and later"; empty when none does
     * @param PcreTarget|null          $readsOtherwise the lowest later version that reads the pattern into another tree
     * @param SilentMeaningChange|null $silentChange   the first change of meaning that keeps the tree
     */
    private function __construct(
        public readonly ?TargetVerdict $refusedBy = null,
        public readonly string $refusedOn = '',
        public readonly ?PcreTarget $readsOtherwise = null,
        public readonly ?SilentMeaningChange $silentChange = null,
    ) {}

    /**
     * The findings of the later versions of a range on a pattern the floor
     * accepts.
     *
     * @param RegexParser       $floor         the parser of the floor
     * @param list<RegexParser> $range         a parser for each version after the floor, in ascending order
     * @param RegexNode         $ast           the pattern as the floor parses it
     * @param bool              $comparesTrees whether another tree and a change of meaning are looked for
     */
    public static function of(RegexParser $floor, array $range, string $pattern, RegexNode $ast, bool $comparesTrees): self
    {
        if ([] === $range) {
            return new self();
        }

        $diff = (new RangeDiff($floor, $range))->diff($pattern, $comparesTrees);
        $refusedBy = $diff->refusedBy();
        if (null !== $refusedBy) {
            return new self($refusedBy, RangeWording::refusedOn($diff));
        }

        // RangeDiff compares the trees only when every version accepts the
        // pattern, and only when asked.
        if (null !== $diff->readsOtherwise) {
            return new self(readsOtherwise: $diff->readsOtherwise);
        }

        if (!$comparesTrees) {
            return new self();
        }

        $later = array_map(static fn (RegexParser $parser): PcreTarget => $parser->target(), $range);

        return new self(silentChange: SilentMeaningChange::first($ast, $floor->target(), $later));
    }

    /**
     * What the lint rules find at the floor, without a useless flag a later
     * version of the range reads: PCRE2 10.33, the one the PHP 7.4 series is
     * judged with, folds no byte past ASCII in "/(*UCP)[0-9]\xE9/i", and
     * 10.35, which PHP 8.0 bundles, does. A version that refuses
     * the pattern has no say: it runs no search with it. The later versions
     * are asked only about a flag the floor finds useless.
     *
     * @param list<RuleViolation> $violations what the rules find in the pattern at the floor
     * @param list<RegexParser>   $range      a parser for each version after the floor
     *
     * @return list<RuleViolation>
     */
    public static function withoutFlagsReadLater(array $violations, array $range, string $pattern): array
    {
        $useless = array_values(array_intersect(self::USELESS_FLAG_RULES, array_column($violations, 'id')));
        foreach ($range as $parser) {
            if ([] === $useless) {
                break;
            }

            $ast = $parser->validate($pattern)->ast;
            if (null === $ast) {
                continue;
            }

            // The rules of these flags alone.
            $rules = array_fill_keys(array_map(RuleId::short(...), $useless), true) + array_fill_keys(RuleCatalog::lintRuleIds(), false);
            $useless = array_values(array_intersect($useless, array_column((new PatternLinter($parser->target(), $rules))->analyze($ast), 'id')));
        }

        return array_values(array_filter(
            $violations,
            static fn (RuleViolation $violation): bool => !\in_array($violation->id, self::USELESS_FLAG_RULES, true) || \in_array($violation->id, $useless, true),
        ));
    }

    /**
     * The finding in the words of lint and the language server, as a
     * command that reads one pattern says it: the refusal, an error, else
     * the other tree or the change of meaning, a warning; both null when
     * nothing is found.
     *
     * @return array{refusal: string|null, warning: string|null}
     */
    public function wording(): array
    {
        if (null !== $this->refusedBy) {
            return ['refusal' => RangeWording::refusal($this->refusedOn, $this->refusedBy->validation), 'warning' => null];
        }

        if (null !== $this->readsOtherwise) {
            return ['refusal' => null, 'warning' => RangeWording::readsOtherwise($this->readsOtherwise)];
        }

        if (null !== $this->silentChange) {
            return ['refusal' => null, 'warning' => RangeWording::silentChange($this->silentChange->target, $this->silentChange->message)];
        }

        return ['refusal' => null, 'warning' => null];
    }
}
