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

/**
 * The PHP the playground runs an example on, out of the interpreter that
 * runs the suite: no ini file, and mbstring, which the playground loads
 * beside its PHP.
 *
 * A distribution's PHP (Debian, Ubuntu) builds mbstring as a shared module
 * that only its ini file loads, so without an ini file it is loaded by
 * name, from the directory the suite's interpreter reads its modules from.
 * Where PHP has it built in, naming it again would warn: it is not named.
 */
final class PlaygroundEngine
{
    /**
     * @var list<string>|null
     */
    private static ?array $settings = null;

    private function __construct() {}

    /**
     * The command-line settings that give that PHP.
     *
     * @return list<string>
     */
    public static function settings(): array
    {
        if (null !== self::$settings) {
            return self::$settings;
        }

        $settings = ['-n'];
        if (\extension_loaded('mbstring') && !self::loadedWithoutIniFile('mbstring')) {
            array_push($settings, '-d', 'extension_dir='.\ini_get('extension_dir'), '-d', 'extension=mbstring');
        }

        return self::$settings = $settings;
    }

    private static function loadedWithoutIniFile(string $extension): bool
    {
        $process = proc_open([\PHP_BINARY, '-n', '-r', 'echo extension_loaded($argv[1]) ? 1 : 0;', '--', $extension], ProcessPipes::descriptors(), $pipes);
        \assert(\is_resource($process));
        [$stdout] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return '1' === $stdout;
    }
}
