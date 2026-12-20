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

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Psalm\Context;
use Psalm\FileSource;
use Psalm\StatementsSource;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Possibilities;

/**
 * What holds on a preg_match() call's result, written where Psalm 7.11 and
 * later read it: they read the condition a preg_match() call stands in from
 * their cache of assertions, and otherwise from the call's pattern alone,
 * never from the assertions set on the call. The plugin writes in that
 * cache what it sets on the call, as Psalm read it from the call up to
 * 7.10, beside what Psalm reads of the pattern itself. Psalm 7.30 and later
 * read the condition of a call that asserts something where it is false
 * from the call's assertions alone, ahead of that cache: there the plugin
 * sets what Psalm reads of the pattern beside its own (psalmReading()).
 *
 * Psalm 7.39 and later type $matches from the groups of a literal pattern
 * in their own reading of the call. The plugin types $matches itself, or
 * leaves it to the stub where it cannot tell a shape: what it hands Psalm
 * of Psalm's reading leaves the groups out (withoutGroups()), and so does
 * the cache of a condition it writes nothing else for (leaveGroupsOut()),
 * so that $matches is the same on every release.
 *
 * Whether the running Psalm reads the call's assertions itself is asked of
 * it once, on the first call that has some: where it does, nothing more is
 * written. Its own reading of the groups, which says what the plugin's type
 * says where it holds no literal, is left out of the answer.
 *
 * @phpstan-import-type Assertions from PsalmInternals
 *
 * @internal
 */
final class ConditionAssertions
{
    /**
     * Whether the running Psalm reads the assertions set on a preg_match()
     * call; null until a call asks it.
     */
    private static ?bool $psalmReadsThem = null;

    /**
     * What holds on the call's arguments, as Psalm reads it from the call's
     * assertions: where the call is true, an argument holds one of the
     * rules; where it is false, it holds none of them. An argument that
     * reads no variable, property or element of either is left out.
     *
     * @param list<Possibilities>      $ifTrue
     * @param list<Possibilities>|null $ifFalse
     *
     * @return Assertions
     */
    public static function translate(FuncCall $call, ?string $self, ?FileSource $source, array $ifTrue, ?array $ifFalse): array
    {
        $arguments = $call->getArgs();
        $translated = [];
        foreach ([[$ifTrue, false], [$ifFalse ?? [], true]] as [$possibilities, $negated]) {
            foreach ($possibilities as $possibility) {
                $rules = $possibility->rule;
                $index = $possibility->var_id;
                $variable = \is_int($index) && isset($arguments[$index]) && [] !== $rules ? PsalmInternals::variableId($arguments[$index]->value, $self, $source) : null;
                if (null !== $variable) {
                    $translated[] = [$variable => $negated ? array_map(static fn (Assertion $rule): array => [$rule->getNegation()], $rules) : [$rules]];
                }
            }
        }

        return $translated;
    }

    /**
     * What Psalm itself reads of the call where it is true, for a Psalm that
     * reads the condition of a call asserting something where it is false
     * from the call's assertions alone, as 7.30 and later do: set on the
     * call beside the plugin's assertions, each rule on the argument it
     * speaks of, it keeps the taints a pattern anchored at both ends removes
     * from the subject. Empty for any other Psalm, which reads it beside the
     * call's, and where Psalm cannot be asked. Null where it speaks of what
     * no argument names, a subject cast to a string: the call then asserts
     * nothing where it is false, and Psalm reads its own condition.
     *
     * What Psalm reads of the groups of the pattern is left out, and so is
     * what it reads of $typed, the argument the plugin types itself
     * (leftOut()).
     *
     * @return list<Possibilities>|null
     */
    public static function psalmReading(StatementsSource $source, ?string $self, FuncCall $call, ?Expr $typed = null): ?array
    {
        if (!PsalmInternals::readsCallAssertionsAlone()) {
            return [];
        }

        $arguments = [];
        foreach ($call->getArgs() as $index => $argument) {
            $variable = PsalmInternals::variableId($argument->value, $self, $source);
            if (null !== $variable) {
                $arguments[$variable] = $index;
            }
        }

        $reading = [];
        foreach (self::leftOut(PsalmInternals::scrapedAssertions($source, $call, $self) ?? [], $source, $self, $call, $typed) as $element) {
            foreach ($element as $variable => $rules) {
                if (!isset($arguments[$variable])) {
                    return null;
                }

                foreach ($rules as $alternatives) {
                    $reading[] = new Possibilities($arguments[$variable], $alternatives);
                }
            }
        }

        return $reading;
    }

    /**
     * What Psalm read, without what it read of the variable the plugin
     * types itself; an element that read of nothing else goes. Psalm 7.39
     * and later type $matches from the groups of the pattern, as a list of
     * strings: beside the plugin's type, Psalm keeps its own in place of
     * it, without the literals, and under a || reports that the plugin's
     * does not contain it. Null names no variable, and leaves every one.
     *
     * @param Assertions $scraped
     *
     * @return Assertions
     */
    public static function without(array $scraped, ?string $variable): array
    {
        if (null === $variable) {
            return $scraped;
        }

        $kept = [];
        foreach ($scraped as $element) {
            unset($element[$variable]);
            if ([] !== $element) {
                $kept[] = $element;
            }
        }

        return $kept;
    }

    /**
     * Whether each of ours, a variable and the rules one of which it holds,
     * is among what Psalm read, in any element and in any order.
     *
     * @param Assertions $scraped
     * @param Assertions $ours
     */
    public static function holds(array $scraped, array $ours): bool
    {
        $read = [];
        foreach ($scraped as $element) {
            foreach ($element as $variable => $rules) {
                foreach ($rules as $alternatives) {
                    $read[self::key($variable, $alternatives)] = true;
                }
            }
        }

        foreach ($ours as $element) {
            foreach ($element as $variable => $rules) {
                foreach ($rules as $alternatives) {
                    if (!isset($read[self::key($variable, $alternatives)])) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Writes what holds where the preg_match() call is true in the cache
     * Psalm reads its condition from, unless Psalm reads the assertions just
     * set on the call itself. What Psalm reads of the pattern follows, but
     * what it reads of its groups and of $typed, the argument the plugin
     * types itself (leftOut()).
     *
     * @param list<Possibilities>      $ifTrue
     * @param list<Possibilities>|null $ifFalse
     */
    public static function cache(StatementsSource $source, ?string $self, FuncCall $call, array $ifTrue, ?array $ifFalse, ?Expr $typed = null): void
    {
        if (true === self::$psalmReadsThem) {
            return;
        }

        $ours = self::translate($call, $self, $source, $ifTrue, $ifFalse);
        $scraped = [] === $ours ? null : PsalmInternals::scrapedAssertions($source, $call, $self);
        if (null === $scraped) {
            return;
        }

        // Psalm's reading of the groups is its own, the plugin's type where it holds no literal.
        self::$psalmReadsThem = self::holds(self::withoutGroups($scraped, $source, $self, $call), $ours);
        if (!self::$psalmReadsThem) {
            PsalmInternals::cacheAssertions($source, $call, [...$ours, ...self::leftOut($scraped, $source, $self, $call, $typed)]);
        }
    }

    /**
     * Whether Psalm itself reads something of the variable where the
     * condition is true, as 7.39 and later read the $matches of a
     * preg_match() call from the groups of its pattern: where the call is
     * the condition, and through its comparison with 1 or its loose one
     * with a boolean, never through a comparison with 0 or a strict one
     * with false, which tell nothing of a match. Asked once Psalm analysed
     * the condition. False where Psalm cannot be asked.
     */
    public static function psalmReads(StatementsSource $source, ?string $self, Expr $condition, string $variable): bool
    {
        $scraped = PsalmInternals::scrapedAssertions($source, $condition, $self) ?? [];

        return self::without($scraped, $variable) !== $scraped;
    }

    /**
     * Where the result of a preg_match() call is assigned in a condition,
     * Psalm reads what holds of the variable from the call itself, never
     * from the call's cache: the assignment's cache nests what holds where
     * the call is true under the variable, as one, Psalm's reading of the
     * pattern included.
     *
     * A Psalm that reads the call's assertions itself nests them the same
     * way; one that reads a nested assertion where the condition is false
     * as it stands, not negated, as Psalm 6 does, would read there what
     * holds where the call is true: the assignment's cache then holds the
     * variable truthy and the call's assertions beside it, whose negation
     * says nothing of either.
     */
    public static function cacheAssignment(StatementsSource $source, Context $context, Assign $assignment): void
    {
        $call = $assignment->expr;
        if (null === self::$psalmReadsThem || !$context->inside_conditional || !$call instanceof FuncCall || !$call->name instanceof Name || 'preg_match' !== CallArguments::globalFunction($call->name, $source)) {
            return;
        }

        if (self::$psalmReadsThem) {
            $scraped = PsalmInternals::negatesNestedAssertions() ? null : PsalmInternals::scrapedAssertions($source, $call, $context->self);
            $variable = null === $scraped || [] === $scraped ? null : PsalmInternals::variableId($assignment->var, $context->self, $source);
            if (null !== $scraped && null !== $variable) {
                PsalmInternals::cacheAssertions($source, $assignment, [[$variable => [[new Truthy()]]], ...$scraped]);
            }

            return;
        }

        $merged = [];
        foreach (PsalmInternals::cachedAssertions($source, $call) ?? [] as $element) {
            foreach ($element as $variable => $rules) {
                $merged[$variable] = [...($merged[$variable] ?? []), ...$rules];
            }
        }

        // A cache could be read: the running Psalm keeps one, and has the
        // nested assertion, which PsalmInternals::cachesAssertions() checks.
        $variable = [] === $merged ? null : PsalmInternals::variableId($assignment->var, $context->self, $source);
        if (null !== $variable) {
            PsalmInternals::cacheAssertions($source, $assignment, [[$variable => [[new NestedAssertions($merged)]]]]);
        }
    }

    /**
     * Where Psalm reads the groups of a pattern itself, writes in the cache
     * of the condition what Psalm reads of it, less what it reads of the
     * groups of each call's pattern, unless the cache holds something for
     * the condition already: a call whose shape the plugin leaves to the
     * stub, or whose assertions it dropped, and a comparison that holds
     * one. Psalm keeps no such cache in the body of a switch: Psalm's
     * reading of the groups stays there.
     */
    public static function leaveGroupsOut(StatementsSource $source, ?string $self, Expr $condition, FuncCall ...$calls): void
    {
        if (!PsalmInternals::readsPatternGroups() || null !== PsalmInternals::cachedAssertions($source, $condition)) {
            return;
        }

        $scraped = PsalmInternals::scrapedAssertions($source, $condition, $self);
        $kept = null === $scraped ? null : self::withoutGroups($scraped, $source, $self, ...$calls);
        if (null !== $kept && $kept !== $scraped) {
            PsalmInternals::cacheAssertions($source, $condition, $kept);
        }
    }

    /**
     * What Psalm read of the call, less its reading of the groups of the
     * pattern (withoutGroups()) and less what it read of $typed, the
     * argument the plugin types itself: a release whose reading of the
     * groups cannot be told apart keeps it beside the plugin's type, which
     * Psalm would put in place of the plugin's.
     *
     * @param Assertions $scraped
     *
     * @return Assertions
     */
    private static function leftOut(array $scraped, StatementsSource $source, ?string $self, FuncCall $call, ?Expr $typed): array
    {
        return self::without(self::withoutGroups($scraped, $source, $self, $call), self::id($typed, $self, $source));
    }

    /**
     * The id Psalm names the argument by, or null for no argument and for
     * one Psalm names by none.
     */
    private static function id(?Expr $argument, ?string $self, StatementsSource $source): ?string
    {
        return null === $argument ? null : PsalmInternals::variableId($argument, $self, $source);
    }

    /**
     * What Psalm read of a condition, less what it read of the variable each
     * call writes its matches in, where Psalm reads the groups of a pattern
     * itself: before, its reading of a call speaks of the subject alone, or
     * holds the plugin's own assertions, as up to 7.10.
     *
     * @param Assertions $assertions
     *
     * @return Assertions
     */
    private static function withoutGroups(array $assertions, StatementsSource $source, ?string $self, FuncCall ...$calls): array
    {
        if (!PsalmInternals::readsPatternGroups()) {
            return $assertions;
        }

        $written = [];
        foreach ($calls as $call) {
            $matches = CallArguments::bind(array_values($call->getArgs()), CallArguments::PARAMETERS['preg_match'])['matches'] ?? null;
            $variable = null === $matches ? null : PsalmInternals::variableId($matches, $self, $source);
            if (null !== $variable) {
                $written[$variable] = true;
            }
        }

        $kept = [];
        foreach ($assertions as $element) {
            $element = array_diff_key($element, $written);
            if ([] !== $element) {
                $kept[] = $element;
            }
        }

        return $kept;
    }

    /**
     * @param list<Assertion> $alternatives
     */
    private static function key(string $variable, array $alternatives): string
    {
        $rules = array_map(static fn (Assertion $rule): string => (string) $rule, $alternatives);
        sort($rules);

        return serialize([$variable, $rules]);
    }
}
