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
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A group the items before it always starve captures "" wherever it takes
 * part: "/a+(a*)/" never fills $1. PHP 8.4.26 / PCRE2 10.49: over the
 * subjects below, each reported group captures "" or nothing, each silent
 * one captures text at least once.
 */
final class AlwaysEmptyCaptureTest extends TestCase
{
    private const RULE = 'regex.lint.group.alwaysEmptyCapture';

    private const SUBJECTS = ['', 'a', 'aa', 'aaa', 'aab', 'ab', 'b', 'bb', '1x', '12x', '123', 'a1', 'abc1', 'x', 'xxy', 'xy', 'aaab', '11'];

    #[Test]
    #[DataProvider('provideStarvedGroups')]
    public function test_a_group_that_always_captures_the_empty_string_is_reported(string $pattern, string $group): void
    {
        $matched = false;
        foreach (self::SUBJECTS as $subject) {
            if (1 === preg_match($pattern, $subject, $matches, \PREG_UNMATCHED_AS_NULL)) {
                $matched = true;
                $this->assertContains($matches[1], ['', null], $pattern.' on '.$subject);
            }
        }

        $this->assertTrue($matched, $pattern);
        $this->assertSame(
            [$group.' never captures any text: it is empty or unset wherever the pattern matches.'],
            $this->messages($pattern),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, group: string}>
     */
    public static function provideStarvedGroups(): iterable
    {
        yield 'a run before the same run' => ['pattern' => '/a+(a*)/', 'group' => 'Capturing group 1 "(a*)"'];
        yield 'word characters before digits' => ['pattern' => '/^\w+(\d*)$/', 'group' => 'Capturing group 1 "(\d*)"'];
        yield 'an optional digit after digits' => ['pattern' => '/\d+(\d?)x/', 'group' => 'Capturing group 1 "(\d?)"'];
        yield 'one alternative' => ['pattern' => '/a+(a*)|b/', 'group' => 'Capturing group 1 "(a*)"'];
        yield 'a named group' => ['pattern' => '/x+(?<n>x*)y/', 'group' => 'Named group "(?<n>x*)"'];
        yield 'anchored at both ends' => ['pattern' => '/^\d+(\d*)$/', 'group' => 'Capturing group 1 "(\d*)"'];
        yield 'a greedy run under U' => ['pattern' => '/a+?(a*)b/U', 'group' => 'Capturing group 1 "(a*)"'];
        yield 'a class before a narrower class' => ['pattern' => '/[a-z]+([a-c]*)\d/', 'group' => 'Capturing group 1 "([a-c]*)"'];
        yield 'before groups that capture' => ['pattern' => '/x+(x*)(y)?/', 'group' => 'Capturing group 1 "(x*)"'];
        yield 'beside a call of a group that reads a character' => ['pattern' => '/(?:(?2)|a+(a*)b)(x)?/', 'group' => 'Capturing group 1 "(a*)"'];
    }

    /**
     * A call of a group that may match nothing may match nothing too, and
     * so may the pattern: after an empty match, preg_match_all() tries
     * again for a non-empty one, through the group.
     */
    #[Test]
    #[DataProvider('provideGroupsAnEmptyCallLeavesToTheRetry')]
    public function test_a_group_the_retry_after_an_empty_call_fills_is_not_reported(string $pattern, int $group, string $subject): void
    {
        for ($offset = 0; $offset <= \strlen($subject); $offset++) {
            $this->assertSame(1, preg_match($pattern, $subject, $matches, 0, $offset));
            $this->assertSame('', $matches[$group] ?? '', $pattern.' from '.$offset);
        }
        $this->assertGreaterThan(0, preg_match_all($pattern, $subject, $all));
        $this->assertContains($subject, $all[$group], $pattern);

        $this->assertSame([], $this->messages($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, group: int, subject: string}>
     */
    public static function provideGroupsAnEmptyCallLeavesToTheRetry(): iterable
    {
        yield 'a call of a group that may match nothing' => ['pattern' => '/(x|)(?:(?1)|(a))/', 'group' => 2, 'subject' => 'a'];
        yield 'a call by name of a group a DEFINE holds' => ['pattern' => '/(?:(?&n)|(a))(?(DEFINE)(?<n>x|))/', 'group' => 1, 'subject' => 'a'];
        yield 'a call before a run' => ['pattern' => '/(b|)(?:\g<1>|(a+))/', 'group' => 2, 'subject' => 'a'];
        yield 'nothing, or a character' => ['pattern' => '/(|a)/', 'group' => 1, 'subject' => 'a'];
        yield 'a lazy run before one that may read nothing' => ['pattern' => '/(a*?)b*/', 'group' => 1, 'subject' => 'a'];
    }

    #[Test]
    #[DataProvider('provideFilledGroups')]
    public function test_a_group_that_captures_text_is_not_reported(string $pattern): void
    {
        $filled = false;
        foreach (self::SUBJECTS as $subject) {
            $filled = $filled || (1 === preg_match($pattern, $subject, $matches) && '' !== ($matches[1] ?? ''));
        }

        $this->assertTrue($filled, $pattern.' never fills $1');
        $this->assertSame([], $this->messages($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideFilledGroups(): iterable
    {
        yield 'another set after a run' => ['pattern' => '/a+(b*)/'];
        yield 'a group before a run that needs one' => ['pattern' => '/(a*)a+/'];
        yield 'a lazy run before the group' => ['pattern' => '/a+?(a*)/'];
        yield 'a named group before digits' => ['pattern' => '/(?<n>\d*)\d+/'];
    }

    /**
     * A pattern that may match nothing is read in the retry too, the one
     * preg_match_all() makes for a non-empty match after an empty one.
     */
    #[Test]
    #[DataProvider('provideStarvedGroupsOfPatternsThatMayMatchNothing')]
    public function test_a_group_the_retry_leaves_empty_is_reported(string $pattern, string $group, int $number): void
    {
        foreach (['', 'a', 'aa', 'ab', 'ba', "a\n", "ab\nb", "\n", "\na", 'baab', "a\n\n"] as $subject) {
            $this->assertNotFalse(preg_match_all($pattern, $subject, $all));
            $this->assertSame([], array_filter($all[$number], static fn (string $text): bool => '' !== $text), $pattern.' on '.json_encode($subject));
        }

        $this->assertSame(
            [$group.' never captures any text: it is empty or unset wherever the pattern matches.'],
            $this->messages($pattern),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, group: string, number: int}>
     */
    public static function provideStarvedGroupsOfPatternsThatMayMatchNothing(): iterable
    {
        yield 'a run after the same run' => ['pattern' => '/a*(a*)/', 'group' => 'Capturing group 1 "(a*)"', 'number' => 1];
        yield 'a run inside runs' => ['pattern' => '/^(.*(.*(.*)))/', 'group' => 'Capturing group 3 "(.*)"', 'number' => 3];
        yield 'any run after the end' => ['pattern' => '/^.*$(.*)/', 'group' => 'Capturing group 1 "(.*)"', 'number' => 1];
        yield 'letters after the end' => ['pattern' => '/^a*\Z([a-z]*)/', 'group' => 'Capturing group 1 "([a-z]*)"', 'number' => 1];
        yield 'a named group after the end' => ['pattern' => '/b*$(?<rest>.*)/', 'group' => 'Named group "(?<rest>.*)"', 'number' => 1];
        yield 'any run after the very end' => ['pattern' => '/^a*\z(.*)/s', 'group' => 'Capturing group 1 "(.*)"', 'number' => 1];
    }

    #[Test]
    #[DataProvider('provideHints')]
    public function test_the_hint_says_why_the_group_stays_empty(string $pattern, string $hint): void
    {
        $matched = 0;
        foreach (['aab', 'aaab', "ab\n", 'ab'] as $subject) {
            $matched += (int) preg_match_all($pattern, $subject, $all);
            $this->assertSame([], array_filter($all[1], static fn (string $text): bool => '' !== $text), 'Oracle: the group stays empty.');
        }
        $this->assertGreaterThan(0, $matched, 'Oracle: the pattern matches.');

        $violations = (new PatternLinter())->analyze(Regex::create()->parse($pattern));

        $this->assertSame([$hint], array_column($violations, 'hint'));
    }

    /**
     * @return iterable<string, array{pattern: string, hint: string}>
     */
    public static function provideHints(): iterable
    {
        $taken = 'Remove the group, or check what precedes it: a greedy repeat may take everything the group could read.';
        $ended = 'Remove the group, or move it before the end anchor: nothing is left to read after it.';

        yield 'after a greedy repeat' => ['pattern' => '/^a+(a*)b/', 'hint' => $taken];
        yield 'after a dollar' => ['pattern' => '/^.*$(.*)/', 'hint' => $ended];
        yield 'after the very end' => ['pattern' => '/b\z(.*)/s', 'hint' => $ended];
        yield 'before an end anchor' => ['pattern' => '/^.*(.*)$/', 'hint' => $taken];
    }

    /**
     * The group stays empty, and the pattern needs it all the same: an
     * assertion in it may refuse the match, a reference may read it.
     */
    #[Test]
    public function test_a_group_after_an_end_anchor_the_pattern_needs_is_not_reported(): void
    {
        $this->assertSame([0, 1], [preg_match('/^\w+\.\w+$([a-z]*(?<!\.php))/', 'index.php'), preg_match('/^\w+\.\w+$/', 'index.php')], 'Oracle: the lookbehind refuses the name.');
        $this->assertSame([], $this->messages('/^\w+\.\w+$([a-z]*(?<!\.php))/'));

        $this->assertSame(1, preg_match('/^.*$(.*)\1/', 'ab', $matches));
        $this->assertSame(['ab', ''], $matches);
        $this->assertFalse(EngineProbe::compiles('/^.*$\1/'), 'Oracle: the reference needs its group.');
        $this->assertSame([], $this->messages('/^.*$(.*)\1/'));

        $this->assertSame([1, 1], [preg_match('/^\w+\.\w+$([a-z]*)/', 'index.php', $matches), preg_match('/^\w+\.\w+$/', 'index.php')]);
        $this->assertSame(['index.php', ''], $matches);
        $this->assertCount(1, $this->messages('/^\w+\.\w+$([a-z]*)/'));
    }

    /**
     * "$" also matches before a final newline, which the group may read.
     */
    #[Test]
    #[DataProvider('provideGroupsAfterAnEndThatReadANewline')]
    public function test_a_group_that_reads_the_final_newline_is_not_reported(string $pattern, string $subject, string $captured): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame($captured, $matches[1] ?? null);

        $this->assertSame([], $this->messages($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, captured: string}>
     */
    public static function provideGroupsAfterAnEndThatReadANewline(): iterable
    {
        yield 'spaces' => ['pattern' => '/^a*$(\s*)/', 'subject' => "a\n", 'captured' => "\n"];
        yield 'any run under s' => ['pattern' => '/^a*$(.*)/s', 'subject' => "a\n", 'captured' => "\n"];
        yield 's set by a branch before' => ['pattern' => '/^a*$((?:(?s)a|.)?)/', 'subject' => "a\n", 'captured' => "\n"];
        yield 's set by a branch before, in a loop' => ['pattern' => '/^a*$((?:a(?s)|.)*)/', 'subject' => "a\n", 'captured' => "\n"];
        yield 'an optional newline' => ['pattern' => '/^a*\Z(\n?)/', 'subject' => "a\n", 'captured' => "\n"];
        yield 'the lines after, under m' => ['pattern' => '/^a*$((?:\nb)*)/m', 'subject' => "a\nb", 'captured' => "\nb"];
        yield 'any run where a newline is a carriage return' => ['pattern' => '/(*CR)^a*$([\r]?)/', 'subject' => "a\r", 'captured' => "\r"];
    }

    /**
     * An empty body is a marker, not a capture gone wrong; a group a
     * reference reads is beyond the automata.
     */
    #[Test]
    public function test_a_group_the_rule_cannot_judge_is_not_reported(): void
    {
        $this->assertSame([], $this->messages('/a+()/'));
        $this->assertSame([], $this->messages('/a+(a*)\1/'));
        // In a branch reset the proof reads the slot, which another
        // alternative may fill: "x12y" puts "12" in $1 through "(\d*)".
        $this->assertSame(1, preg_match('/x(?|(\d*)|(\d+))y/', 'x12y', $matches));
        $this->assertSame('12', $matches[1]);
        $this->assertSame([], $this->messages('/x(?|(\d*)|(\d+))y/'));
        // A start anchor holds at offset 0 only: preg_match_all() goes on
        // past it, where "(c)" captures "c" in "acc".
        $this->assertSame(2, preg_match_all('/^.|.(c)/s', 'acc', $all, \PREG_SET_ORDER));
        $this->assertSame('c', $all[1][1] ?? null);
        $this->assertSame([], $this->messages('/^.|.(c)/s'));
        $this->assertSame([], $this->messages('/\A.|.(c)/s'));
        // A lookahead or a condition around the group: beyond the automata.
        $this->assertSame([], $this->messages('/x(?=(a*?))/'));
        $this->assertSame([], $this->messages('/(?(?=x)x(a*?)|y)/'));
    }

    /**
     * Where a lazy quantifier ends the pattern, quantifier.lazyEnd says why
     * the group stays empty; under "{0}", quantifier.zero says it.
     */
    #[Test]
    public function test_a_group_another_rule_explains_is_not_reported(): void
    {
        $this->assertSame(1, preg_match('/^L_(.*?)/', 'L_abc', $matches));
        $this->assertSame('', $matches[1]);

        $this->assertSame([], $this->messages('/^L_(.*?)/'));
        $this->assertSame([], $this->messages('/x([ ]*)?/U'));
        $this->assertSame([], $this->messages('/a(b){0}c/'));
    }

    /**
     * What a pattern gets is kept for the next lint of the same pattern,
     * for its flags and its target: the same body under other flags is
     * judged again.
     */
    #[Test]
    public function test_a_pattern_linted_again_gets_the_same_answer_for_its_own_flags(): void
    {
        $starved = '/a+(a*)b/';
        $filled = '/a+(a*)b/U';
        $this->assertSame(1, preg_match($filled, 'aab', $matches));
        $this->assertSame('a', $matches[1]);

        for ($i = 0; $i < 2; $i++) {
            $this->assertCount(1, $this->messages($starved));
            $this->assertSame([], $this->messages($filled));
        }

        // Emptied with the library's caches, the answers are found again.
        Regex::create()->clearCaches();
        $this->assertCount(1, $this->messages($starved));
        $this->assertSame([], $this->messages($filled));
    }

    /**
     * @return list<string>
     */
    private function messages(string $pattern): array
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        $messages = [];
        foreach ($issues as $issue) {
            if (self::RULE === $issue->id) {
                $messages[] = $issue->message;
            }
        }

        return $messages;
    }
}
