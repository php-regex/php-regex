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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Cli\Command\CommandInterface;
use PHPRegex\Cli\Command\HelpCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HelpCoversEveryCommandTest extends TestCase
{
    #[Test]
    public function test_the_summary_lists_every_command_the_cli_can_run(): void
    {
        $listing = $this->render([]);

        foreach ($this->commands() as $command) {
            $this->assertStringContainsString($command->getName(), $listing);
            $this->assertStringContainsString(
                $command->getDescription(),
                $listing,
                \sprintf('The summary does not describe "%s" the way the command does.', $command->getName()),
            );
        }
    }

    #[Test]
    public function test_every_command_has_its_own_help_page(): void
    {
        foreach ($this->commands() as $command) {
            $page = $this->render([$command->getName()]);

            $this->assertStringNotContainsString(
                'Unknown command',
                $page,
                \sprintf('"help %s" has nothing to show.', $command->getName()),
            );
            $this->assertStringContainsString($command->getDescription(), $page);
        }
    }

    /**
     * Every command that reads a pattern takes its target from
     * --php-version, --pcre-version and --locale: its help page lists them.
     */
    #[Test]
    #[DataProvider('providePatternCommands')]
    public function test_the_help_of_a_pattern_command_lists_the_target_options(string $command): void
    {
        $page = $this->render([$command]);

        foreach (['--php-version <ver>', '--pcre-version <ver>', '--locale <name>'] as $option) {
            $this->assertStringContainsString($option, $page, \sprintf('"help %s" does not list %s.', $command, $option));
        }
    }

    /**
     * @return iterable<string, array{command: string}>
     */
    public static function providePatternCommands(): iterable
    {
        foreach (['analyze', 'compare', 'debug', 'diagram', 'explain', 'format', 'generate', 'graph', 'highlight', 'parse', 'redos', 'transpile', 'validate'] as $command) {
            yield $command => ['command' => $command];
        }
    }

    /**
     * @return array<int, CommandInterface>
     */
    private function commands(): array
    {
        return ApplicationFactory::create(OutputFactory::create())->registeredCommands();
    }

    /**
     * @param array<int, string> $args
     */
    private function render(array $args): string
    {
        $help = (new HelpCommand())->withCommands($this->commands());
        $output = OutputFactory::create();

        ob_start();
        $help->run(new Input('help', $args, new GlobalOptions(false, null, false, false, null, null), []), $output);

        return (string) ob_get_clean();
    }
}
