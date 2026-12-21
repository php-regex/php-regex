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
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "(.|\n)" matches any character where the dot stops at "\n" alone: under
 * another newline convention the dot stops elsewhere, and neither "[\s\S]"
 * nor the s flag matches what the alternation does.
 */
final class DotNewlineUnderNewlineConventionsTest extends TestCase
{
    private const ID = 'regex.lint.alternation.dotNewline';

    private const SUBJECTS = ["\n", "\r", "\r\n", "\0", "\x0B", "\x0C", 'a'];

    #[Test]
    #[DataProvider('provideConventionsTheDotStopsElsewhere')]
    public function test_the_alternation_is_not_reported_where_the_dot_stops_at_another_character(string $convention, string $subject): void
    {
        $alternation = '/'.$convention.'^(?:.|\n)+$/';
        $class = '/'.$convention.'^[\s\S]+$/';
        $dotall = '/'.$convention.'^.+$/s';

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the alternation refuses the
        // subject, the class and the dot under s take it.
        $this->assertSame(0, preg_match($alternation, $subject));
        $this->assertSame(1, preg_match($class, $subject));
        $this->assertSame(1, preg_match($dotall, $subject));

        $this->assertNotContains(self::ID, $this->issueIds($alternation));
    }

    /**
     * @return iterable<string, array{convention: string, subject: string}>
     */
    public static function provideConventionsTheDotStopsElsewhere(): iterable
    {
        yield 'CR' => ['convention' => '(*CR)', 'subject' => "\r"];
        yield 'CRLF' => ['convention' => '(*CRLF)', 'subject' => "\r\n"];
        yield 'ANYCRLF' => ['convention' => '(*ANYCRLF)', 'subject' => "\r"];
        yield 'ANY' => ['convention' => '(*ANY)', 'subject' => "\x0B"];
        yield 'NUL' => ['convention' => '(*NUL)', 'subject' => "\0"];
    }

    #[Test]
    #[DataProvider('provideConventionsTheDotStopsAtANewline')]
    public function test_the_alternation_is_reported_where_the_dot_stops_at_a_newline_alone(string $convention): void
    {
        $alternation = '/'.$convention.'^(?:.|\n)+$/';
        $class = '/'.$convention.'^[\s\S]+$/';

        // Oracle, PHP 8.4.29 / PCRE2 10.50: the alternation and the class
        // answer alike.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match($class, $subject), preg_match($alternation, $subject), json_encode($subject).' under '.$convention);
        }

        $this->assertContains(self::ID, $this->issueIds($alternation));
    }

    /**
     * @return iterable<string, array{convention: string}>
     */
    public static function provideConventionsTheDotStopsAtANewline(): iterable
    {
        yield 'the default' => ['convention' => ''];
        yield 'LF' => ['convention' => '(*LF)'];
    }

    /**
     * @return list<string>
     */
    private function issueIds(string $pattern): array
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        return array_map(static fn ($issue): string => $issue->id, $issues);
    }
}
