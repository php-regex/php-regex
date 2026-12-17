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

namespace PHPRegex\Laravel\Command;

use Illuminate\Console\Command;
use PHPRegex\Laravel\Output\ConsoleWriter;
use PHPRegex\Linter\Console\ConsoleWriter as DocumentWriter;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\LexerException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Validation\ValidationErrorCategory;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Transpile a PCRE regex to another dialect.
 *
 * @internal
 */
final class TranspileCommand extends Command
{
    use ReadsStringInput;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'regex:transpile
        {pattern : The regex pattern to transpile}
        {--d|dialect=javascript : Dialect (javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust, rs)}
        {--python-version= : The Python release the pattern runs on (3.11 carries atomic groups)}
        {--rust-regex-version= : The release of the regex crate the pattern runs on (1.9 when left out; 1.13.2 needs nothing written around)}
        {--format=console : Output format (console, json)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Transpile a PCRE regex to another dialect';

    public function __construct(private readonly Regex $regex)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $pattern = $this->stringArgument('pattern');
        $dialect = strtolower($this->stringOption('dialect'));
        $format = strtolower($this->stringOption('format'));
        if ('json' !== $format && 'console' !== $format) {
            // As the CLI: an unknown format is a usage error, and JSON was not asked for.
            $this->error(\sprintf('Invalid value for --format: %s. Use console or json.', $this->stringOption('format')));

            return self::INVALID;
        }

        // The transpiler's own dialects, aliases included, as the regex
        // command reads them; the JSON envelope carries its message.
        try {
            Dialect::fromName($dialect);
        } catch (InvalidRegexOptionException) {
            if ('json' === $format) {
                $names = Dialect::names();
                $last = array_pop($names);
                DocumentWriter::document($this->output, JsonDocument::error(\sprintf("Invalid value for --dialect: '%s'. Use %s.", $dialect, [] === $names ? $last : implode(', ', $names).' or '.$last), JsonDocument::STAGE_USAGE));
            } else {
                $this->error(\sprintf(
                    "Invalid dialect '%s'. Supported dialects: %s",
                    $dialect,
                    implode(', ', Dialect::names()),
                ));
            }

            return self::INVALID;
        }

        // The Python release and the release of the regex crate the pattern
        // runs on, a usage error when one names none, as the CLI reads them.
        try {
            $options = new TranspileOptions(
                pythonVersion: '' === $this->stringOption('python-version') ? null : $this->stringOption('python-version'),
                rustRegexVersion: '' === $this->stringOption('rust-regex-version') ? null : $this->stringOption('rust-regex-version'),
            );
        } catch (InvalidRegexOptionException $e) {
            if ('json' === $format) {
                DocumentWriter::document($this->output, JsonDocument::error($e->getMessage(), JsonDocument::STAGE_USAGE));
            } else {
                $this->error($e->getMessage());
            }

            return self::INVALID;
        }

        // An invalid pattern stops here, with everything the validation
        // found: the transpiler would only throw its first parse error.
        $validation = $this->regex->validate($pattern);
        if (!$validation->isValid) {
            if ('json' === $format) {
                DocumentWriter::document($this->output, JsonDocument::error(
                    $validation->error ?? 'Invalid pattern.',
                    JsonDocument::STAGE_PATTERN,
                    ['validation' => $validation],
                ));
            } elseif (ValidationErrorCategory::Limit === $validation->category) {
                $this->warn('Pattern not analyzed:');
                $this->line($validation->render());
            } else {
                $this->error('Invalid pattern:');
                $this->line($validation->render());
            }

            return self::FAILURE;
        }

        try {
            $result = $this->regex->transpile($pattern, $dialect, $options);

            if ('json' === $format) {
                DocumentWriter::document($this->output, JsonDocument::encode($result->jsonSerialize()));

                return self::SUCCESS;
            }

            // Console output
            $this->line('<fg=cyan;options=bold>PHPRegex</> <fg=yellow>'.Regex::VERSION.'</> - Pattern Transpilation');
            $this->newLine();

            $this->line('<fg=white;options=bold>Source (PCRE):</>');
            $this->line('  '.ConsoleWriter::pattern($this->regex, $this->output, $pattern));
            $this->newLine();

            // The literal, the flags written in: Go, Rust and Python carry
            // them inside the pattern, "(?s)a.b", where the pattern alone
            // would lose them.
            $this->line('<fg=white;options=bold>Transpiled ('.$result->dialect->label().'):</>');
            $this->line('  <fg=green>'.OutputFormatter::escape($result->literal).'</>');
            $this->newLine();

            if (!empty($result->warnings)) {
                $this->line('<fg=white;options=bold>Warnings:</>');
                foreach ($result->warnings as $warning) {
                    $this->line('  <fg=yellow>⚠</> '.$warning);
                }
                $this->newLine();
            }

            if (!$result->hasWarnings()) {
                $this->line('<bg=green;fg=white;options=bold> COMPATIBLE </> Pattern transpiled successfully.');
            } else {
                $this->line('<bg=yellow;fg=black;options=bold> PARTIAL </> Pattern transpiled with limitations.');
            }
            $this->newLine();

            return self::SUCCESS;
        } catch (LexerException|ParserException|TranspileException $e) {
            // A valid pattern the dialect cannot express.
            if ('json' === $format) {
                DocumentWriter::document($this->output, JsonDocument::error($e->getMessage(), JsonDocument::STAGE_PATTERN));
            } else {
                $this->error('Transpilation failed: '.$e->getMessage());
            }

            return self::FAILURE;
        }
    }
}
