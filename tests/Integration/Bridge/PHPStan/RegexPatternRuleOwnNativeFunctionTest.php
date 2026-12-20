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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan;

use PHPRegex\PHPStan\RegexPatternRule;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A function the project declares under the name of a native one,
 * preg_match() in its namespace, is its own: the calls PHP sends it carry
 * no pattern, as `regex lint` reads them. One a library declares under
 * vendor/, Safe\preg_match(), is a drop-in, read as the native function.
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleOwnNativeFunctionTest extends RuleTestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/OwnNativeFunctionFixture.php';

    private bool $withReflection = true;

    /**
     * The functions of the fixture, declared before PHPStan reads any
     * file: the reflection of the test finds them, as PHPStan finds those
     * of the analysed paths, and remembers a function it did not find.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\function_exists('PHPRegex\\Tests\\Integration\\Bridge\\PHPStan\\Fixtures\\OwnNative\\preg_match')) {
            ob_start();
            require self::FIXTURE;
            ob_end_clean();
        }
    }

    #[Test]
    public function test_a_function_of_the_project_named_as_a_native_one_is_not_read(): void
    {
        // PHP sends the project's function the unqualified, the qualified
        // and the relative calls, the library's function the next one; the
        // last reaches preg_match() itself and prints nothing.
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', self::FIXTURE], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        $error = (string) \stream_get_contents($pipes[2]);
        $this->assertSame(0, \proc_close($process), $error);
        $this->assertSame("own:/(a+)+$/\nown:/(b+)+$/\nown:/(c+)+$/\nsafe:/(d+)+$/\n", $output);

        $this->assertSame([31, 32], $this->redosLines());
    }

    /**
     * Built without the reflection, the rule cannot tell which function a
     * call reaches: each one named as a native function is read.
     */
    #[Test]
    public function test_without_the_reflection_every_call_named_as_a_native_one_is_read(): void
    {
        $this->withReflection = false;

        $this->assertSame([28, 29, 30, 31, 32], $this->redosLines());
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'checks' => [
                'lint' => ['enabled' => false],
                'redos' => ['enabled' => true, 'threshold' => 'low'],
                'optimizations' => ['enabled' => false],
            ],
        ], reflectionProvider: $this->withReflection ? $this->createReflectionProvider() : null);
    }

    /**
     * @return list<int>
     */
    private function redosLines(): array
    {
        $lines = array_values(array_unique(array_map(
            static fn (Error $error): int => (int) $error->getLine(),
            array_filter(
                $this->gatherAnalyserErrors([self::FIXTURE]),
                static fn (Error $error): bool => RegexPatternRule::IDENTIFIER_REDOS === $error->getIdentifier(),
            ),
        )));
        sort($lines);

        return $lines;
    }
}
