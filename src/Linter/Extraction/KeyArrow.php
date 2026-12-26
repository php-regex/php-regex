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
 * "and", an "or" or an "xor", or at a comma; a yield has none before a token
 * no expression starts with, and is then the operand of what follows:
 * "[yield ? 1 : 2 => '/a/']" has a key too.
 *
 * It is given each token of the item in turn, those inside a bracket left
 * out, and is one item's, or one list's as a comma starts it again.
 *
 * @internal
 */
final class KeyArrow
{
    /**
     * A yield whose "=>" may still come, a ternary whose ":" will, and what
     * runs on past an "and", the body of an arrow function or what a throw
     * or an include is given.
     */
    private const YIELD = 'yield';

    private const TERNARY = '?';

    private const BODY = 'body';

    /**
     * The tokens that come after an expression and start none: a yield
     * before one of them has no operand. The "+", the "-" and the brackets
     * start one.
     */
    private const AFTER_AN_EXPRESSION = [
        '?' => true, ':' => true, ',' => true, '.' => true, '*' => true, '/' => true, '%' => true, '<' => true, '>' => true, '|' => true, '^' => true,
        \T_COALESCE => true, \T_POW => true, \T_SL => true, \T_SR => true, \T_SPACESHIP => true, \T_INSTANCEOF => true,
        \T_IS_EQUAL => true, \T_IS_NOT_EQUAL => true, \T_IS_IDENTICAL => true, \T_IS_NOT_IDENTICAL => true, \T_IS_SMALLER_OR_EQUAL => true, \T_IS_GREATER_OR_EQUAL => true,
        \T_BOOLEAN_AND => true, \T_BOOLEAN_OR => true, \T_LOGICAL_AND => true, \T_LOGICAL_OR => true, \T_LOGICAL_XOR => true,
        \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG => true, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG => true, \T_DOUBLE_ARROW => true,
    ];

    /**
     * What is open before the token, the innermost last.
     *
     * @var list<self::YIELD|self::TERNARY|self::BODY>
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
        // The "|>" of PHP 8.5 has no constant before it.
        if ($this->followsYield && (isset(self::AFTER_AN_EXPRESSION[$kind]) || (\is_array($token) && '|>' === $token[1]))) {
            array_pop($this->open);
        }
        $this->followsYield = \T_YIELD === $kind;

        if ($this->inSignature) {
            $this->inSignature = \T_DOUBLE_ARROW !== $kind && '{' !== $kind;
            if (\T_DOUBLE_ARROW === $kind) {
                $this->open[] = self::BODY;
            }

            return false;
        }

        switch ($kind) {
            case \T_FN:
            case \T_FUNCTION:
                $this->inSignature = true;

                return false;

            case \T_YIELD:
                $this->open[] = self::YIELD;

                return false;

            case \T_THROW:
            case \T_INCLUDE:
            case \T_INCLUDE_ONCE:
            case \T_REQUIRE:
            case \T_REQUIRE_ONCE:
                $this->open[] = self::BODY;

                return false;

            case '?':
                $this->open[] = self::TERNARY;

                return false;

            case ':':
                do {
                    $ended = array_pop($this->open);
                } while (null !== $ended && self::TERNARY !== $ended);

                return false;

            case \T_LOGICAL_AND:
            case \T_LOGICAL_OR:
            case \T_LOGICAL_XOR:
                while (self::YIELD === end($this->open)) {
                    array_pop($this->open);
                }

                return false;

            case ',':
                $this->open = [];

                return false;

            case \T_DOUBLE_ARROW:
                do {
                    $owner = array_pop($this->open);
                } while (self::BODY === $owner);

                return self::YIELD !== $owner;

            default:
                return false;
        }
    }
}
