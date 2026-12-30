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
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rule about a property, a shorthand or an escape reads it inside a class
 * as it does outside one, and a rule that reads the class whole is not
 * handed its members a second time.
 */
final class ClassMembersReachTheRulesTest extends TestCase
{
    use PcreGates;

    /**
     * @param list<string> $messages
     */
    #[Test]
    #[DataProvider('provideMembersReadAsBytes')]
    public function test_a_member_of_a_class_is_reported_as_it_is_outside_one(string $pattern, string $subject, string $ruleId, array $messages): void
    {
        // Oracle: the class reads the character otherwise without u.
        $this->assertNotSame(preg_match($pattern.'u', $subject), preg_match($pattern, $subject));

        $this->assertSame($messages, self::messages($pattern, $ruleId));
        $this->assertSame([], self::messages($pattern.'u', $ruleId));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, ruleId: string, messages: list<string>}>
     */
    public static function provideMembersReadAsBytes(): iterable
    {
        yield 'a property beside a range' => [
            'pattern' => '/[^ -~\p{L}]/',
            'subject' => 'é',
            'ruleId' => 'regex.lint.unicode.propertyWithoutU',
            'messages' => ['Without the /u flag, Unicode property "\p{L}" at offset 5 only covers the first 256 code points.'],
        ];

        yield 'a property alone in its class' => [
            'pattern' => '/^[\p{L}]+$/',
            'subject' => 'é',
            'ruleId' => 'regex.lint.unicode.propertyWithoutU',
            'messages' => ['Without the /u flag, Unicode property "\p{L}" at offset 2 only covers the first 256 code points.'],
        ];

        yield 'two properties of one class' => [
            'pattern' => '/^[\p{L}\p{Nd}]+$/',
            'subject' => 'é٣',
            'ruleId' => 'regex.lint.unicode.propertyWithoutU',
            'messages' => [
                'Without the /u flag, Unicode property "\p{L}" at offset 2 only covers the first 256 code points.',
                'Without the /u flag, Unicode property "\p{Nd}" at offset 7 only covers the first 256 code points.',
            ],
        ];

        yield 'a property beside the ASCII characters' => [
            'pattern' => '/^[\x00-\x7F\p{L}]+$/',
            'subject' => 'é',
            'ruleId' => 'regex.lint.unicode.propertyWithoutU',
            'messages' => ['Without the /u flag, Unicode property "\p{L}" at offset 11 only covers the first 256 code points.'],
        ];

        yield 'a shorthand' => [
            'pattern' => '/^[\w-]+$/',
            'subject' => 'é',
            'ruleId' => 'regex.lint.unicode.shorthandWithoutU',
            'messages' => ['Shorthand "\w" at offset 2 matches only ASCII without /u flag.'],
        ];
    }

    /**
     * "[\s\S]" reads any character, with u or without it: no letter past
     * ASCII is missed, by either of its members.
     */
    #[Test]
    #[DataProvider('provideClassesOfEveryCharacter')]
    public function test_the_members_of_a_class_of_every_character_are_not_reported(string $class): void
    {
        $this->requiresCompile('/'.$class.'/');
        for ($byte = 0; $byte < 256; $byte++) {
            $this->assertSame(1, preg_match('/^'.$class.'$/D', \chr($byte)), 'Oracle: the class reads every byte.');
        }

        foreach (['regex.lint.unicode.shorthandWithoutU', 'regex.lint.unicode.propertyWithoutU'] as $ruleId) {
            $this->assertSame([], self::messages('/<!--'.$class.'*?-->/', $ruleId));
        }
    }

    /**
     * @return iterable<string, array{class: string}>
     */
    public static function provideClassesOfEveryCharacter(): iterable
    {
        yield 'white space and the rest' => ['class' => '[\s\S]'];
        yield 'the rest first' => ['class' => '[\W\w]'];
        yield 'among other members' => ['class' => '[a\d_\D]'];
        yield 'a property and the rest' => ['class' => '[\p{L}\P{L}]'];
        yield 'a property negated in its braces' => ['class' => '[\p{L}\p{^L}]'];
        yield 'a property of one letter' => ['class' => '[\pL\P{L}]'];
        yield 'a property in the other case' => ['class' => '[\p{l}\P{L}]'];
        yield 'a property, its name spaced out' => ['class' => '[\p{ L }\p{^ l}]'];
        yield 'a property, its name written with a hyphen and an underscore' => ['class' => '[\p{L-}\p{^_l}]'];
        yield 'a property beside white space and the rest' => ['class' => '[\s\S\p{L}]'];
        yield 'a shorthand beside a property and the rest' => ['class' => '[\w\p{L}\P{L}]'];
        yield 'a property beside every byte' => ['class' => '[\x00-\xFF\p{L}]'];
        yield 'a property beside every byte, one of them alone' => ['class' => '[\x00\x01-\xFF\p{L}]'];
        yield 'a property beside every byte, one of them a control character' => ['class' => '[\cA\x00\x02-\xFF\p{L}]'];
        yield 'a shorthand beside every byte, in two ranges' => ['class' => '[\x80-\xFF\w\x00-\x7F]'];
        yield 'a property beside a POSIX class and the rest' => ['class' => '[[:alpha:][:^alpha:]\p{L}]'];
    }

    /**
     * What such a class reads says nothing of the escapes written in it.
     */
    #[Test]
    public function test_an_escape_in_a_class_of_every_character_is_reported(): void
    {
        $this->assertFalse(self::compiles('/[\s\S\x{100}]/'), 'Oracle: PCRE2 refuses the code point without u.');
        $this->assertSame(
            ['Unicode escape "\x{100}" at offset 5 requires /u flag for code points > U+FF.'],
            self::messages('/[\s\S\x{100}]/', 'regex.lint.unicode.bracedHexWithoutU'),
        );

        $this->assertSame(1, preg_match("/[\\s\\S\x01]/", "\x01"), 'Oracle: the class reads the raw character.');
        $this->assertCount(1, self::messages("/[\\s\\S\x01]/", 'regex.lint.literal.invisible'));
    }

    #[Test]
    public function test_the_ends_of_a_range_are_reported(): void
    {
        $this->assertFalse(self::compiles('/[\x{100}-\x{200}]/'), 'Oracle: PCRE2 refuses the code points without u.');

        $this->assertSame(
            ['Unicode escape "\x{100}" at offset 1 requires /u flag for code points > U+FF.', 'Unicode escape "\x{200}" at offset 9 requires /u flag for code points > U+FF.'],
            self::messages('/[\x{100}-\x{200}]/', 'regex.lint.unicode.bracedHexWithoutU'),
        );
    }

    #[Test]
    public function test_an_operand_of_an_extended_class_is_reported_once(): void
    {
        // PCRE2 reads "(?[...])" from 10.45.
        if (PcreTarget::runtime()->supports(PcreFeature::ExtendedCharClass)) {
            $this->assertSame([1, 1], [preg_match('/^(?[ \p{L} + [\p{N}] ])$/u', 'é'), preg_match('/^(?[ \p{L} + [\p{N}] ])/', 'é', $byte)]);
            $this->assertSame(["\xC3"], $byte, 'Oracle: without u the class reads one byte of the letter.');
        }

        $this->assertSame(
            ['Without the /u flag, Unicode property "\p{L}" at offset 4 only covers the first 256 code points.', 'Without the /u flag, Unicode property "\p{N}" at offset 13 only covers the first 256 code points.'],
            self::messages('/(?[ \p{L} + [\p{N}] ])/', 'regex.lint.unicode.propertyWithoutU', ['php_version' => '8.5', 'pcre_version' => '10.45', 'runtime_pcre_validation' => false]),
        );
    }

    /**
     * PCRE2 refuses these patterns, and the validation says so first: this is
     * the rule on a tree the parser gives all the same.
     */
    #[Test]
    #[DataProvider('provideEscapesNoCharacterAnswersTo')]
    public function test_an_escape_no_character_answers_to_is_reported_in_a_class(string $pattern, string $message): void
    {
        $this->assertFalse(self::compiles($pattern), 'Oracle: PCRE2 refuses the escape.');
        $this->assertFalse(Regex::create(['cache' => null])->validate($pattern)->isValid);

        $this->assertSame([$message], self::messages($pattern, 'regex.lint.escape.suspicious'));
    }

    /**
     * @return iterable<string, array{pattern: string, message: string}>
     */
    public static function provideEscapesNoCharacterAnswersTo(): iterable
    {
        yield 'an octal escape' => ['pattern' => '/[\777]/', 'message' => 'Suspicious octal escape "\777" at offset 1 (out of range).'];
        yield 'the end of a range' => ['pattern' => '/[a-\777]/', 'message' => 'Suspicious octal escape "\777" at offset 3 (out of range).'];
        yield 'a code point' => ['pattern' => '/[\x{110000}]/u', 'message' => 'Suspicious Unicode escape "\x{110000}" at offset 1 (out of range).'];
    }

    #[Test]
    public function test_a_name_no_character_has_is_reported_in_a_class(): void
    {
        $this->assertFalse(self::compiles('/[\N{NOT A NAME}]/u'), 'Oracle: PCRE2 refuses the escape.');

        // The names are those of the intl extension.
        $this->assertSame(
            \extension_loaded('intl') ? ['Unknown Unicode character name "NOT A NAME" at offset 1.'] : [],
            self::messages('/[\N{NOT A NAME}]/u', 'regex.lint.escape.suspicious'),
        );
    }

    #[Test]
    #[DataProvider('provideFindingsOfARuleThatReadsTheClass')]
    public function test_a_rule_that_reads_the_class_reports_a_member_once(string $pattern, string $subject, string $ruleId): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: what the member reads.');

        $this->assertCount(1, self::messages($pattern, $ruleId));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, ruleId: string}>
     */
    public static function provideFindingsOfARuleThatReadsTheClass(): iterable
    {
        yield 'a raw control character' => ['pattern' => "/[a\x01]/", 'subject' => "\x01", 'ruleId' => 'regex.lint.literal.invisible'];
        yield 'a character that has no case' => ['pattern' => '/[1\x32\p{Nd}]/i', 'subject' => '2', 'ruleId' => 'regex.lint.flag.useless.i'];
        yield 'an octal escape' => ['pattern' => '/(a)[\1b]/', 'subject' => "a\x01", 'ruleId' => 'regex.lint.charclass.backrefAsOctal'];
    }

    private static function compiles(string $pattern): bool
    {
        return false !== @preg_match($pattern, '');
    }

    /**
     * @param array{php_version?: string, pcre_version?: string, runtime_pcre_validation?: bool} $target
     *
     * @return list<string>
     */
    private static function messages(string $pattern, string $ruleId, array $target = []): array
    {
        $linter = new PatternLinter(rules: array_fill_keys(RuleCatalog::rulesOffByDefault(), true));

        return array_values(array_map(
            static fn (RuleViolation $violation): string => $violation->message,
            array_filter(
                $linter->analyze(Regex::create(['cache' => null] + $target)->parse($pattern)),
                static fn (RuleViolation $violation): bool => $ruleId === $violation->id,
            ),
        ));
    }
}
