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
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Console\PatternDisplay;
use PHPRegex\Toolkit\Console\TargetRange;
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Toolkit\HighlightTheme;

/**
 * @internal
 */
final class HighlightCommand extends AbstractCommand
{
    public function getName(): string
    {
        return 'highlight';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Highlight a regex for display';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::LoosePattern, [
            Option::value('--format', '<format>', 'Output format (auto, console, html)'),
            Option::value('--theme', '<theme>', 'Console colours for a dark or a light background (auto, dark, light)'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex highlight <pattern> [--format=auto|console|html] [--theme=auto|dark|light]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $arguments = self::options()->parse($input->args);
        if (null !== $arguments->error) {
            return $this->usageError($output, $arguments->error, self::options()->usage);
        }

        $pattern = $arguments->argument();
        // Read in any case, as the other commands read their format.
        $format = Ascii::lower($arguments->value('--format') ?? 'auto');
        if ('auto' === $format) {
            $format = \PHP_SAPI === 'cli' ? 'console' : 'html';
        }

        if (!\in_array($format, ['console', 'html'], true)) {
            return $this->usageError($output, \sprintf("Unsupported format '%s'. Use --format=auto, --format=console or --format=html.", $format), self::options()->usage);
        }

        $themeName = $arguments->value('--theme') ?? 'auto';
        $theme = HighlightTheme::tryFrom(Ascii::lower($themeName));
        if (null === $theme) {
            return $this->usageError($output, \sprintf("Unsupported theme '%s'. Use --theme=auto, --theme=dark or --theme=light.", $themeName), self::options()->usage);
        }

        $range = $this->resolveTarget($input, $output);
        if (null === $range) {
            return self::INVALID;
        }

        // The highlighted pattern is the product on stdout: what the range
        // says of it goes to stderr.
        return $this->reportRange($output, $range, $pattern, $this->highlight($input, $output, $range, $pattern, $format, $theme));
    }

    /**
     * The pattern as it is written, highlighted, as the floor reads it: the
     * product on stdout, whatever it holds. Where it does not parse, the
     * error goes to stderr and the exit code is 1.
     */
    private function highlight(Input $input, Output $output, TargetRange $range, string $pattern, string $format, HighlightTheme $theme): int
    {
        $regex = $range->regex;
        $style = new ConsoleStyle($output, $input->globalOptions->visuals);
        $meta = $this->targetMeta($output, $range);

        if ('console' === $format) {
            if ($style->visualsEnabled()) {
                $meta['Format'] = $output->warning('console');
            }
            // Without the banner, its notes go to stderr.
            $style->renderBanner('highlight', $meta, notes: $range->target->notices());
        } else {
            $this->reportNotices($output, $range);
        }

        $highlighted = 'html' === $format
            ? $regex->highlight($pattern, HighlightFormat::Html)
            : PatternDisplay::of($regex, $pattern, $output->isAnsi(), $theme);

        if ('console' === $format && $style->visualsEnabled()) {
            $style->renderSection('Highlighting pattern', 1, 1);
            $style->renderPattern($highlighted);
        } else {
            $output->write($highlighted."\n");
        }

        $error = $regex->parser()->parseTolerant($pattern)->errors[0] ?? null;
        if (null !== $error) {
            // The message quotes the pattern as the pattern is shown.
            $output->writeError($output->errorText('Error: '.PatternDisplay::spelling($regex, $pattern)($error->getMessage()))."\n");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
