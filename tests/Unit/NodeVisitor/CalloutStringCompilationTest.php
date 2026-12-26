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

namespace PHPRegex\Tests\Unit\NodeVisitor;

use PHPRegex\Explain\AsciiTreeRenderer;
use PHPRegex\Explain\HtmlExplainer;
use PHPRegex\Explain\MermaidRenderer;
use PHPRegex\Explain\RailroadSvgRenderer;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A string callout writes its delimiter twice to hold it: "(?C"a""b")" carries
 * the text a"b. Compiled back, the text must be written the same way, or the
 * callout ends early and the rest of it becomes pattern (testinput2 of the
 * PCRE2 suite; PHP refused what the compiler wrote).
 */
final class CalloutStringCompilationTest extends TestCase
{
    #[Test]
    #[DataProvider('provideCallouts')]
    public function test_a_string_callout_compiles_back_as_written(string $pattern): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), $pattern);

        $compiled = Regex::create(['cache' => null])->parse($pattern)->accept(new PatternPrinter());

        $this->assertSame($pattern, $compiled);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideCallouts(): iterable
    {
        yield 'doubled quote' => ['pattern' => '/a(?C"a)b""c")/'];
        yield 'doubled backtick' => ['pattern' => '/(?C`a``b`)x/'];
        yield 'doubled apostrophe' => ['pattern' => "/(?C'a''b')x/"];
        yield 'doubled caret' => ['pattern' => '/(?C^a^^b^)x/'];
        yield 'doubled percent' => ['pattern' => '/(?C%a%%b%)x/'];
        yield 'doubled hash' => ['pattern' => '/(?C#a##b#)x/'];
        yield 'doubled dollar' => ['pattern' => '/(?C$a$$b$)x/'];
        yield 'doubled brace' => ['pattern' => '/(?C{a}}b})x/'];
    }

    /**
     * The node keeps the delimiter the string opened with, and every output
     * that writes the callout back spells it with that delimiter: the
     * spelling compiles and matches as the pattern does.
     */
    #[Test]
    #[DataProvider('provideCallouts')]
    public function test_every_output_spells_a_string_callout_with_its_delimiter(string $pattern): void
    {
        $this->assertSame(1, preg_match('/^\/(?:a)?(\(\?C(.)[^\/]*\))/s', $pattern, $parts));
        [, $callout, $delimiter] = $parts;
        $spelled = '/'.$callout.'x/';
        $this->assertSame(1, preg_match($spelled, 'x', $matches), $spelled);
        $this->assertSame(['x'], $matches);

        $tree = Regex::create(['cache' => null])->parse($pattern);
        $node = $this->callout($tree);
        $this->assertSame($delimiter, $node->delimiter);

        $this->assertStringContainsString('Callout '.$callout, $tree->accept(new AsciiTreeRenderer()));
        $this->assertStringContainsString('Callout '.$callout, self::decoded((new RailroadSvgRenderer())->visitRegex($tree)));
        // Mermaid reads "#35;" as "#" and "#37;" as "%", which the source
        // writes that way.
        $this->assertStringContainsString('Callout: '.$callout, strtr(self::decoded($tree->accept(new MermaidRenderer())), ['#35;' => '#', '#37;' => '%']));
        $this->assertStringContainsString('Callout: <strong>'.$callout.'</strong>', self::decoded((string) $tree->accept(new HtmlExplainer())));
    }

    /**
     * Built without source, the node prints with the delimiter it was
     * given, doubled inside the text; with none, with a double quote.
     */
    #[Test]
    public function test_a_callout_built_without_source_prints_with_its_delimiter(): void
    {
        $this->assertSame([1, 0], [preg_match('/^(?C{a}}b})x$/', 'x'), preg_match('/^(?C{a}}b})x$/', 'y')]);
        $this->assertSame([1, 0], [preg_match('/^(?C#a##b#)x$/', 'x'), preg_match('/^(?C#a##b#)x$/', 'y')]);

        $braced = (new RegexNode(new CalloutNode('a}b', true, 0, 9, '{'), '', '/', 0, 9))->accept(new PatternPrinter());
        $this->assertSame('/(?C{a}}b})/', $braced);

        $hashed = (new RegexNode(new CalloutNode('a#b', true, 0, 9, '#'), '', '/', 0, 9))->accept(new PatternPrinter());
        $this->assertSame('/(?C#a##b#)/', $hashed);
    }

    /**
     * A callout between delimiters the pattern's own is among would end the
     * pattern: it takes a double quote, or a single one under "\"".
     */
    #[Test]
    #[DataProvider('provideCalloutsUnderTheirDelimiter')]
    public function test_a_callout_built_without_source_is_not_quoted_with_the_delimiter_of_the_pattern(string $text, string $quote, string $delimiter, string $refused, string $expected): void
    {
        $this->assertFalse(@preg_match($refused, 'x'));
        $this->assertSame(1, preg_match($expected, 'x'));

        $tree = new RegexNode(new SequenceNode([new CalloutNode($text, true, 0, 0, $quote), new LiteralNode('x', 0, 0)], 0, 0), '', $delimiter, 0, 0);

        $this->assertSame($expected, $tree->accept(PatternPrinter::asWritten()));
        $this->assertSame($expected, $tree->accept(PatternPrinter::normalized()));
    }

    /**
     * @return iterable<string, array{text: string, quote: string, delimiter: string, refused: string, expected: string}>
     */
    public static function provideCalloutsUnderTheirDelimiter(): iterable
    {
        yield 'between "#" under "#"' => ['text' => 'a', 'quote' => '#', 'delimiter' => '#', 'refused' => '#(?C#a#)x#', 'expected' => '#(?C"a")x#'];
        yield 'between double quotes under them' => ['text' => "a'b", 'quote' => '"', 'delimiter' => '"', 'refused' => '"(?C"a\'b")x"', 'expected' => '"(?C\'a\'\'b\')x"'];
        yield 'between braces under "}"' => ['text' => 'a', 'quote' => '{', 'delimiter' => '}', 'refused' => '}(?C{a})x}', 'expected' => '}(?C"a")x}'];
        yield 'between braces under braces' => ['text' => '{a}', 'quote' => '{', 'delimiter' => '{', 'refused' => '{(?C{{a}}})x}', 'expected' => '{(?C"{a}")x}'];
    }

    #[Test]
    public function test_a_normalized_callout_is_written_between_double_quotes(): void
    {
        $this->assertSame(1, preg_match('/(?C#a"b#)x/', 'x'));
        $this->assertSame(1, preg_match('/(?C"a""b")x/', 'x'));

        $tree = Regex::create(['cache' => null])->parse('/(?C#a"b#)x/');

        $this->assertSame('/(?C#a"b#)x/', $tree->accept(PatternPrinter::asWritten()));
        $this->assertSame('/(?C"a""b")x/', $tree->accept(PatternPrinter::normalized()));
    }

    #[Test]
    public function test_a_callout_built_without_source_doubles_its_quotes(): void
    {
        $tree = new RegexNode(new CalloutNode('a"b', true, 0, 9), '', '/', 0, 9);

        $compiled = $tree->accept(new PatternPrinter());

        $this->assertSame('/(?C"a""b")/', $compiled);
        $this->assertNotFalse(@preg_match($compiled, ''));
    }

    private static function decoded(string $markup): string
    {
        return html_entity_decode($markup, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }

    private function callout(RegexNode $tree): CalloutNode
    {
        $pending = [$tree->pattern];
        while ([] !== $pending) {
            $node = array_shift($pending);
            if ($node instanceof CalloutNode) {
                return $node;
            }
            array_push($pending, ...$node->getChildren());
        }

        $this->fail('The pattern holds no callout.');
    }
}
