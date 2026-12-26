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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The declarations of a library file are read in the memory its budget
 * counts: a generated map of names, the densest source a library ships, was
 * held twice, as the arrays of the tokenizer and as objects, and a file the
 * budget let through ended the run in a fatal error, which nothing catches.
 * Each case runs in a PHP of its own, which that error would stop.
 */
final class LibraryFileMemoryTest extends TestCase
{
    use TemporaryProject;

    #[Test]
    #[DataProvider('provideLines')]
    public function test_a_generated_map_is_read_in_the_default_memory_limit(int $lines): void
    {
        $this->assertSame([1, 1], [preg_match('/one/', 'one'), preg_match('/two/', 'two')]);
        $project = $this->makeProject([
            'app/caller.php' => "<?php\npreg_match('/one/', 'x');\ngrep('/two/');\n",
            'vendor/map.php' => "<?php\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(#[RegexPattern] string \$p) {}\nreturn [".str_repeat("A::B => C::D,\n", $lines)."];\n",
        ]);
        $code = \sprintf(
            'require %s; echo json_encode(array_column((new \%s(new \%s()))->extract([%s], ["vendor"], vendorPaths: [%s]), "pattern"));',
            var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true),
            PatternExtractor::class,
            TokenBasedExtractionStrategy::class,
            var_export($project.'/app', true),
            var_export($project.'/vendor', true),
        );

        $process = proc_open([\PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), 'No fatal error: '.$err.$out);
        $this->assertSame('["\/one\/","\/two\/"]', $out);
    }

    /**
     * @return iterable<string, array{lines: int}>
     */
    public static function provideLines(): iterable
    {
        yield '420 KB' => ['lines' => 30_000];
        yield '560 KB' => ['lines' => 40_000];
    }
}
