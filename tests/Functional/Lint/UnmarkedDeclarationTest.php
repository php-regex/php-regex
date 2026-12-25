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

use PHPRegex\LanguageServer\Document\PatternDeclarations;
use PHPRegex\LanguageServer\Document\RegexFinder;
use PHPRegex\LanguageServer\Document\RegexOccurrence;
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
 * Of a function or a class several files declare, a call reaches the one PHP
 * has once vendor/autoload.php has run, whether it marks a parameter or not:
 * one that marks none is no reason to read the call by another file.
 */
final class UnmarkedDeclarationTest extends TestCase
{
    use TemporaryProject;

    private const OF_FUNCTION = 'function grep(%sstring $a, %sstring $b) {}';

    private const OF_METHOD = 'final class Text { public static function grep(%sstring $a, %sstring $b) {} }';

    /**
     * @param string                               $first  what declares the function or the method that is reached, "%s"
     *                                                     standing before each of its two parameters
     * @param string                               $other  what declares it in the other file
     * @param string                               $called the function, or the class and its method, as PHP finds it
     * @param array<string, array{string, string}> $places the file whose declaration is reached, and the one that
     *                                                     declares it too, its second parameter marked
     */
    #[Test]
    #[DataProvider('provideDeclarations')]
    public function test_a_declaration_that_marks_nothing_hides_a_later_one(string $first, string $other, string $called, array $places): void
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';
        $function = str_contains($called, '::') ? substr($called, (int) strrpos($called, '\\') + 1) : '\\'.$called;
        foreach (['nothing' => ['', []], 'its first parameter' => [$mark, ['/one(/']]] as $marked => [$attribute, $patterns]) {
            foreach ($places as $order => [$reached, $hidden]) {
                $project = $this->makeProject([
                    'site/app/caller.php' => "<?php\nnamespace App;\n".$function."('/one(/', '/two(/');\n",
                    'site/helpers/.keep' => '',
                    'site/vendor/.keep' => '',
                    'shared/composer.json' => '{"autoload": {"classmap": ["src/"], "files": ["src/reached.php", "src/hidden.php"]}}',
                    $reached => sprintf($first, $attribute, ''),
                    $hidden => sprintf($other, '', $mark),
                ]);
                $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

                $this->assertSame([] === $patterns ? [] : [0], self::parametersMarked($project, [$reached, $hidden], $called), $order.', the first marks '.$marked);

                foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
                    $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

                    $this->assertSame($patterns, array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $order.', the first marks '.$marked.', '.$name);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{first: string, other: string, called: string, places: array<string, array{string, string}>}>
     */
    public static function provideDeclarations(): iterable
    {
        // PHP ends where two files it runs declare one function: a library
        // that declares the one of the project does so in a file that its
        // composer.json does not name.
        $overScripts = [
            'the project, before a script' => ['site/app/reached.php', 'shared/bin/hidden.php'],
            'a linked file loaded, before a script' => ['shared/src/reached.php', 'shared/bin/hidden.php'],
            'a library, before a script' => ['site/vendor/fix/src/reached.php', 'shared/bin/hidden.php'],
        ];
        $overLibraries = [
            'the project, before a library' => ['site/app/reached.php', 'site/vendor/fix/%s/hidden.php'],
            'a linked file loaded, before a library' => ['shared/src/reached.php', 'site/vendor/fix/%s/hidden.php'],
        ];
        $places = static fn (string $directory): array => $overScripts + array_map(static fn (array $files): array => [$files[0], sprintf($files[1], $directory)], $overLibraries);
        $libraryFirst = [
            'a library, before the project' => ['site/vendor/fix/src/reached.php', 'site/app/hidden.php'],
            'a library, before a linked file loaded' => ['site/vendor/fix/src/reached.php', 'shared/src/hidden.php'],
        ];
        $source = static fn (string $declaration, string $opens = '', string $closes = ''): string => "<?php\nnamespace App;\n".$opens."\n".$declaration."\n".$closes."\n";
        $beforeAnother = ['the project, before the project' => ['site/app/reached.php', 'site/app/unless.php']];

        $plain = $source(self::OF_FUNCTION);
        $there = $source(self::OF_FUNCTION, 'if (\\PHP_VERSION_ID >= 80100) {', '}');
        $missing = $source(self::OF_FUNCTION, 'if (!\\function_exists(\'App\\grep\')) {', '}');
        $global = "<?php\nfunction search_in(%sstring \$a, %sstring \$b) {}\n";
        yield 'a function' => ['first' => $plain, 'other' => $plain, 'called' => 'App\\grep', 'places' => $places('stubs')];
        yield 'a global function' => ['first' => $global, 'other' => $global, 'called' => 'search_in', 'places' => $places('stubs')];
        yield 'a function under a condition' => ['first' => $there, 'other' => $there, 'called' => 'App\\grep', 'places' => $overScripts];
        yield 'a function declared where it is missing' => ['first' => $missing, 'other' => $missing, 'called' => 'App\\grep', 'places' => $overScripts + $libraryFirst];
        yield 'a function, then one declared where it is missing' => ['first' => $plain, 'other' => $missing, 'called' => 'App\\grep', 'places' => $libraryFirst + $beforeAnother];
        yield 'a function, then one declared where it is missing, up to "endif"' => ['first' => $plain, 'other' => $source(self::OF_FUNCTION, 'if (!\\function_exists(\'App\\grep\')):', 'endif;'), 'called' => 'App\\grep', 'places' => $libraryFirst + $beforeAnother];
        yield 'a function, then one of an older PHP' => ['first' => $plain, 'other' => $source(self::OF_FUNCTION, 'if (\\PHP_VERSION_ID < 80100) {', '}'), 'called' => 'App\\grep', 'places' => $libraryFirst + $beforeAnother];
        yield 'a function, then one a function declares' => ['first' => $plain, 'other' => $source(self::OF_FUNCTION, 'function boot() {', '}'), 'called' => 'App\\grep', 'places' => $libraryFirst + $beforeAnother];

        $plain = $source(self::OF_METHOD);
        $there = $source(self::OF_METHOD, 'if (\\PHP_VERSION_ID >= 80100) {', '}');
        $missing = $source(self::OF_METHOD, 'if (!\\class_exists(Text::class)) {', '}');
        $enumeration = str_replace('final class', 'enum', $plain);
        yield 'a method' => ['first' => $plain, 'other' => $plain, 'called' => 'App\\Text::grep', 'places' => $places('src')];
        yield 'a method of an enumeration' => ['first' => $enumeration, 'other' => $enumeration, 'called' => 'App\\Text::grep', 'places' => $places('src')];
        yield 'a method of a class under a condition' => ['first' => $there, 'other' => $there, 'called' => 'App\\Text::grep', 'places' => $overScripts];
        yield 'a method of a class declared where it is missing' => ['first' => $missing, 'other' => $missing, 'called' => 'App\\Text::grep', 'places' => $overScripts + $libraryFirst];
        yield 'a method, then one of a class declared where it is missing' => ['first' => $plain, 'other' => $missing, 'called' => 'App\\Text::grep', 'places' => $libraryFirst + $beforeAnother];
        yield 'a method, then one of a class of an older PHP' => ['first' => $plain, 'other' => $source(self::OF_METHOD, 'if (\\PHP_VERSION_ID < 80100) {', '}'), 'called' => 'App\\Text::grep', 'places' => $libraryFirst + $beforeAnother];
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

        $this->assertNull(self::parametersMarked($project, ['site/app/Text.php', 'site/vendor/fix/Text.php'], 'App\\Text::grep'), 'PHP finds no such method.');

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $this->assertSame([], (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app'], vendorPaths: [$project.'/site/vendor']), $name);
        }
    }

    /**
     * PHP has its own functions before any file runs: a file that declares
     * one where it is missing declares nothing.
     */
    #[Test]
    public function test_a_function_of_php_hides_one_declared_where_it_is_missing(): void
    {
        $caller = "<?php\ntrim('/one(/', '/two(/');\n";
        $project = $this->makeProject([
            'app/caller.php' => $caller,
            'app/fallback.php' => "<?php\nif (!function_exists('trim')) {\n    function trim(string \$a, #[\\PHPRegex\\Parser\\Attribute\\RegexPattern] string \$b) {}\n}\n",
        ]);
        $this->assertSame([], self::parametersMarked($project, ['app/fallback.php'], 'trim'));

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $this->assertSame([], (new PatternExtractor($strategy))->extract([$project.'/app']), $name);
        }

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['.'], []);
        $this->assertSame([], (new RegexFinder())->find($caller, declarations: $declarations), 'the editor');
    }

    /**
     * A constant is read from the declaration PHP reaches, by the lint and
     * by the editor, whose open document stands for its file.
     *
     * @param string                $name    the constant, as PHP finds it
     * @param string                $reached what declares it in the file PHP reads it from, "%s" standing for its value
     * @param string                $other   what declares it in the other file
     * @param array<string, string> $places  the other file
     */
    #[Test]
    #[DataProvider('provideConstants')]
    public function test_a_constant_is_read_from_the_declaration_php_reaches(string $name, string $reached, string $other, array $places): void
    {
        $caller = "<?php\n\\preg_match(\\".$name.", 'x');\n";
        foreach ($places as $where => $file) {
            $project = $this->makeProject([
                'site/app/caller.php' => $caller,
                'site/helpers/.keep' => '',
                'shared/composer.json' => '{"autoload": {"files": ["src/other.php"]}}',
                'site/vendor/fix/src/reached.php' => sprintf($reached, "'/library(/'"),
                $file => sprintf($other, "'/project(/'"),
            ]);
            $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));
            $this->assertSame('/library(/', self::afterTheAutoloader($project, [$file, 'site/vendor/fix/src/reached.php'], $name, 'echo json_encode(constant($argv[1]), JSON_UNESCAPED_SLASHES);'), $where);

            foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $strategyName => $strategy) {
                $occurrences = (new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']);

                $this->assertSame(['/library(/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $where.', '.$strategyName);
            }

            $declarations = new PatternDeclarations();
            $declarations->scanWorkspace($project, ['site/app', 'shared/src'], []);
            $declarations->scanLibraries($project.'/site/vendor');
            $read = static fn (): array => array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, (new RegexFinder())->find($caller, declarations: $declarations));
            $this->assertSame(['/library(/'], $read(), $where.', the editor');

            $this->assertTrue($declarations->readDocument('file:///'.ltrim($project, '/').'/site/vendor/fix/src/reached.php', sprintf($reached, "'/edited(/'")));
            $this->assertSame(['/edited(/'], $read(), $where.', the file of the library is open');
        }
    }

    /**
     * @return iterable<string, array{name: string, reached: string, other: string, places: array<string, string>}>
     */
    public static function provideConstants(): iterable
    {
        $loaded = ['the project' => 'site/app/other.php', 'a linked file loaded' => 'shared/src/other.php'];
        $class = 'final class Text { const RE = %s; }';
        $reached = "<?php\nnamespace App;\n".$class."\n";
        yield 'a class of a script' => ['name' => 'App\\Text::RE', 'reached' => $reached, 'other' => $reached, 'places' => ['a script' => 'shared/bin/other.php']];
        yield 'a class declared where it is missing' => ['name' => 'App\\Text::RE', 'reached' => $reached, 'other' => "<?php\nnamespace App;\nif (!\\class_exists(Text::class)) {\n    ".$class."\n}\n", 'places' => $loaded];
        yield 'a class of an older PHP, up to "endif"' => ['name' => 'App\\Text::RE', 'reached' => $reached, 'other' => "<?php\nnamespace App;\nif (\\PHP_VERSION_ID < 80100):\n    ".$class."\nendif;\n", 'places' => $loaded];
        yield 'a define() where the constant is missing' => ['name' => 'APP_RE', 'reached' => "<?php\ndefine('APP_RE', %s);\n", 'other' => "<?php\nif (!defined('APP_RE')) {\n    define('APP_RE', %s);\n}\n", 'places' => $loaded];
        yield 'a define() after "||"' => ['name' => 'APP_RE', 'reached' => "<?php\nconst APP_RE = %s;\n", 'other' => "<?php\ndefined('APP_RE') || define('APP_RE', %s);\n", 'places' => $loaded];
        yield 'a define() of a namespace, with no braces' => ['name' => 'APP_RE', 'reached' => "<?php\nnamespace Lib;\ndefine('APP_RE', %s);\n", 'other' => "<?php\nnamespace App;\nif (!defined('APP_RE')) define('APP_RE', %s);\n", 'places' => $loaded];
    }

    /**
     * What PHP reads of a constant one file of the project declares, and
     * another under a condition, depends on the files that run and on the
     * first of them: neither is read.
     *
     * @param string             $name    the constant, as PHP finds it
     * @param string             $plain   what declares it under no condition
     * @param string             $guarded what declares it under one
     * @param list<list<string>> $runs    the files PHP runs, in two orders that lead to one and to the other
     */
    #[Test]
    #[DataProvider('provideConstantsDeclaredBothWays')]
    public function test_a_constant_the_project_declares_both_ways_is_not_read(string $name, string $plain, string $guarded, array $runs): void
    {
        $caller = "<?php\n\\preg_match(\\".$name.", 'x');\n\\preg_match('/read(/', 'x');\n";
        $project = $this->makeProject(['app/caller.php' => $caller, 'app/plain.php' => $plain, 'app/guarded.php' => $guarded]);
        $this->assertSame(['/plain(/', '/guarded(/'], array_map(static fn (array $files): mixed => self::afterTheAutoloader($project, $files, $name, 'echo json_encode(constant($argv[1]), JSON_UNESCAPED_SLASHES);'), $runs));

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $strategyName => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/app']);

            $this->assertSame(['/read(/'], array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences)), $strategyName);
        }

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['.'], []);
        $this->assertSame(['/read(/'], array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, (new RegexFinder())->find($caller, declarations: $declarations)), 'the editor');
    }

    /**
     * @return iterable<string, array{name: string, plain: string, guarded: string, runs: list<list<string>>}>
     */
    public static function provideConstantsDeclaredBothWays(): iterable
    {
        yield 'a define()' => [
            'name' => 'APP_RE',
            'plain' => "<?php\ndefine('APP_RE', '/plain(/');\n",
            'guarded' => "<?php\nif (!defined('APP_RE')) {\n    define('APP_RE', '/guarded(/');\n}\n",
            'runs' => [['app/plain.php', 'app/guarded.php'], ['app/guarded.php', 'app/plain.php']],
        ];
        yield 'a class' => [
            'name' => 'App\\Text::RE',
            'plain' => "<?php\nnamespace App;\nfinal class Text { const RE = '/plain(/'; }\n",
            'guarded' => "<?php\nnamespace App;\nif (\\PHP_VERSION_ID >= 80100) {\n    final class Text { const RE = '/guarded(/'; }\n}\n",
            'runs' => [['app/plain.php'], ['app/plain.php', 'app/guarded.php']],
        ];
    }

    /**
     * A file of a library is the library's when it is open too: the class
     * of the project still comes before its own.
     */
    #[Test]
    public function test_an_open_file_of_a_library_leaves_the_constants_of_the_project(): void
    {
        $caller = "<?php\n\\preg_match(\\App\\Text::RE, 'x');\n";
        $declares = "<?php\nnamespace App;\nfinal class Text { const RE = '%s'; }\n";
        $project = $this->makeProject(['app/caller.php' => $caller, 'app/Text.php' => sprintf($declares, '/project(/'), 'vendor/fix/Text.php' => sprintf($declares, '/library(/')]);
        $this->assertSame('/project(/', self::afterTheAutoloader($project, ['app/Text.php', 'vendor/fix/Text.php'], 'App\\Text::RE', 'echo json_encode(constant($argv[1]), JSON_UNESCAPED_SLASHES);'));

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['app'], []);
        $declarations->scanLibraries($project.'/vendor');
        $read = static fn (): array => array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, (new RegexFinder())->find($caller, declarations: $declarations));
        $this->assertSame(['/project(/'], $read());

        $this->assertTrue($declarations->readDocument('file:///'.ltrim($project, '/').'/vendor/fix/Text.php', sprintf($declares, '/edited(/')));
        $this->assertSame(['/project(/'], $read(), 'the file of the library is open');
    }

    /**
     * The editor reads the declarations as the lint does, and again as the
     * files and the open documents change.
     *
     * @param string $first  what declares the function or the method that is reached, "%s" standing before each of its two parameters
     * @param string $other  what declares it in the other file
     * @param string $called the function, or the class and its method, as PHP finds it
     * @param string $file   the file whose declaration is reached
     * @param string $hidden the one that declares it too, its second parameter marked
     */
    #[Test]
    #[DataProvider('provideDeclarationsOfAWorkspace')]
    public function test_the_editor_lets_the_first_declaration_hide_a_later_one(string $first, string $other, string $called, string $file, string $hidden): void
    {
        $first = sprintf($first, '', '');
        $marked = sprintf($other, '', '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ');
        $function = str_contains($called, '::') ? substr($called, (int) strrpos($called, '\\') + 1) : '\\'.$called;
        $caller = "<?php\nnamespace App;\n".$function."('/one(/', '/two(/');\n";
        $site = $this->makeProject(['site/app/caller.php' => $caller, 'site/vendor/.keep' => '', $file => $first, $hidden => $marked]);
        $this->assertSame([], self::parametersMarked($site, [$file, $hidden], $called));
        $this->assertSame([], (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$site.'/site/app'], vendorPaths: [$site.'/site/vendor']));

        $uri = 'file:///'.ltrim($site, '/').'/';
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($site.'/site', ['.'], ['vendor']);
        $declarations->scanLibraries($site.'/site/vendor');
        $read = static fn (PatternDeclarations $declarations): array => array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, (new RegexFinder())->find($caller, declarations: $declarations));

        $this->assertSame([], $read($declarations), 'the first file declares it');

        $this->assertTrue($declarations->readFile($site.'/'.$file, "<?php\n"));
        $this->assertSame(['/two(/'], $read($declarations), 'the file no longer does');

        $this->assertTrue($declarations->readDocument($uri.$file, $first));
        $this->assertSame([], $read($declarations), 'the open document does');

        $declarations->readDocument($uri.$hidden, $marked);
        $this->assertSame([], $read($declarations), 'the other file is open too');

        $this->assertTrue($declarations->closeDocument($uri.$file));
        $this->assertSame(['/two(/'], $read($declarations), 'the document is closed');

        $this->assertTrue($declarations->readFile($site.'/'.$file, $first));
        $this->assertSame([], $read($declarations), 'the file declares it again');

        $this->assertTrue($declarations->forgetFile($site.'/'.$file));
        $this->assertSame(['/two(/'], $read($declarations), 'the file is deleted');

        // A document opened before the libraries are read, as when Composer
        // installs them later.
        $this->assertTrue(unlink($site.'/'.$file));
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($site.'/site', ['.'], ['vendor']);
        $declarations->readDocument($uri.\dirname($file).'/new.php', $first);
        $declarations->scanLibraries($site.'/site/vendor');
        $this->assertSame([], $read($declarations), 'the document was open before');
    }

    /**
     * The rows whose two files stand in the project and in its libraries.
     *
     * @return iterable<string, array{first: string, other: string, called: string, file: string, hidden: string}>
     */
    public static function provideDeclarationsOfAWorkspace(): iterable
    {
        foreach (self::provideDeclarations() as $name => $row) {
            foreach ($row['places'] as $order => [$file, $hidden]) {
                if (str_starts_with($file, 'site/') && str_starts_with($hidden, 'site/')) {
                    yield $name.', '.$order => ['first' => $row['first'], 'other' => $row['other'], 'called' => $row['called'], 'file' => $file, 'hidden' => $hidden];
                }
            }
        }
    }

    /**
     * The parameters of the function, or of the method, that carry an
     * attribute, by the declaration PHP reaches; null when it has none.
     *
     * @param list<string> $files those that declare it
     *
     * @return list<int>|null
     */
    private static function parametersMarked(string $project, array $files, string $called): ?array
    {
        /** @var list<int>|null $marked */
        $marked = self::afterTheAutoloader($project, $files, $called, '$called = explode("::", $argv[1]);'
            .' $missing = isset($called[1]) ? !method_exists(...$called) : !function_exists($called[0]);'
            .' $function = $missing ? null : (isset($called[1]) ? new ReflectionMethod(...$called) : new ReflectionFunction($called[0]));'
            .' echo json_encode($missing ? null : array_keys(array_filter($function->getParameters(), static fn ($parameter) => [] !== $parameter->getAttributes())));');

        return $marked;
    }

    /**
     * What PHP answers about a name once it has run what vendor/autoload.php
     * runs. As Composer writes it, a class is asked of the class map, where
     * a file of the project comes before one of a library, and the files
     * named under "files" run at once, the libraries' before the project's.
     * A script, and a stub of a library, are not run.
     *
     * @param list<string> $files those that declare the name, each in the project, below shared/ or in vendor/
     * @param string       $name  a function or a constant, or a class with "::" and its method or its constant
     */
    private static function afterTheAutoloader(string $project, array $files, string $name, string $code): mixed
    {
        $classMap = '-';
        $run = [];
        foreach ([true, false] as $ofLibraries) {
            foreach ($files as $file) {
                if (str_contains($file, 'vendor/') !== $ofLibraries || str_contains($file, '/bin/') || str_contains($file, '/stubs/')) {
                    continue;
                }

                // A file that declares a class under a condition stands
                // among the "files": no class map leads to it.
                if (str_contains($name, '::') && !str_contains((string) file_get_contents($project.'/'.$file), 'if (')) {
                    $classMap = $project.'/'.$file;
                } else {
                    $run[] = $project.'/'.$file;
                }
            }
        }

        $autoloader = 'spl_autoload_register(static function () use ($argv): void { if ("-" !== $argv[2]) { require_once $argv[2]; } });'
            .' foreach (array_slice($argv, 3) as $file) { require_once $file; } ';
        $process = proc_open([\PHP_BINARY, '-n', '-d', 'error_reporting=0', '-r', $autoloader.$code, '--', $name, $classMap, ...$run], ProcessPipes::descriptors(), $pipes);
        self::assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);
        self::assertSame(0, proc_close($process), $output.$errors);

        return json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
    }
}
