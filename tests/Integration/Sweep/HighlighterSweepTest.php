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

use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sweep of the constructs the lexer reads as one token through the
 * highlighter: a match limit, a callout, a script run, a version
 * condition. Each is shown as written, in HTML as in a terminal.
 */
final class HighlighterSweepTest extends TestCase
{
    #[Test]
    #[DataProvider('provideConstructs')]
    public function test_the_highlighter_shows_the_construct_as_written(string $regex, string $marked): void
    {
        $highlighter = new Highlighter(RegexParser::create(['cache' => null, 'pcre_version' => '10.45']));
        $html = $highlighter->html($regex);

        $this->assertNotEmpty($html);
        $this->assertSame($regex, html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        $this->assertStringContainsString($marked, $html);
        $this->assertSame($regex, preg_replace('/\e\[[\d;]*m/', '', $highlighter->console($regex)));
    }

    /**
     * @return iterable<string, array{regex: string, marked: string}>
     */
    public static function provideConstructs(): iterable
    {
        yield 'a match limit' => ['regex' => '/(*LIMIT_MATCH=1000)a/', 'marked' => '<span class="rx-number">1000</span>'];
        yield 'a callout' => ['regex' => '/a(?C1)/', 'marked' => '<span class="rx-number">1</span>'];
        yield 'a script run' => ['regex' => '/(*script_run:\d+)/', 'marked' => '<span class="rx-keyword">(*script_run:</span><span class="rx-class">\d</span>'];
        yield 'a version condition' => ['regex' => '/(?(VERSION>=10.0)a|b)/', 'marked' => '<span class="rx-keyword">VERSION&gt;=</span><span class="rx-number">10.0</span>'];
    }
}
