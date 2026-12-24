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
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GenerateToolTest extends TestCase
{
    use RunsRegexCli;

    /**
     * The document of `regex generate --json --max-length=1000`: a model
     * reads the strings, and one of them holds 1,000 characters at most.
     * What names the target is an option there, an argument here.
     *
     * @param array<string, mixed> $arguments
     * @param list<string>         $cli
     */
    #[Test]
    #[DataProvider('provideDraws')]
    public function test_the_answer_is_the_cli_document(array $arguments, array $cli, bool $isError): void
    {
        $result = ToolCatalog::create()->get('regex_generate')->tool->execute($arguments);

        [, $stdout] = $this->runRegex(['generate', ...$cli, '--max-length=1000', '--json']);

        $expected = JsonContract::decodeDocument($stdout);
        if (isset($arguments['php_version'])) {
            $expected['target'] = array_replace(JsonContract::asArray($expected['target']), ['php_source' => '"php_version"']);
        }

        $this->assertSame($isError, $result->isError, $result->text);
        $this->assertSame($expected, $result->structured);
    }

    /**
     * @return iterable<string, array{arguments: array<string, mixed>, cli: list<string>, isError: bool}>
     */
    public static function provideDraws(): iterable
    {
        yield 'matches' => ['arguments' => ['pattern' => '/^[a-c]{2}\d+$/D', 'count' => 5, 'seed' => 7], 'cli' => ['/^[a-c]{2}\d+$/D', '--count=5', '--seed=7'], 'isError' => false];
        yield 'near misses' => ['arguments' => ['pattern' => '/^[a-c]{2}\d+$/D', 'near_miss' => true, 'count' => 5, 'seed' => 7], 'cli' => ['/^[a-c]{2}\d+$/D', '--near-miss', '--count=5', '--seed=7'], 'isError' => false];
        yield 'one match by default' => ['arguments' => ['pattern' => '/[a-z]+/', 'seed' => 0], 'cli' => ['/[a-z]+/', '--seed=0'], 'isError' => false];
        yield 'strings that are no UTF-8, in hexadecimal' => ['arguments' => ['pattern' => '/a\xE9/', 'seed' => 1], 'cli' => ['/a\xE9/', '--seed=1'], 'isError' => false];
        yield 'a target' => ['arguments' => ['pattern' => '/a{,2}b/', 'seed' => 1, 'php_version' => '>=8.1'], 'cli' => ['/a{,2}b/', '--seed=1', '--php-version=>=8.1'], 'isError' => false];
        yield 'fewer strings than asked for' => ['arguments' => ['pattern' => '/^ab$/D', 'count' => 5, 'seed' => 1], 'cli' => ['/^ab$/D', '--count=5', '--seed=1'], 'isError' => true];
        yield 'no near miss' => ['arguments' => ['pattern' => '/.*/s', 'near_miss' => true, 'seed' => 1], 'cli' => ['/.*/s', '--near-miss', '--seed=1'], 'isError' => true];
        yield 'matches that are all longer' => ['arguments' => ['pattern' => '/a{2000}/', 'seed' => 1], 'cli' => ['/a{2000}/', '--seed=1'], 'isError' => true];
    }

    #[Test]
    public function test_the_strings_are_matches_or_refused_by_the_engine(): void
    {
        $pattern = '/^(?:\d{3}-)?[A-Z]{2,4}$/D';
        $tool = ToolCatalog::create()->get('regex_generate')->tool;

        foreach ([1 => false, 0 => true] as $answer => $nearMiss) {
            $result = $tool->execute(['pattern' => $pattern, 'near_miss' => $nearMiss, 'count' => 50]);

            $this->assertFalse($result->isError, $result->text);
            $this->assertNull($result->structured['seed']);
            $drawn = [];
            foreach (JsonContract::asArray($result->structured['samples']) as $sample) {
                $this->assertIsString($sample);
                $this->assertSame($answer, preg_match($pattern, $sample), $sample);
                $drawn[$sample] = true;
            }
            $this->assertCount(50, $drawn, 'No two strings are alike.');
        }
    }

    /**
     * A string is quoted, so that a newline or a byte that is no character
     * is read as what it is.
     */
    #[Test]
    public function test_the_text_quotes_one_string_a_line(): void
    {
        $tool = ToolCatalog::create()->get('regex_generate')->tool;
        $this->assertSame(1, preg_match('/^a\n\xE9$/D', "a\n\xE9"));

        $this->assertSame("A match:\n\"a\\n\\xE9\"", $tool->execute(['pattern' => '/^a\n\xE9$/D'])->text);

        $misses = $tool->execute(['pattern' => '/^[ab]$/D', 'near_miss' => true, 'count' => 2, 'seed' => 1]);
        $this->assertMatchesRegularExpression('/^2 near misses, which the pattern refuses:\n".*"(?: \(empty string\))?\n".*"(?: \(empty string\))?$/D', $misses->text);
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

        $result = ToolCatalog::create()->get('regex_generate')->tool->execute(['pattern' => $pattern]);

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

    /**
     * @return iterable<string, array{arguments: array<string, mixed>, message: string}>
     */
    public static function provideUsageFailures(): iterable
    {
        yield 'no pattern' => ['arguments' => [], 'message' => 'The "pattern" argument is required: a delimited pattern, as /…/flags.'];
        foreach ([0, 51, -1, '3', 1.5, true] as $count) {
            yield 'a count of '.var_export($count, true) => ['arguments' => ['pattern' => '/a/', 'count' => $count], 'message' => 'The "count" argument must be an integer from 1 to 50.'];
        }
        yield 'a seed that is no integer' => ['arguments' => ['pattern' => '/a/', 'seed' => '1'], 'message' => 'The "seed" argument must be an integer.'];
        yield 'near_miss as a string' => ['arguments' => ['pattern' => '/a/', 'near_miss' => 'yes'], 'message' => 'The "near_miss" argument must be true or false.'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideUsageFailures')]
    public function test_an_argument_the_tool_cannot_use_is_a_usage_failure(array $arguments, string $message): void
    {
        $result = ToolCatalog::create()->get('regex_generate')->tool->execute($arguments);

        $this->assertTrue($result->isError);
        $this->assertSame(['error' => $message, 'stage' => 'usage'], $result->structured);
    }

    /**
     * The work grows with the square of the pattern: fifty strings of one
     * of 14,000 bytes take more than a minute, and a client has given up
     * by then.
     */
    #[Test]
    public function test_a_pattern_too_long_to_answer_in_time_is_refused(): void
    {
        $tool = ToolCatalog::create()->get('regex_generate')->tool;
        $longest = '/'.str_repeat('a?', 2499).'/';
        $this->assertSame(5000, \strlen($longest));

        $this->assertFalse($tool->execute(['pattern' => $longest])->isError);

        $result = $tool->execute(['pattern' => $longest.'i']);
        $this->assertTrue($result->isError);
        $this->assertSame(['error' => 'The pattern is 5001 bytes long, more than the 5000 this tool draws from: "regex generate" has no such limit.', 'stage' => 'pattern'], $result->structured);
    }

    #[Test]
    public function test_the_schema_bounds_the_count(): void
    {
        $properties = JsonContract::asArray(ToolCatalog::create()->get('regex_generate')->inputSchema['properties'] ?? null);
        $count = JsonContract::asArray($properties['count'] ?? null);

        $this->assertSame(['integer', 1, 50], [$count['type'] ?? null, $count['minimum'] ?? null, $count['maximum'] ?? null]);
    }
}
