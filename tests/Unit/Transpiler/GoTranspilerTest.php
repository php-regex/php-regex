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

use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\WrittenPatternOracle;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\LinearTime\LinearTimeEngine;
use PHPRegex\Transpiler\Target\LinearTime\LinearTimePrinter;
use PHPRegex\Transpiler\TranspileContext;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A PCRE pattern written for Go's regexp package. Each pattern below is
 * run by the transpiler oracle in Go 1.24 on the subjects preg_match() is
 * run on, the matches and the groups compared.
 */
final class GoTranspilerTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;
    use WrittenPatternOracle;

    private const SPELLED = 'Spelled /i out: each letter is written with every case it matches, as [aA]. Without u PCRE folds the ASCII letters alone, where Go regexp folds Unicode; under u both do, and "(?i)" is written.';

    /**
     * The rows verified against a newer PCRE2 than the floor: "{,3}" is
     * "{0,3}" from PCRE2 10.43, and the text "{,3}" before.
     */
    private const NEWER_RELEASES = ['10.43' => ['/a{,3}/']];

    #[Test]
    public function test_a_pattern_is_a_raw_string_and_a_must_compile_call(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^\d{4}-\d{2}-\d{2}$/D', 'go');

        $this->assertSame(Dialect::Go, $result->dialect);
        $this->assertSame('^\d{4}-\d{2}-\d{2}$', $result->pattern);
        $this->assertSame('', $result->flags);
        $this->assertSame('`^\d{4}-\d{2}-\d{2}$`', $result->literal);
        $this->assertSame('regexp.MustCompile(`^\d{4}-\d{2}-\d{2}$`)', $result->constructor);
        $this->assertSame([], $result->warnings);
        $this->assertSame(['Applied /D: "$" is written for the end of the subject alone.'], $result->notes);
    }

    /**
     * Go has no regex literal and no flag argument: the flags the engine
     * reads are written before the pattern.
     */
    #[Test]
    #[DataProvider('provideFlags')]
    public function test_the_flags_are_written_before_the_pattern(string $pattern, string $flags, string $literal): void
    {
        $result = Regex::create(['cache' => null])->transpile($pattern, 'go');

        $this->assertSame($flags, $result->flags);
        $this->assertSame($literal, $result->literal);
    }

    /**
     * @return iterable<string, array{pattern: string, flags: string, literal: string}>
     */
    public static function provideFlags(): iterable
    {
        yield 'no flag' => ['pattern' => '/ab+c/', 'flags' => '', 'literal' => '`ab+c`'];
        yield 'm' => ['pattern' => '/^a$/m', 'flags' => 'm', 'literal' => '`(?m)^a$`'];
        yield 's' => ['pattern' => '/a.b/su', 'flags' => 's', 'literal' => '`(?s)a.b`'];
        yield 'i under u' => ['pattern' => '/straße/iu', 'flags' => 'i', 'literal' => '`(?i)straße`'];
        yield 'i, m and s under u' => ['pattern' => '/^a.b/imsu', 'flags' => 'ims', 'literal' => '`(?ims)^a.b`'];
        // Go reads UTF-8 whatever the flags: u names nothing to write.
        yield 'u alone' => ['pattern' => '/été/u', 'flags' => '', 'literal' => '`été`'];
    }

    #[Test]
    public function test_the_flags_applied_while_printing_are_noted(): void
    {
        $regex = Regex::create(['cache' => null]);

        $ungreedy = $regex->transpile('/<.+>/Uu', 'go');
        $this->assertSame('`<.+?>`', $ungreedy->literal);
        $this->assertSame(['Applied /U (ungreedy): greedy and lazy quantifiers were swapped.'], $ungreedy->notes);

        $extended = $regex->transpile("/a # one\n b/x", 'go');
        $this->assertSame('`ab`', $extended->literal);
        $this->assertSame(['Dropped comments during transpilation.', 'Applied /x (extended mode): whitespace and comments were removed during compilation.'], $extended->notes);

        // Oracle: /S changes nothing since PHP 7.3.
        $this->assertSame(1, preg_match('/ab+c/S', 'xabbc'));
        $studied = $regex->transpile('/ab+c/S', 'go');
        $this->assertSame('`ab+c`', $studied->literal);
        $this->assertSame(['Dropped /S: PHP has ignored it since 7.3, under PCRE2.'], $studied->notes);
    }

    #[Test]
    public function test_a_flag_go_cannot_carry_is_refused(): void
    {
        $this->assertSame([1, 0], [preg_match('/a/J', 'a'), preg_match('/a/J', 'b')]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Unsupported PCRE flag(s) for Go: J.');

        Regex::create(['cache' => null])->transpile('/a/J', 'go');
    }

    /**
     * A raw string leaves the backslashes alone and cannot hold a back
     * quote: a pattern with one is an interpreted string.
     */
    #[Test]
    public function test_a_pattern_holding_a_back_quote_is_an_interpreted_string(): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame('`a"b\d`', $regex->transpile('/a"b\d/', 'go')->literal);

        $result = $regex->transpile('/a`"b\d/', 'go');
        $this->assertSame('a`"b\d', $result->pattern);
        $this->assertSame('"a`\"b\\\\d"', $result->literal);
        $this->assertSame('regexp.MustCompile("a`\"b\\\\d")', $result->constructor);
    }

    /**
     * Each construct is written in the syntax Go reads, which PCRE reads
     * as well: PCRE finds the same with the pattern written.
     */
    #[Test]
    #[DataProvider('provideSyntax')]
    public function test_the_syntax_is_written_as_go_reads_it(string $pattern, string $subject, string $match, string $expected): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);
        // Oracle: what PCRE finds with the source, and with the pattern written.
        $this->assertSame($match, $this->pcreMatch($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $expected, [$subject]);

        $this->assertSame($expected, Regex::create(['cache' => null])->transpile($pattern, 'go')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, match: string, expected: string}>
     */
    public static function provideSyntax(): iterable
    {
        yield 'groups' => ['pattern' => '/(a)(?:b)(?<n>c)/', 'subject' => 'xabc', 'match' => 'abc', 'expected' => '(a)(?:b)(?P<n>c)'];
        yield 'a group named as Python does' => ['pattern' => '/(?P<year>\d{4})-(?P<month>\d{2})/', 'subject' => 'on 2024-05', 'match' => '2024-05', 'expected' => '(?P<year>\d{4})-(?P<month>\d{2})'];
        yield 'an alternation with an empty branch' => ['pattern' => '/a|b|/', 'subject' => 'c', 'match' => '', 'expected' => 'a|b|'];
        yield 'lazy quantifiers' => ['pattern' => '/a{2,3}?b+?c*?/', 'subject' => 'aaabbc', 'match' => 'aaab', 'expected' => 'a{2,3}?b+?c*?'];
        yield 'a delimiter that needs no escape' => ['pattern' => '/a\/b/', 'subject' => 'a/b', 'match' => 'a/b', 'expected' => 'a/b'];
        yield 'another delimiter' => ['pattern' => '#a/b#', 'subject' => 'a/b', 'match' => 'a/b', 'expected' => 'a/b'];
        yield 'escaped metacharacters' => ['pattern' => '/a\.b\$/', 'subject' => 'a.b$', 'match' => 'a.b$', 'expected' => 'a\.b\$'];
        yield 'a quoted run' => ['pattern' => '/\Qa.b\E/', 'subject' => 'axb a.b', 'match' => 'a.b', 'expected' => 'a\.b'];
        // An empty run yields no byte to write on every PHP: str_split() gives [""] for "" on PHP 8.1.
        yield 'an empty quoted run' => ['pattern' => '/a\Q\Eb/', 'subject' => 'xab', 'match' => 'ab', 'expected' => 'ab'];
        yield 'braces that count nothing' => ['pattern' => '/a{,}/', 'subject' => 'a{,}', 'match' => 'a{,}', 'expected' => 'a\{,\}'];
        yield 'an open lower bound' => ['pattern' => '/a{,3}/', 'subject' => 'aaaa', 'match' => 'aaa', 'expected' => 'a{0,3}'];
        yield 'class metacharacters' => ['pattern' => '/[a\-b\]^]/', 'subject' => 'x^', 'match' => '^', 'expected' => '[a\-b\]\^]'];
        yield 'what Rust reads as a class operation' => ['pattern' => '/[&~]/', 'subject' => 'x~', 'match' => '~', 'expected' => '[\&\~]'];
        yield 'control characters' => ['pattern' => '/\cA\e\0\012/', 'subject' => "\x01\x1B\x00\n", 'match' => "\x01\x1B\x00\n", 'expected' => '\x01\x1B\x00\n'];
        yield 'code points' => ['pattern' => '/\x41\x{1F600}/u', 'subject' => "A\u{1F600}", 'match' => "A\u{1F600}", 'expected' => '\x41\x{1F600}'];
        yield 'subject anchors' => ['pattern' => '/\Aa\z/', 'subject' => 'a', 'match' => 'a', 'expected' => '\Aa\z'];
        yield 'a POSIX class without u' => ['pattern' => '/[[:alpha:][:^digit:]]+/', 'subject' => 'ab-1', 'match' => 'ab-', 'expected' => '[[:alpha:][:^digit:]]+'];
        yield 'a comment' => ['pattern' => '/a(?#note)b/', 'subject' => 'ab', 'match' => 'ab', 'expected' => 'ab'];
        yield 'an option set inside a group, which ends with it' => ['pattern' => '/(?:(?i)a)b/', 'subject' => 'xAb', 'match' => 'Ab', 'expected' => '(?:[aA])b'];
        yield 'an empty quoted run under an option' => ['pattern' => '/a(?i)\Q\E/u', 'subject' => 'xa', 'match' => 'a', 'expected' => 'a'];
        yield 'a class under an option set in the pattern' => ['pattern' => '/(?i)[a]/u', 'subject' => 'xA', 'match' => 'A', 'expected' => '(?i:[a])'];
        yield 'letters between runs of digits, caseless' => ['pattern' => '/12a34b5/i', 'subject' => 'x12A34b5', 'match' => '12A34b5', 'expected' => '12[aA]34[bB]5'];
        yield 'a digit and a letter by their codes, caseless' => ['pattern' => '/\x31\x41/i', 'subject' => 'x1a', 'match' => '1a', 'expected' => '\x31[\x41\x61]'];
        yield 'control bytes and a delete as they stand in the pattern' => ['pattern' => "/a\x7F~ \x01b/", 'subject' => "a\x7F~ \x01b", 'match' => "a\x7F~ \x01b", 'expected' => 'a\x7F~ \x01b'];
        yield 'a vertical tab and a form feed' => ['pattern' => '/\x0B\x0C/', 'subject' => "\v\f", 'match' => "\v\f", 'expected' => '\x0B\f'];
        yield 'the last code point of a byte and the first past it' => ['pattern' => '/\x{FF}\x{100}/u', 'subject' => "\u{FF}\u{100}", 'match' => "\u{FF}\u{100}", 'expected' => '\xFF\x{100}'];
    }

    /**
     * Without u PCRE reads "\d", "\w" and "\b" in ASCII, as Go does. Its
     * "\s" takes the vertical tab, which Go's leaves out and "[[:space:]]"
     * takes.
     */
    #[Test]
    public function test_the_types_are_ascii_without_u(): void
    {
        // Oracle: the vertical tab is a space to PCRE.
        $this->assertSame(1, preg_match('/^\s$/', "\v"));

        $regex = Regex::create(['cache' => null]);
        $this->assertSame('^[\w.\-]+@[\w\-]+\.[a-z]{2,}$', $regex->transpile('/^[\w.-]+@[\w-]+\.[a-z]{2,}$/D', 'go')->pattern);
        $this->assertSame('\bcat\b\d+\B', $regex->transpile('/\bcat\b\d+\B/', 'go')->pattern);

        $spaces = $regex->transpile('/\s+[\s,]/', 'go');
        $this->assertSame('[[:space:]]+[[:space:],]', $spaces->pattern);
        $this->assertSame(['Wrote \s as a POSIX class: PCRE takes the vertical tab for a space, which Go\'s \s leaves out.'], $spaces->notes);

        $this->assertSame('[[:^space:]]', $regex->transpile('/\S/', 'go')->pattern);
    }

    /**
     * Under u PHP compiles with UCP: "\d", "\s" and "\w" read Unicode,
     * where Go's stay ASCII, and are written by what they take.
     */
    #[Test]
    public function test_the_types_are_written_out_under_u(): void
    {
        // Oracle: an Arabic-Indic digit, a no-break space and a letter with an accent.
        $this->assertSame([1, 1, 1], [preg_match('/^\d$/u', '٣'), preg_match('/^\s$/u', "\u{A0}"), preg_match('/^\w$/u', 'é')]);

        $regex = Regex::create(['cache' => null]);
        $word = self::word();

        $this->assertSame('\p{Nd}+\P{Nd}', $regex->transpile('/\d+\D/u', 'go')->pattern);
        $this->assertSame('^['.$word.']+$', $regex->transpile('/^\w+$/Du', 'go')->pattern);
        $this->assertSame('[^'.$word.']', $regex->transpile('/\W/u', 'go')->pattern);
        $this->assertSame('['.$word.'.\-]+', $regex->transpile('/[\w.-]+/u', 'go')->pattern);
        $this->assertSame('[\t-\r \x85\xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]', $regex->transpile('/\s/u', 'go')->pattern);
        $this->assertSame('[^\t-\r \x85\xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]', $regex->transpile('/\S/u', 'go')->pattern);
    }

    #[Test]
    public function test_the_spaces_pcre_names_are_classes(): void
    {
        $regex = Regex::create(['cache' => null]);

        $horizontal = $regex->transpile('/\h+/u', 'go');
        $this->assertSame('[\t \xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]+', $horizontal->pattern);
        $this->assertSame(['Converted \h to character class.'], $horizontal->notes);

        $this->assertSame('[\n-\r\x85\x{2028}\x{2029}]', $regex->transpile('/\v/u', 'go')->pattern);
    }

    /**
     * Without u PCRE folds the ASCII letters alone, where Go's "(?i)" folds
     * "k" with the Kelvin sign and "s" with the long s: case is spelled.
     */
    #[Test]
    public function test_case_is_spelled_out_without_u(): void
    {
        // Oracle: three bytes of a Kelvin sign are not a "k" to PCRE without u.
        $this->assertSame(0, preg_match('/^k$/i', "\u{212A}"));

        $regex = Regex::create(['cache' => null]);

        $word = $regex->transpile('/colou?r-9/i', 'go');
        $this->assertSame('[cC][oO][lL][oO][uU]?[rR]-9', $word->pattern);
        $this->assertSame('', $word->flags);
        $this->assertSame([self::SPELLED], $word->notes);

        $this->assertSame('[0-9A-Fa-f]+', $regex->transpile('/[a-f0-9]+/i', 'go')->pattern);
        $this->assertSame('[^A-Ca-c]', $regex->transpile('/[^a-c]/i', 'go')->pattern);
        $this->assertSame('[\x6B\x4B]', $regex->transpile('/\x6B/i', 'go')->pattern);
        $this->assertSame('[aA][bB]', $regex->transpile('/(?i)ab/', 'go')->pattern);
        $this->assertSame('a(?:[bB])c', $regex->transpile('/a(?i:b)c/', 'go')->pattern);
    }

    /**
     * Without u a caseless class is written with the bytes PCRE takes for
     * it, one that takes every byte past ASCII by the ASCII it leaves out,
     * and a letter by its code with its other case beside it.
     */
    #[Test]
    #[DataProvider('provideCaselessSpellings')]
    public function test_a_caseless_spelling_takes_the_bytes_pcre_takes(string $pattern, string $expected): void
    {
        // Oracle: what PCRE finds in each of the 256 bytes, with the source
        // and with the pattern written.
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $expected, array_map(\chr(...), range(0x00, 0xFF)));

        $result = Regex::create(['cache' => null])->transpile($pattern, 'go');
        $this->assertSame($expected, $result->pattern);
        $this->assertSame([self::SPELLED], $result->notes);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideCaselessSpellings(): iterable
    {
        yield 'every byte but the first' => ['pattern' => '/[^\x00]/i', 'expected' => '[^\x00]'];
        yield 'every byte but the last of ASCII' => ['pattern' => '/[^\x7F]/i', 'expected' => '[^\x7F]'];
        yield 'a tilde' => ['pattern' => '/[~a]/i', 'expected' => '[Aa\~]'];
        yield 'a closing bracket' => ['pattern' => '/[\]a]/i', 'expected' => '[A\]a]'];
        yield 'a form feed' => ['pattern' => '/[\fa]/i', 'expected' => '[\fAa]'];
        yield 'a letter by its code' => ['pattern' => '/\x41/i', 'expected' => '[\x41\x61]'];
    }

    /**
     * Go reads "\xE9" as the character "é", which no single byte is in a
     * UTF-8 text.
     */
    #[Test]
    #[DataProvider('provideCaselessClassesOfSomeBytes')]
    public function test_a_caseless_class_of_some_bytes_is_refused(string $pattern): void
    {
        // Oracle: "é" is one character of the set under u, and no byte of the set without.
        $this->assertSame(0, preg_match('/^'.substr($pattern, 1, -2).'$/i', 'é'));
        $this->assertSame(1, preg_match('/^'.substr($pattern, 1, -2).'$/iu', 'é'));

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('A byte above 0x7F has no equivalent in this target, which reads characters, not bytes: without the u flag PCRE matches that byte alone. Add u.');

        Regex::create(['cache' => null])->transpile($pattern, 'go');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideCaselessClassesOfSomeBytes(): iterable
    {
        yield 'every byte but the first past ASCII' => ['pattern' => '/[^\x80]/i'];
        yield 'every byte but the last' => ['pattern' => '/[^\xFF]/i'];
        yield 'a byte past ASCII, which has no other case' => ['pattern' => '/[\xE9]/i'];
    }

    /**
     * Without u PCRE takes a byte where Go takes a character: a set that
     * takes a byte past ASCII is warned of.
     */
    #[Test]
    #[DataProvider('provideSetsPastAscii')]
    public function test_a_set_that_takes_a_byte_past_ascii_is_warned_of_without_u(string $pattern, string $text): void
    {
        // Oracle: without u the set takes one of the two bytes of "é".
        $this->assertSame(0, preg_match('/^'.substr($pattern, 1, -1).'$/', 'é'));

        $this->assertSame([\sprintf('Without the u flag "%s" at offset 0 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.', $text)], Regex::create(['cache' => null])->transpile($pattern, 'go')->warnings);
    }

    /**
     * @return iterable<string, array{pattern: string, text: string}>
     */
    public static function provideSetsPastAscii(): iterable
    {
        yield 'a dot' => ['pattern' => '/./', 'text' => '.'];
        yield 'a type' => ['pattern' => '/\S/', 'text' => '\S'];
        yield 'a negated class' => ['pattern' => '/[^a]/', 'text' => '[^a]'];
        yield 'a property' => ['pattern' => '/\pL/', 'text' => '\pL'];
    }

    /**
     * PHP reads the modifier x given twice as x once: a space in a class is
     * still a space, where the inline "(?xx)" would leave it out.
     */
    #[Test]
    #[DataProvider('provideLinearTimeDialects')]
    public function test_a_class_spelled_under_x_given_twice_keeps_its_space(string $dialect): void
    {
        // Oracle: PHP's "xx" keeps the space of the class, as "x" does.
        $this->assertSame(1, preg_match('/\A[ a]\z/ixx', ' '));
        $this->assertSame(1, preg_match('/\A[ a]\z/ix', ' '));

        $this->assertSame('\A[ Aa]\z', Regex::create(['cache' => null])->transpile('/\A[ a]\z/ixx', $dialect)->pattern);
    }

    /**
     * @return iterable<string, array{dialect: string}>
     */
    public static function provideLinearTimeDialects(): iterable
    {
        yield 'Go' => ['dialect' => 'go'];
        yield 'Rust' => ['dialect' => 'rust'];
    }

    /**
     * Under u PCRE folds Unicode, as Go does: "(?i)" is written, for the
     * pattern or around the item an inline option governs.
     */
    #[Test]
    public function test_case_is_the_engines_under_u(): void
    {
        // Oracle: under u the Kelvin sign is a "k".
        $this->assertSame(1, preg_match('/^k$/iu', "\u{212A}"));

        $regex = Regex::create(['cache' => null]);

        $this->assertSame('`(?i)k[a-c]x`', $regex->transpile('/k[a-c]x/iu', 'go')->literal);
        $this->assertSame('`a(?:(?i:b))c`', $regex->transpile('/a(?i:b)c/u', 'go')->literal);
        $this->assertSame('`(?i)a(?:(?-i:b))c`', $regex->transpile('/a(?-i:b)c/iu', 'go')->literal);
        $this->assertSame('`(?i)\x6B`', $regex->transpile('/\x6B/iu', 'go')->literal);
    }

    /**
     * PCRE folds the case of a letter and of a range, never of "\w" or of
     * a property, which Go's "(?i)" folds too: those are written outside
     * it.
     */
    #[Test]
    public function test_a_property_is_kept_out_of_the_case_folding(): void
    {
        // Oracle: /i gives "\p{Ll}"-free properties no second case.
        $this->assertSame(0, preg_match('/^\p{Greek}$/iu', 'a'));

        $regex = Regex::create(['cache' => null]);

        $this->assertSame('`(?i)a(?-i:\p{L})`', $regex->transpile('/a\p{L}/iu', 'go')->literal);
        $this->assertSame('`(?i)(?-i:[a'.self::word().'])`', $regex->transpile('/[a\w]/iu', 'go')->literal);
        $this->assertSame('`(?i)(?:[a]|(?-i:[\p{Nd}]))`', $regex->transpile('/[a\p{Nd}]/iu', 'go')->literal);
        $this->assertSame('`(?i)(?:[kz]|(?-i:[\p{N}\p{Nd}]))`', $regex->transpile('/[\p{N}\p{Nd}kz]/iu', 'go')->literal);
        $this->assertSame('`(?i)x(?-i:[\p{L}1])y`', $regex->transpile('/x[\p{L}1]y/iu', 'go')->literal);
        $this->assertSame('[\p{N}k]', $regex->transpile('/[\p{N}k]/u', 'go')->pattern);
    }

    #[Test]
    public function test_properties_are_named_as_go_names_them(): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame('\p{L}\P{N}\P{Lu}', $regex->transpile('/\p{L}\P{N}\p{^Lu}/u', 'go')->pattern);
        // Go names no cased letter: it is one of three categories.
        $this->assertSame('[\p{Lu}\p{Ll}\p{Lt}]', $regex->transpile('/\p{L&}/u', 'go')->pattern);
        $this->assertSame('[^\p{Lu}\p{Ll}\p{Lt}]', $regex->transpile('/\P{L&}/u', 'go')->pattern);
        $this->assertSame('[\p{Lu}\p{Ll}\p{Lt}\p{Nd}]', $regex->transpile('/[\p{L&}\d]/u', 'go')->pattern);
    }

    /**
     * Go names no unassigned character before 1.25, and its "\p{C}" holds
     * them from 1.25 and not before. PCRE's "\p{C}" is what none of the
     * six other categories takes, and its "\p{Cn}" what neither they nor
     * the controls, the formats, the private use and the surrogates take:
     * each is written by what it leaves out, and its complement by those.
     * Nothing written holds Go's own "\p{C}".
     */
    #[Test]
    #[DataProvider('provideOtherCharacters')]
    public function test_the_other_characters_are_written_by_the_categories_they_leave_out(string $pattern, string $expected, string $subject, ?string $match): void
    {
        // Oracle: U+0378 and U+0379 are unassigned, U+0001 is a control and
        // U+E000 is for private use.
        $this->assertSame($match, $this->pcreMatch($pattern, $subject), 'Oracle: '.$pattern);

        $result = Regex::create(['cache' => null])->transpile($pattern, 'go');

        $this->assertSame($expected, $result->literal);
        $this->assertStringNotContainsString('\p{C}', $result->literal);
        $this->assertStringNotContainsString('\P{C}', $result->literal);
        $this->assertSame([], $result->warnings);
        $this->assertSame([], $result->notes);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string, match: ?string}>
     */
    public static function provideOtherCharacters(): iterable
    {
        $assigned = '\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}';
        $others = '\p{Cc}\p{Cf}\p{Co}\p{Cs}';

        yield 'the other characters' => ['pattern' => '/\p{C}/u', 'expected' => '`[^'.$assigned.']`', 'subject' => "a\u{378}", 'match' => "\u{378}"];
        yield 'all but the other characters' => ['pattern' => '/\P{C}+/u', 'expected' => '`['.$assigned.']+`', 'subject' => "\u{1}a1 \u{378}", 'match' => 'a1 '];
        yield 'the other characters without braces' => ['pattern' => '/\pC/u', 'expected' => '`[^'.$assigned.']`', 'subject' => "a\u{1}", 'match' => "\u{1}"];
        yield 'all but the other characters without braces' => ['pattern' => '/\PC/u', 'expected' => '`['.$assigned.']`', 'subject' => "\u{378}a", 'match' => 'a'];
        yield 'all but the other characters by a caret' => ['pattern' => '/\p{^C}/u', 'expected' => '`['.$assigned.']`', 'subject' => "\u{E000}a", 'match' => 'a'];
        yield 'the unassigned characters' => ['pattern' => '/\p{Cn}/u', 'expected' => '`[^'.$assigned.$others.']`', 'subject' => "a\u{1}\u{E000}\u{378}", 'match' => "\u{378}"];
        yield 'the assigned characters' => ['pattern' => '/\P{Cn}+/u', 'expected' => '`['.$assigned.$others.']+`', 'subject' => "\u{378}a\u{1}\u{E000}\u{379}", 'match' => "a\u{1}\u{E000}"];
        yield 'all but the other characters in a class' => ['pattern' => '/[\P{C}\x{378}]+/u', 'expected' => '`['.$assigned.'\x{378}]+`', 'subject' => "\u{1}a\u{378}b\u{379}", 'match' => "a\u{378}b"];
        yield 'the assigned characters in a negated class' => ['pattern' => '/[^\P{Cn}\x{378}]+/u', 'expected' => '`[^'.$assigned.$others.'\x{378}]+`', 'subject' => "a\u{378}\u{379}\u{380}b", 'match' => "\u{379}\u{380}"];
        yield 'the other characters alone in a class' => ['pattern' => '/[\p{C}]/u', 'expected' => '`[^'.$assigned.']`', 'subject' => "a\u{1}", 'match' => "\u{1}"];
        yield 'the other characters alone in a negated class' => ['pattern' => '/[^\p{C}]+/u', 'expected' => '`['.$assigned.']+`', 'subject' => "\u{1}ab\u{378}", 'match' => 'ab'];
        yield 'the unassigned characters alone in a class' => ['pattern' => '/[\p{Cn}]+/u', 'expected' => '`[^'.$assigned.$others.']+`', 'subject' => "a\u{378}\u{379}\u{1}", 'match' => "\u{378}\u{379}"];
        yield 'the unassigned characters alone in a negated class' => ['pattern' => '/[^\p{Cn}]+/u', 'expected' => '`['.$assigned.$others.']+`', 'subject' => "\u{378}a\u{1}\u{379}", 'match' => "a\u{1}"];
        yield 'the other characters under i' => ['pattern' => '/\p{C}x/iu', 'expected' => '`(?i)(?-i:[^'.$assigned.'])x`', 'subject' => "a\u{1}X", 'match' => "\u{1}X"];
    }

    /**
     * A property without a name, which the parser refuses and no pattern
     * reaches: the refusal still says so, where the property stands.
     */
    #[Test]
    #[DataProvider('providePropertiesWithoutAName')]
    public function test_a_property_without_a_name_is_refused_where_it_stands(LinearTimeEngine $engine, string $label, string $pattern, string $body): void
    {
        // Oracle: PCRE2 compiles no such property.
        $this->assertFalse(@preg_match($pattern, ''));

        $printer = new LinearTimePrinter(new TranspileContext($pattern, 'u', new TranspileOptions(), null, $body), $engine);

        try {
            (new UnicodePropNode('{^}', true, 1, 6))->accept($printer);
            $this->fail('Printed a property without a name for '.$label.'.');
        } catch (TranspileException $e) {
            $this->assertSame('Empty Unicode property is not supported in '.$label.'.', $e->getMessage());
            $this->assertSame(1, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{engine: LinearTimeEngine, label: string, pattern: string, body: string}>
     */
    public static function providePropertiesWithoutAName(): iterable
    {
        yield 'Go' => ['engine' => LinearTimeEngine::Go, 'label' => 'Go regexp', 'pattern' => '/a\p{^}/u', 'body' => 'a\p{^}'];
        yield 'Rust' => ['engine' => LinearTimeEngine::Rust, 'label' => 'Rust regex', 'pattern' => '/a\p{^}/u', 'body' => 'a\p{^}'];
    }

    /**
     * The class written for each property takes the characters PCRE takes
     * for it, every one of them: PCRE2 reads the class as Go does, each
     * category in it being one both name.
     */
    #[Test]
    public function test_the_categories_written_for_the_other_characters_take_what_pcre_takes(): void
    {
        $this->requiresCompile('/[\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}\p{Cc}\p{Cf}\p{Co}\p{Cs}\p{Cn}]/u');

        // Oracle: every character a subject can hold, the surrogates left out.
        $every = '';
        for ($codePoint = 0; $codePoint <= 0x10FFFF; $codePoint++) {
            $every .= $codePoint >= 0xD800 && $codePoint <= 0xDFFF ? '' : mb_chr($codePoint, 'UTF-8');
        }

        $this->assertSame(1_112_064, mb_strlen($every, 'UTF-8'));

        $classes = [
            '\p{C}' => '[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}]',
            '\P{C}' => '[\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}]',
            '\p{Cn}' => '[^\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}\p{Cc}\p{Cf}\p{Co}\p{Cs}]',
            '\P{Cn}' => '[\p{L}\p{M}\p{N}\p{P}\p{S}\p{Z}\p{Cc}\p{Cf}\p{Co}\p{Cs}]',
        ];
        $regex = Regex::create(['cache' => null]);
        foreach ($classes as $property => $class) {
            // The class compared below is the one the transpiler writes.
            $written = $regex->transpile('/'.$property.'/u', 'go')->pattern;
            $this->assertSame($class, $written);

            $left = preg_replace('/'.$property.'/u', '', $every);
            $this->assertIsString($left);
            $this->assertNotSame('', $left);
            $this->assertNotSame($every, $left);
            // Compared by their digests: a failure would otherwise print two subjects of a million characters.
            $this->assertSame(sha1($left), sha1((string) preg_replace('/'.$written.'/u', '', $every)), $written.' takes other characters than '.$property.'.');
        }
    }

    /**
     * Go knows the script of a character, never its script extensions,
     * which PCRE2 reads for a bare script name from 10.40.
     */
    #[Test]
    public function test_a_script_is_written_where_pcre_reads_the_script_alone(): void
    {
        $this->requiresPcre2('10.40', '\p{sc:Greek}');

        // Oracle: the Greek perispomeni is Inherited by script and Greek by extension.
        $this->assertSame([1, 0], [preg_match('/^\p{Greek}$/u', "\u{342}"), preg_match('/^\p{sc:Greek}$/u', "\u{342}")]);

        $regex = Regex::create(['cache' => null]);
        $this->assertSame('\p{Greek}', $regex->transpile('/\p{sc:Greek}/u', 'go')->pattern);
        $this->assertSame('\p{Common}', $regex->transpile('/\p{Common}/u', 'go')->pattern);

        try {
            $regex->transpile('/a\p{Greek}/u', 'go');
            $this->fail('Transpiled the script extensions to Go.');
        } catch (TranspileException $e) {
            $this->assertSame('Go regexp knows the script of a character, never its script extensions, which PCRE2 reads for a bare script name from 10.40: write \p{sc:Greek} for the script alone.', $e->getMessage());
            $this->assertSame(1, $e->offset);
        }
    }

    /**
     * Go's "$" without m is the end of the subject alone, PCRE's under D,
     * and Go has no "\Z" and no lookahead to say "before a newline that
     * ends the subject" with: the pattern is written with a warning.
     */
    #[Test]
    public function test_an_end_that_also_matches_before_a_final_newline_is_warned_of(): void
    {
        // Oracle: "$" and "\Z" match before the newline that ends the subject, "\z" and "$" under D do not.
        $this->assertSame([1, 1, 0, 0], [preg_match('/a$/', "a\n"), preg_match('/a\Z/', "a\n"), preg_match('/a\z/', "a\n"), preg_match('/a$/D', "a\n")]);

        $regex = Regex::create(['cache' => null]);

        $dollar = $regex->transpile('/^a+$/', 'go');
        $this->assertSame('`^a+$`', $dollar->literal);
        $this->assertSame(['Without the D flag "$" at offset 3 also matches before a newline that ends the subject, where Go regexp reads the end alone and has no lookahead to say more: the two differ on a subject that ends with a newline. Add D, which leaves "$" the end alone, and the two agree.'], $dollar->warnings);

        $subjectEnd = $regex->transpile('/a\Z/', 'go');
        $this->assertSame('`a\z`', $subjectEnd->literal);
        $this->assertSame(['"\Z" at offset 1 also matches before a newline that ends the subject, where Go regexp reads the end alone and has no lookahead to say more: the two differ on a subject that ends with a newline. Write "\z", the end alone, and the two agree.'], $subjectEnd->warnings);

        // Once per pattern, for the first.
        $this->assertCount(1, $regex->transpile('/a$|b$|c\Z/', 'go')->warnings);

        $this->assertSame([], $regex->transpile('/^a+$/D', 'go')->warnings);
        $this->assertSame([], $regex->transpile('/^a+\z/', 'go')->warnings);
        $this->assertSame([], $regex->transpile('/^a+$/m', 'go')->warnings);
    }

    /**
     * Under m Go's "^" also matches after a newline that ends the subject,
     * where PCRE's does not: a "^" a match may end on is warned of, and one
     * a character must follow is not.
     */
    #[Test]
    public function test_a_line_start_a_match_may_end_on_is_warned_of(): void
    {
        // Oracle: no line starts after the newline that ends the subject.
        $this->assertSame(1, preg_match_all('/^/m', "a\n"));

        $regex = Regex::create(['cache' => null]);

        $empty = $regex->transpile('/^$/m', 'go');
        $this->assertSame('`(?m)^$`', $empty->literal);
        $this->assertSame(['Under m "^" at offset 0 does not match after a newline that ends the subject, where Go regexp reads a line start there: the two differ on a subject that ends with a newline.'], $empty->warnings);

        $this->assertCount(1, $regex->transpile('/^a*/m', 'go')->warnings);
        $this->assertCount(1, $regex->transpile('/(?m)x|^/', 'go')->warnings);
        $this->assertCount(1, $regex->transpile('/^$|^$/m', 'go')->warnings);

        $this->assertSame([], $regex->transpile('/^a/m', 'go')->warnings);
        $this->assertSame([], $regex->transpile('/^\s*#/m', 'go')->warnings);
        $this->assertSame([], $regex->transpile('/^/', 'go')->warnings);
        $this->assertSame([], $regex->transpile('/(?m)^a/', 'go')->warnings);
        $this->assertSame([], $regex->transpile('/(?:^a)/m', 'go')->warnings);
    }

    #[Test]
    public function test_an_inline_option_is_written_around_what_it_governs(): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame('`(?m:^)a`', $regex->transpile('/(?m)^a/', 'go')->literal);
        $this->assertSame('`a(?s:.)b`', $regex->transpile('/a(?s).b/u', 'go')->literal);
        $this->assertSame('`(?s)a(?:(?-s:.))b`', $regex->transpile('/a(?-s:.)b/su', 'go')->literal);
        $this->assertSame('`ab`', $regex->transpile('/a(?^)b/', 'go')->literal);
    }

    /**
     * Go never commits to what it matched. A possessive quantifier, an
     * atomic group or a "\R" that nothing after it can take back from
     * matches the same written plain.
     */
    #[Test]
    public function test_a_commitment_to_nothing_is_printed_plain(): void
    {
        $regex = Regex::create(['cache' => null]);

        // Oracle: nothing that follows the commitment takes back what it
        // matched, and PCRE finds the same with the pattern written plain.
        $this->assertPcreReadsTheWrittenPatternAlike('/a++b/', 'a+b', ['aab', 'b', 'aac']);
        $this->assertPcreReadsTheWrittenPatternAlike('/(?>a+)b/', '(?:a+)b', ['aab', 'b', 'aac']);
        $this->assertPcreReadsTheWrittenPatternAlike('/a\Rb/u', 'a(?:\r\n|[\n-\r\x85\x{2028}\x{2029}])b', ["a\r\nb", "a\nb", "a\rb", "a\u{2028}b", "a\r\rb", "a\vb"]);

        $possessive = $regex->transpile('/a++b/', 'go');
        $this->assertSame('a+b', $possessive->pattern);
        $this->assertSame(['Printed the possessive quantifier without its commitment: nothing that follows it can take back what it matched.'], $possessive->notes);

        $atomic = $regex->transpile('/(?>a+)b/', 'go');
        $this->assertSame('(?:a+)b', $atomic->pattern);
        $this->assertSame(['Printed the atomic group without its commitment: nothing that follows it can take back what it matched.'], $atomic->notes);

        $newline = $regex->transpile('/a\Rb/u', 'go');
        $this->assertSame('a(?:\r\n|[\n-\r\x85\x{2028}\x{2029}])b', $newline->pattern);
        $this->assertSame(['Printed \R without its commitment: nothing that follows it can take back what it matched.'], $newline->notes);
    }

    #[Test]
    #[DataProvider('provideRefusals')]
    public function test_what_go_alone_cannot_carry_is_refused(string $pattern, string $message, int $offset): void
    {
        try {
            Regex::create(['cache' => null, 'pcre_version' => '10.49'])->transpile($pattern, 'go');
            $this->fail('Transpiled '.$pattern.' to Go.');
        } catch (TranspileException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, message: string, offset: int}>
     */
    public static function provideRefusals(): iterable
    {
        yield 'a group named past ASCII' => ['pattern' => '/(?<année>\d+)/u', 'message' => 'Go regexp names a group with ASCII letters, digits and underscores alone: "année" cannot be carried.', 'offset' => 0];
        // Go names no unassigned character before 1.25: beside other items
        // the complement of the categories has no class to stand in.
        yield 'the other characters beside an item of a class' => ['pattern' => '/[\p{C}a]/u', 'message' => 'Go regexp has no class inside a class to write "\p{C}" with beside other items: it names no unassigned character before 1.25, and its \p{C} holds them from 1.25 alone. Alone, the property is written by the categories it leaves out.', 'offset' => 1];
        yield 'the unassigned characters beside an item of a class' => ['pattern' => '/[a\p{Cn}]/u', 'message' => 'Go regexp has no class inside a class to write "\p{Cn}" with beside other items: it names no unassigned character before 1.25, and its \p{C} holds them from 1.25 alone. Alone, the property is written by the categories it leaves out.', 'offset' => 2];
        yield 'the other characters beside an item of a negated class' => ['pattern' => '/[^\pCa]/u', 'message' => 'Go regexp has no class inside a class to write "\p{C}" with beside other items: it names no unassigned character before 1.25, and its \p{C} holds them from 1.25 alone. Alone, the property is written by the categories it leaves out.', 'offset' => 2];
        yield 'the assigned characters twice negated beside an item of a class' => ['pattern' => '/[\P{^Cn}a]/u', 'message' => 'Go regexp has no class inside a class to write "\p{Cn}" with beside other items: it names no unassigned character before 1.25, and its \p{C} holds them from 1.25 alone. Alone, the property is written by the categories it leaves out.', 'offset' => 1];
        // Go reads Unicode 15 from 1.21 to 1.26.
        yield 'a script of Unicode 16' => ['pattern' => '/\p{sc:Garay}/u', 'message' => 'The script Garay came with Unicode 16, which Go 1.21 to 1.26 do not know: they read Unicode 15.', 'offset' => 0];
        yield 'a script of Unicode 16 by its code' => ['pattern' => '/a\p{sc:Todr}/u', 'message' => 'The script Todhri came with Unicode 16, which Go 1.21 to 1.26 do not know: they read Unicode 15.', 'offset' => 1];
        yield 'a script of Unicode 16 named with an underscore' => ['pattern' => '/\p{sc:Kirat_Rai}/u', 'message' => 'The script Kirat_Rai came with Unicode 16, which Go 1.21 to 1.26 do not know: they read Unicode 15.', 'offset' => 0];
        yield 'a script of Unicode 17' => ['pattern' => '/\p{sc:Sidetic}/u', 'message' => 'The script Sidetic came with Unicode 17, which Go 1.21 to 1.26 do not know: they read Unicode 15.', 'offset' => 0];
        yield 'the extensions of a script of Unicode 17' => ['pattern' => '/\p{Tai_Yo}/u', 'message' => 'The script Tai_Yo came with Unicode 17, which Go 1.21 to 1.26 do not know: they read Unicode 15.', 'offset' => 0];
        // Go 1.25 and 1.26 refuse to compile the name, written "Old_Italic",
        // "OldItalic" or "old_italic".
        yield 'a script named with an underscore' => ['pattern' => '/\p{sc:Old_Italic}/u', 'message' => 'Go 1.25 and 1.26 refuse the script Old_Italic, as every script whose name holds an underscore, however it is written.', 'offset' => 0];
        yield 'a script named with an underscore, written without' => ['pattern' => '/\p{sc:OldItalic}/u', 'message' => 'Go 1.25 and 1.26 refuse the script Old_Italic, as every script whose name holds an underscore, however it is written.', 'offset' => 0];
        yield 'a script named with an underscore, by its code' => ['pattern' => '/\p{sc:Ital}/u', 'message' => 'Go 1.25 and 1.26 refuse the script Old_Italic, as every script whose name holds an underscore, however it is written.', 'offset' => 0];
        yield 'the extensions of a script named with an underscore' => ['pattern' => '/\p{scx:Linear_B}/u', 'message' => 'Go 1.25 and 1.26 refuse the script Linear_B, as every script whose name holds an underscore, however it is written.', 'offset' => 0];
        yield 'a bare script named with an underscore' => ['pattern' => '/a\p{Linear_B}/u', 'message' => 'Go 1.25 and 1.26 refuse the script Linear_B, as every script whose name holds an underscore, however it is written.', 'offset' => 1];
        yield 'a script named with an underscore, negated in a class' => ['pattern' => '/[a\P{sc:Old_Persian}]/u', 'message' => 'Go 1.25 and 1.26 refuse the script Old_Persian, as every script whose name holds an underscore, however it is written.', 'offset' => 2];
        // Go 1.25 and 1.26 refuse one script whose name holds no underscore.
        foreach (['/\p{sc:SignWriting}/u' => 0, '/\p{scx:SignWriting}/u' => 0, '/a\p{SignWriting}/u' => 1, '/\P{sc:SignWriting}/u' => 0, '/\p{^sc:SignWriting}/u' => 0, '/\p{sc:Sgnw}/u' => 0, '/\p{sc:signwriting}/u' => 0, '/\p{sc:Sign_Writing}/u' => 0, '/[a\p{sc:SignWriting}]/u' => 2, '/[^\P{scx:Sgnw}a]/u' => 2] as $pattern => $offset) {
            yield 'SignWriting as '.$pattern => ['pattern' => $pattern, 'message' => 'Go 1.25 and 1.26 refuse the script SignWriting, however it is written, as they do every script whose name holds an underscore.', 'offset' => $offset];
        }

        yield 'a negated word type in a class under u' => ['pattern' => '/[\W\d]/u', 'message' => 'Go regexp has no class inside a class to write "\W" under u with.', 'offset' => 1];
        yield 'no cased letter in a class' => ['pattern' => '/[\P{L&}]/u', 'message' => 'Go regexp has no class inside a class to write "\P{L&}" with.', 'offset' => 1];
        // Read for PCRE2 10.49, which knows the three.
        yield 'a non-atomic lookahead' => ['pattern' => '/(*napla:a)b/', 'message' => 'Non-atomic assertions are not supported in Go regexp.', 'offset' => 0];
        yield 'a substring scan' => ['pattern' => '/(a)(*scs:(1)a)/', 'message' => 'Substring scans are not supported in Go regexp.', 'offset' => 3];
        yield 'a property named by a key other than the script' => ['pattern' => '/\p{bc=L}/u', 'message' => 'Unsupported Unicode property in Go regexp: bc=L.', 'offset' => 0];
    }

    /**
     * Go refuses to compile a count above 1000, the counts of the repeats
     * it stands in multiplied: "(?:a{500}){3}" is 1500.
     */
    #[Test]
    #[DataProvider('provideRepeatsPastTheLimit')]
    public function test_a_repeat_past_the_limit_of_go_is_refused(string $pattern, int $offset): void
    {
        try {
            Regex::create(['cache' => null])->transpile($pattern, 'go');
            $this->fail('Transpiled '.$pattern.' to Go.');
        } catch (TranspileException $e) {
            $this->assertSame('Go regexp repeats an item 1000 times at most, the counts of the repeats it stands in multiplied. Write the repeat as two, as "a{1000}a{500}" for "a{1500}".', $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideRepeatsPastTheLimit(): iterable
    {
        yield 'a count' => ['pattern' => '/a{1001}/', 'offset' => 0];
        yield 'a highest count' => ['pattern' => '/ba{2,1001}/', 'offset' => 1];
        yield 'a lowest count without bound' => ['pattern' => '/a{1001,}/', 'offset' => 0];
        yield 'two counts multiplied' => ['pattern' => '/(?:a{500}){3}/', 'offset' => 3];
        yield 'three counts multiplied' => ['pattern' => '/(?:(?:a{11}){10}){10}/', 'offset' => 6];
        yield 'a count in a repeat of no time' => ['pattern' => '/(?:a{5000}){0}b/', 'offset' => 3];
    }

    #[Test]
    #[DataProvider('provideRepeatsWithinTheLimit')]
    public function test_a_repeat_within_the_limit_of_go_is_written(string $pattern, string $expected): void
    {
        $this->assertSame($expected, Regex::create(['cache' => null])->transpile($pattern, 'go')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideRepeatsWithinTheLimit(): iterable
    {
        yield 'the limit' => ['pattern' => '/a{1000}/', 'expected' => 'a{1000}'];
        yield 'two counts multiplied to the limit' => ['pattern' => '/(?:a{500}){2}/', 'expected' => '(?:a{500}){2}'];
        yield 'two counts side by side' => ['pattern' => '/a{1000}b{1000}/', 'expected' => 'a{1000}b{1000}'];
        // "*" counts for nothing, and a repeat of no time gives what it holds the whole limit again.
        yield 'a count under a star' => ['pattern' => '/(?:a{1000})*/', 'expected' => '(?:a{1000})*'];
        yield 'counts in a repeat of no time' => ['pattern' => '/(?:(?:a{500}){2}){0}b/', 'expected' => '(?:(?:a{500}){2}){0}b'];
        yield 'a repeat of no time inside a count' => ['pattern' => '/(?:(?:a{1000}){0}){2}/', 'expected' => '(?:(?:a{1000}){0}){2}'];
        yield 'a count under a lowest count of none' => ['pattern' => '/(?:a{1000}){0,}/', 'expected' => '(?:a{1000}){0,}'];
    }

    /**
     * Go reads a count with a leading zero as text: "a{01}" matches "a{01}"
     * there, where PCRE reads one "a". The count is written as its number.
     */
    #[Test]
    #[DataProvider('provideCountsWithLeadingZeroes')]
    public function test_a_count_is_written_without_its_leading_zeroes(string $pattern, string $subject, string $match, string $expected): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches), 'Oracle: '.$pattern);
        $this->assertSame($match, $matches[0], 'Oracle: '.$pattern);

        $this->assertSame($expected, Regex::create(['cache' => null])->transpile($pattern, 'go')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, match: string, expected: string}>
     */
    public static function provideCountsWithLeadingZeroes(): iterable
    {
        yield 'an exact count' => ['pattern' => '/\Aa{01}/', 'subject' => 'aa{01}', 'match' => 'a', 'expected' => '\Aa{1}'];
        yield 'a range' => ['pattern' => '/a{002,03}/', 'subject' => 'aaaa', 'match' => 'aaa', 'expected' => 'a{2,3}'];
        yield 'a lazy range without bound' => ['pattern' => '/a{01,}?/', 'subject' => 'aa', 'match' => 'a', 'expected' => 'a{1,}?'];
    }

    /**
     * "\w" under u as the running PCRE reads it: from PCRE2 10.43 it takes
     * the combining marks and the connector punctuation.
     */
    private static function word(): string
    {
        return 1 === preg_match('/^\w$/u', "\u{300}") ? '\p{L}\p{N}_\p{Mn}\p{Pc}' : '\p{L}\p{N}_';
    }
}
