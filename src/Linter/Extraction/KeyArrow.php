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

namespace PHPRegex\Linter\Extraction;

/**
 * Tells the "=>" after the key of an array item, or after the conditions of
 * a match arm, from the ones the key holds.
 *
 * An arrow function owns the "=>" before its body, and a yield the one after
 * its operand: "[fn () => 1]" and "[yield 1 => 2]" are items without a key,
 * "[$x ? fn () => 1 : 2 => '/a/']" one whose key is the ternary. The operand
 * of a yield ends where PHP ends it, at the ":" of a ternary around it, at an
 * "and", an "or" or an "xor", or at a comma.
 *
 * It is given each token of the item in turn, those inside a bracket left
 * out, and is one item's, or one list's as a comma starts it again.
 *
 * @internal
 */
final class KeyArrow
{
    /**
     * What is open before the token, the innermost last: true for a yield
     * whose "=>" may still come, false for a ternary whose ":" will.
     *
     * @var list<bool>
     */
    private array $open = [];

    /**
     * Whether the token is between "fn" and its "=>", or "function" and its
     * body: a "?" or a ":" there is of its return type.
     */
    private bool $inSignature = false;

    private bool $followsYield = false;

    /**
     * Whether the token is the "=>" that ends the key.
     *
     * @param array{0: int, 1: string, 2?: int}|string $token
     */
    public function isAt(array|string $token): bool
    {
        if (PhpTokens::isIgnorable($token)) {
            return false;
        }

        $kind = \is_array($token) ? $token[0] : $token;
        $followsYield = $this->followsYield;
        $this->followsYield = \T_YIELD === $kind;

        if ($this->inSignature) {
            $this->inSignature = \T_DOUBLE_ARROW !== $kind && '{' !== $kind;

            return false;
        }

        switch ($kind) {
            case \T_FN:
            case \T_FUNCTION:
                $this->inSignature = true;

                return false;

            case \T_YIELD:
            case '?':
                $this->open[] = '?' !== $kind;

                return false;

            case ':':
                do {
                    $ended = array_pop($this->open);
                } while (true === $ended);

                return false;

            case \T_LOGICAL_AND:
            case \T_LOGICAL_OR:
            case \T_LOGICAL_XOR:
                while (true === end($this->open)) {
                    array_pop($this->open);
                }

                return false;

            case ',':
                $this->open = [];

                return false;

            case \T_DOUBLE_ARROW:
                // A yield with no operand has no "=>" of its own.
                if ($followsYield) {
                    array_pop($this->open);
                }

                return true !== array_pop($this->open);

            default:
                return false;
        }
    }
}
