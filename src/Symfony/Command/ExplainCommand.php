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
use PHPRegex\Toolkit\Console\ExplainCommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * regex:explain, as the regex binary and the Laravel command run it.
 *
 * @internal
 */
#[AsCommand(name: ExplainCommandRunner::NAME, description: ExplainCommandRunner::DESCRIPTION)]
final class ExplainCommand extends Command
{
    public function __construct(private readonly ApplicationTarget $target = new ApplicationTarget())
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        ExplainCommandRunner::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (null !== $refused = ConsoleIo::options($input, $this->getDefinition(), $output)) {
            return $refused;
        }

        return ConsoleIo::write($output, ExplainCommandRunner::run(
            ConsoleIo::argument($input, 'pattern'),
            ConsoleIo::option($input, 'format'),
            $this->target->resolver(),
            ConsoleIo::context($output),
        ));
    }
}
