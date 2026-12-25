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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PhpParser\ParserFactory;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\Source\PatternSourceContext;
use PHPRegex\Linter\Source\TwigTemplatePatternSource;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A file larger than memory_limit leaves room for is judged by its size,
 * before a byte of it is read: a fatal error cannot be caught, and it would
 * take the results of every other file with it. Each case runs in a PHP of
 * its own, which the fatal error would stop.
 */
final class OversizedFileTest extends TestCase
{
    use TemporaryProject;

    /**
     * @return iterable<string, array{name: string, extract: string}>
     */
    public static function provideReaders(): iterable
    {
        yield 'a PHP file, read with the tokenizer' => ['name' => 'a.php', 'extract' => '(new \\'.TokenBasedExtractionStrategy::class.'())->extract([$file])'];
        yield 'a PHP file, read with nikic/php-parser' => ['name' => 'a.php', 'extract' => '(new \\'.PhpParserExtractionStrategy::class.'())->extract([$file])'];
        yield 'a Twig template' => ['name' => 'a.twig', 'extract' => '(new \\'.TwigTemplatePatternSource::class.'())->extract(new \\'.PatternSourceContext::class.'([$file], []))'];
    }

    #[Test]
    #[DataProvider('provideReaders')]
    public function test_a_file_larger_than_the_memory_left_is_reported_not_fatal(string $name, string $extract): void
    {
        // A sparse file: its size alone counts.
        [$exit, $out, $err] = $this->extractUnder('32M', $name, 'ftruncate($handle, 64 * 1024 * 1024);', $extract);

        $this->assertSame(0, $exit, 'No fatal error: '.$err.$out);
        $this->assertSame('[["","Not linted: reading this file needs about 128 MB, more than memory_limit leaves. Raise memory_limit, or exclude the file."]]', $out);
    }

    /**
     * What a template takes grows with the patterns it holds, up to fifty
     * times its size; one that holds none takes its size, and is read.
     */
    #[Test]
    public function test_a_template_is_refused_for_the_patterns_it_may_hold_alone(): void
    {
        $extract = '(new \\'.TwigTemplatePatternSource::class.'())->extract(new \\'.PatternSourceContext::class.'([$file], []))';

        [$exit, $out, $err] = $this->extractUnder('32M', 'a.twig', 'fwrite($handle, str_repeat("{{x matches\'/a/\'}}", 60_000));', $extract);
        $this->assertSame(0, $exit, 'No fatal error: '.$err.$out);
        $this->assertSame('[["","Not linted: reading this file needs about 62 MB, more than memory_limit leaves. Raise memory_limit, or exclude the file."]]', $out);

        [$exit, $out, $err] = $this->extractUnder('32M', 'a.twig', 'fwrite($handle, str_repeat("<p>the text of a page</p>\n", 40_000));', $extract);
        $this->assertSame(0, $exit, 'No fatal error: '.$err.$out);
        $this->assertSame('[]', $out);
    }

    /**
     * The file is not read for the report either: SARIF gives the end of a
     * line, which only the source tells, and leaves it out here.
     */
    #[Test]
    public function test_the_report_of_a_file_too_large_does_not_read_it(): void
    {
        $project = $this->makeProject(['a.php' => '', 'b.php' => "<?php\npreg_match('/a/i', \$s);\npreg_match('/(/', \$s);\n"]);
        $handle = fopen($project.'/a.php', 'w');
        $this->assertIsResource($handle);
        ftruncate($handle, 64 * 1024 * 1024);
        fclose($handle);

        [$exit, $out, $err] = self::inPhp('64M', [\dirname(__DIR__, 4).'/bin/regex', 'lint', $project, '--format=sarif', '--jobs=1']);

        $this->assertStringNotContainsString('Fatal error', $err.$out);
        $this->assertSame(1, $exit, 'Both files hold an error: '.$err);
        $regions = [];
        foreach (JsonContract::asArray(JsonContract::at(JsonContract::decodeDocument($out), 'runs', 0, 'results')) as $result) {
            $location = JsonContract::at($result, 'locations', 0, 'physicalLocation');
            $uri = JsonContract::at($location, 'artifactLocation', 'uri');
            $this->assertIsString($uri);
            $regions[basename($uri)] = JsonContract::asArray(JsonContract::at($location, 'region'));
        }
        $this->assertSame(['a.php', 'b.php'], array_keys($regions));
        $this->assertSame(['startLine' => 1], $regions['a.php']);
        $this->assertArrayHasKey('endColumn', $regions['b.php']);
    }

    /**
     * What $extract answers for a file $write fills, in a PHP under
     * $memoryLimit: the pattern and the reason of each occurrence.
     *
     * @return array{int, string, string} the exit code, the output and the errors
     */
    private function extractUnder(string $memoryLimit, string $name, string $write, string $extract): array
    {
        $code = \sprintf(
            'require %s; require %s; $file = %s; $handle = fopen($file, "w"); %s fclose($handle); echo json_encode(array_map(static fn (object $o): array => [$o->pattern, $o->unread], %s), \JSON_UNESCAPED_SLASHES);',
            var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true),
            // nikic/php-parser comes with a tool of the suite: from where this process loads it.
            var_export(\dirname((string) (new \ReflectionClass(ParserFactory::class))->getFileName(), 5).'/autoload.php', true),
            var_export($this->makeProject([$name => '']).'/'.$name, true),
            $write,
            $extract,
        );

        return self::inPhp($memoryLimit, ['-r', $code]);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string} the exit code, the output and the errors
     */
    private static function inPhp(string $memoryLimit, array $arguments): array
    {
        $process = proc_open([\PHP_BINARY, '-d', 'memory_limit='.$memoryLimit, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
