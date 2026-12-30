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

namespace PHPRegex\Automata\Solver;

use PHPRegex\Parser\Hir\AlternationHir;
use PHPRegex\Parser\Hir\AtomicHir;
use PHPRegex\Parser\Hir\CaptureHir;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\EmptyHir;
use PHPRegex\Parser\Hir\Hir;
use PHPRegex\Parser\Hir\LiteralHir;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\Hir\RepetitionHir;

/**
 * The shape of a normal form or of a tree: all it holds but the positions
 * of its nodes. Each shape met gets a number, so that two values are
 * compared by one number each: an object is read once,
 * whatever the number of nodes that hold it and of questions asked about
 * it. A thousand "\w" under "u" share one set of some eight hundred
 * ranges, written once, and the nodes around a change are not read again
 * at each level.
 *
 * @internal
 */
final class Shapes
{
    /**
     * The nodes whose properties are worked out from the rest of what they
     * hold, and say nothing more of them. Any other node is told its own.
     */
    private const PROPERTIES_WORKED_OUT = [
        AlternationHir::class => true,
        AtomicHir::class => true,
        CaptureHir::class => true,
        ClassHir::class => true,
        ConcatHir::class => true,
        EmptyHir::class => true,
        LiteralHir::class => true,
        LookHir::class => true,
        RepetitionHir::class => true,
    ];

    /**
     * The number of the shape of each object read.
     *
     * @var \WeakMap<object, int>
     */
    private \WeakMap $known;

    /**
     * The number of each shape, by its spelling.
     *
     * @var array<string, int>
     */
    private array $numbers = [];

    public function __construct()
    {
        $this->known = new \WeakMap();
    }

    /**
     * The number of the shape of the value: the same for two values of one
     * shape, whichever was asked about first.
     */
    public function number(object $value): int
    {
        return $this->known[$value] ??= $this->numberOf(self::spellFields($value, $this));
    }

    /**
     * The number of what the node holds besides its children and its
     * properties, and of how many children it has.
     */
    public function numberAlone(Hir $node): int
    {
        $spelling = $node::class.'*'.\count($node->children()).'{';
        foreach (get_object_vars($node) as $name => $held) {
            $child = $held instanceof Hir || (\is_array($held) && reset($held) instanceof Hir);
            if (!$child && 'properties' !== $name && 'startPosition' !== $name && 'endPosition' !== $name) {
                $spelling .= self::spell($held, $this);
            }
        }

        return $this->numberOf($spelling.'}');
    }

    /**
     * The shape of the value written out, for two values read apart from
     * each other.
     */
    public static function spelled(object $value): string
    {
        return self::spellFields($value, null);
    }

    private function numberOf(string $spelling): int
    {
        return $this->numbers[$spelling] ??= \count($this->numbers);
    }

    private static function spellFields(object $value, ?self $shapes): string
    {
        $spelling = $value::class.'{';
        $workedOut = isset(self::PROPERTIES_WORKED_OUT[$value::class]);
        foreach ((array) $value as $name => $held) {
            if ('startPosition' !== $name && 'endPosition' !== $name && ('properties' !== $name || !$workedOut)) {
                $spelling .= self::spell($held, $shapes);
            }
        }

        return $spelling.'}';
    }

    /**
     * What a field holds, written so that no two shapes are written alike:
     * an object as its number where there are numbers to give.
     */
    private static function spell(mixed $held, ?self $shapes): string
    {
        if ($held instanceof \UnitEnum) {
            return $held::class.'::'.$held->name.';';
        }

        if (\is_object($held)) {
            return null === $shapes ? self::spellFields($held, null) : $shapes->number($held).';';
        }

        if (!\is_array($held)) {
            return serialize($held);
        }

        $list = array_is_list($held);
        $spelling = $list ? '[' : '{';
        foreach ($held as $key => $value) {
            $spelling .= ($list ? '' : serialize($key)).self::spell($value, $shapes);
        }

        return $spelling.($list ? ']' : '}');
    }
}
