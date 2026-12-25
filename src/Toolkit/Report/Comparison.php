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

namespace PHPRegex\Toolkit\Report;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\EquivalenceResult;
use PHPRegex\Automata\Solver\IntersectionResult;
use PHPRegex\Automata\Solver\SubsetResult;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Json\JsonDocument;

/**
 * One comparison of two patterns, and the document that holds it: what the
 * compare command and the tool of the MCP server share.
 *
 * @internal
 *
 * @phpstan-import-type RangePoint from RangePoints
 * @phpstan-import-type TargetDescription from ProjectTarget
 */
final class Comparison
{
    public const METHODS = ['intersection', 'subset', 'equivalence'];

    private function __construct(
        private readonly string $pattern1,
        private readonly string $pattern2,
        private readonly string $method,
        private readonly SolverOptions $options,
        public readonly IntersectionResult|SubsetResult|EquivalenceResult $result,
        /**
         * Whether the patterns are disjoint, the first a subset of the
         * second, or the two equivalent, as the method asks.
         */
        public readonly bool $passes,
        /**
         * What a check that passes leaves unsaid: a pattern that matches no
         * subject passes it whatever the other one is, or may be such a
         * pattern, where a limit was reached before the answer.
         */
        public readonly ?string $note,
        /**
         * In milliseconds.
         */
        public readonly float $elapsed,
    ) {}

    /**
     * @param value-of<self::METHODS> $method
     *
     * @throws ParserException        when a pattern does not parse
     * @throws SemanticErrorException when the target refuses a pattern
     * @throws ComplexityException    when the solver cannot read a pattern, or passes a limit
     */
    public static function of(LanguageSolver $solver, string $pattern1, string $pattern2, string $method, SolverOptions $options): self
    {
        $start = hrtime(true);
        $result = match ($method) {
            'intersection' => $solver->intersection($pattern1, $pattern2, $options),
            'subset' => $solver->subsetOf($pattern1, $pattern2, $options),
            'equivalence' => $solver->equivalent($pattern1, $pattern2, $options),
        };
        $passes = match (true) {
            $result instanceof IntersectionResult => $result->isEmpty,
            $result instanceof SubsetResult => $result->isSubset,
            $result instanceof EquivalenceResult => $result->isEquivalent,
        };
        $note = $passes ? self::note($solver, $pattern1, $pattern2, $method, $options) : null;

        return new self($pattern1, $pattern2, $method, $options, $result, $passes, $note, (hrtime(true) - $start) / 1_000_000);
    }

    /**
     * Every key whatever the method, in the same order, null where the
     * method fills none.
     *
     * @param ProjectTarget    $target  the one the patterns are judged for, in place of the solver's
     * @param list<RangePoint> $points1 the verdict of each version of the range on the first pattern
     * @param list<RangePoint> $points2
     *
     * @return array{pattern1: string, pattern2: string, method: string, disjoint: bool|null, subset: bool|null, equivalent: bool|null, example: string|null, counterexample: string|null, left_only_example: string|null, right_only_example: string|null, encoding: 'hex'|'utf-8', notes: list<string>, target: array<string, string|list<TargetDescription>|null>, pattern1_range: list<RangePoint>, pattern2_range: list<RangePoint>, algorithms: array{minimizer: string, determinizer: string}, elapsed_ms: float}
     */
    public function document(ProjectTarget $target, array $points1, array $points2): array
    {
        $verdict = $this->result->jsonSerialize();
        [$examples, $encoding] = JsonDocument::exactStrings(array_filter($verdict, \is_string(...)));

        return [
            'pattern1' => $this->pattern1,
            'pattern2' => $this->pattern2,
            'method' => $this->method,
            'disjoint' => $verdict['disjoint'] ?? null,
            'subset' => $verdict['subset'] ?? null,
            'equivalent' => $verdict['equivalent'] ?? null,
            'example' => $examples['example'] ?? null,
            'counterexample' => $examples['counterexample'] ?? null,
            'left_only_example' => $examples['left_only_example'] ?? null,
            'right_only_example' => $examples['right_only_example'] ?? null,
            'encoding' => $encoding,
            'notes' => null === $this->note ? [] : [$this->note],
            'target' => $target->toArray(),
            'pattern1_range' => $points1,
            'pattern2_range' => $points2,
            'algorithms' => [
                'minimizer' => $this->options->minimizationAlgorithm->value,
                'determinizer' => $this->options->determinizationAlgorithm->value,
            ],
            'elapsed_ms' => round($this->elapsed, 2),
        ];
    }

    /**
     * The note of a check that passes, or null when it leaves nothing
     * unsaid.
     *
     * @param value-of<self::METHODS> $method
     */
    private static function note(LanguageSolver $solver, string $pattern1, string $pattern2, string $method, SolverOptions $options): ?string
    {
        $empty1 = self::isEmpty($solver, $pattern1, $options);
        if (false === $empty1 && 'intersection' !== $method) {
            // The second pattern matches whatever the first does.
            return null;
        }

        $empty2 = $pattern1 === $pattern2 ? $empty1 : self::isEmpty($solver, $pattern2, $options);
        // What the check that passed says of one from the other: the first
        // matches nothing the second does not, or both match the same.
        if (true === $empty2 && 'intersection' !== $method) {
            $empty1 = true;
        }
        if ('equivalence' === $method) {
            $empty1 ??= $empty2;
            $empty2 ??= $empty1;
        }

        $none = match (true) {
            true === $empty1 && true === $empty2 => 'Neither pattern matches a',
            true === $empty1 => 'Pattern 1 matches no',
            true === $empty2 => 'Pattern 2 matches no',
            default => null,
        };
        if (null !== $none) {
            return $none.' subject as a whole, which is enough for the check to pass.';
        }

        $unknown = match (true) {
            null === $empty1 && null === $empty2 => 'either pattern',
            null === $empty1 => 'pattern 1',
            null === $empty2 => 'pattern 2',
            default => null,
        };

        return null === $unknown ? null : \sprintf('It is not known whether %s matches a subject as a whole, as a limit was reached first: matching none is enough for the check to pass.', $unknown);
    }

    /**
     * Whether the pattern matches no subject; null where a limit is reached
     * first, which says nothing of it. Where the engine may miss a match,
     * the solver refuses to give one: there is one to give.
     */
    private static function isEmpty(LanguageSolver $solver, string $pattern, SolverOptions $options): ?bool
    {
        try {
            return $solver->intersection($pattern, $pattern, $options)->isEmpty;
        } catch (ComplexityException $e) {
            return $e->isLimitReached() ? null : false;
        }
    }
}
