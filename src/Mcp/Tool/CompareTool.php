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

namespace PHPRegex\Mcp\Tool;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\IntersectionResult;
use PHPRegex\Automata\Solver\SubsetResult;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Mcp\ToolResult;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * regex_compare: whether two patterns share a subject, whether the second
 * matches all the first does, or whether they match the same ones, the
 * document `regex compare --json` prints. A check that does not pass is
 * the answer, not a failure of the tool.
 *
 * @internal
 */
final class CompareTool extends AbstractTool
{
    public const METHODS = ['intersection', 'subset', 'equivalence'];

    /**
     * Fewer than the command's: the tables of 8,000 states take more than
     * the 128 MB PHP gives a script by default, and running out of memory
     * ends the server, not the call.
     */
    private const MAX_DFA_STATES = 4000;

    public function execute(array $arguments): ToolResult
    {
        $pattern1 = self::pattern($arguments, 'pattern1');
        if ($pattern1 instanceof ToolResult) {
            return $pattern1;
        }
        $pattern2 = self::pattern($arguments, 'pattern2');
        if ($pattern2 instanceof ToolResult) {
            return $pattern2;
        }
        $method = $arguments['method'] ?? 'intersection';
        if (!\is_string($method) || !\in_array($method, self::METHODS, true)) {
            return ToolResult::failure('The "method" argument must be intersection, subset or equivalence.', 'usage');
        }
        $judged = $this->regex($arguments);
        if ($judged instanceof ToolResult) {
            return $judged;
        }
        [$regex, $target] = $judged;

        $refusal = self::refusal($regex, $pattern1, 'Pattern 1: ') ?? self::refusal($regex, $pattern2, 'Pattern 2: ');
        if (null !== $refusal) {
            return $refusal;
        }

        $floor = $regex->parser();
        $solver = new LanguageSolver($floor);
        $options = new SolverOptions(maxDfaStates: self::MAX_DFA_STATES);
        $start = hrtime(true);

        try {
            $result = match ($method) {
                'intersection' => $solver->intersection($pattern1, $pattern2, $options),
                'subset' => $solver->subsetOf($pattern1, $pattern2, $options),
                default => $solver->equivalent($pattern1, $pattern2, $options),
            };
        } catch (ComplexityException $e) {
            // A valid pattern the automata cannot read, or two too large.
            return ToolResult::failure($e->getMessage(), 'pattern');
        }
        $elapsed = (hrtime(true) - $start) / 1_000_000;

        // A check that does not pass always comes with its subject.
        $only = static fn (string $one, ?string $subject, string $other): ?string => null === $subject ? null : \sprintf('%s matches the whole of %s, %s does not.', $one, DisplayEscaper::quote($subject), $other);
        $verdict = match (true) {
            $result instanceof IntersectionResult => null === $result->example
                ? 'No whole subject matches both patterns.'
                : \sprintf('Both patterns match the whole of %s.', DisplayEscaper::quote($result->example)),
            $result instanceof SubsetResult => $only('Pattern 1', $result->counterExample, 'pattern 2')
                ?? 'Every whole subject pattern 1 matches, pattern 2 matches too.',
            $result->isEquivalent => 'The patterns match the same whole subjects.',
            default => self::lines(
                $only('Pattern 1', $result->leftOnlyExample, 'pattern 2'),
                $only('Pattern 2', $result->rightOnlyExample, 'pattern 1'),
            ),
        };

        $later = $target->rangeParsers($floor);
        $text = self::lines(
            $verdict,
            self::rangeFinding($floor, $later, $pattern1, 'Pattern 1: '),
            self::rangeFinding($floor, $later, $pattern2, 'Pattern 2: '),
            self::notes($target),
        );

        return ToolResult::document($text, [
            'pattern1' => $pattern1,
            'pattern2' => $pattern2,
            'method' => $method,
            'disjoint' => null,
            'subset' => null,
            'equivalent' => null,
            'example' => null,
            'counterexample' => null,
            'left_only_example' => null,
            'right_only_example' => null,
            ...$result->jsonSerialize(),
            'target' => $target->toArray(),
            'pattern1_range' => RangePoints::of($floor, $later, $pattern1),
            'pattern2_range' => RangePoints::of($floor, $later, $pattern2),
            'algorithms' => [
                'minimizer' => $options->minimizationAlgorithm->value,
                'determinizer' => $options->determinizationAlgorithm->value,
            ],
            'elapsed_ms' => round($elapsed, 2),
        ]);
    }
}
