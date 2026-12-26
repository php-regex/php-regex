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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\CharactersOfASet;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The characters of a set are those the engine finds in it: a set it
 * refuses, as a property of another release, has none that are known.
 */
final class CharactersOfASetTest extends TestCase
{
    #[Test]
    public function test_a_set_the_engine_refuses_gives_no_character_and_no_answer(): void
    {
        $this->assertFalse(EngineProbe::compiles('/\p{NoSuchScript}/u'), 'Oracle: PCRE2 has no such property.');

        $characters = new CharactersOfASet(new PcreEngine());
        $this->assertSame([], $characters->heldBy('\p{NoSuchScript}', true));
        $this->assertFalse($characters->holdsNothing('\p{NoSuchScript}', '', 'u', true), 'Not known to be empty.');
    }

    #[Test]
    public function test_a_set_is_empty_where_the_engine_finds_nothing_in_it(): void
    {
        $this->assertSame([0, 1], [preg_match('/[^\x{0}-\x{10FFFF}]/u', 'a'), preg_match('/[^\x{0}-\x{10FFFE}]/u', "\u{10FFFF}")]);

        $characters = new CharactersOfASet(new PcreEngine());
        $this->assertTrue($characters->holdsNothing('[^\x{0}-\x{10FFFF}]', '', 'u', true));
        $this->assertFalse($characters->holdsNothing('[^\x{0}-\x{10FFFE}]', '', 'u', true));
        $this->assertSame(["\u{10FFFF}"], $characters->heldBy('[^\x{0}-\x{10FFFE}]', true));
    }
}
