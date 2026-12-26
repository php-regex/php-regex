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

namespace PHPRegex\Redos\Backtrack;

/**
 * What PHP answers on the text of an attack, under a backtrack limit.
 *
 * @internal
 */
enum AttackAnswer
{
    /**
     * The search ends by itself, with a match or without.
     */
    case Ends;

    /**
     * It is stopped at the backtrack limit.
     */
    case GivenUp;

    /**
     * It is stopped at the recursion limit, or at the end of the stack of
     * the JIT.
     */
    case OutOfRoom;
}
