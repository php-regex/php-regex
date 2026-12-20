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
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An inline flag overrides a modifier of the pattern when it turns that
 * modifier off: "(?-i)" under "/i". One turned on inside the pattern and
 * off again further on, "(?i)abc(?-i)", overrides nothing the pattern was
 * given: it reads as the scoped group "(?i:abc)".
 */
final class InlineFlagOverrideScopeTest extends TestCase
{
    private const OVERRIDE = 'regex.lint.flag.override';

    private const SUBJECTS = ['abcd', 'ABCd', 'ABCD', 'xAbc', 'xABC', 'xabC', "a\n", "A\n", "a\nb\n", "a\nbx", 'ab', 'array<', 'ARRAY<', 'List<', 'x'];

    /**
     * @param string $scoped the pattern with the flag held to a group
     */
    #[Test]
    #[DataProvider('provideFlagsTurnedOnThenOff')]
    public function test_a_flag_turned_on_then_off_inside_the_pattern_overrides_no_modifier(string $pattern, string $scoped): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(
                [preg_match($scoped, $subject, $expected), $expected],
                [preg_match($pattern, $subject, $found), $found],
                'Oracle: '.$pattern.' and '.$scoped.' match '.json_encode($subject).' alike.',
            );
        }

        $this->assertSame([], self::violations($pattern, self::OVERRIDE), $pattern);
        $this->assertSame([], self::violations($pattern, 'regex.lint.flag.redundant'), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, scoped: string}>
     */
    public static function provideFlagsTurnedOnThenOff(): iterable
    {
        yield 'caseless around a word' => ['pattern' => '/(?i)abc(?-i)d/', 'scoped' => '/(?i:abc)d/'];
        yield 'caseless in the middle' => ['pattern' => '/x(?i)ab(?-i)c/', 'scoped' => '/x(?i:ab)c/'];
        yield 'multiline around an anchor' => ['pattern' => '/(?m)^a(?-m)$/', 'scoped' => '/(?m:^a)$/'];
        yield 'dotall around a dot' => ['pattern' => '/(?s)a.(?-s)b./', 'scoped' => '/(?s:a.)b./'];
        yield 'turned off by a scoped group' => ['pattern' => '/(?i)x(?-i:b)/', 'scoped' => '/(?i:x)b/'];
        // PHP-CS-Fixer's TypeExpression, reduced.
        yield 'caseless keywords in a named group' => ['pattern' => '/(?<n>(?i)(?:array|list)(?-i))</', 'scoped' => '/(?<n>(?i:array|list))</'];
    }

    /**
     * A flag the pattern was given and an inline group turns off is the
     * override the rule names: each finding names the modifier, and its
     * hint which modifier after the closing delimiter the group turns off.
     *
     * @param list<string> $messages
     */
    #[Test]
    #[DataProvider('provideModifiersTurnedOff')]
    public function test_a_modifier_turned_off_inline_is_an_override(string $pattern, string $without, string $subject, array $messages, string $hint): void
    {
        // Oracle: the modifier matches the subject, and the inline group
        // turns it off where it stands.
        $this->assertSame(1, preg_match($without, $subject), 'Oracle: '.$without.' matches '.json_encode($subject).'.');
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' does not match '.json_encode($subject).'.');

        $violations = self::violations($pattern, self::OVERRIDE);

        $this->assertSame($messages, array_map(static fn (RuleViolation $violation): string => $violation->message, $violations));
        foreach ($violations as $violation) {
            $this->assertSame($hint, $violation->hint);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, messages: list<string>, hint: string}>
     */
    public static function provideModifiersTurnedOff(): iterable
    {
        yield 'a scoped group' => [
            'pattern' => '/(?-i:foo)/i',
            'without' => '/foo/i',
            'subject' => 'FOO',
            'messages' => ["Inline flag '-i' in \"(?-i:foo)\" at offset 0 overrides a flag set globally."],
            'hint' => "The 'i' modifier after the closing delimiter sets the flag for the whole pattern, and '-i' turns it off here: drop the modifier and set 'i' only on the groups that need it, as \"(?i:...)\".",
        ];
        yield 'turned on again, then off' => [
            'pattern' => '/(?-i)a(?i)b(?-i)c/i',
            'without' => '/abc/i',
            'subject' => 'abC',
            'messages' => [
                "Inline flag '-i' in \"(?-i)\" at offset 0 overrides a flag set globally.",
                "Inline flag '-i' in \"(?-i)\" at offset 11 overrides a flag set globally.",
            ],
            'hint' => "The 'i' modifier after the closing delimiter sets the flag for the whole pattern, and '-i' turns it off here: drop the modifier and set 'i' only on the groups that need it, as \"(?i:...)\".",
        ];
        yield 'one of two modifiers' => [
            'pattern' => '/a(?-s).b/ms',
            'without' => '/a.b/ms',
            'subject' => "a\nb",
            'messages' => ["Inline flag '-s' in \"(?-s)\" at offset 1 overrides a flag set globally."],
            'hint' => "The 's' modifier after the closing delimiter sets the flag for the whole pattern, and '-s' turns it off here: drop the modifier and set 's' only on the groups that need it, as \"(?s:...)\".",
        ];
        // phan's union type tokenizer, reduced: one word case-sensitive in
        // a caseless pattern.
        yield 'one word of a caseless pattern' => [
            'pattern' => '/\bint\b|(?-i:numeric)/i',
            'without' => '/\bint\b|numeric/i',
            'subject' => 'NUMERIC',
            'messages' => ["Inline flag '-i' in \"(?-i:numeric)\" at offset 8 overrides a flag set globally."],
            'hint' => "The 'i' modifier after the closing delimiter sets the flag for the whole pattern, and '-i' turns it off here: drop the modifier and set 'i' only on the groups that need it, as \"(?i:...)\".",
        ];
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern, string $ruleId): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $violation): bool => $ruleId === $violation->id,
        ));
    }
}
