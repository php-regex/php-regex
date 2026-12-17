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

namespace PHPRegex\Tests\Unit\Toolkit\Console;

use PHPRegex\Toolkit\Console\CommandScreen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CommandScreenTest extends TestCase
{
    /**
     * @param non-empty-list<string> $values
     */
    #[Test]
    #[DataProvider('provideChoices')]
    public function test_choices_says_the_values_as_a_sentence_does(array $values, string $sentence): void
    {
        $this->assertSame($sentence, CommandScreen::choices($values));
    }

    /**
     * @return iterable<string, array{values: non-empty-list<string>, sentence: string}>
     */
    public static function provideChoices(): iterable
    {
        yield 'one value' => ['values' => ['json'], 'sentence' => 'json'];
        yield 'two values' => ['values' => ['console', 'json'], 'sentence' => 'console or json'];
        yield 'three values' => ['values' => ['console', 'html', 'json'], 'sentence' => 'console, html or json'];
    }

    #[Test]
    public function test_an_invalid_value_names_the_option_the_value_and_the_choices(): void
    {
        $this->assertSame(
            "Invalid value for --format: 'xml'. Use console or json.",
            CommandScreen::invalidValue('format', 'xml', CommandScreen::choices(['console', 'json'])),
        );
    }
}
