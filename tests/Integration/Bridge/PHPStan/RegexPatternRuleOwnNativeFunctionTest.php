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
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

/**
 * A function the project declares under the name of a native one,
 * preg_match() in its namespace, is its own: the calls PHP sends it carry
 * no pattern, as `regex lint` reads them. One a library declares under
 * vendor/, Safe\preg_match(), is a drop-in, read as the native function.
 *
 * PHPStan prints the declaration of a native function to reflect it, with
 * the PHP parser of its phar: in a process where another test loaded an
 * older one, the two mix, and the printer calls a method the older one
 * does not have.
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
#[RunTestsInSeparateProcesses]
final class RegexPatternRuleOwnNativeFunctionTest extends RuleTestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/OwnNativeFunctionFixture.php';

    private const OFFSET_FIXTURE = __DIR__.'/Fixtures/OwnNativeOffsetFixture.php';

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
            require self::OFFSET_FIXTURE;
            ob_end_clean();
        }
    }

    #[Test]
    public function test_a_function_of_the_project_named_as_a_native_one_is_not_read(): void
    {
        // PHP sends the project's function the unqualified, the qualified
        // and the relative calls, the library's function the next one; the
        // last reaches preg_match() itself and prints nothing.
        $this->assertSame("own:/(a+)+$/\nown:/(b+)+$/\nown:/(c+)+$/\nsafe:/(d+)+$/\n", self::runPhp(self::FIXTURE));

        $this->assertSame([31, 32], $this->lines(self::FIXTURE, RegexPatternRule::IDENTIFIER_REDOS));
    }

    /**
     * The same with an offset: the project's function takes its own, and
     * the native call beside it is reported where the constant the class
     * inherits starts the search past the subject's start.
     */
    #[Test]
    public function test_an_offset_given_to_a_function_of_the_project_is_not_read(): void
    {
        // Past the subject's start "^" fails, and the pattern finds nothing.
        $this->assertSame("own:1\nown:2\n0\n1\n0\n", self::runPhp(self::OFFSET_FIXTURE));

        $this->assertSame([37, 39], $this->lines(self::OFFSET_FIXTURE, RegexPatternRule::IDENTIFIER_REDOS_SEARCH));
    }

    /**
     * Built without the reflection, the rule cannot tell which function a
     * call reaches: each one named as a native function is read.
     */
    #[Test]
    public function test_without_the_reflection_every_call_named_as_a_native_one_is_read(): void
    {
        $this->withReflection = false;

        $this->assertSame([28, 29, 30, 31, 32], $this->lines(self::FIXTURE, RegexPatternRule::IDENTIFIER_REDOS));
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
     * What PHP prints running the fixture.
     */
    private static function runPhp(string $file): string
    {
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        $error = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $error);

        return $output;
    }

    /**
     * The lines of the fixture an error of the identifier is reported at.
     *
     * @return list<int>
     */
    private function lines(string $file, string $identifier): array
    {
        $lines = array_values(array_unique(array_map(
            static fn (Error $error): int => (int) $error->getLine(),
            array_filter(
                $this->gatherAnalyserErrors([$file]),
                static fn (Error $error): bool => $identifier === $error->getIdentifier(),
            ),
        )));
        sort($lines);

        return $lines;
    }
}
