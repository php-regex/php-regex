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

namespace PHPRegex\Tests\Integration\Sweep;

use PHPRegex\Explain\Highlighter\ColorDepth;
use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Sweeps through the highlighter: the constructs the lexer reads as one
 * token (a match limit, a callout, a script run, a version condition), the
 * text that only looks like a setting or a comment, and every pattern of
 * the PCRE2 suite. Each is shown as written, in HTML, in a terminal and
 * without colours.
 */
final class HighlighterSweepTest extends TestCase
{
    #[Test]
    #[DataProvider('provideConstructs')]
    public function test_the_highlighter_shows_the_construct_as_written(string $regex, bool $compiles, string $marked): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: each construct is one PCRE2 has
        // read since 10.33, the oldest the suite runs on is 10.39; a
        // pattern it refuses is shown as written all the same.
        $this->assertSame($compiles, EngineProbe::compiles($regex), 'Oracle: '.json_encode($regex));

        $highlighter = new Highlighter(RegexParser::create(['cache' => null, 'pcre_version' => '10.45']));
        $html = $highlighter->html($regex);

        $this->assertNotEmpty($html);
        $this->assertSame($regex, html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        $this->assertStringContainsString($marked, $html);
        $this->assertSame($regex, preg_replace('/\e\[[\d;]*m/', '', $highlighter->console($regex)));
        $this->assertSame($regex, $highlighter->plain($regex));
    }

    /**
     * @return iterable<string, array{regex: string, compiles: bool, marked: string}>
     */
    public static function provideConstructs(): iterable
    {
        yield 'a match limit' => ['regex' => '/(*LIMIT_MATCH=1000)a/', 'compiles' => true, 'marked' => '<span class="rx-number">1000</span>'];
        yield 'a callout' => ['regex' => '/a(?C1)/', 'compiles' => true, 'marked' => '<span class="rx-number">1</span>'];
        yield 'a script run' => ['regex' => '/(*script_run:\d+)/', 'compiles' => true, 'marked' => '<span class="rx-keyword">(*script_run:</span><span class="rx-class">\d</span>'];
        yield 'a version condition' => ['regex' => '/(?(VERSION>=10.0)a|b)/', 'compiles' => true, 'marked' => '<span class="rx-keyword">VERSION&gt;=</span><span class="rx-number">10.0</span>'];
        // Each piece is shown as it is written, never read again as a
        // pattern: "(?x)" in a class, a quote or a comment sets nothing, and
        // "#" after it starts no comment.
        yield 'a setting of x in a class' => ['regex' => '/[(?x) #é]/', 'compiles' => true, 'marked' => 'rx-bracket'];
        yield 'a setting of x in a quote' => ['regex' => '/\Q(?x) # é\E/u', 'compiles' => true, 'marked' => 'rx-quote'];
        yield 'a setting of x in a comment' => ['regex' => "/\\d+ # (?x) # is on — café\n/x", 'compiles' => true, 'marked' => 'rx-comment'];
        yield 'a setting of x before modifiers' => ['regex' => '#(?x)café#iu', 'compiles' => true, 'marked' => 'rx-flag'];
        // A token ends on a character: the failing one is a whole character.
        yield 'a comment left open on a multibyte character' => ['regex' => '/(?#abé/u', 'compiles' => false, 'marked' => '">é</span>'];
        yield 'a multibyte modifier' => ['regex' => '/a/é', 'compiles' => false, 'marked' => '">é</span>'];
    }

    /**
     * Every pattern of the PCRE2 suite the conformance tests read, valid or
     * refused, comes back as written, coloured or not, but a character that
     * hides or moves the text, which is shown as its escape; without
     * colours, with "(?x)" in front of it too.
     */
    #[Test]
    public function test_the_pcre2_suite_comes_back_as_written(): void
    {
        $suite = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Pcre2/suite-cases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($suite);
        $closers = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];
        $highlighter = new Highlighter(RegexParser::create(['cache' => null]));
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
                $this->assertSame($shown, $highlighter->plain($regex), $id);
                // A setting of x in front reads nothing again without
                // colours: each comment and each white space is still there.
                $extended = $delimiter.'(?x)'.$pattern.($closers[$delimiter] ?? $delimiter).$flags;
                $this->assertSame(self::spelled($extended, $highlighter->isUtf($extended)), $highlighter->plain($extended), $id);
                $read++;
            }
        }

        $this->assertGreaterThan(4000, $read);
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
}
