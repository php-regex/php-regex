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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where the target's release reads a class otherwise than the running
 * engine, a sample holds characters both match, and a near miss
 * characters both refuse:
 *
 * - from PCRE2 10.45, "\p{Lu}", "\p{Ll}" and "\p{Lt}" match every cased
 *   letter under i, as "\p{L&}" does; before it, as written;
 * - from 10.43, "\w" under UCP takes the non-spacing marks and the
 *   connector punctuation, "[[:xdigit:]]" the fullwidth hex digits.
 *
 * Each row writes what the release matches in words every release reads
 * alike. Engine: those words against the class, on PCRE2 10.42 (php:8.3),
 * 10.44 (php:8.4) and 10.50 (PHP 8.4 on macOS); the running engine checks
 * them where it reads the class as the row's release does.
 */
final class SampleOfATargetClassTest extends TestCase
{
    /**
     * Characters on either side of each change.
     */
    private const PROBES = ['a', 'A', 'x', 'X', 'g', '5', '_', '!', "\u{1C5}", "\u{3C3}", "\u{301}", "\u{203F}", "\u{FF10}", "\u{FF21}", "\u{FF47}"];

    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_sample_holds_characters_the_target_and_the_running_engine_both_match(string $pattern, PcreFeature $feature, string $pcre, string $alike): void
    {
        $samples = Regex::create(['cache' => null, 'pcre_version' => $pcre])->generateDistinct($pattern, 24);
        self::assertTheWordsReadAsTheRelease($pattern, $feature, $pcre, $alike, $samples);

        foreach ($samples as $sample) {
            $label = $pattern.' on PCRE2 '.$pcre.': '.json_encode($sample, \JSON_THROW_ON_ERROR);
            $this->assertSame(1, preg_match($pattern, $sample), 'The running engine: '.$label);
            $this->assertSame(1, preg_match($alike, $sample), 'The target: '.$label);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, feature: PcreFeature, pcre: string, alike: string}>
     */
    public static function provideClasses(): iterable
    {
        $fullwidth = '\x{FF10}-\x{FF19}\x{FF21}-\x{FF26}\x{FF41}-\x{FF46}';
        yield 'POSIX hex digits, on 10.42' => ['pattern' => '/^[[:xdigit:]]+$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]+$/u'];
        yield 'POSIX hex digits, on 10.43' => ['pattern' => '/^[[:xdigit:]]+$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.43', 'alike' => '/^[0-9A-Fa-f'.$fullwidth.']+$/u'];
        yield 'word characters in a class, on 10.42' => ['pattern' => '/^[\w!]+$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_!]+$/u'];
        yield 'word characters in a class, on 10.43' => ['pattern' => '/^[\w!]+$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^[\p{L}\p{N}\p{Mn}\p{Pc}!]+$/u'];
        yield 'non-word characters, on 10.42' => ['pattern' => '/^\W+$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[^\p{L}\p{N}_]+$/u'];
        yield 'non-word characters, on 10.43' => ['pattern' => '/^\W+$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^[^\p{L}\p{N}\p{Mn}\p{Pc}]+$/u'];
        yield 'a word boundary after word characters, on 10.42' => ['pattern' => '/^\w+\b/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        yield 'a word boundary after word characters, on 10.43' => ['pattern' => '/^\w+\b/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^[\p{L}\p{N}\p{Mn}\p{Pc}]+(?![\p{L}\p{N}\p{Mn}\p{Pc}])/u'];
        yield 'no word boundary after a letter, on 10.42' => ['pattern' => '/^a\B./u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^a[\p{L}\p{N}_]/u'];
        yield 'no word boundary after a letter, on 10.43' => ['pattern' => '/^a\B./u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^a[\p{L}\p{N}\p{Mn}\p{Pc}]/u'];
        yield 'word characters but letters, digits and the underscore, on 10.43' => ['pattern' => '/^a[^\W\p{L}\p{N}_]+$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^a(?:(?!_)[\p{Mn}\p{Pc}])+$/u'];
        yield 'POSIX hex digits in a DEFINE, on 10.42' => ['pattern' => '/^(?(DEFINE)(?<h>[[:xdigit:]]))(?&h)+$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]+$/u'];
        yield 'capitals under i, on 10.44' => ['pattern' => '/^\p{Lu}+$/iu', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.44', 'alike' => '/^\p{Lu}+$/u'];
        yield 'capitals under i, on 10.45' => ['pattern' => '/^\p{Lu}+$/iu', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.45', 'alike' => '/^\p{L&}+$/u'];
        yield 'no small letter nor x under i, on 10.44' => ['pattern' => '/^[^\p{Ll}x]+$/iu', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.44', 'alike' => '/^(?:(?!\p{Ll})[^xX])+$/u'];
        yield 'no small letter nor x under i, on 10.45' => ['pattern' => '/^[^\p{Ll}x]+$/iu', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.45', 'alike' => '/^(?:(?!\p{L&})[^xX])+$/u'];
    }

    #[Test]
    #[DataProvider('provideNearMisses')]
    public function test_a_near_miss_holds_characters_the_target_and_the_running_engine_both_refuse(string $pattern, PcreFeature $feature, string $pcre, string $alike): void
    {
        $nearMisses = Regex::create(['cache' => null, 'pcre_version' => $pcre])->generateNearMisses($pattern, 16);
        self::assertTheWordsReadAsTheRelease($pattern, $feature, $pcre, $alike, $nearMisses);

        foreach ($nearMisses as $nearMiss) {
            $label = $pattern.' on PCRE2 '.$pcre.': '.json_encode($nearMiss, \JSON_THROW_ON_ERROR);
            $this->assertSame(0, preg_match($pattern, $nearMiss), 'The running engine: '.$label);
            $this->assertSame(0, preg_match($alike, $nearMiss), 'The target: '.$label);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, feature: PcreFeature, pcre: string, alike: string}>
     */
    public static function provideNearMisses(): iterable
    {
        yield 'a POSIX hex digit, on 10.42' => ['pattern' => '/^[[:xdigit:]]$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]$/u'];
        yield 'a POSIX hex digit, on 10.43' => ['pattern' => '/^[[:xdigit:]]$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.43', 'alike' => '/^[0-9A-Fa-f\x{FF10}-\x{FF19}\x{FF21}-\x{FF26}\x{FF41}-\x{FF46}]$/u'];
        yield 'a non-word character, on 10.42' => ['pattern' => '/^\W$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[^\p{L}\p{N}_]$/u'];
        yield 'a non-word character, on 10.43' => ['pattern' => '/^\W$/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^[^\p{L}\p{N}\p{Mn}\p{Pc}]$/u'];
        yield 'a capital under i, on 10.44' => ['pattern' => '/^\p{Lu}$/iu', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.44', 'alike' => '/^\p{Lu}$/u'];
        yield 'a capital under i, on 10.45' => ['pattern' => '/^\p{Lu}$/iu', 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.45', 'alike' => '/^\p{L&}$/u'];
    }

    /**
     * A class the target reads otherwise, whose characters the library
     * cannot tell for that release, gives no sample: a negated POSIX class
     * beside another member. Where the running engine reads it as the
     * release does, it gives one.
     */
    #[Test]
    public function test_a_class_the_target_reads_otherwise_and_the_library_cannot_read_gives_no_sample(): void
    {
        $pattern = '/^[[:^word:]x]$/u';
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.42']);
        $alike = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors) === $regex->target()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);

        try {
            $sample = $regex->generate($pattern);
        } catch (SampleGenerationException $e) {
            $this->assertFalse($alike, 'Only an engine that reads the class otherwise gives no sample.');
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            $this->assertSame('No sample matching /^[[:^word:]x]$/u can be drawn: PCRE2 '.PcreTarget::runtime()->pcreVersion.', which runs, reads a class of it otherwise than PCRE2 10.42, whose characters for that release are not known.', $e->getMessage());

            return;
        }

        $this->assertTrue($alike);
        $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
    }

    /**
     * Before PCRE2 10.43 a word character under UCP is a letter, a digit
     * or the underscore: a class of the other word characters has no
     * member. Engine: of every code point, PCRE2 10.42 (php:8.3) matches
     * none against "/^[^\W\p{L}\p{N}_]$/u", 10.44 (php:8.4) 1994 and 10.50
     * 2068. An engine that reads the class otherwise does not give the
     * sample it would draw.
     */
    #[Test]
    public function test_a_class_with_no_member_on_the_target_gives_no_sample(): void
    {
        $pattern = '/^a[^\W\p{L}\p{N}_]/u';
        $marks = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame($marks ? 1 : 0, preg_match($pattern, "a\u{301}"), 'Oracle: the running engine reads U+0301 as a word character from 10.43.');

        try {
            $sample = Regex::create(['cache' => null, 'pcre_version' => '10.42'])->generate($pattern);
        } catch (SampleGenerationException $e) {
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);

            return;
        }

        $this->fail('A sample PCRE2 10.42 does not match: '.json_encode($sample, \JSON_THROW_ON_ERROR));
    }

    /**
     * A string the target matches and the running engine refuses is no
     * sample. Engine: "/^a\b\x{301}/u" matches "a" and U+0301 on PCRE2
     * 10.42 (php:8.3), where the mark is no word character, and not on
     * 10.44 (php:8.4) nor 10.50.
     */
    #[Test]
    public function test_a_string_only_the_target_matches_is_no_sample(): void
    {
        $pattern = '/^a\b\x{301}/u';
        $marks = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame($marks ? 0 : 1, preg_match($pattern, "a\u{301}"), 'Oracle: the running engine reads U+0301 as a word character from 10.43.');

        try {
            $sample = Regex::create(['cache' => null, 'pcre_version' => '10.42'])->generate($pattern);
        } catch (SampleGenerationException $e) {
            $this->assertTrue($marks, 'Only an engine that reads the mark otherwise gives no sample.');
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);

            return;
        }

        $this->assertFalse($marks);
        $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
    }

    /**
     * Oracle: where the running engine reads the class as the release
     * does, it matches the words written for the release on the strings
     * drawn and on characters either side of each change, as the class.
     *
     * @param list<string> $drawn
     */
    private static function assertTheWordsReadAsTheRelease(string $pattern, PcreFeature $feature, string $pcre, string $alike, array $drawn): void
    {
        if (PcreTarget::runtime()->supports($feature) !== (new PcreTarget(\PHP_VERSION_ID, $pcre))->supports($feature)) {
            return;
        }

        foreach ([...$drawn, ...self::PROBES] as $subject) {
            self::assertSame(preg_match($pattern, $subject), preg_match($alike, $subject), 'Oracle: '.$alike.' reads '.json_encode($subject, \JSON_THROW_ON_ERROR).' as '.$pattern.' on PCRE2 '.$pcre);
        }
    }
}
