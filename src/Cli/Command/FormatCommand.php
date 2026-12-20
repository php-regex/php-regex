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

use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\JsonRequest;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Parser\Exception\FormattingException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\LimitException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Printer\PatternFormatter;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Console\PatternDisplay;

/**
 * Lays a pattern out over lines under x, or compacts it to one line. The
 * pattern alone goes to stdout, so that it can be piped or pasted back.
 *
 * @internal
 */
final class FormatCommand extends AbstractCommand implements JsonCommandInterface
{
    public function getName(): string
    {
        return 'format';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Lay a pattern out over lines, or compact it to one';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::LoosePattern, [
            Option::flag('--compact', 'Write the pattern on one line, without x, layout or comments'),
            Option::value('--width', '<n>', 'Width a line aims at, indent included (default: 80)'),
            Option::value('--format', '<format>', 'Output format (console, json)'),
            Option::flag('--json', 'Same as --format=json'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex format <pattern> [--compact] [--width=N] [--format=console|json]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $json = JsonRequest::in($input->args);
        $usage = self::options()->usage;
        $arguments = self::options()->parse($input->args);
        if (null !== $arguments->error) {
            return $this->usageError($output, $arguments->error, $usage, $json);
        }

        // --json and --format name the same thing: the last one wins.
        $format = JsonRequest::format($input->args) ?? 'console';
        if (!\in_array($format, ['console', 'json'], true)) {
            return $this->usageError($output, 'Invalid value for --format. Use console or json.', $usage, $json);
        }

        $width = self::width($arguments->value('--width') ?? '80');
        if (null === $width) {
            return $this->usageError($output, 'The --width value must be a positive integer.', $usage, $json);
        }

        $range = $this->resolveTarget($input, $output, $json);
        if (null === $range) {
            return self::INVALID;
        }
        $regex = $range->regex;
        // The pattern is the product, with no banner: stderr says what
        // resolving the target noticed.
        $this->reportNotices($output, $range);

        $pattern = $arguments->argument();

        try {
            $ast = $regex->parse($pattern);
        } catch (LexerException|LimitException|ParserException $e) {
            if ($json) {
                $output->writeDocument(JsonDocument::error($e->getMessage(), JsonDocument::STAGE_PATTERN));
            } else {
                $output->writeError($output->errorText('Error: '.PatternDisplay::message($regex, $e->getMessage(), $pattern))."\n");
            }

            return self::FAILURE;
        }

        $formatter = new PatternFormatter($width, $regex->target());

        try {
            $result = $arguments->has('--compact') ? $formatter->compact($ast) : $formatter->format($ast);
        } catch (FormattingException $e) {
            // The formatter's self-check refused its own output: a bug, never
            // reached by a pattern the formatter handles correctly.
            $message = \sprintf(
                'The formatter could not keep the meaning of this pattern (%s). This is a bug; please report it with the pattern: %s',
                $e->errorCode->value,
                $pattern,
            );
            if ($json) {
                $output->writeDocument(JsonDocument::error($message, JsonDocument::STAGE_INTERNAL));
            } else {
                $output->writeError($output->errorText('Error: '.$message)."\n");
            }

            return self::FAILURE;
        }

        if ($json) {
            $points = $range->points($pattern);
            $output->writeDocument(JsonDocument::encode([
                'pattern' => $pattern,
                'formatted' => $result->pattern,
                'changed' => $result->isChanged(),
                'refusal' => $result->refusal?->value,
                'target' => $range->target->toArray(),
                'range' => $points,
            ]));

            // stdout holds the document alone: what the range finds goes
            // to stderr, as on the console.
            return $this->reportRange($output, $range, $pattern, self::exitCodeOverRange($points, self::SUCCESS));
        }

        // The pattern is what the command prints, not a status line: quiet
        // mode keeps it.
        $output->writeDocument($result->pattern."\n");

        if (null !== $result->refusal && !$output->isQuiet()) {
            $output->writeError($output->warningText('Note: '.$result->refusal->note())."\n");
        }

        // The laid-out pattern is the product on stdout: what the range
        // says of it goes to stderr, as the note does.
        return $this->reportRange($output, $range, $pattern, self::SUCCESS);
    }

    /**
     * The width a --width value asks for: a whole number of 1 or more, null
     * for anything else.
     */
    private static function width(string $value): ?int
    {
        if (!Ascii::isDigit($value)) {
            return null;
        }

        $width = (int) $value;

        return $width >= 1 ? $width : null;
    }
}
