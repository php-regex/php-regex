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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Cli\Application;
use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Colour follows --ansi or --no-ansi when either is given, and the
 * standard output otherwise: a terminal gets colour, a pipe does not, and
 * NO_COLOR, FORCE_COLOR and TERM=dumb say what they say to Symfony's
 * console (FORCE_COLOR from Symfony 7.2 on). The last row proves the
 * default is decided by the stream at each run, not inherited from the
 * output's state, whatever the stream of the suite is.
 */
final class AnsiDefaultTest extends TestCase
{
    /**
     * @return iterable<string, array{args: list<string>, ansi: bool|null}>
     */
    public static function provideAnsiOptions(): iterable
    {
        yield 'forced on' => ['args' => ['--ansi'], 'ansi' => true];
        yield 'forced off' => ['args' => ['--no-ansi'], 'ansi' => false];
        yield 'left to the standard output' => ['args' => [], 'ansi' => null];
    }

    /**
     * @param list<string> $args
     */
    #[Test]
    #[DataProvider('provideAnsiOptions')]
    public function test_colour_follows_the_option_or_the_standard_output(array $args, ?bool $ansi): void
    {
        // starts in the opposite state of each expectation, so that the run is what sets it
        $terminal = Application::colourByDefault(self::environment(), stream_isatty(\STDOUT), Path::onWindows(), \function_exists('sapi_windows_vt100_support') && sapi_windows_vt100_support(\STDOUT));
        $output = OutputFactory::create(ansi: !($ansi ?? $terminal));

        ob_start();

        try {
            $exitCode = ApplicationFactory::create($output)->run(['regex', ...$args, '--version']);
        } finally {
            ob_end_clean();
        }

        $this->assertSame(0, $exitCode);
        $this->assertSame($ansi ?? $terminal, $output->isAnsi());
    }

    /**
     * The rule itself, on every combination: a terminal gets colour, except
     * a Windows console that does not render the escape sequences.
     *
     * @return iterable<string, array{terminal: bool, windows: bool, vt100: bool, colour: bool}>
     */
    public static function provideTerminals(): iterable
    {
        yield 'a pipe anywhere' => ['terminal' => false, 'windows' => false, 'vt100' => false, 'colour' => false];
        yield 'a pipe on Windows' => ['terminal' => false, 'windows' => true, 'vt100' => false, 'colour' => false];
        yield 'a pipe on Windows with VT100 reported' => ['terminal' => false, 'windows' => true, 'vt100' => true, 'colour' => false];
        yield 'a terminal elsewhere' => ['terminal' => true, 'windows' => false, 'vt100' => false, 'colour' => true];
        yield 'a terminal elsewhere, VT100 reported' => ['terminal' => true, 'windows' => false, 'vt100' => true, 'colour' => true];
        yield 'a Windows console without VT100' => ['terminal' => true, 'windows' => true, 'vt100' => false, 'colour' => false];
        yield 'a Windows console with VT100' => ['terminal' => true, 'windows' => true, 'vt100' => true, 'colour' => true];
        yield 'nothing at all' => ['terminal' => false, 'windows' => false, 'vt100' => true, 'colour' => false];
    }

    #[Test]
    #[DataProvider('provideTerminals')]
    public function test_a_terminal_gets_colour_unless_it_is_a_windows_console_without_vt100(bool $terminal, bool $windows, bool $vt100, bool $colour): void
    {
        $this->assertSame($colour, Application::colourOnTerminal($terminal, $windows, $vt100));
    }

    /**
     * The settings of the environment, on a pipe and on a terminal: NO_COLOR
     * turns colour off, FORCE_COLOR on, NO_COLOR first; TERM=dumb has none.
     * An empty value is no value.
     *
     * @return iterable<string, array{environment: array<string, string|false>, terminal: bool, colour: bool}>
     */
    public static function provideEnvironments(): iterable
    {
        yield 'nothing set, a terminal' => ['environment' => [], 'terminal' => true, 'colour' => true];
        yield 'nothing set, a pipe' => ['environment' => [], 'terminal' => false, 'colour' => false];
        yield 'NO_COLOR, a terminal' => ['environment' => ['NO_COLOR' => '1'], 'terminal' => true, 'colour' => false];
        yield 'NO_COLOR empty, a terminal' => ['environment' => ['NO_COLOR' => ''], 'terminal' => true, 'colour' => true];
        yield 'FORCE_COLOR, a pipe' => ['environment' => ['FORCE_COLOR' => '1'], 'terminal' => false, 'colour' => true];
        yield 'FORCE_COLOR empty, a pipe' => ['environment' => ['FORCE_COLOR' => ''], 'terminal' => false, 'colour' => false];
        yield 'NO_COLOR and FORCE_COLOR, a terminal' => ['environment' => ['NO_COLOR' => '1', 'FORCE_COLOR' => '1'], 'terminal' => true, 'colour' => false];
        yield 'TERM=dumb, a terminal' => ['environment' => ['TERM' => 'dumb'], 'terminal' => true, 'colour' => false];
        yield 'TERM=dumb and FORCE_COLOR, a pipe' => ['environment' => ['TERM' => 'dumb', 'FORCE_COLOR' => '1'], 'terminal' => false, 'colour' => true];
        yield 'another TERM, a terminal' => ['environment' => ['TERM' => 'xterm-256color'], 'terminal' => true, 'colour' => true];
    }

    /**
     * @param array<string, string|false> $environment
     */
    #[Test]
    #[DataProvider('provideEnvironments')]
    public function test_the_environment_says_what_it_says_to_symfony(array $environment, bool $terminal, bool $colour): void
    {
        $this->assertSame($colour, Application::colourByDefault($environment, $terminal, false, false));
    }

    /**
     * The same standard output, the same environment: the CLI colours it
     * when Symfony's console does, so a command prints the same bytes in
     * both. TERM is set on every row, and the terminal names Symfony
     * reads beyond the three settings are unset. Symfony reads FORCE_COLOR
     * from 7.2 on, the CLI on every version: where FORCE_COLOR decides,
     * the CLI colours under Symfony 6.4 too.
     *
     * @return iterable<string, array{environment: array<string, string|false>, forced: bool}>
     */
    public static function provideSharedEnvironments(): iterable
    {
        yield 'nothing set' => ['environment' => ['TERM' => 'xterm-256color'], 'forced' => false];
        yield 'NO_COLOR' => ['environment' => ['TERM' => 'xterm-256color', 'NO_COLOR' => '1'], 'forced' => false];
        yield 'FORCE_COLOR' => ['environment' => ['TERM' => 'xterm-256color', 'FORCE_COLOR' => '1'], 'forced' => true];
        yield 'both' => ['environment' => ['TERM' => 'xterm-256color', 'NO_COLOR' => '1', 'FORCE_COLOR' => '1'], 'forced' => false];
        yield 'TERM=dumb' => ['environment' => ['TERM' => 'dumb'], 'forced' => false];
        yield 'TERM=dumb and FORCE_COLOR' => ['environment' => ['TERM' => 'dumb', 'FORCE_COLOR' => '1'], 'forced' => true];
    }

    /**
     * @param array<string, string|false> $environment
     * @param bool                        $forced      whether FORCE_COLOR decides
     */
    #[Test]
    #[DataProvider('provideSharedEnvironments')]
    public function test_the_cli_colours_the_standard_output_when_symfony_does(array $environment, bool $forced): void
    {
        // Symfony reads the others too: a Git Bash (MSYSTEM), Hyper, ANSICON, ConEmu.
        $names = ['NO_COLOR', 'FORCE_COLOR', 'TERM', 'COLORTERM', 'MSYSTEM', 'TERM_PROGRAM', 'ANSICON', 'ConEmuANSI'];
        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = [getenv($name), $_SERVER[$name] ?? null];
            unset($_SERVER[$name]);
            $value = $environment[$name] ?? false;
            putenv(false === $value ? $name : $name.'='.$value);
        }

        try {
            $symfony = (new StreamOutput(\STDOUT))->isDecorated();
            $output = OutputFactory::create(ansi: !$symfony);

            ob_start();

            try {
                $exitCode = ApplicationFactory::create($output)->run(['regex', '--version']);
            } finally {
                ob_end_clean();
            }

            $this->assertSame(0, $exitCode);
            $this->assertSame($symfony || $forced, $output->isAnsi());
        } finally {
            foreach ($saved as $name => [$value, $server]) {
                putenv(false === $value ? $name : $name.'='.$value);
                if (null !== $server) {
                    $_SERVER[$name] = $server;
                }
            }
        }
    }

    /**
     * @return array<string, string|false>
     */
    private static function environment(): array
    {
        return ['NO_COLOR' => getenv('NO_COLOR'), 'FORCE_COLOR' => getenv('FORCE_COLOR'), 'TERM' => getenv('TERM')];
    }
}
