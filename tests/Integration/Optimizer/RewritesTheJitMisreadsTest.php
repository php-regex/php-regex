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

namespace PHPRegex\Tests\Integration\Optimizer;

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
 * "1999" and "/(?:19|1)\d+99/" does not. Up to 10.40 it misses more; up to
 * 10.49, some of a pattern that holds a verb, "/b+?(*PRUNE)ab/"; from 10.45
 * to 10.49, some of one read in UTF, "/(?:ab|b)\w{2}/u"; up to 10.50, some
 * where a class it may skip holds a property, "/aaaa[\pL]?/". A pattern the
 * JIT of the target may misread once rewritten stays as written, but for
 * another spelling of it, which the engine compiles alike.
 */
final class RewritesTheJitMisreadsTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * The releases before 10.41, 10.43 and 10.50, by how their JIT reads
     * (JitReadings).
     */
    private const BEFORE_10_41 = ['10.35', '10.37'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    /**
     * An atomic group that repeats a character is left alone for 10.43 too
     * (see JitBefore1044Test).
     */
    private const BEFORE_10_44 = ['10.35', '10.37', '10.42', '10.43'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.44', '10.49'];

    private const EVERY_RELEASE = ['10.35', '10.37', '10.42', '10.44', '10.49', '10.50'];

    /**
     * @param string            $rewrite what the optimizer writes for the other releases
     * @param string            $subject one the JIT of those releases reads otherwise with the rewrite
     * @param list<string>      $lost    the releases whose JIT answers otherwise once rewritten: no match, or one that is none (JitReadings)
     * @param list<string>      $misread those whose JIT misreads the pattern as written too
     * @param list<string>|null $kept    those the pattern stays as written for, more than those of $lost where it is named
     */
    #[Test]
    #[DataProvider('provideOptimizedPatterns')]
    public function test_a_rewrite_the_jit_of_the_target_may_misread_is_not_offered(string $pattern, string $rewrite, string $subject, OptimizerOptions $options, array $lost, array $misread, ?array $kept): void
    {
        $this->assertTheJitReadsOtherwise($pattern, $rewrite, $subject, $lost, $misread);

        foreach (self::targets() as $release => $php) {
            $expected = self::countsFor($release, $kept ?? $lost) ? $pattern : $rewrite;
            $this->assertSame($expected, self::optimized($pattern, $php, $release, $options), 'PCRE2 '.$release);
        }
        if (self::EVERY_RELEASE === ($kept ?? $lost)) {
            $this->assertSame(PcreInterpreter::pattern($rewrite), self::optimized(PcreInterpreter::pattern($pattern), '8.4', '10.50', $options), 'Only the JIT keeps it from being offered.');
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, options: OptimizerOptions, lost: list<string>, misread: list<string>, kept: list<string>|null}>
     */
    public static function provideOptimizedPatterns(): iterable
    {
        foreach (self::optimizedPatterns() as $name => $row) {
            // Every argument named, in its place: PHPUnit 10.5 passes them by position.
            yield $name => ['pattern' => $row['pattern'], 'rewrite' => $row['rewrite'], 'subject' => $row['subject'], 'options' => $row['options'], 'lost' => $row['lost'] ?? self::BEFORE_10_43, 'misread' => $row['misread'] ?? [], 'kept' => $row['kept'] ?? null];
        }
    }

    /**
     * What changes no answer of that JIT is written for every target.
     *
     * @param list<string> $subjects the first of which the pattern matches
     */
    #[Test]
    #[DataProvider('provideRewritesForEveryTarget')]
    public function test_a_rewrite_every_jit_reads_alike_is_offered(string $pattern, string $rewrite, OptimizerOptions $options, array $subjects = ['1999', '19999', '199']): void
    {
        // Oracle, PCRE2 10.35, 10.39, 10.40, 10.42, 10.44 and 10.50:
        // the two read alike, with the interpreter and with the JIT.
        $this->assertNotEmpty(self::matchesOf(PcreInterpreter::pattern($pattern), $subjects[0]), $subjects[0]);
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
     * @return iterable<string, array{pattern: string, rewrite: string, options: OptimizerOptions, subjects?: list<string>}>
     */
    public static function provideRewritesForEveryTarget(): iterable
    {
        $default = new OptimizerOptions();
        yield 'alternatives of one length' => ['pattern' => '/(?:19|99)(?:\d)+99/', 'rewrite' => '/(?:19|99)\d+99/', 'options' => $default, 'subjects' => ['19999', '1999', '99199']];
        yield 'a count with an end' => ['pattern' => '/(?:19|1)(?:\d){1,9}99/', 'rewrite' => '/(?:19|1)\d{1,9}99/', 'options' => $default];
        yield 'the start of the subject' => ['pattern' => '/^(?:19|1)(?:\d)+99/', 'rewrite' => '/^(?:19|1)\d+99/', 'options' => $default];
        yield 'a count written as a sign, in a pattern that loses the match as written' => ['pattern' => '/(?:19|1)\d{1,}99/', 'rewrite' => '/(?:19|1)\d+99/', 'options' => $default];
        yield 'a verb that ends the search' => ['pattern' => '/(?:b)+?(*COMMIT)ab/', 'rewrite' => '/b+?(*COMMIT)ab/', 'options' => $default, 'subjects' => ['bab', 'bbab']];
    }

    /**
     * No release reads the rewrite right: up to 10.50 the JIT asks for one
     * character more than the pattern does, where a class it may skip holds
     * a property.
     *
     * @param string $rewrite what the optimizer would write
     * @param string $modern  what the Modernizer would
     */
    #[Test]
    #[DataProvider('provideRewritesNoJitReadsRight')]
    public function test_a_rewrite_no_jit_reads_right_is_never_offered(string $pattern, string $rewrite, string $modern, string $subject): void
    {
        // Oracle, PCRE2 10.35 to 10.50, on arm64 and x86_64.
        foreach ([$pattern, $rewrite, $modern] as $read) {
            $this->assertSame([[$subject, 0]], self::matchesOf(PcreInterpreter::pattern($read), $subject), $read);
        }
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame([[$subject, 0]], JitInAFreshProcess::matches($pattern, $subject), $pattern);
            foreach ([$rewrite, $modern] as $read) {
                $this->assertSame([], JitInAFreshProcess::matches($read, $subject), $read);
            }
        }

        foreach (self::targets() as $release => $php) {
            $this->assertSame($pattern, self::optimized($pattern, $php, $release, new OptimizerOptions()), 'PCRE2 '.$release);
            $this->assertSame($pattern, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }
        $this->assertSame($pattern, self::modernized($pattern, null), 'The release unknown.');
        $this->assertSame(PcreInterpreter::pattern($rewrite), self::optimized(PcreInterpreter::pattern($pattern), '8.4', '10.50', new OptimizerOptions()), 'Only the JIT keeps it from being offered.');
        $this->assertSame(PcreInterpreter::pattern($modern), self::modernized(PcreInterpreter::pattern($pattern), self::target('8.4', '10.50')), 'Only the JIT keeps it from being written.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, modern: string, subject: string}>
     */
    public static function provideRewritesNoJitReadsRight(): iterable
    {
        yield 'a repeated group of a property and a hyphen' => ['pattern' => '/aaaa(?:[\pL-])*/', 'rewrite' => '/a{4}[\pL-]*/', 'modern' => '/aaaa[\pL-]*/', 'subject' => 'aaaa'];
        yield 'an optional group' => ['pattern' => '/----(?:[\p{L}\d])?/', 'rewrite' => '/-{4}[\p{L}\d]?/', 'modern' => '/----[\p{L}\d]?/', 'subject' => '----'];
        yield 'a type under UCP' => ['pattern' => '/(*UCP)aaaa(?:[\w-])*/', 'rewrite' => '/(*UCP)a{4}[\w-]*/', 'modern' => '/(*UCP)aaaa[\w-]*/', 'subject' => 'aaaa'];
    }

    /**
     * The flag nothing reads goes, whatever is refused of the rest.
     */
    #[Test]
    public function test_a_flag_nothing_reads_goes_where_the_rest_stays(): void
    {
        foreach (['/(?:19|1)(?:\d)+99/s', '/(?:19|1)(?:\d)+99/x', '/(?:19|1)(?:\d)+99/i'] as $flagged) {
            $this->assertTheJitReadsOtherwise($flagged, '/(?:19|1)\d+99/', '1999');
            // The flag alone changes nothing.
            $this->assertTheJitReadsOtherwise($flagged, '/(?:19|1)(?:\d)+99/', '1999', []);
        }

        $this->assertSame('/(?:19|1)(?:\d)+99/', self::optimized('/(?:19|1)(?:\d)+99/s', '8.3', '10.42', new OptimizerOptions()));
        $this->assertSame('/(?:19|1)\d+99/', self::optimized('/(?:19|1)(?:\d)+99/s', '8.4', '10.44', new OptimizerOptions()));

        // So does one the caller found unread.
        $this->assertSame('/(?:19|1)(?:\d)+99/', (new Optimizer(self::parser('8.3', '10.42')))->optimize('/(?:19|1)(?:\d)+99/x', null, 'x')->optimized);
        $this->assertSame('/(?:19|1)\d+99/', (new Optimizer(self::parser('8.4', '10.44')))->optimize('/(?:19|1)(?:\d)+99/i', null, 'i')->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/');
    }

    /**
     * Beside a repeat the JIT of the target may misread, an "i" goes where
     * nothing the pattern writes may have another case, and stays with a
     * character past ASCII or a backreference, given as unread or not.
     */
    #[Test]
    #[DataProvider('providePatternsUnderAnUnreadI')]
    public function test_an_i_goes_beside_a_repeat_the_jit_may_misread_where_nothing_may_have_another_case(string $pattern, string $optimized, string $found, string $missed): void
    {
        $unflagged = str_replace('i', '', $pattern);
        foreach ([$pattern, $unflagged] as $read) {
            $this->assertSame([1, 0], [preg_match(PcreInterpreter::pattern($read), $found), preg_match(PcreInterpreter::pattern($read), $missed)], $read);
        }

        $optimizer = new Optimizer(self::parser('8.3', '10.42'));
        $this->assertSame([$optimized, $optimized], [$optimizer->optimize($pattern)->optimized, $optimizer->optimize($pattern, null, 'i')->optimized]);
        $this->assertSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(simplify: false), 'i')->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, found: string, missed: string}>
     */
    public static function providePatternsUnderAnUnreadI(): iterable
    {
        yield 'digits alone' => ['pattern' => '/(?:19|1)\d+99/i', 'optimized' => '/(?:19|1)\d+99/', 'found' => '19299', 'missed' => '1929'];
        yield 'a character past ASCII' => ['pattern' => '/(?:日日|日)\d+日/iu', 'optimized' => '/(?:日日|日)\d+日/iu', 'found' => '日1日', 'missed' => '日12'];
        yield 'a backreference' => ['pattern' => '/(19|1)\d+\1/i', 'optimized' => '/(19|1)\d+\1/i', 'found' => '19219', 'missed' => '1922'];
    }

    /**
     * PCRE2 compiles a character otherwise under "i", one without a case
     * included: an "i" the caller found unread may keep the match.
     */
    #[Test]
    public function test_an_i_the_caller_found_unread_stays_where_the_jit_may_misread_the_pattern(): void
    {
        foreach (['/2{2}2+?(*PRUNE)12/i', '/2{2}2+?(*PRUNE)12/iD'] as $flagged) {
            $this->assertTheJitReadsOtherwise($flagged, '/2{2}2+?(*PRUNE)12/', '222212', ['10.44'], ['10.49']);
        }
        $this->assertTheJitReadsOtherwise('/2{2}[13]/i', '/2{2}[13]/', '221', []);

        foreach (self::targets() as $release => $php) {
            $optimizer = new Optimizer(self::parser($php, $release));
            $expected = self::countsFor($release, self::BEFORE_10_50) ? '/2{2}2+?(*PRUNE)12/i' : '/2{2}2+?(*PRUNE)12/';
            $this->assertSame($expected, $optimizer->optimize('/2{2}2+?(*PRUNE)12/i', null, 'i')->optimized, 'PCRE2 '.$release);
            // Another flag given beside it goes, and stays where it is not given.
            $this->assertSame($expected, $optimizer->optimize('/2{2}2+?(*PRUNE)12/iD', null, 'iD')->optimized, 'PCRE2 '.$release);
            $this->assertSame($expected.'D', $optimizer->optimize('/2{2}2+?(*PRUNE)12/iD', null, 'i')->optimized, 'PCRE2 '.$release);
            $this->assertSame('/2{2}[13]/', $optimizer->optimize('/2{2}[13]/i', null, 'i')->optimized, 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/2{2}2+?(*PRUNE)12/');
    }

    /**
     * The JIT of 10.35 goes into groups of one alternative however deep,
     * and loses the match of the pattern as written: nothing is lost there.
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
     * @param string            $modern  what the Modernizer writes for the other releases
     * @param list<string>      $lost    the releases whose JIT answers otherwise once rewritten: no match, or one that is none (JitReadings)
     * @param list<string>|null $kept    those the pattern stays as written for, more than those of $lost where it is named
     * @param list<string>      $misread those whose JIT misreads the pattern as written too
     */
    #[Test]
    #[DataProvider('provideModernizedPatterns')]
    public function test_the_modernizer_leaves_a_pattern_the_jit_of_the_target_may_misread(string $pattern, string $modern, string $subject, array $lost, ?array $kept, array $misread): void
    {
        $this->assertTheJitReadsOtherwise($pattern, $modern, $subject, $lost, $misread);

        foreach (self::targets() as $release => $php) {
            $expected = self::countsFor($release, $kept ?? $lost) ? $pattern : $modern;
            $this->assertSame($expected, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }
        $this->assertSame($pattern, self::modernized($pattern, null), 'The release unknown.');
        $this->assertSame(PcreInterpreter::pattern($modern), self::modernized(PcreInterpreter::pattern($pattern), self::target('8.4', '10.50')), 'Only the JIT keeps it from being written.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modern);
    }

    /**
     * @return iterable<string, array{pattern: string, modern: string, subject: string, lost: list<string>, kept: list<string>|null, misread: list<string>}>
     */
    public static function provideModernizedPatterns(): iterable
    {
        foreach (self::modernizedPatterns() as $name => $row) {
            // Every argument named, in its place: PHPUnit 10.5 passes them by position.
            yield $name => ['pattern' => $row['pattern'], 'modern' => $row['modern'], 'subject' => $row['subject'], 'lost' => $row['lost'] ?? self::BEFORE_10_43, 'kept' => $row['kept'] ?? null, 'misread' => $row['misread'] ?? []];
        }
    }

    /**
     * What the engine compiles alike is written another way for every
     * target, in a pattern its JIT misreads too.
     */
    #[Test]
    public function test_the_modernizer_writes_what_compiles_alike_for_every_target(): void
    {
        $pattern = '/(?:19|1)\d+99(?P<n>\-)\1/';
        $modern = '/(?:19|1)\d+99(?<n>-)\g{1}/';
        // Oracle, PCRE2 10.35 to 10.50: the two read alike, with the
        // interpreter and with the JIT, which loses the match of both up to
        // 10.42.
        $this->assertNotEmpty(self::matchesOf(PcreInterpreter::pattern($pattern), '1999--'));
        $this->assertTheJitReadsOtherwise($pattern, $modern, '1999--', [], self::BEFORE_10_43);
        foreach (['19--', '1999-'] as $subject) {
            $this->assertTheJitReadsOtherwise($pattern, $modern, $subject, []);
        }

        foreach (self::targets() as $release => $php) {
            $this->assertSame($modern, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modern);
    }

    /**
     * "(?i)" before the anchor is an option, where "(?i:)" is a group: the
     * source of the pattern given tells them apart, and every match of this
     * one starts at the start of the subject.
     */
    #[Test]
    public function test_the_modernizer_reads_an_option_before_the_anchor_in_the_source(): void
    {
        $pattern = '/(?i)^(?:19|1)(?:\d)+99/';
        $modern = '/(?i)^(?:19|1)\d+99/';
        foreach (['1999', '19999', ' 1999'] as $subject) {
            $this->assertTheJitReadsOtherwise($pattern, $modern, $subject, []);
        }

        foreach (self::targets() as $release => $php) {
            $this->assertSame($modern, self::modernized($pattern, self::target($php, $release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($modern);
    }

    /**
     * @param string $repair the first repair offered for 10.43 and later
     */
    #[Test]
    #[DataProvider('provideRepairedPatterns')]
    public function test_a_repair_the_jit_before_10_43_loses_a_match_of_is_not_offered(string $pattern, string $repair, string $subject): void
    {
        $this->assertTheJitReadsOtherwise($pattern, $repair, $subject);

        foreach (self::targets() as $release => $php) {
            $repairs = self::repairs($pattern, $php, $release);
            if (self::countsFor($release, self::BEFORE_10_43)) {
                $this->assertSame([], $repairs, 'PCRE2 '.$release);
                $this->assertNull((new RedosRepairer(self::parser($php, $release)))->firstRepair($pattern), 'PCRE2 '.$release);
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
     * @return iterable<string, array{pattern: string, modern: string, subject: string, lost?: list<string>, kept?: list<string>, misread?: list<string>}>
     */
    private static function modernizedPatterns(): iterable
    {
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'modern' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a group repeated no time' => ['pattern' => '/(b(?:x){0}|)b*b/', 'modern' => '/(bx{0}|)b*b/', 'subject' => 'b'];
        yield 'a repeat in an atomic group' => ['pattern' => '/(?>(?:9)+1|9)91/', 'modern' => '/(?>9+1|9)91/', 'subject' => '9991', 'kept' => self::BEFORE_10_44];
        yield 'a count from two in an atomic group' => ['pattern' => '/(?>(?:a){2,}|a)a/', 'modern' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];
        yield 'one repeat of two misread as written' => ['pattern' => '/(?:19|1)\d+99|(?:b|^)(?:x)*b/', 'modern' => '/(?:19|1)\d+99|(?:b|^)x*b/', 'subject' => 'b'];
        yield 'a repeat before a character, after an optional one' => ['pattern' => '/x?(?:[^b])+a/', 'modern' => '/x?[^b]+a/', 'subject' => 'abaa', 'lost' => self::BEFORE_10_41];
        yield 'a character and a repeat, taken out of their group' => ['pattern' => '/x?(?:b[^b]+)a/', 'modern' => '/x?b[^b]+a/', 'subject' => 'babaa', 'lost' => self::BEFORE_10_41];
        yield 'a type counted under u after alternatives' => ['pattern' => '/(?:ab|b)(?:\w){2}/u', 'modern' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'lost' => ['10.49']];
        yield 'a lazy repeat before a prune' => ['pattern' => '/(?:b)+?(*PRUNE)ab/', 'modern' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'lost' => self::BEFORE_10_50];
        yield 'a class counted from none, before an alternative' => ['pattern' => '/abcd(?:[ef]){0,2}|wxyz/', 'modern' => '/abcd[ef]{0,2}|wxyz/', 'subject' => 'wxyz', 'lost' => ['10.47']];
        yield 'horizontal spaces counted in bytes' => ['pattern' => '/x?a(?:\h){2}/', 'modern' => '/x?a\h{2}/', 'subject' => 'a  ', 'lost' => ['10.49']];
        yield 'digits written as a type' => ['pattern' => '/(?:19|1)[0-9]+99/', 'modern' => '/(?:19|1)\d+99/', 'subject' => '1999', 'lost' => [], 'kept' => self::BEFORE_10_43, 'misread' => self::BEFORE_10_43];
        yield 'digits written as a type, after four characters and before a property' => ['pattern' => '/a{4}[0-9][\pL-]?/', 'modern' => '/a{4}\d[\pL-]?/', 'subject' => 'aaaa1', 'lost' => ['10.49', '10.50'], 'kept' => self::EVERY_RELEASE, 'misread' => ['10.35', '10.37', '10.42', '10.44']];
        yield 'a capture counted possessively' => ['pattern' => '/(?:(aa|a)){2,}+/', 'modern' => '/(aa|a){2,}+/', 'subject' => 'aa', 'lost' => self::BEFORE_10_50];
        yield 'a capture that sets the start, counted possessively' => ['pattern' => '/(?:(aa|a\K)){2,}+/', 'modern' => '/(aa|a\K){2,}+/', 'subject' => 'aa', 'lost' => self::EVERY_RELEASE];
        yield 'a capture that names a mark as it fails, counted possessively' => ['pattern' => '/(?:(aa|a(*FAIL:m)|a)){2,}+/', 'modern' => '/(aa|a(*FAIL:m)|a){2,}+/', 'subject' => 'aa', 'lost' => self::EVERY_RELEASE];
        yield 'a group that sets no option before the anchor' => ['pattern' => '/(?i:)^(?:19|1)(?:\d)+99/', 'modern' => '/(?i:)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a group counted once possessively' => ['pattern' => '/(?:(?:9)+?){1}+1/', 'modern' => '/(?:9+?){1}+1/', 'subject' => '991', 'kept' => self::BEFORE_10_44];
        yield 'an optional group under a newline of two characters' => ['pattern' => '/(*ANYCRLF)[^a](?:b)?c/', 'modern' => '/(*ANYCRLF)[^a]b?c/', 'subject' => "a\r\nc", 'lost' => self::EVERY_RELEASE];
    }

    /**
     * A rewrite that repeats a character in an atomic group, or in a group
     * counted possessively, is refused by an older check too, on that run
     * alone (RunInAtomicGroup): JitMisreadingTest asks this one by itself.
     *
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, options: OptimizerOptions, lost?: list<string>, misread?: list<string>, kept?: list<string>}>
     */
    private static function optimizedPatterns(): iterable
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
        yield 'a group repeated no time taken out, beside alternatives to factorize' => ['pattern' => '/(b(?:x){0}|)b*b/', 'rewrite' => '/(b|)b*b/', 'subject' => 'b', 'options' => new OptimizerOptions(factorize: true)];
        yield 'an atomic group left once it matched' => ['pattern' => '/(?>(?:9)+1|9)91/', 'rewrite' => '/(?>9+1|9)91/', 'subject' => '9991', 'options' => $default, 'kept' => self::BEFORE_10_44];
        yield 'a lazy repeat in an atomic group' => ['pattern' => '/(?>(?:9)+?)1/', 'rewrite' => '/(?>9+?)1/', 'subject' => '991', 'options' => $default, 'kept' => self::BEFORE_10_44];
        yield 'an atomic group in an alternative of another' => ['pattern' => '/(?>(?>(?:9)+)1|9)91/', 'rewrite' => '/(?>(?>9+)1|9)91/', 'subject' => '9991', 'options' => $default, 'kept' => self::BEFORE_10_44];
        yield 'a group counted possessively in an atomic one' => ['pattern' => '/(?>(?:(?:9)+){1}+1|9)91/', 'rewrite' => '/(?>(?:9+){1}+1|9)91/', 'subject' => '9991', 'options' => $default, 'kept' => self::BEFORE_10_44];
        yield 'a group repeated possessively, twice or more' => ['pattern' => '/(?:(?:a)+?a){2,}+b/', 'rewrite' => '/(?:a+?a){2,}+b/', 'subject' => 'aaaaab', 'options' => $default, 'kept' => self::BEFORE_10_44];
        yield 'an option an alternative leaves to the next' => ['pattern' => '/^(?m)x|^(?:19|1)(?:\d)+99/', 'rewrite' => '/^(?m)x|^(?:19|1)\d+99/', 'subject' => "\n1999", 'options' => $default];
        yield 'an option an alternative of a group leaves to the next' => ['pattern' => '/(?:^(?m)x|^)(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:^(?m)x|^)(?:19|1)\d+99/', 'subject' => "\n1999", 'options' => $default];

        // Some of the releases before 10.43 read these right.
        yield 'a count from two in an atomic group' => ['pattern' => '/(?>(?:9){2,}1|9)91/', 'rewrite' => '/(?>9{2,}1|9)91/', 'subject' => '9991', 'options' => $default, 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];
        yield 'a count from two that ends an alternative' => ['pattern' => '/(?>(?:a){2,}|a)a/', 'rewrite' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'options' => $default, 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];
        yield 'a possessive count from three' => ['pattern' => '/(?>(?:a){3,}+|a)a/', 'rewrite' => '/(?>a{3,}+|a)a/', 'subject' => 'aaaa', 'options' => $default, 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];
        yield 'a lazy count from two' => ['pattern' => '/(?>(?:a){2,}?b|a)a/', 'rewrite' => '/(?>a{2,}?b|a)a/', 'subject' => 'aaab', 'options' => $default, 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];

        yield 'an item before the repeat of an atomic group' => ['pattern' => '/(?>(?:.)??b*)aa/', 'rewrite' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'options' => $unproven, 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];
        yield 'an optional character of a group counted possessively' => ['pattern' => '/(?:[ab]++|b(?:b)?){2}+a/', 'rewrite' => '/(?:[ab]++|bb?){2}+a/', 'subject' => 'bbba', 'options' => $default, 'lost' => ['10.37', '10.42'], 'kept' => self::BEFORE_10_44];
        yield 'an optional character of a group counted three times' => ['pattern' => '/(?:b|^)(?:b*?(?:a)?){3}b+/', 'rewrite' => '/(?:b|^)(?:b*?a?){3}b+/', 'subject' => 'b', 'options' => $default, 'lost' => ['10.35'], 'misread' => ['10.37', '10.42'], 'kept' => self::BEFORE_10_43];
        yield 'two characters counted before a repeat of an atomic group' => ['pattern' => '/(?>(?:.){2}.+?b|b)b/', 'rewrite' => '/(?>.{3,}?b|b)b/', 'subject' => 'aabbab', 'options' => $default, 'lost' => ['10.42'], 'kept' => self::BEFORE_10_44];

        // Every release reads these right.
        yield 'the shorter alternative comes first' => ['pattern' => '/(?:1|19)(?:\d)+99/', 'rewrite' => '/(?:1|19)\d+99/', 'subject' => '1999', 'options' => $default, 'lost' => [], 'kept' => self::BEFORE_10_43];
        yield 'a count from two' => ['pattern' => '/(?:19|1)(?:\d){2,}99/', 'rewrite' => '/(?:19|1)\d{2,}99/', 'subject' => '19999', 'options' => $default, 'lost' => [], 'kept' => self::BEFORE_10_43];
        yield 'an alternative factorized, which leaves an optional group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:1(?:9)?)\d+99/', 'subject' => '1999', 'options' => new OptimizerOptions(factorize: true), 'lost' => [], 'kept' => self::BEFORE_10_41];

        // The JIT loses the match of the first three as written, and the
        // engine compiles the rewrite otherwise.
        yield 'two repeats that lose a match as written' => ['pattern' => '/(?:19|1)[0-9]+99|(?:b|^)x*(?:b)/', 'rewrite' => '/(?:19|1)\d+99|(?:b|^)x*b/', 'subject' => '1999', 'options' => $default, 'lost' => [], 'misread' => self::BEFORE_10_43, 'kept' => self::BEFORE_10_43];
        yield 'digits written as a type' => ['pattern' => '/(?:19|1)[0-9]+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default, 'lost' => [], 'misread' => self::BEFORE_10_43, 'kept' => self::BEFORE_10_43];
        yield 'a choice of single characters written as a class' => ['pattern' => '/(?:19|1)\d+9(8|9)/', 'rewrite' => '/(?:19|1)\d+9([89])/', 'subject' => '1999', 'options' => $default, 'lost' => [], 'misread' => self::BEFORE_10_43, 'kept' => self::BEFORE_10_43];
        yield 'a choice of single characters written as a class, five groups deep' => ['pattern' => '/(?:19|1)(x|(x|(x|(x|(1|9)))))9+9/', 'rewrite' => '/(?:19|1)(x|(x|(x|(x|([19])))))9+9/', 'subject' => '1999', 'options' => $default, 'lost' => ['10.35'], 'kept' => self::BEFORE_10_43];
        yield 'digits written as a type, after four characters and before a property' => ['pattern' => '/a{4}[0-9][\pL-]?/', 'rewrite' => '/a{4}\d[\pL-]?/', 'subject' => 'aaaa1', 'options' => $default, 'lost' => ['10.49', '10.50'], 'misread' => ['10.35', '10.37', '10.42', '10.44'], 'kept' => self::EVERY_RELEASE];
        yield 'a choice of single characters written as a class, beside clusters counted' => ['pattern' => '/[^b]aa\X{3}|(a|b)1b/', 'rewrite' => '/[^b]aa\X{3}|([ab])1b/', 'subject' => 'a1b', 'options' => $default, 'lost' => ['10.49']];

        // A group of options that holds nothing is an item before the anchor.
        yield 'a group that sets no option before the anchor' => ['pattern' => '/(?i:)^(?:19|1)(?:\d)+99/', 'rewrite' => '/(?i:)^(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a group that holds nothing without m before the anchor' => ['pattern' => '/(?-m:)^(?:19|1)(?:\d)+99/m', 'rewrite' => '/(?-m:)^(?:19|1)\d+99/m', 'subject' => '1999', 'options' => $default];
        yield 'a group counted once possessively, left once it matched' => ['pattern' => '/(?:(?:9)+?){1}+1/', 'rewrite' => '/(?:9+?){1}+1/', 'subject' => '991', 'options' => $default, 'kept' => self::BEFORE_10_44];

        // Under a newline of two characters no match may start between them.
        // The automata prove nothing there.
        yield 'an optional group under a newline of two characters' => ['pattern' => '/(*ANYCRLF)[^a](?:b)?c/', 'rewrite' => '/(*ANYCRLF)[^a]b?c/', 'subject' => "a\r\nc", 'options' => $unproven, 'lost' => self::EVERY_RELEASE];
        yield 'a group repeated no time under a newline of two characters' => ['pattern' => '/(*CRLF)[^a](?:x){0}b/', 'rewrite' => '/(*CRLF)[^a]b/', 'subject' => "a\r\nb", 'options' => $unproven, 'lost' => self::EVERY_RELEASE];

        // One repeat read right for one misread, or for one gone.
        yield 'a repeat misread no more, and another that is' => ['pattern' => '/(?:1|19|1)\d+99|(?:b|^)(?:x)*b/', 'rewrite' => '/(?:1|19)\d+99|(?:b|^)x*b/', 'subject' => 'b', 'options' => $default];
        yield 'an alternative gone, and a repeat misread in another' => ['pattern' => '/(?:19|1)\d+99|(?:19|1)\d+99|(?:b|^)(?:x)*b/', 'rewrite' => '/(?:19|1)\d+99|(?:b|^)x*b/', 'subject' => 'b', 'options' => $default];
        yield 'an alternative that finds what the other misses' => ['pattern' => '/(?:19|1)\d+99|(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'options' => $default];
        yield 'a repeat factorized, and another misread' => ['pattern' => '/(?:19|1)\d+99|(?:b|^)(?:x)*b/', 'rewrite' => '/(?:1(?:9)?)\d+99|(?:b|^)x*b/', 'subject' => 'b', 'options' => new OptimizerOptions(factorize: true)];

        // Up to 10.40 a run of one character before the one that follows
        // makes the JIT refuse every later try.
        yield 'a repeat before a character, after an optional one' => ['pattern' => '/x?(?:[^b])+a/', 'rewrite' => '/x?[^b]+a/', 'subject' => 'abaa', 'options' => $default, 'lost' => self::BEFORE_10_41];
        yield 'hexadecimal digits after a sign' => ['pattern' => '/-?(?:[0-9a-f])+f/', 'rewrite' => '/-?[0-9a-f]+f/', 'subject' => '0-ff', 'options' => $default, 'lost' => self::BEFORE_10_41];
        yield 'the character in a group' => ['pattern' => '/x?[^b]+(?:a)/', 'rewrite' => '/x?[^b]+a/', 'subject' => 'abaa', 'options' => $default, 'lost' => self::BEFORE_10_41];
        yield 'a group repeated no time before the character' => ['pattern' => '/x?[^b]+(?:x){0}a/', 'rewrite' => '/x?[^b]+a/', 'subject' => 'abaa', 'options' => $default, 'lost' => self::BEFORE_10_41];
        yield 'three characters written as a count' => ['pattern' => '/(?:c){3}[^b]+a/', 'rewrite' => '/c{3}[^b]+a/', 'subject' => 'cccabcccaa', 'options' => $default, 'lost' => self::BEFORE_10_41];

        // A verb that gives up the start of the match cuts a repeat short.
        yield 'a lazy repeat before a prune' => ['pattern' => '/(?:b)+?(*PRUNE)ab/', 'rewrite' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'a lazy repeat before a then' => ['pattern' => '/(?:b)+?(*THEN)ab/', 'rewrite' => '/b+?(*THEN)ab/', 'subject' => 'bbab', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'a lazy repeat before a named then' => ['pattern' => '/(?:b)+?(*THEN:n)ab/', 'rewrite' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'a lazy repeat before a skip' => ['pattern' => '/(?:b)+?(*SKIP)ba|/', 'rewrite' => '/b+?(*SKIP)ba|/', 'subject' => 'bb', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'a lazy repeat before a skip to a mark' => ['pattern' => '/(?:b)+?(*MARK:n)(*SKIP:n)ba|/', 'rewrite' => '/b+?(*MARK:n)(*SKIP:n)ba|/', 'subject' => 'bb', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'a repeat of any character before a named prune' => ['pattern' => '/(?:.)*(*PRUNE:n)b|/', 'rewrite' => '/.*(*PRUNE:n)b|/', 'subject' => 'a', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'an item before a repeat a prune gives up' => ['pattern' => '/(?:.)??b*(*PRUNE)aa/', 'rewrite' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'options' => $default, 'lost' => ['10.42', '10.44', '10.49'], 'kept' => self::BEFORE_10_50];
        yield 'a group counted possessively before a lazy repeat and a prune' => ['pattern' => '/[xb]{2}(?:b){2}+b+?(*PRUNE)ab/', 'rewrite' => '/[xb]{2}b{2}+b+?(*PRUNE)ab/', 'subject' => 'bbbbbbab', 'options' => $default, 'lost' => ['10.44', '10.49'], 'kept' => self::BEFORE_10_50];
        yield 'an alternative before a then' => ['pattern' => '/a(?:(?:[ab]){0,}ab|a)(*THEN)a/', 'rewrite' => '/a(?:[ab]*ab|a)(*THEN)a/', 'subject' => 'aaaab', 'options' => $default, 'lost' => self::BEFORE_10_50];
        yield 'an optional character of a counted group, before a prune' => ['pattern' => '/(?:\w*?(?:[^a])?|\w){2}b(*PRUNE)b/', 'rewrite' => '/(?:\w*?[^a]?|\w){2}b(*PRUNE)b/', 'subject' => 'aabb', 'options' => $default, 'lost' => ['10.42', '10.44', '10.49'], 'kept' => self::BEFORE_10_50];
        yield 'characters counted in an alternative, before a prune' => ['pattern' => '/(?:(?:.){3}|b)a*(*PRUNE)b/', 'rewrite' => '/(?:.{3}|b)a*(*PRUNE)b/', 'subject' => 'abba', 'options' => $default, 'lost' => ['10.42'], 'misread' => ['10.44', '10.49'], 'kept' => self::BEFORE_10_50];
        yield 'a lazy repeat after a possessive one, before a prune' => ['pattern' => '/[^b]*+(?:b)+?(*PRUNE)a/', 'rewrite' => '/[^b]*+b+?(*PRUNE)a/', 'subject' => 'bba', 'options' => $default, 'lost' => ['10.49'], 'kept' => self::BEFORE_10_50];
        yield 'two characters counted, then a possessive repeat and a lazy one' => ['pattern' => '/(?:a){2}[^a]*+[^b]+?(*THEN)ab/', 'rewrite' => '/a{2}[^a]*+[^b]+?(*THEN)ab/', 'subject' => 'aaaaab', 'options' => $default, 'lost' => [], 'misread' => ['10.49'], 'kept' => self::BEFORE_10_50];

        yield 'a character refused twice and counted, before a prune' => ['pattern' => '/(?:ab|b)[^aa]{2,}b(*PRUNE)a|/', 'rewrite' => '/(?:ab|b)[^a]{2,}b(*PRUNE)a|/', 'subject' => 'abbbb', 'options' => $default, 'lost' => ['10.42', '10.44', '10.49'], 'kept' => self::BEFORE_10_50];

        // From 10.45 to 10.49, one of six types counted in bytes.
        foreach (['\h' => 'a  ', '\H' => 'abb', '\v' => "a\n\n", '\V' => 'abb', '\R' => "a\n\n", '\X' => 'abb'] as $type => $subject) {
            yield $type.' counted in bytes after an optional character' => ['pattern' => '/x?a(?:'.$type.'){2}/', 'rewrite' => '/x?a'.$type.'{2}/', 'subject' => $subject, 'options' => $default, 'lost' => ['10.49']];
        }

        // From 10.45 to 10.47, a class counted from none beside an optional character.
        yield 'a choice of characters counted from none, written as a class' => ['pattern' => '/x?abcd(?:e|f){0,2}/', 'rewrite' => '/x?abcd[ef]{0,2}/', 'subject' => 'abcd', 'options' => $default, 'lost' => ['10.47']];

        // From 10.45 to 10.49, a type counted under UTF where a choice comes first.
        yield 'a type counted under u after alternatives' => ['pattern' => '/(?:ab|b)(?:\w){2}/u', 'rewrite' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'options' => $default, 'lost' => ['10.49']];
        yield 'a type counted under u after a character repeated two or three times' => ['pattern' => '/b{2,3}(?:b)(?:\w){2}/u', 'rewrite' => '/b{2,3}b\w{2}/u', 'subject' => 'bbbaa', 'options' => $default, 'lost' => ['10.49']];
        yield 'a letter written twice before a count, under ui' => ['pattern' => '/(?:ab|b)[aa]\w{2}/ui', 'rewrite' => '/(?:ab|b)a\w{2}/ui', 'subject' => 'baaa', 'options' => $default, 'lost' => ['10.49']];
        yield 'an alternative written twice before a count, under u' => ['pattern' => '/(?:ab|a)(b|b)\w{2}/u', 'rewrite' => '/(?:ab|a)(b)\w{2}/u', 'subject' => 'abaa', 'options' => $default, 'lost' => ['10.49']];
    }

    /**
     * Oracle: the interpreter reads the two alike, and the JIT misreads the
     * pattern as written on some releases, and the rewrite on those and on
     * the ones that lose or invent a match.
     *
     * @param list<string> $lost    the releases whose JIT answers otherwise once rewritten (JitReadings)
     * @param list<string> $misread those that misread both
     */
    private function assertTheJitReadsOtherwise(string $pattern, string $rewrite, string $subject, array $lost = self::BEFORE_10_43, array $misread = []): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($read);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($rewrite), $subject));

        if (self::runsTheJit() && self::isKnownFor([...$lost, ...$misread])) {
            foreach ([[$pattern, $misread], [$rewrite, [...$lost, ...$misread]]] as [$run, $releases]) {
                $matches = JitInAFreshProcess::matches($run, $subject);
                $this->assertIsArray($matches, $run);
                $this->assertSame(self::runsOneOf($releases), $read !== $matches, $run.' on PCRE2 '.\PCRE_VERSION);
            }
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
