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
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\ErrorSuppress;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * What a preg_* call in the condition of a loop leaves of its $matches once
 * the loop is behind.
 *
 * A loop ends where its condition is false. Past a while or a for, Psalm
 * keeps of a variable written in the condition the type it has at the end
 * of the body, where the condition held: the shape the plugin asserts where
 * preg_match() returned 1, although the call that ended the loop left [].
 * Psalm narrows that type by the negation of the condition where the
 * condition is one operand, and not on every release.
 *
 * Past the loop, the variable holds what the call leaves where the
 * condition is false: [] past "while (preg_match(…))", the shape past
 * "while (!preg_match(…))". Past any other condition, as
 * "preg_match(…) && $i < 2", and past a loop a break may leave, the call
 * may have left either, and the variable holds both beside the type Psalm
 * kept; another preg_* call of the condition that writes the variable may
 * have been the last to run, and the type Psalm gave the variable after it
 * goes beside them. Where the call runs each time the condition is read and
 * writes the variable last, and nothing else leaves the loop, the type
 * Psalm kept adds nothing, and goes (writesLast()). A variable Psalm holds
 * for undefined past the loop stays so, and one no call of the condition is
 * typed for is Psalm's.
 *
 * A throw leaves a loop as a break does, with what its body held, and
 * Psalm gives a catch and a finally what a variable held before the try
 * and at its end, never what the statement that threw left. Past a loop
 * written inside a try statement, the variable holds either as well
 * (within()): one side alone would be all a catch reads of it.
 *
 * @internal
 */
final class LoopConditions
{
    /**
     * The nodes of an operand that writes no array.
     */
    private const KEEPING_ARRAYS = [
        ArrayDimFetch::class,
        BinaryOp::class,
        BooleanNot::class,
        ClassConstFetch::class,
        ConstFetch::class,
        Empty_::class,
        Identifier::class,
        Isset_::class,
        Name::class,
        PostDec::class,
        PostInc::class,
        PreDec::class,
        PreInc::class,
        PropertyFetch::class,
        Scalar::class,
        UnaryMinus::class,
        Variable::class,
    ];

    /**
     * The loops written inside a try statement; null until one is read.
     *
     * @var \WeakMap<Node, true>|null
     */
    private static ?\WeakMap $inATry = null;

    /**
     * The preg_* calls that write a variable as their $matches, each with
     * the id of the variable, the type Psalm gave it after the call, and,
     * where the plugin types it, its type where the call is true and where
     * it is false; null until one is read.
     *
     * @var \WeakMap<FuncCall, array{string, Union, Union|null, Union|null}>|null
     */
    private static ?\WeakMap $written = null;

    /**
     * The call wrote the variable, which Psalm gave the type $written.
     * Whatever an earlier pass over the call typed goes.
     */
    public static function wrote(FuncCall $call, string $variable, Union $written): void
    {
        $calls = self::$written ??= new \WeakMap();
        $calls[$call] = [$variable, $written, null, null];
    }

    /**
     * The plugin types the variable the call wrote: where the call is
     * true, it holds $whereTrue, and where it is false, $whereFalse, or
     * the type Psalm gave it where the plugin knows none.
     */
    public static function typed(FuncCall $call, Union $whereTrue, ?Union $whereFalse = null): void
    {
        $known = null === self::$written ? null : self::$written[$call] ?? null;
        if (null !== self::$written && null !== $known) {
            self::$written[$call] = [$known[0], $known[1], $whereTrue, $whereFalse ?? $known[1]];
        }
    }

    /**
     * The plugin types nothing from the call, which is compared with
     * something: what it wrote is Psalm's to type.
     */
    public static function leftToPsalm(FuncCall $call): void
    {
        $known = null === self::$written ? null : self::$written[$call] ?? null;
        if (null !== self::$written && null !== $known) {
            self::$written[$call] = [$known[0], $known[1], null, null];
        }
    }

    /**
     * The variable the call wrote, and every type the plugin gave it there:
     * what it holds where the call is true, and where it is false. Null
     * where the plugin typed nothing of it.
     *
     * @return array{string, Union}|null
     */
    public static function left(FuncCall $call, Codebase $codebase): ?array
    {
        $known = null === self::$written ? null : self::$written[$call] ?? null;
        if (null === $known || null === $known[2] || null === $known[3]) {
            return null;
        }

        return [$known[0], Type::combineUnionTypes($known[2], $known[3], $codebase)];
    }

    /**
     * Each variable one of the calls wrote holds, beside the type Psalm
     * kept, every type the plugin gave it there.
     *
     * @param list<FuncCall> $calls
     */
    public static function holdWhatTheyLeft(array $calls, Context $context, Codebase $codebase): void
    {
        foreach ($calls as $call) {
            $left = self::left($call, $codebase);
            $kept = null === $left ? null : $context->vars_in_scope[$left[0]] ?? null;
            if (null !== $left && null !== $kept) {
                // The variable Psalm kept, its data flow included, holding the types the call left.
                $context->vars_in_scope[$left[0]] = $kept->setTypes(Type::combineUnionTypes($kept, $left[1], $codebase)->getAtomicTypes());
            }
        }
    }

    /**
     * The calls of the statements, but those of a function written there,
     * which write a variable of that function: what a closure leaves of a
     * variable it takes by reference is Psalm's, and ClosureReferences'.
     *
     * @param array<Node> $statements
     *
     * @return list<FuncCall>
     */
    public static function callsOf(array $statements): array
    {
        $finder = new NodeFinder();
        $enclosed = $finder->findInstanceOf($finder->findInstanceOf($statements, FunctionLike::class), FuncCall::class);

        return array_values(array_filter($finder->findInstanceOf($statements, FuncCall::class), static fn (FuncCall $call): bool => !\in_array($call, $enclosed, true)));
    }

    /**
     * The loops of the try statement, those of its catch and finally
     * blocks and of the functions written in it included, are loops a throw
     * may leave. Read before Psalm analyses the statement.
     */
    public static function within(TryCatch $try): void
    {
        $loops = self::$inATry ??= new \WeakMap();
        foreach ((new NodeFinder())->find($try, static fn (Node $node): bool => $node instanceof While_ || $node instanceof For_ || $node instanceof Do_) as $loop) {
            $loops[$loop] = true;
        }
    }

    /**
     * Gives each variable a call of the loop's condition is typed for what
     * the calls leave where the loop ends, in the context Psalm goes on
     * with.
     */
    public static function leave(Do_|For_|While_ $loop, Context $context, Codebase $codebase): void
    {
        $conditions = $loop instanceof For_ ? $loop->cond : [$loop->cond];
        $finder = new NodeFinder();
        // A call inside a closure of the condition writes a variable of the closure.
        $enclosed = $finder->findInstanceOf($finder->findInstanceOf($conditions, FunctionLike::class), FuncCall::class);
        $writers = [];
        $typed = [];
        foreach (null === self::$written ? [] : $finder->findInstanceOf($conditions, FuncCall::class) as $call) {
            $known = self::$written[$call] ?? null;
            if (null !== $known && !\in_array($call, $enclosed, true)) {
                $writers[$known[0]][] = [$call, $known[1], $known[2], $known[3]];
                $typed[$known[0]] = ($typed[$known[0]] ?? false) || null !== $known[2];
            }
        }

        // Where Psalm reads one of two calls through its "@", the plugin may
        // type neither, and Psalm keeps the groups of the right one: the left
        // one may have left [].
        foreach ($finder->findInstanceOf($conditions, ErrorSuppress::class) as $silenced) {
            $call = CallAssertions::withoutSilence($silenced);
            $variable = $call instanceof FuncCall && null !== self::$written ? self::$written[$call][0] ?? null : null;
            if (null !== $variable && \count($writers[$variable] ?? []) > 1) {
                $typed[$variable] = true;
            }
        }

        // The last condition of a for decides, as the one of a while does.
        $condition = 1 === \count($conditions) ? $conditions[0] : null;
        // A break, a goto, or a throw a try catches, leaves the loop without reading the condition again.
        $left = (null !== self::$inATry && isset(self::$inATry[$loop])) || null !== $finder->findFirst($loop->stmts, static fn (Node $node): bool => $node instanceof Break_ || $node instanceof Goto_);
        foreach ($writers as $variable => $calls) {
            $kept = $context->vars_in_scope[$variable] ?? null;
            if (null === $kept || !$typed[$variable]) {
                continue;
            }

            $last = null;
            $either = !$left && 1 === \count($calls) && null !== $condition && self::writesLast($condition, $calls[0][0]) ? null : $kept;
            foreach ($calls as [$call, $written, $whereTrue, $whereFalse]) {
                $either = Type::combineUnionTypes($either, null === $whereTrue ? $written : Type::combineUnionTypes($whereTrue, $whereFalse, $codebase), $codebase);
                if ($condition === $call) {
                    $last = $whereFalse;
                } elseif ($condition instanceof BooleanNot && $condition->expr === $call) {
                    $last = $whereTrue;
                }
            }

            // The variable Psalm kept, its data flow included, holding the new types.
            $context->vars_in_scope[$variable] = $kept->setTypes(($left ? $either : $last ?? $either)->getAtomicTypes());
        }
    }

    /**
     * Whether the call runs each time the condition is read, as its first
     * operand, and no operand after it writes anything: what the variable
     * holds once the condition is false is what the call left.
     */
    private static function writesLast(Expr $condition, FuncCall $call): bool
    {
        while ($condition !== $call) {
            if ($condition instanceof BooleanNot) {
                $condition = $condition->expr;
            } elseif (($condition instanceof BooleanAnd || $condition instanceof BooleanOr || $condition instanceof LogicalAnd || $condition instanceof LogicalOr) && self::keepsArrays($condition->right)) {
                $condition = $condition->left;
            } else {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether evaluating the operand leaves every array as it was: it reads
     * values, compares them, and counts, as PHP increments no array. A call,
     * |> included, may write a variable it is not given, through a closure
     * that takes it by reference, and an assignment may write it through an
     * alias.
     */
    private static function keepsArrays(Expr $operand): bool
    {
        return null === (new NodeFinder())->findFirst($operand, static function (Node $node): bool {
            foreach (self::KEEPING_ARRAYS as $kind) {
                if ($node instanceof $kind) {
                    return $node instanceof Pipe;
                }
            }

            return true;
        });
    }
}
