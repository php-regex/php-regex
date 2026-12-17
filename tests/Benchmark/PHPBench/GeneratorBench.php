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

namespace PHPRegex\Tests\Benchmark\PHPBench;

use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\OutputTimeUnit;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\BenchCases;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;

/**
 * Samples drawn from the patterns open-source PHP projects pass to the
 * preg functions (tests/Fixtures/Generator/real-world-patterns.php), each
 * checked by the engine as generate() checks it.
 *
 * The "generator" group draws one sample of every pattern of the list per
 * revolution, from a generator that keeps none of them between two
 * patterns (the cost of the first sample of a pattern, read and judged),
 * and twenty samples in a row of each (the cost of the samples that
 * follow, which is what a data set costs). The "generator-corpus" group
 * draws from one pattern per variant, keyed by a hash of the pattern, the
 * pattern already read: the median over its variants is the cost of one
 * more sample of a usual pattern.
 *
 * A group named on the class would be added to every subject's own: each
 * subject names its group, and the floor stands in both.
 *
 * Every before-method runs the same work once, untimed, to load the code
 * and fill the parser's cache, then resets the peak memory, so mem_peak
 * covers the measured revolutions only; benchNoop's before-method loads
 * the same code first, so its peak is the floor the subjects are read
 * against.
 *
 * Run with: composer bench -- --group=generator
 */
#[Revs(5)]
#[Iterations(5)]
#[Warmup(0)]
#[OutputTimeUnit('milliseconds')]
final class GeneratorBench
{
    private const PATTERNS = __DIR__.'/../../Fixtures/Generator/real-world-patterns.php';

    private SampleGenerator $generator;

    /**
     * @var list<string>
     */
    private array $patterns = [];

    private string $pattern = '';

    public function __construct()
    {
        $this->generator = new SampleGenerator(RegexParser::create());
    }

    /**
     * The memory floor: the same code and patterns loaded, no work.
     */
    #[Groups(['generator', 'generator-corpus'])]
    #[BeforeMethods('setUpNoop')]
    public function benchNoop(): void {}

    /**
     * One sample of each pattern: each one read, judged and compiled
     * before it is drawn from, the tree found in the parser's cache.
     */
    #[Groups(['generator'])]
    #[BeforeMethods('setUpEveryPattern')]
    public function benchFirstSampleOfEveryPattern(): void
    {
        foreach ($this->patterns as $pattern) {
            $this->generator->generate($pattern);
        }
    }

    /**
     * Twenty samples in a row of each pattern, as a data set asks for them.
     */
    #[Groups(['generator'])]
    #[BeforeMethods('setUpEveryPattern')]
    public function benchTwentySamplesOfEveryPattern(): void
    {
        foreach ($this->patterns as $pattern) {
            for ($draw = 0; $draw < 20; $draw++) {
                $this->generator->generate($pattern);
            }
        }
    }

    /**
     * One more sample of a pattern the generator drew from last.
     *
     * @param array{key: string} $params
     */
    #[Groups(['generator-corpus'])]
    #[Revs(200)]
    #[Iterations(3)]
    #[OutputTimeUnit('microseconds')]
    #[BeforeMethods('setUpPattern')]
    #[ParamProviders('providePatterns')]
    public function benchNextSampleWarm(array $params): void
    {
        $this->generator->generate($this->pattern);
    }

    public function setUpEveryPattern(): void
    {
        $this->patterns = array_values(self::patterns());
        $this->generator = new SampleGenerator(RegexParser::create());
        $this->benchFirstSampleOfEveryPattern();
        PeakMemory::reset();
    }

    /**
     * @param array{key: string} $params
     */
    public function setUpPattern(array $params): void
    {
        $this->pattern = self::patterns()[$params['key']] ?? throw new \OutOfBoundsException(\sprintf('No pattern "%s" in the list.', $params['key']));
        $this->generator = new SampleGenerator(RegexParser::create());
        $this->benchNextSampleWarm($params);
        PeakMemory::reset();
    }

    public function setUpNoop(): void
    {
        self::patterns();
        $this->generator = new SampleGenerator(RegexParser::create());
        $this->generator->generate('/a/');
        $this->generator = new SampleGenerator(RegexParser::create());
        PeakMemory::reset();
    }

    /**
     * @return array<string, array{key: string}>
     */
    public function providePatterns(): array
    {
        $params = [];
        foreach (array_keys(self::patterns()) as $key) {
            $params[$key] = ['key' => $key];
        }

        return $params;
    }

    /**
     * The patterns of the list, each keyed by a prefix of its hash.
     *
     * @return array<string, string>
     */
    private static function patterns(): array
    {
        /** @var list<array{pattern: string, origin: string}> $rows */
        $rows = require self::PATTERNS;
        $patterns = [];
        foreach ($rows as $row) {
            $patterns[BenchCases::keyFor($row['pattern'])] = $row['pattern'];
        }

        return $patterns;
    }
}
