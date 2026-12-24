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

namespace PHPRegex\Tests\Unit\Mcp\Tool;

use PHPRegex\Mcp\ToolCatalog;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RangePatterns;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\SinglePatternRange;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LintToolTest extends TestCase
{
    use RunsRegexCli;
    use SinglePatternRange;
    use TemporaryProject;

    /**
     * The keys of an issue and of an optimization of the lint report that a
     * pattern without a file leaves out: where it stands, and the ReDoS
     * analysis, which regex_redos answers.
     */
    private const LEFT_OUT = ['file' => true, 'line' => true, 'column' => true, 'file_offset' => true, 'source' => true, 'analysis' => true];

    /**
     * The findings are those `regex lint --format=json` reports on a file
     * that holds the pattern, and the target its own.
     *
     * @param list<string> $issues the identifiers expected, so that no row compares two empty lists by accident
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_findings_are_those_of_the_lint_report(string $pattern, array $issues, bool $optimized, ?string $phpVersion): void
    {
        $this->enterProject(['a.php' => "<?php\npreg_match(".var_export($pattern, true).", \$s);\n"]);
        [, $stdout] = $this->runRegex(['lint', 'a.php', '--format=json', ...(null === $phpVersion ? [] : ['--php-version='.$phpVersion])]);
        $report = JsonContract::decodeDocument($stdout);
        $expected = JsonContract::asArray(JsonContract::asArray($report['results'] ?? null)[0] ?? ['pattern' => $pattern, 'issues' => [], 'optimizations' => []]);

        $result = ToolCatalog::create()->get('regex_lint')->tool->execute(['pattern' => $pattern] + (null === $phpVersion ? [] : ['php_version' => $phpVersion]));

        $this->assertFalse($result->isError, $result->text);
        $this->assertSame(['pattern', 'issues', 'optimizations', 'target', 'range'], array_keys($result->structured));
        $this->assertSame($expected['pattern'], $result->structured['pattern']);
        foreach (['issues', 'optimizations'] as $key) {
            $entries = array_map(static fn (mixed $entry): array => array_diff_key(JsonContract::asArray($entry), self::LEFT_OUT), array_values(JsonContract::asArray($expected[$key] ?? null)));
            $this->assertSame($entries, $result->structured[$key], $key);
        }
        $this->assertSame($issues, array_column(JsonContract::asArray($result->structured['issues']), 'issue_id'));
        $this->assertCount($optimized ? 1 : 0, JsonContract::asArray($result->structured['optimizations']));

        $target = JsonContract::asArray($report['target'] ?? null);
        $answered = JsonContract::asArray($result->structured['target'] ?? null);
        $this->assertSame($target['range'] ?? null, $answered['range'] ?? null);
    }

    /**
     * @return iterable<string, array{pattern: string, issues: list<string>, optimized: bool, phpVersion: string|null}>
     */
    public static function providePatterns(): iterable
    {
        yield 'nothing to say' => ['pattern' => '/^\d+$/D', 'issues' => [], 'optimized' => false, 'phpVersion' => null];
        yield 'three findings and a rewrite' => ['pattern' => '/^[0-9]+(?<year>a+)+$/s', 'issues' => ['regex.lint.flag.useless.s', 'regex.lint.group.quantifiedCapture', 'regex.lint.quantifier.nested'], 'optimized' => true, 'phpVersion' => null];
        yield 'a rewrite alone' => ['pattern' => '/[0-9]+x/', 'issues' => [], 'optimized' => true, 'phpVersion' => null];
        yield 'a meaning a later version changes' => ['pattern' => RangePatterns::QUANTIFIER_WITHOUT_MIN, 'issues' => ['regex.lint.compat.meaningChanges'], 'optimized' => false, 'phpVersion' => '>=8.1'];
        yield 'a refusal by a later version' => ['pattern' => RangePatterns::KEEP_IN_LOOKBEHIND, 'issues' => ['regex.keep.inLookaround'], 'optimized' => false, 'phpVersion' => '>=8.1'];
        yield 'a byte that is no UTF-8' => ['pattern' => "/\xE9[a-zA-z]/", 'issues' => ['regex.lint.charclass.redundant', 'regex.lint.charclass.suspiciousRange'], 'optimized' => false, 'phpVersion' => null];
    }

    /**
     * A later version that refuses the pattern is an issue of the report,
     * under the error code, and says which version.
     */
    #[Test]
    public function test_a_refusal_by_a_later_version_is_an_issue(): void
    {
        self::assertEngineKeepInLookbehind();

        $result = ToolCatalog::create()->get('regex_lint')->tool->execute(['pattern' => RangePatterns::KEEP_IN_LOOKBEHIND, 'php_version' => '>=8.1']);

        $this->assertFalse($result->isError, $result->text);
        $issues = JsonContract::asArray($result->structured['issues']);
        $refusal = JsonContract::asArray($issues[0] ?? null);
        $this->assertSame('error', $refusal['severity']);
        $this->assertSame('8.5', JsonContract::at($refusal, 'target', 'php'));
        $this->assertFalse(JsonContract::at($refusal, 'validation', 'is_valid'));
        $hint = JsonContract::at($refusal, 'validation', 'hint');
        $this->assertIsString($hint);
        $this->assertStringEndsWith("\nSuggestion: ".$hint, $result->text);
        self::assertRange($result->structured['range'] ?? null, RangePatterns::FROM_8_1, RangePatterns::KEEP_IN_LOOKBEHIND, static fn (int $point): bool => $point < 80500, static fn (int $point): bool => false);
        $this->assertSame(1, substr_count($result->text, 'On PHP 8.5 and later: '), 'The text says it once.');
    }

    #[Test]
    public function test_the_text_says_each_finding_with_its_suggestion_and_its_page(): void
    {
        $result = ToolCatalog::create()->get('regex_lint')->tool->execute(['pattern' => '/^(?:a+)+[0-9]$/']);

        $this->assertSame(<<<'TEXT'
            Warning: Nested quantifiers in "(?:a+)" at offset 1 can cause catastrophic backtracking. (regex.lint.quantifier.nested)
            Suggestion: Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.
            Read more: https://php-regex.com/reference/rules/nested-quantifiers-redos-risk/
            Info: Optimization available (saves 3 chars). (regex.optimization)
            Suggestion: /^(?:a+)+\d$/
            TEXT, $result->text);
    }

    #[Test]
    public function test_the_text_of_a_pattern_with_no_finding_says_so(): void
    {
        $this->assertSame('No issue found.', ToolCatalog::create()->get('regex_lint')->tool->execute(['pattern' => '/^\d+$/D'])->text);
    }

    /**
     * A pattern the target refuses is reported with its validation, as every
     * tool that acts on a pattern does.
     */
    #[Test]
    #[DataProvider('provideInvalidPatterns')]
    public function test_an_invalid_pattern_is_refused_with_its_validation(string $pattern): void
    {
        $this->assertFalse(@preg_match($pattern, ''));

        $result = ToolCatalog::create()->get('regex_lint')->tool->execute(['pattern' => $pattern]);

        $this->assertTrue($result->isError);
        $this->assertSame('pattern', $result->structured['stage']);
        $this->assertFalse(JsonContract::at($result->structured, 'validation', 'is_valid'));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideInvalidPatterns(): iterable
    {
        yield 'a group left open' => ['pattern' => '/(a/'];
        yield 'a lookbehind without a bound' => ['pattern' => '/(?<=a+)b/'];
    }

    #[Test]
    public function test_a_missing_pattern_is_a_usage_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_lint')->tool->execute([]);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
    }

    /**
     * The rules run with their defaults: the server reads no regex.json.
     */
    #[Test]
    public function test_the_configuration_of_the_working_directory_is_not_read(): void
    {
        $this->enterProject(['regex.json' => '{"checks": {"lint": {"enabled": false}}}']);

        $result = ToolCatalog::create()->get('regex_lint')->tool->execute(['pattern' => '/^(a+)+$/']);

        $this->assertContains('regex.lint.quantifier.nested', array_column(JsonContract::asArray($result->structured['issues']), 'issue_id'));
    }
}
