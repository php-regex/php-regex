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

        yield 'a shorthand' => [
            'pattern' => '/^[\w-]+$/',
            'subject' => 'é',
            'ruleId' => 'regex.lint.unicode.shorthandWithoutU',
            'messages' => ['Shorthand "\w" at offset 2 matches only ASCII without /u flag.'],
        ];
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
        $this->assertSame(
            ['Without the /u flag, Unicode property "\p{L}" at offset 4 only covers the first 256 code points.', 'Without the /u flag, Unicode property "\p{N}" at offset 13 only covers the first 256 code points.'],
            self::messages('/(?[ \p{L} + [\p{N}] ])/', 'regex.lint.unicode.propertyWithoutU', ['php_version' => '8.5', 'pcre_version' => '10.45', 'runtime_pcre_validation' => false]),
        );
    }

    #[Test]
    #[DataProvider('provideFindingsOfARuleThatReadsTheClass')]
    public function test_a_rule_that_reads_the_class_reports_a_member_once(string $pattern, string $ruleId): void
    {
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: PCRE2 compiles the pattern.');

        $this->assertCount(1, self::messages($pattern, $ruleId));
    }

    /**
     * @return iterable<string, array{pattern: string, ruleId: string}>
     */
    public static function provideFindingsOfARuleThatReadsTheClass(): iterable
    {
        yield 'a raw control character' => ['pattern' => "/[a\x01]/", 'ruleId' => 'regex.lint.literal.invisible'];
        yield 'a character that has no case' => ['pattern' => '/[1\x32\p{Nd}]/i', 'ruleId' => 'regex.lint.flag.useless.i'];
        yield 'an octal escape' => ['pattern' => '/(a)[\1b]/', 'ruleId' => 'regex.lint.charclass.backrefAsOctal'];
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
