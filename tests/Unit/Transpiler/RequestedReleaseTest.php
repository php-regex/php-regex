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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pattern is written as the PCRE2 it is read for reads it, whatever engine
 * runs here: "\w" under u takes the combining marks and the connector
 * punctuation from 10.43, and "\p{Lu}" under i every cased letter from
 * 10.45. Each row is asked for on both sides of its release, so one of the
 * two is another release than the running one everywhere.
 */
final class RequestedReleaseTest extends TestCase
{
    /**
     * @param array{int, int}       $verdicts what PCRE2 says of the subject before the release, and from it
     * @param array{string, string} $written  what the target is given for each
     */
    #[Test]
    #[DataProvider('providePatternsTwoReleasesReadApart')]
    public function test_a_pattern_is_written_as_the_release_it_is_read_for_reads_it(string $pattern, string $subject, string $release, array $verdicts, string $dialect, array $written): void
    {
        $this->assertSame($verdicts[PcreTarget::runtime()->pcreAtLeast($release) ? 1 : 0], preg_match($pattern, $subject));

        $this->assertSame($written, array_map(static fn (string $asked): string => self::written($pattern, $dialect, $asked), [self::before($release), $release]));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, release: string, verdicts: array{int, int}, dialect: string, written: array{string, string}}>
     */
    public static function providePatternsTwoReleasesReadApart(): iterable
    {
        $later = ' never commits to what it matched: plain, this may go on to a later alternative. Write alternatives of which one at most matches from any place, as "a" for "a|ab".';
        // Before 10.43 a mark is no word character: "\w+" leaves it to the
        // second alternative, and the group gives nothing back that could match.
        $marks = ['pattern' => '/^(?>\w+|\p{M}-a)!/u', 'subject' => "\u{301}-a!", 'release' => '10.43', 'verdicts' => [1, 0]];
        yield 'an atomic group in JavaScript' => $marks + ['dialect' => 'javascript', 'written' => [
            '^(?:[\p{L}\p{N}_]+(?![\p{L}\p{N}_])|\p{M}-a)!',
            '^(?:[\p{L}\p{N}_\p{Mn}\p{Pc}]+(?![\p{L}\p{N}_\p{Mn}\p{Pc}])|(?![\p{L}\p{N}_\p{Mn}\p{Pc}])\p{M}-a)!',
        ]];
        yield 'an atomic group in Rust' => $marks + ['dialect' => 'rust', 'written' => ['^(?:[\p{L}\p{N}_]+|\p{M}-a)!', 'Atomic groups are not supported in Rust regex, which'.$later]];
        yield 'an atomic group in Go' => $marks + ['dialect' => 'go', 'written' => ['^(?:[\p{L}\p{N}_]+|\p{M}-a)!', 'Atomic groups are not supported in Go regexp, which'.$later]];
        yield 'a possessive quantifier that keeps nothing before 10.43' => ['pattern' => '/^\w++\p{Mn}/u', 'subject' => "a\u{301}", 'release' => '10.43', 'verdicts' => [1, 0], 'dialect' => 'javascript', 'written' => [
            '^[\p{L}\p{N}_]+\p{Mn}',
            '^[\p{L}\p{N}_\p{Mn}\p{Pc}]+(?![\p{L}\p{N}_\p{Mn}\p{Pc}])\p{Mn}',
        ]];
        yield 'a class listed in Python' => ['pattern' => '/^[\P{Pc}\w]/u', 'subject' => "\u{203F}", 'release' => '10.43', 'verdicts' => [0, 1], 'dialect' => 'python', 'written' => [
            '^[^\u203F\u2040\u2054\uFE33\uFE34\uFE4D-\uFE4F\uFF3F]',
            '^[\s\S]',
        ]];
        yield 'a caseless property in the pattern attribute' => ['pattern' => '/^\p{Lu}/i', 'subject' => 'a', 'release' => '10.45', 'verdicts' => [0, 1], 'dialect' => 'html_pattern', 'written' => [
            '(?:^\p{Lu})[\s\S]*',
            '(?:^[\p{Lu}a-z\xB5\xDF-\xF6\xF8-\xFF])[\s\S]*',
        ]];
    }

    /**
     * A class of "\w" leaves out the combining iota before 10.43, and
     * JavaScript takes it for the three letters it folds with.
     */
    #[Test]
    public function test_a_class_is_warned_of_as_the_release_it_is_read_for_reads_it(): void
    {
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0, preg_match('/^[\w-]$/iu', "\u{345}"));

        $warnings = array_map(static fn (string $release): array => self::for($release)->transpile('/^[\w-]$/iu', 'javascript')->warnings, ['10.42', '10.43']);

        $this->assertSame([
            ['Under /i and u JavaScript folds the case of what "[\w-]" holds, where PCRE does not: the two may differ on a subject that holds one of U+0345, U+0399, U+03B9 and U+1FBE.'],
            [],
        ], $warnings);
    }

    /**
     * The characters are those of the running tables, read as the release
     * asked for reads them, and the note names both.
     */
    #[Test]
    public function test_the_note_of_a_listed_class_names_the_release_that_reads_it(): void
    {
        $release = PcreTarget::runtime()->pcreVersion;
        $other = '10.44' === $release ? '10.46' : '10.44';
        $this->assertSame(1, preg_match('/^\p{Zl}$/u', "\u{2028}"));

        $result = self::for($other)->transpile('/\p{Zl}/u', 'python');

        $this->assertSame('[\u2028]', $result->pattern);
        $this->assertStringStartsWith('Wrote "\p{Zl}" as the characters PCRE2 '.$other.' takes for it, by the tables of PCRE2 '.$release, implode("\n", $result->notes));
    }

    private static function written(string $pattern, string $dialect, string $release): string
    {
        try {
            return self::for($release)->transpile($pattern, $dialect)->pattern;
        } catch (TranspileException $refused) {
            return explode("\n", $refused->getMessage())[0];
        }
    }

    private static function for(string $release): Regex
    {
        return Regex::create(['cache' => null, 'pcre_version' => $release]);
    }

    /**
     * The release before, "10.42" for "10.43".
     */
    private static function before(string $release): string
    {
        return '10.'.((int) substr($release, 3) - 1);
    }
}
