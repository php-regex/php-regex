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

use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A piece of the pattern a finding quotes is spelled one character at a
 * time, never read again as a pattern: a "(?x)" in it, quoted text or a
 * setting the branch holds, drops no "# ..." after it and lays out no white
 * space. A line feed is spelled, as the message stands on one line.
 */
final class QuotedPieceSpellingTest extends TestCase
{
    #[Test]
    #[DataProvider('provideQuotedPieces')]
    public function test_the_quoted_piece_keeps_what_follows_a_setting_of_x(string $pattern, string $text, string $message): void
    {
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');
        // The branch is the text it quotes: "# c" is matched, not skipped.
        $this->assertSame(1, preg_match($pattern, $text), 'Oracle: the pattern matches '.json_encode($text).'.');

        $messages = array_map(static fn (RuleViolation $violation): string => $violation->message, Regex::create(['cache' => null])->lint($pattern));

        $this->assertContains($message, $messages, implode("\n", $messages));
    }

    /**
     * @return iterable<string, array{pattern: string, text: string, message: string}>
     */
    public static function provideQuotedPieces(): iterable
    {
        yield 'a duplicate branch of quoted text' => [
            'pattern' => '/\Q(?x)a # c\E|\Q(?x)a # c\E/',
            'text' => '(?x)a # c',
            'message' => 'Duplicate alternation branch "(?x)a # c" at offset 16.',
        ];
        yield 'a duplicate branch that sets x' => [
            'pattern' => "/(?:(?x)a # c\n|(?x)a # c\n)/",
            'text' => 'a',
            'message' => 'Duplicate alternation branch "(?x)a # c\n" at offset 14.',
        ];
        yield 'overlapping branches of quoted text' => [
            'pattern' => '/(?:\Q(?x)\E|\Q(?x)a # c\E)+/',
            'text' => '(?x)a # c',
            'message' => 'Alternation at offset 3 has branches "(?x)" and "(?x)a # c" that overlap.',
        ];
        yield 'overlapping branches of escaped text' => [
            'pattern' => '/(?:\(\?x\)|\(\?x\)a\ \#\ c)+/',
            'text' => '(?x)a # c',
            'message' => 'Alternation at offset 3 has branches "(?x)" and "(?x)a # c" that overlap.',
        ];
        yield 'overlapping character sets' => [
            'pattern' => '/(?:\Q(?x)a # c\E|[(]b)+/',
            'text' => '(?x)a # c',
            'message' => 'Alternation at offset 3 has branches "(?x)a # c" and "[(]b" with overlapping character sets, which may cause unnecessary backtracking.',
        ];
    }
}
