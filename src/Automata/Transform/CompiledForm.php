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

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\InlineFlags;
use PHPRegex\Parser\Text\Bytes;

/**
 * A pattern written one way for its spellings PCRE2 compiles to the same
 * code, to tell a rewrite that changes the spelling alone from one that
 * changes more.
 *
 * Two patterns have one form where they hold the same groups, choices, repeats
 * and items in the same order, but for the comments, a count of one, the
 * spelling of a character, "\x61" for "a", of a property, "\p{L}" for "\pL"
 * and "\p{^L}" for "\P{L}", of a reference, "\g{1}" for "\1", and of a named
 * group, and a class of one character, "[a]" for "a". A
 * reference counted from where it stands, "\g{-1}", and "\N{U+61}" stay apart
 * from "\1" and "a", which PCRE2 compiles alike. The members of a class go in
 * the order they are written, and what a script run holds is compared as
 * written, the name of a scan too, "(*scs:...)" or "(*scan_substring:...)". An
 * option set alone, "(?i)", has the form of an
 * empty group given it, "(?i:)": no rewrite writes the one for the other. A
 * class, a type and a choice are three forms, "[0-9]" and "\d", "[ab]" and
 * "(?:a|b)": PCRE2 compiles them apart, and the JIT of 10.50 finds "aaaa1" with
 * "/a{4}[0-9][\pL]?/" and nothing with "/a{4}\d[\pL]?/". The modifiers are no
 * part of the form: a rewrite drops one only where nothing reads it, and the
 * "i" of a pattern the JIT may misread stays. Two patterns no rewrite makes of
 * one another are told apart by withItsOptions().
 *
 * @internal
 */
final class CompiledForm
{
    private string $written = '';

    private bool $unicode;

    private readonly PatternPrinter $printer;

    /**
     * Whether the pattern holds what "m", "s" and "D" change: "^" or "$", a
     * dot, "$".
     */
    private bool $anchors = false;

    private bool $dots = false;

    private bool $ends = false;

    /**
     * @param string|null $source the body of the pattern, where an option alone, "(?i)", is told from an empty group given it, "(?i:)"
     */
    private function __construct(RegexNode $regex, private readonly ?string $source = null)
    {
        $this->unicode = str_contains($regex->flags, 'u');
        $this->printer = PatternPrinter::asWritten();
        $this->read($regex->pattern);
    }

    public static function of(RegexNode $regex): string
    {
        return (new self($regex))->written;
    }

    /**
     * The form of a pattern with what else its code turns on: an option set
     * alone, and the modifiers. PCRE2 compiles a character otherwise under
     * "i", one without a case included. "m", "s" and "D" count where
     * something reads them; "x", "n", "J", "S" and "X" change no code of the
     * groups and the items the form holds.
     */
    public static function withItsOptions(RegexNode $regex): string
    {
        $form = new self($regex, $regex->source);
        $read = array_filter(
            Bytes::split($regex->flags),
            static fn (string $flag): bool => match ($flag) {
                'm' => $form->anchors,
                's' => $form->dots,
                'D' => $form->ends,
                'x', 'n', 'J', 'S', 'X' => false,
                default => true,
            },
        );
        sort($read);

        return implode('', array_unique($read)).'/'.$form->written;
    }

    private function read(NodeInterface $node): void
    {
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $this->read($child);
            }
        } elseif ($node instanceof AlternationNode) {
            $this->write('choice of '.\count($node->alternatives));
            foreach ($node->alternatives as $alternative) {
                $this->read($alternative);
                $this->write('|');
            }
        } elseif ($node instanceof GroupNode) {
            $alone = null !== $this->source && GroupType::InlineFlags === $node->type && InlineFlags::setOptionsOnly($this->source, $node->startPosition);
            $this->write(\sprintf('group %s %s %s %s', $node->type->value, $node->name ?? '', $node->flags ?? '', implode(' ', $node->scannedGroups)).($alone ? ' alone' : ''));
            $this->read($node->child);
            $this->write(')');
        } elseif ($node instanceof QuantifierNode) {
            $this->readRepeat($node);
        } elseif ($node instanceof CharClassNode) {
            $this->readClass($node);
        } elseif ($node instanceof DefineNode) {
            $this->write('groups to call');
            $this->read($node->content);
            $this->write(')');
        } elseif ($node instanceof ConditionalNode) {
            $this->write(PatternPrinter::writesNoBranch($node) ? 'condition, two branches' : 'condition');
            foreach ([$node->condition, $node->yes, $node->no] as $part) {
                $this->read($part);
                $this->write('|');
            }
        } elseif ($node instanceof BackrefNode) {
            $this->write('reference '.self::groupNamed($node->ref));
        } elseif (!$node instanceof CommentNode) {
            // The options a pattern opens with come before its characters.
            $this->unicode = $this->unicode || ($node instanceof PcreVerbNode && \in_array($node->verb, ['UTF', 'UTF8'], true));
            $this->dots = $this->dots || $node instanceof DotNode;
            $this->anchors = $this->anchors || ($node instanceof AnchorNode && \in_array($node->value, ['^', '$'], true));
            $this->ends = $this->ends || ($node instanceof AnchorNode && '$' === $node->value);
            $this->readItem($node);
        }
    }

    /**
     * The number or the name a reference gives, as "n" for "\k<n>", "\k{n}",
     * "\k'n'" and "\g{n}".
     */
    private static function groupNamed(string $reference): string
    {
        return str_starts_with($reference, '\\') ? trim(ltrim(substr($reference, 1), 'gk'), "{}<>'") : $reference;
    }

    private function readRepeat(QuantifierNode $repeat): void
    {
        $bounds = $repeat->bounds;
        // "(?:a|ab){1}+" is atomic, where "(?:a|ab){1}" is the group alone.
        if (1 === $bounds?->min && 1 === $bounds->max && QuantifierType::Possessive !== $repeat->type) {
            $this->read($repeat->node);

            return;
        }

        $this->write(\sprintf('repeat %s {%s,%s}', $repeat->type->value, $bounds->min ?? '?', $bounds->max ?? ''));
        $this->read($repeat->node);
        $this->write(')');
    }

    private function readClass(CharClassNode $class): void
    {
        if (!$class->isNegated && 1 === \count($this->charactersOf($class->expression) ?? [])) {
            $this->readItem($class->expression);

            return;
        }

        $this->write($class->isNegated ? 'none of' : 'one of');
        foreach ($class->expression instanceof AlternationNode ? $class->expression->alternatives : [$class->expression] as $member) {
            if ($member instanceof RangeNode) {
                $this->write('from');
                $this->readItem($member->start);
                $this->readItem($member->end);
            } else {
                $this->readItem($member);
            }
        }
        $this->write(']');
    }

    /**
     * A character by its code point, a property by its name, any other item
     * as it is written.
     */
    private function readItem(NodeInterface $item): void
    {
        if ($item instanceof UnicodePropNode) {
            $this->write('property '.trim($item->prop, '{}'));

            return;
        }

        $characters = $this->charactersOf($item);
        foreach ($characters ?? [] as $codePoint) {
            $this->write('character '.$codePoint);
        }

        if (null === $characters) {
            $this->write('item '.$item->accept($this->printer));
        }
    }

    /**
     * The code points of a character, or of several in a row, and the bytes
     * without UTF; null for any other item.
     *
     * @return list<int>|null
     */
    private function charactersOf(NodeInterface $item): ?array
    {
        if ($item instanceof LiteralNode) {
            return $this->unicode && mb_check_encoding($item->value, 'UTF-8')
                ? array_map(static fn (string $character): int => mb_ord($character, 'UTF-8'), mb_str_split($item->value, 1, 'UTF-8'))
                : array_map(static fn (string $byte): int => \ord($byte), Bytes::split($item->value));
        }

        return $item instanceof ControlCharNode || ($item instanceof CharLiteralNode && CharLiteralType::UnicodeNamed !== $item->type)
            ? [$item->codePoint]
            : null;
    }

    private function write(string $item): void
    {
        $this->written .= \strlen($item).':'.$item;
    }
}
