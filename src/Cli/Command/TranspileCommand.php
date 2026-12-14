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
use PHPRegex\Cli\Input;
use PHPRegex\Cli\JsonRequest;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;
use PHPRegex\Transpiler\TranspileResult;

/**
 * @internal
 */
final class TranspileCommand extends AbstractCommand implements JsonCommandInterface
{
    public function getName(): string
    {
        return 'transpile';
    }

    public function getAliases(): array
    {
        return ['t', 'convert'];
    }

    public function getDescription(): string
    {
        return 'Transpile PCRE regex to other dialects (js, html, python, go, rust)';
    }

    public function run(Input $input, Output $output): int
    {
        $json = JsonRequest::in($input->args);
        $args = $this->parseArguments($input->args);

        if (null !== $args['error']) {
            return $this->usageError($output, $args['error'], self::options()->usage, $json);
        }

        $range = $this->resolveTarget($input, $output, $json);
        if (null === $range) {
            return self::INVALID;
        }
        $regex = $range->regex;
        // The translation is the product, with no banner: stderr says what
        // resolving the target noticed.
        $this->reportNotices($output, $range);

        $style = new ConsoleStyle($output, $input->globalOptions->visuals);

        // Only a valid pattern is translated: a semantic error parses, and
        // would otherwise come out in the other dialect.
        $validation = $regex->validate($args['pattern']);
        if (!$validation->isValid) {
            $message = $validation->error ?? 'Invalid pattern.';
            if ('json' === $args['format']) {
                $output->writeDocument(JsonDocument::error($message, JsonDocument::STAGE_PATTERN, ['validation' => $validation]));

                return self::FAILURE;
            }

            $output->write('  '.$output->error('Transpile failed: '.PatternDisplay::message($regex, $message, $args['pattern']))."\n");

            return self::FAILURE;
        }

        try {
            $transpiler = new Transpiler($regex->parser());

            $result = $transpiler->transpile($args['pattern'], $args['dialect'], new TranspileOptions(pythonVersion: $args['pythonVersion'], rustRegexVersion: $args['rustRegexVersion']));

            if ('json' === $args['format']) {
                $points = $range->points($args['pattern']);
                $output->writeDocument(JsonDocument::encode([...$result->jsonSerialize(), 'target' => $range->target->toArray(), 'range' => $points]));

                // stdout holds the document alone: what the range finds
                // goes to stderr, as on the console.
                return $this->reportRange($output, $range, $args['pattern'], self::exitCodeOverRange($points, self::SUCCESS));
            }

            // The translation is the product on stdout: what the range says
            // of the pattern goes to stderr.
            return $this->reportRange($output, $range, $args['pattern'], $this->renderConsoleOutput($output, $style, $result, $regex));
        } catch (TranspileException $e) {
            // A valid pattern the dialect cannot express, the pattern being
            // validated above: what the range says of it still goes to
            // stderr.
            if ('json' === $args['format']) {
                $output->writeDocument(JsonDocument::error($e->getMessage(), JsonDocument::STAGE_PATTERN));

                return $this->reportRange($output, $range, $args['pattern'], self::FAILURE);
            }
            $output->write('  '.$output->error('Transpile failed: '.PatternDisplay::message($regex, $e->getMessage(), $args['pattern']))."\n");

            if (null !== $e->offset) {
                $output->write('  At offset '.$e->offset."\n");
            }

            return $this->reportRange($output, $range, $args['pattern'], self::FAILURE);
        }
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::Pattern, [
            Option::value('--dialect', '<dialect>', 'Dialect (js, html, python, go, rust)', ['-d']),
            Option::value('--python-version', '<x.y>', 'The Python release the pattern runs on (3.11 carries atomic groups)'),
            Option::value('--rust-regex-version', '<x.y[.z]>', 'The release of the regex crate the pattern runs on (1.9 when left out; 1.13.2 needs nothing written around)'),
            Option::value('--format', '<format>', 'Output format (console, json)'),
            Option::flag('--json', 'Same as --format=json'),
        ], "Usage: regex transpile <pattern> [--dialect=js|html|python|go|rust] [--python-version=<x.y>] [--rust-regex-version=<x.y[.z]>] [--format=json]\n");
    }

    /**
     * @param array<int, string> $args
     *
     * @return array{pattern: string, dialect: string, format: string, pythonVersion: ?string, rustRegexVersion: ?string, error: ?string}
     */
    private function parseArguments(array $args): array
    {
        $parsed = self::options()->parse($args);
        if (null !== $parsed->error) {
            return ['pattern' => '', 'dialect' => '', 'format' => '', 'pythonVersion' => null, 'rustRegexVersion' => null, 'error' => $parsed->error];
        }

        $dialect = 'js';
        $format = 'console';
        $pythonVersion = null;
        $rustRegexVersion = null;
        foreach ($parsed->options as $option) {
            if ('--json' === $option->name) {
                $format = 'json';
            } elseif ('--format' === $option->name) {
                $format = Ascii::lower((string) $option->value);
            } elseif ('--python-version' === $option->name) {
                $pythonVersion = (string) $option->value;
            } elseif ('--rust-regex-version' === $option->name) {
                $rustRegexVersion = (string) $option->value;
            } else {
                $dialect = Ascii::lower((string) $option->value);
            }
        }

        if (!\in_array($format, ['console', 'json'], true)) {
            return ['pattern' => '', 'dialect' => '', 'format' => '', 'pythonVersion' => null, 'rustRegexVersion' => null, 'error' => 'Invalid value for --format. Use console or json.'];
        }

        try {
            Dialect::fromName($dialect);
            new TranspileOptions(pythonVersion: $pythonVersion, rustRegexVersion: $rustRegexVersion);
        } catch (InvalidRegexOptionException $e) {
            return ['pattern' => '', 'dialect' => '', 'format' => '', 'pythonVersion' => null, 'rustRegexVersion' => null, 'error' => $e->getMessage()];
        }

        return [
            'pattern' => $parsed->argument(),
            'dialect' => $dialect,
            'format' => $format,
            'pythonVersion' => $pythonVersion,
            'rustRegexVersion' => $rustRegexVersion,
            'error' => null,
        ];
    }

    private function renderConsoleOutput(Output $output, ConsoleStyle $style, TranspileResult $result, Regex $regex): int
    {
        $style->renderSection('Transpilation Result', 1, 1);

        $style->renderKeyValueBlock([
            'Dialect' => $output->success($result->dialect->label()),
            'Source' => PatternDisplay::of($regex, $result->source, $output->isAnsi()),
        ]);

        $output->write("\n");
        $output->write($output->info('  Literal:')."\n");
        $output->write('    '.$result->literal."\n\n");

        $output->write($output->info('  Constructor:')."\n");
        $output->write('    '.$result->constructor."\n");

        if ($result->hasWarnings()) {
            $output->write("\n");
            $output->write($output->warning('  Warnings:')."\n");
            foreach ($result->warnings as $warning) {
                $output->write('   - '.$warning."\n");
            }
        }

        if ($result->hasNotes()) {
            $output->write("\n");
            $output->write($output->info('  Notes:')."\n");
            foreach ($result->notes as $note) {
                $output->write('   - '.$note."\n");
            }
        }

        return self::SUCCESS;
    }
}
