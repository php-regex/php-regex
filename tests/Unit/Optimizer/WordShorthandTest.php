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

use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A class whose members cover the ASCII word characters stays a class,
 * however its members are spelled: "\w" follows LC_CTYPE without "u". A
 * range inside another or a letter written twice is merged, and the rest
 * keeps the order it is written in. preg_match() agrees on every byte.
 */
final class WordShorthandTest extends TestCase
{
    #[Test]
    #[DataProvider('provideWordClasses')]
    public function test_a_class_of_the_word_characters_stays_a_class(string $pattern, string $optimized): void
    {
        for ($byte = 0; $byte < 256; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($optimized, \chr($byte)), \sprintf('%s and %s on 0x%02X', $pattern, $optimized, $byte));
        }

        $tree = Regex::create(['cache' => null])->parse($pattern)->accept(new Rewriter());
        $this->assertInstanceOf(RegexNode::class, $tree);
        $this->assertSame($optimized, $tree->accept(new PatternPrinter()));
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideWordClasses(): iterable
    {
        yield 'as usually written' => ['pattern' => '/[a-zA-Z0-9_]/', 'optimized' => '/[a-zA-Z0-9_]/'];
        yield 'in another order' => ['pattern' => '/[_0-9A-Za-z]/', 'optimized' => '/[_0-9A-Za-z]/'];
        yield 'with a range inside another' => ['pattern' => '/[a-zA-Z0-9_b-y]/', 'optimized' => '/[0-9A-Z_a-z]/'];
        yield 'with a letter written twice' => ['pattern' => '/[a-zA-Z0-9_q]/', 'optimized' => '/[0-9A-Z_a-z]/'];
        yield 'negated' => ['pattern' => '/[^a-zA-Z0-9_b-y]/', 'optimized' => '/[^0-9A-Z_a-z]/'];
        yield 'with one more character' => ['pattern' => '/[a-zA-Z0-9_-]/', 'optimized' => '/[a-zA-Z0-9_-]/'];
    }
}
