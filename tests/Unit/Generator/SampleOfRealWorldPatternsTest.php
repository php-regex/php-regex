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

use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The patterns open-source PHP projects pass to the preg functions, read
 * in their sources: the generator draws a sample of every one, and
 * preg_match() matches it. One generator draws them all, as a long-lived
 * one does, from three seeds each.
 */
final class SampleOfRealWorldPatternsTest extends TestCase
{
    use PcreGates;

    private const PATTERNS = __DIR__.'/../../Fixtures/Generator/real-world-patterns.php';

    /**
     * @var array<int, SampleGenerator>
     */
    private static array $generators = [];

    public static function tearDownAfterClass(): void
    {
        self::$generators = [];
    }

    #[Test]
    #[DataProvider('provideRealWorldPatterns')]
    public function test_a_pattern_read_in_a_project_has_a_sample_the_engine_matches(string $pattern, string $origin): void
    {
        $this->requiresCompile($pattern);

        foreach ([1, 2, 3] as $seed) {
            self::$generators[$seed] ??= new SampleGenerator(RegexParser::create(), seed: $seed);
            $sample = self::$generators[$seed]->generate($pattern);

            // The oracle: the engine itself, as the project calls it.
            $this->assertSame(1, preg_match($pattern, $sample), \sprintf('Seed %d drew %s for %s (%s).', $seed, var_export($sample, true), $pattern, $origin));
            $this->assertSame($sample, self::$generators[$seed]->generate($pattern), 'The pattern drawn from last draws the same sample again.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, origin: string}>
     */
    public static function provideRealWorldPatterns(): iterable
    {
        /** @var list<array{pattern: string, origin: string}> $rows */
        $rows = require self::PATTERNS;
        foreach ($rows as $index => $row) {
            // Named by where it was read and its rank in the list: a
            // pattern is no name a report or a filter can carry.
            yield \sprintf('#%d %s', $index, $row['origin']) => $row;
        }
    }

    /**
     * A data set is named by the file its pattern was read in and its
     * rank, in characters a report prints as they are.
     */
    #[Test]
    public function test_the_data_sets_are_named_by_their_origin(): void
    {
        $names = 0;
        foreach (self::provideRealWorldPatterns() as $name => $row) {
            $this->assertMatchesRegularExpression('{^#\d+ [\w.-]+/[\w.-]+ [\w./-]+\.php$}', $name);
            $this->assertStringEndsWith(' '.$row['origin'], $name);
            $names++;
        }

        $this->assertGreaterThan(600, $names);
    }

    #[Test]
    public function test_the_list_names_where_each_pattern_was_read(): void
    {
        /** @var list<array{pattern: string, origin: string}> $rows */
        $rows = require self::PATTERNS;

        $this->assertGreaterThan(600, \count($rows));
        $this->assertCount(\count($rows), array_unique(array_column($rows, 'pattern')), 'Each pattern stands once in the list.');
        foreach ($rows as $row) {
            $this->assertSame(['pattern', 'origin'], array_keys($row));
            $this->assertMatchesRegularExpression('{^[\w.-]+/[\w.-]+ \S+\.php$}', $row['origin'], 'A repository, then the file the pattern was read in.');
        }
    }
}
