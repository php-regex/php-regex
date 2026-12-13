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

namespace PHPRegex\Tests\Unit\Corpus;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * renderProgress(), required straight from bin/corpus: when stdout is not a
 * terminal the bar cannot redraw itself in place, so it prints one line per
 * tenth of the run instead of one line per repository.
 */
final class CorpusProgressTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!\defined('CORPUS_INCLUDED')) {
            \define('CORPUS_INCLUDED', true);
        }

        require_once \dirname(__DIR__, 3).'/bin/corpus';
    }

    /**
     * @param list<int> $printed
     */
    #[Test]
    #[DataProvider('provideRuns')]
    public function test_progress_without_a_terminal_prints_one_line_per_tenth(int $total, array $printed): void
    {
        // Each line ends as the platform ends its lines, "\r\n" on Windows:
        // read as "\n", a carriage return left would be a redraw.
        $output = str_replace(\PHP_EOL, "\n", $this->run_progress($total, false));

        $this->assertSame($printed, $this->counts($output, $total), $output);
        $this->assertStringNotContainsString("\r", $output);
    }

    /**
     * @return iterable<string, array{total: int, printed: list<int>}>
     */
    public static function provideRuns(): iterable
    {
        yield 'a full corpus' => ['total' => 407, 'printed' => [0, 41, 82, 123, 163, 204, 245, 285, 326, 367, 407]];
        yield 'exactly ten repositories' => ['total' => 10, 'printed' => [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]];
        yield 'fewer repositories than tenths' => ['total' => 3, 'printed' => [0, 1, 2, 3]];
        yield 'a single repository' => ['total' => 1, 'printed' => [0, 1]];
        yield 'eleven repositories' => ['total' => 11, 'printed' => [0, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]];
    }

    #[Test]
    public function test_progress_on_a_terminal_still_redraws_every_tick(): void
    {
        $output = $this->run_progress(407, true);

        $this->assertSame(408, substr_count($output, "\r\033[2K"));
        $this->assertStringEndsWith('407/407'.\PHP_EOL, $output);
    }

    private function run_progress(int $total, bool $dynamic): string
    {
        ob_start();
        for ($current = 0; $current <= $total; $current++) {
            renderProgress($current, $total, $dynamic, $current >= $total);
        }

        return (string) ob_get_clean();
    }

    /**
     * @return list<int>
     */
    private function counts(string $output, int $total): array
    {
        preg_match_all('~ (\d+)/'.$total.'$~m', $output, $matches);

        return array_map(intval(...), $matches[1]);
    }
}
