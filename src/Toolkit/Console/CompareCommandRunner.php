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

namespace PHPRegex\Toolkit\Console;

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Minimization\MinimizationAlgorithm;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Linter\Formatter\CommandLayout;
use PHPRegex\Linter\Formatter\ConsoleBadge;
use PHPRegex\Parser\Exception\RegexException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Text\Ascii;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * The compare command, whatever runs it: the regex binary, regex:compare in
 * a Symfony or a Laravel application. It reads both patterns as whole
 * subjects (MatchMode::Full) and says whether they share a string, whether
 * the first one's strings are all the second one's, or whether they match
 * the same strings, with a string that shows it.
 *
 * @internal
 *
 * @phpstan-import-type TargetArray from PcreTarget
 *
 * @phpstan-type Outcome array{passed: bool, badge: ConsoleBadge, sentence: string, rows: list<array{string, string}>, keys: array<string, bool|string|TargetArray|null>}
 */
final class CompareCommandRunner
{
    public const NAME = 'regex:compare';

    public const DESCRIPTION = 'Compare two regex patterns using automata logic';

    public const HELP = <<<'HELP'
        Compares the strings two patterns match, each read as a whole subject:

          <info>%command.full_name% '/[a-z]+/' '/edit/'</info>                          do they share a string?
          <info>%command.full_name% '/edit/' '/[a-z]+/' --method=subset</info>          is every string of the first one the second one's?
          <info>%command.full_name% '/(a|b)c/' '/ac|bc/' --method=equivalence</info>    do they match the same strings?

        Lookarounds, \b and anchors are read; backreferences, recursion and atomic
        groups are refused. The command exits 1 when the check does not pass.
        HELP;

    private const METHODS = ['intersection', 'subset', 'equivalence'];

    private const FORMATS = ['console', 'json'];

    /**
     * The arguments and the options of the command, the same in both
     * bridges: the algorithms default to the application's configuration.
     */
    public static function configure(Command $command): void
    {
        $command
            ->setDescription(self::DESCRIPTION)
            ->setHelp(self::HELP)
            ->addArgument('pattern1', InputArgument::REQUIRED, 'The first regex pattern')
            ->addArgument('pattern2', InputArgument::REQUIRED, 'The second regex pattern')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'Comparison (intersection, subset, equivalence)', 'intersection')
            ->addOption('minimizer', null, InputOption::VALUE_REQUIRED, 'DFA minimization algorithm (hopcroft, moore); the configured one by default')
            ->addOption('determinizer', null, InputOption::VALUE_REQUIRED, 'NFA determinization algorithm (subset, subset_indexed); the configured one by default')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (console, json)', 'console');
    }

    /**
     * @param \Closure(bool, ConsoleContext): (TargetRange|CommandResult) $target              resolves the target; told whether the command line asked for JSON
     * @param string                                                      $defaultMinimizer    the algorithm without --minimizer
     * @param string                                                      $defaultDeterminizer the algorithm without --determinizer
     * @param string                                                      $settings            what names the settings the defaults come from, in a message: "config/php-regex.php"
     */
    public static function run(
        ?string $pattern1,
        ?string $pattern2,
        ?string $method,
        ?string $minimizer,
        ?string $determinizer,
        ?string $format,
        \Closure $target,
        ConsoleContext $console,
        string $defaultMinimizer = 'hopcroft',
        string $defaultDeterminizer = 'subset_indexed',
        string $settings = 'the settings',
    ): CommandResult {
        $format ??= 'console';
        if (!\in_array(Ascii::lower($format), self::FORMATS, true)) {
            return CommandResult::usage(CommandScreen::invalidValue('format', $format, CommandScreen::choices(self::FORMATS)), false, $console);
        }

        $json = 'json' === Ascii::lower($format);
        if (null === $pattern1 || null === $pattern2) {
            return CommandResult::usage('Pattern must be a string.', $json, $console);
        }
        if ('' === $pattern1 || '' === $pattern2) {
            return CommandResult::usage('Missing required patterns.', $json, $console);
        }

        // Each name read as the algorithms read theirs: case and the spaces
        // around it do not count. An algorithm left empty is the configured
        // one; the method has a default, and an empty one is refused.
        $method ??= 'intersection';
        $minimizerGiven = '' !== trim((string) $minimizer);
        $determinizerGiven = '' !== trim((string) $determinizer);
        $minimizer = $minimizerGiven ? (string) $minimizer : $defaultMinimizer;
        $determinizer = $determinizerGiven ? (string) $determinizer : $defaultDeterminizer;

        $chosen = Ascii::lower(trim($method));
        if (!\in_array($chosen, self::METHODS, true)) {
            return CommandResult::usage(CommandScreen::invalidValue('method', $method, CommandScreen::choices(self::METHODS)), $json, $console);
        }
        // An unknown default is a setting to fix, not an option to retype.
        $minimization = MinimizationAlgorithm::tryFrom(Ascii::lower(trim($minimizer)));
        if (null === $minimization) {
            $choices = CommandScreen::choices(array_map(static fn (MinimizationAlgorithm $algorithm): string => $algorithm->value, MinimizationAlgorithm::cases()));

            return $minimizerGiven
                ? CommandResult::usage(CommandScreen::invalidValue('minimizer', $minimizer, $choices), $json, $console)
                : self::invalidSetting($settings, 'minimization_algorithm', $minimizer, $choices, $json, $console);
        }
        $determinization = DeterminizationAlgorithm::tryFromName($determinizer);
        if (null === $determinization) {
            $choices = CommandScreen::choices(array_map(static fn (DeterminizationAlgorithm $algorithm): string => $algorithm->value, DeterminizationAlgorithm::cases()));

            return $determinizerGiven
                ? CommandResult::usage(CommandScreen::invalidValue('determinizer', $determinizer, $choices), $json, $console)
                : self::invalidSetting($settings, 'determinization_algorithm', $determinizer, $choices, $json, $console);
        }
        $method = $chosen;

        $range = $target($json, $console);
        if ($range instanceof CommandResult) {
            return $range;
        }

        $regex = $range->regex;
        $layout = $console->layout();
        $screen = CommandScreen::banner($console, $layout, $range, [
            'Method' => $layout->value($method),
            'Minimizer' => $layout->value($minimization->value),
            'Determinizer' => $layout->value($determinization->value),
        ])
            .$layout->step(1, 2, 'Patterns')
            .$layout->pattern(PatternDisplay::of($regex, $pattern1, $console->decorated), 'Pattern 1')
            .$layout->pattern(PatternDisplay::of($regex, $pattern2, $console->decorated), 'Pattern 2')
            .$layout->step(2, 2, 'Comparison');
        // Each pattern is judged over the range, whatever the comparison
        // makes of it; each line names the one it is about.
        $report1 = $range->report($pattern1, $console->errorMarkup(), 'Pattern 1: ');
        $report2 = $range->report($pattern2, $console->errorMarkup(), 'Pattern 2: ');
        $errors = $report1['errors'].$report2['errors'];
        $notices = ($console->visuals && !$json ? '' : CommandScreen::notices($range)).$report1['notices'].$report2['notices'];

        foreach (['Pattern 1' => $pattern1, 'Pattern 2' => $pattern2] as $which => $pattern) {
            $validation = $regex->validate($pattern);
            if (!$validation->isValid) {
                return $json
                    // The message names the pattern, as the console does;
                    // "validation" keeps the validation's own.
                    ? new CommandResult(CommandResult::FAILURE, JsonDocument::error($which.': '.($validation->error ?? 'Invalid pattern.'), JsonDocument::STAGE_PATTERN, ['validation' => $validation]), $errors, $notices, true)
                    : new CommandResult(CommandResult::FAILURE, $screen.CommandScreen::invalidPattern($layout, $regex, $validation, $pattern, $which), $errors, $notices, failure: $which.': '.PatternDisplay::message($regex, $validation->error ?? 'Invalid pattern.', $pattern));
            }
        }

        $solver = new LanguageSolver($regex->parser());
        $options = new SolverOptions(matchMode: MatchMode::Full, minimizationAlgorithm: $minimization, determinizationAlgorithm: $determinization);
        $start = hrtime(true);

        try {
            $outcome = match ($method) {
                'intersection' => self::intersection($solver, $options, $pattern1, $pattern2, $layout),
                'subset' => self::subset($solver, $options, $pattern1, $pattern2, $layout),
                default => self::equivalence($solver, $options, $pattern1, $pattern2, $layout),
            };
        } catch (ComplexityException $e) {
            // A valid pattern the automata cannot read, a backreference say.
            return self::refused($json, $screen, $layout, 'Comparison not supported: ', $e->getMessage(), PatternDisplay::message($regex, $e->getMessage(), $pattern1, $pattern2), JsonDocument::STAGE_PATTERN, $errors, $notices);
        } catch (RegexException $e) {
            // Not reached by patterns the validation let through.
            return self::refused($json, $screen, $layout, 'Comparison failed: ', $e->getMessage(), PatternDisplay::message($regex, $e->getMessage(), $pattern1, $pattern2), JsonDocument::STAGE_INTERNAL, $errors, $notices);
        }
        $elapsed = (hrtime(true) - $start) / 1_000_000;

        $points1 = $range->points($pattern1);
        $points2 = $range->points($pattern2);
        $refused = $report1['refused'] || $report2['refused'] || TargetRange::refusedLater($points1) || TargetRange::refusedLater($points2);
        $exitCode = $outcome['passed'] && !$refused ? CommandResult::SUCCESS : CommandResult::FAILURE;

        if ($json) {
            // Every key whatever the method, in the same order, null where
            // the method fills none: the result writes its verdict, and the
            // target is the range's, the project's, in place of the solver's.
            return new CommandResult($exitCode, JsonDocument::encode([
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
                ...$outcome['keys'],
                'target' => $range->target->toArray(),
                'pattern1_range' => $points1,
                'pattern2_range' => $points2,
                'algorithms' => ['minimizer' => $minimization->value, 'determinizer' => $determinization->value],
                'elapsed_ms' => round($elapsed, 2),
            ]), $errors, $notices, true);
        }

        return new CommandResult(
            $exitCode,
            $screen.$layout->verdict($outcome['badge'], $outcome['sentence']).$layout->rows($outcome['rows']).$layout->time($elapsed),
            $errors,
            $notices,
            // A refusal by a later version is in the errors already.
            failure: $outcome['passed'] ? '' : $outcome['sentence'],
        );
    }

    /**
     * @return Outcome
     */
    private static function intersection(LanguageSolver $solver, SolverOptions $options, string $pattern1, string $pattern2, CommandLayout $layout): array
    {
        $result = $solver->intersection($pattern1, $pattern2, $options);

        return [
            'passed' => $result->isEmpty,
            'badge' => $result->isEmpty ? ConsoleBadge::Pass : ConsoleBadge::Fail,
            'sentence' => $result->isEmpty ? 'No intersection found. These regexes are disjoint.' : 'Conflict detected!',
            'rows' => self::example($layout, 'Example', $result->example),
            'keys' => $result->jsonSerialize(),
        ];
    }

    /**
     * @return Outcome
     */
    private static function subset(LanguageSolver $solver, SolverOptions $options, string $pattern1, string $pattern2, CommandLayout $layout): array
    {
        $result = $solver->subsetOf($pattern1, $pattern2, $options);

        return [
            'passed' => $result->isSubset,
            'badge' => $result->isSubset ? ConsoleBadge::Pass : ConsoleBadge::Fail,
            'sentence' => match (true) {
                !$result->isSubset => 'Pattern 1 allows strings that Pattern 2 forbids.',
                // A subset the other way too: the same strings, not a strict one.
                $solver->subsetOf($pattern2, $pattern1, $options)->isSubset => 'Patterns are equivalent: a subset, not a strict one.',
                default => 'Pattern 1 is a strict subset of Pattern 2.',
            },
            'rows' => self::example($layout, 'Counterexample', $result->counterExample),
            'keys' => $result->jsonSerialize(),
        ];
    }

    /**
     * @return Outcome
     */
    private static function equivalence(LanguageSolver $solver, SolverOptions $options, string $pattern1, string $pattern2, CommandLayout $layout): array
    {
        $result = $solver->equivalent($pattern1, $pattern2, $options);

        return [
            'passed' => $result->isEquivalent,
            'badge' => $result->isEquivalent ? ConsoleBadge::Pass : ConsoleBadge::Fail,
            'sentence' => $result->isEquivalent ? 'Patterns are mathematically equivalent.' : 'Patterns are different.',
            'rows' => [...self::example($layout, 'Pattern 1 only', $result->leftOnlyExample), ...self::example($layout, 'Pattern 2 only', $result->rightOnlyExample)],
            'keys' => $result->jsonSerialize(),
        ];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function example(CommandLayout $layout, string $label, ?string $example): array
    {
        return null === $example ? [] : [[$label, $layout->value(DisplayEscaper::quote($example))]];
    }

    /**
     * An algorithm the settings name and the solver does not know: the run
     * stops on the settings, as an unusable target does; exit 2.
     */
    private static function invalidSetting(string $settings, string $key, string $value, string $choices, bool $json, ConsoleContext $console): CommandResult
    {
        return CommandResult::invalid(\sprintf('Invalid %s: "automata.%s" must be %s, not \'%s\'.', $settings, $key, $choices, $value), JsonDocument::STAGE_CONFIG, $json, $console);
    }

    /**
     * A comparison refused: the document carries the message as it is, as
     * every JSON string; the console shows it spelled as the patterns are.
     */
    private static function refused(bool $json, string $screen, CommandLayout $layout, string $lead, string $message, string $shown, string $stage, string $errors, string $notices): CommandResult
    {
        if ($json) {
            return new CommandResult(CommandResult::FAILURE, JsonDocument::error($message, $stage), $errors, $notices, true);
        }

        return new CommandResult(CommandResult::FAILURE, $screen.$layout->verdict(ConsoleBadge::Fail, $lead.$shown), $errors, $notices, failure: $lead.$shown);
    }
}
