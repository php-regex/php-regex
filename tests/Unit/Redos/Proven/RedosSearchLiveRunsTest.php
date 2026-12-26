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
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\SearchCostCause;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The runs no list of words holds: a search is quadratic on a run that goes
 * round several cycles of a loop in turn, where each cycle alone, and each
 * pair of classes, ends on a match at once. The search is read over the
 * attempts alive at each character, whatever the word.
 *
 * Oracle: PHP 8.4.28, PCRE2 10.49, in the interpreter. A quadratic search is
 * read in the steps of its attempts, which grow with the rest of the run; a
 * linear one is timed on sixteen times the run.
 */
final class RedosSearchLiveRunsTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    /**
     * Steps enough for every pattern here: what stops a search then is the
     * most sets, states or ways on it reads, not the steps.
     */
    private const AMPLE_STEPS = 20000000;

    /**
     * A quarter of the run words the attempts of a search are counted on.
     */
    private const QUARTER = 100;

    /**
     * "(?:a|bc)+d" reads "a" and "bc" in any order. Beside "aa" and
     * "bcbc", a run of "a" or of "bc" alone matches at once; on "abc"
     * neither branch matches, and the loop reads the rest of the run at
     * each attempt: 6.7 then 108 ms on 350 then 1,400 "abc". So does
     * "(?:[ab][xy]z)+!" on "ayz" beside "axz" and "byz" (5.1 then 82 ms on
     * 700 then 2,800), and "[ab]+c" on "aab" beside "aaa", "bbb", "abab"
     * and "baba" (1.4 then 19 ms). Anchored to a line start, an attempt
     * starts after each newline, and the run holds one: 1.7 then 25 ms on
     * 1,400 then 5,600 "aa\n", and 1.8 then 28 ms on 800 then 3,200
     * "a\naa\n" before a "$" no line anchors. Ninety loops of "[ab]", each
     * before a letter of its own, read the run ninety times at each attempt:
     * 4.4 then 63 ms on 100 then 400 "aba". The oracle reads the steps of
     * the attempts on the run given and on the witness the analysis writes,
     * and confirmed mode replays that witness.
     */
    #[Test]
    #[DataProvider('provideRunsThatCombineCycles')]
    public function test_search_cost_run_combines_the_cycles_of_a_loop(string $pattern, string $run, string $witness, string $breaker = ''): void
    {
        $this->assertSearchIsQuadratic($pattern, $pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', $witness, $breaker, null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);

        $this->assertSearchIsQuadratic($pattern, 'the witness of '.$pattern, $cost->run, $cost->prefix, $cost->breaker);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, witness: string, breaker?: string}>
     */
    public static function provideRunsThatCombineCycles(): iterable
    {
        yield 'two cycles of one loop in turn' => ['pattern' => '/aa|bcbc|(?:a|bc)+d/', 'run' => 'abc', 'witness' => 'abc'];
        yield 'two steps of two classes each' => ['pattern' => '/axz|byz|(?:[ab][xy]z)+!/', 'run' => 'ayz', 'witness' => 'ayz'];
        yield 'three characters of two classes' => ['pattern' => '/aaa|bbb|abab|baba|[ab]+c/', 'run' => 'aab', 'witness' => 'aba'];
        yield 'caseless' => ['pattern' => '/aa|bcbc|(?:a|bc)+d/i', 'run' => 'aBc', 'witness' => 'ABC'];
        yield 'characters of two bytes, read as characters' => ['pattern' => '/éé|ßçßç|(?:é|ßç)+d/u', 'run' => 'éßç', 'witness' => 'ßçé'];
        yield 'characters of two bytes, read as bytes' => ['pattern' => '/éé|ßçßç|(?:é|ßç)+d/', 'run' => 'éßç', 'witness' => 'ßçé'];
        yield 'attempts that start at each line' => ['pattern' => '/^(?:aaa|\n\n\n|a\na\n|\na\na|[a\n]+c)/m', 'run' => "aa\n", 'witness' => "a\naa\n"];
        // The breaker must not end the witness with a newline "$" would
        // match before: the run ends with one, and "!" comes after it.
        yield 'a run that ends on a newline, before a dollar' => ['pattern' => '/(?m:^)(?:aaa|\n\n\n|a\na\n|\na\na|[a\n]+c$)/', 'run' => "a\naa\n", 'witness' => "a\naa\n", 'breaker' => '!'];
        // The attempt reads five characters before its loop, two rounds of
        // the three the sets go through: the word found is "abaaba", and
        // the run the word it repeats.
        yield 'a word found that repeats a shorter one' => ['pattern' => '/aaa|bbb|abab|baba|[ab]{5}[ab]+c/', 'run' => 'aab', 'witness' => 'aba'];
        // The sixteen attempts a window of three characters keeps alive
        // stay within the sets read.
        yield 'beside a window of three characters' => ['pattern' => '/aa|bcbc|(?:a|bc)+d|e[ef]{3}g/', 'run' => 'abc', 'witness' => 'abc'];
        // 18,200 states walked, of the 20,000 read.
        yield 'ninety loops of the same two classes' => ['pattern' => self::loopsOfTwoClasses(90), 'run' => 'aba', 'witness' => 'aba'];
    }

    /**
     * Where every run ends on a match within a few characters, the search
     * stops there, and costs nothing: no run of "a" and "b" holds none of
     * "aa", "bb", "abab" and "baba" past its fourth character, and the
     * search of 16,000 "ab" or "aab" ends at once (0.00 ms). The proof of
     * safety stands with it, but where the loop of every match, which goes
     * on past each of those matches, is quadratic on a run of its own: 1.7
     * then 24 ms on 1,333 then 5,333 "abb" with preg_match_all(). The loop
     * finds a match in each word of that run, past the attempt the word
     * starts, which reads the rest of the run and fails.
     */
    #[Test]
    #[DataProvider('provideLoopsEveryRunOfWhichMatches')]
    public function test_search_costs_nothing_where_every_run_ends_on_a_match(string $pattern, string $run, ?string $loop): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame(1, preg_match($engine, str_repeat($run, 16000)), 'Oracle: '.$pattern.' matches inside the run.');
        $this->assertSearchIsNotQuadratic($engine, $pattern, $run, 1000);
        if (null !== $loop) {
            $words = 4 * self::QUARTER;
            $this->assertSame($words, preg_match_all($engine, str_repeat($loop, $words), $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' does not match once in each word.');
            $this->assertSame([], array_filter($matches[0], static fn (array $match): bool => 0 === $match[1] % \strlen($loop)), 'Oracle: a match of '.$pattern.' starts where a word does.');
            $this->assertAttemptsReadTheRestOfTheRun($pattern, 'the search of every match of '.$pattern, str_repeat($loop, $words), 0, \strlen($loop));
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);
        $this->assertSame(null === $loop, $analysis->isProvenSafe(), $pattern);
        if (null === $loop) {
            return;
        }

        $this->assertInstanceOf(RedosSearchCost::class, $analysis->everyMatchSearchCost, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, loop: string|null}>
     */
    public static function provideLoopsEveryRunOfWhichMatches(): iterable
    {
        yield 'two classes alternated' => ['pattern' => '/aa|bb|abab|baba|[ab]+c/', 'run' => 'ab', 'loop' => 'abb'];
        yield 'two classes, three characters' => ['pattern' => '/aa|bb|abab|baba|[ab]+c/', 'run' => 'aab', 'loop' => 'abb'];
        yield 'each class a branch' => ['pattern' => '/a|b|[ab]+c/', 'run' => 'ab', 'loop' => null];
        yield 'beside a window of three characters' => ['pattern' => '/aa|bb|abab|baba|[ab]+c|e[ef]{3}g/', 'run' => 'ab', 'loop' => 'abb'];
        yield 'two classes, one of which a call goes past' => ['pattern' => '/aa|b|[ab]+c/', 'run' => 'aab', 'loop' => 'ab'];
    }

    /**
     * A run costs nothing where no breaker ends the attempts it leaves
     * alive: whatever follows it, one of them succeeds, and the search
     * ends there. "<page([^>]*)>" needs a ">" PCRE2 looks for before it
     * starts an attempt: without one the search of 16,000 "<page" starts
     * none (0.00 ms), and the first attempt matches up to the first one
     * (0.05 then 0.80 ms on 1,000 then 16,000). The runs are found, each
     * with no breaker, and the proof of safety stands.
     */
    #[Test]
    #[DataProvider('provideRunsNoBreakerEnds')]
    public function test_search_stays_proven_safe_where_no_breaker_ends_the_run(string $pattern, string $run, string $breaker, int $matches): void
    {
        $engine = PcreInterpreter::pattern($pattern);
        $this->assertSame($matches, preg_match($engine, str_repeat($run, 16000).$breaker), 'Oracle: '.$pattern.' on the run then '.json_encode($breaker).'.');
        $this->assertSearchIsNotQuadratic($engine, $pattern, $run, 1000, $breaker);

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, breaker: string, matches: int}>
     */
    public static function provideRunsNoBreakerEnds(): iterable
    {
        yield 'a run without the code unit required' => ['pattern' => '/<page([^>]*)>/isU', 'run' => '<page', 'breaker' => '', 'matches' => 0];
        yield 'a run before the code unit required' => ['pattern' => '/<page([^>]*)>/isU', 'run' => '<page', 'breaker' => '>', 'matches' => 1];
    }

    /**
     * Beside "(?s:.)+\z", which reads any subject to its end, no character
     * ends every attempt on a run of "aba": the first attempt matches the
     * whole subject, and the search is that attempt alone. Its steps grow
     * as the run does, 15,014 then 240,014 on 1,000 then 16,000 "aba"
     * before "def" on PCRE2 10.39 to 10.50. The run is found with no
     * breaker, and the proof of safety stands.
     *
     * The search is timed beside "(?s:.)+\z" alone on the long subject, not
     * against itself on a run sixteen times shorter. The loop keeps a frame
     * for each character it may give back, 640 KiB of them on the short
     * subject and 10 MiB on the long one, and frames that outgrow the
     * cache cost more for each character: on a shared runner the search
     * took 0.08 then 5.8 ms, seventy-two times as long, on PCRE2 10.47 in
     * the interpreter, where a desktop takes sixteen on PCRE2 10.42 to
     * 10.50, and twenty-three on 10.39 and 10.40, which set the frames up
     * afresh at each attempt. The loop alone keeps as many frames: the
     * search takes 1.2 to 3.7 times as long as it on PCRE2 10.39 to 10.50,
     * and an attempt that read the rest of the run again at each
     * character, which the steps do not see behind a possessive loop, over
     * a thousand times.
     */
    #[Test]
    public function test_search_stays_proven_safe_where_an_attempt_reads_to_the_end(): void
    {
        $pattern = '/aaa|bbb|abab|baba|[^ab]|[ab]+c|'.self::loopsEndedByALetterEach(3).'|(?s:.)+\z/';
        $engine = PcreInterpreter::pattern($pattern);
        $short = str_repeat('aba', 1000).'def';
        $long = str_repeat('aba', 16000).'def';
        $this->assertSame(1, preg_match($engine, $long, $match, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' matches the run then "def".');
        $this->assertSame([$long, 0], $match[0], 'Oracle: the first attempt of '.$pattern.' matches the whole subject.');

        $counted = PcreAttemptSteps::counted($pattern);
        $steps = PcreAttemptSteps::steps($counted, $short);
        $this->assertLessThan(64 * $steps, PcreAttemptSteps::steps($counted, $long), \sprintf('Oracle: the attempt of %s takes %d steps on the short subject.', $pattern, $steps));

        $loop = PcreInterpreter::pattern('/(?s:.)+\z/');
        $seconds = CpuClock::leastPerRunInTurn([
            'loop' => static function () use ($loop, $long): void {
                preg_match($loop, $long);
            },
            'search' => static function () use ($engine, $long): void {
                preg_match($engine, $long);
            },
        ]);
        $this->assertLessThan(8 * $seconds['loop'], $seconds['search'], \sprintf('Oracle: %s on PCRE2 %s, %.2f ms, the loop alone %.2f ms.', $pattern, \PCRE_VERSION, 1e3 * $seconds['search'], 1e3 * $seconds['loop']));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);
        $this->assertTrue($analysis->isProvenSafe(), $pattern);
    }

    /**
     * The breaker holds the code unit every match requires when the run
     * does not: PCRE2 starts no attempt on a subject without it. Every
     * match of "aa[^x]*x|bcbc[^x]*x|(?:a|bc)+dx" ends with "x": a run of
     * "abc", alone or before a "!", is searched within fifty steps, and
     * before an "x" each attempt reads the rest of the run, 6.9 then 108 ms
     * on 350 then 1,400 "abc". A run of "a" or of "bc" before "!x" matches
     * at its first attempt.
     */
    #[Test]
    public function test_search_cost_breaker_holds_the_code_unit_every_match_requires(): void
    {
        $pattern = '/aa[^x]*x|bcbc[^x]*x|(?:a|bc)+dx/';
        $engine = PcreInterpreter::pattern($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $run = str_repeat('abc', 1400);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $run, 50), 'Oracle: no attempt starts on a run without the "x".');
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, $run.'!', 50), 'Oracle: no attempt starts before a "!" either.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $run.'x', 50), 'Oracle: the attempts run before an "x".');
        foreach (['a', 'bc'] as $word) {
            $this->assertSame(1, preg_match($engine, str_repeat($word, 1400).'!x'), 'Oracle: a run of "'.$word.'" matches.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', 'abc', 'x'], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker], $pattern);

        $this->assertSearchIsQuadratic($pattern, 'the witness of '.$pattern, $cost->run, $cost->prefix, $cost->breaker);
    }

    /**
     * The breakers tried first hold four characters at most. Ten loops
     * beside "[ab]+c" each read everything but one letter, up to the
     * subject's end: an attempt started in a run of "aba" fails once the
     * ten letters have come, and no sooner. The breaker is read past the
     * few tried, over every way on from the attempts the run leaves alive:
     * 9.8 then 152 ms on 150 then 600 "aba" before "defghijklm". The
     * oracle reads the steps of the attempts, and confirmed mode replays the
     * witness.
     */
    #[Test]
    public function test_search_cost_breaker_is_read_past_the_few_tried(): void
    {
        $pattern = '/aaa|bbb|abab|baba|[^ab]|[ab]+c|'.self::loopsEndedByALetterEach(10).'/';
        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, 'aba', 'aba', 'defghijklm', null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);

        $this->assertSearchIsQuadratic($pattern, 'the witness of '.$pattern, $cost->run, $cost->prefix, $cost->breaker);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * The sets of attempts, the states walked and the ways on from a run
     * are read up to a number each: past it a run may lie unread, and the
     * search goes unread rather than proven, whatever steps are left. A
     * window of nine characters keeps 512 sets of attempts alive beside
     * the loop, where 256 are read: the search of "abc" stays quadratic
     * beside it (6.8 then 108 ms on 350 then 1,400), and the one every run
     * of which matches at once is no longer proven. Ninety-five loops of
     * "[ab]" walk past 20,000 states among their sets, ninety-eight before
     * any set is read (4.5 then 66 and 4.8 then 69 ms on 100 then 400
     * "aba"). And beside an attempt that reads to the end, ten loops that
     * each end on a letter of their own leave 1,024 ways on, where 512 are
     * read: the first attempt matches, and the proof is lost.
     *
     * @param ?int $words the run words a linear search is timed on, null for a quadratic one
     */
    #[Test]
    #[DataProvider('provideSearchesPastWhatIsRead')]
    public function test_search_goes_unread_past_the_sets_states_and_ways_read(string $pattern, string $run, ?int $words): void
    {
        if (null === $words) {
            $this->assertSearchIsQuadratic($pattern, $pattern, $run);
        } else {
            $engine = PcreInterpreter::pattern($pattern);
            $this->assertSame(1, preg_match($engine, str_repeat($run, 16 * $words)), 'Oracle: '.$pattern.' matches inside the run.');
            $this->assertSearchIsNotQuadratic($engine, $pattern, $run, $words);
        }

        $analyzer = new RedosAnalyzer(options: new RedosOptions(maxSteps: self::AMPLE_STEPS));
        $this->assertSearchUnread($analyzer->analyze($pattern), $pattern);
        $this->assertSearchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low, maxSteps: self::AMPLE_STEPS)), $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int|null}>
     */
    public static function provideSearchesPastWhatIsRead(): iterable
    {
        yield 'more sets of attempts than are read, a run among them' => ['pattern' => '/aa|bcbc|(?:a|bc)+d|e[ef]{9}g/', 'run' => 'abc', 'words' => null];
        yield 'more sets of attempts than are read, no run among them' => ['pattern' => '/aa|bb|abab|baba|[ab]+c|e[ef]{9}g/', 'run' => 'ab', 'words' => 1000];
        yield 'more states than are walked among the sets' => ['pattern' => self::loopsOfTwoClasses(95), 'run' => 'aba', 'words' => null];
        yield 'more states than are walked before the sets' => ['pattern' => self::loopsOfTwoClasses(98), 'run' => 'aba', 'words' => null];
        yield 'more ways on than are read for a breaker' => ['pattern' => '/aaa|bbb|abab|baba|[^ab]|[ab]+c|'.self::loopsEndedByALetterEach(10).'|(?s:.)+\z/', 'run' => 'aba', 'words' => 300];
    }

    /**
     * The runs read over the attempts alive are charged to the budget the
     * proof of one attempt shares with the search: one step short of what
     * finding the witness of "aa|bcbc|(?:a|bc)+d" takes, the model meets
     * its limits, and the search goes unread rather than proven.
     */
    #[Test]
    public function test_search_goes_unread_when_the_runs_read_run_out_of_budget(): void
    {
        $pattern = '/aa|bcbc|(?:a|bc)+d/';
        $this->assertSearchUnread((new RedosAnalyzer(options: new RedosOptions(maxSteps: 642)))->analyze($pattern), $pattern.' one step short of the budget');

        $at = (new RedosAnalyzer(options: new RedosOptions(maxSteps: 643)))->analyze($pattern);
        $this->assertInstanceOf(RedosSearchCost::class, $at->searchCost, $pattern);
        $this->assertSame('abc', $at->searchCost->run, $pattern);
    }

    /**
     * Behind a lookaround the model counts no success, and a run it finds
     * stands on its replay alone. The runs read over the attempts alive are
     * no more exact there: "(?=a)" before the branches leaves the search
     * quadratic on "abc" (3.4 then 54 ms on 350 then 1,400), "(?<=x)" lets
     * no attempt start in the run (0.02 then 0.36 ms on 350 then 5,600),
     * and both go unread.
     */
    #[Test]
    #[DataProvider('provideLoopsBehindALookaround')]
    public function test_search_stays_unread_behind_a_lookaround(string $pattern, bool $quadratic): void
    {
        if ($quadratic) {
            $this->assertSearchIsQuadratic($pattern, $pattern, 'abc');
        } else {
            $this->assertSearchIsNotQuadratic(PcreInterpreter::pattern($pattern), $pattern, 'abc', 350);
        }

        $this->assertSearchUnread((new RedosAnalyzer())->analyze($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, quadratic: bool}>
     */
    public static function provideLoopsBehindALookaround(): iterable
    {
        yield 'a lookahead the run holds' => ['pattern' => '/(?=a)(?:aa|bcbc|(?:a|bc)+d)/', 'quadratic' => true];
        yield 'a lookbehind the run does not hold' => ['pattern' => '/(?<=x)(?:aa|bcbc|(?:a|bc)+d)/', 'quadratic' => false];
    }

    /**
     * Loops that each read everything but one letter, "d" onward, up to the
     * subject's end: an attempt in all of them fails once every letter has
     * come.
     */
    private static function loopsEndedByALetterEach(int $loops): string
    {
        return implode('|', array_map(static fn (string $letter): string => '[^'.$letter.']+\z', \array_slice(range('d', 'z'), 0, $loops)));
    }

    /**
     * Loops of "[ab]", each before a character of its own, beside the
     * branches that end every run of "a" and "b" but those of "aab".
     */
    private static function loopsOfTwoClasses(int $loops): string
    {
        return '/aaa|bbb|abab|baba|'.implode('|', array_map(static fn (int $loop): string => \sprintf('[ab]+\x{%X}', 0x100 + $loop), range(0, $loops - 1))).'/u';
    }

    /**
     * The search of preg_match() went unread: one attempt keeps its proven
     * linear verdict, and no proof of safety stands on the search.
     */
    private function assertSearchUnread(RedosAnalysis $analysis, string $pattern): void
    {
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear, RedosSeverity::Safe], [$analysis->proof, $analysis->complexity, $analysis->severity], $pattern.': one attempt stays proven linear.');
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.': the proof of safety goes.');
        $this->assertContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);
    }

    /**
     * The search finds no match that starts in the run: it makes an attempt
     * at each of its words, and each reads the rest of the run.
     */
    private function assertSearchIsQuadratic(string $pattern, string $what, string $run, string $prefix = '', string $breaker = ''): void
    {
        $subject = $prefix.str_repeat($run, 4 * self::QUARTER).$breaker;
        $found = preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, \PREG_OFFSET_CAPTURE);
        $this->assertNotFalse($found, 'Oracle: '.$what.': '.preg_last_error_msg());
        $this->assertTrue(0 === $found || $matches[0][1] >= \strlen($subject) - \strlen($breaker), 'Oracle: '.$what.' finds a match in the run.');
        $this->assertAttemptsReadTheRestOfTheRun($pattern, $what, $subject, \strlen($prefix), \strlen($run));
    }

    /**
     * The attempts pinned where a word starts, three quarters, a half and a
     * quarter of the run before its end, fail, each after one more step for
     * each run word at least than the next.
     */
    private function assertAttemptsReadTheRestOfTheRun(string $pattern, string $what, string $subject, int $start, int $length): void
    {
        $pinned = PcreAttemptSteps::pinned($pattern);
        $steps = [];
        foreach ([1, 2, 3] as $quarter) {
            $offset = $start + $quarter * self::QUARTER * $length;
            $this->assertSame(0, preg_match($pinned, $subject, $matches, 0, $offset), \sprintf('Oracle: an attempt of %s matches at offset %d.', $what, $offset));
            $steps[] = PcreAttemptSteps::steps($pinned, $subject, $offset);
        }

        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[0] - $steps[1], \sprintf('Oracle: %s is not quadratic, its attempts take %s steps.', $what, implode(', ', $steps)));
        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[1] - $steps[2], \sprintf('Oracle: %s is not quadratic, its attempts take %s steps.', $what, implode(', ', $steps)));
    }

    /**
     * Fails when the search of sixteen times the run takes sixty-four
     * times as long as the search of the run, or more: a linear search
     * takes sixteen times as long, a quadratic one 256, and four times
     * the run left a linear search two readings of a tenth of a
     * millisecond only a busy machine's delay apart from a quadratic one.
     * A search that ends at once is read as a hundredth of a millisecond,
     * under which the clock tells nothing.
     */
    private function assertSearchIsNotQuadratic(string $engine, string $pattern, string $run, int $words, string $breaker = ''): void
    {
        [$short, $long] = self::searchSeconds($engine, str_repeat($run, $words).$breaker, str_repeat($run, 16 * $words).$breaker);
        $this->assertLessThan(64 * max($short, 1e-5), $long, \sprintf('Oracle: the search of %s is quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $short, 1e3 * $long));
    }

    /**
     * The CPU time of the search of the short subject, then of the long
     * one, each the least of three readings timed in turn, each reading
     * as many searches in a row as last two milliseconds on the short
     * subject: a search of a few hundredths of a millisecond is read above
     * the grain of the clock. What it cannot take out is memory that grows
     * with the run: the search that took sixty-nine to seventy-two times
     * as long on sixteen times the run on a shared runner, read once or
     * so, keeps a frame for each character, and is timed beside its loop
     * alone. Read so, a linear search takes 15.7 to 17.4 times as long,
     * the quadratic search of "aa|bcbc|(?:a|bc)+d" on "abc" 255 to 272
     * times, on PCRE2 10.44 and 10.49.
     *
     * @return array{float, float}
     */
    private static function searchSeconds(string $pattern, string $short, string $long): array
    {
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($pattern, $short): void {
                preg_match($pattern, $short);
            },
            'long' => static function () use ($pattern, $long): void {
                preg_match($pattern, $long);
            },
        ]);

        return [$seconds['short'], $seconds['long']];
    }
}
