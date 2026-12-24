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
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A group that reads a few texts only, a quote mostly, makes the pattern the
 * alternation of what follows it after each of them, the reference read as
 * that text: /(['"])(.*?)\1;/ is /(?:"(?:.*?)"|'(?:.*?)');/ for an attempt.
 */
final class RedosReferenceToAFewTextsTest extends TestCase
{
    #[Test]
    #[DataProvider('provideSlowPatterns')]
    public function test_a_reference_to_one_of_a_few_texts_is_read_as_it(string $pattern, int $degree): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $message);
        $this->assertSame($degree, $analysis->degree, $message);
        $this->assertFalse($analysis->isLowerBound, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(0.85 * 2 ** $degree, $long / $short, \sprintf('Oracle: %s: %d -> %d steps.', $message, $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, degree: int}>
     */
    public static function provideSlowPatterns(): iterable
    {
        yield 'a quote' => ['pattern' => '/^(["\'])(.*?)\1.*;$/', 'degree' => 2];
        yield 'a quote, or none' => ['pattern' => '/^action=\s*(["\']?)([^>\s"\']+)\1[^>]*>$/i', 'degree' => 2];
        yield 'a named group' => ['pattern' => '/^(?<quote>["\'`])x*x*\k<quote>$/', 'degree' => 2];
        yield 'words, in either case' => ['pattern' => '/^<(script|style)>.*<b>.*<\/\1>$/i', 'degree' => 2];
        yield 'a counted run' => ['pattern' => '/^(={1,6})(.+?) *\1#$/', 'degree' => 2];
        yield 'a group that may read nothing' => ['pattern' => '/^(?:(a)|b)c*c*\1$/', 'degree' => 2];
        yield 'a reference repeated' => ['pattern' => '/^(a|b)\1*\1*$/', 'degree' => 2];
        yield 'a reference in a lookahead' => ['pattern' => '/^(["\'])(?!\1)x*x*$/', 'degree' => 2];
    }

    #[Test]
    #[DataProvider('provideFastPatterns')]
    public function test_a_reference_that_costs_nothing_leaves_the_pattern_safe(string $pattern, string $prefix, string $run, string $tail): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 100).$tail);
        $long = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 200).$tail);
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $this->assertSame('safe (proven)', (new RedosAnalyzer())->analyze($pattern)->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string, tail: string}>
     */
    public static function provideFastPatterns(): iterable
    {
        yield 'a quoted string' => ['pattern' => '/^(["\'])[^"\']*\1$/', 'prefix' => '"', 'run' => 'a', 'tail' => '!'];
        yield 'an optional quote' => ['pattern' => '/^(\')?\w+\1$/', 'prefix' => "'", 'run' => 'a', 'tail' => '!'];
        // "\1" fails where the group did not match: the loop ends there.
        yield 'a group left out' => ['pattern' => '/^(?:(a)|b)(?:c*\1)+$/', 'prefix' => 'b', 'run' => 'c', 'tail' => '!'];
    }

    /**
     * What the reference reads is not known: a group that reads texts
     * without end, or more than a few; one read after its reference; one
     * another round of the loop may have set; one read in either case where
     * the reference reads one.
     */
    #[Test]
    #[DataProvider('provideReferencesLeftUnread')]
    public function test_any_other_reference_is_left_to_the_heuristics(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideReferencesLeftUnread(): iterable
    {
        yield 'a run' => ['pattern' => '/^(a+)-\1b*b*$/'];
        yield 'a letter' => ['pattern' => '/^([a-z])-\1b*b*$/'];
        yield 'a reference before its group' => ['pattern' => '/^(?:\2b*b*|(a)(c))+$/'];
        yield 'a group of an earlier round' => ['pattern' => '/^(?:(a)?b*b*\1)+$/'];
        yield 'a group in either case' => ['pattern' => '/^((?i)a)-\1b*b*$/'];
        yield 'two groups of one name' => ['pattern' => '/^(?J)(?:(?<n>a)|(?<n>b))-\k<n>c*c*$/'];
    }

    /**
     * Read as the texts in the order PCRE2 tries them, the pattern has the
     * matches of the reference.
     */
    #[Test]
    public function test_the_texts_are_the_ones_the_engine_reads(): void
    {
        foreach (['aXa' => 1, 'AXa' => 1, 'aXA' => 1, 'bXa' => 0] as $subject => $matches) {
            $this->assertSame($matches, preg_match('/^(a|b)X\1$/i', $subject), 'Oracle: '.$subject);
        }

        $this->assertSame([0, 1], [preg_match('/^((?i)a)X\1$/', 'aXA'), preg_match('/^((?i)a)X\1$/', 'AXA')], 'Oracle: the reference reads the case it was given.');
        $this->assertSame([1, 0], [preg_match('/^(?:(a)|b)\1?$/', 'b'), preg_match('/^(?:(a)|b)\1$/', 'b')], 'Oracle: a reference to a group left out fails.');
        $this->assertSame(1, preg_match('/^(?:(a)?b\1)+$/', 'abaababa'), 'Oracle: each round reads its own group.');
        $this->assertSame(1, preg_match('/^(?:(a)?b\1)+$/', 'ababa'), 'Oracle: a round without the group reads the one of the round before.');
    }
}
