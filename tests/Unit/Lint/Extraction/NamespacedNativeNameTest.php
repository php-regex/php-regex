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
use PHPRegex\Linter\Extraction\PatternFunctionAwareInterface;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A function the project declares in a namespace under the name of a
 * native one, preg_match() say, is its own function: a call PHP sends to
 * it is no call to preg_match(), and its argument is no pattern. PHP sends
 * it an unqualified call of that namespace, wherever the file declares
 * it, a qualified or a relative call that names it, and a call through
 * "use function". A call of another namespace, or a fully qualified call
 * to the global name, still reaches PHP's. A namespaced function of that
 * name the project does not declare, Safe\preg_match() of a library, is a
 * drop-in, read as the function it stands for.
 *
 * Each row runs its code in PHP: the declared function prints the
 * argument it receives, and the patterns read are the ones it does not.
 */
final class NamespacedNativeNameTest extends TestCase
{
    use ExtractsWithBothStrategies;

    private const OWN = "function preg_match(\$pattern, \$subject = '') { echo \"own:\$pattern\\n\"; return 0; }";

    /**
     * @return iterable<string, array{code: string, read: list<string>, own: list<string>}>
     */
    public static function provideFilesDeclaringTheFunction(): iterable
    {
        yield 'an unqualified call, the function declared before it' => [
            'code' => "<?php\n\nnamespace App;\n\n".self::OWN."\n\npreg_match('/shadowed/', 'x');\n\\preg_match('/native/', 'x');\n",
            'read' => ['/native/'],
            'own' => ['/shadowed/'],
        ];

        yield 'an unqualified call, the function declared after it' => [
            'code' => "<?php\n\nnamespace App;\n\npreg_match('/shadowed/', 'x');\n\\preg_match('/native/', 'x');\n\n".self::OWN."\n",
            'read' => ['/native/'],
            'own' => ['/shadowed/'],
        ];

        yield 'a fully qualified call, and an unqualified one of another namespace' => [
            'code' => "<?php\n\nnamespace App {\n    ".self::OWN."\n}\n\nnamespace Other {\n    \\App\\preg_match('/qualified/', 'x');\n    preg_match('/fallback/', 'x');\n}\n",
            'read' => ['/fallback/'],
            'own' => ['/qualified/'],
        ];

        yield 'a call relative to the namespace, and a qualified one' => [
            'code' => "<?php\n\nnamespace App {\n    ".self::OWN."\n\n    namespace\\preg_match('/relative/', 'x');\n}\n\nnamespace {\n    App\\preg_match('/qualified-relative/', 'x');\n}\n",
            'read' => [],
            'own' => ['/relative/', '/qualified-relative/'],
        ];

        yield 'a call through use function, as written and aliased' => [
            'code' => "<?php\n\nnamespace Lib {\n    ".self::OWN."\n}\n\nnamespace App {\n    use function Lib\\preg_match;\n    use function Lib\\preg_match as libMatch;\n\n    preg_match('/imported/', 'x');\n    libMatch('/aliased/', 'x');\n    \\preg_match('/native/', 'x');\n}\n",
            'read' => ['/native/'],
            'own' => ['/imported/', '/aliased/'],
        ];

        yield 'a function declared in upper case' => [
            'code' => "<?php\n\nnamespace App;\n\n".str_replace('function preg_match', 'function PREG_MATCH', self::OWN)."\n\npreg_match('/shadowed/', 'x');\n",
            'read' => [],
            'own' => ['/shadowed/'],
        ];

        // A declaration in a block runs when the block does: where that is
        // not sure, the call may reach the native function, and is read.
        yield 'a function declared where the code never goes' => [
            'code' => "<?php\n\nnamespace App;\n\nif (false) {\n    ".self::OWN."\n}\n\npreg_match('/native/', 'x');\n",
            'read' => ['/native/'],
            'own' => [],
        ];

        yield 'a function declared where the code never goes, in the other syntax of the blocks' => [
            'code' => "<?php\n\nnamespace App;\n\nif (false):\n    ".self::OWN."\nendif;\n\npreg_match('/native/', 'x');\n",
            'read' => ['/native/'],
            'own' => [],
        ];

        yield 'a function declared in the body of one never called, in a namespace with braces' => [
            'code' => "<?php\n\nnamespace App {\n    function declares()\n    {\n        ".self::OWN."\n    }\n\n    preg_match('/native/', 'x');\n}\n",
            'read' => ['/native/'],
            'own' => [],
        ];

        yield 'a function declared once it exists' => [
            'code' => "<?php\n\nnamespace App;\n\nif (\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n\npreg_match('/native/', 'x');\n",
            'read' => ['/native/'],
            'own' => [],
        ];

        yield 'a function declared under a condition the file does not prove' => [
            'code' => "<?php\n\nnamespace App;\n\nif (\\PHP_VERSION_ID > 80000) {\n    ".self::OWN."\n}\n\npreg_match('/either/', 'x');\n",
            'read' => ['/either/'],
            'own' => ['/either/'],
        ];

        // Declared unless one of that name is: either way, the namespace has
        // its own.
        yield 'a function declared unless it exists' => [
            'code' => "<?php\n\nnamespace App;\n\nif (!\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n\npreg_match('/shadowed/', 'x');\n",
            'read' => [],
            'own' => ['/shadowed/'],
        ];

        yield 'a function declared unless it exists, named after the namespace, in the other syntax of the blocks' => [
            'code' => "<?php\n\nnamespace App;\n\nif (! /* the project's */ function_exists(__NAMESPACE__ . '\\PREG_MATCH')):\n    ".self::OWN."\nendif;\n\npreg_match('/shadowed/', 'x');\n",
            'read' => [],
            'own' => ['/shadowed/'],
        ];

        yield 'a function declared unless it exists, in a namespace with braces' => [
            'code' => "<?php\n\nnamespace App {\n    if (!\\function_exists('\\App\\preg_match')) {\n        ".self::OWN."\n    }\n\n    preg_match('/shadowed/', 'x');\n}\n",
            'read' => [],
            'own' => ['/shadowed/'],
        ];

        // The block runs in its turn, where a function out of any block is
        // there from the start: a call before it reaches the native one.
        yield 'a function declared unless it exists, after a call' => [
            'code' => "<?php\n\nnamespace App;\n\npreg_match('/first/', 'x');\n\nif (!\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n\npreg_match('/second/', 'x');\n",
            'read' => ['/first/', '/second/'],
            'own' => ['/second/'],
        ];

        yield 'a function declared unless it exists, after a body that calls it' => [
            'code' => "<?php\n\nnamespace App;\n\nfunction early()\n{\n    preg_match('/first/', 'x');\n}\n\nearly();\n\nif (!\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n",
            'read' => ['/first/'],
            'own' => [],
        ];

        yield 'a function declared unless it exists, after calls to a method of its name' => [
            'code' => "<?php\n\nnamespace App;\n\nfinal class Matcher\n{\n    public static ".self::OWN."\n}\n\nMatcher::preg_match('/method/', 'x');\n(new Matcher())->preg_match('/instance/', 'x');\n\nif (!\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n\npreg_match('/shadowed/', 'x');\n",
            'read' => [],
            'own' => ['/method/', '/instance/', '/shadowed/'],
        ];

        yield 'a function declared past the else of a check that it does not exist' => [
            'code' => "<?php\n\nnamespace App;\n\nif (!\\function_exists('App\\preg_match')):\n    \\preg_match('/first/', 'x');\nelse:\n    ".self::OWN."\nendif;\n\npreg_match('/native/', 'x');\n",
            'read' => ['/first/', '/native/'],
            'own' => [],
        ];

        yield 'a function declared unless it exists, where another condition fails' => [
            'code' => "<?php\n\nnamespace App;\n\nif (true) {\n    \\preg_match('/first/', 'x');\n} else if (!\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n\npreg_match('/native/', 'x');\n",
            'read' => ['/first/', '/native/'],
            'own' => [],
        ];

        yield 'a function declared unless it exists, in an elseif' => [
            'code' => "<?php\n\nnamespace App;\n\nif (true) {\n    \\preg_match('/first/', 'x');\n} elseif (!\\function_exists('App\\preg_match')) {\n    ".self::OWN."\n}\n\npreg_match('/native/', 'x');\n",
            'read' => ['/first/', '/native/'],
            'own' => [],
        ];

        yield 'a function declared in a body after a check with no braces' => [
            'code' => "<?php\n\nnamespace App;\n\nif (!\\function_exists('App\\preg_match'))\n    \\preg_match('/first/', 'x');\n\nfunction declares()\n{\n    ".self::OWN."\n}\n\npreg_match('/native/', 'x');\n",
            'read' => ['/first/', '/native/'],
            'own' => [],
        ];

        yield 'a function declared after a block' => [
            'code' => "<?php\n\nnamespace App;\n\nif (true) {\n    \\preg_match('/first/', 'x');\n}\nforeach ([1] as \$i):\n    \\preg_match('/second/', 'x');\nendforeach;\n\n".self::OWN."\n\npreg_match('/shadowed/', 'x');\n",
            'read' => ['/first/', '/second/'],
            'own' => ['/shadowed/'],
        ];

        yield 'a static method of that name declares no function' => [
            'code' => "<?php\n\nnamespace App;\n\nfinal class Matcher\n{\n    public static ".self::OWN."\n}\n\npreg_match('/native/', 'x');\nMatcher::preg_match('/method/', 'x');\n",
            'read' => ['/native/'],
            'own' => ['/method/'],
        ];
    }

    /**
     * @param list<string> $read
     * @param list<string> $own
     */
    #[Test]
    #[DataProvider('provideFilesDeclaringTheFunction')]
    public function test_a_function_of_the_file_named_as_a_native_one_is_not_read(string $code, array $read, array $own): void
    {
        $this->assertSame(self::received($code), $own, 'PHP sends the function of the file these arguments.');
        $this->assertSame($read, $this->patternsReadByBoth($code, PatternFunctionRegistry::defaults()));
    }

    /**
     * A function another file of the project declares shadows the native
     * one too, once the run reads the declarations of the project, as one
     * named as a configured global function does; the one a library
     * declares stays a drop-in.
     */
    #[Test]
    public function test_a_function_of_another_project_file_named_as_a_native_one_is_not_read(): void
    {
        $grep = 'function grep($pattern) { echo "own:$pattern\\n"; return 0; }';
        $functions = "<?php\n\nnamespace App;\n\n".self::OWN."\n\n".$grep."\n";
        $library = "<?php\n\nnamespace Safe;\n\n".str_replace('own:', 'safe:', self::OWN)."\n";
        $global = "<?php\n\n".str_replace('own:', 'global:', $grep)."\n";
        $reader = "<?php\n\nnamespace App;\n\npreg_match('/project-shadowed/', 'x');\ngrep('/grep-shadowed/');\n\\Safe\\preg_match('/drop-in/', 'x');\n\\grep('/grep-global/');\n\\preg_match('/native/', 'x');\n";
        $project = $this->makeProject([
            'src/functions.php' => $functions,
            'src/Reader.php' => $reader,
            'vendor/safe/lib/functions.php' => $library,
            'vendor/global.php' => $global,
            'run.php' => "<?php\n\nrequire __DIR__.'/vendor/safe/lib/functions.php';\nrequire __DIR__.'/vendor/global.php';\nrequire __DIR__.'/src/functions.php';\nrequire __DIR__.'/src/Reader.php';\n",
        ]);

        $this->assertSame("own:/project-shadowed/\nown:/grep-shadowed/\nsafe:/drop-in/\nglobal:/grep-global/\n", self::runPhp($project.'/run.php'), 'PHP sends the project functions the unqualified calls, the library and global functions the qualified ones.');

        foreach (self::strategies() as $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/src'], ['vendor'], null, 1, vendorPaths: [$project.'/vendor']);
            $patterns = array_values(array_filter(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences), static fn (string $pattern): bool => '' !== $pattern));
            sort($patterns);

            $this->assertSame(['/drop-in/', '/grep-global/', '/native/'], $patterns, $strategy::class);
        }
    }

    /**
     * The function another file of the project declares under a condition
     * may not be there: the call is read, for a native function as for a
     * configured one.
     */
    #[Test]
    public function test_a_function_another_project_file_declares_under_a_condition_leaves_the_call_read(): void
    {
        $grep = 'function grep($pattern) { echo "own:$pattern\\n"; return 0; }';
        $project = $this->makeProject([
            'src/functions.php' => "<?php\n\nnamespace App;\n\nif (false) {\n    ".self::OWN."\n    ".$grep."\n}\n",
            'src/Reader.php' => "<?php\n\nnamespace App;\n\npreg_match('/native/', 'x');\ngrep('/grep-global/');\n",
            'vendor/global.php' => "<?php\n\n".str_replace('own:', 'global:', $grep)."\n",
            'run.php' => "<?php\n\nrequire __DIR__.'/vendor/global.php';\nrequire __DIR__.'/src/functions.php';\nrequire __DIR__.'/src/Reader.php';\n",
        ]);

        $this->assertSame("global:/grep-global/\n", self::runPhp($project.'/run.php'));

        foreach (self::strategies() as $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/src'], ['vendor'], null, 1, vendorPaths: [$project.'/vendor']);
            $patterns = array_values(array_filter(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences), static fn (string $pattern): bool => '' !== $pattern));
            sort($patterns);

            $this->assertSame(['/grep-global/', '/native/'], $patterns, $strategy::class);
        }
    }

    /**
     * The strategies, each reading grep() as a configured global function.
     *
     * @return list<ExtractorInterface&PatternFunctionAwareInterface>
     */
    private static function strategies(): array
    {
        $strategies = [new TokenBasedExtractionStrategy(['grep'], PatternFunctionRegistry::defaults())];
        if (class_exists(ParserFactory::class)) {
            $strategies[] = new PhpParserExtractionStrategy(['grep'], PatternFunctionRegistry::defaults());
        }

        return $strategies;
    }

    /**
     * The arguments the declared function receives when PHP runs the code.
     *
     * @return list<string>
     */
    private static function received(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'native-name');
        self::assertIsString($file);
        file_put_contents($file, $code);

        try {
            $output = self::runPhp($file);
        } finally {
            unlink($file);
        }

        $received = [];
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, 'own:')) {
                $received[] = substr($line, 4);
            }
        }

        return $received;
    }

    private static function runPhp(string $file): string
    {
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $err);

        return $out;
    }
}
