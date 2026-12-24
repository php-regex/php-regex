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
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\SequenceNode;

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
 * and no digit is read beside it.
 *
 * @internal
 */
final class SuspiciousCharClassRangeRule extends AbstractLintRule
{
    public const ID = 'regex.lint.charclass.suspiciousRange';

    /**
     * The kinds of ASCII letters and digits, each a run of code points with
     * punctuation on both sides.
     */
    private const KINDS = [
        'digits' => [0x30, 0x39],
        'uppercase letters' => [0x41, 0x5A],
        'lowercase letters' => [0x61, 0x7A],
    ];

    /**
     * The edges of the printable ASCII characters: "!", the first after
     * the space, and "~".
     */
    private const FIRST_PRINTABLE = 0x21;

    private const LAST_PRINTABLE = 0x7E;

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
        foreach (CharClassSets::numberRanges($parts) as $range) {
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
        $ranges = CharClassSets::numberRanges($parts);
        if (1 === LibraryPcre::match(self::CLOCK_NUMBERS, SourceQuote::of($class->expression, $context), $numbers) && !self::isBesideADigit($class, $context)) {
            $ranges = [['first' => 0, 'last' => \count($parts) - 1, 'from' => $numbers['from'], 'to' => $numbers['to']]];
        }

        $issues = [];
        foreach ($ranges as $range) {
            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Suspicious range "%s-%s"', $range['from'], $range['to']),
                $parts[$range['first']]->getStartPosition(),
                \sprintf(' %s one digit, not a number from %s to %s.', $class->isNegated ? 'refuses' : 'matches', $range['from'], $range['to']),
                $class->isNegated
                    ? 'A class reads one character: refuse the numbers with a lookahead, as "(?!(?:[1-9]|1[0-2])\b)" for 1 to 12.'
                    : 'A class matches one character: write the numbers as an alternation, as "(?:[1-9]|1[0-2])" for 1 to 12.',
                end: $parts[$range['last']]->getEndPosition(),
            );
        }

        return $issues;
    }

    /**
     * Whether the pattern may read a digit or a dot next to the class: in
     * "1[0-59]\d{8}" and "8\.[0-24]" it lists the digits a number goes on
     * with.
     */
    private static function isBesideADigit(CharClassNode $class, LintContext $context): bool
    {
        $digits = ByteCharSet::fromRange(0x30, 0x39)->union(ByteCharSet::fromChar('.'));
        $child = $class;
        foreach (array_reverse($context->parents()) as $parent) {
            if ($parent instanceof SequenceNode) {
                $index = (int) array_search($child, $parent->children, true);
                $before = isset($parent->children[$index - 1]) ? $context->lastChars($parent->children[$index - 1]) : ByteCharSet::empty();
                $after = isset($parent->children[$index + 1]) ? $context->firstChars($parent->children[$index + 1]) : ByteCharSet::empty();
                foreach ([$before, $after] as $read) {
                    if (!$read->isUnknown() && $read->intersects($digits)) {
                        return true;
                    }
                }
            }

            $child = $parent;
        }

        return false;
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
        foreach ($parts as $index => $part) {
            if (!$part instanceof RangeNode) {
                continue;
            }

            if (!$part->start instanceof LiteralNode || !$part->end instanceof LiteralNode) {
                continue;
            }

            if (1 !== \strlen($part->start->value) || 1 !== \strlen($part->end->value)) {
                continue;
            }

            $startOrd = \ord($part->start->value);
            $endOrd = \ord($part->end->value);
            if ($startOrd > 127 || $endOrd > 127) {
                continue;
            }

            $minOrd = min($startOrd, $endOrd);
            $maxOrd = max($startOrd, $endOrd);
            $startKind = self::kindOf($startOrd);
            $endKind = self::kindOf($endOrd);
            $between = \sprintf(' between "%s" and "%s" in ASCII order.', \chr($minOrd), \chr($maxOrd));

            // Both ends letters or digits, of two kinds: the punctuation
            // between the kinds comes along.
            if (null !== $startKind && null !== $endKind) {
                if ($startKind === $endKind) {
                    continue;
                }

                if (CodePoints::isAsciiLetter($startOrd) && CodePoints::isAsciiLetter($endOrd)) {
                    return [$index, RuleViolation::at(self::ID, self::label($part, $context), $part->startPosition, ' includes non-letters'.$between, 'Use separate ranges like [A-Z] and [a-z] (or combine as [A-Za-z]).', end: $part->getEndPosition())];
                }

                return [$index, RuleViolation::at(
                    self::ID,
                    self::label($part, $context),
                    $part->startPosition,
                    ' includes punctuation'.$between,
                    \sprintf('Use separate ranges for the digits and letters: [%s].', self::alphanumericRanges($minOrd, $maxOrd)),
                    end: $part->getEndPosition(),
                )];
            }

            // A punctuation end: the kinds of letters and digits the range
            // takes in that neither end is. A range over every digit and
            // letter, or from or to the edge of the printable characters
            // ("[ -?]", "[@-~]"), spans a block of them on purpose.
            if (($minOrd <= self::KINDS['digits'][0] && $maxOrd >= self::KINDS['lowercase letters'][1]) || $minOrd <= self::FIRST_PRINTABLE || $maxOrd >= self::LAST_PRINTABLE) {
                continue;
            }

            $silent = [];
            foreach (self::KINDS as $kind => [$first, $last]) {
                if ($kind !== $startKind && $kind !== $endKind && $minOrd <= $last && $maxOrd >= $first) {
                    $silent[] = $kind;
                }
            }

            // A class writing another range with a punctuation end lists
            // code points, as "[!#$&-;=?-\[\]_a-z~]" lists the characters
            // of a URL.
            if ([] !== $silent && !self::holdsAnotherPunctuationRange($parts, $part)) {
                return [$index, RuleViolation::at(
                    self::ID,
                    self::label($part, $context),
                    $part->startPosition,
                    ' takes in '.implode(' and ', $silent).$between,
                    \sprintf('If the hyphen is meant as itself, escape it: "%s\-%s".', SourceQuote::of($part->start, $context), SourceQuote::of($part->end, $context)),
                    end: $part->getEndPosition(),
                )];
            }
        }

        return null;
    }

    private static function label(RangeNode $range, LintContext $context): string
    {
        return \sprintf('Suspicious ASCII range "%s"', SourceQuote::of($range, $context));
    }

    /**
     * Whether a range of the class other than $range has an end that is no
     * letter or digit written as itself: punctuation, or an escape.
     *
     * @param array<NodeInterface> $parts
     */
    private static function holdsAnotherPunctuationRange(array $parts, RangeNode $range): bool
    {
        foreach ($parts as $part) {
            if ($part instanceof RangeNode && $part !== $range && (null === self::literalKind($part->start) || null === self::literalKind($part->end))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The kind of the letter or digit the node writes as itself.
     */
    private static function literalKind(NodeInterface $node): ?string
    {
        return $node instanceof LiteralNode && 1 === \strlen($node->value) ? self::kindOf(\ord($node->value)) : null;
    }

    private static function kindOf(int $ord): ?string
    {
        foreach (self::KINDS as $kind => [$first, $last]) {
            if ($ord >= $first && $ord <= $last) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * The letters and digits from $minOrd to $maxOrd, as ranges.
     */
    private static function alphanumericRanges(int $minOrd, int $maxOrd): string
    {
        $ranges = '';
        foreach (self::KINDS as [$first, $last]) {
            $from = max($first, $minOrd);
            $to = min($last, $maxOrd);
            if ($from <= $to) {
                $ranges .= $from === $to ? \chr($from) : \chr($from).'-'.\chr($to);
            }
        }

        return $ranges;
    }
}
