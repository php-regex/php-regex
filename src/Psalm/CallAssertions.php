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
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Greater;
use PhpParser\Node\Expr\BinaryOp\GreaterOrEqual;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BinaryOp\Smaller;
use PhpParser\Node\Expr\BinaryOp\SmallerOrEqual;
use PhpParser\Node\Expr\BinaryOp\Spaceship;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast\Bool_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ErrorSuppress;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PHPRegex\Parser\Text\Ascii;
use Psalm\StatementsSource;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Possibilities;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * What holds on a preg_* call's result: the type of $matches or of the
 * subject where the call returned 1, [] where it did not, and nothing
 * through a comparison, which Psalm would read as if the call returned a
 * boolean, nor where Psalm would read it of another value than the call
 * left: on a later pass over a loop body, or in a && or a || whose right
 * operand writes the variable again (mark()).
 *
 * @internal
 */
final class CallAssertions
{
    /**
     * The comparisons Psalm reads a call's assertions through.
     */
    public const COMPARISONS = [
        Identical::class,
        NotIdentical::class,
        Equal::class,
        NotEqual::class,
        Smaller::class,
        SmallerOrEqual::class,
        Greater::class,
        GreaterOrEqual::class,
        Spaceship::class,
    ];

    /**
     * Written by an operand that may write any variable: extract(), eval,
     * an include, an assignment to a variable variable.
     */
    private const ANY = '*';

    /**
     * The calls the plugin set assertions on, each with the arguments they
     * speak of; null until it sets some.
     *
     * @var \WeakMap<FuncCall, list<Expr>>|null
     */
    private static ?\WeakMap $asserted = null;

    /**
     * The calls on the left of a && or a ||, each with the ids of what the
     * right operand writes, ANY among them where it may write any
     * variable; null until one is marked.
     *
     * @var \WeakMap<FuncCall, array<string, true>>|null
     */
    private static ?\WeakMap $overwritten = null;

    /**
     * The calls on the right of a && or a ||, each with the comparisons and
     * the "@" of the left operand a preg_match() call stands in whose
     * $matches the right operand writes, by the id of that $matches and the
     * node; null until one is marked.
     *
     * @var \WeakMap<FuncCall, array<string, array{BinaryOp|ErrorSuppress, string}>>|null
     */
    private static ?\WeakMap $compared = null;

    /**
     * The && and || read, each with the outermost one it is an operand of
     * and with the classes it was read in, "" outside one; null until one
     * is read.
     *
     * @var \WeakMap<BinaryOp, array<string, true>>|null
     */
    private static ?\WeakMap $marked = null;

    /**
     * The assertion that the argument holds the type, or null when the
     * argument cannot be found among the call's.
     */
    public static function assertion(FuncCall $call, Expr $argument, Atomic|Union $type): ?Possibilities
    {
        // An assertion names the argument by its index in the call.
        $index = array_search($argument, array_map(static fn ($argument): Expr => $argument->value, $call->getArgs()), true);

        // A union of literals is asserted as in_array() asserts it.
        $assertion = $type instanceof Union ? new InArray($type) : new IsType($type);

        return \is_int($index) ? new Possibilities($index, [$assertion]) : null; // Never null: the argument is the call's.
    }

    /**
     * Where the call returned 1, $matches is the shape, or the subject is
     * narrowed; where it returned 0 or false, $matches is []. Psalm reads
     * these where the call is the condition or its negation, and where it is
     * compared with a boolean, which dropAssertions() undoes. Where the call
     * is false, Psalm also reads the negation of what holds where it is
     * true: "not a non-empty-string" leaves a string as it is.
     *
     * False where nothing is asserted: the call is to say nothing of an
     * argument they speak of (quiet()), or Psalm cannot be told.
     *
     * @param list<Possibilities|null> $ifTrue
     * @param list<Possibilities|null> $ifFalse
     */
    public static function assertOnResult(StatementsSource $source, ?string $self, FuncCall $call, array $ifTrue, array $ifFalse): bool
    {
        $ifTrue = array_values(array_filter($ifTrue));
        $ifFalse = [] === $ifFalse ? null : array_values(array_filter($ifFalse));
        if (self::quiet($source, $self, $call, [...$ifTrue, ...$ifFalse ?? []]) || !PsalmInternals::assert($source, $call, $ifTrue, $ifFalse)) {
            return false;
        }

        self::remember($call, [...$ifTrue, ...$ifFalse ?? []]);

        return true;
    }

    /**
     * As assertOnResult(), for a preg_match() call made inside the class
     * $self names: Psalm 7.11 to 7.29 read its condition from their cache of
     * assertions alone, where ConditionAssertions writes them too. Psalm
     * 7.30 and later read the condition of a call asserting something where
     * it is false from the call's assertions alone: Psalm's own reading of
     * the call goes beside the plugin's there, and where no argument can
     * carry it, the call asserts nothing where it is false.
     *
     * Psalm 7.39 and later type $matches themselves in that reading, from
     * the groups of the pattern: where the plugin types it, as $typed, its
     * type stands alone, and Psalm's reading of that argument goes neither
     * beside the plugin's assertions nor into the cache.
     *
     * @param list<Possibilities|null> $ifTrue
     * @param list<Possibilities|null> $ifFalse
     * @param Expr|null                $typed   the argument $ifTrue gives its type, $matches, or null where it gives none
     */
    public static function assertOnMatch(StatementsSource $source, ?string $self, FuncCall $call, array $ifTrue, array $ifFalse, ?Expr $typed = null): bool
    {
        $ifTrue = array_values(array_filter($ifTrue));
        $ifFalse = [] === $ifFalse ? null : array_values(array_filter($ifFalse));
        if (self::quiet($source, $self, $call, [...$ifTrue, ...$ifFalse ?? []])) {
            return false;
        }

        $reading = null === $ifFalse ? [] : ConditionAssertions::psalmReading($source, $self, $call, $typed);
        if (null === $reading) {
            $ifFalse = null;
        }

        if (!PsalmInternals::assert($source, $call, [...$ifTrue, ...$reading ?? []], $ifFalse)) {
            return false;
        }

        self::remember($call, [...$ifTrue, ...$ifFalse ?? []]);
        ConditionAssertions::cache($source, $self, $call, $ifTrue, $ifFalse, $typed);

        return true;
    }

    /**
     * Psalm reads a loop body more than once, and clears between two passes
     * the cache it reads a condition from, never the assertions set on a
     * call: what the plugin set on the call goes, before the call is read
     * again, as on a pass where its pattern is no longer one constant.
     * Psalm's reading of a preg_match() call is left there, but the groups.
     */
    public static function forget(StatementsSource $source, ?string $self, FuncCall $call): void
    {
        if (null !== self::$asserted && isset(self::$asserted[$call])) {
            unset(self::$asserted[$call]);
            PsalmInternals::assert($source, $call, [], []);
            PsalmInternals::cacheAssertions($source, $call, null);
            if ($call->name instanceof Name && 'preg_match' === CallArguments::globalFunction($call->name, $source)) {
                ConditionAssertions::leaveGroupsOut($source, $self, $call, $call);
            }
        }
    }

    /**
     * Psalm reads what the left operand of a && or a || asserts of a
     * variable the right one writes as if it spoke of the value the right
     * one leaves: where the left one is false, the right one never ran. A
     * call of the left operand says nothing of a variable the right one
     * writes: the variable keeps Psalm's type there. The right one writes
     * the target of an assignment or of an increment, the $matches or
     * $count of a preg_* call, the variables a closure takes by reference,
     * and any variable where it calls extract(), evaluates or includes code
     * or assigns to a variable variable (read()).
     *
     * A call compared or silenced on the left is Psalm's to read, where
     * Psalm reads its $matches through the comparison or the "@"
     * (quietOf()): the calls of the right operand then say nothing of that
     * variable.
     *
     * Marked before Psalm analyses the operands: a call that is to say
     * nothing never asserts, and Psalm, which reads an operand as soon as
     * it analysed it, a || before its right one, has nothing to read.
     *
     * A condition is read whole on the first of its operations Psalm
     * reaches, the outermost: the && and || it is made of, and each of
     * their operands once. A chain of calls is one condition, however long,
     * and the operations it is made of are read no more when Psalm reaches
     * them. Psalm analyses a method of a trait once for each class that
     * uses it, and self::$matches names another property in each: the
     * condition is read once for each class.
     *
     * @return int the nodes read
     */
    public static function mark(BinaryOp $condition, StatementsSource $source, ?string $self): int
    {
        $marked = self::$marked ??= new \WeakMap();
        $class = $self ?? '';
        if (isset($marked[$condition][$class])) {
            return 0;
        }

        // The operations, each before the ones it is made of, and what their operands hold, by node.
        $operations = [];
        $calls = [];
        $written = [];
        $compared = [];
        $read = 0;
        $pending = [$condition];
        while ([] !== $pending) {
            $node = array_pop($pending);
            if ($node instanceof BooleanAnd || $node instanceof BooleanOr || $node instanceof LogicalAnd || $node instanceof LogicalOr) {
                $marked[$node] = ($marked[$node] ?? []) + [$class => true];
                $operations[] = $node;
                $pending[] = $node->left;
                $pending[] = $node->right;
                $read++;

                continue;
            }

            $operand = self::read($node, $source, $self);
            $calls[spl_object_id($node)] = $operand['calls'];
            $written[spl_object_id($node)] = $operand['written'];
            $compared[spl_object_id($node)] = $operand['compared'];
            $read += $operand['walked'];
        }

        // An operation writes and compares what its operands do: the innermost first.
        foreach (array_reverse($operations) as $operation) {
            $written[spl_object_id($operation)] = $written[spl_object_id($operation->left)] + $written[spl_object_id($operation->right)];
            $compared[spl_object_id($operation)] = $compared[spl_object_id($operation->left)] + $compared[spl_object_id($operation->right)];
        }

        // Down to each operand, with what runs after it writes, and the comparisons before it whose $matches is written again.
        $overwritten = self::$overwritten ??= new \WeakMap();
        $rivals = self::$compared ??= new \WeakMap();
        $pending = [[$condition, [], []]];
        while ([] !== $pending) {
            [$node, $after, $before] = array_pop($pending);
            if ($node instanceof BinaryOp && isset($marked[$node])) {
                $later = $written[spl_object_id($node->right)];
                $pending[] = [$node->left, $after + $later, $before];
                $pending[] = [$node->right, $after, [] === $later ? $before : $before + array_filter($compared[spl_object_id($node->left)], static fn (array $entry): bool => self::overlaps($entry[1], $later))];

                continue;
            }

            foreach ($calls[spl_object_id($node)] as $call) {
                if ([] !== $after) {
                    $overwritten[$call] = ($overwritten[$call] ?? []) + $after;
                }

                if ([] !== $before) {
                    $rivals[$call] = ($rivals[$call] ?? []) + $before;
                }
            }
        }

        return $read;
    }

    /**
     * Psalm 7.39 and later type the $matches of a preg_match() call
     * themselves, from the groups of its pattern, and where the call is
     * false read that $matches is not of that type. Where the call is to
     * say nothing of its $matches (quiet()), Psalm reads nothing of it
     * from the call either (assertNothingOfMatches()): past a && whose
     * right operand writes the variable again, it would keep the right
     * call's type alone, where the left call may have left [], and report
     * $m[0] as always set. Read once Psalm analysed the call, before the
     * plugin types it.
     */
    public static function leaveMatches(StatementsSource $source, ?string $self, FuncCall $call): void
    {
        $matches = PsalmInternals::readsCallAssertionsAlone() ? self::matches($call, $source, $self) : null;
        if (null !== $matches && self::quietOf($source, $self, $call, $matches[1]) && ConditionAssertions::psalmReads($source, $self, $call, $matches[1])) {
            self::assertNothingOfMatches($source, $self, $call, $matches[0]);
        }
    }

    /**
     * Psalm reads a call's assertions through a comparison as if the call
     * returned a boolean: "preg_match(…) !== false" would type $matches as
     * the shape where no match left [] (0 !== false). Where a preg_match()
     * call is an operand, its assertions go: Psalm analyses the comparison
     * before it reads them, and so does what the cache of assertions holds
     * for the call, which Psalm reads through a loose comparison with a
     * boolean. The stub asserts nothing on the call. Psalm's reading of the
     * comparison and of a preg_match() call there is left, but the groups:
     * "1 === preg_match(…)" keeps $matches as the stub types it. What
     * the plugin asserts of a silenced call goes too: Psalm 7.58 and later
     * read it through the "@".
     */
    public static function dropAssertions(BinaryOp $comparison, StatementsSource $source, ?string $self): void
    {
        $calls = [];
        foreach ([$comparison->left, $comparison->right] as $side) {
            $operand = self::withoutSilence($side);
            $function = $operand instanceof FuncCall && $operand->name instanceof Name ? CallArguments::globalFunction($operand->name, $source) : null;
            if ($operand instanceof FuncCall && \in_array($function, ['preg_match', 'preg_match_all'], true)) {
                PsalmInternals::assert($source, $operand, [], []);
                PsalmInternals::cacheAssertions($source, $operand, null);
                LoopConditions::leftToPsalm($operand);
                if ('preg_match' === $function) {
                    ConditionAssertions::leaveGroupsOut($source, $self, $operand, $operand);
                    if ($side !== $operand) {
                        ConditionAssertions::leaveGroupsOut($source, $self, $side, $operand);
                    }

                    $calls[] = $operand;
                }
            }
        }

        if ([] !== $calls) {
            ConditionAssertions::leaveGroupsOut($source, $self, $comparison, ...$calls);
        }
    }

    /**
     * The expression whose value a silenced one is, whatever its "@".
     */
    public static function withoutSilence(Expr $expr): Expr
    {
        while ($expr instanceof ErrorSuppress) {
            $expr = $expr->expr;
        }

        return $expr;
    }

    /**
     * @param list<Possibilities> $possibilities
     */
    private static function remember(FuncCall $call, array $possibilities): void
    {
        $asserted = self::$asserted ??= new \WeakMap();
        $asserted[$call] = self::spoken($call, $possibilities);
    }

    /**
     * The arguments of the call the possibilities speak of.
     *
     * @param list<Possibilities> $possibilities
     *
     * @return list<Expr>
     */
    private static function spoken(FuncCall $call, array $possibilities): array
    {
        $arguments = $call->getArgs();
        $spoken = [];
        foreach ($possibilities as $possibility) {
            $index = $possibility->var_id;
            if (\is_int($index) && isset($arguments[$index])) {
                $spoken[] = $arguments[$index]->value;
            }
        }

        return $spoken;
    }

    /**
     * Whether the call asserts none of the possibilities: it already
     * asserts that Psalm reads nothing of its $matches, or one of them
     * speaks of a value the call is to say nothing of (quietOf()).
     *
     * @param list<Possibilities> $possibilities
     */
    private static function quiet(StatementsSource $source, ?string $self, FuncCall $call, array $possibilities): bool
    {
        if (null !== self::$asserted && isset(self::$asserted[$call])) {
            return true;
        }

        foreach (self::spoken($call, $possibilities) as $argument) {
            $id = PsalmInternals::variableId($argument, $self, $source);
            if (null !== $id && self::quietOf($source, $self, $call, $id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the call is to say nothing of the value the id names: the
     * call stands on the left of a && or a || whose right operand writes
     * that value again, or on the right of one whose left operand compares
     * or silences a preg_match() call that writes it too, in a form Psalm
     * itself reads the $matches of that call through, as 7.39 and later
     * read it through a comparison with 1, and 7.58 and later through a
     * "@". Psalm is asked which: through a comparison it reads nothing
     * through, with 0 or strictly with false, the call on the right keeps
     * its type.
     */
    private static function quietOf(StatementsSource $source, ?string $self, FuncCall $call, string $id): bool
    {
        if (self::overlaps($id, null === self::$overwritten ? [] : self::$overwritten[$call] ?? [])) {
            return true;
        }

        foreach (null === self::$compared ? [] : self::$compared[$call] ?? [] as [$comparison, $theirs]) {
            if (self::overlaps($id, [$theirs => true]) && ConditionAssertions::psalmReads($source, $self, $comparison, $theirs)) {
                return true;
            }
        }

        return false;
    }

    /**
     * For a Psalm that reads a call asserting something where it is false
     * from the call's assertions alone, ahead of its own reading of the
     * pattern: the call keeps what Psalm reads of its other arguments where
     * it is true, and where it is false asserts of an argument it does not
     * have, which says nothing. Psalm then reads nothing of $matches from
     * the call, neither the plugin's type nor its own.
     */
    private static function assertNothingOfMatches(StatementsSource $source, ?string $self, FuncCall $call, Expr $matches): void
    {
        self::forget($source, $self, $call);
        $reading = ConditionAssertions::psalmReading($source, $self, $call, $matches) ?? [];
        if (PsalmInternals::assert($source, $call, $reading, [new Possibilities(\count($call->getArgs()), [new Truthy()])])) {
            // Remembered, so that the next pass over a loop body forgets it.
            self::remember($call, []);
        }
    }

    /**
     * The $matches of a preg_match() call and the id Psalm names it by, or
     * null for any other call, for a call without one, and for a $matches
     * Psalm names by none.
     *
     * @return array{Expr, string}|null
     */
    private static function matches(FuncCall $call, StatementsSource $source, ?string $self): ?array
    {
        if (!$call->name instanceof Name || $call->isFirstClassCallable() || 'preg_match' !== CallArguments::globalFunction($call->name, $source)) {
            return null;
        }

        $matches = (CallArguments::bind(array_values($call->getArgs()), CallArguments::PARAMETERS['preg_match']) ?? [])['matches'] ?? null;
        $id = null === $matches ? null : PsalmInternals::variableId($matches, $self, $source);

        return null === $matches || null === $id ? null : [$matches, $id];
    }

    /**
     * What one operand holds, each of its nodes read once: its preg_*
     * calls, the ids of what it writes, as Psalm names them, and the
     * comparisons a preg_match() call of it is an operand of and the "@"
     * that silence one Psalm reads as a condition (silences()), each with
     * the id of that call's $matches, by that id and the node.
     *
     * A function written in the operand has its own variables, and is not
     * read: its calls are no calls of the condition, and what it writes is
     * its own. An arrow function writes nothing outside itself; a closure
     * writes the variables it takes by reference. extract(), eval, an
     * include and an assignment to a variable variable may write any
     * variable (ANY).
     *
     * @return array{calls: list<FuncCall>, written: array<string, true>, compared: array<string, array{BinaryOp|ErrorSuppress, string}>, walked: int}
     */
    private static function read(Expr $operand, StatementsSource $source, ?string $self): array
    {
        $calls = [];
        $written = [];
        $compared = [];
        $silences = self::silences($operand);
        $targets = [];
        $walked = 0;
        $pending = [$operand];
        while ([] !== $pending) {
            $node = array_pop($pending);
            $walked++;
            if ($node instanceof Closure) {
                foreach ($node->uses as $use) {
                    if ($use->byRef) {
                        $targets[] = $use->var;
                    }
                }

                continue;
            }

            if ($node instanceof FunctionLike || $node instanceof ClassLike) {
                continue;
            }

            if ($node instanceof Assign || $node instanceof AssignRef || $node instanceof AssignOp || $node instanceof PreInc || $node instanceof PreDec || $node instanceof PostInc || $node instanceof PostDec) {
                $targets[] = $node->var;
            } elseif ($node instanceof Eval_ || $node instanceof Include_) {
                $written[self::ANY] = true;
            } elseif ($node instanceof FuncCall && $node->name instanceof Name && !$node->isFirstClassCallable()) {
                $function = CallArguments::globalFunction($node->name, $source);
                if (null !== $function) {
                    $calls[] = $node;
                    $arguments = CallArguments::bind(array_values($node->getArgs()), CallArguments::PARAMETERS[$function]);
                    array_push($targets, ...array_values(array_intersect_key($arguments ?? [], ['matches' => true, 'count' => true])));
                } elseif ('extract' === Ascii::lower($node->name->getLast())) {
                    $written[self::ANY] = true;
                }
            } elseif (($node instanceof ErrorSuppress && isset($silences[spl_object_id($node)])) || ($node instanceof BinaryOp && \in_array($node::class, self::COMPARISONS, true))) {
                // Psalm reads what a call asserts through a comparison as if the call returned a boolean, and through a "@".
                foreach ($node instanceof BinaryOp ? [$node->left, $node->right] : [$node] as $side) {
                    $call = self::withoutSilence($side);
                    $matches = $call instanceof FuncCall ? self::matches($call, $source, $self) : null;
                    if (null !== $matches) {
                        $compared[spl_object_id($node).$matches[1]] = [$node, $matches[1]];
                    }
                }
            }

            foreach ($node->getSubNodeNames() as $name) {
                $children = $node->{$name};
                foreach (\is_array($children) ? $children : [$children] as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }

        while ([] !== $targets) {
            $target = array_shift($targets);
            if ($target instanceof Array_ || $target instanceof List_) {
                // A destructuring writes each of its elements.
                foreach ($target->items as $item) {
                    if ($item instanceof ArrayItem) {
                        $targets[] = $item->value;
                    }
                }

                continue;
            }

            $id = PsalmInternals::variableId($target, $self, $source);
            // The variable an element or a property is read from, as $$name in $$name[0].
            while (null === $id && ($target instanceof ArrayDimFetch || $target instanceof PropertyFetch)) {
                $target = $target->var;
            }

            $id ??= $target instanceof Variable && !\is_string($target->name) ? self::ANY : null;
            if (null !== $id) {
                $written[$id] = true;
            }
        }

        return ['calls' => $calls, 'written' => $written, 'compared' => $compared, 'walked' => $walked];
    }

    /**
     * The outermost "@" of each silenced expression Psalm reads as a
     * condition of its own where the operand is one: the operand, what a !
     * negates, a (bool) casts or an assignment assigns, and the operands of
     * a && or a ||. A comparison is read as one, whatever it silences.
     *
     * @return array<int, true> by the id of the node
     */
    private static function silences(Expr $operand): array
    {
        $silences = [];
        $pending = [$operand];
        while ([] !== $pending) {
            $node = array_pop($pending);
            if ($node instanceof ErrorSuppress) {
                $silences[spl_object_id($node)] = true;
                $pending[] = self::withoutSilence($node);
            } elseif ($node instanceof BooleanNot || $node instanceof Bool_ || $node instanceof Assign) {
                $pending[] = $node->expr;
            } elseif ($node instanceof BooleanAnd || $node instanceof BooleanOr || $node instanceof LogicalAnd || $node instanceof LogicalOr) {
                array_push($pending, $node->left, $node->right);
            }
        }

        return $silences;
    }

    /**
     * Whether a write of one of the ids changes the value the id names: the
     * same, one that holds it ("$m" for "$m[1]"), one it holds, or any
     * variable (ANY).
     *
     * @param array<string, true> $written
     */
    private static function overlaps(string $id, array $written): bool
    {
        if (isset($written[self::ANY])) {
            return true;
        }

        foreach (array_keys($written) as $other) {
            [$short, $long] = \strlen($other) <= \strlen($id) ? [$other, $id] : [$id, $other];
            if ($short === $long || str_starts_with($long, $short.'[') || str_starts_with($long, $short.'->')) {
                return true;
            }
        }

        return false;
    }
}
