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
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Stmt\VirtualWhile;

/**
 * What a closure that takes $matches by reference leaves of it in the scope
 * it is written in.
 *
 * Psalm reads the body of a closure that takes a variable by reference as
 * the body of a loop of its own, and gives the scope the type the variable
 * has where that loop ends. Psalm 7.34 and earlier read no return and no
 * throw of the body there: where a call of the body returned 0 and the
 * closure returned or threw, the scope, and a catch of the throw, read the
 * [] the plugin asserts where the call returned 1 and the body went on, or
 * the shape where it returned 0. Past the body of a closure that returns or
 * throws, each variable a call of the body wrote holds every type the
 * plugin gave it there, beside the type Psalm kept: the scope reads the
 * variables the closure takes by reference from it. A closure that neither
 * returns nor throws leaves what its body ends with, and Psalm 7.35 and
 * later read the types where the closure returns or throws themselves.
 *
 * @internal
 */
final class ClosureReferences
{
    /**
     * The name Psalm gives the condition of the loop it reads the body of
     * such a closure as, followed by the offset of the closure.
     */
    private const BODY = '__tmp_byref_closure_if__';

    /**
     * Past the loop Psalm reads the body of a closure that takes a variable
     * by reference as, each variable a call of the body wrote holds what
     * the call left it with, where the body returns or throws.
     */
    public static function leave(While_ $loop, Context $context, Codebase $codebase): void
    {
        if (!$loop instanceof VirtualWhile || !$loop->cond instanceof VirtualVariable || !\is_string($loop->cond->name) || !str_starts_with($loop->cond->name, self::BODY) || PsalmInternals::readsClosureExits()) {
            return;
        }

        $finder = new NodeFinder();
        $enclosed = $finder->find($finder->findInstanceOf($loop->stmts, FunctionLike::class), static fn (Node $node): bool => $node instanceof Return_ || $node instanceof Throw_);
        $exits = array_filter($finder->find($loop->stmts, static fn (Node $node): bool => $node instanceof Return_ || $node instanceof Throw_), static fn (Node $exit): bool => !\in_array($exit, $enclosed, true));
        if ([] !== $exits) {
            LoopConditions::holdWhatTheyLeft(LoopConditions::callsOf($loop->stmts), $context, $codebase);
        }
    }
}
