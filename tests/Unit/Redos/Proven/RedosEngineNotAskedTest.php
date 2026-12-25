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

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where ini_set() is disabled, no run of the engine can be bounded, and none
 * is made: the witness stands as the model reads it, and the analysis says
 * so. PCRE2 still looks for the last code unit a match needs before it tries
 * a shorter text, which the pattern alone tells.
 */
final class RedosEngineNotAskedTest extends TestCase
{
    #[Test]
    #[DataProvider('provideTextsWithoutTheLastCodeUnit')]
    public function test_the_least_repetitions_are_said_where_the_engine_is_not_asked(string $pattern, int $minRepetitions, int $minRepetitionsUnderJit): void
    {
        $asked = (new RedosAnalyzer())->analyze($pattern);
        [$prefix, $pump, $suffix, $least, $abstractions, $leastUnderJit] = self::analyzedWithoutIniSet($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, self::text($prefix, $pump, $suffix, $minRepetitions - 1), 1_000), 'Oracle: the engine stops at once, one repetition short.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, self::text($prefix, $pump, $suffix, $minRepetitions), 1_000), 'Oracle: it is tried from there on.');

        $this->assertSame([$minRepetitions, $minRepetitionsUnderJit], [$least, $leastUnderJit]);
        $this->assertSame([$minRepetitions, $minRepetitionsUnderJit], [$asked->witness?->minRepetitions, $asked->witness?->minRepetitionsUnderJit], 'As where the engine is asked.');
        $this->assertContains('witness not run on the engine', $abstractions);
        $this->assertNotContains('witness not run on the engine', $asked->abstractions);
    }

    /**
     * @return iterable<string, array{pattern: string, minRepetitions: int, minRepetitionsUnderJit: int}>
     */
    public static function provideTextsWithoutTheLastCodeUnit(): iterable
    {
        yield 'an anchored search' => ['pattern' => '/^b+.+\w*c/s', 'minRepetitions' => 5_000, 'minRepetitionsUnderJit' => 500_001];
        yield 'an anchored search after a prefix' => ['pattern' => '/^<[\w-]+[^>]*>/', 'minRepetitions' => 4_999, 'minRepetitionsUnderJit' => 500_000];
        yield 'a search from each start' => ['pattern' => '/<[\w-]+[^>]*>/', 'minRepetitions' => 4_999_999, 'minRepetitionsUnderJit' => 500_000];
        yield 'a letter read in either case' => ['pattern' => '/^b+.+\w*c/is', 'minRepetitions' => 4_998, 'minRepetitionsUnderJit' => 499_999];
    }

    /**
     * A witness that holds that code unit costs from the first repetitions
     * on, and one of a pattern that requires none too.
     */
    #[Test]
    #[DataProvider('provideTextsTriedAtOnce')]
    public function test_a_witness_tried_at_once_needs_no_repetitions(string $pattern): void
    {
        [$prefix, $pump, $suffix, $least, $abstractions, $leastUnderJit] = self::analyzedWithoutIniSet($pattern);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreAttemptSteps::counted($pattern), self::text($prefix, $pump, $suffix, 100), 1_000), 'Oracle: a hundred repetitions cost more than 1,000 steps.');

        $this->assertSame([0, 0], [$least, $leastUnderJit]);
        $this->assertContains('witness not run on the engine', $abstractions);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideTextsTriedAtOnce(): iterable
    {
        yield 'a match that ends anywhere' => ['pattern' => '/^\w*\w*$/'];
        yield 'an exponential loop' => ['pattern' => '/^(?:a|a)*b/'];
    }

    /**
     * No text is run for a linear verdict, and nothing is said of it.
     */
    #[Test]
    public function test_a_linear_verdict_has_no_witness_to_run(): void
    {
        $this->assertSame(0, preg_match('/^a+b/', str_repeat('a', 5_000).'!b'), 'Oracle.');

        $this->assertSame([null, null, null, null, [], null], self::analyzedWithoutIniSet('/^a+b/'));
    }

    private static function text(?string $prefix, ?string $pump, ?string $suffix, int $repetitions): string
    {
        self::assertNotNull($prefix, 'The analysis gives a witness.');
        self::assertNotNull($pump);
        self::assertNotNull($suffix);

        return $prefix.str_repeat($pump, $repetitions).$suffix;
    }

    /**
     * The witness, its least repetitions and the abstractions of the
     * pattern, analysed by a PHP whose ini_set() is disabled.
     *
     * @return array{string|null, string|null, string|null, int|null, list<string>, int|null}
     */
    private static function analyzedWithoutIniSet(string $pattern): array
    {
        $script = 'require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).';'
            .'$analysis = (new \PHPRegex\Redos\RedosAnalyzer())->analyze('.var_export($pattern, true).');'
            .'$witness = $analysis->witness;'
            .'echo json_encode([$witness?->prefix, $witness?->pump, $witness?->suffix, $witness?->minRepetitions, $analysis->abstractions, $witness?->minRepetitionsUnderJit], JSON_THROW_ON_ERROR);';
        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'disable_functions=ini_set', '-r', $script],
            ProcessPipes::descriptors(),
            $pipes,
        );
        self::assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors.$output);

        /** @var array{string|null, string|null, string|null, int|null, list<string>, int|null} $decoded */
        $decoded = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
