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
 * escaped or quoted, "\|" or "\Q|\E", is meant.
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
        return $context->isRuleEnabled(self::ID) && self::holdsAnOr($class, $context->pattern);
    }

    private static function holdsAnOr(CharClassNode $class, PatternInfo $pattern): bool
    {
        $members = CharClassSets::collectParts($class->expression);
        $pipes = array_filter($members, static fn (NodeInterface $member): bool => $member instanceof LiteralNode && '|' === $member->value);
        if ([] === $pipes) {
            return false;
        }

        $start = $class->getStartPosition();
        $bare = self::withoutEscapes(substr($pattern->source, $start, $class->getEndPosition() - $start));
        $pipes = array_filter($pipes, static fn (NodeInterface $pipe): bool => '\\' !== ($bare[$pipe->getStartPosition() - $start] ?? ''));

        $between = 0;
        foreach (array_keys($pipes) as $index) {
            if (!isset($members[$index - 1], $members[$index + 1]) || isset($pipes[$index - 1]) || isset($pipes[$index + 1])) {
                continue;
            }

            if (++$between > 1 || (self::isWord($members[$index - 1], $pattern) && self::isWord($members[$index + 1], $pattern))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text of a class, a backslash in place of each byte it escapes, as
     * in "\|", or quotes, as in "\Q|\E": a pipe written so is meant.
     */
    private static function withoutEscapes(string $class): string
    {
        return (string) LibraryPcre::replaceCallback(
            '/\\\\(?:Q(?:[^\\\\]++|\\\\(?!E))*+(?:\\\\E)?|.)/s',
            static fn (array $escape): string => str_repeat('\\', \strlen($escape[0])),
            $class,
        );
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
