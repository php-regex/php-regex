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

namespace PHPRegex\Tests\Support;

/**
 * Pairs of small patterns that hold lookarounds, word boundaries, anchors,
 * atomic groups and possessive quantifiers, drawn from a seed: the second is
 * the first with one part spelled otherwise, which keeps the matches or not.
 * One seed draws the same pairs on every PHP. A lookbehind may hold branches
 * of more than one length, which compile from PCRE2 10.43: a check passes
 * over the pairs the running engine does not compile.
 */
final class ConditionPatterns
{
    private const ATOMS = ['a', 'b', 'a', 'b', '-', '[ab]', '[^a]', '\w', '.', '(?:b)', '(?:a|b)'];

    private const ANCHORS = ['\b', '\B', '^', '$', '\A', '\z', '\Z', '(?m:^)', '(?m:$)'];

    private const QUANTIFIERS = ['*', '+', '?', '{2}', '{1,2}', '*?', '+?', '??', '*+', '++', '?+', '{1,2}+'];

    /**
     * What a group is repeated by where the repeat keeps what it matched.
     */
    private const KEPT = ['++', '?+', '{1}+', '{1,2}+'];

    /**
     * Lookbehinds with a branch of one length and one of more.
     */
    private const VARYING = ['a|b{1,2}', 'b{1,2}|a', '(?:a|b{1,2})', '-|ab?', 'b|a|[ab]{1,2}'];

    /**
     * What a part may be spelled as instead, whether the matches stay or not.
     */
    private const SPELLINGS = [
        ['(?:', '(?>'], ['(?>', '(?:'], ['++', '+'], ['*+', '*'], ['?+', '?'], ['+?', '+'],
        ['\b', '(?:(?<!\w)(?=\w)|(?<=\w)(?!\w))'], ['\b', '(?!\B)'], ['\B', '(?!\b)'],
        ['\z', '(?![\s\S])'], ['\Z', '(?=\n?\z)'], ['(?m:$)', '(?![^\n])'], ['(?m:^)', '(?<![^\n])'], ['\A', '(?<![\s\S])'],
        ['(?=', '(?!'], ['(?!', '(?='], ['(?<=', '(?<!'], ['[ab]', '(?:a|b)'], ['\w', '[ab]'],
        ['a', '(?=a)a'], ['b', 'b(?<=b)'], ['a', '(?!-)a'], ['a', 'b'], ['b', '[ab]'],
        ['(?:b)', 'b'], ['b', '(?:b)'], ['a', '(?:a)'], ['(?:a|b)', '[ab]'], ['[ab]', '(?:a|b)'], ['{1}+', ''],
        ['a|b{1,2}', 'b{1,2}|a'], ['b{1,2}|a', 'a|b{1,2}'], ['(?:a|b{1,2})', 'a|b{1,2}'],
    ];

    public function __construct(private int $state) {}

    /**
     * @return iterable<array{left: string, right: string, letters: string}>
     */
    public function pairs(int $count): iterable
    {
        while ($count > 0) {
            $left = $this->part(3, false);
            $right = $this->respelled($left);
            if ($left === $right || \strlen($right) > 60) {
                continue;
            }

            $flags = 0 === $this->below(5) ? 'm' : '';
            $lines = '' !== $flags || str_contains($left.$right, '$') || str_contains($left.$right, '^)') || str_contains($left.$right, '\Z') || str_contains($left.$right, '\n');
            $count--;

            yield ['left' => '/'.$left.'/'.$flags, 'right' => '/'.$right.'/'.$flags, 'letters' => $lines ? "ab\n" : 'ab-'];
        }
    }

    private function part(int $depth, bool $behind): string
    {
        $drawn = $this->below(100);
        if (0 === $depth || $drawn < 25) {
            return $this->pick(self::ATOMS);
        }

        $depth--;

        // Of one length in a lookbehind, which every PCRE2 compiles.
        return match (true) {
            $drawn < 50 => $this->part($depth, $behind).$this->part($depth, $behind),
            $drawn < 58 => $behind ? '(?:a|b)' : '(?:'.$this->part($depth, false).'|'.$this->part($depth, false).')',
            $drawn < 67 => $behind ? $this->pick(self::ATOMS) : $this->repeat(),
            $drawn < 73 => $behind ? $this->pick(self::ATOMS) : '(?>'.$this->part($depth, false).')',
            $drawn < 81 => $behind ? $this->pick(self::ATOMS) : $this->kept($depth),
            $drawn < 83 => $behind ? $this->pick(self::ATOMS) : '('.$this->part($depth, false).')',
            $drawn < 89 => $this->pick(self::ANCHORS),
            $drawn < 94 => $this->pick(['(?=', '(?!']).$this->part(min($depth, 1), $behind).')',
            $drawn < 98 => $this->pick(['(?<=', '(?<!']).$this->part(min($depth, 1), true).')',
            default => $this->pick(['(?<=', '(?<!']).$this->pick(self::VARYING).')',
        };
    }

    private function repeat(): string
    {
        return $this->pick(self::ATOMS).$this->pick(self::QUANTIFIERS);
    }

    /**
     * A group that keeps what it matched, a repeat in its first branch and
     * often nothing in the second.
     */
    private function kept(int $depth): string
    {
        $branches = $this->repeat().$this->pick(['', $this->part($depth, false)]).'|'.$this->pick(['', '', $this->part($depth, false)]);

        return 0 === $this->below(3) ? '(?:'.$branches.')'.$this->pick(self::KEPT) : '(?>'.$branches.')';
    }

    private function respelled(string $pattern): string
    {
        [$part, $other] = $this->pick(self::SPELLINGS);
        $places = substr_count($pattern, $part);
        if (0 === $places) {
            return $pattern;
        }

        $at = -1;
        for ($place = $this->below($places); $place >= 0; $place--) {
            $at = (int) strpos($pattern, $part, $at + 1);
        }

        return substr_replace($pattern, $other, $at, \strlen($part));
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $among
     *
     * @return T
     */
    private function pick(array $among): mixed
    {
        return $among[$this->below(\count($among))];
    }

    private function below(int $count): int
    {
        $this->state = ($this->state * 1103515245 + 12345) & 0x7FFFFFFF;

        return ($this->state >> 8) % $count;
    }
}
