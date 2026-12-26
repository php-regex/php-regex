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
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where ini_set() is disabled, no run of the engine can be bounded, and none
 * is made: the witness stands as the model reads it, and the analysis says
 * so. The least repetitions it costs from are what PHP answers on them: no
 * number is told then, but the first ones where the pattern alone tells that
 * PCRE2 tries them.
 */
final class RedosEngineNotAskedTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideTextsWithoutTheLastCodeUnit')]
    public function test_no_least_repetitions_are_said_where_the_engine_is_not_asked(string $pattern, int $minRepetitions, ?int $minRepetitionsUnderJit): void
    {
        $asked = (new RedosAnalyzer())->analyze($pattern);
        [$prefix, $pump, $suffix, $least, $abstractions, $leastUnderJit, $sentence] = self::analyzedWithoutIniSet($pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        $this->assertSame(0, PcreAttemptSteps::searchUnderLimit($counted, self::text($prefix, $pump, $suffix, $minRepetitions - 1), 1_000), 'Oracle: the engine stops at once, one repetition short.');
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, self::text($prefix, $pump, $suffix, $minRepetitions), 1_000), 'Oracle: it is tried from there on.');
        if (self::runsTheJit()) {
            // From its own number on, or on none of the lengths around the
            // one it looks for the last code unit on.
            $counts = null === $minRepetitionsUnderJit ? [] : [$minRepetitionsUnderJit - 1 => 0, $minRepetitionsUnderJit => false];
            foreach ($counts as $repetitions => $answer) {
                $this->assertSame($answer, PcreAttemptSteps::searchUnderLimit($pattern, self::text($prefix, $pump, $suffix, $repetitions), 300), 'Oracle: the JIT on '.$repetitions.' repetitions.');
            }
            foreach ([] === $counts ? [$minRepetitions, intdiv(500_000, \strlen((string) $pump)), intdiv(500_000, \strlen((string) $pump)) + 1] : [] as $repetitions) {
                $this->assertNotSame(1, @preg_match($pattern, self::text($prefix, $pump, $suffix, $repetitions)));
                $this->assertNotSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error(), 'Oracle: the JIT gives up on no '.$repetitions.' repetitions.');
            }
        }

        $this->assertSame([null, null], [$least, $leastUnderJit]);
        $this->assertStringEndsWith(' x n'.('' === (string) $suffix ? '' : \sprintf(' . "%s"', $suffix)).', n not known: PHP was not asked', (string) $sentence);
        $isAsked = self::runsTheJit() || str_contains($pattern, '(*NO_JIT)');
        $this->assertSame([$minRepetitions, $isAsked ? $minRepetitionsUnderJit : null], [$asked->witness?->minRepetitions, $asked->witness?->minRepetitionsUnderJit], 'They are where it is.');
        $this->assertContains('witness not run on the engine', $abstractions);
        $this->assertNotContains('witness not run on the engine', $asked->abstractions);
    }

    /**
     * @return iterable<string, array{pattern: string, minRepetitions: int, minRepetitionsUnderJit: int|null}>
     */
    public static function provideTextsWithoutTheLastCodeUnit(): iterable
    {
        yield 'an anchored search' => ['pattern' => '/^b+.+\w*c/s', 'minRepetitions' => 5_000, 'minRepetitionsUnderJit' => 500_001];
        yield 'an anchored search after a prefix' => ['pattern' => '/^<[\w-]+[^>]*>/', 'minRepetitions' => 4_999, 'minRepetitionsUnderJit' => 500_000];
        yield 'a search from each start' => ['pattern' => '/<[\w-]+[^>]*>/', 'minRepetitions' => 4_999_999, 'minRepetitionsUnderJit' => 500_000];
        yield 'a loop the JIT has no room for' => ['pattern' => '/^(?:a|[^b])+b/', 'minRepetitions' => 2_500, 'minRepetitionsUnderJit' => null];
        yield 'a pattern that turns the JIT off' => ['pattern' => '/(*NO_JIT)<[\w-]+[^>]*>/', 'minRepetitions' => 4_999_999, 'minRepetitionsUnderJit' => 4_999_999];
        yield 'the length of the shortest match' => ['pattern' => '/^(\s+)+;(?:x{50}){10}/', 'minRepetitions' => 500, 'minRepetitionsUnderJit' => 500];
        yield 'the length of the shortest match, a reference in it' => ['pattern' => '/^(\s+)+;('.str_repeat('x', 60).')\2/', 'minRepetitions' => 120, 'minRepetitionsUnderJit' => 120];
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
        [$prefix, $pump, $suffix, $least, $abstractions, $leastUnderJit, $sentence] = self::analyzedWithoutIniSet($pattern);
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreAttemptSteps::counted($pattern), self::text($prefix, $pump, $suffix, 100), 1_000), 'Oracle: a hundred repetitions cost more than 1,000 steps.');

        $this->assertSame([0, null], [$least, $leastUnderJit], 'The JIT is not asked.');
        $this->assertStringNotContainsString('known', (string) $sentence, 'The first repetitions cost: nothing is left to say.');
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

        $this->assertSame([null, null, null, null, [], null, null], self::analyzedWithoutIniSet('/^a+b/'));
    }

    private static function text(?string $prefix, ?string $pump, ?string $suffix, int $repetitions): string
    {
        self::assertNotNull($prefix, 'The analysis gives a witness.');
        self::assertNotNull($pump);
        self::assertNotNull($suffix);

        return $prefix.str_repeat($pump, $repetitions).$suffix;
    }

    /**
     * The witness, its least repetitions, the abstractions of the pattern
     * and the witness as it reads, analysed by a PHP whose ini_set() is
     * disabled.
     *
     * @return array{string|null, string|null, string|null, int|null, list<string>, int|null, string|null}
     */
    private static function analyzedWithoutIniSet(string $pattern): array
    {
        $script = 'require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).';'
            .'$analysis = (new \PHPRegex\Redos\RedosAnalyzer())->analyze('.var_export($pattern, true).');'
            .'$witness = $analysis->witness;'
            .'echo json_encode([$witness?->prefix, $witness?->pump, $witness?->suffix, $witness?->minRepetitions, $analysis->abstractions, $witness?->minRepetitionsUnderJit, $witness?->render()], JSON_THROW_ON_ERROR);';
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

        /** @var array{string|null, string|null, string|null, int|null, list<string>, int|null, string|null} $decoded */
        $decoded = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
