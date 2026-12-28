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

use PHPRegex\Linter\Extraction\ConstraintsByLine;
use PHPRegex\Linter\Extraction\TargetMarkers;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A line is judged for the versions every "@regex-target" marker that covers
 * it keeps, looked up by its number.
 */
final class ConstraintsByLineTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * The lines of a source after its first, and the PHP versions kept on
     * each line of it.
     *
     * @return iterable<string, array{lines: list<string>, kept: list<string|null>}>
     */
    public static function provideSources(): iterable
    {
        yield 'no marker' => ['lines' => ['f();'], 'kept' => [null, null, null]];
        yield 'one on its line' => ['lines' => ['f();', 'f(); // @regex-target php>=8.4', 'f();'], 'kept' => [null, null, '>=8.4', null]];
        yield 'one on the next line' => ['lines' => ['// @regex-target-next-line php>=8.4', 'f();', 'f();'], 'kept' => [null, null, '>=8.4', null]];
        yield 'one on each of two lines that follow' => ['lines' => ['f(); // @regex-target php>=8.4', 'f(); // @regex-target php<8.3', 'f();'], 'kept' => [null, '>=8.4', '<8.3', null]];
        yield 'two on one line' => ['lines' => ['// @regex-target-next-line php>=8.2', 'f(); // @regex-target php<8.4', 'f();'], 'kept' => [null, null, '>=8.2 <8.4', null]];
        yield 'one that names nothing beside one that does' => ['lines' => ['// @regex-target-next-line php>=8.2', 'f(); // @regex-target yes', 'f();'], 'kept' => [null, null, '>=8.2', null]];
        yield 'one over a class and one over its method' => [
            'lines' => ['/** @regex-target php>=8.2 */', 'class A', '{', '    /** @regex-target php<8.4 */', '    function f()', '    {', '    }', '    const B = 1;', '}', 'f();'],
            'kept' => [null, null, '>=8.2', '>=8.2', '>=8.2', '>=8.2 <8.4', '>=8.2 <8.4', '>=8.2 <8.4', '>=8.2', '>=8.2', null],
        ];
        yield 'one behind the end of a statement, for its line alone' => [
            'lines' => ['/** @regex-target php>=8.2 */', 'function f() {', '} /** @regex-target php<8.4 */ function g() {', '}'],
            'kept' => [null, null, '>=8.2', '>=8.2 <8.4', null, null],
        ];
    }

    /**
     * @param list<string>      $lines
     * @param list<string|null> $kept
     */
    #[Test]
    #[DataProvider('provideSources')]
    public function test_each_line_keeps_what_the_markers_over_it_keep_together(array $lines, array $kept): void
    {
        $constraints = ConstraintsByLine::of(TargetMarkers::read("<?php\n".implode("\n", $lines)."\n"));

        $this->assertSame($kept, array_map(static fn (int $line): ?string => $constraints->at($line)?->phpConstraint(), range(1, \count($kept))));
        $this->assertNull($constraints->at(0));
        $this->assertNull($constraints->at(1_000));
    }

    /**
     * A generated file may mark each of its calls.
     */
    #[Test]
    public function test_a_marker_on_every_line_is_looked_up_in_a_time_in_line_with_their_number(): void
    {
        $this->assertLinearTime(static function (int $lines): void {
            $constraints = ConstraintsByLine::of(TargetMarkers::read("<?php\n".str_repeat("f(); // @regex-target php>=8.3\n", $lines)));
            $kept = 0;
            for ($line = 1; $line <= $lines + 2; $line++) {
                $kept += null === $constraints->at($line) ? 0 : 1;
            }
            self::assertSame($lines, $kept);
        }, 5_000, 'Lines marked');
    }
}
