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

namespace PHPRegex\Tests\Unit\Parser\Engine;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CharacterTables keeps the tables a test gives through useTables() for
 * the whole process: a test that gives them under a name would hand them
 * to the tests after it, whichever the random order picks, and several
 * tests give other tables under one name. The suite sets them back once
 * each test ends.
 */
final class CharacterTablesIsolationTest extends TestCase
{
    use PhpUnitForwardCompat;

    /**
     * A name no machine sets: only tables given answer it.
     */
    private const GIVEN = 'xx_XX.ISOLATED';

    #[Test]
    public function test_a_test_gives_tables_under_a_name_no_machine_sets(): void
    {
        $cases = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $cases .= \chr($byte);
        }

        CharacterTables::useTables(self::GIVEN, $cases, [], null, ['w' => [[0x30, 0x39]]]);

        $this->assertSame([[0x30, 0x39]], CharacterTables::forLocale(self::GIVEN)->bytesOf('w'));
    }

    #[Test]
    #[Depends('test_a_test_gives_tables_under_a_name_no_machine_sets')]
    public function test_the_next_test_starts_without_the_tables_the_test_before_gave(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"'.self::GIVEN.'"');

        CharacterTables::forLocale(self::GIVEN);
    }
}
