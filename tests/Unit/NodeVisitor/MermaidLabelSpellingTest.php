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
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A label of the flowchart shows the text of the pattern inertly.
 *
 * A control byte, a line break or a character that moves or hides text
 * (U+202E reverses what follows it) is spelled as an escape, as the HTML
 * explanation spells it. Mermaid drops a "%%" comment wherever it stands,
 * inside a quoted label too: "%" is written as its entity code #37;, and
 * "#" as #35;, so that a "#quot;" of the pattern is not read as a quote
 * (mermaid 11.12 draws #37; as "%" and #35; as "#").
 */
final class MermaidLabelSpellingTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLabels')]
    public function test_a_label_spells_the_text_of_the_pattern_inertly(string $pattern, string $subject, string $label): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), \sprintf('%s must match its subject.', $pattern));

        $diagram = Regex::create()->parse($pattern)->accept(new MermaidRenderer());

        $this->assertStringContainsString('["'.$label.'"]', $diagram);
        $this->assertStringNotContainsString('%', $diagram);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]|\x{202E}|\x{2066}/u', $diagram);
        foreach (explode("\n", trim($diagram)) as $line) {
            $this->assertMatchesRegularExpression('/\A(?:graph TD;| {4}node\d+(?:\["[^"]*"\]|\("[^"]*"\)|\(\("[^"]*"\)\)|\{"[^"]*"\})| {4}node\d+ -->(?:\|[^|]*\|)? node\d+)\z/', $line, 'A line of the flowchart is broken: '.$line);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, label: string}>
     */
    public static function provideLabels(): iterable
    {
        yield 'a right-to-left override' => ['pattern' => "/a\u{202E}b/u", 'subject' => "a\u{202E}b", 'label' => 'Literal: \\x{202E}'];
        yield 'a first-strong isolate' => ['pattern' => "/a\u{2068}b/u", 'subject' => "a\u{2068}b", 'label' => 'Literal: \\x{2068}'];
        yield 'a control byte' => ['pattern' => "/a\x01b/", 'subject' => "a\x01b", 'label' => 'Literal: \\x01'];
        yield 'an escape byte' => ['pattern' => "/a\x1Bb/", 'subject' => "a\x1Bb", 'label' => 'Literal: \\x1B'];
        yield 'a line feed' => ['pattern' => "/a\nb/", 'subject' => "a\nb", 'label' => 'Literal: \\n'];
        yield 'a carriage return' => ['pattern' => "/a\rb/", 'subject' => "a\rb", 'label' => 'Literal: \\r'];
        yield 'a backslash keeps its spelling' => ['pattern' => '/a\\\\b/', 'subject' => 'a\\b', 'label' => 'Literal: \\'];
        yield 'a percent sign' => ['pattern' => '/a%b/', 'subject' => 'a%b', 'label' => 'Literal: #37;'];
        yield 'a directive in a comment' => ['pattern' => '/(?#%%{init}%%)a/', 'subject' => 'a', 'label' => 'Comment: #37;#37;{init}#37;#37;'];
        yield 'an entity code in a callout' => ['pattern' => '/(?C"#quot;")a/', 'subject' => 'a', 'label' => 'Callout: (?C&quot;#35;quot;&quot;)'];
    }
}
