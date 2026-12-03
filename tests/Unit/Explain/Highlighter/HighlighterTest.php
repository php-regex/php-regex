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
use PHPRegex\Parser\Cache\CacheInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HighlighterTest extends TestCase
{
    #[Test]
    public function test_highlight_cli_contains_ansi_codes(): void
    {
        $highlighted = $this->highlight('/a+/', 'cli');

        $this->assertStringContainsString('a', $highlighted);
        $this->assertStringContainsString("\033[", $highlighted); // ANSI escape code
        $this->assertStringContainsString("\033[0m", $highlighted); // Reset
    }

    #[Test]
    public function test_highlight_html_contains_span_tags(): void
    {
        $highlighted = $this->highlight('/a+/', 'html');

        $this->assertStringContainsString('<span', $highlighted);
        $this->assertStringContainsString('</span>', $highlighted);
        $this->assertStringContainsString('<span class="rx">', $highlighted);
        $this->assertStringContainsString('<span class="rx-delimiter">/</span>a', $highlighted);
        $this->assertStringContainsString('rx-quantifier', $highlighted);
    }

    #[Test]
    public function test_highlight_html_escapes_special_chars(): void
    {
        $highlighted = $this->highlight('/<script>/', 'html');

        $this->assertStringContainsString('&lt;', $highlighted);
        $this->assertStringContainsString('&gt;', $highlighted);
        $this->assertStringNotContainsString('<script>', $highlighted);
    }

    /**
     * Text a pattern holds is written as text: in a comment, a verb's name
     * or a callout's string, markup is escaped, and the pattern reads back
     * as written.
     */
    #[Test]
    #[DataProvider('provideMarkupInPatterns')]
    public function test_markup_in_a_pattern_is_escaped_for_html(string $pattern, string $raw, string $escaped): void
    {
        $html = $this->highlight($pattern, 'html');

        $this->assertStringContainsString($escaped, $html);
        $this->assertSame($pattern, html_entity_decode(strip_tags($html), \ENT_QUOTES, 'UTF-8'));
        $this->assertStringContainsString($raw, $this->highlight($pattern, 'cli'));
    }

    /**
     * @return iterable<string, array{pattern: string, raw: string, escaped: string}>
     */
    public static function provideMarkupInPatterns(): iterable
    {
        yield 'HTML payload in a comment' => ['pattern' => '/a(?#<img src=x onerror=alert`1`>)b/', 'raw' => '<img src=x onerror=alert`1`>', 'escaped' => '&lt;img src=x onerror=alert`1`&gt;'];
        yield 'entities and quotes in a literal' => ['pattern' => '#&lt;"\'&#', 'raw' => '&lt;"\'&', 'escaped' => '&amp;lt;&quot;&#039;&amp;'];
        yield 'a verb name' => ['pattern' => '/a(*MARK:<b>)c/', 'raw' => '<b>', 'escaped' => '&lt;b&gt;'];
        yield 'a callout string' => ['pattern' => '/a(?C"<i>")b/', 'raw' => '<i>', 'escaped' => '&lt;i&gt;'];
        yield 'a scan substring' => ['pattern' => '/(a)(*scan_substring:(1)a)/', 'raw' => 'scan_substring', 'escaped' => 'scan_substring'];
    }

    /**
     * A byte of invalid UTF-8 in a pattern without /u is shown as its
     * escape, never dropped with the token it stands in, and quotes are
     * written as entities.
     */
    #[Test]
    public function test_highlight_html_keeps_a_byte_of_invalid_utf8(): void
    {
        $highlighted = $this->highlight("/a\xE9b\"'/", 'html');

        $this->assertSame(
            '<span class="rx"><span class="rx-delimiter">/</span>'
            .'a\\xE9b&quot;&#039;'
            .'<span class="rx-delimiter">/</span></span>',
            $highlighted,
        );
    }

    /**
     * A message that quotes the pattern is spelled as the pattern is shown,
     * in its mode: a hidden character as its code point under "u", as its
     * bytes without it.
     */
    #[Test]
    #[DataProvider('provideTextsInTheModeOfAPattern')]
    public function test_a_text_is_spelled_as_the_pattern_is_shown(string $text, bool $utf, string $spelled): void
    {
        $highlighter = new Highlighter(RegexParser::create(['cache' => null]));

        $this->assertSame($spelled, $highlighter->spell($text, $utf));
    }

    /**
     * @return iterable<string, array{text: string, utf: bool, spelled: string}>
     */
    public static function provideTextsInTheModeOfAPattern(): iterable
    {
        yield 'a control' => ['text' => "found \"\e\"", 'utf' => false, 'spelled' => 'found "\x1B"'];
        yield 'a hidden character under u' => ['text' => "#a\u{202E}b#", 'utf' => true, 'spelled' => '#a\x{202E}b#'];
        yield 'a hidden character without u' => ['text' => "#a\u{202E}b#", 'utf' => false, 'spelled' => '#a\xE2\x80\xAEb#'];
        yield 'a tab, a newline and a letter' => ['text' => "a\tb\né", 'utf' => true, 'spelled' => "a\tb\né"];
    }

    #[Test]
    public function test_highlight_cli_complex_pattern(): void
    {
        $highlighted = $this->highlight('/^[0-9]+(\w+)$/', 'cli');

        $this->assertStringContainsString("\033[1;38;2;244;114;182m^", $highlighted); // Anchors
        $this->assertStringContainsString("\033[38;2;94;234;212m+", $highlighted); // Quantifiers
        $this->assertStringContainsString("\033[38;2;253;186;116m\\w", $highlighted); // Types
    }

    #[Test]
    public function test_highlight_html_complex_pattern(): void
    {
        $highlighted = $this->highlight('/^[0-9]+(\w+)$/', 'html');

        $this->assertStringContainsString('rx-bracket', $highlighted);
        $this->assertStringContainsString('rx-quantifier', $highlighted);
        $this->assertStringContainsString('rx-class', $highlighted);
        $this->assertStringContainsString('rx-anchor', $highlighted);
    }

    #[Test]
    public function test_highlight_with_unicode_and_special_chars(): void
    {
        // Test Unicode, control chars, assertions, backrefs, anchors, etc.
        $pattern = '/^\A\z\b\B\x00\cA\x{1F600}(a)\1$/u';
        $highlightedCli = $this->highlight($pattern, 'cli');
        $highlightedHtml = $this->highlight($pattern, 'html');

        $this->assertNotEmpty($highlightedCli);
        $this->assertNotEmpty($highlightedHtml);
        $this->assertStringContainsString('rx-anchor', $highlightedHtml);
        $this->assertStringContainsString('rx-escape', $highlightedHtml);
    }

    #[Test]
    public function test_highlight_with_character_classes(): void
    {
        // Test char classes, ranges, POSIX classes, Unicode props
        $pattern = '/[a-z0-9] [\p{L}\p{N}] [[:alpha:]]/';
        $highlightedCli = $this->highlight($pattern, 'cli');
        $highlightedHtml = $this->highlight($pattern, 'html');

        $this->assertNotEmpty($highlightedCli);
        $this->assertNotEmpty($highlightedHtml);
        $this->assertStringContainsString('rx-bracket', $highlightedHtml); // [ and ]
    }

    #[Test]
    public function test_highlight_with_quantifiers_and_modifiers(): void
    {
        // Test different quantifier types
        $pattern = '/a* a+ a? a{2,3} a{4,} a{5} a*? a+? a?? a{2,3}?/';
        $highlightedCli = $this->highlight($pattern, 'cli');
        $highlightedHtml = $this->highlight($pattern, 'html');

        $this->assertNotEmpty($highlightedCli);
        $this->assertNotEmpty($highlightedHtml);
        $this->assertStringContainsString('rx-quantifier', $highlightedHtml);
    }

    #[Test]
    public function test_highlight_with_groups_and_conditionals(): void
    {
        // Test groups, conditionals, subroutines
        $pattern = '/(a)(?<name>b)(?1)(?&name)(?(1)yes|no)/';
        $highlightedCli = $this->highlight($pattern, 'cli');
        $highlightedHtml = $this->highlight($pattern, 'html');

        $this->assertNotEmpty($highlightedCli);
        $this->assertNotEmpty($highlightedHtml);
        $this->assertStringContainsString('<span class="rx-name">name</span>', $highlightedHtml);
    }

    #[Test]
    public function test_highlight_with_pcre_verbs_and_special(): void
    {
        // A match limit starts the pattern, or PCRE refuses it.
        $pattern = '/(*LIMIT_MATCH=5)(*FAIL)(?#comment)(?(DEFINE)a)\K/';
        $this->assertSame(0, preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.$pattern.'.');
        $highlightedCli = $this->highlight($pattern, 'cli');
        $highlightedHtml = $this->highlight($pattern, 'html');

        $this->assertNotEmpty($highlightedCli);
        $this->assertNotEmpty($highlightedHtml);
        $this->assertStringContainsString('rx-keyword', $highlightedHtml);
        $this->assertStringContainsString('rx-number', $highlightedHtml);
        $this->assertStringContainsString('rx-comment', $highlightedHtml);
        $this->assertStringNotContainsString('rx-error', $highlightedHtml);
    }

    #[Test]
    public function test_highlight_with_class_operations(): void
    {
        // PHP has no class operations: "&&" is two members and "!--" a range.
        $pattern = '/[a&&b] [!--]/';
        $highlightedCli = $this->highlight($pattern, 'cli');
        $highlightedHtml = $this->highlight($pattern, 'html');

        $this->assertNotEmpty($highlightedCli);
        $this->assertNotEmpty($highlightedHtml);
    }

    #[Test]
    public function test_highlighting_a_valid_pattern_reads_it_once(): void
    {
        // A cache that keeps nothing: each tree asked of it is read from
        // scratch.
        $cache = new class implements CacheInterface {
            public int $reads = 0;

            public function generateKey(string $seed): string
            {
                return hash('sha256', $seed);
            }

            public function write(string $key, RegexNode $ast): void {}

            public function load(string $key): ?RegexNode
            {
                $this->reads++;

                return null;
            }
        };
        $highlighter = new Highlighter(RegexParser::create(['cache' => $cache]));

        $highlighter->console('/(?<year>\d{4})-[a-z]+/i', false, ColorDepth::TrueColor);
        $this->assertSame(1, $cache->reads, 'The verdict and the tree come from one read.');

        $highlighter->html('/(?<year>\d{4})-[a-z]+/i');
        $this->assertSame(1, $cache->reads, 'A pattern judged before is not read again.');
    }

    private function highlight(string $pattern, string $format): string
    {
        $highlighter = new Highlighter(RegexParser::create());

        return match ($format) {
            'cli' => $highlighter->console($pattern, false, ColorDepth::TrueColor),
            'html' => $highlighter->html($pattern),
            default => throw new \InvalidArgumentException("Invalid format: $format"),
        };
    }
}
