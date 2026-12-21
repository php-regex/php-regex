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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Automata\Model\Nfa;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Transform\HirToNfaTransformer;
use PHPRegex\Cli\Graph\GraphvizDumper;
use PHPRegex\Cli\Graph\MermaidDumper;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An edge label holds the characters the pattern reads, and each graph
 * language reads it back as that text.
 *
 * DOT: inside a quoted string \" is a quote and \\ a backslash; Graphviz
 * 16.1.2 draws [label="[\"\\]"] as ["\] (dot -Tsvg), and a lone \N, \G or
 * \l, which it would read as the node's name or a line break, stays
 * literal once its backslash is doubled.
 *
 * Mermaid: a transition label of a state diagram runs to the end of the
 * line, but ";" ends the statement there, so "0 --> 1 : [;]" draws the
 * label "[" (mermaid 11.12). An entity code "#59;" draws ";"; "#" and "%"
 * are written as #35; and #37; too, so that no "#name;" of the pattern
 * reads as an entity and no "%%{" as a directive. A quote and a colon are
 * read as written.
 */
final class GraphLabelEscapingTest extends TestCase
{
    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideDotLabels')]
    public function test_a_dot_label_reads_back_as_the_characters_of_the_set(string $pattern, array $subjects, string $label): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(1, preg_match($pattern, $subject), \sprintf('%s must match %s.', $pattern, $subject));
        }

        $dump = (new GraphvizDumper())->dump($this->nfaOf($pattern));

        $this->assertStringContainsString('[label="'.$label.'"]', $dump);
        // Every quoted string is closed where it should be: a quote inside one is escaped.
        foreach (explode("\n", trim($dump)) as $line) {
            $this->assertMatchesRegularExpression('/\A(?:[^"]|"(?:[^"\\\\]|\\\\.)*+")*+\z/', $line, 'A quoted string of the DOT source is left open: '.$line);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>, label: string}>
     */
    public static function provideDotLabels(): iterable
    {
        yield 'a quote' => ['pattern' => '/"/', 'subjects' => ['"'], 'label' => '[\\"]'];
        yield 'a backslash' => ['pattern' => '/\\\\/', 'subjects' => ['\\'], 'label' => '[\\\\]'];
        yield 'a quote and a backslash in one set' => ['pattern' => '/["\\\\]/', 'subjects' => ['"', '\\'], 'label' => '[\\"\\\\]'];
        yield 'a control byte spelled with a backslash' => ['pattern' => '/\\r/', 'subjects' => ["\r"], 'label' => '[\\\\x0D]'];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideMermaidLabels')]
    public function test_a_mermaid_label_reads_back_as_the_characters_of_the_set(string $pattern, array $subjects, string $label): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(1, preg_match($pattern, $subject), \sprintf('%s must match %s.', $pattern, $subject));
        }

        $dump = (new MermaidDumper())->dump($this->nfaOf($pattern));

        $this->assertStringContainsString(' : '.$label."\n", $dump);
        foreach (explode("\n", trim($dump)) as $line) {
            $this->assertStringNotContainsString('%%', $line);
            if (1 === preg_match('/\A {4}\d+ --> \d+ : (.*)\z/', $line, $match)) {
                $this->assertDoesNotMatchRegularExpression('/;(?<!#\d\d;)/', $match[1], 'A ";" of the label ends the statement: '.$line);
                $this->assertStringNotContainsString(':', $match[1], 'Mermaid 11 reads no ":" in a transition label: '.$line);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>, label: string}>
     */
    public static function provideMermaidLabels(): iterable
    {
        yield 'a semicolon' => ['pattern' => '/;/', 'subjects' => [';'], 'label' => '[#59;]'];
        yield 'a quote' => ['pattern' => '/"/', 'subjects' => ['"'], 'label' => '["]'];
        yield 'a colon' => ['pattern' => '/:/', 'subjects' => [':'], 'label' => '[#58;]'];
        yield 'a hash' => ['pattern' => '/#/', 'subjects' => ['#'], 'label' => '[#35;]'];
        yield 'a percent sign' => ['pattern' => '/%/', 'subjects' => ['%'], 'label' => '[#37;]'];
        yield 'a set of all of them' => ['pattern' => '/[#%;:"]/', 'subjects' => ['#', '%', ';', ':', '"'], 'label' => '["-#35;#37;#58;-#59;]'];
    }

    private function nfaOf(string $pattern): Nfa
    {
        $ast = RegexParser::create()->parse($pattern);

        return (new HirToNfaTransformer($pattern, HirTranslator::unicodeOf($ast)))
            ->transform((new HirTranslator())->translate($ast), new SolverOptions());
    }
}
