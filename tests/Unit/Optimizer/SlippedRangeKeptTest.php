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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\SuspiciousCharClassRangeRule;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A range the lint reports as a slip, "[0-24]" for the hours, is still
 * written in the rewrite: merged with what stands beside it, "[0-4]" would
 * say nothing of the number it was meant to be.
 */
final class SlippedRangeKeptTest extends TestCase
{
    #[Test]
    #[DataProvider('provideClassesThatHoldASlip')]
    public function test_a_class_that_holds_a_slip_is_left_as_written(string $pattern, string $matched, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $subject = \chr($byte).'x';
            $this->assertSame(str_contains($matched, \chr($byte)) ? 1 : 0, preg_match($pattern, $subject), $pattern.' on byte '.$byte);
            $this->assertSame(preg_match($pattern, $subject), preg_match($expected, $subject), $expected.' on byte '.$byte);
        }

        $this->assertContains(SuspiciousCharClassRangeRule::ID, self::findings($pattern), $pattern);
        $this->assertContains(SuspiciousCharClassRangeRule::ID, self::findings($expected), $expected);
        foreach ([new OptimizerOptions(), new OptimizerOptions(simplify: false), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $this->assertSame($expected, (new Optimizer())->optimize($pattern, $options)->optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string, expected: string}>
     */
    public static function provideClassesThatHoldASlip(): iterable
    {
        yield 'the hours from zero' => ['pattern' => '/^[0-24]x{1}/', 'matched' => '0124', 'expected' => '/^[0-24]x/'];
        yield 'the hours from one' => ['pattern' => '/^[1-24]x{1}/', 'matched' => '124', 'expected' => '/^[1-24]x/'];
        yield 'the minutes' => ['pattern' => '/^[0-59]x{1}/', 'matched' => '0123459', 'expected' => '/^[0-59]x/'];
        yield 'the minutes from one' => ['pattern' => '/^[1-59]x{1}/', 'matched' => '123459', 'expected' => '/^[1-59]x/'];
        yield 'the hours, a digit beside them' => ['pattern' => '/^(?:[0-24]|3)x{1}/', 'matched' => '01234', 'expected' => '/^(?:[0-24]|3)x/'];
        yield 'the minutes, a class beside them' => ['pattern' => '/^(?:[0-59]|[6-8])x{1}/', 'matched' => '0123456789', 'expected' => '/^(?:[0-59]|[6-8])x/'];
        yield 'the months, a digit beside them' => ['pattern' => '/^(?:[1-12]|3)x{1}/', 'matched' => '123', 'expected' => '/^(?:[1-12]|3)x/'];
        yield 'the months, a class beside them' => ['pattern' => '/^(?:[1-12]|[3-5])x{1}/', 'matched' => '12345', 'expected' => '/^(?:[1-12]|[3-5])x/'];
        yield 'letters of two cases, a sign beside them' => ['pattern' => '/^(?:[A-z]|_)x{1}/', 'matched' => implode('', range('A', 'z')), 'expected' => '/^(?:[A-z]|_)x/'];
    }

    /**
     * The branches on each side of such a class are still read together.
     */
    #[Test]
    public function test_the_branches_beside_a_class_that_holds_a_slip_are_joined(): void
    {
        $pattern = '/^(?:[0-24]|[6-7]|8|\.|\d)x/';
        $expected = '/^(?:[0-24]|[.\d])x/';
        for ($byte = 0; $byte < 0x80; $byte++) {
            $subject = \chr($byte).'x';
            $this->assertSame(preg_match($pattern, $subject, $before), preg_match($expected, $subject, $after), $expected.' on byte '.$byte);
            $this->assertSame($before, $after, $expected.' on byte '.$byte);
        }

        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * Beside others, the last digit of the hours stands apart, as the rule
     * reads it: the class says nothing of a number.
     */
    #[Test]
    #[DataProvider('provideDigitsThatStandApart')]
    public function test_digits_that_stand_apart_are_sorted(string $pattern, string $expected): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte).'x'), preg_match($expected, \chr($byte).'x'), $pattern.' on byte '.$byte);
        }

        $this->assertNotContains(SuspiciousCharClassRangeRule::ID, self::findings($pattern));
        $this->assertSame($expected, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideDigitsThatStandApart(): iterable
    {
        yield 'a digit more' => ['pattern' => '/^[0-243]x/', 'expected' => '/^[0-4]x/'];
        yield 'a type that holds them' => ['pattern' => '/^[0-24\d]x/', 'expected' => '/^\dx/'];
    }

    /**
     * @return list<string> the rules that report the pattern
     */
    private static function findings(string $pattern): array
    {
        return array_map(static fn (RuleViolation $violation): string => $violation->id, Regex::create()->lint($pattern));
    }
}
