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
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\SuspiciousEscapeRule;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "\b" in a class is a backspace, not a word boundary: "[\s\b]".
 */
final class BackspaceInCharClassTest extends TestCase
{
    #[Test]
    #[DataProvider('provideBoundariesWrittenInAClass')]
    public function test_a_word_boundary_written_in_a_class_is_reported(string $pattern, int $offset): void
    {
        $class = '/'.substr($pattern, (int) strpos($pattern, '['), (int) strpos($pattern, ']') - (int) strpos($pattern, '[') + 1).'/';
        $negated = str_contains($pattern, '[^');
        $this->assertSame($negated ? 0 : 1, preg_match($class, "\x08"), 'Oracle: "\b" is the backspace in the class.');

        $violations = $this->violationsFor($pattern);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Escape "\b" at offset %d is a backspace in a character class, not a word boundary.', $offset), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + 2, $violations[0]->end);
        $this->assertSame('Write the boundary outside the class, as "(?:\s|\b)", or "\x08" for a backspace.', $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideBoundariesWrittenInAClass(): iterable
    {
        yield 'beside a space' => ['/[\s\b]foo/', 3];
        yield 'before the others' => ['/foo[\b,;]/', 4];
        yield 'beside letters' => ['/[a-z\b]+/', 4];
        yield 'everything but a boundary' => ['/^(\d+)\) (.*::[^\b]+)/', 16];
    }

    #[Test]
    #[DataProvider('provideBackspaces')]
    public function test_a_backspace_meant_as_one_is_not_reported(string $pattern): void
    {
        $this->assertNotFalse(preg_match($pattern, "\x08"), 'Oracle: the pattern compiles.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBackspaces(): iterable
    {
        yield 'alone' => ['/[\b]/'];
        yield 'beside other control characters' => ['/[^"\f\n\r\t\v\b\s]+/'];
        yield 'beside one written by its code' => ['/[\x07\b]/'];
        yield 'beside a range of them' => ['/[\x00-\x07\b]/'];
        yield 'a character and the backspace that erases it' => ['/[^\b][\b]/'];
        yield 'written by its code' => ['/[\s\x08]/'];
        yield 'a boundary outside a class' => ['/\b[\s]/'];
    }

    /**
     * @return list<RuleViolation>
     */
    private function violationsFor(string $pattern): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create()->parse($pattern)),
            static fn (RuleViolation $violation): bool => SuspiciousEscapeRule::ID === $violation->id,
        ));
    }
}
