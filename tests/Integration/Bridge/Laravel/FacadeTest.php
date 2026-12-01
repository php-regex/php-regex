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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use PHPRegex\Laravel\Facades\Regex;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Optimizer\OptimizationResult;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Analysis\LiteralExtractionResult;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\TolerantParseResult;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Toolkit\AnalysisReport;
use PHPRegex\Toolkit\ExplainFormat;
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Transpiler\TranspileResult;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for the Laravel Regex Facade.
 */
final class FacadeTest extends LaravelTestCase
{
    #[Test]
    public function test_parse_returns_regex_node(): void
    {
        $ast = Regex::parse('/^[a-z]+$/');

        $this->assertInstanceOf(RegexNode::class, $ast);
    }

    #[Test]
    public function test_parse_with_tolerant_mode_returns_tolerant_result(): void
    {
        $result = Regex::parseTolerant('/^[a-z]+$/');

        $this->assertInstanceOf(TolerantParseResult::class, $result);
        $this->assertEmpty($result->errors);
    }

    #[Test]
    public function test_parse_tolerant_mode_with_invalid_pattern(): void
    {
        $result = Regex::parseTolerant('/^(unclosed/');

        $this->assertInstanceOf(TolerantParseResult::class, $result);
        $this->assertNotEmpty($result->errors);
    }

    #[Test]
    public function test_validate_returns_validation_result(): void
    {
        $result = Regex::validate('/^[a-z]+$/');

        $this->assertInstanceOf(ValidationResult::class, $result);
        $this->assertTrue($result->isValid);
    }

    #[Test]
    public function test_validate_detects_invalid_patterns(): void
    {
        $result = Regex::validate('/^(unclosed/');

        $this->assertInstanceOf(ValidationResult::class, $result);
        $this->assertFalse($result->isValid);
        $this->assertNotNull($result->error);
    }

    #[Test]
    public function test_analyze_returns_analysis_report(): void
    {
        $report = Regex::analyze('/^[a-z]+$/');

        $this->assertInstanceOf(AnalysisReport::class, $report);
        $this->assertTrue($report->validation->isValid);
    }

    #[Test]
    public function test_redos_returns_redos_analysis(): void
    {
        $analysis = Regex::redos('/^(a+)+$/');

        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
    }

    #[Test]
    public function test_redos_detects_vulnerable_patterns(): void
    {
        $analysis = Regex::redos('/^(a+)+$/');

        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        // Use isSafe() method - vulnerable patterns are NOT safe
        $this->assertFalse($analysis->isSafe());
        // Or check severity is not SAFE or LOW
        $this->assertNotSame(RedosSeverity::Safe, $analysis->severity);
    }

    #[Test]
    public function test_optimize_returns_optimization_result(): void
    {
        $result = Regex::optimize('/[0-9]+/');

        $this->assertInstanceOf(OptimizationResult::class, $result);
    }

    #[Test]
    public function test_optimize_suggests_improvements(): void
    {
        $result = Regex::optimize('/[0-9]+/');

        $this->assertInstanceOf(OptimizationResult::class, $result);
        // [0-9] should be optimized to \d
        $this->assertStringContainsString('\\d', $result->optimized);
    }

    #[Test]
    public function test_optimize_accepts_an_optimizer_options_object(): void
    {
        $result = Regex::optimize('/[0-9]+/', new OptimizerOptions(digits: true, canonicalizeCharClasses: false));

        $this->assertInstanceOf(OptimizationResult::class, $result);
        $this->assertSame('/[0-9]+/', $result->original);
        $this->assertSame('/\\d+/', $result->optimized);
        $this->assertSame(['Wrote [0-9] as \\d.'], $result->changes);
    }

    #[Test]
    public function test_transpile_returns_transpile_result(): void
    {
        $result = Regex::transpile('/^[a-z]+$/', 'javascript');

        $this->assertInstanceOf(TranspileResult::class, $result);
        $this->assertNotEmpty($result->pattern);
    }

    #[Test]
    public function test_explain_returns_string(): void
    {
        $explanation = Regex::explain('/^[a-z]+$/');

        $this->assertIsString($explanation);
        $this->assertNotEmpty($explanation);
    }

    #[Test]
    public function test_explain_html_format(): void
    {
        $explanation = Regex::explain('/^[a-z]+$/', format: 'html');

        $this->assertIsString($explanation);
        $this->assertNotEmpty($explanation);
    }

    #[Test]
    public function test_explain_accepts_the_explain_format_enum(): void
    {
        $explanation = Regex::explain('/^[a-z]+$/', ExplainFormat::Html);

        $this->assertIsString($explanation);
        $this->assertStringContainsString('<div class="regex-explain">', $explanation);
    }

    #[Test]
    public function test_highlight_returns_string(): void
    {
        $highlighted = Regex::highlight('/^[a-z]+$/');

        $this->assertIsString($highlighted);
        $this->assertNotEmpty($highlighted);
    }

    #[Test]
    public function test_highlight_html_format(): void
    {
        $highlighted = Regex::highlight('/^[a-z]+$/', format: 'html');

        $this->assertIsString($highlighted);
        $this->assertStringContainsString('<', $highlighted);
    }

    #[Test]
    public function test_highlight_accepts_the_highlight_format_enum(): void
    {
        $highlighted = Regex::highlight('/^[a-z]+$/', HighlightFormat::Html);

        $this->assertIsString($highlighted);
        $this->assertStringContainsString('<span class="rx"><span class="rx-delimiter">/</span><span class="rx-anchor">^</span>', $highlighted);
    }

    #[Test]
    public function test_literals_returns_literal_extraction_result(): void
    {
        $result = Regex::literals('/^hello world$/');

        $this->assertInstanceOf(LiteralExtractionResult::class, $result);
    }

    #[Test]
    public function test_generate_returns_sample_string(): void
    {
        $sample = Regex::generate('/^[a-z]{3}$/');

        $this->assertIsString($sample);
        $this->assertSame(3, \strlen($sample));
        $this->assertMatchesRegularExpression('/^[a-z]{3}$/', $sample);
    }

    #[Test]
    public function test_parse_pattern_with_separate_components(): void
    {
        $ast = Regex::parsePattern('[a-z]+', 'i', '/');

        $this->assertInstanceOf(RegexNode::class, $ast);
        $this->assertStringContainsString('i', $ast->flags);
    }

    /**
     * Get package providers.
     *
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PHPRegexServiceProvider::class,
        ];
    }

    /**
     * Get package aliases.
     *
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'Regex' => Regex::class,
        ];
    }

    /**
     * Define environment setup.
     *
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        self::configOf($app)->set('php-regex.cache.directory', null);
        self::configOf($app)->set('php-regex.cache.store', null);
        self::configOf($app)->set('php-regex.runtime_pcre_validation', false);
    }
}
