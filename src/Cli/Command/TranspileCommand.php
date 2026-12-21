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
use PHPRegex\Toolkit\Console\TranspileCommandRunner;

/**
 * regex transpile, as regex:transpile runs in the Symfony and the Laravel
 * consoles.
 *
 * @internal
 */
final class TranspileCommand extends AbstractCommand implements JsonCommandInterface
{
    public function getName(): string
    {
        return 'transpile';
    }

    public function getAliases(): array
    {
        return ['t', 'convert'];
    }

    public function getDescription(): string
    {
        return TranspileCommandRunner::DESCRIPTION;
    }

    /**
     * The options of the command, which its help lists.
     */
    public static function options(): Options
    {
        return new Options(Arguments::Pattern, [
            Option::value('--dialect', '<dialect>', 'Dialect (js, html, python, go, rust)', ['-d']),
            Option::value('--python-version', '<x.y>', 'The Python release the pattern runs on (3.11 carries atomic groups)'),
            Option::value('--rust-regex-version', '<x.y[.z]>', 'The release of the regex crate the pattern runs on (1.9 when left out; 1.13.2 needs nothing written around)'),
            Option::value('--format', '<format>', 'Output format (console, json)'),
            Option::flag('--json', 'Same as --format=json'),
            ...GlobalOptionsParser::target(),
        ], "Usage: regex transpile <pattern> [--dialect=js|html|python|go|rust] [--python-version=<x.y>] [--rust-regex-version=<x.y[.z]>] [--format=console|json]\n");
    }

    public function run(Input $input, Output $output): int
    {
        $parsed = self::options()->parse($input->args);
        if (null !== $parsed->error) {
            return $this->usageError($output, $parsed->error, self::options()->usage, JsonRequest::in($input->args));
        }

        return self::writeResult($output, TranspileCommandRunner::run(
            $parsed->argument(),
            $parsed->value('--dialect') ?? 'js',
            $parsed->value('--python-version'),
            $parsed->value('--rust-regex-version'),
            JsonRequest::requested($input->args),
            $this->targetResolver($input, $output),
            self::console($input, $output),
        ));
    }
}
