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
use PHPRegex\Toolkit\Console\CompareCommandRunner;
use PHPRegex\Toolkit\Console\ConsoleIo;

/**
 * regex:compare, as the regex binary and the Symfony command run it; the
 * algorithms default to config php-regex.automata.
 *
 * @internal
 */
final class CompareCommand extends Command
{
    /**
     * @var string
     */
    protected $name = CompareCommandRunner::NAME;

    /**
     * Set again here: Laravel 10 sets them after configure().
     *
     * @var string
     */
    protected $description = CompareCommandRunner::DESCRIPTION;

    /**
     * @var string
     */
    protected $help = CompareCommandRunner::HELP;

    public function handle(): int
    {
        if (null !== $refused = ConsoleIo::options($this->input, $this->getDefinition(), $this->output->getOutput())) {
            return $refused;
        }

        return ConsoleIo::write($this->output->getOutput(), CompareCommandRunner::run(
            ConsoleIo::argument($this->input, 'pattern1'),
            ConsoleIo::argument($this->input, 'pattern2'),
            ConsoleIo::option($this->input, 'method'),
            ConsoleIo::option($this->input, 'minimizer'),
            ConsoleIo::option($this->input, 'determinizer'),
            ConsoleIo::option($this->input, 'format'),
            ApplicationTarget::resolver($this->laravel),
            ConsoleIo::context($this->output->getOutput()),
            self::configured('minimization_algorithm', 'hopcroft'),
            self::configured('determinization_algorithm', 'subset_indexed'),
            'config/php-regex.php',
        ));
    }

    protected function configure(): void
    {
        CompareCommandRunner::configure($this);
    }

    private static function configured(string $setting, string $default): string
    {
        $configured = config('php-regex.automata.'.$setting);

        return \is_string($configured) && '' !== $configured ? $configured : $default;
    }
}
