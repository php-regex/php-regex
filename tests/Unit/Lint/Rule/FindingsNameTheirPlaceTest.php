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
use PHPRegex\Linter\PatternUse;
use PHPRegex\Linter\Rule\AlwaysTrueTestRule;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGateLimits;
use PHPRegex\Tests\Support\PcreGates;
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
 * Each finding also carries its message without its own offset, nor the one
 * of the second run a message names, the words a PHPStan baseline keeps.
 */
final class FindingsNameTheirPlaceTest extends TestCase
{
    use LinearTimeAssertions;

    use PcreGates;

    /**
     * The rules a pattern reports once at most, each with why, and a
     * pattern that would carry two findings were the rule reported per
     * piece: a finding about the whole pattern needs no place.
     */
    private const ONCE_PER_PATTERN = [
        'regex.lint.anchor.alternationPrecedence' => ['the alternation the pattern is', '/^ab|cd|ef|gh$/'],
        'regex.lint.flag.useless.D' => ['a modifier of the pattern', '/a(?:b)/D'],
        'regex.lint.flag.useless.i' => ['a modifier of the pattern', '/1(?:2)/i'],
        'regex.lint.flag.useless.m' => ['a modifier of the pattern', '/a(?:b)/m'],
        'regex.lint.flag.useless.s' => ['a modifier of the pattern', '/a(?:b)/s'],
        'regex.lint.flag.useless.x' => ['a modifier of the pattern', '/a(?:b)/x'],
        AlwaysTrueTestRule::ID => ['the whole pattern', '/[0-9]*|a?/'],
    ];

    /**
     * @param list<string>                                  $messages the messages of the rule, in the order of their offsets
     * @param array<string, bool>                           $rules    the rules turned on or off beside the defaults
     * @param value-of<PcreGateLimits::KNOWN_RELEASES>|null $pcre     the PCRE2 the pattern is judged for, where the running one may not read it
     */
    #[Test]
    #[DataProvider('provideFindingsThatRepeat')]
    public function test_each_finding_of_a_rule_names_its_place(string $pattern, string $ruleId, array $messages, array $rules = [], ?string $pcre = null): void
    {
        $compiles = null === $pcre || PcreTarget::runtime()->pcreAtLeast($pcre);
        if ($compiles) {
            $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');
        }

        $violations = self::violations($pattern, $ruleId, $rules, $pcre ?? '10.50');
        $found = array_map(static fn (RuleViolation $violation): string => $violation->message, $violations);

        $this->assertSame($messages, $found, $pattern);
        $this->assertSame($found, array_values(array_unique($found)), 'Two findings of one rule read apart.');
        foreach ($violations as $violation) {
            $this->assertNamesItsOffset($violation);
        }

        // The oracle needs the PCRE2 the row is judged for.
        if (null !== $pcre) {
            $this->requiresPcre2($pcre, $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, ruleId: string, messages: list<string>, rules?: array<string, bool>, pcre?: value-of<PcreGateLimits::KNOWN_RELEASES>}>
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
                'Character class element "a-z" at offset 1 is covered by "\\w".',
                'Character class element "0-9" at offset 8 is covered by "\\d".',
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

        yield 'inline flags overriding a modifier twice' => [
            'pattern' => '/(?-i)a(?i)b(?-i)c/i',
            'ruleId' => 'regex.lint.flag.override',
            'messages' => [
                "Inline flag '-i' in \"(?-i)\" at offset 0 overrides a flag set globally.",
                "Inline flag '-i' in \"(?-i)\" at offset 11 overrides a flag set globally.",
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

        // Two runs written alike: the other one is named by its offset too,
        // or the message could be about any two of the three.
        yield 'concatenated quantifiers written alike' => [
            'pattern' => '/\d*\d*\d*$/',
            'ruleId' => 'regex.lint.quantifier.concatenation',
            'messages' => [
                'Concatenated quantifiers "\d*" at offset 0 and "\d*" at offset 3 can be optimized: one character set is a subset of the other.',
            ],
        ];

        yield 'concatenated quantifiers written alike, then apart' => [
            'pattern' => '/a+a+-a+a+/',
            'ruleId' => 'regex.lint.quantifier.concatenation',
            'messages' => [
                'Concatenated quantifiers "a+" at offset 0 and "a+" at offset 2 can be optimized: one character set is a subset of the other.',
                'Concatenated quantifiers "a+" at offset 5 and "a+" at offset 7 can be optimized: one character set is a subset of the other.',
            ],
        ];

        // The finding is about the second run where the first guards what it
        // takes.
        yield 'concatenated quantifiers written alike, with a guard' => [
            'pattern' => '/(?:a(?!x))+(?:a(?!x))+/',
            'ruleId' => 'regex.lint.quantifier.concatenation',
            'messages' => [
                'Concatenated quantifiers "(?:a(?!x))+" at offset 0 and "(?:a(?!x))+" at offset 11 can be optimized: one character set is a subset of the other.',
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
            'pattern' => '/(?:()\1|b)+x(?:()\2|b)+/',
            'ruleId' => 'regex.lint.backref.useless',
            'messages' => [
                'Backreference "\1" at offset 5 refers to a capturing group that always matches an empty string.',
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

        yield 'branches written twice in two alternations' => [
            'pattern' => '/(?:a|a)x(?:b|b)/',
            'ruleId' => 'regex.lint.alternation.duplicateDisjunction',
            'messages' => [
                'Duplicate alternation branch "a" at offset 5.',
                'Duplicate alternation branch "b" at offset 13.',
            ],
        ];

        // Each branch written again is reported, not the first alone.
        yield 'every branch written again in one alternation' => [
            'pattern' => '/^(?:ab|cd|ab|ef|cd)$/',
            'ruleId' => 'regex.lint.alternation.duplicateDisjunction',
            'messages' => [
                'Duplicate alternation branch "ab" at offset 10.',
                'Duplicate alternation branch "cd" at offset 16.',
            ],
        ];

        yield 'a branch written three times' => [
            'pattern' => '/(?:ab|ab|ab)/',
            'ruleId' => 'regex.lint.alternation.duplicateDisjunction',
            'messages' => [
                'Duplicate alternation branch "ab" at offset 6.',
                'Duplicate alternation branch "ab" at offset 9.',
            ],
        ];

        yield 'branches that overlap in two alternations' => [
            'pattern' => '/(?:a|ab)+x(?:c|cd)+/',
            'ruleId' => 'regex.lint.alternation.overlap',
            'messages' => [
                'Alternation at offset 3 has branches "a" and "ab" that overlap.',
                'Alternation at offset 13 has branches "c" and "cd" that overlap.',
            ],
        ];

        // Two branches whose quotes would read alike are quoted from a
        // little before where they part.
        yield 'branches with overlapping sets that part past thirty columns' => [
            'pattern' => '/(?:[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*::|[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*\\\\)+x(?:[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*::|[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*\\\\)+/',
            'ruleId' => 'regex.lint.overlap.charset',
            'messages' => [
                'Alternation at offset 3 has branches "…\x7f-\xff]*::" and "…\x7f-\xff]*\\\\" with overlapping character sets, which may cause unnecessary backtracking.',
                'Alternation at offset 94 has branches "…\x7f-\xff]*::" and "…\x7f-\xff]*\\\\" with overlapping character sets, which may cause unnecessary backtracking.',
            ],
        ];

        yield 'two backreferences written in classes' => [
            'pattern' => '/(a)(b)[\1][\2]/',
            'ruleId' => 'regex.lint.charclass.backrefAsOctal',
            'messages' => [
                'Suspicious \1 at offset 7 inside character class: this is octal (\x01), not a backreference to group 1.',
                'Suspicious \2 at offset 11 inside character class: this is octal (\x02), not a backreference to group 2.',
            ],
        ];

        yield 'the same backreference written in two classes' => [
            'pattern' => '/(a)[\1]x[\1]/',
            'ruleId' => 'regex.lint.charclass.backrefAsOctal',
            'messages' => [
                'Suspicious \1 at offset 4 inside character class: this is octal (\x01), not a backreference to group 1.',
                'Suspicious \1 at offset 9 inside character class: this is octal (\x01), not a backreference to group 1.',
            ],
        ];

        yield 'quantifiers inside two classes' => [
            'pattern' => '/[\w*]x[\d*]/',
            'ruleId' => 'regex.lint.charclass.literalMetachar',
            'messages' => [
                '"*" at offset 3 is a literal character inside a character class, not a quantifier.',
                '"*" at offset 9 is a literal character inside a character class, not a quantifier.',
            ],
        ];

        yield 'classes of one character' => [
            'pattern' => '/[a]b[a]/',
            'ruleId' => 'regex.lint.charclass.single',
            'messages' => [
                'Character class "[a]" at offset 0 holds one character, which reads the same without the class.',
                'Character class "[a]" at offset 4 holds one character, which reads the same without the class.',
            ],
            'rules' => ['charclass.single' => true],
        ];

        yield 'empty groups' => [
            'pattern' => '/a(?:)b(?:)c/',
            'ruleId' => 'regex.lint.group.empty',
            'messages' => [
                'Empty group "(?:)" at offset 1 matches nothing and changes nothing.',
                'Empty group "(?:)" at offset 6 matches nothing and changes nothing.',
            ],
        ];

        yield 'groups that capture nothing and change nothing' => [
            'pattern' => '/(?:a)(?:a)/',
            'ruleId' => 'regex.lint.group.redundant',
            'messages' => [
                'Redundant non-capturing group "(?:a)" at offset 0; it can be removed without changing behavior.',
                'Redundant non-capturing group "(?:a)" at offset 5; it can be removed without changing behavior.',
            ],
        ];

        yield 'start anchors after characters' => [
            'pattern' => '/a^bc^d/',
            'ruleId' => 'regex.lint.anchor.impossible.start',
            'messages' => [
                'Start anchor \'^\' at offset 1 appears after consuming characters, making it impossible to match.',
                'Start anchor \'^\' at offset 4 appears after consuming characters, making it impossible to match.',
            ],
        ];

        yield 'start anchors after a character that ends no line' => [
            'pattern' => '/a^b|c^d/m',
            'ruleId' => 'regex.lint.anchor.impossible.start',
            'messages' => [
                'Start anchor \'^\' at offset 1 comes after a character that ends no line, making it impossible to match.',
                'Start anchor \'^\' at offset 5 comes after a character that ends no line, making it impossible to match.',
            ],
        ];

        yield 'start anchors at the end of the subject' => [
            'pattern' => '/\n\z^|\n\z^/m',
            'ruleId' => 'regex.lint.anchor.impossible.start',
            'messages' => [
                'Start anchor \'^\' at offset 4 stands at the end of the subject after consuming characters, making it impossible to match.',
                'Start anchor \'^\' at offset 10 stands at the end of the subject after consuming characters, making it impossible to match.',
            ],
        ];

        yield 'end anchors before characters' => [
            'pattern' => '/a$bc$d/',
            'ruleId' => 'regex.lint.anchor.impossible.end',
            'messages' => [
                'End anchor \'$\' at offset 1 appears before consuming characters, making it impossible to match.',
                'End anchor \'$\' at offset 4 appears before consuming characters, making it impossible to match.',
            ],
        ];

        yield 'word boundaries between word characters' => [
            'pattern' => '/a\bb-c\bd/',
            'ruleId' => 'regex.lint.anchor.impossible.boundary',
            'messages' => [
                'Word boundary \'\b\' at offset 1 sits between two word characters, so it can never match.',
                'Word boundary \'\b\' at offset 6 sits between two word characters, so it can never match.',
            ],
        ];

        yield 'non-boundaries between a word and a non-word character' => [
            'pattern' => '/a\B-b\B-/',
            'ruleId' => 'regex.lint.anchor.impossible.boundary',
            'messages' => [
                'Non-boundary \'\B\' at offset 1 sits between a word and a non-word character, so it can never match.',
                'Non-boundary \'\B\' at offset 5 sits between a word and a non-word character, so it can never match.',
            ],
        ];

        yield 'lookaheads the pattern after them never reads' => [
            'pattern' => '/(?=a)b(?=a)b/',
            'ruleId' => 'regex.lint.lookaround.impossible',
            'messages' => [
                'Lookahead "(?=a)" at offset 0 asks for what the pattern after it can never read: the pattern can never match through here.',
                'Lookahead "(?=a)" at offset 6 asks for what the pattern after it can never read: the pattern can never match through here.',
            ],
        ];

        yield 'negative lookaheads that forbid what follows' => [
            'pattern' => '/(?!a)a(?!b)b/',
            'ruleId' => 'regex.lint.lookaround.impossible',
            'messages' => [
                'Negative lookahead "(?!a)" at offset 0 forbids whatever the pattern after it reads: the pattern can never match through here.',
                'Negative lookahead "(?!b)" at offset 6 forbids whatever the pattern after it reads: the pattern can never match through here.',
            ],
        ];

        yield 'repeats that end lookaheads' => [
            'pattern' => '/(?=a+)x(?=a+)y/',
            'ruleId' => 'regex.lint.lookaround.edgeQuantifier',
            'messages' => [
                '"a+" at offset 3 ends a lookahead: only its minimum is ever checked, "(?=a)" asserts the same.',
                '"a+" at offset 10 ends a lookahead: only its minimum is ever checked, "(?=a)" asserts the same.',
            ],
            'rules' => ['lookaround.edgeQuantifier' => true],
        ];

        yield 'lookaheads that end lookaheads' => [
            'pattern' => '/(?=a(?=b))x(?=a(?=b))/',
            'ruleId' => 'regex.lint.lookaround.redundant',
            'messages' => [
                '"(?=b)" at offset 4 ends a lookahead, which can hold its body: "(?=ab)" asserts the same.',
                '"(?=b)" at offset 15 ends a lookahead, which can hold its body: "(?=ab)" asserts the same.',
            ],
            'rules' => ['lookaround.redundant' => true],
        ];

        yield 'possessive groups the calls inside them return' => [
            'pattern' => '/(a(?R(1)))*+b(c(?R(2)))++/',
            'ruleId' => 'regex.lint.compat.jitCrash',
            'messages' => [
                'Capturing group 1 "(a(?R(1)))" repeated with "*+" holds "(?R(1))", a call that returns it, at offset 0: the JIT of PCRE2 10.49 writes out of bounds on it and may crash PHP (advisory GHSA-xp6h-2mfg-88g9, fixed in PCRE2 10.50).',
                'Capturing group 2 "(c(?R(2)))" repeated with "++" holds "(?R(2))", a call that returns it, at offset 13: the JIT of PCRE2 10.49 writes out of bounds on it and may crash PHP (advisory GHSA-xp6h-2mfg-88g9, fixed in PCRE2 10.50).',
            ],
            'rules' => [],
            'pcre' => '10.49',
        ];

        yield 'back references repeated possessively with a count range' => [
            'pattern' => '/(a+)\1{2,}+b(c)\2{1,3}+/',
            'ruleId' => 'regex.lint.compat.jitBackrefRange',
            'messages' => [
                'Back reference "\1" repeated with "{2,}+" at offset 4: the JIT of PCRE2 10.49 may leave out the room for its count and write past its memory, so that preg_match() returns false, with the warning "Get subpatterns list failed", where the pattern matches, or PHP crashes (advisory GHSA-q9x7-hgmq-fm6m, fixed in PCRE2 10.50).',
                'Back reference "\2" repeated with "{1,3}+" at offset 15: the JIT of PCRE2 10.49 may leave out the room for its count and write past its memory, so that preg_match() returns false, with the warning "Get subpatterns list failed", where the pattern matches, or PHP crashes (advisory GHSA-q9x7-hgmq-fm6m, fixed in PCRE2 10.50).',
            ],
            'rules' => [],
            'pcre' => '10.49',
        ];

        yield 'accepts in non-atomic assertions' => [
            'pattern' => '/(*napla:a(*ACCEPT))b(?<*c(*ACCEPT))d/',
            'ruleId' => 'regex.lint.compat.jitUnsupported',
            'messages' => [
                'Non-atomic lookahead "(*napla:a(*ACCEPT))" holds "(*ACCEPT)" at offset 9: the JIT of PCRE2 10.45 does not compile it, so PHP warns "JIT compilation failed: feature is not supported by the JIT compiler" each time it compiles the pattern, and runs it without the JIT.',
                'Non-atomic lookbehind "(?<*c(*ACCEPT))" holds "(*ACCEPT)" at offset 25: the JIT of PCRE2 10.45 does not compile it, so PHP warns "JIT compilation failed: feature is not supported by the JIT compiler" each time it compiles the pattern, and runs it without the JIT.',
            ],
            'rules' => [],
            'pcre' => '10.45',
        ];

        yield 'branches never taken' => [
            'pattern' => '/^(?:\s|\t)x(temp|templates)/',
            'ruleId' => 'regex.lint.alternation.unreachable',
            'messages' => [
                'Alternation branch "\t" at offset 7 is never taken: "\s" before it always matches first.',
                'Alternation branch "templates" at offset 17 is never taken: "temp" before it always matches first.',
            ],
        ];

        yield 'two counts in braces, twice' => [
            'pattern' => '/^\d{1-3}[a-z]{2..4}$/',
            'ruleId' => 'regex.lint.quantifier.literalBraces',
            'messages' => [
                'Braces "{1-3}" at offset 3 are no quantifier: PCRE reads them as text.',
                'Braces "{2..4}" at offset 13 are no quantifier: PCRE reads them as text.',
            ],
        ];

        yield 'ranges of numbers in two classes' => [
            'pattern' => '/^[1-12][0-59]?[10-20]$/',
            'ruleId' => 'regex.lint.charclass.suspiciousRange',
            'messages' => [
                'Suspicious range "1-12" at offset 2 matches one digit, not a number from 1 to 12.',
                'Suspicious range "10-20" at offset 15 matches one digit, not a number from 10 to 20.',
            ],
        ];

        yield 'word boundaries in two classes' => [
            'pattern' => '/[\s\b]foo[^\b]/',
            'ruleId' => 'regex.lint.escape.suspicious',
            'messages' => [
                'Escape "\b" at offset 3 is a backspace in a character class, not a word boundary.',
                'Escape "\b" at offset 11 is a backspace in a character class, not a word boundary.',
            ],
        ];

        yield 'dots of two names' => [
            'pattern' => '~^www.example.com/(.*).php$~',
            'ruleId' => 'regex.lint.literal.unescapedDot',
            'messages' => [
                'Unescaped dot in "www.example.com" at offset 1 matches any character.',
                'Unescaped dot in ".php" at offset 21 matches any character.',
            ],
        ];

        yield 'branches a later one makes useless' => [
            'pattern' => '/^(?:core|\d|\w+)$/',
            'ruleId' => 'regex.lint.alternation.redundant',
            'messages' => [
                'Alternation branch "core" at offset 4 changes nothing: without it the pattern gives the same matches.',
                'Alternation branch "\d" at offset 9 changes nothing: without it the pattern gives the same matches.',
            ],
            'rules' => ['alternation.redundant' => true],
        ];

        yield 'quantified lookaheads checked once' => [
            'pattern' => '/(?=a){2}b(?=a){2}c/',
            'ruleId' => 'regex.lint.quantifier.assertion',
            'messages' => [
                'Quantifier "{2}" in "(?=a){2}" at offset 0 changes nothing on an assertion: PCRE checks it once.',
                'Quantifier "{2}" in "(?=a){2}" at offset 9 changes nothing on an assertion: PCRE checks it once.',
            ],
        ];

        yield 'quantified lookaheads the match may skip' => [
            'pattern' => '/(?=a)?b(?=a)?c/',
            'ruleId' => 'regex.lint.quantifier.assertion',
            'messages' => [
                'Quantifier "?" in "(?=a)?" at offset 0 lets the match skip the assertion, so it constrains nothing.',
                'Quantifier "?" in "(?=a)?" at offset 7 lets the match skip the assertion, so it constrains nothing.',
            ],
        ];

        yield 'quantified word starts the match may skip' => [
            'pattern' => '/a[[:<:]]*b[[:<:]]*c/',
            'ruleId' => 'regex.lint.quantifier.assertion',
            'messages' => [
                'Quantifier "*" in "[[:<:]]*" at offset 1 lets the match skip the word character "[[:<:]]" looks for: its word boundary stays.',
                'Quantifier "*" in "[[:<:]]*" at offset 10 lets the match skip the word character "[[:<:]]" looks for: its word boundary stays.',
            ],
        ];

        yield 'lazy quantifiers that end the pattern' => [
            'pattern' => '/a+?|a+?/',
            'ruleId' => 'regex.lint.quantifier.lazyEnd',
            'messages' => [
                'Lazy quantifier "+?" in "a+?" at offset 0 ends the pattern, so it always matches its minimum.',
                'Lazy quantifier "+?" in "a+?" at offset 4 ends the pattern, so it always matches its minimum.',
            ],
        ];

        yield 'quantifiers lazy under U that end the pattern' => [
            'pattern' => '/a+|a+/U',
            'ruleId' => 'regex.lint.quantifier.lazyEnd',
            'messages' => [
                'Quantifier "+" in "a+" at offset 0 is lazy under the U flag and ends the pattern, so it always matches its minimum.',
                'Quantifier "+" in "a+" at offset 3 is lazy under the U flag and ends the pattern, so it always matches its minimum.',
            ],
        ];

        yield 'lazy quantifiers up to a closing quote' => [
            'pattern' => '/x".*?"|y".*?"/',
            'ruleId' => 'regex.lint.quantifier.lazyToClass',
            'messages' => [
                'Lazy quantifier ".*?" at offset 2 backtracks one character at a time up to the closing """; a negated class reads the run at once and matches the same text.',
                'Lazy quantifier ".*?" at offset 9 backtracks one character at a time up to the closing """; a negated class reads the run at once and matches the same text.',
            ],
            'rules' => ['quantifier.lazyToClass' => true],
        ];

        yield 'possessive repeats that take what follows' => [
            'pattern' => '/a++a|a++a/',
            'ruleId' => 'regex.lint.quantifier.possessiveImpossible',
            'messages' => [
                '"a++" at offset 0 never gives back a character, and takes every one "a" could read: the pattern can never match through here.',
                '"a++" at offset 5 never gives back a character, and takes every one "a" could read: the pattern can never match through here.',
            ],
        ];

        yield 'lazy quantifiers of a fixed count' => [
            'pattern' => '/a{2}?b{2}?/',
            'ruleId' => 'regex.lint.quantifier.uselessLazy',
            'messages' => [
                'Lazy quantifier "a{2}?" at offset 0 matches what "a{2}" matches: the lazy marker changes nothing.',
                'Lazy quantifier "b{2}?" at offset 5 matches what "b{2}" matches: the lazy marker changes nothing.',
            ],
            'rules' => ['quantifier.uselessLazy' => true],
        ];

        yield 'a character past ASCII quantified twice without u' => [
            'pattern' => '/é+aé+/',
            'ruleId' => 'regex.lint.unicode.quantifiedMultibyteWithoutU',
            'messages' => [
                'Quantifier "+" repeats only the last byte of "é" at offset 1 without /u.',
                'Quantifier "+" repeats only the last byte of "é" at offset 5 without /u.',
            ],
        ];

        yield 'a shorthand twice without u' => [
            'pattern' => '/\wa\w/',
            'ruleId' => 'regex.lint.unicode.shorthandWithoutU',
            'messages' => [
                'Shorthand "\w" at offset 0 matches only ASCII without /u flag.',
                'Shorthand "\w" at offset 3 matches only ASCII without /u flag.',
            ],
            'rules' => ['unicode.shorthandWithoutU' => true],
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

        yield 'captures that never hold any text' => [
            'pattern' => '/a+(a*)b+(b*)/',
            'ruleId' => 'regex.lint.group.alwaysEmptyCapture',
            'messages' => [
                'Capturing group 1 "(a*)" never captures any text: it is empty or unset wherever the pattern matches.',
                'Capturing group 2 "(b*)" never captures any text: it is empty or unset wherever the pattern matches.',
            ],
        ];

        yield 'named captures that never hold any text' => [
            'pattern' => '/a+(?<x>a*)b+(?<y>b*)/',
            'ruleId' => 'regex.lint.group.alwaysEmptyCapture',
            'messages' => [
                'Named group "(?<x>a*)" never captures any text: it is empty or unset wherever the pattern matches.',
                'Named group "(?<y>b*)" never captures any text: it is empty or unset wherever the pattern matches.',
            ],
        ];

        yield 'captures under one duplicate name that never hold any text' => [
            'pattern' => '/(?J)a+(?<n>a*)x|b+(?<n>b*)y/',
            'ruleId' => 'regex.lint.group.alwaysEmptyCapture',
            'messages' => [
                'Named group "(?<n>a*)" at offset 6 never captures any text: it is empty or unset wherever the pattern matches.',
                'Named group "(?<n>b*)" at offset 18 never captures any text: it is empty or unset wherever the pattern matches.',
            ],
        ];
    }

    /**
     * Every rule of the linter shows above two findings that read apart,
     * or reports once per pattern for the reason its entry gives: a rule
     * added to the catalog takes one side or the other.
     */
    #[Test]
    public function test_every_rule_names_the_place_of_its_findings_or_says_why_it_needs_none(): void
    {
        $shown = ['regex.lint.backref.undefined' => true];
        foreach ([self::provideFindingsThatRepeat(), self::provideGroupsNamedByTheirLabel(), self::provideFindingsOnPatternsPcreRefuses()] as $rows) {
            foreach ($rows as $row) {
                $shown[$row['ruleId']] = true;
            }
        }

        $catalog = array_map(static fn (string $id): string => 'regex.lint.'.$id, RuleCatalog::lintRuleIds());
        foreach ($catalog as $id) {
            $this->assertTrue(isset($shown[$id]) xor isset(self::ONCE_PER_PATTERN[$id]), $id.' shows two findings apart, or says why it reports once per pattern, not both.');
        }

        $this->assertSame([], array_diff(array_keys($shown), $catalog), 'Each rule shown is in the catalog.');
        $this->assertSame([], array_diff(array_keys(self::ONCE_PER_PATTERN), $catalog), 'Each rule reported once per pattern is in the catalog.');
    }

    /**
     * A rule reported once per pattern is, on a pattern whose pieces would
     * each carry it.
     */
    #[Test]
    public function test_a_rule_without_a_place_reports_once_per_pattern(): void
    {
        foreach (self::ONCE_PER_PATTERN as $id => [$why, $pattern]) {
            // A test that is always true matches the empty subject too, and
            // is reported for a call that reads the answer alone.
            $isTest = AlwaysTrueTestRule::ID === $id;
            $this->assertSame($isTest ? 1 : 0, preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.$pattern.'.');
            $this->assertCount(1, self::violations($pattern, $id, use: $isTest ? PatternUse::Test : PatternUse::Unknown), $id.', '.$why.', reports '.$pattern.' once.');
        }
    }

    /**
     * A finding on a pattern PCRE2 refuses to compile names its place as
     * well: the linter reads what the pattern writes. Without intl there is
     * no name to look a "\N{name}" up by, and the rule says nothing of it.
     *
     * @param list<string> $messages the messages of the rule, in the order of their offsets
     */
    #[Test]
    #[DataProvider('provideFindingsOnPatternsPcreRefuses')]
    public function test_each_finding_on_a_pattern_pcre_refuses_names_its_place(string $pattern, string $ruleId, array $messages): void
    {
        $this->assertFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 refuses '.json_encode($pattern).'.');
        if (str_contains($pattern, '\N{') && !class_exists(\IntlChar::class)) {
            $messages = [];
        }

        $violations = self::violations($pattern, $ruleId);
        $found = array_map(static fn (RuleViolation $violation): string => $violation->message, $violations);

        $this->assertSame($messages, $found, $pattern);
        $this->assertSame($found, array_values(array_unique($found)), 'Two findings of one rule read apart.');
        foreach ($violations as $violation) {
            $this->assertNamesItsOffset($violation);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, ruleId: string, messages: list<string>}>
     */
    public static function provideFindingsOnPatternsPcreRefuses(): iterable
    {
        yield 'code points past U+FF without u' => [
            'pattern' => '/\x{100}a\x{100}/',
            'ruleId' => 'regex.lint.unicode.bracedHexWithoutU',
            'messages' => [
                'Unicode escape "\x{100}" at offset 0 requires /u flag for code points > U+FF.',
                'Unicode escape "\x{100}" at offset 8 requires /u flag for code points > U+FF.',
            ],
        ];

        yield 'code points past Unicode' => [
            'pattern' => '/\x{110000}a\x{110000}/u',
            'ruleId' => 'regex.lint.escape.suspicious',
            'messages' => [
                'Suspicious Unicode escape "\x{110000}" at offset 0 (out of range).',
                'Suspicious Unicode escape "\x{110000}" at offset 11 (out of range).',
            ],
        ];

        yield 'octal escapes past every code point' => [
            'pattern' => '/\o{777777777}a\o{777777777}/',
            'ruleId' => 'regex.lint.escape.suspicious',
            'messages' => [
                'Suspicious octal escape "\o{777777777}" at offset 0 (out of range).',
                'Suspicious octal escape "\o{777777777}" at offset 14 (out of range).',
            ],
        ];

        yield 'character names Unicode does not have' => [
            'pattern' => '/\N{FOO}a\N{FOO}/u',
            'ruleId' => 'regex.lint.escape.suspicious',
            'messages' => [
                'Unknown Unicode character name "FOO" at offset 0.',
                'Unknown Unicode character name "FOO" at offset 8.',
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
     * A baseline keeps the message without a place an edit moves: one
     * before two runs written alike moves both, and leaves the words.
     */
    #[Test]
    #[DataProvider('provideRunsWrittenAlike')]
    public function test_an_edit_before_two_runs_written_alike_leaves_the_words_a_baseline_keeps(string $runs, string $words): void
    {
        foreach (['/'.$runs.'/', '/b'.$runs.'/', '/bbbbbbbbbb'.$runs.'/'] as $pattern) {
            $violations = self::violations($pattern, 'regex.lint.quantifier.concatenation');

            $this->assertCount(1, $violations, $pattern);
            $this->assertSame(2, substr_count($violations[0]->message, '" at offset '), $violations[0]->message);
            $this->assertSame($words, $violations[0]->messageWithoutOffset, $pattern);
        }
    }

    /**
     * @return iterable<string, array{runs: string, words: string}>
     */
    public static function provideRunsWrittenAlike(): iterable
    {
        yield 'the first run is the one to change' => ['runs' => 'a*a*', 'words' => 'Concatenated quantifiers "a*" and "a*" can be optimized: one character set is a subset of the other.'];
        yield 'the second run is the one to change' => ['runs' => '(?:a(?!x))+(?:a(?!x))+', 'words' => 'Concatenated quantifiers "(?:a(?!x))+" and "(?:a(?!x))+" can be optimized: one character set is a subset of the other.'];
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
     * out where the rule wrote it, and nothing else but the place of the
     * other of two runs written alike.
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

        if ('regex.lint.quantifier.concatenation' === $violation->id) {
            $taken = preg_replace('/(?<=") at offset \d++(?= and "| can be optimized: )/', '', $taken);
        }

        $this->assertContains($violation->messageWithoutOffset, $taken, $violation->message);
        $this->assertDoesNotMatchRegularExpression('/ at offset '.$violation->offset.'(?!\d)/', $violation->messageWithoutOffset, 'The place of the finding is named once.');
    }

    /**
     * The findings of one rule on a pattern, in the order of their offsets.
     * Judged for PCRE2 10.50 unless the row says otherwise: a rule is silent
     * where the JIT of the target may misread what its advice leads to, as
     * that of 10.35 to 10.40 where a repeat follows another.
     *
     * @param array<string, bool> $rules
     * @param string              $pcre  the PCRE2 the pattern is judged for
     * @param PatternUse          $use   what the call does with the pattern
     *
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern, string $ruleId, array $rules = [], string $pcre = '10.50', PatternUse $use = PatternUse::Unknown): array
    {
        $violations = array_values(array_filter(
            (new PatternLinter(new PcreTarget(\PHP_VERSION_ID, $pcre), $rules))->analyze(Regex::create(['cache' => null, 'pcre_version' => $pcre])->parse($pattern), $use),
            static fn (RuleViolation $violation): bool => $ruleId === $violation->id,
        ));
        usort($violations, static fn (RuleViolation $one, RuleViolation $other): int => ($one->offset ?? -1) <=> ($other->offset ?? -1));

        return $violations;
    }
}
