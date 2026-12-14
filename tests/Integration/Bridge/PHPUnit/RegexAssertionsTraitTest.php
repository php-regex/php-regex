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
use PHPRegex\Tests\Support\MatchesPatternCases;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PlainRegexAssert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

/**
 * The RegexAssertions trait itself: the same vocabulary rows the
 * constraint door takes pass through the trait on a TestCase and on a
 * bare subclass of Assert — the narrowest surface the trait still has to
 * work on — and each assertion's failure carries its verdict with the
 * caller's note after it, never a skip.
 */
final class RegexAssertionsTraitTest extends TestCase
{
    use MatchesPatternCases;
    use PcreGates;
    use RegexAssertions;

    /**
     * @param array<int|string, mixed> $expected
     */
    #[DataProvider('provideMatchExpectations')]
    #[Test]
    public function test_assert_pattern_matches_accepts_each_vocabulary_spelling(string $pattern, string $subject, array $expected): void
    {
        $this->requiresPhpReading($pattern);

        self::assertPatternMatches($pattern, $subject, $expected);
    }

    /**
     * @param array<int|string, mixed> $expected
     */
    #[DataProvider('provideMatchExpectations')]
    #[Test]
    public function test_assert_pattern_matches_works_on_a_bare_assert_subclass(string $pattern, string $subject, array $expected): void
    {
        $this->requiresPhpReading($pattern);

        PlainRegexAssert::assertPatternMatches($pattern, $subject, $expected);
    }

    /**
     * The expectation is named after what it holds: the captures.
     */
    #[Test]
    public function test_assert_pattern_matches_takes_the_captures_by_name(): void
    {
        self::assertPatternMatches(pattern: '/(?<year>\d{4})-(\d{2})/', subject: '2024-05', captures: ['year' => '2024', 2 => ['05', 5]], message: 'the year and the month');
    }

    #[Test]
    public function test_assert_pattern_does_not_match_passes_on_a_subject_the_pattern_misses(): void
    {
        self::assertPatternDoesNotMatch('/y/', 'x');
    }

    #[Test]
    public function test_assert_pattern_does_not_match_fails_with_the_callers_note_carried(): void
    {
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternDoesNotMatch('/b/', 'abc', 'the custom note');
        });

        $this->assertStringContainsString('the custom note', $failure);
    }

    /**
     * An unusable pattern fails loudly instead of passing as "not a match":
     * a pattern that does not parse never reaches "does not match".
     */
    #[Test]
    public function test_assert_pattern_does_not_match_fails_with_the_library_error_on_a_parse_invalid_pattern(): void
    {
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternDoesNotMatch('/(a/', 'a');
        });

        $this->assertStringStartsWith("Failed asserting that 'a' does not match the pattern '/(a/'.\n", $failure);
        $this->assertStringContainsString('Expected ) at end of input', $failure);
    }

    /**
     * The failure on a broken pattern runs through assertThat() like every
     * other, so PHPUnit counts the assertion and never also reports the
     * test as one that performed none.
     */
    #[Test]
    public function test_assert_pattern_does_not_match_counts_the_assertion_on_a_parse_invalid_pattern(): void
    {
        $before = self::getCount();

        $this->failingMessage(static function (): void {
            self::assertPatternDoesNotMatch('/a(/', 'x');
        });

        $this->assertSame($before + 1, self::getCount());
    }

    #[Test]
    public function test_assert_pattern_does_not_match_counts_the_assertion_on_a_bare_assert_subclass(): void
    {
        $before = self::getCount();

        $this->failingMessage(static function (): void {
            PlainRegexAssert::assertPatternDoesNotMatch('/a(/', 'x', 'the custom note');
        });

        $this->assertSame($before + 1, self::getCount());
    }

    /**
     * preg_match('/a/u', "\xFFa") answers false: the engine read nothing,
     * so the subject is not one the pattern misses.
     */
    #[Test]
    public function test_assert_pattern_does_not_match_fails_with_the_engine_error_on_an_invalid_utf8_subject(): void
    {
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternDoesNotMatch('/a/u', "\xFFa", 'the custom note');
        });

        $this->assertStringStartsWith("the custom note\n", $failure);
        $this->assertStringContainsString('Malformed UTF-8 characters', $failure);
    }

    #[Test]
    public function test_assert_pattern_compiles_passes_on_a_pattern_the_engine_takes(): void
    {
        self::assertPatternCompiles('/[a-z]+/');
    }

    /**
     * A refusal is an answer the engine gave, not a gap in the run: the
     * assertion fails carrying the PCRE message and the offset it names.
     */
    #[Test]
    public function test_assert_pattern_compiles_never_skips_a_refusal(): void
    {
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternCompiles('/x{2,1}/');
        });

        $this->assertStringContainsString('numbers out of order', $failure);
        $this->assertStringContainsString('at offset 5', $failure);
    }

    #[Test]
    public function test_assert_pattern_is_linear_fails_with_the_verdict_as_the_first_line(): void
    {
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternIsLinear('/(a+)+b/');
        });

        $this->assertStringStartsWith('proven unsafe:', $failure);
    }

    #[Test]
    public function test_assert_pattern_is_linear_works_on_a_bare_assert_subclass(): void
    {
        PlainRegexAssert::assertPatternIsLinear('/^[a-z0-9-]{3,}$/');

        $failure = $this->failingMessage(static function (): void {
            PlainRegexAssert::assertPatternIsLinear('/(a+)+b/', 'the custom note');
        });

        $this->assertStringStartsWith('proven unsafe:', $failure);
        $this->assertStringEndsWith("\nthe custom note", $failure);
    }

    /**
     * The trait door words its failure from the verdict the constraint
     * reached, the caller's note after it, and keeps the constraint's own
     * failure, its prose and the note first, as the previous exception.
     */
    #[Test]
    public function test_assert_pattern_is_linear_leads_with_the_constraints_verdict_and_keeps_its_failure(): void
    {
        $constraint = new IsLinearPattern();
        $this->assertFalse($constraint->evaluate('/(a+)+b/', '', true));
        $verdict = $constraint->verdict();
        $this->assertNotNull($verdict);

        try {
            self::assertPatternIsLinear('/(a+)+b/', 'the custom note');
            self::fail('Expected the assertion to fail.');
        } catch (ExpectationFailedException $failure) {
            $this->assertSame($verdict."\nthe custom note", $failure->getMessage());
            $previous = $failure->getPrevious();
            $this->assertInstanceOf(ExpectationFailedException::class, $previous);
            $this->assertStringStartsWith("the custom note\nFailed asserting that '/(a+)+b/' is proven to match in linear time.\n", $previous->getMessage());
        }
    }

    #[Test]
    public function test_is_linear_pattern_holds_no_verdict_before_it_is_evaluated_nor_for_a_linear_pattern(): void
    {
        $constraint = new IsLinearPattern();
        $this->assertNull($constraint->verdict());

        $this->assertTrue($constraint->evaluate('/^a+$/', '', true));
        $this->assertNull($constraint->verdict());
    }

    /**
     * The verdicts are memoized per pattern for the process: the analyzer
     * is deterministic per release, so the rerun answers with the very
     * message the first call built.
     */
    #[Test]
    public function test_assert_pattern_is_linear_answers_the_same_on_the_memoized_rerun(): void
    {
        $first = $this->failingMessage(static function (): void {
            self::assertPatternIsLinear('/(a|a)*b/');
        });

        $rerun = $this->failingMessage(static function (): void {
            self::assertPatternIsLinear('/(a|a)*b/');
        });

        $this->assertSame($first, $rerun);
    }

    /**
     * The assertion for the functions that look for every match fails as
     * its twin does, the verdict first, and on a pattern its twin passes:
     * after the empty match at each offset of a run of "a", PHP retries the
     * offset for a match that is not empty, and the retry of "/(?:a+\d)?/"
     * reads the rest of the run.
     */
    #[Test]
    public function test_assert_pattern_is_linear_for_every_match_fails_with_the_verdict_as_the_first_line(): void
    {
        $failure = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(a+)+b/');
        });

        $this->assertStringStartsWith('proven unsafe:', $failure);

        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1002, preg_match_all(PcreInterpreter::pattern('/(?:a+\d)?/'), $subject), 'Oracle: an empty match at each offset, the end included.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:a+\d)?/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry reads the rest of the run.');

        self::assertPatternIsLinear('/(?:a+\d)?/');
        $everyMatch = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:a+\d)?/');
        });

        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $everyMatch);
    }

    #[Test]
    public function test_assert_pattern_is_linear_for_every_match_works_on_a_bare_assert_subclass(): void
    {
        PlainRegexAssert::assertPatternIsLinearForEveryMatch('/^[a-z0-9-]{3,}$/');

        $failure = $this->failingMessage(static function (): void {
            PlainRegexAssert::assertPatternIsLinearForEveryMatch('/(a+)+b/', 'the custom note');
        });

        $this->assertStringStartsWith('proven unsafe:', $failure);
        $this->assertStringEndsWith("\nthe custom note", $failure);
    }

    /**
     * The same door as its twin's: the verdict the constraint reached, the
     * caller's note after it, and the constraint's own failure kept as the
     * previous exception, which names the search it speaks of.
     */
    #[Test]
    public function test_assert_pattern_is_linear_for_every_match_leads_with_the_constraints_verdict_and_keeps_its_failure(): void
    {
        $constraint = new IsLinearPattern(everyMatch: true);
        $this->assertFalse($constraint->evaluate('/(a+)+b/', '', true));
        $verdict = $constraint->verdict();
        $this->assertNotNull($verdict);

        try {
            self::assertPatternIsLinearForEveryMatch('/(a+)+b/', 'the custom note');
            self::fail('Expected the assertion to fail.');
        } catch (ExpectationFailedException $failure) {
            $this->assertSame($verdict."\nthe custom note", $failure->getMessage());
            $previous = $failure->getPrevious();
            $this->assertInstanceOf(ExpectationFailedException::class, $previous);
            $this->assertStringStartsWith("the custom note\nFailed asserting that '/(a+)+b/' is proven to find every match in linear time.\n", $previous->getMessage());
        }
    }

    #[Test]
    public function test_is_linear_pattern_for_every_match_holds_no_verdict_before_it_is_evaluated_nor_for_a_linear_pattern(): void
    {
        $constraint = new IsLinearPattern(everyMatch: true);
        $this->assertNull($constraint->verdict());

        $this->assertTrue($constraint->evaluate('/^a+$/', '', true));
        $this->assertNull($constraint->verdict());
    }

    /**
     * One analysis is memoized for both assertions: the rerun answers with
     * the very message the first call built, and the twin asked in between
     * keeps its own verdict on a pattern it passes.
     */
    #[Test]
    public function test_assert_pattern_is_linear_for_every_match_answers_the_same_on_the_memoized_rerun(): void
    {
        $subject = str_repeat('b', 1000).'!';
        $this->assertSame(1002, preg_match_all(PcreInterpreter::pattern('/(?:b+\d)?/'), $subject), 'Oracle: an empty match at each offset, the end included.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:b+\d)?/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry reads the rest of the run.');

        $first = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:b+\d)?/');
        });

        self::assertPatternIsLinear('/(?:b+\d)?/');

        $rerun = $this->failingMessage(static function (): void {
            self::assertPatternIsLinearForEveryMatch('/(?:b+\d)?/');
        });

        $this->assertStringStartsWith('proven unsafe: quadratic search of every match.', $first);
        $this->assertSame($first, $rerun);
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
