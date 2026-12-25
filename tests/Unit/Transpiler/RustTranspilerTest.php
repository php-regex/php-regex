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

use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\WrittenPatternOracle;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A PCRE pattern written for Rust's regex crate. Each pattern below is run
 * by the transpiler oracle with regex 1.13 on the subjects preg_match() is
 * run on, the matches and the groups compared.
 */
final class RustTranspilerTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;
    use WrittenPatternOracle;

    private const ASCII_TYPES = 'Wrote \d, \w, \s and \b for ASCII: without u PCRE reads them in ASCII, where Rust regex reads Unicode.';

    private const SPELLED = 'Spelled /i out: each letter is written with every case it matches, as [aA]. Without u PCRE folds the ASCII letters alone, where Rust regex folds Unicode; under u both do, and "(?i)" is written.';

    /**
     * The note of a pattern written for no release in particular, which is
     * written for the oldest one, regex 1.9.
     */
    private const LATE_START = 'Before 1.13.1 the regex crate may report a match that starts too late: "(baa|a+)" finds "aa" in "xbaax", where PCRE finds "baa", and no spelling of a pattern avoids it. regex-automata 0.4.16 fixes it: run "cargo update -p regex-automata" (regex 1.10 or later), then name regex 1.13.1 or later as the version to write for, and this note goes.';

    #[Test]
    public function test_a_pattern_is_a_raw_string_and_a_regex_new_call(): void
    {
        // Oracle: under D "$" is the end of the subject alone.
        $this->assertSame([1, 0], [preg_match('/^[a-z]+-[a-z]+$/D', 'foo-bar'), preg_match('/^[a-z]+-[a-z]+$/D', "foo-bar\n")]);

        $result = Regex::create(['cache' => null])->transpile('/^[a-z]+-[a-z]+$/D', 'rust');

        $this->assertSame(Dialect::Rust, $result->dialect);
        $this->assertSame('^[a-z]+-[a-z]+$', $result->pattern);
        $this->assertSame('', $result->flags);
        $this->assertSame('r"^[a-z]+-[a-z]+$"', $result->literal);
        $this->assertSame('Regex::new(r"^[a-z]+-[a-z]+$").unwrap()', $result->constructor);
        $this->assertSame([], $result->warnings);
        $this->assertSame(['Applied /D: "$" is written for the end of the subject alone.', self::LATE_START], $result->notes);
    }

    /**
     * Rust has no regex literal: the flags the engine reads are written
     * before the pattern.
     */
    #[Test]
    #[DataProvider('provideFlags')]
    public function test_the_flags_are_written_before_the_pattern(string $pattern, string $flags, string $literal): void
    {
        $result = Regex::create(['cache' => null])->transpile($pattern, 'rust');

        $this->assertSame($flags, $result->flags);
        $this->assertSame($literal, $result->literal);
    }

    /**
     * @return iterable<string, array{pattern: string, flags: string, literal: string}>
     */
    public static function provideFlags(): iterable
    {
        yield 'no flag' => ['pattern' => '/ab+c/', 'flags' => '', 'literal' => 'r"ab+c"'];
        yield 'm' => ['pattern' => '/^a$/m', 'flags' => 'm', 'literal' => 'r"(?m)^a$"'];
        yield 's' => ['pattern' => '/a.b/su', 'flags' => 's', 'literal' => 'r"(?s)a.b"'];
        yield 'i under u' => ['pattern' => '/straße/iu', 'flags' => 'i', 'literal' => 'r"(?i)straße"'];
        yield 'i, m and s under u' => ['pattern' => '/^a.b/imsu', 'flags' => 'ims', 'literal' => 'r"(?ims)^a.b"'];
        // Rust reads Unicode unless told otherwise: u names nothing to write.
        yield 'u alone' => ['pattern' => '/été/u', 'flags' => '', 'literal' => 'r"été"'];
    }

    #[Test]
    public function test_a_flag_rust_cannot_carry_is_refused(): void
    {
        $this->assertSame([1, 0], [preg_match('/a/J', 'a'), preg_match('/a/J', 'b')]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Unsupported PCRE flag(s) for Rust: J.');

        Regex::create(['cache' => null])->transpile('/a/J', 'rust');
    }

    /**
     * A raw string leaves the backslashes alone, and ends at the first
     * double quote followed by as many "#" as open it: a pattern holding
     * one is given one "#" more.
     */
    #[Test]
    #[DataProvider('provideQuotes')]
    public function test_a_pattern_holding_a_double_quote_is_given_hashes(string $pattern, string $literal): void
    {
        $result = Regex::create(['cache' => null])->transpile($pattern, 'rust');

        $this->assertSame($literal, $result->literal);
        $this->assertSame('Regex::new('.$literal.').unwrap()', $result->constructor);
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string}>
     */
    public static function provideQuotes(): iterable
    {
        yield 'a back quote' => ['pattern' => '/a`b/', 'literal' => 'r"a`b"'];
        yield 'a double quote' => ['pattern' => '/a"b\d/u', 'literal' => 'r#"a"b\p{Nd}"#'];
        yield 'a double quote before a hash' => ['pattern' => '/a"#b/', 'literal' => 'r##"a"#b"##'];
        yield 'double quotes before hashes' => ['pattern' => '/"#"##/', 'literal' => 'r###""#"##"###'];
    }

    /**
     * Each construct is written in the syntax Rust reads, which PCRE reads
     * as well: PCRE finds the same with the pattern written.
     */
    #[Test]
    #[DataProvider('provideSyntax')]
    public function test_the_syntax_is_written_as_rust_reads_it(string $pattern, string $subject, string $match, string $expected): void
    {
        // Oracle: what PCRE finds with the source, and with the pattern written.
        $this->assertSame($match, $this->pcreMatch($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $expected, [$subject]);

        $this->assertSame($expected, Regex::create(['cache' => null])->transpile($pattern, 'rust')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, match: string, expected: string}>
     */
    public static function provideSyntax(): iterable
    {
        yield 'groups' => ['pattern' => '/(a)(?:b)(?<n>c)/', 'subject' => 'xabc', 'match' => 'abc', 'expected' => '(a)(?:b)(?P<n>c)'];
        yield 'a group named past ASCII' => ['pattern' => '/(?<année>[0-9]+)/u', 'subject' => 'n° 42', 'match' => '42', 'expected' => '(?P<année>[0-9]+)'];
        yield 'lazy quantifiers' => ['pattern' => '/a{2,3}?b+?c*?/', 'subject' => 'aaabbc', 'match' => 'aaab', 'expected' => 'a{2,3}?b+?c*?'];
        yield 'escaped metacharacters' => ['pattern' => '/a\.b\$/', 'subject' => 'a.b$', 'match' => 'a.b$', 'expected' => 'a\.b\$'];
        // In a class Rust reads "[" as a class inside it, and "&&", "--" and "~~" as operations.
        yield 'what a class reads otherwise' => ['pattern' => '/[a&&b][-x-][~~][[]/', 'subject' => 'a-~[', 'match' => 'a-~[', 'expected' => '[a\&\&b][\-x\-][\~\~][\[]'];
        // Rust takes no escape of "<" or ">" in a class.
        yield 'punctuation in a class' => ['pattern' => '/[<>!#%]/', 'subject' => 'x%', 'match' => '%', 'expected' => '[<>!#%]'];
        yield 'control characters' => ['pattern' => '/\cA\e\0\012/', 'subject' => "\x01\x1B\x00\n", 'match' => "\x01\x1B\x00\n", 'expected' => '\x01\x1B\x00\n'];
        yield 'code points' => ['pattern' => '/\x41\x{1F600}/u', 'subject' => "A\u{1F600}", 'match' => "A\u{1F600}", 'expected' => '\x41\x{1F600}'];
        // An empty run yields no byte to write on every PHP: str_split() gives [""] for "" on PHP 8.1.
        yield 'an empty quoted run' => ['pattern' => '/a\Q\Eb/', 'subject' => 'xab', 'match' => 'ab', 'expected' => 'ab'];
        yield 'subject anchors' => ['pattern' => '/\Aa\z/', 'subject' => 'a', 'match' => 'a', 'expected' => '\Aa\z'];
        yield 'a POSIX class without u' => ['pattern' => '/[[:alpha:][:^digit:]]+/', 'subject' => 'ab-1', 'match' => 'ab-', 'expected' => '[[:alpha:][:^digit:]]+'];
        // Rust counts as far as the size of the compiled program allows.
        yield 'a count Go refuses' => ['pattern' => '/a{1001}b/', 'subject' => str_repeat('a', 1001).'b', 'match' => str_repeat('a', 1001).'b', 'expected' => 'a{1001}b'];
        yield 'counts multiplied past what Go takes' => ['pattern' => '/(?:a{500}){3}/', 'subject' => str_repeat('a', 1500), 'match' => str_repeat('a', 1500), 'expected' => '(?:a{500}){3}'];
    }

    /**
     * Without u PCRE reads "\d", "\w", "\s" and "\b" in ASCII, where
     * Rust's read Unicode: they are written with the classes Rust reads in
     * ASCII, and the word boundary with Unicode turned off around it.
     */
    #[Test]
    public function test_the_types_are_written_for_ascii_without_u(): void
    {
        // Oracle: without u an Arabic-Indic digit is two bytes, neither a digit.
        $this->assertSame(0, preg_match('/\d/', '٣'));

        $regex = Regex::create(['cache' => null]);

        $date = $regex->transpile('/^\d{4}-\d{2}-\d{2}$/D', 'rust');
        $this->assertSame('^[0-9]{4}-[0-9]{2}-[0-9]{2}$', $date->pattern);
        $this->assertSame([self::ASCII_TYPES, 'Applied /D: "$" is written for the end of the subject alone.', self::LATE_START], $date->notes);

        $this->assertSame('^[[:word:].\-]+@[[:word:]\-]+\.[a-z]{2,}$', $regex->transpile('/^[\w.-]+@[\w-]+\.[a-z]{2,}$/D', 'rust')->pattern);
        $this->assertSame('(?-u:\b)cat(?-u:\b)[0-9]+(?-u:\B)', $regex->transpile('/\bcat\b\d+\B/', 'rust')->pattern);
        $this->assertSame('[[:space:]]+[[:space:],]', $regex->transpile('/\s+[\s,]/', 'rust')->pattern);
        $this->assertSame('[[:^digit:]][[:^word:]][[:^space:]]', $regex->transpile('/\D\W\S/', 'rust')->pattern);
        $this->assertSame('[^[:word:]0-9]', $regex->transpile('/[^\w\d]/', 'rust')->pattern);
        $this->assertSame([self::ASCII_TYPES, self::LATE_START], $regex->transpile('/\s/', 'rust')->notes);
        $this->assertSame([self::ASCII_TYPES, self::LATE_START], $regex->transpile('/\bx/', 'rust')->notes);
    }

    /**
     * Under u PHP compiles with UCP, and the types are written by what
     * PCRE takes for them: Rust's "\w" also takes the marks that enclose
     * and the format characters that join, its "\s" leaves out the
     * Mongolian vowel separator.
     */
    #[Test]
    public function test_the_types_are_written_out_under_u(): void
    {
        // Oracle: PCRE takes the Mongolian vowel separator for a space.
        $this->assertSame(1, preg_match('/^\s$/u', "\u{180E}"));

        $regex = Regex::create(['cache' => null]);
        $word = self::word();

        $this->assertSame('\p{Nd}+\P{Nd}', $regex->transpile('/\d+\D/u', 'rust')->pattern);
        $this->assertSame('['.$word.'.\-]+', $regex->transpile('/[\w.-]+/u', 'rust')->pattern);
        $this->assertSame('[^'.$word.']', $regex->transpile('/\W/u', 'rust')->pattern);
        // Rust writes a class inside a class, where Go has none.
        $this->assertSame('[^[^'.$word.']\p{Nd}]', $regex->transpile('/[^\W\d]/u', 'rust')->pattern);
        $this->assertSame('[\t-\r \x85\xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]', $regex->transpile('/\s/u', 'rust')->pattern);
        $this->assertSame([self::LATE_START], $regex->transpile('/\d\w\s/u', 'rust')->notes);
    }

    #[Test]
    public function test_case_is_spelled_out_without_u_and_the_engines_under_u(): void
    {
        // Oracle: the long s is an "s" under u alone.
        $this->assertSame([0, 1], [preg_match('/^s$/i', "\u{17F}"), preg_match('/^s$/iu', "\u{17F}")]);

        $regex = Regex::create(['cache' => null]);

        $spelled = $regex->transpile('/colou?r-9/i', 'rust');
        $this->assertSame('r"[cC][oO][lL][oO][uU]?[rR]-9"', $spelled->literal);
        $this->assertSame([self::SPELLED, self::LATE_START], $spelled->notes);
        $this->assertSame('r"[0-9A-Fa-f]+"', $regex->transpile('/[a-f0-9]+/i', 'rust')->literal);

        $this->assertSame('r"(?i)k[a-c]x"', $regex->transpile('/k[a-c]x/iu', 'rust')->literal);
        $this->assertSame('r"(?i)a(?-i:\p{L})"', $regex->transpile('/a\p{L}/iu', 'rust')->literal);
        $this->assertSame('r"(?i)(?:[a]|(?-i:[\p{Nd}]))"', $regex->transpile('/[a\p{Nd}]/iu', 'rust')->literal);
    }

    #[Test]
    public function test_properties_are_named_as_rust_names_them(): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame('\p{L}\P{N}\P{Lu}', $regex->transpile('/\p{L}\P{N}\p{^Lu}/u', 'rust')->pattern);
        $this->assertSame('\p{LC}[\p{LC}\p{Nd}][\P{LC}]', $regex->transpile('/\p{L&}[\p{L&}\d][\P{L&}]/u', 'rust')->pattern);
        // Rust names the unassigned characters, which Go does not.
        $this->assertSame('\p{Cn}\p{C}', $regex->transpile('/\p{Cn}\p{C}/u', 'rust')->pattern);
    }

    /**
     * From 10.40 PCRE2 reads a bare script name as its script extensions,
     * and "sc:" as the script alone: Rust names both.
     */
    #[Test]
    public function test_a_script_is_written_with_its_extensions_or_alone(): void
    {
        $this->requiresPcre2('10.40', '\p{sc:Greek}');

        // Oracle: the Greek perispomeni is Inherited by script and Greek by extension.
        $this->assertSame([1, 0], [preg_match('/^\p{Greek}$/u', "\u{342}"), preg_match('/^\p{sc:Greek}$/u', "\u{342}")]);

        $regex = Regex::create(['cache' => null]);
        $this->assertSame('a\p{scx=Greek}', $regex->transpile('/a\p{Greek}/u', 'rust')->pattern);
        $this->assertSame('\p{sc=Greek}', $regex->transpile('/\p{sc:Greek}/u', 'rust')->pattern);
        $this->assertSame('\p{sc=Common}', $regex->transpile('/\p{Common}/u', 'rust')->pattern);
    }

    /**
     * A Rust string holds no surrogate, and its regex names none.
     */
    #[Test]
    public function test_the_surrogates_are_refused(): void
    {
        try {
            Regex::create(['cache' => null])->transpile('/a\p{Cs}/u', 'rust');
            $this->fail('Transpiled \p{Cs} to Rust.');
        } catch (TranspileException $e) {
            $this->assertSame('Unsupported Unicode property in Rust regex: Cs.', $e->getMessage());
            $this->assertSame(1, $e->offset);
        }
    }

    /**
     * Rust's "$" without m is the end of the subject alone, and its "^"
     * under m also matches after a newline that ends the subject: as for
     * Go, the pattern is written with a warning.
     */
    #[Test]
    public function test_an_end_or_a_line_start_read_otherwise_is_warned_of(): void
    {
        $this->assertSame([1, 0], [preg_match('/a$|b$|c\Z/', "a\n"), preg_match('/a$|b$|c\Z/D', "a\n")]);
        $this->assertSame(1, preg_match_all('/^a*/m', "\n"));

        $regex = Regex::create(['cache' => null]);

        $end = $regex->transpile('/a$|b$|c\Z/', 'rust');
        $this->assertSame('r"a$|b$|c\z"', $end->literal);
        $this->assertSame(['Without the D flag "$" at offset 1 also matches before a newline that ends the subject, where Rust regex reads the end alone and has no lookahead to say more: the two differ on a subject that ends with a newline. Add D, which leaves "$" the end alone, and the two agree.'], $end->warnings);

        $start = $regex->transpile('/^a*/m', 'rust');
        $this->assertSame('r"(?m)^a*"', $start->literal);
        $this->assertSame(['Under m "^" at offset 0 does not match after a newline that ends the subject, where Rust regex reads a line start there: the two differ on a subject that ends with a newline.'], $start->warnings);

        $this->assertSame([], $regex->transpile('/^a+$/D', 'rust')->warnings);
        $this->assertSame([], $regex->transpile('/^a+$/m', 'rust')->warnings);
    }

    #[Test]
    public function test_an_inline_option_and_a_commitment_to_nothing_are_written(): void
    {
        $regex = Regex::create(['cache' => null]);

        $this->assertSame('r"a(?s:.)b"', $regex->transpile('/a(?s).b/u', 'rust')->literal);
        $this->assertSame('r"(?m:^)a"', $regex->transpile('/(?m)^a/', 'rust')->literal);

        // Oracle: nothing that follows the commitment takes back what it
        // matched, and PCRE finds the same with the pattern written plain.
        $this->assertPcreReadsTheWrittenPatternAlike('/a++b/', 'a+b', ['aab', 'b', 'aac']);
        $this->assertPcreReadsTheWrittenPatternAlike('/(?>a+)b/', '(?:a+)b', ['aab', 'b', 'aac']);
        $this->assertPcreReadsTheWrittenPatternAlike('/a\Rb/u', 'a(?:\r\n|[\n-\r\x85\x{2028}\x{2029}])b', ["a\r\nb", "a\nb", "a\rb", "a\u{2028}b", "a\r\rb", "a\vb"]);

        $this->assertSame('r"a+b"', $regex->transpile('/a++b/', 'rust')->literal);
        $this->assertSame('r"(?:a+)b"', $regex->transpile('/(?>a+)b/', 'rust')->literal);
        $this->assertSame('r"a(?:\r\n|[\n-\r\x85\x{2028}\x{2029}])b"', $regex->transpile('/a\Rb/u', 'rust')->literal);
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
