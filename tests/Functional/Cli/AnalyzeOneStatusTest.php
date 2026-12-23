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

use PHPRegex\Cli\Command\AbstractCommand;
use PHPRegex\Cli\Command\AnalyzeCommand;
use PHPRegex\Cli\Command\DebugCommand;
use PHPRegex\Cli\Command\RedosCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Output;
use PHPRegex\Redos\Confirmation;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosConfidence;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The report of "regex analyze", and that of "regex debug", hold one
 * "Status" row, the verdict: a pattern PHP accepts is "Valid : yes", never
 * a status a reader could stop at, and the replay is "Confirmed : …". The
 * rows under the status say the same as it does: the confidence says what
 * it rests on beside its level, and a pattern nobody analysed has neither
 * severity nor confidence.
 */
final class AnalyzeOneStatusTest extends TestCase
{
    /**
     * @param non-empty-list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideReports')]
    public function test_the_report_holds_one_status(string $command, array $arguments, string $status): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: PCRE refuses the pattern of the
        // rows the analysis stops on, and compiles the others.
        $this->assertSame('not analyzed (analysis error)' !== $status, EngineProbe::compiles($arguments[0]));

        $buffer = $this->runCommand($command, $arguments);

        $this->assertSame([$status], self::rows($buffer, 'Status'), $buffer);
    }

    /**
     * @return iterable<string, array{command: string, arguments: non-empty-list<string>, status: string}>
     */
    public static function provideReports(): iterable
    {
        foreach (['analyze', 'debug'] as $command) {
            // a…a! fails at n=19 (PCRE2 10.50, JIT on and off).
            yield $command.', proven exponential' => ['command' => $command, 'arguments' => ['/^(a+)+$/'], 'status' => 'Exponential backtracking (proven)'];
            yield $command.', proven exponential, replayed' => ['command' => $command, 'arguments' => ['/^(a+)+$/', '--redos-mode=confirmed'], 'status' => 'Exponential backtracking (proven)'];
            yield $command.', proven polynomial' => ['command' => $command, 'arguments' => ['/^a*a*a*$/'], 'status' => 'Polynomial backtracking, degree 3 (proven)'];
            yield $command.', heuristic' => ['command' => $command, 'arguments' => ['/^(\w+)\1+$/'], 'status' => 'Potential backtracking (heuristic)'];
            yield $command.', heuristic, run on PCRE' => ['command' => $command, 'arguments' => ['/^(\w+)\1+$/', '--redos-mode=confirmed', '--redos-threshold=low'], 'status' => 'Potential backtracking (heuristic)'];
            yield $command.', safe' => ['command' => $command, 'arguments' => ['/^a+$/'], 'status' => 'safe (proven)'];
            // The linter reports the character the class holds twice; the analysis has nothing to say.
            yield $command.', a lint finding and no ReDoS' => ['command' => $command, 'arguments' => ['/^[aa]b$/'], 'status' => 'safe (proven)'];
            // preg_match(): "length of lookbehind assertion is not limited".
            yield $command.', invalid' => ['command' => $command, 'arguments' => ['/(?<=a+)b/'], 'status' => 'not analyzed (analysis error)'];
            yield $command.', analysis off' => ['command' => $command, 'arguments' => ['/^(a+)+$/', '--redos-mode=off'], 'status' => 'ReDoS analysis disabled'];
        }
    }

    #[Test]
    #[DataProvider('provideValidity')]
    public function test_analyze_says_whether_the_pattern_is_valid_in_a_row_of_its_own(string $pattern, bool $valid): void
    {
        $this->assertSame($valid, false !== @preg_match($pattern, ''));

        $buffer = $this->runCommand('analyze', [$pattern]);

        $this->assertSame([$valid ? 'yes' : 'no'], self::rows($buffer, 'Valid'), $buffer);
    }

    /**
     * @return iterable<string, array{pattern: string, valid: bool}>
     */
    public static function provideValidity(): iterable
    {
        yield 'a valid pattern at risk' => ['pattern' => '/^(a+)+$/', 'valid' => true];
        yield 'a pattern PCRE refuses' => ['pattern' => '/(?<=a+)b/', 'valid' => false];
    }

    #[Test]
    #[DataProvider('provideValidity')]
    public function test_the_validity_is_green_or_red(string $pattern, bool $valid): void
    {
        $buffer = $this->runCommand('analyze', [$pattern], true);

        $this->assertStringContainsString('  Valid: '.($valid ? Output::GREEN.'yes' : Output::RED.'no').Output::RESET."\n", $buffer);
    }

    /**
     * The validation says why PHP refuses the pattern: the analysis, which
     * stops on the same error, does not say it again.
     */
    #[Test]
    public function test_analyze_says_once_why_a_pattern_is_invalid(): void
    {
        $this->assertFalse(EngineProbe::compiles('/(?<=a+)b/'));

        $buffer = $this->runCommand('analyze', ['/(?<=a+)b/']);

        $this->assertSame(1, substr_count($buffer, 'Lookbehind is unbounded.'), $buffer);
    }

    /**
     * Nothing was analysed: "SAFE" would be a verdict nobody gave, and a
     * level of confidence is that of a verdict. An analysis that failed has
     * an unknown severity.
     *
     * @param non-empty-list<string> $arguments
     * @param list<string>           $severity
     */
    #[Test]
    #[DataProvider('provideReportsWithoutAVerdict')]
    public function test_a_pattern_not_analyzed_is_neither_safe_nor_given_a_confidence(string $command, array $arguments, array $severity): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: PCRE refuses the pattern whose
        // severity is unknown, and compiles the others.
        $this->assertSame([] === $severity, EngineProbe::compiles($arguments[0]));

        $buffer = $this->runCommand($command, $arguments);

        $this->assertSame($severity, self::rows($buffer, 'Severity'), $buffer);
        $this->assertSame([], self::rows($buffer, 'Confidence'), $buffer);
        $this->assertCount(1, self::rows($buffer, 'Mode'), $buffer);
    }

    /**
     * @return iterable<string, array{command: string, arguments: non-empty-list<string>, severity: list<string>}>
     */
    public static function provideReportsWithoutAVerdict(): iterable
    {
        // 200 alternatives of 20 states, over the 2,000-state budget; the heuristics find nothing.
        $overBudget = '/^(?:'.implode('|', array_map(static fn (int $i): string => \sprintf('k%03d\d{16}', $i), range(0, 199))).')$/';
        foreach (['analyze', 'debug'] as $command) {
            yield $command.', analysis off' => ['command' => $command, 'arguments' => ['/^(a+)+$/', '--redos-mode=off'], 'severity' => []];
            yield $command.', over the budget' => ['command' => $command, 'arguments' => [$overBudget], 'severity' => []];
            yield $command.', invalid' => ['command' => $command, 'arguments' => ['/(?<=a+)b/'], 'severity' => ['UNKNOWN (score 5)']];
        }
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideConfidences')]
    public function test_the_confidence_says_what_it_rests_on(string $command, array $arguments, string $confidence): void
    {
        $buffer = $this->runCommand($command, $arguments);

        $this->assertSame([$confidence], self::rows($buffer, 'Confidence'), $buffer);
    }

    /**
     * @return iterable<string, array{command: string, arguments: list<string>, confidence: string}>
     */
    public static function provideConfidences(): iterable
    {
        foreach (['analyze', 'debug'] as $command) {
            yield $command.', proven, not replayed' => ['command' => $command, 'arguments' => ['/^(a+)+$/'], 'confidence' => 'MEDIUM, the attack is proven but not replayed on PCRE (--redos-mode=confirmed replays it)'];
            yield $command.', proven, replayed' => ['command' => $command, 'arguments' => ['/^(a+)+$/', '--redos-mode=confirmed'], 'confidence' => 'HIGH, the attack is proven and PCRE reproduced it'];
            // The quotes of a SQL string never let the run fail as the witness says it should.
            yield $command.', proven, not reproduced' => ['command' => $command, 'arguments' => ["/'(?:\\\\.|''|[^'])*'/s", '--redos-mode=confirmed'], 'confidence' => 'MEDIUM, the attack is proven but PCRE did not reproduce it'];
            // A polynomial verdict is never replayed: neither mode offers to.
            yield $command.', proven polynomial' => ['command' => $command, 'arguments' => ['/^a*a*a*$/'], 'confidence' => 'MEDIUM, the attack is proven but a polynomial one is never replayed on PCRE'];
            yield $command.', proven polynomial, confirmed mode' => ['command' => $command, 'arguments' => ['/^a*a*a*$/', '--redos-mode=confirmed'], 'confidence' => 'MEDIUM, the attack is proven but a polynomial one is never replayed on PCRE'];
            yield $command.', proven safe' => ['command' => $command, 'arguments' => ['/^a+$/'], 'confidence' => 'HIGH, proven for one match attempt'];
            yield $command.', heuristic' => ['command' => $command, 'arguments' => ['/^(\w+)\1+$/'], 'confidence' => 'LOW, judged by the shape of the pattern, not proven'];
            yield $command.', heuristic, not reproduced' => ['command' => $command, 'arguments' => ['/^(\w+)\1+$/', '--redos-mode=confirmed', '--redos-threshold=low'], 'confidence' => 'LOW, judged by the shape of the pattern, not confirmed on PCRE'];
            // a…a! fails at n=19 (PCRE2 10.50, JIT on and off).
            yield $command.', heuristic, confirmed' => ['command' => $command, 'arguments' => ['/^(a+)+\1$/', '--redos-mode=confirmed'], 'confidence' => 'HIGH, judged by the shape of the pattern, confirmed on PCRE'];
        }
    }

    /**
     * What no run of the command reaches here is built by hand: an engine
     * whose limits cannot be set replays nothing (ini_set() disabled, a
     * limit fixed by php_admin_value).
     */
    #[Test]
    #[DataProvider('provideAnalysesBuiltByHand')]
    public function test_the_confidence_of_an_analysis_built_by_hand(RedosAnalysis $analysis, string $confidence): void
    {
        $this->assertSame($confidence, self::confidence($analysis));
    }

    /**
     * @return iterable<string, array{analysis: RedosAnalysis, confidence: string}>
     */
    public static function provideAnalysesBuiltByHand(): iterable
    {
        $skipped = self::skippedConfirmation();

        yield 'proven, replay skipped' => [
            'analysis' => new RedosAnalysis(RedosSeverity::Critical, 10, confidence: RedosConfidence::Medium, mode: RedosMode::Confirmed, confirmation: $skipped, complexity: RedosComplexity::Exponential, proof: RedosProof::Proven),
            'confidence' => 'MEDIUM, the attack is proven but could not be replayed on PCRE',
        ];
        yield 'heuristic, run skipped' => [
            'analysis' => new RedosAnalysis(RedosSeverity::High, 8, confidence: RedosConfidence::Medium, mode: RedosMode::Confirmed, confirmation: $skipped),
            'confidence' => 'MEDIUM, judged by the shape of the pattern, not proven',
        ];
        // The headline of a proof without a class is the heuristics' too.
        yield 'a proof without a class' => [
            'analysis' => new RedosAnalysis(RedosSeverity::High, 8, confidence: RedosConfidence::Medium, proof: RedosProof::Proven),
            'confidence' => 'MEDIUM, judged by the shape of the pattern, not proven',
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideConfirmations')]
    public function test_the_confirmation_says_confirmed_or_not(string $command, array $arguments, string $confirmed): void
    {
        $buffer = $this->runCommand($command, $arguments);

        $this->assertSame([$confirmed], self::rows($buffer, 'Confirmed'), $buffer);
    }

    /**
     * @return iterable<string, array{command: string, arguments: list<string>, confirmed: string}>
     */
    public static function provideConfirmations(): iterable
    {
        foreach (['analyze', 'debug'] as $command) {
            yield $command.', reproduced' => ['command' => $command, 'arguments' => ['/^(a+)+$/', '--redos-mode=confirmed'], 'confirmed' => 'yes'];
            yield $command.', not reproduced' => ['command' => $command, 'arguments' => ["/'(?:\\\\.|''|[^'])*'/s", '--redos-mode=confirmed'], 'confirmed' => 'no'];
        }
    }

    /**
     * A run the engine cannot make is neither a yes nor a no: a proven
     * attack still stands, and fails the command.
     */
    #[Test]
    public function test_a_confirmation_that_ran_nothing_says_so(): void
    {
        $output = OutputFactory::create();
        $method = new \ReflectionMethod(AnalyzeCommand::class, 'renderConfirmation');

        ob_start();
        $method->invoke(new AnalyzeCommand(), $output, self::skippedConfirmation());
        $buffer = (string) ob_get_clean();

        $this->assertSame(['not run'], self::rows($buffer, 'Confirmed'), $buffer);
        $this->assertSame([Confirmation::LIMITS_UNAVAILABLE], self::rows($buffer, 'Evidence'), $buffer);
    }

    /**
     * The benchmark judges nothing: a pattern run alone is not named
     * "Vulnerable", which "regex analyze" may call safe. Beside a --safe
     * one, the names tell the two apart.
     */
    #[Test]
    public function test_redos_calls_a_pattern_run_alone_a_pattern(): void
    {
        $buffer = $this->runCommand('redos', ['/^a+$/']);

        $this->assertSame(['/^a+$/'], self::rows($buffer, 'Pattern'), $buffer);
        $this->assertStringNotContainsString('Vulnerable', $buffer);

        $compared = $this->runCommand('redos', ['/^(a+)+$/', '--safe', '/^a+$/']);

        $this->assertSame(['/^(a+)+$/'], self::rows($compared, 'Vulnerable'), $compared);
        $this->assertSame(['/^a+$/'], self::rows($compared, 'Safe'), $compared);
    }

    /**
     * The confirmation of an engine whose limits cannot be set.
     */
    private static function skippedConfirmation(): Confirmation
    {
        return new Confirmation(false, [], '1', 100000, 10000, 0, 0.0, evidence: Confirmation::LIMITS_UNAVAILABLE);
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

    private static function confidence(RedosAnalysis $analysis): string
    {
        $command = new class extends AbstractCommand {
            public function getName(): string
            {
                return 'confidence';
            }

            public function getAliases(): array
            {
                return [];
            }

            public function getDescription(): string
            {
                return '';
            }

            public function run(Input $input, Output $output): int
            {
                return 0;
            }

            public function confidence(RedosAnalysis $analysis): string
            {
                return $this->redosConfidence($analysis);
            }
        };

        return $command->confidence($analysis);
    }

    /**
     * @param list<string> $arguments
     */
    private function runCommand(string $command, array $arguments, bool $ansi = false): string
    {
        $handler = match ($command) {
            'debug' => new DebugCommand(),
            'redos' => new RedosCommand(),
            default => new AnalyzeCommand(),
        };
        $input = new Input($command, $arguments, new GlobalOptions(false, false, false, false, null, null), []);

        $level = ob_get_level();
        ob_start();

        try {
            $handler->run($input, OutputFactory::create($ansi));
        } finally {
            $buffer = (string) ob_get_clean();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return $buffer;
    }
}
