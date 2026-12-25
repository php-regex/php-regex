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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Of a function or a class several files declare, a call reaches the first
 * in the order the declarations come in, whether it marks a parameter or
 * not: one that marks none is no reason to read the call by another file.
 */
final class UnmarkedDeclarationTest extends TestCase
{
    use TemporaryProject;

    /**
     * @param string                               $declaration what declares it, "%s" standing before each of its two parameters
     * @param string                               $called      the function, or the class and its method, as PHP finds it
     * @param array<string, array{string, string}> $places      the file whose declaration comes first, and the one that
     *                                                          declares it again, its second parameter marked
     */
    #[Test]
    #[DataProvider('provideDeclarations')]
    public function test_a_declaration_that_marks_nothing_hides_a_later_one(string $declaration, string $called, array $places): void
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';
        $function = str_contains($called, '::') ? substr($called, (int) strrpos($called, '\\') + 1) : '\\'.$called;
        foreach (['nothing' => ['', []], 'its first parameter' => [$mark, ['/one(/']]] as $marked => [$attribute, $patterns]) {
            // The parameters the declaration marks, in a PHP that has the first file.
            $alone = $this->makeProject(['first.php' => sprintf($declaration, $attribute, '')]);
            $this->assertSame([] === $patterns ? [] : [0], self::parametersMarked($alone.'/first.php', $called), $marked);

            foreach ($places as $order => [$first, $later]) {
                $project = $this->makeProject([
                    'site/app/caller.php' => "<?php\nnamespace App;\n".$function."('/one(/', '/two(/');\n",
                    'site/helpers/.keep' => '',
                    'site/vendor/.keep' => '',
                    'shared/composer.json' => '{"autoload": {"classmap": ["src/"], "files": ["src/first.php"]}}',
                    $first => sprintf($declaration, $attribute, ''),
                    $later => sprintf($declaration, '', $mark),
                ]);
                $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

                foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
                    $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

                    $this->assertSame($patterns, array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $order.', the first marks '.$marked.', '.$name);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{declaration: string, called: string, places: array<string, array{string, string}>}>
     */
    public static function provideDeclarations(): iterable
    {
        $places = [
            'the project, before a library' => ['site/app/first.php', 'site/vendor/fix/later.php'],
            'the project, before a script' => ['site/app/first.php', 'shared/bin/later.php'],
            'a linked file loaded, before a library' => ['shared/src/first.php', 'site/vendor/fix/later.php'],
            'a linked file loaded, before a script' => ['shared/src/first.php', 'shared/bin/later.php'],
        ];
        // A function of a file nothing loads comes after the libraries, a
        // class before them.
        $ofFunctions = $places + ['a library, before a script' => ['site/vendor/fix/first.php', 'shared/bin/later.php']];
        $ofClasses = $places + ['a script, before a library' => ['shared/bin/first.php', 'site/vendor/fix/later.php']];

        yield 'a function' => ['declaration' => "<?php\nnamespace App;\nfunction grep(%sstring \$a, %sstring \$b) {}\n", 'called' => 'App\\grep', 'places' => $ofFunctions];
        yield 'a global function' => ['declaration' => "<?php\nfunction search_in(%sstring \$a, %sstring \$b) {}\n", 'called' => 'search_in', 'places' => $ofFunctions];
        yield 'a function under a condition' => ['declaration' => "<?php\nnamespace App;\nif (\\PHP_VERSION_ID >= 80100) {\n    function grep(%sstring \$a, %sstring \$b) {}\n}\n", 'called' => 'App\\grep', 'places' => $ofFunctions];
        yield 'a function declared where it is missing' => ['declaration' => "<?php\nnamespace App;\nif (!\\function_exists('App\\grep')) {\n    function grep(%sstring \$a, %sstring \$b) {}\n}\n", 'called' => 'App\\grep', 'places' => $ofFunctions];
        yield 'a method' => ['declaration' => "<?php\nnamespace App;\nfinal class Text { public static function grep(%sstring \$a, %sstring \$b) {} }\n", 'called' => 'App\\Text::grep', 'places' => $ofClasses];
        yield 'a method of an enumeration' => ['declaration' => "<?php\nnamespace App;\nenum Text { public static function grep(%sstring \$a, %sstring \$b) {} }\n", 'called' => 'App\\Text::grep', 'places' => $ofClasses];
        yield 'a method of a class under a condition' => ['declaration' => "<?php\nnamespace App;\nif (\\PHP_VERSION_ID >= 80100) {\n    final class Text { public static function grep(%sstring \$a, %sstring \$b) {} }\n}\n", 'called' => 'App\\Text::grep', 'places' => $ofClasses];
    }

    /**
     * A class that has no such method leaves the call without one: the
     * method another file gives a class of its name is not called.
     */
    #[Test]
    public function test_a_class_without_the_method_hides_a_later_one(): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\nnamespace App;\nText::grep('/one(/');\n",
            'site/app/Text.php' => "<?php\nnamespace App;\nfinal class Text { public static function find(string \$a) {} }\n",
            'site/vendor/fix/Text.php' => "<?php\nnamespace App;\nfinal class Text { public static function grep(#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] string \$a) {} }\n",
        ]);

        $this->assertNull(self::parametersMarked($project.'/site/app/Text.php', 'App\\Text::grep'), 'PHP finds no such method.');

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $this->assertSame([], (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app'], vendorPaths: [$project.'/site/vendor']), $name);
        }
    }

    /**
     * The parameters of the function, or of the method, that carry an
     * attribute once PHP has run the file; null when it has none.
     *
     * @return list<int>|null
     */
    private static function parametersMarked(string $file, string $called): ?array
    {
        $code = 'require $argv[1]; $called = explode("::", $argv[2]);'
            .' if (isset($called[1]) ? !method_exists(...$called) : !function_exists($called[0])) { echo "null"; exit; }'
            .' $function = isset($called[1]) ? new ReflectionMethod(...$called) : new ReflectionFunction($called[0]);'
            .' echo json_encode(array_keys(array_filter($function->getParameters(), static fn ($parameter) => [] !== $parameter->getAttributes())));';
        $process = proc_open([\PHP_BINARY, '-d', 'error_reporting=0', '-r', $code, '--', $file, $called], ProcessPipes::descriptors(), $pipes);
        self::assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);
        self::assertSame(0, proc_close($process), $output.$errors);

        /** @var list<int>|null $marked */
        $marked = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        return $marked;
    }
}
