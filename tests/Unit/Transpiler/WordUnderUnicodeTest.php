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

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under u "\w" takes the non-spacing marks and the connector punctuation
 * from PCRE2 10.43. The class written for it is the one the PCRE2 the
 * parser reads for takes, whatever PCRE2 runs the transpiler.
 */
final class WordUnderUnicodeTest extends TestCase
{
    #[Test]
    #[DataProvider('provideDialects')]
    public function test_the_word_class_is_the_one_the_pcre2_read_for_takes(string $dialect, string $before, string $from): void
    {
        $this->assertSame($before, Regex::create(['cache' => null, 'pcre_version' => '10.42'])->transpile('/\w/u', $dialect)->pattern);
        $this->assertSame($from, Regex::create(['cache' => null, 'pcre_version' => '10.44'])->transpile('/\w/u', $dialect)->pattern);

        // Oracle: read for the running PCRE2, the class takes U+0300 where
        // preg_match() does.
        $running = 1 === preg_match('/^\w$/u', "\u{300}");
        $this->assertSame($running ? $from : $before, Regex::create(['cache' => null])->transpile('/\w/u', $dialect)->pattern);
    }

    /**
     * @return iterable<string, array{dialect: string, before: string, from: string}>
     */
    public static function provideDialects(): iterable
    {
        yield 'JavaScript' => ['dialect' => 'javascript', 'before' => '[\p{L}\p{N}_]', 'from' => '[\p{L}\p{N}_\p{Mn}\p{Pc}]'];
        yield 'Go' => ['dialect' => 'go', 'before' => '[\p{L}\p{N}_]', 'from' => '[\p{L}\p{N}_\p{Mn}\p{Pc}]'];
        yield 'Rust' => ['dialect' => 'rust', 'before' => '[\p{L}\p{N}_]', 'from' => '[\p{L}\p{N}_\p{Mn}\p{Pc}]'];
    }
}
