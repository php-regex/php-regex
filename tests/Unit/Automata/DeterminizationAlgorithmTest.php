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

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The name of a determinization algorithm is a JSON value, in snake_case as
 * every other; the dashed spelling of the indexed construction is still
 * read where a name is typed.
 */
final class DeterminizationAlgorithmTest extends TestCase
{
    #[Test]
    public function test_each_algorithm_is_named_in_snake_case(): void
    {
        $this->assertSame(['subset', 'subset_indexed'], array_map(static fn (DeterminizationAlgorithm $algorithm): string => $algorithm->value, DeterminizationAlgorithm::cases()));
    }

    #[Test]
    #[DataProvider('provideNames')]
    public function test_a_name_resolves_to_its_algorithm(string $name, DeterminizationAlgorithm $expected): void
    {
        $this->assertSame($expected, DeterminizationAlgorithm::tryFromName($name));
    }

    /**
     * @return iterable<string, array{name: string, expected: DeterminizationAlgorithm}>
     */
    public static function provideNames(): iterable
    {
        yield 'subset' => ['name' => 'subset', 'expected' => DeterminizationAlgorithm::Subset];
        yield 'subset_indexed' => ['name' => 'subset_indexed', 'expected' => DeterminizationAlgorithm::SubsetIndexed];
        yield 'subset-indexed, with a dash' => ['name' => 'subset-indexed', 'expected' => DeterminizationAlgorithm::SubsetIndexed];
        yield 'a name in capitals' => ['name' => 'SUBSET_INDEXED', 'expected' => DeterminizationAlgorithm::SubsetIndexed];
        yield 'the dashed name in mixed case' => ['name' => 'Subset-Indexed', 'expected' => DeterminizationAlgorithm::SubsetIndexed];
        yield 'a name between spaces' => ['name' => " subset\n", 'expected' => DeterminizationAlgorithm::Subset];
    }

    #[Test]
    #[DataProvider('provideUnknownNames')]
    public function test_a_name_no_algorithm_answers_to_resolves_to_nothing(string $name): void
    {
        $this->assertNull(DeterminizationAlgorithm::tryFromName($name));
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function provideUnknownNames(): iterable
    {
        yield 'another algorithm' => ['name' => 'powerset'];
        yield 'the start of a name' => ['name' => 'subset_'];
        yield 'a space for the underscore' => ['name' => 'subset indexed'];
        yield 'the dash on the other algorithm' => ['name' => 'sub-set'];
        yield 'nothing' => ['name' => ''];
    }
}
