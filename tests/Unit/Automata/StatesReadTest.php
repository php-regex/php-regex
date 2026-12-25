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

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Options\SolverStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The transition budget counts the moves of an automaton, and the states
 * behind one move grow with the pattern: a move of the right pattern below
 * reads its twenty "c?" again each time. withStatesRead() counts
 * those states, for a caller that has to answer in time; the options as
 * they are count none.
 */
final class StatesReadTest extends TestCase
{
    private const LEFT = '/[ab]*a[ab]{4}/';
    private const RIGHT = '/(?:(?:c?){20}[ab])*a[ab]{4}/';

    #[Test]
    #[DataProvider('provideSearches')]
    public function test_a_search_that_reads_too_many_states_is_given_up_on(SolverStrategy $strategy, DeterminizationAlgorithm $algorithm): void
    {
        self::assertTheRightOneMatchesWhatTheLeftOneDoes();

        $options = (new SolverOptions(determinizationAlgorithm: $algorithm))->withStrategy($strategy);
        $solver = new LanguageSolver();
        $this->assertTrue($solver->subsetOf(self::LEFT, self::RIGHT, $options)->isSubset);
        $this->assertTrue($solver->subsetOf(self::LEFT, self::RIGHT, $options->withStatesRead(1_000_000))->isSubset);

        $refusal = null;

        try {
            $solver->subsetOf(self::LEFT, self::RIGHT, $options->withStatesRead(500));
        } catch (ComplexityException $refusal) {
        }

        $this->assertInstanceOf(ComplexityException::class, $refusal);
        $this->assertTrue($refusal->isLimitReached());
        $this->assertSame(500, $refusal->limit);
        // Given up on as the limit is passed, not at the end of the search:
        // one move past it at most.
        $this->assertLessThan(1000, $refusal->diagnostic['consumed'] ?? null);
    }

    /**
     * @return iterable<string, array{strategy: SolverStrategy, algorithm: DeterminizationAlgorithm}>
     */
    public static function provideSearches(): iterable
    {
        yield 'the lazy search' => ['strategy' => SolverStrategy::Lazy, 'algorithm' => DeterminizationAlgorithm::SubsetIndexed];
        yield 'the eager search' => ['strategy' => SolverStrategy::Eager, 'algorithm' => DeterminizationAlgorithm::SubsetIndexed];
        yield 'the eager search, plain subset construction' => ['strategy' => SolverStrategy::Eager, 'algorithm' => DeterminizationAlgorithm::Subset];
    }

    /**
     * The count runs over every question asked with the options: a caller
     * that asks three of them bounds the three together. Options made from
     * them start again.
     */
    #[Test]
    public function test_the_questions_asked_with_the_options_share_the_count(): void
    {
        self::assertTheRightOneMatchesWhatTheLeftOneDoes();

        $solver = new LanguageSolver();
        $options = (new SolverOptions())->withStatesRead(1_000_000);
        $this->assertTrue($solver->subsetOf(self::LEFT, self::RIGHT, $options)->isSubset);
        $asked = 1;

        try {
            for (; $asked < 10_000; $asked++) {
                $solver->subsetOf(self::LEFT, self::RIGHT, $options);
            }
        } catch (ComplexityException $refusal) {
            $this->assertSame(1_000_000, $refusal->limit);
        }

        $this->assertLessThan(10_000, $asked);
        $this->assertTrue($solver->subsetOf(self::LEFT, self::RIGHT, $options->withStatesRead(1_000_000))->isSubset);
    }

    /**
     * Every string of a and b up to nine characters, run on the engine: the
     * right pattern matches the whole of each one the left pattern does.
     */
    private static function assertTheRightOneMatchesWhatTheLeftOneDoes(): void
    {
        $matched = 0;
        $missed = [];
        for ($length = 0; $length < 10; $length++) {
            for ($number = 0; $number < 2 ** $length; $number++) {
                $subject = 0 === $length ? '' : strtr(\sprintf('%0'.$length.'b', $number), '01', 'ab');
                if (1 !== preg_match('/^(?:'.substr(self::LEFT, 1, -1).')\z/', $subject)) {
                    continue;
                }

                $matched++;
                if (1 !== preg_match('/^(?:'.substr(self::RIGHT, 1, -1).')\z/', $subject)) {
                    $missed[] = $subject;
                }
            }
        }

        self::assertGreaterThan(100, $matched);
        self::assertSame([], $missed);
    }
}
