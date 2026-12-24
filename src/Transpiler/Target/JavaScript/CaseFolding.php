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

namespace PHPRegex\Transpiler\Target\JavaScript;

use PHPRegex\Parser\Hir\CharSet;

/**
 * The characters JavaScript reads alike under "iu": those of one simple case
 * folding, as "k", "K" and the Kelvin sign.
 *
 * @internal
 */
final class CaseFolding
{
    /**
     * Past the last character that has a case.
     */
    private const END = 0x20000;

    /**
     * The characters read alike, by what they fold to.
     *
     * @var array<int, list<int>>
     */
    private readonly array $alike;

    /**
     * @param CharSet $unassigned the characters PCRE2 does not have yet, of a
     *                            version of Unicode past its own: no set can
     *                            hold them, so none leaves out a case there
     */
    public function __construct(CharSet $unassigned)
    {
        $alike = [];
        for ($block = 0; $block < self::END; $block += 0x100) {
            if ($block >= 0xD800 && $block < 0xE000) {
                continue;
            }

            $codePoints = pack('N*', ...range($block, $block + 0xFF));
            $folded = mb_convert_encoding(mb_convert_case(mb_convert_encoding($codePoints, 'UTF-8', 'UCS-4BE'), \MB_CASE_FOLD_SIMPLE, 'UTF-8'), 'UCS-4BE', 'UTF-8');
            if ($folded === $codePoints) {
                continue;
            }

            /** @var array<int, int> $folds */
            $folds = unpack('N*', $folded);
            foreach ($folds as $index => $fold) {
                $codePoint = $block + $index - 1;
                if ($fold !== $codePoint && !$unassigned->contains($codePoint)) {
                    $alike[$fold] ??= $unassigned->contains($fold) ? [] : [$fold];
                    $alike[$fold][] = $codePoint;
                }
            }
        }

        $this->alike = $alike;
    }

    /**
     * The characters the set holds that are read alike with one it leaves
     * out, and those: none where JavaScript reads the set as it is.
     */
    public function splitBy(CharSet $set): CharSet
    {
        $split = [];
        foreach ($this->alike as $characters) {
            $held = array_filter($characters, $set->contains(...));
            if ([] !== $held && \count($held) < \count($characters)) {
                foreach ($characters as $character) {
                    $split[] = [$character, $character];
                }
            }
        }

        return CharSet::fromRanges($split);
    }
}
