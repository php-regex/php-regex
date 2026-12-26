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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One pass does all the optimizer does: its output optimized again comes
 * back as it is, with no change to report.
 */
final class OptimizerIdempotenceTest extends TestCase
{
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_output_optimized_again_is_unchanged(string $pattern, string $optimized): void
    {
        $regex = Regex::create(['cache' => null]);

        $once = $regex->optimize($pattern);
        $this->assertSame($optimized, $once->optimized);

        $twice = $regex->optimize($once->optimized);
        $this->assertSame($once->optimized, $twice->optimized);
        $this->assertSame([], $twice->changes);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function providePatterns(): iterable
    {
        // The branches become a class, the class a range, and the group
        // around one character goes, all in one pass.
        yield 'repeated branches of one letter' => ['pattern' => '/(?:a|b|c)*d/', 'optimized' => '/[a-c]*d/'];
        yield 'branches of one letter' => ['pattern' => '/(?:a|b|c)d/', 'optimized' => '/[a-c]d/'];
        yield 'a group of one class' => ['pattern' => '/(?:[abc])+d/', 'optimized' => '/[a-c]+d/'];
        // A capture keeps its group: factorizing "et" out would change $1.
        yield 'a capture of two words' => ['pattern' => '/^(get|set)/', 'optimized' => '/^(get|set)/'];
        // The group of an item taken once went on the second call alone.
        yield 'a word taken once' => ['pattern' => '/(?:ab){1}c/', 'optimized' => '/abc/'];
        yield 'a word taken once, lazily' => ['pattern' => '/x(?:ab){1,1}?/', 'optimized' => '/xab/'];
        yield 'one taken once in another' => ['pattern' => '/(?:(?:ab){1}c){1}d/', 'optimized' => '/abcd/'];
        yield 'one taken once in a repeat' => ['pattern' => '/(?:(?:ab){1}c)+d/', 'optimized' => '/(?:(?:ab)c)+d/'];
        yield 'branches taken once' => ['pattern' => '/(?:ab|cd){1}e/', 'optimized' => '/(?:ab|cd)e/'];
        yield 'an option set in what is taken once' => ['pattern' => '/(?:(?i)a){1}a/', 'optimized' => '/(?:(?i)a)a/'];
        yield 'a letter that goes on a counted run, out of its group' => ['pattern' => '/a{2}(?:ab)c/', 'optimized' => '/a{3}bc/'];
        yield 'one before the run' => ['pattern' => '/(?:ba)a{2}/', 'optimized' => '/ba{3}/'];
        yield 'one in two groups' => ['pattern' => '/a{2}(?:a(?:b)c)d/', 'optimized' => '/a{3}bcd/'];
        yield 'one beside an escape' => ['pattern' => '/a{2}(?:a\$)b/', 'optimized' => '/a{3}\$b/'];
        yield 'a letter past ASCII under u' => ['pattern' => '/é{2}(?:éa)b/u', 'optimized' => '/é{3}ab/u'];
        yield 'digits written twice' => ['pattern' => '/[90-9]x/', 'optimized' => '/\dx/'];
        yield 'digits written twice, repeated' => ['pattern' => '/[0-9][00-9]{0,}x/', 'optimized' => '/\d\d*x/'];
        yield 'the same bound twice after a quoted run' => ['pattern' => '/(?:\Qa[\E[1\.]{2,2}[+][)]{2}){1}?/', 'optimized' => '/(?:a\[[1.]{2}[+][)]{2})/'];
        yield 'digits taken once after a backreference' => ['pattern' => '/(a)\\1(?:23){1}/', 'optimized' => '/(a)\\1(?:)23/'];
        // Sorted, the class would take a backslash: written again under its
        // new quantifier with that backslash, it was sorted the next time.
        yield 'a class left as written under a new quantifier' => ['pattern' => '/[>=<^~]{1,}x/', 'optimized' => '/[>=<^~]+x/'];
        yield 'one out of its group' => ['pattern' => '/(?:[>=<^~])+/', 'optimized' => '/[>=<^~]+/'];
        yield 'one of parentheses' => ['pattern' => '/[)(*^]{1,}/', 'optimized' => '/[)(*^]+/'];
        yield 'one beside backslashes that said nothing' => ['pattern' => '/[>=<^~]{1,}\-\-\-x/', 'optimized' => '/[>=<^~]+---x/'];
        yield 'one that loses its own' => ['pattern' => '/[\>=<^~]{1,}x/', 'optimized' => '/[>=<^~]+x/'];
    }
}
