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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\Backtrack\SearchCostReplayer;
use PHPRegex\Redos\Backtrack\SearchCostReplayerInterface;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of one character possessive when the next item
 * cannot start with its character. Before an atomic group, or a bounded
 * possessive repeat of a group, it judges the way that skips the group as
 * if that way ended the group and nothing followed it, and the way into it
 * by what the group starts with: "a*" before "(?:b)?+" never gives an "a"
 * back. "/a*(?:b)?+a/" then matches nowhere in a run of "a" and a "!",
 * where "(*NO_AUTO_POSSESS)" finds the run, and each attempt reads the rest
 * of the run before it fails: the search is quadratic. Written "b?+", the
 * group is one repeat of one character, which PCRE2 reads as it is, and the
 * first attempt matches. PCRE2 reaches the group so past the end of the
 * groups the repeat ends, and past repeats allowed no round of characters
 * the repeat cannot read: "/(a*)(?:b)?+a/" and "/x*a*(?:b)?+x/" too.
 *
 * Engine: PHP 8.4.28 / PCRE2 10.49, and the PCRE2 10.39, 10.40, 10.42 and
 * 10.44 of the php:8.1 to 8.4 images, with and without the JIT: every row
 * matches nowhere on the run and "!", and every row matches it under
 * "(*NO_AUTO_POSSESS)". The step counter sees nothing of a repeat of one
 * character made possessive: the steps of one attempt are counted on the
 * possessive repeat of a group of that character, which matches alike and
 * which the counter sees at each round.
 */
final class RedosMadePossessiveRepeatTest extends TestCase
{
    private const QUARTER = 250;

    private string|false $backtrackLimit = false;

    protected function setUp(): void
    {
        $this->backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000000');
    }

    protected function tearDown(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    #[Test]
    #[DataProvider('provideRepeatsMadePossessiveBeforeAGroup')]
    #[DataProvider('provideRepeatsMadePossessiveBesideAnItemTheTablesNameApart')]
    public function test_a_repeat_made_possessive_before_a_group_costs_each_attempt_the_rest_of_the_run(string $pattern, string $counted, string $run): void
    {
        $subject = str_repeat($run, 4 * self::QUARTER).'!';
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere on the run.');
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' matches nowhere on the run without the JIT.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches the run without auto-possession.');
        $this->assertSame(0, preg_match($counted, $subject), 'Oracle: '.$counted.' matches as '.$pattern.' does.');

        $pinned = PcreAttemptSteps::pinned($counted);
        $steps = [];
        foreach ([1, 2, 3] as $quarters) {
            $steps[] = PcreAttemptSteps::steps($pinned, $subject, (4 - $quarters) * self::QUARTER * \strlen($run));
        }

        $this->assertSame($steps[1] - $steps[0], $steps[2] - $steps[1], 'Oracle: steps '.implode(' / ', $steps).' of '.$counted.' are not linear in the rest of the run.');
        $this->assertGreaterThanOrEqual(self::QUARTER, $steps[1] - $steps[0], 'Oracle: '.$counted.' takes fewer steps than run words.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern.' is "'.$analysis->headline().'".');
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertSame($run, $cost->run, $pattern);
        $this->assertSame(0, preg_match($pattern, $cost->build(64)), $pattern.' matches its witness.');
    }

    #[Test]
    #[DataProvider('provideRepeatsMadePossessiveBeforeAGroup')]
    #[DataProvider('provideRepeatsMadePossessiveBesideAnItemTheTablesNameApart')]
    public function test_a_repeat_made_possessive_before_a_group_is_replayed_as_the_engine_reads_it(string $pattern, string $counted, string $run): void
    {
        $subject = str_repeat($run, 64).'!';
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere on the run.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches the run without auto-possession.');
        $this->assertSame(0, preg_match($counted, $subject), 'Oracle: '.$counted.' matches as '.$pattern.' does.');

        $cost = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertTrue($cost->replayed, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, counted: string, run: string}>
     */
    public static function provideRepeatsMadePossessiveBeforeAGroup(): iterable
    {
        yield 'a star before a possessive optional group' => ['pattern' => '/a*(?:b)?+a/', 'counted' => '/(?:a)*+(?:b)?+a/', 'run' => 'a'];
        yield 'a plus' => ['pattern' => '/a+(?:b)?+a/', 'counted' => '/(?:a)++(?:b)?+a/', 'run' => 'a'];
        yield 'a repeat with a lower bound' => ['pattern' => '/a{2,}(?:b)?+a/', 'counted' => '/(?:a){2,}+(?:b)?+a/', 'run' => 'a'];
        yield 'a capturing group' => ['pattern' => '/a*(b)?+a/', 'counted' => '/(?:a)*+(b)?+a/', 'run' => 'a'];
        yield 'a named group' => ['pattern' => '/a*(?<n>b)?+a/', 'counted' => '/(?:a)*+(?<n>b)?+a/', 'run' => 'a'];
        yield 'a bounded possessive repeat of a group' => ['pattern' => '/a*(?:b){0,3}+a/', 'counted' => '/(?:a)*+(?:b){0,3}+a/', 'run' => 'a'];
        yield 'a group of several characters' => ['pattern' => '/a*(?:bc)?+a/', 'counted' => '/(?:a)*+(?:bc)?+a/', 'run' => 'a'];
        yield 'a group of alternatives' => ['pattern' => '/a*(?:b|c)?+a/', 'counted' => '/(?:a)*+(?:b|c)?+a/', 'run' => 'a'];
        yield 'a group whose first alternative is empty' => ['pattern' => '/a*(?:|b)?+a/', 'counted' => '/(?:a)*+(?:|b)?+a/', 'run' => 'a'];
        yield 'an atomic group around an optional group' => ['pattern' => '/a*(?>(?:b)?)a/', 'counted' => '/(?:a)*+(?>(?:b)?)a/', 'run' => 'a'];
        yield 'an atomic group around a repeated group' => ['pattern' => '/a*(?>(?:b)*)a/', 'counted' => '/(?:a)*+(?>(?:b)*)a/', 'run' => 'a'];
        yield 'an atomic group whose first alternative is empty' => ['pattern' => '/a*(?>|b)a/', 'counted' => '/(?:a)*+(?>|b)a/', 'run' => 'a'];
        yield 'a comment between' => ['pattern' => '/a*(?#c)(?:b)?+a/', 'counted' => '/(?:a)*+(?#c)(?:b)?+a/', 'run' => 'a'];
        yield 'a newline' => ['pattern' => '/\n*(?:y)?+\n/', 'counted' => '/(?:\n)*+(?:y)?+\n/', 'run' => "\n"];
        yield 'a digit type before a character' => ['pattern' => '/\d*(?:x)?+\d/', 'counted' => '/(?:\d)*+(?:x)?+\d/', 'run' => '0'];
        yield 'a class before a character' => ['pattern' => '/[a-z]*(?:0)?+[a-z]/', 'counted' => '/(?:[a-z])*+(?:0)?+[a-z]/', 'run' => 'a'];
        yield 'a character before a digit type' => ['pattern' => '/a*(?:\d)?+a/', 'counted' => '/(?:a)*+(?:\d)?+a/', 'run' => 'a'];
        yield 'letters of another case under i' => ['pattern' => '/a*(?:B)?+a/i', 'counted' => '/(?:a)*+(?:B)?+a/i', 'run' => 'A'];
        yield 'a character beyond ASCII under u' => ['pattern' => '/é*(?:b)?+é/u', 'counted' => '/(?:é)*+(?:b)?+é/u', 'run' => 'é'];
        yield 'a letter of three cases under iu' => ['pattern' => '/k*(?:b)?+k/iu', 'counted' => '/(?:k)*+(?:b)?+k/iu', 'run' => 'K'];
        yield 'a class beside a letter of three cases' => ['pattern' => '/[a-c]*(?:k)?+[a-c]/iu', 'counted' => '/(?:[a-c])*+(?:k)?+[a-c]/iu', 'run' => 'A'];
        yield 'a repeat before another allowed no round' => ['pattern' => '/x*a*(?:b)?+x/', 'counted' => '/(?:x)*+(?:a)*+(?:b)?+x/', 'run' => 'x'];
        yield 'a repeat a capturing group ends' => ['pattern' => '/(a*)(?:b)?+a/', 'counted' => '/((?:a)*+)(?:b)?+a/', 'run' => 'a'];
        yield 'a repeat an alternative ends' => ['pattern' => '/(?:x|a*)(?:b)?+a/', 'counted' => '/(?:x|(?:a)*+)(?:b)?+a/', 'run' => 'a'];
        yield 'a repeat a branch reset group ends' => ['pattern' => '/(?|a*)(?:b)?+a/', 'counted' => '/(?|(?:a)*+)(?:b)?+a/', 'run' => 'a'];
        yield 'a repeat under its own options' => ['pattern' => '/(?s:a*)(?:b)?+a/', 'counted' => '/(?s:(?:a)*+)(?:b)?+a/', 'run' => 'a'];
        yield 'two groups the engine may skip' => ['pattern' => '/a*(?:b)?+(?:c)?+a/', 'counted' => '/(?:a)*+(?:b)?+(?:c)?+a/', 'run' => 'a'];
        yield 'an empty alternative in a group of its own' => ['pattern' => '/a*(?:(?:|b))?+a/', 'counted' => '/(?:a)*+(?:(?:|b))?+a/', 'run' => 'a'];
        yield 'an empty alternative in a capturing group' => ['pattern' => '/a*(?:(|b))?+a/', 'counted' => '/(?:a)*+(?:(|b))?+a/', 'run' => 'a'];
        yield 'a group under its own options' => ['pattern' => '/a*(?i:b)?+a/', 'counted' => '/(?:a)*+(?i:b)?+a/', 'run' => 'a'];
        yield 'an option setting before the character' => ['pattern' => '/a*(?:(?i)b)?+a/', 'counted' => '/(?:a)*+(?:(?i)b)?+a/', 'run' => 'a'];
        yield 'an atomic group around a possessive optional group' => ['pattern' => '/a*(?>(?:b)?+)a/', 'counted' => '/(?:a)*+(?>(?:b)?+)a/', 'run' => 'a'];
        yield 'an atomic group around copies of a group' => ['pattern' => '/a*(?>(?:b){0,2})a/', 'counted' => '/(?:a)*+(?>(?:b){0,2})a/', 'run' => 'a'];
        yield 'a group that starts with a repeat taken once at least' => ['pattern' => '/a*(?:b+c)?+a/', 'counted' => '/(?:a)*+(?:b+c)?+a/', 'run' => 'a'];
    }

    /**
     * PCRE2's tables name "\p{Pc}" and "\w" apart under "u", though both
     * take the underscore: a repeat of "\p{Pc}" is made possessive before
     * "\w", as before a group the engine may skip, and the search that
     * retries it is replayed on the same counted form.
     */
    public static function provideRepeatsMadePossessiveBesideAnItemTheTablesNameApart(): iterable
    {
        yield 'a connector before a word character under u' => ['pattern' => '/\p{Pc}+\w/u', 'counted' => '/(?:\p{Pc})++\w/u', 'run' => '_'];
    }

    /**
     * The lookahead of "/(?=a*(?:b)?+a)(?:a+\d)?/" fails at every offset of
     * the run once "a*" read the rest of it: 16, 64 and 251 ms on 8,000,
     * 16,000 and 32,000 "a" and a "!" without the JIT, where "b?+" lets the
     * first attempt match. The model keeps no lookaround's condition, so the
     * witness stands on the replay of confirmed mode. The replay runs
     * without auto-possession, so it is given the repeat in the lookahead
     * written possessive, as PCRE2 makes it, and matches nowhere either.
     */
    #[Test]
    public function test_a_lookahead_whose_repeat_is_made_possessive_costs_the_search_once_replayed(): void
    {
        $pattern = '/(?=a*(?:b)?+a)(?:a+\d)?/';
        $counted = '/(?=(?:a)*+(?:b)?+a)(?:(?:a)+\d)?/';
        $subject = str_repeat('a', 64).'!';
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere on the run.');
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' matches nowhere on the run without the JIT.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');
        $this->assertSame(1, preg_match('/(?=a*b?+a)(?:a+\d)?/', $subject), 'Oracle: written "b?+", the first attempt matches.');
        $this->assertSame(0, preg_match(PcreAttemptSteps::counted($counted), $subject), 'Oracle: '.$counted.' matches as '.$pattern.' does, without auto-possession.');

        $this->assertSame([$counted], self::replayedPatterns($pattern));

        $analyzer = new RedosAnalyzer();
        $cost = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertTrue($cost->replayed, $pattern);
        $this->assertSame(0, preg_match($pattern, $cost->build(64)), $pattern.' matches its witness.');
        $this->assertNull($analyzer->analyze('/(?=a*b?+a)(?:a+\d)?/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost);
    }

    /**
     * Where PCRE2 leaves the repeat as written, or makes it possessive as
     * the pattern reads, the first attempt matches the run, and no search
     * cost is reported: a lazy repeat, "U", a group that may end empty on
     * the way into it, a repeat of a group, one character repeated inside an
     * atomic group, a group the repeat's character may start, a possessive
     * group from no round up to any number, a dot, "(*NO_AUTO_POSSESS)", a
     * group allowed no round at all, possessive or in an atomic group
     * ("/a*(?>(?:b){0})a/" matches "a", where "{0,1}" finds nothing, on
     * PCRE2 10.40, 10.42, 10.44 and 10.49), a group past one the repeat may
     * read,
     * an atomic group around a group repeated without bound that is
     * possessive or may end empty, an empty last alternative, a group that
     * may match nothing, a lookaround the engine may skip, and a repeat
     * after one of 1,000 alternatives, whose
     * comparisons take up the 999 PCRE2 allows for the whole pattern.
     */
    #[Test]
    #[DataProvider('provideRepeatsLeftAsWritten')]
    public function test_a_repeat_the_engine_leaves_as_written_costs_the_search_nothing(string $pattern): void
    {
        $subject = str_repeat('a', 64).'!';
        $this->assertSame(1, preg_match($pattern, $subject, $match), 'Oracle: '.$pattern.' matches the run.');
        $this->assertSame(0, strpos($subject, $match[0]), 'Oracle: '.$pattern.' matches at the start of the run.');
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' matches the run without the JIT.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRepeatsLeftAsWritten(): iterable
    {
        yield 'one repeat of one character' => ['pattern' => '/a*b?+a/'];
        yield 'a lazy repeat' => ['pattern' => '/a*?(?:b)?+a/'];
        yield 'a greedy repeat under U' => ['pattern' => '/a*(?:b)?+a/U'];
        yield 'a group whose last alternative is empty' => ['pattern' => '/a*(?:b|)?+a/'];
        yield 'a repeat of a group' => ['pattern' => '/(?:a)*(?:b)?+a/'];
        yield 'an atomic group around one optional character' => ['pattern' => '/a*(?>b?)a/'];
        yield 'an atomic group whose last alternative is empty' => ['pattern' => '/a*(?>b|)a/'];
        yield 'a group the repeat may start' => ['pattern' => '/a*(?:a)?+a/'];
        yield 'a possessive group from no round up' => ['pattern' => '/a*(?:b)*+a|b/'];
        yield 'a dot' => ['pattern' => '/.*(?:\n)?+a/'];
        yield 'auto-possession off' => ['pattern' => '/(*NO_AUTO_POSSESS)a*(?:b)?+a/'];
        yield 'a possessive group allowed no round at all' => ['pattern' => '/a*(?:b){0}+a/'];
        yield 'an atomic group around a group allowed no round at all' => ['pattern' => '/a*(?>(?:b){0})a/'];
        yield 'an atomic group around a group counted from none to none' => ['pattern' => '/a*(?>(?:b){0,0})a/'];
        yield 'a group reached past a group the repeat may read' => ['pattern' => '/a*(?:[ab])?(?:b)?+a/'];
        yield 'an atomic group around a possessive group repeated without bound' => ['pattern' => '/a*(?>(?:b)*+)a/'];
        yield 'an atomic group around a group repeated without bound whose first alternative is empty' => ['pattern' => '/a*(?>(?:|b)*)a/'];
        yield 'an empty last alternative in a group of its own' => ['pattern' => '/a*(?:(?:b|))?+a/'];
        yield 'an atomic group around a sequence that may match nothing' => ['pattern' => '/a*(?>b?c?)a/'];
        yield 'a group holding an option setting alone' => ['pattern' => '/a*(?:(?i)(?#c))?+a/'];
        yield 'a repeat passed over to the end of an optional group' => ['pattern' => '/(?:a*b*)?/'];
        yield 'a lookahead the engine may skip' => ['pattern' => '/a*(?=b)?+a/'];
        yield 'a lookahead the engine may skip, in an atomic group' => ['pattern' => '/a*(?>b|(?=b)?)a/'];
        yield 'a lookahead repeated without bound, in an atomic group' => ['pattern' => '/a*(?>b|(?=b)*)a/'];
        yield 'a lookbehind the engine may skip' => ['pattern' => '/a*(?<=b)?+a/'];
        yield 'a repeat past the comparisons PCRE2 allows' => ['pattern' => '/x*(?:'.implode('|', array_map(static fn (int $code): string => \sprintf('\x{%X}', $code), range(0x100, 0x4E7))).')?a*(?:b)?+a/u'];
    }

    /**
     * PCRE2 compares a repeat with the ways into an atomic group wherever
     * its empty alternative stands, and each way is read once: before an
     * atomic group of 8,000 characters under u, about the most PCRE2
     * compiles, the eight repeats of "a*b*c*d*e*f*g*h*" are read in the
     * same time with the empty alternative first or last, 0.98 to 1.00
     * times as long on macOS, Linux and under PCOV (PHP 8.4.28). A reading
     * that gathered the ways only where an alternative before the last is
     * empty, copying the ways so far again at each one, took 3.3 times as
     * long with it first on macOS, 5.2 on Linux and 2.4 under PCOV; behind
     * "a*" alone, 1.3 to 1.9 times, too near the 1.3 a shared runner once
     * timed with no copy.
     */
    #[Test]
    public function test_the_ways_into_a_wide_atomic_group_are_gathered_once_each(): void
    {
        $characters = implode('|', array_map(static fn (int $code): string => \sprintf('\x{%X}', $code), range(0x100, 0x100 + 7999)));
        $emptyFirst = '/a*b*c*d*e*f*g*h*(?>|'.$characters.')a/u';
        $emptyLast = '/a*b*c*d*e*f*g*h*(?>'.$characters.'|)a/u';
        $this->assertSame([1, 1], [preg_match($emptyFirst, 'aa'), preg_match($emptyLast, 'aa')], 'Oracle: PCRE2 compiles both groups.');

        $seconds = CpuClock::leastInTurn([
            'first' => static function () use ($emptyFirst): void {
                (new RedosAnalyzer())->analyze($emptyFirst);
            },
            'last' => static function () use ($emptyLast): void {
                (new RedosAnalyzer())->analyze($emptyLast);
            },
        ]);
        $this->assertLessThan(2 * $seconds['last'], $seconds['first'], \sprintf('The empty alternative first: %.3f s, last: %.3f s.', $seconds['first'], $seconds['last']));
    }

    /**
     * A repeat made possessive gives nothing back to what follows the
     * group, and the loop before it backtracks: the first attempt of
     * "/^(?:x|x)+x*(?:y)?+x/" exhausts the backtrack limit on 30 "x", where
     * it matches them without auto-possession, and that of "/^a*a*(?:b)?+a/"
     * reads the rest of the run again at each character the first repeat
     * gives back.
     */
    #[Test]
    #[DataProvider('provideAttemptsARepeatMadePossessiveSlowsDown')]
    public function test_a_repeat_made_possessive_gives_nothing_back_to_one_attempt(string $pattern, string $subject, RedosComplexity $complexity): void
    {
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');
        $matched = @preg_match(PcreInterpreter::pattern($pattern), $subject);
        if (RedosComplexity::Exponential === $complexity) {
            $this->assertFalse($matched, 'Oracle: '.$pattern.' gives up.');
            $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: '.$pattern.' gives up.');
        } else {
            $this->assertSame(0, $matched, 'Oracle: '.$pattern.' fails.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, $complexity], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, complexity: RedosComplexity}>
     */
    public static function provideAttemptsARepeatMadePossessiveSlowsDown(): iterable
    {
        yield 'an ambiguous loop before the repeat' => ['pattern' => '/^(?:x|x)+x*(?:y)?+x/', 'subject' => str_repeat('x', 30), 'complexity' => RedosComplexity::Exponential];
        yield 'an ambiguous loop of newlines' => ['pattern' => '/^(?:\n|\n)+\n*(?:y)?+[\s\S]/', 'subject' => str_repeat("\n", 30), 'complexity' => RedosComplexity::Exponential];
        yield 'two repeats of one character' => ['pattern' => '/^a*a*(?:b)?+a/', 'subject' => str_repeat('a', 30), 'complexity' => RedosComplexity::Polynomial];
        yield 'a repeat passed over on the way to the group' => ['pattern' => '/^(?:x|x)+x*a*(?:y)?+x/', 'subject' => str_repeat('x', 30), 'complexity' => RedosComplexity::Exponential];
        yield 'a type before a group of a type apart' => ['pattern' => '/^(?:1|1)+\d*(?:\s)?+\d/', 'subject' => str_repeat('1', 30), 'complexity' => RedosComplexity::Exponential];
    }

    private static function withoutAutoPossession(string $pattern): string
    {
        return $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
    }

    /**
     * The patterns the search proof hands the engine's replay, each once.
     *
     * @return list<string>
     */
    private static function replayedPatterns(string $pattern): array
    {
        $replayer = new class implements SearchCostReplayerInterface {
            /**
             * @var list<string>
             */
            public array $patterns = [];

            private readonly SearchCostReplayer $engine;

            public function __construct()
            {
                $this->engine = new SearchCostReplayer();
            }

            public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): ?bool
            {
                $this->patterns[] = $pattern;

                return $this->engine->replays($pattern, $prefix, $run, $breaker, $options);
            }

            public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool
            {
                $this->patterns[] = $pattern;

                return $this->engine->replaysEveryMatch($pattern, $prefix, $run, $breaker, $options, $calls);
            }

            public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool
            {
                $this->patterns[] = $pattern;

                return $this->engine->replaysShortMatches($pattern, $prefix, $run, $breaker, $options, $calls);
            }

            public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): ?bool
            {
                $this->patterns[] = $pattern;

                return $this->engine->replaysMatchLoop($pattern, $prefix, $run, $breaker, $options, $calls);
            }

            public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): ?bool
            {
                $this->patterns[] = $pattern;

                return $this->engine->replaysLaterCall($pattern, $prefix, $run, $breaker, $options, $retries);
            }

            public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array|false|null
            {
                $this->patterns[] = $pattern;

                return $this->engine->callsFromTheStart($pattern, $prefix, $run, $breaker, $options, $retries);
            }
        };

        $ast = RegexParser::create(['cache' => null])->parse($pattern);
        $options = new RedosOptions();
        $outcome = (new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff))->prove($ast);
        (new SearchCostProver($replayer))->find($pattern, $ast, $outcome, true);

        return array_values(array_unique($replayer->patterns));
    }
}
