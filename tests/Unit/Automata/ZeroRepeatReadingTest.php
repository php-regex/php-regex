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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Optimizer\RewriteCheck;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The group repeated no time that moves where a match may start is read
 * once for each tree, and kept as long as something holds the tree.
 */
final class ZeroRepeatReadingTest extends TestCase
{
    use PcreGates;

    /**
     * A tree whose root is the group it reads goes when nothing holds it any
     * longer, on PHP 8.1 and 8.2 too, where a WeakMap holds its values.
     */
    #[Test]
    public function test_a_tree_read_as_its_own_repeat_goes_when_nothing_holds_it(): void
    {
        $tree = RegexParser::create(['cache' => null])->parse('/(?:x|^){0}/')->pattern;
        $this->assertSame($tree, ZeroRepeatReading::repeatMovingTheStart($tree));
        $this->assertSame($tree, ZeroRepeatReading::repeatMovingTheStart($tree), 'Read again, the tree is the same repeat.');

        $kept = \WeakReference::create($tree);
        unset($tree);

        $this->assertNull($kept->get());
    }

    /**
     * A tree whose group moves nothing reads as none, read again too.
     */
    #[Test]
    public function test_a_tree_whose_zero_repeat_moves_nothing_reads_as_none(): void
    {
        $tree = RegexParser::create(['cache' => null])->parse('/(?:x|y){0}a/')->pattern;

        $this->assertNull(ZeroRepeatReading::repeatMovingTheStart($tree));
        $this->assertNull(ZeroRepeatReading::repeatMovingTheStart($tree), 'Read again.');
    }

    /**
     * PCRE2 lands on the second branch of a condition repeated no time too,
     * and reads what stands there as the item the pattern opens with: "ba"
     * is found with an empty group before the condition, and not without.
     */
    #[Test]
    #[DataProvider('provideConditionsThatMoveTheStart')]
    public function test_the_second_branch_of_a_condition_repeated_no_time_moves_the_start(string $pattern): void
    {
        $apart = '/(?:)'.substr($pattern, 1);
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), 'ba'), preg_match(PcreInterpreter::pattern($apart), 'ba')], 'without the JIT');

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame([0, 1], [JitInAFreshProcess::matched($pattern, 'ba'), JitInAFreshProcess::matched($apart, 'ba')]);
        }

        $this->assertTrue(ZeroRepeatReading::movesTheStart(RegexParser::create(['cache' => null])->parse($pattern)->pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideConditionsThatMoveTheStart(): iterable
    {
        yield 'on a recursion, before an anchor' => ['pattern' => '/(?(R)x|^){0}a/'];
        yield 'on a recursion, before a dot repeated' => ['pattern' => '/(?(R)x|.*){0}a/'];
        yield 'on a recursion, before a lookahead' => ['pattern' => '/(?(R)x|(?=b)){0}a/'];
        yield 'on a group' => ['pattern' => '/(?(1)x|\A){0}(z)?a/'];
        yield 'on a named group' => ['pattern' => '/(?(<n>)x|^){0}(?<n>z)?a/'];
        yield 'on a negative lookahead' => ['pattern' => '/(?(?!z)x|^){0}a/'];
        yield 'on the version' => ['pattern' => '/(?(VERSION>=10.0)x|^){0}a/'];
    }

    /**
     * What a condition asks, and its first branch, PCRE2 passes over.
     */
    #[Test]
    public function test_the_condition_and_the_first_branch_of_one_repeated_no_time_move_nothing(): void
    {
        foreach (['/(?(?=^)x|y){0}a/', '/(?(R)^|x){0}a/', '/(?(R)^){0}a/'] as $pattern) {
            $this->assertSame([1, 1], [preg_match($pattern, 'ba'), preg_match(PcreInterpreter::pattern($pattern), 'ba')], $pattern);
            $this->assertFalse(ZeroRepeatReading::movesTheStart(RegexParser::create(['cache' => null])->parse($pattern)->pattern), $pattern);
        }
    }

    /**
     * Such a repeat reads like no other: brackets around the group, or a
     * branch taken out of it, leave the engine an item to open with that
     * moves nothing. One whose later branches move nothing is still read.
     */
    #[Test]
    #[DataProvider('provideRepeatsWrittenApart')]
    public function test_a_repeat_that_moves_the_start_reads_like_no_other(string $pattern, string $apart, int $found): void
    {
        $this->assertSame([$found, 1], [preg_match($pattern, 'ba'), preg_match($apart, 'ba')], 'Oracle.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        foreach ([[$pattern, $apart], [$apart, $pattern]] as [$one, $other]) {
            $this->assertSame(1 === $found, $solver->readAlike($one, $other));
            $this->assertSame(1 === $found, $solver->rewritesAlikeInPlace($one, $other));
            $this->assertSame(1 === $found, [] === $solver->runsOfEveryCall($one, $other));
            $this->assertSame(1 === $found, (new RewriteCheck($solver))->verify($one, $other));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, apart: string, found: int}>
     */
    public static function provideRepeatsWrittenApart(): iterable
    {
        yield 'an anchor, the group in another one' => ['pattern' => '/(?:x|^){0}a/', 'apart' => '/(?:(?:x|^)){0}a/', 'found' => 0];
        yield 'a dot repeated from zero' => ['pattern' => '/(?:x|.*){0}a/', 'apart' => '/(?:(?:x|.*)){0}a/', 'found' => 0];
        yield 'a letter, which moves nothing' => ['pattern' => '/(?:x|y){0}a/', 'apart' => '/(?:(?:x|y)){0}a/', 'found' => 1];
    }
}
