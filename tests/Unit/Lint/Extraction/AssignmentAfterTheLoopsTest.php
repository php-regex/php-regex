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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An assignment written after a read reaches it only in a loop that
 * holds both. A body may hold several loops, one after another or one
 * inside another: the loop that counts is the one the read stands in,
 * with those around it, and an assignment written once they have all
 * ended reaches no read of theirs.
 *
 * Every case runs through both strategies.
 */
final class AssignmentAfterTheLoopsTest extends TestCase
{
    use ExtractsWithBothStrategies;
    use LinearTimeAssertions;

    private const READ = "preg_match('/^' . \$part . '$/', \$s);";

    /**
     * $part is "x" at every read: "y" is assigned after the last loop.
     *
     * @return iterable<string, array{loops: string}>
     */
    public static function provideLoopsEndedBeforeTheAssignment(): iterable
    {
        $loop = static fn (string $flag, string $body): string => '    while ($'.$flag.") {\n        ".$body."\n        \$".$flag." = false;\n    }\n";

        yield 'the first of three loops' => ['loops' => $loop('a', self::READ).$loop('b', '$a = true;').$loop('c', '$a = true;')];
        yield 'the second of three loops' => ['loops' => $loop('a', '$b = true;').$loop('b', self::READ).$loop('c', '$a = true;')];
        yield 'the third of three loops' => ['loops' => $loop('a', '$b = true;').$loop('b', '$c = true;').$loop('c', self::READ)];
        yield 'a loop inside another' => ['loops' => "    while (\$a) {\n        while (\$b) {\n            ".self::READ."\n            \$b = false;\n        }\n\n        \$a = false;\n    }\n"];
        yield 'the second of two loops inside another' => ['loops' => "    while (\$a) {\n        while (\$b) {\n            \$b = false;\n        }\n\n        while (\$c) {\n            ".self::READ."\n            \$c = false;\n        }\n    }\n"];
    }

    #[Test]
    #[DataProvider('provideLoopsEndedBeforeTheAssignment')]
    public function test_an_assignment_after_every_loop_of_the_read_does_not_reach_it(string $loops): void
    {
        $code = "<?php\n\nfunction run(string \$s, bool \$a, bool \$b, bool \$c): void\n{\n    \$part = 'x';\n".$loops."\n    \$part = 'y';\n}\n";

        $this->assertExtractedByBoth([
            ['pattern' => '/^x$/', 'at' => "'/^' . \$part . '$/'", 'location' => null],
        ], $code);
        $this->assertArgumentsReadByBoth([
            ['state' => 'constant', 'expression' => "'/^' . \$part . '$/'", 'source' => 'preg_match()'],
        ], $code);
    }

    /**
     * The assignment stands in the outer loop, after the inner one that
     * holds the read: the second turn of the outer loop reads "y".
     */
    #[Test]
    public function test_an_assignment_in_the_loop_around_the_loop_of_the_read_reaches_it(): void
    {
        $code = <<<'PHP'
            <?php

            function run(string $s, bool $a, bool $b): void
            {
                $part = 'x';
                while ($a) {
                    while ($b) {
                        preg_match('/^' . $part . '$/', $s);
                        $b = false;
                    }

                    $part = 'y';
                }
            }
            PHP;

        $this->assertExtractedByBoth([], $code);
        $this->assertArgumentsReadByBoth([
            ['state' => 'opaque', 'expression' => "'/^' . \$part . '$/'"],
        ], $code);
    }

    /**
     * A body of many loops, one after another, each reading a variable of
     * its own: a variable is asked about the loops around it, not about all
     * of them.
     */
    #[Test]
    #[DataProvider('provideLoopsOneAfterAnother')]
    public function test_the_loops_of_a_long_body_are_read_in_linear_time(string $loop, int $patterns): void
    {
        $read = static function (int $loops) use ($loop): int {
            $body = '';
            for ($i = 0; $i < $loops; $i++) {
                $body .= str_replace('%d', (string) $i, $loop);
            }

            $file = tempnam(sys_get_temp_dir(), 'loops');
            self::assertIsString($file);
            file_put_contents($file, "<?php\n\nfunction run(array \$subjects): void\n{\n".$body."}\n");

            try {
                return \count((new TokenBasedExtractionStrategy([], PatternFunctionRegistry::defaults()))->extract([$file]));
            } finally {
                unlink($file);
            }
        };

        $this->assertSame(3 * $patterns, $read(3));
        $this->assertLinearTime(static function (int $loops) use ($read): void {
            $read($loops);
        }, 2_500, 'a loop that reads a variable of its own');
    }

    /**
     * @return iterable<string, array{loop: string, patterns: int}>
     */
    public static function provideLoopsOneAfterAnother(): iterable
    {
        yield 'assigned before the loop' => ['loop' => "    \$v%d = '/x%d/';\n    foreach (\$subjects as \$subject) {\n        preg_match(\$v%d, \$subject);\n    }\n", 'patterns' => 1];
        yield 'assigned in the loop, before the read' => ['loop' => "    foreach (\$subjects as \$subject) {\n        \$v%d = '/x%d/';\n        preg_match(\$v%d, \$subject);\n    }\n", 'patterns' => 1];
        yield 'assigned again after the read' => ['loop' => "    \$v%d = '/x%d/';\n    foreach (\$subjects as \$subject) {\n        preg_match(\$v%d, \$subject);\n        \$v%d = '/y%d/';\n    }\n", 'patterns' => 2];
    }
}
