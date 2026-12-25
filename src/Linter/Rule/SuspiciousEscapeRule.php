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
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\UnicodePropNode;

/**
 * Detects out-of-range Unicode and octal escapes, unknown Unicode character
 * names, and a "\b" meant as a word boundary in a class, "[\s\b]", where it
 * is a backspace.
 *
 * @internal
 */
final class SuspiciousEscapeRule extends AbstractLintRule
{
    public const ID = 'regex.lint.escape.suspicious';

    /**
     * Whether the pattern writes a backspace alone, read at the first class
     * that asks.
     */
    private ?bool $writesABackspace = null;

    public function begin(LintContext $context): void
    {
        $this->writesABackspace = null;
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [CharLiteralNode::class, CharClassNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof CharClassNode) {
            return self::unreadable($node, $context);
        }

        // A rule that reads a class is not handed its members.
        $issues = [];
        foreach (CharClassSets::collectParts($node->expression) as $part) {
            foreach ($part instanceof RangeNode ? [$part->start, $part->end] : [$part] as $character) {
                array_push($issues, ...self::unreadable($character, $context));
            }
        }

        return [...$issues, ...$this->boundaryInClass($node, $context)];
    }

    /**
     * An escape that names no character PCRE can read.
     *
     * @return list<RuleViolation>
     */
    private static function unreadable(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof CharLiteralNode) {
            return [];
        }

        if (CharLiteralType::Unicode === $node->type && $node->codePoint > 0x10FFFF) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Suspicious Unicode escape "%s"', $node->originalRepresentation),
                $node->startPosition,
                ' (out of range).',
                end: $node->getEndPosition(),
            )];
        }

        // Past "\377", an octal escape is a code point in UTF mode only.
        if (\in_array($node->type, [CharLiteralType::Octal, CharLiteralType::OctalLegacy], true) && $node->codePoint > 0xFF && !$context->pattern->unicodeMode) {
            return [RuleViolation::at(
                self::ID,
                \sprintf('Suspicious octal escape "%s"', $node->originalRepresentation),
                $node->startPosition,
                ' (out of range).',
                end: $node->getEndPosition(),
            )];
        }

        if (CharLiteralType::UnicodeNamed === $node->type && class_exists(\IntlChar::class)) {
            $name = $node->originalRepresentation;
            // \N{U+hh} spells a code point, not a name.
            if (LibraryPcre::match('/^\\\\N\\{(.+)}$/', $name, $matches) && !LibraryPcre::match('/^U\\+[0-9A-Fa-f]+$/', $matches[1])) {
                $char = \IntlChar::charFromName($matches[1]);
                if (null === $char) {
                    return [RuleViolation::at(
                        self::ID,
                        \sprintf('Unknown Unicode character name "%s"', $matches[1]),
                        $node->startPosition,
                        '.',
                        end: $node->getEndPosition(),
                    )];
                }
            }
        }

        return [];
    }

    /**
     * "\b" is a backspace in a class. It is meant as one alone, "[\b]",
     * beside another control character, "[\b\f\n]", or in a pattern that
     * also writes it alone, as "[^\b][\b]" erases a character.
     *
     * @return list<RuleViolation>
     */
    private function boundaryInClass(CharClassNode $class, LintContext $context): array
    {
        $source = $context->pattern->source;
        $parts = CharClassSets::collectParts($class->expression);
        if (1 === \count($parts) && !$class->isNegated) {
            return [];
        }

        $boundary = null;
        foreach ($parts as $part) {
            if ($part instanceof LiteralNode && '\b' === substr($source, $part->getStartPosition(), $part->getEndPosition() - $part->getStartPosition())) {
                $boundary ??= $part;

                continue;
            }

            if (self::isControl($part, $context)) {
                return [];
            }
        }

        if (null === $boundary || ($this->writesABackspace ??= self::holdsABackspace($context->parents()[0] ?? $class))) {
            return [];
        }

        return [RuleViolation::at(
            self::ID,
            'Escape "\b"',
            $boundary->getStartPosition(),
            ' is a backspace in a character class, not a word boundary.',
            $class->isNegated
                ? 'Write "\B" where no word boundary may stand, or "[^\x08]" for any character but a backspace.'
                : 'Write the boundary outside the class, as "(?:\s|\b)", or "\x08" for a backspace.',
            end: $boundary->getEndPosition(),
        )];
    }

    /**
     * Whether a backspace is written alone somewhere in the node: as itself,
     * by its code, or in a class of its own.
     */
    private static function holdsABackspace(NodeInterface $node): bool
    {
        if ($node instanceof CharClassNode) {
            $parts = CharClassSets::collectParts($node->expression);

            return !$node->isNegated && 1 === \count($parts) && self::holdsABackspace($parts[0]);
        }

        if ($node instanceof LiteralNode) {
            return str_contains($node->value, "\x08");
        }

        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return 0x08 === $node->codePoint;
        }

        // "\x00-\x08" holds others.
        if ($node instanceof RangeNode) {
            return self::holdsABackspace($node->start) && self::holdsABackspace($node->end);
        }

        foreach ($node->getChildren() as $child) {
            if (self::holdsABackspace($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the member of a class is a control character, holds one of
     * ASCII at one of its ends, or is all of them. Under u, 0x80 to 0x9F are
     * some too; a range that only starts there, "\x{80}-\x{10FFFF}", is any
     * character past ASCII.
     */
    private static function isControl(NodeInterface $member, LintContext $context): bool
    {
        $codePoints = [];
        foreach ($member instanceof RangeNode ? [$member->start, $member->end] : [$member] as $character) {
            $codePoint = $character instanceof ControlCharNode ? $character->codePoint : CodePoints::fromNode($character, $context->pattern->unicodeMode);
            if (null !== $codePoint && ($codePoint < 0x20 || 0x7F === $codePoint)) {
                return true;
            }

            $codePoints[] = $codePoint ?? -1;
        }

        return match (true) {
            min($codePoints) >= 0x80 => $context->pattern->unicodeMode && max($codePoints) < 0xA0,
            $member instanceof CharTypeNode => 'v' === $member->value,
            $member instanceof PosixClassNode => 'cntrl' === $member->class,
            $member instanceof UnicodePropNode => \in_array(CharClassSets::propertyName($member), ['c', 'cc'], true),
            default => false,
        };
    }
}
