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

use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `regex help <command>` and `regex <command> --help` print one page, which
 * describes the command as the command describes itself.
 */
final class HelpPagesTest extends TestCase
{
    use RunsRegexCli;

    #[Test]
    #[DataProvider('provideCommands')]
    public function test_help_and_the_help_option_print_the_same_page(string $command, string $description): void
    {
        [$exitCode, $page] = $this->runRegex(['help', $command]);
        [$optionExitCode, $optionPage] = $this->runRegex([$command, '--help']);

        $this->assertSame(0, $exitCode);
        $this->assertSame(0, $optionExitCode);
        $this->assertSame($optionPage, $page);
        $this->assertStringContainsString("Description:\n  {$description}\n", $page);
    }

    #[Test]
    #[DataProvider('provideCommands')]
    public function test_the_summary_of_help_describes_each_command_as_it_describes_itself(string $command, string $description): void
    {
        [$exitCode, $summary] = $this->runRegex(['help']);

        $this->assertSame(0, $exitCode);
        $this->assertMatchesRegularExpression('/^  '.preg_quote($command, '/').' +'.preg_quote($description, '/').'$/m', $summary);
    }

    /**
     * @return iterable<string, array{command: string, description: string}>
     */
    public static function provideCommands(): iterable
    {
        foreach (ApplicationFactory::create(OutputFactory::create())->registeredCommands() as $command) {
            yield $command->getName() => ['command' => $command->getName(), 'description' => $command->getDescription()];
        }
    }
}
