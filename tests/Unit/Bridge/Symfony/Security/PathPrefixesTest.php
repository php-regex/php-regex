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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Security;

use PHPRegex\Symfony\Security\PathPrefixes;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PathPrefixesTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    #[Test]
    #[DataProvider('provideLists')]
    public function test_two_lists_start_apart(array $left, array $right, bool $apart): void
    {
        $this->assertSame($apart, (new PathPrefixes($left))->startApartFrom(new PathPrefixes($right)));
        $this->assertSame($apart, (new PathPrefixes($right))->startApartFrom(new PathPrefixes($left)));
    }

    /**
     * @return iterable<string, array{left: list<string>, right: list<string>, apart: bool}>
     */
    public static function provideLists(): iterable
    {
        yield 'two texts' => ['left' => ['/admin'], 'right' => ['/blog'], 'apart' => true];
        yield 'the same text' => ['left' => ['/admin'], 'right' => ['/blog', '/admin'], 'apart' => false];
        yield 'one starts with the other' => ['left' => ['/admin'], 'right' => ['/admin/users', '/blog'], 'apart' => false];
        yield 'one starts with the other, past a longer one of the same list' => ['left' => ['/a', '/a/b'], 'right' => ['/a/c'], 'apart' => false];
        yield 'texts of digits, in the order of their bytes' => ['left' => ['10', '9'], 'right' => ['100'], 'apart' => false];
        yield 'texts of digits that are one number' => ['left' => ['1e1'], 'right' => ['10'], 'apart' => true];
        yield 'bytes past ASCII' => ['left' => ["/\xC3\xA9"], 'right' => ["/\xC3", '/e'], 'apart' => false];
        yield 'the empty text' => ['left' => [''], 'right' => ['/admin'], 'apart' => false];
        yield 'none known' => ['left' => [], 'right' => ['/admin'], 'apart' => false];
        yield 'none known on both sides' => ['left' => [], 'right' => [], 'apart' => false];
    }

    /**
     * Every list of the seven texts of two letters at most, against every
     * other: they start apart when no text of three letters starts with one
     * of each.
     */
    #[Test]
    public function test_two_lists_start_apart_when_no_text_starts_with_one_of_each(): void
    {
        $texts = ['', 'a', 'b', 'aa', 'ab', 'ba', 'bb'];
        $longer = ['aaa', 'aab', 'aba', 'abb', 'baa', 'bab', 'bba', 'bbb'];
        $started = $prefixes = [];
        for ($list = 1; $list < 128; $list++) {
            $held = array_values(array_filter($texts, static fn (int $place): bool => 0 !== ($list & (1 << $place)), \ARRAY_FILTER_USE_KEY));
            $started[$list] = array_filter($longer, static fn (string $text): bool => [] !== array_filter($held, static fn (string $start): bool => str_starts_with($text, $start)));
            $prefixes[$list] = new PathPrefixes(array_reverse($held));
        }

        $wrong = [];
        foreach ($prefixes as $left => $leftPrefixes) {
            foreach ($prefixes as $right => $rightPrefixes) {
                if (([] === array_intersect($started[$left], $started[$right])) !== $leftPrefixes->startApartFrom($rightPrefixes)) {
                    $wrong[] = [$left, $right];
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    #[Test]
    public function test_two_lists_are_compared_in_linear_time(): void
    {
        $apart = false;
        $this->assertLinearTime(static function (int $count) use (&$apart): void {
            $texts = array_map(static fn (int $number): string => \sprintf('/%06d', $number), range(1, $count));
            $left = new PathPrefixes(array_map(static fn (string $text): string => $text.'/a', $texts));
            $right = new PathPrefixes(array_map(static fn (string $text): string => $text.'/b', $texts));
            $apart = $left->startApartFrom($right);
        }, 5_000, 'Texts compared');
        $this->assertTrue($apart);
    }
}
