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

use PHPRegex\Linter\Extraction\ProjectConstants;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\PatternUse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The parallel lint hands what each worker read back to its parent
 * serialized: the constants of every file, then the occurrences of every
 * pattern. Read back, an object of many properties took five times the
 * memory of the original, and a run with --jobs ran out of a memory
 * limit the same run in one process kept within.
 */
final class WorkerResultMemoryTest extends TestCase
{
    /**
     * @return iterable<string, array{make: \Closure(): mixed}>
     */
    public static function provideWorkerResults(): iterable
    {
        yield 'the constants a file declares' => ['make' => static function (): array {
            $source = "<?php\nnamespace App;\nfinal class Patterns\n{\n";
            for ($i = 0; $i < 500; $i++) {
                $source .= \sprintf("    public const P%d = '/^item%d-[a-z]+$/';\n    public const Q%1\$d = self::P%1\$d . 'x';\n", $i, $i);
            }

            return ProjectConstants::scan($source."}\n", '/srv/app/src/Patterns.php');
        }];

        yield 'the occurrences of the patterns' => ['make' => static fn (): array => array_map(
            static fn (int $i): PatternOccurrence => new PatternOccurrence(
                '/^item'.$i.'-[a-z]+$/',
                '/srv/app/src/Controller/Item'.$i.'Controller.php',
                $i,
                'preg_match()',
                column: 5,
                fileOffset: 100 * $i,
                use: PatternUse::Match,
            ),
            range(1, 500),
        )];
    }

    /**
     * @param \Closure(): mixed $make
     */
    #[Test]
    #[DataProvider('provideWorkerResults')]
    public function test_a_worker_result_read_back_takes_about_the_memory_of_the_original(\Closure $make): void
    {
        // A first run loads the classes, and what earlier tests left is
        // collected before the measure: collected during it, it made the
        // original look smaller than nothing.
        $make();
        gc_collect_cycles();
        $before = memory_get_usage();
        $original = $make();
        gc_collect_cycles();
        $built = memory_get_usage() - $before;

        $serialized = serialize($original);
        $before = memory_get_usage();
        $copy = unserialize($serialized);
        $read = memory_get_usage() - $before;

        // Not on serialize(), which writes the two through the code under test.
        $this->assertSame(var_export($original, true), var_export($copy, true), 'The copy holds what the original holds.');
        $this->assertGreaterThan(0, $built, 'The original takes memory.');
        $this->assertLessThan(1.5 * $built, $read, \sprintf('The copy takes %d bytes, the original %d.', $read, $built));
    }
}
