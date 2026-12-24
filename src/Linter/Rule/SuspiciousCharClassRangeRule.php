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
        $numbers = CharClassSets::numberRanges($parts)[0] ?? null;
        if (null !== $numbers) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Suspicious range "%s-%s"', $numbers['from'], $numbers['to']),
                $parts[$numbers['first']]->getStartPosition(),
                \sprintf(' matches one digit, not a number from %s to %s.', $numbers['from'], $numbers['to']),
                'A class matches one character: write the numbers as an alternation, as "(?:[1-9]|1[0-2])" for 1 to 12.',
                end: $parts[$numbers['last']]->getEndPosition(),
            )];
        }

        foreach ($parts as $part) {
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
                    return [RuleViolation::at(self::ID, self::label($part, $context), $part->startPosition, ' includes non-letters'.$between, 'Use separate ranges like [A-Z] and [a-z] (or combine as [A-Za-z]).', end: $part->getEndPosition())];
                }

                return [RuleViolation::at(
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
                return [RuleViolation::at(
                    self::ID,
                    self::label($part, $context),
                    $part->startPosition,
                    ' takes in '.implode(' and ', $silent).$between,
                    \sprintf('If the hyphen is meant as itself, escape it: "%s\-%s".', SourceQuote::of($part->start, $context), SourceQuote::of($part->end, $context)),
                    end: $part->getEndPosition(),
                )];
            }
        }

        return [];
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
