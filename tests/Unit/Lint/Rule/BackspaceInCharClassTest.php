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
    public function test_a_word_boundary_written_in_a_class_is_reported(string $pattern, int $offset, string $hint): void
    {
        $class = '/'.substr($pattern, (int) strpos($pattern, '['), (int) strpos($pattern, ']') - (int) strpos($pattern, '[') + 1).'/';
        $negated = str_contains($pattern, '[^');
        $this->assertSame($negated ? 0 : 1, preg_match($class, "\x08"), 'Oracle: "\b" is the backspace in the class.');

        $violations = $this->violationsFor($pattern);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Escape "\b" at offset %d is a backspace in a character class, not a word boundary.', $offset), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + 2, $violations[0]->end);
        $this->assertSame($hint, $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int, hint: string}>
     */
    public static function provideBoundariesWrittenInAClass(): iterable
    {
        $outside = 'Write the boundary outside the class, as "(?:\s|\b)", or "\x08" for a backspace.';
        $negated = 'Write "\B" where no word boundary may stand, or "[^\x08]" for any character but a backspace.';

        yield 'beside a space' => ['pattern' => '/[\s\b]foo/', 'offset' => 3, 'hint' => $outside];
        yield 'before the others' => ['pattern' => '/foo[\b,;]/', 'offset' => 4, 'hint' => $outside];
        yield 'beside letters' => ['pattern' => '/[a-z\b]+/', 'offset' => 4, 'hint' => $outside];
        yield 'everything but a boundary' => ['pattern' => '/^(\d+)\) (.*::[^\b]+)/', 'offset' => 16, 'hint' => $negated];
        yield 'neither a letter nor a boundary' => ['pattern' => '/[^a-z\b]+/', 'offset' => 5, 'hint' => $negated];
    }

    #[Test]
    public function test_what_the_hints_write_compiles_and_is_not_reported(): void
    {
        $this->assertSame(1, preg_match('/(?:\s|\b)foo/', 'foo'));
        $this->assertSame(0, preg_match('/^(?:\B.)+$/', 'a b'), 'Oracle: "\B" refuses a place with a word boundary.');
        $this->assertSame([1, 0], [preg_match('/[^\x08]/', 'a'), preg_match('/[^\x08]/', "\x08")]);

        foreach (['/(?:\s|\b)foo/', '/[\s\x08]foo/', '/^(?:\B.)+$/', '/[^\x08]/'] as $pattern) {
            $this->assertSame([], $this->violationsFor($pattern), $pattern);
        }
    }

    #[Test]
    #[DataProvider('provideBackspaces')]
    public function test_a_backspace_meant_as_one_is_not_reported(string $pattern): void
    {
        $this->assertNotFalse(preg_match($pattern, "\x08"), 'Oracle: the pattern compiles.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideBackspaces(): iterable
    {
        yield 'alone' => ['pattern' => '/[\b]/'];
        yield 'beside other control characters' => ['pattern' => '/[^"\f\n\r\t\v\b\s]+/'];
        yield 'beside one written by its code' => ['pattern' => '/[\x07\b]/'];
        yield 'beside a range of them' => ['pattern' => '/[\x00-\x07\b]/'];
        yield 'beside the delete character' => ['pattern' => '/[\b\x7f]/'];
        yield 'after the delete character' => ['pattern' => '/[\x7F\b]/'];
        yield 'beside one written with \c' => ['pattern' => '/[\b\cA]/'];
        yield 'beside all of them' => ['pattern' => '/[\b[:cntrl:]]/'];
        yield 'beside the vertical spaces' => ['pattern' => '/[\b\v]/'];
        yield 'beside their property' => ['pattern' => '/[\p{Cc}\b]/u'];
        yield 'a character and the backspace that erases it' => ['pattern' => '/[^\b][\b]/'];
        yield 'written by its code' => ['pattern' => '/[\s\x08]/'];
        yield 'a boundary outside a class' => ['pattern' => '/\b[\s]/'];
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
