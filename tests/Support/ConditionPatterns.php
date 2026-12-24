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
 * One seed draws the same pairs on every PHP.
 */
final class ConditionPatterns
{
    private const ATOMS = ['a', 'b', 'a', 'b', '-', '[ab]', '[^a]', '\w', '.'];

    private const ANCHORS = ['\b', '\B', '^', '$', '\A', '\z', '\Z', '(?m:^)', '(?m:$)'];

    private const QUANTIFIERS = ['*', '+', '?', '{2}', '{1,2}', '*?', '+?', '??', '*+', '++', '?+', '{1,2}+'];

    /**
     * What a part may be spelled as instead, whether the matches stay or not.
     */
    private const SPELLINGS = [
        ['(?:', '(?>'], ['(?>', '(?:'], ['++', '+'], ['*+', '*'], ['?+', '?'], ['+?', '+'],
        ['\b', '(?:(?<!\w)(?=\w)|(?<=\w)(?!\w))'], ['\b', '(?!\B)'], ['\B', '(?!\b)'],
        ['\z', '(?![\s\S])'], ['\Z', '(?=\n?\z)'], ['(?m:$)', '(?![^\n])'], ['(?m:^)', '(?<![^\n])'], ['\A', '(?<![\s\S])'],
        ['(?=', '(?!'], ['(?!', '(?='], ['(?<=', '(?<!'], ['[ab]', '(?:a|b)'], ['\w', '[ab]'],
        ['a', '(?=a)a'], ['b', 'b(?<=b)'], ['a', '(?!-)a'], ['a', 'b'], ['b', '[ab]'],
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
            $drawn < 55 => $this->part($depth, $behind).$this->part($depth, $behind),
            $drawn < 65 => $behind ? '(?:a|b)' : '(?:'.$this->part($depth, false).'|'.$this->part($depth, false).')',
            $drawn < 75 => $behind ? $this->pick(self::ATOMS) : $this->pick(self::ATOMS).$this->pick(self::QUANTIFIERS),
            $drawn < 82 => $behind ? $this->pick(self::ATOMS) : '(?>'.$this->part($depth, false).')',
            $drawn < 84 => $behind ? $this->pick(self::ATOMS) : '('.$this->part($depth, false).')',
            $drawn < 90 => $this->pick(self::ANCHORS),
            $drawn < 96 => $this->pick(['(?=', '(?!']).$this->part(min($depth, 1), $behind).')',
            default => $this->pick(['(?<=', '(?<!']).$this->part(min($depth, 1), true).')',
        };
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
