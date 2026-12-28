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

use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\ConstraintsByLine;
use PHPRegex\Linter\Extraction\TargetMarker;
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
     * A marker over an item of an array covers the ones after it, up to the
     * end of the statement: the branches of all of them meet on the last
     * line, where they are one range.
     */
    #[Test]
    public function test_ranges_that_overlap_are_kept_as_one(): void
    {
        $constraints = ConstraintsByLine::of(TargetMarkers::read("<?php\n\$p = [\n".str_repeat("/** @regex-target php ^8.1 || ^8.2 || >=9.0 <9.2 */ 'k',\n", 10)."];\n"));

        $this->assertSame([null, [[80100, 90200]], [[80100, 90200]], null], [$constraints->at(2)?->php, $constraints->at(3)?->php, $constraints->at(12)?->php, $constraints->at(14)?->php]);
    }

    /**
     * What a statement keeps goes with the statements that stand in it, and
     * a statement that starts where others end outlives them.
     */
    #[Test]
    public function test_a_statement_that_starts_on_the_line_others_end_on_keeps_its_own(): void
    {
        $lines = ['/** @regex-target php>=8.1 */', 'function f() {', '/** @regex-target php<8.6 */', 'if (a()) {', '/** @regex-target php>=8.2 */', 'if (b()) {', '} } } /** @regex-target php<8.4 */ g(', '1', ');'];
        $constraints = ConstraintsByLine::of(TargetMarkers::read("<?php\n".implode("\n", $lines)."\n"));

        $this->assertSame(
            [null, null, '>=8.1', '>=8.1', '>=8.1 <8.6', '>=8.1 <8.6', '>=8.2 <8.6', '>=8.2 <8.4', null, null],
            array_map(static fn (int $line): ?string => $constraints->at($line)?->phpConstraint(), range(1, 10)),
        );
    }

    /**
     * Spans that meet with neither in the other are kept apart: the one that
     * ends first leaves the other what it keeps alone.
     */
    #[Test]
    public function test_spans_that_meet_keep_their_own_past_the_end_of_the_other(): void
    {
        $markers = [];
        foreach ([[2, 5, '>=8.1'], [3, 4, '>=8.2'], [4, 8, '<8.6'], [4, 6, '>=8.3']] as [$first, $last, $version]) {
            $markers[] = new TargetMarker('@regex-target', $first, $first, $last, 'php'.$version, TargetConstraint::fromMarker('php'.$version), null, 0);
        }
        $constraints = ConstraintsByLine::of($markers);

        $this->assertSame(
            [null, '>=8.1', '>=8.2', '>=8.3 <8.6', '>=8.3 <8.6', '>=8.3 <8.6', '<8.6', '<8.6', null],
            array_map(static fn (int $line): ?string => $constraints->at($line)?->phpConstraint(), range(1, 9)),
        );
    }

    /**
     * @return iterable<string, array{source: \Closure(int): string}>
     */
    public static function provideStatementsThatHoldOthers(): iterable
    {
        yield 'the items of an array' => ['source' => static fn (int $markers): string => "<?php\n\$p = [\n".str_repeat("/** @regex-target php>=8.2 */ 'k',\n", $markers)."];\n"];
        yield 'blocks in blocks' => ['source' => static fn (int $markers): string => "<?php\n".str_repeat("/** @regex-target php>=8.2 */\nif (f()) {\n", $markers).str_repeat("}\n", $markers)];
    }

    /**
     * Each marker covers what the ones after it do.
     *
     * @param \Closure(int): string $source
     */
    #[Test]
    #[DataProvider('provideStatementsThatHoldOthers')]
    public function test_markers_over_statements_that_hold_others_are_read_in_a_time_in_line_with_their_number(\Closure $source): void
    {
        $this->assertLinearTime(static function (int $markers) use ($source): void {
            $constraints = ConstraintsByLine::of(TargetMarkers::read($source($markers)));
            self::assertSame('>=8.2', $constraints->at($markers)?->phpConstraint());
        }, 2_000, 'Markers over statements that hold others');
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
