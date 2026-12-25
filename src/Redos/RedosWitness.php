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

namespace PHPRegex\Redos;

use PHPRegex\Redos\Backtrack\WitnessRenderer;

/**
 * The input that drives a match attempt into its worst case: the prefix,
 * the pump repeated n times, then the suffix. The parts hold raw bytes;
 * render() and toArray() give them as PHP double-quoted literals, with
 * every character outside printable ASCII escaped. $call is the call of
 * preg_match() the input costs that much in: some witnesses need the call
 * without $matches.
 *
 * $minRepetitions is the least n the input costs something on in the
 * interpreter, and $minRepetitionsUnderJit under the JIT, which PHP runs by
 * default. Both are 0 where the first repetitions show the cost. PCRE2 stops
 * at once on an input shorter than the shortest match, and on one without
 * the last character a match needs, which it looks for on a subject of fewer
 * than 5,000 bytes, or 5,000,000 where the match may start anywhere; the JIT
 * looks for it on 500,000 bytes, wherever the match may start.
 *
 * Each is null where no such n is known at the limits PHP sets by default: a
 * loop that keeps something for each round, "(?:a|[^b])+", runs out of the
 * stack of the JIT, or passes pcre.recursion_limit, before the cost shows.
 *
 * @api
 *
 * @phpstan-type WitnessArray array{prefix: string, pump: string, suffix: string, call: value-of<WitnessCall>, min_repetitions: int|null, min_repetitions_under_jit: int|null}
 */
final class RedosWitness
{
    /**
     * @internal built by RedosAnalyzer::analyze(), for RedosAnalysis::$witness
     *
     * @param WitnessCall $call                   the call of preg_match() the input costs that much in, the one with $matches unless it needs the other
     * @param int|null    $minRepetitions         the repetitions of the pump the cost shows from in the interpreter; 0 when the first ones show it, null when none are known to at PHP's default limits
     * @param int|null    $minRepetitionsUnderJit those it shows from under the JIT
     */
    public function __construct(
        public readonly string $prefix,
        public readonly string $pump,
        public readonly string $suffix,
        public readonly bool $unicode,
        public readonly WitnessCall $call = WitnessCall::WithMatches,
        public readonly ?int $minRepetitions = 0,
        public readonly ?int $minRepetitionsUnderJit = 0,
    ) {}

    /**
     * The raw input: the prefix, the pump repeated, then the suffix.
     */
    public function build(int $repetitions): string
    {
        return $this->prefix.str_repeat($this->pump, max(0, $repetitions)).$this->suffix;
    }

    /**
     * The canonical form, e.g. "aaa" . "a" x n . "!"; an empty prefix or
     * suffix is left out, and the least n is said where the first ones cost
     * nothing: "<" . "-" x n, n >= 4999 (500000 under the JIT). One number
     * stands for both where they are the same, and "without the JIT" follows
     * it where none is known under it.
     */
    public function render(): string
    {
        $parts = [];
        if ('' !== $this->prefix) {
            $parts[] = '"'.WitnessRenderer::literal($this->prefix, $this->unicode).'"';
        }

        $parts[] = '"'.WitnessRenderer::literal($this->pump, $this->unicode).'" x n';
        if ('' !== $this->suffix) {
            $parts[] = '"'.WitnessRenderer::literal($this->suffix, $this->unicode).'"';
        }

        [$from, $underJit] = [$this->minRepetitions, $this->minRepetitionsUnderJit];

        return implode(' . ', $parts).match (true) {
            null === $from && null === $underJit => ', no n known at PHP\'s default limits',
            null === $from => \sprintf(', n >= %d under the JIT', $underJit),
            null === $underJit => \sprintf(', n >= %d without the JIT', $from),
            $from !== $underJit => \sprintf(', n >= %d (%d under the JIT)', $from, $underJit),
            0 === $from => '',
            default => \sprintf(', n >= %d', $from),
        };
    }

    /**
     * Each part as the inside of a PHP double-quoted literal, the call that
     * pays the cost, and the least n, in the interpreter and under the JIT.
     *
     * @return WitnessArray
     */
    public function toArray(): array
    {
        return [
            'prefix' => WitnessRenderer::literal($this->prefix, $this->unicode),
            'pump' => WitnessRenderer::literal($this->pump, $this->unicode),
            'suffix' => WitnessRenderer::literal($this->suffix, $this->unicode),
            'call' => $this->call->value,
            'min_repetitions' => $this->minRepetitions,
            'min_repetitions_under_jit' => $this->minRepetitionsUnderJit,
        ];
    }
}
