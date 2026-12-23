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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Redos\Hotspot;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A proven verdict names the loop its attack pumps: the risky part, the one
 * hotspot and the culprit are that loop, the one whose rounds read the pump
 * in more than one way, the outermost of them. The heuristics speak only
 * without a proof: where they name another part of the pattern, or nothing,
 * the proof's loop stands, and none of their generic advice is kept.
 *
 * Each row is checked on the engine: the witness exhausts the backtrack
 * limit, and the same witness, as long again and more, runs within it once
 * the loop named is made possessive, or atomic.
 *
 * Engine: PHP 8.4.29 / PCRE2 10.49, pcre.backtrack_limit 1000000. The
 * witness fails at 61 bytes on the changelog pattern, 19 on the dashes,
 * 95 on the crop sizes, 230 on the element names, 20 on the nested plus.
 */
final class RedosPumpedLoopTest extends TestCase
{
    private const MAX_INPUT_LENGTH = 400;

    private string|false $backtrackLimit = false;

    protected function setUp(): void
    {
        $this->backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000000');
    }

    protected function tearDown(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, loop: string, start: int, end: int}>
     */
    public static function provideExponentialPatterns(): iterable
    {
        // The heuristics name "[^"]|\\." at 31-39, the first of three alike
        // alternations: the attack pumps the third.
        yield 'a changelog link title in parentheses' => [
            'pattern' => '/^\[([^]]+)\]: *(\S+(?: +(?:"(?:[^"]|\\\\.)*"|\'(?:[^\']|\\\\.)*\'|\((?:[^()]|\\\\.)*\)))?)\s*\Z/m',
            'loop' => '(?:[^()]|\\\\.)*',
            'start' => 61,
            'end' => 75,
        ];
        // The heuristics name "^|\n|<p>" at 3-13, the loop before it.
        yield 'a run of dashes in a repeated choice' => [
            'pattern' => '/(?:^|\n|\<p\>)+(?:[\-–—]+|\&#8211;|\&#8212;|\*)+\h+(.*)/mi',
            'loop' => '(?:[\-–—]+|\&#8211;|\&#8212;|\*)+',
            'start' => 15,
            'end' => 52,
        ];
        // The heuristics name nothing in either of the two below.
        yield 'crop sizes whose optional parts split one round in two' => [
            'pattern' => '/^(crop)(-[\d]{1,3}-[\d]{1,3}(?:-[\d]{1,3}(?:\.\d+)?)?)*$/',
            'loop' => '(-[\d]{1,3}-[\d]{1,3}(?:-[\d]{1,3}(?:\.\d+)?)?)*',
            'start' => 7,
            'end' => 55,
        ];
        yield 'element names joined by "and"' => [
            'pattern' => '(^[\d.\s]*The (?:\w+, )*(?:(?:\w+ )?and )*\w+ elements?\s*$)',
            'loop' => '(?:(?:\w+ )?and )*',
            'start' => 23,
            'end' => 41,
        ];
        // The inner loop alone reads the pump one way: the outer one's
        // rounds split it.
        yield 'a nested plus' => [
            'pattern' => '/^(a+)+$/',
            'loop' => '(a+)+',
            'start' => 1,
            'end' => 6,
        ];
        // An assertion before the loop, or a reset of the match start,
        // moves nothing: the loop keeps its place.
        yield 'a nested plus after the start of the attempt' => [
            'pattern' => '/\G(a+)+$/',
            'loop' => '(a+)+',
            'start' => 2,
            'end' => 7,
        ];
        yield 'a nested plus after a reset of the match start' => [
            'pattern' => '/^x\K(a+)+$/',
            'loop' => '(a+)+',
            'start' => 4,
            'end' => 9,
        ];
    }

    #[Test]
    #[DataProvider('provideExponentialPatterns')]
    public function test_a_proven_exponential_verdict_names_the_loop_its_attack_pumps(string $pattern, string $loop, int $start, int $end): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $pattern);
        $this->assertSame($loop, substr($pattern, 1 + $start, $end - $start), 'the row names its own loop');
        $this->assertNamesTheLoop($analysis, $pattern, $loop, $start, $end);

        // The engine: the witness exhausts the backtrack limit, and runs
        // within it, as long again, once the loop is possessive or atomic.
        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $pumps = null;
        for ($n = 1; null === $pumps && \strlen($witness->build($n)) <= self::MAX_INPUT_LENGTH; $n++) {
            if (false === @preg_match($pattern, $witness->build($n))) {
                $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), $pattern);
                $pumps = $n;
            }
        }

        $this->assertNotNull($pumps, \sprintf('%s: no witness up to %d bytes exhausts the backtrack limit', $pattern, self::MAX_INPUT_LENGTH));
        foreach (self::withLoopCommitted($pattern, $start, $end) as $committed) {
            foreach ([$pumps, 2 * $pumps, 50 * $pumps] as $n) {
                $this->assertNotFalse(@preg_match($committed, $witness->build($n)), \sprintf('%s on %d pumps: %s', $committed, $n, preg_last_error_msg()));
            }
        }
    }

    /**
     * A polynomial chain names its first loop, the one whose give-backs the
     * loop after it reads again. The steps are counted without the
     * engine's start-up study and automatic possession, which hide them:
     * from 40 pumps to 80 they grow 3.9 times as written, 2 times once the
     * loop is possessive or atomic.
     */
    #[Test]
    public function test_a_proven_polynomial_verdict_names_the_first_loop_of_its_chain(): void
    {
        $pattern = '/^[!a]*.*b$/';
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $pattern);
        $this->assertNamesTheLoop($analysis, $pattern, '[!a]*', 1, 6);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $growth = static fn (string $regex): float => self::steps($regex, $witness->build(80)) / self::steps($regex, $witness->build(40));
        $this->assertGreaterThan(3.4, $growth($pattern), $pattern);
        foreach (self::withLoopCommitted($pattern, 1, 6) as $committed) {
            $this->assertLessThan(2.3, $growth($committed), $committed);
        }
    }

    /**
     * Where no proof is found, the heuristics still speak: their hotspots,
     * findings and generic advice are kept.
     */
    #[Test]
    public function test_a_verdict_without_a_proof_keeps_what_the_heuristics_found(): void
    {
        $pattern = '/(a+)+\1/';
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertNotSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertNotSame([], $analysis->hotspots, $pattern);
        $this->assertNotSame([], $analysis->findings, $pattern);
        $this->assertGreaterThan(1, \count($analysis->recommendations), $pattern);
    }

    /**
     * The loop is named by the bytes the pattern holds, a raw control
     * included: the console spells it as it spells the pattern, the JSON
     * output escapes it.
     */
    #[Test]
    public function test_a_proven_loop_holding_a_raw_control_is_named_by_its_bytes(): void
    {
        $pattern = "/x(\e|\e)+$/";
        $this->assertSame(1, preg_match('/x(?:\e|\e)+$/', "x\e\e"), 'Oracle: "\e" reads the raw byte.');
        ini_set('pcre.backtrack_limit', '10000');
        $gaveUp = @preg_match($pattern, 'x'.str_repeat("\e", 40).'!');
        $error = preg_last_error();
        ini_set('pcre.backtrack_limit', '1000000');
        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertFalse($gaveUp, 'Oracle: the engine runs out of its backtracking budget on 40 pumps.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame("(\e|\e)+", $analysis->vulnerablePart);
        $this->assertSame([[1, 7, "(\e|\e)+"]], array_map(static fn (Hotspot $hotspot): array => [$hotspot->start, $hotspot->end, $hotspot->pattern], $analysis->hotspots));
        $this->assertStringContainsString('"vulnerable_part":"(\\u001b|\\u001b)+"', (string) json_encode($analysis));
    }

    private function assertNamesTheLoop(RedosAnalysis $analysis, string $pattern, string $loop, int $start, int $end): void
    {
        $this->assertSame($loop, $analysis->vulnerablePart, $pattern);

        $this->assertCount(1, $analysis->hotspots, $pattern);
        $hotspot = $analysis->hotspots[0];
        $this->assertInstanceOf(Hotspot::class, $hotspot);
        $this->assertSame([$start, $end, $loop], [$hotspot->start, $hotspot->end, $hotspot->pattern], $pattern);
        $this->assertSame($analysis->severity, $hotspot->severity, $pattern);
        $this->assertSame($hotspot, $analysis->primaryHotspot(), $pattern);

        $culprit = $analysis->culpritNode;
        $this->assertInstanceOf(QuantifierNode::class, $culprit, $pattern);
        $this->assertSame([$start, $end], [$culprit->getStartPosition(), $culprit->getEndPosition()], $pattern);

        // The heuristics' findings and generic advice are gone: one short
        // recommendation for the shape proven is left.
        $this->assertSame([], $analysis->findings, $pattern);
        $this->assertCount(1, $analysis->recommendations, $pattern);
        $this->assertStringContainsString('(?>...)', $analysis->recommendations[0], $pattern);
        $this->assertNull($analysis->falsePositiveRisk, $pattern);

        $json = $analysis->jsonSerialize();
        $this->assertSame($loop, $json['vulnerable_part'], $pattern);
        $this->assertSame([['start' => $start, 'end' => $end, 'severity' => $analysis->severity->value, 'pattern' => $loop, 'trigger' => null]], json_decode((string) json_encode($json['hotspots']), true), $pattern);
        $this->assertNotSame(RedosSeverity::Safe, $analysis->severity, $pattern);
    }

    /**
     * The pattern with the loop at the offsets made possessive, then atomic.
     *
     * @return list<string>
     */
    private static function withLoopCommitted(string $pattern, int $start, int $end): array
    {
        $at = static fn (int $offset): int => 1 + $offset;

        return [
            substr($pattern, 0, $at($end)).'+'.substr($pattern, $at($end)),
            substr($pattern, 0, $at($start)).'(?>'.substr($pattern, $at($start), $end - $start).')'.substr($pattern, $at($end)),
        ];
    }

    /**
     * The steps the interpreter takes, its start-up study and its automatic
     * possession off: the smallest backtrack limit under which it finishes.
     */
    private static function steps(string $pattern, string $subject): int
    {
        $limit = ini_get('pcre.backtrack_limit');
        $unoptimized = PcreInterpreter::pattern($pattern[0].'(*NO_START_OPT)(*NO_AUTO_POSSESS)'.substr($pattern, 1));

        try {
            $low = 1;
            $high = 1 << 26;
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                ini_set('pcre.backtrack_limit', (string) $middle);
                if (false === @preg_match($unoptimized, $subject)) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }

            return $low;
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }
    }
}
