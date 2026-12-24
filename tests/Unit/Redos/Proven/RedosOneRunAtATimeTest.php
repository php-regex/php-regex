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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two loops that read the same characters cost n^2 where the first one is
 * left at many places and each run of the second fails far from there. In
 * "^.*'.*'" the first ".*" is left before a quote only, and the run after
 * another quote has just matched on that one: the attempt tries one run of
 * the second ".*" that fails, whatever the subject.
 */
final class RedosOneRunAtATimeTest extends TestCase
{
    /**
     * @param list<string> $attacks
     */
    #[Test]
    #[DataProvider('provideFastPatterns')]
    public function test_a_loop_left_again_only_where_the_run_before_matched_is_safe(string $pattern, string $prefix, array $attacks): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        foreach ($attacks as $pump) {
            foreach (['', '!', "\n", "\n!", 'x'] as $end) {
                $short = PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 100).$end);
                $long = PcreAttemptSteps::steps($counted, $prefix.str_repeat($pump, 200).$end);
                $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps on "%s".', $pattern, $short, $long, addcslashes($pump, "\n")));
            }
        }

        $this->assertSame('safe (proven)', (new RedosAnalyzer())->analyze($pattern)->headline(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, attacks: list<string>}>
     */
    public static function provideFastPatterns(): iterable
    {
        yield 'a quote on each side' => ['pattern' => '/^(.*)\'(.*)\'(.*)/i', 'prefix' => '', 'attacks' => ["'", 'a', "a'"]];
        yield 'three fields' => ['pattern' => '/^field_block:.*:.*:(.*)/', 'prefix' => 'field_block:', 'attacks' => [':', 'a', 'a:']];
        yield 'two paragraphs' => ['pattern' => '/^<p>(.*?)<\/p>\s*<p>(.*?)<\/p>/', 'prefix' => '<p>', 'attacks' => ['</p><p>', '</p> ', '</p>', '<', 'a', '</p><p>a']];
        yield 'a separator of two letters' => ['pattern' => '/^.*ab.*b/', 'prefix' => '', 'attacks' => ['ab', 'a', 'b', 'aab']];
    }

    #[Test]
    #[DataProvider('provideSlowPatterns')]
    public function test_a_loop_left_while_the_run_before_goes_on_is_quadratic(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame('Polynomial backtracking, degree 2 (proven)', $analysis->headline(), $pattern);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(3.2, $long / $short, \sprintf('Oracle: %s on %s: %d -> %d steps.', $pattern, $witness->render(), $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSlowPatterns(): iterable
    {
        yield 'two quotes of two kinds' => ['pattern' => '/^.*\'.*"/'];
        yield 'a second separator that holds the first' => ['pattern' => '/^.*a.*ab/'];
        yield 'an end after the second quote' => ['pattern' => '/^.*\'.*\'x/'];
    }
}
