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

use PHPRegex\Cli\ConsoleStyle;
use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Exception\Snippet;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Toolkit\Console\PatternDisplay;
use PHPRegex\Toolkit\Console\TargetRange;
use PHPRegex\Toolkit\Regex;

/**
 * @internal
 */
final class ParseCommand extends AbstractCommand
{
    public function getName(): string
    {
        return 'parse';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Parse and recompile a regex pattern';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::LoosePattern, [
            Option::flag('--validate', 'Validate the pattern after parsing'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex parse <pattern> [--validate]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $arguments = self::options()->parse($input->args);
        if (null !== $arguments->error) {
            return $this->usageError($output, $arguments->error, self::options()->usage);
        }

        $pattern = $arguments->argument();
        $validate = $arguments->has('--validate');
        $range = $this->resolveTarget($input, $output);
        if (null === $range) {
            return self::INVALID;
        }

        $style = new ConsoleStyle($output, $input->globalOptions->visuals);
        $meta = $this->buildRuntimeMeta($output, $range, $validate);
        $style->renderBanner('parse', $meta, notes: $range->target->notices());

        try {
            $exitCode = $this->executeParsing($output, $range->regex, $style, $pattern, $validate);
        } catch (LexerException|LimitException|ParserException $e) {
            return $this->handleParseError($output, PatternDisplay::message($range->regex, $e->getMessage(), $pattern));
        }

        return $this->reportRange($output, $range, $pattern, $exitCode);
    }

    /**
     * @return array<string, string>
     */
    private function buildRuntimeMeta(Output $output, TargetRange $range, bool $validate): array
    {
        $meta = $this->targetMeta($output, $range);

        if ($validate) {
            $meta['Validation'] = $output->warning('on');
        }

        return $meta;
    }

    private function executeParsing(Output $output, Regex $regex, ConsoleStyle $style, string $pattern, bool $validate): int
    {
        $ast = $regex->parse($pattern);
        $compiled = $ast->accept(PatternPrinter::asWritten());
        // A control, a hidden character or an invalid byte is spelled out.
        $highlightedPattern = PatternDisplay::of($regex, $pattern, $output->isAnsi());

        $steps = $validate ? 2 : 1;

        $this->renderParsingSection($style, $highlightedPattern, $compiled);

        if ($validate && !$this->renderValidationSection($output, $regex, $style, $pattern, $steps)) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function renderParsingSection(ConsoleStyle $style, string $highlightedPattern, string $compiled): void
    {
        $style->renderSection('Parsing pattern', 1, 1);
        $style->renderPattern($highlightedPattern);
        $style->renderKeyValueBlock([
            'Parse' => 'OK',
            'Recompiled' => DisplayEscaper::escape($compiled),
        ]);
    }

    /**
     * @return bool whether the pattern is valid
     */
    private function renderValidationSection(Output $output, Regex $regex, ConsoleStyle $style, string $pattern, int $steps): bool
    {
        if ($style->visualsEnabled()) {
            $output->write("\n");
        }

        $style->renderSection('Validation', 2, $steps);
        $validation = $regex->validate($pattern);
        $status = $validation->isValid ? $output->success('OK') : $output->error('INVALID');
        $style->renderKeyValueBlock([
            'Status' => $status,
        ]);

        if (!$validation->isValid && null !== $validation->error) {
            $output->write('  '.$output->error(DisplayEscaper::escapeText($validation->error))."\n");
        }

        if (!$validation->isValid && null !== $validation->caretSnippet) {
            $output->write($output->error(Snippet::escapeForTerminal($validation->caretSnippet))."\n");
        }

        if (!$validation->isValid) {
            self::quietError($output, PatternDisplay::message($regex, $validation->error ?? 'Invalid pattern.', $pattern));
        }

        return $validation->isValid;
    }

    private function handleParseError(Output $output, string $errorMessage): int
    {
        $output->write('  '.$output->badge('FAIL', Output::WHITE, Output::BG_RED).' '.$output->error('Parse failed: '.$errorMessage)."\n");
        self::quietError($output, $errorMessage);

        return self::FAILURE;
    }
}
