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

namespace PHPRegex\Symfony\Command;

use PHPRegex\Toolkit\Console\CompareCommandRunner;
use PHPRegex\Toolkit\Console\ConsoleIo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * regex:compare, as the regex binary and the Laravel command run it; the
 * algorithms default to php_regex.automata.
 *
 * @internal
 */
#[AsCommand(name: CompareCommandRunner::NAME, description: CompareCommandRunner::DESCRIPTION)]
final class CompareCommand extends Command
{
    public function __construct(
        private readonly ApplicationTarget $target = new ApplicationTarget(),
        private readonly string $defaultMinimizer = 'hopcroft',
        private readonly string $defaultDeterminizer = 'subset_indexed',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        CompareCommandRunner::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (null !== $refused = ConsoleIo::options($input, $this->getDefinition(), $output)) {
            return $refused;
        }

        return ConsoleIo::write($output, CompareCommandRunner::run(
            ConsoleIo::argument($input, 'pattern1'),
            ConsoleIo::argument($input, 'pattern2'),
            ConsoleIo::option($input, 'method'),
            ConsoleIo::option($input, 'minimizer'),
            ConsoleIo::option($input, 'determinizer'),
            ConsoleIo::option($input, 'format'),
            $this->target->resolver(),
            ConsoleIo::context($output),
            $this->defaultMinimizer,
            $this->defaultDeterminizer,
        ));
    }
}
