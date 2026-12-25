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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.35 to 10.42 misses matches of a repeated character
 * that follows alternatives of two lengths, which a group around it, or an
 * item repeated no time before it, brings back: "/(?:19|1)(?:\d)+99/" finds
 * "1999" and "/(?:19|1)\d+99/" does not. Up to 10.37 it misses more, and up
 * to 10.49 some of a pattern that holds a verb: "/b+?(*PRUNE)ab/". For a
 * target of such a release no rewrite makes a pattern lose a match so.
 */
final class JitBefore1043Test extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * The releases before 10.43, by how their JIT reads (JitReadings).
     */
    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    /**
     * @param string       $rewrite what the optimizer writes for the other releases
     * @param string       $subject one the JIT of those kept tells the two apart on
     * @param list<string> $kept    the releases the pattern stays as written for (JitReadings)
     */
    #[Test]
    #[DataProvider('provideOptimizedPatterns')]
    public function test_a_rewrite_the_jit_of_the_target_loses_a_match_of_is_not_offered(string $pattern, string $rewrite, string $subject, OptimizerOptions $options, array $kept = self::BEFORE_10_43): void
    {
        $this->assertTheJitLosesAMatchOf($pattern, $rewrite, $subject, $kept);

        foreach (self::targets() as $release => $php) {
            $expected = self::countsFor($release, $kept) ? $pattern : $rewrite;
            $this->assertSame($expected, self::optimized($pattern, $php, $release, $options), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, options: OptimizerOptions, kept?: list<string>}>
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
        yield 'an atomic group left once it matched' => ['pattern' => '/(?>(?:9)+1|9)91/', 'rewrite' => '/(?>9+1|9)91/', 'subject' => '9991', 'options' => $default];
        yield 'a lazy repeat in an atomic group' => ['pattern' => '/(?>(?:9)+?)1/', 'rewrite' => '/(?>9+?)1/', 'subject' => '991', 'options' => $default];
        yield 'an atomic group in an alternative of another' => ['pattern' => '/(?>(?>(?:9)+)1|9)91/', 'rewrite' => '/(?>(?>9+)1|9)91/', 'subject' => '9991', 'options' => $default];
        yield 'a group counted possessively in an atomic one' => ['pattern' => '/(?>(?:(?:9)+){1}+1|9)91/', 'rewrite' => '/(?>(?:9+){1}+1|9)91/', 'subject' => '9991', 'options' => $default];
        yield 'a group repeated possessively, twice or more' => ['pattern' => '/(?:(?:a)+?a){2,}+b/', 'rewrite' => '/(?:a+?a){2,}+b/', 'subject' => 'aaaaab', 'options' => $default];
        yield 'an option an alternative leaves to the next' => ['pattern' => '/^(?m)x|^(?:19|1)(?:\d)+99/', 'rewrite' => '/^(?m)x|^(?:19|1)\d+99/', 'subject' => "\n1999", 'options' => $default];
        yield 'an option an alternative of a group leaves to the next' => ['pattern' => '/(?:^(?m)x|^)(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:^(?m)x|^)(?:19|1)\d+99/', 'subject' => "\n1999", 'options' => $default];

        // "a{2,}" is "aa" then "a*", which the JIT remembers. A repeat after
        // another item is refused so up to 10.37 where it takes one
        // character at least, "a+", and not "a*".
        $from1038 = ['10.42'];
        yield 'a count from two in an atomic group' => ['pattern' => '/(?>(?:9){2,}1|9)91/', 'rewrite' => '/(?>9{2,}1|9)91/', 'subject' => '9991', 'options' => $default, 'kept' => $from1038];
        yield 'a count from two that ends an alternative' => ['pattern' => '/(?>(?:a){2,}|a)a/', 'rewrite' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'options' => $default, 'kept' => $from1038];
        yield 'a possessive count from three' => ['pattern' => '/(?>(?:a){3,}+|a)a/', 'rewrite' => '/(?>a{3,}+|a)a/', 'subject' => 'aaaa', 'options' => $default, 'kept' => $from1038];
        yield 'a lazy count from two' => ['pattern' => '/(?>(?:a){2,}?b|a)a/', 'rewrite' => '/(?>a{2,}?b|a)a/', 'subject' => 'aaab', 'options' => $default, 'kept' => $from1038];

        yield 'an item before the repeat of an atomic group' => ['pattern' => '/(?>(?:.)??b*)aa/', 'rewrite' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'options' => $unproven, 'kept' => $from1038];

        // One repeat read right for one misread, or for one gone.
        yield 'a repeat misread no more, and another that is' => ['pattern' => '/(?:1|19|1)\d+99|(?:b|^)(?:x)*b/', 'rewrite' => '/(?:1|19)\d+99|(?:b|^)x*b/', 'subject' => 'b', 'options' => $default];
        yield 'an alternative gone, and a repeat misread in another' => ['pattern' => '/(?:19|1)\d+99|(?:19|1)\d+99|(?:b|^)(?:x)*b/', 'rewrite' => '/(?:19|1)\d+99|(?:b|^)x*b/', 'subject' => 'b', 'options' => $default];
        yield 'an alternative that finds what the other misses' => ['pattern' => '/(?:19|1)\d+99|(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a repeat factorized, and another misread' => ['pattern' => '/(?:19|1)\d+99|(?:b|^)(?:x)*b/', 'rewrite' => '/(?:1(?:9)?)\d+99|(?:b|^)x*b/', 'subject' => 'b', 'options' => new OptimizerOptions(factorize: true)];

        // Up to 10.37 a run of one character before the one that follows
        // makes the JIT refuse every later try.
        $before1038 = ['10.35', '10.37'];
        yield 'a repeat before a character, after an optional one' => ['pattern' => '/x?(?:[^b])+a/', 'rewrite' => '/x?[^b]+a/', 'subject' => 'abaa', 'options' => $default, 'kept' => $before1038];
        yield 'hexadecimal digits after a sign' => ['pattern' => '/-?(?:[0-9a-f])+f/', 'rewrite' => '/-?[0-9a-f]+f/', 'subject' => '0-ff', 'options' => $default, 'kept' => $before1038];
        yield 'the character in a group' => ['pattern' => '/x?[^b]+(?:a)/', 'rewrite' => '/x?[^b]+a/', 'subject' => 'abaa', 'options' => $default, 'kept' => $before1038];
        yield 'a group repeated no time before the character' => ['pattern' => '/x?[^b]+(?:x){0}a/', 'rewrite' => '/x?[^b]+a/', 'subject' => 'abaa', 'options' => $default, 'kept' => $before1038];
        yield 'three characters written as a count' => ['pattern' => '/(?:c){3}[^b]+a/', 'rewrite' => '/c{3}[^b]+a/', 'subject' => 'cccabcccaa', 'options' => $default, 'kept' => $before1038];

        // A verb that gives up the start of the match cuts a repeat short.
        $before1050 = ['10.35', '10.37', '10.42', '10.49'];
        yield 'a lazy repeat before a prune' => ['pattern' => '/(?:b)+?(*PRUNE)ab/', 'rewrite' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'options' => $default, 'kept' => $before1050];
        yield 'a lazy repeat before a then' => ['pattern' => '/(?:b)+?(*THEN)ab/', 'rewrite' => '/b+?(*THEN)ab/', 'subject' => 'bbab', 'options' => $default, 'kept' => $before1050];
        yield 'a lazy repeat before a named then' => ['pattern' => '/(?:b)+?(*THEN:n)ab/', 'rewrite' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'options' => $default, 'kept' => $before1050];
        yield 'a lazy repeat before a skip' => ['pattern' => '/(?:b)+?(*SKIP)ba|/', 'rewrite' => '/b+?(*SKIP)ba|/', 'subject' => 'bb', 'options' => $default, 'kept' => $before1050];
        yield 'a lazy repeat before a skip to a mark' => ['pattern' => '/(?:b)+?(*MARK:n)(*SKIP:n)ba|/', 'rewrite' => '/b+?(*MARK:n)(*SKIP:n)ba|/', 'subject' => 'bb', 'options' => $default, 'kept' => $before1050];
        yield 'a repeat of any character before a named prune' => ['pattern' => '/(?:.)*(*PRUNE:n)b|/', 'rewrite' => '/.*(*PRUNE:n)b|/', 'subject' => 'a', 'options' => $default, 'kept' => $before1050];
        yield 'an item before a repeat a prune gives up' => ['pattern' => '/(?:.)??b*(*PRUNE)aa/', 'rewrite' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'options' => $default, 'kept' => ['10.42', '10.49']];
        yield 'a group counted possessively before a lazy repeat and a prune' => ['pattern' => '/[xb]{2}(?:b){2}+b+?(*PRUNE)ab/', 'rewrite' => '/[xb]{2}b{2}+b+?(*PRUNE)ab/', 'subject' => 'bbbbbbab', 'options' => $default, 'kept' => ['10.49']];
        yield 'an alternative before a then' => ['pattern' => '/a(?:(?:[ab]){0,}ab|a)(*THEN)a/', 'rewrite' => '/a(?:[ab]*ab|a)(*THEN)a/', 'subject' => 'aaaab', 'options' => $default, 'kept' => $before1050];
    }

    /**
     * What changes no answer of that JIT is written for every target.
     */
    #[Test]
    #[DataProvider('provideRewritesForEveryTarget')]
    public function test_a_rewrite_the_jit_before_10_43_reads_alike_is_offered(string $pattern, string $rewrite, OptimizerOptions $options): void
    {
        $subjects = ['1999', '19999', '199'];

        // Oracle, PCRE2 10.35, 10.39, 10.40, 10.42, 10.44 and 10.50:
        // the two read alike, with the interpreter and with the JIT.
        foreach ($subjects as $subject) {
            $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), self::matchesOf(PcreInterpreter::pattern($rewrite), $subject), $subject);
        }
        if (self::runsTheJit()) {
            foreach ($subjects as $subject) {
                $this->assertSame(JitInAFreshProcess::matches($pattern, $subject), JitInAFreshProcess::matches($rewrite, $subject), $subject);
            }
        }

        foreach (self::targets() as $release => $php) {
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
        yield 'two repeats that lose a match as written' => ['pattern' => '/(?:19|1)[0-9]+99|(?:b|^)x*(?:b)/', 'rewrite' => '/(?:19|1)\d+99|(?:b|^)x*b/', 'options' => $default];
        yield 'a verb that ends the search' => ['pattern' => '/(?:b)+?(*COMMIT)ab/', 'rewrite' => '/b+?(*COMMIT)ab/', 'options' => $default];
    }

    /**
     * The flag nothing reads goes, whatever is refused of the rest.
     */
    #[Test]
    public function test_a_flag_nothing_reads_goes_where_the_rest_stays(): void
    {
        $this->assertTheJitLosesAMatchOf('/(?:19|1)(?:\d)+99/s', '/(?:19|1)\d+99/', '1999');

        $this->assertSame('/(?:19|1)(?:\d)+99/', self::optimized('/(?:19|1)(?:\d)+99/s', '8.3', '10.42', new OptimizerOptions()));
        $this->assertSame('/(?:19|1)\d+99/', self::optimized('/(?:19|1)(?:\d)+99/s', '8.4', '10.44', new OptimizerOptions()));

        // So does one the caller found unread.
        $this->assertSame('/(?:19|1)(?:\d)+99/', (new Optimizer(self::parser('8.3', '10.42')))->optimize('/(?:19|1)(?:\d)+99/i', null, 'i')->optimized);
        $this->assertSame('/(?:19|1)\d+99/', (new Optimizer(self::parser('8.4', '10.44')))->optimize('/(?:19|1)(?:\d)+99/i', null, 'i')->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/');
    }

    /**
     * Before 10.37 the JIT went into groups of one alternative however deep,
     * and lost the match of the pattern as written: nothing is lost there.
     */
    #[Test]
    public function test_brackets_that_make_groups_five_deep_stay(): void
    {
        $pattern = '/(?:19|1)(((((?:9)))))\d+99/';
        $rewrite = '/(?:19|1)((((9))))\d+99/';

        $read = self::matchesOf(PcreInterpreter::pattern($pattern), '19999');
        $this->assertIsArray($read);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($rewrite), '19999'));
        if (self::runsTheJit()) {
            $this->assertSame(!self::runsOneOf(['10.35']), $read === JitInAFreshProcess::matches($pattern, '19999'), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame(!self::runsOneOf(self::BEFORE_10_43), $read === JitInAFreshProcess::matches($rewrite, '19999'), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (self::targets() as $release => $php) {
            $expected = self::countsFor($release, self::BEFORE_10_43) ? $pattern : $rewrite;
            $this->assertSame($expected, self::optimized($pattern, $php, $release, new OptimizerOptions()), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @param string       $modern what the Modernizer writes for the other releases
     * @param list<string> $kept   the releases the pattern stays as written for (JitReadings)
     */
    #[Test]
    #[DataProvider('provideModernizedPatterns')]
    public function test_the_modernizer_leaves_a_pattern_the_jit_of_the_target_would_lose_a_match_of(string $pattern, string $modern, string $subject, array $kept = self::BEFORE_10_43): void
    {
        $this->assertTheJitLosesAMatchOf($pattern, $modern, $subject, $kept);

        foreach (self::targets() as $release => $php) {
            $expected = self::countsFor($release, $kept) ? $pattern : $modern;
            $this->assertSame($expected, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }
        $this->assertSame($pattern, self::modernized($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modern);
    }

    /**
     * @return iterable<string, array{pattern: string, modern: string, subject: string, kept?: list<string>}>
     */
    public static function provideModernizedPatterns(): iterable
    {
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'modern' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a group repeated no time' => ['pattern' => '/(b(?:x){0}|)b*b/', 'modern' => '/(bx{0}|)b*b/', 'subject' => 'b'];
        yield 'a repeat in an atomic group' => ['pattern' => '/(?>(?:9)+1|9)91/', 'modern' => '/(?>9+1|9)91/', 'subject' => '9991'];
        yield 'a count from two in an atomic group' => ['pattern' => '/(?>(?:a){2,}|a)a/', 'modern' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'kept' => ['10.42']];
        yield 'one repeat of two misread as written' => ['pattern' => '/(?:19|1)\d+99|(?:b|^)(?:x)*b/', 'modern' => '/(?:19|1)\d+99|(?:b|^)x*b/', 'subject' => 'b'];
        yield 'a repeat before a character, after an optional one' => ['pattern' => '/x?(?:[^b])+a/', 'modern' => '/x?[^b]+a/', 'subject' => 'abaa', 'kept' => ['10.35', '10.37']];
        yield 'a lazy repeat before a prune' => ['pattern' => '/(?:b)+?(*PRUNE)ab/', 'modern' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'kept' => ['10.35', '10.37', '10.42', '10.49']];
    }

    /**
     * @param string $repair the first repair offered for 10.43 and later
     */
    #[Test]
    #[DataProvider('provideRepairedPatterns')]
    public function test_a_repair_the_jit_before_10_43_loses_a_match_of_is_not_offered(string $pattern, string $repair, string $subject): void
    {
        $this->assertTheJitLosesAMatchOf($pattern, $repair, $subject);

        foreach (self::targets() as $release => $php) {
            $repairs = self::repairs($pattern, $php, $release);
            if (self::countsFor($release, self::BEFORE_10_43)) {
                $this->assertNotContains($repair, $repairs, 'PCRE2 '.$release);
                $this->assertNotSame($repair, (new RedosRepairer(self::parser($php, $release)))->firstRepair($pattern)?->pattern, 'PCRE2 '.$release);
            } else {
                $this->assertSame($repair, $repairs[0] ?? null, 'PCRE2 '.$release);
            }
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
     * Oracle: the interpreter reads the two alike, and the JIT reads the
     * pattern as written right; it reads the rewrite otherwise where the
     * release is one of those the pattern is kept for.
     *
     * @param list<string> $kept
     */
    private function assertTheJitLosesAMatchOf(string $pattern, string $rewrite, string $subject, array $kept = self::BEFORE_10_43): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($read);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($rewrite), $subject));

        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(
                self::runsOneOf($kept),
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
