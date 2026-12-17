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
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Json\JsonDocument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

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
    public static function context(OutputInterface $output): ConsoleContext
    {
        return new ConsoleContext($output->isDecorated(), $output->isVerbose());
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

    public static function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) ? $value : null;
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

        return $result->exitCode;
    }
}
