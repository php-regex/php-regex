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
use PHPRegex\Cli\Command\DebugCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "safe (proven)" is the verdict of one match attempt. Where the search
 * that retries the attempt is quadratic, which "regex lint" warns about and
 * the JSON document carries, or was not read, the status of "regex analyze"
 * and "regex debug" says so: a reader may stop at it.
 */
final class AnalyzeSearchCostTest extends TestCase
{
    /**
     * One attempt linear, the search quadratic without the JIT: 6, 24 and
     * 89 ms on 1,000, 2,000 and 4,000 spaces and a "!" (PCRE2 10.50).
     */
    private const QUADRATIC_SEARCH = '/\s+$/';

    /**
     * preg_match() stops at the first empty match; the functions that look
     * for every match read the run again at each position: 0.01 ms, then
     * 4, 11 and 33 ms on 2,000, 4,000 and 8,000 "a" (PCRE2 10.50).
     */
    private const QUADRATIC_EVERY_MATCH = '/(?:a+\d)?/';

    #[Test]
    #[DataProvider('provideStatuses')]
    public function test_the_status_says_what_the_search_costs(string $command, string $pattern, string $status, string $severity): void
    {
        $buffer = $this->runCommand($command, [$pattern]);

        $this->assertSame([$status], self::rows($buffer, 'Status'), $buffer);
        $this->assertSame([$severity], self::rows($buffer, 'Severity'), $buffer);
    }

    /**
     * @return iterable<string, array{command: string, pattern: string, status: string, severity: string}>
     */
    public static function provideStatuses(): iterable
    {
        foreach (['analyze', 'debug'] as $command) {
            yield $command.', quadratic search' => ['command' => $command, 'pattern' => self::QUADRATIC_SEARCH, 'status' => 'safe (proven) for one attempt, quadratic search', 'severity' => 'SAFE (score 0) for one attempt, MEDIUM for the search'];
            yield $command.', quadratic search of every match' => ['command' => $command, 'pattern' => self::QUADRATIC_EVERY_MATCH, 'status' => 'safe (proven) for one attempt, quadratic search of every match', 'severity' => 'SAFE (score 0) for one attempt, MEDIUM for the search of every match'];
            // The lookahead reads the run again at each start; the model does not read it exactly.
            yield $command.', search not read' => ['command' => $command, 'pattern' => '/(?! +)[^x]/', 'status' => 'safe (proven) for one attempt, search not read', 'severity' => 'SAFE (score 0) for one attempt'];
            yield $command.', search of every match not read' => ['command' => $command, 'pattern' => '/(?<!a)a+|(?:a+\d)?/', 'status' => 'safe (proven) for one attempt, search of every match not read', 'severity' => 'SAFE (score 0) for one attempt'];
            yield $command.', anchored' => ['command' => $command, 'pattern' => '/^\s+$/', 'status' => 'safe (proven)', 'severity' => 'SAFE (score 0)'];
            yield $command.', a search with no cost found' => ['command' => $command, 'pattern' => '/a+/', 'status' => 'safe (proven)', 'severity' => 'SAFE (score 0)'];
        }
    }

    /**
     * The cost is told in the words of the lint report, the attack included.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideCosts')]
    public function test_the_cost_of_the_search_is_told_in_the_words_of_lint(string $command, string $pattern, array $arguments, RedosOptions $options): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern, $options);
        if (null !== $analysis->searchCost) {
            $expected = [RedosVerdict::searchMessage($analysis->searchCost), ...RedosVerdict::searchEvidence($analysis->searchCost, $analysis->pcreVersion)];
        } else {
            $this->assertInstanceOf(RedosSearchCost::class, $analysis->everyMatchSearchCost);
            $expected = [RedosVerdict::everyMatchMessage('preg_match_all', $analysis->everyMatchSearchCost), ...RedosVerdict::everyMatchEvidence($analysis->everyMatchSearchCost, $analysis->pcreVersion)];
        }

        $buffer = $this->runCommand($command, [$pattern, ...$arguments]);

        $this->assertStringContainsString('  '.implode("\n  ", $expected)."\n", $buffer);
    }

    /**
     * @return iterable<string, array{command: string, pattern: string, arguments: list<string>, options: RedosOptions}>
     */
    public static function provideCosts(): iterable
    {
        $confirmed = new RedosOptions(RedosMode::Confirmed, RedosSeverity::Medium);
        foreach (['analyze', 'debug'] as $command) {
            foreach (['search' => self::QUADRATIC_SEARCH, 'search of every match' => self::QUADRATIC_EVERY_MATCH] as $name => $pattern) {
                yield $command.', '.$name => ['command' => $command, 'pattern' => $pattern, 'arguments' => [], 'options' => new RedosOptions()];
                yield $command.', '.$name.', replayed' => ['command' => $command, 'pattern' => $pattern, 'arguments' => ['--redos-mode=confirmed', '--redos-threshold=medium'], 'options' => $confirmed];
            }
        }
    }

    /**
     * The search cost is a warning, as in lint: the exit code stays 0.
     */
    #[Test]
    public function test_a_quadratic_search_does_not_fail_the_run(): void
    {
        $exitCode = -1;
        $this->runCommand('analyze', [self::QUADRATIC_SEARCH, '--redos-mode=confirmed', '--redos-threshold=medium'], $exitCode);

        $this->assertSame(0, $exitCode);
    }

    /**
     * The values of the rows of a report that have this label.
     *
     * @return list<string>
     */
    private static function rows(string $buffer, string $label): array
    {
        self::assertNotFalse(preg_match_all('/^ *'.$label.' *: +(.+)$/m', $buffer, $rows));

        return $rows[1];
    }

    /**
     * @param list<string> $arguments
     */
    private function runCommand(string $command, array $arguments, int &$exitCode = 0): string
    {
        $handler = 'debug' === $command ? new DebugCommand() : new AnalyzeCommand();
        $input = new Input($command, $arguments, new GlobalOptions(false, false, false, false, null, null), []);

        $level = ob_get_level();
        ob_start();

        try {
            $exitCode = $handler->run($input, OutputFactory::create());
        } finally {
            $buffer = (string) ob_get_clean();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return $buffer;
    }
}
