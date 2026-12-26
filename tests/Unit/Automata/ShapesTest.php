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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Solver\RewriteSites;
use PHPRegex\Automata\Solver\Shapes;
use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\CaptureHir;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\ConditionalHir;
use PHPRegex\Parser\Hir\EmptyHir;
use PHPRegex\Parser\Hir\Greed;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\OpaqueHir;
use PHPRegex\Parser\Hir\Properties;
use PHPRegex\Parser\Hir\RepetitionHir;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two values have one shape where they are the same but for the positions of
 * the nodes they hold, and each object is read once however often it is
 * held or asked about.
 */
final class ShapesTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideValuesOfOneShape')]
    public function test_two_values_of_one_shape_get_one_number(mixed $left, mixed $right): void
    {
        [$left, $right] = [(object) ['held' => $left], (object) ['held' => $right]];
        $shapes = new Shapes();

        $this->assertSame($shapes->number($left), $shapes->number($right));
        $this->assertSame(Shapes::spelled($left), Shapes::spelled($right));
    }

    /**
     * @return iterable<string, array{left: mixed, right: mixed}>
     */
    public static function provideValuesOfOneShape(): iterable
    {
        yield 'a text at two places' => ['left' => new LiteralHir([97], 0, 1), 'right' => new LiteralHir([97], 4, 5)];
        yield 'one set built twice' => ['left' => new ClassHir(CharSet::range(48, 57)), 'right' => new ClassHir(CharSet::fromRanges([[53, 57], [48, 52]]), 3, 5)];
        yield 'what holds them, at other places' => ['left' => new ConcatHir([new LiteralHir([97], 0, 1), new EmptyHir(1, 1)], 0, 1), 'right' => new ConcatHir([new LiteralHir([97], 7, 8), new EmptyHir(9, 9)], 7, 9)];
        yield 'a tree at two places' => ['left' => new LiteralNode('a', 0, 1), 'right' => new LiteralNode('a', 4, 5)];
        yield 'a list of both' => ['left' => [[new LiteralHir([97], 0, 1), true]], 'right' => [[new LiteralHir([97], 4, 5), true]]];
    }

    #[Test]
    #[DataProvider('provideValuesOfTwoShapes')]
    public function test_two_values_of_two_shapes_get_two_numbers(mixed $left, mixed $right): void
    {
        [$left, $right] = [(object) ['held' => $left], (object) ['held' => $right]];
        $shapes = new Shapes();

        $this->assertNotSame($shapes->number($left), $shapes->number($right));
        $this->assertNotSame(Shapes::spelled($left), Shapes::spelled($right));
    }

    /**
     * @return iterable<string, array{left: mixed, right: mixed}>
     */
    public static function provideValuesOfTwoShapes(): iterable
    {
        $a = new LiteralHir([97]);
        yield 'two texts' => ['left' => $a, 'right' => new LiteralHir([98])];
        yield 'a text and the set of its character' => ['left' => $a, 'right' => new ClassHir(CharSet::single(97))];
        yield 'two sets of one length' => ['left' => new ClassHir(CharSet::range(48, 57)), 'right' => new ClassHir(CharSet::range(48, 58))];
        yield 'two greeds' => ['left' => new RepetitionHir($a, 0, null, Greed::Greedy), 'right' => new RepetitionHir($a, 0, null, Greed::Lazy)];
        yield 'two bounds' => ['left' => new RepetitionHir($a, 0, null, Greed::Greedy), 'right' => new RepetitionHir($a, 0, 1, Greed::Greedy)];
        yield 'two groups' => ['left' => new CaptureHir($a, 1), 'right' => new CaptureHir($a, 2)];
        yield 'a group with a name' => ['left' => new CaptureHir($a, 1), 'right' => new CaptureHir($a, 1, 'n')];
        yield 'the same parts, held otherwise' => ['left' => new ConcatHir([$a, $a]), 'right' => new AlternationHir([$a, $a])];
        yield 'the same parts, in another order' => ['left' => new ConcatHir([$a, new EmptyHir()]), 'right' => new ConcatHir([new EmptyHir(), $a])];
        yield 'one part held one level down' => ['left' => new ConcatHir([$a, $a, $a]), 'right' => new ConcatHir([$a, new ConcatHir([$a, $a])])];
        // What such a node matches is told to it, not worked out from what it holds.
        $comment = new CommentNode('c', 0, 5);
        yield 'an unread node known to match nothing' => ['left' => new OpaqueHir($comment, Properties::unknown()), 'right' => new OpaqueHir($comment, Properties::zeroWidth())];
        yield 'the groups of a condition' => ['left' => new ConditionalHir($comment, $a, $a, true), 'right' => new ConditionalHir($comment, $a, $a, true, 1)];
        yield 'a number and its digits' => ['left' => 1, 'right' => '1'];
        yield 'a number and a yes' => ['left' => 1, 'right' => true];
        yield 'nothing and an empty text' => ['left' => null, 'right' => ''];
        yield 'nothing and an empty list' => ['left' => null, 'right' => []];
        yield 'a text that spells two' => ['left' => ['a', 'b'], 'right' => ['a";s:1:"b']];
        yield 'a list and the same under names' => ['left' => ['a', 'b'], 'right' => ['x' => 'a', 'y' => 'b']];
        yield 'two texts under each other\'s name' => ['left' => ['x' => 'a', 'y' => 'b'], 'right' => ['y' => 'a', 'x' => 'b']];
        yield 'a list held one level down' => ['left' => [1, [2]], 'right' => [[1], 2]];
    }

    /**
     * A node read alone is told by its class, by what it holds besides its
     * children and by how many of those there are, not by which.
     */
    #[Test]
    public function test_a_node_alone_leaves_its_children_out(): void
    {
        [$a, $b] = [new LiteralHir([97]), new LiteralHir([98])];
        $shapes = new Shapes();

        $this->assertSame($shapes->numberAlone(new ConcatHir([$a, $a])), $shapes->numberAlone(new ConcatHir([$b, new EmptyHir()], 3, 4)));
        $this->assertSame($shapes->numberAlone(new RepetitionHir($a, 0, null, Greed::Lazy)), $shapes->numberAlone(new RepetitionHir($b, 0, null, Greed::Lazy)));

        $this->assertNotSame($shapes->numberAlone(new ConcatHir([$a, $a])), $shapes->numberAlone(new ConcatHir([$a, $a, $a])));
        $this->assertNotSame($shapes->numberAlone(new ConcatHir([$a, $a])), $shapes->numberAlone(new AlternationHir([$a, $a])));
        $this->assertNotSame($shapes->numberAlone(new RepetitionHir($a, 0, null, Greed::Lazy)), $shapes->numberAlone(new RepetitionHir($a, 0, null, Greed::Greedy)));
        $this->assertNotSame($shapes->numberAlone($a), $shapes->numberAlone($b));
        $comment = new CommentNode('c', 0, 5);
        $this->assertNotSame($shapes->numberAlone(new ConditionalHir($comment, $a, $a, true)), $shapes->numberAlone(new ConditionalHir($comment, $a, $a, false)));
        $this->assertNotSame($shapes->numberAlone(new ConditionalHir($comment, $a, $a, true)), $shapes->numberAlone(new ConditionalHir(new CommentNode('d', 0, 5), $a, $a, true)));
    }

    /**
     * The normal forms of two patterns have one number where PHP finds the
     * two alike once their positions are taken out.
     */
    #[Test]
    public function test_the_numbers_tell_apart_what_the_nodes_do(): void
    {
        $parser = RegexParser::create(['cache' => null]);
        $translator = new HirTranslator($parser->target());
        $forms = [];
        foreach (['/a/', '/(?:a)/', '/[a]/', '/ab/', '/a(?:b)/', '/(a)b/', '/(?<n>a)b/', '/\d+/', '/[0-9]+/', '/\d+?/', '/\d++/', '/(?>\d+)/', '/\d{1,}/', '/a|b/', '/[ab]/', '/(?:a|b)/', '/(?=a)b/', '/(?!a)b/', '/(?<=a)b/', '/^a/', '/\Aa/', '/^a/m', '/a\b/', '/\w\b/', '/(a)\1/', '/(a)(?1)/', '/(?(?=a)a|b)/', '/(?(?=a)a|c)/', '/(*COMMIT)a/', '/(*PRUNE)a/', '/a#c/', '/a#c/x', '/a/x'] as $pattern) {
            $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: '.$pattern);
            $forms[$pattern] = $translator->translate($parser->parse($pattern));
        }

        $shapes = new Shapes();
        $alike = 0;
        foreach ($forms as $left => $leftForm) {
            foreach ($forms as $right => $rightForm) {
                $same = self::withoutPositions($leftForm) === self::withoutPositions($rightForm);
                $this->assertSame($same, $shapes->number($leftForm) === $shapes->number($rightForm), $left.' and '.$right);
                $this->assertSame($same, Shapes::spelled($leftForm) === Shapes::spelled($rightForm), $left.' and '.$right);
                $alike += $same && $left !== $right ? 1 : 0;
            }
        }
        $this->assertGreaterThan(10, $alike);
    }

    /**
     * A set of eight hundred ranges held a thousand times is written once.
     */
    #[Test]
    public function test_a_set_held_many_times_is_read_once(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');
        $set = CharSet::fromRanges(array_map(static fn (int $n): array => [0x100 + 4 * $n, 0x101 + 4 * $n], range(0, 799)));
        $row = static fn (int $items): Hir => new ConcatHir(array_map(static fn (): Hir => new ClassHir($set), range(1, $items)));
        $counted = new RepetitionHir(new ClassHir($set), 256, 256, Greed::Greedy);
        // The first call loads the classes it needs.
        RewriteSites::between($row(2), $counted);

        $form = $row(256);
        gc_collect_cycles();
        PeakMemory::reset();
        $before = memory_get_usage();
        $sites = RewriteSites::between($form, $counted);
        $taken = memory_get_peak_usage() - $before;

        $this->assertSame([[$form, $counted, false, false]], $sites);
        $this->assertLessThan(1 << 20, $taken, \sprintf('%.1f MB.', $taken / (1 << 20)));
    }

    /**
     * Two forms that differ at their deepest place alone are read once, not
     * once more at each node around it.
     */
    #[Test]
    public function test_a_deep_form_is_compared_in_time_in_line_with_its_depth(): void
    {
        $nest = static function (int $depth, Hir $core): Hir {
            for ($level = 0; $level < $depth; $level++) {
                $core = new AlternationHir([new LiteralHir([98]), new ConcatHir([new LiteralHir([97]), $core])]);
            }

            return $core;
        };
        $reads = [];
        foreach ([15, 240] as $depth) {
            $left = $nest($depth, new LiteralHir([99]));
            $right = $nest($depth, new ClassHir(CharSet::single(99)));
            $this->assertCount(1, RewriteSites::between($left, $right));
            $reads[$depth] = static function () use ($left, $right): void {
                RewriteSites::between($left, $right);
            };
        }

        $seconds = CpuClock::leastPerRunInTurn($reads);
        $this->assertLessThan(64 * $seconds[15], $seconds[240], \sprintf('%.2f ms for 15, %.2f ms for 240.', 1e3 * $seconds[15], 1e3 * $seconds[240]));
    }

    private static function withoutPositions(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map(self::withoutPositions(...), $value);
        }

        if ($value instanceof \UnitEnum || !\is_object($value)) {
            return $value;
        }

        return [$value::class, ...array_map(self::withoutPositions(...), array_diff_key(get_object_vars($value), ['startPosition' => true, 'endPosition' => true]))];
    }
}
