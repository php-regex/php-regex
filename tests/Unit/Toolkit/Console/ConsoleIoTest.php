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

namespace PHPRegex\Tests\Unit\Toolkit\Console;

use PHPRegex\Toolkit\Console\ConsoleIo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

final class ConsoleIoTest extends TestCase
{
    /**
     * An option is written on the command line alone, with its value, or
     * last in a bundle of short flags, "-vj", which the console reads as it
     * reads no option at all. The bundle is seen where the input gives its
     * raw tokens, symfony/console 7.1 on; before, only a token that starts
     * with the option is.
     *
     * @param list<string> $tokens
     */
    #[Test]
    #[DataProvider('provideCommandLines')]
    public function test_written_sees_an_option_wherever_the_command_line_writes_it(array $tokens, bool $written, bool $writtenWithoutRawTokens): void
    {
        $definition = new InputDefinition([
            new InputArgument('paths', InputArgument::IS_ARRAY | InputArgument::OPTIONAL),
            new InputOption('verbose', 'v', InputOption::VALUE_NONE),
            new InputOption('dialect', 'd', InputOption::VALUE_REQUIRED),
            new InputOption('jobs', 'j', InputOption::VALUE_OPTIONAL),
        ]);
        $input = new ArgvInput(['regex', ...$tokens], $definition);

        $this->assertSame(method_exists($input, 'getRawTokens') ? $written : $writtenWithoutRawTokens, ConsoleIo::written($input, $definition, 'jobs'));
    }

    /**
     * @return iterable<string, array{tokens: list<string>, written: bool, writtenWithoutRawTokens: bool}>
     */
    public static function provideCommandLines(): iterable
    {
        yield 'no option' => ['tokens' => ['app'], 'written' => false, 'writtenWithoutRawTokens' => false];
        yield 'the long option alone' => ['tokens' => ['--jobs'], 'written' => true, 'writtenWithoutRawTokens' => true];
        yield 'the long option with its value' => ['tokens' => ['--jobs=2'], 'written' => true, 'writtenWithoutRawTokens' => true];
        yield 'the shortcut alone' => ['tokens' => ['-j'], 'written' => true, 'writtenWithoutRawTokens' => true];
        yield 'the shortcut with its value' => ['tokens' => ['-j2'], 'written' => true, 'writtenWithoutRawTokens' => true];
        yield 'the shortcut ending a bundle of flags' => ['tokens' => ['app', '-vj'], 'written' => true, 'writtenWithoutRawTokens' => false];
        yield 'the shortcut in a bundle, with its value' => ['tokens' => ['-vj2'], 'written' => true, 'writtenWithoutRawTokens' => false];
        // The letters after a shortcut that takes a value are its value.
        yield 'the letter of the value of another option' => ['tokens' => ['-dj'], 'written' => false, 'writtenWithoutRawTokens' => false];
        yield 'a path after the end of the options' => ['tokens' => ['--', '-vj'], 'written' => false, 'writtenWithoutRawTokens' => false];
    }
}
