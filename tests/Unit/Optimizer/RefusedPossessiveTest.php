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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under the possessive option, a rewrite whose possessive quantifier the
 * check of the result cannot prove is written again without the
 * possessive step: the solver refuses every possessive in a pattern that
 * holds "\K" or a reference, and the other rewrites, the "s" nothing reads
 * dropped or "[0-9]" written "\d", ship on their own. Beside a lookaround,
 * a word boundary or an atomic group, a possessive that gives nothing back
 * is proven, and ships with them.
 */
final class RefusedPossessiveTest extends TestCase
{
    private const SUBJECTS = ['', 'x', 'y', '1x', '1xy', '12x', '12xz', '1y', '1yx', 'a1x', 'x1y', '1x1', '1x1y', '12x34', '12x34y', '1 x', "1x\n", '1X', '1Xy', 'xy1x'];

    #[Test]
    #[DataProvider('provideRefusedPossessives')]
    public function test_the_other_rewrites_ship_without_the_refused_possessive(string $pattern, string $optimized): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertNotContains(Rewriter::POSSESSIVE, $result->changes);
        $this->assertSame((new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern)->optimized, $result->optimized, 'The rewrite is the one made without the possessive option.');
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideRefusedPossessives(): iterable
    {
        yield 'a match start reset' => ['pattern' => '/\d+y\K/s', 'optimized' => '/\d+y\K/'];
        yield 'a match start reset, a class written as a shorthand' => ['pattern' => '/[0-9]+x\K/', 'optimized' => '/\d+x\K/'];
        yield 'a reference' => ['pattern' => '/(y)[0-9]+x\1/s', 'optimized' => '/(y)\d+x\1/'];
        yield 'a reference beside an atomic group' => ['pattern' => '/(y)(?>\1)[0-9]+x/s', 'optimized' => '/(y)(?>\1)\d+x/'];
        yield 'a match start reset beside a lookahead' => ['pattern' => '/y?\K[0-9]+x(?!y)/', 'optimized' => '/y?\K\d+x(?!y)/'];
        yield 'a reference beside a lookahead' => ['pattern' => '/(?=(x))\d+y\1?/s', 'optimized' => '/(?=(x))\d+y\1?/'];
        yield 'two repetitions, both left greedy' => ['pattern' => '/[0-9]+x\K[0-9]+/', 'optimized' => '/\d+x\K\d+/'];
        yield 'a caseless pattern' => ['pattern' => '/\d+x\K/is', 'optimized' => '/\d+x\K/i'];
        yield 'an extended pattern, laid out as written' => ['pattern' => '/\d+ x \K /xs', 'optimized' => '/\d+ x \K /x'];
    }

    /**
     * Beside a lookaround, a word boundary or an atomic group, the check
     * reads what it may read where the quantifier would give back: a
     * possessive it proves ships with the other rewrites, the rewrite made
     * once.
     *
     * @param list<string> $changes
     * @param string|null  $before  a release the pattern stays as written for
     */
    #[Test]
    #[DataProvider('providePossessivesProvenBesideALookaround')]
    public function test_a_possessive_proven_beside_a_lookaround_ships_with_the_other_rewrites(string $pattern, string $optimized, array $changes, ?string $before = null): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($changes, $result->changes);
        if (null !== $before) {
            $kept = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => $before])))->optimize($pattern, new OptimizerOptions(possessive: true));
            $this->assertSame($pattern, $kept->optimized, 'PCRE2 '.$before);
            $this->assertSame([], $kept->changes, 'PCRE2 '.$before);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, changes: list<string>, before?: string}>
     */
    public static function providePossessivesProvenBesideALookaround(): iterable
    {
        yield 'a lookahead after the repetition' => ['pattern' => '/\d+x(?!y)/s', 'optimized' => '/\d++x(?!y)/', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'a lookahead before the repetition' => ['pattern' => '/(?=x)\d+y/s', 'optimized' => '/(?=x)\d++y/', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'a lookbehind before the repetition' => ['pattern' => '/(?<=a)[0-9]+x/s', 'optimized' => '/(?<=a)\d++x/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'a negative lookbehind before the repetition' => ['pattern' => '/(?<!a)[0-9]+x/', 'optimized' => '/(?<!a)\d++x/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'a class written as a shorthand' => ['pattern' => '/[0-9]+x(?!y)/', 'optimized' => '/\d++x(?!y)/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'two repetitions, the one before the lookahead left greedy' => ['pattern' => '/[0-9]+x[0-9]+(?!y)/', 'optimized' => '/\d++x\d+(?!y)/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'a caseless pattern' => ['pattern' => '/\d+x(?!y)/is', 'optimized' => '/\d++x(?!y)/i', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'an extended pattern, laid out as written' => ['pattern' => '/\d+ x (?!y) /xs', 'optimized' => '/\d++ x (?!y) /x', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'a word boundary after it' => ['pattern' => '/\d+y\b/s', 'optimized' => '/\d++y\b/', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'no word boundary after it' => ['pattern' => '/[0-9]+x\B/', 'optimized' => '/\d++x\B/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'a word boundary before the repetition, a lookahead after it' => ['pattern' => '/\b[0-9]+x(?!y)/', 'optimized' => '/\b\d++x(?!y)/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'two repetitions, the one before the word boundary left greedy' => ['pattern' => '/[0-9]+x[0-9]+\b/', 'optimized' => '/\d++x\d+\b/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'a caseless pattern that holds a word boundary' => ['pattern' => '/\d+x\b/is', 'optimized' => '/\d++x\b/i', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'an extended pattern that holds a word boundary, laid out as written' => ['pattern' => '/\d+ x \b /xs', 'optimized' => '/\d++ x \b /x', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'an atomic group before the repetition' => ['pattern' => '/(?>y)[0-9]+x/s', 'optimized' => '/(?>y)\d++x/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        yield 'an atomic group that reads what follows the repetition' => ['pattern' => '/[0-9]+x(?>[0-9]+|y)/', 'optimized' => '/\d++x(?>\d++|y)/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE], 'before' => '10.42'];
        yield 'a repetition in a lookahead' => ['pattern' => '/(?=[0-9]+x)1/', 'optimized' => '/(?=\d++x)1/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
        yield 'a repetition ending a negative lookahead' => ['pattern' => '/(?!x[0-9]+)x/', 'optimized' => '/(?!x\d++)x/', 'changes' => [Rewriter::DIGITS, Rewriter::POSSESSIVE]];
    }

    /**
     * A possessive the check proves ships with the rest, the rewrite made
     * once.
     */
    #[Test]
    public function test_a_proven_possessive_still_ships(): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched('/[0-9]+x/s', $subject), self::matched('/\d++x/', $subject), \sprintf('Oracle: the two differ on "%s".', $subject));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize('/[0-9]+x/s', new OptimizerOptions(possessive: true));

        $this->assertSame('/\d++x/', $result->optimized);
        $this->assertSame([Rewriter::DIGITS, Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG], $result->changes);
    }

    /**
     * The rewrite made again goes through the checks the first went
     * through: one PCRE refuses, or the check cannot prove, leaves the
     * pattern as written, but for a flag nothing in it reads.
     */
    #[Test]
    public function test_the_rewrite_made_again_is_checked_as_the_first(): void
    {
        // The PCRE2 PHP 8.2 bundles refuses a lookbehind branch of two
        // lengths: the lookbehind factorized, possessive or not. The "s"
        // no dot reads goes on its own, the class and the lookbehind as
        // written.
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43'), EngineProbe::compiles('/(?<=ab(?:c|de))\d+x/'));
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched('/(?<=abc|abde)[0-9]+x/s', 'abc'.$subject), self::matched('/(?<=abc|abde)[0-9]+x/', 'abc'.$subject), \sprintf('Oracle: the flag changes the match on "%s".', $subject));
        }

        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.2']);
        $this->assertTrue($parser->validate('/(?<=abc|abde)[0-9]+x/s')->isValid);
        $this->assertFalse($parser->validate('/(?<=ab(?:c|de))\d+x/')->isValid);

        $refused = (new Optimizer($parser))->optimize('/(?<=abc|abde)[0-9]+x/s', new OptimizerOptions(possessive: true, factorize: true));
        $this->assertSame('/(?<=abc|abde)[0-9]+x/', $refused->optimized);
        $this->assertSame([Rewriter::UNUSED_FLAG], $refused->changes);

        // Past the alignment the in-place proof may fill, the rewrite
        // without the possessive is not proven either.
        $pattern = '/y?\K'.str_repeat('\\d', 4).str_repeat('b?c?', 600).str_repeat('[e-g]', 4).'[0-9]+x/';
        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44']));
        $this->assertNotSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized, 'Unchecked, the rewrite is made.');

        $this->assertSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(possessive: true))->optimized);
    }

    /**
     * What preg_match() answers, with the text and the offset of the match
     * and of each group.
     *
     * @return array{int|false, array<array-key, mixed>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);

        return [$result, $matches];
    }
}
