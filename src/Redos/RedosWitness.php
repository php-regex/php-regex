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
 * interpreter, at the limits PHP sets by default, and
 * $minRepetitionsUnderJit under the JIT, which PHP runs by default. Both are
 * 0 where the first repetitions show the cost. PCRE2 stops at once on an
 * input shorter than the shortest match, and on one without the last
 * character a match needs, which it looks for on a subject of fewer than
 * 5,000 bytes, or 5,000,000 where the match may start anywhere; the JIT
 * looks for it on 500,000 bytes, wherever the match may start. A number is
 * the one the running PHP pays from, asked on that input and on the one a
 * repetition shorter.
 *
 * Each is null where there is no such number, and $noRepetitions, or
 * $noRepetitionsUnderJit, says why: a loop that keeps something for each
 * round, "(?:a|[^b])+", runs out of the stack of the JIT, or passes
 * pcre.recursion_limit, before the cost shows, on any length; or the number
 * is not known; or that engine was not asked.
 *
 * @api
 *
 * @phpstan-type WitnessArray array{prefix: string, pump: string, suffix: string, call: value-of<WitnessCall>, min_repetitions: int|null, min_repetitions_under_jit: int|null}
 */
final class RedosWitness
{
    /**
     * The repetitions of the pump the cost shows from in the interpreter; 0
     * when the first ones show it, null when there is no such number.
     */
    public readonly ?int $minRepetitions;

    /**
     * Those it shows from under the JIT.
     */
    public readonly ?int $minRepetitionsUnderJit;

    /**
     * Why $minRepetitions is null; null when it is not.
     */
    public readonly ?NoRepetitions $noRepetitions;

    /**
     * Why $minRepetitionsUnderJit is null; null when it is not.
     */
    public readonly ?NoRepetitions $noRepetitionsUnderJit;

    /**
     * @internal built by RedosAnalyzer::analyze(), for RedosAnalysis::$witness
     *
     * @param WitnessCall            $call                   the call of preg_match() the input costs that much in, the one with $matches unless it needs the other
     * @param int|NoRepetitions|null $minRepetitions         the repetitions of the pump the cost shows from in the interpreter, 0 when the first ones show it, or why there is no such number; null when it is not known
     * @param int|NoRepetitions|null $minRepetitionsUnderJit those it shows from under the JIT
     */
    public function __construct(
        public readonly string $prefix,
        public readonly string $pump,
        public readonly string $suffix,
        public readonly bool $unicode,
        public readonly WitnessCall $call = WitnessCall::WithMatches,
        int|NoRepetitions|null $minRepetitions = 0,
        int|NoRepetitions|null $minRepetitionsUnderJit = 0,
    ) {
        $this->minRepetitions = \is_int($minRepetitions) ? $minRepetitions : null;
        $this->minRepetitionsUnderJit = \is_int($minRepetitionsUnderJit) ? $minRepetitionsUnderJit : null;
        $this->noRepetitions = \is_int($minRepetitions) ? null : $minRepetitions ?? NoRepetitions::NotKnown;
        $this->noRepetitionsUnderJit = \is_int($minRepetitionsUnderJit) ? null : $minRepetitionsUnderJit ?? NoRepetitions::NotKnown;
    }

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
     * stands for both where they are the same. Where there is none, the form
     * says whether PHP stops the input at its default limits on any length,
     * "n >= 2500 without the JIT", or no number is known, or that engine was
     * not asked; a JIT that was not asked goes unsaid where the first
     * repetitions cost without it.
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

        return implode(' . ', $parts).(null === $this->minRepetitions ? $this->withoutANumber() : $this->from($this->minRepetitions));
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

    /**
     * What render() says of a cost that shows from so many repetitions on in
     * the interpreter.
     */
    private function from(int $repetitions): string
    {
        $underJit = $this->minRepetitionsUnderJit;
        if ($repetitions === $underJit || (0 === $repetitions && NoRepetitions::NotAsked === $this->noRepetitionsUnderJit)) {
            return 0 === $repetitions ? '' : ', n >= '.$repetitions;
        }

        return (0 === $repetitions ? ', any n' : ', n >= '.$repetitions).match ($this->noRepetitionsUnderJit) {
            null => 0 === $underJit ? ' (any n under the JIT)' : \sprintf(' (%d under the JIT)', $underJit),
            NoRepetitions::StoppedByLimits => ' without the JIT',
            NoRepetitions::NotKnown => ' (not known under the JIT)',
            NoRepetitions::NotAsked => ' (the JIT was not asked)',
        };
    }

    /**
     * What it says where the interpreter has no such number.
     */
    private function withoutANumber(): string
    {
        $isStopped = NoRepetitions::StoppedByLimits === $this->noRepetitions;
        if (null !== $this->minRepetitionsUnderJit) {
            return (0 === $this->minRepetitionsUnderJit ? ', any n' : ', n >= '.$this->minRepetitionsUnderJit).' under the JIT'.($isStopped ? '' : ' (not known without it)');
        }

        if ($this->noRepetitions === $this->noRepetitionsUnderJit) {
            return match ($this->noRepetitions) {
                NoRepetitions::StoppedByLimits => ', no n at PHP\'s default limits',
                NoRepetitions::NotAsked => ', n not known: PHP was not asked',
                default => ', n not known',
            };
        }

        return match ($this->noRepetitionsUnderJit) {
            NoRepetitions::StoppedByLimits => ', no n at PHP\'s default limits under the JIT, not known without it',
            NoRepetitions::NotAsked => ($isStopped ? ', no n at PHP\'s default limits' : ', n not known').' without the JIT, which was not asked',
            default => ($isStopped ? ', no n at PHP\'s default limits' : ', n not known').' without the JIT, not known under it',
        };
    }
}
