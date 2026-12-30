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
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The flags a caller found the pattern does not read, as the linter's
 * useless-flag rules judge them, go from the rewrite with the "s" and the
 * "m" the optimizer drops on its own; the rest of the pattern is rewritten
 * without them. Given none, and with "simplify" off, the optimizer drops the
 * "s" and the "m" alone: that option takes out an "i" nothing reads too.
 * An "i" stays in a pattern the JIT of the target may misread, and 10.50
 * misreads the fewest: the first test names that release.
 */
final class UnusedFlagsTheCallerFoundTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'A', 'ab', 'AB', '_', '-', '1', '1a', '1A', ' ', "\n", "a\n", "<svg>\n", '<SVG ', '<svg>', 'http://x', 'HTTPS://x', 'FTP:', '//', '%41', 'é', "<pre>a</pre>\n", "  <PRE>\nx</PRE>", '[x]', 'xyz', '9Z'];

    #[Test]
    #[DataProvider('provideUnusedFlags')]
    public function test_the_flags_the_caller_found_unused_go(string $pattern, string $unusedFlags, string $optimized, string $withoutThem): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the rewrite finds what the pattern
        // finds, the same groups at the same offsets.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($subject, true)));
        }

        foreach ([true, false] as $verifyWithAutomata) {
            $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50']));
            $options = new OptimizerOptions(verifyWithAutomata: $verifyWithAutomata, simplify: false);

            $result = $optimizer->optimize($pattern, $options, $unusedFlags);
            $this->assertSame($optimized, $result->optimized);
            $this->assertContains(RewriteKind::UnusedFlag, $result->kinds);

            $this->assertSame($withoutThem, $optimizer->optimize($pattern, $options)->optimized, 'Given none, and with "simplify" off, the optimizer drops the "s" and the "m" alone.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, unusedFlags: string, optimized: string, withoutThem: string}>
     */
    public static function provideUnusedFlags(): iterable
    {
        yield 'an i beside an s' => ['pattern' => '#[^a-zA-Z0-9\-\_]#is', 'unusedFlags' => 'i', 'optimized' => '#[^a-zA-Z0-9\-\_]#', 'withoutThem' => '#[^a-zA-Z0-9\-\_]#i'];
        yield 'a D alone' => ['pattern' => '/^<svg[\s>]/iD', 'unusedFlags' => 'D', 'optimized' => '/^<svg[\s>]/i', 'withoutThem' => '/^<svg[\s>]/iD'];
        yield 'a D beside an s' => ['pattern' => '%[^:/@?&=#]+%usD', 'unusedFlags' => 'D', 'optimized' => '%[^:/@?&=#]+%u', 'withoutThem' => '%[^:/@?&=#]+%uD'];
        yield 'an x' => ['pattern' => '~^((https?|ftp|file):)?//~xi', 'unusedFlags' => 'x', 'optimized' => '~^((https?|ftp|file):)?//~i', 'withoutThem' => '~^((https?|ftp|file):)?//~xi'];
        yield 'an x beside a dot that reads s' => ['pattern' => '{(\s*<pre>.+?</pre>)}sx', 'unusedFlags' => 'x', 'optimized' => '{(\s*<pre>.+?</pre>)}s', 'withoutThem' => '{(\s*<pre>.+?</pre>)}sx'];
        yield 'an x beside another rewrite' => ['pattern' => '/[0-9]{1}a/xi', 'unusedFlags' => 'x', 'optimized' => '/\da/i', 'withoutThem' => '/\da/xi'];
        yield 'an i an inline option sets again' => ['pattern' => '/(?i)a/i', 'unusedFlags' => 'i', 'optimized' => '/(?i)a/', 'withoutThem' => '/(?i)a/i'];
        yield 'an i beside a word boundary' => ['pattern' => '/[0-9]-\b/i', 'unusedFlags' => 'i', 'optimized' => '/\d-\b/', 'withoutThem' => '/\d-\b/i'];
        yield 'an i beside a start anchor under m' => ['pattern' => '#(^|\s)[+-,]+([\pL\pM]+)#mui', 'unusedFlags' => 'i', 'optimized' => '#(^|\s)[+,]+([\pL\pM]+)#mu', 'withoutThem' => '#(^|\s)[+,]+([\pL\pM]+)#mui'];
    }

    /**
     * The check compares the rewrite with the pattern under the flags left,
     * which it needs to prove a pattern that reads the text before where the
     * search starts: the other rewrites ship beside the flag, proven, a
     * possessive one included. It never read the flag, which goes on the
     * caller's word: the whole rewrite is not proven.
     */
    #[Test]
    #[DataProvider('provideProvenRewrites')]
    public function test_the_rewrite_beside_the_flags_is_proven_and_the_dropped_flag_is_not(string $pattern, string $unusedFlags, bool $possessive, string $optimized): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the rewrite finds what the pattern
        // finds, the same groups at the same offsets.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($subject, true)));
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null]));
        $options = new OptimizerOptions(possessive: $possessive);

        // The pattern the caller could have written, without the flags.
        $close = (int) strrpos($pattern, '/');
        $beside = $optimizer->optimize(substr($pattern, 0, $close).str_replace(str_split($unusedFlags), '', substr($pattern, $close)), $options);
        $this->assertSame($optimized, $beside->optimized);
        $this->assertTrue($beside->proven);

        $result = $optimizer->optimize($pattern, $options, $unusedFlags);

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame(RewriteKind::UnusedFlag, $result->kinds[\count($result->kinds) - 1], 'The flag is named last, as the "s" and the "m" are.');
        $this->assertContains(RewriteKind::Digits, $result->kinds);
        $this->assertCount(\count(array_unique(array_map(static fn (RewriteKind $kind): string => $kind->name, $result->kinds))), $result->kinds, 'Each kind is named once.');
        $this->assertFalse($result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, unusedFlags: string, possessive: bool, optimized: string}>
     */
    public static function provideProvenRewrites(): iterable
    {
        yield 'a word boundary' => ['pattern' => '/[0-9]-\b/i', 'unusedFlags' => 'i', 'possessive' => false, 'optimized' => '/\d-\b/'];
        yield 'a word boundary, possessive' => ['pattern' => '/[0-9]+y\b/sx', 'unusedFlags' => 'x', 'possessive' => true, 'optimized' => '/\d++y\b/'];
        yield 'a match start reset, possessive refused' => ['pattern' => '/[0-9]+y\K/sx', 'unusedFlags' => 'x', 'possessive' => true, 'optimized' => '/\d+y\K/'];
        yield 'possessive' => ['pattern' => '/[0-9]+-/D', 'unusedFlags' => 'D', 'possessive' => true, 'optimized' => '/\d++-/'];
        yield 'an s the caller names too' => ['pattern' => '/[0-9]+-/sD', 'unusedFlags' => 'sD', 'possessive' => true, 'optimized' => '/\d++-/'];
    }

    /**
     * The optimizer drops the flags it is given and does not look at what
     * they do: told that nothing reads the i of "/a{1}b/i", which matches
     * "AB", it gives "/ab/", which does not.
     */
    #[Test]
    public function test_a_flag_dropped_on_a_wrong_word_is_not_proven(): void
    {
        $this->assertSame([1, 0], [preg_match('/a{1}b/i', 'AB'), preg_match('/ab/', 'AB')]);

        $optimizer = new Optimizer(RegexParser::create(['cache' => null]));
        $result = $optimizer->optimize('/a{1}b/i', null, 'i');

        $this->assertSame('/ab/', $result->optimized);
        $this->assertSame([RewriteKind::CountOfOne, RewriteKind::UnusedFlag], $result->kinds);
        $this->assertFalse($result->proven);

        // A flag the pattern does not hold is not dropped.
        $kept = $optimizer->optimize('/a{1}b/i', null, 'x');
        $this->assertSame('/ab/i', $kept->optimized);
        $this->assertTrue($kept->proven);
    }

    /**
     * A flag the pattern does not hold leaves it as written.
     */
    #[Test]
    public function test_a_flag_the_pattern_does_not_hold_changes_nothing(): void
    {
        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize('/a.c/s', null, 'm');

        $this->assertSame('/a.c/s', $result->optimized);
        $this->assertFalse($result->isChanged());
    }

    /**
     * Only a flag that sets a mode the pattern may leave unread goes: "u",
     * "U" or "n" change how the pattern itself is read.
     */
    #[Test]
    public function test_a_flag_that_changes_how_the_pattern_reads_stays(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: "u" decides what "." matches in "é".
        preg_match('/./u', 'é', $withU);
        preg_match('/./', 'é', $withoutU);
        $this->assertSame([['é'], ["\xC3"]], [$withU, $withoutU]);

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize('/./u', null, 'uUn');

        $this->assertSame('/./u', $result->optimized);
        $this->assertFalse($result->isChanged());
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
