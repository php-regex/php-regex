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

use PHPRegex\Automata\Exception\IncompatibleArgumentException;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Ordered\FirstMatchCandidate;
use PHPRegex\Automata\Ordered\FirstMatchCell;
use PHPRegex\Automata\Ordered\FirstMatchPartition;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Eff(i) = L(i) \ (L(1) ∪ ... ∪ L(i - 1)): what each candidate of a
 * first-match list keeps, the example checked against the engine.
 */
final class FirstMatchPartitionTest extends TestCase
{
    use LinearTimeAssertions;
    use PhpUnitForwardCompat;

    #[Test]
    public function test_several_earlier_candidates_may_shadow_one_none_of_them_alone(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^\/n\/\d+$/']]),
            new FirstMatchCandidate([['/^\/n\/[a-z]+$/']]),
            new FirstMatchCandidate([['/^\/n\/(?:\d+|[a-z]+)$/']]),
        ]);

        $this->assertTrue($cells[0]->reachable);
        $this->assertTrue($cells[1]->reachable);
        $this->assertFalse($cells[2]->reachable);
        $this->assertTrue($cells[2]->isShadowedCumulatively());
        $this->assertNull($cells[2]->shadowedBy);
        $this->assertSame([0 => ['/n/0'], 1 => ['/n/a']], $cells[2]->takenBy);
        $this->assertNull($cells[2]->example);
    }

    #[Test]
    public function test_a_candidate_one_earlier_one_shadows_is_not_cumulative(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^\/n\/\d+$/']]),
            new FirstMatchCandidate([['/^\/n\/.+$/']]),
            new FirstMatchCandidate([['/^\/n\/\d{2}$/']]),
        ]);

        $this->assertFalse($cells[2]->reachable);
        $this->assertSame(0, $cells[2]->shadowedBy, 'The first candidate takes every string alone.');
        $this->assertFalse($cells[2]->isShadowedCumulatively());
    }

    #[Test]
    public function test_the_example_is_the_least_shortest_string_kept(): void
    {
        $patterns = ['/^\/a\/\d+$/', '/^\/a\/[a-z]+$/', '/^\/a\/[a-z0-9]+$/'];
        $cells = (new FirstMatchPartition())->partition(array_map(static fn (string $pattern): FirstMatchCandidate => new FirstMatchCandidate([[$pattern]]), $patterns));

        $this->assertSame(['/a/0a'], $cells[2]->example);
        foreach ([0, 1] as $earlier) {
            $this->assertSame(0, preg_match($patterns[$earlier], '/a/0a'), 'No earlier candidate takes the example.');
        }

        $this->assertSame(1, preg_match($patterns[2], '/a/0a'));
    }

    #[Test]
    public function test_a_tuple_is_read_field_by_field(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^GET$/', '/^\/c\/[^\/]+$/']]),
            new FirstMatchCandidate([['/^POST$/', '/^\/c\/[^\/]+$/']]),
            new FirstMatchCandidate([['/^(?:GET|POST)$/', '/^\/c\/[^\/]+$/']]),
            new FirstMatchCandidate([['/^(?:GET|PUT)$/', '/^\/c\/[^\/]+$/']]),
        ]);

        $this->assertTrue($cells[2]->isShadowedCumulatively());
        $this->assertTrue($cells[3]->reachable);
        $this->assertSame(['PUT', "/c/\0"], $cells[3]->example, 'A method no earlier candidate takes.');
    }

    #[Test]
    public function test_a_candidate_takes_the_union_of_its_tuples(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^GET$/', '/^\/b$/'], ['/^GET$/', '/^\/b\/$/']]),
            new FirstMatchCandidate([['/^GET$/', '/^\/b\/?$/']]),
        ]);

        $this->assertFalse($cells[1]->reachable);
        $this->assertSame(0, $cells[1]->shadowedBy);
    }

    /**
     * A candidate takes from the later ones what it takes, and keeps what
     * it keeps: a route takes "/b" and "/b/", and keeps the one it matches
     * as is.
     */
    #[Test]
    public function test_a_candidate_keeps_its_own_tuples_and_takes_the_others(): void
    {
        $this->assertSame(1, preg_match('/^\/b\/?$/', '/b'));

        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^\/b\/?$/']], keeps: [['/^\/b\/$/']]),
            new FirstMatchCandidate([['/^\/b$/']]),
        ]);

        $this->assertTrue($cells[0]->reachable);
        $this->assertSame(['/b/'], $cells[0]->example, 'The least shortest string it keeps, not one it only takes.');
        $this->assertFalse($cells[1]->reachable);
        $this->assertSame(0, $cells[1]->shadowedBy);
    }

    #[Test]
    public function test_a_null_candidate_takes_nothing_and_keeps_nothing(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            null,
            new FirstMatchCandidate([['/^a$/']]),
            new FirstMatchCandidate([]),
        ]);

        $this->assertArrayNotHasKey(0, $cells);
        $this->assertTrue($cells[1]->reachable);
        $this->assertSame([], $cells[1]->takenBy);
        $this->assertFalse($cells[2]->reachable, 'A candidate of no tuple keeps nothing.');
        $this->assertFalse($cells[2]->isShadowedCumulatively(), 'Nothing shadows it: it takes nothing.');
    }

    #[Test]
    public function test_rivals_restrict_the_earlier_candidates_read(): void
    {
        $partition = new FirstMatchPartition();

        $this->assertFalse($partition->partition([new FirstMatchCandidate([['/^\/a$/']]), new FirstMatchCandidate([['/^\/a$/']])])[1]->reachable);
        $this->assertTrue($partition->partition([new FirstMatchCandidate([['/^\/a$/']]), new FirstMatchCandidate([['/^\/a$/']], rivals: [])])[1]->reachable, 'A candidate left out of the rivals, a route with a condition, shadows nothing.');
    }

    #[Test]
    public function test_a_field_read_in_another_encoding_is_left_unread(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^\/é$/u']]),
            new FirstMatchCandidate([['/^\/\xC3\xA9$/']]),
        ]);

        $this->assertSame([0], $cells[1]->unread);
        $this->assertTrue($cells[1]->reachable);
    }

    #[Test]
    public function test_an_example_is_spelled_in_the_encoding_of_its_field(): void
    {
        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^GET$/u', '/^\/[é-ê]$/u']]),
            new FirstMatchCandidate([['/^GET$/u', '/^\/[é-ë]$/u']]),
        ]);

        $this->assertSame(['GET', '/ë'], $cells[1]->example);
    }

    #[Test]
    public function test_a_candidate_the_solver_gives_up_on_has_no_verdict(): void
    {
        $cells = (new FirstMatchPartition(options: new SolverOptions(maxNfaStates: 50)))->partition([
            new FirstMatchCandidate([['/^a{100}$/']]),
            new FirstMatchCandidate([['/^b$/']]),
        ]);

        $this->assertNull($cells[0]->reachable);
        $this->assertNull($cells[0]->example);
        $this->assertNotNull($cells[0]->refused);
        $this->assertFalse($cells[0]->isShadowedCumulatively());
        $this->assertTrue($cells[1]->reachable);
        $this->assertSame([], $cells[1]->takenBy, 'A candidate the solver gave up on shadows nothing.');
        $this->assertSame([], $cells[1]->unread, 'Nor is it left unread: it is no rival.');
    }

    #[Test]
    public function test_a_field_reads_utf8_when_one_of_its_tuples_does(): void
    {
        $this->assertSame(1, preg_match('/^é$/u', 'é'));
        $this->assertSame(1, preg_match('/^a$/', 'a'));

        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^é$/u']]),
            new FirstMatchCandidate([['/^é$/u'], ['/^a$/']]),
        ]);

        $this->assertSame([], $cells[1]->unread);
        $this->assertSame([0 => ['é']], $cells[1]->takenBy);
        $this->assertSame(['a'], $cells[1]->example);
    }

    #[Test]
    public function test_a_rival_left_unread_leaves_the_next_ones_read(): void
    {
        $this->assertSame(1, preg_match('/^\/[a-z]$/', '/a'));
        $this->assertSame(1, preg_match('/^\/[a-z]$/', '/b'));

        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^\/é$/u']]),
            new FirstMatchCandidate([['/^\/a$/']]),
            new FirstMatchCandidate([['/^\/[a-z]$/']]),
        ]);

        $this->assertSame([0], $cells[2]->unread);
        $this->assertSame([1 => ['/a']], $cells[2]->takenBy);
        $this->assertSame(['/b'], $cells[2]->example);
    }

    #[Test]
    public function test_the_first_earlier_candidate_that_takes_all_alone_is_named(): void
    {
        $this->assertSame(1, preg_match('/^\/[a-c]$/', '/b'));

        $cells = (new FirstMatchPartition())->partition([
            new FirstMatchCandidate([['/^\/[a-z]$/']]),
            new FirstMatchCandidate([['/^\/[a-c]$/']]),
            new FirstMatchCandidate([['/^\/b$/']]),
        ]);

        $this->assertFalse($cells[2]->reachable);
        $this->assertSame(0, $cells[2]->shadowedBy, 'Both take "/b" alone: the first is named.');
        $this->assertFalse($cells[2]->isShadowedCumulatively());
    }

    #[Test]
    public function test_a_tuple_of_no_field_is_refused(): void
    {
        $this->expectException(IncompatibleArgumentException::class);
        $this->expectExceptionMessageIsOrContains('at least one: 0 expected, 0 given.');
        (new FirstMatchPartition())->partition([new FirstMatchCandidate([[]])]);
    }

    #[Test]
    public function test_a_pattern_out_of_the_regular_subset_is_refused_not_thrown(): void
    {
        $cells = (new FirstMatchPartition())->partition([new FirstMatchCandidate([['/^(a)\1$/']]), new FirstMatchCandidate([['/^aa$/']])]);

        $this->assertInstanceOf(FirstMatchCell::class, $cells[0]);
        $this->assertNull($cells[0]->reachable);
        $this->assertNotNull($cells[0]->refused);
        $this->assertTrue($cells[1]->reachable);
    }

    /**
     * What a candidate keeps is read without the earlier ones the solver
     * gave up on: each one that may take some of its strings is named, so
     * that a candidate said reachable is not said so of the whole list. One
     * that a field both are read on keeps apart takes none, and neither does
     * a pattern PCRE2 refuses to compile. One that says it may take more than
     * it takes for certain is asked about all it may take.
     *
     * @param list<array{takes: list<list<string>>, keeps?: list<list<string>>, rivals?: list<int>, mayTake?: list<list<string>>}> $candidates
     * @param list<string>                                                                                                         $subject    a string of the last candidate, one part per field
     * @param list<bool>                                                                                                           $taken      whether each earlier candidate takes it, or may
     * @param list<int>                                                                                                            $expected
     * @param list<string>                                                                                                         $refused    the patterns PCRE2 refuses to compile
     */
    #[Test]
    #[DataProvider('provideCandidatesTheSolverGivesUpOn')]
    public function test_the_earlier_candidates_not_compared_are_named(array $candidates, array $subject, array $taken, ?bool $reachable, array $expected, int $maxNfaStates = 10_000, array $refused = []): void
    {
        $last = \count($candidates) - 1;
        $patterns = array_merge(...array_merge(...array_map(static fn (array $candidate): array => [...$candidate['takes'], ...$candidate['keeps'] ?? [], ...$candidate['mayTake'] ?? []], $candidates)));
        $this->assertSame($refused, array_values(array_filter($patterns, static fn (string $pattern): bool => false === @preg_match($pattern, ''))));
        foreach ([...$taken, true] as $index => $takes) {
            $this->assertSame($takes, self::takes([...$candidates[$index]['takes'], ...$candidates[$index]['mayTake'] ?? []], $subject), \sprintf('Candidate %d on "%s".', $index, implode(' ', $subject)));
        }

        $cells = (new FirstMatchPartition(options: new SolverOptions(maxNfaStates: $maxNfaStates)))->partition(array_map(
            static fn (array $candidate): FirstMatchCandidate => new FirstMatchCandidate($candidate['takes'], $candidate['keeps'] ?? null, $candidate['rivals'] ?? null, $candidate['mayTake'] ?? null),
            $candidates,
        ));

        $this->assertSame($reachable, $cells[$last]->reachable);
        $this->assertSame($expected, $cells[$last]->notCompared);
        $this->assertSame([], $cells[0]->notCompared, 'No candidate comes before the first.');
    }

    /**
     * @return iterable<string, array{candidates: list<array{takes: list<list<string>>, keeps?: list<list<string>>, rivals?: list<int>, mayTake?: list<list<string>>}>, subject: list<string>, taken: list<bool>, reachable: bool|null, expected: list<int>, maxNfaStates?: int, refused?: list<string>}>
     */
    public static function provideCandidatesTheSolverGivesUpOn(): iterable
    {
        yield 'a backreference before' => [
            'candidates' => [['takes' => [['/^(a|b)\1$/']]], ['takes' => [['/^aa$/']]]],
            'subject' => ['aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'a limit reached before' => [
            'candidates' => [['takes' => [['/^a{100}$/']]], ['takes' => [['/^a+$/']]]],
            'subject' => [str_repeat('a', 100)], 'taken' => [true], 'reachable' => true, 'expected' => [0], 'maxNfaStates' => 50,
        ];
        yield 'the last one given up on' => [
            'candidates' => [['takes' => [['/^aa$/']]], ['takes' => [['/^(a|b)\1$/']]]],
            'subject' => ['aa'], 'taken' => [true], 'reachable' => null, 'expected' => [0],
        ];
        yield 'the last one given up on, apart from one before' => [
            'candidates' => [['takes' => [['/^GET$/', '/^aa$/']]], ['takes' => [['/^POST$/', '/^aa$/']]], ['takes' => [['/^GET$/', '/^(a|b)\1$/']]]],
            'subject' => ['GET', 'aa'], 'taken' => [true, false], 'reachable' => null, 'expected' => [0],
        ];
        yield 'one of two before' => [
            'candidates' => [['takes' => [['/^bb$/']]], ['takes' => [['/^(a|b)\1$/']]], ['takes' => [['/^(?:aa|bb)$/']]]],
            'subject' => ['aa'], 'taken' => [false, true], 'reachable' => true, 'expected' => [1],
        ];
        yield 'kept apart by the method' => [
            'candidates' => [['takes' => [['/^GET$/', '/^(a|b)\1$/']]], ['takes' => [['/^POST$/', '/^aa$/']]]],
            'subject' => ['POST', 'aa'], 'taken' => [false], 'reachable' => true, 'expected' => [],
        ];
        yield 'kept apart by the field after the one given up on' => [
            'candidates' => [['takes' => [['/^(a|b)\1$/', '/^\d+$/']]], ['takes' => [['/^aa$/', '/^[a-z]+$/']]]],
            'subject' => ['aa', 'z'], 'taken' => [false], 'reachable' => true, 'expected' => [],
        ];
        yield 'met by the second tuple alone' => [
            'candidates' => [['takes' => [['/^GET$/', '/^b$/'], ['/^POST$/', '/^(a|b)\1$/']]], ['takes' => [['/^POST$/', '/^aa$/']]]],
            'subject' => ['POST', 'aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'a field read as UTF-8 beside one read as bytes' => [
            'candidates' => [['takes' => [['/^a$/u', '/^(a|b)\1$/']]], ['takes' => [['/^a$/', '/^aa$/']]]],
            'subject' => ['a', 'aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'given up on what it takes, not on what it keeps' => [
            'candidates' => [['takes' => [['/^(a|b)\1$/']], 'keeps' => [['/^bb$/']]], ['takes' => [['/^aa$/']]]],
            'subject' => ['aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'no rival' => [
            'candidates' => [['takes' => [['/^(a|b)\1$/']]], ['takes' => [['/^aa$/']], 'rivals' => []]],
            'subject' => ['aa'], 'taken' => [true], 'reachable' => true, 'expected' => [],
        ];
        yield 'a pattern PCRE2 refuses' => [
            'candidates' => [['takes' => [['/^a{2,1}$/']]], ['takes' => [['/^aa$/']]]],
            'subject' => ['aa'], 'taken' => [false], 'reachable' => true, 'expected' => [],
            'maxNfaStates' => 10_000, 'refused' => ['/^a{2,1}$/'],
        ];
        yield 'given up on, and it may take more' => [
            'candidates' => [['takes' => [['/^http$/', '/^(a|b)\1$/']], 'mayTake' => [['/^https?$/', '/^(a|b)\1$/']]], ['takes' => [['/^https$/', '/^aa$/']]]],
            'subject' => ['https', 'aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'given up on, and it may take more of another' => [
            'candidates' => [['takes' => [['/^http$/', '/^(a|b)\1$/']], 'mayTake' => [['/^https?$/', '/^(a|b)\1$/']]], ['takes' => [['/^ftp$/', '/^aa$/']]]],
            'subject' => ['ftp', 'aa'], 'taken' => [false], 'reachable' => true, 'expected' => [],
        ];
        yield 'one that takes none for certain' => [
            'candidates' => [['takes' => [], 'mayTake' => [['/^a+$/']]], ['takes' => [['/^aa$/']]]],
            'subject' => ['aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'one that takes none for certain, apart' => [
            'candidates' => [['takes' => [], 'mayTake' => [['/^b+$/']]], ['takes' => [['/^aa$/']]]],
            'subject' => ['aa'], 'taken' => [false], 'reachable' => true, 'expected' => [],
        ];
        yield 'one that takes none at all' => [
            'candidates' => [['takes' => []], ['takes' => [['/^aa$/']]]],
            'subject' => ['aa'], 'taken' => [false], 'reachable' => true, 'expected' => [],
        ];
        yield 'the last one given up on, and one before may take more' => [
            'candidates' => [['takes' => [['/^http$/', '/^aa$/']], 'mayTake' => [['/^https?$/', '/^aa$/']]], ['takes' => [['/^https$/', '/^(a|b)\1$/']]]],
            'subject' => ['https', 'aa'], 'taken' => [true], 'reachable' => null, 'expected' => [0],
        ];
        yield 'read, and it may take more' => [
            'candidates' => [['takes' => [['/^http$/', '/^aa$/']], 'mayTake' => [['/^https?$/', '/^aa$/']]], ['takes' => [['/^https$/', '/^aa$/']]]],
            'subject' => ['https', 'aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'read, and it may take more than the one it takes' => [
            'candidates' => [['takes' => [['/^http$/', '/^aa$/']], 'mayTake' => [['/^https?$/', '/^aa$/']]], ['takes' => [['/^https?$/', '/^aa$/']]]],
            'subject' => ['https', 'aa'], 'taken' => [true], 'reachable' => true, 'expected' => [0],
        ];
        yield 'read, and it may take more of another' => [
            'candidates' => [['takes' => [['/^http$/', '/^aa$/']], 'mayTake' => [['/^https?$/', '/^aa$/']]], ['takes' => [['/^ftp$/', '/^aa$/']]]],
            'subject' => ['ftp', 'aa'], 'taken' => [false], 'reachable' => true, 'expected' => [],
        ];
        yield 'read, and it takes every one for certain' => [
            'candidates' => [['takes' => [['/^http$/', '/^aa$/']], 'mayTake' => [['/^https?$/', '/^aa$/']]], ['takes' => [['/^http$/', '/^aa$/']]]],
            'subject' => ['http', 'aa'], 'taken' => [true], 'reachable' => false, 'expected' => [],
        ];
        // Left out for the encoding it is read in, and named there.
        yield 'read in another encoding, and it may take more' => [
            'candidates' => [['takes' => [['/^http$/', '/^aa$/u']], 'mayTake' => [['/^https?$/', '/^aa$/u']]], ['takes' => [['/^https$/', '/^aa$/']]]],
            'subject' => ['https', 'aa'], 'taken' => [true], 'reachable' => true, 'expected' => [],
        ];
        yield 'every one read' => [
            'candidates' => [['takes' => [['/^a$/']]], ['takes' => [['/^a+$/']]]],
            'subject' => ['a'], 'taken' => [true], 'reachable' => true, 'expected' => [],
        ];
    }

    /**
     * What is asked of the earlier candidates field by field, one budget
     * holds for all of them: the pairs of states of one comparison. Once it
     * is spent, the ones left are named unasked, as they may take a string
     * for all the solver knows. What the comparison of the candidate had
     * answered before it gave up is not asked again.
     *
     * @param list<list<string>> $candidates one tuple each, the last one compared with the others
     * @param list<string>       $subject    a string of the last candidate, which no earlier one takes
     * @param list<int>          $expected
     */
    #[Test]
    #[DataProvider('provideCandidatesPastTheBudget')]
    public function test_one_budget_holds_for_every_earlier_candidate_asked_about(array $candidates, array $subject, array $expected): void
    {
        $last = \count($candidates) - 1;
        foreach ($candidates as $index => $tuple) {
            $this->assertSame($index === $last, self::takes([$tuple], $subject), \sprintf('Candidate %d.', $index));
        }

        $cells = (new FirstMatchPartition(options: new SolverOptions(maxDfaStates: 1_000)))->partition(array_map(
            static fn (array $tuple): FirstMatchCandidate => new FirstMatchCandidate([$tuple]),
            $candidates,
        ));

        $this->assertNull($cells[$last]->reachable);
        $this->assertSame($expected, $cells[$last]->notCompared);
    }

    /**
     * @return iterable<string, array{candidates: list<list<string>>, subject: list<string>, expected: list<int>}>
     */
    public static function provideCandidatesPastTheBudget(): iterable
    {
        // Two loops of a first number of "a" and of a second one meet, or
        // are seen to share nothing, once the product of the two numbers of
        // pairs is walked: 20 x 29 and 19 x 29 are under the limit of 1,000
        // pairs, one at a time, and 37 x 29 is not.
        $refused = ['/^(x)\1$/', '/^(?:a{29})*c$/'];
        $twenty = ['/^xx$/', '/^(?:a{20})*b$/'];
        $nineteen = ['/^xx$/', '/^(?:a{19})*b$/'];
        $over = ['/^xx$/', '/^(?:a{37})*b$/'];
        $apart = ['/^xx$/', '/^d$/'];

        yield 'one takes the whole budget' => ['candidates' => [$over, $apart, $refused], 'subject' => ['xx', 'c'], 'expected' => [0, 1]];
        yield 'one takes the whole budget, after the other' => ['candidates' => [$apart, $over, $refused], 'subject' => ['xx', 'c'], 'expected' => [1]];
        yield 'two take it together' => ['candidates' => [$twenty, $nineteen, $apart, $refused], 'subject' => ['xx', 'c'], 'expected' => [1, 2]];
        yield 'what the comparison answered is not asked again' => [
            'candidates' => [$twenty, $nineteen, $over, $apart, ['/^xx$/', '/^(?:a{29})*c$/']], 'subject' => ['xx', 'c'], 'expected' => [2],
        ];
    }

    /**
     * Two fields that start from more pairs of states than one comparison
     * keeps are refused before a pair is read, and the budget is left as it
     * was: the answer is "may" for that field alone. Another field may still
     * tell the two apart, and the earlier candidates left are still asked
     * about.
     *
     * @param list<list<string>> $candidates one tuple each, the last one asked about the others
     * @param list<string>       $subject    a string of the last candidate, which no earlier one takes
     * @param list<int>          $expected
     */
    #[Test]
    #[DataProvider('provideFieldsThatStartFromTooManyPairs')]
    public function test_a_field_refused_before_it_is_read_answers_for_itself_alone(array $candidates, array $subject, array $expected): void
    {
        $last = \count($candidates) - 1;
        foreach ($candidates as $index => $tuple) {
            $this->assertSame($index === $last, self::takes([$tuple], $subject), \sprintf('Candidate %d.', $index));
        }

        $cells = (new FirstMatchPartition(options: new SolverOptions(maxDfaStates: 1_000)))->partition(array_map(
            static fn (array $tuple): FirstMatchCandidate => new FirstMatchCandidate([$tuple]),
            $candidates,
        ));

        $this->assertTrue($cells[$last]->reachable);
        $this->assertSame($expected, $cells[$last]->notCompared);
    }

    /**
     * @return iterable<string, array{candidates: list<list<string>>, subject: list<string>, expected: list<int>}>
     */
    public static function provideFieldsThatStartFromTooManyPairs(): iterable
    {
        // Eighty words beside fifteen start from 1200 pairs, forty from 600.
        $words = static fn (string $letter, int $count = 80): string => '/^(?:'.implode('|', array_map(static fn (int $number): string => $letter.$number, range(1, $count))).')$/';
        $unread = '/^(x)\1$/';

        yield 'the next one is asked about' => ['candidates' => [[$unread, $words('a')], [$unread, '/^zz$/'], ['/^xx$/', $words('b', 15)]], 'subject' => ['xx', 'b1'], 'expected' => [0]];
        yield 'the next one is refused too' => ['candidates' => [[$unread, $words('a')], [$unread, $words('c')], ['/^xx$/', $words('b', 15)]], 'subject' => ['xx', 'b1'], 'expected' => [0, 1]];
        yield 'another field tells the two apart' => ['candidates' => [[$unread, $words('a'), '/^zz$/'], ['/^xx$/', $words('b', 15), '/^yy$/']], 'subject' => ['xx', 'b1', 'yy'], 'expected' => []];
        yield 'under the limit' => ['candidates' => [[$unread, $words('a', 40)], [$unread, '/^zz$/'], ['/^xx$/', $words('b', 15)]], 'subject' => ['xx', 'b1'], 'expected' => []];
    }

    /**
     * The first candidate shares no string with the last one for certain,
     * which the comparison says before it reaches a limit on the second: it
     * may take one all the same, and is named.
     */
    #[Test]
    public function test_what_an_earlier_candidate_may_take_is_asked_once_a_limit_is_reached(): void
    {
        [$certain, $may, $over, $last] = [['/^http$/', '/^x$/'], ['/^https?$/', '/^x$/'], ['/^https$/', '/^(?:a{37})*b$/'], ['/^https$/', '/^(?:(?:a{29})*c|x)$/']];
        $this->assertSame([false, true, false, true], array_map(static fn (array $tuple): bool => self::takes([$tuple], ['https', 'x']), [$certain, $may, $over, $last]));

        $cells = (new FirstMatchPartition(options: new SolverOptions(maxDfaStates: 1_000)))->partition([
            new FirstMatchCandidate([$certain], mayTake: [$may]),
            new FirstMatchCandidate([$over]),
            new FirstMatchCandidate([$last]),
        ]);

        $this->assertNull($cells[2]->reachable);
        $this->assertSame([0, 1], $cells[2]->notCompared);
    }

    /**
     * The candidates of a list are each asked about every earlier one the
     * solver gives up on: once a limit is reached, the others are not each
     * asked about for as long again, and two patterns that part on their
     * first letters are not read to their end each time.
     *
     * @param \Closure(int): list<list<string>> $tuples  as many tuples as given, one per candidate
     * @param int                               $refused how many of 128 candidates the solver gives up on
     */
    #[Test]
    #[DataProvider('provideCandidatesNotCompared')]
    public function test_a_limit_reached_costs_one_more_comparison_and_not_one_for_every_rival(\Closure $tuples, SolverOptions $options, int $refused): void
    {
        $this->assertSame(1, preg_match('/^(?:a{37})*b{1}$/', str_repeat('a', 37).'b'));
        $this->assertSame(0, preg_match('/^(?:a{41})*b{2}$/', str_repeat('a', 37).'b'));
        $this->assertSame([1, 0], [preg_match('/^aa[a-z]{1,2000}$/', 'aab'), preg_match('/^ab[a-z]{1,2000}$/', 'aab')]);

        $candidates = array_map(static fn (array $tuple): FirstMatchCandidate => new FirstMatchCandidate([$tuple]), $tuples(128));
        $cells = [];
        $this->assertLinearTime(static function (int $count) use ($candidates, $options, &$cells): void {
            $cells = (new FirstMatchPartition(options: $options))->partition(\array_slice($candidates, 0, $count));
        }, 32, 'Candidates not compared');
        $this->assertCount(128, $cells);
        $this->assertCount($refused, array_filter($cells, static fn (FirstMatchCell $cell): bool => null !== $cell->refused));
    }

    /**
     * @return iterable<string, array{tuples: \Closure(int): list<list<string>>, options: SolverOptions, refused: int}>
     */
    public static function provideCandidatesNotCompared(): iterable
    {
        yield 'each but the first reaches the limit' => [
            'tuples' => static function (int $count): array {
                $tuples = [];
                for ($length = 37; \count($tuples) < $count; $length++) {
                    if ([] === array_filter(range(2, (int) sqrt($length)), static fn (int $divisor): bool => 0 === $length % $divisor)) {
                        $tuples[] = [\sprintf('/^(?:a{%d})*b{%d}$/', $length, \count($tuples) + 1)];
                    }
                }

                return $tuples;
            },
            'options' => new SolverOptions(maxDfaStates: 1_000),
            'refused' => 127,
        ];

        yield 'each holds a field the solver does not read, beside a long one' => [
            'tuples' => static fn (int $count): array => array_map(
                static fn (int $number): array => ['/^(x)\1$/', \sprintf('/^%s%s[a-z]{1,2000}$/', \chr(97 + intdiv($number, 26)), \chr(97 + $number % 26))],
                range(0, $count - 1),
            ),
            'options' => new SolverOptions(),
            'refused' => 128,
        ];
    }

    /**
     * A byte past ASCII and the character of the same number are two
     * strings: a candidate that reads a field as bytes in one tuple and as
     * UTF-8 in another is compared with no other, whichever comes first.
     * Its example is spelled in the encoding of the tuple it comes from.
     *
     * @param list<list<list<string>>> $candidates
     * @param string                   $subject    a string of the last candidate that no earlier one takes
     */
    #[Test]
    #[DataProvider('provideCandidatesReadInTwoEncodings')]
    public function test_a_candidate_read_in_two_encodings_is_left_unread(array $candidates, string $subject): void
    {
        $last = \count($candidates) - 1;
        foreach ($candidates as $index => $tuples) {
            $this->assertSame($index === $last, self::takes($tuples, [$subject]), \sprintf('Candidate %d.', $index));
        }

        $cells = (new FirstMatchPartition())->partition(array_map(static fn (array $tuples): FirstMatchCandidate => new FirstMatchCandidate($tuples), $candidates));

        $this->assertTrue($cells[$last]->reachable);
        $this->assertSame(range(0, $last - 1), $cells[$last]->unread);
        $this->assertSame([], $cells[$last]->takenBy);
        $this->assertNotNull($cells[$last]->example);
        $this->assertTrue(self::takes($candidates[$last], $cells[$last]->example));
    }

    /**
     * @return iterable<string, array{candidates: list<list<list<string>>>, subject: string}>
     */
    public static function provideCandidatesReadInTwoEncodings(): iterable
    {
        yield 'the earlier one, bytes first' => ['candidates' => [[['/^[^a]$/'], ['/^z$/u']], [['/^\x{e9}$/u']]], 'subject' => 'é'];
        yield 'the earlier one, UTF-8 first' => ['candidates' => [[['/^z$/u'], ['/^[^a]$/']], [['/^\x{e9}$/u']]], 'subject' => 'é'];
        yield 'the last one' => ['candidates' => [[['/^\x{e9}$/u']], [['/^\xe9$/'], ['/^\x{e9}$/u']]], 'subject' => "\xE9"];
        yield 'the last one, its first tuple matching nothing' => ['candidates' => [[['/^\x{e9}$/u']], [['/^(?!)$/u'], ['/^\xe9$/']]], 'subject' => "\xE9"];
        yield 'the two of them' => ['candidates' => [[['/^[^a]$/'], ['/^z$/u']], [['/^\xe9$/'], ['/^\x{e9}$/u']]], 'subject' => 'é'];
    }

    /**
     * The example has the fewest characters of the strings of all tuples,
     * whichever holds it, a byte being one character where a field is read
     * as bytes, then comes first character by character: what one tuple
     * gives alone. "é" and the byte 0xE9 have one number, and the byte is
     * the shorter.
     *
     * @param list<string> $patterns one read as bytes, then one read as UTF-8
     * @param list<string> $strings  strings of the two, the one kept first
     */
    #[Test]
    #[DataProvider('provideTuplesOfTwoEncodingsByLength')]
    public function test_a_candidate_read_in_two_encodings_keeps_its_shortest_string(array $patterns, array $strings): void
    {
        foreach ($strings as $string) {
            $this->assertContains(1, array_map(static fn (string $pattern): int|false => preg_match($pattern, $string), $patterns), bin2hex($string));
        }

        foreach ([$patterns, array_reverse($patterns)] as $order) {
            $cells = (new FirstMatchPartition())->partition([new FirstMatchCandidate([['/^zzzz$/']]), new FirstMatchCandidate(array_map(static fn (string $pattern): array => [$pattern], $order))]);

            $this->assertTrue($cells[1]->reachable);
            $this->assertSame([$strings[0]], $cells[1]->example, implode(', ', $order));
            $this->assertSame([0], $cells[1]->unread);
        }
    }

    /**
     * @return iterable<string, array{patterns: list<string>, strings: list<string>}>
     */
    public static function provideTuplesOfTwoEncodingsByLength(): iterable
    {
        yield 'the empty string beside a byte' => ['patterns' => ['/^\xe9$/', '/^$/u'], 'strings' => ['', "\xE9"]];
        yield 'a character beside three bytes' => ['patterns' => ['/^\xe9{3}$/', '/^\x{e9}$/u'], 'strings' => ['é', "\xE9\xE9\xE9"]];
        yield 'a byte beside a character' => ['patterns' => ['/^\xe9$/', '/^\x{e9}$/u'], 'strings' => ["\xE9", 'é']];
        yield 'as long, the first in the order of the bytes' => ['patterns' => ['/^\xe9$/', '/^a$/u'], 'strings' => ['a', "\xE9"]];
        yield 'one character of four bytes, before two of a byte each' => ['patterns' => ['/^\xe9{5}$/', '/^(?:\x{1F600}|ab)$/u'], 'strings' => ["\u{1F600}", 'ab', "\xE9\xE9\xE9\xE9\xE9"]];
        yield 'one character of four bytes, before three bytes' => ['patterns' => ['/^\xe9{3}$/', '/^(?:\x{1F600}|ab)$/u'], 'strings' => ["\u{1F600}", 'ab', "\xE9\xE9\xE9"]];
        yield 'a character of four bytes, before the two bytes of another tuple' => ['patterns' => ['/^\xe9b$/', '/^\x{1F600}$/u'], 'strings' => ["\u{1F600}", "\xE9b"]];
        yield 'one of its tuples past 400 letters that may be missing' => ['patterns' => ['/^\xe9{50}$/', '/^(?:a?){400}\x{e9}$/u'], 'strings' => ['é', str_repeat("\xE9", 50)]];
    }

    /**
     * One tuple with a string says that the candidate keeps one, whatever
     * the solver gives up on in another: the example is the least of the
     * tuples it read, in either order. Alone, the costly one is refused.
     *
     * @param list<string> $patterns one read as bytes, then one read as UTF-8
     */
    #[Test]
    #[DataProvider('provideTuplesOfWhichOneIsPastTheLimit')]
    public function test_a_candidate_read_in_two_encodings_keeps_the_string_of_the_tuple_it_read(array $patterns, string $kept, string $costly, SolverOptions $limits): void
    {
        $this->assertContains(1, array_map(static fn (string $pattern): int|false => preg_match($pattern, $kept), $patterns));
        $this->assertContains(1, array_map(static fn (string $pattern): int|false => preg_match($pattern, $costly), $patterns));

        foreach ([$patterns, array_reverse($patterns)] as $order) {
            $cells = (new FirstMatchPartition(options: $limits))->partition([new FirstMatchCandidate([['/^zzzz$/']]), new FirstMatchCandidate(array_map(static fn (string $pattern): array => [$pattern], $order))]);

            $this->assertTrue($cells[1]->reachable, implode(', ', $order));
            $this->assertSame([$kept], $cells[1]->example);
            $this->assertNull($cells[1]->refused);
        }

        $alone = (new FirstMatchPartition(options: $limits))->partition([new FirstMatchCandidate([[$patterns[1 === preg_match($patterns[0], $costly) ? 0 : 1]]])])[0];
        $this->assertNull($alone->reachable);
        $this->assertStringContainsString('omparison', (string) $alone->refused);
    }

    /**
     * @return iterable<string, array{patterns: list<string>, kept: string, costly: string, limits: SolverOptions}>
     */
    public static function provideTuplesOfWhichOneIsPastTheLimit(): iterable
    {
        $fewStates = new SolverOptions(maxDfaStates: 50);
        yield 'characters past the states' => ['patterns' => ['/^\xe9$/', '/^\x{e9}a{100}$/u'], 'kept' => "\xE9", 'costly' => 'é'.str_repeat('a', 100), 'limits' => $fewStates];
        yield 'bytes past the states' => ['patterns' => ['/^\xe9a{100}$/', '/^\x{e9}$/u'], 'kept' => 'é', 'costly' => "\xE9".str_repeat('a', 100), 'limits' => $fewStates];
        $fewMoves = new SolverOptions(maxTransitionsProcessed: 100);
        yield 'characters that spend the moves' => ['patterns' => ['/^\xe9$/', '/^(?:[ab]?){20}\x{e9}a{20}$/u'], 'kept' => "\xE9", 'costly' => 'é'.str_repeat('a', 20), 'limits' => $fewMoves];
        yield 'bytes that spend the moves' => ['patterns' => ['/^(?:[ab]?){20}\xe9a{20}$/', '/^\x{e9}$/u'], 'kept' => 'é', 'costly' => "\xE9".str_repeat('a', 20), 'limits' => $fewMoves];
    }

    /**
     * No tuple gives a string and one is past the limit: the candidate may
     * keep one, and the refusal is the answer.
     */
    #[Test]
    public function test_a_candidate_read_in_two_encodings_is_refused_where_no_tuple_read_gives_a_string(): void
    {
        $costly = '/^\x{e9}a{100}$/u';
        $this->assertSame([0, 1], [preg_match('/^\xe9(?!)$/', "\xE9"), preg_match($costly, 'é'.str_repeat('a', 100))]);

        foreach ([[['/^\xe9(?!)$/'], [$costly]], [[$costly], ['/^\xe9(?!)$/']]] as $tuples) {
            $cell = (new FirstMatchPartition(options: new SolverOptions(maxDfaStates: 50)))->partition([new FirstMatchCandidate([['/^zzzz$/']]), new FirstMatchCandidate($tuples)])[1];

            $this->assertNull($cell->reachable);
            $this->assertStringContainsString('explored more than', (string) $cell->refused);
        }
    }

    /**
     * The tuples of a candidate share the limits of one comparison, in two
     * encodings as in one: three that read twenty letters and match nothing
     * are answered, and sixty are refused.
     */
    #[Test]
    #[DataProvider('provideEncodingsOfTuples')]
    public function test_the_tuples_of_a_candidate_share_the_limits_of_one_comparison(string $first, string $subject): void
    {
        $this->assertSame(0, preg_match($first, $subject));
        $tuples = static function (int $count) use ($first): array {
            $tuples = [[$first]];
            for ($number = 0; $number < $count; $number++) {
                $tuples[] = [\sprintf('/^\x{e9}[a-%s]{20}^$/u', \chr(\ord('b') + $number % 24))];
            }

            return $tuples;
        };
        foreach (\array_slice($tuples(60), 1) as [$pattern]) {
            $this->assertSame(0, preg_match($pattern, 'é'.str_repeat('a', 20)));
        }

        $partition = new FirstMatchPartition(options: new SolverOptions(maxTransitionsProcessed: 800));
        $this->assertFalse($partition->partition([new FirstMatchCandidate($tuples(3))])[0]->reachable);
        $refused = $partition->partition([new FirstMatchCandidate($tuples(60))])[0];
        $this->assertNull($refused->reachable);
        $this->assertStringContainsString('during comparison', (string) $refused->refused);
    }

    /**
     * @return iterable<string, array{first: string, subject: string}>
     */
    public static function provideEncodingsOfTuples(): iterable
    {
        yield 'in one encoding' => ['first' => '/^\x{e9}^$/u', 'subject' => 'é'];
        yield 'in two encodings' => ['first' => '/^\xe9^$/', 'subject' => "\xE9"];
    }

    /**
     * Its tuples matching nothing, a candidate keeps nothing, in one
     * encoding or in two: past a "(?!)" nothing is read, and past the
     * letter, "^" holds nowhere.
     *
     * @param array{0: string, 1: string} $patterns one read as bytes, then one read as UTF-8
     */
    #[Test]
    #[DataProvider('provideTuplesThatMatchNothing')]
    public function test_a_candidate_read_in_two_encodings_that_matches_nothing_keeps_nothing(array $patterns): void
    {
        $this->assertSame([0, 0], [preg_match($patterns[0], "\xE9"), preg_match($patterns[1], 'é')]);

        $cells = (new FirstMatchPartition())->partition([new FirstMatchCandidate([['/^a$/']]), new FirstMatchCandidate([[$patterns[0]], [$patterns[1]]])]);

        $this->assertFalse($cells[1]->reachable);
        $this->assertNull($cells[1]->example);
        $this->assertFalse($cells[1]->isShadowedCumulatively());
    }

    /**
     * @return iterable<string, array{patterns: array{0: string, 1: string}}>
     */
    public static function provideTuplesThatMatchNothing(): iterable
    {
        yield 'the letter is not read' => ['patterns' => ['/^(?!)\xe9$/', '/^(?!)\x{e9}$/u']];
        yield 'the letter is read' => ['patterns' => ['/^\xe9^$/', '/^\x{e9}^$/u']];
    }

    /**
     * 1,000 candidates that are not compared make 499,500 pairs. The lists
     * of the earlier ones are the caller's: a cell that names them all holds
     * the list it was given, not a copy of it.
     */
    #[Test]
    public function test_a_cell_that_names_every_rival_holds_the_list_of_the_candidate(): void
    {
        $this->assertSame([1, 0], [preg_match('/^(a|b)\1$/', 'aa'), preg_match('/^(a|b)\1$/', 'ab')]);

        $candidates = [];
        for ($place = 0; $place < 1_000; $place++) {
            $candidates[] = new FirstMatchCandidate([['/^(a|b)\1$/']], rivals: 0 === $place ? [] : range(0, $place - 1));
        }
        $partition = new FirstMatchPartition();
        $partition->partition(\array_slice($candidates, 0, 3));

        gc_collect_cycles();
        $before = memory_get_usage();
        $cells = $partition->partition($candidates);
        gc_collect_cycles();
        $held = memory_get_usage() - $before;

        $this->assertSame(range(0, 998), $cells[999]->notCompared);
        // A copy of each list takes eight megabytes at the least.
        $this->assertLessThan(2_000_000, $held);
    }

    #[Test]
    public function test_tuples_of_other_sizes_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new FirstMatchPartition())->partition([new FirstMatchCandidate([['/^a$/', '/^b$/']]), new FirstMatchCandidate([['/^a$/']])]);
    }

    #[Test]
    public function test_what_a_candidate_may_take_has_the_fields_of_the_others(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new FirstMatchPartition())->partition([new FirstMatchCandidate([['/^a$/']]), new FirstMatchCandidate([['/^a$/']], mayTake: [['/^a$/', '/^b$/']])]);
    }

    #[Test]
    public function test_a_long_first_match_list_stays_fast(): void
    {
        // Two hundred routes, each with a few earlier ones sharing a prefix,
        // and a last one the others shadow only together.
        $candidates = [];
        for ($i = 0; $i < 200; $i++) {
            $candidates[] = new FirstMatchCandidate([['/^(?:GET|HEAD)$/', '/^\/r'.$i.'\/[a-z]+$/']]);
        }

        $candidates[] = new FirstMatchCandidate([['/^(?:GET|HEAD)$/', '/^\/r1\d?\/[a-z]+$/']]);

        $start = hrtime(true);
        $cells = (new FirstMatchPartition())->partition($candidates);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertTrue($cells[200]->isShadowedCumulatively());
        $this->assertCount(11, $cells[200]->takenBy);
        $this->assertLessThan(30.0, $elapsed);
    }

    /**
     * Whether the engine matches one part against each field of a tuple.
     *
     * @param list<list<string>> $tuples
     * @param list<string>       $subject
     */
    private static function takes(array $tuples, array $subject): bool
    {
        foreach ($tuples as $tuple) {
            if ([] === array_filter(array_keys($tuple), static fn (int $field): bool => 1 !== @preg_match($tuple[$field], $subject[$field]))) {
                return true;
            }
        }

        return false;
    }
}
