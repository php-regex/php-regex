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
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\InlineFlags;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * Where PCRE2 makes a repeat possessive beside a newline sequence: a dot
 * or "\N" repeated some number of times before "\R", and "\R" repeated
 * before a dot, "\N" or "\s". PCRE2 holds that the two share no character,
 * as a dot takes no newline. Yet "\R" takes every newline, and the dot
 * leaves out the one of the convention only, "\n" by default: the repeat
 * keeps the "\r" that "\R" needed. "/^.*\R\z/" finds no match in "a\r",
 * where "/^[^\n]*\R\z/" finds it, and "/^\R?.\z/" none in "\r", with the
 * JIT and without, from PCRE2 10.39 to 10.50; "(*NO_AUTO_POSSESS)" brings
 * them back. Under "(*ANY)" the dot takes no newline of "\R", and nothing
 * is lost. "\s" takes "\r", "\n", "\v" and "\f" under every convention:
 * "/^\R+\s\z/" finds nothing in "\r\r", where "/^(?:\R)+\s\z/" finds it.
 * Under "u" PCRE2 reads "\s" as a property and leaves the repeat as
 * written, but for an ASCII option, "(?aS)": it is found there too. Under
 * "s" the dot takes every character: "/^.*\R\z/s" finds "a\r".
 *
 * PCRE2 reads what may come right after the repeat: past the end of the
 * groups it stands in, into the groups that follow, and past what may
 * match nothing. The repeat is found wherever the other one may come next
 * that way, which holds every place PCRE2 finds it. A repeat counted once,
 * "{2}", is never made possessive.
 *
 * @internal
 */
final class NewlineSequencePossession
{
    /**
     * A dot or "\N" may come first.
     */
    private const LINE = 1;

    /**
     * "\R" may come first.
     */
    private const SEQUENCE = 2;

    /**
     * Nothing may be read at all.
     */
    private const EMPTY = 4;

    /**
     * "\s" may come first.
     */
    private const SPACE = 8;

    /**
     * What each escape of a character type may read first.
     */
    private const TYPES = ['N' => self::LINE, 'R' => self::SEQUENCE, 's' => self::SPACE];

    /**
     * The dots "s" is in force for, in the patterns asked about.
     *
     * @var \SplObjectStorage<DotNode, null>
     */
    private readonly \SplObjectStorage $dotsUnderS;

    private function __construct(RegexNode ...$patterns)
    {
        $this->dotsUnderS = new \SplObjectStorage();
        foreach ($patterns as $regex) {
            $this->noteDotsUnderS($regex->pattern, str_contains($regex->flags, 's'), $regex->source ?? '');
        }
    }

    /**
     * The first repeat of the pattern PCRE2 may make possessive beside a
     * newline sequence, or null.
     */
    public static function repeat(RegexNode $regex): ?QuantifierNode
    {
        return (new self($regex))->find($regex->pattern, 0, 'ANY' === StartOptions::newline($regex->source ?? '') ? self::SPACE : self::LINE | self::SEQUENCE | self::SPACE);
    }

    /**
     * Whether the pattern, spliced into a larger one, may hold a repeat
     * PCRE2 makes possessive beside what the text around it holds, or stand
     * after one: a dot, "\N" or "\R" repeated that may end it, or a dot,
     * "\N" or "\s" that may start it. "/^(?P<a>(?:.)*)(?P<b>\R)$/" finds
     * "a\r" where "/^(?P<a>.*)(?P<b>\R)$/" finds nothing, and
     * "/^(?P<a>\R?)(?P<b>[^\n])$/" finds "\r" where
     * "/^(?P<a>\R?)(?P<b>.)$/" finds nothing, as "/^(?P<a>\R?)(?P<b>\s)$/"
     * does. The convention is the larger pattern's, which the pattern does
     * not say.
     *
     * A pattern that may match nothing lets PCRE2 read past it, from a
     * repeat of "\R" before it to a dot after it, past "\d*" and not past
     * "[0-9]*": "/^(?P<b>\R?)(?P<a>[0-9]*)(?P<c>.)$/" finds "\r", and
     * "/^(?P<b>\R?)(?P<a>\d*)(?P<c>.)$/" nothing.
     *
     * Two patterns that write such an end the same way, up to the first
     * item from that end that may not match nothing, meet the text around
     * them alike: "/.[0-9]/" and "/.\d/" both start with a dot, and PCRE2
     * reads no further. Where either may meet it and their ends are written
     * apart, they are read apart.
     */
    public static function meetApartWhereSpliced(RegexNode $left, RegexNode $right): bool
    {
        $read = new self($left, $right);
        if (0 !== (($read->leads($left->pattern) | $read->leads($right->pattern)) & (self::LINE | self::SPACE | self::EMPTY)) && self::end($left, true) !== self::end($right, true)) {
            return true;
        }

        // A repeat of "\R" that may end the pattern meets the dot that may
        // follow it already; one before a "\s" of the pattern's own is found
        // by repeat().
        $around = self::LINE | self::SEQUENCE;

        return (null !== $read->find($left->pattern, $around, $around) || null !== $read->find($right->pattern, $around, $around))
            && self::end($left, false) !== self::end($right, false);
    }

    /**
     * The items at the start of the pattern, or at its end, up to the first
     * one from there that may not match nothing, each printed as written.
     * A non-capturing group that does not repeat stands for its body, which
     * PCRE2 reads into and past the end of as it reads it bare: "(?:a?)"
     * and "a?" end alike; "(?:.)*" and ".*", whose group repeats, do not.
     * AutoPossession compares the ends beside a property the same way.
     *
     * @return list<string>
     */
    public static function end(RegexNode $regex, bool $start): array
    {
        $read = new self($regex);
        $items = self::items($regex->pattern);
        $printer = PatternPrinter::asWritten();
        $end = [];
        foreach ($start ? $items : array_reverse($items) as $item) {
            $end[] = $item->accept($printer);
            if (0 === ($read->leads($item) & self::EMPTY)) {
                break;
            }
        }

        return $end;
    }

    /**
     * The items of a sequence one after the other, a non-capturing group
     * that does not repeat read as the items of its body.
     *
     * @return list<NodeInterface>
     */
    private static function items(NodeInterface $node): array
    {
        if ($node instanceof GroupNode && GroupType::NonCapturing === $node->type) {
            return self::items($node->child);
        }

        if (!$node instanceof SequenceNode) {
            return [$node];
        }

        $items = [];
        foreach ($node->children as $child) {
            array_push($items, ...self::items($child));
        }

        return $items;
    }

    /**
     * @param int $after what may come right after the node: a dot or "\N", "\R", "\s", or none of them
     * @param int $met   what, right after a repeat of the other, PCRE2 makes it possessive before
     */
    private function find(NodeInterface $node, int $after, int $met): ?QuantifierNode
    {
        if ($node instanceof QuantifierNode) {
            $repeated = $this->kind($node->node);
            if (self::LINE === $repeated || self::SEQUENCE === $repeated) {
                $other = self::LINE === $repeated ? self::SEQUENCE : self::LINE | self::SPACE;

                return (null === $node->bounds || $node->bounds->min !== $node->bounds->max) && 0 !== ($after & $other & $met) ? $node : null;
            }

            // A group counted several times is written as many times: a
            // copy ends before the next one, or before what follows them.
            return $this->find($node->node, $after | $this->leads($node->node), $met);
        }

        if ($node instanceof SequenceNode) {
            $found = null;
            foreach (array_reverse($node->children) as $child) {
                $found = $this->find($child, $after, $met) ?? $found;
                $leads = $this->leads($child);
                $after = 0 !== ($leads & self::EMPTY) ? $after | $leads : $leads;
            }

            return $found;
        }

        // What a lookaround holds ends where the lookaround ends.
        if (self::isLookaround($node)) {
            $after = 0;
        }

        foreach ($node->getChildren() as $child) {
            $found = $this->find($child, $after, $met);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What a match of the node may read first, and whether it may read
     * nothing; anything not read here may read nothing.
     */
    private function leads(NodeInterface $node): int
    {
        if ($node instanceof QuantifierNode) {
            $leads = $this->leads($node->node);

            return null === $node->bounds || 0 === $node->bounds->min ? $leads | self::EMPTY : $leads;
        }

        if ($node instanceof SequenceNode) {
            $leads = self::EMPTY;
            foreach ($node->children as $child) {
                $own = $this->leads($child);
                $leads |= $own;
                if (0 === ($own & self::EMPTY)) {
                    return $leads & ~self::EMPTY;
                }
            }

            return $leads;
        }

        if ($node instanceof AlternationNode) {
            $leads = 0;
            foreach ($node->alternatives as $alternative) {
                $leads |= $this->leads($alternative);
            }

            return $leads;
        }

        if ($node instanceof GroupNode && !self::isLookaround($node)) {
            return $this->leads($node->child);
        }

        if (($node instanceof LiteralNode && '' !== $node->value)
            || $node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof CharClassNode
            || $node instanceof ExtendedCharClassNode || $node instanceof UnicodePropNode || $node instanceof CharTypeNode || $node instanceof DotNode) {
            return $this->kind($node);
        }

        return self::EMPTY;
    }

    /**
     * A dot that leaves a newline out or "\N", "\R", "\s", or none of them.
     */
    private function kind(NodeInterface $node): int
    {
        if ($node instanceof DotNode) {
            return $this->dotsUnderS->offsetExists($node) ? 0 : self::LINE;
        }

        return $node instanceof CharTypeNode ? self::TYPES[$node->value] ?? 0 : 0;
    }

    /**
     * Notes the dots of the node "s" is in force for, and says whether it is
     * in force after the node: "(?s)" holds to the end of the group it
     * stands in, through the branches that follow. A conditional, a DEFINE
     * group and a script run end it as a group does.
     */
    private function noteDotsUnderS(NodeInterface $node, bool $underS, string $source): bool
    {
        if ($node instanceof DotNode && $underS) {
            $this->dotsUnderS[$node] = null;
        }

        $within = $underS;
        if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type) {
            $within = InlineFlags::read(InlineFlags::withoutAsciiOptions((string) $node->flags), InlineFlags::LETTERS.'r')?->inForce('s', $underS) ?? $underS;
            if (InlineFlags::setOptionsOnly($source, $node->startPosition)) {
                return $within;
            }
        }

        foreach ($node->getChildren() as $child) {
            $within = $this->noteDotsUnderS($child, $within, $source);
        }

        return $node instanceof GroupNode || $node instanceof ConditionalNode || $node instanceof DefineNode || $node instanceof ScriptRunNode ? $underS : $within;
    }

    private static function isLookaround(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }
}
