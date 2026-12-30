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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A hyphen first or last in a class is a member, and a rewrite writes it
 * without the backslash it does not need: "[a-zA-Z-]" stays as written
 * where a repeat of one beside it goes, never "[a-zA-Z\-]". A hyphen
 * between two members, a range end or a delimiter keeps its backslash.
 */
final class ClassEdgeHyphenTest extends TestCase
{
    private const SUBJECTS = ['', '-', '--', 'a', 'a-', '-a', 'Z-', 'z', '5', ' ', '%', ',', '.', '_', '\\', '--ab', '-x', '--a-b', '--a=1', '-a="b"', 'x-y-z', '$'];

    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_a_hyphen_first_or_last_in_a_class_is_written_without_a_backslash(string $pattern, string $optimized): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the rewrite finds what the pattern
        // finds, the same groups at the same offsets.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($subject, true)));
        }

        foreach ([true, false] as $verifyWithAutomata) {
            $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verifyWithAutomata));

            $this->assertSame($optimized, $result->optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'the option of a command line' => [
            'pattern' => '#^(?P<option>-[a-zA-Z]{1}|--[a-zA-Z-]{2,})(?:=(?P<value>[\'|"]?.+?[\'|"]?))?$#',
            'optimized' => '#^(?P<option>-[a-zA-Z]|--[a-zA-Z-]{2,})(?:=(?P<value>[\'|"]?.+?[\'|"]?))?$#',
        ];
        yield 'last after a range' => ['pattern' => '/[a-z-]{1}/', 'optimized' => '/[a-z-]/'];
        yield 'first before a range' => ['pattern' => '/[-a-z]{1}/', 'optimized' => '/[-a-z]/'];
        yield 'alone' => ['pattern' => '/[-]{1}x/', 'optimized' => '/[-]x/'];
        yield 'first in a negated class' => ['pattern' => '/[^-a]{1}/', 'optimized' => '/[^-a]/'];
        yield 'last in a negated class' => ['pattern' => '/[^a-]{1}/', 'optimized' => '/[^a-]/'];
        yield 'alone in a negated class' => ['pattern' => '/[^-]{1}x/', 'optimized' => '/[^-]x/'];
        yield 'after a class escape' => ['pattern' => '/[\w-]{1}/', 'optimized' => '/[\w-]/'];
        yield 'after a POSIX class' => ['pattern' => '/[[:alpha:]-]{1}/', 'optimized' => '/[[:alpha:]-]/'];
        yield 'beside another rewrite' => ['pattern' => '/[a-z-]{1}[0-9]/', 'optimized' => '/[a-z-]\d/'];
        yield 'escaped where written last, written without the backslash' => ['pattern' => '/[a-z\-]{1}/', 'optimized' => '/[a-z-]/'];
        yield 'between two members' => ['pattern' => '/[a\-z]{1}/', 'optimized' => '/[a\-z]/'];
        yield 'the end of a range, as written' => ['pattern' => '/[%--]{1}/', 'optimized' => '/[%--]/'];
        yield 'the delimiter' => ['pattern' => '-[a\-]{1}-', 'optimized' => '-[a\-]-'];
        yield 'under x' => ['pattern' => '/[a-z-] {1}/x', 'optimized' => '/[a-z-]/x'];
    }

    /**
     * The library's spelling of a class reads the hyphen where it stands,
     * not how it was written: both spellings of a pattern print alike.
     */
    #[Test]
    public function test_the_normalized_spelling_writes_an_edge_hyphen_bare(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: both spellings match the hyphen.
        $this->assertSame([1, 1, 1, 1], [preg_match('/[a-z-]/', '-'), preg_match('/[a-z\-]/', '-'), preg_match('/[-a-z]/', '-'), preg_match('/[\-a-z]/', '-')]);

        $parser = RegexParser::create(['cache' => null]);
        foreach (['/[a-z-]/', '/[a-z\-]/'] as $pattern) {
            $this->assertSame('/[a-z-]/', $parser->parse($pattern)->accept(PatternPrinter::normalized()));
        }
        foreach (['/[-a-z]/', '/[\-a-z]/'] as $pattern) {
            $this->assertSame('/[-a-z]/', $parser->parse($pattern)->accept(PatternPrinter::normalized()));
        }
        $this->assertSame('/[a\-z]/', $parser->parse('/[a\-z]/')->accept(PatternPrinter::normalized()));
    }

    /**
     * @return array{int|false, array<int|string, array{string, int}>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);

        return [$result, $matches];
    }
}
