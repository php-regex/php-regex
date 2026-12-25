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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RedosRepair;
use PHPRegex\Optimizer\RedosRepairer;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.35 to 10.42 misses matches of a repeated character
 * that follows alternatives of two lengths, which a group around it, or an
 * item repeated no time before it, brings back: "/(?:19|1)(?:\d)+99/" finds
 * "1999" and "/(?:19|1)\d+99/" does not. For a target before 10.43 no
 * rewrite makes a pattern lose a match so.
 */
final class JitBefore1043Test extends TestCase
{
    use PcreGates;

    /**
     * PHP versions with a release that misses the matches: those they
     * bundle, then 10.35, which PHP 7.4 and 8.0 bundle.
     */
    private const BEFORE = [['8.0', '10.35'], ['8.1', '10.39'], ['8.2', '10.40'], ['8.3', '10.42']];

    /**
     * PHP versions with a release that finds them.
     */
    private const FROM = [['8.3', '10.43'], ['8.4', '10.44'], ['8.5', '10.50']];

    /**
     * @param string $rewrite what the optimizer writes for 10.43 and later
     * @param string $subject one the JIT of 10.35 to 10.42 tells the two apart on
     */
    #[Test]
    #[DataProvider('provideOptimizedPatterns')]
    public function test_a_rewrite_the_jit_before_10_43_loses_a_match_of_is_not_offered(string $pattern, string $rewrite, string $subject, OptimizerOptions $options): void
    {
        $this->assertTheJitBefore1043LosesAMatchOf($pattern, $rewrite, $subject);

        foreach (self::BEFORE as [$php, $release]) {
            $this->assertSame($pattern, self::optimized($pattern, $php, $release, $options), 'PCRE2 '.$release);
        }
        foreach (self::FROM as [$php, $release]) {
            $this->assertSame($rewrite, self::optimized($pattern, $php, $release, $options), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, options: OptimizerOptions}>
     */
    public static function provideOptimizedPatterns(): iterable
    {
        $default = new OptimizerOptions();
        $unproven = new OptimizerOptions(verifyWithAutomata: false);
        yield 'a group taken out' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a group taken out, unproven' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $unproven];
        yield 'a group repeated no time taken out' => ['pattern' => '/(b(?:x){0}|)b*b/', 'rewrite' => '/(b|)b*b/', 'subject' => 'b', 'options' => $default];
        yield 'a group repeated no time between' => ['pattern' => '/(?:19|1)(?:x){0}\d+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'alternatives written as a class' => ['pattern' => '/(?:19|1)(?:9|0)+99/', 'rewrite' => '/(?:19|1)[90]+99/', 'subject' => '1999', 'options' => $default];
        yield 'an alternative written twice' => ['pattern' => '/(?:19|1)(?:\d|\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a count of one taken out' => ['pattern' => '/(?:19|1)(?:(?:\d){1})+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a class written as a type' => ['pattern' => '/(?:19|1)(?:[0-9])+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a repeat made possessive' => ['pattern' => '/(?:b|b|^)(?:x)*b/', 'rewrite' => '/(?:b|^)x*+b/', 'subject' => 'b', 'options' => new OptimizerOptions(possessive: true)];
        yield 'alternatives factorized' => ['pattern' => '/(b(?:x){0}|)b*b/', 'rewrite' => '/(b|)b*b/', 'subject' => 'b', 'options' => new OptimizerOptions(factorize: true)];
        yield 'groups nested four deep, not five' => ['pattern' => '/(?:19|1)(((((?:9)))))\d+99/', 'rewrite' => '/(?:19|1)((((9))))\d+99/', 'subject' => '19999', 'options' => $default];
        yield 'an atomic group left once it matched' => ['pattern' => '/(?>(?:9)+1|9)91/', 'rewrite' => '/(?>9+1|9)91/', 'subject' => '9991', 'options' => $default];
        yield 'a lazy repeat in an atomic group' => ['pattern' => '/(?>(?:9)+?)1/', 'rewrite' => '/(?>9+?)1/', 'subject' => '991', 'options' => $default];
    }

    /**
     * What changes no answer of that JIT is written for every target.
     */
    #[Test]
    #[DataProvider('provideRewritesForEveryTarget')]
    public function test_a_rewrite_the_jit_before_10_43_reads_alike_is_offered(string $pattern, string $rewrite, OptimizerOptions $options): void
    {
        $subjects = ['1999', '19999', '199'];

        // Oracle, PCRE2 10.35, 10.39, 10.40, 10.42, 10.43, 10.44 and 10.50:
        // the two read alike, with the interpreter and with the JIT.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($rewrite), $subject), $subject);
        }
        if (self::runsTheJit()) {
            foreach ($subjects as $subject) {
                $this->assertSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($rewrite, $subject), $subject);
            }
        }

        foreach ([...self::BEFORE, ...self::FROM] as [$php, $release]) {
            $this->assertSame($rewrite, self::optimized($pattern, $php, $release, $options), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, options: OptimizerOptions}>
     */
    public static function provideRewritesForEveryTarget(): iterable
    {
        $default = new OptimizerOptions();
        yield 'the shorter alternative comes first' => ['pattern' => '/(?:1|19)(?:\d)+99/', 'rewrite' => '/(?:1|19)\d+99/', 'options' => $default];
        yield 'a count from two' => ['pattern' => '/(?:19|1)(?:\d){2,}99/', 'rewrite' => '/(?:19|1)\d{2,}99/', 'options' => $default];
        yield 'the start of the subject' => ['pattern' => '/^(?:19|1)(?:\d)+99/', 'rewrite' => '/^(?:19|1)\d+99/', 'options' => $default];
        yield 'an alternative factorized, which leaves an optional group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:1(?:9)?)\d+99/', 'options' => new OptimizerOptions(factorize: true)];
        yield 'a pattern that loses the match as written' => ['pattern' => '/(?:19|1)[0-9]+99/', 'rewrite' => '/(?:19|1)\d+99/', 'options' => $default];
    }

    /**
     * The flag nothing reads goes, whatever is refused of the rest.
     */
    #[Test]
    public function test_a_flag_nothing_reads_goes_where_the_rest_stays(): void
    {
        $this->assertTheJitBefore1043LosesAMatchOf('/(?:19|1)(?:\d)+99/s', '/(?:19|1)\d+99/', '1999');

        $this->assertSame('/(?:19|1)(?:\d)+99/', self::optimized('/(?:19|1)(?:\d)+99/s', '8.3', '10.42', new OptimizerOptions()));
        $this->assertSame('/(?:19|1)\d+99/', self::optimized('/(?:19|1)(?:\d)+99/s', '8.4', '10.44', new OptimizerOptions()));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/');
    }

    /**
     * @param string $modern what the Modernizer writes for 10.44 and later
     */
    #[Test]
    #[DataProvider('provideModernizedPatterns')]
    public function test_the_modernizer_leaves_a_pattern_the_jit_before_10_43_would_lose_a_match_of(string $pattern, string $modern, string $subject): void
    {
        $this->assertTheJitBefore1043LosesAMatchOf($pattern, $modern, $subject);

        foreach (self::BEFORE as [$php, $release]) {
            $this->assertSame($pattern, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }
        $this->assertSame($pattern, self::modernized($pattern, null), 'The release unknown.');
        foreach ([['8.4', '10.44'], ['8.5', '10.50']] as [$php, $release]) {
            $this->assertSame($modern, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modern);
    }

    /**
     * @return iterable<string, array{pattern: string, modern: string, subject: string}>
     */
    public static function provideModernizedPatterns(): iterable
    {
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'modern' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a group repeated no time' => ['pattern' => '/(b(?:x){0}|)b*b/', 'modern' => '/(bx{0}|)b*b/', 'subject' => 'b'];
        yield 'a repeat in an atomic group' => ['pattern' => '/(?>(?:9)+1|9)91/', 'modern' => '/(?>9+1|9)91/', 'subject' => '9991'];
    }

    /**
     * @param string $repair the first repair offered for 10.43 and later
     */
    #[Test]
    #[DataProvider('provideRepairedPatterns')]
    public function test_a_repair_the_jit_before_10_43_loses_a_match_of_is_not_offered(string $pattern, string $repair, string $subject): void
    {
        $this->assertTheJitBefore1043LosesAMatchOf($pattern, $repair, $subject);

        foreach (self::BEFORE as [$php, $release]) {
            $repairs = self::repairs($pattern, $php, $release);
            $this->assertNotContains($repair, $repairs, 'PCRE2 '.$release);
            $this->assertNotSame($repair, (new RedosRepairer(self::parser($php, $release)))->firstRepair($pattern)?->pattern, 'PCRE2 '.$release);
        }
        foreach (self::FROM as [$php, $release]) {
            $this->assertSame($repair, self::repairs($pattern, $php, $release)[0] ?? null, 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($repair);
    }

    /**
     * @return iterable<string, array{pattern: string, repair: string, subject: string}>
     */
    public static function provideRepairedPatterns(): iterable
    {
        yield 'a repeat of a repeat' => ['pattern' => '/(?:19|1)(?:\d+)+99/', 'repair' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a repeat of a captured repeat' => ['pattern' => '/(?:19|1)(\d+)+99$/', 'repair' => '/(?:19|1)(\d+)99$/', 'subject' => '1999'];
        yield 'a repeat of a repeat from zero' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'repair' => '/(?:b|^)x*b/', 'subject' => 'b'];
    }

    /**
     * Oracle: the interpreter reads the two alike, and so does the JIT from
     * 10.43; before it, it reads the pattern as written right, and the
     * rewrite otherwise.
     */
    private function assertTheJitBefore1043LosesAMatchOf(string $pattern, string $rewrite, string $subject): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($rewrite), $subject));

        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(
                !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $read !== JitInAFreshProcess::matches($rewrite, $subject),
                'PCRE2 '.\PCRE_VERSION,
            );
        }
    }

    private static function parser(string $php, string $release): RegexParser
    {
        return RegexParser::create(['cache' => null, 'php_version' => $php, 'pcre_version' => $release]);
    }

    private static function target(string $php, string $release): PcreTarget
    {
        return self::parser($php, $release)->target();
    }

    private static function optimized(string $pattern, string $php, string $release, OptimizerOptions $options): string
    {
        return (new Optimizer(self::parser($php, $release)))->optimize($pattern, $options)->optimized;
    }

    private static function modernized(string $pattern, ?PcreTarget $target): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer($target))->accept(PatternPrinter::asWritten());
    }

    /**
     * @return list<string>
     */
    private static function repairs(string $pattern, string $php, string $release): array
    {
        return array_map(static fn (RedosRepair $repair): string => $repair->pattern, (new RedosRepairer(self::parser($php, $release)))->repair($pattern));
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
