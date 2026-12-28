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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What follows an item, and the flags in force at it, are read once for
 * each sequence: a sequence of thousands of items is linted in time that
 * grows with its length, every rule on.
 */
final class LongSequenceLintTimeTest extends TestCase
{
    use LinearTimeAssertions;

    #[Test]
    #[DataProvider('provideLongSequences')]
    public function test_a_long_sequence_is_linted_in_linear_time(string $item, int $issues, int $count = 2000): void
    {
        $tree = Regex::create(['cache' => null])->parse('/'.str_repeat($item, $count).'/');
        $linter = new PatternLinter(rules: array_fill_keys(RuleCatalog::lintRuleIds(), true));

        $seconds = CpuClock::time(static function () use ($tree, $linter): void {
            $linter->analyze($tree);
        });

        // About 6 s for the lazy quantifiers, 1 s for the others, when each
        // item read the rest of its sequence again.
        $this->assertLessThan(1.0, $seconds, \sprintf('%.2f s', $seconds));
        $this->assertCount($issues, $linter->analyze($tree));
    }

    /**
     * The rules on nested quantifiers and nested dot-stars ask of every
     * quantifier whether it ends an atomic group, which reads the last item
     * of each sequence around it: four times the quantifiers took some
     * fourteen times as long when that read copied the whole sequence.
     */
    #[Test]
    #[DataProvider('provideSequencesOfQuantifiers')]
    public function test_the_nesting_rules_read_a_long_sequence_in_linear_time(string $item): void
    {
        // Parsed before: only the reading of the rules is timed.
        $tree = Regex::create(['cache' => null])->parse('/'.str_repeat($item, 4 * 4000).'/');

        $this->assertLinearTime(static function () use ($tree): void {
            $tree->accept(new PatternLinter(rules: ['quantifier.nested' => true, 'dotstar.nested' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)));
        }, 4000, $item.' read by the rules on nesting');
    }

    /**
     * The rule on nested quantifiers reads past the items of a loop's body
     * that may match nothing, to the loops behind them, once each: a body
     * of thousands of lookaheads before "b?c+" is read in linear time.
     */
    #[Test]
    public function test_the_items_before_the_loops_of_a_long_body_are_read_once(): void
    {
        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null])->parse('/(?:'.str_repeat('(?=b)', 4 * 4000).'b?c+)+$/');

        $this->assertLinearTime(static function () use ($tree): void {
            $tree->accept(new PatternLinter(rules: ['quantifier.nested' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)));
        }, 4000, 'lookaheads before the loops of a body');
    }

    /**
     * The rules that ask the automata about an item read the inline flags
     * of the whole pattern once, and the rule on impossible lookaheads the
     * flags in force at each lookahead and its place in its sequence:
     * 4 000 items took between 15 and 55 s, every rule on, when each one
     * read the pattern again from its start.
     */
    #[Test]
    #[DataProvider('provideItemsTheAutomataAreAskedAbout')]
    public function test_the_rules_asking_the_automata_read_a_long_pattern_in_linear_time(string $pattern): void
    {
        // Parsed before: only the reading of the rules is timed.
        $tree = Regex::create(['cache' => null])->parse($pattern);

        $this->assertLinearTime(static function () use ($tree): void {
            $tree->accept(new PatternLinter(rules: array_fill_keys(RuleCatalog::lintRuleIds(), true)));
        }, 1000, 'every rule on '.substr($pattern, 0, 20).'...');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideItemsTheAutomataAreAskedAbout(): iterable
    {
        $count = 4 * 1000;

        // lookaround.impossible
        yield 'lookaheads before the loops of a body' => ['pattern' => '/(?:'.str_repeat('(?=b)', $count).'b?c+)+$/'];
        yield 'lookaheads before letters' => ['pattern' => '/'.str_repeat('(?=a)a', $count).'/'];
        yield 'branches ending with a lookahead' => ['pattern' => '/(?:'.implode('|', array_fill(0, $count, 'a(?=b)')).')/'];
        // lookaround.edgeQuantifier
        yield 'lookaheads ending with a loop' => ['pattern' => '/'.str_repeat('(?=a+)b', $count).'/'];
        // quantifier.possessiveImpossible
        yield 'branches of possessive letters' => ['pattern' => '/(?:'.implode('|', array_fill(0, $count, 'a++a')).')/'];
        // anchor.impossible
        yield 'branches of word boundaries' => ['pattern' => '/(?:'.implode('|', array_fill(0, $count, 'a\ba')).')/'];
    }

    /**
     * @return iterable<string, array{item: string}>
     */
    public static function provideSequencesOfQuantifiers(): iterable
    {
        yield 'lazy quantifiers' => ['item' => 'a*?'];
        yield 'optional capturing groups' => ['item' => '(a)?'];
        // Each loop asks whether the pattern reads "i" caselessly under
        // "(*TURKISH_CASING)": 16 000 loops after "(?s)" took 3.7 s when
        // each one searched the whole pattern for an option again.
        yield 'loops after option settings' => ['item' => '(?s)i+'];
    }

    /**
     * @return iterable<string, array{item: string, issues: int, count?: int}>
     */
    public static function provideLongSequences(): iterable
    {
        // Only items that match nothing first follow each "a*?": every one
        // is a lazy quantifier at the end, which none is reported as since
        // an empty match runs it (LazyEndEmptyMatchRetryTest holds the
        // engine's answer on "/a*?a*?/"), and the run one concatenation.
        yield 'lazy quantifiers' => ['item' => 'a*?', 'issues' => 1];
        yield 'classes and letters' => ['item' => '[ab]x', 'issues' => 0];
        yield 'start anchors and letters' => ['item' => '\Ga', 'issues' => 1999];
        yield 'end anchors and newlines' => ['item' => 'a$\n', 'issues' => 1999];
        // Each group asks whether its pattern may match nothing, and what
        // follows it: 4,000 took about 17 s when each read the pattern again.
        yield 'optional capturing groups' => ['item' => '(a)?', 'issues' => 0, 'count' => 4000];
    }

    /**
     * The rule on useless lazy quantifiers asks once of the whole pattern
     * whether it may match nothing, a question that reads its calls: 2,000
     * lazy repeats after as many calls took some 18 s when each one asked
     * it again.
     */
    #[Test]
    public function test_the_lazy_rule_asks_once_whether_a_pattern_of_calls_may_match_nothing(): void
    {
        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null])->parse('/(x|)'.str_repeat('(?1)', 4 * 500).str_repeat('a??b', 4 * 500).'/');
        $this->assertLinearTime(static function () use ($tree): void {
            $tree->accept(new PatternLinter(rules: ['quantifier.uselessLazy' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)));
        }, 500, 'lazy repeats after calls read by quantifier.uselessLazy');
    }

    /**
     * The rules that leave a pattern alone where a call runs a repeat ask
     * it of each item they report, and the pattern is read for it once:
     * 4,000 zero repeats took some ten seconds when each one indexed the
     * groups of the whole pattern again.
     */
    #[Test]
    #[DataProvider('provideItemsAskingWhetherACallRunsARepeat')]
    public function test_the_rules_asking_whether_a_call_runs_a_repeat_read_a_long_pattern_in_linear_time(string $item, string $rule): void
    {
        // Parsed before: only the reading of the rule is timed.
        // Judged for a release whose JIT reads what the rules lead to.
        $tree = Regex::create(['cache' => null, 'pcre_version' => '10.50'])->parse('/'.str_repeat($item, 4 * 1000).'/');
        $linter = static fn (): PatternLinter => new PatternLinter(new PcreTarget(\PHP_VERSION_ID, '10.50'), [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));
        $this->assertLinearTime(static function () use ($tree, $linter): void {
            $tree->accept($linter());
        }, 1000, $item.' read by '.$rule);
        $this->assertCount(4 * 1000, $linter()->analyze($tree), $item.' is reported each time.');
    }

    /**
     * The rule on nested quantifiers asks of each loop it would report in
     * how many ways the engine reads the whole pattern, and the rule on
     * repeats of an item that may match nothing asks that rule of each
     * repeat: the pattern is counted once. 1,000 copies of "x(?:a*)+" took
     * some 18 s, and twice the copies four times as long, when each loop
     * counted the ways of the pattern again. The rule on repeats of an item
     * that may match nothing also asks of each rewrite whether a quote holds
     * the item, and reads the quotes of the pattern once: 2,000 copies
     * after 32 letters each took some 4 s when each rewrite read the source
     * from its start.
     */
    #[Test]
    #[DataProvider('provideRulesOnNestedRepeats')]
    public function test_the_rules_on_nested_repeats_read_a_long_pattern_once(string $item, string $rule, int $issues): void
    {
        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null])->parse('/'.str_repeat($item, 4 * 500).'/');
        $this->assertLinearTime(static function () use ($tree, $rule): void {
            $tree->accept(new PatternLinter(rules: [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)));
        }, 500, $item.' read by '.$rule);
        $this->assertCount($issues, (new PatternLinter(rules: [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)))->analyze($tree));
    }

    /**
     * The rules that offer to take brackets or a count out ask of each one
     * whether it keeps an escape, or an open brace, apart from the text
     * beside it, and read for it the end of the text before it and the
     * start of the text after it: 39,600 classes of one letter, each after
     * an escaped brace, took some 16 s, four times the 4 s of half as many,
     * when each one copied the pattern on both sides of it and looked for
     * an escape from each backslash and each brace before it. The rules on
     * redundant groups, on empty groups and on repeats of an item that may
     * match nothing ask as the one on classes does. The patterns are twice
     * as long as the default limit lets one be.
     *
     * @param string $rewritten the item as the hint writes it
     */
    #[Test]
    #[DataProvider('provideRewritesAfterEscapes')]
    public function test_the_rules_asking_whether_a_rewrite_joins_an_escape_read_a_long_pattern_in_linear_time(string $item, string $rule, int $count, string $rewritten, string $hint): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: four items
        // and the four the hint writes find the same matches, the escaped
        // brace kept apart from the letter.
        $small = '/'.str_repeat($item, 4).'/';
        $subjects = ['{a{a{a{a', 'x{a{a{a{a{a', '{{a{a{a{a', '{a{a{a', '{a{a{A{a', '{a{a{a{b', 'a{a{a{a{', ''];
        $found = self::matchesIn($small, $subjects);
        $this->assertSame([1, 1, 1, 0, 0, 0, 0, 0], array_column($found, 0), $small);
        $this->assertSame($found, self::matchesIn('/'.str_repeat($rewritten, 4).'/', $subjects), $small);

        // Each of the four is reported with that rewrite.
        $this->assertSame(array_fill(0, 4, $hint), array_map(static fn (RuleViolation $issue): ?string => $issue->hint, self::findings($small, $rule)));

        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null, 'max_pattern_length' => 200_000])->parse('/'.str_repeat($item, 4 * $count).'/');
        $linter = new PatternLinter(rules: [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $issues = [];
        $this->assertLinearTime(static function () use ($tree, $linter, &$issues): void {
            $issues = $linter->analyze($tree);
        }, $count, $item.' read by '.$rule);
        $this->assertCount(4 * $count, $issues, $item.' is reported each time.');
    }

    /**
     * The rule on invisible characters tells of each one whether a quote
     * holds it, which decides the escape it offers: 12,000 quotes of a
     * letter and a zero-width space took some 6 s, four times the 1.6 s of
     * half as many, when each character was looked for in every quote of
     * the pattern.
     */
    #[Test]
    public function test_the_rule_on_invisible_characters_reads_a_long_pattern_of_quotes_in_linear_time(): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: three quotes
        // of a letter and a zero-width space, and the three with each space
        // written as the hint writes it, find the same matches; the escape
        // written inside a quote reads its own text.
        $small = '/'.str_repeat("\\Qa\u{200B}\\E", 3).'/';
        $subjects = [str_repeat("a\u{200B}", 3), 'x'.str_repeat("a\u{200B}", 4), str_repeat("a\u{200B}", 2), 'aaa', str_repeat('a\xE2\x80\x8B', 3), ''];
        $found = self::matchesIn($small, $subjects);
        $this->assertSame([1, 1, 0, 0, 0, 0], array_column($found, 0));
        $this->assertSame($found, self::matchesIn(str_replace("\u{200B}", '\E\xE2\x80\x8B\Q', $small), $subjects));
        $this->assertSame([0, 0, 0, 0, 1, 0], array_column(self::matchesIn('/'.str_repeat('\Qa\xE2\x80\x8B\E', 3).'/', $subjects), 0));

        // Each of the three is reported with that escape.
        $this->assertSame(array_fill(0, 3, 'Write "\E\xE2\x80\x8B\Q" in its place.'), array_map(static fn (RuleViolation $issue): ?string => $issue->hint, self::findings($small, 'literal.invisible')));

        $count = 3000;
        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null])->parse('/'.str_repeat("\\Qa\u{200B}\\E", 4 * $count).'/');
        $linter = new PatternLinter(rules: ['literal.invisible' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $issues = [];
        $this->assertLinearTime(static function () use ($tree, $linter, &$issues): void {
            $issues = $linter->analyze($tree);
        }, $count, 'quotes of a zero-width space read by literal.invisible');
        $this->assertCount(4 * $count, $issues);
    }

    /**
     * The rule on end anchors reads the items after each one where they
     * stand in their sequence: 24,749 anchors between a letter and a
     * newline, as many as the default limit lets a pattern hold, took some
     * 4 s, four times as long as half as many, when each one copied the
     * rest of its sequence. The patterns here are half as long again.
     *
     * @param list<bool> $matchedAlone whether each anchor of three items, the
     *                                 others taken out, finds a match
     */
    #[Test]
    #[DataProvider('provideEndAnchorsBeforeItems')]
    public function test_the_rule_on_end_anchors_reads_a_long_sequence_in_linear_time(string $prefix, string $item, string $flags, int $count, int $issues, array $matchedAlone): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: in three
        // items, each anchor kept alone finds a match in the text they spell,
        // with a newline, a carriage return or a letter around it, or none.
        $small = $prefix.str_repeat($item, 3);
        $text = stripcslashes(str_replace('$', '', str_repeat($item, 3)));
        $subjects = [];
        foreach (['', 'x', "\n", "\r\n"] as $before) {
            foreach (['', "\n", "\r", "\r\n", 'x', "\n\n"] as $after) {
                $subjects[] = $before.$text.$after;
            }
        }
        $matched = [];
        for ($offset = strpos($small, '$'); false !== $offset; $offset = strpos($small, '$', $offset + 1)) {
            $alone = '/'.str_replace('$', '', substr($small, 0, $offset)).'$'.str_replace('$', '', substr($small, $offset + 1)).'/'.$flags;
            $matched[$offset] = \in_array(1, array_map(static fn (string $subject): int|false => preg_match($alone, $subject), $subjects), true);
        }
        $this->assertSame($matchedAlone, array_values($matched), $small);

        // The anchors reported in the three items are those that find none.
        $this->assertSame(array_keys($matched, false, true), array_map(static fn (RuleViolation $issue): ?int => $issue->offset, self::findings('/'.$small.'/'.$flags, 'anchor.impossible.end')));

        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null, 'max_pattern_length' => 200_000])->parse('/'.$prefix.str_repeat($item, 4 * $count).'/'.$flags);
        $linter = new PatternLinter(rules: ['anchor.impossible.end' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $found = [];
        $this->assertLinearTime(static function () use ($tree, $linter, &$found): void {
            $found = $linter->analyze($tree);
        }, $count, $prefix.$item.' under "'.$flags.'" read by anchor.impossible.end');
        $this->assertCount($issues, $found);
    }

    /**
     * The rule on possessive repeats looks for the item after a repeat past
     * the comments, and after a repeat only: 39,592 comments took some
     * 32 s, four times the 8 s of half as many, when the item after each
     * comment was looked for past all the comments left. The pattern is
     * twice as long as the default limit lets one be.
     */
    #[Test]
    public function test_the_rule_on_possessive_repeats_reads_a_long_sequence_of_comments_in_linear_time(): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: past three
        // comments, "a*+" leaves the letter after them nothing to match,
        // where the greedy repeat the hint offers gives one back.
        $small = '/a*+'.str_repeat('(?#c)', 3).'a/';
        $subjects = ['a', 'aa', 'aaaa', 'ba', 'xaay', ''];
        $this->assertSame([0, 0, 0, 0, 0, 0], array_map(static fn (string $subject): int|false => preg_match($small, $subject), $subjects));
        $this->assertSame([1, 1, 1, 1, 1, 0], array_map(static fn (string $subject): int|false => preg_match(str_replace('*+', '*', $small), $subject), $subjects));

        // The repeat is reported in the three, once.
        $this->assertSame([0], array_map(static fn (RuleViolation $issue): ?int => $issue->offset, self::findings($small, 'quantifier.possessiveImpossible')));

        $count = 9898;
        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null, 'max_pattern_length' => 200_000])->parse('/a*+'.str_repeat('(?#c)', 4 * $count).'a/');
        $linter = new PatternLinter(rules: ['quantifier.possessiveImpossible' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $found = [];
        $this->assertLinearTime(static function () use ($tree, $linter, &$found): void {
            $found = $linter->analyze($tree);
        }, $count, 'comments after a possessive repeat read by quantifier.possessiveImpossible');
        $this->assertCount(1, $found, 'The repeat is read against the letter past the comments.');
    }

    /**
     * The rule on a useless i reads the options in force at every node of
     * the pattern in one walk: 12,000 letters after "(?i)" took some 37 s
     * under i, four times the 9 s of half as many, when the options before
     * each letter were read again from the start of the pattern.
     */
    #[Test]
    #[DataProvider('provideLettersAfterAnOptionSettingI')]
    public function test_the_rule_on_a_useless_i_reads_a_long_pattern_of_letters_in_linear_time(string $prefix, string $item, int $count): void
    {
        // Oracle, PCRE2 10.39, 10.40, 10.42, 10.44 and 10.49: three letters
        // find the same matches with i and without it, each reading its case
        // from the option before it; written without the options, i tells
        // them apart.
        $small = '/'.$prefix.str_repeat($item, 3).'/';
        $subjects = ['aaa', 'AAA', 'aAa', 'Aaa', 'aaA', 'aab', 'xAAAx', 'aa', ''];
        $found = self::matchesIn($small, $subjects);
        $this->assertSame([1, 1, 1, 1, 1, 0, 1, 0, 0], array_column($found, 0), $small);
        $this->assertSame($found, self::matchesIn($small.'i', $subjects), $small);
        $this->assertNotSame(self::matchesIn('/aaa/', $subjects), self::matchesIn('/aaa/i', $subjects));

        // The i of the three is reported.
        $this->assertSame(['regex.lint.flag.useless.i'], array_map(static fn (RuleViolation $issue): string => $issue->id, self::findings($small.'i', 'flag.useless.i')));

        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null])->parse('/'.$prefix.str_repeat($item, 4 * $count).'/i');
        $linter = new PatternLinter(rules: ['flag.useless.i' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));

        $found = [];
        $this->assertLinearTime(static function () use ($tree, $linter, &$found): void {
            $found = $linter->analyze($tree);
        }, $count, $prefix.$item.' under i read by flag.useless.i');
        $this->assertCount(1, $found, 'Each letter reads its i from the option before it: the i of the pattern is useless.');
    }

    /**
     * @return iterable<string, array{prefix: string, item: string, count: int}>
     */
    public static function provideLettersAfterAnOptionSettingI(): iterable
    {
        yield 'letters after one option' => ['prefix' => '(?i)', 'item' => 'a', 'count' => 3000];
        yield 'each letter after its own option' => ['prefix' => '', 'item' => '(?i)a', 'count' => 1200];
        yield 'each letter in a group setting the option' => ['prefix' => '', 'item' => '(?i:a)', 'count' => 1200];
    }

    /**
     * @return iterable<string, array{prefix: string, item: string, flags: string, count: int, issues: int, matchedAlone: list<bool>}>
     */
    public static function provideEndAnchorsBeforeItems(): iterable
    {
        $count = 9000;

        // The last anchor stands before the newline that may end the subject.
        yield 'before a newline' => ['prefix' => '', 'item' => 'a$\n', 'flags' => '', 'count' => $count, 'issues' => 4 * $count - 1, 'matchedAlone' => [false, false, true]];
        // Under m each one stands before a line end.
        yield 'before a newline, under m' => ['prefix' => '', 'item' => 'a$\n', 'flags' => 'm', 'count' => $count, 'issues' => 0, 'matchedAlone' => [true, true, true]];
        yield 'before a letter, under m' => ['prefix' => '', 'item' => 'a$b\n', 'flags' => 'm', 'count' => $count, 'issues' => 4 * $count, 'matchedAlone' => [false, false, false]];
        // Where a newline may be two characters long, each anchor looked for
        // an "(*ACCEPT)" in all the items after it, and read them all over
        // the newline: 6,000 anchors took some 16 s, four times the 4 s of
        // half as many.
        yield 'before a line feed, under (*CRLF)' => ['prefix' => '(*CRLF)', 'item' => 'a$\n', 'flags' => '', 'count' => $count, 'issues' => 4 * $count, 'matchedAlone' => [false, false, false]];
        yield 'before a line feed, under (*ANYCRLF)' => ['prefix' => '(*ANYCRLF)', 'item' => 'a$\n', 'flags' => '', 'count' => $count, 'issues' => 4 * $count - 1, 'matchedAlone' => [false, false, true]];
    }

    /**
     * @return iterable<string, array{item: string, rule: string, count: int, rewritten: string, hint: string}>
     */
    public static function provideRewritesAfterEscapes(): iterable
    {
        yield 'classes of one letter' => ['item' => '\{[a]', 'rule' => 'charclass.single', 'count' => 9900, 'rewritten' => '\{a', 'hint' => 'Write "a" instead.'];
        yield 'counts of one' => ['item' => '\{a{1}', 'rule' => 'quantifier.useless', 'count' => 8000, 'rewritten' => '\{a', 'hint' => 'Remove the {1} quantifier; it does not change the match.'];
    }

    /**
     * @return iterable<string, array{item: string, rule: string, issues: int}>
     */
    public static function provideRulesOnNestedRepeats(): iterable
    {
        yield 'repeats of an item that may match nothing' => ['item' => 'x(?:a*)+', 'rule' => 'quantifier.emptyRepeat', 'issues' => 4 * 500];
        // The last loop ends the pattern: one iteration is enough there.
        yield 'nested quantifiers' => ['item' => 'x(?:a*)+', 'rule' => 'quantifier.nested', 'issues' => 4 * 500 - 1];
        yield 'rewrites after long literals' => ['item' => str_repeat('x', 32).'(?:a*)+', 'rule' => 'quantifier.emptyRepeat', 'issues' => 4 * 500];
    }

    /**
     * @return iterable<string, array{item: string, rule: string}>
     */
    public static function provideItemsAskingWhetherACallRunsARepeat(): iterable
    {
        yield 'zero repeats' => ['item' => 'xa{0}', 'rule' => 'quantifier.zero'];
        // Each zero repeat also asks whether a later alternative of a group
        // repeated no time moves where a match may start.
        yield 'zero repeats of alternatives' => ['item' => 'x(?:a|b){0}', 'rule' => 'quantifier.zero'];
        yield 'optional assertions' => ['item' => 'x(?=a)?', 'rule' => 'quantifier.assertion'];
        yield 'dots or newlines' => ['item' => 'x(?:.|\n)', 'rule' => 'alternation.dotNewline'];
        yield 'empty alternatives' => ['item' => 'x(?:a|)', 'rule' => 'alternation.empty'];
        yield 'two repeats of one character' => ['item' => 'xa*a+', 'rule' => 'quantifier.concatenation'];
    }

    /**
     * The findings of the rule alone on the pattern.
     *
     * @return list<RuleViolation>
     */
    private static function findings(string $pattern, string $rule): array
    {
        return (new PatternLinter(rules: [$rule => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false)))->analyze(Regex::create(['cache' => null])->parse($pattern));
    }

    /**
     * What preg_match_all() finds with the pattern in each subject: how many
     * matches, and each with its offset.
     *
     * @param list<string> $subjects
     *
     * @return list<array{int|false, array<array-key, mixed>}>
     */
    private static function matchesIn(string $pattern, array $subjects): array
    {
        $found = [];
        foreach ($subjects as $subject) {
            $matches = [];
            $found[] = [preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), $matches];
        }

        return $found;
    }
}
