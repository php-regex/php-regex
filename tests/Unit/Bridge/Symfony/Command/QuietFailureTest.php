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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Command;

use PHPRegex\Symfony\Command\CompareCommand;
use PHPRegex\Symfony\Command\ExplainCommand;
use PHPRegex\Symfony\Command\TranspileCommand;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Under -q a command that fails says why on the error output, in one
 * "Error: " line, as the regex binary does: the report that shows the
 * failure is silenced, the error is not.
 */
final class QuietFailureTest extends TestCase
{
    private const REFUSED = '/(?<=a+)b/';

    /**
     * @param array<string, string> $arguments
     */
    #[Test]
    #[DataProvider('provideFailingRuns')]
    public function test_a_quiet_run_that_fails_says_why_on_the_error_output(Command $command, array $arguments, string $error): void
    {
        // Oracle: PCRE refuses the unbounded lookbehind and compiles the
        // other patterns.
        foreach (array_intersect_key($arguments, ['pattern' => true, 'pattern1' => true, 'pattern2' => true]) as $pattern) {
            if (self::REFUSED === $pattern) {
                $this->assertFalse(EngineProbe::compiles($pattern), $pattern);
            } else {
                $this->assertTrue(EngineProbe::compiles($pattern), $pattern);
            }
        }

        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute($arguments, ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_QUIET, 'decorated' => false]));
        $this->assertSame('', $tester->getDisplay());
        $this->assertSame('Error: '.$error."\n", $tester->getErrorOutput());

        // Not quiet, the report shows it, and the error output stays free of it.
        $tester->execute($arguments, ['capture_stderr_separately' => true, 'decorated' => false]);
        $this->assertStringContainsString('FAIL ', $tester->getDisplay());
        $this->assertStringNotContainsString('Error: ', $tester->getErrorOutput());
    }

    /**
     * @return iterable<string, array{command: Command, arguments: array<string, string>, error: string}>
     */
    public static function provideFailingRuns(): iterable
    {
        $unbounded = 'Lookbehind is unbounded. PCRE requires a bounded maximum length.';

        yield 'explain' => ['command' => new ExplainCommand(), 'arguments' => ['pattern' => self::REFUSED], 'error' => $unbounded];
        yield 'transpile' => ['command' => new TranspileCommand(), 'arguments' => ['pattern' => self::REFUSED], 'error' => $unbounded];
        yield 'transpile, a construct the dialect lacks' => ['command' => new TranspileCommand(), 'arguments' => ['pattern' => '/a\Kb/', '--dialect' => 'python'], 'error' => 'Transpile failed: \K is not supported in Python re. Capture what follows it and read the group, as "a(b)" for "a\Kb".'];
        yield 'compare' => ['command' => new CompareCommand(), 'arguments' => ['pattern1' => self::REFUSED, 'pattern2' => '/b/'], 'error' => 'Pattern 1: '.$unbounded];
        yield 'compare, the answer no' => ['command' => new CompareCommand(), 'arguments' => ['pattern1' => '/a/', 'pattern2' => '/b/', '--method' => 'subset'], 'error' => 'Pattern 1 allows strings that Pattern 2 forbids.'];
    }
}
