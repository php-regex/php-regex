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
use PHPRegex\Explain\Highlighter\ColorDepth;
use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Explain\HtmlExplainer;
use PHPRegex\Explain\MermaidRenderer;
use PHPRegex\Explain\RailroadSvgRenderer;
use PHPRegex\Explain\TextExplainer;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\Analysis\ComplexityScorer;
use PHPRegex\Parser\Analysis\MetricsCollector;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\NodeVisitorInterface;
use PHPRegex\Parser\Printer\DisplayEscaper;
use PHPRegex\Parser\Printer\NodeDumper;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What each display visitor shows of "(?[ \d - ( [3] & ![a] ) ^ \x61 | [b] ])",
 * every operator in it: the expected texts are in the fixture, read once and
 * checked by hand.
 */
final class ExtendedCharClassDisplayTest extends TestCase
{
    use PcreGates;

    private const PATTERN = '/(?[ \d - ( [3] & ![a] ) ^ \x61 | [b] ])/';

    /**
     * @param NodeVisitorInterface<string> $visitor
     */
    #[Test]
    #[DataProvider('provideDisplays')]
    public function test_the_display_shows_every_operation(string $name, NodeVisitorInterface $visitor): void
    {
        /** @var array<string, string> $expected */
        $expected = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/extended-class-display.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected[$name], $this->tree()->accept($visitor));
    }

    /**
     * @return iterable<string, array{string, NodeVisitorInterface<string>}>
     */
    public static function provideDisplays(): iterable
    {
        yield 'dump' => ['Dumper', new NodeDumper()];
        yield 'ASCII tree' => ['AsciiTree', new AsciiTreeRenderer()];
        yield 'explanation' => ['Explain', new TextExplainer()];
        yield 'HTML explanation' => ['HtmlExplain', new HtmlExplainer()];
        yield 'Mermaid graph' => ['Mermaid', new MermaidRenderer()];
    }

    #[Test]
    public function test_the_console_highlight_colours_operators_and_brackets(): void
    {
        $highlighted = $this->highlighter()->console(self::PATTERN, false, ColorDepth::TrueColor);

        $brackets = [];
        preg_match_all('/\e\[([\d;]+)m([^\e]*)\e\[0m/', $highlighted, $tokens, \PREG_SET_ORDER);
        foreach ($tokens as [, $colour, $text]) {
            if ('38;2;56;189;248' === $colour) {
                $brackets[] = $text;
            }
        }

        foreach (['(?[', '(', ')', '])', '-', '&', '!', '^', '|'] as $operator) {
            $this->assertNotSame([], array_filter($brackets, static fn (string $text): bool => str_contains($text, $operator)), $operator);
        }
        $this->assertSame(self::PATTERN, preg_replace('/\e\[[\d;]*+m/', '', $highlighted));
    }

    /**
     * Under a caller's backtrack limit of 1, the raise refused and no JIT,
     * the highlight shows the whole pattern as it does under the default
     * limits, or fails as the library's own patterns do, the limit named:
     * never a part of it.
     *
     * PHP keeps each regex it compiled for the process, with or without
     * the JIT as pcre.jit was when it compiled it, and drops the oldest
     * once it holds 4,096: a test that runs the library with the JIT off
     * once its regexes were dropped leaves them interpreted, and the
     * highlight then shows the pattern as plain text. The highlight runs
     * here in a process of its own, after the one under the default limits
     * compiled its regexes.
     */
    #[Test]
    #[DataProvider('provideFormats')]
    #[RunInSeparateProcess]
    public function test_the_highlight_is_whole_or_fails_under_a_backtrack_limit_of_one(string $format): void
    {
        $pattern = '/(?[ [a] & ( [b] | ![c] ) ])/';
        $this->requiresCompile($pattern);

        $highlighter = $this->highlighter();
        $expected = 'html' === $format ? $highlighter->html($pattern) : $highlighter->console($pattern, false, ColorDepth::TrueColor);
        $this->assertNotSame([], DisplayEscaper::hiddenCharacters());
        $saved = ['pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit')];
        LibraryPcre::useIniSetter(static fn (): bool => false);
        $highlighted = null;
        $failure = null;

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');

            try {
                $highlighted = 'html' === $format ? $highlighter->html($pattern) : $highlighter->console($pattern, false, ColorDepth::TrueColor);
            } catch (InternalFailureException $e) {
                $failure = $e;
            }
        } finally {
            foreach ($saved as $key => $value) {
                if (false !== $value) {
                    ini_set($key, $value);
                }
            }
            LibraryPcre::useIniSetter(null);
        }

        if (null !== $failure) {
            $this->assertStringContainsString('the backtrack limit (pcre.backtrack_limit) was exhausted', $failure->getMessage());

            return;
        }

        $this->assertSame($expected, $highlighted);
    }

    /**
     * @return iterable<string, array{format: string}>
     */
    public static function provideFormats(): iterable
    {
        yield 'HTML' => ['format' => 'html'];
        yield 'console' => ['format' => 'console'];
    }

    #[Test]
    public function test_a_class_after_other_text_keeps_its_layout(): void
    {
        $highlighted = Regex::create(['cache' => null, 'pcre_version' => '10.45'])->highlight('/xy(?[ \\d - [3] ])z/');

        $this->assertSame('/xy(?[ \\d - [3] ])z/', preg_replace('/\e\[[\d;]*+m/', '', $highlighted));
    }

    #[Test]
    public function test_a_lone_operand_is_explained_in_line(): void
    {
        $explained = Regex::create(['cache' => null, 'pcre_version' => '10.45'])->parse('/(?[ \\d ])/')->accept(new TextExplainer());

        $this->assertStringContainsString("\n  Extended Character Class: one character of Character Type: A digit [0-9]", $explained);
    }

    #[Test]
    public function test_the_railroad_diagram_labels_every_operation(): void
    {
        $svg = $this->tree()->accept(new RailroadSvgRenderer());
        $this->assertIsString($svg);
        preg_match_all('/<text[^>]*>([^<]*)<\/text>/', $svg, $labels);

        $this->assertSame([
            'ExtendedCharClass', 'ClassSetOperation (union)', 'ClassSetOperation', '(symmetric_difference)',
            'ClassSetOperation', '(difference)', 'CharType (\d)', 'ClassSetOperation', '(intersection)',
            '3', 'ClassSetOperation', '(complement)', 'a', '\x61',
            'b', 'CharClass', 'CharClass', 'CharClass',
        ], $labels[1]);
    }

    #[Test]
    public function test_the_counts_see_every_operand(): void
    {
        $this->assertSame(14, $this->tree()->accept(new ComplexityScorer()));
        $this->assertSame([
            'counts' => [
                'RegexNode' => 1,
                'ExtendedCharClassNode' => 1,
                'ClassSetOperationNode' => 5,
                'CharTypeNode' => 1,
                'CharClassNode' => 3,
                'LiteralNode' => 3,
                'CharLiteralNode' => 1,
            ],
            'total' => 15,
            'maxDepth' => 9,
        ], $this->tree()->accept(new MetricsCollector()));
    }

    #[Test]
    public function test_test_cases_are_the_first_printable_members_and_non_members(): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.45']);
        if (false === @preg_match('/(?[ \d ])/', '')) {
            $this->assertSame(['matching' => [], 'non_matching' => []], $regex->parse('/(?[ [ab] - [a] ])/')->accept(new TestCaseGenerator()));

            return;
        }

        // Printable ASCII is scanned, from the space to the tilde. One near
        // miss comes first among the non-members: the first member with one
        // edit the engine refuses, "b" changed here.
        $this->assertSame(['matching' => ['b'], 'non_matching' => ['Z', ' ', '!']], $regex->parse('/(?[ [ab] - [a] ])/')->accept(new TestCaseGenerator()));
        // No printable member: the sample generator supplies them, each one
        // checked by the engine. The near miss is the member removed.
        $this->assertSame(['matching' => ["\x7f", "\x1f"], 'non_matching' => ['', ' ', '!']], $regex->parse('/(?[ [\x1f\x7f] ])/')->accept(new TestCaseGenerator()));
    }

    #[Test]
    public function test_samples_come_from_the_engine_not_from_the_left_operand(): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.45']);
        if (false === @preg_match('/(?[ \d ])/', '')) {
            $this->assertContains($regex->parse('/(?[ [ab] - [a] ])/')->accept(new SampleGenerator()), ['a', 'b']);

            return;
        }

        $difference = $regex->parse('/(?[ [ab] - [a] ])/');
        $slash = $regex->parse('#(?[ [/a] - [a] ])#');
        for ($seed = 0; $seed < 8; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $this->assertSame('b', $difference->accept($generator));
            $this->assertSame('/', $slash->accept($generator));
        }
    }

    private function highlighter(): Highlighter
    {
        return new Highlighter(RegexParser::create(['cache' => null, 'pcre_version' => '10.45']));
    }

    private function tree(): RegexNode
    {
        return Regex::create(['cache' => null, 'pcre_version' => '10.45'])->parse(self::PATTERN);
    }
}
