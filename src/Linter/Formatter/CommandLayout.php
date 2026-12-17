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

namespace PHPRegex\Linter\Formatter;

use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Parser\PcreTarget;

/**
 * The screen a console command prints, the same in the regex binary and in
 * the Symfony and Laravel commands: the banner (the version, then one
 * "Label : value" row each), then numbered steps, each with its lines
 * indented under it.
 *
 * Without visuals (the binary's --no-visuals), the banner, the step
 * headings and the patterns are left out and the lines of a step come
 * unindented: what remains is the command's answer alone.
 *
 * @internal
 */
final class CommandLayout
{
    private const STEP_INDENT = '  ';

    private const LINE_INDENT = '      ';

    private const ARROW = "\u{2192}";

    public function __construct(private readonly ConsoleMarkup $markup, private readonly bool $visuals = true) {}

    public function markup(): ConsoleMarkup
    {
        return $this->markup;
    }

    /**
     * The version, the author under -v, then the rows, their labels padded
     * to the longest, then one muted "Note:" line for each note and one
     * "Warning:" line for each warning. The values are given marked up;
     * the notes and the warnings are text.
     *
     * @param array<string, string> $rows
     * @param list<string>          $notes
     * @param list<string>          $warnings
     */
    public function banner(string $version, bool $verbose, array $rows, array $notes = [], array $warnings = []): string
    {
        if (!$this->visuals) {
            return '';
        }

        $lines = [
            $this->markup->style('PHPRegex', ConsoleStyle::AccentBold).' '.$this->markup->style($version, ConsoleStyle::Warning).($verbose ? ' by Younes ENNAJI' : ''),
            '',
        ];

        $width = [] === $rows ? 0 : max(array_map(strlen(...), array_keys($rows)));
        foreach ($rows as $label => $value) {
            $lines[] = $this->markup->style(str_pad($label, $width), ConsoleStyle::PlainBold).' : '.$value;
        }
        foreach ($notes as $note) {
            $lines[] = $this->markup->style('Note: '.$this->markup->escape(ReportSpelling::displayField($note)), ConsoleStyle::Muted);
        }
        foreach ($warnings as $warning) {
            $lines[] = $this->markup->style('Warning: '.$this->markup->escape(ReportSpelling::displayField($warning)), ConsoleStyle::Warning);
        }

        return implode("\n", $lines)."\n\n";
    }

    /**
     * The value of a banner's Target row: the PHP, the PCRE2 release and
     * the locale judged, where they came from, then the later versions of
     * a range ("; also PHP 8.4, 8.5").
     */
    public function target(ProjectTarget $target): string
    {
        $locale = $target->target()->locale;
        $later = array_map(
            fn (PcreTarget $point): string => $this->value(ProjectTarget::phpLabel($point->phpVersionId)),
            \array_slice($target->range(), 1),
        );

        return 'PHP '.$this->value($target->php())
            .', PCRE2 '.$this->value($target->target()->pcreVersion)
            .('C' === $locale ? '' : ', locale '.$this->value($locale))
            .' ('.$this->markup->escape($target->origins()).')'
            .([] === $later ? '' : '; also PHP '.implode(', ', $later));
    }

    /**
     * A banner value: the text in the value colour.
     */
    public function value(string $text): string
    {
        return $this->markup->style($this->markup->escape($text), ConsoleStyle::Warning);
    }

    /**
     * The heading of a step, "[1/2] Pattern", after a blank line unless it
     * is the first.
     */
    public function step(int $step, int $total, string $title): string
    {
        if (!$this->visuals) {
            return '';
        }

        return (1 === $step ? '' : "\n").self::STEP_INDENT.$this->markup->style('['.$step.'/'.$total.'] '.$title, ConsoleStyle::Muted)."\n";
    }

    /**
     * A pattern as the step shows it, behind an arrow, with its label when
     * the step shows more than one. The display is given marked up: the
     * pattern highlighted, or spelled out.
     */
    public function pattern(string $display, ?string $label = null): string
    {
        if (!$this->visuals) {
            return '';
        }

        $prefix = null === $label ? '' : $this->markup->style($label, ConsoleStyle::PlainBold).' ';

        return self::LINE_INDENT.$prefix.$this->markup->style(self::ARROW, ConsoleStyle::AccentBold).' '.$display."\n";
    }

    /**
     * The verdict of a step: its badge, and the sentence in the badge's
     * colour.
     */
    public function verdict(ConsoleBadge $badge, string $sentence): string
    {
        $style = match ($badge) {
            ConsoleBadge::Fail => ConsoleStyle::ErrorBold,
            ConsoleBadge::Warn, ConsoleBadge::PassWithWarnings => ConsoleStyle::WarningBold,
            default => ConsoleStyle::SuccessBold,
        };

        return $this->indent().$this->markup->badge($badge).' '.$this->markup->style($this->markup->escape($sentence), $style)."\n";
    }

    /**
     * Rows of a step, "Label : value", their labels padded to the longest.
     * A label may come more than once; the values are given marked up.
     *
     * @param list<array{string, string}> $rows
     */
    public function rows(array $rows): string
    {
        if ([] === $rows) {
            return '';
        }

        $width = max(array_map(static fn (array $row): int => \strlen($row[0]), $rows));
        $text = '';
        foreach ($rows as [$label, $value]) {
            $text .= $this->indent().$this->markup->style(str_pad($label, $width), ConsoleStyle::PlainBold).' : '.$value."\n";
        }

        return $text;
    }

    /**
     * Text of a step, each line indented, as it is given: escape() what
     * came from outside first.
     */
    public function text(string $text): string
    {
        $text = rtrim($text, "\n");
        if ('' === $text) {
            return '';
        }

        $indent = $this->indent();

        return implode("\n", array_map(static fn (string $line): string => '' === $line ? '' : $indent.$line, explode("\n", $text)))."\n";
    }

    /**
     * The line that closes a run with how long it took.
     */
    public function time(float $milliseconds): string
    {
        if (!$this->visuals) {
            return '';
        }

        return "\n".self::STEP_INDENT.$this->markup->style('Time:', ConsoleStyle::PlainBold).' '.$this->markup->style(round($milliseconds, 2).' ms', ConsoleStyle::Warning)."\n";
    }

    private function indent(): string
    {
        return $this->visuals ? self::LINE_INDENT : '';
    }
}
