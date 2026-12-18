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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two findings of one rule on one pattern read apart: each message names
 * the piece it is about, quoted as written (on one line, without the layout
 * x skips and the comments, on thirty columns at most), and where it stands
 * in the pattern, "at offset N", N being the offset the finding reports, in
 * bytes of the body. A numbered or named group is named by its label, which
 * adds where the group starts when another group shares its number or name.
 * Each finding also carries its message without its own offset, the words
 * a PHPStan baseline keeps.
 */
final class FindingsNameTheirPlaceTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param list<string>        $messages the messages of the rule, in the order of their offsets
     * @param array<string, bool> $rules    the rules turned on or off beside the defaults
     */
    #[Test]
    #[DataProvider('provideFindingsThatRepeat')]
    public function test_each_finding_of_a_rule_names_its_place(string $pattern, string $ruleId, array $messages, array $rules = []): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');

        $violations = self::violations($pattern, $ruleId, $rules);
        $found = array_map(static fn (RuleViolation $violation): string => $violation->message, $violations);

        $this->assertSame($messages, $found, $pattern);
        $this->assertSame($found, array_values(array_unique($found)), 'Two findings of one rule read apart.');
        foreach ($violations as $violation) {
            $this->assertNamesItsOffset($violation);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, ruleId: string, messages: list<string>, rules?: array<string, bool>}>
     */
    public static function provideFindingsThatRepeat(): iterable
    {
        yield 'redundant classes' => [
            'pattern' => '/[aa][bb]/',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "[aa]" at offset 0 holds redundant elements.',
                'Character class "[bb]" at offset 4 holds redundant elements.',
            ],
        ];

        yield 'a redundant class past thirty columns' => [
            'pattern' => '/[abcdefghijklmnopqrstuvwxyz0123456789a]x[aa]/',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "[abcdefghijklmnopqrstuvwxyz012…" at offset 0 holds redundant elements.',
                'Character class "[aa]" at offset 40 holds redundant elements.',
            ],
        ];

        yield 'quantifiers that match once' => [
            'pattern' => '/a{1}b{1}/',
            'ruleId' => 'regex.lint.quantifier.useless',
            'messages' => [
                'Quantifier in "a{1}" at offset 0 is redundant; it matches exactly once.',
                'Quantifier in "b{1}" at offset 4 is redundant; it matches exactly once.',
            ],
        ];

        yield 'quantifiers parted from their atoms by a comment of x' => [
            'pattern' => "/(?x)a #c\n {1}b{1}/",
            'ruleId' => 'regex.lint.quantifier.useless',
            'messages' => [
                'Quantifier in "a{1}" at offset 4 is redundant; it matches exactly once.',
                'Quantifier in "b{1}" at offset 13 is redundant; it matches exactly once.',
            ],
        ];

        yield 'quantifiers parted from their atoms by a comment group' => [
            'pattern' => '/a(?#c){1}b(?#d){1}/',
            'ruleId' => 'regex.lint.quantifier.useless',
            'messages' => [
                'Quantifier in "a{1}" at offset 0 is redundant; it matches exactly once.',
                'Quantifier in "b{1}" at offset 9 is redundant; it matches exactly once.',
            ],
        ];

        // A line comment of x ends where the newline convention ends a line:
        // a lone carriage return does not end it by default, a form feed
        // does under (*ANY).
        yield 'quantifiers parted from their atoms by a comment a carriage return does not end' => [
            'pattern' => "/a #c\rd\n{1}b #e\rf\n{1}/x",
            'ruleId' => 'regex.lint.quantifier.useless',
            'messages' => [
                'Quantifier in "a{1}" at offset 0 is redundant; it matches exactly once.',
                'Quantifier in "b{1}" at offset 10 is redundant; it matches exactly once.',
            ],
        ];

        yield 'quantifiers parted from their atoms by a comment a form feed ends under (*ANY)' => [
            'pattern' => "/(*ANY)(?x)a #c\f{1}b #d\f{1}/",
            'ruleId' => 'regex.lint.quantifier.useless',
            'messages' => [
                'Quantifier in "a{1}" at offset 10 is redundant; it matches exactly once.',
                'Quantifier in "b{1}" at offset 18 is redundant; it matches exactly once.',
            ],
        ];

        // x skips more than the ASCII spaces: U+200E and U+200F under u.
        yield 'quantifiers parted from their atoms by marks x skips under u' => [
            'pattern' => "/a\u{200E}{1}b\u{200F}{1}/xu",
            'ruleId' => 'regex.lint.quantifier.useless',
            'messages' => [
                'Quantifier in "a{1}" at offset 0 is redundant; it matches exactly once.',
                'Quantifier in "b{1}" at offset 7 is redundant; it matches exactly once.',
            ],
        ];

        // A class of hundreds of bytes is read no further than its cut: the
        // reading stops inside a character of two, three or four bytes, or
        // right after one, and the quote still shows the characters, never
        // their bytes.
        yield 'a long class of two-byte characters' => [
            'pattern' => '/['.str_repeat('é', 200).'][aa]/u',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "['.str_repeat('é', 29).'…" at offset 0 holds redundant elements.',
                'Character class "[aa]" at offset 402 holds redundant elements.',
            ],
        ];

        yield 'a long class of three-byte characters' => [
            'pattern' => '/['.str_repeat('€', 100).'][aa]/u',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "['.str_repeat('€', 29).'…" at offset 0 holds redundant elements.',
                'Character class "[aa]" at offset 302 holds redundant elements.',
            ],
        ];

        yield 'a long class of four-byte characters' => [
            'pattern' => '/['.str_repeat('𝄞', 100).'][aa]/u',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "['.str_repeat('𝄞', 29).'…" at offset 0 holds redundant elements.',
                'Character class "[aa]" at offset 402 holds redundant elements.',
            ],
        ];

        yield 'a long class read up to the end of a four-byte character' => [
            'pattern' => '/[abc'.str_repeat('𝄞', 100).'][aa]/u',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "[abc'.str_repeat('𝄞', 26).'…" at offset 0 holds redundant elements.',
                'Character class "[aa]" at offset 405 holds redundant elements.',
            ],
        ];

        yield 'a class cut before a Unicode property it holds' => [
            'pattern' => '/[abcdefghijklmnopqrstuvwxy\p{Greek}a][aa]/u',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "[abcdefghijklmnopqrstuvwxy…" at offset 0 holds redundant elements.',
                'Character class "[aa]" at offset 37 holds redundant elements.',
            ],
        ];

        yield 'a class cut before a character it names' => [
            'pattern' => '/[abcdefghijklmnopqrstuvwx\N{U+00E9}a][bb]/u',
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "[abcdefghijklmnopqrstuvwx…" at offset 0 holds redundant elements.',
                'Character class "[bb]" at offset 37 holds redundant elements.',
            ],
        ];

        // Without u a piece is spelled byte by byte when its node holds a
        // byte no UTF-8 holds, however far past the cut that byte stands.
        yield 'classes holding a byte no UTF-8 holds, past their cut and before it' => [
            'pattern' => '/[é'.str_repeat('b', 300)."\xFF][ébb\xFF]/",
            'ruleId' => 'regex.lint.charclass.redundant',
            'messages' => [
                'Character class "[\xC3\xA9'.str_repeat('b', 21).'…" at offset 0 holds redundant elements.',
                'Character class "[\xC3\xA9bb\xFF]" at offset 305 holds redundant elements.',
            ],
        ];

        yield 'class elements another element holds' => [
            'pattern' => '/[a-z\w][0-9\d]/',
            'ruleId' => 'regex.lint.charclass.duplicateChars',
            'messages' => [
                'Character class element "a-z" at offset 1 is a duplicate that adds no new match.',
                'Character class element "0-9" at offset 8 is a duplicate that adds no new match.',
            ],
        ];

        // PHP-CS-Fixer's PhpdocNullableTypeFixer, reduced: a named group,
        // a non-capturing group and the pattern itself.
        yield 'empty alternatives in a named group, a group and the pattern' => [
            'pattern' => '/(?<a>x|)(?:y|)z|/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in named group "(?<a>x|)" has an empty alternative at offset 7.',
                'Alternation in group "(?:y|)" has an empty alternative at offset 13.',
                'The pattern has an empty alternative at offset 16.',
            ],
        ];

        yield 'empty alternatives in capturing groups' => [
            'pattern' => '/(a|)(b|)/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(a|)" has an empty alternative at offset 3.',
                'Alternation in capturing group 2 "(b|)" has an empty alternative at offset 7.',
            ],
        ];

        yield 'empty alternatives first in their group' => [
            'pattern' => '/(|a)x(|b)/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(|a)" has an empty alternative at offset 1.',
                'Alternation in capturing group 2 "(|b)" has an empty alternative at offset 6.',
            ],
        ];

        yield 'empty alternatives in a lookahead and an atomic group' => [
            'pattern' => '/(?=a|)b(?>c|)d/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?=a|)" has an empty alternative at offset 5.',
                'Alternation in group "(?>c|)" has an empty alternative at offset 12.',
            ],
        ];

        yield 'empty alternatives in a lookbehind and a negative lookahead' => [
            'pattern' => '/(?<=a|)b(?!c|)d/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?<=a|)" has an empty alternative at offset 6.',
                'Alternation in group "(?!c|)" has an empty alternative at offset 13.',
            ],
        ];

        yield 'an empty alternative at the start of the pattern' => [
            'pattern' => '/|a(?:b|)/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'The pattern has an empty alternative at offset 0.',
                'Alternation in group "(?:b|)" has an empty alternative at offset 7.',
            ],
        ];

        yield 'the innermost group holding the alternation' => [
            'pattern' => '/(?:x(a|))(?:y|)/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(a|)" has an empty alternative at offset 7.',
                'Alternation in group "(?:y|)" has an empty alternative at offset 14.',
            ],
        ];

        yield 'empty alternatives in a long group and a group setting a flag' => [
            'pattern' => '/(?:abcdefghijklmnopqrstuvwxyz0123456789|)x(?i:a|)/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?:abcdefghijklmnopqrstuvwxyz0…" has an empty alternative at offset 40.',
                'Alternation in group "(?i:a|)" has an empty alternative at offset 48.',
            ],
        ];

        // The quote leaves the layout out, the offset counts it.
        yield 'empty alternatives laid out under x' => [
            'pattern' => '/( a | ) x (?: b | )/x',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(a|)" has an empty alternative at offset 5.',
                'Alternation in group "(?:b|)" has an empty alternative at offset 17.',
            ],
        ];

        // A comment between an atom and its quantifier falls inside the
        // quantifier, which ends past the alternative holding it: the quote
        // reads each piece of the group once, and nothing past it.
        yield 'empty alternatives after quantifiers parted from their atoms by a comment' => [
            'pattern' => "/(?:a #c\n{1}|)ABCDEFGHIJKLMNOPQRSTUVWXYZ(?:b #d\n{1}|)/x",
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?:a{1}|)" has an empty alternative at offset 12.',
                'Alternation in group "(?:b{1}|)" has an empty alternative at offset 51.',
            ],
        ];

        // A quantifier is quoted as written, its lazy or possessive mark
        // included, without the layout before it.
        yield 'empty alternatives after a possessive and a lazy quantifier laid out under x' => [
            'pattern' => '/(?:a ++|)b(?:c {1,2}?|)/x',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?:a++|)" has an empty alternative at offset 8.',
                'Alternation in group "(?:c{1,2}?|)" has an empty alternative at offset 22.',
            ],
        ];

        // x skips more than the ASCII spaces: U+2028 under u, the byte 0x85
        // without it. The quote leaves them out as it leaves the spaces.
        yield 'empty alternatives laid out with line separators under u' => [
            'pattern' => "/(?:a\u{2028}b|)c(?:d\u{2028}e|)/xu",
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?:ab|)" has an empty alternative at offset 9.',
                'Alternation in group "(?:de|)" has an empty alternative at offset 20.',
            ],
        ];

        yield 'empty alternatives laid out with next-line bytes without u' => [
            'pattern' => "/(?:a\x85b|)c(?:d\x85e|)/x",
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in group "(?:ab|)" has an empty alternative at offset 7.',
                'Alternation in group "(?:de|)" has an empty alternative at offset 16.',
            ],
        ];

        // The offset counts bytes: "é" and "ü" take two each.
        yield 'empty alternatives after letters past ASCII under u' => [
            'pattern' => '/é(a|)ü(b|)/u',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(a|)" has an empty alternative at offset 5.',
                'Alternation in capturing group 2 "(b|)" has an empty alternative at offset 11.',
            ],
        ];

        yield 'empty alternatives between braces' => [
            'pattern' => '{(a|)x(b|)}',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(a|)" has an empty alternative at offset 3.',
                'Alternation in capturing group 2 "(b|)" has an empty alternative at offset 8.',
            ],
        ];

        // A branch reset gives both groups number 1: each label says where
        // its group starts, then the message where the alternative is.
        yield 'empty alternatives in groups a branch reset numbers alike' => [
            'pattern' => '/(?|(a|)|(b|))/',
            'ruleId' => 'regex.lint.alternation.empty',
            'messages' => [
                'Alternation in capturing group 1 "(a|)" at offset 3 has an empty alternative at offset 6.',
                'Alternation in capturing group 1 "(b|)" at offset 8 has an empty alternative at offset 11.',
            ],
        ];

        yield 'two alternations whose branches overlap alike' => [
            'pattern' => '/(?:\d+|[0-4]a)+x(?:\d+|[0-4]a)+/',
            'ruleId' => 'regex.lint.overlap.charset',
            'messages' => [
                'Alternation at offset 3 has branches "\d+" and "[0-4]a" with overlapping character sets, which may cause unnecessary backtracking.',
                'Alternation at offset 19 has branches "\d+" and "[0-4]a" with overlapping character sets, which may cause unnecessary backtracking.',
            ],
        ];

        yield 'inline flags already set globally' => [
            'pattern' => '/a(?i)b(?i)c/i',
            'ruleId' => 'regex.lint.flag.redundant',
            'messages' => [
                "Inline flag 'i' in \"(?i)\" at offset 1 is redundant; it is already set globally.",
                "Inline flag 'i' in \"(?i)\" at offset 6 is redundant; it is already set globally.",
            ],
        ];

        yield 'inline flags already set by an earlier group' => [
            'pattern' => '/(?i)a(?i)b(?i)c/',
            'ruleId' => 'regex.lint.flag.redundant',
            'messages' => [
                "Inline flag 'i' in \"(?i)\" at offset 5 is redundant; it is already set by an earlier inline flag group.",
                "Inline flag 'i' in \"(?i)\" at offset 10 is redundant; it is already set by an earlier inline flag group.",
            ],
        ];

        // One group, one offset: the flag tells the three apart.
        yield 'three flags of one group already set globally' => [
            'pattern' => '/(?ims)a/ims',
            'ruleId' => 'regex.lint.flag.redundant',
            'messages' => [
                "Inline flag 'i' in \"(?ims)\" at offset 0 is redundant; it is already set globally.",
                "Inline flag 'm' in \"(?ims)\" at offset 0 is redundant; it is already set globally.",
                "Inline flag 's' in \"(?ims)\" at offset 0 is redundant; it is already set globally.",
            ],
        ];

        yield 'inline flags unset where they are not set' => [
            'pattern' => '/(?i)a(?-s)b(?-m)/',
            'ruleId' => 'regex.lint.flag.redundant',
            'messages' => [
                "Inline flag '-s' in \"(?-s)\" at offset 5 is redundant; the flag is not set at this position.",
                "Inline flag '-m' in \"(?-m)\" at offset 11 is redundant; the flag is not set at this position.",
            ],
        ];

        yield 'inline flags overriding an earlier group' => [
            'pattern' => '/(?i)a(?-i)b(?i)c(?-i)d/',
            'ruleId' => 'regex.lint.flag.override',
            'messages' => [
                "Inline flag '-i' in \"(?-i)\" at offset 5 overrides a flag set by an earlier inline flag group.",
                "Inline flag '-i' in \"(?-i)\" at offset 16 overrides a flag set by an earlier inline flag group.",
            ],
        ];

        // A scoped group is quoted whole, on thirty columns at most.
        yield 'scoped groups overriding a modifier' => [
            'pattern' => '/(?-i:abcdefghijklmnopqrstuvwxyz)(?-i:a)/i',
            'ruleId' => 'regex.lint.flag.override',
            'messages' => [
                "Inline flag '-i' in \"(?-i:abcdefghijklmnopqrstuvwxy…\" at offset 0 overrides a flag set globally.",
                "Inline flag '-i' in \"(?-i:a)\" at offset 32 overrides a flag set globally.",
            ],
        ];

        // The first finding sits on the left quantifier, the second on the
        // right one: the offset follows the quantifier it is about.
        yield 'concatenated quantifiers, one tightened on each side' => [
            'pattern' => '/\d+\w+-\w+\d+/',
            'ruleId' => 'regex.lint.quantifier.concatenation',
            'messages' => [
                'Concatenated quantifiers "\d+" at offset 0 and "\w+" can be optimized: one character set is a subset of the other.',
                'Concatenated quantifiers "\w+" and "\d+" at offset 10 can be optimized: one character set is a subset of the other.',
            ],
        ];

        yield 'concatenated quantifiers whose second may match nothing' => [
            'pattern' => '/\w+\d*-\w+\d*/',
            'ruleId' => 'regex.lint.quantifier.concatenation',
            'messages' => [
                'Concatenated quantifiers "\w+" and "\d*" at offset 3 can be optimized: one character set is a subset of the other.',
                'Concatenated quantifiers "\w+" and "\d*" at offset 10 can be optimized: one character set is a subset of the other.',
            ],
        ];

        // A loop that captures nothing has no label: it is quoted, and the
        // offset is the finding's own.
        yield 'nested loops in groups that capture nothing' => [
            'pattern' => '/x(?:a+)+y(?:b+)+z/',
            'ruleId' => 'regex.lint.quantifier.nested',
            'messages' => [
                'Nested quantifiers in "(?:a+)" at offset 1 can cause catastrophic backtracking.',
                'Nested quantifiers in "(?:b+)" at offset 9 can cause catastrophic backtracking.',
            ],
        ];

        // The comment falls inside the inner quantifier, which ends past
        // the sequence holding it: the quote reads the quantifier once.
        yield 'nested loops whose inner quantifier follows a comment group' => [
            'pattern' => '/(?:a(?#c)+)+b(?:a(?#d)+)+c/',
            'ruleId' => 'regex.lint.quantifier.nested',
            'messages' => [
                'Nested quantifiers in "(?:a+)" at offset 0 can cause catastrophic backtracking.',
                'Nested quantifiers in "(?:a+)" at offset 13 can cause catastrophic backtracking.',
            ],
        ];

        yield 'loops around a dot-star' => [
            'pattern' => '/(?:.*a)+(?:.*b)+/',
            'ruleId' => 'regex.lint.dotstar.nested',
            'messages' => [
                'Unbounded quantifier "(?:.*a)+" at offset 0 wraps a dot-star, which can cause severe backtracking.',
                'Unbounded quantifier "(?:.*b)+" at offset 8 wraps a dot-star, which can cause severe backtracking.',
            ],
        ];

        yield 'the same suspicious range twice' => [
            'pattern' => '/[A-z][A-z]/',
            'ruleId' => 'regex.lint.charclass.suspiciousRange',
            'messages' => [
                'Suspicious ASCII range "A-z" at offset 1 includes non-letters between "A" and "z" in ASCII order.',
                'Suspicious ASCII range "A-z" at offset 6 includes non-letters between "A" and "z" in ASCII order.',
            ],
        ];

        yield 'suspicious ranges after letters past ASCII under u' => [
            'pattern' => '/é[A-z]ü[A-z]/u',
            'ruleId' => 'regex.lint.charclass.suspiciousRange',
            'messages' => [
                'Suspicious ASCII range "A-z" at offset 3 includes non-letters between "A" and "z" in ASCII order.',
                'Suspicious ASCII range "A-z" at offset 10 includes non-letters between "A" and "z" in ASCII order.',
            ],
        ];

        yield 'repeated groups that can match the empty string' => [
            'pattern' => '/(?:(a?))*|(?:(b?))*/',
            'ruleId' => 'regex.lint.quantifier.emptyRepeat',
            'messages' => [
                'Quantifier "*" in "(?:(a?))*" at offset 0 repeats a group that can match the empty string: the last, empty iteration is redundant, and changes the capture to "".',
                'Quantifier "*" in "(?:(b?))*" at offset 10 repeats a group that can match the empty string: the last, empty iteration is redundant, and changes the capture to "".',
            ],
        ];

        yield 'repeated items that can match the empty string' => [
            'pattern' => '/(?:(a)|b?)*|(?:(c)|d?)*/',
            'ruleId' => 'regex.lint.quantifier.emptyRepeat',
            'messages' => [
                'Quantifier "*" in "(?:(a)|b?)*" at offset 0 repeats an item that can match the empty string: an empty iteration matches nothing more.',
                'Quantifier "*" in "(?:(c)|d?)*" at offset 12 repeats an item that can match the empty string: an empty iteration matches nothing more.',
            ],
        ];

        yield 'two raw line feeds' => [
            'pattern' => "/a\nb\nc/",
            'ruleId' => 'regex.lint.literal.invisible',
            'messages' => [
                'The pattern holds a raw control character U+000A at offset 1, which does not show where the pattern is read.',
                'The pattern holds a raw control character U+000A at offset 3, which does not show where the pattern is read.',
            ],
        ];

        yield 'two raw zero-width spaces after a letter past ASCII under u' => [
            'pattern' => "/é\u{200B}a\u{200B}/u",
            'ruleId' => 'regex.lint.literal.invisible',
            'messages' => [
                'The pattern holds a raw format character U+200B at offset 2, which does not show where the pattern is read.',
                'The pattern holds a raw format character U+200B at offset 6, which does not show where the pattern is read.',
            ],
        ];

        yield 'a character past ASCII in two classes without u' => [
            'pattern' => '/[§][§]/',
            'ruleId' => 'regex.lint.unicode.multibyteInClassWithoutU',
            'messages' => [
                'Character class holds "§" at offset 1, which without /u is the bytes \xC2 \xA7: the class matches each byte on its own.',
                'Character class holds "§" at offset 5, which without /u is the bytes \xC2 \xA7: the class matches each byte on its own.',
            ],
        ];

        yield 'a property twice without u' => [
            'pattern' => '/\p{L}\p{L}/',
            'ruleId' => 'regex.lint.unicode.propertyWithoutU',
            'messages' => [
                'Without the /u flag, Unicode property "\p{L}" at offset 0 only covers the first 256 code points.',
                'Without the /u flag, Unicode property "\p{L}" at offset 5 only covers the first 256 code points.',
            ],
        ];

        // The second "$" is the last byte of the pattern.
        yield 'a final dollar in each anchored alternative' => [
            'pattern' => '/^a$|^b$/',
            'ruleId' => 'regex.lint.anchor.dollarNewline',
            'messages' => [
                '"$" at offset 2 also matches before a newline that ends the subject, so a value with a trailing newline passes.',
                '"$" at offset 6 also matches before a newline that ends the subject, so a value with a trailing newline passes.',
            ],
            'rules' => ['anchor.dollarNewline' => true],
        ];

        yield 'two runs of spaces' => [
            'pattern' => '/a   b    c/',
            'ruleId' => 'regex.lint.literal.multipleSpaces',
            'messages' => [
                'A run of literal spaces at offset 1 is hard to count.',
                'A run of literal spaces at offset 5 is hard to count.',
            ],
            'rules' => ['literal.multipleSpaces' => true],
        ];

        yield 'two classes holding a pipe between words' => [
            'pattern' => '/[ab|cd][ef|gh]/',
            'ruleId' => 'regex.lint.charclass.suspiciousPipe',
            'messages' => [
                'Character class "[ab|cd]" at offset 0 contains "|" which is literal inside []. It looks like an alternation typo.',
                'Character class "[ef|gh]" at offset 7 contains "|" which is literal inside []. It looks like an alternation typo.',
            ],
        ];

        yield 'backreferences to groups not closed yet' => [
            'pattern' => '/(a\1)(b\2)/',
            'ruleId' => 'regex.lint.backref.useless',
            'messages' => [
                'Backreference "\1" at offset 2 refers to a group that has not been closed yet.',
                'Backreference "\2" at offset 7 refers to a group that has not been closed yet.',
            ],
        ];

        yield 'backreferences to groups in another alternative' => [
            'pattern' => '/(?:(a)|\1)(?:(b)|\2)/',
            'ruleId' => 'regex.lint.backref.useless',
            'messages' => [
                'Backreference "\1" at offset 7 refers to a group in a different alternative.',
                'Backreference "\2" at offset 17 refers to a group in a different alternative.',
            ],
        ];

        yield 'backreferences to groups that always match nothing' => [
            'pattern' => '/()\1()\2/',
            'ruleId' => 'regex.lint.backref.useless',
            'messages' => [
                'Backreference "\1" at offset 2 refers to a capturing group that always matches an empty string.',
                'Backreference "\2" at offset 6 refers to a capturing group that always matches an empty string.',
            ],
        ];

        yield 'backreferences an earlier iteration fills from groups that always match nothing' => [
            'pattern' => '/(?:()|\1)+x(?:()|\2)+/',
            'ruleId' => 'regex.lint.backref.useless',
            'messages' => [
                'Backreference "\1" at offset 6 refers to a capturing group that always matches an empty string.',
                'Backreference "\2" at offset 17 refers to a capturing group that always matches an empty string.',
            ],
        ];

        yield 'ranges of one character' => [
            'pattern' => '/[a-a][\x61-a]/',
            'ruleId' => 'regex.lint.range.useless',
            'messages' => [
                'Character range "a-a" at offset 1 is unnecessary; list the characters explicitly.',
                'Character range "\x61-a" at offset 6 is unnecessary; list the characters explicitly.',
            ],
        ];

        yield 'quantifiers that repeat zero times' => [
            'pattern' => '/a{0}b{0}/',
            'ruleId' => 'regex.lint.quantifier.zero',
            'messages' => [
                'Quantifier in "a{0}" at offset 0 always repeats zero times; it can be removed.',
                'Quantifier in "b{0}" at offset 4 always repeats zero times; it can be removed.',
            ],
        ];

        yield 'a dot or a newline twice' => [
            'pattern' => '/(.|\n)x(.|\n)/',
            'ruleId' => 'regex.lint.alternation.dotNewline',
            'messages' => [
                'Alternation ".|\n" at offset 1 is an anti-pattern for matching any character including newlines.',
                'Alternation ".|\n" at offset 8 is an anti-pattern for matching any character including newlines.',
            ],
        ];

        yield 'a dot or a newline laid out under x' => [
            'pattern' => '/( . | \n ) x ( . | \n )/x',
            'ruleId' => 'regex.lint.alternation.dotNewline',
            'messages' => [
                'Alternation ".|\n" at offset 1 is an anti-pattern for matching any character including newlines.',
                'Alternation ".|\n" at offset 14 is an anti-pattern for matching any character including newlines.',
            ],
        ];

        yield 'a newline or a dot, the other way round' => [
            'pattern' => '/(.|\n)x(\n|.)/',
            'ruleId' => 'regex.lint.alternation.dotNewline',
            'messages' => [
                'Alternation ".|\n" at offset 1 is an anti-pattern for matching any character including newlines.',
                'Alternation "\n|." at offset 8 is an anti-pattern for matching any character including newlines.',
            ],
        ];
    }

    /**
     * A finding that names its group by its label reads apart from the
     * finding of another group by it: a group whose number or name another
     * group shares is named by where it starts, and a long name is kept
     * whole. The label is the group's, not the place of the finding.
     *
     * @param list<string> $messages the messages of the rule, in the order of their offsets
     */
    #[Test]
    #[DataProvider('provideGroupsNamedByTheirLabel')]
    public function test_each_group_a_finding_names_reads_apart(string $pattern, string $ruleId, array $messages): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');

        $found = array_map(static fn (RuleViolation $violation): string => $violation->message, self::violations($pattern, $ruleId));

        $this->assertSame($messages, $found, $pattern);
        $this->assertSame($found, array_values(array_unique($found)), 'Two findings of one rule read apart.');
    }

    /**
     * @return iterable<string, array{pattern: string, ruleId: string, messages: list<string>}>
     */
    public static function provideGroupsNamedByTheirLabel(): iterable
    {
        // A branch reset numbers both groups 1: the label adds where each
        // group starts.
        yield 'repeated captures a branch reset numbers alike' => [
            'pattern' => '/(?|(a)*|(a)*)/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'messages' => [
                'Quantified capturing group 1 "(a)" at offset 3 with "*": only the last iteration\'s capture is retained.',
                'Quantified capturing group 1 "(a)" at offset 8 with "*": only the last iteration\'s capture is retained.',
            ],
        ];

        yield 'repeated captures under one duplicate name' => [
            'pattern' => '/(?J)(?<n>a)*(?<n>a)*/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'messages' => [
                'Quantified named group "(?<n>a)" at offset 4 with "*": only the last iteration\'s capture is retained.',
                'Quantified named group "(?<n>a)" at offset 12 with "*": only the last iteration\'s capture is retained.',
            ],
        ];

        // Each name is whole, past the thirty columns: two names with a
        // long common start stay apart. Thirty-two characters, the longest
        // name PCRE2 takes before 10.44.
        yield 'repeated captures under long names with a common start' => [
            'pattern' => '/(?<a_long_name_of_32_characters_xxx>a)+(?<a_long_name_of_32_characters_yyy>b)+/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'messages' => [
                'Quantified named group "(?<a_long_name_of_32_characters_xxx>…" with "+": only the last iteration\'s capture is retained.',
                'Quantified named group "(?<a_long_name_of_32_characters_yyy>…" with "+": only the last iteration\'s capture is retained.',
            ],
        ];

        yield 'nested loops a branch reset numbers alike' => [
            'pattern' => '/(?|(a+)+|(b+)+)c/',
            'ruleId' => 'regex.lint.quantifier.nested',
            'messages' => [
                'Nested quantifiers in capturing group 1 "(a+)" at offset 3 can cause catastrophic backtracking.',
                'Nested quantifiers in capturing group 1 "(b+)" at offset 9 can cause catastrophic backtracking.',
            ],
        ];
    }

    /**
     * A reference to a group the pattern does not have: PCRE2 refuses the
     * pattern, the linter reads it and names each reference as written.
     *
     * @param list<string> $messages
     */
    #[Test]
    #[DataProvider('provideUndefinedBackreferences')]
    public function test_each_undefined_backreference_names_its_place(string $pattern, array $messages): void
    {
        $this->assertFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 refuses '.json_encode($pattern).'.');

        $violations = self::violations($pattern, 'regex.lint.backref.undefined');

        $this->assertSame($messages, array_map(static fn (RuleViolation $violation): string => $violation->message, $violations));
        foreach ($violations as $violation) {
            $this->assertNamesItsOffset($violation);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, messages: list<string>}>
     */
    public static function provideUndefinedBackreferences(): iterable
    {
        yield 'two numbers' => [
            'pattern' => '/\2\3/',
            'messages' => [
                'Backreference "\2" at offset 0 refers to a non-existent capturing group.',
                'Backreference "\3" at offset 2 refers to a non-existent capturing group.',
            ],
        ];

        yield 'a braced number and a name' => [
            'pattern' => '/\g{2}\k<name>/',
            'messages' => [
                'Backreference "\g{2}" at offset 0 refers to a non-existent capturing group.',
                'Backreference "\k<name>" at offset 5 refers to a non-existent named group.',
            ],
        ];

        yield 'names in other spellings' => [
            'pattern' => '/(?P=x)\k{y}/',
            'messages' => [
                'Backreference "(?P=x)" at offset 0 refers to a non-existent named group.',
                'Backreference "\k{y}" at offset 6 refers to a non-existent named group.',
            ],
        ];
    }

    /**
     * A finding quotes a node on thirty columns, however deep the node
     * goes: each of hundreds of nested groups is quoted without reading
     * the groups inside it to their end. Four times the depth took some
     * sixteen times as long when every quote read its whole node.
     */
    #[Test]
    #[DataProvider('provideNestedFindings')]
    public function test_a_finding_quotes_a_deep_node_in_linear_time(string $rule, string $opening, string $closing): void
    {
        // Parsed before: only the reading of the rule is timed. PCRE2 nests
        // 250 groups at most; the linter reads deeper ones as written.
        $tree = Regex::create(['cache' => null])->parse('/'.str_repeat($opening, 4 * 120).str_repeat($closing, 4 * 120).'/');

        $this->assertLinearTime(static function () use ($tree, $rule): void {
            (new PatternLinter(rules: [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)))->analyze($tree);
        }, 120, $rule.' quoting nested groups');
    }

    /**
     * @return iterable<string, array{rule: string, opening: string, closing: string}>
     */
    public static function provideNestedFindings(): iterable
    {
        $body = str_repeat('x', 100);

        yield 'the group around each empty alternative' => [
            'rule' => 'alternation.empty',
            'opening' => '(?:'.$body.'|',
            'closing' => '|)',
        ];

        yield 'each quantifier that matches once' => [
            'rule' => 'quantifier.useless',
            'opening' => '(?:'.$body,
            'closing' => '){1}',
        ];

        yield 'each flag group that sets a flag set already' => [
            'rule' => 'flag.redundant',
            'opening' => '(?i:'.$body,
            'closing' => ')',
        ];
    }

    /**
     * Whether another group shares a group's number or name is read once
     * for the pattern, not once for each label: thousands of repeated
     * groups under one name, or after a branch reset, are named in linear
     * time. Four times the groups took some sixteen times as long when
     * each label went through every group.
     */
    #[Test]
    #[DataProvider('provideGroupsOfOnePattern')]
    public function test_a_finding_names_one_of_thousands_of_groups_in_linear_time(string $rule, string $pattern, int $size): void
    {
        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null])->parse($pattern);

        $this->assertLinearTime(static function () use ($tree, $rule): void {
            (new PatternLinter(rules: [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)))->analyze($tree);
        }, $size, $rule.' naming groups');
    }

    /**
     * @return iterable<string, array{rule: string, pattern: string, size: int}>
     */
    public static function provideGroupsOfOnePattern(): iterable
    {
        yield 'repeated captures under one duplicate name' => [
            'rule' => 'group.quantifiedCapture',
            'pattern' => '/(?J)'.str_repeat('(?<n>a)*', 4 * 2500).'/',
            'size' => 2500,
        ];

        // Names of four characters at most, base 36: the pattern stays
        // under the 100,000 bytes the parser reads.
        yield 'repeated captures under their own names after a branch reset' => [
            'rule' => 'group.quantifiedCapture',
            'pattern' => '/(?|x)'.implode('', array_map(static fn (int $i): string => '(?<n'.base_convert((string) $i, 10, 36).'>a)*', range(1, 4 * 2000))).'/',
            'size' => 2000,
        ];
    }

    /**
     * The message names the offset the finding reports, once, and the
     * message without its offset is the same message with that place taken
     * out where the rule wrote it, and nothing else.
     */
    private function assertNamesItsOffset(RuleViolation $violation): void
    {
        $this->assertNotNull($violation->offset, $violation->message);
        $this->assertNotNull($violation->messageWithoutOffset, $violation->message);

        $place = ' at offset '.$violation->offset;
        $taken = [];
        for ($at = strpos($violation->message, $place); false !== $at; $at = strpos($violation->message, $place, $at + 1)) {
            $taken[] = substr_replace($violation->message, '', $at, \strlen($place));
        }

        $this->assertContains($violation->messageWithoutOffset, $taken, $violation->message);
        $this->assertDoesNotMatchRegularExpression('/ at offset '.$violation->offset.'(?!\d)/', $violation->messageWithoutOffset, 'The place of the finding is named once.');
    }

    /**
     * The findings of one rule on a pattern, in the order of their offsets.
     *
     * @param array<string, bool> $rules
     *
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern, string $ruleId, array $rules = []): array
    {
        $violations = array_values(array_filter(
            (new PatternLinter(rules: $rules))->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $violation): bool => $ruleId === $violation->id,
        ));
        usort($violations, static fn (RuleViolation $one, RuleViolation $other): int => ($one->offset ?? -1) <=> ($other->offset ?? -1));

        return $violations;
    }
}
