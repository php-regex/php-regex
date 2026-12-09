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
use PHPRegex\Transpiler\Target\JavaScript\JavaScriptPrinter;
use PHPRegex\Transpiler\TranspileContext;
use PHPRegex\Transpiler\TranspileOptions;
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
     * A context built without the release the pattern is read for reads
     * "\w" as the newest PCRE2 does.
     */
    #[Test]
    public function test_a_context_that_names_no_release_reads_the_word_class_as_the_newest_pcre2(): void
    {
        $ast = Regex::create(['cache' => null])->parse('/\w/u');

        $printed = $ast->accept(new JavaScriptPrinter(new TranspileContext('/\w/u', 'u', new TranspileOptions()), false, '/'));

        $this->assertSame('[\p{L}\p{N}_\p{Mn}\p{Pc}]', $printed);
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
