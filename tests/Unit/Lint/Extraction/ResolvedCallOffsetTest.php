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

use PhpParser\ParserFactory;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The offset and the limit of a call are read of the function PHP sends the
 * call to: a function of the project named as a native one takes its own,
 * whatever it does with them, and the call beside it that reaches PHP's
 * keeps the search or the loop its offset gives it. A pattern read through
 * an inherited constant, a variable given another value or a numbered
 * directive runs in the search of its call all the same.
 *
 * An offset or a limit written as a constant, inherited or not, is not
 * followed to its value: it may be any, so the call is taken to start past
 * the subject's start, and its loop to have no limit.
 *
 * PHP runs each file: the function of the project prints the offset it
 * receives, and "^" matches at the start of the subject alone, so that what
 * a native call prints says where its search started.
 */
final class ResolvedCallOffsetTest extends TestCase
{
    use TemporaryProject;

    private const OWN = "function preg_match(\$pattern, \$subject = '', &\$matches = null, \$flags = 0, \$offset = 0) { echo 'own:', \$offset, \"\\n\"; return 0; }\n";

    private const CLASSES = "class Base\n{\n    const RE = '/^x/';\n    const START = 0;\n    const PAST = 1;\n}\n\nclass Middle extends Base\n{\n}\n\n";

    /**
     * @param list<array{string, string|null, list<string>}> $expected the pattern, the search or the loop of its
     *                                                                 call and those of the other calls that read it
     */
    #[Test]
    #[DataProvider('provideFiles')]
    public function test_the_offset_and_the_limit_are_those_of_the_function_the_call_reaches(string $code, string $prints, array $expected): void
    {
        $directory = $this->makeProject([
            'library.php' => "<?php\n\nnamespace Safe;\n\nfunction preg_match(string \$pattern, string \$subject, ?array &\$matches = null, int \$flags = 0, int \$offset = 0): int\n{\n    return \\preg_match(\$pattern, \$subject, \$matches, \$flags, \$offset);\n}\n",
            'subject.php' => $code,
        ]);

        $this->assertSame($prints, self::runPhp($directory.'/library.php', $directory.'/subject.php'), 'Oracle: what PHP prints running the file.');
        $this->assertSame($expected, $this->readWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $directory.'/subject.php'), 'The token strategy.');
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($expected, $this->readWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $directory.'/subject.php'), 'The parser strategy.');
        }
    }

    /**
     * @return iterable<string, array{code: string, prints: string, expected: list<array{string, string|null, list<string>}>}>
     */
    public static function provideFiles(): iterable
    {
        yield 'a function of the project given an offset, by position, by name and after a spread' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::OWN."\n\$rest = ['xx'];\npreg_match('/^own/', 'xx', \$m, 0, 1);\npreg_match('/^own/', 'xx', offset: 2);\npreg_match('/^own/', ...\$rest, offset: 3);\nnamespace\\preg_match('/^own/', 'xx', \$m, 0, 4);\necho \\preg_match('/^x/', 'xx', \$m, 0, 1), \"\\n\";\n",
            'prints' => "own:1\nown:2\nown:3\nown:4\n0\n",
            'expected' => [['/^x/', PregFunctions::OFFSET_CALL, []]],
        ];
        yield 'a function of the project imported, and the drop-in of a library, each given an offset' => [
            'code' => "<?php\n\nnamespace Lib {\n    ".self::OWN."}\n\nnamespace App {\n    use function Lib\\preg_match;\n\n    preg_match('/^own/', 'xx', \$m, 0, 1);\n    echo \\Safe\\preg_match('/^x/', 'xx', \$m, 0, 1), \"\\n\";\n    echo \\Safe\\preg_match('/^x+/', 'xx', \$m, 0, 0), \"\\n\";\n}\n",
            'prints' => "own:1\n0\n1\n",
            'expected' => [['/^x/', PregFunctions::OFFSET_CALL, []], ['/^x+/', null, []]],
        ];
        // The other functions of the namespace are still PHP's.
        yield 'preg_match_all given an offset beside a preg_match of the project' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::OWN."\npreg_match('/^own/', 'xx', \$m, 0, 1);\necho preg_match_all('/^x/', 'xx', \$m, 0, 1), \"\\n\";\necho preg_match_all('/x/', 'xx', \$m, 0, 0), \"\\n\";\n",
            'prints' => "own:1\n0\n2\n",
            'expected' => [['/^x/', PregFunctions::OFFSET_LOOP, []], ['/x/', 'preg_match_all', []]],
        ];
        yield 'a preg_replace of the project given a limit, and the native one' => [
            'code' => "<?php\n\nnamespace App;\n\nfunction preg_replace(\$pattern, \$replacement, \$subject, \$limit = -1) { echo 'own:', \$limit, \"\\n\"; return ''; }\n\npreg_replace('/own/', '-', 'xx', 1);\necho \\preg_replace('/x/', '-', 'xx', 1), \"\\n\";\necho \\preg_replace('/xx?/', '-', 'xx'), \"\\n\";\n",
            'prints' => "own:1\n-x\n-\n",
            'expected' => [['/x/', null, []], ['/xx?/', 'preg_replace', []]],
        ];
        // Marked, the function gives a pattern: what it does with its
        // offset is its own.
        yield 'a marked function of the project given an offset' => [
            'code' => "<?php\n\nnamespace App;\n\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\n\n".str_replace('($pattern', '(#[RegexPattern] $pattern', self::OWN)."\npreg_match('/^own/', 'xx', \$m, 0, 1);\necho \\preg_match('/^x/', 'xx', \$m, 0, 1), \"\\n\";\n",
            'prints' => "own:1\n0\n",
            'expected' => [['/^own/', null, []], ['/^x/', PregFunctions::OFFSET_CALL, []]],
        ];
        foreach (['self', 'static', 'parent', 'Child', '\\App\\Child'] as $class) {
            yield 'an offset the class inherits, read through '.$class.'::' => [
                'code' => "<?php\n\nnamespace App;\n\n".self::CLASSES."final class Child extends Middle\n{\n    public function run(string \$s): void\n    {\n        echo preg_match('/^x/', \$s, \$m, 0, ".$class."::PAST), \"\\n\";\n        echo preg_match_all('/^x+/', \$s, offset: ".$class."::PAST), \"\\n\";\n    }\n}\n\n(new Child())->run('xx');\n",
                'prints' => "0\n0\n",
                'expected' => [['/^x/', PregFunctions::OFFSET_CALL, []], ['/^x+/', PregFunctions::OFFSET_LOOP, []]],
            ];
        }
        // The value of a constant is not read, zero or not.
        yield 'an inherited offset of zero' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::CLASSES."final class Child extends Middle\n{\n    public function run(string \$s): void\n    {\n        echo preg_match('/^x/', \$s, \$m, 0, self::START), \"\\n\";\n    }\n}\n\n(new Child())->run('xx');\n",
            'prints' => "1\n",
            'expected' => [['/^x/', PregFunctions::OFFSET_CALL, []]],
        ];
        yield 'an inherited limit' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::CLASSES."final class Child extends Middle\n{\n    public function run(string \$s): void\n    {\n        echo preg_replace('/x/', '-', \$s, self::PAST), \"\\n\";\n    }\n}\n\n(new Child())->run('xx');\n",
            'prints' => "-x\n",
            'expected' => [['/x/', 'preg_replace', []]],
        ];
        yield 'an inherited pattern given an inherited offset' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::CLASSES."final class Child extends Middle\n{\n    public function run(string \$s): void\n    {\n        echo preg_match(self::RE, \$s, \$m, 0, self::PAST), \"\\n\";\n    }\n}\n\n(new Child())->run('xx');\n",
            'prints' => "0\n",
            'expected' => [['/^x/', PregFunctions::OFFSET_CALL, []]],
        ];
        // One literal, read by two calls through two names of the class.
        yield 'an inherited pattern two calls read, the second from an offset' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::CLASSES."final class Child extends Middle\n{\n    public function run(string \$s): void\n    {\n        echo preg_match(self::RE, \$s), \"\\n\";\n        echo preg_match_all(parent::RE, \$s, \$m, 0, 1), \"\\n\";\n    }\n}\n\n(new Child())->run('xx');\n",
            'prints' => "1\n0\n",
            'expected' => [['/^x/', null, [PregFunctions::OFFSET_LOOP]]],
        ];
        // Both values are reported at the first call that reads the
        // variable: the second runs in the search of the other call alone.
        yield 'a variable given another pattern before the call from an offset' => [
            'code' => "<?php\n\nnamespace App;\n\nfunction run(string \$s): void\n{\n    \$re = '/x/';\n    echo preg_match_all(\$re, \$s), \"\\n\";\n    \$re = '/unread/';\n    \$re = '/^x/';\n    echo preg_match(\$re, \$s, \$m, 0, 1), \"\\n\";\n}\n\nrun('xx');\n",
            'prints' => "2\n0\n",
            'expected' => [['/x/', 'preg_match_all', []], ['/^x/', null, [PregFunctions::OFFSET_CALL]]],
        ];
        yield 'a numbered directive in a call from an offset' => [
            'code' => "<?php\n\nnamespace App;\n\nfunction run(string \$s): void\n{\n    echo preg_match(sprintf('/^%1\$s%1\$s/', 'x'), \$s, \$m, 0, 1), \"\\n\";\n}\n\nrun('xxx');\n",
            'prints' => "0\n",
            'expected' => [['/^xx/', PregFunctions::OFFSET_CALL, []]],
        ];
        // The arm of the pattern is read, the one of the offset is not: no
        // literal.
        yield 'a literal condition over the pattern and over the offset' => [
            'code' => "<?php\n\nnamespace App;\n\nfunction run(string \$s): void\n{\n    echo preg_match(true ? '/^x/' : '/unread/', \$s, \$m, 0, false ? 1 : 0), \"\\n\";\n}\n\nrun('xx');\n",
            'prints' => "1\n",
            'expected' => [['/^x/', PregFunctions::OFFSET_CALL, []]],
        ];
    }

    /**
     * What PHP prints running the files one after the other.
     */
    private static function runPhp(string ...$files): string
    {
        $code = implode('', array_map(static fn (string $file): string => 'require '.var_export($file, true).';', $files));
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $err);
        self::assertSame('', $err);

        return $out;
    }

    /**
     * The pattern, the search or the loop of its call and those of the
     * other calls of each occurrence the strategy reads, in the order they
     * are read.
     *
     * @return list<array{string, string|null, list<string>}>
     */
    private function readWith(ExtractorInterface $strategy, string $file): array
    {
        $read = [];
        foreach ($strategy->extract([$file]) as $occurrence) {
            $this->assertNull($occurrence->parserFallback, 'The parser refused the file: '.($occurrence->parserFallback ?? ''));
            $read[] = [$occurrence->pattern, $occurrence->everyMatch, $occurrence->everyMatchElsewhere];
        }

        return $read;
    }
}
