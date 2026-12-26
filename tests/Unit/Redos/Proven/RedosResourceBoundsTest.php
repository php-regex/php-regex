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

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Redos\Backtrack\AtomReader;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\GroupReader;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGateLimits;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A8: the analysis is bounded in memory and time, not only in steps.
 *
 * Each case runs in a fresh PHP process: the class-set cache starts cold,
 * the peak memory is the analysis's own, and a run that does not end is
 * killed instead of holding the suite. The child measures the call itself;
 * the parent only enforces a kill deadline above the bound under test.
 *
 * Figures before the fix (PHP 8.4.26 / PCRE2 10.49, Xdebug off,
 * memory_limit -1): the 249-deep nesting ends budget_exceeded after a peak
 * of 329.8 MB in 0.4 s; the 400 classes end "safe (proven)" after 18.2 s;
 * the confirmed replay had not returned after 120 s.
 */
final class RedosResourceBoundsTest extends TestCase
{
    use PcreGates;

    private const MEMORY_BOUND_BYTES = 64 * 1024 * 1024;

    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_deep_nesting_ends_budget_exceeded_within_the_memory_bound(): void
    {
        $pattern = '/'.str_repeat('(?:', 249).'a'.str_repeat(')*', 249).'$/';
        // The engine compiles it: preg_match on '' returns 1.
        $this->assertSame(1, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $analysis = $analyzer->analyze($pattern);
            $result = ['proof' => $analysis->proof->value, 'memory' => memory_get_peak_usage() - $before];
            PHP_WRAP, $pattern, 30.0);

        $this->assertSame('budget_exceeded', $result['proof'] ?? null, json_encode($result, \JSON_THROW_ON_ERROR));
        $memory = $result['memory'] ?? null;
        $this->assertIsInt($memory);
        $this->assertLessThan(self::MEMORY_BOUND_BYTES, $memory, \sprintf('peak memory grew by %.1f MB', $memory / 1048576));
    }

    #[Test]
    public function test_cold_class_scans_are_charged_to_the_budget(): void
    {
        $pattern = '/';
        for ($i = 0; $i < 400; $i++) {
            $pattern .= \sprintf('[\w\x{%X}]', 0x4E00 + $i);
        }
        $pattern .= '/iu';
        // The engine compiles it: preg_match on '' returns 0.
        $this->assertSame(0, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            $start = hrtime(true);
            $analysis = $analyzer->analyze($pattern);
            $result = ['proof' => $analysis->proof->value, 'seconds' => (hrtime(true) - $start) / 1e9];
            PHP_WRAP, $pattern, 10.0);

        $this->assertArrayHasKey('proof', $result, 'the analysis did not end within 10 s');
        $seconds = $result['seconds'] ?? null;
        $this->assertIsFloat($seconds);
        $this->assertLessThan(5.0, $seconds, \sprintf('%s after %.1f s', \is_string($result['proof']) ? $result['proof'] : '?', $seconds));
    }

    /**
     * The members of a class are joined once. Joined one by one to all those
     * before, 8,000 letters took 206 times what 500 took without i, and 114
     * times with it; joined once, they take 22 to 26 times as long without
     * i, and 5 to 10 times with it, where both begin with one scan of the
     * characters that may have another case (without coverage, PCRE2 10.50).
     *
     * That join is all the limit under i catches: letters asked of the
     * engine one at a time took 19 times as long for 8,000 as for 500, each
     * of them a scan. CaselessClassSetTest::test_a_wide_caseless_class_costs_about_one_scan()
     * is the one that sees those: 200 letters took 76 scans, for a limit of 8.
     */
    #[Test]
    #[DataProvider('provideFlagsOfWideClasses')]
    public function test_a_wide_class_is_judged_in_time_linear_in_its_members(string $flags, int $otherCase, float $limit): void
    {
        $pattern = static fn (int $count): string => '/^[0-9'.self::lettersThreeApart($count).']+$/'.$flags;
        $this->assertSame([1, $otherCase], [preg_match($pattern(8000), "\u{100}\u{103}"), preg_match($pattern(8000), "\u{101}")]);
        $this->assertSame(RedosProof::Proven, (new RedosAnalyzer())->analyze($pattern(8000))->proof);

        $judge = static function (int $count) use ($pattern): \Closure {
            $written = $pattern($count);

            return static function () use ($written): void {
                StaticCaches::clear();
                (new RedosAnalyzer())->analyze($written);
            };
        };
        $times = CpuClock::leastInTurn(['short' => $judge(500), 'long' => $judge(8000)]);

        $this->assertGreaterThan(0.0003, $times['short']);
        $this->assertLessThan($limit, $times['long'] / $times['short'], \sprintf('500 letters: %.1f ms; 8000 letters: %.1f ms.', 1000 * $times['short'], 1000 * $times['long']));
    }

    /**
     * @return iterable<string, array{flags: string, otherCase: int, limit: float}>
     */
    public static function provideFlagsOfWideClasses(): iterable
    {
        yield 'case-sensitive' => ['flags' => 'u', 'otherCase' => 0, 'limit' => 64.0];
        yield 'caseless' => ['flags' => 'iu', 'otherCase' => 1, 'limit' => 28.0];
    }

    #[Test]
    public function test_confirmed_replay_has_a_total_work_cap(): void
    {
        $pattern = '/(?:(?!a)'.str_repeat('a', 200).'|'.str_repeat('(?:a(?:b|))', 200).')+$/';
        // The engine compiles it: preg_match on '' returns 0.
        $this->assertSame(0, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            $start = hrtime(true);
            $analysis = $analyzer->analyze($pattern, new \PHPRegex\Redos\RedosOptions(\PHPRegex\Redos\RedosMode::Confirmed, \PHPRegex\Redos\RedosSeverity::Low));
            $result = ['replayed' => $analysis->replayed, 'seconds' => (hrtime(true) - $start) / 1e9];
            PHP_WRAP, $pattern, 15.0);

        $this->assertArrayHasKey('seconds', $result, 'the confirmed analysis did not return within 15 s');
        $seconds = $result['seconds'];
        $this->assertIsFloat($seconds);
        $this->assertLessThan(10.0, $seconds);
    }

    /**
     * B4: each lookaround sub-search's automaton is charged to the budget
     * and released once finished. Before the fix: the 120x pattern ends
     * "safe (proven)" after a peak growth of 136.6 MB, the 300x one
     * budget_exceeded after 129.8 MB (uncatchable at the default 128M
     * memory_limit).
     */
    #[Test]
    #[DataProvider('provideLookaroundChains')]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_lookaround_sub_searches_stay_within_the_memory_bound(string $pattern): void
    {
        // The engine compiles it: preg_match on '' returns 0.
        $this->assertSame(0, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $analysis = $analyzer->analyze($pattern);
            $result = ['proof' => $analysis->proof->value, 'memory' => memory_get_peak_usage() - $before];
            PHP_WRAP, $pattern, 30.0);

        $memory = $result['memory'] ?? null;
        $this->assertIsInt($memory, 'the analysis did not end within 30 s');
        $this->assertLessThan(self::MEMORY_BOUND_BYTES, $memory, \sprintf('peak memory grew by %.1f MB', $memory / 1048576));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaroundChains(): iterable
    {
        yield '120 lookaheads each before a letter' => ['pattern' => '/'.str_repeat('(?=\pL+\b)\pL', 120).'/u'];
        yield '300 lookaheads in a row' => ['pattern' => '/'.str_repeat('(?=\pL+\b)', 300).'/u'];
    }

    /**
     * B5: one total-work budget shared by every replay candidate and pump.
     * Before the fix the confirmed analysis took 17.4 s, 17.5 s, and more
     * than 120 s for the third row.
     */
    #[Test]
    #[DataProvider('provideCostlyReplays')]
    public function test_confirmed_replay_work_is_shared_by_every_candidate(string $pattern): void
    {
        // The engine compiles it: preg_match on '' returns 0.
        $this->assertSame(0, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            $start = hrtime(true);
            $analysis = $analyzer->analyze($pattern, new \PHPRegex\Redos\RedosOptions(\PHPRegex\Redos\RedosMode::Confirmed, \PHPRegex\Redos\RedosSeverity::Low));
            $result = ['replayed' => $analysis->replayed, 'seconds' => (hrtime(true) - $start) / 1e9];
            PHP_WRAP, $pattern, 12.0);

        $this->assertArrayHasKey('seconds', $result, 'the confirmed analysis did not return within 12 s');
        $seconds = $result['seconds'];
        $this->assertIsFloat($seconds);
        $this->assertLessThan(8.0, $seconds);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideCostlyReplays(): iterable
    {
        yield 'bounded ambiguous alternation of one character' => ['pattern' => '/(?:a|a){1,15}$/'];
        yield 'bounded overlapping classes before a literal' => ['pattern' => '/(?:\w|\d){1,15}!$/'];
        yield 'bounded ambiguous alternation of long literals' => ['pattern' => '/(?:'.str_repeat('a', 30).'|'.str_repeat('a', 30).'){1,15}$/'];
    }

    /**
     * The questions the analysis asks of the engine take a bounded work
     * together: PCRE2 counts its match limit afresh at each start of a
     * search, and a possessive repeat reads a whole run in one step, so no
     * match limit alone bounds a run on a long subject.
     *
     * @param value-of<PcreGateLimits::KNOWN_RELEASES>|null $release the release of PCRE2 the pattern compiles from
     */
    #[Test]
    #[DataProvider('provideCostlyQuestions')]
    public function test_questions_asked_of_the_engine_share_a_bounded_work(string $pattern, ?string $release = null): void
    {
        if (null !== $release) {
            $this->requiresPcre2($release, 'a lookbehind of several lengths');
        }

        // The engine compiles it: preg_match on '' returns 0 or 1.
        $this->assertIsInt(preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            $start = \PHPRegex\Tests\Support\CpuClock::nanoseconds();
            $analysis = $analyzer->analyze($pattern);
            $result = ['proof' => $analysis->proof->value, 'seconds' => (\PHPRegex\Tests\Support\CpuClock::nanoseconds() - $start) / 1e9];
            PHP_WRAP, $pattern, 10.0);

        $this->assertArrayHasKey('seconds', $result, 'the analysis did not return within 10 s');
        $seconds = $result['seconds'];
        $this->assertIsFloat($seconds);
        $this->assertLessThan(3.0, $seconds);
    }

    /**
     * @return iterable<string, array{pattern: string, release?: value-of<PcreGateLimits::KNOWN_RELEASES>}>
     */
    public static function provideCostlyQuestions(): iterable
    {
        yield 'a possessive run beside a bound of nine characters' => ['pattern' => '/^(?!.{9})\w+\w*$|\w++;/'];
        yield 'a possessive run beside a bound of five digits' => ['pattern' => '/^(?!\d{5})\d+\d*;|\d*+x/'];
        yield 'a possessive run beside two runs that may be empty' => ['pattern' => '/^(?!.{9})\w*\w*$|\w++;/'];
        yield 'a possessive run beside a repeated run' => ['pattern' => '/^(?!\d{4})(?:\d+)+$|\d++,/'];
        yield 'a possessive run beside an attempt that starts nowhere' => ['pattern' => '/a*+b|(?<=x)\G(?:a|a)+b/'];
        yield 'a possessive run after a reference' => ['pattern' => '/(["\']).*?\1.*+;/'];
        yield 'a possessive run after a lazy one' => ['pattern' => '/a.*?a.*+b/'];
        yield 'two loops of two hundred copies' => ['pattern' => '/([ab])\1(?:'.str_repeat('(?:a|b)', 200).')*(?:ab'.str_repeat('(?:a|b)', 20).')*y/'];
        // Each lookahead reads the whole text in one step, and PCRE2 makes
        // the attempt on five million bytes: "\X" takes 13 ms there.
        yield 'four hundred and eighty lookaheads that read the text' => ['pattern' => '/'.str_repeat('(?=\X*)', 480).'(?:a|[^;])+;/'];
        yield 'six hundred lookaheads that read a run' => ['pattern' => '/'.str_repeat('(?=[^;]*)', 600).'(?:a|[^;])+;/'];
        yield 'two hundred and forty references in either case' => ['pattern' => '/(?=([^;]*))'.str_repeat('(?=\1)', 240).'(?:a|[^;])+;/i'];
        yield 'two hundred and forty script runs' => ['pattern' => '/'.str_repeat('(?=(*sr:[^;]*+))', 240).'(?:a|[^;])+;/'];
        // "\X" goes back over every regional indicator before a pair of them.
        yield 'regional indicators' => ['pattern' => '/^(?=\X*+)(?:[\x{1F1E6}-\x{1F1FF}]|[^;])+;/u'];
        yield 'regional indicators, from any start' => ['pattern' => '/(?=\X*+)(?:[\x{1F1E6}-\x{1F1FF}]|[^;])+;/u'];
        yield 'regional indicators, by a verb' => ['pattern' => '/(*UTF)^(?=\X*+)(?:[\x{1F1E6}-\x{1F1FF}]|[^;])+;/'];
        yield 'regional indicators, a few hundred at each character' => ['pattern' => '/^(?:(?=\X{300}|)[\x{1F1E6}-\x{1F1FF}]|[^;])+;/u'];
        // The JIT reads the characters behind from each of them in one step.
        yield 'a lookbehind of two hundred and fifty lengths in the loop' => ['pattern' => '/^(?:a|a)+(?:(?<=[^b]{1,250}c)x|)b/u', 'release' => '10.43'];
    }

    /**
     * What the search for a pair of loops that read one text holds is given
     * back once the pair is found.
     */
    #[Test]
    #[DataProvider('provideManyLoops')]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_loops_that_read_one_text_stay_within_the_memory_bound(string $pattern): void
    {
        // The engine compiles it: preg_match on '' returns 0.
        $this->assertSame(0, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $analysis = $analyzer->analyze($pattern);
            $result = ['proof' => $analysis->proof->value, 'memory' => memory_get_peak_usage() - $before];
            PHP_WRAP, $pattern, 30.0);

        $memory = $result['memory'] ?? null;
        $this->assertIsInt($memory, 'the analysis did not end within 30 s');
        $this->assertLessThan(self::MEMORY_BOUND_BYTES, $memory, \sprintf('peak memory grew by %.1f MB', $memory / 1048576));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideManyLoops(): iterable
    {
        yield 'twenty loops before two references' => ['pattern' => '/^([a-h])([a-d])'.str_repeat('\w+[a-z]*', 10).'\1\2/'];
        yield 'sixty loops in a row' => ['pattern' => '/^'.str_repeat('[a-z]+=?', 60).'!/'];
    }

    /**
     * Each group reads one text, so what follows it is built once: nothing
     * is held for each group but the text it read. The tail of the pattern,
     * kept once for each group, took 330 MB.
     */
    #[Test]
    #[RequiresFunction('memory_reset_peak_usage')]
    public function test_groups_read_again_in_a_row_stay_within_the_memory_bound(): void
    {
        $pattern = '/'.str_repeat('(a)', 2_000);
        for ($number = 1; $number <= 2_000; $number++) {
            $pattern .= '\g{'.$number.'}';
        }
        $pattern .= '/';
        // The engine compiles it: preg_match on '' returns 0.
        $this->assertSame(0, preg_match($pattern, ''));

        $result = self::runIsolated(<<<'PHP_WRAP'
            $analyzer = new \PHPRegex\Redos\RedosAnalyzer();
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $analysis = $analyzer->analyze($pattern);
            $result = ['proof' => $analysis->proof->value, 'memory' => memory_get_peak_usage() - $before];
            PHP_WRAP, $pattern, 30.0);

        $memory = $result['memory'] ?? null;
        $this->assertIsInt($memory, 'the analysis did not end within 30 s');
        $this->assertLessThan(self::MEMORY_BOUND_BYTES, $memory, \sprintf('peak memory grew by %.1f MB', $memory / 1048576));
    }

    /**
     * The groups a child holds are found by where they start, not among
     * every reference of the pattern: sixteen times as many are read in
     * sixteen times as long, not in 256. The reader is built for each
     * reading, for it keeps the texts it read.
     */
    #[Test]
    public function test_the_groups_read_again_after_each_child_are_found_in_linear_time(): void
    {
        $rows = [];
        foreach ([125, 2_000] as $groups) {
            $pattern = '/'.str_repeat('(a)', $groups);
            for ($number = 1; $number <= $groups; $number++) {
                $pattern .= '\g{'.$number.'}';
            }
            $pattern .= '/';
            $this->assertSame(1, preg_match($pattern, str_repeat('a', 2 * $groups)), 'Oracle: each reference reads its group again.');

            $ast = Regex::create()->parse($pattern);
            $children = array_values([...$ast->pattern->getChildren()]);
            $references = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof BackrefNode));
            $build = static fn (): GroupReader => new GroupReader($ast->pattern, new AtomReader($ast, new Budget(\PHP_INT_MAX, 1), []), $references, []);
            $reader = $build();
            $this->assertSame([1], $reader->readAfter($children, 0));
            $this->assertSame([$groups], $reader->readAfter($children, $groups - 1));
            $this->assertSame([], $reader->readAfter($children, $groups));
            $this->assertSame([], $reader->readAfter([$children[0], $children[1]], 0), 'the reference stands after the last child');

            $rows[$groups] = static function () use ($build, $children): void {
                $reader = $build();
                foreach ($children as $index => $child) {
                    $reader->readAfter($children, $index);
                    $reader->texts($child, 0);
                }
            };
        }

        $seconds = CpuClock::leastInTurn($rows);
        $this->assertLessThan(64 * $seconds[125], $seconds[2_000], \sprintf('%.2f then %.2f ms.', 1e3 * $seconds[125], 1e3 * $seconds[2_000]));
    }

    /**
     * The text of a group a reference reads again is read once from its
     * start to its end, however long it is: one sixteen times as long in
     * sixteen times as long, not in 256. The reader is built for each
     * reading, for it keeps the texts it read.
     */
    #[Test]
    public function test_the_text_of_a_long_group_is_read_in_linear_time(): void
    {
        $readers = [];
        foreach ([2_000, 32_000] as $length) {
            $pattern = '/('.str_repeat('[a]', $length).')\1/';
            $this->assertSame(1, preg_match($pattern, str_repeat('a', 2 * $length)), 'Oracle: the reference reads the group again.');

            $ast = Regex::create()->parse($pattern);
            $references = [];
            foreach ($ast->pattern->getChildren() as $child) {
                if ($child instanceof BackrefNode) {
                    $references[] = $child;
                }
            }
            $this->assertCount(1, $references);
            $read = static fn (): ?array => (new GroupReader($ast->pattern, new AtomReader($ast, new Budget(\PHP_INT_MAX, 1), []), $references, []))->texts($ast->pattern->getChildren()[0], 0);
            $texts = $read();
            $this->assertNotNull($texts);
            $this->assertCount(1, $texts);
            [$characters, $groups] = $texts[0];
            $this->assertCount($length, $characters);
            $this->assertCount($length, $groups[1] ?? []);

            $readers[$length] = static function () use ($read): void {
                $read();
            };
        }

        $seconds = CpuClock::leastInTurn($readers);
        $this->assertLessThan(64 * $seconds[2_000], $seconds[32_000], \sprintf('%.2f then %.2f ms.', 1e3 * $seconds[2_000], 1e3 * $seconds[32_000]));
    }

    /**
     * Runs the snippet in a fresh PHP process with $pattern defined, and
     * returns the $result array it builds; an empty array when the process
     * was killed at the deadline or printed nothing usable.
     *
     * @return array<string, mixed>
     */
    private static function runIsolated(string $snippet, string $pattern, float $killAfterSeconds): array
    {
        $code = 'require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).';'
            .'$pattern = '.var_export($pattern, true).';'
            .$snippet
            .'echo json_encode($result, JSON_THROW_ON_ERROR);';

        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'memory_limit=-1', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = hrtime(true) + (int) ($killAfterSeconds * 1e9);
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            if (!proc_get_status($process)['running']) {
                break;
            }
            if (hrtime(true) > $deadline) {
                proc_terminate($process, 9);

                break;
            }
            usleep(20_000);
        }
        $output .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $decoded = json_decode($output, true);
        if (!\is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * Characters three code points apart from U+0100 on, the surrogates
     * left out.
     */
    private static function lettersThreeApart(int $count): string
    {
        $letters = '';
        for ($index = 0; $index < $count; $index++) {
            $codePoint = 0x100 + 3 * $index;
            $letters .= mb_chr($codePoint < 0xD800 ? $codePoint : $codePoint + 0x800, 'UTF-8');
        }

        return $letters;
    }
}
