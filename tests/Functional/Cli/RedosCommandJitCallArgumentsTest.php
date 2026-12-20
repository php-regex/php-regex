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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\Command\RedosCommand;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Parser\Engine\NoJit;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreError;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\TestUtils\OutputFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The benchmark runs a pattern holding a call that returns groups without
 * the JIT where the running PCRE2 is 10.47 to 10.49, whose JIT writes out
 * of bounds on a possessive group such a call returns (advisory
 * GHSA-xp6h-2mfg-88g9, fixed in 10.50), "--jit 1" or not, and says so where
 * it names the JIT setting. The other one runs under the same engine, so
 * the two compare.
 *
 * A run on a shape the JIT brings down is a PHP process of its own, so
 * that it cannot take the suite with it; a call that returns groups the
 * JIT of 10.49 answers on runs here.
 */
final class RedosCommandJitCallArgumentsTest extends TestCase
{
    use PcreGates;

    private const CRASHING = '/(a(?R(1)))*+b/';

    /**
     * @return iterable<string, array{arguments: list<string>}>
     */
    public static function provideRuns(): iterable
    {
        yield 'the pattern holds the call' => ['arguments' => [self::CRASHING]];
        yield 'the safe pattern holds the call' => ['arguments' => ['/(a)+b/', '--safe', self::CRASHING]];
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideRuns')]
    public function test_a_call_returning_groups_is_benchmarked_without_the_jit_of_pcre2_10_47_to_10_49(array $arguments): void
    {
        $this->requiresPcre2('10.47', self::CRASHING);
        $writesOutOfBounds = !PcreTarget::runtime()->pcreAtLeast('10.50');

        // Oracle: the JIT brings PHP down on the pattern, the interpreter
        // matches.
        if ($writesOutOfBounds && self::runsTheJit()) {
            $this->assertFalse(JitInAFreshProcess::answers(self::CRASHING, 'aaab'), 'Oracle: the JIT brings PHP down.');
        }
        $this->assertSame(1, preg_match('/(*NO_JIT)(a(?R(1)))*+b/', 'aaab'));

        [$exitCode, $stdout, $stderr] = self::redos([...$arguments, '--format=json']);

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertIsArray($document['runtime'] ?? null);
        $this->assertSame(!$writesOutOfBounds, $document['runtime']['jit'] ?? null);
        $this->assertIsArray($document['bench'] ?? null);
        foreach ($document['bench'] as $label => $run) {
            $this->assertIsArray($run);
            $this->assertSame('match', $run['result'] ?? null, (string) $label);
        }

        [$exitCode, $stdout, $stderr] = self::redos($arguments);

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $this->assertSame(1, preg_match('/^PCRE JIT\s*+: (.*)$/m', $stdout, $line), $stdout);
        $this->assertSame($writesOutOfBounds ? '0 (the interpreter: the JIT of PCRE2 '.PcreTarget::runtime()->pcreVersion.' writes out of bounds on a call that returns groups)' : '1', $line[1]);

        $this->requiresJit(self::CRASHING);
    }

    /**
     * A pattern whose body holds every delimiter "(*NO_JIT)" could move it
     * to takes no verb: the command turns the JIT off for the run instead,
     * so the crashing shape before the class runs in the interpreter there
     * too.
     */
    #[Test]
    public function test_a_call_returning_groups_with_no_room_for_the_verb_runs_without_the_jit(): void
    {
        $pattern = "_(a(?R(1)))*+b[)#~%!@;,\x01}{><[]_";
        $this->requiresPcre2('10.47', $pattern);
        $writesOutOfBounds = !PcreTarget::runtime()->pcreAtLeast('10.50');
        $this->assertSame($pattern, NoJit::pattern($pattern), 'The verb finds no delimiter.');

        // Oracle: the JIT brings PHP down on the pattern, the interpreter
        // matches.
        if ($writesOutOfBounds && self::runsTheJit()) {
            $this->assertFalse(JitInAFreshProcess::answers($pattern, 'aaab)'), 'Oracle: the JIT brings PHP down.');
        }
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        try {
            $this->assertSame(1, preg_match($pattern, 'aaab)'));
        } finally {
            ini_set('pcre.jit', $jit);
        }

        [$exitCode, $stdout, $stderr] = self::redos([$pattern, '--format=json'], 'aaab)');

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertIsArray($document['runtime'] ?? null);
        $this->assertSame(!$writesOutOfBounds, $document['runtime']['jit'] ?? null);
        $this->assertIsArray($document['bench'] ?? null);
        $this->assertIsArray($document['bench']['pattern'] ?? null);
        $this->assertSame('match', $document['bench']['pattern']['result'] ?? null);

        $this->requiresJit($pattern);
    }

    /**
     * Where ini_set() is disabled too, nothing can keep the JIT of 10.47 to
     * 10.49 off such a pattern: the command refuses it rather than bring
     * PHP down.
     */
    #[Test]
    public function test_a_call_returning_groups_the_jit_cannot_be_kept_off_is_refused(): void
    {
        $pattern = "_(a(?R(1)))*+b[)#~%!@;,\x01}{><[]_";
        $this->requiresPcre2('10.47', $pattern);
        $writesOutOfBounds = !PcreTarget::runtime()->pcreAtLeast('10.50');

        // Oracle: PHP compiles the pattern, the interpreter matches.
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        try {
            $this->assertSame(1, preg_match($pattern, 'aaab)'));
        } finally {
            ini_set('pcre.jit', $jit);
        }

        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'pcre.jit=1', '-d', 'disable_functions=ini_set', \dirname(__DIR__, 3).'/bin/regex', '--no-ansi', 'redos', $pattern, '--input', 'aaab)', '--iterations', '1', '--warmup', '0'],
            ProcessPipes::descriptors(),
            $pipes,
        );
        $this->assertIsResource($process);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        // From 10.50 the JIT sizes the group, and the pattern runs under it.
        $this->assertSame($writesOutOfBounds ? 2 : 0, proc_close($process), $stdout.$stderr);
        if ($writesOutOfBounds) {
            $this->assertStringContainsString('Error: The JIT of PCRE2 '.PcreTarget::runtime()->pcreVersion.' writes out of bounds on a call that returns groups, and neither "(*NO_JIT)" nor ini_set() can turn it off for this pattern.', $stdout.$stderr);
        }
    }

    /**
     * A back reference repeated with a possessive count range runs without
     * the JIT where the running PCRE2 is 10.48 or 10.49, whose JIT may
     * leave out the room for its count and write past its memory (advisory
     * GHSA-q9x7-hgmq-fm6m, fixed in 10.50), "--jit 1" or not, and the
     * setting shown says why. Oracle: a PHP of its own dies on the pattern
     * and "aaab" under the JIT of those releases, the interpreter finds no
     * match.
     */
    #[Test]
    public function test_a_possessive_reference_range_is_benchmarked_without_the_jit_of_pcre2_10_48_and_10_49(): void
    {
        $pattern = '/(*NO_START_OPT)(a+)\1{2,}+\x00a/iu';
        $running = PcreTarget::runtime();
        $writesOutOfBounds = $running->pcreAtLeast('10.48') && !$running->pcreAtLeast('10.50');

        if ($writesOutOfBounds && self::runsTheJit()) {
            $this->assertFalse(JitInAFreshProcess::answers($pattern, 'aaab'), 'Oracle: the JIT brings PHP down.');
        }
        $this->assertSame(0, preg_match(NoJit::pattern($pattern), 'aaab'));

        [$exitCode, $stdout, $stderr] = self::redos([$pattern, '--format=json']);

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertIsArray($document['runtime'] ?? null);
        $this->assertSame(!$writesOutOfBounds, $document['runtime']['jit'] ?? null);
        $this->assertIsArray($document['bench'] ?? null);
        $this->assertIsArray($document['bench']['pattern'] ?? null);
        $this->assertSame('no_match', $document['bench']['pattern']['result'] ?? null);

        [$exitCode, $stdout, $stderr] = self::redos([$pattern]);

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $this->assertSame(1, preg_match('/^PCRE JIT\s*+: (.*)$/m', $stdout, $line), $stdout);
        $this->assertSame($writesOutOfBounds ? '0 (the interpreter: the JIT of PCRE2 '.$running->pcreVersion.' writes out of bounds on a back reference repeated with a possessive count range)' : '1', $line[1]);

        $this->requiresJit($pattern);
    }

    /**
     * The same for a back reference repeated with a possessive count range
     * on 10.48 and 10.49: where ini_set() is disabled and the verb finds no
     * delimiter, the command refuses the pattern and names the range.
     * Oracle: the interpreter matches "aaab)".
     */
    #[Test]
    public function test_a_possessive_reference_range_the_jit_cannot_be_kept_off_is_refused(): void
    {
        $pattern = "_(a+)\\1{2,}+b[)#~%!@;,\x01}{><[]_";
        $running = PcreTarget::runtime();
        $writesOutOfBounds = $running->pcreAtLeast('10.48') && !$running->pcreAtLeast('10.50');
        $this->assertSame($pattern, NoJit::pattern($pattern), 'The verb finds no delimiter.');

        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        try {
            $this->assertSame(1, preg_match($pattern, 'aaab)'));
        } finally {
            ini_set('pcre.jit', $jit);
        }

        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'pcre.jit=1', '-d', 'disable_functions=ini_set', \dirname(__DIR__, 3).'/bin/regex', '--no-ansi', 'redos', $pattern, '--input', 'aaab)', '--iterations', '1', '--warmup', '0'],
            ProcessPipes::descriptors(),
            $pipes,
        );
        $this->assertIsResource($process);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        // Elsewhere the JIT reads the range right, and the pattern runs under it.
        $this->assertSame($writesOutOfBounds ? 2 : 0, proc_close($process), $stdout.$stderr);
        if ($writesOutOfBounds) {
            $this->assertStringContainsString('Error: The JIT of PCRE2 '.$running->pcreVersion.' writes out of bounds on a back reference repeated with a possessive count range, and neither "(*NO_JIT)" nor ini_set() can turn it off for this pattern.', $stdout.$stderr);
        }
    }

    /**
     * A pattern without such a call runs under the JIT, as asked.
     */
    #[Test]
    public function test_a_pattern_without_a_call_returning_groups_is_benchmarked_under_the_jit(): void
    {
        $this->assertSame(1, preg_match('/(a(?R)?)*+b/', 'aaab'));

        [$exitCode, $stdout, $stderr] = self::redos(['/(a(?R)?)*+b/', '--format=json']);

        $this->assertSame(0, $exitCode, $stdout.$stderr);
        $document = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertIsArray($document['runtime'] ?? null);
        $this->assertTrue($document['runtime']['jit'] ?? null);

        $this->requiresJit('/(a(?R)?)*+b/');
    }

    /**
     * The same, in this process, on a call that returns a group the JIT of
     * 10.49 answers on: nothing possessive is around it. Oracle: the
     * interpreter matches "aab".
     */
    #[Test]
    public function test_a_call_returning_groups_is_benchmarked_without_the_jit_in_this_process(): void
    {
        $pattern = '/(a)(?1(1))b/';
        $this->requiresPcre2('10.47', $pattern);
        $writesOutOfBounds = !PcreTarget::runtime()->pcreAtLeast('10.50');
        $this->assertSame(1, preg_match('/(*NO_JIT)(a)(?1(1))b/', 'aab'));

        [$exitCode, $stdout] = self::redosHere([$pattern, '--format=json']);

        $this->assertSame(0, $exitCode, $stdout);
        $document = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertIsArray($document['runtime'] ?? null);
        $this->assertSame(!$writesOutOfBounds, $document['runtime']['jit'] ?? null);
        $this->assertIsArray($document['bench'] ?? null);
        $this->assertIsArray($document['bench']['pattern'] ?? null);
        $this->assertSame('match', $document['bench']['pattern']['result'] ?? null);

        [$exitCode, $stdout] = self::redosHere(['/x/', '--safe', $pattern]);

        $this->assertSame(0, $exitCode, $stdout);
        $this->assertSame(1, preg_match('/^PCRE JIT\s*+: (.*)$/m', $stdout, $line), $stdout);
        $this->assertSame($writesOutOfBounds ? '0 (the interpreter: the JIT of PCRE2 '.PcreTarget::runtime()->pcreVersion.' writes out of bounds on a call that returns groups)' : '1', $line[1]);
    }

    /**
     * A pattern the library cannot read is benchmarked as asked: PHP
     * refuses "/(/" too, and the command fails on it.
     */
    #[Test]
    public function test_a_pattern_the_library_cannot_read_is_benchmarked_as_asked(): void
    {
        $this->assertFalse(@preg_match('/(/', ''), 'Oracle: PHP refuses "/(/".');
        $this->assertInstanceOf(PcreError::class, (new PcreEngine())->compile('/(/'));

        [$exitCode, $stdout] = self::redosHere(['/(/']);

        $this->assertSame(1, $exitCode, $stdout);
        $this->assertSame(1, preg_match('/^PCRE JIT\s*+: (.*)$/m', $stdout, $line), $stdout);
        $this->assertSame('1', $line[1]);
    }

    /**
     * Runs "regex redos" on the subject, "aaab" unless given, with the JIT
     * asked for.
     *
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private static function redos(array $arguments, string $subject = 'aaab'): array
    {
        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'pcre.jit=1', \dirname(__DIR__, 3).'/bin/regex', '--no-ansi', 'redos', ...$arguments, '--input', $subject, '--iterations', '1', '--warmup', '0', '--jit', '1'],
            ProcessPipes::descriptors(),
            $pipes,
        );
        self::assertIsResource($process);
        [$stdout, $stderr] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /**
     * Runs "regex redos" on "aab" in this process, with the JIT asked for,
     * the ini given back as it was.
     *
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private static function redosHere(array $arguments): array
    {
        $input = new Input(
            'redos',
            [...$arguments, '--input', 'aab', '--iterations', '1', '--warmup', '0', '--jit', '1'],
            new GlobalOptions(false, false, false, true, null, null),
            [],
        );

        $level = ob_get_level();
        ob_start();

        try {
            $exitCode = (new RedosCommand())->run($input, OutputFactory::create());
            $buffer = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exitCode, $buffer];
    }
}
