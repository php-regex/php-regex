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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Redos\InputGenerator;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RedosInputGeneratorTest extends TestCase
{
    private InputGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new InputGenerator();
    }

    #[Test]
    public function test_generate_with_critical_severity(): void
    {
        $ast = Regex::create()->parse('/a+/');
        $input = $this->generator->generate($ast, '', RedosSeverity::Critical);
        $this->assertStringStartsWith(str_repeat('a', 50), $input);
        $this->assertStringEndsWith('!', $input);
    }

    #[Test]
    public function test_generate_with_high_severity(): void
    {
        $ast = Regex::create()->parse('/b+/');
        $input = $this->generator->generate($ast, '', RedosSeverity::High);
        $this->assertStringStartsWith(str_repeat('b', 40), $input);
        $this->assertStringEndsWith('!', $input);
    }

    #[Test]
    public function test_generate_with_medium_severity(): void
    {
        $ast = Regex::create()->parse('/c+/');
        $input = $this->generator->generate($ast, '', RedosSeverity::Medium);
        $this->assertStringStartsWith(str_repeat('c', 30), $input);
        $this->assertStringEndsWith('!', $input);
    }

    #[Test]
    public function test_generate_with_low_severity(): void
    {
        $ast = Regex::create()->parse('/d+/');
        $input = $this->generator->generate($ast, '', RedosSeverity::Low);
        $this->assertStringStartsWith(str_repeat('d', 20), $input);
        $this->assertStringEndsWith('!', $input);
    }

    #[Test]
    public function test_generate_with_safe_severity(): void
    {
        $ast = Regex::create()->parse('/e+/');
        $input = $this->generator->generate($ast, '', RedosSeverity::Safe);
        $this->assertStringStartsWith(str_repeat('e', 10), $input);
        $this->assertStringEndsWith('!', $input);
    }

    #[Test]
    public function test_generate_without_severity(): void
    {
        $ast = Regex::create()->parse('/f+/');
        $input = $this->generator->generate($ast);
        $this->assertStringStartsWith(str_repeat('f', 25), $input);
        $this->assertStringEndsWith('!', $input);
    }

    #[Test]
    public function test_generate_with_case_insensitive_flag(): void
    {
        $ast = Regex::create()->parse('/a+/i');
        $input = $this->generator->generate($ast, 'i');
        $this->assertMatchesRegularExpression('/^[aA]+$/', substr($input, 0, -1));
    }

    #[Test]
    public function test_generate_with_complex_node(): void
    {
        $ast = Regex::create()->parse('/[abc]+/');
        $input = $this->generator->generate($ast);
        $this->assertGreaterThan(20, \strlen($input));
    }

    #[Test]
    public function test_generate_uses_printable_char_from_set(): void
    {
        $ast = Regex::create()->parse('/[A-Z]+/');
        $input = $this->generator->generate($ast);
        $firstChar = $input[0];
        $this->assertMatchesRegularExpression('/^[A-Z]$/', $firstChar);
    }

    #[Test]
    public function test_generate_with_set_that_only_has_non_printable(): void
    {
        $this->assertSame(1, preg_match('/^[\x00-\x1F]$/', "\x1F"), 'Oracle: PCRE takes the byte below the space in the class.');
        $this->assertSame(0, preg_match('/^[\x00-\x1F]$/', ' '), 'Oracle: PCRE leaves the space out of the class.');
        $this->assertSame(0, preg_match('/^[\x00-\x1F]$/', 'a'), 'Oracle: PCRE leaves the "a" out of the class.');
        $this->assertSame(1, preg_match('/^[\x00-\x1F]$/', "\x00"), 'Oracle: PCRE takes NUL in the class.');

        $ast = Regex::create()->parse('/[\x00-\x1F]+/');
        $input = $this->generator->generate($ast);
        // The run repeats a byte the class reads: its lowest, as it holds no printable one.
        $this->assertStringStartsWith("\x00", $input);
        // The class is read: the input ends with the first printable byte outside it.
        $this->assertStringEndsWith(' ', $input);
    }

    /**
     * A set whose lowest byte is a control character may still hold
     * printable ones: "\s" starts at the tab and holds the space, "\W" starts
     * at NUL and holds "!". The input repeats a printable byte of the set,
     * not an "a" the set leaves out, and ends with a printable byte outside
     * it.
     */
    #[Test]
    #[DataProvider('provideSetsStartingWithAControl')]
    public function test_generate_repeats_a_printable_byte_of_a_set_starting_with_a_control(string $pattern): void
    {
        $this->assertSame(0, preg_match($pattern, 'a'), 'Oracle: PCRE leaves "a" out of the set.');
        $this->assertSame(1, preg_match($pattern, "\x00\t"), 'Oracle: PCRE takes a control character in the set.');

        $input = $this->generator->generate(Regex::create()->parse($pattern), '', RedosSeverity::Critical);

        $this->assertSame(51, \strlen($input));
        $this->assertSame(1, preg_match($pattern, $input[0]), \sprintf('%s does not take %s.', $pattern, json_encode($input[0])));
        $this->assertGreaterThanOrEqual(0x20, \ord($input[0]));
        $this->assertSame(str_repeat($input[0], 50), substr($input, 0, 50));
        $this->assertSame(0, preg_match($pattern, $input[50]), \sprintf('%s takes %s.', $pattern, json_encode($input[50])));
        $this->assertGreaterThanOrEqual(0x20, \ord($input[50]));
    }

    /**
     * A reference first reads whatever its group captured: no set is
     * known, and the input is the default one, "a" repeated then "!".
     */
    #[Test]
    public function test_generate_with_a_set_not_known(): void
    {
        $this->assertSame(1, preg_match('/(?:\1|\s)(a)/', ' a'), 'Oracle: an unset reference fails, the white space reads.');

        $input = $this->generator->generate(Regex::create()->parse('/(?:\1|\s)(a)/'), '', RedosSeverity::Critical);

        $this->assertSame(str_repeat('a', 50).'!', $input);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSetsStartingWithAControl(): iterable
    {
        yield 'white space' => ['pattern' => '/[\s\x00]/'];
        yield 'non-word characters' => ['pattern' => '/\W/'];
        yield 'a negated class' => ['pattern' => '/[^a-z]/'];
    }
}
