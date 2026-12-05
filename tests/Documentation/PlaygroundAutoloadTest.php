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

namespace PHPRegex\Tests\Documentation;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The browser engine loads the library with the playground's own class
 * loader, on its own for a runnable example and through the driver for the
 * playground. Both must resolve a class from the same file.
 */
#[Group('documentation')]
final class PlaygroundAutoloadTest extends TestCase
{
    private const AUTOLOAD = __DIR__.'/../../docs/assets/playground/autoload.php';

    private const DRIVER = __DIR__.'/../../docs/assets/playground/driver.php';

    private const SRC = __DIR__.'/../../src';

    #[Test]
    public function test_the_loader_alone_resolves_a_library_class_from_the_root(): void
    {
        $this->assertSame(
            realpath(self::SRC.'/Toolkit/Regex.php'),
            self::resolve(self::AUTOLOAD),
        );
    }

    #[Test]
    public function test_the_driver_resolves_through_the_same_loader(): void
    {
        $this->assertSame(self::resolve(self::AUTOLOAD), self::resolve(self::DRIVER));
    }

    #[Test]
    public function test_the_loader_registers_once_when_required_twice(): void
    {
        $this->assertSame('1', self::php(sprintf(
            'define("PHPREGEX_PLAYGROUND_ROOT", %s); $before = count(spl_autoload_functions()); require %s; require %s; echo count(spl_autoload_functions()) - $before;',
            var_export((string) realpath(self::SRC), true),
            var_export((string) realpath(self::AUTOLOAD), true),
            var_export((string) realpath(self::AUTOLOAD), true),
        )));
    }

    #[Test]
    public function test_the_loader_ignores_a_class_outside_the_library(): void
    {
        $this->assertSame('no', self::php(sprintf(
            'define("PHPREGEX_PLAYGROUND_ROOT", %s); require %s; echo class_exists("Acme\\\\Regex") ? "yes" : "no";',
            var_export((string) realpath(self::SRC), true),
            var_export((string) realpath(self::AUTOLOAD), true),
        )));
    }

    private static function resolve(string $entry): string
    {
        return self::php(sprintf(
            'define("PHPREGEX_PLAYGROUND_ROOT", %s); require %s; echo (string) (new ReflectionClass(PHPRegex\\Toolkit\\Regex::class))->getFileName();',
            var_export((string) realpath(self::SRC), true),
            var_export($entry, true),
        ));
    }

    private static function php(string $code): string
    {
        $output = [];
        exec(escapeshellarg(\PHP_BINARY).' -d display_errors=stderr -r '.escapeshellarg($code).' 2>&1', $output, $exitCode);
        $text = implode("\n", $output);
        self::assertSame(0, $exitCode, $text);

        return $text;
    }
}
