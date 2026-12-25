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

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Patterns the validator must accept.
 *
 * Most of these were reported as errors at some point — a nested quantifier
 * mistaken for catastrophic backtracking, a possessive quantifier read as a
 * broken one, an escape that looked wrong and was not. Each of them says
 * "this is valid PCRE, do not report it".
 */
final class ValidatorAcceptsTest extends TestCase
{
    #[Test]
    #[DataProvider('provideValidPatterns')]
    public function test_a_valid_pattern_is_reported_as_valid(string $pattern): void
    {
        $result = Regex::create()->validate($pattern);

        $this->assertTrue($result->isValid, \sprintf('%s was reported invalid: %s', $pattern, (string) $result->error));
        $this->assertNull($result->error);
    }

    /**
     * Rows that once sat in the provider above, on a pattern PHP refuses.
     */
    #[Test]
    #[DataProvider('provideFormerlyAcceptedPatternsPhpRefuses')]
    public function test_a_pattern_php_refuses_is_reported_as_invalid(string $pattern, int $offset): void
    {
        $result = Regex::create()->validate($pattern);

        $this->assertFalse($result->isValid, \sprintf('%s compiles in no PCRE2 release but was reported valid.', $pattern));
        $this->assertNotNull($result->error);
        $this->assertSame($offset, $result->offset, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideFormerlyAcceptedPatternsPhpRefuses(): iterable
    {
        // preg_match() on PCRE2 10.48 and 10.40: "PCRE2 does not support \F, \L, \l, \N{name}, \U, or \u at offset 2".
        yield 'unicode four digit escape: /\\u0041/' => ['pattern' => '/\\u0041/', 'offset' => 2];
        // preg_match() on PCRE2 10.35 to 10.49: "unknown property after \P or \p", past the "}".
        // Java names its own properties "java..."; no PCRE2 release knows them.
        yield 'java unicode property: /\\p{javaLowerCase}/u' => ['pattern' => '/\\p{javaLowerCase}/u', 'offset' => 17];
        yield 'java unicode property: /\\p{javaUpperCase}/u' => ['pattern' => '/\\p{javaUpperCase}/u', 'offset' => 17];
        yield 'java unicode property: /\\p{javaWhitespace}/u' => ['pattern' => '/\\p{javaWhitespace}/u', 'offset' => 18];
        yield 'java unicode property: /\\p{javaMirrored}/u' => ['pattern' => '/\\p{javaMirrored}/u', 'offset' => 16];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideValidPatterns(): iterable
    {
        yield 'validate valid: /foo{1,3}/ims' => ['pattern' => '/foo{1,3}/ims'];
        yield 'allows nested quantifiers: /(a+)*b/' => ['pattern' => '/(a+)*b/'];
        yield 'valid unicode property: /\\p{L}/' => ['pattern' => '/\\p{L}/'];
        yield 'valid unicode named character: /\\N{U+0041}/u' => ['pattern' => '/\\N{U+0041}/u'];
        yield 'allows non nested quantifiers: /(a*)(b*)/' => ['pattern' => '/(a*)(b*)/'];
        yield 'allows nested possessive quantifiers: /(a++)*+b/' => ['pattern' => '/(a++)*+b/'];
        yield 'allows nested possessive quantifiers: /([a-z]*+)++/' => ['pattern' => '/([a-z]*+)++/'];
        yield 'allows nested possessive quantifiers: /(a*+)+/' => ['pattern' => '/(a*+)+/'];
        yield 'allows symfony patterns with possessive quantifiers: /^[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*+(?:\\\\[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*+)++$/' => ['pattern' => '/^[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*+(?:\\\\[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*+)++$/'];
        yield 'allows symfony patterns with possessive quantifiers: /^(?:[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*+\\\\)++$/' => ['pattern' => '/^(?:[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*+\\\\)++$/'];
        yield 'allows symfony patterns with possessive quantifiers: /([^\\\\]++\\\\)++/' => ['pattern' => '/([^\\\\]++\\\\)++/'];
        yield 'allows symfony patterns with possessive quantifiers: /^(?:[-.\\w\\\\]*+:)*+\\w*+$/' => ['pattern' => '/^(?:[-.\\w\\\\]*+:)*+\\w*+$/'];
        yield 'validate valid char class: /[a-z\\d-]/' => ['pattern' => '/[a-z\\d-]/'];
        yield 'multi digit backref falls back to octal: /(a)\\11/' => ['pattern' => '/(a)\\11/'];
        yield 'multi digit backref falls back to octal: /(a)(b)\\10/' => ['pattern' => '/(a)(b)\\10/'];
        yield 'multi digit backref falls back to octal: /\\19/' => ['pattern' => '/\\19/'];
        yield 'validate valid subroutine: /(a)(?1)/' => ['pattern' => '/(a)(?1)/'];
        yield 'validate valid subroutine: /(a)(?-1)/' => ['pattern' => '/(a)(?-1)/'];
        yield 'validate valid subroutine: /(?<name>a)(?&name)/' => ['pattern' => '/(?<name>a)(?&name)/'];
        yield 'validate valid subroutine: /(?R)/' => ['pattern' => '/(?R)/'];
        yield 'allows octal zero escape in validator: /\\0/' => ['pattern' => '/\\0/'];
        yield 'validates named conditional: /(?<n>a)(?(n)b)/' => ['pattern' => '/(?<n>a)(?(n)b)/'];
        // A group named "R2" or "R" turns "(?(R2)" and "(?(R)" into a test of
        // that group, wherever the group stands (preg_match() compiles each).
        yield 'condition R2 on a group named R2: /(?<R2>a)(?(R2)b|c)/' => ['pattern' => '/(?<R2>a)(?(R2)b|c)/'];
        yield 'condition R2 on a group named R2 after it: /(?(R2)b|c)(?<R2>a)/' => ['pattern' => '/(?(R2)b|c)(?<R2>a)/'];
        yield 'condition R on a group named R: /(?<R>a)(?(R)b|c)/' => ['pattern' => '/(?<R>a)(?(R)b|c)/'];
        yield 'condition R1 on a group named R1 beside group 1: /(a)(?<R1>x)?(?(R1)b|c)/' => ['pattern' => '/(a)(?<R1>x)?(?(R1)b|c)/'];
        // A call by name takes any name, "R" and "R7" included.
        yield 'a call of a group named R: /(?<R>a|b)(?&R)/' => ['pattern' => '/(?<R>a|b)(?&R)/'];
        yield 'a call of a group named R7, the only one: /(?<R7>a)(?&R7)/' => ['pattern' => '/(?<R7>a)(?&R7)/'];
        yield 'a call of a group named R7 in Python style: /(?<R7>a)(?P>R7)/' => ['pattern' => '/(?<R7>a)(?P>R7)/'];
        yield 'a call of a group named R7 in Oniguruma style: /(?<R7>a)\\g<R7>/' => ['pattern' => '/(?<R7>a)\\g<R7>/'];
        yield 'condition R2 on a duplicate name: /(?J)(?:(?<R2>a)|(?<R2>b))(?(R2)c|d)/' => ['pattern' => '/(?J)(?:(?<R2>a)|(?<R2>b))(?(R2)c|d)/'];
        yield 'condition R2 on a group named R2 in an assertion read apart: /(*pla:(?<R2>a))(?(R2)a|c)/' => ['pattern' => '/(*pla:(?<R2>a))(?(R2)a|c)/'];
        yield 'condition R2 in an assertion read apart, the group after: /(*pla:(?(R2)a|c))(?<R2>a)/' => ['pattern' => '/(*pla:(?(R2)a|c))(?<R2>a)/'];
        yield 'validator allows nested quantifiers: /(a+)+/' => ['pattern' => '/(a+)+/'];
        yield 'valid backreference with capturing group: /(a)\\1/' => ['pattern' => '/(a)\\1/'];
        yield 'accepts negated posix word class: /[[:^word:]]/' => ['pattern' => '/[[:^word:]]/'];
        yield 'validator posix class variations: /[[:word:]]/' => ['pattern' => '/[[:word:]]/'];
        yield 'validator posix class variations: /[[:ascii:]]/' => ['pattern' => '/[[:ascii:]]/'];
        yield 'validator posix class variations: /[[:xdigit:]]/' => ['pattern' => '/[[:xdigit:]]/'];
        yield 'validator unicode prop variations: /\\p{Ll}/' => ['pattern' => '/\\p{Ll}/'];
        yield 'validator unicode prop variations: /\\p{Lu}/' => ['pattern' => '/\\p{Lu}/'];
        yield 'validator unicode prop variations: /\\p{N}/' => ['pattern' => '/\\p{N}/'];
        yield 'validator unicode prop variations: /\\P{L}/' => ['pattern' => '/\\P{L}/'];
        yield 'validator backref edge cases: /(?<name>a)\\k<name>/' => ['pattern' => '/(?<name>a)\\k<name>/'];
        yield 'validator backref edge cases: /(a)\\g{-1}/' => ['pattern' => '/(a)\\g{-1}/'];
    }
}
