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
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Braces meant as a quantifier that PCRE reads as text: "\d{1-3}".
 */
final class LiteralBracesRuleTest extends TestCase
{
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
     * @return iterable<string, array{string, string, string, string, int, string}>
     */
    public static function provideBracesThatAreNoQuantifier(): iterable
    {
        yield 'a dash' => ['/^\d{1-3}$/', '12', '1{1-3}', '{1-3}', 3, '{1,3}'];
        yield 'a dot' => ['/^\w{2.4}$/', 'abc', 'a{2.4}', '{2.4}', 3, '{2,4}'];
        yield 'two dots' => ['/^[a-z]{2..4}$/', 'abc', 'a{2..4}', '{2..4}', 6, '{2,4}'];
        yield 'a semicolon' => ['/^(?:ab){1;2}$/', 'abab', 'ab{1;2}', '{1;2}', 7, '{1,2}'];
        yield 'after a dot' => ['/^.{1-3}$/', 'ab', 'a{1-3}', '{1-3}', 2, '{1,3}'];
        yield 'after a property' => ['/^\p{L}{1-3}$/u', 'ab', 'a{1-3}', '{1-3}', 6, '{1,3}'];
        yield 'counts of two digits' => ['/^\d{10-12}$/', '12345678901', '1{10-12}', '{10-12}', 3, '{10,12}'];
    }

    #[Test]
    #[DataProvider('provideOtherBraces')]
    public function test_other_braces_are_not_reported(string $pattern): void
    {
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: the pattern compiles.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherBraces(): iterable
    {
        yield 'a quantifier' => ['/\d{1,3}/'];
        yield 'one count' => ['/\d{3}/'];
        yield 'an escaped brace' => ['/\d\{1-3}/'];
        yield 'after a letter' => ['/a{1-3}/'];
        yield 'at the start' => ['/{1-3}/'];
        yield 'after a space' => ['/\d {1-3}/'];
        yield 'after a quantifier' => ['/\d+{1-3}/'];
        yield 'after an anchor' => ['/^{1-3}/'];
        yield 'after an assertion' => ['/(?=a){1-3}/'];
        yield 'after an option setting' => ['/(?i){1-3}/'];
        yield 'after an empty group' => ['/(?:){1-3}/'];
        yield 'a placeholder' => ['/\w{0:1}/'];
        yield 'counts that go down' => ['/\d{3-1}/'];
        yield 'a word' => ['/\w{a-b}/'];
        yield 'one count and a dash' => ['/\d{1-}/'];
        yield 'nothing' => ['/\d{}/'];
        yield 'in a class' => ['/[\d{1-3}]/'];
        yield 'counts another version reads' => ['/\d{1, 3}/'];
    }

    /**
     * @return list<RuleViolation>
     */
    private function violationsFor(string $pattern): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create()->parse($pattern)),
            static fn (RuleViolation $violation): bool => LiteralBracesRule::ID === $violation->id,
        ));
    }
}
