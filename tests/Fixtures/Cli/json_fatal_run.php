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

/*
 * A JSON run of the application whose command PHP stops with a fatal error,
 * set up the way the binary sets up its own: its shutdown function prints
 * what Application::reportFatalError() returns.
 *
 *   php json_fatal_run.php exhaust   the command exhausts the memory left
 *   php json_fatal_run.php fork      a forked child of the command exhausts
 *                                    it; the parent prints {"ok": true}
 *   php json_fatal_run.php timeout   the command runs past a time limit of
 *                                    one second, on a host where reading
 *                                    the error at shutdown takes longer
 *   php json_fatal_run.php console   the command exhausts the memory left,
 *                                    in a run that does not ask for JSON
 */

require dirname(__DIR__, 3).'/vendor/autoload.php';

use PHPRegex\Cli\Application;
use PHPRegex\Cli\Command\JsonCommandInterface;
use PHPRegex\Cli\GlobalOptionsParser;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Output;
use PHPRegex\Parser\Json\JsonDocument;

$tracePath = $argv[2] ?? '';

register_shutdown_function(static function () use ($tracePath): void {
    // The report first: it frees the memory reserve, without which any
    // allocation here dies with the process, envelope and trace together.
    $code = Application::reportFatalError();

    // A trace beside the streams, which none of their layers can lose:
    // what the shutdown saw and did, read by the test when the document
    // does not arrive.
    if (null !== $code && '' !== $tracePath) {
        $error = error_get_last();
        @file_put_contents($tracePath, \sprintf(
            "php=%s pid=%s code=%s error_type=%s error_message=%s\n",
            \PHP_VERSION,
            (string) getmypid(),
            (string) $code,
            null === $error ? 'none' : (string) $error['type'],
            null === $error ? '' : $error['message'],
        ));
    }

    if (null !== $code) {
        register_shutdown_function(static function () use ($code): void {
            exit($code);
        });
    }
});

$command = new class implements JsonCommandInterface {
    public function getName(): string
    {
        return 'fatal';
    }

    public function getAliases(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return 'fatal';
    }

    public function run(Input $input, Output $output): int
    {
        if ('timeout' === ($input->args[0] ?? null)) {
            self::runPastTheTimeLimit();
        }

        if ('fork' !== ($input->args[0] ?? null)) {
            self::exhaustMemory();
        }

        $pid = pcntl_fork();
        if (0 === $pid) {
            self::exhaustMemory();
        }

        pcntl_waitpid($pid, $status);
        $output->writeDocument(JsonDocument::encode(['ok' => true]));

        return self::SUCCESS;
    }

    /**
     * Computes for ever under a time limit of one second, on a host where
     * the shutdown takes longer than that.
     */
    private static function runPastTheTimeLimit(): never
    {
        require __DIR__.'/slow_shutdown.php';
        set_time_limit(1);

        while (true) {
            hash('crc32b', 'x');
        }
    }

    /**
     * Small allocations, each in a chain of its own, until none fits: the
     * error comes with almost no memory left, as a real exhaustion does.
     */
    private static function exhaustMemory(): never
    {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));

        $chain = null;
        while (true) {
            $chain = [$chain, str_repeat('x', 200)];
        }
    }
};

$application = new Application(new GlobalOptionsParser(), new Output(false, false), $command);
$application->register($command);

$mode = $argv[1] ?? 'exhaust';

exit($application->run('console' === $mode ? ['regex', 'fatal', 'exhaust'] : ['regex', 'fatal', $mode, '--json']));
