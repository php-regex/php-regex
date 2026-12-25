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

use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\PatternUse;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A test whose pattern matches every subject tells nothing. The rule speaks
 * of a call that reads the answer alone, and of a pattern proven to match.
 */
final class AlwaysTrueTestRuleTest extends TestCase
{
    use PcreGates;

    private const ID = 'regex.lint.test.alwaysTrue';

    private const SUBJECTS = ['', 'a', '7', "\n", "a\nb", "a\n\nb", "\xFF", ' x ', "b\n"];

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsThatAlwaysMatch(): iterable
    {
        yield 'a starred class' => ['pattern' => '/[0-9]*/'];
        yield 'an optional item' => ['pattern' => '/a?/i'];
        yield 'a dot repeated' => ['pattern' => '/.*/'];
        yield 'an empty pattern' => ['pattern' => '//'];
        yield 'an empty alternative' => ['pattern' => '/foo|bar|/'];
        yield 'an optional group' => ['pattern' => '/(?:ab)*c?/'];
        yield 'an anchor alone' => ['pattern' => '/^/'];
        yield 'an anchored star' => ['pattern' => '/^[a-z]*/'];
        yield 'an end anchor after a star' => ['pattern' => '/[a-z]*$/'];
        yield 'the whole subject, any character' => ['pattern' => '/^.*$/s'];
        yield 'the whole subject, any byte' => ['pattern' => '~^[\x00-\xff]*$~'];
        yield 'a group repeated no time' => ['pattern' => '/(?:(?=a)){0}/'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsThatTell(): iterable
    {
        yield 'one character at least' => ['pattern' => '/[0-9]+/'];
        yield 'anchored at both ends' => ['pattern' => '/^[0-9]*$/'];
        yield 'any line, no newline' => ['pattern' => '/^.*$/'];
        yield 'a word boundary' => ['pattern' => '/\b/'];
        yield 'a lookahead' => ['pattern' => '/(?=a)b*/'];
        yield 'an empty subject' => ['pattern' => '/^$/'];
        // PCRE2 reads the second alternative as what every match starts on.
        yield 'a group repeated no time, a lookahead its second alternative' => ['pattern' => '/(?:|(?=a)){0}/'];
        yield 'a capturing one, a star after it' => ['pattern' => '/(x|(?=a)b){0}c*/'];
        yield 'a condition repeated no time, a lookahead its second branch' => ['pattern' => '/(?(R)x|(?=a)){0}/'];
    }

    /**
     * @return iterable<string, array{use: PatternUse}>
     */
    public static function provideOtherUses(): iterable
    {
        foreach (PatternUse::cases() as $use) {
            if (PatternUse::Test !== $use) {
                yield $use->value => ['use' => $use];
            }
        }
    }

    #[Test]
    #[DataProvider('providePatternsThatAlwaysMatch')]
    public function test_a_test_every_subject_passes_is_reported(string $pattern): void
    {
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: '.$pattern.' on '.json_encode($subject, \JSON_INVALID_UTF8_SUBSTITUTE));
        }

        $violations = self::violations($pattern, PatternUse::Test);

        $this->assertCount(1, $violations);
        $this->assertSame(LintSeverity::Warning, $violations[0]->severity);
        $this->assertSame('The pattern matches every subject, the empty one included: preg_match() never returns 0.', $violations[0]->message);
        $this->assertNotNull($violations[0]->hint);
    }

    #[Test]
    #[DataProvider('providePatternsThatTell')]
    public function test_a_test_some_subject_fails_is_left_alone(string $pattern): void
    {
        $answers = array_map(static fn (string $subject): int|false => preg_match($pattern, $subject), self::SUBJECTS);
        $this->assertContains(0, $answers, 'Oracle: '.$pattern);

        $this->assertSame([], self::violations($pattern, PatternUse::Test));
    }

    /**
     * Under "u" preg_match() returns false for a subject that is not UTF-8:
     * "//u" is how a text is checked.
     */
    #[Test]
    public function test_a_check_that_a_text_is_utf_8_is_left_alone(): void
    {
        foreach (['//u', '/^.*$/su', '/^[\s\S]*$/u'] as $pattern) {
            $this->assertSame(1, preg_match($pattern, "\xC3\xA9"), 'Oracle: '.$pattern);
            $this->assertFalse(preg_match($pattern, "\xFF"), 'Oracle: '.$pattern);

            $this->assertSame([], self::violations($pattern, PatternUse::Test), $pattern);
        }
    }

    #[Test]
    public function test_a_pattern_that_asks_for_utf_by_a_verb_is_left_alone(): void
    {
        $this->assertSame([1, 1], array_map(static fn (string $subject): int|false => preg_match('/(*UTF)[a-z]*$/', $subject), ['', "caf\xC3\xA9"]), 'Oracle: the pattern matches these texts.');

        $this->assertSame([], self::violations('/(*UTF)[a-z]*$/', PatternUse::Test));
        $this->assertCount(1, self::violations('/[a-z]*$/', PatternUse::Test));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideLimits(): iterable
    {
        yield 'on the match' => ['pattern' => '/(*LIMIT_MATCH=0)a*/', 'subject' => ''];
        yield 'on the match, reached by a long subject' => ['pattern' => '/(*LIMIT_MATCH=1000)(?:[a-z]+\s?)*/', 'subject' => str_repeat('ab ', 5000)];
        yield 'on the depth' => ['pattern' => '/(*LIMIT_DEPTH=0)a*/', 'subject' => ''];
        yield 'on the depth, by its old name' => ['pattern' => '/(*LIMIT_RECURSION=0)a*/', 'subject' => ''];
        yield 'on the heap' => ['pattern' => '/(*NO_JIT)(*LIMIT_HEAP=0)^(?:(.)|\n)*/', 'subject' => str_repeat('a', 5000)];
    }

    /**
     * A pattern that asks for a limit asks the call whether it is reached:
     * preg_match() returns false then.
     */
    #[Test]
    #[DataProvider('provideLimits')]
    public function test_a_pattern_that_sets_a_limit_is_left_alone(string $pattern, string $subject): void
    {
        $this->assertFalse(preg_match($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertSame(1, preg_match((string) preg_replace('/\(\*LIMIT_\w+=\d+\)/', '', $pattern), $subject), 'Oracle: the limit alone makes it fail.');

        $this->assertSame([], self::violations($pattern, PatternUse::Test));
    }

    /**
     * A group repeated over a long subject may reach a limit of the engine
     * the pattern does not set: the call returns false, and 0 never.
     */
    #[Test]
    public function test_the_message_holds_where_the_engine_gives_up(): void
    {
        $pattern = '/^(?:(.)|\n)*/';
        $answer = preg_match($pattern, str_repeat('a', 200000));
        if (self::runsTheJit()) {
            $this->assertFalse($answer);
        }

        $this->assertNotSame(0, $answer);
        $this->assertStringEndsWith('preg_match() never returns 0.', self::violations($pattern, PatternUse::Test)[0]->message ?? '');
    }

    #[Test]
    #[DataProvider('provideOtherUses')]
    public function test_a_call_that_reads_more_than_the_answer_is_left_alone(PatternUse $use): void
    {
        $this->assertSame(1, preg_match('/[0-9]*/', 'a7', $matches), 'Oracle: the match has a use of its own.');
        $this->assertSame([''], $matches);

        $this->assertSame([], self::violations('/[0-9]*/', $use));
    }

    #[Test]
    public function test_the_configuration_turns_the_rule_off(): void
    {
        $this->assertSame([1, 1], [preg_match('/[0-9]*/', 'a'), preg_match('/[0-9]*/', '')]);

        $linter = new PatternLinter(rules: ['test.alwaysTrue' => false]);

        $this->assertSame([], $linter->analyze(RegexParser::create()->parse('/[0-9]*/'), PatternUse::Test));
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern, PatternUse $use): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(RegexParser::create()->parse($pattern), $use),
            static fn (RuleViolation $violation): bool => self::ID === $violation->id,
        ));
    }
}
