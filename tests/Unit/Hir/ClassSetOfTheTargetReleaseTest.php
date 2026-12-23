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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The set of a class is the one the target's release matches, where a
 * release changed what the class means, whatever release runs:
 *
 * - from PCRE2 10.45, "\p{Lu}", "\p{Ll}" and "\p{Lt}" match every cased
 *   letter under i, as "\p{L&}" does; before it, as written;
 * - from 10.43, "\w", "[[:word:]]" under UCP and "\p{Xwd}" take the
 *   non-spacing marks and the connector punctuation, "\u{301}" and
 *   "\u{203F}"; before it, the letters, the numbers and "_";
 * - from 10.43, "[[:xdigit:]]" under UCP takes the fullwidth hex digits,
 *   "\u{FF10}" and "\u{FF21}"; before it, the ASCII ones only.
 *
 * Engine: the characters each pattern matches, on PCRE2 10.42 (php:8.3),
 * 10.44 (php:8.4) and 10.50 (PHP 8.4 on macOS); the running engine checks
 * the rows of the releases it reads alike.
 */
final class ClassSetOfTheTargetReleaseTest extends TestCase
{
    protected function setUp(): void
    {
        StaticCaches::clear();
        ClassSetProvider::persistIn(null);
    }

    protected function tearDown(): void
    {
        StaticCaches::clear();
    }

    /**
     * @param list<int> $asked   the characters the row asks about
     * @param list<int> $matched those of them the release's engine matches
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_class_holds_the_characters_the_release_of_the_target_matches(string $pattern, PcreFeature $feature, string $pcre, array $asked, array $matched): void
    {
        $target = new PcreTarget(\PHP_VERSION_ID, $pcre);
        // Oracle: the running engine, where it reads the class as the
        // row's release does; PCRE2 before 10.40 refuses a name spelled
        // loosely.
        $runtime = PcreTarget::runtime();
        if ($runtime->supports($feature) === $target->supports($feature) && ($runtime->supports(PcreFeature::LoosePropertyNames) || !str_contains($pattern, '\p{ '))) {
            $this->assertSame($matched, self::taken($asked, static fn (int $codePoint): bool => 1 === preg_match($pattern, mb_chr($codePoint, 'UTF-8'))), 'Oracle: '.$pattern);
        }

        $regex = Regex::create(['cache' => null, 'pcre_version' => $pcre]);
        $hir = (new HirTranslator($target))->translate($regex->parse($pattern));
        $class = self::onlyClass($hir);
        $this->assertInstanceOf(ClassHir::class, $class, $pattern);
        $this->assertSame($matched, self::taken($asked, static fn (int $codePoint): bool => $class->set->contains($codePoint)), $pattern.' on PCRE2 '.$pcre);
    }

    /**
     * @return iterable<string, array{pattern: string, feature: PcreFeature, pcre: string, asked: list<int>, matched: list<int>}>
     */
    public static function provideClasses(): iterable
    {
        $rows = [
            'a capital property under i' => ['/\p{Lu}/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61, 0x1C5, 0x3C3, 0x21], [0x41], [0x41, 0x61, 0x1C5, 0x3C3]],
            'a capital property negated under i' => ['/\P{Lu}/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61, 0x1C5, 0x3C3, 0x21], [0x61, 0x1C5, 0x3C3, 0x21], [0x21]],
            'a small property negated by a caret under i' => ['/\p{^Ll}/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61, 0x21], [0x41, 0x21], [0x21]],
            'a capital property spelled loosely under i' => ['/\p{ l_u }/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61], [0x41], [0x41, 0x61]],
            'a small property in a class under i' => ['/[\p{Ll}\d]/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61, 0x35, 0x1C5, 0x21], [0x61, 0x35], [0x41, 0x61, 0x35, 0x1C5]],
            'a title property in a negated class under i' => ['/[^\p{Lt}x]/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x61, 0x78, 0x58, 0x1C5, 0x21], [0x61, 0x21], [0x21]],
            'a capital property under i without u' => ['/\p{Lu}/i', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61, 0x21], [0x41], [0x41, 0x61]],
            'a POSIX capital class under i' => ['/[[:upper:]]/iu', PcreFeature::CaselessCasePropertiesMatchCasedLetters, [0x41, 0x61], [0x41], [0x41]],
            'a word character' => ['/\w/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x5F, 0x301, 0x203F, 0x21], [0x61, 0x5F], [0x61, 0x5F, 0x301, 0x203F]],
            'a non-word character' => ['/\W/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x5F, 0x301, 0x203F, 0x21], [0x301, 0x203F, 0x21], [0x21]],
            'a word character in a class' => ['/[\w!]/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x203F, 0x21, 0x22], [0x61, 0x21], [0x61, 0x301, 0x203F, 0x21]],
            'a word character in a negated class' => ['/[^\w!]/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x21, 0x22], [0x301, 0x22], [0x22]],
            'a non-word character in a class' => ['/[\W\d]/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x35, 0x21], [0x301, 0x35, 0x21], [0x35, 0x21]],
            'a POSIX word class' => ['/[[:word:]]/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x203F, 0x21], [0x61], [0x61, 0x301, 0x203F]],
            'a negated POSIX word class' => ['/[[:^word:]]/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x203F, 0x21], [0x301, 0x203F, 0x21], [0x21]],
            'the word property' => ['/\p{Xwd}/u', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x203F, 0x21], [0x61], [0x61, 0x301, 0x203F]],
            'the word property under UTF without UCP' => ['/(*UTF)\p{Xwd}/', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0x21], [0x61], [0x61, 0x301]],
            'a word character under UTF without UCP' => ['/(*UTF)\w/', PcreFeature::UcpWordTakesMarksAndConnectors, [0x61, 0x301, 0xE9], [0x61], [0x61]],
            'a POSIX hex digit class' => ['/[[:xdigit:]]/u', PcreFeature::UcpHexDigitTakesFullwidthForms, [0x61, 0x46, 0x67, 0xFF10, 0xFF21, 0xFF47], [0x61, 0x46], [0x61, 0x46, 0xFF10, 0xFF21]],
            'a negated POSIX hex digit class' => ['/[[:^xdigit:]]/u', PcreFeature::UcpHexDigitTakesFullwidthForms, [0x61, 0x67, 0xFF10, 0xFF47], [0x67, 0xFF10, 0xFF47], [0x67, 0xFF47]],
            'a POSIX hex digit class in a negated class' => ['/[^[:xdigit:]x]/u', PcreFeature::UcpHexDigitTakesFullwidthForms, [0x61, 0x78, 0x67, 0xFF10, 0xFF47], [0x67, 0xFF10, 0xFF47], [0x67, 0xFF47]],
            'a POSIX hex digit class under UTF without UCP' => ['/(*UTF)[[:xdigit:]]/', PcreFeature::UcpHexDigitTakesFullwidthForms, [0x61, 0x67, 0xFF10], [0x61], [0x61]],
        ];
        foreach ($rows as $name => [$pattern, $feature, $asked, $before, $from]) {
            [$older, $newer] = PcreFeature::CaselessCasePropertiesMatchCasedLetters === $feature ? ['10.44', '10.45'] : ['10.42', '10.43'];
            yield $name.', on '.$older => ['pattern' => $pattern, 'feature' => $feature, 'pcre' => $older, 'asked' => $asked, 'matched' => $before];
            yield $name.', on '.$newer => ['pattern' => $pattern, 'feature' => $feature, 'pcre' => $newer, 'asked' => $asked, 'matched' => $from];
        }
    }

    /**
     * A class the running engine reads otherwise than the target's release,
     * and that the library does not read as members it knows, is not known:
     * a negated POSIX class beside another member, a class of bytes. Where
     * the running engine reads it as the release does, its set is the
     * engine's.
     *
     * @param list<int> $asked   the characters the row asks about
     * @param list<int> $matched those of them the release's engine matches
     */
    #[Test]
    #[DataProvider('provideClassesNotReadAsMembers')]
    public function test_a_class_the_target_reads_otherwise_and_not_read_as_members_is_not_known(string $pattern, PcreFeature $feature, string $pcre, array $asked, array $matched): void
    {
        $target = new PcreTarget(\PHP_VERSION_ID, $pcre);
        $alike = PcreTarget::runtime()->supports($feature) === $target->supports($feature);
        $regex = Regex::create(['cache' => null, 'pcre_version' => $pcre]);
        $class = self::onlyClass((new HirTranslator($target))->translate($regex->parse($pattern)));
        if (!$alike) {
            $this->assertNull($class, $pattern.' on PCRE2 '.$pcre);

            return;
        }

        // Oracle: the running engine, which reads the class as the row's
        // release does.
        $this->assertSame($matched, self::taken($asked, static fn (int $codePoint): bool => 1 === preg_match($pattern, mb_chr($codePoint, 'UTF-8'))), 'Oracle: '.$pattern);
        $this->assertInstanceOf(ClassHir::class, $class, $pattern);
        $this->assertSame($matched, self::taken($asked, static fn (int $codePoint): bool => $class->set->contains($codePoint)), $pattern.' on PCRE2 '.$pcre);
    }

    /**
     * @return iterable<string, array{pattern: string, feature: PcreFeature, pcre: string, asked: list<int>, matched: list<int>}>
     */
    public static function provideClassesNotReadAsMembers(): iterable
    {
        yield 'a negated POSIX word class beside a letter, on 10.42' => ['pattern' => '/[[:^word:]x]/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'asked' => [0x61, 0x78, 0x301, 0x21], 'matched' => [0x78, 0x301, 0x21]];
        yield 'a negated POSIX word class beside a letter, on 10.43' => ['pattern' => '/[[:^word:]x]/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'asked' => [0x61, 0x78, 0x301, 0x21], 'matched' => [0x78, 0x21]];
        yield 'a capital property beside a letter under i without u, on 10.44' => ['pattern' => '/[\p{Lu}x]/i', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.44', 'asked' => [0x41, 0x61, 0x58, 0x78, 0x21], 'matched' => [0x41, 0x58, 0x78]];
        yield 'a capital property beside a letter under i without u, on 10.45' => ['pattern' => '/[\p{Lu}x]/i', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.45', 'asked' => [0x41, 0x61, 0x58, 0x78, 0x21], 'matched' => [0x41, 0x61, 0x58, 0x78]];
    }

    /**
     * @param list<int>           $asked
     * @param callable(int): bool $takes
     *
     * @return list<int>
     */
    private static function taken(array $asked, callable $takes): array
    {
        $taken = [];
        foreach ($asked as $codePoint) {
            if ($takes($codePoint)) {
                $taken[] = $codePoint;
            }
        }

        return $taken;
    }

    private static function onlyClass(Hir $hir): ?ClassHir
    {
        while (!$hir instanceof ClassHir) {
            $children = $hir->children();
            if (1 !== \count($children)) {
                return null;
            }

            $hir = $children[0];
        }

        return $hir;
    }
}
