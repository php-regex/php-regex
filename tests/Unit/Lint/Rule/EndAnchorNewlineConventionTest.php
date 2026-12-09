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
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under a newline convention other than LF, "$" matches before that
 * newline: a "$" followed by it is no impossible anchor.
 */
final class EndAnchorNewlineConventionTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideEndAnchorsBeforeTheirNewline')]
    public function test_an_end_anchor_before_the_convention_newline_is_not_reported(string $pattern, string $subject): void
    {
        $this->requiresPhpReading($pattern);

        // Oracle, PHP 8.4.26 / PCRE2 10.49: the pattern matches.
        $this->assertSame(1, preg_match($pattern, $subject));

        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));
        $ids = array_map(static fn ($issue): string => $issue->id, $issues);

        $this->assertNotContains('regex.lint.anchor.impossible.end', $ids, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideEndAnchorsBeforeTheirNewline(): iterable
    {
        yield 'carriage return' => ['pattern' => "/(*CR)a\$\r/", 'subject' => "a\r"];
        yield 'carriage return and line feed' => ['pattern' => "/(*CRLF)a\$\r\n/", 'subject' => "a\r\n"];
        yield 'any of the three' => ['pattern' => "/(*ANYCRLF)a\$\r/", 'subject' => "a\r"];
        yield 'carriage return under m' => ['pattern' => "/(*CR)a\$\r/m", 'subject' => "a\r"];
        yield 'carriage return after capital Z' => ['pattern' => "/(*CR)a\\Z\r/", 'subject' => "a\r"];
        yield 'NUL' => ['pattern' => "/(*NUL)a\$\x00/", 'subject' => "a\x00"];
        // The carriage return as each construct can spell it.
        yield 'carriage return as a hex escape' => ['pattern' => '/(*CR)a$\x0D/', 'subject' => "a\r"];
        yield 'carriage return in a class' => ['pattern' => '/(*CR)a$[\r]/', 'subject' => "a\r"];
        yield 'optional carriage return' => ['pattern' => '/(*CR)a$\r?/', 'subject' => "a\r"];
        yield 'carriage return repeated once' => ['pattern' => '/(*CR)a$\r{1}/', 'subject' => "a\r"];
        yield 'line feed by default' => ['pattern' => "/a\$\n/", 'subject' => "a\n"];
        yield 'line feed under (*ANYCRLF)' => ['pattern' => "/(*ANYCRLF)a\$\n/", 'subject' => "a\n"];
        yield 'line feed under (*ANY)' => ['pattern' => "/(*ANY)a\$\n/", 'subject' => "a\n"];
        yield 'carriage return and line feed under m' => ['pattern' => "/(*CRLF)a\$\r\n/m", 'subject' => "a\r\n"];
        yield 'carriage return in a group' => ['pattern' => '/(*CR)a$(?:\r)/', 'subject' => "a\r"];
        yield 'carriage return in an alternation' => ['pattern' => '/(*CR)a$(?:xy|\r)/', 'subject' => "a\r"];
        yield 'carriage return in a conditional' => ['pattern' => '/(*CR)(a)$(?(1)\r|x)/', 'subject' => "a\r"];
    }

    /**
     * Under "(*CR)" or "(*NUL)" a line feed is no newline: a "$" or "\\Z"
     * before one never holds.
     */
    #[Test]
    #[DataProvider('provideEndAnchorsBeforeAnotherCharacter')]
    public function test_an_end_anchor_before_a_line_feed_under_another_newline_is_reported(string $pattern): void
    {
        // Oracle, PHP 8.4.26 / PCRE2 10.49: the pattern never matches.
        foreach (["a\n", "a\r", "a\r\n", "a\n\n", "a\x00\n", "a\r\n\r"] as $subject) {
            $this->assertSame(0, preg_match($pattern, $subject), $pattern.' '.json_encode($subject));
        }

        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));
        $ids = array_map(static fn ($issue): string => $issue->id, $issues);

        $this->assertContains('regex.lint.anchor.impossible.end', $ids, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideEndAnchorsBeforeAnotherCharacter(): iterable
    {
        yield 'carriage return' => ['pattern' => "/(*CR)a\$\n/"];
        yield 'carriage return under m' => ['pattern' => "/(*CR)a\$\n/m"];
        yield 'carriage return before capital Z' => ['pattern' => "/(*CR)a\\Z\n/"];
        yield 'NUL' => ['pattern' => "/(*NUL)a\$\n/"];
        // Under (*CRLF) a newline starts with "\r", under (*ANYCRLF) with
        // "\r" or "\n".
        yield 'line feed under (*CRLF)' => ['pattern' => "/(*CRLF)a\$\n/"];
        yield 'line feed under (*CRLF) and m' => ['pattern' => "/(*CRLF)a\$\n/m"];
        yield 'letter after capital Z under (*CRLF)' => ['pattern' => '/(*CRLF)a\Zx/'];
        yield 'dot under (*CRLF)' => ['pattern' => '/(*CRLF)a$./'];
        yield 'letter under (*ANYCRLF)' => ['pattern' => '/(*ANYCRLF)a$y/'];
        yield 'letter after small z under (*CRLF)' => ['pattern' => '/(*CRLF)a\zx/'];
        yield 'carriage return and line feed under D and (*CRLF)' => ['pattern' => "/(*CRLF)a\$\r\n/D"];
    }

    /**
     * Where a newline may be two characters long, an "(*ACCEPT)" anywhere
     * after the anchor keeps the rule silent, read generously as it is:
     * one that stands before the anchor only is not read for it. It is
     * looked for once in the sequence, for all its anchors.
     *
     * @param list<int> $reported the offsets of the anchors reported
     */
    #[Test]
    #[DataProvider('provideAcceptsAroundAnEndAnchor')]
    public function test_an_accept_keeps_the_rule_silent_only_after_the_anchor(string $pattern, array $reported): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: no subject that reaches an anchor
        // matches, reported or not.
        foreach (["a\r\nx", 'ax', "a\nx", "a\r\n", "ba\r\nx", "a\r\nxb\r\ny", "a\r\nxyb\r\ny"] as $subject) {
            $this->assertSame(0, preg_match($pattern, $subject), $pattern.' '.json_encode($subject));
        }

        $issues = (new PatternLinter())->analyze(Regex::create(['cache' => null])->parse($pattern));
        $offsets = [];
        foreach ($issues as $issue) {
            if ('regex.lint.anchor.impossible.end' === $issue->id) {
                $offsets[] = $issue->offset;
            }
        }

        $this->assertSame($reported, $offsets, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, reported: list<int>}>
     */
    public static function provideAcceptsAroundAnEndAnchor(): iterable
    {
        yield 'an accept that ends the pattern' => ['pattern' => '/(*CRLF)a$x(*ACCEPT)/', 'reported' => []];
        yield 'an accept in a group that ends the pattern' => ['pattern' => '/(*ANYCRLF)a\Zx(?:y|(*ACCEPT))/', 'reported' => []];
        yield 'an accept before the anchor' => ['pattern' => '/(*CRLF)(?:c(*ACCEPT)|b)a$x/', 'reported' => [24]];
        yield 'an accept between two anchors' => ['pattern' => '/(*CRLF)a$x(*ACCEPT)b$y/', 'reported' => [20]];
        yield 'an accept between two anchors under (*ANYCRLF)' => ['pattern' => '/(*ANYCRLF)a$x(*ACCEPT)b$y/', 'reported' => [23]];
        yield 'an accept after each of two anchors' => ['pattern' => '/(*CRLF)a$x(?:y|(*ACCEPT))b$y(*ACCEPT)/', 'reported' => []];
        yield 'no accept' => ['pattern' => '/(*CRLF)a$xb$y/', 'reported' => [8, 11]];
    }
}
