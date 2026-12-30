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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Parser\Hir\WideClass;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * From PCRE2 10.45 on, the interpreter takes every character below U+0100 for
 * a class that writes none, holds U+0100 and U+0101 and stands in six places
 * or more, the other cases of its characters counted under i.
 */
final class WideClassTest extends TestCase
{
    use JitReadings;
    use LinearTimeAssertions;

    /**
     * The characters and the ranges of a class, and whether a character below
     * U+0100 may be taken for one of them.
     *
     * @return iterable<string, array{ranges: non-empty-list<array{int, int}>, modifiers: string, isMisread: bool}>
     */
    public static function provideClasses(): iterable
    {
        $even = [[0x200, 0x200], [0x202, 0x202], [0x204, 0x204], [0x206, 0x206], [0x208, 0x208]];
        // Three letters whose other cases stand elsewhere: six places under i.
        $letters = [[0x391, 0x391], [0x410, 0x410], [0x531, 0x531]];
        yield 'six places, U+0100 and U+0101 in the first' => ['ranges' => [[0x100, 0x101], ...$even], 'modifiers' => '', 'isMisread' => true];
        yield 'those two written apart, and last' => ['ranges' => [...$even, [0x101, 0x101], [0x100, 0x100]], 'modifiers' => '', 'isMisread' => true];
        yield 'U+0100 without the next' => ['ranges' => [[0x100, 0x100], ...$even, [0x20A, 0x20A]], 'modifiers' => '', 'isMisread' => false];
        yield 'from U+0101 on' => ['ranges' => [[0x101, 0x103], ...$even, [0x20A, 0x20A]], 'modifiers' => '', 'isMisread' => false];
        yield 'five places' => ['ranges' => [[0x100, 0x101], ...\array_slice($even, 1)], 'modifiers' => '', 'isMisread' => false];
        yield 'six ranges that touch, in five places' => ['ranges' => [[0x100, 0x101], [0x102, 0x105], ...\array_slice($even, 1)], 'modifiers' => '', 'isMisread' => false];
        yield 'a byte among them' => ['ranges' => [[0xE9, 0xE9], [0x100, 0x101], ...$even], 'modifiers' => '', 'isMisread' => false];
        yield 'U+0100 under i, whose other case is U+0101' => ['ranges' => [[0x100, 0x100], ...$letters], 'modifiers' => 'i', 'isMisread' => true];
        yield 'U+0101 under i' => ['ranges' => [[0x101, 0x101], ...$letters], 'modifiers' => 'i', 'isMisread' => true];
        yield 'five places with the other cases' => ['ranges' => [[0x100, 0x100], ...\array_slice($letters, 1)], 'modifiers' => 'i', 'isMisread' => false];
        yield 'five characters whose other cases stand beside them' => ['ranges' => [[0x100, 0x100], ...$even], 'modifiers' => 'i', 'isMisread' => false];
        yield 'U+0100 alone under i' => ['ranges' => [[0x100, 0x100]], 'modifiers' => 'i', 'isMisread' => false];
        yield 'letters side by side under i' => ['ranges' => [[0x100, 0x17E]], 'modifiers' => 'i', 'isMisread' => false];
        yield 'letters of three cases that make up the places' => ['ranges' => [[0x100, 0x100], [0x3D0, 0x3D0], [0x3D6, 0x3D6]], 'modifiers' => 'i', 'isMisread' => true];
        yield 'a character whose other case is a byte' => ['ranges' => [[0x100, 0x100], [0x178, 0x178], ...$letters], 'modifiers' => 'i', 'isMisread' => false];
        yield 'the capital of a sharp s, a byte' => ['ranges' => [[0x100, 0x100], [0x1E9E, 0x1E9E], ...$letters], 'modifiers' => 'i', 'isMisread' => false];
        yield 'the sign of the angstrom, whose other cases are bytes' => ['ranges' => [[0x100, 0x100], [0x212B, 0x212B], ...$letters], 'modifiers' => 'i', 'isMisread' => false];
        yield 'one of three cases, a byte among them' => ['ranges' => [[0x100, 0x100], [0x3BC, 0x3BC], ...$letters], 'modifiers' => 'i', 'isMisread' => false];
        yield 'one whose other cases are letters of ASCII' => ['ranges' => [[0x100, 0x100], [0x212A, 0x212A], ...$letters], 'modifiers' => 'i', 'isMisread' => false];
        yield 'that one where r parts it from them' => ['ranges' => [[0x100, 0x100], [0x212A, 0x212A], ...$letters], 'modifiers' => 'ir', 'isMisread' => true];
        yield 'nothing below U+0200' => ['ranges' => [...$even, [0x20A, 0x20A]], 'modifiers' => 'i', 'isMisread' => false];
    }

    /**
     * @param non-empty-list<array{int, int}> $ranges
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_wide_class_the_interpreter_misreads_is_told(array $ranges, string $modifiers, bool $isMisread): void
    {
        $class = '['.implode('', array_map(static fn (array $range): string => $range[0] === $range[1] ? \sprintf('\x{%X}', $range[0]) : \sprintf('\x{%X}-\x{%X}', ...$range), $ranges)).']';
        // Of a class of characters alone PCRE2 knows which byte a match may
        // open with, and may refuse the others before it tries one: "\d"
        // beside them has it try.
        $pattern = '/(*NO_JIT)(?'.$modifiers.':'.substr($class, 0, -1).'\d])/u';
        if ((!str_contains($modifiers, 'r') || PcreTarget::runtime()->pcreAtLeast('10.43')) && self::runsAReleaseRead()) {
            $this->assertSame($isMisread && PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, preg_match($pattern, "\0"), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame(1, preg_match($pattern, '7'));
        }

        foreach (['10.45', '10.50'] as $release) {
            $this->assertSame($isMisread, WideClass::mayTakeEveryByte($ranges, $modifiers, new PcreTarget(80500, $release)), $release);
        }
        $this->assertSame($isMisread, WideClass::mayTakeEveryByte($ranges, $modifiers, null));
        $this->assertFalse(WideClass::mayTakeEveryByte([], $modifiers, null));
    }

    /**
     * A range that holds a letter whose other case is a byte is told at once,
     * however many letters it holds: a pattern may write it thousands of
     * times.
     */
    #[Test]
    public function test_a_range_of_every_character_is_told_at_once(): void
    {
        $this->assertSame([0, 1], [preg_match('/(*NO_JIT)x[\d\x{100}-\x{10FFFF}]b/iu', 'xab'), preg_match('/(*NO_JIT)x[\d\x{100}-\x{10FFFF}]b/iu', "x\u{FF}b")]);

        $target = new PcreTarget(80500, '10.50');
        $this->assertLinearTime(static function (int $classes) use ($target): void {
            for ($class = 0; $class < $classes; $class++) {
                self::assertFalse(WideClass::mayTakeEveryByte([[0x100, 0x10FFFF]], 'i', $target));
            }
        }, 2_000, 'Classes of every character past a byte');
    }
}
