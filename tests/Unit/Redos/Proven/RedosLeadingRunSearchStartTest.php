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

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 ties a search to its start when every alternative opens with a
 * repeat of its any-character item: it compiles the pattern anchored, and
 * the interpreter and the JIT make one attempt. The dot under s is that
 * item on every release, "\p{Any}" from 10.33, a class of every character
 * from 10.45. Before, PCRE2 reads such a run one character at a time and
 * tries the search at every start: the interpreter pays the rest of the
 * subject at each, where the JIT, which skips the starts the run it read
 * rules out, stays linear. The interpreter decides.
 *
 * A class holding a Unicode property is never that item without u, even
 * where its bytes cover every one, nor is one holding "\d", "\s", "\w" or a
 * POSIX class other than "[:ascii:]" and "[:blank:]" under "(*UCP)", which
 * reads them as properties, nor a property alone other than "\p{Any}", nor
 * under u a negated class other than that of "\P{Any}" alone, nor under u
 * and i a class whose ranges leave out a character that no other case of
 * theirs fills, though a property beside them matches it (U+4E00, which
 * has no other case, beside "\p{L}"): PCRE2 reads them one character at a
 * time on every release, and moves no possessive repeat of them in one step
 * either. The other case of a character the ranges hold fills the gap:
 * ranges that leave out U+0100 and hold U+0101 are that item under i.
 *
 * Engine, the interpreter, the search on "x!" repeated 1,000 then 4,000
 * times: /[\s\S]*x!\d/ takes 36 then 575 ms on PCRE2 10.44 (PHP 8.4
 * image), as on 10.33 to 10.42, and 0.024 then 0.094 ms on 10.46 and 10.49
 * (PHP 8.4.28); /\p{Any}*x!\d/ 16 then 266 ms on 10.32 (PHP 7.3), 0.015
 * then 0.061 ms from 10.33 (PHP 7.4.5); /(*UCP)[\s\S]*x!\d/ 39 then 630 ms
 * on 10.49. The JIT takes 0.005 then 0.018 ms on each.
 */
final class RedosLeadingRunSearchStartTest extends TestCase
{
    /**
     * The search the target ties to its start is linear, one an earlier
     * release tries at every start quadratic: its search cost is reported
     * for those targets. The oracle asks for sixty-four times as long on
     * sixteen times the subject, where a linear search takes sixteen times
     * as long and a quadratic one 256; it reads a longer subject where the
     * run is anchored, whose search takes a fifth of a millisecond on 8,000
     * "x!". A possessive run the engine moves in one step leaves that search
     * a fraction of a microsecond on any subject, read over a thousand
     * searches in a row.
     */
    #[Test]
    #[DataProvider('provideRunsAnchoredFromARelease')]
    public function test_a_leading_run_of_any_character_ties_the_search_to_its_start_from_the_release_that_compiles_it_so(string $pattern, ?PcreFeature $from): void
    {
        $anchored = null === $from || PcreTarget::runtime()->supports($from);
        [$short, $long] = $anchored ? self::searchSeconds($pattern, 8000, 0.001) : self::searchSeconds($pattern, 125);
        $this->assertSame(!$anchored, $long >= 64 * $short, \sprintf('Oracle: the search of %s on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(!$anchored, $analysis->hasQuadraticSearch(), $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($anchored, $analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');

        $since = $from?->release() ?? '10.32';
        foreach (['10.32', '10.33', '10.44', '10.45'] as $pcre) {
            $analysis = Regex::create(['cache' => null, 'pcre_version' => $pcre])->redos($pattern);
            $this->assertSame(version_compare($pcre, $since, '<'), $analysis->hasQuadraticSearch(), self::describe($pattern, $pcre, $analysis));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, from: PcreFeature|null}>
     */
    public static function provideRunsAnchoredFromARelease(): iterable
    {
        yield 'the dot under s' => ['pattern' => '/.*x!\d/s', 'from' => null];
        yield 'the lazy dot under s' => ['pattern' => '/.*?x!\d/s', 'from' => null];
        yield 'the dot under s and u' => ['pattern' => '/.*x!\d/su', 'from' => null];
        yield 'the dot under an inline s' => ['pattern' => '/(?s).*x!\d/', 'from' => null];
        yield '\p{Any}' => ['pattern' => '/\p{Any}*x!\d/', 'from' => PcreFeature::AnyPropertyMatchesAnyCharacter];
        yield '\p{Any} under u' => ['pattern' => '/\p{Any}*x!\d/u', 'from' => PcreFeature::AnyPropertyMatchesAnyCharacter];
        yield 'the lazy \p{Any}' => ['pattern' => '/\p{Any}*?x!\d/', 'from' => PcreFeature::AnyPropertyMatchesAnyCharacter];
        yield '\P{^Any}' => ['pattern' => '/\P{^Any}*x!\d/', 'from' => PcreFeature::AnyPropertyMatchesAnyCharacter];
        yield '[\s\S]' => ['pattern' => '/[\s\S]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'the lazy [\s\S]' => ['pattern' => '/[\s\S]*?x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'the possessive [\s\S]' => ['pattern' => '/[\s\S]*+x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\s\S] under i' => ['pattern' => '/[\s\S]*x!\d/i', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\s\S] in a capture' => ['pattern' => '/([\s\S]*)x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a class of every byte' => ['pattern' => '/[\x00-\xff]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\w\W]' => ['pattern' => '/[\w\W]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a class of POSIX classes' => ['pattern' => '/[[:alpha:][:^alpha:]]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\p{Any}] beside a letter' => ['pattern' => '/[\p{Any}a]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '\P{Any} beside every byte' => ['pattern' => '/[\P{Any}\x00-\xff]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\p{Any}] under u' => ['pattern' => '/[\p{Any}]*x!\d/u', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a class of every code point under u' => ['pattern' => '/[\x{0}-\x{10ffff}]*x!\d/u', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a class under iu whose gap the other cases fill' => ['pattern' => '/[\x{0}-\x{FF}\x{101}-\x{10FFFF}]*x!\d/iu', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\h\H] under u' => ['pattern' => '/[\h\H]*x!\d/u', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[^\P{Any}] under u' => ['pattern' => '/[^\P{Any}]*x!\d/u', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'a class of every byte under (*UCP)' => ['pattern' => '/(*UCP)[\x00-\xff]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield '[\h\H] under (*UCP)' => ['pattern' => '/(*UCP)[\h\H]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'ASCII and the rest under (*UCP)' => ['pattern' => '/(*UCP)[[:ascii:][:^ascii:]]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
        yield 'blanks and the rest under (*UCP)' => ['pattern' => '/(*UCP)[[:blank:][:^blank:]]*x!\d/', 'from' => PcreFeature::ClassesCompiledFromMergedRanges];
    }

    /**
     * A leading run PCRE2 reads one character at a time on every release
     * leaves every search unanchored and quadratic in the interpreter: its
     * search cost is reported for every target.
     */
    #[Test]
    #[DataProvider('provideRunsNeverAnchored')]
    public function test_a_leading_run_read_one_character_at_a_time_leaves_the_search_quadratic(string $pattern): void
    {
        [$short, $long] = self::searchSeconds($pattern, 64);
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: the search of %s is linear on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        $this->assertTrue($analysis->hasQuadraticSearch(), $pattern.' is "'.$analysis->headline().'".');
        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');

        foreach (['10.32', '10.44', '10.45', '10.49'] as $pcre) {
            $analysis = Regex::create(['cache' => null, 'pcre_version' => $pcre])->redos($pattern);
            $this->assertTrue($analysis->hasQuadraticSearch(), self::describe($pattern, $pcre, $analysis));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideRunsNeverAnchored(): iterable
    {
        yield '[\s\S] under u' => ['pattern' => '/[\s\S]*x!\d/u'];
        yield '[\s\S] under (*UCP)' => ['pattern' => '/(*UCP)[\s\S]*x!\d/'];
        yield '[\d\D] under (*UCP)' => ['pattern' => '/(*UCP)[\d\D]*x!\d/'];
        yield '[\w\W] under (*UCP) and i' => ['pattern' => '/(*UCP)[\w\W]*x!\d/i'];
        yield 'letters and the rest under (*UCP)' => ['pattern' => '/(*UCP)[[:alpha:][:^alpha:]]*x!\d/'];
        yield 'hexadecimal digits and the rest under (*UCP)' => ['pattern' => '/(*UCP)[[:xdigit:][:^xdigit:]]*x!\d/'];
        yield '[\s\S] beside every byte under (*UCP)' => ['pattern' => '/(*UCP)[\s\S\x00-\xff]*x!\d/'];
        yield 'a property and its negation' => ['pattern' => '/[\p{L}\P{L}]*x!\d/'];
        yield 'a property beside every byte' => ['pattern' => '/[\p{L}\x00-\xff]*x!\d/'];
        yield '\p{Any} beside a property and every byte' => ['pattern' => '/[\p{Any}\p{L}\x00-\xff]*x!\d/'];
        yield '\p{Any} beside [\s\S] under (*UCP)' => ['pattern' => '/(*UCP)[\p{Any}\s\S]*x!\d/'];
        yield 'a negated property' => ['pattern' => '/[^\p{Cs}]*x!\d/'];
        yield 'a negated property under u' => ['pattern' => '/[^\p{Cs}]*x!\d/u'];
        yield 'a negated property beside \P{Any} under u' => ['pattern' => '/[^\P{Any}\p{Cs}]*x!\d/u'];
        yield 'a class under iu whose gap only a property fills' => ['pattern' => '/[\x{0}-\x{4DFF}\x{4E01}-\x{10FFFF}\p{L}]*x!\d/iu'];
        yield 'a class under iu whose gap holds two cases it leaves out' => ['pattern' => '/[\x{0}-\x{FF}\x{102}-\x{10FFFF}\p{L}]*x!\d/iu'];
        yield 'a property alone' => ['pattern' => '/\P{Cs}*x!\d/'];
        yield 'a property alone under u' => ['pattern' => '/\P{Cs}*x!\d/u'];
        yield 'a property alone, negated inside its braces' => ['pattern' => '/\p{^Cs}*x!\d/'];
        yield 'a property alone under (*UCP)' => ['pattern' => '/(*UCP)\P{Cs}*x!\d/'];
    }

    /**
     * Nor does PCRE2 move a possessive repeat of such a run to the end of
     * the subject in one step: the loop before it gives back one character
     * at a time, and each costs the rest of the run again. The attempt is
     * quadratic, as /\A.+[^\n]*+x/ is: /\A.+\P{Cs}*+x/ takes 2.7 then 42 ms
     * on 2,000 then 8,000 "!" and "!x" in the interpreter of PCRE2 10.49, 2.4
     * then 38 ms with the JIT. A run quicker to read is read on a longer
     * subject, so that each attempt takes a fifth of a millisecond at least.
     */
    #[Test]
    #[DataProvider('provideRunsNeverMovedInOneStep')]
    public function test_a_possessive_run_read_one_character_at_a_time_keeps_the_loop_before_it_quadratic(string $pattern, int $words): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        [$short, $long] = self::secondsInTurn($interpreted, str_repeat('!', $words).'!x', str_repeat('!', 16 * $words).'!x');
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: %s is linear on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame(2, $analysis->degree, $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, words: int}>
     */
    public static function provideRunsNeverMovedInOneStep(): iterable
    {
        yield 'a property alone' => ['pattern' => '/\A.+\P{Cs}*+x/', 'words' => 500];
        yield 'a property and its negation' => ['pattern' => '/\A.+[\p{L}\P{L}]*+x/', 'words' => 250];
        yield 'a negated property under u' => ['pattern' => '/\A.+[^\p{Cs}]*+x/u', 'words' => 250];
        yield '[\s\S] under (*UCP)' => ['pattern' => '/(*UCP)\A.+[\s\S]*+x/', 'words' => 250];
    }

    /**
     * The search reads such a run one character at a time too, and the
     * replay counts it so: it writes the run's character in a group of its
     * own, which the step counter sees inside a possessive repeat, as it
     * does for any run PCRE2 does not move in one step. Each attempt at an
     * "a" reads the rest of the subject: 3.9 then 62 ms on 1,000 then 4,000
     * "a" and an "x" for /(*UCP)a[\s\S]*+x/ in the interpreter of PCRE2
     * 10.49, 0.011 then 0.046 ms with the JIT; 2.7 then 44 ms on 2,000 then
     * 8,000 for /a\P{Cs}*+x/, a run quicker to read, timed on a longer
     * subject for that.
     */
    #[Test]
    #[DataProvider('provideSearchesThroughARunReadOneCharacterAtATime')]
    public function test_the_replay_counts_a_possessive_run_read_one_character_at_a_time(string $pattern, int $words): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        [$short, $long] = self::secondsInTurn($interpreted, str_repeat('a', $words).'x', str_repeat('a', 16 * $words).'x');
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: the search of %s is linear on PCRE2 %s, %.3f then %.3f ms.', $pattern, \PCRE_VERSION, 1e3 * $short, 1e3 * $long));

        $cost = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame('a', $cost->run, $pattern);
        $this->assertTrue($cost->replayed, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, words: int}>
     */
    public static function provideSearchesThroughARunReadOneCharacterAtATime(): iterable
    {
        yield '[\s\S] under (*UCP)' => ['pattern' => '/(*UCP)a[\s\S]*+x/', 'words' => 250];
        yield 'a property alone' => ['pattern' => '/a\P{Cs}*+x/', 'words' => 500];
        yield 'a property and its negation' => ['pattern' => '/a[\p{L}\P{L}]*+x/', 'words' => 250];
    }

    /**
     * The CPU time of the search in the interpreter on "x!" repeated $words
     * times, then sixteen times as often.
     *
     * @return array{float, float}
     */
    private static function searchSeconds(string $pattern, int $words, float $atLeast = 0.0004): array
    {
        return self::secondsInTurn(PcreInterpreter::pattern($pattern), str_repeat('x!', $words), str_repeat('x!', 16 * $words), $atLeast);
    }

    /**
     * The CPU time of the search of $pattern on the short subject, then on
     * the long one, each the least of three readings timed in turn, each
     * reading as many searches in a row as last $atLeast seconds on the
     * short subject: four tenths of a millisecond where the search is to be
     * quadratic, whose long subject takes 256 times that. Neither search
     * finds a match, and neither stops on a limit before it has read the
     * subject.
     *
     * @return array{float, float}
     */
    private static function secondsInTurn(string $pattern, string $short, string $long, float $atLeast = 0.0004): array
    {
        self::assertSame([0, 0], [@preg_match($pattern, $short), @preg_match($pattern, $long)], 'Oracle: '.$pattern.': '.preg_last_error_msg());
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($pattern, $short): void {
                @preg_match($pattern, $short);
            },
            'long' => static function () use ($pattern, $long): void {
                @preg_match($pattern, $long);
            },
        ], $atLeast);

        return [$seconds['short'], $seconds['long']];
    }

    private static function describe(string $pattern, string $pcre, RedosAnalysis $analysis): string
    {
        return \sprintf('%s for PCRE2 %s is "%s".', $pattern, $pcre, $analysis->headline());
    }
}
