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

use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\JsonRequest;
use PHPRegex\Cli\Option\Arguments;
use PHPRegex\Cli\Option\Option;
use PHPRegex\Cli\Option\Options;
use PHPRegex\Cli\Output;
use PHPRegex\Toolkit\Console\ExplainCommandRunner;

/**
 * regex explain, as regex:explain runs in the Symfony and the Laravel
 * consoles.
 *
 * @internal
 */
final class ExplainCommand extends AbstractCommand implements JsonCommandInterface
{
    public function getName(): string
    {
        return 'explain';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return ExplainCommandRunner::DESCRIPTION;
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::LoosePattern, [
            Option::value('--format', '<format>', 'Output format (console, html, json)'),
            Option::flag('--json', 'Same as --format=json'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex explain <pattern> [--format=console|html|json]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $arguments = self::options()->parse($input->args);
        if (null !== $arguments->error) {
            return $this->usageError($output, $arguments->error, self::options()->usage, JsonRequest::in($input->args));
        }

        // --json and --format name the same thing: the last one wins.
        return self::writeResult($output, ExplainCommandRunner::run(
            $arguments->argument(),
            JsonRequest::requested($input->args),
            $this->targetResolver($input, $output),
            self::console($input, $output),
        ));
    }
}
