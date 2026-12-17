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

namespace PHPRegex\Automata\Solver;

use PHPRegex\Parser\PcreTarget;

/**
 * Result of an equivalence check between two regexes.
 *
 * @phpstan-import-type TargetArray from PcreTarget
 */
final class EquivalenceResult implements \JsonSerializable
{
    /**
     * The PCRE2 release that ran the solver, the engine it asks what the
     * classes of the patterns hold: the running one. The patterns are read
     * for $target, which may be another PHP and PCRE2.
     */
    public readonly string $pcreVersion;

    /**
     * The PHP version, the PCRE2 release and the locale the patterns were
     * read for, the target of the solver's parser: it decides what a
     * pattern means, "a{,2}" a repeat from PCRE2 10.43 and text before.
     */
    public readonly PcreTarget $target;

    /**
     * @internal built by LanguageSolver::equivalent()
     *
     * @param bool            $isEquivalent     Whether both regexes accept the same language
     * @param string|null     $leftOnlyExample  Example accepted by left but not right
     * @param string|null     $rightOnlyExample Example accepted by right but not left
     * @param string|null     $pcreVersion      The PCRE2 release that ran the solver; the running one when null
     * @param PcreTarget|null $target           The target the patterns were read for; the running engine when null
     */
    public function __construct(
        public readonly bool $isEquivalent,
        public readonly ?string $leftOnlyExample = null,
        public readonly ?string $rightOnlyExample = null,
        ?string $pcreVersion = null,
        ?PcreTarget $target = null,
    ) {
        $this->pcreVersion = $pcreVersion ?? explode(' ', \PCRE_VERSION)[0];
        $this->target = $target ?? PcreTarget::runtime();
    }

    /**
     * The result as a JSON document names it: the verdict, the example only
     * the left pattern matches or else the one only the right does, each of
     * the two, and the target the patterns were read for. An example is
     * written as found: one of a pattern without "u" may hold bytes that
     * are no UTF-8, which json_encode() takes under
     * JSON_INVALID_UTF8_SUBSTITUTE.
     *
     * @return array{equivalent: bool, counterexample: string|null, left_only_example: string|null, right_only_example: string|null, target: TargetArray}
     */
    public function jsonSerialize(): array
    {
        return [
            'equivalent' => $this->isEquivalent,
            'counterexample' => $this->leftOnlyExample ?? $this->rightOnlyExample,
            'left_only_example' => $this->leftOnlyExample,
            'right_only_example' => $this->rightOnlyExample,
            'target' => $this->target->toArray(),
        ];
    }
}
