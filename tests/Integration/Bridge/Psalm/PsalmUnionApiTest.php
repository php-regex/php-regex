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

namespace PHPRegex\Tests\Integration\Bridge\Psalm;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Type;

/**
 * The plugin reads a union the same way on every Psalm it supports. Psalm
 * 7.24 deprecates Union::isSingle(), to be removed in Psalm 8, and the
 * isSingleAtomic() it names instead is not there before 7.24: whether a
 * union holds one atomic type is asked of the atomic types themselves,
 * which every Psalm the plugin supports lists.
 */
final class PsalmUnionApiTest extends TestCase
{
    #[Test]
    public function test_the_plugin_asks_no_union_whether_it_is_single(): void
    {
        $found = [];
        foreach (glob(\dirname(__DIR__, 4).'/src/Psalm/*.php') ?: [] as $file) {
            if (1 === preg_match('/->isSingle\(\)/', (string) file_get_contents($file))) {
                $found[] = basename($file);
            }
        }

        $this->assertSame([], $found, 'Union::isSingle() is deprecated from Psalm 7.24 on.');
    }

    /**
     * isSingle() reads 1|2 as one type, and getSingleAtomic() then gives
     * its first literal alone: counting the atomic types reads it as two.
     */
    #[Test]
    public function test_one_atomic_type_is_counted_on_the_atomic_types(): void
    {
        $this->assertCount(1, Type::getString()->getAtomicTypes());
        $this->assertCount(2, Type::combineUnionTypes(Type::getInt(false, 1), Type::getInt(false, 2))->getAtomicTypes());
    }
}
