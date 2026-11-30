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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Explain\MermaidRenderer;
use PHPRegex\Explain\RailroadSvgRenderer;
use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Diagram from PlaygroundDriver
 *
 * The Diagram tab: the railroad the page shows and its Mermaid source,
 * drawn by the driver from the tree the library reads of the pattern, and
 * what it refuses to draw. Every row runs on the tree's driver over src/
 * and on the bundled driver, and each drawing is compared with what the
 * renderers write of the same tree.
 */
#[Group('documentation')]
final class PlaygroundDiagramAnswerTest extends TestCase
{
    private const VALID = '/^[a-z]+\d{2}$/';

    /**
     * Far above the heaviest drawing a pattern under the pattern cap
     * produces (525 454 bytes measured): the driver has no cap of its own,
     * this ceiling only says the day a renderer forgets its bounds.
     */
    private const DRAWING_CEILING = 4194304;

    /**
     * @return iterable<string, array{driver: string, root: string}>
     */
    public static function provideDrivers(): iterable
    {
        yield from PlaygroundDriver::drivers();
    }

    /**
     * What is not drawn, and by which guard: a fault of the tolerant read —
     * the tree it recovered is not drawn either — or a pattern validate()
     * refuses. Each position is the one PCRE reports for the same pattern.
     *
     * @return iterable<string, array{pattern: string, source: string, position: int}>
     */
    public static function provideRefusedDrawings(): iterable
    {
        yield 'an unclosed group' => ['pattern' => '/a(/', 'source' => 'parse', 'position' => 2];
        yield 'a tree the tolerant read recovered' => ['pattern' => '/(?<d>\d{4})-(/', 'source' => 'parse', 'position' => 13];
        yield 'a quantifier range the engine does not compile' => ['pattern' => '/a{2,1}/', 'source' => 'validate', 'position' => 5];
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_diagram_draws_a_valid_pattern_and_refuses_an_invalid_or_a_recovered_one(string $driver, string $root): void
    {
        // The engine first: the pattern compiles, and matches.
        $this->assertSame(1, \preg_match(self::VALID, 'abc12'), 'The valid pattern compiles on this engine, and matches.');

        $payload = self::diagram($driver, $root, self::VALID);
        $this->assertSame(3, $payload['protocol']);
        $this->assertNull($payload['error']);
        $this->assertNotNull($payload['diagram']);
        $this->assertStringStartsWith('<?xml', $payload['diagram']['svg']);
        $this->assertStringContainsString('<svg', $payload['diagram']['svg']);
        $this->assertStringStartsWith('graph TD;', $payload['diagram']['mermaid']);
        $this->assertIsFloat($payload['timing']['diagramMs']);
        $this->assertSame(self::drawn(self::VALID), $payload['diagram'], 'The drawing is the renderers\' own, of the tree the library reads.');

        foreach (self::provideRefusedDrawings() as $label => $row) {
            // …as the engine refuses it: a compile error, caught by the handler.
            \set_error_handler(static fn (int $severity, string $message): bool => true);

            try {
                $compiled = \preg_match($row['pattern'], '');
            } finally {
                \restore_error_handler();
            }
            $this->assertFalse($compiled, $label.': the engine refuses the pattern too, not only finds no match.');
            $refused = self::diagram($driver, $root, $row['pattern']);
            $this->assertNull($refused['diagram'], $label.': nothing is guessed of a pattern the engine refuses.');
            $error = $refused['error'];
            $this->assertIsArray($error, $label);
            $this->assertSame($row['source'], $error['source'], $label);
            $this->assertSame($row['position'], $error['position'], $label);
            $this->assertNotSame('', $error['message'], $label);
        }
    }

    /**
     * The heaviest drawing a visitor can ask for, as measured: "a*" repeated
     * to the 2 000 bytes of the pattern cap. A railroad grows linearly with
     * its pattern — a bounded repeat is one node labelled with its bounds,
     * and every node is laid out once — and of the hundred-odd shapes tried
     * on 2026-11-28 none weighs more per byte of pattern (263 bytes a byte
     * here, 250 for "(|)", 206 for "a?", 120 for "[a-z]"): 525 454 bytes of
     * SVG and 103 210 of Mermaid, eight times under the cap. No request
     * reaches it, and the heaviest one comes whole. The day a drawing
     * passes the cap is the day this row says so, and the refusal above the
     * cap gets its own test.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_diagram_draws_the_heaviest_drawing_the_pattern_cap_lets_through(string $driver, string $root): void
    {
        $regex = '/'.str_repeat('a*', 999).'/';
        $this->assertSame(2000, \strlen($regex), 'The pattern cap itself.');

        $this->assertSame(1, \preg_match($regex, 'aaa'), 'The engine compiles the heaviest pattern, and it matches.');

        $payload = self::diagram($driver, $root, $regex);
        $this->assertNull($payload['error'], 'Under the cap, however heavy: drawn.');
        $this->assertNotNull($payload['diagram']);
        $this->assertIsFloat($payload['timing']['diagramMs']);

        $svg = $payload['diagram']['svg'];
        $this->assertGreaterThan(500000, \strlen($svg), 'The heaviest shape measured: "a*" repeated to the pattern cap.');
        $this->assertLessThanOrEqual(self::DRAWING_CEILING, \strlen($svg), 'A drawing stays under the ceiling: a renderer that forgot its bounds would be seen here.');
        $this->assertSame(self::drawn($regex), $payload['diagram']);
    }

    /**
     * The Mermaid source is a whole drawing or none: a node the renderer
     * cannot visit leaves an edge that goes nowhere, and the source copied
     * from the page is no flowchart.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_the_mermaid_source_of_a_control_escape_is_a_whole_drawing(string $driver, string $root): void
    {
        // Each pattern with the escape it writes, as the SVG draws it, and
        // the text it matches: \c[ is ESC, \cA is 0x01.
        foreach ([['/\c[/', '\c[', "\x1b"], ['/a\c[b/', '\c[', "a\x1bb"], ['/(\cA)+x/', '\cA', "\x01x"], ['/[\cA]/', '\cA', "\x01"]] as [$regex, $escape, $text]) {
            // The engine first: the escape compiles, and is that character.
            $this->assertSame(1, \preg_match($regex, $text), $regex.' is the character '.$escape.' stands for on this engine.');
            $payload = self::diagram($driver, $root, $regex);
            $this->assertNull($payload['error'], $regex);
            $this->assertIsArray($payload['diagram'], $regex);
            $this->assertSame(1, preg_match('/<text[^>]*>[^<]*'.preg_quote($escape, '/').'/s', $payload['diagram']['svg']), $regex.': the SVG draws the escape.');
            $this->assertSame(0, preg_match('/-->(?:\|[^|]*\|)?\s*(?:\n|$)/', $payload['diagram']['mermaid']), $regex.': every edge of the Mermaid source goes somewhere.');
            // …and the escape is a node of it, the target of an edge: a source
            // of "graph TD;" alone would go through the check above.
            $this->assertSame(1, preg_match('/node(\d+)\["ControlChar: '.preg_quote($escape, '/').'"\]/', $payload['diagram']['mermaid'], $node), $regex.': the Mermaid source declares the node of the escape.');
            $this->assertMatchesRegularExpression('/--> node'.$node[1].'$/m', $payload['diagram']['mermaid'], $regex.': and an edge goes to it.');
        }
    }

    /**
     * The answer to a diagram request; a fatal one fails with its own
     * sentence.
     *
     * @return Diagram
     */
    private static function diagram(string $driver, string $root, string $regex): array
    {
        $answer = PlaygroundDriver::diagram($driver, $root, $regex);
        self::assertArrayNotHasKey('fatal', $answer, (string) ($answer['fatal'] ?? 'The driver answered a fatal.'));

        return $answer;
    }

    /**
     * What the two renderers write of the tree the library reads of a
     * pattern: the drawing the driver answers.
     *
     * @return array{svg: string, mermaid: string}
     */
    private static function drawn(string $regex): array
    {
        $ast = Regex::create()->parse($regex);

        return [
            'svg' => $ast->accept(new RailroadSvgRenderer()),
            'mermaid' => $ast->accept(new MermaidRenderer()),
        ];
    }
}
