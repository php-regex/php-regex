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

namespace PHPRegex\Tests\Integration\Transpiler;

use PHPRegex\Tests\Integration\Transpiler\Oracle\DifferentialRun;
use PHPRegex\Tests\Integration\Transpiler\Oracle\OracleCorpus;
use PHPRegex\Tests\Integration\Transpiler\Oracle\TargetEngine;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The transpiler checked against the engines it writes for: each pattern
 * of the corpus is matched by preg_match() and, transpiled, by Node's
 * RegExp, Python's re, Go's regexp or Rust's regex, on the same subjects,
 * and both must find the same match and the same groups. A pattern the
 * transpiler refuses is left out; one it transpiles into something that
 * matches otherwise, or that the engine does not compile, fails the test.
 *
 * The engines are child processes, Node 20 or later, Python 3.11 or later,
 * Go, and the regex crate Cargo builds from Oracle/rust/Cargo.lock
 * (TRANSPILER_ORACLE_NODE, TRANSPILER_ORACLE_PYTHON, TRANSPILER_ORACLE_GO
 * and TRANSPILER_ORACLE_CARGO name other binaries). Python is checked for
 * any release, for 3.11 or later, where atomic groups are written and
 * possessive quantifiers as atomic groups, and for 3.11.5 or later, where
 * possessive quantifiers are written as they are. Rust is checked for any
 * release of the crate, which is written for regex 1.9, for 1.10 or
 * later, where the start and the end of a word are written, and for
 * 1.13.2 or later, where nothing is written around: the crate of the lock
 * reads the three alike. The group runs on its own, and fails on an engine
 * missing:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class TargetEngineOracleTest extends TestCase
{
    /**
     * How many random patterns join the fixtures.
     */
    private const GENERATED = 3000;

    /**
     * The fewest comparisons a run makes: fewer means the corpus or the
     * subjects shrank, and the run checks less than it claims.
     */
    private const MINIMUM_COMPARISONS = 100000;

    private static ?OracleCorpus $corpus = null;

    /**
     * @var list<string>|null
     */
    private static ?array $patterns = null;

    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_engine_matches_what_preg_match_matches(string $target, ?string $pythonVersion = null, ?string $rustRegexVersion = null): void
    {
        [$engine, $needs, $variable] = match ($target) {
            'python' => [TargetEngine::python(), 'Python 3.11 or later', 'TRANSPILER_ORACLE_PYTHON'],
            'go' => [TargetEngine::go(), 'Go', 'TRANSPILER_ORACLE_GO'],
            'rust' => [TargetEngine::rust(), 'Cargo', 'TRANSPILER_ORACLE_CARGO'],
            default => [TargetEngine::node(), 'Node 20 or later', 'TRANSPILER_ORACLE_NODE'],
        };
        // The group runs when it is asked for: an engine missing, or one
        // installed that cannot build the oracle, fails the run, with what
        // the toolchain said.
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: %s names another binary.', $target, $needs, $variable));
        $this->assertNull($engine->buildError(), \sprintf('The %s oracle does not build with the %s installed here.', $target, $needs));

        self::$corpus ??= new OracleCorpus(\dirname(__DIR__, 3));
        self::$patterns ??= self::$corpus->patterns(self::GENERATED);
        $run = (new DifferentialRun($target, $engine, self::$corpus, self::$patterns, new TranspileOptions(pythonVersion: $pythonVersion, rustRegexVersion: $rustRegexVersion)))->run();

        $summary = \sprintf(
            '%d patterns, %d transpiled, %d refused, %d warned of a repeat PCRE2 makes possessive; %d comparisons, %d differ; %d patterns unanswered by %s; %d subjects left out for a Unicode table of another version (PCRE2 %s, Unicode %s; %s, Unicode %s), %d for a match inside a surrogate pair, %d for a newline that ends them under a pattern warned of reading it otherwise, %d for a class PCRE2 %s compiles without some of its characters.',
            $run->checked,
            $run->transpiled,
            $run->refused,
            $run->warned,
            $run->comparisons,
            \count($run->divergences),
            $run->timedOut,
            $engine->name,
            \PCRE_VERSION,
            $run->pcreUnicode ?? 'unknown',
            $engine->name,
            $run->engineUnicode ?? 'unknown',
            $run->tableSkews,
            $run->insidePairs,
            $run->finalNewlines,
            $run->classDefects,
            \PCRE_VERSION,
        );

        $this->assertGreaterThanOrEqual(self::MINIMUM_COMPARISONS, $run->comparisons, $summary);
        $this->assertSame([], \array_slice($run->divergences, 0, 25), $summary);
    }

    /**
     * @return iterable<string, array{target: string, pythonVersion?: string, rustRegexVersion?: string}>
     */
    public static function provideTargets(): iterable
    {
        yield 'javascript' => ['target' => 'javascript'];
        yield 'html_pattern' => ['target' => 'html_pattern'];
        yield 'python' => ['target' => 'python'];
        yield 'python 3.11' => ['target' => 'python', 'pythonVersion' => '3.11'];
        yield 'python 3.11.5' => ['target' => 'python', 'pythonVersion' => '3.11.5'];
        yield 'go' => ['target' => 'go'];
        yield 'rust' => ['target' => 'rust'];
        yield 'rust 1.10' => ['target' => 'rust', 'rustRegexVersion' => '1.10'];
        yield 'rust 1.13.2' => ['target' => 'rust', 'rustRegexVersion' => '1.13.2'];
    }
}
