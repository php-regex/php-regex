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

use PHPRegex\Explain\HtmlExplainer;
use PHPRegex\Explain\TextExplainer;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExplainVisitorTest extends TestCase
{
    private Regex $regex;

    protected function setUp(): void
    {
        $this->regex = Regex::create();
    }

    #[Test]
    public function test_text_explain(): void
    {
        $regex = Regex::create();
        $ast = $regex->parse('/^a|b$/i');
        $visitor = new TextExplainer();

        $output = $ast->accept($visitor);

        $this->assertStringContainsString('Regex matches (with flags: i)', $output);
        $this->assertStringContainsString('EITHER', $output);
        $this->assertStringContainsString('Anchor: the start of the subject', $output);
        $this->assertStringContainsString('OR', $output);
    }

    #[Test]
    public function test_html_explain_escaping(): void
    {
        $regex = Regex::create();
        // The parser splits "<script>" into multiple literals: "<", "s", "c", ...
        $ast = $regex->parse('/<script>/');
        $visitor = new HtmlExplainer();

        $output = $ast->accept($visitor);

        // We check that special HTML characters are correctly escaped in the rendering
        $this->assertStringNotContainsString('<script>', $output);
        $this->assertStringContainsString('&lt;', $output);
        $this->assertStringContainsString('&gt;', $output);
    }

    #[Test]
    public function test_quantifier_formatting_simple_vs_complex(): void
    {
        // Simple: a* -> single line
        $ast = $this->regex->parse('/a*/');
        $text = $ast->accept(new TextExplainer());
        $html = $ast->accept(new HtmlExplainer());

        $this->assertStringNotContainsString('Quantified group', $text); // Simple format
        $this->assertStringContainsString('</span>, zero or more times</li>', $html); // In the item of the literal

        // Complex: (a|b)* -> multi line block
        $ast = $this->regex->parse('/(a|b)*/');
        $text = $ast->accept(new TextExplainer());
        $html = $ast->accept(new HtmlExplainer());

        $this->assertStringContainsString('Quantified group, zero or more times', $text);
        $this->assertStringContainsString('<li><strong>Quantified group, zero or more times:', $html); // Wrapped
    }

    #[Test]
    public function test_conditional_no_else_branch(): void
    {
        // (?(1)a) -> No else branch
        $ast = $this->regex->parse('/(?(1)a)/');
        $text = $ast->accept(new TextExplainer());
        $html = $ast->accept(new HtmlExplainer());

        $this->assertStringNotContainsString('ELSE:', $text);
        $this->assertStringNotContainsString('ELSE:', $html);
    }

    #[Test]
    public function test_subroutine_references(): void
    {
        // (?0), (?R), (?1)
        $ast = $this->regex->parse('/(?R)(?1)/');
        $text = $ast->accept(new TextExplainer());

        $this->assertStringContainsString('recurses to the entire pattern', $text);
        $this->assertStringContainsString('calls group 1', $text);
    }

    /**
     * A relative call counts its group from where it stands: "(?-1)" after
     * "(a)(b)" calls the "b" group, "(?+1)" the next group opened.
     */
    #[Test]
    public function test_a_relative_subroutine_names_the_group_it_counts_to(): void
    {
        $this->assertSame(1, preg_match('/^(a)(b)(?-1)$/', 'abb'));
        $this->assertSame(0, preg_match('/^(a)(b)(?-1)$/', 'aba'));
        $this->assertSame(1, preg_match('/^(?+1)(a)(b)$/', 'aab'));
        $this->assertSame(1, preg_match('/^(a)(b)\g<-2>$/', 'aba'));

        $text = (string) $this->regex->parse('/(a)(b)(?-1)(?+1)(c)\g<-2>/')->accept(new TextExplainer());

        $this->assertStringContainsString('Subroutine Call: calls the group 1 back from here', $text);
        $this->assertStringContainsString('Subroutine Call: calls the group 1 ahead of here', $text);
        $this->assertStringContainsString('Subroutine Call: calls the group 2 back from here', $text);
        $this->assertStringNotContainsString('group -', $text);
        $this->assertStringNotContainsString('group +', $text);
    }

    /**
     * A call recurses where it stands inside the group it calls, which then
     * nests: "(a(?1)?b)" matches "aabb". Elsewhere it calls the group once,
     * as "(a)(?1)" matches "aa" and not "aaa".
     */
    #[Test]
    public function test_a_call_recurses_only_inside_the_group_it_calls(): void
    {
        $this->assertSame(1, preg_match('/^(a(?1)?b)$/', 'aabb'));
        $this->assertSame(1, preg_match('/^(?<n>a(?&n)?b)$/', 'aabb'));
        $this->assertSame(1, preg_match('/^(a)(?1)$/', 'aa'));
        $this->assertSame(0, preg_match('/^(a)(?1)$/', 'aaa'));
        $this->assertSame(1, preg_match('/^(x(a(?-1)?b))$/', 'xaabb'));

        $this->assertStringContainsString('Subroutine Call: recurses to group 1', (string) $this->regex->parse('/(a(?1)?b)/')->accept(new TextExplainer()));
        $this->assertStringContainsString('Subroutine Call: recurses to group n', (string) $this->regex->parse('/(?<n>a(?&n)?b)/')->accept(new TextExplainer()));
        $this->assertStringContainsString('Subroutine Call: recurses to the group 1 back from here', (string) $this->regex->parse('/(x(a(?-1)?b))/')->accept(new TextExplainer()));
        $this->assertStringContainsString('Subroutine Call: calls group 1', (string) $this->regex->parse('/(a)(?1)/')->accept(new TextExplainer()));
        // Inside group 1, a call to group 2 is no recursion.
        $this->assertStringContainsString('Subroutine Call: calls group 2', (string) $this->regex->parse('/(a(?2))(b)/')->accept(new TextExplainer()));
        $this->assertStringContainsString('Subroutine Call: recurses to the entire pattern', (string) $this->regex->parse('/a(?R)?/')->accept(new TextExplainer()));
    }

    #[Test]
    public function test_all_char_types_explanation(): void
    {
        // \d \D \s \S \w \W \v \V \h \H \R
        $ast = $this->regex->parse('/\d\D\s\S\w\W\v\V\h\H\R/');
        $text = $ast->accept(new TextExplainer());

        $this->assertStringContainsString('digit', $text);
        $this->assertStringContainsString('non-digit', $text);
        $this->assertStringContainsString('whitespace', $text);
        $this->assertStringContainsString('vertical', $text);
        $this->assertStringContainsString('horizontal', $text);
    }
}
