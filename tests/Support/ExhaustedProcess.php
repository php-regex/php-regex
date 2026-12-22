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

namespace PHPRegex\Tests\Support;

use PHPRegex\Parser\Text\Path;

/**
 * What the running PHP does at the shutdown of a process that ran out of
 * memory. Some installs of PHP 8.1 lose it, those of the Ubuntu and the
 * Windows runners among them: the process ends with exit code 1 and
 * nothing written, whatever its shutdown functions print. The Docker image
 * of PHP 8.1 writes it all, as PHP 8.2 and later do.
 */
final class ExhaustedProcess
{
    /**
     * The PCRE2 PHP 8.1 bundles, as its Docker image has it.
     */
    private const BUNDLED = '10.39 ';

    private static ?bool $writes = null;

    /**
     * Whether what a shutdown function prints arrives: measured on PHP 8.1,
     * but taken for granted on its Docker image as on any later PHP, so
     * that a shutdown the library breaks is a failure there.
     */
    public static function writesAtShutdown(): bool
    {
        if (\PHP_VERSION_ID >= 80200 || (!Path::onWindows() && str_starts_with(\PCRE_VERSION, self::BUNDLED))) {
            return true;
        }

        return self::$writes ??= 'reached' === self::probe();
    }

    /**
     * What a process of PHP alone, without the library, prints at its
     * shutdown once out of memory: "reached" where it arrives.
     */
    public static function probe(): string
    {
        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', \dirname(__DIR__).'/Fixtures/Cli/exhausted_shutdown.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            return '';
        }

        fclose($pipes[0]);
        [$stdout] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $stdout;
    }
}
