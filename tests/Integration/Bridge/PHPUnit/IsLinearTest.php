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

namespace PHPRegex\Tests\Integration\Bridge\PHPUnit;

use PHPRegex\PHPUnit\Constraint\IsLinearPattern;
use PHPRegex\PHPUnit\RegexAssertions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PlainRegexAssert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * The IsLinearPattern constraint and its trait doors: a proven-linear
 * pattern passes, and every failure leads with its verdict's stable
 * prefix — "proven unsafe:" for a held witness or a quadratic search,
 * "could not analyze:" for a budget, a model or a parse refusal, or a
 * search the analysis did not read — so a quarantine can tell the two
 * apart on the first line alone. assertPatternIsLinear() speaks of one
 * search, the one of preg_match(); assertPatternIsLinearForEveryMatch()
 * of the functions that look for every match too.
 */
final class IsLinearTest extends TestCase
{
    use RegexAssertions;

    #[Test]
    public function test_is_linear_passes_on_a_proven_linear_pattern(): void
    {
        $this->assertThat('/^a+$/', new IsLinearPattern());
    }

    #[DataProvider('provideProvenUnsafePatterns')]
    #[Test]
    public function test_is_linear_fails_proven_unsafe_with_the_witness_leading(string $pattern): void
    {
        $failure = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinear($pattern);
        });

        $this->assertStringStartsWith('proven unsafe:', $failure);
        $this->assertStringContainsString('!b', $failure);
    }

    /**
     * One match attempt of these patterns is proven linear — isProvenSafe()
     * alone would pass them — but the unanchored search retries that
     * attempt at every start, a cost the analyzer holds a witness for, so
     * the searchCost guard fails them under the honest name.
     */
    #[DataProvider('provideQuadraticSearchPatterns')]
    #[Test]
    public function test_is_linear_fails_a_quadratic_search_a_linear_attempt_would_excuse(string $pattern): void
    {
        $failure = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinear($pattern);
        });

        $this->assertStringStartsWith('proven unsafe:', $failure);
        $this->assertStringContainsString('quadratic unanchored search', $failure);
    }

    /**
     * preg_match() stops at the first empty match of /(?:a+\d)?/, at once;
     * the cost the analyzer holds is the one of the functions that look for
     * every match, which the assertion leaves out.
     */
    #[Test]
    public function test_is_linear_passes_a_search_quadratic_only_for_every_match(): void
    {
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1, preg_match('/(?:a+\d)?/', $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['', 0], $matches[0]);

        $analysis = (new RedosAnalyzer())->analyze('/(?:a+\d)?/');
        $this->assertNull($analysis->searchCost);
        $this->assertInstanceOf(RedosSearchCost::class, $analysis->everyMatchSearchCost);

        self::assertPatternIsLinear('/(?:a+\d)?/');
    }

    /**
     * The twin of the test above: the same pattern through the assertion
     * for the functions that look for every match. After the empty match
     * at each offset of a run of "a", PHP retries the offset for a match
     * that is not empty, and the retry reads the rest of the run: 250
     * steps more when it starts 250 characters earlier.
     */
    #[Test]
    public function test_is_linear_for_every_match_fails_a_search_quadratic_only_for_every_match(): void
    {
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1002, preg_match_all(PcreInterpreter::pattern('/(?:a+\d)?/'), $subject), 'Oracle: an empty match at each offset, the end included.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:a+\d)?/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry does not read the rest of the run.');

        $failure = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:a+\d)?/');
        });

        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $failure);
        $this->assertStringContainsString("a run of 'a'", $failure);
        $this->assertStringContainsString('degree-2 witness', $failure);
    }

    /**
     * "(?! +)" reads the rest of a run of spaces at each offset before it
     * fails, and the search starts an attempt at each until the "!": the
     * analysis proves one attempt linear and does not read that search.
     * Neither assertion may call the pattern linear.
     */
    #[Test]
    public function test_is_linear_fails_could_not_analyze_when_the_search_was_not_read(): void
    {
        $this->assertSame(1, preg_match('/(?! +)[^x]/', '   !', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['!', 3], $matches[0], 'Oracle: the attempts on the spaces fail, the search goes on to the "!".');

        $analysis = (new RedosAnalyzer())->analyze('/(?! +)[^x]/');
        $this->assertNull($analysis->searchCost);
        $this->assertFalse($analysis->isSearchRead());

        $failure = $this->failingMessage(static function (): void {
            self::assertPatternIsLinear('/(?! +)[^x]/');
        });
        $this->assertStringStartsWith('could not analyze: unanchored search not read exactly.', $failure);

        $forEveryMatch = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?! +)[^x]/');
        });
        $this->assertSame($failure, $forEveryMatch);
    }

    /**
     * Each match of "a(?:a+\d|a{1,100})?" in a run of "a" holds 101
     * characters, found once "a+" has read the rest of the run: 250 steps
     * more for an attempt started 250 characters earlier. preg_match()
     * stops at the first one, and the analysis reads its search; it does
     * not read what the ten calls of the functions that look for every
     * match cost.
     */
    #[Test]
    public function test_is_linear_for_every_match_fails_could_not_analyze_when_that_search_was_not_read(): void
    {
        $pattern = '/a(?:a+\d|a{1,100})?/';
        $subject = str_repeat('a', 1000);
        $this->assertSame(10, preg_match_all(PcreInterpreter::pattern($pattern), $subject), 'Oracle: the run holds ten matches.');
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt does not read the rest of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->hasQuadraticSearch());
        $this->assertTrue($analysis->isSearchRead());
        $this->assertFalse($analysis->isEveryMatchSearchRead());

        self::assertPatternIsLinear($pattern);

        $failure = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinearForEveryMatch($pattern);
        });
        $this->assertStringStartsWith('could not analyze: search of every match not read exactly.', $failure);
    }

    #[Test]
    public function test_is_linear_for_every_match_passes_on_a_pattern_proven_safe(): void
    {
        $this->assertSame(1, preg_match_all('/^a+$/', 'aaa'));

        self::assertPatternIsLinearForEveryMatch('/^a+$/');
        $this->assertThat('/^a+$/', new IsLinearPattern(everyMatch: true));
        PlainRegexAssert::assertPatternIsLinearForEveryMatch('/^[a-z0-9-]{3,}$/');
    }

    /**
     * What fails assertPatternIsLinear() fails the assertion for every
     * match in the same words: an unsafe attempt, a quadratic unanchored
     * search, a verdict that was not reached.
     */
    #[DataProvider('provideProvenUnsafePatterns')]
    #[DataProvider('provideQuadraticSearchPatterns')]
    #[DataProvider('provideUnprovenPatterns')]
    #[Test]
    public function test_is_linear_for_every_match_fails_as_is_linear_does(string $pattern): void
    {
        $failure = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinear($pattern);
        });
        $forEveryMatch = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinearForEveryMatch($pattern);
        });

        $this->assertSame($failure, $forEveryMatch);
    }

    /**
     * The two verdicts of a pattern are memoized together, whichever
     * assertion asks first: each keeps its own answer.
     */
    #[Test]
    public function test_is_linear_and_its_twin_keep_their_own_verdict_in_either_order(): void
    {
        $this->assertSame(1, preg_match('/(?:b+\d)?/', 'bbb!', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['', 0], $matches[0], 'Oracle: preg_match() stops at the first, empty match.');

        self::assertPatternIsLinear('/(?:b+\d)?/');
        $after = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:b+\d)?/');
        });
        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $after);
        self::assertPatternIsLinear('/(?:b+\d)?/');

        $before = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:c+\d)?/');
        });
        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $before);
        self::assertPatternIsLinear('/(?:c+\d)?/');
        $this->assertSame($before, $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:c+\d)?/');
        }));
    }

    /**
     * The trait door words its failure from the verdict the constraint
     * reached, the caller's note after it, and the constraint says which
     * search it speaks of.
     */
    #[Test]
    public function test_is_linear_for_every_match_carries_the_verdict_through_both_doors(): void
    {
        $constraint = new IsLinearPattern(everyMatch: true);
        $this->assertSame('is proven to find every match in linear time', $constraint->toString());
        $this->assertSame('is proven to match in linear time', (new IsLinearPattern())->toString());
        $this->assertFalse($constraint->evaluate('/(?:a+\d)?/', '', true));
        $verdict = $constraint->verdict();
        $this->assertNotNull($verdict);
        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $verdict);

        try {
            PlainRegexAssert::assertPatternIsLinearForEveryMatch('/(?:a+\d)?/', 'the custom note');
            self::fail('Expected the assertion to fail.');
        } catch (ExpectationFailedException $failure) {
            $this->assertSame($verdict."\nthe custom note", $failure->getMessage());
            $previous = $failure->getPrevious();
            $this->assertInstanceOf(ExpectationFailedException::class, $previous);
            // The failure shows the pattern exported, its backslash doubled.
            $this->assertStringStartsWith("the custom note\nFailed asserting that '/(?:a+\\\\d)?/' is proven to find every match in linear time.\n", $previous->getMessage());
        }

        $refused = $this->failingMessage(function (): void {
            $this->assertThat(42, new IsLinearPattern(everyMatch: true));
        });
        $this->assertStringContainsString('the pattern must be a string, int given', $refused);
    }

    #[DataProvider('provideUnprovenPatterns')]
    #[Test]
    public function test_is_linear_fails_could_not_analyze_when_no_verdict_was_reached(string $pattern): void
    {
        $failure = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinear($pattern);
        });

        $this->assertStringStartsWith('could not analyze:', $failure);
    }

    #[Test]
    public function test_is_linear_carries_the_verdict_through_the_constraint_door(): void
    {
        $failure = $this->failingMessage(function (): void {
            $this->assertThat('/(a+)+b/', new IsLinearPattern());
        });

        $this->assertStringStartsWith('Failed asserting that', $failure);
        $this->assertStringContainsString('proven unsafe:', $failure);
        $this->assertStringContainsString('!b', $failure);
    }

    /**
     * The verdicts are memoized per pattern for the process: the analyzer
     * is deterministic per release, so the rerun answers with the very
     * message the first call built.
     */
    #[Test]
    public function test_is_linear_answers_the_same_on_the_memoized_rerun(): void
    {
        $first = $this->failingMessage(static function (): void {
            self::assertPatternIsLinear('/(a+)(?1)$/');
        });

        $rerun = $this->failingMessage(static function (): void {
            self::assertPatternIsLinear('/(a+)(?1)$/');
        });

        $this->assertSame($first, $rerun);
    }

    /**
     * The operand is the pattern, and a non-string one is refused with what
     * arrived, never handed to the analyzer.
     */
    #[Test]
    public function test_is_linear_refuses_a_non_string_operand(): void
    {
        $failure = $this->failingMessage(function (): void {
            $this->assertThat(42, new IsLinearPattern());
        });

        $this->assertStringContainsString('the pattern must be a string, int given', $failure);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideProvenUnsafePatterns(): iterable
    {
        // The nested quantifier holds an exponential witness ending "!b".
        yield 'nested quantifier' => ['pattern' => '/(a+)+b/'];
        // The alternation's branches agree, so the backtracking is the same
        // exponential one under another spelling.
        yield 'ambiguous alternation' => ['pattern' => '/(a|a)*b/'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideQuadraticSearchPatterns(): iterable
    {
        // Each start of a run of letters is retried against the digit.
        yield 'letters before a digit' => ['pattern' => '/[a-z]+\d/'];
        // The anchored end leaves the search to try every start of a run
        // of spaces.
        yield 'trailing space run' => ['pattern' => '/\s+$/'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideUnprovenPatterns(): iterable
    {
        // Four thousand and ninety-six states deep, past the budget.
        yield 'budget exhausted' => ['pattern' => '/^(?:(?:a{16}){16}){16}$/'];
        // A backreference is outside the analyzer's model.
        yield 'backreference outside the model' => ['pattern' => '/(a+)\1/'];
        // A subroutine recursion is outside it too.
        yield 'recursion outside the model' => ['pattern' => '/(a+)(?1)$/'];
        // A pattern that does not parse cannot be judged either.
        yield 'parse-invalid pattern' => ['pattern' => '/(a/'];
    }

    /**
     * The failure message of an assertion that had to fail, so its wording
     * can be pinned; fail() escapes the catch by throwing the parent class.
     *
     * @param callable(): mixed $assertion
     */
    private function failingMessage(callable $assertion): string
    {
        try {
            $assertion();
            self::fail('Expected the assertion to fail.');
        } catch (ExpectationFailedException $failure) {
            return $failure->getMessage();
        }
    }
}
