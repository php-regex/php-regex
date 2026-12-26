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

namespace PHPRegex\Tests\Integration\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * regex-mcp names the option it does not know, and exits 2: the client that
 * started it shows that line to the user.
 */
#[RequiresFunction('proc_open')]
final class UnknownOptionTest extends TestCase
{
    /**
     * @param list<string> $settings
     */
    #[Test]
    #[DataProvider('provideSettings')]
    public function test_an_unknown_option_is_named_with_its_controls_spelled(array $settings, string $letter): void
    {
        $process = proc_open(
            [\PHP_BINARY, '-d', 'auto_prepend_file=', ...$settings, \dirname(__DIR__, 3).'/src/Mcp/bin/regex-mcp', "--no\e[2J\né"],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $written = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(['', "Unknown option: --no\\x1B[2J\\n{$letter}\nRun regex-mcp --help for the options.\n"], $written);
        $this->assertSame(2, proc_close($process));
    }

    /**
     * @return iterable<string, array{settings: list<string>, letter: string}>
     */
    public static function provideSettings(): iterable
    {
        yield 'the settings of PHP' => ['settings' => [], 'letter' => 'é'];
        // The engine alone says which characters past ASCII are hidden.
        yield 'where no regex runs' => ['settings' => ['-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1', '-d', 'disable_functions=ini_set'], 'letter' => '\x{E9}'];
    }
}
