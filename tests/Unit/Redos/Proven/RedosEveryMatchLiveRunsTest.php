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
 * witness found, take eight times the CPU time at least on four times the
 * words, where a linear search takes four.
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
     * How many times the length of the shorter run the longer one has, where
     * a test tells a linear loop from a quadratic one.
     */
    private const TIMES_AS_LONG = 16;

    /**
     * How many times as long the longer run then takes, from which the loop
     * is quadratic. A linear one takes 15 to 17 times as long (PCRE2 10.39,
     * 10.44 and 10.50, in the interpreter), and a quadratic one 118 at
     * least: not 256, for what each call costs beside what it reads weighs
     * more on the shorter run. The limit stands more than two and a half
     * times from both. On four times the length a linear loop takes four
     * times as long and a quadratic one thirteen: no limit between them
     * stands twice from both.
     */
    private const QUADRATIC_FROM = 45;

    #[Test]
    #[DataProvider('provideRunsNoWordTriedGives')]
    public function test_every_match_search_cost_is_reported_on_a_run_no_word_tried_gives(string $pattern, string $run, int $words, SearchCostCause $cause = SearchCostCause::ShortMatch): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertLoopIsQuadratic($engine, $pattern, str_repeat($run, $words), str_repeat($run, 4 * $words));

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD, $analysis->abstractions, $pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([$cause, null], [$cost->cause, $cost->replayed], $pattern);
        $this->assertLoopIsQuadratic($engine, 'the witness of '.$pattern, $cost->build($words), $cost->build(4 * $words));

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int, cause?: SearchCostCause}>
     */
    public static function provideRunsNoWordTriedGives(): iterable
    {
        yield 'three characters of two classes' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'words' => 500];
        yield 'three characters, read lazily' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+?c)?/', 'run' => 'aab', 'words' => 500];
        yield 'three characters, read possessively' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]++c)?/', 'run' => 'aab', 'words' => 500];
        yield 'three characters, in capturing groups' => ['pattern' => '/([ab])(aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'words' => 500];
        yield 'three characters, as branches' => ['pattern' => '/aaa|bbb|abab|baba|[ab]+c|[ab]/', 'run' => 'aab', 'words' => 500];
        yield 'four characters' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|aabaab|[ab]+c)?/', 'run' => 'aabb', 'words' => 400];
        yield 'three letters, two cycles in turn' => ['pattern' => '/[abc](?:aa|bcbc|(?:a|bc)+d)?/', 'run' => 'abc', 'words' => 350];
        yield 'five letters, two classes at each step' => ['pattern' => '/[abxyz](?:axz|byz|(?:[ab][xy]z)+!)?/', 'run' => 'ayz', 'words' => 500];
        yield 'characters of two bytes, read as characters' => ['pattern' => '/[éß](?:ééé|ßßß|éßéß|ßéßé|[éß]+c)?/u', 'run' => 'ééß', 'words' => 500];
        yield 'three characters, beside a window of six' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?|e[ef]{6}g/', 'run' => 'aab', 'words' => 500];
        yield 'an empty match' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'words' => 500, 'cause' => SearchCostCause::EmptyMatchRetry];
        yield 'an empty match tried first' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c)??/', 'run' => 'aab', 'words' => 500, 'cause' => SearchCostCause::EmptyMatchRetry];
        yield 'an empty branch' => ['pattern' => '/(?:aaa|bbb|abab|baba|[ab]+c|)/', 'run' => 'aab', 'words' => 500, 'cause' => SearchCostCause::EmptyMatchRetry];
        yield 'a match reported from its last character' => ['pattern' => '/[ab]\K(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'words' => 500];
        yield 'attempts tied to where a call starts' => ['pattern' => '/\G[ab](?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'words' => 500];
        yield 'attempts tied to where a call starts, by a modifier' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?/A', 'run' => 'aab', 'words' => 500];
        yield 'a run one character of which starts no attempt that reads on' => ['pattern' => '/b(?:a[ab]+c)?/', 'run' => 'ba', 'words' => 500];
        yield 'an attempt that fails before the one that matches' => ['pattern' => '/ab[ab]*c|b/', 'run' => 'ab', 'words' => 500];
        yield 'a call that finds its match past a character' => ['pattern' => '/a(?:b.*c)?/', 'run' => 'ab', 'words' => 500];
        yield 'a call that finds its match past a bracket' => ['pattern' => '/\w+(?:\(.*\))?/', 'run' => 'a(', 'words' => 500];
        yield 'a call that finds its match past a space' => ['pattern' => '/\w++(?:.+\d)?/', 'run' => 'a ', 'words' => 500];
        yield 'a call that fails at each space' => ['pattern' => '/\b\w(?:.+\d)?/', 'run' => 'a ', 'words' => 500];
        yield 'a gitignore bracket' => ['pattern' => '~\[:([^\]]*):\]|(\\\\?+.)(?:-(\\\\?+.))?~s', 'run' => '[:', 'words' => 500];
        yield 'a comment never closed' => ['pattern' => '/<!--.*?-->|./s', 'run' => '<!--', 'words' => 400];
        yield 'a block never closed' => ['pattern' => '/\{%.*?%\}|./s', 'run' => '{%', 'words' => 500];
        yield 'a tag never closed, between texts' => ['pattern' => '/<[^>]+>|[^=]+/', 'run' => '=<', 'words' => 500];
        yield 'a string never closed, between texts' => ['pattern' => '/"((?:[^"\\\\]|\\\\.)*)"|[^"]+/s', 'run' => '"!\\', 'words' => 350];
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
     */
    #[Test]
    #[DataProvider('provideRunsReadInexactly')]
    public function test_every_match_search_read_inexactly_is_unread_until_it_replays(string $pattern, string $run, int $words, bool $replays): void
    {
        $this->assertLoopIsQuadratic(PcreInterpreter::pattern($pattern), $pattern, str_repeat($run, $words), str_repeat($run, 4 * $words));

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
     * @return iterable<string, array{pattern: string, run: string, words: int, replays: bool}>
     */
    public static function provideRunsReadInexactly(): iterable
    {
        yield 'the body of a lookahead reads on' => ['pattern' => '/(?:a(?=1\w*z))?/', 'run' => 'a1', 'words' => 700, 'replays' => true];
        yield 'a lone bracket' => ['pattern' => '%(<(?=[^a-zA-Z!/])|<!--.*?-->|<[^>]*(>|$)|>)%', 'run' => '!<!--!>', 'words' => 300, 'replays' => true];
        // Where "\K" leaves the match empty, PHP retries: a call tied to its
        // start would end the loop there, and the retry goes on.
        yield 'a match left empty, tied to where a call starts' => ['pattern' => '/\G[ab]\K(?:aaa|bbb|abab|baba|[ab]+c)?/', 'run' => 'aab', 'words' => 500, 'replays' => true];
        yield 'a match left empty, then a character no call matches' => ['pattern' => '/\Ga\K(?:b.*c)?/', 'run' => 'ab', 'words' => 500, 'replays' => true];
        // Past the empty match "\K" leaves, PHP's retry fails and a new call starts one character on, where "\G" holds.
        yield 'a match left empty, then a call "\G" ties to its start' => ['pattern' => '/\Ga+(?:[ax](?:ax)+c)?|a\K/', 'run' => 'ax', 'words' => 500, 'replays' => true];
        yield 'the same, the empty match tried first' => ['pattern' => '/a\K|\G[ax].*(?:ax)+(?:[ax]c)?/', 'run' => 'abx', 'words' => 500, 'replays' => true];
        yield 'the same, after a match of two characters' => ['pattern' => '/\Gx.*(?:ax)+(?:.a+c)?|ax?\K/', 'run' => 'abx', 'words' => 500, 'replays' => true];
        yield 'a lookbehind after a run' => ['pattern' => '/(?:\w*+)?c*+(?<!.b)/A', 'run' => 'cb', 'words' => 2000, 'replays' => false];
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
        $engine = PcreInterpreter::pattern($pattern);
        $loops = [
            'preg_match_all() from an offset' => static function (string $subject) use ($engine): void {
                preg_match_all($engine, $subject, $matches, 0, 1);
            },
            'preg_match() again and again' => static function (string $subject) use ($engine): void {
                for ($offset = 0; $offset <= \strlen($subject) && 1 === preg_match($engine, $subject, $match, \PREG_OFFSET_CAPTURE, $offset);) {
                    $offset = $match[0][1] + max(1, \strlen($match[0][0]));
                }
            },
        ];
        $analyzer = new RedosAnalyzer();
        $confirmed = new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low);
        $analyses = [
            'preg_match_all() from an offset' => $analyzer->analyzeFromOffset($pattern, $confirmed, true),
            'preg_match() again and again' => $analyzer->analyzeMatchLoop($pattern, $confirmed),
        ];
        foreach ($loops as $kind => $loop) {
            $short = str_repeat($run, 375);
            $long = str_repeat($run, 375 * self::TIMES_AS_LONG);
            $seconds = CpuClock::leastPerRunInTurn([static fn () => $loop($short), static fn () => $loop($long)]);
            $this->assertSame($quadratic, $seconds[1] >= self::QUADRATIC_FROM * $seconds[0], \sprintf('Oracle: %s, %s: %.3f then %.3f ms.', $kind, $pattern, 1e3 * $seconds[0], 1e3 * $seconds[1]));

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
        $engine = PcreInterpreter::pattern($pattern);
        $seconds = self::loopSeconds($engine, str_repeat($run, $words), str_repeat($run, $words * self::TIMES_AS_LONG));
        $this->assertSame($quadratic, $seconds[1] >= self::QUADRATIC_FROM * $seconds[0], \sprintf('Oracle: %s: %.3f then %.3f ms.', $pattern, 1e3 * $seconds[0], 1e3 * $seconds[1]));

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
        yield 'a window of eight characters' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|[ab]+c)?|e[ef]{8}g/', 'run' => 'aab', 'words' => 250, 'quadratic' => true];
        yield 'a window of eight characters beside a linear loop' => ['pattern' => '/x|x+y|e[ef]{8}g/', 'run' => 'x', 'words' => 1000, 'quadratic' => false];
        yield 'too many loops to walk' => ['pattern' => '/[ab](?:aaa|bbb|abab|baba|'.implode('|', array_map(static fn (int $loop): string => \sprintf('[ab]+%s', \chr(ord('c') + $loop % 22).$loop), range(1, 80))).')?/', 'run' => 'aab', 'words' => 30, 'quadratic' => true];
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
        $this->assertLoopIsQuadratic($engine, $pattern.' after a character', '!'.str_repeat('aab', 500), '!'.str_repeat('aab', 2000));

        $analyzer = new RedosAnalyzer();
        foreach ([[$analyzer->analyze($pattern), null], [$analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low)), true]] as [$analysis, $replayed]) {
            $cost = $analysis->everyMatchSearchCost;
            $this->assertInstanceOf(RedosSearchCost::class, $cost, $analysis->mode->value);
            $this->assertSame([SearchCostCause::ShortMatch, $replayed], [$cost->cause, $cost->replayed], $analysis->mode->value);
            $this->assertStringStartsWith('!', $cost->prefix, $analysis->mode->value);
            $this->assertLoopIsQuadratic($engine, 'the witness of '.$pattern, $cost->build(500), $cost->build(2000));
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
        $engine = PcreInterpreter::pattern($pattern);
        $short = str_repeat($run, 500);
        $long = str_repeat($run, 2000);
        $this->assertLessThanOrEqual(2, preg_match_all($engine, $long), 'Oracle: the first call of '.$pattern.' does not take the subject.');
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short): void {
                preg_match_all($engine, $short, $matches, 0, 1);
            },
            'long' => static function () use ($engine, $long): void {
                preg_match_all($engine, $long, $matches, 0, 1);
            },
        ]);
        $this->assertGreaterThanOrEqual(8 * $seconds['short'], $seconds['long'], 'Oracle: '.$pattern.' is not quadratic from an offset.');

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

    private function assertLoopIsQuadratic(string $engine, string $pattern, string $short, string $long): void
    {
        $seconds = self::loopSeconds($engine, $short, $long);
        $this->assertGreaterThanOrEqual(8 * $seconds[0], $seconds[1], \sprintf('Oracle: the search of every match of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $seconds[0], 1e3 * $seconds[1]));
    }

    /**
     * The least CPU time of the loop on the short subject, then on the long
     * one, each reading as many loops in a row as last two milliseconds on
     * the short subject.
     *
     * @return array{float, float}
     */
    private static function loopSeconds(string $engine, string $short, string $long): array
    {
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($engine, $short): void {
                preg_match_all($engine, $short);
            },
            'long' => static function () use ($engine, $long): void {
                preg_match_all($engine, $long);
            },
        ]);

        return [$seconds['short'], $seconds['long']];
    }
}
