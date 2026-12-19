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

namespace PHPRegex\Toolkit\Report;

use PHPRegex\Linter\Console\ConsoleWriter;
use PHPRegex\Toolkit\Regex;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A sectioned report as the Symfony and the Laravel consoles print it.
 *
 * @internal
 */
final class ConsoleReportFormatter
{
    private const ARROW_LABEL = "\u{21B3}";
    private const BADGE_CRIT = '<bg=red;fg=white;options=bold> CRIT </>';
    private const BADGE_FAIL = '<bg=red;fg=white;options=bold> FAIL </>';
    private const BADGE_WARN = '<bg=yellow;fg=black;options=bold> WARN </>';
    private const BADGE_PASS = '<bg=green;fg=white;options=bold> PASS </>';
    private const SECTION_BADGE = '<bg=blue;fg=white;options=bold> %s </>';
    private const SUBSECTION_BADGE = '<fg=cyan;options=bold>%s</>';

    public function render(SectionedReport $report, SymfonyStyle $io, bool $showBanner = true, bool $debug = false): void
    {
        if ($showBanner) {
            $this->renderBanner($io);
        }

        foreach ($report->sections as $section) {
            $this->renderSection($io, $section, $debug);
        }

        if ($showBanner) {
            $this->renderFooter($io);
        }
    }

    /**
     * The title of the report; the author under -v, as every front end
     * names him.
     */
    public function renderBanner(SymfonyStyle $io): void
    {
        ConsoleWriter::title($io, Regex::VERSION);
        $io->newLine();
    }

    /**
     * The request for a star, under -v only.
     */
    public function renderFooter(SymfonyStyle $io): void
    {
        ConsoleWriter::footer($io);
    }

    private function renderSection(SymfonyStyle $io, ReportSection $section, bool $debug): void
    {
        $this->renderSectionHeader($io, $section->title);
        $io->newLine();

        $this->renderNotices($io, $section->warnings);
        $this->renderMeta($io, $section->meta);
        $this->renderNotices($io, $section->summary);

        foreach ($section->issues as $issue) {
            $io->writeln('  '.$this->badge($issue->severity).' <fg=white>'.ReportMarkup::text($issue->title).'</>');

            foreach ($issue->details as $detail) {
                $value = $this->formatDetailValue($detail);
                $io->writeln('      <fg=gray>'.self::ARROW_LABEL.' '.ReportMarkup::text($detail->label).':</> '.$value);
            }

            foreach ($issue->notes as $note) {
                $io->writeln('      <fg=gray>'.self::ARROW_LABEL.' Note:</> '.ReportMarkup::text($note));
            }

            $io->newLine();
        }

        if ([] !== $section->suggestions) {
            $this->renderSubsectionHeader($io, 'Suggestions');
            foreach ($section->suggestions as $suggestion) {
                $io->writeln('  <fg=gray>'.self::ARROW_LABEL.'</> '.ReportMarkup::text($suggestion));
            }
            $io->newLine();
        }

        if ($debug && [] !== $section->debug) {
            $this->renderSubsectionHeader($io, 'Debug');
            $this->renderMeta($io, $section->debug);
        }
    }

    /**
     * @param array<int, AnalysisNotice> $notices
     */
    private function renderNotices(SymfonyStyle $io, array $notices): void
    {
        if ([] === $notices) {
            return;
        }

        foreach ($notices as $notice) {
            $io->writeln('  '.$this->badge($notice->severity).' <fg=white>'.ReportMarkup::text($notice->message).'</>');
        }

        $io->newLine();
    }

    /**
     * @param array<string, int|string> $meta
     */
    private function renderMeta(SymfonyStyle $io, array $meta): void
    {
        if ([] === $meta) {
            return;
        }

        $labels = array_keys($meta);
        $maxLabelLength = max(array_map(strlen(...), $labels));

        foreach ($meta as $label => $value) {
            $io->writeln(ReportMarkup::metaLine($label, (string) $value, $maxLabelLength));
        }

        $io->newLine();
    }

    private function badge(CheckOutcome $severity): string
    {
        return match ($severity) {
            CheckOutcome::Critical => self::BADGE_CRIT,
            CheckOutcome::Fail => self::BADGE_FAIL,
            CheckOutcome::Warn => self::BADGE_WARN,
            CheckOutcome::Pass => self::BADGE_PASS,
        };
    }

    private function formatDetailValue(IssueDetail $detail): string
    {
        return match ($detail->kind) {
            'example' => ReportMarkup::example($detail->value),
            'pattern' => ReportMarkup::pattern($detail->value),
            // Text rows carry user input (paths, attacks): never console markup.
            default => ReportMarkup::text($detail->value),
        };
    }

    private function renderSectionHeader(SymfonyStyle $io, string $title): void
    {
        $io->writeln(\sprintf(self::SECTION_BADGE, ReportMarkup::text($title)));
    }

    private function renderSubsectionHeader(SymfonyStyle $io, string $title): void
    {
        $io->writeln(\sprintf(self::SUBSECTION_BADGE, ReportMarkup::text($title)));
    }
}
