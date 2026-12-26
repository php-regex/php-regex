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

namespace PHPRegex\Automata\Match;

use PHPRegex\Automata\Support\WorkBudget;
use PHPRegex\Parser\Hir\CharSet;

/**
 * The characters worth reading on a subject two automata run on: one for
 * each class of characters that every set of both treats alike, however
 * many ranges the class spreads over.
 *
 * @internal
 */
final class Symbols
{
    /**
     * @var list<int>
     */
    private readonly array $all;

    /**
     * @var array<int, array<int, true>> the symbols each set holds, by the number of the set
     */
    private array $held = [];

    /**
     * @var array{array<int, int>, array<int, int>} the number of the set each character state reads, by automaton
     */
    private array $setOf = [[], []];

    /**
     * @var array<string, list<int>> the answers of apart(), by the numbers of the sets
     */
    private array $apart = [];

    /**
     * @param array{PriorityNfa, PriorityNfa} $automata
     */
    public function __construct(array $automata, private readonly WorkBudget $budget)
    {
        $numbers = [];
        $sets = [];
        foreach ($automata as $side => $nfa) {
            foreach ($nfa->sets as $state => $set) {
                $number = $numbers[$set->key()] ??= \count($numbers);
                $this->setOf[$side][$state] = $number;
                $sets[$number] ??= $set;
            }
        }

        $universe = CharSet::universe($automata[0]->unicode);
        $bounds = [];
        foreach ([$universe, ...$sets] as $set) {
            foreach ($set->ranges as [$from, $to]) {
                $budget->consume();
                $bounds[$from] = true;
                $bounds[$to + 1] = true;
            }
        }
        $bounds = array_keys($bounds);
        sort($bounds);

        // Reserve the membership work before constructing any signatures.
        // Sparse signatures retain only the sets a character belongs to;
        // their total size is bounded by this work as well.
        $budget->consume((\count($bounds) - 1) * \count($sets));

        // The sets a character belongs to name its class; the first printable
        // character of the class stands for it.
        $symbols = [];
        for ($index = 0, $count = \count($bounds) - 1; $index < $count; $index++) {
            $symbol = CharSet::range($bounds[$index], $bounds[$index + 1] - 1)->intersect($universe)->representative();
            if (null === $symbol) {
                continue;
            }

            $signature = '';
            foreach ($sets as $number => $set) {
                if ($set->contains($symbol)) {
                    $signature .= ':'.$number;
                }
            }

            if (!isset($symbols[$signature]) || (!self::printable($symbols[$signature]) && self::printable($symbol))) {
                $symbols[$signature] = $symbol;
            }
        }

        $symbols = array_values($symbols);
        sort($symbols);
        $this->all = $symbols;

        foreach ($sets as $number => $set) {
            $this->held[$number] = array_fill_keys(array_filter($symbols, $set->contains(...)), true);
        }
    }

    /**
     * Whether a character state reads the symbol.
     */
    public function reads(int $side, int $state, int $symbol): bool
    {
        return isset($this->held[$this->setOf[$side][$state]][$symbol]);
    }

    /**
     * The symbols that lead somewhere of their own from these character
     * states: two that all of them read alike lead to the same next
     * configuration, so the first stands for both.
     *
     * @param iterable<array{int, int}> $waiting the automaton and the state
     *
     * @return list<int>
     */
    public function apart(iterable $waiting): array
    {
        $sets = [];
        foreach ($waiting as [$side, $state]) {
            $sets[$this->setOf[$side][$state]] = true;
        }
        ksort($sets);

        $key = implode(',', array_keys($sets));
        if (isset($this->apart[$key])) {
            return $this->apart[$key];
        }

        $symbols = [];
        foreach ($this->all as $symbol) {
            $this->budget->consume(\count($sets) + 1);
            $signature = '';
            foreach (array_keys($sets) as $number) {
                if (isset($this->held[$number][$symbol])) {
                    $signature .= ':'.$number;
                }
            }
            $symbols[$signature] ??= $symbol;
        }

        return $this->apart[$key] = array_values($symbols);
    }

    private static function printable(int $codePoint): bool
    {
        return $codePoint >= 0x20 && $codePoint <= 0x7E;
    }
}
