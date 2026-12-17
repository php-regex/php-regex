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
use PHPRegex\Toolkit\Console\CompareCommandRunner;

/**
 * regex compare, as regex:compare runs in the Symfony and the Laravel
 * consoles.
 *
 * @internal
 */
final class CompareCommand extends AbstractCommand implements JsonCommandInterface
{
    public function getName(): string
    {
        return 'compare';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return CompareCommandRunner::DESCRIPTION;
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::Patterns, [
            Option::value('--method', '<method>', 'intersection (default), subset, or equivalence'),
            Option::value('--determinizer', '<algo>', 'subset_indexed (default) or subset'),
            Option::value('--minimizer', '<algo>', 'hopcroft (default) or moore'),
            Option::value('--format', '<format>', 'Output format (console, json)'),
            Option::flag('--json', 'Same as --format=json'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex compare <pattern1> <pattern2> [--method intersection|subset|equivalence] [--minimizer hopcroft|moore] [--determinizer subset|subset_indexed] [--format=console|json]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $json = JsonRequest::in($input->args);
        $parsed = self::options()->parse($input->args);
        $error = $parsed->error ?? match (true) {
            \count($parsed->arguments) < 2 => 'Missing required patterns.',
            \count($parsed->arguments) > 2 => 'Too many arguments provided.',
            default => null,
        };
        if (null !== $error) {
            return $this->usageError($output, $error, self::options()->usage, $json);
        }

        return self::writeResult($output, CompareCommandRunner::run(
            $parsed->arguments[0],
            $parsed->arguments[1],
            $parsed->value('--method'),
            $parsed->value('--minimizer'),
            $parsed->value('--determinizer'),
            JsonRequest::requested($input->args),
            $this->targetResolver($input, $output),
            self::console($input, $output),
        ));
    }
}
