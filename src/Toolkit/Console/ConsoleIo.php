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

use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Linter\Formatter\ConsoleStyle;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Report\SectionedReport;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * What the Symfony and the Laravel commands do alike around a command run:
 * read the command line, tell the run about the console, resolve the
 * application's target, and write the result. The text is written raw:
 * its colours are ANSI codes already, the same bytes the regex binary
 * prints.
 *
 * @internal
 */
final class ConsoleIo
{
    /**
     * The console of the output: the error lines take the colours of the
     * error output they are written to, and of the standard output when
     * there is none apart (Artisan::call() buffers one stream).
     */
    public static function context(OutputInterface $output): ConsoleContext
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        return new ConsoleContext($output->isDecorated(), $output->isVerbose(), errorsDecorated: $errors->isDecorated());
    }

    /**
     * An argument, null when it is no string: a pattern given from code
     * through an ArrayInput, as a list or as null.
     */
    public static function argument(InputInterface $input, string $name): ?string
    {
        $value = $input->getArgument($name);

        return \is_string($value) ? $value : null;
    }

    /**
     * An option, null when it holds no string: an option given from code
     * has been read by options() first.
     */
    public static function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) ? $value : null;
    }

    /**
     * Read the options given from code, an ArrayInput or Artisan::call(),
     * as the command line gives them: a number as the digits written, one
     * value of an option that takes several as a list of one. A value no
     * command line gives, a list where one value goes, a boolean, an
     * object, is refused as a usage error naming the option, written as
     * the command writes one (the envelope when it was asked for JSON);
     * the exit code then, null when every option is usable.
     */
    public static function options(InputInterface $input, InputDefinition $definition, OutputInterface $output): ?int
    {
        foreach ($definition->getOptions() as $option) {
            $name = $option->getName();
            if (!$option->acceptValue() || !$input->hasOption($name)) {
                continue;
            }

            // The values of the option, one but for an option that takes
            // several; null, given without a value, where the command line
            // gives it so: for an option that takes one, or whose value is
            // optional.
            $value = $input->getOption($name);
            $items = !$option->isArray() ? [$value] : (\is_array($value) ? array_values($value) : (null === $value ? [] : [$value]));
            $read = [];
            foreach ($items as $item) {
                if (\is_int($item) || \is_float($item)) {
                    $item = (string) $item;
                }
                if (!\is_string($item) && !(null === $item && (!$option->isArray() || $option->isValueOptional()))) {
                    $message = \sprintf('The "--%s" option takes %s, %s given.', $name, $option->isArray() ? 'strings' : 'a string', get_debug_type($item));
                    $format = $definition->hasOption('format') ? $input->getOption('format') : null;

                    return self::write($output, CommandResult::usage($message, \is_string($format) && 'json' === Ascii::lower(trim($format)), self::context($output)));
                }
                $read[] = $item;
            }

            $input->setOption($name, $option->isArray() ? $read : $read[0]);
        }

        return null;
    }

    /**
     * The application's target, resolved when the run asks for it, a
     * setting it cannot use reported as regex:lint reports it: an error
     * line, or the envelope when the command line asked for JSON; exit 2.
     *
     * @param \Closure(): TargetRange $resolve
     * @param string                  $settings what names the settings in a message, "Invalid config/php-regex.php: "
     *
     * @return \Closure(bool, ConsoleContext): (TargetRange|CommandResult)
     */
    public static function target(\Closure $resolve, string $settings): \Closure
    {
        return static function (bool $json, ConsoleContext $console) use ($resolve, $settings): TargetRange|CommandResult {
            try {
                return $resolve();
            } catch (UnsupportedTargetException $e) {
                return CommandResult::invalid($e->getMessage(), JsonDocument::STAGE_TARGET, $json, $console);
            } catch (InvalidRegexOptionException $e) {
                return CommandResult::invalid($settings.$e->getMessage(), JsonDocument::STAGE_CONFIG, $json, $console);
            }
        };
    }

    /**
     * Write the result: the standard output (a document even under
     * --quiet), then the errors, then the notices a quiet run leaves out.
     */
    public static function write(OutputInterface $output, CommandResult $result): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        if ('' !== $result->output) {
            $output->write($result->output, false, OutputInterface::OUTPUT_RAW | ($result->document ? OutputInterface::VERBOSITY_QUIET : OutputInterface::VERBOSITY_NORMAL));
        }
        // Without an error output (Artisan::call() buffers one stream), the
        // lines beside a document would land in it: the document says them
        // in its "range", and the exit code is the same.
        if ($result->document && $errors === $output) {
            return $result->exitCode;
        }
        if ('' !== $result->errors) {
            $errors->write($result->errors, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
        }
        if ('' !== $result->notices) {
            $errors->write($result->notices, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_NORMAL);
        }
        // Under -q the report, where the failure is shown, is silenced: the
        // error still is said, as the regex binary says it. --silent
        // silences it too.
        if ('' !== $result->failure && !$result->document) {
            self::quietError($output, $result->failure);
        }

        return $result->exitCode;
    }

    /**
     * Say why a run failed under -q, in one "Error: " line on the error
     * output: the report, where the failure is shown, is silenced, the
     * error is not. --silent silences it too. Not quiet, nothing: the
     * report says it.
     */
    public static function quietError(OutputInterface $output, string $message): void
    {
        if (!$output->isQuiet()) {
            return;
        }

        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $markup = self::context($output)->errorMarkup();
        $errors->write($markup->style($markup->escape('Error: '.ReportSpelling::displayField($message)), ConsoleStyle::Error)."\n", false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * A command line or a setting a command refuses: the console's error
     * block, and under -q, which silences the block, the error line.
     */
    public static function error(SymfonyStyle $io, OutputInterface $output, string $message): void
    {
        $io->error($message);
        self::quietError($output, $message);
    }

    /**
     * What fails a report run, for the error line of a quiet run: "2
     * issues found."
     *
     * @param int $more the issues found outside the report's sections
     */
    public static function issuesFound(SectionedReport $report, int $more = 0): string
    {
        $count = $more;
        foreach ($report->sections as $section) {
            $count += \count($section->issues);
        }

        return \sprintf('%d issues found.', $count);
    }
}
