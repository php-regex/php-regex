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

use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Redos\InputGenerator;
use PHPRegex\Redos\NoRepetitions;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Toolkit\Regex;

/**
 * The subject `regex redos` runs the patterns on: the input the command
 * line gives, the file it names, or one generated from the pattern, repeated
 * between the prefix and the suffix.
 *
 * @internal
 */
final class RedosInput
{
    /**
     * How much of the subject the report shows unless asked for all of it.
     */
    public const PREVIEW_LIMIT = 120;

    /**
     * The pumps of a witness the generated input holds: enough for an
     * exponential attempt to reach any backtrack limit, and for a
     * polynomial one to take time without a long subject.
     */
    private const EXPONENTIAL_PUMPS = 32;

    private const POLYNOMIAL_PUMPS = 1000;

    /**
     * The most a generated input may weigh, 64 KiB: a witness that costs
     * from 500,001 or 5,000,000 bytes on is told by its attack, neither
     * printed nor run, for the search may cost its price at each of as many
     * starts.
     */
    private const MAX_GENERATED_LENGTH = 64 * 1024;

    /**
     * The most the input repeated may weigh, 8 MiB: printed with
     * --show-input, a subject of bytes PHP escapes as \xHH takes four times
     * its size once escaped, and the console copies that line as it lays it
     * out. At 8 MiB the run peaks at about 115 MiB (PHP 8.1 to 8.5, 32- and
     * 64-bit), within PHP's default memory_limit of 128M, which a subject of
     * 16 MiB goes past.
     */
    private const MAX_REPEATED_LENGTH = 8 * 1024 * 1024;

    private const UNAVAILABLE = 'Auto input unavailable; using default.';

    /**
     * @param string  $value   the input before it is repeated
     * @param string  $source  "user", "file", "auto" or "default"
     * @param ?string $note    what the input does not show: that the default one stands for the
     *                         attack of the pattern, and why, or that the JIT does not pay for the
     *                         one built; null when it shows the attack, or was given
     * @param string  $subject the input repeated, between the prefix and the suffix
     */
    public function __construct(
        public readonly string $value,
        public readonly string $source,
        public readonly ?string $note,
        public readonly string $subject,
    ) {}

    /**
     * The subject of the command line, or the message saying its input
     * file cannot be read or its count repeats the input past the limit,
     * before the subject is built.
     *
     * @param bool $underJit whether PCRE2's JIT runs the pattern
     */
    public static function from(RedosArguments $arguments, Regex $regex, bool $underJit = false): self|string
    {
        $value = $arguments->input;
        $length = null;
        $source = 'user';
        $note = null;
        if (null !== $arguments->inputFile) {
            $read = self::readFile($arguments->inputFile);
            if (null === $read) {
                return 'Input file not readable: '.$arguments->inputFile;
            }
            [$value, $length] = $read;
            $source = 'file';
        }

        if (null === $value) {
            [$value, $source, $note] = self::generate($regex, $arguments->pattern, $underJit);
        }

        $refusal = self::refuseRepeat($length ?? \strlen($value), $arguments->repeat);
        if (null !== $refusal) {
            return $refusal;
        }

        return new self($value, $source, $note, $arguments->prefix.str_repeat($value, $arguments->repeat).$arguments->suffix);
    }

    /**
     * The input file and its length, or null when it cannot be read. It is
     * read to one byte past the most the input repeated may weigh, which no
     * count takes: a longer file is refused without being read whole, with
     * the length the file system gives it. bin/redos-bench reads it too.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function readFile(string $file): ?array
    {
        // Whatever can be read but a directory: a pipe too, as /dev/stdin
        // or the <(...) of a shell.
        // A descriptor is read as such, never checked by its path: a
        // thread-safe PHP resolves the path to "pipe:[…]" before it checks.
        $descriptor = self::descriptor($file);
        $readable = null !== $descriptor || (!is_dir($file) && is_readable($file));
        $content = $readable ? @file_get_contents($descriptor ?? $file, false, null, 0, self::MAX_REPEATED_LENGTH + 1) : false;
        if (false === $content) {
            return null;
        }

        $length = \strlen($content);

        return [$content, $length > self::MAX_REPEATED_LENGTH ? max($length, (int) @filesize($file)) : $length];
    }

    /**
     * The message refusing a count that repeats an input of $length bytes
     * past the limit, or null when the input repeated fits: bin/redos-bench
     * asks it too.
     */
    public static function refuseRepeat(int $length, int $repeat): ?string
    {
        $largest = 0 === $length ? \PHP_INT_MAX : intdiv(self::MAX_REPEATED_LENGTH, $length);
        if ($repeat <= $largest) {
            return null;
        }

        return \sprintf("--repeat %d repeats the %d-byte input past 8 MiB (%d bytes), the most it may weigh: printed with --show-input, an 8 MiB subject of bytes to escape takes up to about 115 MiB, which must fit in PHP's default memory_limit of 128M. The largest count for this input is %d.", $repeat, $length, self::MAX_REPEATED_LENGTH, $largest);
    }

    /**
     * The subject escaped for display, cut after $limit bytes.
     */
    public function preview(?int $limit = self::PREVIEW_LIMIT): string
    {
        $escaped = DisplayEscaper::escapeText($this->subject);
        if (null !== $limit && \strlen($escaped) > $limit) {
            return substr($escaped, 0, $limit).'...';
        }

        return $escaped;
    }

    /**
     * The input built for an analysis: its witness when the verdict is
     * proven, which holds the literals every match needs that PCRE2 looks
     * for before it backtracks, else one that makes its culprit backtrack;
     * null when it has neither, when no number of pumps is known to cost
     * without the JIT, or when those weigh more than the most a generated
     * input may. A long pump is repeated as many times as fit, if fewer than
     * one of a few bytes.
     */
    public static function forAnalysis(RedosAnalysis $analysis, string $flags): ?string
    {
        $witness = $analysis->witness;
        if (null !== $witness) {
            if (null === $witness->minRepetitions) {
                return null;
            }

            $least = max(1, $witness->minRepetitions);
            $fitting = intdiv(self::MAX_GENERATED_LENGTH - \strlen($witness->prefix.$witness->suffix), \strlen($witness->pump));

            return $fitting < $least ? null : $witness->build(max($least, min($fitting, RedosComplexity::Exponential === $analysis->complexity ? self::EXPONENTIAL_PUMPS : self::POLYNOMIAL_PUMPS)));
        }

        if (null === $analysis->culpritNode) {
            return null;
        }

        $generated = (new InputGenerator())->generate($analysis->culpritNode, $flags, $analysis->severity);

        return '' === $generated ? null : $generated;
    }

    /**
     * The stream of a path that names a descriptor of this process, null
     * for any other path. On Linux /dev/stdin and /dev/fd/N link to
     * /proc/self/fd/N, which links to "pipe:[…]" behind a pipe: PHP
     * resolves the links before it opens a path, and no path opens that
     * name. The descriptor itself still reads.
     */
    private static function descriptor(string $file): ?string
    {
        if ('/dev/stdin' === $file) {
            return 'php://fd/0';
        }

        foreach (['/dev/fd/', '/proc/self/fd/'] as $directory) {
            $number = str_starts_with($file, $directory) ? substr($file, \strlen($directory)) : '';
            if ('' !== $number && Ascii::isDigit($number)) {
                return 'php://fd/'.$number;
            }
        }

        return null;
    }

    /**
     * An input built for the pattern, or the default one when there is none,
     * or none short enough to run: the note then says how long one is, that
     * PHP's default limits stop the attack on every length, or that none is
     * known. The JIT tries an attack without the last character a match
     * needs on a text longer than any run here, or runs out of its stack
     * there: an input that costs without it is kept, and the note says what
     * is known of it under the JIT.
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private static function generate(Regex $regex, string $pattern, bool $underJit): array
    {
        try {
            $analysis = $regex->redos($pattern);
            $generated = self::forAnalysis($analysis, DelimitedPattern::fromDelimited($pattern, $regex->target())->flags);
            $witness = $analysis->witness;
            if (null === $witness) {
                return null === $generated ? ['a!', 'default', self::UNAVAILABLE] : [$generated, 'auto', null];
            }

            $least = $underJit ? $witness->minRepetitionsUnderJit : $witness->minRepetitions;
            $length = \strlen($witness->prefix.$witness->suffix) + max(1, $least ?? (int) $witness->minRepetitions) * \strlen($witness->pump);
            if (null === $generated) {
                // What is known may hold of the interpreter alone.
                $alone = $underJit && $witness->noRepetitions !== $witness->noRepetitionsUnderJit ? ' without the JIT' : '';

                return ['a!', 'default', match ($witness->noRepetitions) {
                    null => \sprintf('The attack needs an input of %d bytes%s, too long to run here; using default.', $length, $alone),
                    NoRepetitions::StoppedByLimits => \sprintf('PHP\'s default limits stop the attack%s on every length; using default.', $alone),
                    default => 'No input is known to show the attack without the JIT; using default.',
                }];
            }

            // The first repetitions cost: a JIT that was not asked says nothing.
            if (null !== $least || (0 === $witness->minRepetitions && NoRepetitions::NotAsked === $witness->noRepetitionsUnderJit)) {
                return [$generated, 'auto', \strlen($generated) < $length ? \sprintf('The JIT tries this attack from %d bytes on: --jit 0 shows what this input costs without it.', $length) : null];
            }

            return [$generated, 'auto', match ($witness->noRepetitionsUnderJit) {
                NoRepetitions::StoppedByLimits => 'PHP\'s default limits stop the attack under the JIT on every length',
                NoRepetitions::NotKnown => 'From which length the attack costs under the JIT is not known',
                default => 'The JIT was not asked from which length the attack costs',
            }.': --jit 0 shows what this input costs without it.'];
        } catch (\Throwable) {
            // Fall back to default input.
        }

        return ['a!', 'default', self::UNAVAILABLE];
    }
}
