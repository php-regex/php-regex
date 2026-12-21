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
use Symfony\Component\Console\Command\Command;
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
     * through an ArrayInput, as a list or as null. A number has been read
     * by input() first.
     */
    public static function argument(InputInterface $input, string $name): ?string
    {
        $value = $input->getArgument($name);

        return \is_string($value) ? $value : null;
    }

    /**
     * An option, null when it holds no string: an option given from code
     * has been read by input() first.
     */
    public static function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) ? $value : null;
    }

    /**
     * Whether the option is written on the command line: alone, with its
     * value, or last in a bundle of short flags, "-vj", which the console
     * reads as it reads no option at all. The bundle is seen where the
     * input gives its raw tokens, symfony/console 7.1 on; before, only a
     * token that starts with the option is.
     */
    public static function written(InputInterface $input, InputDefinition $definition, string $name): bool
    {
        $shortcuts = array_values(array_filter(explode('|', $definition->getOption($name)->getShortcut() ?? ''), static fn (string $shortcut): bool => '' !== $shortcut));
        if ($input->hasParameterOption(['--'.$name, ...array_map(static fn (string $shortcut): string => '-'.$shortcut, $shortcuts)], true)) {
            return true;
        }

        if ([] === $shortcuts || !method_exists($input, 'getRawTokens')) {
            return false;
        }

        $tokens = $input->getRawTokens();
        foreach (\is_array($tokens) ? $tokens : [] as $token) {
            if ('--' === $token) {
                return false;
            }

            if (!\is_string($token) || !str_starts_with($token, '-') || str_starts_with($token, '--')) {
                continue;
            }

            // The flags before it take no value: the first that takes one
            // reads the rest of the token as its value.
            for ($i = 1, $length = \strlen($token); $i < $length && $definition->hasShortcut($token[$i]); $i++) {
                if (\in_array($token[$i], $shortcuts, true)) {
                    return true;
                }

                if ($definition->getOptionForShortcut($token[$i])->acceptValue()) {
                    break;
                }
            }
        }

        return false;
    }

    /**
     * Read what was given from code, an ArrayInput or Artisan::call(), as
     * the command line gives it: a number as the digits written, one value
     * of an option or an argument that takes several as a list of one, a
     * flag as true or false. A value no command line gives, a list where
     * one value goes, a boolean for an option that takes a value, anything
     * but a boolean for a flag, is refused as a usage error naming the
     * option or the argument, written
     * as the command writes one (the envelope when it was asked for JSON);
     * the exit code then, null when everything given is usable. The flags
     * of the application, --verbose among them, are left to it, and so is
     * an argument that takes one value and holds no number: the command
     * says what it needs there.
     */
    public static function input(InputInterface $input, Command $command, OutputInterface $output): ?int
    {
        $definition = $command->getDefinition();
        $refusal = self::readOptions($input, $definition, $command->getNativeDefinition()) ?? self::readArguments($input, $definition);
        if (null === $refusal) {
            return null;
        }

        $format = $definition->hasOption('format') ? $input->getOption('format') : null;

        return self::write($output, CommandResult::usage($refusal, \is_string($format) && 'json' === Ascii::lower(trim($format)), self::context($output)));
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
     * block on the error output, and under -q, which silences the block,
     * the error line.
     */
    public static function error(SymfonyStyle $io, OutputInterface $output, string $message): void
    {
        $io->getErrorStyle()->error($message);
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

    /**
     * Read the options as input() does; why one cannot be used, null when
     * every one can.
     *
     * @param InputDefinition $native the command's own options, the flags it checks
     */
    private static function readOptions(InputInterface $input, InputDefinition $definition, InputDefinition $native): ?string
    {
        // The input is bound to the definition: it holds every option.
        foreach ($definition->getOptions() as $option) {
            $name = $option->getName();
            $value = $input->getOption($name);
            if (!$option->acceptValue()) {
                if (null !== $value && !\is_bool($value) && $native->hasOption($name)) {
                    return \sprintf('The "--%s" option takes a boolean, %s given.', $name, get_debug_type($value));
                }

                continue;
            }

            // The values of the option, one but for an option that takes
            // several; null, given without a value, where the command line
            // gives it so: for an option that takes one, or whose value is
            // optional.
            $items = !$option->isArray() ? [$value] : (\is_array($value) ? array_values($value) : (null === $value ? [] : [$value]));
            $read = [];
            foreach ($items as $item) {
                if (\is_int($item) || \is_float($item)) {
                    $item = (string) $item;
                }
                if (!\is_string($item) && !(null === $item && (!$option->isArray() || $option->isValueOptional()))) {
                    return \sprintf('The "--%s" option takes %s, %s given.', $name, $option->isArray() ? 'strings' : 'a string', get_debug_type($item));
                }
                $read[] = $item;
            }

            $input->setOption($name, $option->isArray() ? $read : $read[0]);
        }

        return null;
    }

    /**
     * Read the arguments as input() does; why one cannot be used, null
     * when every one can.
     */
    private static function readArguments(InputInterface $input, InputDefinition $definition): ?string
    {
        foreach ($definition->getArguments() as $argument) {
            $name = $argument->getName();
            $value = $input->getArgument($name);
            if (!$argument->isArray()) {
                if (\is_int($value) || \is_float($value)) {
                    $input->setArgument($name, (string) $value);
                }

                continue;
            }

            // The values of the argument: one given where several go is a
            // list of one, none an empty list.
            $read = [];
            foreach (\is_array($value) ? $value : (null === $value ? [] : [$value]) as $item) {
                if (\is_int($item) || \is_float($item)) {
                    $item = (string) $item;
                }
                if (!\is_string($item)) {
                    return \sprintf('The "%s" argument takes strings, %s given.', $name, get_debug_type($item));
                }
                $read[] = $item;
            }

            $input->setArgument($name, $read);
        }

        return null;
    }
}
