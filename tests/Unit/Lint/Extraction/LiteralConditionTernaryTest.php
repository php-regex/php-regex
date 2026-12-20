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
 * A ternary whose condition is the literal true or false, in any case,
 * qualified or not, in parentheses or not, takes one arm on every run:
 * that arm alone is read. Any other condition leaves both arms, each a
 * value the expression may take.
 *
 * PHP runs each file, its preg_match() printing the pattern it is given:
 * what it prints is what is read, or a part of it where the condition is
 * not read.
 */
final class LiteralConditionTernaryTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * @return iterable<string, array{code: string, patterns: list<string>, exact: bool}>
     */
    public static function provideTernaries(): iterable
    {
        yield 'true, in a class constant' => [
            'code' => "final class C\n{\n    const RE = true ? '/then/' : '/else/';\n\n    public static function run(string \$s): int\n    {\n        return preg_match(self::RE, \$s);\n    }\n}\n\nC::run('x');\n",
            'patterns' => ['/then/'],
            'exact' => true,
        ];
        yield 'false, in a constant of the file' => [
            'code' => "const RE = false ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/'],
            'exact' => true,
        ];
        yield 'TRUE qualified, in a namespace' => [
            'code' => "namespace App;\n\nconst RE = \\TRUE ? '/then/' : '/else/';\n\n\\preg_match(RE, 'x');\n",
            'patterns' => ['/then/'],
            'exact' => true,
        ];
        yield 'false in parentheses, assigned to a variable' => [
            'code' => "function run(string \$s): int\n{\n    \$re = (false) ? '/then/' : '/else/';\n\n    return preg_match(\$re, \$s);\n}\n\nrun('x');\n",
            'patterns' => ['/else/'],
            'exact' => true,
        ];
        yield 'a short ternary, its first operand a pattern' => [
            'code' => "const RE = '/first/' ?: '/second/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/first/'],
            'exact' => true,
        ];
        yield 'a condition the file does not prove' => [
            'code' => "const RE = PHP_INT_SIZE > 4 ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/', '/then/'],
            'exact' => false,
        ];
        yield 'true joined to another operand' => [
            'code' => "const RE = true && PHP_INT_SIZE > 4 ? '/then/' : '/else/';\n\npreg_match(RE, 'x');\n",
            'patterns' => ['/else/', '/then/'],
            'exact' => false,
        ];
    }

    /**
     * @param list<string> $patterns the patterns read, sorted
     */
    #[Test]
    #[DataProvider('provideTernaries')]
    public function test_a_ternary_on_a_literal_condition_takes_one_arm(string $code, array $patterns, bool $exact): void
    {
        $given = self::givenByPhp($code);
        if ($exact) {
            $this->assertSame($patterns, $given, 'PHP gives the call these patterns.');
        } else {
            $this->assertSame([], array_values(array_diff($given, $patterns)), 'PHP gives the call none but these patterns.');
            $this->assertNotSame($patterns, $given);
        }

        $read = $this->patternsReadByBoth("<?php\n\n".$code);
        sort($read, \SORT_STRING);
        $this->assertSame($patterns, $read);
    }

    /**
     * The patterns PHP gives preg_match() running the code, with a
     * function of the namespace standing for it, sorted.
     *
     * @return list<string>
     */
    private static function givenByPhp(string $code): array
    {
        $printer = "function preg_match(string \$pattern, string \$subject): int { echo \$pattern, \"\\n\"; return 0; }\n";
        $oracle = str_starts_with($code, 'namespace App;')
            ? str_replace(['namespace App;', '\\preg_match('], ['namespace App; '.$printer, 'preg_match('], $code)
            : 'namespace Oracle; '.$printer.$code;
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $oracle], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $err);

        $given = array_values(array_filter(explode("\n", $out), static fn (string $line): bool => '' !== $line));
        sort($given, \SORT_STRING);

        return $given;
    }
}
