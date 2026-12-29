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

namespace PHPRegex\Optimizer;

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;

/**
 * What a member of a class matches whatever the program does: what it holds
 * under every locale, and what it may hold under one of them. Where Unicode
 * says what a character is, the two are the same.
 *
 * Elsewhere PHP builds the tables of "\w", "\s", the POSIX classes and "i"
 * from LC_CTYPE once a program calls setlocale(). ASCII reads the same in
 * every locale, but for "i" and "I", which Turkish does not pair. A byte past
 * it is of one of the kinds below, a letter in one locale and nothing in
 * another: the sets hold each of these bytes once per kind, so that "\W"
 * does not hold "\xE9" while "\w" holds what "[:alpha:]" does.
 *
 * @internal
 */
final class MemberReach
{
    /**
     * The classes a byte past ASCII may be of at once: a letter is a graphic
     * character, a graphic one is printable and a blank is a space.
     * "[:ascii:]" holds what is printable or a control character, which
     * PCRE2 asks the tables.
     */
    private const KINDS = [
        [],
        ['ascii', 'cntrl'],
        ['ascii', 'cntrl', 'space'],
        ['ascii', 'cntrl', 'space', 'blank'],
        ['space'],
        ['space', 'blank'],
        ['ascii', 'space', 'print'],
        ['ascii', 'space', 'blank', 'print'],
        ['ascii', 'print'],
        ['ascii', 'print', 'graph'],
        ['ascii', 'print', 'graph', 'punct'],
        ['ascii', 'print', 'graph', 'word', 'alnum', 'alpha'],
        ['ascii', 'print', 'graph', 'word', 'alnum', 'alpha', 'upper'],
        ['ascii', 'print', 'graph', 'word', 'alnum', 'alpha', 'lower'],
        ['ascii', 'print', 'graph', 'word', 'alnum', 'alpha', 'upper', 'lower'],
    ];

    private const ASCII = [0x00, 0x7F];

    private const PAST_ASCII = [0x80, 0xFF];

    /**
     * "I" and "i".
     */
    private const TURKISH = [[0x49, 0x49], [0x69, 0x69]];

    private function __construct(public readonly CharSet $held, public readonly CharSet $possible) {}

    /**
     * What matches the same under every locale.
     */
    public static function exactly(CharSet $set): self
    {
        return new self($set, $set);
    }

    /**
     * What a property matches for a release whose tables of Unicode are not
     * the ones asked: the same among the characters both read alike, and
     * nothing known of any other.
     *
     * @param CharSet $every every character, or every byte
     */
    public static function asFarAs(CharSet $set, CharSet $readAlike, CharSet $every): self
    {
        return new self($set->intersect($readAlike), $set->union($every->subtract($readAlike)));
    }

    /**
     * "[:ascii:]" or "[:^ascii:]" where Unicode says what a character is: no
     * property stands for them. PCRE2 asks the tables whether a character up
     * to U+00FF is of either, and "[:ascii:]" holds nothing past that one.
     */
    public static function ofAscii(CharSet $set): self
    {
        $asked = CharSet::range(...self::PAST_ASCII);

        return new self($set->subtract($asked), $set->union($asked));
    }

    /**
     * What a type, a POSIX class or a property matches, a byte at a time.
     *
     * @param CharSet $set what it matches under the locale the pattern is read for
     */
    public static function ofBytes(NodeInterface $member, CharSet $set, bool $caseless): self
    {
        $class = match (true) {
            $member instanceof PosixClassNode => $member->class,
            $member instanceof CharTypeNode => ['w' => 'word', 'W' => '^word', 's' => 'space', 'S' => '^space'][$member->value] ?? '',
            default => '',
        };
        $negated = str_starts_with($class, '^');
        $name = ltrim($class, '^');
        // The digits are of ASCII alone, and neither "\h", "\v" nor a
        // property is of a table.
        if (\in_array($name, ['', 'digit', 'xdigit'], true)) {
            return self::exactly(self::ofEveryKind($set));
        }

        if ($caseless && \in_array($name, ['upper', 'lower'], true)) {
            $name = 'alpha';
        }

        $ranges = $set->intersect(CharSet::range(...self::ASCII))->ranges;
        foreach (self::KINDS as $kind => $classes) {
            if (\in_array($name, $classes, true) !== $negated) {
                $ranges[] = self::ofKind($kind, ...self::PAST_ASCII);
            }
        }

        return self::exactly(CharSet::fromRanges($ranges));
    }

    /**
     * What a character or a range matches a byte at a time, or null for one
     * past ASCII under "i". "i" and "I" each match a byte past ASCII under
     * Turkish, and not the other.
     */
    public static function ofWritten(int $first, int $last, bool $caseless): ?self
    {
        $written = CharSet::range($first, $last);
        if (!$caseless) {
            return self::exactly(self::ofEveryKind($written));
        }

        if ($last > self::ASCII[1]) {
            return null;
        }

        $possible = self::inBothCases($first, $last);
        $turkish = CharSet::fromRanges(self::TURKISH);
        $unpaired = $possible->intersect($turkish);
        if ($unpaired->isEmpty()) {
            return self::exactly($possible);
        }

        return new self(
            $possible->subtract($unpaired)->union($written->intersect($turkish)),
            $possible->union(self::ofEveryKind(CharSet::range(...self::PAST_ASCII))),
        );
    }

    /**
     * The characters between two of ASCII, their letters in both cases.
     */
    public static function inBothCases(int $first, int $last): CharSet
    {
        return CharSet::fromRanges([
            [$first, $last],
            [max($first, 0x41) + 0x20, min($last, 0x5A) + 0x20],
            [max($first, 0x61) - 0x20, min($last, 0x7A) - 0x20],
        ]);
    }

    private static function ofEveryKind(CharSet $bytes): CharSet
    {
        $ranges = $bytes->intersect(CharSet::range(...self::ASCII))->ranges;
        foreach ($bytes->intersect(CharSet::range(...self::PAST_ASCII))->ranges as [$first, $last]) {
            foreach (array_keys(self::KINDS) as $kind) {
                $ranges[] = self::ofKind($kind, $first, $last);
            }
        }

        return CharSet::fromRanges($ranges);
    }

    /**
     * Where the sets hold some bytes past ASCII of one kind.
     *
     * @return array{int, int}
     */
    private static function ofKind(int $kind, int $first, int $last): array
    {
        return [($kind << 8) + $first, ($kind << 8) + $last];
    }
}
