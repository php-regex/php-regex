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

namespace PHPRegex\Tests\Unit\Support;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Tests\Support\CharacterTablesReset;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The tables a test gives CharacterTables are set back once it ends: a
 * name it gave tables is free again, a name that held tables before holds
 * them again, and the next test finds the tables as the test before found
 * them.
 */
final class CharacterTablesResetTest extends TestCase
{
    /**
     * A name no machine sets, free when the test starts.
     */
    private const GIVEN = 'xx_XX.SETBACK';

    /**
     * A name no machine sets, given tables before the snapshot.
     */
    private const HELD = 'xx_XX.HELDBEFORE';

    #[Test]
    public function test_restore_frees_a_name_the_test_gave_tables(): void
    {
        $reset = new CharacterTablesReset();
        $reset->snapshot();
        CharacterTables::useTables(self::GIVEN, self::cases());

        $reset->restore();

        $this->assertArrayNotHasKey(self::GIVEN, self::tablesRead());
    }

    #[Test]
    public function test_restore_puts_back_the_tables_a_name_held_before_the_test_gave_it_others(): void
    {
        CharacterTables::useTables(self::HELD, self::cases());
        $held = CharacterTables::forLocale(self::HELD);
        $reset = new CharacterTablesReset();
        $reset->snapshot();
        CharacterTables::useTables(self::HELD, self::cases(), [], null, ['w' => [[0x30, 0x39]]]);

        $reset->restore();

        $this->assertSame($held, CharacterTables::forLocale(self::HELD));
    }

    /**
     * StaticCaches::clear() empties them once a real read has registered
     * them: the next test finds again the tables read before.
     */
    #[Test]
    public function test_restore_puts_back_the_tables_the_test_emptied(): void
    {
        CharacterTables::useTables(self::HELD, self::cases());
        $found = self::tablesRead();
        $reset = new CharacterTablesReset();
        $reset->snapshot();
        (new \ReflectionClass(CharacterTables::class))->setStaticPropertyValue('read', []);

        $reset->restore();

        $this->assertSame($found, self::tablesRead());
    }

    #[Test]
    public function test_restore_changes_nothing_without_a_snapshot(): void
    {
        $reset = new CharacterTablesReset();
        $reset->snapshot();
        $reset->restore();
        CharacterTables::useTables(self::GIVEN, self::cases());

        $reset->restore();

        $this->assertArrayHasKey(self::GIVEN, self::tablesRead());
    }

    /**
     * A test that names the starting locale back leaves macOS's tables for
     * it, where the engine had PCRE2's own: the next test finds these again.
     */
    #[Test]
    public function test_restore_has_the_engine_compile_with_its_own_tables_again(): void
    {
        $this->assertSame(0, preg_match('/^[[:alpha:]]$/', "\xAA"));
        $reset = new CharacterTablesReset();
        $reset->snapshot();
        $name = (string) setlocale(\LC_CTYPE, '0');
        foreach (['fr_FR.ISO8859-1', 'fr_FR.UTF-8', 'C.UTF-8'] as $locale) {
            setlocale(\LC_CTYPE, $locale);
        }
        setlocale(\LC_CTYPE, $name);

        $reset->restore();

        $this->assertSame(0, preg_match('/^[[:alpha:]]$/', "\xAA"));
        $this->assertContains(setlocale(\LC_CTYPE, '0'), [$name, 'C']);
    }

    /**
     * PHPUnit ends no test skipped or errored in its setUp(): the snapshot
     * taken for the next test sets back first what that one gave.
     */
    #[Test]
    public function test_a_snapshot_sets_back_first_the_tables_of_a_test_that_never_ended(): void
    {
        $reset = new CharacterTablesReset();
        $reset->snapshot();
        CharacterTables::useTables(self::GIVEN, self::cases());

        $reset->snapshot();

        $this->assertArrayNotHasKey(self::GIVEN, self::tablesRead());
    }

    /**
     * Each byte its own other case.
     */
    private static function cases(): string
    {
        $cases = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $cases .= \chr($byte);
        }

        return $cases;
    }

    /**
     * The tables CharacterTables keeps, by the locale name asked for.
     *
     * @return array<array-key, mixed>
     */
    private static function tablesRead(): array
    {
        $read = (new \ReflectionClass(CharacterTables::class))->getStaticPropertyValue('read');
        self::assertIsArray($read);

        return $read;
    }
}
