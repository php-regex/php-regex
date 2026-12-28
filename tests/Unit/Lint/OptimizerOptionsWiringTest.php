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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Formatter\FormatterRegistry;
use PHPRegex\Linter\LintRequest;
use PHPRegex\Linter\LintService;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\Source\PatternSourceCollection;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\RegexParser;
use PHPRegex\PHPStan\PatternChecker;
use PHPRegex\Symfony\Command\LintCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every lint entry point hands the optimizer the options its configuration
 * names, with one default of its own: a rewrite is checked with the automata
 * unless the configuration turns that off.
 */
final class OptimizerOptionsWiringTest extends TestCase
{
    #[Test]
    public function test_a_lint_request_checks_rewrites_with_the_automata_by_default(): void
    {
        $this->assertEquals(new OptimizerOptions(verifyWithAutomata: true), (new LintRequest([], [], 1))->optimizations);
    }

    #[Test]
    public function test_suggestions_follow_the_options_given(): void
    {
        $analysis = new AnalysisService(RegexParser::create());
        $occurrence = [new PatternOccurrence('/[0-9]/', 'test.php', 1, 'preg_match')];

        $suggestions = $analysis->suggestOptimizations($occurrence, 1);
        $this->assertCount(1, $suggestions);
        $this->assertSame('/\\d/', $suggestions[0]['optimization']->optimized);

        $this->assertSame([], $analysis->suggestOptimizations($occurrence, 1, new OptimizerOptions(digits: false)));
    }

    /**
     * The option reaches the optimizer where a suggestion is made without
     * the factorization a pattern laid out under x never takes.
     */
    #[Test]
    #[DataProvider('provideSimplifiedPatterns')]
    public function test_the_simplifications_are_suggested_unless_told_otherwise(string $pattern, string $expected, OptimizerOptions $with, OptimizerOptions $without): void
    {
        foreach (["ba \t" => 1, "a\n\rb" => 1, 'ab' => 0, "b\t" => 0] as $subject => $found) {
            $this->assertSame($found, preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE));
            $this->assertSame($found, preg_match($expected, $subject, $rewritten, \PREG_OFFSET_CAPTURE));
            $this->assertSame($matches, $rewritten, \sprintf('%s and %s on %s.', $pattern, $expected, json_encode($subject)));
        }

        $analysis = new AnalysisService(RegexParser::create());
        $occurrence = [new PatternOccurrence($pattern, 'test.php', 1, 'preg_match')];

        $suggestions = $analysis->suggestOptimizations($occurrence, 1, $with);
        $this->assertCount(1, $suggestions);
        $this->assertSame($expected, $suggestions[0]['optimization']->optimized);
        $this->assertSame([], $analysis->suggestOptimizations($occurrence, 1, $without));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, with: OptimizerOptions, without: OptimizerOptions}>
     */
    public static function provideSimplifiedPatterns(): iterable
    {
        yield 'on one line' => ['pattern' => '/a[\s\t]+/', 'expected' => '/a\s+/', 'with' => new OptimizerOptions(), 'without' => new OptimizerOptions(simplify: false)];
        yield 'laid out under x, factorized' => ['pattern' => '/a [\s\t]+/x', 'expected' => '/a \s+/x', 'with' => new OptimizerOptions(factorize: true), 'without' => new OptimizerOptions(factorize: true, simplify: false)];
    }

    /**
     * Backslashes no one needs are no finding of their own: a pattern that
     * loses nothing else is not reported, and one that does loses them too.
     */
    #[Test]
    public function test_idle_backslashes_alone_are_not_suggested(): void
    {
        // "/^%-a/" is what the first would be: only its backslashes go.
        foreach ([['/^\%\-a/', '/^%-a/'], ['/^\%\-aa*/', '/^%-a+/']] as [$pattern, $shorter]) {
            foreach (['%-a' => 1, '%-aaab' => 1, '%-' => 0, '%aa' => 0, '-a' => 0, 'a%-a' => 0] as $subject => $found) {
                $this->assertSame($found, preg_match($pattern, $subject, $matches));
                $this->assertSame($found, preg_match($shorter, $subject, $rewritten));
                $this->assertSame($matches, $rewritten, \sprintf('%s and %s on "%s".', $pattern, $shorter, $subject));
            }
        }

        $analysis = new AnalysisService(RegexParser::create());
        $suggest = static fn (string $pattern): array => array_map(
            static fn (array $suggestion): string => $suggestion['optimization']->optimized,
            $analysis->suggestOptimizations([new PatternOccurrence($pattern, 'test.php', 1, 'preg_match')], 1),
        );

        $this->assertSame([], $suggest('/^\%\-a/'));
        $this->assertSame(['/^%-a+/'], $suggest('/^\%\-aa*/'));
    }

    #[Test]
    public function test_symfony_bundle_options_reach_the_optimizer(): void
    {
        $this->assertEquals(
            new OptimizerOptions(possessive: true, minQuantifierCount: 3, verifyWithAutomata: true),
            $this->symfonyOptions(['possessive' => true, 'min_quantifier_count' => 3]),
        );
        $this->assertFalse($this->symfonyOptions(['verify_with_automata' => false])->verifyWithAutomata);
        $this->assertFalse($this->symfonyOptions(['simplify' => false])->simplify);
    }

    #[Test]
    public function test_phpstan_parameters_reach_the_optimizer(): void
    {
        $this->assertEquals(
            new OptimizerOptions(factorize: true, minQuantifierCount: 5, verifyWithAutomata: true),
            $this->phpstanOptions(['factorize' => true, 'minQuantifierCount' => 5]),
        );
        $this->assertFalse($this->phpstanOptions(['verifyWithAutomata' => false])->verifyWithAutomata);
        $this->assertFalse($this->phpstanOptions(['simplify' => false])->simplify);
    }

    /**
     * @param array<string, bool|int> $optimizations
     */
    private function symfonyOptions(array $optimizations): OptimizerOptions
    {
        $analysis = new AnalysisService(RegexParser::create());
        $command = new LintCommand(
            lint: new LintService($analysis, new PatternSourceCollection([])),
            analysis: $analysis,
            formatterRegistry: new FormatterRegistry(),
            defaultOptimizations: $optimizations,
        );

        $options = (new \ReflectionProperty($command, 'defaultOptimizations'))->getValue($command);
        $this->assertInstanceOf(OptimizerOptions::class, $options);

        return $options;
    }

    /**
     * @param array{digits?: bool, ranges?: bool, canonicalizeCharClasses?: bool, possessive?: bool, factorize?: bool, minQuantifierCount?: int, verifyWithAutomata?: bool, simplify?: bool} $options
     */
    private function phpstanOptions(array $options): OptimizerOptions
    {
        $checker = new PatternChecker(['checks' => ['optimizations' => ['enabled' => true, 'options' => $options]]]);

        $resolved = (new \ReflectionProperty($checker, 'optimizationOptions'))->getValue($checker);
        $this->assertInstanceOf(OptimizerOptions::class, $resolved);

        return $resolved;
    }
}
