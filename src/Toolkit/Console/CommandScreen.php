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

use PHPRegex\Linter\Formatter\CommandLayout;
use PHPRegex\Linter\Formatter\ConsoleBadge;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Validation\ValidationErrorCategory;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Toolkit\Regex;

/**
 * The parts of the screen explain, compare and transpile print alike: the
 * banner, the block of a pattern the command cannot read, and the words of
 * an option value it cannot use.
 *
 * @internal
 */
final class CommandScreen
{
    /**
     * The banner: the version, the PHP running, the target judged, then the
     * command's own rows; what resolving the target noticed under them.
     *
     * @param array<string, string> $rows the command's rows, their values marked up
     */
    public static function banner(ConsoleContext $console, CommandLayout $layout, TargetRange $range, array $rows = []): string
    {
        return $layout->banner(
            Regex::VERSION,
            $console->verbose,
            ['Runtime' => 'PHP '.$layout->value(\PHP_VERSION), 'Target' => $layout->target($range->target)] + $rows,
            $range->target->notices(),
        );
    }

    /**
     * What resolving the target noticed, for the error output of a run
     * whose standard output has no banner to say it.
     */
    public static function notices(TargetRange $range): string
    {
        $text = '';
        foreach ($range->target->notices() as $notice) {
            $text .= 'Note: '.ReportSpelling::displayField($notice)."\n";
        }

        return $text;
    }

    /**
     * A pattern the command cannot read: why, and where in the pattern.
     * A pattern past one of the library's limits is not called invalid:
     * PCRE may well compile it, the library did not analyze it.
     *
     * @param string|null $which "Pattern 1" when the command reads more than one pattern
     */
    public static function invalidPattern(CommandLayout $layout, Regex $regex, ValidationResult $validation, string $pattern, ?string $which = null): string
    {
        $message = PatternDisplay::message($regex, $validation->error ?? 'Invalid pattern.', $pattern);
        $sentence = ValidationErrorCategory::Limit === $validation->category
            ? ($which ?? 'Pattern').' not analyzed: '.$message
            : 'Invalid '.(null === $which ? 'pattern' : Ascii::lowerFirst($which)).': '.$message;

        // Spelled as lint spells them: a control or a hidden character of
        // the pattern never reaches the terminal raw, the caret stays under
        // the character at fault.
        $details = [];
        if (null !== $validation->caretSnippet && '' !== $validation->caretSnippet) {
            $details[] = ReportSpelling::displaySnippet($validation->caretSnippet, $pattern);
        }
        if (null !== $validation->hint && '' !== $validation->hint) {
            $details[] = 'Hint: '.ReportSpelling::displayFragment($validation->hint, $pattern);
        }

        return $layout->verdict(ConsoleBadge::Fail, $sentence).$layout->text($layout->markup()->escape(implode("\n", $details)));
    }

    /**
     * The words of an option value the command cannot use.
     */
    public static function invalidValue(string $option, string $value, string $choices): string
    {
        return \sprintf("Invalid value for --%s: '%s'. Use %s.", $option, $value, $choices);
    }

    /**
     * The values an option takes, as a sentence says them: "a, b or c".
     *
     * @param non-empty-list<string> $values
     */
    public static function choices(array $values): string
    {
        $last = array_pop($values);

        return [] === $values ? $last : implode(', ', $values).' or '.$last;
    }
}
