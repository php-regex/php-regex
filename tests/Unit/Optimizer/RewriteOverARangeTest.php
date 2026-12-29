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

use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Optimizer\RewriteOverARange;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rewrite made for one version holds on another where that one compiles
 * both patterns, its JIT finds with the second what it finds with the first,
 * and both write the same matches.
 */
final class RewriteOverARangeTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * Each with what the two find in some subjects, and what is left of the
     * pattern without the flags the rewrite drops where PCRE2 refuses it.
     *
     * @return iterable<string, array{original: string, rewrite: string, kinds: list<RewriteKind>, proven: bool, checked: bool, release: string, holds: bool, subjects: non-empty-array<string, array{int, int}>, refused: string|null}>
     */
    public static function provideRewrites(): iterable
    {
        $runtime = PcreTarget::runtime();
        $upper = $runtime->supports(PcreFeature::CasePairClassIsACaselessCharacter) && !$runtime->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase) ? 0 : 1;
        $long = str_repeat('a', 8_000);
        yield 'both compile and read alike' => ['original' => '/(?:a|b)c/', 'rewrite' => '/[ab]c/', 'kinds' => [RewriteKind::AlternationToClass], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => true, 'subjects' => ['bc' => [1, 1], 'cc' => [0, 0]], 'refused' => null];
        yield 'the rewrite finds less' => ['original' => '/(?:a|b)c/', 'rewrite' => '/ac/', 'kinds' => [RewriteKind::AlternationToClass], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subjects' => ['bc' => [1, 0]], 'refused' => null];
        yield 'the rewrite finds less, not proven nor checked' => ['original' => '/(?:a|b)c/', 'rewrite' => '/ac/', 'kinds' => [RewriteKind::AlternationToClass], 'proven' => false, 'checked' => false, 'release' => '10.44', 'holds' => false, 'subjects' => ['bc' => [1, 0]], 'refused' => null];
        yield 'a pattern too long to be compared, checked' => ['original' => '/(?:'.$long.')/', 'rewrite' => '/a{8000}/', 'kinds' => [RewriteKind::RunCounted], 'proven' => false, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subjects' => [$long => [1, 1], substr($long, 1) => [0, 0]], 'refused' => null];
        yield 'a pattern too long to be compared, not checked' => ['original' => '/(?:'.$long.')/', 'rewrite' => '/a{8000}/', 'kinds' => [RewriteKind::RunCounted], 'proven' => false, 'checked' => false, 'release' => '10.44', 'holds' => true, 'subjects' => [$long => [1, 1], substr($long, 1) => [0, 0]], 'refused' => null];
        yield 'one proven for the first version, not checked' => ['original' => '/(?:'.$long.')/', 'rewrite' => '/a{8000}/', 'kinds' => [RewriteKind::RunCounted], 'proven' => true, 'checked' => false, 'release' => '10.44', 'holds' => false, 'subjects' => [$long => [1, 1], substr($long, 1) => [0, 0]], 'refused' => null];
        yield 'a flag nothing reads, dropped' => ['original' => '/ab/s', 'rewrite' => '/ab/', 'kinds' => [RewriteKind::UnusedFlag], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => true, 'subjects' => ['ab' => [1, 1], 'a' => [0, 0]], 'refused' => null];
        yield 'a flag nothing reads, dropped beside a repeat the version misreads' => ['original' => '/[aA]{2}\d/s', 'rewrite' => '/[aA]{2}\d/', 'kinds' => [RewriteKind::UnusedFlag], 'proven' => true, 'checked' => true, 'release' => '10.39', 'holds' => true, 'subjects' => ['aa1' => [1, 1], 'aa' => [0, 0]], 'refused' => null];
        yield 'an i nothing reads, dropped from a repeat the version misreads without it' => ['original' => '/[aA]{2}/i', 'rewrite' => '/[aA]{2}/', 'kinds' => [RewriteKind::UnusedFlag], 'proven' => true, 'checked' => true, 'release' => '10.39', 'holds' => false, 'subjects' => ['aa' => [1, 1], 'AA' => [1, $upper], 'a' => [0, 0]], 'refused' => null];
        yield 'the same for a version that reads it' => ['original' => '/[aA]{2}/i', 'rewrite' => '/[aA]{2}/', 'kinds' => [RewriteKind::UnusedFlag], 'proven' => true, 'checked' => true, 'release' => '10.40', 'holds' => true, 'subjects' => ['aa' => [1, 1], 'AA' => [1, $upper], 'a' => [0, 0]], 'refused' => null];
        yield 'a backslash no one needs beside a class the interpreter misreads' => ['original' => '/x[\d\x{100}\x{3F4}-\x{520}]\%b/iu', 'rewrite' => '/x[\d\x{100}\x{3F4}-\x{520}]%b/iu', 'kinds' => [RewriteKind::Respelled], 'proven' => true, 'checked' => true, 'release' => '10.50', 'holds' => true, 'subjects' => ['x5%b' => [1, 1], 'x%b' => [0, 0]], 'refused' => null];
        yield 'a flag the dot reads, dropped' => ['original' => '/(?:a.c)/s', 'rewrite' => '/a.c/', 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::UnusedFlag], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subjects' => ["a\nc" => [1, 0], 'abc' => [1, 1]], 'refused' => null];
        yield 'a flag dropped that the pattern needs to compile' => ['original' => '/(?:a)b # (/x', 'rewrite' => '/ab/', 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::UnusedFlag], 'proven' => false, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subjects' => ['ab' => [1, 1], 'a' => [0, 0]], 'refused' => '/(?:a)b # (/'];
    }

    /**
     * @param list<RewriteKind>                        $kinds
     * @param non-empty-array<string, array{int, int}> $subjects
     */
    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_a_rewrite_holds_on_a_version_that_reads_it_as_the_pattern(string $original, string $rewrite, array $kinds, bool $proven, bool $checked, string $release, bool $holds, array $subjects, ?string $refused): void
    {
        foreach ($subjects as $subject => $found) {
            $this->assertSame($found, [preg_match($original, $subject), preg_match($rewrite, $subject)], substr($subject, 0, 10));
        }
        if (null !== $refused) {
            $this->assertFalse(EngineProbe::compiles($refused));
        }

        $this->assertSame($holds, RewriteOverARange::holds(new OptimizationResult($original, $rewrite, [], $kinds, $proven), [self::parser($release)], $checked));
    }

    /**
     * A version that refuses the pattern has no match of it to lose.
     */
    #[Test]
    public function test_a_version_that_does_not_compile_the_pattern_is_not_asked(): void
    {
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45'), EngineProbe::compiles('/(?[ [a] + [b] ])/'));
        if (PcreTarget::runtime()->pcreAtLeast('10.45')) {
            $this->assertSame([1, 0], [preg_match('/(?[ [a] + [b] ])/', 'b'), preg_match('/a/', 'b')]);
        }

        $rewrite = new OptimizationResult('/(?[ [a] + [b] ])/', '/a/', [], [RewriteKind::AlternationToClass], true);
        $this->assertTrue(RewriteOverARange::holds($rewrite, [self::parser('10.44')]));

        // The library asks the engine that runs what such a class holds.
        $this->requiresPcre2('10.45', 'An extended class');
        $this->assertFalse(RewriteOverARange::holds($rewrite, [self::parser('10.50')]));
    }

    /**
     * An extended class is read from PCRE2 10.45 on.
     */
    #[Test]
    public function test_a_rewrite_an_older_version_does_not_compile_does_not_hold_there(): void
    {
        $this->assertSame([1, 0], [preg_match('/a|b/', 'b'), preg_match('/a|b/', 'c')]);
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45'), EngineProbe::compiles('/(?[ [a] + [b] ])/'));

        $rewrite = new OptimizationResult('/a|b/', '/(?[ [a] + [b] ])/', [], [RewriteKind::AlternationToClass], true);
        $this->assertFalse(RewriteOverARange::holds($rewrite, [self::parser('10.44')]));

        // The library asks the engine that runs what such a class holds.
        $this->requiresPcre2('10.45', 'An extended class');
        $this->assertSame([1, 0], [preg_match('/(?[ [a] + [b] ])/', 'b'), preg_match('/(?[ [a] + [b] ])/', 'c')]);
        $this->assertTrue(RewriteOverARange::holds($rewrite, [self::parser('10.50')]));
    }

    /**
     * Up to PCRE2 10.42 each branch of a lookbehind has one length, the
     * branches of a group in it too. Nothing else is asked of a rewrite said
     * to drop a flag alone, whatever else it does.
     */
    #[Test]
    public function test_a_lookbehind_an_older_version_does_not_compile_does_not_hold_there(): void
    {
        [$pattern, $shorter] = ['/(?<=abc|abde)x/s', '/(?<=ab(?:c|de))x/'];
        $isCompiled = PcreTarget::runtime()->pcreAtLeast('10.43');
        $this->assertSame([true, $isCompiled], [EngineProbe::compiles($pattern), EngineProbe::compiles($shorter)]);
        foreach (['abcx' => 1, 'abdex' => 1, 'abdx' => 0] as $subject => $found) {
            $this->assertSame($found, preg_match($pattern, $subject), $subject);
            if ($isCompiled) {
                $this->assertSame($found, preg_match($shorter, $subject), $subject);
            }
        }

        foreach ([[RewriteKind::FactoredPrefix, RewriteKind::UnusedFlag], [RewriteKind::UnusedFlag]] as $kinds) {
            $rewrite = new OptimizationResult($pattern, $shorter, [], $kinds, false);
            $this->assertSame([false, true], [RewriteOverARange::holds($rewrite, [self::parser('10.42')]), RewriteOverARange::holds($rewrite, [self::parser('10.50')])]);
        }
    }

    /**
     * The JIT of the releases before 10.43 finds "1999" with the group and
     * not without it, whatever the interpreter does.
     */
    #[Test]
    public function test_a_rewrite_the_jit_of_a_version_misreads_does_not_hold_there(): void
    {
        $this->assertSame([1, 1], [preg_match('/(*NO_JIT)(?:19|1)(?:\d)+99/', '1999'), preg_match('/(*NO_JIT)(?:19|1)\d+99/', '1999')]);

        if (self::runsTheJit()) {
            $this->assertSame([1, PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace) ? 1 : 0], [preg_match(' /(?:19|1)(?:\d)+99/', '1999'), preg_match(' /(?:19|1)\d+99/', '1999')], 'PCRE2 '.\PCRE_VERSION);
        }

        $rewrite = new OptimizationResult('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', [], [RewriteKind::GroupRemoved], true);
        $this->assertFalse(RewriteOverARange::holds($rewrite, [self::parser('10.42')]));
        $this->assertFalse(RewriteOverARange::holds($rewrite, [self::parser('10.44'), self::parser('10.42')]));
        $this->assertTrue(RewriteOverARange::holds($rewrite, [self::parser('10.44'), self::parser('10.50')]));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/');
    }

    /**
     * PCRE2 10.34 to 10.39 look for the letter of "[aA]{2}" in the case
     * written first. The automata say so where they check the rewrite.
     */
    #[Test]
    public function test_a_case_a_version_does_not_look_for_counts_where_nothing_is_checked(): void
    {
        $isFound = PcreTarget::runtime()->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase) ? 1 : 0;
        $this->assertSame([1, $isFound], [preg_match('/[aA][aA]/', 'AA'), preg_match('/[aA]{2}/', 'AA')], 'PCRE2 '.\PCRE_VERSION);
        $this->assertSame([1, 1], [preg_match('/[aA][aA]/', 'aa'), preg_match('/[aA]{2}/', 'aa')]);

        $rewrite = new OptimizationResult('/[aA][aA]/', '/[aA]{2}/', [], [RewriteKind::RunCounted], false);
        foreach ([true, false] as $isChecked) {
            $this->assertFalse(RewriteOverARange::holds($rewrite, [self::parser('10.39')], $isChecked));
            $this->assertTrue(RewriteOverARange::holds($rewrite, [self::parser('10.40')], $isChecked));
        }
    }

    /**
     * A repeat such a version misreads as written excuses no other: the
     * pattern finds "AAcBBBB" on every release, the rewrite nothing on 10.34
     * to 10.39. What stands around it decides how it is read, so no rewrite
     * holds there, one that reads alike included.
     */
    #[Test]
    public function test_a_case_a_version_does_not_look_for_counts_beside_one_the_pattern_holds(): void
    {
        $isFound = PcreTarget::runtime()->supports(PcreFeature::RepeatedCasePairSoughtInEitherCase) ? 1 : 0;
        $this->assertSame([1, $isFound], [preg_match('/[aA]{2}[cd][bB][bB][bB][bB]/', 'AAcBBBB'), preg_match('/[aA]{2}[cd][bB]{4}/', 'AAcBBBB')], 'PCRE2 '.\PCRE_VERSION);
        $this->assertSame([$isFound, $isFound], [preg_match('/(?:x)[aA]{2}/', 'xAA'), preg_match('/x[aA]{2}/', 'xAA')], 'PCRE2 '.\PCRE_VERSION);
        $this->assertSame([1, 1], [preg_match('/(?:x)[aA]{2}/', 'xaa'), preg_match('/x[aA]{2}/', 'xaa')]);

        $added = new OptimizationResult('/[aA]{2}[cd][bB][bB][bB][bB]/', '/[aA]{2}[cd][bB]{4}/', [], [RewriteKind::RunCounted], false);
        $this->assertFalse(RewriteOverARange::holds($added, [self::parser('10.39')], false));
        $this->assertTrue(RewriteOverARange::holds($added, [self::parser('10.40')], false));

        // Another repeat of the class the pattern already repeats counts too.
        $this->assertSame([1, $isFound], [preg_match('/[aA]{2}[cd][aA][aA][aA][aA]/', 'AAcAAAA'), preg_match('/[aA]{2}[cd][aA]{4}/', 'AAcAAAA')], 'PCRE2 '.\PCRE_VERSION);
        $twice = new OptimizationResult('/[aA]{2}[cd][aA][aA][aA][aA]/', '/[aA]{2}[cd][aA]{4}/', [], [RewriteKind::RunCounted], false);
        $this->assertFalse(RewriteOverARange::holds($twice, [self::parser('10.39')], false));
        $this->assertTrue(RewriteOverARange::holds($twice, [self::parser('10.40')], false));

        $kept = new OptimizationResult('/(?:x)[aA]{2}/', '/x[aA]{2}/', [], [RewriteKind::GroupRemoved], false);
        $this->assertFalse(RewriteOverARange::holds($kept, [self::parser('10.39')], false));
        $this->assertTrue(RewriteOverARange::holds($kept, [self::parser('10.40')], false));

        $unchecked = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertSame('/[aA]{2}[cd][bB][bB][bB][bB]/', (new Optimizer(self::parser('10.39')))->optimize('/[aA]{2}[cd][bB][bB][bB][bB]/', $unchecked)->optimized);
        $this->assertSame('/[aA]{2}[cd][bB]{4}/', (new Optimizer(self::parser('10.40')))->optimize('/[aA]{2}[cd][bB][bB][bB][bB]/', $unchecked)->optimized);
    }

    /**
     * From PCRE2 10.34 on, a match starts on the character a class of the two
     * cases asserts, and the "A" it requires is looked for past it: none is
     * found in "A". The two branches assert none.
     */
    #[Test]
    public function test_a_character_a_version_looks_for_in_the_wrong_place_counts_unchecked(): void
    {
        if (self::runsAReleaseRead()) {
            $this->assertSame([1, PcreTarget::runtime()->pcreAtLeast('10.34') ? 0 : 1], [preg_match('/(?=a|A)b?A/', 'A'), preg_match('/(?=[aA])b?A/', 'A')], 'PCRE2 '.\PCRE_VERSION);
        }
        $this->assertSame([1, 1], [preg_match('/(?:a|A)b?A/', 'AA'), preg_match('/[aA]b?A/', 'AA')]);
        $this->assertSame([0, 0], [preg_match('/(?:a|A)b?A/', 'A'), preg_match('/[aA]b?A/', 'A')]);

        $asserted = new OptimizationResult('/(?=a|A)b?A/', '/(?=[aA])b?A/', [], [RewriteKind::AlternationToClass], false);
        $read = new OptimizationResult('/(?:a|A)b?A/', '/[aA]b?A/', [], [RewriteKind::AlternationToClass], false);
        foreach (['10.42', '10.44', '10.50'] as $release) {
            $this->assertFalse(RewriteOverARange::holds($asserted, [self::parser($release)], false), $release);
            $this->assertTrue(RewriteOverARange::holds($read, [self::parser($release)], false), $release);
        }
    }

    /**
     * Each with a rewrite the lowest version reads as the pattern, a subject
     * they part on, and the release of that version.
     *
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, reads: string, misreads: string}>
     */
    public static function provideRewritesALaterVersionMisreads(): iterable
    {
        yield 'a class the interpreter takes every byte for from 10.45' => ['pattern' => '/x(?!(?:\d|[\x{100}-\x{105}]|[\x{200}\x{202}\x{204}\x{206}\x{208}])b)ab/u', 'rewrite' => '/x(?![\d\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}\x{208}]b)ab/u', 'subject' => 'xab', 'reads' => '10.44', 'misreads' => '10.45'];
        yield 'a repeat made possessive before a mark from 10.43' => ['pattern' => '/^(?:\w)+\p{Mn}$/u', 'rewrite' => '/^\w+\p{Mn}$/u', 'subject' => "e\u{301}", 'reads' => '10.42', 'misreads' => '10.43'];
    }

    /**
     * The versions after the lowest are asked what it is asked, whether the
     * automata check the rewrite or not.
     */
    #[Test]
    #[DataProvider('provideRewritesALaterVersionMisreads')]
    public function test_a_rewrite_a_later_version_misreads_does_not_hold_there(string $pattern, string $rewrite, string $subject, string $reads, string $misreads): void
    {
        [$interpreted, $rewritten] = ['/(*NO_JIT)'.substr($pattern, 1), '/(*NO_JIT)'.substr($rewrite, 1)];
        if (self::runsAReleaseRead()) {
            $this->assertSame([1, PcreTarget::runtime()->pcreAtLeast($misreads) ? 0 : 1], [preg_match($interpreted, $subject), preg_match($rewritten, $subject)], 'PCRE2 '.\PCRE_VERSION);
        }
        $this->assertSame([0, 0], [preg_match($interpreted, 'x'), preg_match($rewritten, 'x')]);

        $made = new OptimizationResult($pattern, $rewrite, [], [RewriteKind::GroupRemoved], false);
        foreach ([true, false] as $isChecked) {
            $this->assertSame($rewrite, (new Optimizer(self::parser($reads)))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $isChecked))->optimized);
            $this->assertTrue(RewriteOverARange::holds($made, [self::parser($reads)], $isChecked));
            $this->assertFalse(RewriteOverARange::holds($made, [self::parser('10.50')], $isChecked));
            $this->assertSame($pattern, (new Optimizer(self::parser('10.50')))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $isChecked))->optimized);
        }
    }

    private static function parser(string $release): RegexParser
    {
        return RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]);
    }
}
