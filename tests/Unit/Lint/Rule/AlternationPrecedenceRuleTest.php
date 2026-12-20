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
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An anchor binds tighter than "|": "/^a|b|c$/" is "^a" or "b" or "c$".
 * The rule speaks of intent, never claims the pattern is wrong: it fires
 * when the first or the last top-level branch is anchored and at least one
 * branch has no anchor on either side, or when the two branches are each
 * anchored on one side but are not the same piece; it stays silent on the
 * trim idiom "/^\s+|\s+$/", whose two branches are one piece anchored at
 * either end.
 */
final class AlternationPrecedenceRuleTest extends TestCase
{
    private const ID = 'regex.lint.anchor.alternationPrecedence';

    /**
     * Oracle, PHP 8.4.26 / PCRE2 10.49: the middle branch is unanchored.
     */
    #[Test]
    public function test_the_engine_binds_the_anchors_to_the_outer_branches_only(): void
    {
        preg_match('/^a|b|c$/', 'xbx', $matches);
        $this->assertSame(['b'], $matches);
        $this->assertSame(0, preg_match('/^(?:a|b|c)$/', 'xbx'));

        preg_match('/^a|b/', 'xb', $matches);
        $this->assertSame(['b'], $matches);
    }

    #[Test]
    #[DataProvider('provideAnchorsThatSkipABranch')]
    public function test_an_anchor_that_leaves_a_branch_unanchored_is_reported(string $pattern, string $grouped): void
    {
        $violation = $this->violation($pattern);

        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame(LintSeverity::Warning, $violation->severity);
        $this->assertNotNull($violation->hint);
        $this->assertStringContainsString($grouped, (string) $violation->hint, 'The tip shows the grouped form.');
    }

    /**
     * @return iterable<string, array{pattern: string, grouped: string}>
     */
    public static function provideAnchorsThatSkipABranch(): iterable
    {
        yield 'both ends, middle branch bare' => ['pattern' => '/^a|b|c$/', 'grouped' => '^(?:a|b|c)$'];
        yield 'start anchor only' => ['pattern' => '/^a|b/', 'grouped' => '^(?:a|b)'];
        yield 'end anchor only' => ['pattern' => '/a|b$/', 'grouped' => '(?:a|b)$'];
        yield 'subject start' => ['pattern' => '/\Aa|b/', 'grouped' => '\A(?:a|b)'];
        yield 'subject end' => ['pattern' => '/a|b\z/', 'grouped' => '(?:a|b)\z'];
        yield 'previous match end' => ['pattern' => '/\Ga|b/', 'grouped' => '\G(?:a|b)'];
        // An option setting carries into the branches after its own: the
        // tip keeps it.
        yield 'options before the start anchor' => ['pattern' => '/(?i)^a|b/', 'grouped' => '(?i)^(?:a|b)'];
        yield 'end anchor inside a group' => ['pattern' => '/^a|b|(?:c$)/', 'grouped' => '^(?:a|b|(?:c))$'];
        yield 'lookahead asserting the end' => ['pattern' => '/^a|b|c(?=$)/', 'grouped' => '^(?:a|b|c)$'];
        yield 'start anchor inside a capturing group' => ['pattern' => '/(^a)|b/', 'grouped' => '^(?:(a)|b)'];
        // The comment-only branch matches the empty string anywhere, as in
        // the pattern: the tip keeps it, empty.
        yield 'comment-only branch kept empty' => ['pattern' => '/^a|(?#c)|b/', 'grouped' => '^(?:a||b)'];
        // SonarPHP reports this one too: the middle branch has no anchor.
        yield 'outer branches anchored, middle one bare' => ['pattern' => '/^[_ ]|[\\r\\n\\t]|[_ ]$/', 'grouped' => '^(?:[_ ]|[\\r\\n\\t]|[_ ])$'];
    }

    /**
     * The tip is a pattern: read under the flags of the one linted, it
     * compiles, and every branch it groups is anchored.
     */
    #[Test]
    #[DataProvider('provideTipsUnderTheirFlags')]
    public function test_the_tip_compiles_under_the_pattern_flags(string $pattern, string $flags, string $grouped, string $subject): void
    {
        $violation = $this->violation('/'.$pattern.'/'.$flags);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame(\sprintf('If the anchors are meant for every alternative, group them: "%s".', $grouped), $violation->hint);

        // Oracle, PHP 8.4.26 / PCRE2 10.49: the linted pattern matches the
        // bare branch inside the subject, the tip does not.
        $this->assertSame(1, preg_match('/'.$pattern.'/'.$flags, $subject));
        $this->assertSame(0, preg_match('/'.$grouped.'/'.$flags, $subject), preg_last_error_msg());
    }

    /**
     * An anchor the tip would move out of the reach of an option setting m
     * would hold elsewhere: the finding stands, without a tip.
     */
    #[Test]
    #[DataProvider('provideAnchorsUnderAnOptionOfTheirBranch')]
    public function test_the_tip_is_left_out_where_the_moved_anchor_would_lose_its_options(string $pattern, string $moved, string $subject): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the linted pattern matches the
        // subject, the tip that moves the anchor out of its option does not.
        $this->assertSame(1, preg_match('/'.$pattern.'/', $subject));
        $this->assertSame(0, preg_match('/'.$moved.'/', $subject));

        $violation = $this->violation('/'.$pattern.'/');
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertNull($violation->hint, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, moved: string, subject: string}>
     */
    public static function provideAnchorsUnderAnOptionOfTheirBranch(): iterable
    {
        yield 'start anchor in a group setting m' => ['pattern' => '(?m:^a)|b$', 'moved' => '^(?:(?m:a)|b)$', 'subject' => "x\na"];
        yield 'end anchor after an option setting m' => ['pattern' => '^a|(?m)b$', 'moved' => '^(?:a|(?m)b)$', 'subject' => "b\nx"];
        yield 'end anchor after an option an earlier branch sets' => ['pattern' => '^a(?m)|b$', 'moved' => '^(?:a(?m)|b)$', 'subject' => "b\nx"];
        yield 'start anchor after an option set in its group' => ['pattern' => '(?:(?m)^a)|b', 'moved' => '^(?:(?:(?m)a)|b)', 'subject' => "x\na"];
    }

    /**
     * @return iterable<string, array{pattern: string, flags: string, grouped: string, subject: string}>
     */
    public static function provideTipsUnderTheirFlags(): iterable
    {
        yield 'option setting m before the start anchor, kept outside' => ['pattern' => '(?m)^a|b$', 'flags' => '', 'grouped' => '(?m)^(?:a|b)$', 'subject' => 'xb'];
        // The comment would swallow the closing parenthesis.
        yield 'extended-mode comment ending the last branch' => ['pattern' => '^a|b # c', 'flags' => 'x', 'grouped' => '^(?:a|b)', 'subject' => 'xb'];
        yield 'extended-mode comment ending a middle branch' => ['pattern' => "^a|b # c\n|c # d", 'flags' => 'x', 'grouped' => '^(?:a|b|c)', 'subject' => 'xb'];
        yield 'extended-mode comment before the end anchor' => ['pattern' => "a|b # c\n\$", 'flags' => 'x', 'grouped' => '(?:a|b)$', 'subject' => 'ax'];
        yield 'options before the start anchor' => ['pattern' => '(?i)^a|b', 'flags' => '', 'grouped' => '(?i)^(?:a|b)', 'subject' => 'xB'];
        yield 'comment opening a middle branch' => ['pattern' => '^a|(?#c)b|c', 'flags' => '', 'grouped' => '^(?:a|b|c)', 'subject' => 'xb'];
        yield 'end anchor inside a non-capturing group' => ['pattern' => '^a|b|(?:c$)', 'flags' => '', 'grouped' => '^(?:a|b|(?:c))$', 'subject' => 'xbx'];
        // A group that holds the anchor alone goes with it; a capturing group
        // stays, as its number does, and so does a group setting m.
        yield 'start anchor alone in nested groups' => ['pattern' => '(?:(?:^))a|b', 'flags' => '', 'grouped' => '^(?:a|b)', 'subject' => 'xb'];
        yield 'start anchor alone in an atomic group' => ['pattern' => '(?>^)a|b', 'flags' => '', 'grouped' => '^(?:a|b)', 'subject' => 'xb'];
        yield 'start anchor beside a comment in a group' => ['pattern' => '(?:(?#c)^)a|b', 'flags' => '', 'grouped' => '^(?:a|b)', 'subject' => 'xb'];
        yield 'start anchor alone in a group setting i' => ['pattern' => '(?i:^)a|b', 'flags' => '', 'grouped' => '^(?:a|b)', 'subject' => 'xb'];
        yield 'end anchor alone in a group' => ['pattern' => 'a|b(?:$)', 'flags' => '', 'grouped' => '(?:a|b)$', 'subject' => 'ax'];
        yield 'lookahead asserting the end alone in a group' => ['pattern' => 'a|b(?:(?=$))', 'flags' => '', 'grouped' => '(?:a|b)$', 'subject' => 'ax'];
        yield 'start anchor alone in a capturing group' => ['pattern' => '(^)a|b', 'flags' => '', 'grouped' => '^(?:()a|b)', 'subject' => 'xb'];
        yield 'start anchor alone in a group setting m' => ['pattern' => '(?m:^)a|b', 'flags' => '', 'grouped' => '(?m:^)(?:a|b)', 'subject' => 'xb'];
        yield 'start anchor alone in a group resetting the options' => ['pattern' => '(?^:^)a|b', 'flags' => 'm', 'grouped' => '(?^:^)(?:a|b)', 'subject' => "x\nb"];
    }

    /**
     * Text quoted with \Q...\E is quoted in the message and the tip as
     * well: without the quotes, "b)" does not compile, "b$" ends with an
     * anchor, and under /x "b#" opens a comment and " b" loses its space.
     *
     * @param list<string> $others
     */
    #[Test]
    #[DataProvider('provideQuotedAlternatives')]
    public function test_quoted_text_stays_quoted_in_the_message_and_the_tip(string $pattern, string $bare, string $grouped, string $anchored, string $inside, array $others): void
    {
        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame(\sprintf('An anchor holds for its own alternative only: "%s" matches anywhere in the subject.', $bare), $violation->message);
        $this->assertSame(\sprintf('If the anchors are meant for every alternative, group them: "%s".', $grouped), $violation->hint);

        // Oracle, PHP 8.4.26 / PCRE2 10.49: the tip compiles under the
        // flags of the pattern, matches the quoted text where the anchor
        // holds, not the bare branch inside the subject, and matches no
        // subject the pattern does not.
        $tip = '/'.$grouped.'/'.substr($pattern, (int) strrpos($pattern, '/') + 1);
        $this->assertNotFalse(@preg_match($tip, ''), $tip);
        $this->assertSame(1, preg_match($pattern, $anchored));
        $this->assertSame(1, preg_match($tip, $anchored), $anchored);
        $this->assertSame(1, preg_match($pattern, $inside));
        $this->assertSame(0, preg_match($tip, $inside), $inside);
        foreach ($others as $subject) {
            $this->assertSame(0, preg_match($pattern, $subject), $subject);
            $this->assertSame(0, preg_match($tip, $subject), $subject);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, bare: string, grouped: string, anchored: string, inside: string, others: list<string>}>
     */
    public static function provideQuotedAlternatives(): iterable
    {
        yield 'quoted parenthesis in the bare branch' => ['pattern' => '/^a|\Qb)\E/', 'bare' => '\Qb)\E', 'grouped' => '^(?:a|\Qb)\E)', 'anchored' => 'b)', 'inside' => 'xb)', 'others' => ['b', 'xb']];
        yield 'quoted parenthesis after the start anchor' => ['pattern' => '/^\Qa)\E|b/', 'bare' => 'b', 'grouped' => '^(?:\Qa)\E|b)', 'anchored' => 'a)', 'inside' => 'xb', 'others' => ['a', 'xa)']];
        yield 'quoted opening parenthesis after the start anchor' => ['pattern' => '/^\Qa(\E|b/', 'bare' => 'b', 'grouped' => '^(?:\Qa(\E|b)', 'anchored' => 'a(', 'inside' => 'xb', 'others' => ['a', 'xa(']];
        yield 'quoted dollar ending the bare branch' => ['pattern' => '/^a|b\Q$\E/', 'bare' => 'b\Q$\E', 'grouped' => '^(?:a|b\Q$\E)', 'anchored' => 'b$', 'inside' => 'xb$', 'others' => ['b', 'xb']];
        yield 'quoted dollar in the bare branch' => ['pattern' => '/^a|\Qb$\E/', 'bare' => '\Qb$\E', 'grouped' => '^(?:a|\Qb$\E)', 'anchored' => 'b$', 'inside' => 'xb$', 'others' => ['b', 'xb']];
        yield 'quoted hash under extended mode' => ['pattern' => '/^a|\Qb#\E/x', 'bare' => '\Qb#\E', 'grouped' => '^(?:a|\Qb#\E)', 'anchored' => 'b#', 'inside' => 'xb#', 'others' => ['b', 'xb']];
        yield 'quoted space under extended mode' => ['pattern' => '/^a|\Q b\E/x', 'bare' => '\Q b\E', 'grouped' => '^(?:a|\Q b\E)', 'anchored' => ' b', 'inside' => 'x b', 'others' => ['b', 'xb']];
        yield 'quoted bar after the start anchor' => ['pattern' => '/^\Qa|\E|b/', 'bare' => 'b', 'grouped' => '^(?:\Qa|\E|b)', 'anchored' => 'a|', 'inside' => 'xb', 'others' => ['a', 'xa|']];
        yield 'quoted bar before the end anchor' => ['pattern' => '/a|\Qb|\E|c$/', 'bare' => 'a', 'grouped' => '(?:a|\Qb|\E|c)$', 'anchored' => 'b|', 'inside' => 'b|x', 'others' => ['b', 'c|x']];
        // A quote left open runs to the end of the pattern: the tip closes
        // it before the group does.
        yield 'quote left open to the end' => ['pattern' => '/^a|\Qb)/', 'bare' => '\Qb)\E', 'grouped' => '^(?:a|\Qb)\E)', 'anchored' => 'b)', 'inside' => 'xb)', 'others' => ['b', 'xb']];
        // "\Q" in an extended-mode comment opens no quote.
        yield 'quote opener inside an extended-mode comment' => ['pattern' => "/^a|b # \\Q\n|c/x", 'bare' => 'b', 'grouped' => '^(?:a|b|c)', 'anchored' => 'c', 'inside' => 'xb', 'others' => ['x', 'Q']];
    }

    /**
     * A verb that ends the match attempt when backtracked into, or that
     * accepts at once, before the start anchor stops the engine before it
     * tries the bare branch: "b" does not match anywhere, and the grouped
     * form would be another pattern.
     */
    #[Test]
    #[DataProvider('provideVerbsBeforeTheStartAnchor')]
    public function test_a_verb_cutting_the_match_before_the_start_anchor_silences_the_rule(string $pattern): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: no match is the bare branch.
        foreach (['b', 'xb', 'ba'] as $subject) {
            $this->assertNotFalse(preg_match($pattern, $subject, $matches), $pattern);
            $this->assertNotSame('b', $matches[0] ?? null, $pattern.' on '.$subject);
        }

        $this->assertNull($this->violation($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideVerbsBeforeTheStartAnchor(): iterable
    {
        yield 'commit' => ['pattern' => '/(*COMMIT)^a|b/'];
        yield 'prune' => ['pattern' => '/(*PRUNE)^a|b/'];
        yield 'skip' => ['pattern' => '/(*SKIP)^a|b/'];
        yield 'accept' => ['pattern' => '/(*ACCEPT)^a|b/'];
        yield 'named commit' => ['pattern' => '/(*COMMIT:n)^a|b/'];
        yield 'named prune' => ['pattern' => '/(*PRUNE:n)^a|b/'];
        yield 'named accept' => ['pattern' => '/(*ACCEPT:n)^a|b/'];
        yield 'commit after options' => ['pattern' => '/(?i)(*COMMIT)^a|b/'];
        yield 'commit after a mark' => ['pattern' => '/(*MARK:m)(*COMMIT)^a|b/'];
        yield 'commit inside the group holding the anchor' => ['pattern' => '/(?:(*COMMIT)^a)|b/'];
        yield 'prune inside an atomic group holding the anchor' => ['pattern' => '/(?>(*PRUNE)^a)|b/'];
        yield 'skip to the name of a mark' => ['pattern' => '/(*MARK:n)(*SKIP:n)^a|b/'];
        yield 'skip to the name of a short mark' => ['pattern' => '/(*:n)(*SKIP:n)^a|b/'];
        yield 'skip to an empty name' => ['pattern' => '/(*SKIP:)^a|b/'];
    }

    /**
     * A verb that cuts the match or fails, anywhere in the alternation,
     * leaves the rule silent: past the anchor it can still stop the bare
     * branch ("^(*COMMIT)a|b" never matches "b"), and a failing verb before
     * the anchor would carry into the grouped form, which then matches
     * nothing ("(*F)^a|b" matches "b" anywhere, "(*F)^(?:a|b)" nothing).
     */
    #[Test]
    #[DataProvider('provideCuttingVerbsAnywhere')]
    public function test_a_verb_cutting_or_failing_anywhere_silences_the_rule(string $pattern, string $subject, int $matches): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49.
        $this->assertSame($matches, preg_match($pattern, $subject), $pattern);
        $this->assertNull($this->violation($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, matches: int}>
     */
    public static function provideCuttingVerbsAnywhere(): iterable
    {
        yield 'commit after the start anchor' => ['pattern' => '/^(*COMMIT)a|b/', 'subject' => 'xb', 'matches' => 0];
        yield 'commit later in the anchored branch' => ['pattern' => '/^x(*COMMIT)a|b/', 'subject' => 'xb', 'matches' => 0];
        yield 'commit in the bare branch' => ['pattern' => '/^a|(*COMMIT)b/', 'subject' => 'xb', 'matches' => 0];
        yield 'commit before an end anchor' => ['pattern' => '/a|(*COMMIT)b$/', 'subject' => 'xa', 'matches' => 0];
        yield 'fail before the start anchor' => ['pattern' => '/(*F)^a|b/', 'subject' => 'xb', 'matches' => 1];
        yield 'long fail before the start anchor' => ['pattern' => '/(*FAIL)^a|b/', 'subject' => 'xb', 'matches' => 1];
    }

    /**
     * A mark, or (*THEN), which only moves on to the next alternative,
     * leaves the bare branch matching anywhere.
     */
    #[Test]
    #[DataProvider('provideVerbsLeavingTheBareBranchFree')]
    public function test_a_verb_that_does_not_cut_the_match_leaves_the_rule_on(string $pattern, string $grouped): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the bare branch matches inside the subject.
        $this->assertSame(1, preg_match($pattern, 'xb', $matches));
        $this->assertSame('b', $matches[0]);

        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame(\sprintf('If the anchors are meant for every alternative, group them: "%s".', $grouped), $violation->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, grouped: string}>
     */
    public static function provideVerbsLeavingTheBareBranchFree(): iterable
    {
        yield 'mark' => ['pattern' => '/(*MARK:m)^a|b/', 'grouped' => '(*MARK:m)^(?:a|b)'];
        yield 'short mark' => ['pattern' => '/(*:m)^a|b/', 'grouped' => '(*:m)^(?:a|b)'];
        yield 'then' => ['pattern' => '/(*THEN)^a|b/', 'grouped' => '(*THEN)^(?:a|b)'];
        // The engine ignores a (*SKIP:n) when no (*MARK:n) is set before it.
        yield 'skip to a name no mark sets' => ['pattern' => '/(*SKIP:n)^a|b/', 'grouped' => '(*SKIP:n)^(?:a|b)'];
        yield 'skip to a name no mark sets, in the bare branch' => ['pattern' => '/^a|(*SKIP:n)b/', 'grouped' => '^(?:a|(*SKIP:n)b)'];
        yield 'skip to a name only a then sets' => ['pattern' => '/(*THEN:n)(*SKIP:n)^a|b/', 'grouped' => '(*THEN:n)(*SKIP:n)^(?:a|b)'];
    }

    /**
     * A branch made only of verbs or comments is no bare alternative:
     * "(*FAIL)" never matches, and an empty branch is
     * alternation.empty's: one defect, one issue.
     */
    #[Test]
    #[DataProvider('provideBranchesThatAreNotBare')]
    public function test_a_branch_of_verbs_or_comments_only_is_not_bare(string $pattern, ?string $otherRule): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertNull($this->violation($pattern));

        if (null !== $otherRule) {
            $this->assertContains($otherRule, array_map(static fn (RuleViolation $violation): string => $violation->id, $this->lint($pattern)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, otherRule: ?string}>
     */
    public static function provideBranchesThatAreNotBare(): iterable
    {
        yield 'failing verb' => ['pattern' => '/^a|(*FAIL)/', 'otherRule' => null];
        yield 'empty branch' => ['pattern' => '/^a|/', 'otherRule' => 'regex.lint.alternation.empty'];
        yield 'comment-only branch' => ['pattern' => '/^a|(?#c)/', 'otherRule' => 'regex.lint.alternation.empty'];
    }

    /**
     * A branch that never matches is passed over: the bare branch named is
     * the one after it.
     */
    #[Test]
    public function test_the_bare_branch_named_is_past_a_failing_one(): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49.
        $this->assertSame(1, preg_match('/^a|(*F)|b/', 'xb', $matches));
        $this->assertSame(['b'], $matches);

        $violation = $this->violation('/^a|(*F)|b/');
        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame('An anchor holds for its own alternative only: "b" matches anywhere in the subject.', $violation->message);
    }

    /**
     * A comment between the anchor and the edge of its branch does not
     * hide the anchor: the branches bind the same way, and the tip groups
     * them past the comment.
     */
    #[Test]
    #[DataProvider('provideAnchorsBesideAComment')]
    public function test_an_anchor_beside_a_comment_is_still_read(string $pattern, string $subject, string $bareMatch, string $grouped): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the bare branch matches inside the subject.
        $this->assertSame(1, preg_match($pattern, $subject, $matches), $pattern);
        $this->assertSame([$bareMatch], $matches);

        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame(\sprintf('An anchor holds for its own alternative only: "%s" matches anywhere in the subject.', $bareMatch), $violation->message);
        $this->assertSame(\sprintf('If the anchors are meant for every alternative, group them: "%s".', $grouped), $violation->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, bareMatch: string, grouped: string}>
     */
    public static function provideAnchorsBesideAComment(): iterable
    {
        yield 'comment before a start anchor' => ['pattern' => '/(?#c)^a|b/', 'subject' => 'xbx', 'bareMatch' => 'b', 'grouped' => '^(?:a|b)'];
        yield 'comment after an end anchor' => ['pattern' => '/a|b$(?#c)/', 'subject' => 'xax', 'bareMatch' => 'a', 'grouped' => '(?:a|b)$'];
        yield 'extended-mode comment after an end anchor' => ['pattern' => '/a|b$ # c/x', 'subject' => 'xax', 'bareMatch' => 'a', 'grouped' => '(?:a|b)$'];
    }

    /**
     * The first and last branches anchored, the middle one bare: reported;
     * the tip's exact form is left to the rule.
     */
    #[Test]
    public function test_an_anchor_on_an_inner_side_silences_the_rule_as_sonar_does(): void
    {
        // Oracle: "b" matches anywhere, "^c" only at the start. An anchor
        // written on a branch other than the outer edges shows the anchors
        // are placed branch by branch: SonarPHP stays silent, and so does
        // the rule.
        $this->assertSame(1, preg_match('/^a|b|^c/', 'xb'));
        $this->assertSame(0, preg_match('/^a|b|^c/', 'xc'));

        $this->assertNull($this->violation('/^a|b|^c/'));
    }

    #[Test]
    #[DataProvider('provideAlternationsAnchoredOnPurpose')]
    public function test_an_alternation_every_branch_of_which_is_anchored_or_none_is_not_reported(string $pattern): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideAlternationsAnchoredOnPurpose(): iterable
    {
        yield 'trim idiom' => ['pattern' => '/^\s+|\s+$/'];
        yield 'trim idiom, any length' => ['pattern' => '/^\s*|\s*$/'];
        yield 'trim idiom on the subject edges' => ['pattern' => '/\A\s+|\s+\z/'];
        yield 'trim idiom under u' => ['pattern' => '/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u'];
        yield 'trim idiom on slashes' => ['pattern' => '#^/+|/+$#'];
        yield 'trim idiom laid out under x' => ['pattern' => "/^ \\s+ # lead\n| \\s+ $ # trail\n/x"];
        yield 'trim idiom with comments beside the anchors' => ['pattern' => '/^(?#lead)\s+|\s+(?#trail)$/'];
        yield 'one piece at either end' => ['pattern' => '/^a|a$/'];
        yield 'every branch starts anchored' => ['pattern' => '/^a|^b/'];
        yield 'every branch anchored on both sides' => ['pattern' => '/^a$|^b$/'];
        yield 'grouped already' => ['pattern' => '/^(?:a|b)$/'];
        yield 'no anchor at all' => ['pattern' => '/a|b/'];
        yield 'no alternation' => ['pattern' => '/^ab$/'];
        // An alternative that is nothing but the anchor means "or the end"
        // (or "or the start"): the anchor is the alternative, not a slip.
        yield 'last alternative only an end anchor' => ['pattern' => '/(\s+2>&1)*(\s*\|)|$/'];
        yield 'first alternative only a start anchor' => ['pattern' => '/^|,/'];
        yield 'previous match end and an end anchor' => ['pattern' => '/\Ga|a$/'];
        // Groups that change nothing about where the branch matches, and a
        // lookaround that only asserts the anchor, leave it in force: the
        // piece is the same without its anchor.
        yield 'anchors inside non-capturing groups' => ['pattern' => '/(?:^a)|(?:a$)/'];
        yield 'anchors inside capturing groups' => ['pattern' => '/(^\s+)|(\s+$)/'];
        yield 'anchors inside atomic groups' => ['pattern' => '/(?>^a)|(?>a$)/'];
        yield 'anchors inside one-branch reset groups' => ['pattern' => '/(?|^a)|(?|a$)/'];
        yield 'lookahead asserting the end' => ['pattern' => '/^a|a(?=$)/'];
        yield 'lookbehind asserting the start' => ['pattern' => '/(?<=^)a|a$/'];
        yield 'options before the start anchor of every branch' => ['pattern' => '/(?i)^a|^b/'];
        yield 'options before the start anchor of the trim idiom' => ['pattern' => '/(?i)^\s+|\s+$/'];
        // An anchor on an inner side, as SonarPHP reads it: the anchors are
        // placed branch by branch ("trim, and replace anywhere").
        yield 'middle branch anchored at the end' => ['pattern' => '#^ +| +$|,#'];
        yield 'middle branch anchored on both sides' => ['pattern' => '/^[$]|^\\d+$|[^0-9a-zA-Z$_]/'];
        yield 'first branch anchored at both ends' => ['pattern' => '/^a$|b/'];
        yield 'last branch anchored at both ends' => ['pattern' => '/a|^b$/'];
        // Under A every branch starts at the start of the subject:
        // preg_match('/__|this$/A', 'x__') is 0.
        yield 'start anchored by the A modifier' => ['pattern' => '/__|this$/A'];
        yield 'start anchored by the A modifier, several branches' => ['pattern' => '/ʟ_|__|GLOBALS$|this$/A'];
    }

    /**
     * Two branches each anchored on one side, as "^a|b$", bind as two
     * patterns: one matches at the start whatever follows it, the other at
     * the end whatever precedes it. Unless they are the same piece, as in
     * the trim idiom, the rule reports them.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideBranchesAnchoredOnOneSideEach')]
    public function test_two_branches_anchored_on_one_side_each_are_reported_unless_one_piece(string $pattern, string $first, string $last, string $grouped, array $subjects): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: each subject matches the pattern,
        // through one anchor only, and not the grouped form.
        foreach ($subjects as $subject) {
            $this->assertSame(1, preg_match($pattern, $subject), $pattern.' on '.$subject);
            $this->assertSame(0, preg_match('/'.$grouped.'/', $subject), $grouped.' on '.$subject);
        }

        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertSame(LintSeverity::Warning, $violation->severity);
        $this->assertSame(\sprintf('An anchor holds for its own alternative only: "%s" matches whatever follows it, and "%s" whatever precedes it.', $first, $last), $violation->message);
        $this->assertSame(\sprintf('If the anchors are meant for every alternative, group them: "%s".', $grouped), $violation->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, first: string, last: string, grouped: string, subjects: list<string>}>
     */
    public static function provideBranchesAnchoredOnOneSideEach(): iterable
    {
        // A status code or a range of them, as "1XX": "123abc" and
        // "abc123XX" match.
        yield 'status code or range' => [
            'pattern' => '/^([12345]{1}\d{2})|([12345]{1}XX)$/',
            'first' => '^([12345]{1}\d{2})',
            'last' => '([12345]{1}XX)$',
            'grouped' => '^(?:([12345]{1}\d{2})|([12345]{1}XX))$',
            'subjects' => ['123abc', 'abc123XX'],
        ];
        yield 'one anchor per branch, first and last' => ['pattern' => '/^a|b$/', 'first' => '^a', 'last' => 'b$', 'grouped' => '^(?:a|b)$', 'subjects' => ['ax', 'xb']];
        yield 'previous match end and an end anchor' => ['pattern' => '/\Ga|b$/', 'first' => '\Ga', 'last' => 'b$', 'grouped' => '\G(?:a|b)$', 'subjects' => ['ax', 'xb']];
        yield 'subject edges' => ['pattern' => '/\As+|t+\z/', 'first' => '\As+', 'last' => 't+\z', 'grouped' => '\A(?:s+|t+)\z', 'subjects' => ['sx', 'xt']];
        // A piece read another way at each end is another piece.
        yield 'trim at one end, any length at the other' => ['pattern' => '/^\s+|\s*$/', 'first' => '^\s+', 'last' => '\s*$', 'grouped' => '^(?:\s+|\s*)$', 'subjects' => [' x', 'x']];
        // Groups that change nothing about where the branch matches, and a
        // lookaround that only asserts the anchor, leave it in force: the
        // branches are anchored, not bare.
        yield 'end anchor inside a non-capturing group' => ['pattern' => '/^a|(?:b$)/', 'first' => '^a', 'last' => '(?:b$)', 'grouped' => '^(?:a|(?:b))$', 'subjects' => ['ax', 'xb']];
        yield 'end anchor inside a capturing group' => ['pattern' => '/^a|(b$)/', 'first' => '^a', 'last' => '(b$)', 'grouped' => '^(?:a|(b))$', 'subjects' => ['ax', 'xb']];
        yield 'end anchor inside an atomic group' => ['pattern' => '/^a|(?>b$)/', 'first' => '^a', 'last' => '(?>b$)', 'grouped' => '^(?:a|(?>b))$', 'subjects' => ['ax', 'xb']];
        yield 'end anchor inside a one-branch reset group' => ['pattern' => '/^a|(?|b$)/', 'first' => '^a', 'last' => '(?|b$)', 'grouped' => '^(?:a|(?|b))$', 'subjects' => ['ax', 'xb']];
        yield 'start anchor inside a group' => ['pattern' => '/(?:^a)|b$/', 'first' => '(?:^a)', 'last' => 'b$', 'grouped' => '^(?:(?:a)|b)$', 'subjects' => ['ax', 'xb']];
        yield 'lookahead asserting the end' => ['pattern' => '/^a|b(?=$)/', 'first' => '^a', 'last' => 'b(?=$)', 'grouped' => '^(?:a|b)$', 'subjects' => ['ax', 'xb']];
        yield 'lookbehind asserting the start' => ['pattern' => '/(?<=^)a|b$/', 'first' => '(?<=^)a', 'last' => 'b$', 'grouped' => '^(?:a|b)$', 'subjects' => ['ax', 'xb']];
        // A branch of verbs and comments only, between them, is passed over.
        yield 'verb-only branch between them' => ['pattern' => '/^a|(*F)|b$/', 'first' => '^a', 'last' => 'b$', 'grouped' => '^(?:a|(*F)|b)$', 'subjects' => ['ax', 'xb']];
    }

    /**
     * A group that may match in more than one way, or a negative
     * lookaround, does not anchor its branch.
     */
    #[Test]
    #[DataProvider('provideGroupsThatDoNotAnchor')]
    public function test_a_group_that_does_not_anchor_leaves_the_branch_bare(string $pattern, string $subject): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the last branch matches inside the subject.
        $this->assertSame(1, preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), $pattern);
        $this->assertGreaterThan(0, $matches[0][1]);

        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideGroupsThatDoNotAnchor(): iterable
    {
        yield 'two-branch reset group' => ['pattern' => '/^a|(?|b$|c)/', 'subject' => 'xcx'];
        yield 'negative lookahead' => ['pattern' => '/^a|b(?!$)/', 'subject' => 'xbx'];
        yield 'lookahead reading more than the anchor' => ['pattern' => '/^a|b(?=x$)/', 'subject' => 'xbx'];
        yield 'group with an alternation' => ['pattern' => '/^a|(?:b$|c)/', 'subject' => 'xcx'];
    }

    /**
     * A call that replaces or splits strips, or cuts at, either end: the
     * two pieces are meant. A call that matches, or one of unknown use,
     * reads them as a slip.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideBranchesAnchoredOnOneSideEach')]
    public function test_two_branches_anchored_on_one_side_each_are_left_alone_in_a_replacement_or_a_split(string $pattern, string $first, string $last, string $grouped, array $subjects): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: a replacement finds a piece to
        // take out in each subject, through one anchor only; a split cuts
        // it there.
        foreach ($subjects as $subject) {
            preg_replace_callback($pattern, static fn (): string => '', $subject, -1, $count);
            $this->assertGreaterThanOrEqual(1, $count, $pattern.' on '.$subject);
            $this->assertGreaterThan(1, \count(preg_split($pattern, $subject) ?: []), $pattern.' on '.$subject);
        }

        $this->assertNotInstanceOf(RuleViolation::class, $this->violation($pattern, PatternUse::Replace), $pattern);
        $this->assertNotInstanceOf(RuleViolation::class, $this->violation($pattern, PatternUse::Split), $pattern);
        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, PatternUse::Match), $pattern);
        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, PatternUse::Unknown), $pattern);
    }

    /**
     * An alternative anchored on neither side matches anywhere: reported
     * whatever the call does with the pattern.
     */
    #[Test]
    public function test_a_bare_branch_is_reported_whatever_the_use(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: "c" is taken out inside the subject.
        $this->assertSame('xx', preg_replace('/^a|c|b$/', '', 'xcx'));

        foreach (PatternUse::cases() as $use) {
            $violation = $this->violation('/^a|c|b$/', $use);
            $this->assertInstanceOf(RuleViolation::class, $violation, $use->name);
            $this->assertSame('An anchor holds for its own alternative only: "c" matches anywhere in the subject.', $violation->message);
        }
    }

    /**
     * @return array<RuleViolation>
     */
    private function lint(string $pattern, PatternUse $use = PatternUse::Unknown): array
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create()->parse($pattern), $use);

        return $issues;
    }

    private function violation(string $pattern, PatternUse $use = PatternUse::Unknown): ?RuleViolation
    {
        foreach ($this->lint($pattern, $use) as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
