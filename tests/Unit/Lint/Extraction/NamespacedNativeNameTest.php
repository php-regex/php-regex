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
