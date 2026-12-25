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
 * Runs the playground's PHP driver the way the browser engine does, on the
 * local PHP: one process per request, the input in a JSON file, the answer
 * as one JSON document between two record separators on stdout.
 *
 * The driver exists twice: the source in the tree, which the tests run over
 * src/, and its stripped copy inside the bundle, which they run over the
 * bundle's own files, the combination a visitor actually runs. Both go
 * through here.
 *
 * @phpstan-type Engine array{php: string, pcre: string, jit: bool, backtrackLimit: int}
 * @phpstan-type Target array{php: string, pcre: string}
 * @phpstan-type Input array{regexBytes: int, subjectBytes: int, truncated: bool}
 * @phpstan-type Delimited array{delimiter: string, flags: string, bodyStart: int, bodyEnd: int}
 * @phpstan-type Node array{type: string, start: int, end: int}
 * @phpstan-type Capture array{string, int, int}
 * @phpstan-type Matches array{count: int, found: int|null, error: string, shown: int, cap: int, names: array<int, string>, sets: list<array<int, Capture>>, marks: list<?string>}
 * @phpstan-type Fault array{source: string, class: ?string, message: string, position: ?int, code: ?string, hint: ?string}
 * @phpstan-type Finding array{id: string, message: string, offset: ?int, end: ?int, severity: string, hint: ?string}
 * @phpstan-type Token list{int, int, string}
 * @phpstan-type Analysis array{protocol: int, notices: list<string>, engine: Engine, library: array{version: string, jsonDumper: int}, target: Target, input: Input, delimited: Delimited|null, unitOf: list<int>, ast: array<string, mixed>|null, tokens: list<Token>|null, groupNames: array<int, string>, explain: ?string, errors: list<Fault>, engineError: ?string, matches: Matches|null, timing: array{analyzeMs: float, matchMs: float|null}}
 * @phpstan-type Match array{protocol: int, notices: list<string>, engine: Engine, input: Input, engineError: ?string, matches: Matches|null, timing: array{matchMs: float}}
 * @phpstan-type Lint array{protocol: int, notices: list<string>, lint: list<Finding>|null, timing: array{lintMs: float}}
 * @phpstan-type Description array{protocol: int, notices: list<string>, index: int, start: ?int, end: ?int, text: ?string}
 * @phpstan-type Format array{protocol: int, notices: list<string>, format: array{pattern: string, changed: bool, refusal: array{code: string, message: string}|null}|null, error: Fault|null, timing: array{formatMs: float}}
 * @phpstan-type Hotspot array{start: int, end: int, severity: string, pattern: string, trigger: ?string}
 * @phpstan-type Confirmation array{confirmed: bool, evidence: ?string, backtrack_limit: ?int, samples: list<array<string, mixed>>}
 * @phpstan-type Verdict array{severity: string, complexity: string, degree: int|null, lower_bound: bool, mode: string, confirmed: bool, error: ?string, hotspots: list<Hotspot>, witness: array{prefix: string, pump: string, suffix: string, call: string, min_repetitions: int|null, min_repetitions_under_jit: int|null}|null, confirmation: Confirmation|null, linear: bool, attack: ?string, least?: string|null, replay_error: ?string}
 * @phpstan-type Redos array{protocol: int, notices: list<string>, redos: Verdict|null, error: Fault|null, timing: array{redosMs: float}}
 * @phpstan-type TranspileDocument array{dialect: string, source: string, pattern: string, flags: string, literal: string, constructor: string, warnings: list<string>, notes: list<string>}
 * @phpstan-type Transpile array{protocol: int, notices: list<string>, transpile: TranspileDocument|null, refusal: array{message: string}|null, error: Fault|null, timing: array{transpileMs: float}}
 * @phpstan-type Samples array{protocol: int, notices: list<string>, samples: array{matching: list<string>, nonMatching: list<string>, seed: int, dropped: int}|null, error: Fault|null, timing: array{samplesMs: float}}
 * @phpstan-type Check array{matched: ?int, error: ?string, groups: array<int|string, array{string, int}|null>|null}
 * @phpstan-type Checks array{protocol: int, notices: list<string>, engine: Engine, checks: list<Check>, timing: array{checkMs: float}}
 * @phpstan-type Export array{protocol: int, notices: list<string>, export: array{method: string, class: string, assertions: int, linear: bool, refused: int}|null, error: Fault|null, timing: array{exportMs: float}}
 * @phpstan-type Call array{protocol: int, notices: list<string>, engine: Engine, input: Input, engineError: ?string, matches: Matches|null, call: array{function: string, flags: list<string>, returned: string, count: int|null, dump: string, dumpCut: bool, error: ?string, spelled: bool, text: string|null, replaced: list<array{string, int, int}>|null, replacedShown: int|null, replacedTotal: int|null, pieces: list<array{text: string, offset: int, captured: bool}>|null, piecesShown: int|null, piecesTotal: int|null, kept: list<array{key: int, text: string}>|null, keptShown: int|null, keptTotal: int|null, lines: list<array{start: int, end: int, unit: int, kept: bool}>|null, linesShown: int|null, linesTotal: int|null}|null, callError: ?string, timing: array{matchMs: float}}
 * @phpstan-type Extract array{protocol: int, notices: list<string>, extract: array{patterns: list<string>}|null, error: Fault|null}
 * @phpstan-type Diagram array{protocol: int, notices: list<string>, diagram: array{svg: string, mermaid: string}|null, error: Fault|null, timing: array{diagramMs: float}}
 * @phpstan-type Compare array{protocol: int, notices: list<string>, compare: array{verdict: string, leftOnly: ?string, rightOnly: ?string, leftOnlyEscaped: ?string, rightOnlyEscaped: ?string, leftOnlyPrintable: bool, rightOnlyPrintable: bool}|null, refusal: array{side: null, kind: string, message: string, phase: ?string, limit: ?int}|null, error: array{source: string, class: ?string, message: string, position: ?int, code: ?string, hint: ?string, side: string|null}|null, timing: array{compareMs: float}}
 */
final class PlaygroundDriver
{
    public const ROOT = __DIR__.'/../..';
    public const TREE_DRIVER = self::ROOT.'/docs/assets/playground/driver.php';
    public const BUNDLE = self::ROOT.'/docs/assets/playground/bundle.json';
    public const DEFAULT_DATA = self::ROOT.'/docs/_data/playground.json';
    public const SRC = self::ROOT.'/src';

    /**
     * @var array{driver: string, root: string}|null
     */
    private static ?array $extracted = null;

    /**
     * The two drivers and the roots they run over: the tree's over src/,
     * the bundle's over the bundle's files.
     *
     * @return iterable<string, array{driver: string, root: string}>
     */
    public static function drivers(): iterable
    {
        yield 'tree driver over src/' => ['driver' => self::TREE_DRIVER, 'root' => self::SRC];

        $bundle = self::extractBundle();
        yield 'bundled driver over the bundle' => ['driver' => $bundle['driver'], 'root' => $bundle['root']];
    }

    /**
     * @param array<string, mixed> $input the request, as the worker writes it
     * @param list<string>         $ini   extra ini settings, as "name=value"
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public static function run(string $driver, string $root, array $input, array $ini = [], int $requireTimes = 1): array
    {
        $dir = sys_get_temp_dir().'/phpregex-playground-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $inputFile = $dir.'/in.json';
        file_put_contents($inputFile, json_encode($input, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE));
        $runner = $dir.'/run.php';
        $requires = str_repeat(sprintf('require %s;', var_export($driver, true)), $requireTimes);
        file_put_contents($runner, sprintf(
            '<?php define("PHPREGEX_PLAYGROUND_ROOT", %s); %s echo phpregex_playground_run(%s);',
            var_export($root, true),
            $requires,
            var_export($inputFile, true),
        ));

        // The local php.ini stays: a PHP that loads mbstring from conf.d
        // would have none under -n. Only a prepend file is set aside. The
        // page runs the driver on a 32-bit PHP under memory_limit=128M,
        // where an array takes about half of what it takes on the 64-bit
        // PHP of the tests: the 128M of a machine's php.ini is no measure of
        // the page, and the driver runs without a limit unless a test sets
        // one (a later -d wins).
        $command = [\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL', '-d', 'memory_limit=-1'];
        foreach ($ini as $setting) {
            $command[] = '-d';
            $command[] = $setting;
        }
        $command[] = $runner;

        $stdoutFile = $dir.'/out';
        $stderrFile = $dir.'/err';
        $process = proc_open($command, [1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']], $pipes);
        \assert(\is_resource($process));

        $deadline = microtime(true) + 20.0;
        do {
            $status = proc_get_status($process);
            if ($status['running']) {
                usleep(5000);
            }
        } while ($status['running'] && microtime(true) < $deadline);

        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);
            self::remove($dir);

            return ['exit' => 124, 'stdout' => '', 'stderr' => 'stopped after 20 s'];
        }

        $exit = $status['exitcode'];
        proc_close($process);
        $result = [
            'exit' => $exit,
            'stdout' => (string) file_get_contents($stdoutFile),
            'stderr' => (string) file_get_contents($stderrFile),
        ];
        self::remove($dir);

        return $result;
    }

    /**
     * The JSON document inside the envelope, in the driver's shape.
     *
     * @param array{exit: int, stdout: string, stderr: string} $run
     *
     * @return array<string, mixed>
     */
    public static function payload(array $run): array
    {
        if (1 !== preg_match('/\A\x1e(.*)\x1e\z/s', $run['stdout'], $m)) {
            throw new \RuntimeException(\sprintf("No envelope on stdout (exit %d).\nstdout: %s\nstderr: %s", $run['exit'], $run['stdout'], $run['stderr']));
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode($m[1], true, 8192, \JSON_THROW_ON_ERROR);

        return $payload;
    }

    /**
     * Runs a request and returns its payload, untyped: for the envelope
     * itself and the answers that carry no shape (a fatal, an unknown op).
     *
     * @param array<string, mixed> $input
     * @param list<string>         $ini
     *
     * @return array<string, mixed>
     */
    public static function ask(string $driver, string $root, array $input, array $ini = []): array
    {
        return self::payload(self::run($driver, $root, $input, $ini));
    }

    /**
     * @param Target|null  $target
     * @param list<string> $ini
     *
     * @return Analysis
     */
    public static function analyze(string $driver, string $root, string $regex, string $subject, ?array $target = null, array $ini = [], bool $match = true): array
    {
        $input = ['op' => 'analyze', 'regex' => $regex, 'subject' => $subject, 'match' => $match];
        if (null !== $target) {
            $input['target'] = $target;
        }
        /** @var Analysis $answer */
        $answer = self::ask($driver, $root, $input, $ini);

        return $answer;
    }

    /**
     * @param list<string> $ini
     *
     * @return Match
     */
    public static function match(string $driver, string $root, string $regex, string $subject, array $ini = []): array
    {
        /** @var Match $answer */
        $answer = self::ask($driver, $root, ['op' => 'match', 'regex' => $regex, 'subject' => $subject], $ini);

        return $answer;
    }

    /**
     * The match op with the visitor's call asked for: the function, its
     * flags, the replacement and the limit are the request's extra fields.
     *
     * @param array<string, mixed> $fields
     * @param list<string>         $ini
     *
     * @return Call
     */
    public static function call(string $driver, string $root, string $regex, string $subject, array $fields = [], array $ini = []): array
    {
        /** @var Call $answer */
        $answer = self::ask($driver, $root, ['op' => 'match', 'regex' => $regex, 'subject' => $subject] + $fields, $ini);

        return $answer;
    }

    /**
     * @param Target|null $target
     *
     * @return Lint
     */
    public static function lint(string $driver, string $root, string $regex, ?array $target = null): array
    {
        $input = ['op' => 'lint', 'regex' => $regex];
        if (null !== $target) {
            $input['target'] = $target;
        }
        /** @var Lint $answer */
        $answer = self::ask($driver, $root, $input);

        return $answer;
    }

    /**
     * @param Target|null $target
     *
     * @return Description
     */
    public static function describe(string $driver, string $root, string $regex, int $index, ?array $target = null): array
    {
        $input = ['op' => 'describe', 'regex' => $regex, 'index' => $index];
        if (null !== $target) {
            $input['target'] = $target;
        }
        /** @var Description $answer */
        $answer = self::ask($driver, $root, $input);

        return $answer;
    }

    /**
     * One of the tool requests (format, redos, transpile, samples, check,
     * export): the op's own fields on top of the regex, judged for the
     * target when one is given.
     *
     * @param array<string, mixed> $fields
     * @param Target|null          $target
     * @param list<string>         $ini
     *
     * @return array<string, mixed>
     */
    public static function tool(string $driver, string $root, string $op, string $regex, array $fields = [], ?array $target = null, array $ini = []): array
    {
        $input = ['op' => $op, 'regex' => $regex] + $fields;
        if (null !== $target) {
            $input['target'] = $target;
        }

        return self::ask($driver, $root, $input, $ini);
    }

    /**
     * @return Extract
     */
    public static function extract(string $driver, string $root, string $code): array
    {
        /** @var Extract $answer */
        $answer = self::ask($driver, $root, ['op' => 'extract', 'code' => $code]);

        return $answer;
    }

    /**
     * @param Target|null $target
     *
     * @return Diagram
     */
    public static function diagram(string $driver, string $root, string $regex, ?array $target = null): array
    {
        $input = ['op' => 'diagram', 'regex' => $regex];
        if (null !== $target) {
            $input['target'] = $target;
        }
        /** @var Diagram $answer */
        $answer = self::ask($driver, $root, $input);

        return $answer;
    }

    /**
     * @param Target|null $target
     *
     * @return Compare
     */
    public static function compare(string $driver, string $root, string $left, string $right, ?array $target = null): array
    {
        $input = ['op' => 'compare', 'left' => $left, 'right' => $right];
        if (null !== $target) {
            $input['target'] = $target;
        }
        /** @var Compare $answer */
        $answer = self::ask($driver, $root, $input);

        return $answer;
    }

    /**
     * A node of a dumped document, by key: the essentials every node carries.
     *
     * @param array<string, mixed> $document
     *
     * @return Node
     */
    public static function node(array $document, string $key): array
    {
        $node = $document[$key] ?? null;
        if (!\is_array($node) || !\is_string($node['type'] ?? null) || !\is_int($node['start'] ?? null) || !\is_int($node['end'] ?? null)) {
            throw new \RuntimeException(\sprintf('No node under "%s".', $key));
        }

        return ['type' => $node['type'], 'start' => $node['start'], 'end' => $node['end']];
    }

    /**
     * The bundle's files written to a temporary directory, once per process:
     * the driver at <dir>/driver.php, the library under <dir>/src.
     *
     * @return array{driver: string, root: string}
     */
    public static function extractBundle(): array
    {
        if (null !== self::$extracted) {
            return self::$extracted;
        }

        $bundle = self::bundle();
        $dir = sys_get_temp_dir().'/phpregex-playground-bundle-'.bin2hex(random_bytes(6));
        mkdir($dir);
        foreach ($bundle['files'] as $path => $source) {
            $target = $dir.'/'.$path;
            if (!is_dir(\dirname($target))) {
                mkdir(\dirname($target), 0o777, true);
            }
            file_put_contents($target, $source);
        }

        return self::$extracted = ['driver' => $dir.'/driver.php', 'root' => $dir.'/src'];
    }

    /**
     * @return array{manifest: array<string, mixed>, files: array<string, string>}
     */
    public static function bundle(): array
    {
        /** @var array{manifest: array<string, mixed>, files: array<string, string>} $bundle */
        $bundle = json_decode((string) file_get_contents(self::BUNDLE), true, 512, \JSON_THROW_ON_ERROR);

        return $bundle;
    }

    private static function remove(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}
