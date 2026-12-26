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

final class CompareToolTest extends TestCase
{
    use RunsRegexCli;

    /**
     * The document of `regex compare --json`, but for the time it took and
     * for what names the target: an option there, an argument here.
     *
     * @param array<string, mixed> $arguments
     * @param list<string>         $cli
     */
    #[Test]
    #[DataProvider('provideComparisons')]
    public function test_the_answer_is_the_cli_document(array $arguments, array $cli, bool $isError): void
    {
        $result = ToolCatalog::create()->get('regex_compare')->tool->execute($arguments);

        [, $stdout] = $this->runRegex(['compare', ...$cli, '--json']);
        $expected = JsonContract::decodeDocument($stdout);
        $actual = $result->structured;

        $this->assertSame($isError, $result->isError, $result->text);
        $this->assertSame(array_keys($expected), array_keys($actual));
        unset($expected['elapsed_ms'], $actual['elapsed_ms']);
        if (isset($arguments['php_version'])) {
            $expected['target'] = array_replace(JsonContract::asArray($expected['target']), ['php_source' => '"php_version"', 'pcre_source' => '"pcre_version"']);
        }
        $this->assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{arguments: array<string, mixed>, cli: list<string>, isError: bool}>
     */
    public static function provideComparisons(): iterable
    {
        yield 'a shared subject' => ['arguments' => ['pattern1' => '/[a-z]+/', 'pattern2' => '/edit/'], 'cli' => ['/[a-z]+/', '/edit/'], 'isError' => false];
        yield 'disjoint' => ['arguments' => ['pattern1' => '/[a-z]+/', 'pattern2' => '/\d+/', 'method' => 'intersection'], 'cli' => ['/[a-z]+/', '/\d+/'], 'isError' => false];
        yield 'a subset' => ['arguments' => ['pattern1' => '/edit/', 'pattern2' => '/[a-z]+/', 'method' => 'subset'], 'cli' => ['/edit/', '/[a-z]+/', '--method=subset'], 'isError' => false];
        yield 'no subset' => ['arguments' => ['pattern1' => '/[a-z]+/', 'pattern2' => '/edit/', 'method' => 'subset'], 'cli' => ['/[a-z]+/', '/edit/', '--method=subset'], 'isError' => false];
        yield 'equivalent' => ['arguments' => ['pattern1' => '/(a|b)c/', 'pattern2' => '/ac|bc/', 'method' => 'equivalence'], 'cli' => ['/(a|b)c/', '/ac|bc/', '--method=equivalence'], 'isError' => false];
        yield 'different, on a byte that is no UTF-8' => ['arguments' => ['pattern1' => '/a\xE9?/', 'pattern2' => '/ab?/', 'method' => 'equivalence'], 'cli' => ['/a\xE9?/', '/ab?/', '--method=equivalence'], 'isError' => false];
        yield 'a target' => ['arguments' => ['pattern1' => '/a{,2}/', 'pattern2' => '/a\{,2\}/', 'method' => 'equivalence', 'php_version' => '8.3', 'pcre_version' => '10.42'], 'cli' => ['/a{,2}/', '/a\{,2\}/', '--method=equivalence', '--php-version=8.3', '--pcre-version=10.42'], 'isError' => false];
        yield 'two bytes that are no UTF-8' => ['arguments' => ['pattern1' => '/^\xE9$/', 'pattern2' => '/^\xE8$/', 'method' => 'equivalence'], 'cli' => ['/^\xE9$/', '/^\xE8$/', '--method=equivalence'], 'isError' => false];
        yield 'two patterns that match no whole subject' => ['arguments' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/c(?=d)/', 'method' => 'equivalence'], 'cli' => ['/a(?=b)/', '/c(?=d)/', '--method=equivalence'], 'isError' => false];
        yield 'a subset the solver cannot call strict' => ['arguments' => ['pattern1' => '/(?=a)b?a/', 'pattern2' => '/.*/s', 'method' => 'subset', 'php_version' => '8.3', 'pcre_version' => '10.42'], 'cli' => ['/(?=a)b?a/', '/.*/s', '--method=subset', '--php-version=8.3', '--pcre-version=10.42'], 'isError' => false];
        yield 'a pattern the solver refuses' => ['arguments' => ['pattern1' => '/(a)\1/', 'pattern2' => '/aa/'], 'cli' => ['/(a)\1/', '/aa/'], 'isError' => true];
        yield 'the first pattern is invalid' => ['arguments' => ['pattern1' => '/(a/', 'pattern2' => '/a/'], 'cli' => ['/(a/', '/a/'], 'isError' => true];
        yield 'the second pattern is invalid' => ['arguments' => ['pattern1' => '/a/', 'pattern2' => '/(?<=a+)b/'], 'cli' => ['/a/', '/(?<=a+)b/'], 'isError' => true];
    }

    /**
     * Each example is checked on the engine: a pattern is read as a whole
     * subject.
     *
     * @param array{matched: string|null, refused: string|null} $first  what the first pattern matches, and refuses
     * @param array{matched: string|null, refused: string|null} $second
     */
    #[Test]
    #[DataProvider('provideTexts')]
    public function test_the_text_says_the_verdict_with_an_example(string $pattern1, string $pattern2, string $method, string $text, array $first, array $second): void
    {
        foreach ([[$pattern1, $first], [$pattern2, $second]] as [$pattern, $subjects]) {
            $whole = '/^(?:'.trim($pattern, '/').')\z/';
            if (null !== $subjects['matched']) {
                $this->assertSame(1, preg_match($whole, $subjects['matched']), $whole);
            }
            if (null !== $subjects['refused']) {
                $this->assertSame(0, preg_match($whole, $subjects['refused']), $whole);
            }
        }

        $result = ToolCatalog::create()->get('regex_compare')->tool->execute(['pattern1' => $pattern1, 'pattern2' => $pattern2, 'method' => $method]);

        $this->assertFalse($result->isError);
        $this->assertSame($text, $result->text);
    }

    /**
     * @return iterable<string, array{pattern1: string, pattern2: string, method: string, text: string, first: array{matched: string|null, refused: string|null}, second: array{matched: string|null, refused: string|null}}>
     */
    public static function provideTexts(): iterable
    {
        yield 'a shared subject' => ['pattern1' => '/[a-z]+/', 'pattern2' => '/edit/', 'method' => 'intersection', 'text' => 'Both patterns match the whole of "edit".', 'first' => ['matched' => 'edit', 'refused' => null], 'second' => ['matched' => 'edit', 'refused' => null]];
        yield 'disjoint' => ['pattern1' => '/[a-z]+/', 'pattern2' => '/\d+/', 'method' => 'intersection', 'text' => 'No whole subject matches both patterns.', 'first' => ['matched' => 'a', 'refused' => '0'], 'second' => ['matched' => '0', 'refused' => 'a']];
        yield 'a subset' => ['pattern1' => '/edit/', 'pattern2' => '/[a-z]+/', 'method' => 'subset', 'text' => 'Every whole subject pattern 1 matches, pattern 2 matches too.', 'first' => ['matched' => 'edit', 'refused' => null], 'second' => ['matched' => 'edit', 'refused' => null]];
        yield 'no subset' => ['pattern1' => '/ab?/', 'pattern2' => '/a/', 'method' => 'subset', 'text' => 'Pattern 1 matches the whole of "ab", pattern 2 does not.', 'first' => ['matched' => 'ab', 'refused' => null], 'second' => ['matched' => null, 'refused' => 'ab']];
        yield 'equivalent' => ['pattern1' => '/(a|b)c/', 'pattern2' => '/ac|bc/', 'method' => 'equivalence', 'text' => 'The patterns match the same whole subjects.', 'first' => ['matched' => 'bc', 'refused' => 'c'], 'second' => ['matched' => 'bc', 'refused' => 'c']];
        yield 'different on both sides' => ['pattern1' => '/ab?/', 'pattern2' => '/ac?/', 'method' => 'equivalence', 'text' => "Pattern 1 matches the whole of \"ab\", pattern 2 does not.\nPattern 2 matches the whole of \"ac\", pattern 1 does not.", 'first' => ['matched' => 'ab', 'refused' => 'ac'], 'second' => ['matched' => 'ac', 'refused' => 'ab']];
        yield 'equivalent as whole subjects only' => ['pattern1' => '/a/', 'pattern2' => '/^a$/', 'method' => 'equivalence', 'text' => 'The patterns match the same whole subjects.', 'first' => ['matched' => 'a', 'refused' => 'ba'], 'second' => ['matched' => 'a', 'refused' => 'ba']];
        yield 'a byte that is no UTF-8' => ['pattern1' => '/a\xE9/', 'pattern2' => '/a/', 'method' => 'subset', 'text' => 'Pattern 1 matches the whole of "a\xE9", pattern 2 does not.', 'first' => ['matched' => "a\xE9", 'refused' => null], 'second' => ['matched' => null, 'refused' => "a\xE9"]];
        yield 'the empty subject' => ['pattern1' => '/a*/', 'pattern2' => '/b*/', 'method' => 'intersection', 'text' => 'Both patterns match the whole of "" (empty string).', 'first' => ['matched' => '', 'refused' => null], 'second' => ['matched' => '', 'refused' => null]];
        yield 'no whole subject, beside itself' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/a(?=b)/', 'method' => 'subset', 'text' => "Every whole subject pattern 1 matches, pattern 2 matches too.\nNote: Neither pattern matches a subject as a whole, which is enough for the check to pass.", 'first' => ['matched' => null, 'refused' => 'ab'], 'second' => ['matched' => null, 'refused' => 'a']];
        yield 'no whole subject' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/c(?=d)/', 'method' => 'equivalence', 'text' => "The patterns match the same whole subjects.\nNote: Neither pattern matches a subject as a whole, which is enough for the check to pass.", 'first' => ['matched' => null, 'refused' => 'a'], 'second' => ['matched' => null, 'refused' => 'c']];
        yield 'different on one side' => ['pattern1' => '/a/', 'pattern2' => '/ab?/', 'method' => 'equivalence', 'text' => 'Pattern 2 matches the whole of "ab", pattern 1 does not.', 'first' => ['matched' => null, 'refused' => 'ab'], 'second' => ['matched' => 'ab', 'refused' => null]];
    }

    /**
     * The table of these two patterns, one written with alternations and
     * one with classes, doubles with each round: the tool stops where the
     * command does.
     */
    #[Test]
    public function test_a_comparison_too_large_is_refused(): void
    {
        foreach (['b'.str_repeat('a', 13) => 0, 'a'.str_repeat('b', 13) => 1] as $subject => $matched) {
            $this->assertSame([$matched, $matched], [preg_match('/^(?:(a|b)*a(a|b){13})\z/', $subject), preg_match('/^(?:[ab]*a[ab]{13})\z/', $subject)], 'Oracle: '.$subject);
        }

        $result = ToolCatalog::create()->get('regex_compare')->tool->execute(['pattern1' => '/(a|b)*a(a|b){13}/', 'pattern2' => '/[ab]*a[ab]{13}/', 'method' => 'subset']);

        $this->assertTrue($result->isError, $result->text);
        $this->assertSame(['error' => 'DFA state limit exceeded (10000).', 'stage' => 'pattern'], $result->structured);
    }

    /**
     * The time of a comparison follows the states its searches read, which
     * the limits on states and transitions do not count: the tool stops at
     * five million of them, whatever the search. This right pattern reads
     * its 1,200 "c?" again at each move.
     */
    #[Test]
    public function test_a_comparison_too_long_for_a_client_is_refused(): void
    {
        foreach ([str_repeat('a', 13) => 1, str_repeat('b', 13) => 0, str_repeat('a', 12) => 0] as $subject => $matched) {
            $this->assertSame([$matched, $matched], [preg_match('/^(?:[ab]*a[ab]{12})\z/', $subject), preg_match('/^(?:(?:(?:c?){1200}[ab])*a[ab]{12})\z/', $subject)], $subject);
        }

        $result = ToolCatalog::create()->get('regex_compare')->tool->execute(['pattern1' => '/[ab]*a[ab]{12}/', 'pattern2' => '/(?:(?:c?){1200}[ab])*a[ab]{12}/', 'method' => 'subset']);

        $this->assertTrue($result->isError, $result->text);
        $this->assertSame('pattern', $result->structured['stage']);
        $this->assertStringStartsWith('Automata work budget exceeded during determinization (limit 5000000, ', $result->text);
    }

    /**
     * @return iterable<string, array{arguments: array<string, mixed>, message: string}>
     */
    public static function provideUsageFailures(): iterable
    {
        yield 'no pattern' => ['arguments' => [], 'message' => 'The "pattern1" argument is required: a delimited pattern, as /…/flags.'];
        yield 'no second pattern' => ['arguments' => ['pattern1' => '/a/'], 'message' => 'The "pattern2" argument is required: a delimited pattern, as /…/flags.'];
        yield 'an empty pattern' => ['arguments' => ['pattern1' => '/a/', 'pattern2' => ''], 'message' => 'The "pattern2" argument is required: a delimited pattern, as /…/flags.'];
        yield 'a pattern that is no string' => ['arguments' => ['pattern1' => ['/a/'], 'pattern2' => '/a/'], 'message' => 'The "pattern1" argument is required: a delimited pattern, as /…/flags.'];
        yield 'an unknown method' => ['arguments' => ['pattern1' => '/a/', 'pattern2' => '/a/', 'method' => 'union'], 'message' => 'The "method" argument must be intersection, subset or equivalence.'];
        yield 'a method that is no string' => ['arguments' => ['pattern1' => '/a/', 'pattern2' => '/a/', 'method' => 1], 'message' => 'The "method" argument must be intersection, subset or equivalence.'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideUsageFailures')]
    public function test_an_argument_the_tool_cannot_use_is_a_usage_failure(array $arguments, string $message): void
    {
        $result = ToolCatalog::create()->get('regex_compare')->tool->execute($arguments);

        $this->assertTrue($result->isError);
        $this->assertSame(['error' => $message, 'stage' => 'usage'], $result->structured);
        $this->assertSame($message, $result->text);
    }

    #[Test]
    public function test_a_target_the_library_does_not_judge_for_is_a_failure(): void
    {
        $result = ToolCatalog::create()->get('regex_compare')->tool->execute(['pattern1' => '/a/', 'pattern2' => '/a/', 'php_version' => 'eight']);

        $this->assertTrue($result->isError);
        $this->assertSame('usage', $result->structured['stage']);
    }
}
