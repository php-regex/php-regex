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

namespace PHPRegex\Laravel\Command;

use Illuminate\Console\Command;
use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPRegex\Toolkit\Console\ExplainCommandRunner;

/**
 * regex:explain, as the regex binary and the Symfony command run it.
 *
 * @internal
 */
final class ExplainCommand extends Command
{
    /**
     * @var string
     */
    protected $name = ExplainCommandRunner::NAME;

    /**
     * Set again here: Laravel 10 sets them after configure().
     *
     * @var string
     */
    protected $description = ExplainCommandRunner::DESCRIPTION;

    /**
     * @var string
     */
    protected $help = ExplainCommandRunner::HELP;

    public function handle(): int
    {
        if (null !== $refused = ConsoleIo::options($this->input, $this->getDefinition(), $this->output->getOutput())) {
            return $refused;
        }

        return ConsoleIo::write($this->output->getOutput(), ExplainCommandRunner::run(
            ConsoleIo::argument($this->input, 'pattern'),
            ConsoleIo::option($this->input, 'format'),
            ApplicationTarget::resolver($this->laravel),
            ConsoleIo::context($this->output->getOutput()),
        ));
    }

    protected function configure(): void
    {
        ExplainCommandRunner::configure($this);
    }
}
