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
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AsciiTreeRendererTest extends TestCase
{
    /**
     * PCRE takes any character but ")" in a verb's name, an ESC included:
     * the tree spells it out as the explanation does.
     */
    #[Test]
    #[DataProvider('provideVerbsWithControls')]
    public function test_verb_name_controls_are_escaped_before_rendering(string $pattern, string $line): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''), 'PCRE compiles the verb with its name.');

        $tree = Regex::create()->parse($pattern)->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString($line, $tree);
        $this->assertStringNotContainsString("\e", $tree);
    }

    /**
     * @return iterable<string, array{pattern: string, line: string}>
     */
    public static function provideVerbsWithControls(): iterable
    {
        yield 'a mark' => ['pattern' => "/(*MARK:\e[2J)a/", 'line' => 'PCREVerb (*MARK:\\x1B[2J)'];
        yield 'a bare mark' => ['pattern' => "/(*:\e]0;t\x07)a/", 'line' => 'PCREVerb (*MARK:\\x1B]0;t\\x07)'];
        yield 'a skip' => ['pattern' => "/(*SKIP:\e)a|b/", 'line' => 'PCREVerb (*SKIP:\\x1B)'];
        yield 'an accept' => ['pattern' => "/a(*ACCEPT:\e)/", 'line' => 'PCREVerb (*ACCEPT:\\x1B)'];
    }

    #[Test]
    public function test_callout_controls_are_escaped_before_rendering(): void
    {
        $pattern = "/(?C\"é\x1B[2J\r\n\t\x07\x7F\u{009B}\u{202E}\\path\")/u";
        $this->assertSame(1, preg_match($pattern, ''));
        $ast = Regex::create()->parse($pattern);

        $this->assertSame(
            "Regex (flags: u)\n\\-- Callout (?C\"é\\x1B[2J\\r\\n\\t\\x07\\x7F\\x{9B}\\x{202E}\\\\path\")",
            $ast->accept(new AsciiTreeRenderer()),
        );
    }

    #[Test]
    public function test_diagram_renders_basic_tree(): void
    {
        $ast = Regex::create()->parse('/^a+$/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $expected = <<<'TEXT'
            Regex
            \-- Sequence
                |-- Anchor (^)
                |-- Quantifier (+, greedy)
                |   \-- Literal ('a')
                \-- Anchor ($)
            TEXT;

        $this->assertSame($expected, $diagram);
    }

    #[Test]
    public function test_diagram_with_flags(): void
    {
        $ast = Regex::create()->parse('/^a+$/im');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Regex (flags: im)', $diagram);
        $this->assertStringContainsString('Anchor (^)', $diagram);
    }

    #[Test]
    public function test_diagram_with_alternation(): void
    {
        $ast = Regex::create()->parse('/a|b|c/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Alternation', $diagram);
        $this->assertStringContainsString('Literal', $diagram);
    }

    #[Test]
    public function test_diagram_with_named_group(): void
    {
        $ast = Regex::create()->parse('/(?<name>abc)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (named) name="name"', $diagram);
    }

    #[Test]
    public function test_diagram_with_inline_flags_group(): void
    {
        $ast = Regex::create()->parse('/(?im:abc)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (inline flags) flags="im"', $diagram);
    }

    #[Test]
    public function test_diagram_with_lookahead(): void
    {
        $ast = Regex::create()->parse('/a(?=b)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (positive lookahead)', $diagram);
    }

    #[Test]
    public function test_diagram_with_negative_lookahead(): void
    {
        $ast = Regex::create()->parse('/a(?!b)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (negative lookahead)', $diagram);
    }

    #[Test]
    public function test_diagram_with_lookbehind(): void
    {
        $ast = Regex::create()->parse('/(?<=a)b/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (positive lookbehind)', $diagram);
    }

    #[Test]
    public function test_diagram_with_negative_lookbehind(): void
    {
        $ast = Regex::create()->parse('/(?<!a)b/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (negative lookbehind)', $diagram);
    }

    #[Test]
    public function test_diagram_with_atomic_group(): void
    {
        $ast = Regex::create()->parse('/(?>abc)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (atomic)', $diagram);
    }

    #[Test]
    public function test_diagram_with_branch_reset(): void
    {
        $ast = Regex::create()->parse('/(?|a|b)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Group (branch reset)', $diagram);
    }

    #[Test]
    public function test_diagram_with_char_class(): void
    {
        $ast = Regex::create()->parse('/[abc]/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('CharClass', $diagram);
    }

    #[Test]
    public function test_diagram_with_negated_char_class(): void
    {
        $ast = Regex::create()->parse('/[^abc]/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('CharClass (negated)', $diagram);
    }

    #[Test]
    public function test_diagram_with_range(): void
    {
        $ast = Regex::create()->parse('/[a-z]/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Range', $diagram);
    }

    #[Test]
    public function test_diagram_with_backref(): void
    {
        $ast = Regex::create()->parse('/(a)\1/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Backref (\\1)', $diagram);
    }

    #[Test]
    public function test_diagram_reads_ampersands_as_class_members(): void
    {
        // PHP has no class intersection: "[a&&[b-z]" is one class holding
        // "&" and "[", and preg_match() finds "&]".
        $ast = Regex::create()->parse('/[a&&[b-z]]/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringNotContainsString('ClassOperation', $diagram);
        $this->assertStringContainsString("Literal ('&')", $diagram);
        $this->assertStringContainsString("Literal ('[')", $diagram);
    }

    #[Test]
    public function test_diagram_with_control_char(): void
    {
        $ast = Regex::create()->parse('/\\cM/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('ControlChar (\\cM)', $diagram);
    }

    #[Test]
    public function test_diagram_with_script_run(): void
    {
        $ast = Regex::create()->parse('/(*script_run:abc)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('ScriptRun (abc)', $diagram);
    }

    #[Test]
    public function test_diagram_with_version_condition(): void
    {
        $ast = Regex::create()->parse('/(?(VERSION>=1.0)a|b)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('VersionCondition (>= 1.0)', $diagram);
    }

    #[Test]
    public function test_diagram_with_unicode_prop(): void
    {
        $ast = Regex::create()->parse('/\\p{Letter}/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('UnicodeProperty (\\p{Letter})', $diagram);
    }

    #[Test]
    public function test_diagram_with_posix_class(): void
    {
        $ast = Regex::create()->parse('/[[:alpha:]]/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('PosixClass ([:alpha:])', $diagram);
    }

    #[Test]
    public function test_diagram_with_comment(): void
    {
        $ast = Regex::create()->parse('/(?#comment)a/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Comment', $diagram);
    }

    #[Test]
    public function test_diagram_with_conditional(): void
    {
        $ast = Regex::create()->parse('/(?(a)x|y)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Conditional', $diagram);
    }

    #[Test]
    public function test_diagram_with_subroutine(): void
    {
        $ast = Regex::create()->parse('/(a)(?1)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Subroutine (1)', $diagram);
    }

    #[Test]
    public function test_diagram_with_pcre_verb(): void
    {
        $ast = Regex::create()->parse('/(*PRUNE)a/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('PCREVerb (*PRUNE)', $diagram);
    }

    #[Test]
    public function test_diagram_with_define(): void
    {
        $ast = Regex::create()->parse('/(?(DEFINE)(?P<name>abc))/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Define', $diagram);
    }

    #[Test]
    public function test_diagram_with_limit_match(): void
    {
        $ast = Regex::create()->parse('/(*LIMIT_MATCH=100)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('LimitMatch (*LIMIT_MATCH=100)', $diagram);
    }

    #[Test]
    public function test_diagram_with_callout_no_identifier(): void
    {
        $ast = Regex::create()->parse('/(?C)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Callout (?C)', $diagram);
    }

    #[Test]
    public function test_diagram_with_callout_string_identifier(): void
    {
        $ast = Regex::create()->parse('/(?C"test")/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Callout (?C"test")', $diagram);
        // The label spells the callout as written: it compiles, and matches
        // as the pattern does.
        $this->assertSame(1, preg_match('/^(?C"test")a$/', 'a'));
        $this->assertSame(0, preg_match('/^(?C"test")a$/', 'b'));
    }

    #[Test]
    public function test_diagram_with_callout_numeric_identifier(): void
    {
        $ast = Regex::create()->parse('/(?C123)/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Callout (?C123)', $diagram);
    }

    #[Test]
    public function test_diagram_with_keep(): void
    {
        $ast = Regex::create()->parse('/a\\Kb/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Keep (\\K)', $diagram);
    }

    #[Test]
    public function test_diagram_with_assertion(): void
    {
        $ast = Regex::create()->parse('/\\bword\\b/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Assertion (\\b)', $diagram);
    }

    #[Test]
    public function test_diagram_with_unicode_escape(): void
    {
        $ast = Regex::create()->parse('/\\x{20AC}/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('CharLiteral (\\x{20AC})', $diagram);
    }

    #[Test]
    public function test_diagram_with_dot(): void
    {
        $ast = Regex::create()->parse('/a.b/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Dot (.)', $diagram);
    }

    #[Test]
    public function test_diagram_with_quantifiers(): void
    {
        $ast = Regex::create()->parse('/a* b+ c? d{3} e{2,5} f{2,}/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Quantifier (*, greedy)', $diagram);
        $this->assertStringContainsString('Quantifier (+, greedy)', $diagram);
        $this->assertStringContainsString('Quantifier (?, greedy)', $diagram);
        $this->assertStringContainsString('Quantifier ({3}, greedy)', $diagram);
        $this->assertStringContainsString('Quantifier ({2,5}, greedy)', $diagram);
        $this->assertStringContainsString('Quantifier ({2,}, greedy)', $diagram);
    }

    /**
     * Under U a quantifier swaps its greed: the tree says how it reads, as
     * the match the engine finds shows.
     */
    #[Test]
    #[DataProvider('provideQuantifiersUnderUngreedy')]
    public function test_a_quantifier_is_labelled_with_the_greed_it_reads_under_u(string $pattern, string $line, string $match): void
    {
        $this->assertSame(1, preg_match($pattern, 'baaa', $matches), $pattern);
        $this->assertSame($match, $matches[0], $pattern);

        $tree = Regex::create()->parse($pattern)->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString($line, $tree);
    }

    /**
     * @return iterable<string, array{pattern: string, line: string, match: string}>
     */
    public static function provideQuantifiersUnderUngreedy(): iterable
    {
        yield 'a greedy spelling under U' => ['pattern' => '/a+/U', 'line' => 'Quantifier (+, lazy)', 'match' => 'a'];
        yield 'a lazy spelling under U' => ['pattern' => '/a+?/U', 'line' => 'Quantifier (+, greedy)', 'match' => 'aaa'];
        yield 'a possessive spelling under U' => ['pattern' => '/a++/U', 'line' => 'Quantifier (+, possessive)', 'match' => 'aaa'];
        yield 'after an inline U' => ['pattern' => '/(?U)a+/', 'line' => 'Quantifier (+, lazy)', 'match' => 'a'];
        yield 'after a group U ends' => ['pattern' => '/(?U:b)a+/', 'line' => 'Quantifier (+, greedy)', 'match' => 'baaa'];
        yield 'after a bare U in a group' => ['pattern' => '/(?:(?U))a+/', 'line' => 'Quantifier (+, greedy)', 'match' => 'aaa'];
        yield 'after a bare U in a conditional' => ['pattern' => '/(?(?=b)(?U)b)a+/', 'line' => 'Quantifier (+, greedy)', 'match' => 'baaa'];
        yield 'after U is turned off' => ['pattern' => '/(?-U)a+/U', 'line' => 'Quantifier (+, greedy)', 'match' => 'aaa'];
        // A caret turns i, m, n, s and x off, not U.
        yield 'after a caret' => ['pattern' => '/(?^)a+/U', 'line' => 'Quantifier (+, lazy)', 'match' => 'a'];
    }

    #[Test]
    public function test_diagram_with_lazy_quantifiers(): void
    {
        $ast = Regex::create()->parse('/a*? b+?/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Quantifier (*, lazy)', $diagram);
        $this->assertStringContainsString('Quantifier (+, lazy)', $diagram);
    }

    #[Test]
    public function test_diagram_with_possessive_quantifiers(): void
    {
        $ast = Regex::create()->parse('/a*+ b++/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Quantifier (*, possessive)', $diagram);
        $this->assertStringContainsString('Quantifier (+, possessive)', $diagram);
    }

    #[Test]
    public function test_diagram_complex_nested_structure(): void
    {
        $ast = Regex::create()->parse('/^(?:a|(?:b|c))+$/');
        $diagram = $ast->accept(new AsciiTreeRenderer());

        $this->assertStringContainsString('Regex', $diagram);
        $this->assertStringContainsString('Anchor (^)', $diagram);
        $this->assertStringContainsString('Group (non-capturing)', $diagram);
        $this->assertStringContainsString('Alternation', $diagram);
        $this->assertStringContainsString('Anchor ($)', $diagram);
    }
}
