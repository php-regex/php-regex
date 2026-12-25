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
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Linter\PcreRuntimeInfo;
use PHPRegex\Parser\Engine\IniFlag;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Console\PatternDisplay;
use PHPRegex\Toolkit\Regex;

/**
 * @internal
 */
final class RedosCommand extends AbstractCommand implements JsonCommandInterface
{
    public function getName(): string
    {
        return 'redos';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'Benchmark regex patterns for ReDoS behavior';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return RedosArguments::options();
    }

    public function run(Input $input, Output $output): int
    {
        // The benchmark runs the pattern with the JIT on purpose, unless
        // "--jit 0" says otherwise, or the JIT may write out of bounds on
        // it: it measures what production sees. So it
        // runs the pattern itself, not through the engine, and gives the
        // process back as it found it on every way out: each setting it
        // changes, to the value ini_set() says it had, so nothing needs
        // ini_get().
        $saved = [];

        try {
            return $this->benchmark($input, $output, $saved);
        } finally {
            foreach ($saved as $key => $value) {
                ini_set($key, $value);
            }
        }
    }

    /**
     * @param array<string, string> $saved the settings changed, with the value each had
     */
    private function benchmark(Input $input, Output $output, array &$saved): int
    {
        $json = JsonRequest::in($input->args);
        $arguments = RedosArguments::parse($input->args);
        if (\is_string($arguments)) {
            return $this->usageError($output, $arguments, self::options()->usage, $json);
        }

        $pattern = $arguments->pattern;
        $safePattern = null !== $arguments->safePattern && '' !== $arguments->safePattern ? $arguments->safePattern : null;

        $range = $this->resolveTarget($input, $output, $json);
        if (null === $range) {
            return self::INVALID;
        }
        $regex = $range->regex;

        // A JSON run stops on an invalid pattern, with its validation: there
        // is no benchmark of it to report.
        if ('json' === $arguments->format) {
            $this->reportNotices($output, $range);
            $validation = $regex->validate($pattern);
            if (!$validation->isValid) {
                $output->writeDocument(JsonDocument::error($validation->error ?? 'Invalid pattern.', JsonDocument::STAGE_PATTERN, ['validation' => $validation]));

                return self::FAILURE;
            }

            $safeValidation = null !== $safePattern ? $regex->validate($safePattern) : null;
            if (null !== $safeValidation && !$safeValidation->isValid) {
                $output->writeDocument(JsonDocument::error('Invalid --safe pattern: '.($safeValidation->error ?? 'Invalid pattern.'), JsonDocument::STAGE_PATTERN, ['validation' => $safeValidation]));

                return self::FAILURE;
            }
        }

        $error = $this->applySettings($arguments, $saved);
        if (null !== $error) {
            return $this->unusable($output, $error, $json);
        }

        // The JIT of PCRE2 10.47 to 10.49 may write out of bounds on a call
        // that returns groups, and that of 10.48 and 10.49 on a back
        // reference repeated with a possessive count range: both patterns
        // then run without it, so that they compare, and the setting shown
        // says so.
        $runtime = PcreRuntimeInfo::fromIni();
        $cause = self::jitOutOfBoundsCause($pattern) ?? (null === $safePattern ? null : self::jitOutOfBoundsCause($safePattern));
        $offTheJit = null !== $cause;
        $jitSetting = $runtime->jitSetting ?? 'unknown';
        if ($offTheJit) {
            $runtime = new PcreRuntimeInfo($runtime->phpVersion, $runtime->pcreVersion, '0', $runtime->backtrackLimit, $runtime->recursionLimit);
            $jitSetting = '0 (the interpreter: the JIT of PCRE2 '.$runtime->pcreVersion.' writes out of bounds on '.$cause.')';
        }
        $engine = new PcreEngine();
        $run = static fn (string $pattern): string => $offTheJit ? $engine->prepare($pattern) : $pattern;

        // A pattern whose body holds every delimiter the verb could move it
        // to is prepared unchanged: the setting keeps the JIT off then, and
        // where it cannot be changed, the pattern is not run.
        if ($offTheJit) {
            $previous = \function_exists('ini_set') ? ini_set('pcre.jit', '0') : false;
            if (false !== $previous) {
                $saved['pcre.jit'] ??= $previous;
            } elseif ($run($pattern) === $pattern || (null !== $safePattern && $run($safePattern) === $safePattern)) {
                // Reached only in a PHP whose ini_set() is disabled, on
                // PCRE2 10.47 to 10.49: the tests run it as a process of
                // its own, which coverage does not see.
                return $this->unusable($output, 'The JIT of PCRE2 '.$runtime->pcreVersion.' writes out of bounds on '.$cause.', and neither "(*NO_JIT)" nor ini_set() can turn it off for this pattern.', $json);
            }
        }

        $subject = RedosInput::from($arguments, $regex, null !== $runtime->jitSetting && IniFlag::isOn($runtime->jitSetting));
        if (\is_string($subject)) {
            return $this->unusable($output, $subject, $json);
        }

        $renderer = new RedosBenchmarkRenderer($output);
        $highlightedVuln = $renderer->highlight($regex, $pattern);
        $highlightedSafe = null !== $safePattern ? $renderer->highlight($regex, $safePattern) : null;

        if ('json' !== $arguments->format) {
            $meta = $this->targetMeta($output, $range);
            $meta['PCRE'] = $output->warning($runtime->pcreVersion);
            $meta['PCRE JIT'] = $output->warning($jitSetting);
            $meta['Backtrack'] = $output->warning((string) ($runtime->backtrackLimit ?? 'unknown'));
            $meta['Recursion'] = $output->warning((string) ($runtime->recursionLimit ?? 'unknown'));
            $renderer->renderPreamble(new ConsoleStyle($output, $input->globalOptions->visuals), $meta, $highlightedVuln, $highlightedSafe, $arguments, $subject, $range->target->notices());
        }

        $benchmark = new RedosBenchmark();
        $vuln = $benchmark->run('pattern', $run($pattern), $subject->subject, $arguments->warmup, $arguments->iterations);
        $safe = null !== $safePattern ? $benchmark->run('safe', $run($safePattern), $subject->subject, $arguments->warmup, $arguments->iterations) : null;

        // A pattern PHP refuses is a problem of the pattern, whatever the
        // benchmark measured.
        $verdict = $benchmark->refuses($run($pattern)) || (null !== $safePattern && $benchmark->refuses($run($safePattern)))
            ? self::FAILURE
            : self::SUCCESS;

        // The --safe pattern is judged over the range too.
        if ('json' === $arguments->format) {
            $points = $range->points($pattern);
            $safePoints = null !== $safePattern ? $range->points($safePattern) : null;
            $renderer->writeDocument($arguments, $runtime, $subject, $vuln, $safe, $range->target, $points, $safePoints);
            $verdict = self::exitCodeOverRange($points, $verdict);
            $verdict = null !== $safePoints ? self::exitCodeOverRange($safePoints, $verdict) : $verdict;
        } else {
            $renderer->renderResults($vuln, $safe);
            if (self::FAILURE === $verdict) {
                $this->quietRefusal($output, $regex, $benchmark->refuses($run($pattern)) ? [$pattern, null === $safePattern ? '' : 'Vulnerable: '] : [(string) $safePattern, 'Safe: ']);
            }
        }

        // What the range finds goes to stderr, beside the document as on
        // the console.
        if (null === $safePattern) {
            return $this->reportRange($output, $range, $pattern, $verdict);
        }

        // Each line names the pattern it is about, as the banner does.
        $verdict = $this->reportRange($output, $range, $pattern, $verdict, 'Vulnerable: ');

        return $this->reportRange($output, $range, $safePattern, $verdict, 'Safe: ');
    }

    /**
     * Say on stderr, under -q, why PHP refuses the pattern the table shows
     * refused: the validation's words, else PHP's refusal.
     *
     * @param array{string, string} $refused the pattern refused, and what names it
     */
    private function quietRefusal(Output $output, Regex $regex, array $refused): void
    {
        [$pattern, $about] = $refused;

        self::quietError($output, $about.PatternDisplay::message($regex, $regex->validate($pattern)->error ?? 'PHP refuses the pattern.', $pattern));
    }

    /**
     * What in the pattern the JIT of the running PCRE2 may write out of
     * bounds on, or null; null for a pattern the library cannot read.
     */
    private static function jitOutOfBoundsCause(string $pattern): ?string
    {
        try {
            return PcreTarget::runtime()->jitOutOfBoundsCause(RegexParser::create()->parse($pattern));
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * Report what keeps the command line from running: as the JSON error
     * envelope, stage "usage", when it asked for JSON.
     */
    private function unusable(Output $output, string $message, bool $json): int
    {
        if ($json) {
            $output->writeDocument(JsonDocument::error($message, JsonDocument::STAGE_USAGE));
        } else {
            $output->writeError($output->errorText("Error: {$message}\n"));
        }

        return self::INVALID;
    }

    /**
     * Set the settings the command line names, keeping in $saved the value
     * each had; the message when ini_set() is disabled and one is named.
     *
     * @param array<string, string> $saved
     */
    private function applySettings(RedosArguments $arguments, array &$saved): ?string
    {
        // disable_functions is set per process, so the test of this block
        // runs the command in a PHP process of its own.
        $settings = array_filter([
            'pcre.jit' => $arguments->jit,
            'pcre.backtrack_limit' => $arguments->backtrackLimit,
            'pcre.recursion_limit' => $arguments->recursionLimit,
            // Setting the time limit restarts its count, as set_time_limit() does.
            'max_execution_time' => null !== $arguments->timeLimit && $arguments->timeLimit > 0 ? $arguments->timeLimit : null,
        ], static fn (string|int|null $value): bool => null !== $value);

        if ([] === $settings) {
            return null;
        }

        if (!\function_exists('ini_set')) {
            return '--jit, --backtrack-limit, --recursion-limit and --time-limit set a setting, and ini_set() is disabled.';
        }

        foreach ($settings as $key => $value) {
            $previous = ini_set($key, (string) $value);
            if (false !== $previous) {
                $saved[$key] = $previous;
            }
        }

        return null;
    }
}
