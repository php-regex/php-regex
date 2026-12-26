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

namespace PHPRegex\Cli;

use PHPRegex\Cli\Command\CommandInterface;
use PHPRegex\Cli\Command\HelpCommand;
use PHPRegex\Cli\Command\JsonCommandInterface;
use PHPRegex\Linter\Formatter\ReportSpelling;
use PHPRegex\Parser\Engine\IniFlag;
use PHPRegex\Parser\Exception\InternalFailureException;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Json\JsonDocument;
use PHPRegex\Parser\Text\NearMiss;
use PHPRegex\Parser\Text\Path;

/**
 * @internal
 */
final class Application
{
    /**
     * The errors that stop PHP: no document follows them.
     */
    private const FATAL_ERRORS = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR;

    /**
     * The bytes set aside during a run for printing the error after PHP ran
     * out of memory.
     */
    private const MEMORY_RESERVE = 256 * 1024;

    /**
     * The output of the run in progress, null between runs.
     */
    private static ?Output $runOutput = null;

    /**
     * The process the run in progress started in, null between runs.
     */
    private static int|false|null $runPid = null;

    /**
     * Whether the run in progress prints the JSON envelope, or an error
     * line, when PHP stops it.
     */
    private static bool $jsonRun = false;

    /**
     * Freed first when PHP stops a run, null between runs.
     */
    private static ?string $memoryReserve = null;

    /**
     * The failure document a run that writes one other than JSON writes
     * when PHP stops it, null for any other run.
     *
     * @var (\Closure(string): string)|null
     */
    private static ?\Closure $fatalErrorDocument = null;

    /**
     * display_errors as it was before the run sent PHP's diagnostics off
     * its document, null when it did not.
     */
    private static ?string $displayErrors = null;

    /**
     * @var array<string, CommandInterface>
     */
    private array $commands = [];

    /**
     * The commands as they were registered, without their aliases.
     *
     * @var array<int, CommandInterface>
     */
    private array $registered = [];

    public function __construct(
        private readonly GlobalOptionsParser $globalOptionsParser,
        private readonly Output $output,
        private readonly CommandInterface $helpCommand,
    ) {}

    public function register(CommandInterface $command): void
    {
        $this->registered[] = $command;
        $this->commands[$command->getName()] = $command;

        foreach ($command->getAliases() as $alias) {
            $this->commands[$alias] = $command;
        }
    }

    /**
     * @param array<int, string> $argv
     */
    public function run(array $argv): int
    {
        $parsed = $this->parseArguments($argv);
        $options = $parsed->options;
        $args = $parsed->args;

        $this->configureOutput($options);

        // What the engine answers about Unicode classes, kept between runs
        // where asked; forked lint workers inherit the directory.
        ClassSetProvider::persistIn($options->cacheDirectory);

        // The command's own options are not read yet: whether JSON was asked
        // for is read from the whole command line.
        if (!$this->asksForJson(\array_slice($argv, 1), $args)) {
            self::prepareFatalErrorReport($this->output, false);

            try {
                return $this->dispatch($args, $options, false);
            } catch (InternalFailureException $e) {
                // The library could not finish: what to do about it, not
                // where in the library it stopped.
                $this->output->writeError($this->output->errorText('Error: '.$e->getMessage())."\n");

                return CommandInterface::FAILURE;
            } finally {
                self::endFatalErrorReport();
            }
        }

        // Where ini_get() or ini_set() is disabled the setting is left as it
        // is: the run goes on.
        $displayErrors = \function_exists('ini_get') && \function_exists('ini_set') ? \ini_get('display_errors') : false;
        if (false !== $displayErrors && IniFlag::displaysErrors($displayErrors)) {
            // PHP's own diagnostics stay off stdout, which holds the document.
            \ini_set('display_errors', 'stderr');
        }

        self::prepareFatalErrorReport($this->output, true);

        try {
            return $this->dispatch($args, $options, true);
        } catch (\Throwable $e) {
            // The boundary of the application: a failure no command caught
            // still leaves stdout holding one document.
            if ($this->output->hasWrittenDocument()) {
                throw $e;
            }

            $this->output->writeDocument(JsonDocument::error($e->getMessage(), JsonDocument::STAGE_INTERNAL));

            return CommandInterface::FAILURE;
        } finally {
            self::endFatalErrorReport();
            if (false !== $displayErrors) {
                \ini_set('display_errors', $displayErrors);
            }
        }
    }

    /**
     * @return array<int, CommandInterface>
     */
    public function registeredCommands(): array
    {
        return $this->registered;
    }

    /**
     * A JSON run PHP stopped with a fatal error never printed its document:
     * the envelope takes its place, stage "internal", exit code 1. Nothing
     * is printed for a run that already printed its document, nor once the
     * run is over. Any other run says it on stderr, `Error: Fatal error: `
     * and PHP's message, as a run with workers does, and exits with 1:
     * PHP's own message stays where display_errors sends it.
     *
     * The binary calls it at the shutdown of the process and exits with the
     * code it returns: library code never exits.
     *
     * @internal
     *
     * @return int|null the exit code when the error was printed, null otherwise
     */
    public static function reportFatalError(): ?int
    {
        // Reached at the shutdown of the process only: the tests run it in a
        // child PHP process, which a fatal error stops. A forked worker runs
        // the shutdown code of its parent too: what stops it is the parent's
        // to report, from what the worker left.
        if (null === self::$runPid || getmypid() !== self::$runPid) {
            return null;
        }

        // PHP stops the shutdown of a run it stopped at its time limit once
        // that limit has run out again, and a loaded host takes longer than
        // a limit of one second to get here: the envelope is not timed.
        if (\function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        // Memory exhausted leaves none to print with: the reserve makes room.
        self::$memoryReserve = null;

        $output = self::$runOutput;
        $error = error_get_last();
        if (null === $output || null === $error || 0 === ($error['type'] & self::FATAL_ERRORS)) {
            return null;
        }

        if (!self::$jsonRun) {
            $message = 'Fatal error: '.$error['message'];
            $output->writeError($output->errorText('Error: '.$message)."\n");
            if (null !== self::$fatalErrorDocument && !$output->hasWrittenDocument()) {
                $output->writeDocumentPastBuffers((self::$fatalErrorDocument)($message));
            }

            return CommandInterface::FAILURE;
        }

        if ($output->hasWrittenDocument()) {
            return null;
        }

        $output->writeDocumentPastBuffers(JsonDocument::error('Fatal error: '.$error['message'], JsonDocument::STAGE_INTERNAL));

        return CommandInterface::FAILURE;
    }

    /**
     * The run writes a document of its own on stdout, other than JSON (a
     * checkstyle report, for one): a run PHP stops writes the document
     * $document makes of the error, and PHP's diagnostics go to stderr, off
     * the document. Nothing outside a run of the application.
     *
     * @internal
     *
     * @param \Closure(string): string $document the failure document of an error message
     */
    public static function documentFatalErrors(\Closure $document): void
    {
        if (null === self::$runPid || getmypid() !== self::$runPid || self::$jsonRun) {
            return;
        }

        // What the document takes is loaded now: a run that exhausted the
        // memory has none left to load it with.
        $document('');
        self::$fatalErrorDocument = $document;

        $displayErrors = \function_exists('ini_get') && \function_exists('ini_set') ? \ini_get('display_errors') : false;
        if (null === self::$displayErrors && false !== $displayErrors && IniFlag::displaysErrors($displayErrors)) {
            self::$displayErrors = $displayErrors;
            \ini_set('display_errors', 'stderr');
        }
    }

    /**
     * Whether the standard output gets colour when neither --ansi nor
     * --no-ansi says: a terminal does, except a Windows console that does
     * not render the escape sequences; a pipe never does.
     *
     * @internal
     *
     * @param bool $terminal the standard output is a terminal
     * @param bool $windows  the host is Windows
     * @param bool $vt100    the console renders the escape sequences
     */
    public static function colourOnTerminal(bool $terminal, bool $windows, bool $vt100): bool
    {
        return $terminal && (!$windows || $vt100);
    }

    /**
     * Whether the standard output gets colour when neither --ansi nor
     * --no-ansi says, the environment read as Symfony's console reads it,
     * so a command prints the same bytes in both (Symfony reads FORCE_COLOR
     * from 7.2 on): NO_COLOR turns colour off, FORCE_COLOR turns it on, a
     * pipe included; otherwise a terminal gets colour (see
     * colourOnTerminal()), except under TERM=dumb. An empty value is no
     * value.
     *
     * @internal
     *
     * @param array<string, string|false> $environment NO_COLOR, FORCE_COLOR and TERM, false when unset
     */
    public static function colourByDefault(array $environment, bool $terminal, bool $windows, bool $vt100): bool
    {
        if ('' !== (string) ($environment['NO_COLOR'] ?? '')) {
            return false;
        }
        if ('' !== (string) ($environment['FORCE_COLOR'] ?? '')) {
            return true;
        }

        return 'dumb' !== ($environment['TERM'] ?? false) && self::colourOnTerminal($terminal, $windows, $vt100);
    }

    /**
     * Whether the command line asks for JSON of a command that has a JSON
     * mode, or of a command it does not name: a command without one reports
     * in text whatever the command line holds.
     *
     * @param array<int, string> $argv the command line after the binary
     * @param array<int, string> $args the same without the global options
     */
    private function asksForJson(array $argv, array $args): bool
    {
        if (!JsonRequest::in($argv)) {
            return false;
        }

        $name = $args[0] ?? null;
        if (null === $name) {
            return true;
        }

        if ($this->isRegexArgument($name)) {
            return false;
        }

        $command = $this->getCommand($name);

        return null === $command || $command instanceof JsonCommandInterface;
    }

    /**
     * Records the run reportFatalError() reports on, and sets aside what
     * printing the error takes: a run that exhausts the memory has none
     * left for it.
     */
    private static function prepareFatalErrorReport(Output $output, bool $json): void
    {
        // PHP loads a class, and allocates the engine cache of a function,
        // the first time it is used: each costs memory a run that exhausted
        // it no longer has, so the envelope's path is used once now. No run
        // is recorded yet: the report returns at once. What is left to
        // allocate fits in the reserve, freed before it is needed.
        self::reportFatalError();
        // The error line of a run without JSON takes methods of the output
        // the run has loaded already.
        if ($json) {
            JsonDocument::error('', JsonDocument::STAGE_INTERNAL);
        }

        self::$runOutput = $output;
        self::$runPid = getmypid();
        self::$jsonRun = $json;
        self::$memoryReserve = str_repeat('x', self::MEMORY_RESERVE);
    }

    /**
     * The run is over: nothing is left for reportFatalError() to report.
     */
    private static function endFatalErrorReport(): void
    {
        self::$runOutput = null;
        self::$runPid = null;
        self::$jsonRun = false;
        self::$memoryReserve = null;
        self::$fatalErrorDocument = null;
        if (null !== self::$displayErrors) {
            \ini_set('display_errors', self::$displayErrors);
            self::$displayErrors = null;
        }
    }

    /**
     * @param array<int, string> $args
     * @param bool               $json whether errors are reported as the JSON envelope
     */
    private function dispatch(array $args, GlobalOptions $options, bool $json): int
    {
        if (null !== $options->error) {
            return $this->handleError($options->error, $json);
        }

        if ($options->help) {
            return $this->showHelpFor($args, $options);
        }

        $commandName = $this->resolveCommandName($args);
        if (null === $commandName) {
            return $this->showHelpAndExit($options);
        }

        if ($this->isRegexArgument($commandName)) {
            return $this->runAsHighlight($args, $options);
        }

        $command = $this->getCommand($commandName);
        if (null === $command) {
            if ($json) {
                // An option before the command name: --json analyze /a/.
                $hint = str_starts_with($commandName, '-') ? ' Options go after the command name.' : '';

                return $this->handleError("Unknown command: {$commandName}.".($hint ?: $this->didYouMean($commandName)), true);
            }

            return $this->handleUnknownCommand($commandName, $options);
        }

        // "regex help <command>" describes the commands as "<command>
        // --help" does: those this application runs.
        if ($command === $this->helpCommand) {
            $command = $this->help();
        }

        $commandArgs = $this->extractCommandArgs($args);
        $input = $this->createInput($commandName, $commandArgs, $options);

        return $command->run($input, $this->output);
    }

    /**
     * @param array<int, string> $argv
     */
    private function parseArguments(array $argv): ParsedGlobalOptions
    {
        $args = $argv;
        array_shift($args);

        return $this->globalOptionsParser->parse($args);
    }

    private function configureOutput(GlobalOptions $options): void
    {
        $this->output->setAnsi($this->shouldUseAnsi($options->ansi, \STDOUT));
        // Each stream takes colour as it is a terminal or not: an error line
        // redirected to a file holds no escape sequence.
        $this->output->setErrorAnsi($this->shouldUseAnsi($options->ansi, \STDERR));
        $this->output->setQuiet($options->quiet);
        $this->output->setSilent($options->silent);
    }

    /**
     * @param resource $stream
     */
    private function shouldUseAnsi(?bool $forced, $stream): bool
    {
        // Where Symfony's console reads each: the two settings in $_SERVER
        // first, TERM in the environment.
        $environment = ['TERM' => getenv('TERM')];
        foreach (['NO_COLOR', 'FORCE_COLOR'] as $name) {
            $value = $_SERVER[$name] ?? getenv($name);
            $environment[$name] = \is_string($value) ? $value : false;
        }

        return $forced ?? self::colourByDefault(
            $environment,
            stream_isatty($stream),
            Path::onWindows(),
            \function_exists('sapi_windows_vt100_support') && sapi_windows_vt100_support($stream),
        );
    }

    private function handleError(string $errorMessage, bool $json = false): int
    {
        if ($json) {
            $this->output->writeDocument(JsonDocument::error($errorMessage, JsonDocument::STAGE_USAGE));

            return CommandInterface::INVALID;
        }

        // On stderr, as a command writes its own usage errors.
        $this->output->writeError($this->output->errorText('Error: '.ReportSpelling::displayField($errorMessage))."\n");

        return CommandInterface::INVALID;
    }

    /**
     * @param array<int, string> $args
     */
    private function showHelpFor(array $args, GlobalOptions $options): int
    {
        $targetCommand = $args[0] ?? null;

        return $this->help()->run(
            new Input('help', null !== $targetCommand ? [$targetCommand] : [], $options, []),
            $this->output,
        );
    }

    /**
     * @param array<int, string> $args
     */
    private function resolveCommandName(array $args): ?string
    {
        return $args[0] ?? null;
    }

    private function showHelpAndExit(GlobalOptions $options): int
    {
        $this->help()->run(new Input('help', [], $options, []), $this->output);

        return CommandInterface::INVALID;
    }

    /**
     * @param array<int, string> $args
     */
    private function runAsHighlight(array $args, GlobalOptions $options): int
    {
        $command = $this->getCommand('highlight');

        if (null === $command) {
            return $this->handleError('Highlight command is not registered.');
        }

        $input = new Input('highlight', $args, $options, []);

        return $command->run($input, $this->output);
    }

    private function isRegexArgument(string $value): bool
    {
        return str_starts_with($value, '/');
    }

    private function getCommand(string $name): ?CommandInterface
    {
        return $this->commands[$name] ?? null;
    }

    /**
     * Hand the help command what the application actually knows, so that the
     * list it prints cannot drift from the list it can run.
     */
    private function help(): CommandInterface
    {
        return $this->helpCommand instanceof HelpCommand
            ? $this->helpCommand->withCommands($this->registered)
            : $this->helpCommand;
    }

    /**
     * @param array<int, string> $args
     *
     * @return array<int, string>
     */
    private function extractCommandArgs(array $args): array
    {
        return \array_slice($args, 1);
    }

    private function handleUnknownCommand(string $commandName, GlobalOptions $options): int
    {
        $suggestion = $this->didYouMean($commandName);
        $spelled = ReportSpelling::displayField($commandName);
        // The error on stderr, the commands it may have meant on stdout, as
        // "regex help <command>" writes them.
        $this->output->writeError($this->output->errorText('' === $suggestion ? "Unknown command: {$spelled}\n\n" : "Unknown command: {$spelled}.{$suggestion}\n\n"));
        $this->help()->run(new Input('help', [], $options, []), $this->output);

        return CommandInterface::INVALID;
    }

    /**
     * " Did you mean "analyze"?" for a near miss of a command or alias,
     * else the empty string.
     */
    private function didYouMean(string $commandName): string
    {
        $suggestion = NearMiss::closest($commandName, array_map(strval(...), array_keys($this->commands)));

        return null === $suggestion ? '' : \sprintf(' Did you mean "%s"?', $suggestion);
    }

    /**
     * @param array<int, string> $commandArgs
     */
    private function createInput(
        string $commandName,
        array $commandArgs,
        GlobalOptions $options,
    ): Input {
        $regexOptions = array_filter(
            ['php_version' => $options->phpVersion, 'pcre_version' => $options->pcreVersion, 'locale' => $options->locale],
            static fn (?string $version): bool => null !== $version,
        );

        return new Input($commandName, $commandArgs, $options, $regexOptions);
    }
}
