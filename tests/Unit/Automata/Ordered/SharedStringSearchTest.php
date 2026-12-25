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

namespace PHPRegex\Tests\Unit\Automata\Ordered;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Ordered\SharedStringSearch;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SharedStringSearchTest extends TestCase
{
    use PhpUnitForwardCompat;

    private const PATTERNS = [
        '/^$/', '/^a?$/', '/^a$/', '/^b$/', '/^ab$/', '/^[ab]$/', '/^[^a]$/', '/^a*$/', '/^b+$/', '/^(?:ab)*$/', '/^(?:ab)+$/',
        '/^(?:a|b)*b$/', '/^a{2,3}$/', '/^(?:a{2})*$/', '/^(?:a{3})*b$/', '/^(?:aa|b)+$/', '/^(?:|a|ba)b?$/', '/^c+$/', '/^[b-c]{3}$/', '/^.{4}$/',
    ];

    /**
     * Two of these patterns that share a string share one of four letters
     * at most.
     */
    #[Test]
    public function test_two_patterns_share_a_string_the_engine_matches_with_both(): void
    {
        $read = [];
        foreach (self::PATTERNS as $pattern) {
            $matched = array_values(array_filter(self::strings(['a', 'b', 'c'], 4), static fn (string $string): bool => 1 === preg_match($pattern, $string)));
            $this->assertNotSame([], $matched, $pattern);
            $read[] = [$pattern, $matched, self::nfa($pattern)];
        }

        $search = new SharedStringSearch(new SolverOptions());
        foreach ($read as [$left, $leftMatched, $leftNfa]) {
            foreach ($read as [$right, $rightMatched, $rightNfa]) {
                $this->assertSame([] !== array_intersect($leftMatched, $rightMatched), $search->shares($leftNfa, $rightNfa), $left.' with '.$right);
            }
        }
    }

    /**
     * A hundred units of work hold the pairs each one of these reads, and
     * neither the two thousand letters that follow nor the ones of the
     * other pattern.
     */
    #[Test]
    public function test_two_patterns_that_part_early_cost_what_was_read_of_them(): void
    {
        [$left, $right] = ['/^ab[a-z]{1,2000}$/', '/^ac[a-z]{1,2000}$/'];
        $this->assertSame([1, 0], [preg_match($left, 'abz'), preg_match($right, 'abz')]);
        $this->assertSame([0, 1], [preg_match($left, 'acz'), preg_match($right, 'acz')]);

        $search = new SharedStringSearch(new SolverOptions(maxTransitionsProcessed: 100));

        $this->assertFalse($search->shares(self::nfa($left), self::nfa($right)));
    }

    /**
     * Two lists of ninety-nine words that share no first letter are held
     * side by side, word by word: fifty questions of the kind hold in the
     * default limits.
     */
    #[Test]
    public function test_fifty_lists_of_words_are_told_apart_under_the_default_limits(): void
    {
        $words = array_map(static fn (int $number): string => \chr(97 + intdiv($number, 26)).\chr(97 + $number % 26), range(0, 98));
        [$left, $right] = ['/^(?:x'.implode('|x', $words).')$/', '/^(?:y'.implode('|y', $words).')$/'];
        foreach ($words as $word) {
            $this->assertSame([1, 0], [preg_match($left, 'x'.$word), preg_match($right, 'x'.$word)]);
        }

        [$leftNfa, $rightNfa] = [self::nfa($left), self::nfa($right)];
        $search = new SharedStringSearch(new SolverOptions());
        for ($asked = 0; $asked < 50; $asked++) {
            $this->assertFalse($search->shares($leftNfa, $rightNfa));
        }
    }

    /**
     * Three words beside three others start from nine pairs of states: a
     * comparison that keeps nine reads them, and one that keeps eight gives
     * up before it.
     */
    #[Test]
    public function test_two_patterns_that_start_from_more_pairs_than_the_limit_are_given_up_on(): void
    {
        [$left, $right] = ['/^(?:ab|cd|ef)$/', '/^(?:gh|ij|kl)$/'];
        foreach (['ab', 'cd', 'ef'] as $word) {
            $this->assertSame([1, 0], [preg_match($left, $word), preg_match($right, $word)]);
        }

        [$leftNfa, $rightNfa] = [self::nfa($left), self::nfa($right)];
        $this->assertFalse((new SharedStringSearch(new SolverOptions(maxDfaStates: 9)))->shares($leftNfa, $rightNfa));

        $this->expectException(ComplexityException::class);
        $this->expectExceptionMessageIsOrContains('The comparison explored more than 8 pairs of DFA states.');
        (new SharedStringSearch(new SolverOptions(maxDfaStates: 8)))->shares($leftNfa, $rightNfa);
    }

    /**
     * Two patterns refused for the pairs they start from leave the budget
     * as it was: the next two are answered. Two that spend it close the
     * search.
     */
    #[Test]
    public function test_a_question_refused_before_it_is_read_leaves_the_search_open(): void
    {
        [$words, $others, $one] = ['/^(?:ab|cd|ef)$/', '/^(?:gh|ij|kl)$/', '/^a{9}$/'];
        $this->assertSame([[1, 0, 0], [0, 1, 0], [0, 0, 1]], array_map(
            static fn (string $text): array => array_map(static fn (string $pattern): int|false => preg_match($pattern, $text), [$words, $others, $one]),
            ['ab', 'gh', 'aaaaaaaaa'],
        ));

        $search = new SharedStringSearch(new SolverOptions(maxDfaStates: 8));
        $refused = static function (string $left, string $right) use ($search): bool {
            try {
                $search->shares(self::nfa($left), self::nfa($right));

                return false;
            } catch (ComplexityException) {
                return true;
            }
        };

        $this->assertSame([true, false], [$refused($words, $others), $search->isSpent()]);
        $this->assertFalse($search->shares(self::nfa($words), self::nfa($one)));
        $this->assertSame([true, true], [$refused($one, $one), $search->isSpent()]);
        $this->assertTrue($refused($one, '/^a$/'));
    }

    /**
     * Once the budget is spent no question is answered, not even one that
     * makes no move: that no string was found would read as "none is
     * shared". The refusal is the one of the budget, which a larger one may
     * answer.
     *
     * @param array{0: string, 1: string} $spending two patterns that spend the budget
     */
    #[Test]
    #[DataProvider('provideBudgetsSpent')]
    public function test_a_spent_search_answers_no_question(SolverOptions $options, array $spending, string $message): void
    {
        $this->assertSame([1, 0, 0, 1], [preg_match('/^a$/', 'a'), preg_match('/^b$/', 'a'), preg_match('/^a$/', 'b'), preg_match('/^b$/', 'b')]);
        $this->assertFalse((new SharedStringSearch($options))->shares(self::nfa('/^a$/'), self::nfa('/^b$/')), 'The question alone is answered.');

        $search = new SharedStringSearch($options);
        $refusals = [];
        foreach ([$spending, ['/^a$/', '/^b$/'], ['/^a$/', '/^a$/']] as [$left, $right]) {
            try {
                $refusals[] = $search->shares(self::nfa($left), self::nfa($right)) ? 'shared' : 'none shared';
            } catch (ComplexityException $refusal) {
                $this->assertTrue($refusal->isLimitReached());
                $refusals[] = $refusal->getMessage();
            }
        }

        $this->assertTrue($search->isSpent());
        $this->assertCount(3, $refusals);
        foreach ($refusals as $refusal) {
            $this->assertStringContainsString($message, $refusal);
        }
    }

    /**
     * @return iterable<string, array{options: SolverOptions, spending: array{0: string, 1: string}, message: string}>
     */
    public static function provideBudgetsSpent(): iterable
    {
        yield 'the moves' => ['options' => new SolverOptions(maxDfaStates: 8), 'spending' => ['/^a{9}$/', '/^a{9}$/'], 'message' => '8'];
        yield 'what is read' => ['options' => new SolverOptions(maxTransitionsProcessed: 30), 'spending' => ['/^a{100}$/', '/^a{100}$/'], 'message' => '30'];
    }

    /**
     * Two patterns that both take one text may be told so on one of the
     * pairs they start from. Each of those pairs counts against the
     * transitions one comparison may process, whichever answers: a list of
     * 97 words and of one text more starts from 98 states, two such lists
     * from 9604 pairs, and 104 questions at most are answered.
     */
    #[Test]
    #[DataProvider('provideListsThatShareAText')]
    public function test_the_pairs_two_patterns_start_from_count_against_the_budget(string $pattern, string $shared): void
    {
        [$left, $right] = array_map(
            static fn (string $letter): string => \sprintf($pattern, implode('|', array_map(static fn (int $number): string => $letter.$number, range(1, 97)))),
            ['a', 'b'],
        );
        $this->assertSame([1, 1, 1, 0], [preg_match($left, $shared), preg_match($right, $shared), preg_match($left, 'a97'), preg_match($right, 'a97')]);

        [$leftNfa, $rightNfa] = [self::nfa($left), self::nfa($right)];
        $options = new SolverOptions();
        $search = new SharedStringSearch($options);
        $answered = 0;

        try {
            for (; $answered < 1000; $answered++) {
                $this->assertTrue($search->shares($leftNfa, $rightNfa));
            }
        } catch (ComplexityException $refusal) {
            $this->assertTrue($refusal->isLimitReached());
        }

        $this->assertLessThanOrEqual(intdiv((int) $options->maxTransitionsProcessed, 98 * 98), $answered);
        $this->assertGreaterThan(40, $answered);
    }

    /**
     * @return iterable<string, array{pattern: string, shared: string}>
     */
    public static function provideListsThatShareAText(): iterable
    {
        yield 'the empty string, first' => ['pattern' => '/^(?:|%s)$/', 'shared' => ''];
        yield 'the empty string, last' => ['pattern' => '/^(?:%s|)$/', 'shared' => ''];
        yield 'one letter, first' => ['pattern' => '/^(?:x|%s)$/', 'shared' => 'x'];
        yield 'one letter, last' => ['pattern' => '/^(?:%s|x)$/', 'shared' => 'x'];
    }

    /**
     * Each question alone holds in the limit, and the ones asked before it
     * count.
     *
     * @param list<string> $patterns the two sides of the question
     */
    #[Test]
    #[DataProvider('provideQuestionsUnderALimit')]
    public function test_the_questions_of_one_search_share_its_budget(array $patterns, SolverOptions $options): void
    {
        [$left, $right] = $patterns;
        for ($length = 1; $length <= 200; $length++) {
            $this->assertFalse(1 === preg_match($left, str_repeat('a', $length)) && 1 === preg_match($right, str_repeat('a', $length)));
        }

        [$leftNfa, $rightNfa] = [self::nfa($left), self::nfa($right)];
        $this->assertFalse((new SharedStringSearch($options))->shares($leftNfa, $rightNfa));

        $search = new SharedStringSearch($options);
        $answers = [];
        $this->expectException(ComplexityException::class);
        for ($asked = 0; $asked < 50; $asked++) {
            $answers[] = $search->shares($leftNfa, $rightNfa);
        }

        $this->fail(\sprintf('%d questions were answered.', \count($answers)));
    }

    /**
     * @return iterable<string, array{patterns: list<string>, options: SolverOptions}>
     */
    public static function provideQuestionsUnderALimit(): iterable
    {
        yield 'the pairs of states' => ['patterns' => ['/^a{100}$/', '/^a{101,102}$/'], 'options' => new SolverOptions(maxDfaStates: 500)];
        yield 'the pairs of states, the transitions not limited' => ['patterns' => ['/^a{100}$/', '/^a{101,102}$/'], 'options' => new SolverOptions(maxDfaStates: 500, maxTransitionsProcessed: null)];
        yield 'the transitions' => ['patterns' => ['/^a{100}$/', '/^a{101,102}$/'], 'options' => new SolverOptions(maxTransitionsProcessed: 2_000)];
        yield 'the first letters, none of which is shared' => [
            'patterns' => ['/^(?:b|c|d|e|f|g|h|i|j|k)$/', '/^(?:l|m|n|o|p|q|r|s|t|u)$/'],
            'options' => new SolverOptions(maxTransitionsProcessed: 1_000),
        ];
    }

    private static function nfa(string $pattern): Nfa
    {
        return (new LanguageSolver())->nfa($pattern, new SolverOptions());
    }

    /**
     * @param list<string> $letters
     *
     * @return list<string> every string of the letters, the empty one first, of $length at most
     */
    private static function strings(array $letters, int $length): array
    {
        $strings = $longest = [''];
        for (; $length > 0; $length--) {
            $next = [];
            foreach ($longest as $string) {
                foreach ($letters as $letter) {
                    $next[] = $string.$letter;
                }
            }

            $longest = $next;
            $strings = [...$strings, ...$next];
        }

        return $strings;
    }
}
