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

namespace PHPRegex\Tests\Unit\Explain\Highlighter;

use PHPRegex\Explain\Highlighter\ColorDepth;
use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HighlighterEdgeCasesTest extends TestCase
{
    /**
     * The bytes of a comment that would act on a terminal are spelled before
     * any colour: in the pattern's own mode, bytes without "u". A tab and a
     * newline stay, as x reads them.
     */
    #[Test]
    public function test_comment_controls_are_visible_before_ansi_formatting(): void
    {
        $comment = "café\\d\x1B]0;title\x07\r\n\t\x08\x7F\u{9B}\u{202E}";
        $this->assertSame(1, preg_match('/(?#'.$comment.')a/', 'a'), 'PCRE reads the comment as nothing.');
        $highlighted = self::highlighter()->console('/(?#'.$comment.')a/', false, ColorDepth::TrueColor);
        $plain = preg_replace('/\\x1B\\[[0-9;]*m/', '', $highlighted);

        $this->assertSame("/(?#café\\d\\x1B]0;title\\x07\\r\n\t\\x08\\x7F\\xC2\\x9B\\xE2\\x80\\xAE)a/", $plain);
        $this->assertStringContainsString("\033[3;38;2;125;135;153m(?#café", $highlighted);
    }

    #[Test]
    public function test_a_literal_takes_no_colour(): void
    {
        $this->assertSame("\033[38;2;125;135;153m/\033[0ma\033[38;2;125;135;153m/\033[0m", self::highlighter()->console('/a/', false, ColorDepth::TrueColor));
    }

    #[Test]
    public function test_without_colour_the_pattern_is_plain_text(): void
    {
        $this->assertSame('/a+(?:b)/i', self::highlighter()->console('/a+(?:b)/i', false, ColorDepth::None));
    }

    #[Test]
    public function test_html_writes_no_span_for_a_literal(): void
    {
        $this->assertSame('<span class="rx"><span class="rx-delimiter">/</span>ab<span class="rx-delimiter">/</span></span>', self::highlighter()->html('/ab/'));
    }

    private static function highlighter(): Highlighter
    {
        return new Highlighter(RegexParser::create(['cache' => null]));
    }
}
