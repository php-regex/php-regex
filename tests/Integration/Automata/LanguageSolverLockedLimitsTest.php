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

namespace PHPRegex\Tests\Integration\Automata;

use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A host that disables ini_set(), or locks the limits (a php_admin_value),
 * leaves the confirmation of a counterexample under its own. A disabled
 * function is set per process: each case runs in a PHP of its own.
 */
final class LanguageSolverLockedLimitsTest extends TestCase
{
    #[Test]
    public function test_a_counterexample_is_confirmed_where_the_limits_are_locked(): void
    {
        $subject = str_repeat('a', 20).'b';
        $this->assertSame([1, 0], [preg_match('/a{20}b/', $subject), preg_match('/a{20}c/', $subject)], 'Oracle.');

        $locked = 'namespace PHPRegex\\Parser\\Engine { function ini_set($key, $value) { return false; } }';
        foreach (['disabled' => ['ini_set', ''], 'locked' => ['', $locked]] as $host => [$disabled, $prelude]) {
            $script = $prelude.' namespace { require '.var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true).';'
                .'echo (new \\PHPRegex\\Automata\\LanguageSolver())->matchEquivalent("/a{20}b/", "/a{20}c/")->counterExample; }';
            $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'disable_functions='.$disabled, '-r', $script], ProcessPipes::descriptors(), $pipes);
            $this->assertIsResource($process);
            [$output, $errors] = ProcessPipes::drain($pipes);
            fclose($pipes[1]);
            fclose($pipes[2]);

            $this->assertSame([0, $subject], [proc_close($process), $output], $host.': '.$errors);
        }
    }
}
