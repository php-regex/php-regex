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

namespace PHPRegex\PHPStan;

use PHPRegex\Automata\TrivialMatch;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Linter\RedosFinding;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Optimizer\RedosRepair;
use PHPRegex\Parser\Analysis\GroupNumbering;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Redos\RedosAnalysis;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The errors the extension reports, worded once: their message, tip,
 * identifier and line. PHPStan baselines hold the messages as written: a
 * ReDoS headline stays word for word for all of 2.x, a lint message may be
 * reworded in a minor release, and what a tip says may grow. A lint message
 * that names the offset of its finding is reported without it, the tip
 * saying it instead: an edit earlier in the pattern leaves the messages of
 * the findings after it as they were, save one that names a group by where
 * it starts, as a group whose number or name another group shares.
 *
 * @internal
 *
 * @phpstan-import-type GroupReference from ReplacementReferences
 */
final class ErrorFactory
{
    private const DOC_LINKS = [
        'catastrophic backtracking' => 'https://php-regex.com/reference/rules/catastrophic-backtracking/',
        'possessive quantifiers' => 'https://php-regex.com/tutorial/04-quantifiers/#6-a-note-on-possessive-quantifiers',
        'atomic groups' => 'https://php-regex.com/tutorial/08-performance-redos/#use-atomic-groups-',
    ];

    /**
     * A pattern the engine running PHPStan refuses, passed to a parameter
     * marked as a regex: PHPStan core reports the same in a preg_*() call.
     */
    public static function invalid(string $refusal, int $lineNumber): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            'Regex pattern is invalid: %s%s',
            $refusal,
            str_ends_with($refusal, '.') ? '' : '.',
        ))
            ->line($lineNumber)
            ->identifier(RegexPatternArgumentRule::IDENTIFIER_INVALID)
            ->build();
    }

    /**
     * A pattern a version judged refuses, with the first line of the
     * refusal and the validation's hint as tip.
     *
     * @param string $label "PHP 8.2 with PCRE2 10.40", the version that refuses the pattern
     */
    public static function invalidForTarget(string $label, string $error, ?string $hint, int $lineNumber): IdentifierRuleError
    {
        $reason = explode("\n", $error)[0];
        $builder = RuleErrorBuilder::message(\sprintf(
            'Regex pattern is invalid for %s: %s%s',
            $label,
            $reason,
            str_ends_with($reason, '.') ? '' : '.',
        ))
            ->line($lineNumber)
            ->identifier(RegexPatternRule::IDENTIFIER_INVALID_FOR_TARGET);
        if (null !== $hint && '' !== $hint) {
            $builder = $builder->tip($hint);
        }

        return $builder->build();
    }

    /**
     * A ReDoS risk at or above the threshold. The message holds the verdict
     * class and the pattern only, frozen for 2.x so that a verdict fix
     * never breaks a baseline; the tip holds the verdict, the attack, the
     * proven repair and the recommendations.
     *
     * @param RedosRepair|null $repair the first rewrite the repairer offers, if any
     */
    public static function redos(string $pattern, RedosAnalysis $analysis, ?RedosRepair $repair, int $lineNumber): IdentifierRuleError
    {
        return RuleErrorBuilder::message(RedosFinding::headline($pattern, $analysis))
            ->line($lineNumber)
            ->tip(self::redosTip($analysis, $repair))
            ->identifier(RegexPatternRule::IDENTIFIER_REDOS)
            ->build();
    }

    /**
     * One attempt proven linear, the search retrying it is not: its own
     * message, frozen like the three others, and identifier.
     *
     * @param string      $message what the search cost means, as the lint issue says it
     * @param string|null $hint    the attack, as the lint issue says it
     */
    public static function searchCost(string $pattern, string $message, ?string $hint, int $lineNumber): IdentifierRuleError
    {
        return RuleErrorBuilder::message(RedosFinding::searchHeadline($pattern))
            ->line($lineNumber)
            ->tip(self::searchCostTip($message, $hint))
            ->identifier(RegexPatternRule::IDENTIFIER_REDOS_SEARCH)
            ->build();
    }

    /**
     * A pattern the optimizer can shorten: the tip shows the rewrite.
     */
    public static function optimization(string $pattern, string $optimized, int $lineNumber): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf('Regex pattern can be optimized: "%s"', self::displayPattern($pattern)))
            ->line($lineNumber)
            ->identifier(RegexPatternRule::IDENTIFIER_OPTIMIZATION)
            ->tip(\sprintf('Consider using: %s', DisplayEscaper::escape($optimized)))
            ->build();
    }

    /**
     * A lint issue, under its own identifier: where it is in the pattern,
     * its hint, then the link to the section of the rule reference that
     * explains it. A message that names the finding's own offset is
     * reported without it, as the rule wrote it in $messageWithoutOffset,
     * and the tip says the offset instead; two runs written alike stand
     * side by side, and the offset of the one places the other. The offset
     * a message gives of a group another group shares its number or name
     * with stays.
     */
    public static function lintIssue(string $issueId, string $message, ?string $hint, int $lineNumber, ?int $offset = null, ?string $messageWithoutOffset = null): IdentifierRuleError
    {
        $tipParts = [];
        if (null !== $offset && null !== $messageWithoutOffset) {
            $message = $messageWithoutOffset;
            $tipParts[] = \sprintf('At offset %d of the pattern.', $offset);
        }

        $builder = RuleErrorBuilder::message($message)
            ->line($lineNumber)
            ->identifier($issueId);
        if (null !== $hint && '' !== $hint) {
            $tipParts[] = $hint;
        }
        $docsUrl = RuleCatalog::docsUrl($issueId);
        if (null !== $docsUrl) {
            $tipParts[] = 'Read more: '.$docsUrl;
        }
        if ([] !== $tipParts) {
            $builder = $builder->tip(implode("\n", $tipParts));
        }

        return $builder->build();
    }

    /**
     * A preg_match() a string function answers alike, as the automata prove.
     *
     * @param string $subject the subject argument, as PHP code
     */
    public static function trivialMatch(string $pattern, TrivialMatch $match, string $subject, int $lineNumber): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            'preg_match() with %s is %s.',
            self::displayPattern($pattern),
            $match->phpExpression($subject),
        ))
            ->line($lineNumber)
            ->identifier(RegexPatternRule::IDENTIFIER_TRIVIAL_MATCH)
            ->tip('Both say yes for exactly the same subjects, as the automata prove, and the function needs no regex engine; preg_match() returns 1 or 0 where the function returns true or false.')
            ->build();
    }

    /**
     * The message and tip for a reference of a replacement to a group the
     * pattern does not have, null for a reference to one of its groups.
     *
     * @param GroupReference $reference
     *
     * @return array{string, string|null}|null
     */
    public static function undefinedReplacementGroup(array $reference, GroupNumbering $numbering, string $pattern, string $functionName): ?array
    {
        $name = $reference['name'];
        if (null !== $name) {
            $numbers = $numbering->getNamedGroupNumbers($name);

            return [
                \sprintf('Replacement text %s is not a group reference: %s() reads group numbers only and leaves it in the result as written.', $reference['raw'], $functionName),
                [] === $numbers
                    ? \sprintf('%s has no group named "%s" either; refer to a group by its number, as in ${1}.', self::displayPattern($pattern), $name)
                    : \sprintf('Write ${%d}, the number of the group "%s".', $numbers[0], $name),
            ];
        }

        $group = (int) $reference['group'];
        $count = $numbering->maxGroupNumber;
        if ($group <= $count) {
            return null;
        }

        $message = \sprintf(
            'Replacement reference %s names group %d, but %s has %s: %s() substitutes an empty string.',
            $reference['raw'],
            $group,
            self::displayPattern($pattern),
            match ($count) {
                0 => 'no capturing group',
                1 => '1 capturing group',
                default => $count.' capturing groups',
            },
            $functionName,
        );

        // "$10" is group 10: group 1 followed by a "0" is written "${1}0".
        if ($group >= 10 && intdiv($group, 10) <= $count && !str_starts_with($reference['raw'], '${')) {
            return [$message, \sprintf('Two digits are read after "%1$s": write ${%2$d}%3$d for group %2$d followed by "%3$d".', $reference['raw'][0], intdiv($group, 10), $group % 10)];
        }

        return [$message, null];
    }

    /**
     * The error of a message and tip undefinedReplacementGroup() gives.
     */
    public static function replacementGroup(string $message, ?string $tip, int $lineNumber): IdentifierRuleError
    {
        $builder = RuleErrorBuilder::message($message)
            ->line($lineNumber)
            ->identifier(RegexPatternRule::IDENTIFIER_REPLACEMENT_UNDEFINED_GROUP);
        if (null !== $tip) {
            $builder = $builder->tip($tip);
        }

        return $builder->build();
    }

    /**
     * A "@regex-target" marker whose constraint cannot be read, with the
     * reason it gives.
     */
    public static function unreadableMarker(TargetMarker $marker): IdentifierRuleError
    {
        return RuleErrorBuilder::message(self::markerText((string) $marker->error))
            ->line($marker->line)
            ->tip('Write the versions the code runs on as a Composer constraint after "php", "pcre", or both.')
            ->identifier(RegexPatternRule::IDENTIFIER_TARGET_INVALID)
            ->build();
    }

    /**
     * A "@regex-target" marker that keeps no version the project is judged
     * for.
     *
     * @param string $judged the versions judged, as a Composer constraint
     */
    public static function emptyMarker(TargetMarker $marker, string $judged): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf('The %s marker "%s" keeps no version the project is judged for (PHP %s): the patterns it covers are not judged.', $marker->marker, self::markerText($marker->text), $judged))
            ->line($marker->line)
            ->tip('Widen the marker to versions of the range, or remove the code it covers if it never runs there.')
            ->identifier(RegexPatternRule::IDENTIFIER_TARGET_EMPTY)
            ->build();
    }

    /**
     * The pattern as the console shows it, on one line with the characters
     * that move or hide text escaped in the pattern's own mode, cut after
     * its first 50 characters (bytes when the rendering is not valid UTF-8)
     * and followed by "..." when cut. The cut never splits a character, nor
     * an escape sequence such as "\x{202E}", "\xC2", "\p{L}", "\pL" or "\d": the
     * text stops before the sequence it would otherwise fall inside.
     */
    public static function displayPattern(string $pattern, int $length = RedosFinding::MAX_PATTERN_DISPLAY_LENGTH): string
    {
        return RedosFinding::displayPattern($pattern, $length);
    }

    /**
     * Text a marker comment holds, in display form: its controls spelled
     * out, and a "<" that would open a console tag (before a letter or "/")
     * written "\x3C"; a constraint operator such as "<9" stays readable.
     */
    private static function markerText(string $text): string
    {
        $escaped = DisplayEscaper::escapeText($text);

        return LibraryPcre::replace('~<(?=[A-Za-z/])~', '\\x3C', $escaped) ?? $escaped;
    }

    /**
     * What the search cost means and its attack, as the lint issue says
     * them, then the documentation link. A "<" is written "\x3C", as in the
     * per-attempt tip.
     */
    private static function searchCostTip(string $message, ?string $hint): string
    {
        return implode("\n", RedosFinding::searchDetails($message, $hint))."\n\nRead more about catastrophic backtracking: ".self::DOC_LINKS['catastrophic backtracking'];
    }

    /**
     * The verdict, the attack when there is a witness, the repair when it is
     * proven, the recommendations, a blank line, then the documentation
     * links.
     */
    private static function redosTip(RedosAnalysis $analysis, ?RedosRepair $repair): string
    {
        // A "<" would open console markup in PHPStan's table output: the
        // details write it "\x3C".
        $lines = RedosFinding::details($analysis, $repair);

        $recommendations = implode("\n", $analysis->recommendations);
        if ('' !== $recommendations) {
            $lines[] = $recommendations;
        }

        // Append links for relevant recommendations
        $additionalLinks = [];
        if (str_contains($recommendations, 'possessive')) {
            $additionalLinks[] = 'Read more about possessive quantifiers: '.self::DOC_LINKS['possessive quantifiers'];
        }
        if (str_contains($recommendations, 'atomic group')) {
            $additionalLinks[] = 'Read more about atomic groups: '.self::DOC_LINKS['atomic groups'];
        }

        // Always append catastrophic backtracking link for ReDoS
        $additionalLinks[] = 'Read more about catastrophic backtracking: '.self::DOC_LINKS['catastrophic backtracking'];

        return implode("\n", $lines)."\n\n".implode("\n", $additionalLinks);
    }
}
