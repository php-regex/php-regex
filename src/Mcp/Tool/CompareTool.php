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
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\IntersectionResult;
use PHPRegex\Automata\Solver\SubsetResult;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Mcp\ToolDefinition;
use PHPRegex\Mcp\ToolResult;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Toolkit\Report\Comparison;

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
    /**
     * The NFA states the searches of one call may read. The limits of the
     * command count states and transitions, and what one transition reads
     * grows with the patterns: 1,700 bytes of alternatives take a minute and
     * more before they are refused, and "[ab]*a[ab]{12}(?:||||||||){390}"
     * beside its twin with "b" 780 MB. This many take 4 seconds and 230 MB
     * at most of all that was measured, and /(a|b)*a(a|b){12}/, 8,192
     * states, reads a quarter of them.
     */
    private const MAX_STATES_READ = 5_000_000;

    public function definition(): ToolDefinition
    {
        return new ToolDefinition(
            'regex_compare',
            'Compare two regex patterns',
            'Whether two PCRE patterns written as in PHP source (/…/flags) share a subject, whether the second matches every subject the first does, or whether both match the same subjects. The answer holds for every subject, not for a sample of them. Two patterns that share a subject come with one, and two that differ with one that only one of them matches; when there is no such subject, the answer has none to give. Each pattern has to match the whole subject, as if written between \A and \z: /a/ and /^a$/ match the same ones. A pattern the comparison cannot read, or two too large to compare, are refused with the reason, never approximated.',
            ToolSchema::input([
                'method' => ['type' => 'string', 'enum' => Comparison::METHODS, 'description' => 'intersection (default): do they share a subject? subset: does pattern2 match every subject pattern1 does? equivalence: do they match the same subjects?'],
            ], ['pattern1', 'pattern2'], ['pattern1' => 'The first pattern', 'pattern2' => 'The second pattern']),
            ToolSchema::output([
                'pattern1' => ['type' => 'string'],
                'pattern2' => ['type' => 'string'],
                'method' => ['type' => 'string'],
                'disjoint' => ['type' => ['boolean', 'null']],
                'subset' => ['type' => ['boolean', 'null']],
                'equivalent' => ['type' => ['boolean', 'null']],
                'example' => ['type' => ['string', 'null']],
                'counterexample' => ['type' => ['string', 'null']],
                'left_only_example' => ['type' => ['string', 'null']],
                'right_only_example' => ['type' => ['string', 'null']],
                'encoding' => ['type' => 'string', 'description' => 'How the examples are written: "utf-8" when every one is UTF-8; "hex", two digits a byte, when one is not.'],
                'notes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What the verdict leaves unsaid: that a pattern matches no whole subject, which is enough for the check to pass, or that a limit was reached before that was known.'],
                'algorithms' => ['type' => 'object'],
                'elapsed_ms' => ['type' => 'number'],
            ], ['pattern1', 'pattern2', 'method', 'disjoint', 'subset', 'equivalent', 'example', 'counterexample', 'left_only_example', 'right_only_example', 'encoding', 'notes', 'algorithms', 'elapsed_ms'], ['pattern1_range', 'pattern2_range']),
            $this,
        );
    }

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
        if (!\is_string($method) || !\in_array($method, Comparison::METHODS, true)) {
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
        $options = (new SolverOptions(matchMode: MatchMode::Full))->withStatesRead(self::MAX_STATES_READ);

        try {
            $comparison = Comparison::of(new LanguageSolver($floor), $pattern1, $pattern2, $method, $options);
        } catch (ComplexityException $e) {
            // A valid pattern the automata cannot read, or two too large.
            return ToolResult::failure($e->getMessage(), 'pattern');
        }

        $result = $comparison->result;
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
            null === $comparison->note ? null : 'Note: '.$comparison->note,
            self::rangeFinding($floor, $later, $pattern1, 'Pattern 1: '),
            self::rangeFinding($floor, $later, $pattern2, 'Pattern 2: '),
            self::notes($target),
        );

        return ToolResult::document($text, $comparison->document($target, RangePoints::of($floor, $later, $pattern1), RangePoints::of($floor, $later, $pattern2)));
    }
}
