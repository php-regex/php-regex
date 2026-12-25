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

use PHPRegex\Generator\ClassesOfTheTarget;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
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
    use LinearTimeAssertions;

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

    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_case_is_one_for_the_target_and_the_running_engine(string $pattern, PcreFeature $feature, string $pcre, string $alike): void
    {
        $parser = RegexParser::create(['cache' => null, 'pcre_version' => $pcre]);
        $cases = $parser->parse($pattern)->accept(new TestCaseGenerator($parser));
        self::assertTheWordsReadAsTheRelease($pattern, $feature, $pcre, $alike, array_values([...$cases['matching'], ...$cases['non_matching']]));

        foreach (['matching' => 1, 'non_matching' => 0] as $kind => $answer) {
            $this->assertNotSame([], $cases[$kind]);
            foreach ($cases[$kind] as $case) {
                $label = $pattern.' on PCRE2 '.$pcre.': '.json_encode($case, \JSON_THROW_ON_ERROR);
                $this->assertSame($answer, preg_match($pattern, $case), 'The running engine: '.$label);
                $this->assertSame($answer, preg_match($alike, $case), 'The target: '.$label);
            }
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
        yield 'the start of a word, on 10.42' => ['pattern' => '/^[[:<:]]\w+/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+/u'];
        yield 'the start of a word, on 10.43' => ['pattern' => '/^[[:<:]]\w+/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^[\p{L}\p{N}\p{Mn}\p{Pc}]+/u'];
        yield 'the start of a word alone, on 10.42' => ['pattern' => '/^[[:<:]]./u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]/u'];
        yield 'the end of a word, on 10.42' => ['pattern' => '/^.+[[:>:]]/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^.*[\p{L}\p{N}_](?![\p{L}\p{N}_])/u'];
        yield 'the end of a word, on 10.43' => ['pattern' => '/^.+[[:>:]]/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/^.*[\p{L}\p{N}\p{Mn}\p{Pc}](?![\p{L}\p{N}\p{Mn}\p{Pc}])/u'];
        yield 'a repeated start of a word, on 10.42' => ['pattern' => '/^[[:<:]]*\w+/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+/u'];
        yield 'a word boundary in a lookbehind, on 10.42' => ['pattern' => '/(?<=\bfoo)\d+/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/(?<=(?<![\p{L}\p{N}_])foo)\d+/u'];
        yield 'a word boundary in a lookbehind, on 10.43' => ['pattern' => '/(?<=\bfoo)\d+/u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'alike' => '/(?<=(?<![\p{L}\p{N}\p{Mn}\p{Pc}])foo)\d+/u'];
        yield 'after the whitespace PHP skips, on 10.42' => ['pattern' => "\n  /^[[:xdigit:]]+$/u", 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]+$/u'];
        // What is written for the target holds none of these delimiters.
        yield 'under "-", on 10.42' => ['pattern' => '-^\w+\b-u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        yield 'under "!", on 10.42' => ['pattern' => '!^\w+\b!u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        yield 'under "=", on 10.42' => ['pattern' => '=^\w+\b=u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        yield 'under "<>", on 10.42' => ['pattern' => '<^\w+\b>u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        yield 'under "()", on 10.42' => ['pattern' => '(^\w+\b)u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        yield 'under ":", on 10.42' => ['pattern' => ':^\w+\b:u', 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'alike' => '/^[\p{L}\p{N}_]+(?![\p{L}\p{N}_])/u'];
        // The control characters a pattern written again may be put between.
        $controls = implode('', array_map(chr(...), range(1, 8)));
        yield 'control characters under "/", on 10.42' => ['pattern' => '/^[[:xdigit:]]+'.$controls.'$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]+'.$controls.'$/u'];
        yield 'control characters under "/", on 10.43' => ['pattern' => '/^[[:xdigit:]]+'.$controls.'$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.43', 'alike' => '/^[0-9A-Fa-f'.$fullwidth.']+'.$controls.'$/u'];
        yield 'control characters under "-", on 10.42' => ['pattern' => '-^[[:xdigit:]]+'.$controls.'$-u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]+'.$controls.'$/u'];
        yield 'an escaped delimiter, on 10.42' => ['pattern' => '/^[[:xdigit:]]+\/$/u', 'feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'pcre' => '10.42', 'alike' => '/^[0-9A-Fa-f]+\/$/u'];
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
     * beside another member, and one in the lookaround a condition asks,
     * which the library does not write again. Nor does a pattern that
     * holds every delimiter it could be written again under. Where the
     * running engine reads it as the release does, it gives one. Engine:
     * what each pattern finds in the subject, on PCRE2 10.40 (php:8.2)
     * against 10.44 (php:8.4) and 10.50.
     *
     * @param int $before what a release before 10.43 finds in the subject, the ones from it finding the contrary
     */
    #[Test]
    #[DataProvider('provideClassesTheLibraryCannotRead')]
    public function test_a_class_the_target_reads_otherwise_and_the_library_cannot_read_gives_no_sample(string $pattern, string $subject, int $before): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.42']);
        $alike = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors) === $regex->target()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame($alike ? $before : 1 - $before, preg_match($pattern, $subject), 'Oracle: the running engine reads U+0301 as a word character from 10.43.');

        try {
            $sample = $regex->generate($pattern);
        } catch (SampleGenerationException $e) {
            $this->assertFalse($alike, 'Only an engine that reads the class otherwise gives no sample.');
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            $this->assertSame('No sample matching '.$pattern.' can be drawn: PCRE2 '.PcreTarget::runtime()->pcreVersion.', which runs, reads a class of it otherwise than PCRE2 10.42, and it cannot be written with the characters of that release.', $e->getMessage());

            return;
        }

        $this->assertTrue($alike);
        $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, before: int}>
     */
    public static function provideClassesTheLibraryCannotRead(): iterable
    {
        yield 'a negated POSIX class beside another member' => ['pattern' => '/^[[:^word:]x]$/u', 'subject' => "\u{301}", 'before' => 1];
        // PCRE2 10.42 reads no word character at U+0301: "!" alone matches.
        yield 'a word character a condition asks' => ['pattern' => '/^(?(?=\w)\x{301}|!)$/u', 'subject' => "\u{301}", 'before' => 0];
        yield 'a word character a condition inside a condition asks' => ['pattern' => '/^(?(?=(?(?=\w)\x{301}|!))[!\x{301}]|x)$/u', 'subject' => "\u{301}", 'before' => 0];
        yield 'a word boundary a condition asks' => ['pattern' => '/^(?(?!\b)\x{301}|a)/u', 'subject' => "\u{301}", 'before' => 1];

        // Every delimiter PHP reads but "-", which is the pattern's own and
        // stands in what is written for the release, "(?-i:".
        $delimiters = '';
        foreach ([...range(0x01, 0x08), ...range(0x0E, 0x1F), ...range(0x21, 0x7F)] as $byte) {
            $delimiters .= ctype_alnum(chr($byte)) || '-' === chr($byte) || '\\' === chr($byte) ? '' : chr($byte);
        }
        yield 'every delimiter it could be written again under' => ['pattern' => '-^\w\Q'.$delimiters.'\E$-u', 'subject' => "\u{301}".$delimiters, 'before' => 0];
    }

    /**
     * A condition is checked once, however many others it stands in: with
     * i in force and without, inside each of those, sixteen levels took
     * eight seconds and thirty would not have ended.
     */
    #[Test]
    public function test_conditions_inside_one_another_are_each_checked_once(): void
    {
        $nested = static fn (int $levels): string => '/^'.str_repeat('(?(?=', $levels).'a'.str_repeat(')a|b)', $levels).'\w$/u';
        $regex = Regex::create(['cache' => null, 'pcre_version' => PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors) ? '10.42' : '10.43']);
        $this->assertSame(1, preg_match($nested(16), 'aa'), 'Oracle: every condition holds before "a".');

        $this->assertLinearTime(static function (int $levels) use ($regex, $nested): void {
            ClassesOfTheTarget::written($regex->parse($nested($levels)), $nested($levels), $regex->target());
        }, 4, 'conditions inside one another');

        $sample = $regex->generate($nested(16));
        $this->assertSame(1, preg_match($nested(16), $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
    }

    /**
     * A condition every release reads alike is no reason to refuse.
     */
    #[Test]
    public function test_a_condition_the_target_reads_as_the_running_engine_does_gives_a_sample(): void
    {
        foreach (['/^(?(?=\p{L})a\w|!)$/u', '/^(a)?(?(1)\w|!)$/u', '/^(?(?=[[:alpha:]])a[[:xdigit:]]|!)$/u'] as $pattern) {
            $sample = Regex::create(['cache' => null, 'pcre_version' => '10.42'])->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample), $pattern.': '.json_encode($sample, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * From PCRE2 10.43 the word characters that are no letter, digit nor
     * underscore are the marks and the connectors, and before it there are
     * none: an engine older than that target has no character both match.
     */
    #[Test]
    public function test_a_class_with_no_member_on_the_running_engine_gives_no_sample(): void
    {
        $pattern = '/^a[^\W\p{L}\p{N}_]+$/u';
        $marks = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame($marks ? 1 : 0, preg_match($pattern, "a\u{301}"), 'Oracle: the running engine reads U+0301 as a word character from 10.43.');

        try {
            $samples = Regex::create(['cache' => null, 'pcre_version' => '10.43'])->generateDistinct($pattern, 24);
        } catch (SampleGenerationException $e) {
            $this->assertFalse($marks, 'Only an engine that reads no such character gives no sample.');
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);

            return;
        }

        $this->assertTrue($marks);
        $this->assertCount(24, $samples);
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
            $this->assertSame(1, preg_match('/^a(?:(?!_)[\p{Mn}\p{Pc}])+$/u', $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
        }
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
     * The running engine checks a string with the pattern as written past
     * the check for the target: the bytes the starts of that search may
     * read are counted with the others. A run of 40,000 letters and U+0301
     * matches for 10.42, and an engine that reads the mark as a word
     * character refuses it where it starts, then at every other start, each
     * reading the rest of the run: thirty-two such strings took 26 s.
     */
    #[Test]
    public function test_the_starts_of_a_long_string_only_the_target_matches_are_counted(): void
    {
        $pattern = '/[a-z]++(?!\w)\x{301}/u';
        $marks = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame($marks ? 0 : 1, preg_match($pattern, "aa\u{301}"), 'Oracle: the running engine reads U+0301 as a word character from 10.43.');

        try {
            $sample = Regex::create(['cache' => null, 'pcre_version' => '10.42'])->generate($pattern, 40000);
        } catch (SampleGenerationException $e) {
            $this->assertTrue($marks, 'Only an engine that reads the mark otherwise gives no sample.');
            $this->assertMatchesRegularExpression('/ The other starts of [1-9]\d* of the strings tried were not searched, as they may read more than 1073741824 bytes\.$/', $e->getMessage());

            return;
        }

        $this->assertFalse($marks);
        $this->assertSame(1, preg_match($pattern, $sample));
    }

    /**
     * PHP 8.1 (PCRE2 10.39) reads a script as its own characters, and an
     * engine from 10.40 with those of its extensions: U+30FC is of the
     * Common script, and extends Hiragana. The pattern is spelled again for
     * the target, and a sample is one the running engine matches as well,
     * with the pattern as it is written. PCRE2 10.40 to 10.42 alone have the
     * script by another name, and need that second check: from 10.43 the
     * characters of the class are written out.
     */
    #[Test]
    public function test_a_sample_past_a_script_is_matched_by_the_pattern_as_written(): void
    {
        $extensions = PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames);
        $this->assertSame($extensions ? 0 : 1, preg_match('/^(?!\p{Hiragana})[\x{30FC}b]$/u', "\u{30FC}"), 'Oracle.');
        $this->assertSame($extensions ? 0 : 1, preg_match('/^a?(?!\p{Hiragana})\x{30FC}$/u', "a\u{30FC}"), 'Oracle.');

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.39']);
        for ($seed = 1; $seed <= 16; $seed++) {
            $sample = (new SampleGenerator(seed: $seed, parser: $parser))->generate('/^(?!\p{Hiragana})[\x{30FC}b]$/u');
            $this->assertSame(1, preg_match('/^(?!\p{Hiragana})[\x{30FC}b]$/u', $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
        }

        if ($extensions) {
            $this->expectException(SampleGenerationException::class);
        }
        $this->assertSame(1, preg_match('/^a?(?!\p{Hiragana})\x{30FC}$/u', (new SampleGenerator(seed: 1, parser: $parser))->generate('/^a?(?!\p{Hiragana})\x{30FC}$/u')));
    }

    /**
     * A class that leaves out a script holds, for PHP 8.1, the characters
     * that only extend it, as U+3001 does Hiragana: a sample is drawn from
     * those both readings put in the class, U+A6F7 the first.
     */
    #[Test]
    public function test_a_class_without_a_script_is_drawn_from_what_both_put_in_it(): void
    {
        $pattern = '/^[^\P{P}\p{Hiragana}\x00-\x{2FFF}]{8}$/u';
        $extensions = PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames);
        $this->assertSame([$extensions ? 0 : 1, 1], [preg_match($pattern, str_repeat("\u{3001}", 8)), preg_match($pattern, str_repeat("\u{A6F7}", 8))], 'Oracle.');

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.39']);
        for ($seed = 1; $seed <= 10; $seed++) {
            $this->assertSame(1, preg_match($pattern, (new SampleGenerator(seed: $seed, parser: $parser))->generate($pattern)));
        }
    }

    /**
     * Each of two atoms side by side is read for the target: "\w\W"
     * matches "a" and U+0301 where the mark is no word character, before
     * 10.43.
     */
    #[Test]
    public function test_atoms_side_by_side_are_each_read_for_the_target(): void
    {
        foreach (['/^\w\W$/u' => '/^[\p{L}\p{N}_][^\p{L}\p{N}_]$/u', '/^\B\W\w$/u' => '/^[^\p{L}\p{N}_][\p{L}\p{N}_]$/u'] as $pattern => $alike) {
            $regex = Regex::create(['cache' => null, 'pcre_version' => '10.42']);
            foreach ([...$regex->generateDistinct($pattern, 24), "a\u{301}", "\u{301}a"] as $subject) {
                if (!PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors)) {
                    $this->assertSame(preg_match($pattern, $subject), preg_match($alike, $subject), 'Oracle: '.$pattern);
                }
            }

            $written = ClassesOfTheTarget::written($regex->parse($pattern), $pattern, $regex->target());
            $this->assertNotNull($written, $pattern);
            foreach (["a\u{301}", "\u{301}a", "\u{203F}!", '!a', 'a!', 'ab', '!!'] as $subject) {
                $this->assertSame(preg_match($alike, $subject), preg_match($written[0], $subject), $pattern.' for the target on '.json_encode($subject, \JSON_THROW_ON_ERROR));
                $this->assertSame(1 === preg_match($alike, $subject) && 1 === preg_match($pattern, $subject), 1 === preg_match($written[1], $subject) && 1 === preg_match($pattern, $subject), $pattern.' for both on '.json_encode($subject, \JSON_THROW_ON_ERROR));
            }
        }
    }

    /**
     * What is written for the target stays short: the letters of "\w" take
     * some 700 ranges, and each "\b" is written with them four times, where
     * PCRE2 refuses a pattern past 64K code units and the parser one past
     * 100,000 bytes.
     */
    #[Test]
    #[DataProvider('provideOrdinaryPatterns')]
    public function test_a_pattern_with_several_word_boundaries_and_classes_is_checked(string $pattern): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.42']);

        $sample = $regex->generate($pattern);
        $this->assertSame(1, preg_match($pattern, $sample), json_encode($sample, \JSON_THROW_ON_ERROR));
        $nearMiss = $regex->generateNearMiss($pattern);
        $this->assertSame(0, preg_match($pattern, $nearMiss), json_encode($nearMiss, \JSON_THROW_ON_ERROR));

        $written = ClassesOfTheTarget::written($regex->parse($pattern), $pattern, $regex->target());
        $this->assertNotNull($written);
        foreach ($written as $text) {
            $this->assertLessThan(5000, \strlen($text));
            $this->assertSame(1, preg_match($text, $sample));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideOrdinaryPatterns(): iterable
    {
        yield 'words between boundaries' => ['pattern' => '/\bfoo\b \bbar\b \bbaz\b/u'];
        yield 'many words' => ['pattern' => '/^\w+'.str_repeat(' \w+', 15).'$/u'];
        yield 'word characters beside others' => ['pattern' => '/^[\w.-]+@(?:[\w-]+\.)+[\w-]+[^\w.]\W[\W_][^\W_]$/u'];
        yield 'starts and ends of words' => ['pattern' => '/[[:<:]]\w+[[:>:]]\W\B\W[[:<:]]\w+[[:>:]]/u'];
    }

    /**
     * Classes no short text writes, together past what the parser reads,
     * give no sample: a sample nothing checks for the target would be a
     * guess.
     */
    #[Test]
    public function test_a_pattern_too_long_once_written_for_the_target_gives_no_sample(): void
    {
        $pattern = '/^'.str_repeat('[\p{Lu}\p{Lo}]', 40).'$/iu';
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.44']);
        $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: the pattern itself is read.');
        $alike = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters) === $regex->target()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);

        try {
            $sample = $regex->generate($pattern);
        } catch (SampleGenerationException $e) {
            $this->assertFalse($alike, 'Only an engine that reads the class otherwise gives no sample.');
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            $this->assertSame('No sample matching '.$pattern.' can be drawn: PCRE2 '.PcreTarget::runtime()->pcreVersion.', which runs, reads a class of it otherwise than PCRE2 10.44, and the pattern is too long once written with the characters of that release.', $e->getMessage());

            return;
        }

        $this->assertTrue($alike);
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
