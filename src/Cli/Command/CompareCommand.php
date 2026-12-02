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

namespace PHPRegex\Cli\Command;

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Minimization\MinimizationAlgorithm;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Cli\ConsoleStyle;
use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Text\Ascii;

/**
 * @internal
 *
 * @phpstan-type CompareArguments array{pattern1: string, pattern2: string, method: string, minimizer: string, determinizer: string, error: ?string}
 */
final class CompareCommand extends AbstractCommand
{
    private const METHOD_INTERSECTION = 'intersection';
    private const METHOD_SUBSET = 'subset';
    private const METHOD_EQUIVALENCE = 'equivalence';

    public function getName(): string
    {
        return 'compare';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Compare two regex patterns using automata logic';
    }

    public function run(Input $input, Output $output): int
    {
        $parsed = $this->parseArguments($input->args);
        if (null !== $parsed['error']) {
            $output->writeError($output->error('Error: '.$parsed['error']."\n"));
            $output->writeError(self::options()->usage);

            return self::INVALID;
        }

        $range = $this->resolveTarget($input, $output);
        if (null === $range) {
            return self::INVALID;
        }

        // Each pattern is judged over the range: the comparison itself is
        // the floor's.
        $exitCode = $this->compare($input, $output, $range, $parsed);
        // Each line names the pattern it is about, as the banner does.
        $exitCode = $this->reportRange($output, $range, $parsed['pattern1'], $exitCode, 'Pattern 1: ');

        return $this->reportRange($output, $range, $parsed['pattern2'], $exitCode, 'Pattern 2: ');
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::Patterns, [
            Option::value('--method', '<method>', 'intersection (default), subset, or equivalence'),
            Option::value('--determinizer', '<algo>', 'subset-indexed (default) or subset'),
            Option::value('--minimizer', '<algo>', 'hopcroft (default) or moore'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex compare <pattern1> <pattern2> [--method intersection|subset|equivalence] [--minimizer hopcroft|moore] [--determinizer subset|subset-indexed]\n");
    }

    /**
     * The comparison of the two patterns, at the floor.
     *
     * @param CompareArguments $parsed
     */
    private function compare(Input $input, Output $output, TargetRange $range, array $parsed): int
    {
        $regex = $range->regex;

        $solver = new LanguageSolver($regex->parser());
        $options = new SolverOptions(
            matchMode: MatchMode::Full,
            minimizationAlgorithm: MinimizationAlgorithm::from($parsed['minimizer']),
            determinizationAlgorithm: DeterminizationAlgorithm::from($parsed['determinizer']),
        );

        $style = new ConsoleStyle($output, $input->globalOptions->visuals);
        $meta = [
            'Method' => $output->warning($parsed['method']),
            'Minimizer' => $output->warning($parsed['minimizer']),
            'Determinizer' => $output->warning($parsed['determinizer']),
        ];
        $meta += $this->targetMeta($output, $range);

        $style->renderBanner('compare', $meta, 'Automata-based regex comparison.', $range->target->notices());
        $style->renderPattern(PatternDisplay::of($regex, $parsed['pattern1'], $output->isAnsi()), 'Pattern 1');
        $style->renderPattern(PatternDisplay::of($regex, $parsed['pattern2'], $output->isAnsi()), 'Pattern 2');
        $output->write("\n");

        try {
            return match ($parsed['method']) {
                self::METHOD_INTERSECTION => $this->handleIntersection($solver, $options, $parsed, $output),
                self::METHOD_SUBSET => $this->handleSubset($solver, $options, $parsed, $output),
                self::METHOD_EQUIVALENCE => $this->handleEquivalence($solver, $options, $parsed, $output),
                default => self::INVALID,
            };
        } catch (ComplexityException) {
            $output->write($output->error('Comparison not supported: Pattern contains advanced features (e.g., backreferences).')."\n");

            return self::FAILURE;
        } catch (\Throwable $exception) {
            $output->write($output->error('Comparison failed: '.PatternDisplay::message($regex, $exception->getMessage(), $parsed['pattern1'], $parsed['pattern2']))."\n");

            return self::FAILURE;
        }
    }

    /**
     * @param CompareArguments $parsed
     */
    private function handleIntersection(LanguageSolver $solver, SolverOptions $options, array $parsed, Output $output): int
    {
        $result = $solver->intersection($parsed['pattern1'], $parsed['pattern2'], $options);

        if ($result->isEmpty) {
            $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->success('No intersection found. These regexes are disjoint.')."\n");

            return self::SUCCESS;
        }

        $output->write('  '.$output->badge('FAIL', Output::WHITE, Output::BG_RED).' '.$output->error('Conflict detected!')."\n");
        $output->write("\n");
        $this->writeDetail($output, 'Example', $this->formatExample($result->example ?? ''));

        return self::FAILURE;
    }

    /**
     * @param CompareArguments $parsed
     */
    private function handleSubset(LanguageSolver $solver, SolverOptions $options, array $parsed, Output $output): int
    {
        $result = $solver->subsetOf($parsed['pattern1'], $parsed['pattern2'], $options);

        if ($result->isSubset) {
            // A subset the other way too: the same strings, not a strict one.
            $verdict = $solver->subsetOf($parsed['pattern2'], $parsed['pattern1'], $options)->isSubset
                ? 'Patterns are equivalent: a subset, not a strict one.'
                : 'Pattern 1 is a strict subset of Pattern 2.';
            $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->success($verdict)."\n");

            return self::SUCCESS;
        }

        $output->write('  '.$output->badge('FAIL', Output::WHITE, Output::BG_RED).' '.$output->error('Pattern 1 allows strings that Pattern 2 forbids.')."\n");
        $output->write("\n");
        $this->writeDetail($output, 'Counter-example', $this->formatExample($result->counterExample ?? ''));

        return self::FAILURE;
    }

    /**
     * @param CompareArguments $parsed
     */
    private function handleEquivalence(LanguageSolver $solver, SolverOptions $options, array $parsed, Output $output): int
    {
        $result = $solver->equivalent($parsed['pattern1'], $parsed['pattern2'], $options);

        if ($result->isEquivalent) {
            $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->success('Patterns are mathematically equivalent.')."\n");

            return self::SUCCESS;
        }

        $output->write('  '.$output->badge('FAIL', Output::WHITE, Output::BG_RED).' '.$output->error('Patterns are different.')."\n");
        $hasDetails = null !== $result->leftOnlyExample || null !== $result->rightOnlyExample;
        if ($hasDetails) {
            $output->write("\n");
        }
        if (null !== $result->leftOnlyExample) {
            $this->writeDetail($output, 'Pattern 1 only', $this->formatExample($result->leftOnlyExample));
        }
        if (null !== $result->rightOnlyExample) {
            $this->writeDetail($output, 'Pattern 2 only', $this->formatExample($result->rightOnlyExample));
        }

        return self::FAILURE;
    }

    private function formatExample(string $example): string
    {
        return DisplayEscaper::quote($example);
    }

    private function writeDetail(Output $output, string $label, string $value): void
    {
        $labelText = $label.':';
        $paddedLabel = \str_pad($labelText, 18);
        $output->write('  '.$output->bold($paddedLabel).' '.$value."\n");
    }

    /**
     * @param array<int, string> $args
     *
     * @return CompareArguments
     */
    private function parseArguments(array $args): array
    {
        $parsed = self::options()->parse($args);
        if (null !== $parsed->error) {
            return $this->errorResult($parsed->error);
        }

        $chosen = [
            '--method' => self::METHOD_INTERSECTION,
            '--minimizer' => MinimizationAlgorithm::Hopcroft->value,
            '--determinizer' => DeterminizationAlgorithm::SubsetIndexed->value,
        ];
        foreach ($parsed->options as $option) {
            $chosen[$option->name] = Ascii::lower((string) $option->value);
        }
        ['--method' => $method, '--minimizer' => $minimizer, '--determinizer' => $determinizer] = $chosen;
        $patterns = $parsed->arguments;

        if (!\in_array($method, [self::METHOD_INTERSECTION, self::METHOD_SUBSET, self::METHOD_EQUIVALENCE], true)) {
            return $this->errorResult('Invalid value for --method.');
        }

        if (!\in_array($minimizer, [MinimizationAlgorithm::Hopcroft->value, MinimizationAlgorithm::Moore->value], true)) {
            return $this->errorResult('Invalid value for --minimizer. Use hopcroft or moore.');
        }

        if (!\in_array($determinizer, [DeterminizationAlgorithm::Subset->value, DeterminizationAlgorithm::SubsetIndexed->value], true)) {
            return $this->errorResult('Invalid value for --determinizer. Use subset or subset-indexed.');
        }

        if (\count($patterns) < 2) {
            return $this->errorResult('Missing required patterns.');
        }

        if (\count($patterns) > 2) {
            return $this->errorResult('Too many arguments provided.');
        }

        return [
            'pattern1' => $patterns[0],
            'pattern2' => $patterns[1],
            'method' => $method,
            'minimizer' => $minimizer,
            'determinizer' => $determinizer,
            'error' => null,
        ];
    }

    /**
     * @return CompareArguments
     */
    private function errorResult(string $error): array
    {
        return [
            'pattern1' => '',
            'pattern2' => '',
            'method' => self::METHOD_INTERSECTION,
            'minimizer' => MinimizationAlgorithm::Hopcroft->value,
            'determinizer' => DeterminizationAlgorithm::SubsetIndexed->value,
            'error' => $error,
        ];
    }
}
