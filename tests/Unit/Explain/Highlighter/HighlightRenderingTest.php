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
use PHPRegex\Explain\Highlighter\HighlightRole;
use PHPRegex\Explain\Highlighter\Palette;
use PHPRegex\Explain\Highlighter\TokenText;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The tokens written for a terminal, in the colours the terminal shows, or
 * as HTML classes a stylesheet colours. The structure is coloured, the
 * literal text keeps the colour of the text around it.
 */
final class HighlightRenderingTest extends TestCase
{
    use LinearTimeAssertions;

    private const ENVIRONMENT = ['NO_COLOR', 'COLORTERM', 'TERM', 'COLORFGBG'];

    /**
     * @var array<string, string|false>
     */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }
    }

    /**
     * The depth of colour follows the terminal: 24 bits where COLORTERM says
     * so, the 16 colours of a dumb terminal, 256 otherwise, and no colour
     * at all under NO_COLOR.
     */
    /**
     * Without colours nothing is classified: the text is the pattern, a
     * control byte or a hidden character spelled as its escape, as a
     * coloured one spells it.
     */
    #[Test]
    public function test_plain_text_is_the_pattern_spelled_without_classifying_it(): void
    {
        $highlighter = new Highlighter(RegexParser::create(['cache' => null]));

        foreach (["/a\rb\x01/", "/a\u{202E}b/u", '/(a|b)+c/', "/a\xFF/"] as $regex) {
            $plain = $highlighter->plain($regex);

            $this->assertSame(TokenText::shown($regex, $highlighter->isUtf($regex)), $plain);
            $this->assertSame($plain, $highlighter->console($regex, false, ColorDepth::None));
            $this->assertSame($plain, (string) preg_replace('/\033\[[0-9;]*m/', '', $highlighter->console($regex, false, ColorDepth::TrueColor)));
        }

        $this->assertSame('/a\rb\x01/', $highlighter->plain("/a\rb\x01/"));
    }

    #[Test]
    public function test_ansi_depth_follows_colorterm_term_and_no_color(): void
    {
        putenv('COLORTERM=truecolor');
        $this->assertStringContainsString("\033[38;2;165;180;252m\\.\033[0m", self::highlighter()->console('/a\.b/'));

        putenv('COLORTERM=24bit');
        $this->assertStringContainsString("\033[38;2;165;180;252m\\.\033[0m", self::highlighter()->console('/a\.b/'));

        putenv('COLORTERM');
        putenv('TERM=xterm-256color');
        $this->assertStringContainsString("\033[38;5;".Palette::xterm256('#A5B4FC')."m\\.\033[0m", self::highlighter()->console('/a\.b/'));

        putenv('TERM=dumb');
        $this->assertStringContainsString("\033[94m\\.\033[0m", self::highlighter()->console('/a\.b/'));

        putenv('NO_COLOR=1');
        $this->assertSame('/a\.b/', self::highlighter()->console('/a\.b/'));
    }

    /**
     * The automatic theme reads the background COLORFGBG names: 7 or 15 is
     * a light one. Without the variable it takes the dark theme.
     */
    #[Test]
    public function test_theme_auto_reads_colorfgbg(): void
    {
        putenv('COLORTERM=truecolor');
        $dark = "\033[38;2;165;180;252m\\.";
        $light = "\033[38;2;67;56;202m\\.";

        $this->assertStringContainsString($dark, self::highlighter()->console('/a\.b/'));

        putenv('COLORFGBG=0;15');
        $this->assertStringContainsString($light, self::highlighter()->console('/a\.b/'));

        putenv('COLORFGBG=15;7');
        $this->assertStringContainsString($light, self::highlighter()->console('/a\.b/'));

        putenv('COLORFGBG=15;0');
        $this->assertStringContainsString($dark, self::highlighter()->console('/a\.b/'));

        $this->assertStringContainsString($light, self::highlighter()->console('/a\.b/', true));
        $this->assertStringContainsString($dark, self::highlighter()->console('/a\.b/', false));
    }

    /**
     * Literal text and white space keep the terminal's colour; a group's
     * marker is bold, a comment in italics and an error underlined.
     */
    #[Test]
    public function test_literals_are_left_uncoloured_and_styles_follow_the_role(): void
    {
        $ansi = self::highlighter()->console('/a(?:b)(?#c)(/', false, ColorDepth::TrueColor);

        $this->assertStringStartsWith("\033[38;2;125;135;153m/\033[0ma", $ansi);
        $this->assertStringContainsString("\033[1;38;2;196;181;253m(?:\033[0mb", $ansi);
        $this->assertStringContainsString("\033[3;38;2;125;135;153m(?#c)\033[0m", $ansi);
        $this->assertStringContainsString("\033[4;38;2;248;113;113m(\033[0m", $ansi);
    }

    /**
     * Without markup the output is the pattern, in a terminal and in HTML,
     * whatever the pattern holds, valid or not: only a control byte is
     * shown as its escape.
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_text_without_markup_is_the_pattern(string $regex): void
    {
        $this->assertSame($regex, preg_replace('/\033\[[0-9;]*m/', '', self::highlighter()->console($regex, false, ColorDepth::TrueColor)));
        $this->assertSame($regex, html_entity_decode(strip_tags(self::highlighter()->html($regex)), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
    }

    /**
     * @return iterable<string, array{regex: string}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a quoted dot' => ['regex' => '/\Qa.b\E+/'];
        yield 'an escaped dot' => ['regex' => '/a\.b/'];
        yield 'an escaped delimiter' => ['regex' => '/\//'];
        yield 'a comment under x' => ['regex' => "/a # c\n b/x"];
        yield 'a short property' => ['regex' => '/\pL/'];
        yield 'a Python reference' => ['regex' => '/(?<n>x)(?P=n)/'];
        yield 'flags' => ['regex' => '/foo/i'];
        yield 'an invalid pattern' => ['regex' => '/a(b/'];
        yield 'a tab under x' => ['regex' => "/a\tb/x"];
        yield 'markup characters' => ['regex' => '#<a href="x">&amp;</a>#'];
        yield 'a multibyte literal' => ['regex' => '/café+/u'];
    }

    /**
     * Every pattern of the PCRE2 suite the conformance tests read, valid or
     * refused, comes back as written, but a character that hides or moves
     * the text, which is shown as its escape.
     */
    #[Test]
    public function test_the_pcre2_suite_comes_back_as_written(): void
    {
        $suite = json_decode((string) file_get_contents(__DIR__.'/../../../Fixtures/Pcre2/suite-cases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($suite);
        $closers = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];
        $highlighter = self::highlighter();
        $read = 0;
        foreach ($suite as $file => $cases) {
            if ('meta' === $file || !\is_array($cases)) {
                continue;
            }
            foreach ($cases as $case) {
                $this->assertIsArray($case);
                $pattern = $case['pattern'] ?? null;
                $delimiter = $case['delimiter'] ?? '/';
                $flags = $case['flags'] ?? '';
                if (!\is_string($pattern) || !\is_string($delimiter) || !\is_string($flags) || 1 === preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $pattern)) {
                    continue;
                }
                $regex = $delimiter.$pattern.($closers[$delimiter] ?? $delimiter).$flags;
                if (1 !== preg_match('//u', $regex)) {
                    continue;
                }

                $shown = self::spelled($regex, $highlighter->isUtf($regex));
                $id = \is_string($case['id'] ?? null) ? $case['id'] : '';
                $this->assertSame($shown, preg_replace('/\033\[[0-9;]*m/', '', $highlighter->console($regex, false, ColorDepth::TrueColor)), $id);
                $this->assertSame($shown, html_entity_decode(strip_tags($highlighter->html($regex)), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), $id);
                $read++;
            }
        }

        $this->assertGreaterThan(4000, $read);
    }

    /**
     * A control byte is shown as its escape, never sent to the terminal or
     * the page; a tab and a newline stay as they are.
     */
    #[Test]
    public function test_a_control_byte_is_shown_as_its_escape(): void
    {
        $this->assertSame('/a\x01b\x7F/', self::highlighter()->console("/a\x01b\x7F/", false, ColorDepth::None));
        $this->assertSame('/a\rb/', self::highlighter()->console("/a\rb/", false, ColorDepth::None), 'A carriage return would move the cursor back.');
        $this->assertSame("/a\tb\n/x", self::highlighter()->console("/a\tb\n/x", false, ColorDepth::None));
        $this->assertStringContainsString('a\x01b', self::highlighter()->html("/a\x01b/"));
    }

    /**
     * Each group's parentheses share a pair id and cycle through three
     * depths, a class's brackets share one; the pair is wrapped, so that
     * hovering it marks its two ends.
     */
    #[Test]
    public function test_html_pairs_and_depths(): void
    {
        $html = self::highlighter()->html('/((((a))))[b]/');

        $this->assertStringStartsWith('<span class="rx"><span class="rx-delimiter">/</span><span class="rx-pair"><span class="rx-group rx-depth-1" data-pair="1">(</span>', $html);
        $this->assertSame(1, substr_count($html, '<span class="rx-group rx-depth-1" data-pair="4">(</span>'), 'The fourth level takes the first colour again.');
        $this->assertSame(2, substr_count($html, 'data-pair="5"'), 'The brackets of the class are a pair.');
        $this->assertSame(5, substr_count($html, '<span class="rx-pair">'));
        $this->assertStringEndsWith('<span class="rx-delimiter">/</span></span>', $html);
        $this->assertStringContainsString('<span class="rx-group rx-depth-1" data-pair="4">(</span>a<span class="rx-group rx-depth-1" data-pair="4">)</span></span>', $html);
    }

    /**
     * A failing token says why in its title; literal text and white space
     * get no span.
     */
    #[Test]
    public function test_html_marks_the_failing_token_with_its_message(): void
    {
        $html = self::highlighter()->html('/a(b/');

        $this->assertMatchesRegularExpression('#^<span class="rx"><span class="rx-delimiter">/</span>a<span class="rx-error" title="[^"]+">\(</span>b<span class="rx-delimiter">/</span></span>$#', $html);
    }

    /**
     * Every colour a role takes is readable on the background of its theme:
     * a contrast of 4.5:1 at least.
     */
    #[Test]
    public function test_palette_contrast_meets_four_and_a_half(): void
    {
        foreach ([[false, Palette::DARK_BACKGROUND], [true, Palette::LIGHT_BACKGROUND]] as [$light, $background]) {
            foreach (HighlightRole::cases() as $role) {
                foreach ([1, 2, 3] as $depth) {
                    $color = Palette::hex($role, $light, $depth);
                    if (null === $color) {
                        continue;
                    }

                    $this->assertGreaterThanOrEqual(4.5, self::contrast($color, $background), \sprintf('%s at depth %d in the %s theme', $role->value, $depth, $light ? 'light' : 'dark'));
                }
            }
        }
    }

    /**
     * The stylesheet colours every role in both themes: light by default,
     * dark under the dark scheme of the system and under data-theme="dark".
     */
    #[Test]
    public function test_stylesheet_declares_every_role_in_both_themes(): void
    {
        $css = Highlighter::stylesheet();

        foreach (HighlightRole::cases() as $role) {
            if (null === Palette::hex($role, false, 1)) {
                $this->assertStringNotContainsString('--rx-'.$role->value.':', $css);

                continue;
            }

            $this->assertSame(3, substr_count($css, '--rx-'.$role->value.(HighlightRole::Group === $role ? '-1' : '').':'), $role->value);
            $this->assertStringContainsString('.rx-'.$role->value, $css);
        }

        $this->assertStringContainsString('@media (prefers-color-scheme: dark)', $css);
        $this->assertStringContainsString('[data-theme="dark"] .rx', $css);
        $this->assertStringContainsString('.rx-pair:hover:not(:has(.rx-pair:hover)) > [data-pair]', $css);
    }

    /**
     * The lexer, the tolerant parse and the passes of the highlighter are
     * each linear: a long pattern is read under the budget a quadratic read
     * would blow through.
     */
    #[Test]
    #[Group('slow')]
    public function test_highlighting_takes_linear_time(): void
    {
        $highlighter = self::highlighter();

        $this->assertLinearTime(static function (int $count) use ($highlighter): void {
            $highlighter->console('/'.str_repeat('(?:a[b-d]+\\d{2}|x)', $count).'/', false, ColorDepth::TrueColor);
            $highlighter->html('/'.str_repeat('(?:a[b-d]+\\d{2}|x)', $count).'/');
        }, 1_250, 'Highlighted groups');
    }

    /**
     * The pattern with each control and each hidden character spelled as
     * an escape, one character at a time: a code point under UTF, its bytes
     * otherwise; the rest as written.
     */
    private static function spelled(string $regex, bool $utf): string
    {
        $hidden = array_flip(DisplayEscaper::hiddenCharacters());
        $spelled = '';
        foreach (mb_str_split($regex, 1, 'UTF-8') as $character) {
            $code = mb_ord($character, 'UTF-8');
            $isControl = 1 === \strlen($character) && ($code < 0x20 || 0x7F === $code) && !\in_array($character, ["\t", "\n"], true);
            if (!$isControl && !isset($hidden[$character])) {
                $spelled .= $character;
            } elseif ($isControl) {
                $spelled .= DisplayEscaper::escapeFragment($character, $utf);
            } elseif ($utf && \strlen($character) > 1) {
                $spelled .= \sprintf('\\x{%X}', $code);
            } else {
                foreach (str_split($character) as $byte) {
                    $spelled .= \sprintf('\\x%02X', \ord($byte));
                }
            }
        }

        return $spelled;
    }

    private static function highlighter(): Highlighter
    {
        return new Highlighter(RegexParser::create(['cache' => null]));
    }

    private static function contrast(string $foreground, string $background): float
    {
        $lighter = max(self::luminance($foreground), self::luminance($background));
        $darker = min(self::luminance($foreground), self::luminance($background));

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $channels = array_map(static function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
