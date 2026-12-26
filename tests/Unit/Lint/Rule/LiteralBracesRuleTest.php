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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\LiteralBracesRule;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Braces meant as a quantifier that PCRE reads as text: "\d{1-3}".
 */
final class LiteralBracesRuleTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * @param string $twice a subject the quantifier would match
     * @param string $text  a subject that spells the braces
     */
    #[Test]
    #[DataProvider('provideBracesThatAreNoQuantifier')]
    public function test_braces_that_are_no_quantifier_are_reported(string $pattern, string $twice, string $text, string $braces, int $offset, string $quantifier): void
    {
        $this->assertSame(0, preg_match($pattern, $twice), 'Oracle: nothing is repeated.');
        $this->assertSame(1, preg_match($pattern, $text), 'Oracle: the braces match themselves.');
        $this->assertSame(1, preg_match(str_replace($braces, $quantifier, $pattern), $twice), 'Oracle: the quantifier repeats.');

        $violations = $this->violationsFor($pattern);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Braces "%s" at offset %d are no quantifier: PCRE reads them as text.', $braces, $offset), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($braces), $violations[0]->end);
        $this->assertSame(\sprintf('Write "%s" to repeat, or "\%s" to match the text.', $quantifier, $braces), $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, twice: string, text: string, braces: string, offset: int, quantifier: string}>
     */
    public static function provideBracesThatAreNoQuantifier(): iterable
    {
        yield 'a dash' => ['pattern' => '/^\d{1-3}$/', 'twice' => '12', 'text' => '1{1-3}', 'braces' => '{1-3}', 'offset' => 3, 'quantifier' => '{1,3}'];
        yield 'a dot' => ['pattern' => '/^\w{2.4}$/', 'twice' => 'abc', 'text' => 'a{2.4}', 'braces' => '{2.4}', 'offset' => 3, 'quantifier' => '{2,4}'];
        yield 'two dots' => ['pattern' => '/^[a-z]{2..4}$/', 'twice' => 'abc', 'text' => 'a{2..4}', 'braces' => '{2..4}', 'offset' => 6, 'quantifier' => '{2,4}'];
        yield 'a semicolon' => ['pattern' => '/^(?:ab){1;2}$/', 'twice' => 'abab', 'text' => 'ab{1;2}', 'braces' => '{1;2}', 'offset' => 7, 'quantifier' => '{1,2}'];
        yield 'after a dot' => ['pattern' => '/^.{1-3}$/', 'twice' => 'ab', 'text' => 'a{1-3}', 'braces' => '{1-3}', 'offset' => 2, 'quantifier' => '{1,3}'];
        yield 'after a property' => ['pattern' => '/^\p{L}{1-3}$/u', 'twice' => 'ab', 'text' => 'a{1-3}', 'braces' => '{1-3}', 'offset' => 6, 'quantifier' => '{1,3}'];
        yield 'counts of two digits' => ['pattern' => '/^\d{10-12}$/', 'twice' => '12345678901', 'text' => '1{10-12}', 'braces' => '{10-12}', 'offset' => 3, 'quantifier' => '{10,12}'];
        yield 'as many as PCRE counts' => ['pattern' => '/^\d{1-65535}$/', 'twice' => '12', 'text' => '1{1-65535}', 'braces' => '{1-65535}', 'offset' => 3, 'quantifier' => '{1,65535}'];
        yield 'a group repeated up to a thousand times' => ['pattern' => '/^(?:\w[a-z]){1-999}$/', 'twice' => 'abab', 'text' => 'ab{1-999}', 'braces' => '{1-999}', 'offset' => 12, 'quantifier' => '{1,999}'];
        yield 'a group repeated more than that' => ['pattern' => '/^(ab){1000-2000}$/', 'twice' => str_repeat('ab', 1_000), 'text' => 'ab{1000-2000}', 'braces' => '{1000-2000}', 'offset' => 5, 'quantifier' => '{1000,2000}'];
        yield 'more than PCRE counts' => ['pattern' => '/^\d{1-99999}$/', 'twice' => '12', 'text' => '1{1-99999}', 'braces' => '{1-99999}', 'offset' => 3, 'quantifier' => '{1,}'];
    }

    #[Test]
    public function test_a_count_the_quantifier_cannot_hold_is_not_suggested(): void
    {
        $this->assertFalse(EngineProbe::compiles('/\d{1,99999}/'), 'Oracle: PCRE2 counts to 65535.');
        $this->assertFalse(EngineProbe::compiles('/(?:ab){1,9999}/'), 'Oracle: the repeated group is too large.');
        $this->assertSame(1, preg_match('/^\d\{1-99999}$/', '1{1-99999}'), 'Oracle: the escaped braces match the text.');

        $this->assertSame('Write "{1,}" to repeat, or "\{1-99999}" to match the text.', $this->violationsFor('/\d{1-99999}/')[0]->hint);
        $this->assertSame([], $this->violationsFor('/\d\{1-99999}/'));
    }

    #[Test]
    #[DataProvider('provideCountsPcreRefuses')]
    public function test_a_count_pcre_refuses_there_was_never_meant_as_one(string $pattern, string $repeated): void
    {
        $this->assertTrue(EngineProbe::compiles($pattern), 'Oracle: the braces are text.');
        $this->assertFalse(EngineProbe::compiles($repeated), 'Oracle: PCRE2 refuses the quantifier.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, repeated: string}>
     */
    public static function provideCountsPcreRefuses(): iterable
    {
        yield 'a group of two classes' => ['pattern' => '/([a-z][0-9]){1-999}/', 'repeated' => '/([a-z][0-9]){1,999}/'];
        yield 'a group that repeats another' => ['pattern' => '/(?:(?:ab){1,100}c){1-100}/', 'repeated' => '/(?:(?:ab){1,100}c){1,100}/'];
        yield 'a group repeated thousands of times' => ['pattern' => '/(?:ab){1-9999}/', 'repeated' => '/(?:ab){1,9999}/'];
        yield 'a lookbehind past what it may read' => ['pattern' => '/(?<=\d{1-300})x/', 'repeated' => '/(?<=\d{1,300})x/'];
        yield 'a group of a lookbehind past what it may read' => ['pattern' => '/(?<=(?:ab){1-200})x/', 'repeated' => '/(?<=(?:ab){1,200})x/'];
    }

    /**
     * A lookbehind reads a repeat from PCRE2 10.43.
     */
    #[Test]
    public function test_a_count_in_a_lookbehind_is_judged_for_the_target(): void
    {
        $this->assertSame([0, 1], [preg_match('/(?<=\d{1-3})x/', '12x'), preg_match('/(?<=\d{1-3})x/', '1{1-3}x')], 'Oracle: the braces are text.');

        $this->assertSame([], $this->violationsFor('/(?<=\d{1-3})x/', new PcreTarget(80300, '10.42')));

        $this->requiresCompile('/(?<=\d{1,3})x/');
        $this->assertSame(1, preg_match('/(?<=\d{1,3})x/', '12x'));
        $this->assertCount(1, $this->violationsFor('/(?<=\d{1-3})x/', new PcreTarget(80400, '10.44')));
    }

    /**
     * A group a lookbehind calls or refers to is read in the lookbehind as
     * well.
     */
    #[Test]
    public function test_a_count_in_a_group_a_lookbehind_calls_is_judged_for_the_target(): void
    {
        $pattern = '/(\d{1-3})(?<=(?1))x/';
        $this->assertSame([0, 1], [preg_match($pattern, '12x'), preg_match($pattern, '1{1-3}x')], 'Oracle: the braces are text.');

        $this->assertSame([], $this->violationsFor($pattern, new PcreTarget(80200, '10.40')));

        $this->requiresCompile('/(\d{1,3})(?<=(?1))x/');
        $this->assertSame(1, preg_match('/(\d{1,3})(?<=(?1))x/', '12x'));
        $this->assertCount(1, $this->violationsFor($pattern, new PcreTarget(80400, '10.44')));
    }

    /**
     * The PCRE2 that runs may be older than the target's, and refuse the
     * pattern as it is written.
     */
    #[Test]
    public function test_a_count_beside_what_only_the_target_reads_is_reported(): void
    {
        $pattern = '/^(a+)(*scs:(1)a)\d{1-3}$/';
        if (EngineProbe::compiles($pattern)) {
            $this->assertSame([0, 1], [preg_match($pattern, 'a12'), preg_match($pattern, 'a1{1-3}')], 'Oracle: the braces are text.');
            $this->assertSame(1, preg_match('/^(a+)(*scs:(1)a)\d{1,3}$/', 'a12'), 'Oracle: the quantifier repeats.');
        }

        $violations = $this->violationsFor($pattern, new PcreTarget(80500, '10.46'));

        $this->assertCount(1, $violations);
        $this->assertSame(18, $violations[0]->offset);

        $this->requiresCompile($pattern);
    }

    /**
     * The comma of the quantifier would end a pattern between commas.
     */
    #[Test]
    public function test_a_pattern_between_commas_is_told_to_change_its_delimiter(): void
    {
        $this->assertSame([0, 1], [preg_match(',^\d{1-3}$,', '12'), preg_match(',^\d{1-3}$,', '1{1-3}')], 'Oracle: the braces are text.');
        $this->assertFalse(EngineProbe::compiles(',^\d{1,3}$,'), 'Oracle: PHP ends the pattern on the comma.');
        $this->assertSame([1, 1], [preg_match('~^\d{1,3}$~', '12'), preg_match(',^\d\{1-3}$,', '1{1-3}')], 'Oracle: what the hint writes.');

        $violations = $this->violationsFor(',^\d{1-3}$,');

        $this->assertCount(1, $violations);
        $this->assertSame('Write "{1,3}" to repeat, between other delimiters than ",", or "\{1-3}" to match the text.', $violations[0]->hint);

        // What delimits the pattern with its quantifier may be in it.
        foreach (["\x01", "[\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16#~%!@;]"] as $held) {
            $pattern = ',^'.$held.'\d{1-3}$,';
            $this->assertSame([0, 1], [preg_match($pattern, "\x0112"), preg_match($pattern, "\x011{1-3}")], 'Oracle: the braces are text.');
            $this->assertCount(1, $this->violationsFor($pattern));
        }
    }

    /**
     * PHP counts the braces of a pattern between braces, and skips the
     * escaped ones: "\{" alone leaves its "}" to end the pattern.
     */
    #[Test]
    public function test_a_pattern_between_braces_is_told_to_escape_both(): void
    {
        $this->assertSame([0, 1], [preg_match('{^\d{1-3}$}', '12'), preg_match('{^\d{1-3}$}', '1{1-3}')], 'Oracle: the braces are text.');
        $this->assertFalse(EngineProbe::compiles('{^\d\{1-3}$}'), 'Oracle: PHP ends the pattern on the brace.');
        $this->assertSame([1, 1], [preg_match('{^\d{1,3}$}', '12'), preg_match('{^\d\{1-3\}$}', '1{1-3}')], 'Oracle: what the hint writes.');

        $violations = $this->violationsFor('{^\d{1-3}$}');

        $this->assertCount(1, $violations);
        $this->assertSame('Write "{1,3}" to repeat, or "\{1-3\}" to match the text.', $violations[0]->hint);
    }

    /**
     * The quantifier is tried for the first eight braces, and nothing is
     * read of the pattern for those past them: each looked for another
     * delimiter in the whole of it. Tried in a pattern this long, past the
     * 100,000 bytes the parser reads by default, it is refused at once.
     */
    #[Test]
    public function test_the_braces_of_a_long_pattern_between_commas_are_read_in_linear_time(): void
    {
        $this->assertSame([0, 1], [preg_match(',^\d{1-3}(?#c)$,', '12'), preg_match(',^\d{1-3}(?#c)$,', '1{1-3}')], 'Oracle: the braces are text.');

        // Parsed before: only the reading of the rule is timed.
        $tree = Regex::create(['cache' => null, 'max_pattern_length' => 2_000_000])->parse(','.str_repeat('\d{1-3}', 4 * 2000).'(?#'.str_repeat('c', 1_900_000).'),');
        $linter = new PatternLinter(rules: ['quantifier.literalBraces' => true] + array_fill_keys(RuleCatalog::lintRuleIds(), false));
        $this->assertCount(1, $linter->analyze(Regex::create()->parse(',\d{1-3},')));

        $this->assertLinearTime(static function () use ($tree, $linter): void {
            $tree->accept($linter);
        }, 2000, 'Braces between commas');
    }

    /**
     * The optimizer gives a tree of its own, which no text was read from.
     */
    #[Test]
    public function test_a_tree_without_its_source_is_read(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[0-9]{1-3}$/', '12'), preg_match('/^[0-9]{1-3}$/', '1{1-3}')], 'Oracle: the braces are text.');
        $rewritten = Regex::create()->parse('/[0-9]{1-3}/')->accept(new Modernizer());
        $this->assertInstanceOf(RegexNode::class, $rewritten);
        $this->assertNull($rewritten->source);

        $this->assertNotContains(LiteralBracesRule::ID, array_column((new PatternLinter())->analyze($rewritten), 'id'));
    }

    #[Test]
    #[DataProvider('provideOtherBraces')]
    public function test_other_braces_are_not_reported(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: what the pattern matches.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideOtherBraces(): iterable
    {
        yield 'a quantifier' => ['pattern' => '/\d{1,3}/', 'subject' => '12'];
        yield 'one count' => ['pattern' => '/\d{3}/', 'subject' => '123'];
        yield 'an escaped brace' => ['pattern' => '/\d\{1-3}/', 'subject' => '1{1-3}'];
        yield 'after a letter' => ['pattern' => '/a{1-3}/', 'subject' => 'a{1-3}'];
        yield 'at the start' => ['pattern' => '/{1-3}/', 'subject' => '{1-3}'];
        yield 'after a space' => ['pattern' => '/\d {1-3}/', 'subject' => '1 {1-3}'];
        yield 'after a quantifier' => ['pattern' => '/\d+{1-3}/', 'subject' => '12{1-3}'];
        yield 'after an anchor' => ['pattern' => '/^{1-3}/', 'subject' => '{1-3}'];
        yield 'after an assertion' => ['pattern' => '/(?=\{){1-3}/', 'subject' => '{1-3}'];
        yield 'after an option setting' => ['pattern' => '/(?i){1-3}/', 'subject' => '{1-3}'];
        yield 'after an empty group' => ['pattern' => '/(?:){1-3}/', 'subject' => '{1-3}'];
        yield 'a placeholder' => ['pattern' => '/\w{0:1}/', 'subject' => 'a{0:1}'];
        yield 'counts that go down' => ['pattern' => '/\d{3-1}/', 'subject' => '1{3-1}'];
        yield 'a word' => ['pattern' => '/\w{a-b}/', 'subject' => 'a{a-b}'];
        yield 'one count and a dash' => ['pattern' => '/\d{1-}/', 'subject' => '1{1-}'];
        yield 'nothing' => ['pattern' => '/\d{}/', 'subject' => '1{}'];
        yield 'in a class' => ['pattern' => '/[\d{1-3}]/', 'subject' => '}'];
        yield 'counts another version reads' => ['pattern' => '/\d{1, 3}/', 'subject' => '1{1, 3}'];
        yield 'no count PCRE reads' => ['pattern' => '/\d{70000-99999}/', 'subject' => '1{70000-99999}'];
    }

    /**
     * @return list<RuleViolation>
     */
    private function violationsFor(string $pattern, ?PcreTarget $target = null): array
    {
        $target ??= PcreTarget::runtime();

        return array_values(array_filter(
            (new PatternLinter($target))->analyze(Regex::create()->withTarget($target)->parse($pattern)),
            static fn (RuleViolation $violation): bool => LiteralBracesRule::ID === $violation->id,
        ));
    }
}
