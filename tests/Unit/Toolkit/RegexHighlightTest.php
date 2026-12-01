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

namespace PHPRegex\Tests\Unit\Toolkit;

use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Tests\Support\ColourEnvironment;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Toolkit\HighlightTheme;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Regex::highlight() shows the pattern as it is written, delimiters and
 * modifiers included, in a terminal or as HTML, and an invalid pattern
 * too, its failing token marked.
 */
final class RegexHighlightTest extends TestCase
{
    use ColourEnvironment;
    use PhpUnitForwardCompat;

    protected function setUp(): void
    {
        $this->clearColourEnvironment();
    }

    protected function tearDown(): void
    {
        $this->restoreColourEnvironment();
    }

    /**
     * The dot an escape or a quote makes literal is shown with it: the
     * text shown matches what the pattern matches.
     */
    #[Test]
    public function test_highlight_keeps_the_meaning_of_a_quoted_or_escaped_dot(): void
    {
        foreach (['/\Qa.b\E+/', '/a\.b/'] as $regex) {
            $this->assertSame(0, preg_match($regex, 'axb'), 'Oracle: '.$regex.' finds no "axb".');

            foreach ([HighlightFormat::Console, HighlightFormat::Html] as $format) {
                $shown = self::plain(Regex::create()->highlight($regex, $format));

                $this->assertSame($regex, $shown);
                $this->assertSame(0, preg_match($shown, 'axb'), 'What is shown finds no "axb" either.');
            }
        }
    }

    /**
     * @param non-empty-string $regex
     */
    #[Test]
    #[DataProvider('provideDelimitedPatterns')]
    public function test_highlight_includes_the_delimiters_and_the_flags(string $regex, string $opening, string $closing): void
    {
        $this->assertTrue(EngineProbe::compiles($regex), 'Oracle: PCRE2 compiles '.$regex.'.');

        $html = Regex::create()->highlight($regex, 'html');

        $this->assertSame($regex, self::plain($html));
        $this->assertStringContainsString('<span class="rx-delimiter">'.htmlspecialchars($opening, \ENT_QUOTES).'</span>', $html);
        $this->assertStringContainsString('<span class="rx-delimiter">'.htmlspecialchars($closing, \ENT_QUOTES).'</span>', $html);
    }

    /**
     * @return iterable<string, array{regex: string, opening: string, closing: string}>
     */
    public static function provideDelimitedPatterns(): iterable
    {
        yield 'slashes and a flag' => ['regex' => '/foo/i', 'opening' => '/', 'closing' => '/'];
        yield 'hashes under u' => ['regex' => '#a+#u', 'opening' => '#', 'closing' => '#'];
        yield 'braces under x' => ['regex' => '{a b}x', 'opening' => '{', 'closing' => '}'];
        yield 'parentheses' => ['regex' => '(a|b)', 'opening' => '(', 'closing' => ')'];
        yield 'tildes' => ['regex' => '~a~', 'opening' => '~', 'closing' => '~'];
        yield 'an escaped delimiter' => ['regex' => '#a\#b#', 'opening' => '#', 'closing' => '#'];
    }

    /**
     * An invalid pattern is shown, never refused: highlight() throws only for
     * a format or a theme it does not know.
     */
    #[Test]
    public function test_highlight_shows_an_invalid_pattern(): void
    {
        $this->assertFalse(EngineProbe::compiles('/a(b/'), 'Oracle: PCRE2 refuses /a(b/.');

        $html = Regex::create()->highlight('/a(b/', HighlightFormat::Html);

        $this->assertSame('/a(b/', self::plain($html));
        $this->assertStringContainsString('<span class="rx-error" title="', $html);
        $this->assertSame('/a(b/', self::plain(Regex::create()->highlight('/a(b/')));
    }

    #[Test]
    public function test_highlight_takes_a_theme(): void
    {
        $this->clearColourEnvironment(['COLORTERM' => 'truecolor']);

        $this->assertStringContainsString("\033[38;2;67;56;202m\\.", Regex::create()->highlight('/a\.b/', 'console', 'light'));
        $this->assertStringContainsString("\033[38;2;165;180;252m\\.", Regex::create()->highlight('/a\.b/', 'console', HighlightTheme::Dark));
        $this->assertSame(Regex::create()->highlight('/a\.b/', 'html'), Regex::create()->highlight('/a\.b/', 'html', 'light'), 'The stylesheet decides the theme of HTML.');
    }

    #[Test]
    public function test_an_unknown_theme_is_refused(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('Invalid theme for highlight(): sepia; expected auto, dark or light.');

        Regex::create()->highlight('/a/', 'console', 'sepia');
    }

    #[Test]
    public function test_the_stylesheet_is_the_one_of_the_highlighter(): void
    {
        $this->assertSame(Highlighter::stylesheet(), Regex::highlightStylesheet());
        $this->assertStringContainsString('.rx {', Regex::highlightStylesheet());
    }

    private static function plain(string $highlighted): string
    {
        return html_entity_decode(strip_tags((string) preg_replace('/\033\[[0-9;]*m/', '', $highlighted)), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
