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

use PHPRegex\Automata\Transform\ZeroRepeatReading;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The group repeated no time that moves where a match may start is read
 * once for each tree, and kept as long as something holds the tree.
 */
final class ZeroRepeatReadingTest extends TestCase
{
    /**
     * A tree whose root is the group it reads goes when nothing holds it any
     * longer, on PHP 8.1 and 8.2 too, where a WeakMap holds its values.
     */
    #[Test]
    public function test_a_tree_read_as_its_own_repeat_goes_when_nothing_holds_it(): void
    {
        $tree = RegexParser::create(['cache' => null])->parse('/(?:x|^){0}/')->pattern;
        $this->assertSame($tree, ZeroRepeatReading::repeatMovingTheStart($tree));
        $this->assertSame($tree, ZeroRepeatReading::repeatMovingTheStart($tree), 'Read again, the tree is the same repeat.');

        $kept = \WeakReference::create($tree);
        unset($tree);

        $this->assertNull($kept->get());
    }

    /**
     * A tree whose group moves nothing reads as none, read again too.
     */
    #[Test]
    public function test_a_tree_whose_zero_repeat_moves_nothing_reads_as_none(): void
    {
        $tree = RegexParser::create(['cache' => null])->parse('/(?:x|y){0}a/')->pattern;

        $this->assertNull(ZeroRepeatReading::repeatMovingTheStart($tree));
        $this->assertNull(ZeroRepeatReading::repeatMovingTheStart($tree), 'Read again.');
    }
}
