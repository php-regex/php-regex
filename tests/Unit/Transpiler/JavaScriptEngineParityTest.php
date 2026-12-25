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
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where JavaScript reads a construct otherwise than PCRE, the construct is
 * spelled out or refused. Each literal was checked with Node 24: exec() on
 * the subject, from its start, gives the spans preg_match() gives, the
 * whole match first, then every group by number, null for one unset.
 */
final class JavaScriptEngineParityTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * The rows that hold from a PCRE2 newer than the floor: a property
     * spelled loosely or by another short name from 10.40; "{,3}" is a
     * quantifier, "\w" takes the marks and the connectors, and a lookbehind
     * branch may match more than one length, from 10.43.
     */
    private const NEWER_RELEASES = ['10.40' => ['/\p{WSpace}/u', '/\p{white space}/u', '/\p{ lu }/u'], '10.43' => ['/a{,3}b/', '/\w/u', '/\W/u', '/\bé/u', '/a\B/u', '/[\W\d]/u', '/[^\W\d]/u', '/[\W]/u', '/[^\S\W]/u', '/[^x\S\W]/u', '/(?<!(ab|a)b?)c/', '/(?<=a{1,2})(b)/']];

    /**
     * The refused rows that compile from a PCRE2 newer than the floor: a
     * lookbehind branch of more than one length from 10.43.
     */
    private const NEWER_REFUSED_RELEASES = ['10.40' => ['/\p{Bidi_Mirrored}/u'], '10.43' => ['/(?<=a?(a{1,2})b)c\1/', '/(?<=a?((?>a{1,2}))b)c\1/', '/(?<=(ab|a)b?)c/'], '10.45' => ['/\p{Lu}/iu']];

    /**
     * @param list<?array{int, int}>|null $spans byte offsets, as preg_match() gives them
     */
    #[Test]
    #[DataProvider('provideSpelledPatterns')]
    public function test_spells_what_javascript_reads_otherwise(string $pattern, string $literal, string $subject, ?array $spans): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);
        $this->assertSame($spans, self::spans($pattern, $subject), 'Oracle: '.$pattern);

        $result = Regex::create(['cache' => null])->transpile($pattern, 'javascript');

        $this->assertSame($literal, $result->literal);
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string, subject: string, spans: list<?array{int, int}>|null}>
     */
    public static function provideSpelledPatterns(): iterable
    {
        yield 'byte spaces exclude Unicode whitespace' => ['pattern' => '/^\s+$/D', 'literal' => '/^[\t-\r ]+$/', 'subject' => "\u{A0}", 'spans' => null];
        yield 'byte spaces include vertical tab' => ['pattern' => '/^\s+$/D', 'literal' => '/^[\t-\r ]+$/', 'subject' => "\t\n\v\f\r ", 'spans' => [[0, 6]]];
        yield 'byte spaces in a class' => ['pattern' => '/^[\sx]+$/D', 'literal' => '/^[\t-\r x]+$/', 'subject' => "\u{2028}", 'spans' => null];
        yield 'negated byte spaces' => ['pattern' => '/^[^\s]+$/D', 'literal' => '/^[^\t-\r ]+$/', 'subject' => "\u{FEFF}", 'spans' => [[0, 3]]];
        yield 'byte non-spaces' => ['pattern' => '/^\S+$/D', 'literal' => '/^[^\t-\r ]+$/', 'subject' => "\u{A0}", 'spans' => [[0, 2]]];
        yield 'byte non-spaces beside a space' => ['pattern' => '/^[\S ]+$/D', 'literal' => '/^(?:[ ]|[^\t-\r ])+$/', 'subject' => " \u{A0}", 'spans' => [[0, 3]]];
        yield 'negated byte non-spaces beside a space' => ['pattern' => '/^[^\S ]+$/D', 'literal' => '/^(?:(?![ ])[\t-\r ])+$/', 'subject' => "\t\v", 'spans' => [[0, 2]]];
        yield 'byte space and its complement' => ['pattern' => '/^[\s\S]+$/D', 'literal' => '/^(?:[\t-\r ]|[^\t-\r ])+$/', 'subject' => "\u{A0}", 'spans' => [[0, 2]]];
        // "$" also matches before a newline that ends the subject; JavaScript's only at its end.
        yield 'a dollar before a final newline' => ['pattern' => '/a$/', 'literal' => '/a(?=\n?$)/', 'subject' => "a\n", 'spans' => [[0, 1]]];
        yield 'a dollar under D' => ['pattern' => '/a$/D', 'literal' => '/a$/', 'subject' => "a\n", 'spans' => null];
        yield 'the end of the subject' => ['pattern' => '/a\z/', 'literal' => '/a$/', 'subject' => "a\n", 'spans' => null];
        yield 'the end or before a final newline' => ['pattern' => '/a\Z/', 'literal' => '/a(?=\n?$)/', 'subject' => "a\n", 'spans' => [[0, 1]]];
        yield 'the start of the subject' => ['pattern' => '/\Aa/', 'literal' => '/^a/', 'subject' => 'ab', 'spans' => [[0, 1]]];
        // Under m a line ends at "\n" only: JavaScript also ends one at "\r", U+2028 and U+2029.
        yield 'a caret under m' => ['pattern' => '/^b/m', 'literal' => '/(?:^|(?<=\n)(?!$))b/', 'subject' => "a\rb", 'spans' => null];
        yield 'a caret after a final newline' => ['pattern' => '/^/m', 'literal' => '/(?:^|(?<=\n)(?!$))/', 'subject' => "\n", 'spans' => [[0, 0]]];
        yield 'a dollar under m' => ['pattern' => '/a$/m', 'literal' => '/a(?=\n|$)/', 'subject' => "a\rb", 'spans' => null];
        // The dot leaves out "\n" alone; JavaScript's also "\r", U+2028 and U+2029.
        yield 'the dot' => ['pattern' => '/a.b/', 'literal' => '/a[^\n]b/', 'subject' => "a\rb", 'spans' => [[0, 3]]];
        yield 'the dot under s' => ['pattern' => '/a.b/s', 'literal' => '/a.b/s', 'subject' => "a\nb", 'spans' => [[0, 3]]];
        yield 'the dot under an inline s' => ['pattern' => '/a(?s).b/', 'literal' => '/a[\s\S]b/', 'subject' => "a\nb", 'spans' => [[0, 3]]];
        yield 'the dot under an inline -s' => ['pattern' => '/a(?-s:.)b/s', 'literal' => '/a(?:[^\n])b/s', 'subject' => "a\nb", 'spans' => null];
        // Under u PHP turns on UCP: "\d", "\w", "\s" and "\b" read Unicode; JavaScript's stay ASCII.
        yield 'a digit under u' => ['pattern' => '/\d/u', 'literal' => '/\p{Nd}/u', 'subject' => '٣', 'spans' => [[0, 2]]];
        yield 'a non-digit under u' => ['pattern' => '/\D/u', 'literal' => '/\P{Nd}/u', 'subject' => '٣', 'spans' => null];
        yield 'a word character under u' => ['pattern' => '/\w/u', 'literal' => '/[\p{L}\p{N}_\p{Mn}\p{Pc}]/u', 'subject' => 'é', 'spans' => [[0, 2]]];
        yield 'a non-word character under u' => ['pattern' => '/\W/u', 'literal' => '/[^\p{L}\p{N}_\p{Mn}\p{Pc}]/u', 'subject' => 'é', 'spans' => null];
        yield 'a space under u' => ['pattern' => '/\s/u', 'literal' => '/[\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]/u', 'subject' => "\u{85}", 'spans' => [[0, 2]]];
        yield 'a non-space under u' => ['pattern' => '/\S/u', 'literal' => '/[^\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]/u', 'subject' => "\u{FEFF}", 'spans' => [[0, 3]]];
        yield 'a word boundary under u' => ['pattern' => '/\bé/u', 'literal' => '/(?:(?<=[\p{L}\p{N}_\p{Mn}\p{Pc}])(?![\p{L}\p{N}_\p{Mn}\p{Pc}])|(?<![\p{L}\p{N}_\p{Mn}\p{Pc}])(?=[\p{L}\p{N}_\p{Mn}\p{Pc}]))é/u', 'subject' => 'é', 'spans' => [[0, 2]]];
        yield 'no word boundary under u' => ['pattern' => '/a\B/u', 'literal' => '/a(?:(?<=[\p{L}\p{N}_\p{Mn}\p{Pc}])(?=[\p{L}\p{N}_\p{Mn}\p{Pc}])|(?<![\p{L}\p{N}_\p{Mn}\p{Pc}])(?![\p{L}\p{N}_\p{Mn}\p{Pc}]))/u', 'subject' => 'aé', 'spans' => [[0, 1]]];
        yield 'a digit in a class under u' => ['pattern' => '/[\d_]/u', 'literal' => '/[\p{Nd}_]/u', 'subject' => '٣', 'spans' => [[0, 2]]];
        yield 'a space in a class under u' => ['pattern' => '/[\sx]/u', 'literal' => '/[\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000x]/u', 'subject' => "\u{A0}", 'spans' => [[0, 2]]];
        yield 'a non-word character in a class under u' => ['pattern' => '/[\W\d]/u', 'literal' => '/(?:[\p{Nd}]|[^\p{L}\p{N}_\p{Mn}\p{Pc}])/u', 'subject' => 'é٣', 'spans' => [[2, 4]]];
        yield 'a non-word character in a negated class under u' => ['pattern' => '/[^\W\d]/u', 'literal' => '/(?:(?![\p{Nd}])[\p{L}\p{N}_\p{Mn}\p{Pc}])/u', 'subject' => '٣é', 'spans' => [[2, 4]]];
        // An assertion repeated is read once; one that may be left out changes nothing.
        yield 'a lookahead that may be left out' => ['pattern' => '/(?=a)*b/', 'literal' => '/b/', 'subject' => 'b', 'spans' => [[0, 1]]];
        yield 'a lookahead repeated' => ['pattern' => '/(?=a)+a/', 'literal' => '/(?=a)a/', 'subject' => 'a', 'spans' => [[0, 1]]];
        yield 'a lookbehind that may be left out' => ['pattern' => '/(?<=a)?b/', 'literal' => '/b/', 'subject' => 'b', 'spans' => [[0, 1]]];
        // "{,3}" is "{0,3}" from PCRE2 10.43; JavaScript reads no such quantifier.
        yield 'an open lower bound' => ['pattern' => '/a{,3}b/', 'literal' => '/a{0,3}b/', 'subject' => 'aab', 'spans' => [[0, 3]]];
        // "\c?" is DEL; JavaScript only takes a letter after "\c".
        yield 'a control escape that is no letter' => ['pattern' => '/\c?/', 'literal' => '/\x7F/', 'subject' => "\x7F", 'spans' => [[0, 1]]];
        yield 'horizontal space in a class' => ['pattern' => '/[\hx]/', 'literal' => '/[\x09\x20\xA0x]/', 'subject' => ' ', 'spans' => [[0, 1]]];
        yield 'vertical space in a class' => ['pattern' => '/[\vx]/', 'literal' => '/[\x0A-\x0D\x85x]/', 'subject' => "\r", 'spans' => [[0, 1]]];
        yield 'a Cased_Letter property' => ['pattern' => '/\p{L&}/u', 'literal' => '/\p{LC}/u', 'subject' => 'a', 'spans' => [[0, 1]]];
        yield 'a property spelled loosely' => ['pattern' => '/\p{ lu }/u', 'literal' => '/\p{Lu}/u', 'subject' => 'A', 'spans' => [[0, 1]]];
        yield 'a binary property spelled loosely' => ['pattern' => '/\p{white space}/u', 'literal' => '/\p{White_Space}/u', 'subject' => ' ', 'spans' => [[0, 1]]];
        yield 'a binary property by its other short name' => ['pattern' => '/\p{WSpace}/u', 'literal' => '/\p{White_Space}/u', 'subject' => ' ', 'spans' => [[0, 1]]];
        yield 'a class of one non-word character under u' => ['pattern' => '/[\W]/u', 'literal' => '/(?:[^\p{L}\p{N}_\p{Mn}\p{Pc}])/u', 'subject' => 'é-', 'spans' => [[2, 3]]];
        yield 'a negated class of two complements under u' => ['pattern' => '/[^\S\W]/u', 'literal' => '/(?:(?=[\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000])[\p{L}\p{N}_\p{Mn}\p{Pc}])/u', 'subject' => 'a ', 'spans' => null];
        yield 'a bracket before a dot in a composed class' => ['pattern' => '/[\S[.]/u', 'literal' => '/(?:[\[.]|[^\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000])/u', 'subject' => '[', 'spans' => [[0, 1]]];
        yield 'horizontal space' => ['pattern' => '/\h/', 'literal' => '/[\x09\x20\xA0]/', 'subject' => "\t", 'spans' => [[0, 1]]];
        yield 'word boundaries without u' => ['pattern' => '/a\bb\B/', 'literal' => '/a\bb\B/', 'subject' => 'a bb', 'spans' => null];
        yield 'a control letter' => ['pattern' => '/\cA/', 'literal' => '/\cA/', 'subject' => "\x01", 'spans' => [[0, 1]]];
        yield 'a character without case above ASCII under i' => ['pattern' => '/a中/i', 'literal' => '/a中/i', 'subject' => 'A中', 'spans' => [[0, 4]]];
        yield 'a repetition that may match empty after a longer match' => ['pattern' => '/(?:a?b?)*c/', 'literal' => '/(?:a?b?)*c/', 'subject' => 'abc', 'spans' => [[0, 3]]];
        yield 'a repetition whose last alternative is empty' => ['pattern' => '/(?:a|)*b/', 'literal' => '/(?:a|)*b/', 'subject' => 'aab', 'spans' => [[0, 3]]];
        yield 'a negated class of complements and a member under u' => ['pattern' => '/[^x\S\W]/u', 'literal' => '/(?:(?![x])(?=[\t-\r \x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000])[\p{L}\p{N}_\p{Mn}\p{Pc}])/u', 'subject' => 'x', 'spans' => null];
        yield 'a repeated group of a class' => ['pattern' => '/([ab])+/', 'literal' => '/([ab])+/', 'subject' => 'ab', 'spans' => [[0, 2], [1, 2]]];
        yield 'a repeated group of the dot' => ['pattern' => '/(.)+/', 'literal' => '/([^\n])+/', 'subject' => 'ab', 'spans' => [[0, 2], [1, 2]]];
        yield 'a repeated group of an escape' => ['pattern' => '/(\x41)+/', 'literal' => '/(\x41)+/', 'subject' => 'AA', 'spans' => [[0, 2], [1, 2]]];
        yield 'a repeated group of a property' => ['pattern' => '/(\pL)+/u', 'literal' => '/(\p{L})+/u', 'subject' => 'ab', 'spans' => [[0, 2], [1, 2]]];
        yield 'a repeated group of a control letter' => ['pattern' => '/(\cA)+/', 'literal' => '/(\cA)+/', 'subject' => "\x01", 'spans' => [[0, 1], [0, 1]]];
        yield 'a lookahead without a group that may be left out' => ['pattern' => '/(?=(?:a))?b/', 'literal' => '/b/', 'subject' => 'b', 'spans' => [[0, 1]]];
        yield 'a quoted run with a character without case under i' => ['pattern' => '/\Qa中\E/i', 'literal' => '/a中/i', 'subject' => 'A中', 'spans' => [[0, 4]]];
        yield 'a backreference before a digit' => ['pattern' => '/(a)\1 2/x', 'literal' => '/(a)(?:\1)2/', 'subject' => 'aa2', 'spans' => [[0, 3], [0, 1]]];
        yield 'a backreference to a group always set' => ['pattern' => '/(a)(?:b|c)\1/', 'literal' => '/(a)(?:b|c)\1/', 'subject' => 'aca', 'spans' => [[0, 3], [0, 1]]];
        // JavaScript reads "\01" as the octal escape of U+0001, "a\x01" matching where PCRE wants "aa".
        yield 'a braced backreference with a leading zero' => ['pattern' => '/(a)\g{01}/', 'literal' => '/(a)\1/', 'subject' => 'aa', 'spans' => [[0, 2], [0, 1]]];
        yield 'a bare backreference with a leading zero' => ['pattern' => '/(a)\g01/', 'literal' => '/(a)\1/', 'subject' => 'aa', 'spans' => [[0, 2], [0, 1]]];
        yield 'a backreference with a leading zero before a digit' => ['pattern' => '/(a)\g{01}0/', 'literal' => '/(a)(?:\1)0/', 'subject' => 'aa0', 'spans' => [[0, 3], [0, 1]]];
        // Quoted, the braces are text: unescaped, "a{2}" is JavaScript's count, and "{2}" alone a syntax error.
        yield 'a quoted count after an atom' => ['pattern' => '/a\Q{2}\E/', 'literal' => '/a\{2\}/', 'subject' => 'a{2}', 'spans' => [[0, 4]]];
        yield 'a quoted count with no bound above' => ['pattern' => '/a\Q{2,}\E/', 'literal' => '/a\{2,\}/', 'subject' => 'a{2,}', 'spans' => [[0, 5]]];
        yield 'a quoted count alone' => ['pattern' => '/\Q{2}\E/', 'literal' => '/\{2\}/', 'subject' => '{2}', 'spans' => [[0, 3]]];
        // Control characters written as they are in the pattern; a backspace is "\b" in a class alone.
        yield 'control characters in a literal' => ['pattern' => "/a\x08\r\f\x1Bb/", 'literal' => '/a\x08\r\f\x1Bb/', 'subject' => "a\x08\r\f\x1Bb", 'spans' => [[0, 6]]];
        yield 'a backspace in a class' => ['pattern' => "/[\x08]/", 'literal' => '/[\b]/', 'subject' => "\x08", 'spans' => [[0, 1]]];
        yield 'a range from an opening bracket' => ['pattern' => '/[[-~x]/', 'literal' => '/[[-~x]/', 'subject' => '[', 'spans' => [[0, 1]]];
        yield 'a range from a letter beside a letter' => ['pattern' => '/[b-dx]/', 'literal' => '/[b-dx]/', 'subject' => 'ac', 'spans' => [[1, 2]]];
        yield 'an opening bracket before an escape in a class' => ['pattern' => '/[[\d]/', 'literal' => '/[[\d]/', 'subject' => '5', 'spans' => [[0, 1]]];
        yield 'a group set by each repetition' => ['pattern' => '/(?:(a)b)+/', 'literal' => '/(?:(a)b)+/', 'subject' => 'abab', 'spans' => [[0, 4], [2, 3]]];
        // Where a repetition may match empty, PCRE takes one empty repetition
        // and stops, JavaScript takes none: the two agree where the empty one
        // is tried last and sets no group.
        yield 'a repeated reference to a group that cannot match empty' => ['pattern' => '/(a)(\1)*b/', 'literal' => '/(a)(\1)*b/', 'subject' => 'aaab', 'spans' => [[0, 4], [0, 1], [2, 3]]];
        yield 'a counted reference to a group that cannot match empty' => ['pattern' => '/\A(abc|def)=(\1){2,3}\Z/', 'literal' => '/^(abc|def)=(\1){2,3}(?=\n?$)/', 'subject' => "def=defdefdef\n", 'spans' => [[0, 13], [0, 3], [10, 13]]];
        yield 'an optional group whose empty match sets no group' => ['pattern' => '/(?:(a)|b?)?c/', 'literal' => '/(?:(a)|b?)?c/', 'subject' => 'c', 'spans' => [[0, 1], null]];
        yield 'an optional group whose empty match sets no group, counted' => ['pattern' => '/(?:(a)|b?){0,1}c/', 'literal' => '/(?:(a)|b?){0,1}c/', 'subject' => 'bc', 'spans' => [[0, 2], null]];
        yield 'a lazy repetition in an alternative that cannot match empty' => ['pattern' => '/(?:x*?y|z?)*w/', 'literal' => '/(?:x*?y|z?)*w/', 'subject' => 'xyzw', 'spans' => [[0, 4]]];
        yield 'a lazy repetition in a lookahead' => ['pattern' => '/(?:(?=.*?b)a|c?)*b/', 'literal' => '/(?:(?=[^\n]*?b)a|c?)*b/', 'subject' => 'acab', 'spans' => [[0, 4]]];
        yield 'alternatives that all match empty' => ['pattern' => '/a(?:||)?b/', 'literal' => '/a(?:||)?b/', 'subject' => 'ab', 'spans' => [[0, 2]]];
        yield 'an empty alternative before a lookahead' => ['pattern' => '/(?:a?|(?=b))*b/', 'literal' => '/(?:a?|(?=b))*b/', 'subject' => 'aab', 'spans' => [[0, 3]]];
        yield 'a lookahead before an optional item' => ['pattern' => '/(?:(?:a|(?=b))c?)*/', 'literal' => '/(?:(?:a|(?=b))c?)*/', 'subject' => 'bc', 'spans' => [[0, 0]]];
        // JavaScript matches a lookbehind right to left: where each branch
        // has one length and no group in it repeats, it splits the branch
        // as PCRE does.
        yield 'groups in lookbehind branches of one length each' => ['pattern' => '/(?<=(a)|(bc))d/', 'literal' => '/(?<=(a)|(bc))d/', 'subject' => 'bcd', 'spans' => [[2, 3], null, [0, 2]]];
        yield 'a group in a negative lookbehind of more than one length' => ['pattern' => '/(?<!(ab|a)b?)c/', 'literal' => '/(?<!(ab|a)b?)c/', 'subject' => 'xc', 'spans' => [[1, 2], null]];
        yield 'a group after a lookbehind of more than one length' => ['pattern' => '/(?<=a{1,2})(b)/', 'literal' => '/(?<=a{1,2})(b)/', 'subject' => 'aab', 'spans' => [[2, 3], [2, 3]]];
        yield 'a reference in a lookbehind to an earlier group' => ['pattern' => '/(a)(?<=\1)b/', 'literal' => '/(a)(?<=\1)b/', 'subject' => 'ab', 'spans' => [[0, 2], [0, 1]]];
        yield 'a group once in a lookbehind' => ['pattern' => '/(?<=(a){1})b/', 'literal' => '/(?<=(a){1})b/', 'subject' => 'ab', 'spans' => [[1, 2], [0, 1]]];
        yield 'a group beside a count in a lookbehind' => ['pattern' => '/(?<=(a)b{2})c/', 'literal' => '/(?<=(a)b{2})c/', 'subject' => 'abbc', 'spans' => [[3, 4], [0, 1]]];
        yield 'a group of one character under u in a lookbehind' => ['pattern' => '/(?<=(é|a))b/u', 'literal' => '/(?<=(é|a))b/u', 'subject' => 'éb', 'spans' => [[2, 3], [0, 2]]];
        // A regex literal ends at a line terminator, U+2028 and U+2029
        // included: a literal writes them as escapes, which every flag reads.
        yield 'a line separator written as it is' => ['pattern' => "/a\u{2028}b/u", 'literal' => '/a\u2028b/u', 'subject' => "a\u{2028}b", 'spans' => [[0, 5]]];
        yield 'a paragraph separator in a class' => ['pattern' => "/[x\u{2029}]+/u", 'literal' => '/[x\u2029]+/u', 'subject' => "\u{2029}x", 'spans' => [[0, 4]]];
        // "//" opens a comment, not a regex literal: an empty pattern is
        // written "(?:)", as RegExp's source spells it.
        yield 'an empty pattern' => ['pattern' => '//', 'literal' => '/(?:)/', 'subject' => 'a', 'spans' => [[0, 0]]];
        yield 'a pattern of a comment alone' => ['pattern' => '/(?#c)/u', 'literal' => '/(?:)/u', 'subject' => 'a', 'spans' => [[0, 0]]];
        // A relative reference names a group by its distance: "-1" is the
        // last group opened before it. JavaScript numbers it.
        yield 'a relative reference' => ['pattern' => '/(a)\g{-1}/', 'literal' => '/(a)\1/', 'subject' => 'xaa', 'spans' => [[1, 3], [1, 2]]];
        yield 'a relative reference without braces' => ['pattern' => '/(a)(b)\g-2/', 'literal' => '/(a)(b)\1/', 'subject' => 'aba', 'spans' => [[0, 3], [0, 1], [1, 2]]];
        yield 'a relative reference to a named group' => ['pattern' => '/(?<n>a)(b)\g{-2}/u', 'literal' => '/(?<n>a)(b)\1/u', 'subject' => 'aba', 'spans' => [[0, 3], [0, 1], [1, 2]]];
        yield 'a relative reference inside a later group' => ['pattern' => '/(a)(b)((c)\g{-3})/', 'literal' => '/(a)(b)((c)\2)/', 'subject' => 'abcb', 'spans' => [[0, 4], [0, 1], [1, 2], [2, 4], [2, 3]]];
        yield 'a relative reference before a digit' => ['pattern' => '/(a)\g{-1}0/', 'literal' => '/(a)(?:\1)0/', 'subject' => 'aa0', 'spans' => [[0, 3], [0, 1]]];
    }

    /**
     * @param list<?array{int, int}>|null $spans byte offsets, as preg_match() gives them
     */
    #[Test]
    #[DataProvider('provideRefusedPatterns')]
    public function test_refuses_what_javascript_cannot_read_as_pcre_does(string $pattern, string $message, string $subject, ?array $spans, string $javaScript): void
    {
        // What PCRE does and what JavaScript would do in its place, checked
        // with node, differ: the construct is refused.
        $this->requiresPcre2For($pattern, self::NEWER_REFUSED_RELEASES);
        $this->assertSame($spans, self::spans($pattern, $subject), 'Oracle: '.$pattern.'; JavaScript '.$javaScript);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains($message);

        Regex::create(['cache' => null])->transpile($pattern, 'javascript');
    }

    /**
     * @return iterable<string, array{pattern: string, message: string, subject: string, spans: list<?array{int, int}>|null, javaScript: string}>
     */
    public static function provideRefusedPatterns(): iterable
    {
        // A relative reference is read with the number it stands for, and
        // refused as that number would be.
        yield 'a relative reference to a group that may be unset' => [
            'pattern' => '/(a)?\g{-1}b/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => null, 'javaScript' => 'matches "b": a reference to an unset group matches the empty string',
        ];
        yield 'a forward relative reference' => [
            'pattern' => '/(?:\g{+1}b|(a))+/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => null, 'javaScript' => 'matches "b": the group has not matched when the reference is read',
        ];
        yield 'a relative reference in a lookbehind to its group' => [
            'pattern' => '/(?<=(a)\g{-1})b/', 'message' => 'A backreference to a group of the same lookbehind cannot be carried into JavaScript',
            'subject' => 'ab', 'spans' => null, 'javaScript' => 'matches "b": right to left, the reference is read before its group',
        ];
        yield 'a reference to a group that may be unset' => [
            'pattern' => '/(a)|b\1/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => null, 'javaScript' => 'matches "b": a reference to an unset group matches the empty string',
        ];
        yield 'a reference inside its own group' => [
            'pattern' => '/(a|b\1)+/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'aba', 'spans' => [[0, 3], [1, 3]], 'javaScript' => 'matches "ab" only: the reference matches empty inside its own group',
        ];
        yield 'a group a repetition may skip' => [
            'pattern' => '/(?:(a)|b)+/', 'message' => 'A capturing group a repetition may leave unset cannot be carried into JavaScript',
            'subject' => 'ab', 'spans' => [[0, 2], [0, 1]], 'javaScript' => 'leaves the group unset: each repetition starts with its groups unset',
        ];
        yield 'a group in a repetition that may match empty' => [
            'pattern' => '/(a?)+/', 'message' => 'A capturing group in a repetition that may match empty cannot be carried into JavaScript',
            'subject' => 'a', 'spans' => [[0, 1], [1, 1]], 'javaScript' => 'gives the group "a": an empty repetition is never taken',
        ];
        yield 'a group in a lookahead that may be left out' => [
            'pattern' => '/(?=(a))?a/', 'message' => 'A capturing group in an assertion that may be left out cannot be carried into this target',
            'subject' => 'a', 'spans' => [[0, 1], [0, 1]], 'javaScript' => 'leaves the group unset',
        ];
        yield 'a repetition that prefers to match empty' => [
            'pattern' => '/(?:a|(?=b)|.)*/', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => [[0, 0]], 'javaScript' => 'matches "b": the empty repetition is refused, and "." taken instead',
        ];
        yield 'a lazy repetition that may be left out' => [
            'pattern' => '/(?:a??)*/', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'a', 'spans' => [[0, 0]], 'javaScript' => 'matches "a": the empty repetition is refused, and "a" taken instead',
        ];
        yield 'an empty alternative first in a repetition' => [
            'pattern' => '/(?:|a)*/', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'a', 'spans' => [[0, 0]], 'javaScript' => 'matches "a"',
        ];
        yield 'a lazy repetition nested in a repetition' => [
            'pattern' => '/(?:(?:a??)b?)*/', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'a', 'spans' => [[0, 0]], 'javaScript' => 'matches "a"',
        ];
        yield 'a greedy repetition made lazy by U' => [
            'pattern' => '/(?:a?)*/U', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'a', 'spans' => [[0, 0]], 'javaScript' => 'matches "a" with "(?:a??)*"',
        ];
        yield 'a reference to a group one alternative sets' => [
            'pattern' => '/(?:(a)|b)\1/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => null, 'javaScript' => 'matches "b"',
        ];
        yield 'a reference to a group in a negative lookahead' => [
            'pattern' => '/(?!(a))\1/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => null, 'javaScript' => 'matches the empty string',
        ];
        yield 'a group in a repetition whose body may match empty' => [
            'pattern' => '/((?:a?)+)*/', 'message' => 'A capturing group in a repetition that may match empty cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => [[0, 0], [0, 0]], 'javaScript' => 'leaves the group unset',
        ];
        yield 'an optional group that may match empty' => [
            'pattern' => '/(a?)?c/', 'message' => 'A capturing group in a repetition that may match empty cannot be carried into JavaScript',
            'subject' => 'c', 'spans' => [[0, 1], [0, 0]], 'javaScript' => 'leaves the group unset: the empty repetition is refused',
        ];
        yield 'a repeated reference to a group that may match empty' => [
            'pattern' => '/(a?)(\1)*b/', 'message' => 'A capturing group in a repetition that may match empty cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => [[0, 1], [0, 0], [0, 0]], 'javaScript' => 'leaves group 2 unset: the empty repetition is refused',
        ];
        yield 'an empty alternative after an optional item' => [
            'pattern' => '/(?:c?(?:|a))*/', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'a', 'spans' => [[0, 0]], 'javaScript' => 'matches "a"',
        ];
        yield 'a lazy repetition nested in a greedy one' => [
            'pattern' => '/(?:(?:a*)*?)*/', 'message' => 'A repetition that may match empty before it tries a longer match cannot be carried into JavaScript',
            'subject' => 'aa', 'spans' => [[0, 0]], 'javaScript' => 'matches "aa"',
        ];
        yield 'a named group alone in a lookahead that may be left out' => [
            'pattern' => '/(?=(?<n>a))?a/', 'message' => 'A capturing group in an assertion that may be left out cannot be carried into this target',
            'subject' => 'a', 'spans' => [[0, 1], [0, 1]], 'javaScript' => 'leaves the group unset',
        ];
        yield 'a named reference to a group that may be unset' => [
            'pattern' => '/(?<n>a)|b\k<n>/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript',
            'subject' => 'b', 'spans' => null, 'javaScript' => 'matches "b"',
        ];
        yield 'a named group in a lookahead that may be left out' => [
            'pattern' => '/(?=(?:(?<n>a)))?a/', 'message' => 'A capturing group in an assertion that may be left out cannot be carried into this target',
            'subject' => 'a', 'spans' => [[0, 1], [0, 1]], 'javaScript' => 'leaves the group unset',
        ];
        yield 'an uppercase character above ASCII under i without u' => [
            'pattern' => '/É/i', 'message' => 'Without u, PCRE matches a character above ASCII in its own case only under /i',
            'subject' => 'é', 'spans' => null, 'javaScript' => '/É/i matches "é"',
        ];
        yield 'a case property under i' => [
            'pattern' => '/\p{Lu}/iu', 'message' => 'A case property under /i cannot be carried into JavaScript',
            'subject' => 'ı', 'spans' => [[0, 2]], 'javaScript' => 'leaves out "ı", which no uppercase letter folds to',
        ];
        yield 'the mirrored characters' => [
            'pattern' => '/\p{Bidi_Mirrored}/u', 'message' => 'PCRE2 reads \p{Bidi_Mirrored} as the characters that have a mirror image, and JavaScript as all that are mirrored, "∑" among them: write the characters to match.',
            'subject' => '∑', 'spans' => null, 'javaScript' => 'matches "∑"',
        ];
        yield 'a character above ASCII under i without u' => [
            'pattern' => '/é/i', 'message' => 'Without u, PCRE matches a character above ASCII in its own case only under /i',
            'subject' => 'É', 'spans' => null, 'javaScript' => '/é/i matches "É"',
        ];
        yield 'a non-atomic lookahead' => [
            'pattern' => '/(*napla:(a+))a\1/', 'message' => 'Non-atomic assertions are not supported in JavaScript.',
            'subject' => 'aaa', 'spans' => [[0, 3], [0, 2]], 'javaScript' => 'has atomic lookaheads only: (?=(a+))a\1 fails on "aaa"',
        ];
        yield 'a group split otherwise in a lookbehind' => [
            'pattern' => '/(?<=a?(a{1,2})b)c\1/', 'message' => 'A capturing group in a lookbehind of more than one length cannot be carried into JavaScript',
            'subject' => 'aabca', 'spans' => [[3, 5], [1, 2]], 'javaScript' => 'finds nothing: matching the lookbehind right to left, the group takes "aa"',
        ];
        // The atomic group commits to nothing and is printed plain: the
        // group around it is refused all the same.
        yield 'a group split otherwise around an atomic group in a lookbehind' => [
            'pattern' => '/(?<=a?((?>a{1,2}))b)c\1/', 'message' => 'A capturing group in a lookbehind of more than one length cannot be carried into JavaScript',
            'subject' => 'aabca', 'spans' => [[3, 5], [1, 2]], 'javaScript' => 'finds nothing: matching the lookbehind right to left, the group takes "aa"',
        ];
        yield 'a group of more than one length in a lookbehind' => [
            'pattern' => '/(?<=(ab|a)b?)c/', 'message' => 'A capturing group in a lookbehind of more than one length cannot be carried into JavaScript',
            'subject' => 'abc', 'spans' => [[2, 3], [0, 2]], 'javaScript' => 'gives the group "a"',
        ];
        yield 'a group repeated in a lookbehind' => [
            'pattern' => '/(?<=(.){2})$/', 'message' => 'A capturing group repeated in a lookbehind cannot be carried into JavaScript',
            'subject' => 'ab', 'spans' => [[2, 2], [1, 2]], 'javaScript' => 'gives the group "a", the repetition it takes last',
        ];
        yield 'a group in a repeated group of a lookbehind' => [
            'pattern' => '/(?<=x(?:a(b)){2})c/', 'message' => 'A capturing group repeated in a lookbehind cannot be carried into JavaScript',
            'subject' => 'xababc', 'spans' => [[5, 6], [4, 5]], 'javaScript' => 'gives the group the first "b"',
        ];
        yield 'a reference to a group of the same lookbehind' => [
            'pattern' => '/(?<=(a)\1)b/', 'message' => 'A backreference to a group of the same lookbehind cannot be carried into JavaScript',
            'subject' => 'ab', 'spans' => null, 'javaScript' => 'matches "b": the reference is read before its group, and matches empty',
        ];
        yield 'a reference to a group of the same negative lookbehind' => [
            'pattern' => '/(?<!(a)\1)b/', 'message' => 'A backreference to a group of the same lookbehind cannot be carried into JavaScript',
            'subject' => 'ab', 'spans' => [[1, 2], null], 'javaScript' => 'finds nothing: the lookbehind holds, the reference matching empty',
        ];
        yield 'a property of PCRE alone' => [
            'pattern' => '/\p{Xan}/u', 'message' => 'Unsupported Unicode property in JavaScript: Xan.',
            'subject' => '1', 'spans' => [[0, 1]], 'javaScript' => 'has no property Xan: the pattern does not compile',
        ];
    }

    #[Test]
    public function test_a_caret_under_m_needs_lookbehind(): void
    {
        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Lookbehind is disabled for JavaScript targets');

        Regex::create(['cache' => null])->transpile('/^a/m', 'javascript', new TranspileOptions(allowLookbehind: false));
    }

    #[Test]
    public function test_a_word_boundary_under_u_needs_lookbehind(): void
    {
        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Lookbehind is disabled for JavaScript targets');

        Regex::create(['cache' => null])->transpile('/\bé/u', 'javascript', new TranspileOptions(allowLookbehind: false));
    }

    /**
     * @param array{string, string} $expected the message, and the pattern from the position it points at, the body counted after the delimiter
     */
    #[Test]
    #[DataProvider('provideRefusalsAndTheirPositions')]
    public function test_a_refusal_names_the_construct_and_points_at_it(string $pattern, ?TranspileOptions $options, array $expected): void
    {
        try {
            Regex::create(['cache' => null])->transpile($pattern, 'javascript', $options);
            $refusal = null;
        } catch (TranspileException $e) {
            $refusal = [$e->getMessage(), substr($pattern, 1 + (int) $e->offset)];
        }

        $this->assertSame($expected, $refusal);
    }

    /**
     * @return iterable<string, array{pattern: string, options: ?TranspileOptions, expected: array{string, string}}>
     */
    public static function provideRefusalsAndTheirPositions(): iterable
    {
        yield 'the start of the match attempt' => ['pattern' => '/\Ga/', 'options' => null, 'expected' => ['\G is not supported in JavaScript. Where it opens the pattern, write the A flag instead, as "/a/A" for "/\Ga/".', '\Ga/']];
        yield 'a word boundary under u without lookbehind' => ['pattern' => '/a\b/u', 'options' => new TranspileOptions(allowLookbehind: false), 'expected' => ['Lookbehind is disabled for JavaScript targets: \b under u needs one to read a Unicode word boundary.', '\b/u']];
        // The first construct JavaScript reads otherwise is the one named, and pointed at.
        yield 'a divergence inside a repetition that diverges too' => ['pattern' => '/(?:(a)|b\1)+/', 'options' => null, 'expected' => ['A backreference to a group that may not have matched cannot be carried into JavaScript: there it matches the empty string, where PCRE fails.', '\1)+/']];
        yield 'the first of two divergences' => ['pattern' => '/(a)|b\1(?:(c)|d)+/', 'options' => null, 'expected' => ['A backreference to a group that may not have matched cannot be carried into JavaScript: there it matches the empty string, where PCRE fails.', '\1(?:(c)|d)+/']];
    }

    #[Test]
    public function test_notes_the_whitespace_classes(): void
    {
        $this->assertContains('Converted \h (horizontal whitespace) to character class.', Regex::create(['cache' => null])->transpile('/\h/', 'javascript')->notes);
        $this->assertContains('Converted \v (vertical whitespace) to character class.', Regex::create(['cache' => null])->transpile('/\v/', 'javascript')->notes);
    }

    #[Test]
    public function test_notes_the_flags_applied_while_printing(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^a$/mD', 'javascript');

        $this->assertSame('', $result->flags);
        $this->assertContains('Applied /m: "^" and "$" are written for lines ended by "\n" alone, as PCRE reads them.', $result->notes);
        $this->assertContains('Applied /D: "$" is written for the end of the subject alone.', $result->notes);
    }

    /**
     * @return list<?array{int, int}>|null
     */
    private static function spans(string $pattern, string $subject): ?array
    {
        if (1 !== preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        return array_values(array_map(static fn (array $match): ?array => null === $match[0] ? null : [$match[1], $match[1] + \strlen($match[0])], array_filter($matches, is_int(...), \ARRAY_FILTER_USE_KEY)));
    }
}
