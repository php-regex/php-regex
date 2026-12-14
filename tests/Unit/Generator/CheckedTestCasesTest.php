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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreError;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every case the generator hands out is one the running engine agrees
 * with: preg_match() gives 1 on each matching case and 0 on each
 * non-matching one.
 */
final class CheckedTestCasesTest extends TestCase
{
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_every_case_is_what_preg_match_says(string $pattern): void
    {
        $cases = $this->cases($pattern);

        foreach ($cases['matching'] as $subject) {
            $this->assertSame(1, preg_match($pattern, $subject), $pattern.' does not match '.json_encode($subject));
        }

        foreach ($cases['non_matching'] as $subject) {
            $this->assertSame(0, preg_match($pattern, $subject), $pattern.' matches '.json_encode($subject));
        }

        $this->assertNotSame([], $cases['matching'], $pattern);
        $this->assertNotSame([], $cases['non_matching'], $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatterns(): iterable
    {
        yield 'an alternation' => ['pattern' => '/foo|bar/'];
        yield 'anchored digits' => ['pattern' => '/^\d{3}$/'];
        yield 'an email shape' => ['pattern' => '/^[a-z]+@[a-z]+\.com$/'];
        yield 'an optional letter' => ['pattern' => '/colou?r/'];
        yield 'a lookahead' => ['pattern' => '/^(?=\d)\w+$/'];
        yield 'a backreference' => ['pattern' => '/^(a|b)\1$/'];
        yield 'a caseless literal' => ['pattern' => '/^abc$/i'];
        yield 'a multibyte class' => ['pattern' => '/^[éè]+$/u'];
        yield 'extended mode' => ['pattern' => '/^ a b c $/x'];
        yield 'a counted repeat' => ['pattern' => '/\d{3}-\d{4}/'];
    }

    /**
     * The non-matching cases start with one near miss: a matching case
     * with one edit, a character removed, added or changed, or two
     * neighbours swapped, which the engine refuses. It is the string a
     * rule that is too loose would take.
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_non_matching_cases_start_with_one_near_miss(string $pattern): void
    {
        $cases = $this->cases($pattern);
        $unicode = str_contains(substr($pattern, (int) strrpos($pattern, '/')), 'u');
        $split = static fn (string $text): array => $unicode ? mb_str_split($text, 1, 'UTF-8') : ('' === $text ? [] : str_split($text));

        $this->assertNotSame([], $cases['matching'], $pattern);
        $this->assertArrayHasKey(0, $cases['non_matching'], $pattern);
        $nearMiss = $cases['non_matching'][0];

        $this->assertSame(1, preg_match($pattern, $cases['matching'][0]));
        $this->assertSame(0, preg_match($pattern, $nearMiss), $pattern.' matches '.json_encode($nearMiss));
        $this->assertTrue(self::isOneEditApart($split($cases['matching'][0]), $split($nearMiss)), \sprintf('%s is not one edit away from %s.', json_encode($nearMiss), json_encode($cases['matching'][0])));

        $this->assertSame($cases, $this->cases($pattern), 'The same cases again.');
    }

    /**
     * One near miss, and no more: the cases built from the bounds of the
     * pattern follow it, and none of them is pushed out of the list.
     * Oracle: "/^\w{3,16}$/" refuses two word characters and seventeen;
     * "/^\d{3}$/" refuses two digits and four.
     *
     * @param list<string> $boundaries
     */
    #[Test]
    #[DataProvider('providePatternsWithBoundaryCases')]
    public function test_the_near_miss_pushes_no_boundary_case_out(string $pattern, array $boundaries): void
    {
        $cases = $this->cases($pattern);

        $this->assertCount(3, $cases['non_matching']);
        $this->assertSame($boundaries, \array_slice($cases['non_matching'], 1));
        foreach ($cases['non_matching'] as $nonMatching) {
            $this->assertSame(0, preg_match($pattern, $nonMatching), var_export($nonMatching, true));
        }

        $this->assertNotContains($cases['non_matching'][0], $boundaries);
        $this->assertTrue(self::isOneEditApart(str_split($cases['matching'][0]), '' === $cases['non_matching'][0] ? [] : str_split($cases['non_matching'][0])));
    }

    /**
     * @return iterable<string, array{pattern: string, boundaries: list<string>}>
     */
    public static function providePatternsWithBoundaryCases(): iterable
    {
        yield 'a word of three to sixteen' => ['pattern' => '/^\w{3,16}$/', 'boundaries' => ['aa', str_repeat('a', 17)]];
        yield 'three digits' => ['pattern' => '/^\d{3}$/', 'boundaries' => ['00', '0000']];
    }

    /**
     * A near miss is no reason to cut a long case into its characters: a
     * matching case past 65,536 bytes is edited by none, and its pattern
     * keeps the cases its counts give.
     */
    #[Test]
    public function test_a_long_matching_case_is_not_edited(): void
    {
        $cases = $this->cases('/^(?:a{1000}){70}$/');

        $this->assertSame([str_repeat('a', 70000)], $cases['matching']);
        $this->assertSame([str_repeat('a', 69000), str_repeat('a', 71000), ''], $cases['non_matching']);
        $this->assertSame(1, preg_match('/^(?:a{1000}){70}$/', $cases['matching'][0]));
        foreach ($cases['non_matching'] as $nonMatching) {
            $this->assertSame(0, preg_match('/^(?:a{1000}){70}$/', $nonMatching));
        }
    }

    #[Test]
    public function test_a_case_the_engine_contradicts_is_dropped(): void
    {
        $this->assertSame(1, preg_match('/foo|bar/', 'bar'));

        $this->assertNotContains('bar', $this->cases('/foo|bar/')['non_matching']);
    }

    /**
     * "a*" matches the empty string at the start of every subject: no
     * string is a non-matching case.
     */
    #[Test]
    public function test_a_pattern_that_matches_every_subject_has_no_non_matching_case(): void
    {
        $this->assertSame([], $this->cases('/a*/')['non_matching']);
    }

    #[Test]
    public function test_a_pattern_the_engine_refuses_has_no_case(): void
    {
        // A lookbehind of unbounded length: it parses, PCRE refuses it.
        $pattern = '/(?<=b+a)x/';
        $this->assertInstanceOf(PcreError::class, (new PcreEngine())->compile($pattern));

        $this->assertSame(['matching' => [], 'non_matching' => []], $this->cases($pattern));
    }

    /**
     * A matching case the heuristics miss, as a reference to a group, is a
     * sample drawn with the parser the generator was built with: one that
     * refuses the pattern draws none.
     */
    #[Test]
    public function test_the_samples_a_case_is_drawn_from_are_read_with_the_parser_given(): void
    {
        $tree = Regex::create(['cache' => null])->parse('/^(a)\1$/');
        $this->assertSame(0, preg_match('/^(a)\1$/', 'a'));

        $this->assertSame(['aa'], $tree->accept(new TestCaseGenerator())['matching']);
        $this->assertSame(['aa'], $tree->accept(new TestCaseGenerator(RegexParser::create(['cache' => null])))['matching']);
        $this->assertSame([], $tree->accept(new TestCaseGenerator(RegexParser::create(['cache' => null, 'max_pattern_length' => 5])))['matching']);
        $this->assertSame(['parser'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), (new \ReflectionMethod(TestCaseGenerator::class, '__construct'))->getParameters()));
    }

    /**
     * @return array{matching: array<string>, non_matching: array<string>}
     */
    private function cases(string $pattern): array
    {
        return Regex::create(['cache' => null, 'runtime_pcre_validation' => false])->parse($pattern)->accept(new TestCaseGenerator());
    }

    /**
     * Whether one edit turns a string into another: a character removed,
     * added or changed, or two neighbours swapped.
     *
     * @param list<string> $from
     * @param list<string> $to
     */
    private static function isOneEditApart(array $from, array $to): bool
    {
        $difference = \count($to) - \count($from);
        if (abs($difference) > 1 || $from === $to) {
            return false;
        }

        $start = 0;
        while (isset($from[$start], $to[$start]) && $from[$start] === $to[$start]) {
            $start++;
        }

        if (0 !== $difference) {
            [$longer, $shorter] = $difference > 0 ? [$to, $from] : [$from, $to];

            return \array_slice($longer, $start + 1) === \array_slice($shorter, $start);
        }

        return \array_slice($from, $start + 1) === \array_slice($to, $start + 1)
            || (isset($from[$start + 1], $to[$start + 1]) && $from[$start] === $to[$start + 1] && $from[$start + 1] === $to[$start] && \array_slice($from, $start + 2) === \array_slice($to, $start + 2));
    }
}
