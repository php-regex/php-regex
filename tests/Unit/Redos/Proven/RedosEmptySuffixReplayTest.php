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
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosConfidence;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A witness whose rejecting suffix is the end of the input: "a" x n
 * rejects (no "b" follows), but PCRE gives up at once on a subject without
 * the required "b". The replay must append a character outside the pumped
 * class and the required literal, and publish that witness.
 *
 * Engine (PCRE2 10.49, the interpreter, pcre.backtrack_limit 100000, the
 * default of the confirmed replay): str_repeat('a', 30).'!b' fails with
 * "Backtrack limit exhausted"; str_repeat('a', 30) and str_repeat('a', 64)
 * do not.
 */
final class RedosEmptySuffixReplayTest extends TestCase
{
    private const PATTERN = '/(a{1,20})+(b{1,30})+$/';

    private const MAX_INPUT_LENGTH = 64;

    private string|false $backtrackLimit = false;

    protected function setUp(): void
    {
        $this->backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100000');
    }

    protected function tearDown(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }

    #[Test]
    public function test_confirmed_replay_of_an_empty_suffix_witness_reproduces(): void
    {
        $analysis = (new RedosAnalyzer())->analyze(self::PATTERN, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));

        // The published witness is the one replayed: built and re-run as it stands.
        $witness = $analysis->witness;
        $reproduced = false;
        for ($n = 1; $witness instanceof RedosWitness && !$reproduced && \strlen($witness->build($n)) <= self::MAX_INPUT_LENGTH; $n++) {
            $reproduced = false === @preg_match(PcreInterpreter::pattern(self::PATTERN), $witness->build($n));
        }
        $error = preg_last_error();
        $this->limitsBack();

        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity);
        $this->assertTrue($analysis->replayed);
        $this->assertSame(RedosConfidence::High, $analysis->confidence);
        $this->assertInstanceOf(RedosWitness::class, $witness);
        $this->assertTrue($reproduced, $witness->render().' does not reproduce');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);
    }

    #[Test]
    public function test_engine_fact_the_bare_witness_does_not_reproduce(): void
    {
        $bare = preg_match(PcreInterpreter::pattern(self::PATTERN), str_repeat('a', 30));
        $longest = preg_match(PcreInterpreter::pattern(self::PATTERN), str_repeat('a', self::MAX_INPUT_LENGTH));
        $suffixed = @preg_match(PcreInterpreter::pattern(self::PATTERN), str_repeat('a', 30).'!b');
        $error = preg_last_error();
        $this->limitsBack();

        $this->assertSame(0, $bare);
        $this->assertSame(0, $longest);
        $this->assertFalse($suffixed);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);
    }

    /**
     * The caller's limit, put back before the assertions: an assertion may
     * run a regex of its own, which the replay's limit would stop.
     */
    private function limitsBack(): void
    {
        if (false !== $this->backtrackLimit) {
            ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        }
    }
}
