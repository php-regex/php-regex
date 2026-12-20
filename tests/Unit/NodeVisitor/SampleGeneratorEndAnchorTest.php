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

namespace PHPRegex\Tests\Unit\NodeVisitor;

use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An alternative that ends the subject, as "$" in "(\d+(?:\s|$))", leaves
 * no room for the text the rest of the pattern must still add: drawn before
 * it, the sample cannot match. Every seed must give a sample that does.
 */
final class SampleGeneratorEndAnchorTest extends TestCase
{
    private const SEEDS = 32;

    #[Test]
    #[DataProvider('provideTextAfterTheEnd')]
    public function test_no_alternative_ends_the_subject_before_the_text_that_follows(string $pattern): void
    {
        $tree = Regex::create(['cache' => null])->parse($pattern);

        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $sample = $tree->accept($generator);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d gave %s for %s.', $seed, json_encode($sample), $pattern));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideTextAfterTheEnd(): iterable
    {
        yield 'dollar in groups in a row' => ['pattern' => '/(\d+(?:\s|$))(\d+(?:\s|$))(\d+(?:\s|$))/'];
        yield 'dollar in a repeated group' => ['pattern' => '/^(?:\d+(?:,|$)){5}$/'];
        yield 'absolute end' => ['pattern' => '/(?:a|\z)b/'];
        yield 'end before a final newline' => ['pattern' => '/(?:a|\Z)bc/'];
        yield 'one character after an end before a final newline' => ['pattern' => '/(?:a|\Z)b/'];
        yield 'text after an optional part' => ['pattern' => '/(?:a|\z)c?b/'];
        yield 'dollar in a lookahead text overlaps' => ['pattern' => '/^(?=\d+(?:,|$))\d+$/'];
        yield 'dollar ending a longer branch' => ['pattern' => '/(?:x$|y)z/'];
        yield 'dollar in a called group' => ['pattern' => '/(\d(?:-|$))(?1)(?1)/'];
    }

    /**
     * What follows may add nothing: both branches stay drawn.
     */
    #[Test]
    public function test_an_end_before_optional_text_is_still_drawn(): void
    {
        $tree = Regex::create(['cache' => null])->parse('/^(?:a|$)\n?$/');

        $samples = [];
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $sample = $tree->accept($generator);
            $this->assertSame(1, preg_match('/^(?:a|$)\n?$/', $sample), json_encode($sample) ?: '');
            $samples[$sample[0] ?? ''] = true;
        }

        $this->assertEqualsCanonicalizing(['a', '', "\n"], array_keys($samples));
    }

    /**
     * Every branch ends the subject: one is drawn all the same, and "$"
     * still lets the final newline follow.
     */
    #[Test]
    public function test_a_branch_is_drawn_when_every_one_ends_the_subject(): void
    {
        $tree = Regex::create(['cache' => null])->parse('/(?:x$|y$)\n/');

        $samples = [];
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $samples[$tree->accept($generator)] = true;
        }

        $this->assertEqualsCanonicalizing(["x\n", "y\n"], array_keys($samples));
    }

    /**
     * Nothing follows the group: the branch that ends the subject is the
     * only one that matches, and it is still found.
     */
    #[Test]
    #[DataProvider('provideEndsNothingFollows')]
    public function test_an_end_nothing_follows_is_still_drawn(string $pattern): void
    {
        $regex = Regex::create(['cache' => null]);

        for ($call = 0; $call < 20; $call++) {
            $this->assertSame('', $regex->generate($pattern));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideEndsNothingFollows(): iterable
    {
        yield 'dollar' => ['pattern' => '/^(?:$|a)(?<!a)$/'];
        yield 'end before a final newline' => ['pattern' => '/^(?:\Z|a)(?<!a)$/'];
        yield 'absolute end' => ['pattern' => '/^(?:\z|a)(?<!a)$/'];
    }

    /**
     * In a scan, "$" ends the capture read, not the subject: the text the
     * pattern adds after the scan leaves it room.
     */
    #[Test]
    public function test_a_scan_ends_its_capture_whatever_follows(): void
    {
        $pattern = '/(\w+)(*scs:(1)\d+(?:,|$))!/';
        $tree = Regex::create(['cache' => null, 'pcre_version' => '10.47'])->parse($pattern);
        $compiles = false !== @preg_match($pattern, '');

        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $sample = $tree->accept($generator);

            // Before PCRE2 10.47, no engine reads a scan.
            $this->assertSame($compiles ? 1 : false, @preg_match($pattern, $sample), \sprintf('Seed %d gave %s.', $seed, json_encode($sample)));
        }
    }

    /**
     * The last repeat is followed by nothing: it may end the subject.
     */
    #[Test]
    public function test_the_last_repeat_may_end_the_subject(): void
    {
        $tree = Regex::create(['cache' => null])->parse('/^(?:\d(?:,|$)){3}/');

        $endings = [];
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $sample = $tree->accept($generator);
            $this->assertMatchesRegularExpression('/^\d,\d,\d,?$/', $sample);
            $endings[str_ends_with($sample, ',') ? 'comma' : 'end'] = true;
        }

        $this->assertEqualsCanonicalizing(['comma', 'end'], array_keys($endings));
    }

    /**
     * "$" and "\Z" hold before a final newline: a set drawn after either
     * gives that newline, where the set holds it.
     */
    #[Test]
    #[DataProvider('provideSetsAfterAnEndBeforeANewline')]
    public function test_a_set_after_an_end_before_a_final_newline_draws_the_newline(string $pattern): void
    {
        $this->assertSame(1, preg_match($pattern, "a\n"));
        $this->assertSame(0, preg_match($pattern, 'a!'));

        for ($seed = 1; $seed <= 8; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d gave %s.', $seed, json_encode($sample)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSetsAfterAnEndBeforeANewline(): iterable
    {
        yield 'dollar then a negated class' => ['pattern' => '/a$[^a]/'];
        yield 'dollar then a cluster' => ['pattern' => '/a$\X/'];
        yield 'dollar then a POSIX class' => ['pattern' => '/a$[[:cntrl:]]/'];
        yield 'end before a final newline then a character type' => ['pattern' => '/a\Z\W/'];
        yield 'dollar under m then a negated class' => ['pattern' => '/a$[^\S]/m'];
    }

    /**
     * A verb at the start of the pattern sets what a newline is: the set
     * drawn after "$" or "\Z" gives that newline.
     */
    #[Test]
    #[DataProvider('provideSetsAfterAnEndUnderANewlineConvention')]
    public function test_a_set_after_an_end_draws_the_newline_the_pattern_sets(string $pattern, string $matched): void
    {
        $this->assertSame(1, preg_match($pattern, $matched));
        $this->assertSame(0, preg_match($pattern, 'a!'.substr($matched, 2)));

        for ($seed = 1; $seed <= 8; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d gave %s.', $seed, json_encode($sample)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, matched: string}>
     */
    public static function provideSetsAfterAnEndUnderANewlineConvention(): iterable
    {
        yield 'a carriage return' => ['pattern' => '/(*CR)a$[^a]/', 'matched' => "a\r"];
        yield 'a carriage return before the end' => ['pattern' => '/(*CR)a\Z[^a]/', 'matched' => "a\r"];
        yield 'both, the first drawn' => ['pattern' => '/(*CRLF)a$[^a]\n/', 'matched' => "a\r\n"];
        yield 'either' => ['pattern' => '/(*ANYCRLF)a$[^a]/', 'matched' => "a\r"];
        yield 'any Unicode newline' => ['pattern' => '/(*ANY)a$[^a\n\r]/', 'matched' => "a\x0B"];
        yield 'the zero byte' => ['pattern' => '/(*NUL)a$[^a]/', 'matched' => "a\x00"];
        yield 'a line feed, after another verb' => ['pattern' => '/(*CR)(*LF)a$[^a]/', 'matched' => "a\n"];
    }

    /**
     * Under "m", "$" ends a line, not the subject: text may follow it.
     */
    #[Test]
    public function test_a_line_end_is_drawn_before_more_text(): void
    {
        $tree = Regex::create(['cache' => null])->parse('/(?:a|$)b/m');

        $samples = [];
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $samples[$tree->accept($generator)] = true;
        }

        $this->assertEqualsCanonicalizing(['ab', 'b'], array_keys($samples));
    }
}
