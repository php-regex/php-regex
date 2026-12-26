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

use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\SearchCostCause;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The runs of the functions that look for every match which no short word
 * repeated gives, or whose calls do not each read the run: one that goes
 * round several cycles of a loop in turn, as "aab" in
 * "[ab](?:aaa|bbb|abab|baba|[ab]+c)?", and one where some calls alone read
 * on, as "ab" in "a(?:b.*c)?". Each call of preg_match_all() then ends on a
 * match within the run, and attempts started all along it read the rest.
 *
 * Oracle: PHP 8.4.29, PCRE2 10.50, in the interpreter. The run, then the
 * witness found, take the loop eight times the steps at least on four times
 * the words, where a linear search takes four: a count that is the same at
 * each run. The step counter sees nothing of what a possessive repeat
 * reads: a loop whose attempts read the run through one is timed, and takes
 * sixty-four times the CPU time at least on sixteen times the words, where
 * a linear search takes sixteen and a quadratic one 256.
 */
final class RedosEveryMatchLiveRunsTest extends TestCase
{
    use PhpUnitForwardCompat;

    /**
     * The steps given to the analyses that must stop on what they read, not
     * on what they may spend.
     */
    private const AMPLE_STEPS = 100_000_000;

    /**
     * The run words the steps of a loop are counted on, then four times as
     * many.
     */
    private const COUNTED = 32;

    /**
     * @param ?int $timed the run words the loop is timed on, then sixteen times as many, where its steps do not show what it reads
     */
    #[Test]
    #[DataProvider('provideRunsNoWordTriedGives')]
    public function test_every_match_search_cost_is_reported_on_a_run_no_word_tried_gives(string $pattern, string $run, SearchCostCause $cause = SearchCostCause::ShortMatch, ?int $timed = null): void
    {
        $this->assertLoopIsQuadratic($pattern, $pattern, static fn (int $words): string => str_repeat($run, $words), $timed);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([$cause, null], [$cost->cause, $cost->replayed], $pattern);
        $this->assertLoopIsQuadratic($pattern, 'the witness of '.$pattern, $cost->build(...), $timed);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, cause?: SearchCostCause, timed?: int}>
     */
    public static function provideRunsNoWordTriedGives(): iterable
    {
        yield 'three characters of two classes' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab'];
        yield 'three characters, read lazily' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+?c)?/', 'run' => 'aab'];
        yield 'three characters, read possessively' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]++c)?/', 'run' => 'aab', 'cause' => SearchCostCause::ShortMatch, 'timed' => 600];
        yield 'three characters, in capturing groups' => ['pattern' => '/([ab])(aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab'];
        yield 'three characters, as branches' => ['pattern' => '/aaa|bbb|abab|baba|[ab]+c|[ab]/', 'run' => 'aab'];
        yield 'four characters' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|aabaab|[ab]+c)?/', 'run' => 'aabb'];
        yield 'three letters, two cycles in turn' => ['pattern' => '/[abc](?:aa|bcbc|(?:a|bc)+d)?/', 'run' => 'abc'];
        yield 'five letters, two classes at each step' => ['pattern' => '/[abxyz](?:axz|byz|(?:[ab][xy]z)+!)?/', 'run' => 'ayz'];
        yield 'characters of two bytes, read as characters' => ['pattern' => '/[éß](?:ééé|ßßß|éßéß|ßéßé|[éß]+c)?/u', 'run' => 'ééß'];
        yield 'three characters, beside a window of six' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?|e[ef]{6}g/', 'run' => 'aab'];
        yield 'an empty match' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'cause' => SearchCostCause::EmptyMatchRetry];
        yield 'an empty match tried first' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c)??/', 'run' => 'aab', 'cause' => SearchCostCause::EmptyMatchRetry];
        yield 'an empty branch' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c|)/', 'run' => 'aab', 'cause' => SearchCostCause::EmptyMatchRetry];
        yield 'a match reported from its last character' => ['pattern' => '/[ab]\K(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab'];
        yield 'attempts tied to where a call starts' => ['pattern' => '/\G[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab'];
        yield 'attempts tied to where a call starts, by a modifier' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/A', 'run' => 'aab'];
        yield 'a run one character of which starts no attempt that reads on' => ['pattern' => '/b(?:a[ab]+c)?/', 'run' => 'ba'];
        yield 'an attempt that fails before the one that matches' => ['pattern' => '/ab[ab]*c|b/', 'run' => 'ab'];
        yield 'a call that finds its match past a character' => ['pattern' => '/a(?:b.*c)?/', 'run' => 'ab'];
        yield 'a call that finds its match past a bracket' => ['pattern' => '/\w+(?:\(.*\))?/', 'run' => 'a('];
        yield 'a call that finds its match past a space' => ['pattern' => '/\w++(?:.+\d)?/', 'run' => 'a '];
        yield 'a call that fails at each space' => ['pattern' => '/\b\w(?:.+\d)?/', 'run' => 'a '];
        yield 'a gitignore bracket' => ['pattern' => '~\[:([^\]]*):\]|(\\\\?+.)(?:-(\\\\?+.))?~s', 'run' => '[:'];
        yield 'a comment never closed' => ['pattern' => '/<!--.*?-->|./s', 'run' => '<!--'];
        yield 'a block never closed' => ['pattern' => '/\{%.*?%\}|./s', 'run' => '{%'];
        yield 'a tag never closed, between texts' => ['pattern' => '/<[^>]+>|[^=]+/', 'run' => '=<'];
        yield 'a string never closed, between texts' => ['pattern' => '/"((?:[^"\\\\]|\\\\.)*)"|[^"]+/s', 'run' => '"!\\'];
    }

    /**
     * Where each call ends within a few characters of what its attempts
     * read, or where its match takes what they read, the loop is linear,
     * and the proof of safety stands: eight times the words take about
     * eight times as long, where a quadratic loop takes sixty-four.
     *
     * @param non-empty-list<string> $runs
     */
    #[Test]
    #[DataProvider('provideLoopsThatStayLinear')]
    public function test_every_match_search_stays_proven_safe_where_the_loop_is_linear(string $pattern, array $runs): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        foreach ($runs as $run) {
            foreach (['', '!'] as $breaker) {
                $seconds = self::loopSeconds($engine, str_repeat($run, 500).$breaker, str_repeat($run, 4000).$breaker);
                $this->assertLessThan(32 * max($seconds[0], 1e-5), $seconds[1], \sprintf('Oracle: the search of every match of %s on "%s" is quadratic: %.2f then %.2f ms.', $pattern, $run, 1e3 * $seconds[0], 1e3 * $seconds[1]));
            }
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertSame([], $analysis->abstractions, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, runs: non-empty-list<string>}>
     */
    public static function provideLoopsThatStayLinear(): iterable
    {
        yield 'a short branch first' => ['pattern' => '/x|x+y/', 'runs' => ['x', 'xy', 'xxy']];
        yield 'no loop to read on' => ['pattern' => '/[ab](?:aaa|bbb)?/', 'runs' => ['a', 'ab', 'aab', 'abb']];
        yield 'every run matches within four characters' => ['pattern' => '/[ab]?(?:aa|bb|abab|baba|[ab]+)/', 'runs' => ['a', 'ab', 'aab', 'aabb']];
        yield 'one call, at the start' => ['pattern' => '/^[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'runs' => ['a', 'ab', 'aab', 'aabb']];
        yield 'the attempt that reads on takes the run' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c?)?/', 'runs' => ['a', 'ab', 'aab', 'aabb']];
        yield 'the attempt that reads on ends at the next word' => ['pattern' => '/a(?:b[^a]*c)?/', 'runs' => ['a', 'ab', 'abb', 'abc']];
        yield 'a match that takes all it reads' => ['pattern' => '/a(?:b.*c?)?/', 'runs' => ['a', 'ab', 'abb', 'abc']];
        yield 'a bounded reach' => ['pattern' => '/a(?:b.{0,5}c)?/', 'runs' => ['a', 'ab', 'abb', 'abc']];
        yield 'a leading dot star, which starts later attempts at line starts' => ['pattern' => '/.*a(?:b+c)?/', 'runs' => ['a', 'ab', 'abb']];
        yield 'a quoted string, or a character' => ['pattern' => '/"[^"]*"|./s', 'runs' => ['"', '"!', '!!"', '"\\']];
    }

    /**
     * Behind a lookaround the model holds no answer, and it does not tell
     * a match "\K" leaves empty from another: a success past the one may hold
     * or not, the loop may go on two ways after the other, and a run found
     * so stands on its replay. Without one the search of every match goes
     * unread, and the proof is lost.
     *
     * @param ?int $timed the run words the loop is timed on, then sixteen times as many, where its steps do not show what it reads
     */
    #[Test]
    #[DataProvider('provideRunsReadInexactly')]
    public function test_every_match_search_read_inexactly_is_unread_until_it_replays(string $pattern, string $run, bool $replays, ?int $timed = null): void
    {
        $this->assertLoopIsQuadratic($pattern, $pattern, static fn (int $words): string => str_repeat($run, $words), $timed);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);

        $confirmed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertFalse($confirmed->isProvenSafe(), $pattern.' in confirmed mode');
        $this->assertSame($replays ? true : null, $confirmed->everyMatchSearchCost?->replayed, $pattern.' in confirmed mode');
        $this->assertSame(!$replays, \in_array(SearchCostProver::UNREAD, $confirmed->abstractions, true), $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, replays: bool, timed?: int}>
     */
    public static function provideRunsReadInexactly(): iterable
    {
        yield 'the body of a lookahead reads on' => ['pattern' => '/(?:a(?=1\w*z))?/', 'run' => 'a1', 'replays' => true];
        yield 'a lone bracket' => ['pattern' => '%(<(?=[^a-zA-Z!/])|<!--.*?-->|<[^>]*(>|$)|>)%', 'run' => '!<!--!>', 'replays' => true];
        // Where "\K" leaves the match empty, PHP retries: a call tied to its
        // start would end the loop there, and the retry goes on.
        yield 'a match left empty, tied to where a call starts' => ['pattern' => '/\G[ab]\K(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'replays' => true];
        yield 'a match left empty, then a character no call matches' => ['pattern' => '/\Ga\K(?:b.*c)?/', 'run' => 'ab', 'replays' => true];
        // Past the empty match "\K" leaves, PHP's retry fails and a new call starts one character on, where "\G" holds.
        yield 'a match left empty, then a call "\G" ties to its start' => ['pattern' => '/\Ga+(?:[ax](?:ax)+c)?|a\K/', 'run' => 'ax', 'replays' => true];
        yield 'the same, the empty match tried first' => ['pattern' => '/a\K|\G[ax].*(?:ax)+(?:[ax]c)?/', 'run' => 'abx', 'replays' => true];
        yield 'the same, after a match of two characters' => ['pattern' => '/\Gx.*(?:ax)+(?:.a+c)?|ax?\K/', 'run' => 'abx', 'replays' => true];
        yield 'a lookbehind after a run' => ['pattern' => '/(?:\w*+)?c*+(?<!.b)/A', 'run' => 'cb', 'replays' => false, 'timed' => 750];
    }

    /**
     * The three kinds of loop: preg_match_all() from the subject's start,
     * from an offset, and a loop that calls preg_match() itself, which
     * makes no retry after an empty match.
     */
    #[Test]
    #[DataProvider('provideLoopsOfEachKind')]
    public function test_every_match_search_cost_is_read_for_each_kind_of_loop(string $pattern, string $run, bool $quadratic): void
    {
        $loops = [
            'preg_match_all() from an offset' => fn (int $words): int => $this->loopSteps($pattern, str_repeat($run, $words), 1),
            'preg_match() again and again' => fn (int $words): int => $this->loopSteps($pattern, str_repeat($run, $words), retries: false),
        ];
        $analyzer = new RedosAnalyzer();
        $confirmed = new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low);
        $analyses = [
            'preg_match_all() from an offset' => $analyzer->analyzeFromOffset($pattern, $confirmed, true),
            'preg_match() again and again' => $analyzer->analyzeMatchLoop($pattern, $confirmed),
        ];
        foreach ($loops as $kind => $loop) {
            $steps = [$loop(self::COUNTED), $loop(4 * self::COUNTED)];
            $this->assertSame($quadratic, $steps[1] >= 8 * $steps[0], \sprintf('Oracle: %s, %s: %d then %d steps.', $kind, $pattern, $steps[0], $steps[1]));

            $this->assertSame(!$quadratic, $analyses[$kind]->isProvenSafe(), $kind.', '.$pattern);
            $this->assertSame($quadratic ? true : null, $analyses[$kind]->everyMatchSearchCost?->replayed, $kind.', '.$pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, quadratic: bool}>
     */
    public static function provideLoopsOfEachKind(): iterable
    {
        yield 'three characters of two classes' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'quadratic' => true];
        yield 'an empty match' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'quadratic' => true];
        yield 'an attempt that fails before the one that matches' => ['pattern' => '/ab[ab]*c|b/', 'run' => 'ab', 'quadratic' => true];
        yield 'a call that finds its match past a character' => ['pattern' => '/a(?:b.*c)?/', 'run' => 'ab', 'quadratic' => true];
        yield 'no loop to read on' => ['pattern' => '/[ab](?:aaa|bbb)?/', 'run' => 'aab', 'quadratic' => false];
        yield 'a short branch first' => ['pattern' => '/x|x+y/', 'run' => 'x', 'quadratic' => false];
    }

    /**
     * The states of the loop and the steps of the walks are read up to a
     * number each: past it a run may lie unread, and the search goes unread
     * rather than proven, whatever steps are left. A window of eight
     * characters beside the loop keeps too many attempts alive for the
     * 1,024 states read, where one of six does not, and eighty loops of
     * "[ab]" walk past 20,000 states: the run stays quadratic beside either.
     */
    #[Test]
    #[DataProvider('provideLoopsPastWhatIsRead')]
    public function test_every_match_search_goes_unread_past_the_states_read(string $pattern, string $run, int $words, bool $quadratic): void
    {
        $steps = [$this->loopSteps($pattern, str_repeat($run, $words)), $this->loopSteps($pattern, str_repeat($run, 4 * $words))];
        $this->assertSame($quadratic, $steps[1] >= 8 * $steps[0], \sprintf('Oracle: %s: %d then %d steps.', $pattern, $steps[0], $steps[1]));

        $analysis = (new RedosAnalyzer(options: new RedosOptions(maxSteps: self::AMPLE_STEPS)))->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNull($analysis->everyMatchSearchCost, $pattern);
        $this->assertContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int, quadratic: bool}>
     */
    public static function provideLoopsPastWhatIsRead(): iterable
    {
        yield 'a window of eight characters' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?|e[ef]{8}g/', 'run' => 'aab', 'words' => self::COUNTED, 'quadratic' => true];
        yield 'a window of eight characters beside a linear loop' => ['pattern' => '/x|x+y|e[ef]{8}g/', 'run' => 'x', 'words' => self::COUNTED, 'quadratic' => false];
        // Eighty loops read the rest of the run at each attempt: a few words show it.
        yield 'too many loops to walk' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|'.implode('|', array_map(static fn (int $loop): string => \sprintf('[ab]+%s', \chr(ord('c') + $loop % 22).$loop), range(1, 80))).')?/', 'run' => 'aab', 'words' => 8, 'quadratic' => true];
    }

    /**
     * The first call takes the whole run where it starts the subject, and
     * the loop is quadratic after a character it does not start on. The
     * witness holds that character.
     */
    #[Test]
    public function test_every_match_search_cost_is_reported_on_a_run_after_a_prefix(): void
    {
        $pattern = '/^[ab]++|[ab](?:aaa|bbb|abab|baba|[ab]+c)?/';
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match_all($engine, str_repeat('aab', 500)), 'Oracle: the first call of '.$pattern.' does not take the run.');
        $this->assertLoopIsQuadratic($pattern, $pattern.' after a character', static fn (int $words): string => '!'.str_repeat('aab', $words));

        $analyzer = new RedosAnalyzer();
        foreach ([[$analyzer->analyze($pattern), null], [$analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)), true]] as [$analysis, $replayed]) {
            $cost = $analysis->everyMatchSearchCost;
            $this->assertInstanceOf(RedosSearchCost::class, $cost, $analysis->mode->value);
            $this->assertSame([SearchCostCause::ShortMatch, $replayed], [$cost->cause, $cost->replayed], $analysis->mode->value);
            $this->assertStringStartsWith('!', $cost->prefix, $analysis->mode->value);
            $this->assertLoopIsQuadratic($pattern, 'the witness of '.$pattern, $cost->build(...));
        }
    }

    /**
     * The branch that takes the whole subject matches where the subject
     * starts alone: preg_match_all() is linear from there, and quadratic
     * when it is given an offset past it.
     */
    #[Test]
    #[DataProvider('provideLoopsQuadraticFromAnOffsetAlone')]
    public function test_every_match_search_cost_is_reported_from_an_offset_alone(string $pattern, string $run, SearchCostCause $cause, bool $exact): void
    {
        $this->assertLessThanOrEqual(2, preg_match_all(PcreInterpreter::pattern($pattern), str_repeat($run, 2000)), 'Oracle: the first call of '.$pattern.' does not take the subject.');
        $steps = [$this->loopSteps($pattern, str_repeat($run, self::COUNTED), 1), $this->loopSteps($pattern, str_repeat($run, 4 * self::COUNTED), 1)];
        $this->assertGreaterThanOrEqual(8 * $steps[0], $steps[1], \sprintf('Oracle: %s is not quadratic from an offset: %d then %d steps.', $pattern, $steps[0], $steps[1]));

        $analyzer = new RedosAnalyzer();
        $this->assertTrue($analyzer->analyze($pattern)->isProvenSafe(), $pattern.' from the start');

        $analysis = $analyzer->analyzeFromOffset($pattern, null, true);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame($exact ? [$cause, null] : [null, null], [$analysis->everyMatchSearchCost?->cause, $analysis->everyMatchSearchCost?->replayed], $pattern);

        $confirmed = $analyzer->analyzeFromOffset($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low), true)->everyMatchSearchCost;
        $this->assertSame([$cause, true], [$confirmed?->cause, $confirmed?->replayed], $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, cause: SearchCostCause, exact: bool}>
     */
    public static function provideLoopsQuadraticFromAnOffsetAlone(): iterable
    {
        yield 'three characters of two classes' => ['pattern' => '/^(?s:.*+)|[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'cause' => SearchCostCause::ShortMatch, 'exact' => true];
        yield 'a call that finds its match past a character' => ['pattern' => '/^(?s:.*+)|a(?:b.*c)?/', 'run' => 'ab', 'cause' => SearchCostCause::ShortMatch, 'exact' => true];
        yield 'the body of a lookahead reads on' => ['pattern' => '/^(?s:.*+)|(?:a(?=1\w*z))?/', 'run' => 'a1', 'cause' => SearchCostCause::EmptyMatchRetry, 'exact' => false];
    }

    /**
     * @param \Closure(int): string $subject the subject that holds so many run words
     * @param ?int                  $timed   the run words the loop is timed on, then sixteen times as many; null to count its steps
     */
    private function assertLoopIsQuadratic(string $pattern, string $what, \Closure $subject, ?int $timed = null): void
    {
        if (null === $timed) {
            $steps = [$this->loopSteps($pattern, $subject(self::COUNTED)), $this->loopSteps($pattern, $subject(4 * self::COUNTED))];
            $this->assertGreaterThanOrEqual(8 * $steps[0], $steps[1], \sprintf('Oracle: the search of every match of %s is not quadratic: %d then %d steps.', $what, $steps[0], $steps[1]));

            return;
        }

        $seconds = self::loopSeconds(PcreInterpreter::pattern($pattern), $subject($timed), $subject(16 * $timed), 0.0004);
        $this->assertGreaterThanOrEqual(64 * $seconds[0], $seconds[1], \sprintf('Oracle: the search of every match of %s is not quadratic: %.2f then %.2f ms.', $what, 1e3 * $seconds[0], 1e3 * $seconds[1]));
    }

    /**
     * The steps preg_match_all() takes on the subject from the offset: those
     * of each attempt its calls make, pinned to where it starts, and of the
     * retry after an empty match. Without $retries, those of a loop of
     * preg_match() calls, one byte on after an empty match. Either makes as
     * many matches as the loop that runs.
     */
    private function loopSteps(string $pattern, string $subject, int $offset = 0, bool $retries = true): int
    {
        $engine = PcreInterpreter::pattern($pattern);
        $made = $retries ? preg_match_all($engine, $subject, $all, 0, $offset) : self::matchLoop($engine, $subject, $offset);

        $attempt = PcreAttemptSteps::pinned($pattern);
        $retry = PcreAttemptSteps::pinned($pattern[0].'(*NOTEMPTY_ATSTART)'.substr($pattern, 1));
        $call = $attempt;
        $steps = 0;
        $matches = 0;
        while ($offset <= \strlen($subject)) {
            $steps += PcreAttemptSteps::steps($call, $subject, $offset);
            $found = preg_match($call, $subject, $match, \PREG_OFFSET_CAPTURE, $offset);
            $call = $attempt;
            if (1 !== $found) {
                $offset++;

                continue;
            }

            $matches++;
            $offset = $match[0][1] + \strlen($match[0][0]);
            if ('' !== $match[0][0]) {
                continue;
            }

            if ($retries) {
                $call = $retry;
            } else {
                $offset++;
            }
        }

        $this->assertSame($made, $matches, 'Oracle: the loop of '.$pattern.' counted is not the one that runs.');

        return $steps;
    }

    /**
     * How many matches a loop makes that calls preg_match() itself, one byte
     * on after an empty match.
     */
    private static function matchLoop(string $engine, string $subject, int $offset): int
    {
        $matches = 0;
        while ($offset <= \strlen($subject) && 1 === preg_match($engine, $subject, $match, \PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $match[0][1] + max(1, \strlen($match[0][0]));
            $matches++;
        }

        return $matches;
    }

    /**
     * The least CPU time of the loop on the short subject, then on the long
     * one, each reading as many loops in a row as last $atLeast seconds on
     * the short subject.
     *
     * @return array{float, float}
     */
    private static function loopSeconds(string $engine, string $short, string $long, float $atLeast = 0.002): array
    {
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short): void {
                preg_match_all($engine, $short);
            },
            'long' => static function () use ($engine, $long): void {
                preg_match_all($engine, $long);
            },
        ], $atLeast);

        return [$seconds['short'], $seconds['long']];
    }
}
