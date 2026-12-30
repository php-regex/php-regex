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
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "\b" in a class is a backspace, not a word boundary: "[\s\b]".
 */
final class BackspaceInCharClassTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    #[Test]
    #[DataProvider('provideBoundariesWrittenInAClass')]
    public function test_a_word_boundary_written_in_a_class_is_reported(string $pattern, int $offset, string $hint): void
    {
        $class = '/'.substr($pattern, (int) strpos($pattern, '['), (int) strpos($pattern, ']') - (int) strpos($pattern, '[') + 1).'/'.(str_ends_with($pattern, 'u') ? 'u' : '');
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
        yield 'a class of its own in a comment' => ['pattern' => '/[\s\b]foo(?#[\b])/', 'offset' => 3, 'hint' => $outside];
        yield 'beside a range that ends on a backspace' => ['pattern' => '/[\s\b]foo[\x00-\x08]/', 'offset' => 3, 'hint' => $outside];
        yield 'beside a range of two that ends on one' => ['pattern' => '/[\s\b]foo[\x07-\x08]/', 'offset' => 3, 'hint' => $outside];
        yield 'an escaped bracket before a boundary' => ['pattern' => '/[\s\b]foo\[\b]/', 'offset' => 3, 'hint' => $outside];
        yield 'beside any character past ASCII' => ['pattern' => '/[\s\x{80}-\x{10FFFF}\b]foo/u', 'offset' => 20, 'hint' => $outside];
        yield 'beside any character past ASCII, all refused' => ['pattern' => '/[^\x{80}-\x{10FFFF}\b]foo/u', 'offset' => 19, 'hint' => $negated];
        yield 'beside a byte past ASCII' => ['pattern' => '/[\x85\b]foo/', 'offset' => 5, 'hint' => $outside];
        yield 'beside the first character past the control ones' => ['pattern' => '/[\x{A0}\b]foo/u', 'offset' => 7, 'hint' => $outside];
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

    /**
     * Whether the pattern writes a backspace alone is settled once, not
     * again at each class.
     */
    #[Test]
    #[DataProvider('provideClassesOfALongPattern')]
    public function test_the_classes_of_a_long_pattern_are_read_in_a_time_that_grows_with_it(string $class): void
    {
        $pattern = static fn (int $size): string => '/(?#'.str_repeat('[', 12 * $size).')'.str_repeat($class, $size).'/';
        $this->assertTrue(EngineProbe::compiles($pattern(8)), 'Oracle: PCRE2 compiles the shape.');
        $tree = Regex::create(['cache' => null])->parse($pattern(5_120));

        $this->assertLinearTime(static function () use ($tree): void {
            (new PatternLinter())->analyze($tree);
        }, 1_280, $pattern(1));
    }

    /**
     * @return iterable<string, array{class: string}>
     */
    public static function provideClassesOfALongPattern(): iterable
    {
        yield 'without a backspace' => ['class' => '[ab]'];
        yield 'with one' => ['class' => '[a\b]'];
    }

    #[Test]
    #[DataProvider('provideBackspaces')]
    public function test_a_backspace_meant_as_one_is_not_reported(string $pattern, string $subject): void
    {
        // PCRE2 before 10.40 reads the name of a property as it is written.
        $this->requiresCompile($pattern);
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the pattern reads the backspace, or the place beside it.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideBackspaces(): iterable
    {
        yield 'alone' => ['pattern' => '/[\b]/', 'subject' => "\x08"];
        yield 'beside other control characters' => ['pattern' => '/[^"\f\n\r\t\v\b\s]+/', 'subject' => 'a'];
        yield 'beside one written by its code' => ['pattern' => '/[\x07\b]/', 'subject' => "\x08"];
        yield 'beside a range of them' => ['pattern' => '/[\x00-\x07\b]/', 'subject' => "\x08"];
        yield 'beside the delete character' => ['pattern' => '/[\b\x7f]/', 'subject' => "\x08"];
        yield 'after the delete character' => ['pattern' => '/[\x7F\b]/', 'subject' => "\x08"];
        yield 'beside one past ASCII' => ['pattern' => '/[\x{0085}\b]/u', 'subject' => "\x08"];
        yield 'beside the control characters and the space' => ['pattern' => '/[\x00-\x20\b]/', 'subject' => "\x08"];
        yield 'beside a range of those past ASCII' => ['pattern' => '/[\x{80}-\x{9F}\b]/u', 'subject' => "\x08"];
        yield 'beside one written with \c' => ['pattern' => '/[\b\cA]/', 'subject' => "\x08"];
        yield 'beside all of them' => ['pattern' => '/[\b[:cntrl:]]/', 'subject' => "\x08"];
        yield 'beside the vertical spaces' => ['pattern' => '/[\b\v]/', 'subject' => "\x08"];
        yield 'beside their property' => ['pattern' => '/[\p{Cc}\b]/u', 'subject' => "\x08"];
        yield 'beside their property, its name in lower case' => ['pattern' => '/[\p{cc}\b]/u', 'subject' => "\x08"];
        yield 'beside their property, its name spaced out' => ['pattern' => '/[\p{ C c }\b]/u', 'subject' => "\x08"];
        yield 'beside their property, its name written with a hyphen and an underscore' => ['pattern' => '/[\p{_C-c}\b]/u', 'subject' => "\x08"];
        yield 'a character and the backspace that erases it' => ['pattern' => '/[^\b][\b]/', 'subject' => "a\x08"];
        yield 'a character and the backspace, written by its code' => ['pattern' => '/[^\b]\x08/', 'subject' => "a\x08"];
        yield 'a character and the backspace, written with \c' => ['pattern' => '/[^\b]\cH/', 'subject' => "a\x08"];
        yield 'a character and the backspace, by its code in a class' => ['pattern' => '/[^\b][\x08]/', 'subject' => "a\x08"];
        yield 'a character and the backspace, as a range of one' => ['pattern' => '/[^\b][\x08-\x08]/', 'subject' => "a\x08"];
        yield 'a character and the backspace itself' => ['pattern' => "/[^\\b]\x08/", 'subject' => "a\x08"];
        yield 'written by its code' => ['pattern' => '/[\s\x08]/', 'subject' => "\x08"];
        yield 'a boundary outside a class' => ['pattern' => '/\b[\s]/', 'subject' => 'a '];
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
