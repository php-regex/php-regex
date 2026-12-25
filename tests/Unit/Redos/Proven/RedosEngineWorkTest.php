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

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the analysis asks of the engine takes a bounded time and a bounded
 * memory whatever the pattern holds: a step of PCRE2 copies every capturing
 * group, passes the items that read nothing without counting them, and
 * looks for a character among those of a class, and a call reads the whole
 * pattern before it runs it. A match limit bounds none of these.
 */
final class RedosEngineWorkTest extends TestCase
{
    use PcreGates;

    /**
     * The twelve runs the analysis makes of the first alternative each
     * take up to a million steps: "(?:|){0,20}" may be left in as many
     * ways, and "!" follows none of them. Those of the rows after the
     * references to an empty group take as many on each witness of an
     * exponential loop.
     */
    #[Test]
    #[DataProvider('provideCostlySteps')]
    public function test_the_analysis_stays_within_its_time_whatever_a_step_of_the_engine_costs(string $before, string $walked, string $after, int $times, string $subject): void
    {
        $steps = [];
        foreach ([1, $times] as $count) {
            $pattern = '/(*NO_JIT)(*NO_START_OPT)(*LIMIT_MATCH=50000)'.$before.str_repeat($walked, $count).$after;
            $this->assertFalse(@preg_match($pattern, $subject), 'Oracle: as many steps are taken, up to the limit set.');
            $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            $steps[] = static function () use ($pattern, $subject): void {
                @preg_match($pattern, $subject);
            };
        }

        [$short, $long] = CpuClock::leastInTurn($steps);
        $this->assertGreaterThan(4 * $short, $long, 'Oracle: and each lasts longer.');

        $pattern = '/'.$before.str_repeat($walked, $times).$after;
        $seconds = CpuClock::time(static function () use ($pattern): void {
            (new RedosAnalyzer())->analyze($pattern);
        });

        $this->assertLessThan(self::seconds(), $seconds, \sprintf('%.2f s.', $seconds));
    }

    /**
     * @return iterable<string, array{before: string, walked: string, after: string, times: int, subject: string}>
     */
    public static function provideCostlySteps(): iterable
    {
        yield 'captures' => ['before' => '(?:(?!a)(?:|){0,20}|\sa+[ab]{0,20})!', 'walked' => '()', 'after' => '/i', 'times' => 4_000, 'subject' => '#'];
        yield 'groups that read nothing' => ['before' => '(?:(?!a)(?:|){0,20}', 'walked' => '(?:)', 'after' => '|\sa+[ab]{0,20})!/i', 'times' => 250, 'subject' => '#'];
        yield 'groups in one another' => ['before' => '(?:(?!a)(?:|){0,20}(?:', 'walked' => '(?:(?:(?:))(?:(?:)))', 'after' => ')|\sa+[ab]{0,20})!/i', 'times' => 50, 'subject' => '#'];
        yield 'boundaries' => ['before' => '(?:(?!a)(?:|){0,20}', 'walked' => '\B', 'after' => '|\sa+[ab]{0,20})!/i', 'times' => 500, 'subject' => '#'];
        yield 'references to an empty group' => ['before' => '()(?:(?!a)(?:|){0,20}', 'walked' => '\1', 'after' => '|\sa+[ab]{0,20})!/i', 'times' => 250, 'subject' => '#'];
        yield 'members of a class' => ['before' => '^(?:\x{4E00}|[', 'walked' => '\p{Co}\p{Cs}', 'after' => '\x{4E00}])*c/u', 'times' => 2_000, 'subject' => str_repeat("\u{4E00}", 30)];
        yield 'POSIX classes of a class' => ['before' => '^(?:\x{4E00}|[', 'walked' => '[:upper:]', 'after' => '\x{4E00}])*c/u', 'times' => 6_000, 'subject' => str_repeat("\u{4E00}", 30)];
        yield 'members of a class that may read nothing' => ['before' => '^(?=.{0,1800}$)(?:[', 'walked' => '\pZ', 'after' => '\p{L}]*+c|a)*(?:[\p{L}]*+c|a)*!/u', 'times' => 2_000, 'subject' => str_repeat('a', 400)];
        yield 'references to a name many groups bear' => ['before' => '(?J)^(?:a|a)*', 'walked' => '\k<n>?\k{n}?\k\'n\'?\g{n}?(?P=n)?', 'after' => '!|'.str_repeat('(?<n>z)', 200).'/', 'times' => 40, 'subject' => str_repeat('a', 30)];
        yield 'references to a name of a branch reset' => ['before' => '(?J)^(?:a|a)*', 'walked' => '\k<n>?\k{n}?\k\'n\'?\g{n}?(?P=n)?', 'after' => '!|(?|'.str_repeat('(?<n>z)', 200).'|(?<n>z))/', 'times' => 40, 'subject' => str_repeat('a', 30)];
        yield 'conditions on a name many groups bear' => ['before' => '(?J)^(?:a|a)*'.str_repeat('(?(<n>)b|', 200).'b'.str_repeat(')', 200).'!|', 'walked' => '(?<n>z)', 'after' => '/', 'times' => 300, 'subject' => str_repeat('a', 30)];
    }

    /**
     * PCRE2 looks a character below U+0100 up in a table, whatever the class
     * writes: one of sixty accented letters lasts as long as "[a-z]", and
     * takes no proof from the pattern.
     */
    #[Test]
    #[DataProvider('provideClassesReadInATable')]
    public function test_a_class_read_in_a_table_takes_no_proof(string $pattern, RedosComplexity $complexity, ?int $degree): void
    {
        $letters = str_contains($pattern, '\x{') ? '\x{E9}\x{C8}' : '\xE9\xC8';
        $flags = substr($pattern, (int) strrpos($pattern, '/') + 1);
        [$short, $long] = CpuClock::leastInTurn(array_map(static function (int $times) use ($letters, $flags): \Closure {
            $step = '/(*NO_JIT)(*NO_START_OPT)^(?:['.str_repeat($letters, $times).']!|a)*b/'.$flags;

            return static function () use ($step): void {
                preg_match($step, str_repeat('a', 40_000));
            };
        }, [1, 500]));
        $this->assertSame([0, \PREG_NO_ERROR], [preg_match('/(*NO_JIT)(*NO_START_OPT)^(?:['.str_repeat($letters, 500).']!|a)*b/'.$flags, str_repeat('a', 40_000)), preg_last_error()], 'Oracle: the steps timed are all taken.');
        $this->assertLessThan(4 * $short, $long, 'Oracle: a class of a thousand letters lasts no longer than one of two, where a thousand properties take twenty times as long.');
        if (null === $degree) {
            $this->assertTrue(PcreAttemptSteps::isExponential($pattern, '', 'A', '!'), 'Oracle: '.$pattern);
        } else {
            $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($pattern, '', 'A', '!,', 20), 0.7, 'Oracle: '.$pattern);
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, $complexity, $degree], [$analysis->proof, $analysis->complexity, $analysis->degree], $analysis->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, complexity: RedosComplexity, degree: int|null}>
     */
    public static function provideClassesReadInATable(): iterable
    {
        // The letters of the French names, as bytes without u.
        $bytes = '[a-zA-Z'.implode('', array_map(static fn (int $byte): string => \sprintf('\xC3\x%X', $byte), [...range(0x80, 0x96), ...range(0x98, 0xB6), ...range(0xB8, 0xBF)])).']';
        $characters = '[a-zA-Z'.implode('', array_map(static fn (int $byte): string => \sprintf('\x{%X}', $byte), [...range(0xC0, 0xD6), ...range(0xD8, 0xF6), ...range(0xF8, 0xFE)])).']';
        foreach (['bytes' => [$bytes, ''], 'characters under u' => [$characters, 'u']] as $how => [$letters, $u]) {
            foreach (['' => '', ', either case' => 'i'] as $case => $i) {
                yield 'a name, '.$how.$case => ['pattern' => '/^(?:'.$letters.'+[ \'-]?'.$letters.'*)+$/'.$i.$u, 'complexity' => RedosComplexity::Exponential, 'degree' => null];
                yield 'four parts of a name, '.$how.$case => ['pattern' => '/^'.$letters.'*\s?'.$letters.'*\s?'.$letters.'*\s?'.$letters.'*,$/'.$i.$u, 'complexity' => RedosComplexity::Polynomial, 'degree' => 4];
                yield 'five parts of a name, '.$how.$case => ['pattern' => '/^'.$letters."*'?".$letters.'*-?'.$letters.'* ?'.$letters.'* ?'.$letters.'*,$/'.$i.$u, 'complexity' => RedosComplexity::Polynomial, 'degree' => 5];
            }
        }
    }

    /**
     * An attempt keeps a frame for each choice it may come back to, each
     * with a copy of the captures: 250 of them took 127 MB, and ended the
     * process at the memory_limit PHP sets by default.
     */
    #[Test]
    #[DataProvider('provideDeepAttempts')]
    public function test_the_analysis_stays_within_its_memory_whatever_a_frame_of_the_engine_holds(string $pattern, RedosMode $mode): void
    {
        $this->requiresPhp('8.2', 'The peak memory of an analysis', 'has no memory_reset_peak_usage()');
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($pattern, 1), str_repeat('a', 200)), 'Oracle: the engine compiles it, and the attempt fails.');

        $analyzer = new RedosAnalyzer();
        $analyzer->analyze('/^a*a*b/', new RedosOptions($mode, RedosSeverity::Low));
        PeakMemory::reset();
        $before = memory_get_usage();
        $analyzer->analyze($pattern, new RedosOptions($mode, RedosSeverity::Low));

        $this->assertLessThan(48 << 20, memory_get_peak_usage() - $before);
    }

    /**
     * @return iterable<string, array{pattern: string, mode: RedosMode}>
     */
    public static function provideDeepAttempts(): iterable
    {
        $nested = '/^(?:(?:(?:(?:(?:(?:(?:(?:a|b)|d)|e)|f)|g)|h)|i)|j)*a*c';
        foreach (['on its model' => RedosMode::Theoretical, 'replayed' => RedosMode::Confirmed] as $how => $mode) {
            yield '250 captures, '.$how => ['pattern' => $nested.str_repeat('()', 250).'/', 'mode' => $mode];
            yield '4,000 captures, '.$how => ['pattern' => $nested.str_repeat('()', 4_000).'/', 'mode' => $mode];
        }
    }

    /**
     * An answer of the engine is kept by the text it was asked on: what is
     * kept of it is what the analysis reads, not its captures.
     */
    #[Test]
    public function test_the_answers_kept_hold_none_of_the_captures(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of an analysis', 'has no memory_reset_peak_usage()');
        $pattern = '/(?=(a|b)*'.str_repeat('()', 4_000).')(?:a|b)*(?:a|a)*c/';
        $this->assertSame(1, preg_match('/(*NO_JIT)'.substr($pattern, 1), 'aac', $matches), 'Oracle: the engine compiles it.');
        $this->assertCount(4_002, $matches, 'Oracle: and gives every capture.');
        unset($matches);

        PeakMemory::reset();
        $before = memory_get_usage();
        (new RedosAnalyzer())->analyze($pattern);

        $this->assertLessThan(48 << 20, memory_get_peak_usage() - $before);
    }

    /**
     * Each call splits the pattern, and a new one has it compiled: a comment
     * of 90,000 bytes is read as many times as the engine is asked.
     */
    #[Test]
    #[DataProvider('provideLongPatterns')]
    public function test_the_analysis_stays_within_its_time_however_long_the_pattern_is(string $pattern): void
    {
        $this->assertSame(0, preg_match($pattern, ''), 'Oracle: the engine compiles it.');

        $seconds = CpuClock::time(static function () use ($pattern): void {
            (new RedosAnalyzer())->analyze($pattern);
        });

        $this->assertLessThan(self::seconds(), $seconds, \sprintf('%.2f s.', $seconds));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLongPatterns(): iterable
    {
        $comment = '(?#'.str_repeat('z', 90_000).')';
        yield 'attempts asked about a lookaround' => ['pattern' => '/(?>|\p{L}|(?:[^b\n]{0,20}\B^))+\w{2,}!'.$comment.'/u'];
        yield 'the steps of a text counted' => ['pattern' => '/^b(?:(?!a)a|(?!a)a)*a{6,}a{6,}a{6,}a{6,}a{6,}a{6,}c'.$comment.'/'];
    }

    /**
     * Where a bound stops the engine, what it would have said is not known:
     * the same pattern without its captures is proven, and with them it is
     * proven too, or left to the heuristics, never said safe.
     */
    #[Test]
    #[DataProvider('provideCaptureCounts')]
    public function test_a_bound_reached_is_no_verdict(int $captures): void
    {
        $pattern = '/^(?:(?:(?:(?:(?:(?:(?:(?:a|b)|d)|e)|f)|g)|h)|i)|j)*a*c'.str_repeat('()', $captures).'/';
        $degree = PcreAttemptSteps::degree($pattern, '', 'a', '!c');
        $this->assertEqualsWithDelta(2.0, $degree, 0.3, 'Oracle: twice the text takes four times as many steps.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertFalse($analysis->isProvenSafe(), $analysis->headline());
        $this->assertNotSame(RedosComplexity::Linear, RedosProof::Proven === $analysis->proof ? $analysis->complexity : null, $analysis->headline());
    }

    /**
     * A step is charged for the run it may read at once, which takes no
     * proof from a pattern PHP gives up on: a repeat of a few characters
     * reads no more than those, and a cost shown to grow past every
     * character the pattern counts is not asked for a million steps where so
     * many would last too long.
     */
    #[Test]
    #[DataProvider('provideAttacksBesideARunReadAtOnce')]
    public function test_a_run_read_at_once_takes_no_proof_from_an_attack(string $pattern, string $prefix, string $pump, string $suffix): void
    {
        $this->assertFalse(@preg_match(PcreInterpreter::pattern($pattern), $prefix.str_repeat($pump, 64).$suffix));
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: PHP gives up on 64 pumps.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $analysis->headline());
        $this->assertSame(0, $analysis->witness?->minRepetitions, 'The witness costs from its first repetitions.');
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, pump: string, suffix: string}>
     */
    public static function provideAttacksBesideARunReadAtOnce(): iterable
    {
        yield 'a possessive loop after it' => ['pattern' => '/^(?:a+ab|[^b\n][^b\n]{2,})+.?+\s[a-cx]*+!/u', 'prefix' => '', 'pump' => 'aabaaa', 'suffix' => '!!'];
        yield 'a possessive repeat of three at most' => ['pattern' => '/^a*[^a]\s{2}(?:[ab][ab]|[^a]+)?(?:.{1,3}+|(?>\Z^$)+\s{0,20}|\w+[^b\n]{2,})+!/s', 'prefix' => '!  ', 'pump' => '000000', 'suffix' => ''];
        yield 'an atomic run inside it' => ['pattern' => '/^[^a](?:(?>\d{2,})aa+|[^b\n](?:[ab])){2,}[ab]+!/s', 'prefix' => '!!a', 'pump' => '00aaaa', 'suffix' => ''];
        yield 'two characters of three repeated, once possessive' => ['pattern' => '/^((?:[^b\n]a*?|\Z[\s\S]{2}\b)(c\p{L}{2,}+[^a]|$){2,})+a\w!/u', 'prefix' => '', 'pump' => '0cAA0cAA0ccAA0cAA0', 'suffix' => '!!'];
        yield 'a match that ends on it' => ['pattern' => '/^a++(?:[^b\n]?x[^a]{2,}|(?:ab.)+\d++|(c+x{2}+|\Ba*|$[^a]*+$))+a+?/U', 'prefix' => 'aax0', 'pump' => 'xxx', 'suffix' => ''];
    }

    /**
     * @return iterable<string, array{captures: int}>
     */
    public static function provideCaptureCounts(): iterable
    {
        yield 'no capture' => ['captures' => 0];
        yield '30 captures' => ['captures' => 30];
        yield '250 captures' => ['captures' => 250];
    }

    /**
     * The seconds of CPU one analysis may take: a shared runner is slower,
     * and counts the lines covered.
     */
    private static function seconds(): float
    {
        return false !== getenv('CI') && '' !== getenv('CI') ? 8.0 : 3.0;
    }
}
