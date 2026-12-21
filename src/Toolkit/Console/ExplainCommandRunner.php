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

use PHPRegex\Linter\Formatter\AnsiMarkup;
use PHPRegex\Linter\Formatter\CommandLayout;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * The explain command, whatever runs it: the regex binary, regex:explain in
 * a Symfony or a Laravel application. The front end reads its command line
 * and resolves the target; this checks the values, explains the pattern
 * and gives back the text to write and the exit code.
 *
 * @internal
 */
final class ExplainCommandRunner
{
    public const NAME = 'regex:explain';

    public const DESCRIPTION = 'Explain a regex pattern in plain language';

    public const HELP = <<<'HELP'
        Explains a pattern in plain language, as the PHP and the PCRE2 release of the
        project read it:

          <info>%command.full_name% '/^[a-z0-9]+(?:-[a-z0-9]+)*$/'</info>

        --format=html prints the explanation as an HTML fragment, --format=json as
        a document. The ReDoS verdict, the lint issues and the optimizations of a
        pattern are what <info>vendor/bin/regex analyze</info> prints.
        HELP;

    private const FORMATS = ['console', 'html', 'json'];

    /**
     * The arguments and the options of the command, the same in both
     * bridges.
     */
    public static function configure(Command $command): void
    {
        $command
            ->setDescription(self::DESCRIPTION)
            ->setHelp(self::HELP)
            ->addArgument('pattern', InputArgument::REQUIRED, 'The regex pattern, delimiters and flags included')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (console, html, json)', 'console');
    }

    /**
     * @param \Closure(bool, ConsoleContext): (TargetRange|CommandResult) $target resolves the target; told whether the command line asked for JSON
     */
    public static function run(?string $pattern, ?string $format, \Closure $target, ConsoleContext $console): CommandResult
    {
        $format ??= 'console';
        $chosen = Ascii::lower($format);
        if (!\in_array($chosen, self::FORMATS, true)) {
            return CommandResult::usage(CommandScreen::invalidValue('format', $format, CommandScreen::choices(self::FORMATS)), false, $console);
        }

        $json = 'json' === $chosen;
        if (null === $pattern || '' === $pattern) {
            return CommandResult::usage(null === $pattern ? 'Pattern must be a string.' : 'Missing pattern.', $json, $console);
        }
        $range = $target($json, $console);
        if ($range instanceof CommandResult) {
            return $range;
        }

        $regex = $range->regex;
        $validation = $regex->validate($pattern);

        if ($json) {
            // Only a valid pattern is explained: a semantic error parses,
            // and would otherwise be explained as what PHP never runs.
            if (!$validation->isValid) {
                return new CommandResult(CommandResult::FAILURE, JsonDocument::error($validation->error ?? 'Invalid pattern.', JsonDocument::STAGE_PATTERN, ['validation' => $validation]), notices: CommandScreen::notices($range), document: true);
            }

            $points = $range->points($pattern);
            $report = $range->report($pattern, $console->errorMarkup());

            return new CommandResult(
                TargetRange::refusedLater($points) || $report['refused'] ? CommandResult::FAILURE : CommandResult::SUCCESS,
                JsonDocument::encode(['pattern' => $pattern, 'explanation' => $regex->explain($pattern), 'target' => $range->target->toArray(), 'range' => $points]),
                $report['errors'],
                CommandScreen::notices($range).$report['notices'],
                true,
            );
        }

        // The fragment is a document as JSON is: printed under --quiet, and
        // alone on an output that has no error stream beside it.
        if ('html' === $chosen) {
            if (!$validation->isValid) {
                // The failure takes the fragment's place: plain text, encoded
                // as the explanation is, for a snippet quotes the pattern.
                $failure = CommandScreen::invalidPattern(new CommandLayout(new AnsiMarkup(false), false), $regex, $validation, $pattern);

                return new CommandResult(CommandResult::FAILURE, htmlspecialchars($failure, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'), notices: CommandScreen::notices($range), document: true);
            }

            $report = $range->report($pattern, $console->errorMarkup());

            return new CommandResult($report['refused'] ? CommandResult::FAILURE : CommandResult::SUCCESS, $regex->explain($pattern, 'html')."\n", $report['errors'], CommandScreen::notices($range).$report['notices'], true);
        }

        $layout = $console->layout();
        $output = CommandScreen::banner($console, $layout, $range)
            .$layout->step(1, 2, 'Pattern')
            .$layout->pattern(PatternDisplay::of($regex, $pattern, $console->decorated))
            .$layout->step(2, 2, 'Explanation');
        // Without a banner, the error output says what the banner would.
        $notices = $console->visuals ? '' : CommandScreen::notices($range);

        if (!$validation->isValid) {
            return new CommandResult(CommandResult::FAILURE, $output.CommandScreen::invalidPattern($layout, $regex, $validation, $pattern), notices: $notices, failure: PatternDisplay::message($regex, $validation->error ?? 'Invalid pattern.', $pattern));
        }

        $report = $range->report($pattern, $console->errorMarkup());

        return new CommandResult(
            $report['refused'] ? CommandResult::FAILURE : CommandResult::SUCCESS,
            $output.$layout->text($layout->markup()->escape($regex->explain($pattern))),
            $report['errors'],
            $notices.$report['notices'],
        );
    }
}
