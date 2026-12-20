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

namespace PHPRegex\Tests\Integration\Transpiler\Oracle;

use PHPRegex\Tests\Support\ProcessPipes;

/**
 * A target regex engine run as a child process: Node for JavaScript and the
 * HTML pattern attribute, Python for its re module, Go for its regexp
 * package and a program built by Cargo for Rust's regex crate.
 *
 * The cases go to the engine in batches of JSON, one process per batch. A
 * pattern can backtrack for ever in an engine that has no backtracking
 * limit, as JavaScript and Python have none: a batch that outlives its time,
 * or whose engine crashes, is split in two and each half run again, down
 * to the one pattern that hangs, which is reported as unanswered rather
 * than compared.
 *
 * @phpstan-type EngineCase array{pattern: string, flags: string, whole: bool, subjects: list<array{string, int}>}
 * @phpstan-type EngineResult array{error: ?string, results: list<?list<?array{int, int}>>, unassigned: list<bool>, timedOut?: bool}
 */
final class TargetEngine
{
    private const BATCH = 400;

    private const SECONDS = 30;

    /**
     * @param list<string>      $command              the engine and the script it runs, as for proc_open
     * @param list<string>      $probe                a command that exits 0 when the engine is installed,
     *                                                recent enough for the script
     * @param bool              $searchesPastTheStart whether the engine searches a subject from a character
     *                                                other than its first, reading what precedes it: Go's
     *                                                regexp searches a text from its start alone
     * @param list<string>|null $build                the command that builds what the engine runs, null
     *                                                when it runs the script as it is
     * @param list<string>      $unicode              a command that writes the Unicode version of the
     *                                                engine's tables, "17.0" or "16.0.0"
     */
    private function __construct(
        public readonly string $name,
        private readonly array $command,
        private readonly array $probe,
        public readonly bool $searchesPastTheStart = true,
        private readonly ?array $build = null,
        private readonly array $unicode = [],
    ) {}

    /**
     * Node 20 or later, whose RegExp takes the v flag the HTML pattern
     * attribute is read under. TRANSPILER_ORACLE_NODE names another binary.
     */
    public static function node(): self
    {
        $binary = getenv('TRANSPILER_ORACLE_NODE') ?: 'node';

        return new self('node', [$binary, __DIR__.'/javascript.mjs'], [$binary, '-e', 'new RegExp("[\\\\p{L}--[a-z]]", "dv")'], unicode: [$binary, '-p', 'process.versions.unicode']);
    }

    /**
     * Python 3.11 or later: before it, re loses a group's capture when it
     * backtracks into a lazy repetition ("^(b+|a){1,2}?bc" on "bbc" gives
     * group 1 the span (2, 1)), which no pattern can work around.
     * TRANSPILER_ORACLE_PYTHON names another binary.
     */
    public static function python(): self
    {
        $binary = getenv('TRANSPILER_ORACLE_PYTHON') ?: 'python3';

        return new self('python3', [$binary, '-I', __DIR__.'/python.py'], [$binary, '-I', '-c', 'import sys; sys.exit(0 if sys.version_info >= (3, 11) else 1)'], unicode: [$binary, '-I', '-c', 'import unicodedata; print(unicodedata.unidata_version)']);
    }

    /**
     * Go, whose regexp package the program reads from the standard
     * library: the run was checked with Go 1.24. TRANSPILER_ORACLE_GO
     * names another binary. The build compiles the program, which each
     * batch then runs from Go's build cache.
     */
    public static function go(): self
    {
        $binary = getenv('TRANSPILER_ORACLE_GO') ?: 'go';

        return new self('go', [$binary, 'run', __DIR__.'/go.go'], [$binary, 'version'], false, [$binary, 'build', '-o', '\\' === \DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null', __DIR__.'/go.go'], [$binary, 'run', __DIR__.'/go.go', '-unicode']);
    }

    /**
     * The regex crate rust/Cargo.lock names, built by Cargo into the
     * temporary directory of the system: the build compiles it, fetching
     * the crate the first time, and each batch runs what it built.
     * TRANSPILER_ORACLE_CARGO names another binary.
     */
    public static function rust(): self
    {
        return self::cargo('rust');
    }

    /**
     * The regex crate as a project locked it on the day of an older
     * release, "1.9.6" or "1.13.0": rust-1.9.6/Cargo.lock and
     * rust-1.13.0/Cargo.lock name that release with regex-syntax and
     * regex-automata at the lowest versions it asks for, where
     * rust/Cargo.lock names the newest of each. The program is the one
     * rust/ holds, built once per lock.
     */
    public static function rustLocked(string $release): self
    {
        return self::cargo('rust-'.$release);
    }

    /**
     * Whether the engine is installed, and recent enough for the script.
     */
    public function isAvailable(): bool
    {
        $process = @proc_open($this->probe, ProcessPipes::descriptors(), $pipes);
        if (!\is_resource($process)) {
            return false;
        }

        ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return 0 === proc_close($process);
    }

    /**
     * The Unicode version of the tables the engine reads its properties
     * from, in three parts, "17.0.0"; null when it does not say.
     */
    public function unicodeVersion(): ?string
    {
        if ([] === $this->unicode) {
            return null;
        }

        $process = @proc_open($this->unicode, ProcessPipes::descriptors(), $pipes);
        if (!\is_resource($process)) {
            return null;
        }

        [$output] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (0 !== proc_close($process) || 1 !== preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?$/', trim($output), $parts)) {
            return null;
        }

        return \sprintf('%d.%d.%d', $parts[1], $parts[2], $parts[3] ?? 0);
    }

    /**
     * Build what the engine runs: null once it is built, or nothing is to
     * be, else what the toolchain said. A toolchain that is installed and
     * cannot build, a crate it cannot fetch or a program it cannot compile,
     * is a failure of the run, never a reason to skip it.
     */
    public function buildError(): ?string
    {
        if (null === $this->build) {
            return null;
        }

        $process = @proc_open($this->build, ProcessPipes::descriptors(), $pipes);
        if (!\is_resource($process)) {
            return implode(' ', $this->build).' did not start.';
        }

        [$output, $error] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return 0 === proc_close($process) ? null : trim($error."\n".$output);
    }

    /**
     * @param list<EngineCase> $cases
     *
     * @return list<EngineResult> one result per case, in order
     */
    public function run(array $cases): array
    {
        $results = [];
        foreach (array_chunk($cases, self::BATCH) as $batch) {
            array_push($results, ...$this->runSplitting($batch));
        }

        return $results;
    }

    /**
     * @param string $project the directory beside this file that holds the Cargo.toml and the Cargo.lock
     */
    private static function cargo(string $project): self
    {
        $binary = getenv('TRANSPILER_ORACLE_CARGO') ?: 'cargo';
        $built = ['--quiet', '--release', '--locked', '--manifest-path', __DIR__.'/'.$project.'/Cargo.toml', '--target-dir', sys_get_temp_dir().'/php-regex-transpiler-oracle-'.$project];

        return new self('rust', [$binary, 'run', ...$built], [$binary, '--version'], true, [$binary, 'build', ...$built], [$binary, 'run', ...$built, '--', '--unicode']);
    }

    /**
     * @param list<EngineCase> $cases
     *
     * @return list<EngineResult>
     */
    private function runSplitting(array $cases): array
    {
        $results = $this->runBatch($cases);
        if (null !== $results) {
            return $results;
        }

        if (1 === \count($cases)) {
            return [['error' => null, 'results' => [], 'unassigned' => [], 'timedOut' => true]];
        }

        $half = intdiv(\count($cases), 2);

        return [...$this->runSplitting(\array_slice($cases, 0, $half)), ...$this->runSplitting(\array_slice($cases, $half))];
    }

    /**
     * @param list<EngineCase> $cases
     *
     * @return list<EngineResult>|null null when the engine outlived its time or crashed
     */
    private function runBatch(array $cases): ?array
    {
        $input = json_encode(['cases' => $cases], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        $process = proc_open($this->command, ProcessPipes::descriptors(true), $pipes);
        if (!\is_resource($process)) {
            throw new \RuntimeException(\sprintf('%s did not start.', $this->name));
        }

        // The scripts read the whole batch before they write anything.
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $errors = '';
        $deadline = microtime(true) + self::SECONDS;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                return null;
            }

            if (false === stream_select($read, $write, $except, 0, (int) min(200000, $left * 1000000))) {
                break;
            }

            $output .= (string) stream_get_contents($pipes[1]);
            $errors .= (string) stream_get_contents($pipes[2]);
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        // An engine that crashes on a pattern, as Node 20 does on some under
        // the v flag, answers nothing for the batch: it is split as one
        // that outlives its time is.
        if (0 !== $status) {
            return null;
        }

        $decoded = json_decode($output, true);
        if (!\is_array($decoded) || \count($decoded) !== \count($cases)) {
            throw new \RuntimeException(\sprintf('%s wrote no result for each case: %s', $this->name, $errors));
        }

        return array_map(self::result(...), array_values($decoded));
    }

    /**
     * One case's result as the script wrote it, its shape checked.
     *
     * @return EngineResult
     */
    private static function result(mixed $value): array
    {
        if (!\is_array($value) || !\array_key_exists('error', $value) || !\is_array($value['results'] ?? null) || !\is_array($value['unassigned'] ?? null)) {
            throw new \RuntimeException('The engine wrote a result of another shape: '.json_encode($value));
        }

        $results = [];
        foreach ($value['results'] as $spans) {
            $results[] = null === $spans ? null : array_map(self::span(...), array_values((array) $spans));
        }

        return [
            'error' => \is_string($value['error']) ? $value['error'] : null,
            'results' => $results,
            'unassigned' => array_map(static fn (mixed $flag): bool => true === $flag, array_values($value['unassigned'])),
        ];
    }

    /**
     * @return array{int, int}|null
     */
    private static function span(mixed $span): ?array
    {
        if (null === $span) {
            return null;
        }

        if (!\is_array($span) || !\is_int($span[0] ?? null) || !\is_int($span[1] ?? null)) {
            throw new \RuntimeException('The engine wrote a span of another shape: '.json_encode($span));
        }

        return [$span[0], $span[1]];
    }
}
