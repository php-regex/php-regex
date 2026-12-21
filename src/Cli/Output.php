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

namespace PHPRegex\Cli;

/**
 * @internal
 */
final class Output
{
    public const RESET = "\033[0m";
    public const RED = "\033[31m";
    public const GREEN = "\033[32m";
    public const YELLOW = "\033[33m";
    public const BLUE = "\033[34m";
    public const MAGENTA = "\033[35m";
    public const CYAN = "\033[36m";
    public const WHITE = "\033[37m";
    public const GRAY = "\033[90m";
    public const BLACK = "\033[30m";
    public const BOLD = "\033[1m";
    public const BG_RED = "\033[41m";
    public const BG_GREEN = "\033[42m";
    public const BG_YELLOW = "\033[43m";
    public const BG_BLUE = "\033[44m";
    public const BG_CYAN = "\033[46m";
    public const BG_GRAY = "\033[100m";

    private const PROGRESS_BAR_WIDTH = 28;

    /**
     * Without a terminal, the seconds between two lines of progress.
     */
    private const PLAIN_PROGRESS_INTERVAL = 30;

    /**
     * Null while the total is not known.
     */
    private ?int $progressTotal = 0;

    private int $progressCurrent = 0;

    private bool $progressActive = false;

    private float $progressStartedAt = 0.0;

    private ?string $progressLabel = null;

    /**
     * A passing note shown in the label's place until the next advance.
     */
    private ?string $progressNote = null;

    /**
     * The name standing on the line above the bar, once drawn.
     */
    private ?string $progressLabelDrawn = null;

    /**
     * The width of the line last drawn, which the next one overwrites.
     */
    private int $progressLineWidth = 0;

    /**
     * Whether the progress runs without a terminal: no bar is drawn, a
     * plain line is written every PLAIN_PROGRESS_INTERVAL seconds.
     */
    private bool $progressPlain = false;

    private float $plainProgressWrittenAt = 0.0;

    private bool $documentWritten = false;

    private ?bool $errorAnsi = null;

    private bool $silent = false;

    /**
     * @param resource|null            $errorStream where writeError() and the progress write; STDERR by default
     * @param (\Closure(): float)|null $clock       the time in seconds, microtime(true) by default
     */
    public function __construct(
        private bool $ansi,
        private bool $quiet,
        private readonly string $progressBarFull = '#',
        private readonly string $progressBarEmpty = '-',
        private $errorStream = null,
        private readonly ?\Closure $clock = null,
    ) {}

    public function isAnsi(): bool
    {
        return $this->ansi;
    }

    public function setAnsi(bool $ansi): void
    {
        $this->ansi = $ansi;
    }

    /**
     * Whether the error stream takes colour: set apart from the standard
     * output's, a terminal beside a redirected file; unset, as the
     * standard output.
     */
    public function isErrorAnsi(): bool
    {
        return $this->errorAnsi ?? $this->ansi;
    }

    public function setErrorAnsi(bool $ansi): void
    {
        $this->errorAnsi = $ansi;
    }

    public function isQuiet(): bool
    {
        return $this->quiet;
    }

    public function setQuiet(bool $quiet): void
    {
        $this->quiet = $quiet;
    }

    /**
     * Silence everything, the documents and the errors included, as
     * Symfony's --silent does: the exit code alone says how the run went.
     * A silent output is quiet too.
     */
    public function setSilent(bool $silent): void
    {
        $this->silent = $silent;
        if ($silent) {
            $this->quiet = true;
        }
    }

    public function write(string $text): void
    {
        if (!$this->quiet) {
            echo $text;
        }
    }

    /**
     * Write a document a program reads, a JSON report: quiet mode silences
     * the status lines around it, never the document itself; --silent
     * silences it too.
     */
    public function writeDocument(string $text): void
    {
        $this->documentWritten = true;
        if (!$this->silent) {
            echo $text;
        }
    }

    /**
     * A document written where no output buffer stands in front of the
     * reader: the shutdown handler of a run that died of exhaustion
     * reaches here, where the buffering layer may be the part that had no
     * memory left, and an echo into it leaves the document unprinted.
     *
     * @internal
     */
    public function writeDocumentPastBuffers(string $text): void
    {
        $this->documentWritten = true;
        if ($this->silent) {
            return;
        }
        if (\defined('STDOUT') && \is_resource(\STDOUT)) {
            \fwrite(\STDOUT, $text);

            return;
        }

        echo $text;
    }

    /**
     * Whether a document was written: a run prints one at most.
     */
    public function hasWrittenDocument(): bool
    {
        return $this->documentWritten;
    }

    /**
     * Write to the error stream, which stays apart from a report on stdout.
     * Quiet mode silences stdout only: an error still reaches the user;
     * --silent silences it too. On an error stream that takes no colour, a
     * text coloured for the standard output loses its colours.
     */
    public function writeError(string $text): void
    {
        $stream = $this->errorStream();
        if (\is_resource($stream) && !$this->silent) {
            fwrite($stream, $this->isErrorAnsi() ? $text : self::withoutColours($text));
        }
    }

    public function color(string $text, string $color): string
    {
        return $this->ansi ? $color.$text.self::RESET : $text;
    }

    /**
     * An error line for the error stream, coloured as that stream takes
     * colour.
     */
    public function errorText(string $text): string
    {
        return $this->isErrorAnsi() ? self::RED.$text.self::RESET : $text;
    }

    /**
     * A warning line for the error stream, coloured as that stream takes
     * colour.
     */
    public function warningText(string $text): string
    {
        return $this->isErrorAnsi() ? self::YELLOW.$text.self::RESET : $text;
    }

    /**
     * A status line for the error stream, where the progress is drawn,
     * dimmed as that stream takes colour.
     */
    public function statusText(string $text): string
    {
        return $this->isErrorAnsi() ? self::GRAY.$text.self::RESET : $text;
    }

    public function success(string $text): string
    {
        return $this->color($text, self::GREEN);
    }

    public function error(string $text): string
    {
        return $this->color($text, self::RED);
    }

    public function warning(string $text): string
    {
        return $this->color($text, self::YELLOW);
    }

    public function info(string $text): string
    {
        return $this->color($text, self::BLUE);
    }

    public function bold(string $text): string
    {
        return $this->color($text, self::BOLD);
    }

    public function dim(string $text): string
    {
        return $this->color($text, self::GRAY);
    }

    public function badge(string $text, string $fg, string $bg): string
    {
        if (!$this->ansi) {
            return \sprintf('%-4s', $text);
        }

        return $this->color(' '.$text.' ', $bg.$fg.self::BOLD);
    }

    /**
     * Starts a progress line, drawn on the error stream; a null total is
     * not known yet: the line counts what was found, with no bar. Started
     * while another is drawn, it takes that line over.
     */
    public function progressStart(?int $total): void
    {
        if ($this->shouldSkipProgress($total)) {
            return;
        }

        $this->initializeProgress($total);
    }

    /**
     * Names what the bar counts, on the line above it, from its next frame
     * on until the progress finishes.
     */
    public function progressLabel(string $label): void
    {
        $this->progressLabel = $label;
    }

    public function progressAdvance(int $step = 1): void
    {
        if (!$this->progressActive && !$this->progressPlain) {
            return;
        }

        $this->progressCurrent += $step;
        if (null !== $this->progressTotal) {
            $this->progressCurrent = min($this->progressTotal, $this->progressCurrent);
        }
        $this->progressNote = null;
        $this->showProgress();
    }

    /**
     * A note on what the progress waits on: on a terminal it stands on the
     * line above the bar until the next advance, in a log on a line of its
     * own.
     */
    public function progressNote(string $note): void
    {
        if ($this->progressPlain) {
            $this->writeProgress('   '.$note."\n");
        } elseif ($this->progressActive) {
            $this->progressNote = $note;
            $this->renderProgress();
        }
    }

    /**
     * Redraws the time spent, the count unchanged.
     */
    public function progressTick(): void
    {
        $this->showProgress();
    }

    public function progressFinish(): void
    {
        if ($this->progressActive) {
            if (null !== $this->progressTotal) {
                $this->progressCurrent = $this->progressTotal;
            }
            $this->renderProgress(true);
            $this->progressActive = false;
        }

        $this->progressPlain = false;
        $this->progressNote = null;
        $this->progressLabel = null;
        $this->progressLabelDrawn = null;
    }

    /**
     * Ends the line where the progress stopped, the work not done: what is
     * written next starts a line of its own.
     */
    public function progressAbandon(): void
    {
        if ($this->progressActive) {
            $this->writeProgress("\n");
            $this->progressActive = false;
        }

        $this->progressPlain = false;
        $this->progressNote = null;
        $this->progressLabel = null;
        $this->progressLabelDrawn = null;
    }

    /**
     * The text without its colour sequences, an escape, "[", digits and
     * semicolons, then "m", read without the engine: an error reaches its
     * stream even where PCRE cannot run.
     */
    private static function withoutColours(string $text): string
    {
        $plain = '';
        $offset = 0;
        while (false !== $escape = strpos($text, "\e[", $offset)) {
            $end = $escape + 2 + strspn($text, '0123456789;', $escape + 2);
            if ('m' !== ($text[$end] ?? '')) {
                $plain .= substr($text, $offset, $escape + 1 - $offset);
                $offset = $escape + 1;

                continue;
            }
            $plain .= substr($text, $offset, $escape - $offset);
            $offset = $end + 1;
        }

        return $plain.substr($text, $offset);
    }

    private function shouldSkipProgress(?int $total): bool
    {
        return (null !== $total && $total <= 0) || $this->quiet;
    }

    private function initializeProgress(?int $total): void
    {
        if (!$this->progressActive) {
            $this->progressLineWidth = 0;
        }

        $this->progressTotal = $total;
        $this->progressCurrent = 0;
        // The bar is redrawn in place where the error stream it is written
        // to takes colour, a terminal: a file gets plain lines.
        $this->progressActive = $this->isErrorAnsi();
        $this->progressPlain = !$this->progressActive;
        $this->progressNote = null;
        $this->progressStartedAt = $this->now();
        $this->plainProgressWrittenAt = $this->progressStartedAt;

        if ($this->progressActive) {
            $this->renderProgress();
        }
    }

    private function showProgress(): void
    {
        if ($this->progressActive) {
            $this->renderProgress();
        } elseif ($this->progressPlain) {
            $this->writePlainProgress();
        }
    }

    /**
     * Without a terminal, a CI log for one, a line every
     * PLAIN_PROGRESS_INTERVAL seconds says where the step stands, so that a
     * long one does not read as stuck.
     */
    private function writePlainProgress(): void
    {
        $now = $this->now();
        if ($now - $this->plainProgressWrittenAt < self::PLAIN_PROGRESS_INTERVAL) {
            return;
        }

        $this->plainProgressWrittenAt = $now;
        $elapsed = $this->formatElapsed((int) ($now - $this->progressStartedAt));
        $count = null === $this->progressTotal
            ? $this->progressCurrent.' found'
            : \sprintf('%d/%d (%d%%)', min($this->progressCurrent, $this->progressTotal), $this->progressTotal, $this->calculateProgressPercent($this->progressTotal));

        $this->writeProgress('   '.(null === $this->progressLabel ? '' : $this->progressLabel.': ').$count.' '.$elapsed."\n");
    }

    private function now(): float
    {
        return null === $this->clock ? microtime(true) : ($this->clock)();
    }

    private function renderProgress(bool $finish = false): void
    {
        $elapsed = $this->formatElapsed((int) ($this->now() - $this->progressStartedAt));

        if (null === $this->progressTotal) {
            $line = \sprintf(' %s %8s', str_pad($this->progressCurrent.' found', 15, ' ', \STR_PAD_LEFT), $elapsed);
        } else {
            $line = \sprintf(' %s [%s] %3d%% %8s', $this->formatProgressStatus($this->progressTotal), $this->buildProgressBar($this->progressTotal), $this->calculateProgressPercent($this->progressTotal), $elapsed);
        }

        // The name stands on a line of its own above the bar, so that the
        // bar starts where an unnamed step's does. A new name erases the
        // bar's line, goes up to erase the last name's, and draws both.
        $head = '';
        $label = $this->progressNote ?? $this->progressLabel;
        if ($label !== $this->progressLabelDrawn) {
            $head = null === $this->progressLabelDrawn ? "\r\033[2K" : "\r\033[2K\033[1A\r\033[2K";
            if (null !== $label) {
                $head .= '   '.$label."\n";
            }
            $this->progressLabelDrawn = $label;
            $this->progressLineWidth = 0;
        }

        // A shorter line than the one it replaces clears what is left of it.
        $width = mb_strlen($line);
        $line .= str_repeat(' ', max(0, $this->progressLineWidth - $width));
        $this->progressLineWidth = $width;

        $this->writeProgress($head."\r".$line.($finish ? "\n\n" : ''));
    }

    private function buildProgressBar(int $total): string
    {
        $total = max(1, $total);
        $current = min($this->progressCurrent, $total);
        $filled = (int) floor(($current / $total) * self::PROGRESS_BAR_WIDTH);

        return str_repeat($this->progressBarFull, $filled)
            .str_repeat($this->progressBarEmpty, self::PROGRESS_BAR_WIDTH - $filled);
    }

    private function calculateProgressPercent(int $total): int
    {
        $total = max(1, $total);
        $current = min($this->progressCurrent, $total);

        return (int) round(($current / $total) * 100);
    }

    private function formatProgressStatus(int $total): string
    {
        $total = max(1, $total);
        $current = min($this->progressCurrent, $total);

        return str_pad($current.'/'.$total, 15, ' ', \STR_PAD_LEFT);
    }

    /**
     * The progress shares the error stream with the status lines: stdout
     * keeps the report alone.
     */
    private function writeProgress(string $text): void
    {
        $stream = $this->errorStream();
        if (\is_resource($stream)) {
            fwrite($stream, $text);
            fflush($stream);
        }
    }

    /**
     * @return resource|null
     */
    private function errorStream()
    {
        return $this->errorStream ?? (\defined('STDERR') ? \STDERR : null);
    }

    private function formatElapsed(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return \sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
        }

        return \sprintf('%02d:%02d', $minutes, $secs);
    }
}
