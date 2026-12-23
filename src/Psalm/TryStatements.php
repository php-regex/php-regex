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

namespace PHPRegex\Psalm;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Stmt\TryCatch;
use Psalm\Codebase;
use Psalm\Context;

/**
 * What a throw leaves of $matches in a catch and in a finally.
 *
 * Psalm 7.38 and earlier give a catch and a finally what a variable held
 * before the try and at its end, never what it held where a statement of
 * the try threw: there a preg_* call may have left the shape the plugin
 * asserts where it is true, or the [] it asserts where it is false, which
 * the end of the try may not hold. As a catch or a finally starts, and past
 * a try whose catch is empty, each variable a call of the try wrote holds
 * every type the plugin gave it there, beside the type Psalm kept. A throw
 * in a catch reaches the finally of its own try as well. Psalm 7.39 and
 * later read the types at the throw themselves: what they keep holds these
 * already. A call in a closure of the try that takes the variable by
 * reference writes it too: the closure leaves it with what the call left
 * where it threw (ClosureReferences), which the end of the try then holds.
 *
 * @internal
 */
final class TryStatements
{
    /**
     * The first statement of a catch or of a finally, and the calls a throw
     * may come there from; null until a try is read.
     *
     * @var \WeakMap<Node, list<FuncCall>>|null
     */
    private static ?\WeakMap $entered = null;

    /**
     * The try statements with an empty catch, and the calls of their try;
     * null until one is read.
     *
     * @var \WeakMap<TryCatch, list<FuncCall>>|null
     */
    private static ?\WeakMap $passed = null;

    /**
     * Reads where a throw from a call of the try statement may go, before
     * Psalm analyses the statement. A call in a function written there
     * writes a variable of that function.
     */
    public static function within(TryCatch $try): void
    {
        $calls = LoopConditions::callsOf($try->stmts);
        $caught = [];
        foreach ($try->catches as $catch) {
            $caught = [...$caught, ...LoopConditions::callsOf($catch->stmts)];
            if ([] === $catch->stmts) {
                $passed = self::$passed ??= new \WeakMap();
                $passed[$try] = $calls;
            } else {
                $entered = self::$entered ??= new \WeakMap();
                $entered[$catch->stmts[0]] = $calls;
            }
        }

        if (null !== $try->finally && [] !== $try->finally->stmts) {
            $entered = self::$entered ??= new \WeakMap();
            $entered[$try->finally->stmts[0]] = [...$calls, ...$caught];
        }
    }

    /**
     * Where the statement starts a catch or a finally, each variable a
     * call that may throw there wrote holds what the call left it with.
     */
    public static function enter(Node $statement, Context $context, Codebase $codebase): void
    {
        $calls = null === self::$entered ? null : self::$entered[$statement] ?? null;
        if (null !== $calls) {
            LoopConditions::holdWhatTheyLeft($calls, $context, $codebase);
        }
    }

    /**
     * Past a try statement an empty catch goes on from, each variable a
     * call of the try wrote holds what the call left it with.
     */
    public static function leave(TryCatch $try, Context $context, Codebase $codebase): void
    {
        $calls = null === self::$passed ? null : self::$passed[$try] ?? null;
        if (null !== $calls) {
            LoopConditions::holdWhatTheyLeft($calls, $context, $codebase);
        }
    }
}
