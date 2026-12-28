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
     * @return iterable<string, array{original: string, rewrite: string, kinds: list<RewriteKind>, proven: bool, checked: bool, release: string, holds: bool, subject: string, found: array{int, int}}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'both compile and read alike' => ['original' => '/(?:a|b)c/', 'rewrite' => '/[ab]c/', 'kinds' => [RewriteKind::AlternationToClass], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => true, 'subject' => 'bc', 'found' => [1, 1]];
        yield 'the rewrite finds less' => ['original' => '/(?:a|b)c/', 'rewrite' => '/ac/', 'kinds' => [RewriteKind::AlternationToClass], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subject' => 'bc', 'found' => [1, 0]];
        yield 'a pattern too long to be compared, checked' => ['original' => '/(?:'.str_repeat('a', 8_000).')/', 'rewrite' => '/a{8000}/', 'kinds' => [RewriteKind::RunCounted], 'proven' => false, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subject' => str_repeat('a', 8_000), 'found' => [1, 1]];
        yield 'a pattern too long to be compared, not checked' => ['original' => '/(?:'.str_repeat('a', 8_000).')/', 'rewrite' => '/a{8000}/', 'kinds' => [RewriteKind::RunCounted], 'proven' => false, 'checked' => false, 'release' => '10.44', 'holds' => true, 'subject' => str_repeat('a', 8_000), 'found' => [1, 1]];
        yield 'a flag nothing reads, dropped' => ['original' => '/ab/s', 'rewrite' => '/ab/', 'kinds' => [RewriteKind::UnusedFlag], 'proven' => true, 'checked' => true, 'release' => '10.44', 'holds' => true, 'subject' => 'ab', 'found' => [1, 1]];
        yield 'a flag dropped that the pattern needs to compile' => ['original' => '/(?:a)b # (/x', 'rewrite' => '/ab/', 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::UnusedFlag], 'proven' => false, 'checked' => true, 'release' => '10.44', 'holds' => false, 'subject' => 'ab', 'found' => [1, 1]];
    }

    /**
     * @param list<RewriteKind> $kinds
     * @param array{int, int}   $found
     */
    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_a_rewrite_holds_on_a_version_that_reads_it_as_the_pattern(string $original, string $rewrite, array $kinds, bool $proven, bool $checked, string $release, bool $holds, string $subject, array $found): void
    {
        $this->assertSame($found, [preg_match($original, $subject), preg_match($rewrite, $subject)]);

        $this->assertSame($holds, RewriteOverARange::holds(new OptimizationResult($original, $rewrite, [], $kinds, $proven), [self::parser($release)], $checked));
    }

    /**
     * A version that refuses the pattern has no match of it to lose.
     */
    #[Test]
    public function test_a_version_that_does_not_compile_the_pattern_is_not_asked(): void
    {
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
        $this->assertTrue(EngineProbe::compiles('/a|b/'));

        $rewrite = new OptimizationResult('/a|b/', '/(?[ [a] + [b] ])/', [], [RewriteKind::AlternationToClass], true);
        $this->assertFalse(RewriteOverARange::holds($rewrite, [self::parser('10.44')]));

        // The library asks the engine that runs what such a class holds.
        $this->requiresPcre2('10.45', 'An extended class');
        $this->assertSame([1, 0], [preg_match('/(?[ [a] + [b] ])/', 'b'), preg_match('/(?[ [a] + [b] ])/', 'c')]);
        $this->assertTrue(RewriteOverARange::holds($rewrite, [self::parser('10.50')]));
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

    private static function parser(string $release): RegexParser
    {
        return RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]);
    }
}
