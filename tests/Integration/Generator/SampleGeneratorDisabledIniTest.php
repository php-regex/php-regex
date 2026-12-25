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

namespace PHPRegex\Tests\Integration\Generator;

use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where ini_get() is disabled, nothing tells whether the JIT runs: it is
 * taken to, as it does by default, and no string it may refuse is given. A
 * disabled function is set per process: the case runs in a PHP of its own.
 */
final class SampleGeneratorDisabledIniTest extends TestCase
{
    use PcreGates;

    #[Test]
    public function test_a_lookbehind_is_read_where_the_settings_cannot_be(): void
    {
        $this->requiresCompile('/(?<!b?+)b/');
        $this->assertSame(1, preg_match('/(?<=a)b/', 'ab'), 'What the generator gives is a match.');
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(?<!b?+)b/'), 'b'), 'The interpreter.');
        if (self::runsTheJit()) {
            $this->assertSame(0, JitInAFreshProcess::matched('/(?<!b?+)b/', 'b'), 'The JIT.');
        }

        $code = 'require '.var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true).';'
            .'echo (new \PHPRegex\Generator\SampleGenerator(seed: 1))->generate("/(?<=a)b/"), " ";'
            .'try { echo (new \PHPRegex\Generator\SampleGenerator(seed: 1))->generate("/(?<!b?+)b/"); }'
            .'catch (\PHPRegex\Generator\Exception\SampleGenerationException $refused) { echo str_contains($refused->getMessage(), "The JIT refuses") ? "none" : $refused->getMessage(); }';
        $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'disable_functions=ini_get', '-r', $code], ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors.$output);
        $this->assertSame('ab none', $output);
    }
}
