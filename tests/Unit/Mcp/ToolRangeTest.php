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

namespace PHPRegex\Tests\Unit\Mcp;

use Opis\JsonSchema\Validator;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Mcp\ToolCatalog;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\RangePatterns;
use PHPRegex\Tests\Support\SinglePatternRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * php_version, as a call's argument or as the server's default, takes a
 * Composer constraint as well as a single version: each tool judges the
 * pattern at every version of the range, does its work at the floor, and
 * its structured answer gains the "target" and the "range" of the CLI's
 * documents, which the v1 output schema declares; transpile names its
 * dialect apart, in "dialect". The target is the call's, then
 * the server's flag, then the running PHP: ServerWorkingDirectoryTest
 * shows that no file of the working directory names it.
 */
final class ToolRangeTest extends TestCase
{
    use PcreGates;
    use SinglePatternRange;

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideToolsOnARange')]
    public function test_a_tool_judges_a_constraint_at_every_version(string $tool, array $arguments, string $pattern): void
    {
        self::assertEngineKeepInLookbehind();
        self::assertEngineReadsQuantifierWithoutMin();
        $this->requiresTheEngineOf($tool, $pattern);

        $result = ToolCatalog::create()->get($tool)->tool->execute(['pattern' => $pattern, 'php_version' => '>=8.1', ...$arguments]);

        $this->assertFalse($result->isError, $result->text);
        self::assertTargetFrom81($result->structured, $tool);
        self::assertRangeOf($result->structured['range'] ?? null, $pattern);
    }

    /**
     * The server's --php-version is the default of every call, a range
     * included.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideToolsOnARange')]
    public function test_the_servers_constraint_is_the_default_of_a_call(string $tool, array $arguments, string $pattern): void
    {
        self::assertEngineKeepInLookbehind();
        self::assertEngineReadsQuantifierWithoutMin();
        $this->requiresTheEngineOf($tool, $pattern);

        $result = ToolCatalog::create(['php_version' => '>=8.1'])->get($tool)->tool->execute(['pattern' => $pattern, ...$arguments]);

        $this->assertFalse($result->isError, $result->text);
        self::assertTargetFrom81($result->structured, $tool);
        self::assertRangeOf($result->structured['range'] ?? null, $pattern);
    }

    /**
     * @return iterable<string, array{tool: string, arguments: array<string, mixed>, pattern: string}>
     */
    public static function provideToolsOnARange(): iterable
    {
        yield 'validate, refused from 8.5' => ['tool' => 'regex_validate', 'arguments' => [], 'pattern' => RangePatterns::KEEP_IN_LOOKBEHIND];
        yield 'validate, read otherwise from 8.4' => ['tool' => 'regex_validate', 'arguments' => [], 'pattern' => RangePatterns::QUANTIFIER_WITHOUT_MIN];
        yield 'explain' => ['tool' => 'regex_explain', 'arguments' => [], 'pattern' => RangePatterns::KEEP_IN_LOOKBEHIND];
        yield 'format' => ['tool' => 'regex_format', 'arguments' => [], 'pattern' => RangePatterns::KEEP_IN_LOOKBEHIND];
        yield 'redos' => ['tool' => 'regex_redos', 'arguments' => [], 'pattern' => RangePatterns::KEEP_IN_LOOKBEHIND];
        yield 'generate' => ['tool' => 'regex_generate', 'arguments' => [], 'pattern' => RangePatterns::KEEP_IN_LOOKBEHIND];
        yield 'lint, refused from 8.5' => ['tool' => 'regex_lint', 'arguments' => [], 'pattern' => RangePatterns::KEEP_IN_LOOKBEHIND];
        yield 'lint, read otherwise from 8.4' => ['tool' => 'regex_lint', 'arguments' => [], 'pattern' => RangePatterns::QUANTIFIER_WITHOUT_MIN];
        // The translator refuses "\K" at any PHP: the warning row only.
        yield 'transpile' => ['tool' => 'regex_transpile', 'arguments' => ['dialect' => 'js'], 'pattern' => RangePatterns::QUANTIFIER_WITHOUT_MIN];
    }

    /**
     * No sample is given of a pattern PHP 8.1 compiles and the running PHP
     * refuses, as nothing there tells what it matches.
     */
    #[Test]
    public function test_generate_gives_the_samples_the_running_engine_can_check(): void
    {
        $pattern = RangePatterns::KEEP_IN_LOOKBEHIND;
        $compiles = EngineProbe::compiles($pattern);
        $this->assertSame(\PHP_VERSION_ID < 80500, $compiles, 'Oracle: "\K" in a lookbehind.');

        $result = ToolCatalog::create()->get('regex_generate')->tool->execute(['pattern' => $pattern, 'php_version' => '>=8.1']);

        $this->assertSame(!$compiles, $result->isError, $result->text);
        if ($compiles) {
            self::assertOneSampleOf($pattern, $result->structured['samples'] ?? null);
        } else {
            $this->assertStringContainsString('No sample matching '.$pattern.' can be drawn', $result->text);
            $this->assertStringContainsString('does not compile it', $result->text);
        }
    }

    /**
     * A tool's validation keeps the floor's verdict: PHP 8.1 compiles "\K"
     * in a lookbehind.
     */
    #[Test]
    public function test_the_validation_keeps_the_floors_verdict(): void
    {
        self::assertEngineKeepInLookbehind();

        $result = ToolCatalog::create()->get('regex_validate')->tool->execute(['pattern' => RangePatterns::KEEP_IN_LOOKBEHIND, 'php_version' => '>=8.1']);

        $this->assertFalse($result->isError, $result->text);
        $this->assertTrue(JsonContract::asArray($result->structured['validation'] ?? null)['is_valid'] ?? null);
    }

    /**
     * The text a client reads carries what the later versions say, in
     * lint's words: the refusal of the lowest that refuses the pattern, or
     * the lowest that reads it into another tree. A pattern the floor
     * accepts stays no failure of the tool.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideToolsOnARange')]
    public function test_the_text_answer_carries_the_range_findings(string $tool, array $arguments, string $pattern): void
    {
        self::assertEngineKeepInLookbehind();
        self::assertEngineReadsQuantifierWithoutMin();
        $this->requiresTheEngineOf($tool, $pattern);

        $result = ToolCatalog::create()->get($tool)->tool->execute(['pattern' => $pattern, 'php_version' => '>=8.1', ...$arguments]);

        $this->assertFalse($result->isError, $result->text);
        $finding = RangePatterns::KEEP_IN_LOOKBEHIND === $pattern
            ? self::refusedOnMessage('PHP 8.5 and later', 80500, $pattern)
            : self::parsesDifferentlyMessage(self::firstPointReadingQuantifierOtherwise(RangePatterns::FROM_8_1));
        $this->assertStringContainsString($finding, $result->text, $tool);
    }

    /**
     * A change of meaning that keeps the tree is said in the text as lint
     * says it: a group that holds a reference to itself is backtracked into
     * from PCRE2 10.35, PHP 8.0.
     */
    #[Test]
    public function test_the_text_answer_carries_a_silent_change_of_meaning(): void
    {
        self::assertEngineBacktracksIntoSelfReference();

        $result = ToolCatalog::create()->get('regex_validate')->tool->execute(['pattern' => '/^(a|ab|\1x)+b$/', 'php_version' => '>=7.4 <8.1']);

        $this->assertFalse($result->isError);
        $this->assertStringContainsString("\nWarning: From PHP 8.0 (PCRE2 ".self::judgedPcre(80000).') a group that holds a reference to itself may be backtracked into', $result->text);
    }

    /**
     * validate's text was "Valid." for a pattern the floor accepts: a later
     * refusal is no longer silent there.
     */
    #[Test]
    public function test_validate_no_longer_answers_valid_alone_over_a_later_refusal(): void
    {
        self::assertEngineKeepInLookbehind();

        $result = ToolCatalog::create()->get('regex_validate')->tool->execute(['pattern' => RangePatterns::KEEP_IN_LOOKBEHIND, 'php_version' => '>=8.1']);

        $this->assertFalse($result->isError, $result->text);
        $this->assertNotSame('Valid.', $result->text);
        $this->assertStringContainsString(self::refusedOnMessage('PHP 8.5 and later', 80500, RangePatterns::KEEP_IN_LOOKBEHIND), $result->text);
    }

    /**
     * What the resolution changed on the way, a range clipped to the PHP
     * versions on PCRE2, is said in the text in lint's words; the source
     * the notice names is the server's own.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideToolsOnAValidPattern')]
    public function test_the_text_answer_carries_the_resolver_notices(string $tool, array $arguments): void
    {
        $result = ToolCatalog::create()->get($tool)->tool->execute(['pattern' => '/a/', 'php_version' => '>=7.0', ...$arguments]);

        $this->assertFalse($result->isError, $result->text);
        $this->assertStringContainsString('allows PHP 7.0, and PHP 7.2 and earlier ship PCRE1, which this library does not judge: judging from PHP 7.3, the lowest version it allows on PCRE2.', $result->text, $tool);
    }

    /**
     * @return iterable<string, array{tool: string, arguments: array<string, mixed>}>
     */
    public static function provideToolsOnAValidPattern(): iterable
    {
        yield 'validate' => ['tool' => 'regex_validate', 'arguments' => []];
        yield 'explain' => ['tool' => 'regex_explain', 'arguments' => []];
        yield 'format' => ['tool' => 'regex_format', 'arguments' => []];
        yield 'redos' => ['tool' => 'regex_redos', 'arguments' => []];
        yield 'generate' => ['tool' => 'regex_generate', 'arguments' => []];
        yield 'lint' => ['tool' => 'regex_lint', 'arguments' => []];
        yield 'transpile' => ['tool' => 'regex_transpile', 'arguments' => ['dialect' => 'js']];
    }

    /**
     * compare judges two patterns: each has its own range in the answer, and
     * the text names the one a later version reads otherwise.
     */
    #[Test]
    public function test_compare_judges_each_pattern_at_every_version(): void
    {
        self::assertEngineReadsQuantifierWithoutMin();

        $definition = ToolCatalog::create()->get('regex_compare');
        $result = $definition->tool->execute(['pattern1' => '/a/', 'pattern2' => RangePatterns::QUANTIFIER_WITHOUT_MIN, 'php_version' => '>=8.1']);

        $this->assertFalse($result->isError, $result->text);
        self::assertTargetFrom81($result->structured, 'regex_compare');
        self::assertRange($result->structured['pattern1_range'] ?? null, RangePatterns::FROM_8_1, '/a/', static fn (int $point): bool => true, static fn (int $point): bool => false);
        self::assertRangeOf($result->structured['pattern2_range'] ?? null, RangePatterns::QUANTIFIER_WITHOUT_MIN);
        $this->assertArrayNotHasKey('range', $result->structured);
        $this->assertStringContainsString("\nWarning: Pattern 2: ".self::parsesDifferentlyMessage(self::firstPointReadingQuantifierOtherwise(RangePatterns::FROM_8_1)), $result->text);
        $this->assertStringNotContainsString('Pattern 1: ', $result->text);

        $notice = $definition->tool->execute(['pattern1' => '/a/', 'pattern2' => '/b/', 'php_version' => '>=7.0'])->text;
        $this->assertStringContainsString("\nNote: ", $notice);
        $this->assertStringContainsString('judging from PHP 7.3', $notice);
    }

    /**
     * A constraint no reader takes is the call's usage failure, as the CLI
     * refuses it.
     */
    #[Test]
    public function test_an_unreadable_constraint_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_validate')->tool->execute(['pattern' => '/a/', 'php_version' => '<8.4']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage'] ?? null);
        $error = $result->structured['error'] ?? null;
        $this->assertIsString($error);
        $this->assertStringContainsString('a Composer constraint like ">=8.1"', (string) $error);
    }

    /**
     * tools/list's v1 output schema declares the two keys, and every
     * answer over a range validates against it.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideToolsOnARange')]
    public function test_the_output_schema_declares_and_accepts_the_target_and_the_range(string $tool, array $arguments, string $pattern): void
    {
        $definition = ToolCatalog::create()->get($tool);
        $success = JsonContract::asArray(JsonContract::asArray($definition->outputSchema['oneOf'] ?? null)[0] ?? null, $tool);
        $properties = JsonContract::asArray($success['properties'] ?? null, $tool);
        $required = JsonContract::asArray($success['required'] ?? null, $tool);
        $this->assertArrayHasKey('range', $properties, $tool);
        $this->assertContains('range', $required, $tool);
        // transpile's dialect has a key of its own: "target" is the PHP
        // versions judged, in every tool.
        $this->assertSame('object', JsonContract::asArray($properties['target'] ?? null, $tool)['type'] ?? null, $tool);
        $this->assertContains('target', $required, $tool);
        if ('regex_transpile' === $tool) {
            $this->assertSame('string', JsonContract::asArray($properties['dialect'] ?? null, $tool)['type'] ?? null, 'The dialect is a string.');
        }

        $result = $definition->tool->execute(['pattern' => $pattern, 'php_version' => '>=8.1', ...$arguments]);

        $schema = json_decode((string) json_encode($definition->outputSchema, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsObject($schema);
        $outcome = (new Validator())->validate(
            json_decode((string) json_encode($result->structured, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR),
            $schema,
        );
        $this->assertTrue($outcome->isValid(), $tool.': '.json_encode($result->structured));
        $this->requiresTheEngineOf($tool, $pattern);
        $this->assertArrayHasKey('range', $result->structured, $tool);
        $this->assertArrayHasKey('target', $result->structured, $tool);
    }

    /**
     * The target of ">=8.1" as lint names it, beside transpile's dialect;
     * where the server names its source is its own.
     *
     * @param array<string, mixed> $structured
     */
    private static function assertTargetFrom81(array $structured, string $tool): void
    {
        $expected = ProjectTarget::fromSources(['--php-version' => '>=8.1'], [], null, [])->toArray();
        unset($expected['php_source']);

        if ('regex_transpile' === $tool) {
            self::assertSame('javascript', $structured['dialect'] ?? null, 'transpile names its dialect apart from the target.');
        }

        $target = JsonContract::asArray($structured['target'] ?? null, $tool.' has no target.');
        self::assertIsString($target['php_source'] ?? null, $tool);
        unset($target['php_source']);
        self::assertSame($expected, $target, $tool);
    }

    private static function assertRangeOf(mixed $range, string $pattern): void
    {
        if (RangePatterns::KEEP_IN_LOOKBEHIND === $pattern) {
            self::assertRange($range, RangePatterns::FROM_8_1, $pattern, static fn (int $point): bool => $point < 80500, static fn (int $point): bool => false);

            return;
        }

        self::assertRange($range, RangePatterns::FROM_8_1, $pattern, static fn (int $point): bool => true, self::readsQuantifierOtherwiseThanTheFloor(RangePatterns::FROM_8_1));
    }

    /**
     * The samples are checked on the running engine, which must compile the
     * pattern: PHP 8.5 refuses "\K" in a lookbehind. The other tools read the
     * pattern alone.
     */
    private function requiresTheEngineOf(string $tool, string $pattern): void
    {
        if ('regex_generate' === $tool) {
            $this->requiresCompile($pattern);
        }
    }

    private static function assertOneSampleOf(string $pattern, mixed $samples): void
    {
        $samples = JsonContract::asArray($samples);
        self::assertCount(1, $samples);
        self::assertIsString($samples[0]);
        self::assertSame(1, preg_match($pattern, $samples[0]), $samples[0]);
    }
}
