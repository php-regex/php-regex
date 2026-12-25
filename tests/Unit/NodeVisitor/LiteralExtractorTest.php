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

use PHPRegex\Parser\Analysis\LiteralExtractor;
use PHPRegex\Parser\Analysis\LiteralSet;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LiteralExtractorTest extends TestCase
{
    use PcreGates;

    /**
     * The patterns an older PCRE2 refuses.
     */
    private const VERIFIED_FROM = [
        '10.45' => [
            '/(*UTF)(*TURKISH_CASING)(?i)^info/', '/(*TURKISH_CASING)^info/iu', '/(*TURKISH_CASING)^INFO/iu',
            '/(*TURKISH_CASING)[xi]nfo/iu', '/(*TURKISH_CASING)^info/u', '/(*TURKISH_CASING)^abc/iu',
        ],
    ];

    private LiteralExtractor $visitor;

    private Regex $regexService;

    protected function setUp(): void
    {
        $this->visitor = new LiteralExtractor();
        $this->regexService = Regex::create();
    }

    #[Test]
    public function test_visit_regex_case_sensitive(): void
    {
        $ast = $this->regexService->parse('/abc/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertContains('abc', $result->prefixes);
    }

    #[Test]
    public function test_visit_regex_case_insensitive(): void
    {
        $ast = $this->regexService->parse('/abc/i');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertContains('abc', $result->prefixes);
        $this->assertContains('ABC', $result->prefixes);
    }

    #[Test]
    public function test_visit_alternation_common_literals(): void
    {
        $ast = $this->regexService->parse('/foo|bar/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertNotEmpty($result->prefixes);
    }

    #[Test]
    public function test_visit_alternation_with_common_prefix(): void
    {
        $ast = $this->regexService->parse('/pre|pre/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertContains('pre', $result->prefixes);
    }

    #[Test]
    public function test_visit_sequence_concatenation(): void
    {
        $ast = $this->regexService->parse('/abc/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('abc', $result->prefixes);
    }

    #[Test]
    public function test_visit_sequence_empty(): void
    {
        $sequence = new SequenceNode([], 0, 0);
        $result = $this->visitor->visitSequence($sequence);

        $this->assertEquals(LiteralSet::fromString(''), $result);
    }

    #[Test]
    public function test_visit_group_without_flags(): void
    {
        $ast = $this->regexService->parse('/(abc)/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('abc', $result->prefixes);
    }

    #[Test]
    public function test_visit_group_with_inline_i_flag(): void
    {
        $ast = $this->regexService->parse('/(?i:abc)/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('abc', $result->prefixes);
        $this->assertContains('ABC', $result->prefixes);
    }

    #[Test]
    public function test_visit_group_with_inline_minus_i_flag(): void
    {
        $ast = $this->regexService->parse('/(?-i:abc)/i');
        $result = $ast->accept($this->visitor);

        $this->assertContains('abc', $result->prefixes);
        $this->assertNotContains('ABC', $result->prefixes);
    }

    #[Test]
    public function test_visit_quantifier_exact_repeat(): void
    {
        $ast = $this->regexService->parse('/a{3}/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('aaa', $result->prefixes);
    }

    #[Test]
    public function test_visit_quantifier_exact_zero(): void
    {
        $ast = $this->regexService->parse('/a{0}/');
        $result = $ast->accept($this->visitor);

        $this->assertEquals(LiteralSet::fromString(''), $result);
    }

    #[Test]
    public function test_visit_quantifier_plus(): void
    {
        $ast = $this->regexService->parse('/a+/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('a', $result->prefixes);
        $this->assertEmpty($result->suffixes);
        $this->assertFalse($result->complete);
    }

    #[Test]
    public function test_visit_quantifier_star(): void
    {
        $ast = $this->regexService->parse('/a*/');
        $result = $ast->accept($this->visitor);

        $this->assertEquals(LiteralSet::empty(), $result);
    }

    #[Test]
    public function test_visit_quantifier_question(): void
    {
        $ast = $this->regexService->parse('/a?/');
        $result = $ast->accept($this->visitor);

        $this->assertEquals(LiteralSet::empty(), $result);
    }

    #[Test]
    public function test_visit_char_class_simple_literal(): void
    {
        $ast = $this->regexService->parse('/[a]/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('a', $result->prefixes);
    }

    #[Test]
    public function test_visit_char_class_multiple_literals(): void
    {
        $ast = $this->regexService->parse('/[ab]/');
        $result = $ast->accept($this->visitor);

        $this->assertContains('a', $result->prefixes);
        $this->assertContains('b', $result->prefixes);
    }

    #[Test]
    public function test_visit_char_class_negated(): void
    {
        $ast = $this->regexService->parse('/[^a]/');
        $result = $ast->accept($this->visitor);

        $this->assertEquals(LiteralSet::empty(), $result);
    }

    #[Test]
    public function test_visit_char_class_with_range(): void
    {
        $ast = $this->regexService->parse('/[a-z]/');
        $result = $ast->accept($this->visitor);

        $this->assertEquals(LiteralSet::empty(), $result);
    }

    #[Test]
    public function test_expand_case_insensitive_short(): void
    {
        $ref = new \ReflectionClass($this->visitor);
        $method = $ref->getMethod('expandCaseInsensitive');

        $result = $method->invoke($this->visitor, 'a');

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertContains('a', $result->prefixes);
        $this->assertContains('A', $result->prefixes);
    }

    #[Test]
    public function test_expand_case_insensitive_too_long(): void
    {
        $ref = new \ReflectionClass($this->visitor);
        $method = $ref->getMethod('expandCaseInsensitive');

        $result = $method->invoke($this->visitor, 'abcdefghijk');

        $this->assertEquals(LiteralSet::empty(), $result);
    }

    #[Test]
    public function test_expand_case_insensitive_too_many_permutations(): void
    {
        $ref = new \ReflectionClass($this->visitor);
        $method = $ref->getMethod('expandCaseInsensitive');

        // 2^8 = 256, but MAX_LITERALS_COUNT is 128, so should be empty
        $result = $method->invoke($this->visitor, 'aaaaaaaa');

        $this->assertEquals(LiteralSet::empty(), $result);
    }

    /**
     * A start option decides what "i" takes past ASCII: in UTF mode "s" takes
     * the long s and "k" the Kelvin sign, and under Turkish rules "i" takes
     * the capital dotted I and "I" the small dotless i. A text that would
     * leave such a match out is no literal of the pattern.
     *
     * @param list<string> $prefixes what every match is known to start with, one or the other: "" says nothing
     */
    #[Test]
    #[DataProvider('provideStartOptionsThatChangeTheLetterCases')]
    public function test_a_start_option_that_changes_the_letter_cases_is_read(string $pattern, string $subject, array $prefixes): void
    {
        $this->requiresPcre2For($pattern, self::VERIFIED_FROM);
        $this->assertSame(1, preg_match($pattern, $subject));

        $result = $this->regexService->parse($pattern)->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertSame($prefixes, $result->prefixes);
        $this->assertNotSame([], array_filter($prefixes, static fn (string $prefix): bool => str_starts_with($subject, $prefix)), 'The match starts with one of them.');
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, prefixes: list<string>}>
     */
    public static function provideStartOptionsThatChangeTheLetterCases(): iterable
    {
        yield 'UTF, the long s' => ['pattern' => '/(*UTF)(?i)^stats/', 'subject' => 'ſtats', 'prefixes' => ['']];
        yield 'UTF8, the long s' => ['pattern' => '/(*UTF8)(?i)^stats/', 'subject' => 'ſtats', 'prefixes' => ['']];
        yield 'UTF8, the Kelvin sign' => ['pattern' => '/(*UTF8)^kelvin/i', 'subject' => "\u{212A}elvin", 'prefixes' => ['']];
        yield 'UTF8 after a limit' => ['pattern' => '/(*LIMIT_MATCH=1000)(*UTF8)^kelvin/i', 'subject' => "\u{212A}elvin", 'prefixes' => ['']];
        yield 'UTF8, a letter that takes no other' => ['pattern' => '/(*UTF8)^ab/i', 'subject' => 'aB', 'prefixes' => ['ab', 'aB', 'Ab', 'AB']];
        yield 'UTF8, as written' => ['pattern' => '/(*UTF8)^stats/', 'subject' => 'stats', 'prefixes' => ['stats']];
        yield 'Turkish rules, the capital dotted I' => ['pattern' => '/(*UTF)(*TURKISH_CASING)(?i)^info/', 'subject' => 'İnfo', 'prefixes' => ['']];
        yield 'Turkish rules under u, the capital dotted I' => ['pattern' => '/(*TURKISH_CASING)^info/iu', 'subject' => 'İnfo', 'prefixes' => ['']];
        yield 'Turkish rules under u, the small dotless i' => ['pattern' => '/(*TURKISH_CASING)^INFO/iu', 'subject' => 'ınfo', 'prefixes' => ['']];
        yield 'Turkish rules, a class' => ['pattern' => '/(*TURKISH_CASING)[xi]nfo/iu', 'subject' => 'İnfo', 'prefixes' => ['']];
        yield 'Turkish rules, as written' => ['pattern' => '/(*TURKISH_CASING)^info/u', 'subject' => 'info', 'prefixes' => ['info']];
        yield 'Turkish rules, letters they leave alone' => ['pattern' => '/(*TURKISH_CASING)^abc/iu', 'subject' => 'aBc', 'prefixes' => ['abc', 'abC', 'aBc', 'aBC', 'Abc', 'AbC', 'ABc', 'ABC']];
    }

    /**
     * "(?i)" holds to the end of the group it stands in; "(?i:)" and
     * "(?-i:)" hold for their body alone, which is empty: they change
     * nothing of what follows.
     *
     * @param list<string> $prefixes
     */
    #[Test]
    #[DataProvider('provideOptionsWithNoBody')]
    public function test_an_option_with_no_body_holds_for_what_follows_only_unscoped(string $pattern, string $taken, string $refused, array $prefixes): void
    {
        $this->assertSame([1, 0], [preg_match($pattern, $taken), preg_match($pattern, $refused)]);

        $result = $this->regexService->parse($pattern)->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
        $this->assertSame($prefixes, $result->prefixes);
        $this->assertNotSame([], array_filter($prefixes, static fn (string $prefix): bool => str_starts_with($taken, $prefix)), 'The match starts with one of them.');
    }

    /**
     * @return iterable<string, array{pattern: string, taken: string, refused: string, prefixes: list<string>}>
     */
    public static function provideOptionsWithNoBody(): iterable
    {
        yield 'taken off, scoped' => ['pattern' => '/(?i)^a(?-i:)b/', 'taken' => 'aB', 'refused' => 'ac', 'prefixes' => ['ab', 'aB', 'Ab', 'AB']];
        yield 'taken off, unscoped' => ['pattern' => '/(?i)^a(?-i)b/', 'taken' => 'Ab', 'refused' => 'aB', 'prefixes' => ['ab', 'Ab']];
        yield 'all taken off, scoped' => ['pattern' => '/(?i)^a(?^:)b/', 'taken' => 'aB', 'refused' => 'ac', 'prefixes' => ['ab', 'aB', 'Ab', 'AB']];
        yield 'all taken off, unscoped' => ['pattern' => '/(?i)^a(?^)b/', 'taken' => 'Ab', 'refused' => 'aB', 'prefixes' => ['ab', 'Ab']];
        yield 'set, scoped' => ['pattern' => '/^a(?i:)b/', 'taken' => 'ab', 'refused' => 'aB', 'prefixes' => ['ab']];
        yield 'set, unscoped' => ['pattern' => '/^a(?i)b/', 'taken' => 'aB', 'refused' => 'Ab', 'prefixes' => ['ab', 'aB']];
        yield 'one of two, scoped' => ['pattern' => '/(?i)^a(?s-i:)b/', 'taken' => 'AB', 'refused' => 'ac', 'prefixes' => ['ab', 'aB', 'Ab', 'AB']];
        yield 'taken off in a script run' => ['pattern' => '/(?i)^(*sr:(?-i)a)b/', 'taken' => 'aB', 'refused' => 'Ab', 'prefixes' => ['ab', 'aB']];
        yield 'set in an atomic script run' => ['pattern' => '/^(*asr:(?i)a)b/', 'taken' => 'Ab', 'refused' => 'aB', 'prefixes' => ['ab', 'Ab']];
    }

    #[Test]
    public function test_visit_assertion_via_regex(): void
    {
        $ast = $this->regexService->parse('/(?=a)b/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_keep_via_regex(): void
    {
        $ast = $this->regexService->parse('/a\\Kb/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_range_via_regex(): void
    {
        $ast = $this->regexService->parse('/[a-z]/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_backref_via_regex(): void
    {
        $ast = $this->regexService->parse('/(a)\\1/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_unicode_prop_via_regex(): void
    {
        $ast = $this->regexService->parse('/\\p{L}/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_posix_class_via_regex(): void
    {
        $ast = $this->regexService->parse('/[[:alpha:]]/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_comment_via_regex(): void
    {
        $ast = $this->regexService->parse('/(?#comment)abc/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_conditional_via_regex(): void
    {
        $ast = $this->regexService->parse('/(?(1)a|b)/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_subroutine_via_regex(): void
    {
        $ast = $this->regexService->parse('/(?<name>a)(?&name)/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_pcre_verb_via_regex(): void
    {
        $ast = $this->regexService->parse('/(*FAIL)abc/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_define_via_regex(): void
    {
        $ast = $this->regexService->parse('/(?(DEFINE)(?<name>a))b/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_limit_match_via_regex(): void
    {
        $ast = $this->regexService->parse('/(*LIMIT_MATCH=1)abc/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }

    #[Test]
    public function test_visit_callout_via_regex(): void
    {
        $ast = $this->regexService->parse('/(?C1)abc/');
        $result = $ast->accept($this->visitor);

        $this->assertInstanceOf(LiteralSet::class, $result);
    }
}
