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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\Command\AnalyzeCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\StringListAssertions;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JSON of a ReDoS analysis, pinned key by key, for each kind of result.
 */
final class RedosJsonShapeTest extends TestCase
{
    use PcreGates;
    use StringListAssertions;

    private const KEYS = [
        'severity', 'score', 'mode', 'confirmed', 'confidence', 'vulnerable_part',
        'trigger', 'false_positive_risk', 'suggested_rewrite', 'recommendations', 'error', 'findings',
        'hotspots', 'confirmation',
        // The verdict.
        'complexity', 'degree', 'proof', 'witness', 'replayed', 'abstractions',
        // What was judged, then what computed it.
        'target', 'runtime', 'analysis_version',
        // The search cost.
        'search_cost',
        // The ceiling on the steps of one attempt.
        'upper_bound_degree',
        // The search cost of the functions that look for every match.
        'every_match_search_cost',
        // Whether the degree is a lower bound.
        'lower_bound',
    ];

    /**
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('provideResults')]
    public function test_redos_json_keys_and_verdict_values(string $pattern, RedosMode $mode, array $expected): void
    {
        $json = self::decode(json_encode((new RedosAnalyzer())->analyze($pattern, new RedosOptions($mode)), \JSON_THROW_ON_ERROR));

        $this->assertJsonShape($json, $expected);
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('provideResults')]
    public function test_redos_json_shape_through_the_analyze_command(string $pattern, RedosMode $mode, array $expected): void
    {
        $arguments = [$pattern, '--format=json', '--redos-mode='.$mode->value];
        $input = new Input('analyze', $arguments, new GlobalOptions(false, false, false, true, null, null), []);

        ob_start();

        try {
            (new AnalyzeCommand())->run($input, OutputFactory::create());
        } finally {
            $buffer = (string) ob_get_clean();
        }

        $payload = self::decode($buffer);
        $this->assertIsArray($payload['redos'] ?? null, $buffer);
        /** @var array<string, mixed> $redos */
        $redos = $payload['redos'];

        $this->assertJsonShape($redos, $expected);
    }

    /**
     * @return iterable<string, array{pattern: string, mode: RedosMode, expected: array<string, mixed>}>
     */
    public static function provideResults(): iterable
    {
        yield 'proven exponential' => ['pattern' => '/(a+)+$/', 'mode' => RedosMode::Theoretical, 'expected' => [
            'severity' => 'critical',
            'confidence' => 'medium',
            'complexity' => 'exponential',
            'degree' => null,
            'proof' => 'proven',
            'replayed' => null,
            'abstractions' => [],
            'search_cost' => null,
        ]];
        yield 'proven polynomial' => ['pattern' => '/a*a*a*$/', 'mode' => RedosMode::Theoretical, 'expected' => [
            'severity' => 'high',
            'confidence' => 'medium',
            'complexity' => 'polynomial',
            'degree' => 3,
            'proof' => 'proven',
            'replayed' => null,
            'abstractions' => [],
            'search_cost' => null,
        ]];
        // One attempt is linear, but the search retries it in a run of "a":
        // 24.4 / 95.2 ms on "a"x10k/20k."x" with pcre.jit=0 (measured, not
        // asserted). The search cost is checked below.
        yield 'proven safe' => ['pattern' => '/(?>a+)+$/', 'mode' => RedosMode::Theoretical, 'expected' => [
            'severity' => 'safe',
            'confidence' => 'high',
            'complexity' => 'linear',
            'degree' => null,
            'proof' => 'proven',
            'witness' => null,
            'replayed' => null,
            'abstractions' => [],
        ]];
        // One attempt is linear; the unanchored search retries it in the run.
        yield 'proven safe attempt, quadratic search' => ['pattern' => '/\\s+$/', 'mode' => RedosMode::Theoretical, 'expected' => [
            'severity' => 'safe',
            'complexity' => 'linear',
            'degree' => null,
            'proof' => 'proven',
            'witness' => null,
            'replayed' => null,
            'abstractions' => [],
        ]];
        // A backreference to a group of many texts is out of the model; the
        // heuristics judge it medium.
        yield 'heuristic' => ['pattern' => '/(a+)\1+/', 'mode' => RedosMode::Theoretical, 'expected' => [
            'severity' => 'medium',
            'complexity' => 'unknown',
            'degree' => null,
            'proof' => 'heuristic',
            'witness' => null,
            'replayed' => null,
            'search_cost' => null,
        ]];
        yield 'not analyzed' => ['pattern' => '/(a+)+$/', 'mode' => RedosMode::Off, 'expected' => [
            'severity' => 'safe',
            'complexity' => 'unknown',
            'degree' => null,
            'proof' => 'not_analyzed',
            'witness' => null,
            'replayed' => null,
            'abstractions' => [],
            'search_cost' => null,
        ]];
    }

    /**
     * @param array<mixed>         $json
     * @param array<string, mixed> $expected
     */
    private function assertJsonShape(array $json, array $expected): void
    {
        $actualKeys = array_keys($json);
        $expectedKeys = self::KEYS;
        sort($actualKeys);
        sort($expectedKeys);
        $this->assertSame($expectedKeys, $actualKeys);

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $json[$key], $key);
        }

        $this->assertSame(RedosAnalyzer::ANALYSIS_VERSION, $json['analysis_version']);
        $this->assertSame(['php' => \PHP_VERSION, 'pcre' => explode(' ', \PCRE_VERSION)[0]], $json['runtime']);
        $this->assertSame(PcreTarget::runtime()->toArray(), $json['target']);
        $this->assertIsArray($json['abstractions']);

        if (null !== ($json['search_cost'] ?? null)) {
            $this->assertIsArray($json['search_cost']);
            $this->assertSame(['degree', 'cause', 'witness', 'replayed'], array_keys($json['search_cost']));
            $this->assertSame(2, $json['search_cost']['degree']);
            $this->assertSame('unanchored_search', $json['search_cost']['cause']);
            $this->assertIsArray($json['search_cost']['witness']);
            $this->assertSame(['prefix', 'run', 'breaker'], array_keys($json['search_cost']['witness']));
            self::assertOnlyStrings($json['search_cost']['witness']);
        } elseif (!\array_key_exists('search_cost', $expected)) {
            $this->fail('A row expecting a search cost got none.');
        }

        if (\array_key_exists('witness', $expected)) {
            return;
        }

        // Vulnerable verdicts: the escaped witness parts, never the input for n pumps.
        $this->assertIsArray($json['witness']);
        $this->assertSame(['prefix', 'pump', 'suffix', 'call', 'min_repetitions', 'min_repetitions_under_jit'], array_keys($json['witness']));
        $this->assertSame(0, $json['witness']['min_repetitions']);
        // The steps of a polynomial are counted without the JIT alone.
        $this->assertSame(self::runsTheJit() && 'exponential' === $json['complexity'] ? 0 : null, $json['witness']['min_repetitions_under_jit']);
        self::assertOnlyStrings(array_diff_key($json['witness'], ['min_repetitions' => true, 'min_repetitions_under_jit' => true]));
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
