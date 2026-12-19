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

use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPRegex\Toolkit\Console\TranspileCommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * regex:transpile, as the regex binary and the Laravel command run it.
 *
 * @internal
 */
#[AsCommand(name: TranspileCommandRunner::NAME, description: TranspileCommandRunner::DESCRIPTION)]
final class TranspileCommand extends Command
{
    public function __construct(private readonly ApplicationTarget $target = new ApplicationTarget())
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        TranspileCommandRunner::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (null !== $refused = ConsoleIo::options($input, $this->getDefinition(), $output)) {
            return $refused;
        }

        return ConsoleIo::write($output, TranspileCommandRunner::run(
            ConsoleIo::argument($input, 'pattern'),
            ConsoleIo::option($input, 'dialect'),
            ConsoleIo::option($input, 'python-version'),
            ConsoleIo::option($input, 'rust-regex-version'),
            ConsoleIo::option($input, 'format'),
            $this->target->resolver(),
            ConsoleIo::context($output),
        ));
    }
}
