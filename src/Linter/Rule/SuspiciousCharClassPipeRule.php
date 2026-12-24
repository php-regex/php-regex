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
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Text\Ascii;

/**
 * Detects a "|" written as an "or" in a character class, where it is the
 * character itself: between two letters or digits, or sets of them, as in
 * "[W|F]", "[jpg|png]" and "[\w|\s]", or more than once between other
 * members, as in "[(_|\.|\-)]". A class that means the pipe lists it once,
 * beside the other signs it holds: "[|,;]", "[a-z|]", "[,|\s]". One that is
 * escaped, "\|", is meant.
 *
 * @internal
 */
final class SuspiciousCharClassPipeRule extends AbstractLintRule
{
    public const ID = 'regex.lint.charclass.suspiciousPipe';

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
        if (!$node instanceof CharClassNode || !self::reports($node, $context)) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            \sprintf('Character class "%s"', SourceQuote::of($node, $context)),
            $node->startPosition,
            ' contains "|" which is literal inside []. It looks like an alternation typo.',
            'Write an alternation, as "(error|failure)", leave the "|" out to match one of the other characters, or write "\|" where the pipe is meant.',
            end: $node->getEndPosition(),
        )];
    }

    /**
     * Whether the rule is on and names the class: a member the class writes
     * twice, as the "p" of "[jpg|png]", comes from the same mistake.
     */
    public static function reports(CharClassNode $class, LintContext $context): bool
    {
        return $context->isRuleEnabled(self::ID) && self::holdsAnOr(CharClassSets::collectParts($class->expression), $context->pattern);
    }

    /**
     * @param list<NodeInterface> $members
     */
    private static function holdsAnOr(array $members, PatternInfo $pattern): bool
    {
        $between = 0;
        foreach ($members as $index => $member) {
            $before = $members[$index - 1] ?? null;
            $after = $members[$index + 1] ?? null;
            if (!self::isPipe($member, $pattern) || null === $before || null === $after || self::isPipe($before, $pattern) || self::isPipe($after, $pattern)) {
                continue;
            }

            if (++$between > 1 || (self::isWord($before, $pattern) && self::isWord($after, $pattern))) {
                return true;
            }
        }

        return false;
    }

    private static function isPipe(NodeInterface $member, PatternInfo $pattern): bool
    {
        return $member instanceof LiteralNode && '|' === $member->value && '\\' !== ($pattern->source[$member->getStartPosition()] ?? '');
    }

    /**
     * Whether the member is a letter, a digit, a range of them, or a set: a
     * shorthand, a POSIX class or a property.
     */
    private static function isWord(NodeInterface $member, PatternInfo $pattern): bool
    {
        return match (true) {
            $member instanceof LiteralNode => $pattern->unicodeMode ? 1 === LibraryPcre::match('/\A[\p{L}\p{N}]\z/u', $member->value) : Ascii::isAlnum($member->value),
            $member instanceof RangeNode => self::isWord($member->start, $pattern) && self::isWord($member->end, $pattern),
            default => $member instanceof CharTypeNode || $member instanceof PosixClassNode || $member instanceof UnicodePropNode,
        };
    }
}
