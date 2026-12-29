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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 10.34 to 10.39 look for the letter of "[bB]{2}" in the case written
 * first alone: "/[bB]{2}/" finds nothing in "BB". A rewrite the check does
 * not read, its option off, writes no such repeat, counts none otherwise and
 * leaves a pattern that holds one as it is.
 */
final class RepeatedCasePairUncheckedTest extends TestCase
{
    #[Test]
    #[DataProvider('provideRepeats')]
    public function test_no_repeat_of_two_cases_is_written_for_a_release_that_misreads_it(string $pattern, string $counted, string $subject): void
    {
        $engine = PcreTarget::runtime();
        $misreads = $engine->pcreAtLeast('10.34') && !$engine->pcreAtLeast('10.40');
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame($misreads ? 0 : 1, preg_match($counted, $subject));

        $options = new OptimizerOptions(verifyWithAutomata: false);
        $optimized = [];
        foreach (['10.33', '10.34', '10.39', '10.40'] as $release) {
            $optimized[$release] = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->optimize($pattern, $options)->optimized;
        }

        $this->assertSame(['10.33' => $counted, '10.34' => $pattern, '10.39' => $pattern, '10.40' => $counted], $optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, counted: string, subject: string}>
     */
    public static function provideRepeats(): iterable
    {
        yield 'a run of the class' => ['pattern' => '/x[bB][bB][bB][bB]/', 'counted' => '/x[bB]{4}/', 'subject' => 'xBBBB'];
        yield 'the class before its own repeat' => ['pattern' => '/x[bB][bB]+/', 'counted' => '/x[bB]{2,}/', 'subject' => 'xBB'];
        yield 'the class behind its own repeat' => ['pattern' => '/[xX]{2}[xX]/', 'counted' => '/[xX]{3}/', 'subject' => 'xXX'];
        yield 'an alternation of the two cases' => ['pattern' => '/x(?:b|B){2,}/', 'counted' => '/x[bB]{2,}/', 'subject' => 'xBB'];
        yield 'an alternation of the two cases, once, before a repeat of them' => ['pattern' => '/(?:x|X)[xX]{2,}/', 'counted' => '/[xX]{3,}/', 'subject' => 'xXX'];
        yield 'an alternation of the two cases before a repeat of them' => ['pattern' => '/(?:x|X)+[xX]{2}/', 'counted' => '/[xX]+[xX]{2}/', 'subject' => 'xXX'];
    }

    /**
     * An item repeated zero times has PCRE2 read the repeat behind it right:
     * it goes with neither of them.
     */
    #[Test]
    #[DataProvider('provideRepeatsBehindAZeroRepeat')]
    public function test_an_item_repeated_zero_times_stays_before_a_repeat_of_two_cases(string $pattern, string $shorter, string $subject): void
    {
        $engine = PcreTarget::runtime();
        $misreads = $engine->pcreAtLeast('10.34') && !$engine->pcreAtLeast('10.40');
        $this->assertSame([1, $misreads ? 0 : 1], [preg_match($pattern, $subject), preg_match($shorter, $subject)], 'PCRE2 '.\PCRE_VERSION);

        $options = new OptimizerOptions(verifyWithAutomata: false);
        $optimized = [];
        foreach (['10.33', '10.39', '10.40'] as $release) {
            $optimized[$release] = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->optimize($pattern, $options)->optimized;
        }

        $this->assertSame(['10.33' => $shorter, '10.39' => $pattern, '10.40' => $shorter], $optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideRepeatsBehindAZeroRepeat(): iterable
    {
        yield 'a digit' => ['pattern' => '/\d{0}[aA]{2}/', 'shorter' => '/[aA]{2}/', 'subject' => 'aA'];
        yield 'another pair of cases' => ['pattern' => '/[Ii]{0,0}[xX]{2}/', 'shorter' => '/[xX]{2}/', 'subject' => 'xX'];
    }

    /**
     * What stands around a repeat the pattern holds decides whether PCRE2
     * looks for its letter at all, so all of it stays, as where the rewrite
     * is checked.
     */
    #[Test]
    #[DataProvider('provideRewritesAroundARepeat')]
    public function test_a_repeat_the_pattern_holds_keeps_what_stands_around_it(string $pattern, string $rewrite, string $subject, int $foundWhereMisread): void
    {
        $engine = PcreTarget::runtime();
        $misreads = $engine->pcreAtLeast('10.34') && !$engine->pcreAtLeast('10.40');
        $this->assertSame([1, $misreads ? $foundWhereMisread : 1], [preg_match($pattern, $subject), preg_match($rewrite, $subject)], 'PCRE2 '.\PCRE_VERSION);

        foreach ([true, false] as $isChecked) {
            $options = new OptimizerOptions(verifyWithAutomata: $isChecked, factorize: true);
            $optimized = [];
            foreach (['10.33', '10.34', '10.39', '10.40'] as $release) {
                $optimized[$release] = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => $release])))->optimize($pattern, $options)->optimized;
            }
            $this->assertSame(['10.33' => $rewrite, '10.34' => $pattern, '10.39' => $pattern, '10.40' => $rewrite], $optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, foundWhereMisread: int}>
     */
    public static function provideRewritesAroundARepeat(): iterable
    {
        yield 'a prefix two branches share, before it' => ['pattern' => '/^(?:xy|x)[aA]{2}/', 'rewrite' => '/^(?:x(?:y)?)[aA]{2}/', 'subject' => 'xAA', 'foundWhereMisread' => 0];
        yield 'a count of one behind it' => ['pattern' => '/[bB]{2}a{1}/', 'rewrite' => '/[bB]{2}a/', 'subject' => 'bba', 'foundWhereMisread' => 1];
        yield 'the repeat itself, under i' => ['pattern' => '/[aA]{2}/i', 'rewrite' => '/a{2}/i', 'subject' => 'aA', 'foundWhereMisread' => 1];
    }
}
