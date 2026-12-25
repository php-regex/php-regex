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

use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPRegex\Transpiler\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 reads the second alternative of a group repeated no time as the
 * item the pattern opens with: "/(?:x|.*){0}a/" finds nothing in "ba". The
 * targets skip such a group, as the pattern without it does, and find "a"
 * (Node 24 for JavaScript and the HTML pattern attribute, Python 3.11 for
 * re, checked by the transpiler oracle): such a pattern is refused, where
 * the group holds there a repeat from zero without bound, an anchor, an
 * assertion or a lookahead.
 */
final class ZeroRepeatRefusalTest extends TestCase
{
    private const MESSAGE = 'A group repeated no time that holds, in an alternative after its first, a repeat from zero without bound, an anchor, an assertion or a positive lookahead cannot be carried into this target: PCRE2 reads that alternative as the item the pattern opens with, "/(?:x|.*){0}a/" finding nothing in "ba", where the target finds "a".';

    #[Test]
    #[DataProvider('provideStartsMovedByAZeroRepeat')]
    public function test_a_zero_repeat_that_moves_the_start_is_refused(string $dialect, string $pattern, string $skipped, string $subject, int $offset): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, and 10.39 to 10.44: the engine
        // finds nothing where the pattern read as the target reads it, the
        // group skipped, finds a match, with the JIT and without.
        $this->assertSame([0, 1], [preg_match($pattern, $subject), preg_match($skipped, $subject)]);
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($skipped), $subject)]);

        try {
            self::transpiler()->transpile($pattern, $dialect, new TranspileOptions(pythonVersion: '3.11'));
            $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
        } catch (TranspileException $e) {
            $this->assertSame(self::MESSAGE, $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{dialect: string, pattern: string, skipped: string, subject: string, offset: int}>
     */
    public static function provideStartsMovedByAZeroRepeat(): iterable
    {
        foreach (['javascript', 'html_pattern', 'python'] as $dialect) {
            yield 'a dot repeated in a later alternative, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x|.*){0}a/', 'skipped' => '/a/', 'subject' => 'ba', 'offset' => 0];
            yield 'a lookahead in a later alternative, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x|(?=a)){0}\w/', 'skipped' => '/\w/', 'subject' => "\tb", 'offset' => 0];
            yield 'a dot repeated in a zero repeat nested in a later alternative, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:x|(?:y|.*){0}){0}a/', 'skipped' => '/a/', 'subject' => 'ba', 'offset' => 0];
            yield 'an anchor in a later alternative after a zero repeat of one alternative, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?:y){0}(?:x|^){0}a/', 'skipped' => '/a/', 'subject' => 'ba', 'offset' => 8];
            yield 'an anchor in the second branch of a condition, for '.$dialect => ['dialect' => $dialect, 'pattern' => '/(?(1)x|^){0}a(b)?/', 'skipped' => '/a(b)?/', 'subject' => 'ba', 'offset' => 0];
        }
    }

    /**
     * A group repeated no time whose later alternatives hold none of those
     * is written as before: the engine finds what it finds without it, with
     * the JIT and without, on every subject over "a", "b", "x" and "\n" up to
     * three characters.
     */
    #[Test]
    #[DataProvider('provideZeroRepeatsReadAsNothing')]
    public function test_a_zero_repeat_pcre_steps_over_is_written(string $dialect, string $pattern, string $skipped, string $literal): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(preg_match($skipped, $subject), preg_match($pattern, $subject), 'Oracle: '.json_encode($subject));
            $this->assertSame(preg_match(PcreInterpreter::pattern($skipped), $subject), preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle without the JIT: '.json_encode($subject));
        }

        $this->assertSame($literal, self::transpiler()->transpile($pattern, $dialect, new TranspileOptions(pythonVersion: '3.11'))->literal);
    }

    /**
     * @return iterable<string, array{dialect: string, pattern: string, skipped: string, literal: string}>
     */
    public static function provideZeroRepeatsReadAsNothing(): iterable
    {
        yield 'a dot repeated from one in a later alternative, for javascript' => ['dialect' => 'javascript', 'pattern' => '/(?:x|.+){0}a/', 'skipped' => '/a/', 'literal' => '/(?:x|[^\n]+){0}a/'];
        yield 'a dot repeated in the first alternative, for html_pattern' => ['dialect' => 'html_pattern', 'pattern' => '/(?:.*|x){0}a/', 'skipped' => '/a/', 'literal' => '[\s\S]*(?:(?:[^\n]*|x){0}a)[\s\S]*'];
        yield 'an anchor in the first alternative, for python' => ['dialect' => 'python', 'pattern' => '/(?:^|x){0}a/', 'skipped' => '/a/', 'literal' => "r'(?a)(?:^|x){0}a'"];
        yield 'a negative lookahead in a later alternative, for javascript' => ['dialect' => 'javascript', 'pattern' => '/(?:x|(?!a)){0}a/', 'skipped' => '/a/', 'literal' => '/(?:x|(?!a)){0}a/'];
        yield 'a dot repeated in a group repeated once at most, for javascript' => ['dialect' => 'javascript', 'pattern' => '/(?:x|.*)?b/', 'skipped' => '/(?:x|.*|)b/', 'literal' => '/(?:x|[^\n]*)?b/'];
    }

    private static function transpiler(): Transpiler
    {
        return new Transpiler(RegexParser::create(['cache' => null]));
    }

    /**
     * Every string over "a", "b", "x" and "\n", up to three characters.
     *
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = [''];
        $last = [''];
        for ($length = 1; $length <= 3; $length++) {
            $next = [];
            foreach ($last as $prefix) {
                foreach (['a', 'b', 'x', "\n"] as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            array_push($subjects, ...$next);
            $last = $next;
        }

        return $subjects;
    }
}
