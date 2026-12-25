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

namespace PHPRegex\Symfony\Security;

/**
 * The texts every path a rule takes starts with, one or the other.
 *
 * They are kept in the order of their bytes, without the ones that start
 * with another of the list, which say nothing more: a text that starts with
 * one of another list then comes right after it once both are merged, and
 * two rules are told apart in one pass over their texts.
 *
 * @internal
 */
final class PathPrefixes
{
    /**
     * @var list<string>
     */
    private readonly array $texts;

    /**
     * @param list<string> $texts none when they are not known
     */
    public function __construct(array $texts)
    {
        sort($texts, \SORT_STRING);
        $kept = [];
        $last = null;
        foreach ($texts as $text) {
            if (null === $last || !str_starts_with($text, $last)) {
                $kept[] = $last = $text;
            }
        }

        $this->texts = $kept;
    }

    /**
     * Whether no path is one of both rules, told by those texts alone: none
     * of one starts with one of the other's, nor the other way round. False
     * says nothing.
     */
    public function startApartFrom(self $other): bool
    {
        $i = $j = 0;
        while (isset($this->texts[$i], $other->texts[$j])) {
            $one = $this->texts[$i];
            $two = $other->texts[$j];
            if (str_starts_with($one, $two) || str_starts_with($two, $one)) {
                return false;
            }

            strcmp($one, $two) < 0 ? $i++ : $j++;
        }

        return [] !== $this->texts && [] !== $other->texts;
    }
}
