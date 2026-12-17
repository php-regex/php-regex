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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\Command\CompareCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "regex compare --determinizer" names the indexed construction in
 * snake_case, as DeterminizationAlgorithm does, and still reads it with a
 * dash.
 */
final class CompareDeterminizerNameTest extends TestCase
{
    #[Test]
    #[DataProvider('provideIndexedNames')]
    public function test_the_indexed_determinizer_answers_to_its_name_and_to_the_dashed_one(string $name): void
    {
        $this->assertSame(1, preg_match('/^(?:[a-z]+)$/', 'edit'));
        $this->assertSame(1, preg_match('/^(?:edit)$/', 'edit'));

        [$exitCode, $display] = self::compare(['--determinizer='.$name]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Conflict detected!', $display);
        $this->assertStringContainsString('subset_indexed', $display);
        $this->assertStringNotContainsString('subset-indexed', $display);
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function provideIndexedNames(): iterable
    {
        yield 'subset_indexed' => ['name' => 'subset_indexed'];
        yield 'subset-indexed, with a dash' => ['name' => 'subset-indexed'];
        yield 'the dashed name in capitals' => ['name' => 'SUBSET-INDEXED'];
    }

    #[Test]
    public function test_the_indexed_determinizer_is_the_default(): void
    {
        [$exitCode, $display] = self::compare();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('subset_indexed', $display);
    }

    #[Test]
    public function test_an_unknown_determinizer_names_the_two_algorithms(): void
    {
        [$exitCode, $display] = self::compare(['--determinizer=powerset']);

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString("Invalid value for --determinizer: 'powerset'. Use subset or subset_indexed.", $display);
    }

    #[Test]
    public function test_the_help_names_the_indexed_determinizer_in_snake_case(): void
    {
        $usage = CompareCommand::options()->usage;

        $this->assertStringContainsString('[--determinizer subset|subset_indexed]', $usage);
        $this->assertStringNotContainsString('subset-indexed', $usage);
    }

    /**
     * @param list<string> $options
     *
     * @return array{int, string}
     */
    private static function compare(array $options = []): array
    {
        $output = OutputFactory::create();
        $input = new Input('compare', ['/[a-z]+/', '/edit/', ...$options], new GlobalOptions(false, false, false, true, null, null), []);

        ob_start();

        try {
            $exitCode = (new CompareCommand())->run($input, $output);
        } finally {
            $display = (string) ob_get_clean();
        }

        return [$exitCode, $display.OutputFactory::errors($output)];
    }
}
