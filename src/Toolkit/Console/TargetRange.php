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

namespace PHPRegex\Toolkit\Console;

use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Linter\Formatter\ConsoleMarkup;
use PHPRegex\Linter\Formatter\ConsoleStyle;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Linter\RangeFindings;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;

/**
 * The PHP versions a command that reads one pattern judges it for, as the
 * command line or the application's configuration names them: the floor,
 * whose facade computes the command's own output, and each later version
 * of a range, at which the pattern is validated as lint and the language
 * server validate it. The parsers of the later versions are built once and
 * serve every judgement of the run.
 *
 * @internal
 *
 * @phpstan-import-type RangePoint from RangePoints
 * @phpstan-import-type RegexOptionsArray from Regex
 */
final class TargetRange
{
    /**
     * @param ProjectTarget     $target the target resolved, with where it came from
     * @param Regex             $regex  the facade of the floor
     * @param list<RegexParser> $later  a parser for each version after the floor, sharing the floor's cache
     */
    public function __construct(
        public readonly ProjectTarget $target,
        public readonly Regex $regex,
        private readonly array $later,
    ) {}

    /**
     * The target of an application, read as regex:lint reads it: the
     * versions its configuration names, else its composer.json, else the
     * running PHP. The facade takes the application's own options (the
     * limits, the cache) beside the target's.
     *
     * @param array<string, string|int|null> $php          source name => PHP version or range
     * @param array<string, string|null>     $pcre         source name => PCRE2 release
     * @param array<string, string>          $env          the environment, for COMPOSER
     * @param array<string, string|null>     $locale       source name => LC_CTYPE locale
     * @param RegexOptionsArray              $regexOptions the application's options, but the target
     *
     * @throws InvalidRegexOptionException when a source names no version, or an option holds a value the facade refuses
     * @throws UnsupportedTargetException  when the PHP to judge for ships PCRE1, or the range allows none the library judges
     */
    public static function forProject(array $php, array $pcre, ?string $projectDir, array $env, array $locale, array $regexOptions): self
    {
        $target = ProjectTarget::fromSources($php, $pcre, $projectDir, $env, $locale);
        $regex = Regex::create($regexOptions + $target->regexOptions());

        return new self($target, $regex, $target->rangeParsers($regex->parser()));
    }

    /**
     * What the later versions of the range say of a pattern the floor
     * accepts, as the error output shows it: an error line for the lowest
     * that refuses it, which fails the run, else a warning line for the
     * lowest that reads it into another tree or gives it another meaning.
     *
     * @param string $about what names the pattern when the command reads more than one, "Pattern 1: "
     *
     * @return array{refused: bool, errors: string, notices: string}
     */
    public function report(string $pattern, ConsoleMarkup $markup, string $about = ''): array
    {
        $findings = $this->findings($pattern);
        if (null !== $findings['refusal']) {
            return ['refused' => true, 'errors' => $markup->style($markup->escape('Error: '.$about.ReportSpelling::displayField($findings['refusal'])), ConsoleStyle::Error)."\n", 'notices' => ''];
        }

        if (null !== $findings['warning']) {
            return ['refused' => false, 'errors' => '', 'notices' => $markup->style($markup->escape('Warning: '.$about.ReportSpelling::displayField($findings['warning'])), ConsoleStyle::Warning)."\n"];
        }

        return ['refused' => false, 'errors' => '', 'notices' => ''];
    }

    /**
     * The verdict of each version on the pattern, the floor first: the
     * "range" list of a JSON document.
     *
     * @return non-empty-list<RangePoint>
     */
    public function points(string $pattern): array
    {
        return RangePoints::of($this->regex->parser(), $this->later, $pattern);
    }

    /**
     * Whether a later version of the range refuses a pattern the floor
     * accepts, as the points say it: the floor's refusal is the command's
     * own verdict.
     *
     * @param non-empty-list<RangePoint> $points
     */
    public static function refusedLater(array $points): bool
    {
        if (!$points[0]['is_valid']) {
            return false;
        }

        foreach ($points as $point) {
            if (!$point['is_valid']) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the later versions of the range say of a pattern the floor
     * accepts, in the words of lint and the language server: the refusal
     * of the lowest that refuses it, else the lowest that reads it into
     * another tree, else the first change of meaning that keeps the tree.
     * Nothing for a pattern the floor refuses: the command's own output
     * says so.
     *
     * @return array{refusal: string|null, warning: string|null}
     */
    public function findings(string $pattern): array
    {
        // A pattern the floor accepts comes with the tree it read.
        $ast = [] === $this->later ? null : $this->regex->parser()->validate($pattern)->ast;
        if (null === $ast) {
            return ['refusal' => null, 'warning' => null];
        }

        return RangeFindings::of($this->regex->parser(), $this->later, $pattern, $ast, true)->wording();
    }
}
