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

use PHPRegex\Linter\Formatter\ConsoleBadge;
use PHPRegex\Linter\Formatter\ConsoleStyle;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * The transpile command, whatever runs it: the regex binary, regex:transpile
 * in a Symfony or a Laravel application. It writes a valid pattern in
 * another dialect, with what the other engine reads differently.
 *
 * @internal
 */
final class TranspileCommandRunner
{
    public const NAME = 'regex:transpile';

    public const DESCRIPTION = 'Transpile a regex pattern to another dialect (js, html, python, go, rust)';

    public const HELP = <<<'HELP'
        Writes a pattern in another dialect, with the warnings of what the other
        engine may read differently and the notes of what was changed to keep the
        meaning:

          <info>%command.full_name% '/(?<year>\d{4})-(?<month>\d{2})/'</info>
          <info>%command.full_name% '/(?<year>\d{4})/' --dialect=python --python-version=3.11</info>

        A warning does not fail the command; a pattern the dialect cannot express
        does, with exit code 1.
        HELP;

    private const FORMATS = ['console', 'json'];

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
            ->addOption('dialect', 'd', InputOption::VALUE_OPTIONAL, 'Dialect ('.implode(', ', Dialect::names()).')', 'js')
            ->addOption('python-version', null, InputOption::VALUE_REQUIRED, 'The Python release the pattern runs on (3.11 carries atomic groups)')
            ->addOption('rust-regex-version', null, InputOption::VALUE_REQUIRED, 'The release of the regex crate the pattern runs on (1.9 when left out; 1.13.2 needs nothing written around)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (console, json)', 'console');
    }

    /**
     * @param \Closure(bool, ConsoleContext): (TargetRange|CommandResult) $target resolves the target; told whether the command line asked for JSON
     */
    public static function run(?string $pattern, ?string $dialect, ?string $pythonVersion, ?string $rustRegexVersion, ?string $format, \Closure $target, ConsoleContext $console): CommandResult
    {
        $format ??= 'console';
        if (!\in_array(Ascii::lower($format), self::FORMATS, true)) {
            return CommandResult::usage(CommandScreen::invalidValue('format', $format, CommandScreen::choices(self::FORMATS)), false, $console);
        }

        $json = 'json' === Ascii::lower($format);
        if (null === $pattern || '' === $pattern) {
            return CommandResult::usage(null === $pattern ? 'Pattern must be a string.' : 'Missing pattern.', $json, $console);
        }
        // --dialect takes its value optionally, so that one left out is
        // said, not read as JavaScript.
        if (null === $dialect) {
            return CommandResult::usage('Missing value for --dialect.', $json, $console);
        }

        try {
            $chosen = Dialect::fromName($dialect);
        } catch (InvalidRegexOptionException) {
            return CommandResult::usage(CommandScreen::invalidValue('dialect', $dialect, CommandScreen::choices(Dialect::names())), $json, $console);
        }

        $pythonVersion = '' === (string) $pythonVersion ? null : $pythonVersion;
        $rustRegexVersion = '' === (string) $rustRegexVersion ? null : $rustRegexVersion;

        try {
            new TranspileOptions(pythonVersion: $pythonVersion);
        } catch (InvalidRegexOptionException) {
            return CommandResult::usage(CommandScreen::invalidValue('python-version', (string) $pythonVersion, 'a Python release, as 3.11 or 3.11.4'), $json, $console);
        }

        try {
            $options = new TranspileOptions(pythonVersion: $pythonVersion, rustRegexVersion: $rustRegexVersion);
        } catch (InvalidRegexOptionException) {
            return CommandResult::usage(CommandScreen::invalidValue('rust-regex-version', (string) $rustRegexVersion, 'a release of the regex crate from 1.9 on, as 1.10 or 1.13.2'), $json, $console);
        }

        $range = $target($json, $console);
        if ($range instanceof CommandResult) {
            return $range;
        }

        $regex = $range->regex;
        $layout = $console->layout();
        $screen = CommandScreen::banner($console, $layout, $range, ['Dialect' => $layout->value($chosen->label())])
            .$layout->step(1, 2, 'Pattern')
            .$layout->pattern(PatternDisplay::of($regex, $pattern, $console->decorated))
            .$layout->step(2, 2, 'Transpilation');
        $notices = $console->visuals && !$json ? '' : CommandScreen::notices($range);

        // Only a valid pattern is translated: a semantic error parses, and
        // would otherwise come out in the other dialect.
        $validation = $regex->validate($pattern);
        if (!$validation->isValid) {
            return $json
                ? new CommandResult(CommandResult::FAILURE, JsonDocument::error($validation->error ?? 'Invalid pattern.', JsonDocument::STAGE_PATTERN, ['validation' => $validation]), notices: $notices, document: true)
                : new CommandResult(CommandResult::FAILURE, $screen.CommandScreen::invalidPattern($layout, $regex, $validation, $pattern), notices: $notices, failure: PatternDisplay::message($regex, $validation->error ?? 'Invalid pattern.', $pattern));
        }

        $report = $range->report($pattern, $console->errorMarkup());

        try {
            $result = (new Transpiler($regex->parser()))->transpile($pattern, $chosen, $options);
        } catch (TranspileException $e) {
            // A valid pattern the dialect cannot express.
            $message = PatternDisplay::message($regex, $e->getMessage(), $pattern);

            return $json
                ? new CommandResult(CommandResult::FAILURE, JsonDocument::error($e->getMessage(), JsonDocument::STAGE_PATTERN), $report['errors'], $notices.$report['notices'], true)
                : new CommandResult(
                    CommandResult::FAILURE,
                    $screen.$layout->verdict(ConsoleBadge::Fail, 'Transpile failed: '.$message).$layout->rows(null === $e->offset ? [] : [['Offset', $layout->value((string) $e->offset)]]),
                    $report['errors'],
                    $notices.$report['notices'],
                    failure: 'Transpile failed: '.$message,
                );
        }

        if ($json) {
            $points = $range->points($pattern);

            return new CommandResult(
                TargetRange::refusedLater($points) || $report['refused'] ? CommandResult::FAILURE : CommandResult::SUCCESS,
                JsonDocument::encode([...$result->jsonSerialize(), 'target' => $range->target->toArray(), 'range' => $points]),
                $report['errors'],
                $notices.$report['notices'],
                true,
            );
        }

        $markup = $layout->markup();
        $rows = [
            ['Literal', $markup->escape(self::shown($result->literal, $chosen))],
            ['Constructor', $markup->escape(self::shown($result->constructor, $chosen))],
        ];
        // They quote the pattern, a control of which would act on the terminal.
        foreach ($result->warnings as $warning) {
            $rows[] = ['Warning', $markup->style($markup->escape(PatternDisplay::message($regex, $warning, $pattern)), ConsoleStyle::Warning)];
        }
        foreach ($result->notes as $note) {
            $rows[] = ['Note', $markup->escape(PatternDisplay::message($regex, $note, $pattern))];
        }

        $count = \count($result->warnings);
        $verdict = 0 === $count
            ? $layout->verdict(ConsoleBadge::Pass, 'Transpiled to '.$chosen->label().'.')
            : $layout->verdict(ConsoleBadge::Warn, \sprintf('Transpiled to %s with %d warning%s.', $chosen->label(), $count, 1 === $count ? '' : 's'));

        return new CommandResult(
            $report['refused'] ? CommandResult::FAILURE : CommandResult::SUCCESS,
            $screen.$verdict.$layout->rows($rows),
            $report['errors'],
            $notices.$report['notices'],
        );
    }

    /**
     * What is written for the dialect, as the terminal may show it and as it
     * can still be copied: a character that moves or hides text by the
     * escape the dialect reads as that character. The controls of ASCII are
     * written so already.
     */
    private static function shown(string $written, Dialect $dialect): string
    {
        if (1 !== LibraryPcre::match('/[\x80-\xFF]/', $written)) {
            return $written;
        }

        // A pattern that holds a backtick is no raw string in Go: "\x{202E}",
        // which regexp reads, is no escape of the string.
        $goString = Dialect::Go === $dialect && (str_starts_with($written, '"') || str_starts_with($written, 'regexp.MustCompile("'));
        $hidden = DisplayEscaper::hiddenCharacters();
        $escapes = [];
        foreach (Utf8::decode(implode('', $hidden), true) ?? [] as $index => $codePoint) {
            $pastTheFirstPlane = $codePoint > 0xFFFF;
            $escapes[$hidden[$index]] = match (true) {
                // By its UTF-16 code units, which a RegExp without u reads one by one.
                Dialect::JavaScript === $dialect, Dialect::HtmlPattern === $dialect => $pastTheFirstPlane
                    ? \sprintf('\u%04X\u%04X', 0xD7C0 + ($codePoint >> 10), 0xDC00 + ($codePoint & 0x3FF))
                    : \sprintf('\u%04X', $codePoint),
                Dialect::Python === $dialect, $goString => \sprintf($pastTheFirstPlane ? '\U%08X' : '\u%04X', $codePoint),
                default => \sprintf('\x{%X}', $codePoint),
            };
        }

        return strtr($written, $escapes);
    }
}
