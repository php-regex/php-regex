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
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\ProbeDelimiters;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The HTML pattern attribute matches the whole value under the v flag:
 * "^(?:" . pattern . ")$" (WHATWG HTML, the pattern attribute). Each value
 * below was checked with Node 24, new RegExp("^(?:" + value + ")$", "v"),
 * on the subjects listed: it accepts exactly those preg_match() matches.
 */
final class HtmlPatternTargetTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    /**
     * @param array<int|string, bool> $verdicts subject => whether preg_match() and the attribute accept it
     */
    #[Test]
    #[DataProvider('providePatterns')]
    #[DataProvider('provideCaselessPatterns')]
    public function test_the_attribute_accepts_what_preg_match_matches(string $pattern, string $attribute, array $verdicts): void
    {
        // From PCRE2 10.40 a bare script name is the script extensions.
        $this->requiresPcre2For($pattern, ['10.40' => ['/^\p{Han}+$/u']]);

        $result = Regex::create(['cache' => null])->transpile($pattern, 'html_pattern');

        $this->assertSame($attribute, $result->pattern);
        $this->assertSame($attribute, $result->literal);
        $this->assertSame('v', $result->flags);
        foreach ($verdicts as $subject => $accepted) {
            $this->assertSame($accepted ? 1 : 0, preg_match($pattern, (string) $subject), $pattern.' on '.$subject);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, attribute: string, verdicts: array<int|string, bool>}>
     */
    public static function providePatterns(): iterable
    {
        yield 'byte spaces' => ['pattern' => '/^\s+$/', 'attribute' => '^[\t-\r ]+$', 'verdicts' => ["\t\v" => true, "\u{A0}" => false, "\u{FEFF}" => false]];
        yield 'byte non-spaces' => ['pattern' => '/^\S+$/', 'attribute' => '^[^\t-\r ]+$', 'verdicts' => ["\u{A0}" => true, ' ' => false]];
        yield 'byte non-spaces in a class' => ['pattern' => '/^[\S ]+$/', 'attribute' => '^[[^\t-\r ] ]+$', 'verdicts' => ["\u{2028}" => true, "\t" => false]];
        yield 'negated byte non-spaces in a class' => ['pattern' => '/^[^\S ]+$/', 'attribute' => '^[^[^\t-\r ] ]+$', 'verdicts' => ["\t\v" => true, ' ' => false, "\u{A0}" => false]];
        yield 'a search' => ['pattern' => '/\d+/', 'attribute' => '[\s\S]*(?:\d+)[\s\S]*', 'verdicts' => ['a1b' => true, 'ab' => false]];
        yield 'anchored both ends' => ['pattern' => '/^\d+$/', 'attribute' => '^\d+$', 'verdicts' => ['12' => true, '1a' => false]];
        yield 'subject anchors' => ['pattern' => '/\A[a-z]+\z/u', 'attribute' => '^[a-z]+$', 'verdicts' => ['abc' => true, 'ab1' => false]];
        yield 'anchored at the start only' => ['pattern' => '/^ab/', 'attribute' => '(?:^ab)[\s\S]*', 'verdicts' => ['abc' => true, 'cab' => false]];
        yield 'parentheses in a class' => ['pattern' => '/^[(a)]+$/', 'attribute' => '^[\(a\)]+$', 'verdicts' => ['(a)' => true, 'b' => false]];
        yield 'a hyphen and a dot in a class' => ['pattern' => '/^[\w.-]+@[\w-]+\.com$/', 'attribute' => '^[\w\.\-]+@[\w\-]+\.com$', 'verdicts' => ['a.b-c@d-e.com' => true, 'a@b.org' => false]];
        yield 'an alternation anchored on one side each' => ['pattern' => '/^a|b$/', 'attribute' => '[\s\S]*(?:^a|b$)[\s\S]*', 'verdicts' => ['ax' => true, 'xb' => true, 'xa' => false]];
        yield 'brackets in a class' => ['pattern' => '/^[\w\[\]]+$/', 'attribute' => '^[\w\[\]]+$', 'verdicts' => ['a[b]' => true, 'a(b)' => false]];
        yield 'an opening bracket alone in a class' => ['pattern' => '/^[^[]+$/', 'attribute' => '^[^\[]+$', 'verdicts' => ['ab' => true, 'a[b' => false]];
        yield 'a script' => ['pattern' => '/^\p{Han}+$/u', 'attribute' => '^\p{Script_Extensions=Han}+$', 'verdicts' => ['中、' => true, '中a' => false]];
        // Checked with node under v: the escaped braces take "a{2}" and leave "aa", as preg_match() does.
        yield 'a quoted count' => ['pattern' => '/^a\Q{2}\E$/', 'attribute' => '^a\{2\}$', 'verdicts' => ['a{2}' => true, 'aa' => false]];
        // Under v "\01" is a syntax error; "\1" names the group.
        yield 'a backreference with a leading zero' => ['pattern' => '/^(a)\g{01}$/', 'attribute' => '^(a)\1$', 'verdicts' => ['aa' => true, 'a' => false]];
        // Under v a bare "[" in a class opens a nested class: "[[-\~x]" is a syntax error there.
        yield 'a range from an opening bracket' => ['pattern' => '/^[[-~x]$/', 'attribute' => '^[\[-\~x]$', 'verdicts' => ['[' => true, 'a' => true, '5' => false]];
        yield 'a property' => ['pattern' => '/^\p{L}+$/u', 'attribute' => '^\p{L}+$', 'verdicts' => ['été' => true, 'é1' => false]];
        // The dot leaves out "\n" alone, which no value holds; the v flag's leaves out U+2028 and U+2029 too.
        yield 'the dot' => ['pattern' => '/^a.b$/u', 'attribute' => '^a[^\n]b$', 'verdicts' => ["a\u{2028}b" => true, 'ab' => false]];
        // Under u PHP turns on UCP: "\d" and "\s" read Unicode, the v flag's ASCII.
        yield 'a digit under u' => ['pattern' => '/^\d$/u', 'attribute' => '^\p{Nd}$', 'verdicts' => ['٣' => true, 'a' => false]];
        yield 'a space under u' => ['pattern' => '/^\s$/u', 'attribute' => '^[\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]$', 'verdicts' => ["\u{85}" => true, "\u{FEFF}" => false]];
        yield 'a non-space in a class under u' => ['pattern' => '/^[\S\d]$/u', 'attribute' => '^[[^\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]\p{Nd}]$', 'verdicts' => ["\u{FEFF}" => true, "\u{85}" => false]];
        yield 'a control escape that is no letter' => ['pattern' => '/^\c?$/', 'attribute' => '^\x7F$', 'verdicts' => ["\x7F" => true, '?' => false]];
        yield 'a lookahead that may be left out' => ['pattern' => '/^(?=a)*b$/', 'attribute' => '^b$', 'verdicts' => ['b' => true, 'a' => false]];
    }

    /**
     * PCRE2 10.39 reads a bare script name as the script: PHP 8.1.34 matches
     * "中" and not "中、" with "/^\p{Han}+$/u", and so does the attribute
     * (Node 24).
     */
    #[Test]
    public function test_a_script_read_for_php_8_1_is_its_script(): void
    {
        $this->assertSame([1, PcreTarget::runtime()->pcreAtLeast('10.40') ? 1 : 0], [preg_match('/^\p{Han}+$/u', '中'), preg_match('/^\p{Han}+$/u', '中、')]);

        $this->assertSame('^\p{Script=Han}+$', Regex::create(['cache' => null, 'php_version' => '8.1'])->transpile('/^\p{Han}+$/u', 'html_pattern')->pattern);
    }

    /**
     * The attribute takes no flag: each letter under /i, or under "(?i)",
     * is written with every character preg_match() takes for it, as the
     * running PCRE says. Under /u, "k" also takes the Kelvin sign and "s"
     * the long s; without /u a letter takes its ASCII pair only.
     *
     * @return iterable<string, array{pattern: string, attribute: string, verdicts: array<int|string, bool>}>
     */
    public static function provideCaselessPatterns(): iterable
    {
        yield 'caseless letters' => ['pattern' => '/^abc$/i', 'attribute' => '^[aA][bB][cC]$', 'verdicts' => ['ABC' => true, 'aBc' => true, 'abd' => false]];
        yield 'a caseless class' => ['pattern' => '/^[a-z]+$/i', 'attribute' => '^[a-zA-Z]+$', 'verdicts' => ['AbC' => true, 'a1' => false, "\u{17F}" => false, "\u{212A}" => false]];
        yield 'a caseless class under u' => ['pattern' => '/^[a-z]+$/iu', 'attribute' => '^[a-zA-Z\u017F\u212A]+$', 'verdicts' => ['AbC' => true, "\u{17F}" => true, "\u{212A}" => true, 'é' => false]];
        yield 'the Kelvin sign under u' => ['pattern' => '/^k$/iu', 'attribute' => '^[kK\u212A]$', 'verdicts' => ['K' => true, "\u{212A}" => true, 'x' => false]];
        yield 'no Kelvin sign without u' => ['pattern' => '/^k$/i', 'attribute' => '^[kK]$', 'verdicts' => ['K' => true, "\u{212A}" => false]];
        yield 'a negated caseless class' => ['pattern' => '/^[^a-z]+$/i', 'attribute' => '^[^a-zA-Z]+$', 'verdicts' => ['A' => false, '1-2' => true]];
        yield 'a negated caseless class under u' => ['pattern' => '/^[^a-z]$/iu', 'attribute' => '^[^a-zA-Z\u017F\u212A]$', 'verdicts' => ['A' => false, "\u{17F}" => false, "\u{212A}" => false, 'é' => true]];
        yield 'an inline switch' => ['pattern' => '/^a(?i)b$/', 'attribute' => '^a[bB]$', 'verdicts' => ['aB' => true, 'AB' => false]];
        yield 'a scoped group' => ['pattern' => '/^(?i:a)b$/', 'attribute' => '^(?:[aA])b$', 'verdicts' => ['Ab' => true, 'AB' => false]];
        yield 'a scoped group turning it off' => ['pattern' => '/^(?-i:a)b$/i', 'attribute' => '^(?:a)[bB]$', 'verdicts' => ['aB' => true, 'AB' => false]];
        yield 'a switch carried into the next branches' => ['pattern' => '/^(?:a(?i)b|c)$/', 'attribute' => '^(?:a[bB]|[cC])$', 'verdicts' => ['aB' => true, 'C' => true, 'Ab' => false]];
        yield 'a switch ending with its group' => ['pattern' => '/^(?:(a(?i)b)|c)$/', 'attribute' => '^(?:(a[bB])|c)$', 'verdicts' => ['aB' => true, 'C' => false]];
        yield 'a switch before the anchor' => ['pattern' => '/(?i)^ab$/', 'attribute' => '^[aA][bB]$', 'verdicts' => ['AB' => true, 'xab' => false]];
        yield 'a caseless search' => ['pattern' => '/\d+x/i', 'attribute' => '[\s\S]*(?:\d+[xX])[\s\S]*', 'verdicts' => ['a1X' => true, 'x1' => false]];
        yield 'a reference outside the caseless group' => ['pattern' => '/(?i:(a))\1/', 'attribute' => '[\s\S]*(?:(?:([aA]))\1)[\s\S]*', 'verdicts' => ['AA' => true, 'Aa' => false]];
        yield 'a hex escape' => ['pattern' => '/^\x41$/i', 'attribute' => '^[\x41a]$', 'verdicts' => ['a' => true, 'b' => false]];
        yield 'a quantified letter' => ['pattern' => '/^ab{2}$/i', 'attribute' => '^[aA][bB]{2}$', 'verdicts' => ['ABb' => true, 'abbb' => false]];
        yield 'a class of escapes' => ['pattern' => '/^[\w.-]+$/i', 'attribute' => '^[\w\.\-]+$', 'verdicts' => ['A.b-c' => true, 'a b' => false]];
        yield 'a byte letter stays as written' => ['pattern' => '/^é$/i', 'attribute' => '^é$', 'verdicts' => ['é' => true, 'É' => false]];
        yield 'a letter under u' => ['pattern' => '/^é$/iu', 'attribute' => '^[é\xC9]$', 'verdicts' => ['É' => true, 'e' => false]];
        yield 'a dash between letters' => ['pattern' => '/^a-1$/i', 'attribute' => '^[aA]-1$', 'verdicts' => ['A-1' => true, 'a1' => false]];
        yield 'a caret resetting the options' => ['pattern' => '/^(?i)a(?^)b$/', 'attribute' => '^[aA]b$', 'verdicts' => ['Ab' => true, 'AB' => false]];
        yield 'an ungreedy pattern' => ['pattern' => '/^a+?b*$/U', 'attribute' => '^a+b*?$', 'verdicts' => ['aab' => true, 'ac' => false]];
        yield 'an inline ungreedy switch' => ['pattern' => '/^a(?Ui)b+$/', 'attribute' => '^a[bB]+?$', 'verdicts' => ['aBb' => true, 'Ab' => false]];
        yield 'a dot-all group' => ['pattern' => '/^(?s:a.)$/', 'attribute' => '^(?:a[\s\S])$', 'verdicts' => ['ab' => true, 'a' => false]];
        yield 'a hex escape with no other case' => ['pattern' => '/^\x31$/i', 'attribute' => '^\x31$', 'verdicts' => ['1' => true, '2' => false]];
        yield 'a property closed under case' => ['pattern' => '/^\p{L}+$/iu', 'attribute' => '^\p{L}+$', 'verdicts' => ['ÉtÉ' => true, 'a1' => false]];
        yield 'a Greek sigma' => ['pattern' => '/^σ$/iu', 'attribute' => '^[σ\u03A3\u03C2]$', 'verdicts' => ['Σ' => true, 'ς' => true, 'o' => false]];

        // From PCRE2 10.45, "\p{Lu}", "\p{Ll}" and "\p{Lt}" under /i take
        // every cased letter, "\P{Lu}" none: what a property loses is
        // subtracted, a v class operation. Before, they are left as written.
        if (version_compare(explode(' ', \PCRE_VERSION)[0], '10.45', '>=')) {
            yield 'a caseless property' => ['pattern' => '/^\p{Lu}$/i', 'attribute' => '^[\p{Lu}a-z\xB5\xDF-\xF6\xF8-\xFF]$', 'verdicts' => ['a' => true, '1' => false]];
            yield 'a caseless negated property' => ['pattern' => '/^\P{Lu}$/i', 'attribute' => '^[\P{Lu}--[a-z\xB5\xDF-\xF6\xF8-\xFF]]$', 'verdicts' => ['a' => false, '1' => true]];
            yield 'a class gaining and losing characters' => ['pattern' => '/^[\P{Lu}k]$/i', 'attribute' => '^[[\P{Lu}kK]--[a-jl-z\xB5\xDF-\xF6\xF8-\xFF]]$', 'verdicts' => ['K' => true, 'a' => false, '_' => true]];
            yield 'a negated class gaining characters' => ['pattern' => '/^[^\P{Lu}]$/i', 'attribute' => '^[[^\P{Lu}]a-z\xB5\xDF-\xF6\xF8-\xFF]$', 'verdicts' => ['a' => true, '1' => false]];
            yield 'a negated class losing characters' => ['pattern' => '/^[^\p{Lu}]$/i', 'attribute' => '^[^\p{Lu}a-z\xB5\xDF-\xF6\xF8-\xFF]$', 'verdicts' => ['a' => false, '1' => true]];
        }
    }

    #[Test]
    public function test_an_atom_the_engine_cannot_probe_is_refused(): void
    {
        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('PCRE cannot tell which characters');

        // The class holds every delimiter the probe could be written with.
        Regex::create(['cache' => null])->transpile(ProbeDelimiters::caselessPatternOfEveryOne(), 'html_pattern');
    }

    #[Test]
    public function test_an_atom_holding_the_usual_delimiters_is_probed_with_another(): void
    {
        $this->assertSame(1, preg_match("/^[\\/#~%!@;\x01]$/i", ';'));

        $this->assertSame('^[\\/\\#\\~\\%\\!\\@\\;\\x01]$', Regex::create(['cache' => null])->transpile("/^[\\/#~%!@;\x01]$/i", 'html_pattern')->pattern);
    }

    #[Test]
    public function test_spelling_the_caseless_flag_out_is_noted(): void
    {
        $this->assertSame([1, 0], [preg_match('/^abc$/i', 'aBC'), preg_match('/^abc$/i', 'ab')]);

        $result = Regex::create(['cache' => null])->transpile('/^abc$/i', 'html_pattern');

        $this->assertContains('Spelled /i out: each letter is written with every case it matches, as [aA].', $result->notes);
    }

    #[Test]
    public function test_a_reference_under_the_caseless_flag_cannot_be_carried(): void
    {
        $this->assertSame([1, 0], [preg_match('/(a)\1/i', 'aA'), preg_match('/(a)\1/i', 'ab')]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('A backreference under /i cannot be carried into the HTML pattern attribute: it would match its group\'s text in one case only.');

        Regex::create(['cache' => null])->transpile('/(a)\1/i', 'html_pattern');
    }

    #[Test]
    public function test_an_inline_flag_the_attribute_cannot_take_is_refused(): void
    {
        $this->assertSame(1, preg_match('/a(?n)(b)+/', 'ab', $match));
        $this->assertSame(['ab'], $match, 'Oracle: under (?n) the brackets capture nothing.');

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('The HTML pattern attribute cannot carry the inline flags (?n).');

        Regex::create(['cache' => null])->transpile('/a(?n)(b)+/', 'html_pattern');
    }

    #[Test]
    public function test_a_flag_the_attribute_cannot_take_is_refused(): void
    {
        $this->assertSame([1, 0], [preg_match('/ab+/iJ', 'ABB'), preg_match('/ab+/iJ', 'A')]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('The HTML pattern attribute takes no flags: /J cannot be carried.');

        Regex::create(['cache' => null])->transpile('/ab+/iJ', 'html_pattern');
    }

    #[Test]
    public function test_the_line_flags_change_nothing_in_a_field_value(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^a.b$/sm', 'html_pattern');

        $this->assertSame('^a[\s\S]b$', $result->pattern);
        $this->assertContains('A field value holds no line break: /s and /m change nothing there.', $result->notes);
    }

    #[Test]
    public function test_the_study_flag_is_dropped(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^ab+c$/S', 'html_pattern');

        $this->assertSame('^ab+c$', $result->pattern);
        $this->assertContains('Dropped /S: PHP has ignored it since 7.3, under PCRE2.', $result->notes);
    }

    #[Test]
    public function test_extended_mode_is_applied_and_noted(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^ a b $/x', 'html_pattern');

        $this->assertSame('^ab$', $result->pattern);
        $this->assertContains('Applied /x (extended mode): whitespace and comments were removed during compilation.', $result->notes);
    }

    #[Test]
    public function test_the_constructor_is_the_regexp_the_browser_builds(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^\d+$/', 'html');

        $this->assertSame(Dialect::HtmlPattern, $result->dialect);
        $this->assertSame('new RegExp("^(?:^\\\\d+$)$", "v")', $result->constructor);
    }
}
