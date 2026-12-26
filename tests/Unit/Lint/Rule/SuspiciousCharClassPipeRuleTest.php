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
 * A "|" in a class is the character itself. It reads as an "or" where it
 * stands between two letters or digits, or where the class writes it more
 * than once: a class that lists the pipe needs it once, beside the other
 * signs it lists.
 */
final class SuspiciousCharClassPipeRuleTest extends TestCase
{
    private const RULE = 'regex.lint.charclass.suspiciousPipe';

    #[Test]
    #[DataProvider('provideClassesReadAsAnAlternation')]
    public function test_a_pipe_written_as_an_or_is_reported(string $pattern, string $quote, int $offset): void
    {
        $this->assertSame(1, preg_match('/'.$quote.'/u', '|'), 'Oracle: the class matches the pipe itself.');

        $issues = self::issues($pattern);

        $this->assertCount(1, $issues, $pattern);
        $this->assertSame(
            \sprintf('Character class "%s" at offset %d contains "|" which is literal inside []. It looks like an alternation typo.', $quote, $offset),
            $issues[0]->message,
        );
        $this->assertSame($offset + \strlen($quote), $issues[0]->end);
    }

    /**
     * @return iterable<string, array{pattern: string, quote: string, offset: int}>
     */
    public static function provideClassesReadAsAnAlternation(): iterable
    {
        yield 'two letters' => ['pattern' => '/^[A-H\d]{4} [W|F]/m', 'quote' => '[W|F]', 'offset' => 12];
        yield 'two digits' => ['pattern' => '/^2 weeks, [1|2] day(s)?$/', 'quote' => '[1|2]', 'offset' => 10];
        yield 'two digits after a dot' => ['pattern' => '/^\d(\.[5|0])?$/', 'quote' => '[5|0]', 'offset' => 6];
        yield 'words' => ['pattern' => '#<[customProvider|bar]#i', 'quote' => '[customProvider|bar]', 'offset' => 1];
        yield 'file extensions, the first with its dot' => ['pattern' => '/a+[.jpg|png|gif|svg]?/', 'quote' => '[.jpg|png|gif|svg]', 'offset' => 2];
        yield 'file extensions, each with its dot' => ['pattern' => '/a+[.jpg|.png|.gif]?/', 'quote' => '[.jpg|.png|.gif]', 'offset' => 2];
        yield 'two ranges' => ['pattern' => '/^[a-z|0-9]+$/', 'quote' => '[a-z|0-9]', 'offset' => 1];
        yield 'two shorthands' => ['pattern' => '/@type\s([\w|\s]*)/', 'quote' => '[\w|\s]', 'offset' => 8];
        yield 'two POSIX classes' => ['pattern' => '/^[[:alpha:]|[:digit:]]+$/', 'quote' => '[[:alpha:]|[:digit:]]', 'offset' => 1];
        yield 'signs, each after a pipe' => ['pattern' => '/a[(_|\.|\-)]+/', 'quote' => '[(_|\.|\-)]', 'offset' => 1];
        yield 'after quoted text' => ['pattern' => '/^[\Q.-\EW|F]/', 'quote' => '[\Q.-\EW|F]', 'offset' => 1];
        yield 'after a backslash and a letter' => ['pattern' => '/^[\\\\QW|F]/', 'quote' => '[\\\\QW|F]', 'offset' => 1];
        yield 'letters past ASCII' => ['pattern' => '/caf[é|e]/u', 'quote' => '[é|e]', 'offset' => 3];
    }

    #[Test]
    public function test_a_negated_class_is_reported(): void
    {
        $this->assertSame(0, preg_match('/[^id|name]/', '|'), 'Oracle: the class refuses the pipe itself.');

        $this->assertCount(1, self::issues('/<input[^>]+[^id|name|type|value]=/'));
    }

    #[Test]
    #[DataProvider('provideClassesThatRepeatAMember')]
    public function test_a_class_read_as_an_or_is_reported_once(string $pattern, string $other): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, '|'), preg_match($pattern, 'g')], 'Oracle: the class matches the pipe and one letter.');

        $this->assertSame([self::RULE], self::ids($pattern));
        $this->assertContains($other, self::ids($pattern, [self::RULE => false]));
    }

    /**
     * @return iterable<string, array{pattern: string, other: string}>
     */
    public static function provideClassesThatRepeatAMember(): iterable
    {
        yield 'a letter written twice' => ['pattern' => '/[jpg|png|gif]/', 'other' => 'regex.lint.charclass.redundant'];
        yield 'a shorthand that holds the other' => ['pattern' => '/[\w|\d]/', 'other' => 'regex.lint.charclass.duplicateChars'];
    }

    #[Test]
    public function test_the_hint_says_how_to_write_a_pipe_that_is_meant(): void
    {
        $this->assertSame([1, 1], [preg_match('/^[W\|F]$/', '|'), preg_match('/^(error|failure)$/', 'error')]);

        $this->assertSame(
            'Write an alternation, as "(error|failure)", leave the "|" out to match one of the other characters, or write "\|" where the pipe is meant.',
            self::issues('/[W|F]/')[0]->hint,
        );
        $this->assertSame([], self::ids('/[W\|F]/'));
    }

    #[Test]
    #[DataProvider('provideClassesThatListThePipe')]
    public function test_a_pipe_listed_among_other_characters_is_not_reported(string $pattern): void
    {
        $this->assertSame(1, preg_match($pattern, '|'), 'Oracle: the class matches the pipe itself.');

        $this->assertSame([], self::issues($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideClassesThatListThePipe(): iterable
    {
        yield 'the pipe alone' => ['pattern' => '/[|]/'];
        yield 'first, among signs' => ['pattern' => '/[|,;]/'];
        yield 'last, after a range' => ['pattern' => '/[a-z|]/'];
        yield 'last, after letters' => ['pattern' => '/[abcd|]/'];
        yield 'between two signs' => ['pattern' => '/[<|>]/'];
        yield 'between a sign and white space' => ['pattern' => '/[,|\s]+/'];
        yield 'between a shorthand and a sign' => ['pattern' => '/[\w|?*+{},:)-]/'];
        yield 'between a sign and a range' => ['pattern' => '/[!#$%&\'*+.^_`|~0-9A-Za-z-]/'];
        yield 'between a sign and letters' => ['pattern' => '/[_|abc]/'];
        yield 'escaped between two letters' => ['pattern' => '/[W\|F]/'];
        yield 'quoted between two letters' => ['pattern' => '/[W\Q|\EF]/'];
        yield 'quoted with the letters around it' => ['pattern' => '/[\QW|F\E]/'];
        yield 'quoted up to the end' => ['pattern' => '/[W\Q|F\E\d]/'];
        yield 'written as its code between two letters' => ['pattern' => '/[W\x7CF]/'];
    }

    /**
     * @param array<string, bool> $rules
     *
     * @return list<string>
     */
    private static function ids(string $pattern, array $rules = []): array
    {
        return array_column((new PatternLinter(rules: $rules))->analyze(Regex::create(['cache' => null])->parse($pattern)), 'id');
    }

    /**
     * @return list<RuleViolation>
     */
    private static function issues(string $pattern): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $issue): bool => self::RULE === $issue->id,
        ));
    }
}
