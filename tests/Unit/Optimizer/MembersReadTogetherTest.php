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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the members of a class match together, as the PCRE2 of the target
 * reads them: its tables of Unicode, which know fewer letters in an older
 * release, and the classes it misreads beside others.
 */
final class MembersReadTogetherTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * "\u{A7DC}" is a letter from Unicode 16 on, which PCRE2 reads from
     * 10.45: before, "\w" does not hold it, and the class that names it does.
     */
    #[Test]
    #[DataProvider('provideClassesOfALateLetter')]
    public function test_a_character_the_target_may_not_know_stays(string $pattern, string $shorter): void
    {
        $known = PcreTarget::runtime()->supports(PcreFeature::UnicodeSixteenTables);
        $this->assertSame(1, preg_match($pattern, "\u{A7DC}"));
        $this->assertSame($known ? 1 : 0, preg_match($shorter, "\u{A7DC}"));

        $this->assertSame($pattern, self::optimized($pattern, '10.42'));
        $this->assertSame($pattern, self::optimized($pattern, '10.44'));
        $this->assertSame($known ? $shorter : $pattern, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string}>
     */
    public static function provideClassesOfALateLetter(): iterable
    {
        yield 'beside a word character, by its number' => ['pattern' => '/^[\w\x{A7DC}]+$/u', 'shorter' => '/^\w+$/u'];
        yield 'beside every letter, as itself' => ['pattern' => "/^[\\p{L}\u{A7DC}]+\$/u", 'shorter' => '/^\p{L}+$/u'];
        yield 'beside every capital' => ['pattern' => '/^[a-z\p{Lu}\x{A7DC}]+$/u', 'shorter' => '/^[a-z\p{Lu}]+$/u'];
        yield 'beside every letter and digit' => ['pattern' => '/^[[:alnum:]\x{A7DC}-]+$/u', 'shorter' => '/^[[:alnum:]-]+$/u'];
    }

    /**
     * "\w" takes the marks that combine and the connectors from 10.43 on.
     */
    #[Test]
    #[DataProvider('provideMembersAWordCharacterTakesLater')]
    public function test_a_property_goes_where_the_target_holds_it_in_another(string $pattern, string $shorter, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors) ? 1 : 0, preg_match($shorter, $subject));

        $this->assertSame($pattern, self::optimized($pattern, '10.42'));
        $this->assertSame($shorter, self::optimized($pattern, '10.43'));
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideMembersAWordCharacterTakesLater(): iterable
    {
        yield 'the marks beside a type' => ['pattern' => '/^[\w\p{Mn}]+$/u', 'shorter' => '/^\w+$/u', 'subject' => "e\u{300}"];
        yield 'the connectors beside a property' => ['pattern' => '/^[\p{Xwd}\p{Pc}-]+$/u', 'shorter' => '/^[\p{Xwd}-]+$/u', 'subject' => "a\u{203F}b"];
    }

    /**
     * A letter every release reads as one goes for each of them.
     */
    #[Test]
    #[DataProvider('provideClassesOfAnOldLetter')]
    public function test_a_letter_every_release_knows_goes(string $pattern, string $shorter, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($shorter, $subject));
        $this->assertSame([0, 0], [preg_match($pattern, '+'), preg_match($shorter, '+')]);
        // The letters every release holds in its tables, and the Kelvin sign.
        foreach ([...range(0, 0x24F), 0x212A] as $codePoint) {
            $character = (string) mb_chr($codePoint, 'UTF-8');
            $this->assertSame(preg_match($pattern, $character), preg_match($shorter, $character), \sprintf('%s and %s on U+%04X.', $pattern, $shorter, $codePoint));
        }

        foreach (['10.40', '10.42', '10.50'] as $release) {
            $this->assertSame($shorter, self::optimized($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideClassesOfAnOldLetter(): iterable
    {
        yield 'a letter of Latin-1' => ['pattern' => '/^[\wé-]+$/u', 'shorter' => '/^[\w-]+$/u', 'subject' => 'é-'];
        yield 'letters of Latin Extended' => ['pattern' => '/^[\p{L}Ā-ſ-]+$/u', 'shorter' => '/^[\p{L}-]+$/u', 'subject' => 'œĀ-'];
        yield 'a letter whose other case is the Kelvin sign' => ['pattern' => '/^[\wk-]+$/iu', 'shorter' => '/^[\w-]+$/u', 'subject' => "K\u{212A}-"];
    }

    /**
     * With Unicode's properties, PCRE2 before 10.43 misreads "[:print:]"
     * beside another class under the JIT: two classes that stand apart are
     * not made one.
     */
    #[Test]
    #[DataProvider('provideAlternativesMisreadTogether')]
    public function test_classes_misread_together_stay_alternatives(string $pattern, string $merged, string $subject): void
    {
        $misread = self::runsTheJit() && !PcreTarget::runtime()->supports(PcreFeature::JitReadsPrintingClassesBesideAnother);
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame($misread ? 0 : 1, preg_match($merged, $subject));

        $this->assertSame($pattern, self::optimized($pattern, '10.42'));
        $this->assertSame($merged, self::optimized($pattern, '10.43'));
        // The option that takes out what says nothing has no part in it.
        $this->assertSame($pattern, (new Optimizer(self::parser('10.42')))->optimize($pattern, new OptimizerOptions(simplify: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, merged: string, subject: string}>
     */
    public static function provideAlternativesMisreadTogether(): iterable
    {
        yield 'two classes' => ['pattern' => '/^(?:[[:print:]]|[[:space:]^2])$/u', 'merged' => '/^[[:print:][:space:]]$/u', 'subject' => "\t"];
        yield 'a class and a type' => ['pattern' => '/^(?:[[:graph:]]|[\s\x00])$/u', 'merged' => '/^[[:graph:]\s\x00]$/u', 'subject' => "\t"];
    }

    /**
     * "\p{Any}" beside another property is dropped by PCRE2 from 10.45 on
     * without u: "[\p{L}\p{Any}]" is read as "[\p{L}]", which says less than
     * "\p{Any}" does.
     */
    #[Test]
    public function test_any_character_beside_a_property_stays(): void
    {
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::AnyAddsNothingBesideAProperty) ? 0 : 1, preg_match('/[\p{L}\p{Any}]/', '1'));
        $this->assertSame(1, preg_match('/\p{Any}/', '1'));

        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $this->assertSame('/[\p{L}\p{Any}]/', (new Optimizer(self::parser('10.45')))->optimize('/[\p{L}\p{Any}]/', $options)->optimized);
        }

        // Where the target reads the two together, the check of the result
        // still asks the running engine.
        $unchecked = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertSame('/\p{Any}/', (new Optimizer(self::parser('10.44')))->optimize('/[\p{L}\p{Any}]/', $unchecked)->optimized);
    }

    /**
     * Each range that looks like a slip asked every member whether another
     * range has a punctuation end.
     */
    #[Test]
    public function test_a_class_of_many_ranges_is_read_in_one_pass(): void
    {
        $class = static fn (int $size): string => '/['.str_repeat('a', $size).str_repeat('+-_', $size).']/';
        $this->assertSame(1, preg_match($class(10), 'a'));

        $optimizer = new Optimizer();
        $options = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertLinearTime(static function (int $size) use ($optimizer, $options, $class): void {
            $optimizer->optimize($class($size), $options);
        }, 3000, 'Ranges that look like slips');
    }

    private static function optimized(string $pattern, string $release): string
    {
        return (new Optimizer(self::parser($release)))->optimize($pattern)->optimized;
    }

    private static function parser(string $release): RegexParser
    {
        return RegexParser::create(['cache' => null, 'pcre_version' => $release]);
    }
}
