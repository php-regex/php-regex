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
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "\R" reads "\r\n" as one, and never its "\r" alone: a loop over it reads
 * a text in one way, where one over "\r\n", "\r" and "\n" reads each "\r\n"
 * in two.
 */
final class RedosNewlineSequenceTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLinearPatterns')]
    public function test_a_newline_sequence_is_read_one_way(string $pattern, string $run): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, str_repeat($run, 100).'!');
        $long = PcreAttemptSteps::steps($counted, str_repeat($run, 200).'!');
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame('safe (proven)', $analysis->headline(), $pattern);
        $this->assertSame([], $analysis->abstractions);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideLinearPatterns(): iterable
    {
        yield 'a loop' => ['pattern' => '/^(?:\R)+$/D', 'run' => "\r\n"];
        yield 'a loop, under u' => ['pattern' => '/^\R{2,}$/Du', 'run' => "\r\n"];
        yield 'a bounded repeat' => ['pattern' => '/^(?:\R{1,3}[a-z])+$/D', 'run' => "\r\n\r\na"];
        yield 'a loop of lines' => ['pattern' => '/^(?:[a-z]+\R)+$/D', 'run' => "ab\r\n"];
        yield 'a loop beside a form feed, which \R does not read here' => ['pattern' => '/(*BSR_ANYCRLF)^(?:\R|\f)+$/D', 'run' => "\f"];
        yield 'a loop beside a line separator, a character of three bytes without u' => ['pattern' => '/^(?:\R|\xE2\x80\xA8)+$/D', 'run' => "\u{2028}"];
        yield 'a run that gives one back' => ['pattern' => '/^\s*\R[a-z]$/D', 'run' => "\n"];
    }

    #[Test]
    #[DataProvider('provideExponentialPatterns')]
    public function test_a_loop_over_a_newline_sequence_and_what_it_reads_is_exponential(string $pattern, string $run): void
    {
        $counted = PcreInterpreter::pattern($pattern);
        $this->assertGreaterThan(8 * PcreAttemptSteps::steps($counted, str_repeat($run, 8).'!'), PcreAttemptSteps::steps($counted, str_repeat($run, 12).'!'), 'Oracle: '.$pattern.' doubles its steps with each newline.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame('Exponential backtracking (proven)', $analysis->headline(), $pattern);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertGreaterThan(
            8 * PcreAttemptSteps::steps($counted, $analysis->witness->build(3)),
            PcreAttemptSteps::steps($counted, $analysis->witness->build(6)),
            'Oracle: so it does on '.$analysis->witness->render(),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideExponentialPatterns(): iterable
    {
        yield 'a line feed' => ['pattern' => '/^(?:\R|\n)+$/D', 'run' => "\n"];
        yield 'both characters at once' => ['pattern' => '/^(?:\R|\r\n)+$/D', 'run' => "\r\n"];
        yield 'one after the other' => ['pattern' => '/^(?:\R|\r|\n)+$/D', 'run' => "\r\n"];
        yield 'a form feed' => ['pattern' => '/^(?:\R|\f)+$/D', 'run' => "\f"];
        yield 'a form feed, by the last option' => ['pattern' => '/(*BSR_ANYCRLF)(*BSR_UNICODE)^(?:\R|\f)+$/D', 'run' => "\f"];
        yield 'a line separator, under u' => ['pattern' => '/^(?:\R|\x{2028})+$/Du', 'run' => "\u{2028}"];
    }

    #[Test]
    public function test_two_runs_of_newline_sequences_are_quadratic(): void
    {
        $pattern = '/^#\s*\R+title$/';
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, '#'.str_repeat("\n", 40).'!title');
        $long = PcreAttemptSteps::steps($counted, '#'.str_repeat("\n", 80).'!title');
        $this->assertGreaterThan(3.4, $long / $short, \sprintf('Oracle: %d -> %d steps.', $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity);
        $this->assertSame(2, $analysis->degree);
    }
}
