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

use PHPRegex\Cli\Output;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Formatter\LintSummary;
use PHPRegex\Linter\Formatter\RelativePathHelper;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Linter\PcreRuntimeInfo;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Toolkit\Regex;

/**
 * @internal
 *
 * @phpstan-import-type LintStats from LintReport
 */
final class LintOutputRenderer
{
    /**
     * The summary of a run; of one that found no pattern, the line that
     * says so and, under it, how many pattern arguments it could not
     * verify, when there are some.
     *
     * @param LintStats $stats
     * @param bool      $verbose whether the run is verbose, which ends it on the request for a star
     */
    public function renderSummary(Output $output, array $stats, bool $isEmpty = false, bool $verbose = false): void
    {
        $output->write("\n");

        if ($isEmpty) {
            $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->dim('No regex patterns found.')."\n");
            // A run that read no pattern is not one that read no argument:
            // those built at run time are all it holds.
            $notVerifiable = LintSummary::notVerifiable($stats);
            if (null !== $notVerifiable) {
                $output->write('  '.$output->dim($notVerifiable)."\n");
            }
            if ($verbose) {
                $this->showFooter($output);
            }

            return;
        }

        $errors = $stats['errors'];
        $warnings = $stats['warnings'];
        $optimizations = $stats['optimizations'];

        if ($errors > 0) {
            $labels = LintSummary::errors([
                'errors' => $errors,
                'warnings' => $warnings,
                'optimizations' => $optimizations,
                'redos' => $stats['redos'] ?? 0,
                'lintErrors' => $stats['lintErrors'] ?? 0,
            ]);
            $output->write('  '.$output->badge('FAIL', Output::WHITE, Output::BG_RED).' '.$output->color($labels, Output::RED.Output::BOLD)
                .$output->dim(\sprintf(', %d warnings, %d optimizations.', $warnings, $optimizations))
                ."\n");
        } elseif ($warnings > 0) {
            $output->write('  '.$output->badge('PASS', Output::BLACK, Output::BG_YELLOW).' '.$output->color(\sprintf('%d warnings found', $warnings), Output::YELLOW.Output::BOLD)
                .$output->dim(\sprintf(', %d optimizations available.', $optimizations))
                ."\n");
        } else {
            $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->color('No issues found', Output::GREEN.Output::BOLD)
                .$output->dim(\sprintf(', %d optimizations available.', $optimizations))
                ."\n");
        }

        if ($verbose) {
            $this->showFooter($output);
        }
    }

    /**
     * @param array<int, string> $configFiles
     * @param bool               $verbose     whether the run is verbose, which names the author
     * @param bool|null          $forking     whether this PHP can fork the workers; read from the host when null
     */
    public function renderBanner(Output $output, ProjectTarget $target, int $jobs = 1, array $configFiles = [], bool $verbose = false, ?bool $forking = null): string
    {
        $forking ??= ForkedWorkerPool::canFork();
        $version = Regex::VERSION;

        $banner = $output->color('PHPRegex', Output::CYAN.Output::BOLD).' '.$output->warning($version).($verbose ? ' by Younes ENNAJI' : '')."\n\n";

        $runtime = PcreRuntimeInfo::fromIni();
        // The running release, normalized the way every other surface spells
        // it (build date and pre-release suffix stripped): the Runtime and
        // Target rows read as parallel engine-identity lines.
        $runningPcre = PcreTarget::runtime()->pcreVersion;

        $lines = [
            'Runtime' => 'PHP '.$output->warning(\PHP_VERSION).', PCRE2 '.$output->warning($runningPcre),
            'Target' => 'PHP '.$output->warning($target->php()).', PCRE2 '.$output->warning($target->target()->pcreVersion).('C' === $target->target()->locale ? '' : ', locale '.$output->warning($target->target()->locale)).' ('.$target->origins().')'.self::laterPoints($output, $target),
            // What the run planned; where this PHP cannot fork, Windows among
            // others, the workers asked for run in this process, and the
            // banner says so beside the count asked for.
            'Processes' => $forking || $jobs <= 1 ? $output->warning((string) $jobs) : $output->warning('1').' (this PHP cannot fork: --jobs '.$jobs.' ran in one process)',
        ];
        $lines['PCRE JIT'] = $output->warning($runtime->jitSetting ?? 'unknown');
        $lines['Backtrack'] = $output->warning((string) ($runtime->backtrackLimit ?? 'unknown'));
        $lines['Recursion'] = $output->warning((string) ($runtime->recursionLimit ?? 'unknown'));

        if ([] !== $configFiles) {
            $paths = array_map((new RelativePathHelper())->getRelativePath(...), $configFiles);
            $lines['Configuration'] = implode(', ', $paths);
        }

        $maxLabelLength = max(array_map(strlen(...), array_keys($lines)));
        foreach ($lines as $label => $value) {
            $banner .= $output->bold(str_pad($label, $maxLabelLength)).' : '.$value."\n";
        }

        foreach ($target->notices() as $notice) {
            $banner .= $output->dim('Note: '.ReportSpelling::displayField($notice))."\n";
        }

        $banner .= "\n";

        return $banner;
    }

    /**
     * The PHP versions of the range judged after the floor, as the Target
     * row ends with them ("; also PHP 8.4.25, 8.5, 8.5.10"): empty when
     * one version is judged. The banner of every command that reads one
     * pattern ends its target line alike.
     */
    public static function laterPoints(Output $output, ProjectTarget $target): string
    {
        $later = array_map(
            static fn (PcreTarget $point): string => $output->warning(ProjectTarget::phpLabel($point->phpVersionId)),
            \array_slice($target->range(), 1),
        );

        return [] === $later ? '' : '; also PHP '.implode(', ', $later);
    }

    private function showFooter(Output $output): void
    {
        $output->write("\n");
        $message = 'If PHPRegex helps, a GitHub star is appreciated: ';
        $output->write('  '.$output->dim($message.'https://github.com/php-regex/php-regex')."\n\n");
    }
}
