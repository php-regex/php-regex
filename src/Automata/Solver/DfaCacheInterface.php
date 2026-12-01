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

namespace PHPRegex\Automata\Solver;

use PHPRegex\Automata\Model\Dfa;

/**
 * Where compiled DFAs are kept between questions, in the words of the tree
 * cache: an automaton is written under a key and loaded back.
 */
interface DfaCacheInterface
{
    /**
     * The automaton stored under the key, or null on a miss.
     */
    public function load(string $key): ?Dfa;

    public function write(string $key, Dfa $dfa): void;
}
