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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A dialect is a type: a name or an alias resolves to one case, and a name
 * no dialect answers to is a wrong argument, not a pattern the dialect
 * cannot carry.
 */
final class DialectTest extends TestCase
{
    use PhpUnitForwardCompat;

    #[Test]
    #[DataProvider('provideNames')]
    public function test_a_name_or_an_alias_resolves_to_its_dialect(string $name, Dialect $expected): void
    {
        $this->assertSame($expected, Dialect::fromName($name));
    }

    /**
     * @return iterable<string, array{name: string, expected: Dialect}>
     */
    public static function provideNames(): iterable
    {
        yield 'javascript' => ['name' => 'javascript', 'expected' => Dialect::JavaScript];
        yield 'js' => ['name' => 'js', 'expected' => Dialect::JavaScript];
        yield 'html_pattern' => ['name' => 'html_pattern', 'expected' => Dialect::HtmlPattern];
        yield 'html-pattern, with a dash' => ['name' => 'html-pattern', 'expected' => Dialect::HtmlPattern];
        yield 'html' => ['name' => 'html', 'expected' => Dialect::HtmlPattern];
        yield 'python' => ['name' => 'python', 'expected' => Dialect::Python];
        yield 'py' => ['name' => 'py', 'expected' => Dialect::Python];
        yield 'go' => ['name' => 'go', 'expected' => Dialect::Go];
        yield 'golang' => ['name' => 'golang', 'expected' => Dialect::Go];
        yield 'rust' => ['name' => 'rust', 'expected' => Dialect::Rust];
        yield 'rs' => ['name' => 'rs', 'expected' => Dialect::Rust];
        yield 'an alias in capitals' => ['name' => 'JS', 'expected' => Dialect::JavaScript];
        yield 'a name in mixed case' => ['name' => 'Html_Pattern', 'expected' => Dialect::HtmlPattern];
        yield 'the dashed name in mixed case' => ['name' => 'Html-Pattern', 'expected' => Dialect::HtmlPattern];
        yield 'a name between spaces' => ['name' => " python\n", 'expected' => Dialect::Python];
    }

    #[Test]
    #[DataProvider('provideUnknownNames')]
    public function test_a_name_no_dialect_answers_to_is_an_invalid_option(string $name): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('Unknown transpile dialect: %s. Expected one of: javascript, js, html_pattern, html-pattern, html, python, py, go, golang, rust, rs.', $name));

        Dialect::fromName($name);
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function provideUnknownNames(): iterable
    {
        yield 'another language' => ['name' => 'ruby'];
        yield 'the start of a name' => ['name' => 'java'];
        yield 'a space for the dash' => ['name' => 'html pattern'];
        yield 'nothing' => ['name' => ''];
    }

    /**
     * The name of a dialect is a JSON value, in snake_case as every other.
     */
    #[Test]
    public function test_each_dialect_is_named_in_snake_case(): void
    {
        $this->assertSame(['javascript', 'html_pattern', 'python', 'go', 'rust'], array_map(static fn (Dialect $dialect): string => $dialect->value, Dialect::cases()));
    }

    #[Test]
    public function test_each_dialect_lists_its_aliases(): void
    {
        $this->assertSame(['js'], Dialect::JavaScript->aliases());
        $this->assertSame(['html-pattern', 'html'], Dialect::HtmlPattern->aliases());
        $this->assertSame(['py'], Dialect::Python->aliases());
        $this->assertSame(['golang'], Dialect::Go->aliases());
        $this->assertSame(['rs'], Dialect::Rust->aliases());
    }

    /**
     * The name a console shows the dialect under, beside the value the
     * options and the JSON documents read.
     */
    #[Test]
    public function test_each_dialect_has_a_display_name(): void
    {
        $this->assertSame('JavaScript', Dialect::JavaScript->label());
        $this->assertSame('HTML pattern attribute', Dialect::HtmlPattern->label());
        $this->assertSame('Python', Dialect::Python->label());
        $this->assertSame('Go', Dialect::Go->label());
        $this->assertSame('Rust', Dialect::Rust->label());
    }

    #[Test]
    public function test_the_names_list_each_dialect_then_its_aliases(): void
    {
        $this->assertSame(['javascript', 'js', 'html_pattern', 'html-pattern', 'html', 'python', 'py', 'go', 'golang', 'rust', 'rs'], Dialect::names());

        foreach (Dialect::names() as $name) {
            $this->assertContains(Dialect::fromName($name), Dialect::cases());
        }
    }

    #[Test]
    #[DataProvider('provideDialects')]
    public function test_the_transpiler_takes_the_case_or_any_of_its_names(Dialect $dialect, string $literal): void
    {
        $transpiler = new Transpiler();

        foreach ([$dialect, $dialect->value, ...$dialect->aliases()] as $argument) {
            $result = $transpiler->transpile('/^a+$/', $argument);

            $this->assertSame($dialect, $result->dialect);
            $this->assertSame($literal, $result->literal);
        }
    }

    /**
     * @return iterable<string, array{dialect: Dialect, literal: string}>
     */
    public static function provideDialects(): iterable
    {
        yield 'JavaScript' => ['dialect' => Dialect::JavaScript, 'literal' => '/^a+(?=\n?$)/'];
        yield 'the HTML pattern attribute' => ['dialect' => Dialect::HtmlPattern, 'literal' => '^a+$'];
        yield 'Python' => ['dialect' => Dialect::Python, 'literal' => "r'(?a)^a+$'"];
        yield 'Go' => ['dialect' => Dialect::Go, 'literal' => '`^a+$`'];
        yield 'Rust' => ['dialect' => Dialect::Rust, 'literal' => 'r"^a+$"'];
    }

    /**
     * The dialect is resolved before the pattern is read: a name no dialect
     * answers to is reported over a pattern that does not parse, and a
     * construct the dialect cannot carry stays a TranspileException.
     */
    #[Test]
    public function test_an_unknown_dialect_is_refused_before_the_pattern_is_read(): void
    {
        try {
            (new Transpiler())->transpile('/(/', 'ruby');
            $this->fail('An unknown dialect must be refused.');
        } catch (InvalidRegexOptionException $e) {
            $this->assertStringStartsWith('Unknown transpile dialect: ruby.', $e->getMessage());
        }

        $this->expectException(ParserException::class);
        (new Transpiler())->transpile('/(/', Dialect::JavaScript);
    }

    #[Test]
    public function test_a_construct_the_dialect_cannot_carry_stays_a_transpile_exception(): void
    {
        $this->assertSame([1, 0], [preg_match('/(?>a*ab)c/', 'aabc'), preg_match('/(?>a*ab)c/', 'aab')]);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Atomic groups are not supported in JavaScript.');

        (new Transpiler())->transpile('/(?>a*ab)c/', Dialect::JavaScript);
    }
}
