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
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Patterns whose sample asks more than a draw of each piece on its own: a
 * class the usual characters all stand outside, a possessive repeat that
 * leaves nothing to what follows it, a "\K" that moves the start of the
 * match past its end, a lookbehind nested in another, word boundaries
 * between drawn pieces, substring scans, and a "(*ACCEPT)" in a called
 * group. Each row names a subject the engine matches, so the pattern is
 * known to have a sample on the engine that runs.
 */
final class SampleOfHardPatternsTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    private const SEEDS = 20;

    #[Test]
    #[DataProvider('provideHardPatterns')]
    public function test_every_seed_draws_a_sample_the_engine_matches(string $pattern, string $matched): void
    {
        $this->requiresCompile($pattern);
        if (false === @preg_match($pattern, $matched) && \PREG_INTERNAL_ERROR === preg_last_error()) {
            // A match whose start a "\K" moved past its end may be answered
            // with an internal error, as the PHP 8.6 linked to Ubuntu 26.04's
            // PCRE2 10.46 answers it: no sample can be checked there, and the
            // generator returns none, whether the engine gave up on the
            // samples it drew or matched none of them.
            $this->expectException(SampleGenerationException::class);
            $this->expectExceptionMessageMatches('/the engine gave up checking|^No sample matching '.preg_quote($pattern, '/').' was found: the pattern may match nothing/');

            (new SampleGenerator(seed: 1))->generate($pattern);
        }

        $this->assertSame(1, preg_match($pattern, $matched), 'The engine matches the known subject.');

        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('seed %d drew %s', $seed, json_encode($sample, \JSON_INVALID_UTF8_SUBSTITUTE)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string}>
     */
    public static function provideHardPatterns(): iterable
    {
        yield 'a class every letter, mark, number, punctuation, symbol and separator stands outside' => [
            'pattern' => '/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u',
            'matched' => "\f",
        ];
        yield 'a class of a few control bytes' => [
            'pattern' => '/[^\x07-\x0D\x1B\x20-\xFF]/',
            'matched' => "\x00",
        ];
        yield 'bytes: a class that holds no ASCII character' => ['pattern' => '/^[^\x00-\x7f]$/', 'matched' => "\x80"];
        yield 'bytes: a class that holds no ASCII character, written as a POSIX class' => ['pattern' => '/^[^[:ascii:]]$/', 'matched' => "\x80"];
        yield 'bytes: a class that holds no ASCII character, between literals' => ['pattern' => '/^a[^\x00-\x7f]b$/', 'matched' => "a\x80b"];
        yield 'bytes: a class that holds no ASCII character, three times' => ['pattern' => '/^[^\x00-\x7f]{3}$/', 'matched' => "\x80\xe9\xff"];
        yield 'bytes: a class that holds no printable character and no space' => ['pattern' => '/^[^ -~\s]$/', 'matched' => "\x80"];
        yield 'bytes: a class of the last bytes' => ['pattern' => '/^[^\x00-\xe1]$/', 'matched' => "\xe2"];
        yield 'bytes: a class of the one byte that starts a character of two' => ['pattern' => '/^[^\x00-\xc2\xc4-\xff]$/', 'matched' => "\xc3"];
        yield 'possessive repeats, each followed by what it cannot take' => [
            'pattern' => '{@tentative-return-type.*?[\s]function ([^(]++)[^)]++\)\s*+:\s*+([^\n;\{]++)}s',
            'matched' => '@tentative-return-type function f(int $a): int',
        ];
        yield 'a keep in a called group, past the end of the match' => [
            'pattern' => '/(?(DEFINE)(?<sneaky>b\K))a(?=(?&sneaky))/',
            'matched' => 'ab',
        ];
        yield 'a keep called from a lookahead ten characters on' => [
            'pattern' => '/(?=.{10}(?1))x(\K){0}/',
            'matched' => 'x1234567890',
        ];
        yield 'a keep called from a scan of a group a lookahead captured' => [
            'pattern' => '/(?=.{10}(.))(*scs:(1)(?2))x(\K){0}/',
            'matched' => 'x1234567890',
        ];
        yield 'a lookbehind at the start of a group, inside a lookbehind' => [
            'pattern' => '/(?<=ab((?<=...)cd))./',
            'matched' => 'ZabcdX',
        ];
        yield 'a word three times, found by a non-atomic lookahead' => [
            'pattern' => '/\A(*napla:.*\b(\w++))(?>.*?\b\1\b){3}/',
            'matched' => 'word1 word3 word1 word2 word3 word2 word2 word1 word3 word4',
        ];
        yield 'a word three times, found by a non-atomic lookahead written short' => [
            'pattern' => '/\A(?*.*\b(\w++))(?>.*?\b\1\b){3}/',
            'matched' => 'word1 word3 word1 word2 word3 word2 word2 word1 word3 word4',
        ];
        yield 'a reference to what a scan captured' => [
            'pattern' => '/(?<XX>[a-z]++)##(*scan_substring:(\'XX\').*(..)$)\2/',
            'matched' => '##abcd##abcd##cd##',
        ];
        yield 'a scan inside a scan' => [
            'pattern' => '/([a-zA-Z]+)(*scs:(1).*?(?<ABC>[A-Z]+)(*scan_substring:(\'ABC\').*(.)\3))#+/',
            'matched' => 'xAAb#',
        ];
        yield 'a scan that looks behind the group it reads' => [
            'pattern' => '/[A-Z]{3}([A-Z]++)#(*scs:(1)(?<=BC)XY)#/',
            'matched' => 'ABCXY##AKCXY##',
        ];
        yield 'an accept in a group a lookahead calls' => [
            'pattern' => '/(?1)c(?(DEFINE)((?=(a|(*ACCEPT))(?2)x)ab))/',
            'matched' => 'abc',
        ];
        yield 'a word boundary after a branch that may break it' => [
            'pattern' => '/^(?:a|-)\b-$/',
            'matched' => 'a-',
        ];
        yield 'a word boundary after a set that holds no character to keep it' => [
            'pattern' => '/^[a-z]?\ba$/',
            'matched' => 'a',
        ];
        yield 'a word boundary after a set repeated no time' => [
            'pattern' => '/^(?:-|a)[a-z-]{0}\ba$/',
            'matched' => '-a',
        ];
        yield 'a scan of a group that stands after more text than a repeat counts' => [
            'pattern' => '/^(?:x{300}){300}(ab)(*scs:(1)ab)$/',
            'matched' => str_repeat('x', 90000).'ab',
        ];
    }

    /**
     * The two classes have a sample no usual character is: the engine is
     * asked which characters they hold, and a seed draws the same one.
     */
    #[Test]
    #[DataProvider('provideClassesOfUnusualCharacters')]
    public function test_a_class_of_unusual_characters_draws_one_of_them_on_a_seed(string $pattern, string $expected): void
    {
        $this->assertSame(1, preg_match($pattern, $expected));

        $this->assertSame($expected, (new SampleGenerator(seed: 1))->generate($pattern));
        $this->assertSame($expected, (new SampleGenerator(seed: 1))->generate($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideClassesOfUnusualCharacters(): iterable
    {
        yield 'under u' => ['pattern' => '/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u', 'expected' => "\x01"];
        yield 'bytes' => ['pattern' => '/[^\x07-\x0D\x1B\x20-\xFF]/', 'expected' => "\x05"];
    }

    /**
     * A possessive repeat of one character set gives nothing back: the
     * character after it lies outside the set. The tree alone draws it so,
     * with no engine to draw it again: "abc" then a letter never matched
     * "/[a-z]++[a-z0-9]/".
     */
    #[Test]
    #[DataProvider('providePossessiveRepeats')]
    public function test_the_character_after_a_possessive_repeat_lies_outside_its_set(string $pattern, string $matched, string $refused): void
    {
        $this->assertSame(1, preg_match($pattern, $matched));
        $this->assertSame(0, preg_match($pattern, $refused));

        $tree = RegexParser::create(['cache' => null])->parse($pattern);
        for ($seed = 1; $seed <= 40; $seed++) {
            $sample = $tree->accept(new SampleGenerator(seed: $seed));

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('seed %d drew %s', $seed, $sample));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string, refused: string}>
     */
    public static function providePossessiveRepeats(): iterable
    {
        yield 'a set then a wider set' => ['pattern' => '/^[a-z]++[a-z0-9]$/', 'matched' => 'ab1', 'refused' => 'abc'];
        yield 'digits then a word character' => ['pattern' => '/^\d*+\w$/', 'matched' => '12a', 'refused' => '123'];
        yield 'a repeat that ends a group' => ['pattern' => '/^(?:x[a-c]++)[a-d]$/', 'matched' => 'xabd', 'refused' => 'xabc'];
        yield 'a negated set then another' => ['pattern' => '/^[^(]++[^)]$/', 'matched' => 'ab(', 'refused' => 'abc'];
        yield 'a counted repeat short of its most' => ['pattern' => '/^[a-c]{1,9}+[a-d]$/', 'matched' => 'abd', 'refused' => 'abc'];
        yield 'under i' => ['pattern' => '/^[a-c]++[a-d]$/i', 'matched' => 'aBD', 'refused' => 'abC'];
        yield 'under u' => ['pattern' => '/^\p{Ll}++\pL$/u', 'matched' => 'éàÜ', 'refused' => 'éàü'];
        yield 'a literal after it' => ['pattern' => '/^a++b$/', 'matched' => 'aab', 'refused' => 'aaa'];
        yield 'a group of one set' => ['pattern' => '/^(?:\W)++\X\X$/', 'matched' => '!ab', 'refused' => '!!a'];
        yield 'a capturing group of one set' => ['pattern' => '/^(\W)++\X\X$/', 'matched' => '!ab', 'refused' => '!?a'];
        yield 'a group under its own flag' => ['pattern' => '/^(?i:[a-c])++[a-d]$/', 'matched' => 'aBd', 'refused' => 'abC'];
        yield 'a greedy repeat alone in an atomic group' => ['pattern' => '/^(?>[a-c]+)[a-d]$/', 'matched' => 'abd', 'refused' => 'abc'];
        yield 'a greedy repeat of a group alone in an atomic group' => ['pattern' => '/^(?>(?:\W)+)\X\X$/', 'matched' => '!ab', 'refused' => '!!a'];
    }

    /**
     * The pattern matches the twenty-six letters and nothing less: each of
     * its twenty-six lookaheads asks for a letter no later one may repeat,
     * which no draw of one lookahead at a time finds.
     */
    #[Test]
    public function test_the_pangram_pattern_has_no_sample(): void
    {
        $pattern = '/^(?=.*(?=(([A-Z]).*(?(1)\1)))(?!.+\2)){26}/i';
        $this->assertSame(1, preg_match($pattern, 'abcdefghijklmnopqrstuvwxyz'));
        $this->assertSame(0, preg_match($pattern, 'abcdefghijklmnopqrstuvwxy'));

        try {
            (new SampleGenerator(seed: 1))->generate($pattern);
            self::fail('A sample was given for the pangram pattern.');
        } catch (SampleGenerationException $e) {
            $this->assertSame(ErrorCode::GenerateNoMatch, $e->errorCode);
            $this->assertSame('No sample matching '.$pattern.' was found: the pattern may match nothing, or its assertions ask for more than the samples give.', $e->getMessage());
        }
    }
}
