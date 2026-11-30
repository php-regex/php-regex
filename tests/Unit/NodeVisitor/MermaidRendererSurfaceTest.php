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

use PHPRegex\Explain\MermaidRenderer;
use PHPRegex\Parser\NodeVisitorInterface;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every node the parser builds has its place in the Mermaid source. A node
 * the renderer cannot visit leaves an edge that goes nowhere — `node0 --> `
 * — and a source copied from that drawing is no flowchart.
 */
final class MermaidRendererSurfaceTest extends TestCase
{
    #[Test]
    public function test_the_renderer_visits_every_node_the_interface_knows(): void
    {
        $of = static fn (string $class): array => array_values(array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            array_filter(
                (new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC),
                static fn (\ReflectionMethod $method): bool => \str_starts_with($method->getName(), 'visit') && $class === $method->getDeclaringClass()->getName(),
            ),
        ));
        $expected = $of(NodeVisitorInterface::class);
        $declared = $of(MermaidRenderer::class);
        sort($expected);
        sort($declared);

        $this->assertCount(29, $expected, 'The interface names every kind of node.');
        $this->assertSame($expected, $declared, 'Each kind of node has its visit method in the renderer: none is left without one.');
    }

    /**
     * @return iterable<string, array{pattern: string, label: string}>
     */
    public static function provideNodesLeftWithoutAVisit(): iterable
    {
        yield 'a control escape' => ['pattern' => '/\c[/', 'label' => 'ControlChar: \c['];
        yield 'a control escape inside a sequence' => ['pattern' => '/a\c[b/', 'label' => 'ControlChar: \c['];
        yield 'a script run' => ['pattern' => '/(?:(*sr:Latin)\w+)/', 'label' => 'ScriptRun: Latin'];
        // The renderer escapes its labels as it always did: ">" is written "&gt;".
        yield 'a version condition' => ['pattern' => '/(?(VERSION>=10.4)a|b)/', 'label' => 'VersionCondition: &gt;= 10.4'];
    }

    #[Test]
    #[DataProvider('provideNodesLeftWithoutAVisit')]
    public function test_a_node_has_its_label_and_every_edge_goes_somewhere(string $pattern, string $label): void
    {
        $source = Regex::create()->parse($pattern)->accept(new MermaidRenderer());

        $this->assertStringContainsString($label, $source);
        // An edge has its target: no line of the source stands on its arrow,
        // whether the arrow names its branch or not.
        $this->assertSame(0, preg_match('/-->(?:\|[^|]*\|)?\s*(?:\n|$)/', $source), $source);
    }
}
