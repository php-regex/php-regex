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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\Support\CodePoints;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\SlippedRanges;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RangeNode;

/**
 * Detects ASCII ranges that take in another kind of character than their
 * endpoints announce: "A-z" and "0-z" take in punctuation between the
 * letters and digits, "+-^" (meant as "+", "-" and "^") the digits and the
 * uppercase letters. A range from punctuation over every digit and letter,
 * or from or to the edge of the printable characters, as "[ -~]" and
 * "[@-~]", is meant, and so is one in a class that writes another range
 * with a punctuation end, as a class listing code points does. A range
 * written with an escape meant as a code point, as "[\x00-\x1F]", is meant
 * too: only endpoints written as themselves are read.
 *
 * Also a range of numbers, "[1-12]", which matches one digit: "1" or "2".
 * "[0-59]" and "[1-24]" are read as one where the class holds nothing else
 * and no digit and no dot may be read beside it.
 *
 * @internal
 */
final class SuspiciousCharClassRangeRule extends AbstractLintRule
{
    public const ID = 'regex.lint.charclass.suspiciousRange';

    /**
     * The hours and the minutes, whose last digit stands apart from the
     * range: "0-59" may also list the digits 0 to 5 and 9.
     */
    private const CLOCK_NUMBERS = '/\A(?<from>[01])-(?<to>24|59)\z/';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [CharClassNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof CharClassNode) {
            return [];
        }

        $parts = CharClassSets::collectParts($node->expression);
        $issues = self::numberRanges($node, $parts, $context);
        [, $issue] = self::asciiRange($parts, $context) ?? [null, null];

        return null === $issue ? $issues : [...$issues, $issue];
    }

    /**
     * The members of the class the findings of the rule name, keyed by their
     * index; none when it is off. The rules on repeated members leave them
     * out: "_" is covered by the "A-z" of "[A-z_]", and "[A-Za-z_]" needs it.
     *
     * @return array<int, true>
     */
    public static function membersNamedIn(CharClassNode $class, LintContext $context): array
    {
        if (!$context->isRuleEnabled(self::ID)) {
            return [];
        }

        $members = [];
        $parts = CharClassSets::collectParts($class->expression);
        foreach (self::numbersIn($class, $parts, $context) as $range) {
            for ($index = $range['first']; $index <= $range['last']; $index++) {
                $members[$index] = true;
            }
        }

        [$index] = self::asciiRange($parts, $context) ?? [null];
        if (null !== $index) {
            $members[$index] = true;
        }

        return $members;
    }

    /**
     * @param list<NodeInterface> $parts
     *
     * @return list<RuleViolation>
     */
    private static function numberRanges(CharClassNode $class, array $parts, LintContext $context): array
    {
        $issues = [];
        foreach (self::numbersIn($class, $parts, $context) as $range) {
            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Suspicious range "%s-%s"', $range['from'], $range['to']),
                $parts[$range['first']]->getStartPosition(),
                \sprintf(' %s one digit, not a number from %s to %s.', $class->isNegated ? 'refuses' : 'matches', $range['from'], $range['to']),
                $class->isNegated
                    ? 'A class reads one character: refuse the numbers with a lookahead before what reads one, as "(?!(?:[1-9]|1[0-2])(?!\d))\d+" for 1 to 12.'
                    : 'A class matches one character: write the numbers as an alternation, as "(?:[1-9]|1[0-2])" for 1 to 12.',
                end: $parts[$range['last']]->getEndPosition(),
            );
        }

        return $issues;
    }

    /**
     * The numbers the class writes a range of. Where a digit or a dot may be
     * read beside it, a digit that may stand apart does: "1[0-59]\d{8}",
     * "1[3-568]\d{9}" and "8\.[0-24]" list the digits a number goes on with.
     *
     * @param list<NodeInterface> $parts
     *
     * @return list<array{first: int, last: int, from: string, to: string, apart: bool}>
     */
    private static function numbersIn(CharClassNode $class, array $parts, LintContext $context): array
    {
        $ranges = SlippedRanges::ofNumbers($parts);
        if (1 === LibraryPcre::match(self::CLOCK_NUMBERS, SourceQuote::of($class->expression, $context), $numbers)) {
            $ranges = [['first' => 0, 'last' => \count($parts) - 1, 'from' => $numbers['from'], 'to' => $numbers['to'], 'apart' => true]];
        }

        return \in_array(true, array_column($ranges, 'apart'), true) && $context->mayReadADigitBeside($class)
            ? array_values(array_filter($ranges, static fn (array $range): bool => !$range['apart']))
            : $ranges;
    }

    /**
     * The first range of ASCII characters to report, with its index.
     *
     * @param list<NodeInterface> $parts
     *
     * @return array{int, RuleViolation}|null
     */
    private static function asciiRange(array $parts, LintContext $context): ?array
    {
        [$index, $silent] = SlippedRanges::acrossKinds($parts) ?? [null, []];
        $part = null === $index ? null : $parts[$index];
        if (null === $index || !$part instanceof RangeNode || !$part->start instanceof LiteralNode || !$part->end instanceof LiteralNode) {
            return null;
        }

        $startOrd = \ord($part->start->value);
        $endOrd = \ord($part->end->value);
        $minOrd = min($startOrd, $endOrd);
        $maxOrd = max($startOrd, $endOrd);
        [$message, $advice] = match (true) {
            [] !== $silent => [
                ' takes in '.implode(' and ', $silent),
                \sprintf('If the hyphen is meant as itself, escape it: "%s\-%s".', SourceQuote::of($part->start, $context), SourceQuote::of($part->end, $context)),
            ],
            CodePoints::isAsciiLetter($startOrd) && CodePoints::isAsciiLetter($endOrd) => [
                ' includes non-letters',
                'Use separate ranges like [A-Z] and [a-z] (or combine as [A-Za-z]).',
            ],
            default => [
                ' includes punctuation',
                \sprintf('Use separate ranges for the digits and letters: [%s].', self::alphanumericRanges($minOrd, $maxOrd)),
            ],
        };

        return [$index, RuleViolation::at(
            self::ID,
            self::label($part, $context),
            $part->startPosition,
            \sprintf('%s between "%s" and "%s" in ASCII order.', $message, \chr($minOrd), \chr($maxOrd)),
            $advice,
            end: $part->getEndPosition(),
        )];
    }

    private static function label(RangeNode $range, LintContext $context): string
    {
        return \sprintf('Suspicious ASCII range "%s"', SourceQuote::of($range, $context));
    }

    /**
     * The letters and digits from $minOrd to $maxOrd, as ranges.
     */
    private static function alphanumericRanges(int $minOrd, int $maxOrd): string
    {
        $ranges = '';
        foreach (SlippedRanges::KINDS as [$first, $last]) {
            $from = max($first, $minOrd);
            $to = min($last, $maxOrd);
            if ($from <= $to) {
                $ranges .= $from === $to ? \chr($from) : \chr($from).'-'.\chr($to);
            }
        }

        return $ranges;
    }
}
