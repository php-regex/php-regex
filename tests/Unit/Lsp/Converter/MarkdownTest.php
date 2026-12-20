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

namespace PHPRegex\Tests\Unit\Lsp\Converter;

use PHPRegex\LanguageServer\Converter\Markdown;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A hover is markdown, and part of it is text of the user's files: an
 * error message quoting a pattern, the path of the file a constant is
 * written in. That text is drawn as written: every character CommonMark
 * or GitHub-flavoured markdown reads as syntax is escaped with a
 * backslash, which CommonMark allows before any ASCII punctuation and
 * draws as the character alone, and a line break is a hard break. The
 * escaped ":" and "." keep a bare address from being linked by the
 * GitHub-flavoured autolinks. marked 15 and markdown-it 14 (linkify on)
 * draw each escaped text below as the text itself, with no link, image,
 * HTML, code span, emphasis, heading or list.
 */
final class MarkdownTest extends TestCase
{
    #[Test]
    #[DataProvider('provideTexts')]
    public function test_a_text_is_escaped_to_be_drawn_as_written(string $text, string $markdown): void
    {
        $this->assertSame($markdown, Markdown::text($text));
    }

    /**
     * @return iterable<string, array{text: string, markdown: string}>
     */
    public static function provideTexts(): iterable
    {
        yield 'plain words stay as they are' => ['text' => 'Nesting limit of 3 exceeded', 'markdown' => 'Nesting limit of 3 exceeded'];
        yield 'a link' => ['text' => '[x](https://e.vil/)', 'markdown' => '\\[x\\]\\(https\\://e\\.vil/\\)'];
        yield 'an image' => ['text' => '![x](https://e.vil/a.png)', 'markdown' => '\\!\\[x\\]\\(https\\://e\\.vil/a\\.png\\)'];
        yield 'an HTML tag' => ['text' => '<img src=x onerror=alert(1)>', 'markdown' => '\\<img src\\=x onerror\\=alert\\(1\\)\\>'];
        yield 'an autolink' => ['text' => '<https://e.vil/>', 'markdown' => '\\<https\\://e\\.vil/\\>'];
        yield 'a bare address' => ['text' => 'https://e.vil/ www.e.vil a@e.vil', 'markdown' => 'https\\://e\\.vil/ www\\.e\\.vil a@e\\.vil'];
        yield 'an entity' => ['text' => '&lt;b&gt;', 'markdown' => '\\&lt;b\\&gt;'];
        yield 'a code span' => ['text' => 'a `b` c', 'markdown' => 'a \\`b\\` c'];
        yield 'emphasis and strikethrough' => ['text' => '*a* _b_ ~~c~~', 'markdown' => '\\*a\\* \\_b\\_ \\~\\~c\\~\\~'];
        yield 'a backslash' => ['text' => '\\c and \\', 'markdown' => '\\\\c and \\\\'];
        yield 'a table cell' => ['text' => 'a | b', 'markdown' => 'a \\| b'];
        yield 'a line break, a heading and a list' => [
            'text' => "a\n# b\n- c\n+ d\n1. e\n> f\n===",
            'markdown' => "a\\\n\\# b\\\n\\- c\\\n\\+ d\\\n1\\. e\\\n\\> f\\\n\\=\\=\\=",
        ];
        yield 'every line break the same' => ['text' => "a\r\nb\rc\n", 'markdown' => "a\\\nb\\\nc"];
    }

    #[Test]
    #[DataProvider('provideFences')]
    public function test_a_fence_is_longer_than_any_run_of_backticks_of_its_text(string $text, string $info, string $markdown): void
    {
        $this->assertSame($markdown, Markdown::fence($text, $info));
    }

    /**
     * @return iterable<string, array{text: string, info: string, markdown: string}>
     */
    public static function provideFences(): iterable
    {
        yield 'no backtick' => ['text' => '/a+/', 'info' => '', 'markdown' => "```\n/a+/\n```"];
        yield 'a run of three' => ['text' => "~a\n```\n~x", 'info' => '', 'markdown' => "````\n~a\n```\n~x\n````"];
        yield 'a run of five, with an info string' => ['text' => 'a`````b', 'info' => 'text', 'markdown' => "``````text\na`````b\n``````"];
    }
}
