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

use PHPRegex\Cli\Command\GenerateCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Output;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * regex generate <pattern> [--count=N] [--seed=N] [--min-length=N]
 * [--max-length=N] [--near-miss] [--format=console|json]: strings the
 * pattern matches, or near misses it refuses, alone on stdout, one a line,
 * so the output can be piped into a file of test data.
 */
final class GenerateCommandTest extends TestCase
{
    use RunsRegexCli;

    #[Test]
    public function test_a_sample_is_printed_alone_on_stdout(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^[A-Z]{3}-\d{4}$/']);

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertSame('', $stderr);
        $this->assertStringEndsWith("\n", $stdout);
        $this->assertSame(1, preg_match('/^[A-Z]{3}-\d{4}$/', substr($stdout, 0, -1)), $stdout);
    }

    #[Test]
    public function test_a_seed_prints_the_same_samples_again(): void
    {
        $first = $this->runRegex(['generate', '/^[a-z]{6}\d{2}$/', '--seed=7', '--count=4']);
        $again = $this->runRegex(['generate', '/^[a-z]{6}\d{2}$/', '--count=4', '--seed', '7']);
        $other = $this->runRegex(['generate', '/^[a-z]{6}\d{2}$/', '--seed=8', '--count=4']);

        $this->assertSame(0, $first[0], $first[2]);
        $this->assertSame($first, $again);
        $this->assertNotSame($first[1], $other[1]);
    }

    #[Test]
    public function test_count_prints_that_many_samples_no_two_alike(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^\d{4}$/', '--count=12', '--seed=1']);

        $samples = explode("\n", substr($stdout, 0, -1));

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertCount(12, $samples);
        $this->assertCount(12, array_unique($samples));
        foreach ($samples as $sample) {
            $this->assertSame(1, preg_match('/^\d{4}$/', $sample), $sample);
        }
    }

    #[Test]
    public function test_the_lengths_bound_each_sample(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^\w+$/', '--min-length=12', '--max-length=13', '--count=5', '--seed=2']);

        $this->assertSame(0, $exitCode, $stderr);
        foreach (explode("\n", substr($stdout, 0, -1)) as $sample) {
            $this->assertSame(1, preg_match('/^\w+$/', $sample), $sample);
            $this->assertContains(\strlen($sample), [12, 13]);
        }
    }

    #[Test]
    public function test_near_miss_prints_strings_the_pattern_refuses(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--count=6', '--seed=3']);

        $nearMisses = explode("\n", substr($stdout, 0, -1));

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertCount(6, $nearMisses);
        $this->assertCount(6, array_unique($nearMisses));
        foreach ($nearMisses as $nearMiss) {
            $this->assertSame(0, preg_match('/^[a-z]{3}-\d{4}$/', $nearMiss), $nearMiss);
        }

        $this->assertSame([$exitCode, $stdout, $stderr], $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--count=6', '--seed=3']));

        // The lengths bound a near miss too.
        [$exitCode, $stdout] = $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--min-length=8', '--max-length=8', '--seed=3']);
        $this->assertSame(0, $exitCode);
        $this->assertSame(8, \strlen(substr($stdout, 0, -1)));
        $this->assertSame(0, preg_match('/^[a-z]{3}-\d{4}$/', substr($stdout, 0, -1)));
    }

    /**
     * The near misses of a seed are drawn one after another from that seed:
     * two seeds print other strings, not the same ones in another order,
     * and a shorter list is the start of a longer one.
     */
    #[Test]
    public function test_each_seed_prints_near_misses_of_its_own(): void
    {
        $lists = [];
        foreach ([0, 1, 2, 3] as $seed) {
            [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--count=4', '--seed='.$seed]);
            $this->assertSame(0, $exitCode, $stderr);

            $nearMisses = explode("\n", substr($stdout, 0, -1));
            $this->assertCount(4, array_unique($nearMisses));
            sort($nearMisses);
            $lists[] = implode("\n", $nearMisses);
        }

        $this->assertCount(4, array_unique($lists), 'No two seeds print the same strings.');

        [, $six] = $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--count=6', '--seed=3']);
        [, $two] = $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--count=2', '--seed=3']);
        [, $one] = $this->runRegex(['generate', '/^[a-z]{3}-\d{4}$/', '--near-miss', '--seed=3']);

        $this->assertSame(\array_slice(explode("\n", substr($six, 0, -1)), 0, 2), explode("\n", substr($two, 0, -1)));
        $this->assertSame(explode("\n", substr($six, 0, -1))[0]."\n", $one);
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideJsonRequests')]
    public function test_json_holds_the_samples_and_what_was_asked(array $arguments): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^[a-z]{4}$/', '--count=3', '--seed=5', '--min-length=4', ...$arguments]);

        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertIsArray($document);
        JsonContract::assertShape('generate', $document);
        $this->assertSame(['pattern', 'samples', 'encoding', 'near_miss', 'seed', 'min_length', 'max_length', 'target', 'range'], array_keys($document));
        $this->assertSame('/^[a-z]{4}$/', $document['pattern']);
        $this->assertSame('utf-8', $document['encoding']);
        $this->assertFalse($document['near_miss']);
        $this->assertSame(5, $document['seed']);
        $this->assertSame(4, $document['min_length']);
        $this->assertNull($document['max_length']);
        $this->assertIsArray($document['samples']);
        $this->assertCount(3, $document['samples']);
        foreach ($document['samples'] as $sample) {
            $this->assertIsString($sample);
            $this->assertSame(1, preg_match('/^[a-z]{4}$/', $sample));
        }

        [, $text] = $this->runRegex(['generate', '/^[a-z]{4}$/', '--count=3', '--seed=5', '--min-length=4']);
        $this->assertSame(explode("\n", substr($text, 0, -1)), $document['samples'], 'The same samples as the console prints.');
    }

    /**
     * @return iterable<string, array{arguments: list<string>}>
     */
    public static function provideJsonRequests(): iterable
    {
        yield '--format=json' => ['arguments' => ['--format=json']];
        yield '--json' => ['arguments' => ['--json']];
    }

    #[Test]
    public function test_json_says_a_near_miss_and_no_seed(): void
    {
        [$exitCode, $stdout] = $this->runRegex(['generate', '/^\d{4}$/', '--near-miss', '--max-length=6', '--json']);

        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($document);
        $this->assertTrue($document['near_miss']);
        $this->assertNull($document['seed']);
        $this->assertSame(0, $document['min_length']);
        $this->assertSame(6, $document['max_length']);
        $this->assertIsArray($document['samples']);
        $this->assertCount(1, $document['samples']);
        $this->assertIsString($document['samples'][0]);
        $this->assertSame(0, preg_match('/^\d{4}$/', $document['samples'][0]));
    }

    /**
     * JSON carries no byte that is not UTF-8: a document with such a
     * sample writes every sample in hexadecimal and says so, and the bytes
     * read back are the ones the console prints. Oracle: the engine
     * matches the bytes read back.
     *
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideSamplesThatAreNotUtf8')]
    public function test_json_writes_samples_that_are_not_utf8_in_hexadecimal(string $pattern, array $arguments, int $expected): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', $pattern, ...$arguments, '--json']);
        [, $console] = $this->runRegex(['generate', $pattern, ...$arguments]);

        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertIsArray($document);
        JsonContract::assertShape('generate', $document);
        $this->assertSame('hex', $document['encoding']);
        $this->assertIsArray($document['samples']);
        $this->assertNotSame([], $document['samples']);

        $samples = [];
        foreach ($document['samples'] as $sample) {
            $this->assertIsString($sample);
            $this->assertMatchesRegularExpression('/^(?:[0-9a-f]{2})*$/', $sample);
            $bytes = (string) hex2bin($sample);
            $this->assertSame($expected, preg_match($pattern, $bytes), $sample);
            $samples[] = $bytes;
        }

        $this->assertSame($console, implode("\n", $samples)."\n", 'The console prints the bytes as they are.');
        $this->assertContains(false, array_map(static fn (string $bytes): bool => mb_check_encoding($bytes, 'UTF-8'), $samples));
    }

    /**
     * @return iterable<string, array{pattern: string, arguments: list<string>, expected: int}>
     */
    public static function provideSamplesThatAreNotUtf8(): iterable
    {
        yield 'bytes past ASCII' => ['pattern' => '/^[\x80-\xff]{3}$/', 'arguments' => ['--seed=1'], 'expected' => 1];
        yield 'one sample of several' => ['pattern' => '/^(?:[a-z]{3}|\xff[a-z]{2})$/', 'arguments' => ['--seed=2', '--count=40'], 'expected' => 1];
        yield 'a near miss cut inside a character' => ['pattern' => '/^\xc3\xa9{2}$/', 'arguments' => ['--seed=1', '--near-miss', '--count=3'], 'expected' => 0];
    }

    /**
     * A sample that is UTF-8 is written as it is, a control character as
     * JSON escapes it: decoding gives the sample back.
     */
    #[Test]
    public function test_json_writes_a_sample_that_is_utf8_as_it_is(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/^é\x01\\\\x41$/u', '--json']);

        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertIsArray($document);
        $this->assertSame('utf-8', $document['encoding']);
        $this->assertSame(["é\x01\\x41"], $document['samples']);
    }

    /**
     * "-" in place of the pattern reads it from the standard input, a
     * final line break left out: a pattern a shell would mangle is piped.
     */
    #[Test]
    #[DataProvider('providePipedPatterns')]
    public function test_a_dash_reads_the_pattern_from_the_standard_input(string $piped): void
    {
        $stdin = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($stdin);
        $this->assertIsResource($errors);
        fwrite($stdin, $piped);
        rewind($stdin);

        ob_start();

        try {
            $exitCode = (new GenerateCommand($stdin))->run(
                new Input('generate', ['-', '--seed=4'], new GlobalOptions(false, null, false, false, null, null), []),
                new Output(false, false, '#', '-', $errors),
            );
        } finally {
            $stdout = (string) ob_get_clean();
        }

        $this->assertSame(0, $exitCode, (string) stream_get_contents($errors, -1, 0));
        $this->assertSame(1, preg_match('/^\$[a-z]+ \'x\'$/', substr($stdout, 0, -1)), $stdout);
        $this->assertSame($this->runRegex(['generate', '/^\$[a-z]+ \'x\'$/', '--seed=4'])[1], $stdout);
    }

    /**
     * A standard input that holds no pattern is a command line the command
     * cannot use; the binary reads its own, which the test leaves empty.
     */
    #[Test]
    public function test_a_dash_with_nothing_piped_is_a_missing_pattern(): void
    {
        $stdin = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($stdin);
        $this->assertIsResource($errors);
        fwrite($stdin, "\n");
        rewind($stdin);

        ob_start();

        try {
            $exitCode = (new GenerateCommand($stdin))->run(
                new Input('generate', ['-'], new GlobalOptions(false, null, false, false, null, null), []),
                new Output(false, false, '#', '-', $errors),
            );
        } finally {
            $stdout = (string) ob_get_clean();
        }

        $this->assertSame(2, $exitCode);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('Missing pattern: the standard input holds none.', (string) stream_get_contents($errors, -1, 0));

        [$exitCode, $stdout, $stderr] = $this->runRegexProcess(['generate', '-']);

        $this->assertSame(2, $exitCode, $stderr);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('Missing pattern: the standard input holds none.', $stderr);
    }

    /**
     * After "--" every argument is the pattern as written: "-" is then a
     * pattern, which has no delimiter, and the standard input is not read.
     */
    #[Test]
    public function test_a_dash_after_the_end_of_options_is_a_pattern(): void
    {
        $stdin = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($stdin);
        $this->assertIsResource($errors);
        fwrite($stdin, "/^piped$/\n");
        rewind($stdin);

        ob_start();

        try {
            $exitCode = (new GenerateCommand($stdin))->run(
                new Input('generate', ['--seed=4', '--', '-'], new GlobalOptions(false, null, false, false, null, null), []),
                new Output(false, false, '#', '-', $errors),
            );
        } finally {
            $stdout = (string) ob_get_clean();
        }

        $this->assertSame(1, $exitCode);
        $this->assertSame('', $stdout);
        $this->assertSame(0, ftell($stdin), 'The standard input was not read.');
        $this->assertStringContainsString('Error: ', (string) stream_get_contents($errors, -1, 0));
        $this->assertStringNotContainsString('Missing pattern', (string) stream_get_contents($errors, -1, 0));
    }

    /**
     * The binary reads what is piped into it.
     */
    #[Test]
    public function test_the_binary_reads_the_pattern_piped_into_it(): void
    {
        $process = proc_open(
            [\PHP_BINARY, '-d', 'auto_prepend_file=', \dirname(__DIR__, 3).'/bin/regex', '--no-ansi', 'generate', '-', '--seed=4'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['XDEBUG_MODE' => 'off'] + getenv(),
        );
        $this->assertIsResource($process);
        fwrite($pipes[0], "/^\\$[a-z]+ 'x'$/\n");
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $stderr);
        $this->assertSame($this->runRegex(['generate', '/^\$[a-z]+ \'x\'$/', '--seed=4'])[1], $stdout);
    }

    /**
     * @return iterable<string, array{piped: string}>
     */
    public static function providePipedPatterns(): iterable
    {
        yield 'a line' => ['piped' => "/^\\$[a-z]+ 'x'$/\n"];
        yield 'a line of Windows' => ['piped' => "/^\\$[a-z]+ 'x'$/\r\n"];
        yield 'no line break' => ['piped' => "/^\\$[a-z]+ 'x'$/"];
    }

    /**
     * A pattern is a problem with the pattern, exit 1: one that does not
     * parse, one with no sample, one with fewer samples than asked for.
     *
     * @param list<string>     $arguments
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('providePatternsWithNoAnswer')]
    public function test_a_pattern_with_no_answer_exits_one(array $arguments, string $message): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', ...$arguments]);

        $this->assertSame(1, $exitCode);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString($message, $stderr);

        [$exitCode, $stdout] = $this->runRegex(['generate', ...$arguments, '--format=json']);
        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exitCode);
        $this->assertIsArray($document);
        $this->assertSame('pattern', $document['stage']);
        $this->assertIsString($document['error']);
        $this->assertStringContainsString($message, (string) $document['error']);
    }

    /**
     * @return iterable<string, array{arguments: list<string>, message: non-empty-string}>
     */
    public static function providePatternsWithNoAnswer(): iterable
    {
        yield 'a pattern that does not parse' => ['arguments' => ['/(/'], 'message' => 'Expected ) at end of input'];
        yield 'a pattern past a limit of the parser' => ['arguments' => ['/'.str_repeat('a', 100001).'/'], 'message' => 'exceeds the maximum length'];
        yield 'a pattern that matches nothing' => ['arguments' => ['/a^b/'], 'message' => 'No sample matching /a^b/ was found'];
        yield 'an invalid pattern' => ['arguments' => ['/(?1)a/'], 'message' => 'No sample matching /(?1)a/ can be drawn'];
        yield 'fewer samples than asked for' => ['arguments' => ['/^(?:yes|no)$/', '--count=3'], 'message' => 'Only 2 different samples matching /^(?:yes|no)$/ were found, 3 were asked for.'];
        yield 'a length no match has' => ['arguments' => ['/^abc$/', '--min-length=5'], 'message' => 'its matches hold 3 bytes'];
        yield 'a pattern that matches every string' => ['arguments' => ['/.*/s', '--near-miss'], 'message' => 'it matches every string'];
        yield 'no near miss of the length' => ['arguments' => ['/^a?$/', '--near-miss', '--count=4', '--max-length=0'], 'message' => 'it matches every string'];
        yield 'the longest fewest, which no match of the pattern holds' => ['arguments' => ['/^abc$/', '--min-length=1048576'], 'message' => 'No sample of /^abc$/ holding 1048576 bytes or more can be drawn: its matches hold 3 bytes.'];
        yield 'a fewest the characters of the pattern take too many bytes for' => ['arguments' => ['/^é+$/u', '--min-length=600000'], 'message' => 'The fewest a sample of /^é+$/u holds cannot pass the 1048576 bytes of the longest sample drawn: 600000 characters were asked for, 1200000 bytes or more.'];
        yield 'a length no match has, the most the largest integer' => ['arguments' => ['/^abc$/', '--min-length=5', '--max-length=9223372036854775807'], 'message' => 'No sample of /^abc$/ holding 5 to 1048576 bytes can be drawn: its matches hold 3 bytes.'];
        yield 'fewer near misses than asked for' => ['arguments' => ['/^[ab]?$/', '--near-miss', '--count=400', '--max-length=1', '--seed=1'], 'message' => ' different near misses of /^[ab]?$/ were found, 400 were asked for.'];
    }

    /**
     * A command line the command cannot use exits 2, with the usage.
     *
     * @param list<string>     $arguments
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('provideUnusableCommandLines')]
    public function test_a_command_line_it_cannot_use_exits_two(array $arguments, string $message): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', ...$arguments]);

        $this->assertSame(2, $exitCode);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString($message, $stderr);
        $this->assertStringContainsString('Usage: regex generate <pattern>', $stderr);

        [$exitCode, $stdout] = $this->runRegex(['generate', ...$arguments, '--json']);
        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(2, $exitCode);
        $this->assertIsArray($document);
        $this->assertSame('usage', $document['stage']);
    }

    /**
     * @return iterable<string, array{arguments: list<string>, message: non-empty-string}>
     */
    public static function provideUnusableCommandLines(): iterable
    {
        yield 'no pattern' => ['arguments' => [], 'message' => 'Error: '];
        yield 'an option it does not have' => ['arguments' => ['/a/', '--lines'], 'message' => 'Error: '];
        yield 'a count of none' => ['arguments' => ['/a/', '--count=0'], 'message' => 'The --count value must be a positive integer.'];
        yield 'a count that is no number' => ['arguments' => ['/a/', '--count=many'], 'message' => 'The --count value must be a positive integer.'];
        yield 'a seed that is no number' => ['arguments' => ['/a/', '--seed=x'], 'message' => 'The --seed value must be an integer.'];
        yield 'a negative length' => ['arguments' => ['/a/', '--min-length=-1'], 'message' => 'The --min-length value must be an integer of 0 or more.'];
        yield 'a length that is no number' => ['arguments' => ['/a/', '--max-length=long'], 'message' => 'The --max-length value must be an integer of 0 or more.'];
        yield 'a number no integer holds' => ['arguments' => ['/a/', '--count=99999999999999999999'], 'message' => 'The --count value must be a positive integer.'];
        yield 'the most below the fewest' => ['arguments' => ['/a/', '--min-length=5', '--max-length=3'], 'message' => 'The --max-length value cannot be below the --min-length value.'];
        yield 'a fewest one past the longest string' => ['arguments' => ['/^a+$/', '--min-length=1048577'], 'message' => 'The --min-length value cannot pass 1048576, the bytes of the longest string drawn.'];
        yield 'a fewest no sample reaches' => ['arguments' => ['/a/', '--min-length=9223372036854775807'], 'message' => 'The --min-length value cannot pass 1048576, the bytes of the longest string drawn.'];
        yield 'a fewest no near miss reaches' => ['arguments' => ['/a/', '--min-length=9223372036854775807', '--near-miss'], 'message' => 'The --min-length value cannot pass 1048576, the bytes of the longest string drawn.'];
        yield 'a fewest past the longest string, of a pattern that does not parse' => ['arguments' => ['/(/', '--min-length=1048577'], 'message' => 'The --min-length value cannot pass 1048576, the bytes of the longest string drawn.'];
        yield 'an option without its value' => ['arguments' => ['/a/', '--seed'], 'message' => 'Error: '];
        yield 'a count with a sign before it' => ['arguments' => ['/a/', '--count=+2'], 'message' => 'The --count value must be a positive integer.'];
        yield 'a count with a space before it' => ['arguments' => ['/a/', '--count= 2'], 'message' => 'The --count value must be a positive integer.'];
        yield 'a count with zeros before it' => ['arguments' => ['/a/', '--count=02'], 'message' => 'The --count value must be a positive integer.'];
        yield 'a seed with a plus sign' => ['arguments' => ['/a/', '--seed=+7'], 'message' => 'The --seed value must be an integer.'];
        yield 'a seed past the integers' => ['arguments' => ['/a/', '--seed=-9223372036854775809'], 'message' => 'The --seed value must be an integer.'];
        yield 'a seed that is a sign alone' => ['arguments' => ['/a/', '--seed=-'], 'message' => 'The --seed value must be an integer.'];
        yield 'a length with a sign before it' => ['arguments' => ['/a/', '--max-length=+3'], 'message' => 'The --max-length value must be an integer of 0 or more.'];
        yield 'a length that is a negative zero' => ['arguments' => ['/a/', '--min-length=-0'], 'message' => 'The --min-length value must be an integer of 0 or more.'];
    }

    /**
     * The fewest the command takes is the fewest the library takes: the
     * bytes of the longest sample it draws. One past it is the caller's
     * mistake for both, and the number itself is judged with the pattern.
     */
    #[Test]
    public function test_the_fewest_the_command_takes_is_the_fewest_the_library_takes(): void
    {
        try {
            (new SampleGenerator())->generate('/^abc$/', 1048577);
            $this->fail('A fewest past the longest sample was taken.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateInvalidLength, $exception->errorCode);
            $this->assertSame('The fewest a sample of /^abc$/ holds cannot pass 1048576, the bytes of the longest sample drawn: 1048577 was asked for.', $exception->getMessage());
        }

        try {
            (new SampleGenerator())->generate('/^abc$/', 1048576);
            $this->fail('A sample of three bytes holds no 1,048,576.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
        }

        [$exitCode, , $stderr] = $this->runRegex(['generate', '/^abc$/', '--min-length=1048577']);
        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('The --min-length value cannot pass 1048576, the bytes of the longest string drawn.', $stderr);

        [$exitCode, , $stderr] = $this->runRegex(['generate', '/^abc$/', '--min-length=1048576']);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('its matches hold 3 bytes', $stderr);
    }

    /**
     * A seed is any integer, a negative one and the two ends included.
     */
    #[Test]
    public function test_a_seed_is_any_integer(): void
    {
        foreach (['-3', '0', (string) \PHP_INT_MIN, (string) \PHP_INT_MAX] as $seed) {
            $first = $this->runRegex(['generate', '/^[a-z]{6}\d{2}$/', '--seed='.$seed]);

            $this->assertSame(0, $first[0], $first[2]);
            $this->assertSame($first, $this->runRegex(['generate', '/^[a-z]{6}\d{2}$/', '--seed='.$seed]));
        }
    }

    #[Test]
    public function test_a_format_it_does_not_have_exits_two(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['generate', '/a/', '--format=xml']);

        $this->assertSame(2, $exitCode);
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('Invalid value for --format. Use console or json.', $stderr);
    }

    /**
     * The pattern is read for the target the command line names, as every
     * command reads its pattern, and the document says which.
     */
    #[Test]
    public function test_the_pattern_is_read_for_the_target_named(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runRegex(['--php-version=8.2', 'generate', '/^\d{4}$/', '--seed=1', '--json']);

        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertIsArray($document);
        $this->assertIsArray($document['target']);
        $this->assertIsString($document['target']['php']);
        $this->assertStringStartsWith('8.2', $document['target']['php']);
        $this->assertIsArray($document['samples']);
        $this->assertIsString($document['samples'][0]);
        $this->assertSame(1, preg_match('/^\d{4}$/', $document['samples'][0]));

        // A target the library does not judge is refused as every command refuses it.
        [$exitCode] = $this->runRegex(['--php-version=5.6', 'generate', '/^\d{4}$/']);
        $this->assertSame(2, $exitCode);
    }

    #[Test]
    public function test_the_help_lists_the_command_and_its_options(): void
    {
        [$exitCode, $stdout] = $this->runRegex(['help', 'generate']);

        $this->assertSame(0, $exitCode);
        foreach (['--count', '--seed', '--min-length', '--max-length', '--near-miss', '--format'] as $option) {
            $this->assertStringContainsString($option, $stdout);
        }
        $this->assertStringContainsString((new GenerateCommand())->getDescription(), $stdout);

        [, $list] = $this->runRegex(['help']);
        $this->assertStringContainsString('generate', $list);
    }
}
