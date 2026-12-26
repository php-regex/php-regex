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

namespace PHPRegex\Toolkit\Console;

use PHPRegex\Linter\Formatter\ConsoleStyle;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Parser\Json\JsonDocument;

/**
 * What a command run gives its front end to write: the exit code, the text
 * of the standard output, and the error output in two parts, the errors,
 * written whatever the verbosity, and the notices, which a quiet run
 * leaves out. A document (JSON) is written even under --quiet: it is the
 * output asked for, not a status line.
 *
 * @internal
 */
final class CommandResult
{
    public const SUCCESS = 0;

    public const FAILURE = 1;

    public const INVALID = 2;

    /**
     * @param string $failure why the run failed, in one line, for a front end
     *                        whose report is silenced (--quiet): the report
     *                        shows it otherwise
     */
    public function __construct(
        public readonly int $exitCode,
        public readonly string $output = '',
        public readonly string $errors = '',
        public readonly string $notices = '',
        public readonly bool $document = false,
        public readonly string $failure = '',
    ) {}

    /**
     * A command line the command cannot use: the JSON error envelope when
     * the command line asked for JSON, an error line otherwise; exit 2.
     */
    public static function usage(string $message, bool $json, ConsoleContext $console): self
    {
        return self::invalid($message, JsonDocument::STAGE_USAGE, $json, $console);
    }

    /**
     * A run that stops before the pattern, its command line or its
     * settings unusable: the envelope, stage named, or an error line, a
     * control or a hidden character of the message spelled out; exit 2.
     */
    public static function invalid(string $message, string $stage, bool $json, ConsoleContext $console): self
    {
        if ($json) {
            return new self(self::INVALID, JsonDocument::error($message, $stage), document: true);
        }

        $markup = $console->errorMarkup();

        return new self(self::INVALID, errors: $markup->style($markup->escape('Error: '.ReportSpelling::displayField($message)), ConsoleStyle::Error)."\n");
    }
}
