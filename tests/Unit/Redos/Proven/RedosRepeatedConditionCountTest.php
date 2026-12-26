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

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\PnfaBuilder;
use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The steps of an attempt are counted on the pattern with each character a
 * repeat reads in a group of its own. A repeated condition the model does
 * not read is no such character: it holds repeats itself.
 */
final class RedosRepeatedConditionCountTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideLoopsBeforeARepeatedCondition')]
    public function test_an_exponential_loop_before_a_repeated_condition_is_proven(string $pattern, string $suffix): void
    {
        $this->requiresCompile($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, str_repeat('a', 30).$suffix, 1_000_000), 'Oracle: PHP gives up on thirty "a".');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $analysis->witness->build(30), 1_000_000), 'Oracle: nor does it end on the witness.');
    }

    /**
     * @return iterable<string, array{pattern: string, suffix: string}>
     */
    public static function provideLoopsBeforeARepeatedCondition(): iterable
    {
        yield 'a run in the second branch' => ['pattern' => '/^(?:a|a)+(?(?=a+(?:b)?+)b|\h[ab]*)?b{2,}a/', 'suffix' => '!ba'];
        yield 'a run in the first branch' => ['pattern' => '/^(?:a|a)+(?(?=a+(?:b)?+)b[ab]*|c)?b{2,}a/', 'suffix' => '!ba'];
        yield 'a run in each branch, repeated without bound' => ['pattern' => '/^(?:a|a)+(?(?=c+(?:b)?+)[cb]+|\h[ab]*)*x/', 'suffix' => '!x'];
        yield 'a run in a condition that tests a group' => ['pattern' => '/^(a|a)+(?(1)b[ab]*|c+)?x/', 'suffix' => '!x'];
    }

    /**
     * What is counted reads what the pattern reads: a parenthesis closed
     * after the condition's assertion made each branch one of the loop.
     */
    #[Test]
    #[DataProvider('provideRepeatedConditions')]
    public function test_the_pattern_counted_matches_what_the_pattern_does(string $pattern): void
    {
        $this->requiresCompile($pattern);
        $regex = RegexParser::create()->parse($pattern);
        $target = PcreTarget::runtime();
        $searches = (new PnfaBuilder($regex, new Budget(1_000_000, 100_000), 10, $target, endsAtTheUnread: true))->build();
        $countable = SearchCostProver::countable($pattern, $regex, $searches, $target);
        $this->assertNotFalse(@preg_match($countable, ''), 'Oracle: '.$countable.' does not compile.');

        foreach (['aad', 'aabd', 'aacd', 'aabcbd', 'aaccd', 'aabbd', 'aa', 'aad!'] as $subject) {
            $expected = preg_match($pattern, $subject, $matches);
            $this->assertSame([$expected, $matches], [preg_match($countable, $subject, $counted), $counted], $countable.' on '.$subject);
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRepeatedConditions(): iterable
    {
        yield 'a refused lookahead' => ['pattern' => '/^(?:a|a)+(?(?!b+(?:c)?+)b|c)*d/'];
        yield 'a lookahead' => ['pattern' => '/^(?:a|a)+(?(?=b+(?:c)?+)b|c)*d/'];
        yield 'a lookahead, a run in each branch' => ['pattern' => '/^(?:a|a)+(?(?=b+(?:c)?+)b+|c+)*d/'];
    }
}
