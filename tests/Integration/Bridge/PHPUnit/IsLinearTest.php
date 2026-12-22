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
     * The first call of "^\s*|\s+$" ends on the empty match "^\s*" makes
     * at the subject's start; each call after it starts where "^" fails,
     * and "\s+$" reads the rest of the run from each offset: the search of
     * preg_match() stops at that first match, that of every match does
     * not.
     */
    #[Test]
    public function test_is_linear_for_every_match_fails_a_later_call_that_searches_the_run(): void
    {
        $subject = 'x'.str_repeat(' ', 1000).'x';
        $this->assertSame(1, preg_match('/^\s*|\s+$/', $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['', 0], $matches[0], 'Oracle: the first match is empty, at the subject\'s start.');
        $attempt = PcreAttemptSteps::pinned('/^\s*|\s+$/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 251) - PcreAttemptSteps::steps($attempt, $subject, 501), 'Oracle: an attempt of a later call does not read the rest of the run.');

        self::assertPatternIsLinear('/^\s*|\s+$/');
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/^\s*|\s+$/');
        });

        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $failure);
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

    /**
     * A held witness leads. The analysis does not read the search of
     * "/(?>a+\d)|z(?:z+\d)?/", whose atomic group it approximates, and
     * holds a witness for every match all the same: each match is one "z",
     * found by an attempt that reads the rest of the run of "z" for a
     * digit, 250 steps more when it starts 250 characters earlier. The
     * assertion for every match leads with what is proven, not with what
     * was not read.
     */
    #[Test]
    public function test_is_linear_for_every_match_leads_with_its_witness_over_a_search_that_was_not_read(): void
    {
        $pattern = '/(?>a+\d)|z(?:z+\d)?/';
        $subject = str_repeat('z', 1000);
        $this->assertSame(1000, preg_match_all(PcreInterpreter::pattern($pattern), $subject, $matches), 'Oracle: one match for each "z" of the run.');
        $this->assertSame(['z'], array_values(array_unique($matches[0])));
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt that finds a short match does not read the rest of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost);
        $this->assertFalse($analysis->isSearchRead());
        $this->assertSame('z', $analysis->everyMatchSearchCost?->run);

        $failure = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinear($pattern);
        });
        $this->assertStringStartsWith('could not analyze: unanchored search not read exactly.', $failure);

        $forEveryMatch = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinearForEveryMatch($pattern);
        });
        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $forEveryMatch);
        $this->assertStringContainsString("a run of 'z'", $forEveryMatch);
        $this->assertStringContainsString('degree-2 witness', $forEveryMatch);
    }

    /**
     * With no witness held, what was not read is said in the order of the
     * searches: the one preg_match() makes first, then the one of every
     * match. The analysis reads neither search of the pattern below and
     * holds no cost for either; only the order of the two refusals is
     * asserted here.
     */
    #[Test]
    public function test_is_linear_for_every_match_names_the_first_search_that_was_not_read(): void
    {
        $pattern = '/(?! +)[^x]|z(?:z+\d)?/';
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->hasQuadraticSearch());
        $this->assertFalse($analysis->isSearchRead());
        $this->assertFalse($analysis->isEveryMatchSearchRead());

        $forEveryMatch = $this->failingMessage(static function () use ($pattern): void {
            self::assertPatternIsLinearForEveryMatch($pattern);
        });
        $this->assertStringStartsWith('could not analyze: unanchored search not read exactly.', $forEveryMatch);
    }

    #[Test]
    public function test_is_linear_for_every_match_passes_on_a_pattern_proven_safe(): void
    {
        $this->assertSame(1, preg_match_all('/^a+$/', 'aaa'));

        self::assertPatternIsLinearForEveryMatch('/^a+$/');
        $this->assertThat('/^a+$/', IsLinearPattern::forEveryMatch());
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
        $constraint = IsLinearPattern::forEveryMatch();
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
            $this->assertThat(42, IsLinearPattern::forEveryMatch());
        });
        $this->assertStringContainsString('the pattern must be a string, int given', $refused);
    }

    /**
     * The scope of the constraint is in the name of its constructor, never
     * in an argument: "new" takes none and asks for the search of
     * preg_match(), forEveryMatch() asks for the one of every match too,
     * and each call builds a constraint that holds its own verdict.
     */
    #[Test]
    public function test_is_linear_pattern_names_its_scope_in_its_constructor(): void
    {
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1, preg_match('/(?:a+\d)?/', $subject, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['', 0], $matches[0], 'Oracle: preg_match() stops at the empty match at the start.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:a+\d)?/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry does not read the rest of the run.');

        $this->assertSame(0, (new \ReflectionClass(IsLinearPattern::class))->getConstructor()?->getNumberOfParameters() ?? 0);

        $forEveryMatch = IsLinearPattern::forEveryMatch();
        $this->assertNotSame($forEveryMatch, IsLinearPattern::forEveryMatch());
        $this->assertFalse($forEveryMatch->evaluate('/(?:a+\d)?/', '', true));
        $this->assertNull(IsLinearPattern::forEveryMatch()->verdict());

        $firstMatch = new IsLinearPattern();
        $this->assertTrue($firstMatch->evaluate('/(?:a+\d)?/', '', true));
        $this->assertNull($firstMatch->verdict());
        $this->assertNotNull($forEveryMatch->verdict());
    }

    /**
     * The negation follows the constraint: a pattern whose search the
     * analysis did not read is not one proven linear, so "not linear"
     * holds for it, and for every match it holds for a pattern quadratic
     * there alone.
     */
    #[Test]
    public function test_the_negated_constraint_holds_where_the_constraint_fails(): void
    {
        $this->assertSame(1, preg_match('/(?! +)[^x]/', '   !', $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame(['!', 3], $matches[0], 'Oracle: the attempts on the spaces fail, the search goes on to the "!".');
        $this->assertFalse((new RedosAnalyzer())->analyze('/(?! +)[^x]/')->isSearchRead());

        $this->assertThat('/(?! +)[^x]/', $this->logicalNot(new IsLinearPattern()));
        $this->assertThat('/(?! +)[^x]/', $this->logicalNot(IsLinearPattern::forEveryMatch()));

        $this->assertSame(1, preg_match_all('/^a+$/', 'aaa'));
        $failure = $this->failingMessage(function (): void {
            $this->assertThat('/^a+$/', $this->logicalNot(IsLinearPattern::forEveryMatch()));
        });
        $this->assertStringContainsString('/^a+$/', $failure);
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
