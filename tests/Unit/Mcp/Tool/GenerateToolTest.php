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

use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Mcp\ToolCatalog;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\PcreAttemptSteps;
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
        if (isset($arguments['php_version']) && !$isError) {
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
        yield 'a target' => ['arguments' => ['pattern' => '/a{0,2}b/', 'seed' => 1, 'php_version' => '>=8.1'], 'cli' => ['/a{0,2}b/', '--seed=1', '--php-version=>=8.1'], 'isError' => false];
        // "{,2}" is text for PHP 8.1, and a repeat from PCRE2 10.43: where
        // that one runs, it can check no string for the target. PHP 8.1 is
        // its own target, with the PCRE2 it was built with.
        yield 'a target that may read another pattern than the running engine' => ['arguments' => ['pattern' => '/a{,2}b/', 'seed' => 1, 'php_version' => '>=8.1'], 'cli' => ['/a{,2}b/', '--seed=1', '--php-version=>=8.1'], 'isError' => \PHP_VERSION_ID >= 80200 && 1 === preg_match('/^a{,2}b$/D', 'aab')];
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
        foreach ([0, 51, -1, '3', 1.5, 51.0, \NAN, \INF, true] as $count) {
            yield 'a count of '.var_export($count, true) => ['arguments' => ['pattern' => '/a/', 'count' => $count], 'message' => 'The "count" argument must be an integer from 1 to 50.'];
        }
        // -(float) \PHP_INT_MIN is the first float past the integers of PHP.
        foreach (['1', 1.5, -(float) \PHP_INT_MIN, -1e30, \NAN, \INF, false] as $seed) {
            yield 'a seed of '.var_export($seed, true) => ['arguments' => ['pattern' => '/a/', 'seed' => $seed], 'message' => 'The "seed" argument must be an integer.'];
        }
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
     * An integer in JSON may be written 3.0, which JSON Schema reads as 3:
     * the answer is the one of the integer, the seed written as one.
     *
     * @param array<string, string> $numbers  as JSON writes them
     * @param array<string, int>    $integers
     */
    #[Test]
    #[DataProvider('provideIntegersWithAPoint')]
    public function test_a_number_with_no_fraction_is_an_integer(array $numbers, array $integers): void
    {
        $tool = ToolCatalog::create()->get('regex_generate')->tool;

        // As the server reads the arguments of a call.
        $read = array_map(static fn (string $number): mixed => json_decode($number, true, 512, \JSON_THROW_ON_ERROR), $numbers);
        $result = $tool->execute(['pattern' => '/^[a-c]{2}\d+$/D', ...$read]);

        $this->assertFalse($result->isError, $result->text);
        $this->assertSame($tool->execute(['pattern' => '/^[a-c]{2}\d+$/D', ...$integers])->structured, $result->structured);
    }

    /**
     * @return iterable<string, array{numbers: array<string, string>, integers: array<string, int>}>
     */
    public static function provideIntegersWithAPoint(): iterable
    {
        yield 'count' => ['numbers' => ['count' => '3.0', 'seed' => '7'], 'integers' => ['count' => 3, 'seed' => 7]];
        yield 'seed' => ['numbers' => ['count' => '3', 'seed' => '7.0'], 'integers' => ['count' => 3, 'seed' => 7]];
        yield 'a negative seed with an exponent' => ['numbers' => ['seed' => '-1e3'], 'integers' => ['seed' => -1000]];
    }

    /**
     * The engine counts the steps of a match, and the whole call has 250,000
     * of them to share: every check of this pattern takes 16,386, whatever
     * the subject, which fits in a tenth of them and not in a fiftieth. The
     * generator alone runs under the limit of PHP, a million, and finds the
     * fifty. No clock tells how long a call takes, the steps do.
     */
    #[Test]
    #[DataProvider('provideNearMisses')]
    public function test_the_strings_share_the_steps_the_engine_may_take(bool $nearMiss, string $subject, int $answer): void
    {
        $pattern = '/^(?:(?:|){14}(?!)|[ab]{8})$/D';
        $counted = '/(*NO_JIT)'.substr($pattern, 1);
        $this->assertSame($answer, preg_match($pattern, $subject));
        $this->assertSame($answer, PcreAttemptSteps::searchUnderLimit($counted, $subject, 25_000));
        $this->assertFalse(PcreAttemptSteps::searchUnderLimit($counted, $subject, 5_000));

        $arguments = ['pattern' => $pattern, 'near_miss' => $nearMiss, 'seed' => 1];
        $tool = ToolCatalog::create()->get('regex_generate')->tool;

        $ten = $tool->execute([...$arguments, 'count' => 10]);
        $this->assertFalse($ten->isError, $ten->text);
        $this->assertCount(10, JsonContract::asArray($ten->structured['samples']));

        $fifty = $tool->execute([...$arguments, 'count' => 50]);
        $this->assertTrue($fifty->isError);
        $this->assertSame('pattern', $fifty->structured['stage']);
        $this->assertStringContainsString('the engine gave up checking', $fifty->text);

        $generator = new SampleGenerator(seed: 1);
        $this->assertCount(50, $nearMiss ? $generator->generateNearMisses($pattern, 50, 0, 1000) : $generator->generateDistinct($pattern, 50, 0, 1000));
    }

    /**
     * @return iterable<string, array{nearMiss: bool, subject: string, answer: int}>
     */
    public static function provideNearMisses(): iterable
    {
        yield 'matches' => ['nearMiss' => false, 'subject' => 'abababab', 'answer' => 1];
        yield 'near misses' => ['nearMiss' => true, 'subject' => 'abababa', 'answer' => 0];
    }

    /**
     * The limit is the one of the process, which the server shares with
     * every other tool: it comes back after a draw, one that finds nothing
     * included, and a lower one set by who runs the server is kept.
     */
    #[Test]
    #[DataProvider('provideLimits')]
    public function test_the_backtrack_limit_of_the_process_comes_back(string $limit, string $pattern, bool $nearMiss, bool $isError): void
    {
        $counted = '/(*NO_JIT)'.substr($pattern, 1);
        $checked = PcreAttemptSteps::searchUnderLimit($counted, 'ab', (int) $limit);
        $this->assertSame(1, preg_match($pattern, 'ab'));
        $this->assertSame('1000' === $limit ? false : 1, $checked);

        $tool = ToolCatalog::create()->get('regex_generate')->tool;
        $before = \ini_get('pcre.backtrack_limit');

        try {
            ini_set('pcre.backtrack_limit', $limit);
            $result = $tool->execute(['pattern' => $pattern, 'near_miss' => $nearMiss, 'seed' => 1]);
            $after = \ini_get('pcre.backtrack_limit');
        } finally {
            ini_set('pcre.backtrack_limit', false === $before ? '1000000' : $before);
        }

        $this->assertSame($limit, $after);
        $this->assertSame($isError, $result->isError, $result->text);
    }

    /**
     * @return iterable<string, array{limit: string, pattern: string, nearMiss: bool, isError: bool}>
     */
    public static function provideLimits(): iterable
    {
        yield 'after strings' => ['limit' => '1000000', 'pattern' => '/^[ab]{2}$/D', 'nearMiss' => false, 'isError' => false];
        yield 'after a refusal' => ['limit' => '1000000', 'pattern' => '/.*/s', 'nearMiss' => true, 'isError' => true];
        // 4,098 steps: more than the lower limit, less than the share of
        // one string.
        yield 'a lower one is kept' => ['limit' => '1000', 'pattern' => '/^(?:(?:|){12}(?!)|[ab]{2})$/D', 'nearMiss' => false, 'isError' => true];
        // PCRE2 reads the limit unsigned, so -1 is the highest one.
        yield 'none' => ['limit' => '-1', 'pattern' => '/^(?:(?:|){12}(?!)|[ab]{2})$/D', 'nearMiss' => false, 'isError' => false];
    }

    /**
     * What the engine keeps for a match grows with the groups of the pattern
     * times the depth it goes to, and PHP counts it in the memory_limit of
     * the server: a pattern longer than 500 bytes is not drawn from. The
     * longest ones still are, near misses included.
     */
    #[Test]
    public function test_a_pattern_too_long_for_the_memory_of_the_engine_is_refused(): void
    {
        $tool = ToolCatalog::create()->get('regex_generate')->tool;
        $longest = '/^'.str_repeat('a?', 248).'$/';
        $this->assertSame(500, \strlen($longest));

        $result = $tool->execute(['pattern' => $longest, 'near_miss' => true, 'count' => 20, 'seed' => 1]);
        $this->assertFalse($result->isError, $result->text);
        $samples = JsonContract::asArray($result->structured['samples']);
        $this->assertCount(20, $samples);
        // The interpreter refuses each one in the million steps PHP gives
        // it. The JIT counts its own steps, and gives up on some.
        foreach ($samples as $sample) {
            $this->assertIsString($sample);
            $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($longest, 1), $sample), $sample);
        }

        $result = $tool->execute(['pattern' => $longest.'i']);
        $this->assertTrue($result->isError);
        $this->assertSame(['error' => 'The pattern is 501 bytes long, more than the 500 this tool draws from: "regex generate" has no such limit.', 'stage' => 'pattern'], $result->structured);
    }
}
