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

namespace PHPRegex\Tests\Unit\Support;

use PHPRegex\Linter\LintProgress;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\RecordingLintProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The recording progress fails a run that waits on its workers with nothing
 * heard for longer than its budget: a run that goes on reporting is slow,
 * not stuck, however long it takes in all. Forking the process that runs
 * the whole suite takes seconds on some runners, and one extraction on
 * workers forks up to twelve times.
 */
final class RecordingLintProgressTest extends TestCase
{
    use PhpUnitForwardCompat;

    private float $now = 1_000.0;

    /**
     * Each call but tick() and stalled() is a sign the run moves on.
     *
     * @return iterable<string, array{report: \Closure(LintProgress): void}>
     */
    public static function provideReports(): iterable
    {
        yield 'a step started' => ['report' => static fn (LintProgress $progress) => $progress->step(LintProgress::STEP_PATTERNS, 6)];
        yield 'items done' => ['report' => static fn (LintProgress $progress) => $progress->advance(2)];
        yield 'the workers started' => ['report' => static fn (LintProgress $progress) => $progress->workers(4)];
        yield 'a step finished' => ['report' => static fn (LintProgress $progress) => $progress->finish()];
    }

    /**
     * @param \Closure(LintProgress): void $report
     */
    #[Test]
    #[DataProvider('provideReports')]
    public function test_a_run_that_goes_on_reporting_is_not_called_stuck(\Closure $report): void
    {
        $progress = $this->progress(60.0);

        $this->now += 50.0;
        $report($progress);
        $this->now += 50.0;
        $progress->tick();
        $this->now += 9.5;
        $progress->tick();

        $this->assertSame(2, $this->countCalls($progress, 'tick'));
    }

    #[Test]
    public function test_a_run_with_nothing_heard_past_the_budget_is_called_stuck(): void
    {
        $progress = $this->progress(60.0);

        $this->now += 60.0;
        $progress->tick();
        $this->now += 0.25;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The run has waited 60 seconds with nothing reported: it looks stuck.');

        $progress->tick();
    }

    #[Test]
    public function test_the_silence_counts_from_the_last_report(): void
    {
        $progress = $this->progress(60.0);

        $this->now += 30.0;
        $progress->advance();
        $this->now += 61.0;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The run has waited 61 seconds with nothing reported: it looks stuck.');

        $progress->tick();
    }

    /**
     * The pool names the file it is held on, and redraws its clock: neither
     * is the run moving on.
     */
    #[Test]
    public function test_naming_the_stalled_file_is_not_a_report(): void
    {
        $progress = $this->progress(60.0);

        $this->now += 30.0;
        $progress->tick();
        $progress->stalled('src/held.php', 30);
        $this->now += 31.0;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The run has waited 61 seconds with nothing reported: it looks stuck.');

        $progress->tick();
    }

    #[Test]
    public function test_the_failing_tick_is_still_recorded(): void
    {
        $progress = $this->progress(1.0);
        $this->now += 2.0;

        try {
            $progress->tick();
            $this->fail('The tick past the budget did not fail.');
        } catch (\RuntimeException) {
        }

        $this->assertSame([['tick', []]], $progress->calls());
    }

    #[Test]
    public function test_the_default_clock_and_budget_leave_a_quick_run_alone(): void
    {
        $progress = new RecordingLintProgress();

        $progress->step(LintProgress::STEP_FILES, null);
        $progress->tick();
        $progress->finish();

        $this->assertSame([LintProgress::STEP_FILES], $progress->finishedSteps());
    }

    private function progress(float $budget): RecordingLintProgress
    {
        return new RecordingLintProgress($budget, fn (): float => $this->now);
    }

    private function countCalls(RecordingLintProgress $progress, string $method): int
    {
        return \count(array_filter($progress->calls(), static fn (array $call): bool => $method === $call[0]));
    }
}
