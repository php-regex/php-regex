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
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 tries nothing on a subject without the character every match needs
 * last, looked for after the one the match starts with. Where that character
 * ends the match wherever it stands after the loop, the way into the loop
 * has to read it: a doubled quote for a quoted string.
 */
final class RedosWitnessThroughRequiredCharacterTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLoopsThatReadTheCharacterInPairs')]
    public function test_the_way_into_the_loop_reads_the_required_character(string $pattern, string $prefix, string $idle): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Exponential, $analysis->complexity, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $this->assertSame($prefix, $witness->prefix, $message);

        // PHP gives up on the witness at its default limits, and fails at
        // once on the same run after the first character alone.
        $gaveUp = @preg_match(PcreInterpreter::pattern($pattern), $witness->build(40));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$gaveUp, preg_last_error()], 'Oracle: '.$message);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $idle.str_repeat($witness->pump, 40)), 'Oracle: '.$message);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, idle: string}>
     */
    public static function provideLoopsThatReadTheCharacterInPairs(): iterable
    {
        yield 'a quoted string, quotes doubled' => ['pattern' => '/"(?:[^"]|""|\\\\.)*"/s', 'prefix' => '"""', 'idle' => '"'];
        yield 'letters' => ['pattern' => '/a(?:[^b]|bb|c)*b/', 'prefix' => 'abb', 'idle' => 'a'];
        yield 'letters of either case' => ['pattern' => '/a(?:[^b]|bb|c)*b/i', 'prefix' => 'ABB', 'idle' => 'a'];
    }
}
