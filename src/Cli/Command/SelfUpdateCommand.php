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

namespace PHPRegex\Cli\Command;

use PHPRegex\Cli\ConsoleStyle;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Cli\SelfUpdate\SelfUpdater;
use PHPRegex\Linter\Formatter\ReportSpelling;

/**
 * @internal
 */
final class SelfUpdateCommand extends AbstractCommand
{
    public function __construct(private readonly SelfUpdater $updater) {}

    public function getName(): string
    {
        return 'self-update';
    }

    public function getAliases(): array
    {
        return ['selfupdate'];
    }

    public function getDescription(): string
    {
        return 'Update the CLI phar to the latest release';
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::None, [
            Option::flag('--force', 'Install the latest release even when it is older than this one, or its version cannot be read'),
        ], "Usage: regex self-update [--force]\n");
    }

    public function run(Input $input, Output $output): int
    {
        if (\in_array('--help', $input->args, true)) {
            $output->write(self::options()->usage);

            return self::SUCCESS;
        }

        $parsed = self::options()->parse($input->args);
        if (null !== $parsed->error) {
            return $this->usageError($output, $parsed->error, self::options()->usage);
        }

        $style = new ConsoleStyle($output, $input->globalOptions->visuals);
        $style->renderBanner('self-update');
        $style->renderSection('Updating', 1, 1);

        try {
            $this->updater->run($output, $parsed->has('--force'));
        } catch (\RuntimeException $e) {
            $message = 'Self-update failed: '.ReportSpelling::displayField($e->getMessage());
            $output->write('  '.$output->badge('FAIL', Output::WHITE, Output::BG_RED).' '.$output->error($message)."\n");
            self::quietError($output, $message);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
