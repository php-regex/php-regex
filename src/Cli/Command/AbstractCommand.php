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

use PHPRegex\Cli\Input;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\ParsedOption;
use PHPRegex\Cli\Output;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Redos\Confirmation;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Toolkit\Console\CommandResult;
use PHPRegex\Toolkit\Console\ConsoleContext;
use PHPRegex\Toolkit\Console\TargetRange;
use PHPRegex\Toolkit\Regex;

/**
 * @internal
 *
 * @phpstan-import-type RangePoint from RangePoints
 */
abstract class AbstractCommand implements CommandInterface
{
    /**
     * The PHP versions the command judges its pattern for: the target the
     * command line names (--php-version, a range included, --pcre-version
     * and --locale, as Input holds them), read as lint reads them, else the
     * running PHP. No file of the working directory is read. A version the
     * library cannot read or does not judge is reported in lint's words, as
     * the JSON error envelope when the command line asked for JSON; null
     * then, and the command exits 2.
     *
     * @param bool $json whether the command line asked for JSON: the error is then the envelope
     */
    protected function resolveTarget(Input $input, Output $output, bool $json = false): ?TargetRange
    {
        $options = $input->regexOptions;

        try {
            $target = ProjectTarget::fromSources(['--php-version' => $options['php_version'] ?? null], ['--pcre-version' => $options['pcre_version'] ?? null], null, [], ['--locale' => $options['locale'] ?? null]);
            $regex = Regex::create($target->regexOptions());

            return new TargetRange($target, $regex, $target->rangeParsers($regex->parser()));
        } catch (UnsupportedTargetException $e) {
            if ($json) {
                $output->writeDocument(JsonDocument::error($e->getMessage(), JsonDocument::STAGE_TARGET));
            } else {
                $output->writeError($output->errorText('Error: '.$e->getMessage()."\n"));
            }

            return null;
        } catch (InvalidRegexOptionException $e) {
            $message = $this->invalidOptionMessage($e, $options);
            if ($json) {
                $output->writeDocument(JsonDocument::error($message, JsonDocument::STAGE_USAGE));
            } else {
                $output->writeError($output->errorText($message."\n"));
            }

            return null;
        }
    }

    /**
     * The target of a command the Symfony and the Laravel consoles run
     * too, resolved when the run asks for it: as resolveTarget() resolves
     * it and in its words, the run then stopping with exit 2.
     *
     * @return \Closure(bool, ConsoleContext): (TargetRange|CommandResult)
     */
    protected function targetResolver(Input $input, Output $output): \Closure
    {
        return fn (bool $json): TargetRange|CommandResult => $this->resolveTarget($input, $output, $json) ?? new CommandResult(self::INVALID);
    }

    /**
     * The console of a command the Symfony and the Laravel consoles run
     * too: the colours of each stream and the visuals the global options
     * chose. The binary has no verbose mode.
     */
    protected static function console(Input $input, Output $output): ConsoleContext
    {
        return new ConsoleContext($output->isAnsi(), false, $input->globalOptions->visuals, $output->isErrorAnsi());
    }

    /**
     * Write what such a command gives back: the document even under -q,
     * the errors always, the notices unless -q.
     */
    protected static function writeResult(Output $output, CommandResult $result): int
    {
        if ($result->document) {
            $output->writeDocument($result->output);
        } elseif ('' !== $result->output) {
            $output->write($result->output);
        }
        if ('' !== $result->errors) {
            $output->writeError($result->errors);
        }
        if ('' !== $result->notices && !$output->isQuiet()) {
            $output->writeError($result->notices);
        }
        if ('' !== $result->failure && !$result->document) {
            self::quietError($output, $result->failure);
        }

        return $result->exitCode;
    }

    /**
     * Say on stderr why a quiet run failed: --quiet silences the report,
     * where the failure is shown, never the error. A run that is not quiet
     * shows it in its report instead.
     */
    protected static function quietError(Output $output, string $message): void
    {
        // A document, the JSON envelope included, says it already.
        if ($output->isQuiet() && !$output->hasWrittenDocument()) {
            self::errorLine($output, $message);
        }
    }

    /**
     * Write an error line on stderr, quiet or not, a control or a hidden
     * character of the message spelled out.
     *
     * @param string $message the message as the terminal shows it, the pattern it quotes spelled
     */
    protected static function errorLine(Output $output, string $message): void
    {
        $output->writeError($output->errorText('Error: '.ReportSpelling::displayField($message))."\n");
    }

    /**
     * The error of a run that fails on its ReDoS verdict, one that stands
     * confirmed: the severity and the analysis' headline.
     */
    protected function redosFailure(RedosAnalysis $analysis): string
    {
        return \sprintf('ReDoS risk %s: %s.', Ascii::upper($analysis->severity->value), $this->redosHeadline($analysis));
    }

    /**
     * The exit code of a JSON run once the range judged the pattern: a
     * later version that refuses a pattern the floor accepts is a problem
     * with the pattern, exit 1; every other exit code stays, the floor's
     * refusal being the command's own verdict.
     *
     * @param non-empty-list<RangePoint> $points
     */
    protected static function exitCodeOverRange(array $points, int $exitCode): int
    {
        return self::SUCCESS === $exitCode && TargetRange::refusedLater($points) ? self::FAILURE : $exitCode;
    }

    /**
     * Say on stderr what the later versions of the range find in a
     * pattern the floor accepts, in lint's words: an error for the lowest
     * that refuses it, which makes the run exit 1, a warning for the
     * lowest that reads it into another tree or gives it another meaning.
     * stdout keeps the command's own output.
     *
     * @param string $about what names the pattern when the command reads more than one, "Pattern 1: "
     */
    protected function reportRange(Output $output, TargetRange $range, string $pattern, int $exitCode, string $about = ''): int
    {
        $findings = $range->findings($pattern);
        if (null !== $findings['refusal']) {
            $output->writeError($output->errorText('Error: '.$about.ReportSpelling::displayField($findings['refusal']))."\n");

            return self::SUCCESS === $exitCode ? self::FAILURE : $exitCode;
        }

        if (null !== $findings['warning'] && !$output->isQuiet()) {
            $output->writeError($output->warningText('Warning: '.$about.ReportSpelling::displayField($findings['warning']))."\n");
        }

        return $exitCode;
    }

    /**
     * Say on stderr what resolving the target noticed, as lint does when
     * its report is no console one: for a run whose stdout carries no
     * banner, a JSON document or another format. The console banner
     * carries them instead. Silenced by -q; a control or a hidden
     * character is spelled out.
     */
    protected function reportNotices(Output $output, TargetRange $range): void
    {
        if ($output->isQuiet()) {
            return;
        }

        foreach ($range->target->notices() as $notice) {
            $output->writeError('Note: '.ReportSpelling::displayField($notice)."\n");
        }
    }

    /**
     * The message of an option the library refused. A version or a locale
     * the command line gave is named by its option, --php-version,
     * --pcre-version or --locale, not by the library's key.
     *
     * @param array{php_version?: string, pcre_version?: string, locale?: string} $fromCommandLine the library options the command line set
     */
    protected function invalidOptionMessage(InvalidRegexOptionException $e, array $fromCommandLine): string
    {
        $flags = [];
        foreach (['php_version' => '--php-version', 'pcre_version' => '--pcre-version', 'locale' => '--locale'] as $key => $flag) {
            if (isset($fromCommandLine[$key])) {
                $flags['"'.$key.'"'] = $flag;
            }
        }

        return 'Invalid option: '.strtr($e->getMessage(), $flags);
    }

    /**
     * The ReDoS options of analyze and debug.
     *
     * @return list<Option>
     */
    protected static function redosOptions(): array
    {
        return [
            Option::value('--redos-mode', '<mode>', 'ReDoS mode (off, theoretical, confirmed)'),
            Option::value('--redos-threshold', '<sev>', 'Lowest ReDoS severity replayed and failing the run (low, medium, high, critical)'),
        ];
    }

    /**
     * Read --redos-mode or --redos-threshold into the mode or the threshold
     * it sets, as analyze and debug take them.
     *
     * @return string|null the message refusing the value
     */
    protected function readRedosOption(ParsedOption $option, RedosMode &$mode, ?RedosSeverity &$threshold): ?string
    {
        $value = (string) $option->value;
        if ('--redos-mode' === $option->name) {
            $read = RedosMode::tryFrom(Ascii::lower($value));
            if (null === $read) {
                return 'Invalid value for --redos-mode.';
            }
            $mode = $read;

            return null;
        }

        try {
            $threshold = RedosSeverity::fromConfig($value);
        } catch (InvalidRegexOptionException $e) {
            return 'Invalid value for --redos-threshold: '.$e->getMessage();
        }

        return null;
    }

    /**
     * Report a command line the command cannot use, with its usage; as the
     * JSON error envelope, stage "usage", when the command line asked for
     * JSON.
     */
    protected function usageError(Output $output, string $message, string $usage, bool $json = false): int
    {
        if ($json) {
            $output->writeDocument(JsonDocument::error($message, JsonDocument::STAGE_USAGE));

            return self::INVALID;
        }

        $output->writeError($output->errorText('Error: '.$message."\n"));
        $output->writeError($usage);

        return self::INVALID;
    }

    /**
     * Whether a ReDoS analysis is a problem the exit code reports: a risk the
     * confirmed mode confirmed, or a proof whose replay was skipped because
     * the engine could not set its limits, at the threshold or above and of
     * high severity or more, the rule the lint command uses for an error. A
     * theoretical finding is a warning.
     */
    protected function isConfirmedRedos(RedosAnalysis $analysis, ?RedosSeverity $threshold): bool
    {
        return RedosVerdict::standsConfirmed($analysis)
            && $analysis->exceedsThreshold($threshold ?? RedosSeverity::High)
            && $analysis->exceedsThreshold(RedosSeverity::High);
    }

    /**
     * The one-line verdict of a ReDoS analysis: the analysis' own headline,
     * or the disabled analysis the command line asked for.
     */
    protected function redosHeadline(RedosAnalysis $analysis): string
    {
        if (RedosMode::Off === $analysis->mode) {
            return 'ReDoS analysis disabled';
        }

        return $analysis->headline();
    }

    /**
     * The rows of the verdict in the reports of analyze and debug, the
     * status first: the one status of the report. A pattern nobody judged,
     * the analysis off, failed or past its budget, has no confidence to
     * show, and is never called safe: its severity is unknown, or left out.
     * An attempt proven linear whose search is not, or was not read, is
     * safe "for one attempt", and the rows say the rest.
     *
     * @return array<string, string>
     */
    protected function redosRows(RedosAnalysis $analysis, Output $output): array
    {
        $search = self::searchStatus($analysis);
        $rows = ['Status' => $this->redosHeadline($analysis).(null === $search ? '' : ' for one attempt, '.$search)];
        $safe = RedosSeverity::Safe === $analysis->severity;
        $judged = RedosProof::NotAnalyzed !== $analysis->proof && !(RedosProof::BudgetExceeded === $analysis->proof && $safe);

        if ($judged || !$safe) {
            $rows['Severity'] = $this->formatRedosSeverity($analysis, $output).' (score '.$analysis->score.')'.(null === $search ? '' : ' for one attempt');
            if ($analysis->hasQuadraticSearch()) {
                $rows['Severity'] .= ', '.$this->formatRedosSeverity($analysis, $output, RedosVerdict::searchSeverity()).' for the search'.(null === $analysis->searchCost ? ' of every match' : '');
            }
        }
        $rows['Mode'] = Ascii::upper($analysis->mode->value);
        if ($judged) {
            $rows['Confidence'] = $this->redosConfidence($analysis);
        }

        return $rows;
    }

    /**
     * The confidence of a verdict: its level, the one of the JSON document
     * and of lint, then what it rests on. A proven attack is of medium
     * confidence until PCRE reproduces it, which "(proven)" beside "MEDIUM"
     * does not say.
     */
    protected function redosConfidence(RedosAnalysis $analysis): string
    {
        return Ascii::upper($analysis->confidence->value).', '.match (true) {
            RedosProof::Proven !== $analysis->proof || RedosComplexity::Unknown === $analysis->complexity => 'judged by the shape of the pattern, '.match (true) {
                $analysis->isConfirmed() => 'confirmed on PCRE',
                null === $analysis->confirmation || $analysis->confirmation->wasSkipped() => 'not proven',
                default => 'not confirmed on PCRE',
            },
            RedosComplexity::Linear === $analysis->complexity => 'proven for one match attempt',
            true === $analysis->replayed => 'the attack is proven and PCRE reproduced it',
            false === $analysis->replayed => 'the attack is proven but PCRE did not reproduce it',
            RedosComplexity::Polynomial === $analysis->complexity => 'the attack is proven but a polynomial one is never replayed on PCRE',
            RedosVerdict::replaySkipped($analysis) => 'the attack is proven but could not be replayed on PCRE',
            default => 'the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)',
        };
    }

    /**
     * The severity, the verdict's own by default, coloured by what stands
     * behind the verdict.
     */
    protected function formatRedosSeverity(RedosAnalysis $analysis, Output $output, ?RedosSeverity $severity = null): string
    {
        $severity ??= $analysis->severity;
        $label = Ascii::upper($severity->value);

        return match ($severity) {
            RedosSeverity::Safe, RedosSeverity::Low => $output->success($label),
            RedosSeverity::Medium => $output->warning($label),
            RedosSeverity::High, RedosSeverity::Critical => RedosVerdict::standsConfirmed($analysis)
                ? $output->error($label)
                : $output->warning($label),
            RedosSeverity::Unknown => $output->info($label),
        };
    }

    /**
     * The confirmation of a verdict, under its section: whether PCRE
     * reproduced it, on which inputs and under which settings.
     */
    protected function renderConfirmation(Output $output, Confirmation $confirmation): void
    {
        $output->write('  Confirmed: '.match (true) {
            $confirmation->confirmed => 'yes',
            $confirmation->wasSkipped() => 'not run',
            default => 'no',
        }."\n");

        if (null !== $confirmation->evidence) {
            $output->write('  Evidence:  '.$confirmation->evidence."\n");
        }

        $samples = [];
        foreach ($confirmation->samples as $sample) {
            $samples[] = \sprintf('len=%d avg=%.2fms', $sample->inputLength, $sample->durationMs);
        }
        if ([] !== $samples) {
            $output->write('  Samples:   '.implode(', ', $samples)."\n");
        }

        $output->write('  JIT:       '.($confirmation->jitSetting ?? 'unknown')."\n");
        $output->write('  Backtrack: '.($confirmation->backtrackLimit ?? 'unknown')."\n");
        $output->write('  Recursion: '.($confirmation->recursionLimit ?? 'unknown')."\n");

        if ($confirmation->timedOut) {
            $output->write("  Note:      confirmation timed out within limits\n");
        }

        if (null !== $confirmation->note) {
            $output->write('  Note:      '.$confirmation->note."\n");
        }
    }

    /**
     * The lines that follow the headline: what the model analysed
     * differently from the pattern as written, the budget when the
     * heuristics decided past it, then the evidence of the lint report: the
     * attack and, in confirmed mode, what the running engine made of it. A
     * search quadratic where one attempt is linear is told as lint tells it,
     * that of every match as at a call of preg_match_all().
     *
     * @return list<string>
     */
    protected function redosVerdictLines(RedosAnalysis $analysis): array
    {
        $lines = [];

        if ([] !== $analysis->abstractions) {
            $lines[] = 'Model: '.implode('; ', $analysis->abstractions);
        }

        // The heuristic headline won over the budget: the budget is named here.
        if (RedosProof::BudgetExceeded === $analysis->proof && RedosSeverity::Safe !== $analysis->severity) {
            $lines[] = 'Note: analysis budget exceeded, the heuristics decided';
        }

        $lines = [...$lines, ...RedosVerdict::evidence($analysis)];

        if (null !== $analysis->searchCost) {
            return [...$lines, RedosVerdict::searchMessage($analysis->searchCost), ...RedosVerdict::searchEvidence($analysis->searchCost, $analysis->pcreVersion)];
        }

        if (null !== $analysis->everyMatchSearchCost) {
            return [...$lines, RedosVerdict::everyMatchMessage('preg_match_all', $analysis->everyMatchSearchCost), ...RedosVerdict::everyMatchEvidence($analysis->everyMatchSearchCost, $analysis->pcreVersion)];
        }

        return $lines;
    }

    /**
     * The banner line naming the target judged, as lint's Target row names
     * it: the PHP, the PCRE2 release and the locale resolved, where they
     * came from, and the later versions of the range. None when the
     * command line names none of them: the target is then the runtime,
     * which the banner's Runtime line names already.
     *
     * @return array<string, string>
     */
    protected function targetMeta(Output $output, TargetRange $range): array
    {
        $target = $range->target;
        if ($target->isRuntime()) {
            return [];
        }

        return ['Target PHP' => $output->warning($target->label()).' ('.$target->origins().')'.LintOutputRenderer::laterPoints($output, $target)];
    }

    /**
     * What the status adds of the search that retries an attempt proven
     * linear, where "safe" does not cover it: the cost found, else the part
     * of the search left unread; null when there is nothing to add.
     */
    private static function searchStatus(RedosAnalysis $analysis): ?string
    {
        // What the search costs is looked at for an attempt proven linear alone.
        if (RedosProof::Proven !== $analysis->proof || RedosComplexity::Linear !== $analysis->complexity) {
            return null;
        }

        return match (true) {
            null !== $analysis->searchCost => 'quadratic search',
            null !== $analysis->everyMatchSearchCost => 'quadratic search of every match',
            !$analysis->isSearchRead() => 'search not read',
            !$analysis->isEveryMatchSearchRead() => 'search of every match not read',
            default => null,
        };
    }
}
