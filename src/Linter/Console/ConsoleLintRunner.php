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

namespace PHPRegex\Linter\Console;

use PHPRegex\Linter\Exception\LintRunFailureException;
use PHPRegex\Linter\Formatter\CheckstyleFormatter;
use PHPRegex\Linter\Formatter\CommandLayout;
use PHPRegex\Linter\Formatter\ConsoleTagFormatter;
use PHPRegex\Linter\Formatter\FormatterRegistry;
use PHPRegex\Linter\Formatter\GithubFormatter;
use PHPRegex\Linter\Formatter\JsonFormatter;
use PHPRegex\Linter\Formatter\LinkFormatter;
use PHPRegex\Linter\Formatter\LintSummary;
use PHPRegex\Linter\Formatter\RelativePathHelper;
use PHPRegex\Linter\Formatter\TagMarkup;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintRequest;
use PHPRegex\Linter\LintRunner;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\LintSetup;
use PHPRegex\Linter\LintStatsCounter;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Linter\Parallel\WorkerCount;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * regex:lint as the Symfony and Laravel bridges run it, on a Symfony
 * console: each bridge maps its command line and its configuration to a
 * ConsoleLintRequest, and this run does the rest the same way for both.
 *
 * The standard output holds the banner and the report; the steps, the
 * notes of a machine report and the errors go to the error output, as
 * `regex lint` writes them. A machine format (json, github, checkstyle,
 * junit) is written as its document, its error document when the run
 * stops, even under --quiet.
 *
 * @internal
 */
final class ConsoleLintRunner
{
    private const FORMAT_CONSOLE = 'console';

    /**
     * @param bool|null $forking whether this PHP can fork the workers; null reads it from the pool
     */
    public function __construct(private readonly FormatterRegistry $formatters = new FormatterRegistry(), private readonly ?bool $forking = null) {}

    public function run(ConsoleLintRequest $request, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $format = Ascii::lower($request->format);
        if (!$this->formatters->has($format)) {
            $errors->writeln(\sprintf("<error>Error: Invalid format '%s'. Supported formats: %s</error>", (new TagMarkup())->escape($format), implode(', ', $this->formatters->getNames())), OutputInterface::VERBOSITY_QUIET);

            return LintRunFailureException::EXIT_INVALID;
        }

        try {
            return $this->lint($request, $format, $output, $errors);
        } catch (LintRunFailureException $failure) {
            $this->renderFailure($format, $output, $errors, $failure);

            return $failure->exitCode;
        }
    }

    /**
     * @throws LintRunFailureException
     */
    private function lint(ConsoleLintRequest $request, string $format, OutputInterface $output, OutputInterface $errors): int
    {
        $console = self::FORMAT_CONSOLE === $format;
        if (null !== $request->usageError) {
            throw new LintRunFailureException($request->usageError, JsonDocument::STAGE_USAGE, LintRunFailureException::EXIT_INVALID);
        }

        // --jobs and --min-savings are read before the paths, and the paths
        // before the target, as `regex lint` reads them.
        $jobs = self::jobs($request->jobs);
        $minSavings = self::minSavings($request->minSavings);
        LintRunner::checkPaths($request->paths, $request->pathsSetting);
        $setup = LintRunner::resolve($request->setup, $request->invalidOptionPrefix);

        $pathHelper = new RelativePathHelper($request->displayBase);
        $this->formatters->register(self::FORMAT_CONSOLE, new ConsoleTagFormatter($setup->analysis, new LinkFormatter($request->editorUrl, $pathHelper), $output->isDecorated()));
        $this->formatters->register('json', new JsonFormatter(target: $setup->target->toArray()));

        if ($console) {
            $this->writeBanner($output, $request, $setup, $jobs, $this->forking ?? ForkedWorkerPool::canFork());
        } elseif ($output instanceof ConsoleOutputInterface) {
            // Without an error output the notes would land in the document.
            self::writeNotes($errors, $setup);
        }

        $lintRequest = new LintRequest(
            paths: $request->paths,
            excludePaths: $request->exclude,
            minSavings: $minSavings,
            disabledSources: $request->disabledSources,
            checkOptimizations: $request->checkOptimizations,
            analysisWorkers: $jobs,
            optimizations: $request->optimizations,
            declarationPaths: $request->declarationPaths,
            vendorPaths: $request->vendorPaths,
            checkRedos: $request->checkRedos,
            checkComplexity: $request->checkComplexity,
            reportUnmatchedIgnores: $request->reportUnmatchedIgnores,
            excludeBase: $request->excludeBase,
        );

        $startTime = microtime(true);
        $progress = null;
        if ($console && !$output->isQuiet()) {
            // The optimizations are a step of their own, when the run suggests them.
            $steps = $request->checkOptimizations ? 3 : 2;
            $progress = new LintProgressBar($output, $steps);
            $progress->writeln('  <fg=gray>[1/'.$steps.'] Scanning files</>');
        }

        $runner = new LintRunner($setup->lint);

        try {
            $patterns = $runner->collect($lintRequest, $progress);
        } finally {
            $progress?->close();
        }

        $unread = null === $request->unread ? [] : ($request->unread)();
        if (null !== $progress) {
            $progress->writeln('  <fg=gray>Scanned '.$progress->filesFound().' files, found '.LintRunner::patternCount($patterns).' patterns.</>');
        }

        if ([] === $unread && LintService::holdsNothing($patterns, $request->reportUnmatchedIgnores)) {
            // A run that found no pattern still counts the pattern
            // arguments it read: those built at run time are all it holds.
            $stats = LintStatsCounter::count([], $patterns);
            if ($console) {
                $output->writeln('');
                $output->writeln('  <bg=green;fg=white;options=bold> PASS </> <fg=gray>No regex patterns found.</>');
                $notVerifiable = LintSummary::notVerifiable($stats);
                if (null !== $notVerifiable) {
                    $output->writeln('  <fg=gray>'.(new TagMarkup())->escape($notVerifiable).'</>');
                }
                $output->writeln('');
                ConsoleWriter::footer($output);
            } else {
                $this->writeReport($format, $output, $this->formatters->get($format)->format(new LintReport([], $stats)));
            }

            return 0;
        }

        try {
            $report = $runner->analyze($patterns, $lintRequest, $progress, $unread);
        } finally {
            $progress?->close();
        }

        $this->writeReport($format, $output, $this->formatters->get($format)->format($report));

        // The console shows the run's figures, unless --quiet silences it.
        // No cache count: the workers parse the patterns, not this process.
        if (null !== $progress) {
            $elapsed = microtime(true) - $startTime;
            $peakMemory = memory_get_peak_usage(true);
            $output->writeln('  <options=bold>Time:</> <fg=yellow>'.round($elapsed, 2).'s</> | <options=bold>Memory:</> <fg=yellow>'.round($peakMemory / 1024 / 1024, 2).' MB</> | <options=bold>Processes:</> <fg=yellow>'.$progress->workersStarted().'</>');
            $output->writeln('');
            ConsoleWriter::footer($output);
        }

        if (0 === $report->stats['errors']) {
            return 0;
        }

        // Under -q the console report is silenced: what fails the run is
        // still said, as its summary counts it.
        if ($console && $output->isQuiet()) {
            $errors->writeln('<error>Error: '.(new TagMarkup())->escape(LintSummary::errors($report->stats)).'.</error>', OutputInterface::VERBOSITY_QUIET);
        }

        return LintRunFailureException::EXIT_FAILURE;
    }

    /**
     * The workers --jobs asks for, a whole number of 1 or more; one per CPU
     * the run may use when it is not given, and none can start without
     * pcntl.
     *
     * @throws LintRunFailureException
     */
    private static function jobs(?string $jobs): int
    {
        if (null === $jobs) {
            return (new WorkerCount())->count();
        }

        // digits alone, that read back as the same number: no sign, no space,
        // no leading zero, nothing past the integer range
        $count = (int) $jobs;
        if ('' === $jobs || strspn($jobs, '0123456789') !== \strlen($jobs) || (string) $count !== $jobs || $count < 1) {
            throw new LintRunFailureException('The --jobs value must be a positive integer.', JsonDocument::STAGE_USAGE, LintRunFailureException::EXIT_INVALID);
        }

        return $count;
    }

    /**
     * The characters a rewrite must save to be suggested, a whole number of
     * 0 or more that --min-savings gives; 1 when it is not given.
     *
     * @throws LintRunFailureException
     */
    private static function minSavings(?string $minSavings): int
    {
        if (null === $minSavings) {
            return 1;
        }

        // digits alone, that read back as the same number, as for --jobs
        $count = (int) $minSavings;
        if ('' === $minSavings || strspn($minSavings, '0123456789') !== \strlen($minSavings) || (string) $count !== $minSavings) {
            throw new LintRunFailureException('The --min-savings value must be a non-negative integer.', JsonDocument::STAGE_USAGE, LintRunFailureException::EXIT_INVALID);
        }

        return $count;
    }

    private function writeBanner(OutputInterface $output, ConsoleLintRequest $request, LintSetup $setup, int $jobs, bool $forking): void
    {
        // The banner of regex:explain, regex:compare and regex:transpile.
        $layout = new CommandLayout(new TagMarkup());
        $output->write($layout->banner($request->version, $output->isVerbose(), [
            'Runtime' => 'PHP '.$layout->value(\PHP_VERSION),
            'Target' => $layout->target($setup->target),
            // where this PHP cannot fork, Windows among others, the workers
            // asked for run as this one process, said here once
            'Processes' => $forking || $jobs <= 1 ? $layout->value((string) $jobs) : $layout->value('1').' (this PHP cannot fork: --jobs '.$jobs.' ran in one process)',
        ], $setup->target->notices(), $setup->warnings));
    }

    /**
     * Outside the console format, stdout holds the report alone: what
     * resolving the target noticed, what the configuration holds that the
     * run ignores, and the target go to the error output.
     */
    private static function writeNotes(OutputInterface $errors, LintSetup $setup): void
    {
        $target = $setup->target;
        foreach ($target->notices() as $notice) {
            $errors->writeln('Note: '.$notice, OutputInterface::OUTPUT_RAW);
        }
        foreach ($setup->warnings as $warning) {
            $errors->writeln('Warning: '.$warning, OutputInterface::OUTPUT_RAW);
        }
        $errors->writeln(\sprintf('Target: %s (%s)', $target->label(), $target->origins()), OutputInterface::OUTPUT_RAW);
    }

    /**
     * A run that stops: an error line on the error output on the console,
     * the format's own error document otherwise (the JSON envelope names
     * the stage, a checkstyle error or a GitHub annotation the file the
     * failure names).
     */
    private function renderFailure(string $format, OutputInterface $output, OutputInterface $errors, LintRunFailureException $failure): void
    {
        if (self::FORMAT_CONSOLE === $format) {
            // Escaped as every release of symfony/console prints it as
            // written, a backslash before a "<" included.
            $errors->writeln('<error>Error: '.(new TagMarkup())->escape($failure->getMessage()).'</error>', OutputInterface::VERBOSITY_QUIET);

            return;
        }

        $formatter = $this->formatters->get($format);
        $error = match (true) {
            $formatter instanceof JsonFormatter => $formatter->formatError($failure->getMessage(), $failure->stage),
            $formatter instanceof CheckstyleFormatter, $formatter instanceof GithubFormatter => $formatter->formatError($failure->getMessage(), $failure->lintedFile),
            default => $formatter->formatError($failure->getMessage()),
        };
        $this->writeReport($format, $output, str_ends_with($error, "\n") ? $error : $error."\n");
    }

    /**
     * The console report goes through the console styles; a machine format
     * is written as it is, never read for tags, and even under --quiet: it
     * is the output asked for, not a status line.
     */
    private function writeReport(string $format, OutputInterface $output, string $report): void
    {
        if (self::FORMAT_CONSOLE === $format) {
            $output->write($report);

            return;
        }

        ConsoleWriter::document($output, $report);
    }
}
