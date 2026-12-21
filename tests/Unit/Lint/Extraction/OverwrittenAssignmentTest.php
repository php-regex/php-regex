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

use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A value a variable holds only to be joined into the next one is no
 * pattern of the call: "$re = '/a'; $re = $re . 'b/';" gives the call
 * "/ab/", and "/a" alone is given to none. The assignment that takes it
 * stands as a statement of the body, so every path runs it, and names
 * the variable in its own value; nothing reads the variable between the
 * two. A value that a call or another variable reads before it is
 * replaced, or that a branch or a loop may leave in place, is still one
 * of the values of the variable; one replaced on every path before the
 * read is none.
 *
 * PHP 8.4 (php -r): "$re = '/a'; $re = $re . 'b/'; echo $re;" prints
 * "/ab/".
 *
 * Every case runs through both strategies.
 */
final class OverwrittenAssignmentTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * @return iterable<string, array{body: string, patterns: list<string>, states: list<string>}>
     */
    public static function provideBodies(): iterable
    {
        // The opening piece alone has no closing delimiter: it is never a pattern.
        yield 'a pattern built in two steps' => [
            'body' => "\$re = '/a';\n    \$re = \$re . 'b/';\n    preg_match(\$re, \$s);",
            'patterns' => ['/ab/'],
            'states' => ['constant'],
        ];
        // Two assignments stand before the last join: which one it takes is not read, and nothing is.
        yield 'a pattern built in three steps' => [
            'body' => "\$re = '/^';\n    \$re = \$re . 'a+';\n    \$re = \$re . '$/';\n    preg_match(\$re, \$s);",
            'patterns' => [],
            'states' => ['opaque'],
        ];
        // Replaced on every path before the read: the second literal alone reaches it.
        yield 'a literal assigned over another before any read' => [
            'body' => "\$re = '/first/';\n    \$re = '/second/';\n    preg_match(\$re, \$s);",
            'patterns' => ['/second/'],
            'states' => ['constant'],
        ];
        yield 'an interpolation of the value it replaces' => [
            'body' => "\$re = '/a';\n    \$re = \"{\$re}b/\";\n    preg_match(\$re, \$s);",
            'patterns' => ['/ab/'],
            'states' => ['constant'],
        ];
        // A call reads the first value before the second is assigned: both are patterns.
        yield 'a read between the two assignments' => [
            'body' => "\$re = '/first/';\n    preg_match(\$re, \$s);\n    \$re = '/second/';\n    preg_match(\$re, \$s);",
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set', 'finite_set'],
        ];
        // Another variable takes the first value before it is replaced, and a call reads that variable.
        yield 'the first value kept by another variable' => [
            'body' => "\$re = '/first/';\n    \$kept = \$re;\n    \$re = '/second/';\n    preg_match(\$kept, \$s);\n    preg_match(\$re, \$s);",
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set', 'finite_set'],
        ];
        // The second assignment runs on some paths only: the first value reaches the read on the others.
        yield 'a second assignment in a branch' => [
            'body' => "\$re = '/first/';\n    if ('' === \$s) {\n        \$re = '/second/';\n    }\n    preg_match(\$re, \$s);",
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set'],
        ];
        yield 'a second assignment in a loop that holds the read' => [
            'body' => "\$re = '/first/';\n    foreach ([1, 2] as \$turn) {\n        preg_match(\$re, \$s);\n        \$re = '/second/';\n    }",
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set'],
        ];
    }

    /**
     * @param list<string> $patterns the patterns read, in the order of their literals
     * @param list<string> $states   the state of each argument, in the order of the calls
     */
    #[Test]
    #[DataProvider('provideBodies')]
    public function test_a_value_joined_into_the_next_one_is_no_pattern_of_the_call(string $body, array $patterns, array $states): void
    {
        $code = "<?php\n\nfunction run(string \$s): void\n{\n    ".$body."\n}\n";

        $read = $this->patternsReadByBoth($code);
        sort($read, \SORT_STRING);
        $this->assertSame($patterns, $read);
        $this->assertSame($states, $this->statesReadByBoth($code));
    }

    /**
     * @return iterable<string, array{body: string, subjects: list<string>, patterns: list<string>, states: list<string>, exact: bool}>
     */
    public static function provideOverwrittenBodies(): iterable
    {
        yield 'two literals, one after the other' => [
            'body' => "\$re = '/first/';\n    \$re = '/second/';\n    preg_match(\$re, \$s);",
            'subjects' => ['x'],
            'patterns' => ['/second/'],
            'states' => ['constant'],
            'exact' => true,
        ];
        yield 'three literals, one after the other' => [
            'body' => "\$re = '/a/';\n    \$re = '/b/';\n    \$re = '/c/';\n    preg_match(\$re, \$s);",
            'subjects' => ['x'],
            'patterns' => ['/c/'],
            'states' => ['constant'],
            'exact' => true,
        ];
        yield 'both in the block the read stands in' => [
            'body' => "if ('' === \$s) {\n        \$re = '/first/';\n        \$re = '/second/';\n        preg_match(\$re, \$s);\n    }",
            'subjects' => ['', 'x'],
            'patterns' => ['/second/'],
            'states' => ['constant'],
            'exact' => true,
        ];
        yield 'the second in a loop body that holds the read' => [
            'body' => "\$re = '/first/';\n    foreach ([1, 2] as \$turn) {\n        \$re = '/second/';\n        preg_match(\$re, \$s);\n    }",
            'subjects' => ['x'],
            'patterns' => ['/second/'],
            'states' => ['constant'],
            'exact' => true,
        ];
        // The loop may not run: the first value reaches the read after it.
        yield 'the second in a loop the read follows' => [
            'body' => "\$re = '/first/';\n    foreach ('' === \$s ? [] : [1] as \$turn) {\n        \$re = '/second/';\n    }\n    preg_match(\$re, \$s);",
            'subjects' => ['', 'x'],
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set'],
            'exact' => true,
        ];
        // Each read keeps the value written before it.
        yield 'a read before the second' => [
            'body' => "\$re = '/first/';\n    preg_match(\$re, \$s);\n    \$re = '/second/';\n    \$re = '/third/';\n    preg_match(\$re, \$s);",
            'subjects' => ['x'],
            'patterns' => ['/first/', '/third/'],
            'states' => ['finite_set', 'finite_set'],
            'exact' => true,
        ];
        // The block ends before the second read, which the first value
        // reaches when the block does not run.
        yield 'a read in the block of the second and one after it' => [
            'body' => "\$re = '/first/';\n    if ('' === \$s) {\n        \$re = '/second/';\n        preg_match(\$re, \$s);\n    }\n    preg_match(\$re, \$s);",
            'subjects' => ['', 'x'],
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set', 'finite_set'],
            'exact' => true,
        ];
        // Both branches replace the first value, but neither runs on every
        // path by itself: the first is still counted, a value too many.
        yield 'the second in each branch' => [
            'body' => "\$re = '/first/';\n    if ('' === \$s) {\n        \$re = '/a/';\n    } else {\n        \$re = '/b/';\n    }\n    preg_match(\$re, \$s);",
            'subjects' => ['', 'x'],
            'patterns' => ['/a/', '/b/', '/first/'],
            'states' => ['finite_set'],
            'exact' => false,
        ];
        // "if (...): ... endif;" delimits its statements with no brace:
        // the second stands in the loop's braces, and runs on some paths.
        yield 'the second in an alternative block of a loop of braces' => [
            'body' => "foreach ([1, 2] as \$turn) {\n        \$re = '/first/';\n        if (1 === \$turn):\n            \$s .= 'x';\n            \$re = '/second/';\n        endif;\n        preg_match(\$re, \$s);\n    }",
            'subjects' => ['x'],
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set'],
            'exact' => true,
        ];
        yield 'the second in an alternative loop of a branch of braces' => [
            'body' => "if ('' !== \$s) {\n        \$re = '/first/';\n        while ('b' === \$s):\n            \$s = 'c';\n            \$re = '/second/';\n        endwhile;\n        preg_match(\$re, \$s);\n    }",
            'subjects' => ['a', 'b'],
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set'],
            'exact' => true,
        ];
        // Past the "endif", the statements of the loop run on every path.
        yield 'both after an alternative block of the loop of braces' => [
            'body' => "foreach ([1, 2] as \$turn) {\n        if (1 === \$turn):\n            \$s .= 'x';\n        endif;\n        \$re = '/first/';\n        \$re = '/second/';\n        preg_match(\$re, \$s);\n    }",
            'subjects' => ['x'],
            'patterns' => ['/second/'],
            'states' => ['constant'],
            'exact' => true,
        ];
        // A goto may run any statement again: nothing is told replaced.
        yield 'a body with a goto' => [
            'body' => "\$re = '/first/';\n    \$re = '/second/';\n    goto read;\n    read:\n    preg_match(\$re, \$s);",
            'subjects' => ['x'],
            'patterns' => ['/first/', '/second/'],
            'states' => ['finite_set'],
            'exact' => false,
        ];
    }

    /**
     * A value replaced on every path before any read of the variable is
     * no pattern of the call: the later assignment, a statement of the
     * body or of the block of braces the read stands in, runs after it
     * and before the read. One a branch or a loop of its own holds is
     * kept, as is any one in a body a goto runs again.
     *
     * PHP runs each body, its preg_match() printing the pattern it is
     * given, once for each subject: what it prints is what is read, or a
     * part of it where the reading keeps a value too many.
     *
     * @param list<string> $subjects the subjects the body is run with
     * @param list<string> $patterns the patterns read, sorted
     * @param list<string> $states   the state of each argument, in the order of the calls
     */
    #[Test]
    #[DataProvider('provideOverwrittenBodies')]
    public function test_a_value_replaced_on_every_path_before_the_read_is_no_pattern_of_the_call(string $body, array $subjects, array $patterns, array $states, bool $exact): void
    {
        $given = self::givenByPhp($body, $subjects);
        if ($exact) {
            $this->assertSame($patterns, $given, 'PHP gives the call these patterns.');
        } else {
            $this->assertSame([], array_values(array_diff($given, $patterns)), 'PHP gives the call none but these patterns.');
            $this->assertNotSame($patterns, $given);
        }

        $code = "<?php\n\nfunction run(string \$s): void\n{\n    ".$body."\n}\n";
        $read = $this->patternsReadByBoth($code);
        sort($read, \SORT_STRING);
        $this->assertSame($patterns, $read);
        $this->assertSame($states, $this->statesReadByBoth($code));
    }

    /**
     * The same at the file level: the later literal alone reaches the
     * call.
     */
    #[Test]
    public function test_a_value_replaced_before_the_read_at_file_level_is_no_pattern_of_the_call(): void
    {
        $code = "<?php\n\n\$re = '/first/';\n\$re = '/second/';\npreg_match(\$re, \$subject);\n";
        $oracle = "namespace Oracle; function preg_match(string \$pattern, string \$subject): int { echo \$pattern, \"\\n\"; return 0; } \$subject = 'x'; ".substr($code, 7);

        $this->assertSame("/second/\n", self::runPhp($oracle));
        $this->assertSame(['/second/'], $this->patternsReadByBoth($code));
        $this->assertSame(['constant'], $this->statesReadByBoth($code));
    }

    /**
     * The same at the file level, where the two assignments and the call
     * follow each other.
     */
    #[Test]
    public function test_a_value_joined_into_the_next_one_at_file_level_is_no_pattern_of_the_call(): void
    {
        $code = "<?php\n\n\$re = '/a';\n\$re = \$re . 'b/';\npreg_match(\$re, \$subject);\n";

        $this->assertSame(['/ab/'], $this->patternsReadByBoth($code));
        $this->assertSame(['constant'], $this->statesReadByBoth($code));
    }

    /**
     * The patterns PHP gives preg_match() running the body with each
     * subject, sorted and listed once.
     *
     * @param list<string> $subjects
     *
     * @return list<string>
     */
    private static function givenByPhp(string $body, array $subjects): array
    {
        $code = "namespace Oracle; function preg_match(string \$pattern, string \$subject): int { echo \$pattern, \"\\n\"; return 0; }\n"
            ."function run(string \$s): void\n{\n    ".$body."\n}\n"
            .'foreach ('.var_export($subjects, true).' as $s) { run($s); }';
        $given = array_values(array_unique(array_filter(explode("\n", self::runPhp($code)), static fn (string $line): bool => '' !== $line)));
        sort($given, \SORT_STRING);

        return $given;
    }

    private static function runPhp(string $code): string
    {
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $err);

        return $out;
    }
}
