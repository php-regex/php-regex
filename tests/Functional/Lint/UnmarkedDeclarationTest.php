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

use Composer\Autoload\ClassLoader;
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
 * Of a function or a class several files declare, a call is read by the
 * first in the order the declarations come in, whether it marks a parameter
 * or not: one that marks none is no reason to read the call by another file,
 * but where PHP may have the one of a library.
 */
final class UnmarkedDeclarationTest extends TestCase
{
    use TemporaryProject;

    private const OF_FUNCTION = 'function grep(%sstring $a, %sstring $b) {}';

    private const OF_METHOD = 'final class Text { public static function grep(%sstring $a, %sstring $b) {} }';

    private const OF_CONSTANT = 'final class Text { const RE = %s; }';

    /**
     * @param string                               $declaration what declares the function or the method in both files, "%s"
     *                                                          standing before each of its two parameters
     * @param string                               $called      the function, or the class and its method, as PHP finds it
     * @param array<string, array{string, string}> $places      the file whose declaration is reached, and the one that
     *                                                          declares it too, its second parameter marked
     */
    #[Test]
    #[DataProvider('provideDeclarations')]
    public function test_a_declaration_that_marks_nothing_hides_a_later_one(string $declaration, string $called, array $places): void
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';
        foreach (['nothing' => ['', []], 'its first parameter' => [$mark, ['/one(/']]] as $marked => [$attribute, $patterns]) {
            foreach ($places as $order => [$reached, $hidden]) {
                $project = $this->makeProjectCalling($called, [$reached => sprintf($declaration, $attribute, ''), $hidden => sprintf($declaration, '', $mark)]);

                $this->assertSame([] === $patterns ? [] : [0], self::parametersMarked($project, [$reached, $hidden], $called), $order.', the first marks '.$marked);

                foreach (self::readByTheLint($project) as $name => $read) {
                    $this->assertSame($patterns, $read, $order.', the first marks '.$marked.', '.$name);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{declaration: string, called: string, places: array<string, array{string, string}>}>
     */
    public static function provideDeclarations(): iterable
    {
        // PHP ends where two files it runs declare one function: a library
        // that declares the one of the project does so in a file that its
        // composer.json does not name.
        $ofFunctions = [
            'the project, before a script' => ['site/app/reached.php', 'shared/bin/hidden.php'],
            'a linked file loaded, before a script' => ['shared/src/reached.php', 'shared/bin/hidden.php'],
            'a library, before a script' => ['site/vendor/fix/src/reached.php', 'shared/bin/hidden.php'],
            'the project, before a library' => ['site/app/reached.php', 'site/vendor/fix/stubs/hidden.php'],
            'a linked file loaded, before a library' => ['shared/src/reached.php', 'site/vendor/fix/stubs/hidden.php'],
        ];
        $source = static fn (string $declaration, string $opens = '', string $closes = ''): string => "<?php\nnamespace App;\n".$opens."\n".$declaration."\n".$closes."\n";
        $there = ['if (\\PHP_VERSION_ID >= 80100) {', '}'];

        yield 'a function' => ['declaration' => $source(self::OF_FUNCTION), 'called' => 'App\\grep', 'places' => $ofFunctions];
        yield 'a global function' => ['declaration' => "<?php\nfunction search_in(%sstring \$a, %sstring \$b) {}\n", 'called' => 'search_in', 'places' => $ofFunctions];
        // Before a library, one under a condition: see the test below.
        $ofScripts = array_slice($ofFunctions, 0, 3);
        yield 'a function under a condition' => ['declaration' => $source(self::OF_FUNCTION, ...$there), 'called' => 'App\\grep', 'places' => $ofScripts];
        yield 'a function declared where it is missing' => ['declaration' => $source(self::OF_FUNCTION, 'if (!\\function_exists(\'App\\grep\')) {', '}'), 'called' => 'App\\grep', 'places' => $ofScripts];

        // Where both name their classes by psr-4, Composer looks for one in
        // the directories of the project first, and includes the file
        // whatever stands around the class.
        $ofClasses = [
            'the project, before a script' => ['site/app/Text.php', 'shared/bin/Text.php'],
            'a linked file loaded, before a script' => ['shared/src/Text.php', 'shared/bin/Text.php'],
            'the project, before a library' => ['site/app/Text.php', 'site/vendor/fix/src/Text.php'],
            'a linked file loaded, before a library' => ['shared/src/Text.php', 'site/vendor/fix/src/Text.php'],
        ];

        yield 'a method' => ['declaration' => $source(self::OF_METHOD), 'called' => 'App\\Text::grep', 'places' => $ofClasses];
        yield 'a method of an enumeration' => ['declaration' => str_replace('final class', 'enum', $source(self::OF_METHOD)), 'called' => 'App\\Text::grep', 'places' => $ofClasses];
        yield 'a method of a class under a condition' => ['declaration' => $source(self::OF_METHOD, ...$there), 'called' => 'App\\Text::grep', 'places' => $ofClasses];
        yield 'a method of a class declared where it is missing' => ['declaration' => $source(self::OF_METHOD, 'if (!\\class_exists(Text::class)) {', '}'), 'called' => 'App\\Text::grep', 'places' => $ofClasses];
    }

    /**
     * A function the project declares under a condition, or a class in a
     * file that has not its name, may not be what PHP has. Where it marks
     * nothing it hides none of a library, so no pattern PHP runs is lost;
     * where it marks a parameter, it is read first.
     *
     * @param string                                               $declaration what declares it in the project, "%s" standing
     *                                                                          before each of its two parameters
     * @param string                                               $other       what declares it in the library
     * @param string                                               $called      the function, or the class and its method, as
     *                                                                          PHP finds it
     * @param array<string, array{string, string, list<int>|null}> $places      the file of the project, the one of the
     *                                                                          library, its second parameter marked, and what
     *                                                                          the one PHP has marks when the project's marks
     *                                                                          nothing
     */
    #[Test]
    #[DataProvider('provideDeclarationsThatMayNotBeThere')]
    public function test_a_declaration_that_may_not_be_there_hides_none_of_a_library(string $declaration, string $other, string $called, array $places): void
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';
        foreach ($places as $order => [$file, $library, $php]) {
            foreach (['nothing' => ['', ['/two(/']], 'its first parameter' => [$mark, ['/one(/']]] as $marked => [$attribute, $patterns]) {
                $project = $this->makeProjectCalling($called, [$file => sprintf($declaration, $attribute, ''), $library => sprintf($other, '', $mark)]);
                $where = $order.', the one of the project marks '.$marked;
                if ('' === $attribute) {
                    $this->assertSame($php, self::parametersMarked($project, [$file, $library], $called), $where);
                }

                foreach (self::readByTheLint($project) as $name => $read) {
                    $this->assertSame($patterns, $read, $where.', '.$name);
                }

                // The editor follows no link.
                if (str_starts_with($file, 'site/')) {
                    $declarations = new PatternDeclarations();
                    $declarations->scanWorkspace($project.'/site', ['.'], ['vendor']);
                    $declarations->scanLibraries($project.'/site/vendor');
                    $caller = (string) file_get_contents($project.'/site/app/caller.php');
                    $this->assertSame($patterns, self::readByTheEditor($declarations, $caller), $where.', the editor');

                    $declarations->readDocument('file:///'.ltrim($project, '/').'/'.$file, sprintf($declaration, $attribute, ''));
                    $this->assertSame($patterns, self::readByTheEditor($declarations, $caller), $where.', the file is open');
                }
            }
        }
    }

    /**
     * @return iterable<string, array{declaration: string, other: string, called: string, places: array<string, array{string, string, list<int>|null}>}>
     */
    public static function provideDeclarationsThatMayNotBeThere(): iterable
    {
        $source = static fn (string $declaration, string $opens = '', string $closes = ''): string => "<?php\nnamespace App;\n".$opens."\n".$declaration."\n".$closes."\n";
        // Composer runs the files a library names under "files" first.
        $loaded = [
            'the project, a file of a library loaded' => ['site/app/other.php', 'site/vendor/fix/src/reached.php', [1]],
            'a linked file, a file of a library loaded' => ['shared/src/other.php', 'site/vendor/fix/src/reached.php', [1]],
        ];
        $stub = static fn (?array $php): array => [
            'the project, a stub of a library' => ['site/app/other.php', 'site/vendor/fix/stubs/hidden.php', $php],
            'a linked file, a stub of a library' => ['shared/src/other.php', 'site/vendor/fix/stubs/hidden.php', $php],
        ];

        $plain = $source(self::OF_FUNCTION);
        $missing = $source(self::OF_FUNCTION, 'if (!\\function_exists(\'App\\grep\')) {', '}');
        yield 'a function declared where it is missing, by both' => ['declaration' => $missing, 'other' => $missing, 'called' => 'App\\grep', 'places' => $loaded + $stub([])];
        yield 'a function declared where it is missing' => ['declaration' => $missing, 'other' => $plain, 'called' => 'App\\grep', 'places' => $loaded + $stub([])];
        yield 'a function of an older PHP' => ['declaration' => $source(self::OF_FUNCTION, 'if (\\PHP_VERSION_ID < 80100) {', '}'), 'other' => $plain, 'called' => 'App\\grep', 'places' => $loaded + $stub(null)];
        yield 'a function under a condition that holds' => ['declaration' => $source(self::OF_FUNCTION, 'if (\\PHP_VERSION_ID >= 80100) {', '}'), 'other' => $plain, 'called' => 'App\\grep', 'places' => $stub([])];
        yield 'a function a function declares' => ['declaration' => $source(self::OF_FUNCTION, 'function boot() {', '}'), 'other' => $plain, 'called' => 'App\\grep', 'places' => $loaded + $stub(null)];

        // The stubs of an editor, and a file of a linked directory that no
        // composer.json autoloads.
        yield 'a class of a file nothing loads' => ['declaration' => $source(self::OF_METHOD), 'other' => $source(self::OF_METHOD), 'called' => 'App\\Text::grep', 'places' => [
            'the project' => ['site/app/stubs/_ide_helper.php', 'site/vendor/fix/src/Text.php', [1]],
            'a linked directory' => ['shared/bin/Text.php', 'site/vendor/fix/src/Text.php', [1]],
        ]];
    }

    /**
     * A declaration of the project that marks a parameter is read before a
     * library's where PHP has the library's by then too, and one under a
     * condition as any other: the guide says so.
     *
     * @param string                                             $reached what declares the function or the method PHP has
     * @param string                                             $other   what declares it in the other file
     * @param string                                             $called  the function, or the class and its method, as PHP finds it
     * @param array<string, array{string, string, list<string>}> $places  the file PHP has it from, the other one, its second
     *                                                                    parameter marked, and what is read of the first
     */
    #[Test]
    #[DataProvider('provideDeclarationsPhpHasFromElsewhere')]
    public function test_a_declaration_of_the_project_is_read_where_php_has_another(string $reached, string $other, string $called, array $places): void
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';
        foreach ($places as $order => [$file, $elsewhere, $first]) {
            $project = $this->makeProjectCalling($called, [$file => sprintf($reached, $mark, ''), $elsewhere => sprintf($other, '', $mark)]);

            $this->assertSame([0], self::parametersMarked($project, [$file, $elsewhere], $called), $order);

            foreach (self::readByTheLint($project) as $name => $read) {
                $this->assertSame([...$first, '/two(/'], $read, $order.', '.$name);
            }
        }
    }

    /**
     * @return iterable<string, array{reached: string, other: string, called: string, places: array<string, array{string, string, list<string>}>}>
     */
    public static function provideDeclarationsPhpHasFromElsewhere(): iterable
    {
        $source = static fn (string $declaration, string $opens = '', string $closes = ''): string => "<?php\nnamespace App;\n".$opens."\n".$declaration."\n".$closes."\n";
        // Composer runs the files a library names under "files" first.
        $ofLibraries = [
            'a library, before the project' => ['site/vendor/fix/src/reached.php', 'site/app/other.php', []],
            'a library, before a linked file loaded' => ['site/vendor/fix/src/reached.php', 'shared/src/other.php', []],
        ];
        // Two of the project are both read.
        $places = $ofLibraries + ['the project, before the project' => ['site/app/reached.php', 'site/app/unless.php', ['/one(/']]];

        $plain = $source(self::OF_FUNCTION);
        $missing = $source(self::OF_FUNCTION, 'if (!\\function_exists(\'App\\grep\')) {', '}');
        yield 'a function declared where it is missing' => ['reached' => $missing, 'other' => $missing, 'called' => 'App\\grep', 'places' => $ofLibraries];
        yield 'a function, then one declared where it is missing' => ['reached' => $plain, 'other' => $missing, 'called' => 'App\\grep', 'places' => $places];
        yield 'a function, then one declared where it is missing, up to "endif"' => ['reached' => $plain, 'other' => $source(self::OF_FUNCTION, 'if (!\\function_exists(\'App\\grep\')):', 'endif;'), 'called' => 'App\\grep', 'places' => $places];
        yield 'a function, then one of an older PHP' => ['reached' => $plain, 'other' => $source(self::OF_FUNCTION, 'if (\\PHP_VERSION_ID < 80100) {', '}'), 'called' => 'App\\grep', 'places' => $places];
        yield 'a function, then one a function declares' => ['reached' => $plain, 'other' => $source(self::OF_FUNCTION, 'function boot() {', '}'), 'called' => 'App\\grep', 'places' => $places];

        // So does class_exists() load the class of a library, for a file of
        // the project that is no class file of its autoloader.
        $plain = $source(self::OF_METHOD);
        $missing = $source(self::OF_METHOD, 'if (!\\class_exists(Text::class)) {', '}');
        $ofLibraries = [
            'a library, before the project' => ['site/vendor/fix/src/Text.php', 'site/app/other.php', []],
            'a library, before a linked file loaded' => ['site/vendor/fix/src/Text.php', 'shared/src/other.php', []],
        ];
        $places = $ofLibraries + ['the project, before the project' => ['site/app/Text.php', 'site/app/unless.php', ['/one(/']]];
        yield 'a method of a class declared where it is missing' => ['reached' => $missing, 'other' => $missing, 'called' => 'App\\Text::grep', 'places' => $ofLibraries];
        yield 'a method, then one of a class declared where it is missing' => ['reached' => $plain, 'other' => $missing, 'called' => 'App\\Text::grep', 'places' => $places];
        yield 'a method, then one of a class of an older PHP' => ['reached' => $plain, 'other' => $source(self::OF_METHOD, 'if (\\PHP_VERSION_ID < 80100) {', '}'), 'called' => 'App\\Text::grep', 'places' => $places];

        // The copy the project links to work on is read, not the one
        // installed, even where no composer.json autoloads it.
        yield 'a method, then one of a script' => ['reached' => $plain, 'other' => $plain, 'called' => 'App\\Text::grep', 'places' => ['a library, before a script' => ['site/vendor/fix/src/Text.php', 'shared/bin/Text.php', []]]];
    }

    /**
     * A class of the project that has no such method hides the one of a
     * library that marks it: PHP finds no method, so nothing is read.
     */
    #[Test]
    public function test_a_class_without_the_method_hides_a_later_one(): void
    {
        $project = $this->makeProject([
            'site/app/caller.php' => "<?php\nnamespace App;\nText::grep('/one(/');\n",
            'site/app/Text.php' => "<?php\nnamespace App;\nfinal class Text {}\n",
            'site/vendor/fix/Text.php' => "<?php\nnamespace App;\nfinal class Text { public static function grep(#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] string \$a) {} }\n",
        ]);

        $this->assertNull(self::parametersMarked($project, ['site/app/Text.php', 'site/vendor/fix/Text.php'], 'App\\Text::grep'), 'PHP finds no such method.');

        foreach (self::readByTheLint($project) as $name => $read) {
            $this->assertSame([], $read, $name);
        }
    }

    /**
     * A function the project declares where PHP lacks it is read whatever
     * PHP runs the lint: the project may run on one that lacks it. One that
     * every PHP has is read too.
     *
     * @param list<int> $marked what the function marks in a PHP that lacks it, unless every PHP has it
     */
    #[Test]
    #[DataProvider('provideFunctionsOfPhp')]
    public function test_a_fallback_for_a_function_of_php_is_read(string $function, bool $disabled, array $marked): void
    {
        $caller = "<?php\n".$function."('/one(/', '/two(/');\n";
        $project = $this->makeProject([
            'app/caller.php' => $caller,
            'app/fallback.php' => "<?php\nif (!function_exists('".$function."')) {\n    function ".$function."(string \$a, #[\\PHPRegex\\Parser\\Attribute\\RegexPattern] string \$b) {}\n}\n",
        ]);
        $this->assertSame($marked, self::parametersMarked($project, ['app/fallback.php'], $function, $disabled ? ['-d', 'disable_functions='.$function] : []));

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $this->assertSame(['/two(/'], self::patterns((new PatternExtractor($strategy))->extract([$project.'/app'])), $name);
        }

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['.'], []);
        $this->assertSame(['/two(/'], self::readByTheEditor($declarations, $caller), 'the editor');
    }

    /**
     * @return iterable<string, array{function: string, disabled: bool, marked: list<int>}>
     */
    public static function provideFunctionsOfPhp(): iterable
    {
        yield 'one of PHP 8.4, which PHP 8.3 lacks' => ['function' => 'mb_trim', 'disabled' => true, 'marked' => [1]];
        yield 'one every PHP has' => ['function' => 'trim', 'disabled' => false, 'marked' => []];
    }

    /**
     * A constant is read from the first declaration in the same order, by
     * the lint and by the editor, whose open document stands for its file.
     *
     * @param string                $name    the constant, as PHP finds it
     * @param string                $library what declares it in vendor/, "%s" standing for its value
     * @param string                $from    the file of the library
     * @param string                $project what declares it in the other file
     * @param array<string, string> $places  the other file
     * @param string                $php     the value PHP has
     * @param list<string>          $read
     */
    #[Test]
    #[DataProvider('provideConstants')]
    public function test_a_constant_is_read_from_the_first_declaration(string $name, string $library, string $from, string $project, array $places, string $php, array $read): void
    {
        $caller = "<?php\n\\preg_match(\\".$name.", 'x');\n";
        foreach ($places as $where => $file) {
            $directory = $this->makeProjectCalling('', ['site/app/caller.php' => $caller, $from => sprintf($library, "'/library(/'"), $file => sprintf($project, "'/project(/'")]);
            $this->assertSame($php, self::valueOf($directory, [$file, $from], $name), $where);

            foreach (self::readByTheLint($directory) as $strategy => $patterns) {
                $this->assertSame($read, $patterns, $where.', '.$strategy);
            }

            $declarations = new PatternDeclarations();
            $declarations->scanWorkspace($directory, ['site/app', 'shared'], []);
            $declarations->scanLibraries($directory.'/site/vendor');
            $this->assertSame($read, self::readByTheEditor($declarations, $caller), $where.', the editor');

            $this->assertTrue($declarations->readDocument('file:///'.ltrim($directory, '/').'/'.$from, sprintf($library, "'/edited(/'")));
            $this->assertSame(str_replace('library', 'edited', $read), self::readByTheEditor($declarations, $caller), $where.', the file of the library is open');
        }
    }

    /**
     * @return iterable<string, array{name: string, library: string, from: string, project: string, places: array<string, string>, php: string, read: list<string>}>
     */
    public static function provideConstants(): iterable
    {
        $source = static fn (string $opens = '', string $closes = ''): string => "<?php\nnamespace App;\n".$opens.self::OF_CONSTANT.$closes."\n";
        $class = ['name' => 'App\\Text::RE', 'library' => $source(), 'from' => 'site/vendor/fix/src/Text.php'];
        $missing = $source("if (!\\class_exists(Text::class)) {\n", "\n}");
        $there = ['the project' => 'site/app/Text.php', 'a linked file loaded' => 'shared/src/Text.php'];
        $run = ['the project' => 'site/app/other.php', 'a linked file loaded' => 'shared/src/other.php'];
        $project = ['php' => '/project(/', 'read' => ['/project(/']];

        yield 'a class of a library alone' => $class + ['project' => "<?php\n", 'places' => $run, 'php' => '/library(/', 'read' => ['/library(/']];
        yield 'a class' => $class + ['project' => $source(), 'places' => $there] + $project;
        yield 'a class declared where it is missing' => $class + ['project' => $missing, 'places' => $there] + $project;
        yield 'a class of a PHP, up to "endif"' => $class + ['project' => $source("if (\\PHP_VERSION_ID >= 80100):\n", "\nendif;"), 'places' => $there] + $project;
        yield 'a class declared where it is missing, no autoloader asked' => $class + ['project' => $source("if (!\\class_exists(Text::class, false)) {\n", "\n}"), 'places' => $run] + $project;

        // The project's is read where PHP has the library's by then too.
        $before = ['php' => '/library(/', 'read' => ['/project(/']];
        yield 'a class declared where it is missing, by a file of no class' => $class + ['project' => $missing, 'places' => $run] + $before;
        yield 'a class of an older PHP, up to "endif"' => $class + ['project' => $source("if (\\PHP_VERSION_ID < 80100):\n", "\nendif;"), 'places' => $run] + $before;
        yield 'a class of a script' => $class + ['project' => $source(), 'places' => ['a script' => 'shared/bin/Text.php']] + $before;

        // A define() under a condition is not read, and hides the constant
        // a library may declare or not.
        $define = ['name' => 'APP_RE', 'library' => "<?php\ndefine('APP_RE', %s);\n", 'from' => 'site/vendor/fix/src/reached.php', 'project' => "<?php\nif (!defined('APP_RE')) {\n    define('APP_RE', %s);\n}\n", 'places' => $run, 'php' => '/library(/', 'read' => []];
        yield 'a define() where the constant is missing' => $define;
        yield 'a define() after "||"' => array_replace($define, ['library' => "<?php\nconst APP_RE = %s;\n", 'project' => "<?php\ndefined('APP_RE') || define('APP_RE', %s);\n"]);
        yield 'a define() of a namespace, with no braces' => array_replace($define, ['library' => "<?php\nnamespace Lib;\ndefine('APP_RE', %s);\n", 'project' => "<?php\nnamespace App;\nif (!defined('APP_RE')) define('APP_RE', %s);\n"]);
        yield 'a define() where the constant is missing, before one of a test' => array_replace($define, ['from' => 'site/vendor/fix/tests/bootstrap.php', 'php' => '/project(/']);
    }

    /**
     * What PHP reads of a constant one file of the project declares, and
     * another under a condition, depends on the files that run and on the
     * first of them: neither is read.
     *
     * @param string             $name    the constant, as PHP finds it
     * @param string             $plain   what declares it under no condition
     * @param string             $guarded what declares it under one
     * @param list<list<string>> $runs    the files PHP runs, in two orders that lead to one and to the other; the first
     *                                    is the one of $plain
     */
    #[Test]
    #[DataProvider('provideConstantsDeclaredBothWays')]
    public function test_a_constant_the_project_declares_both_ways_is_not_read(string $name, string $plain, string $guarded, array $runs): void
    {
        $caller = "<?php\n\\preg_match(\\".$name.", 'x');\n\\preg_match('/read(/', 'x');\n";
        $project = $this->makeProject(['app/caller.php' => $caller, $runs[0][0] => $plain, 'app/guarded.php' => $guarded]);
        $this->assertSame(['/plain(/', '/guarded(/'], array_map(static fn (array $files): ?string => self::valueOf($project, $files, $name), $runs));

        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $strategyName => $strategy) {
            $occurrences = (new PatternExtractor($strategy))->extract([$project.'/app']);

            $this->assertSame(['/read(/'], self::patterns($occurrences), $strategyName);
        }

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['.'], []);
        $this->assertSame(['/read(/'], self::readByTheEditor($declarations, $caller), 'the editor');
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
            'runs' => [['app/Text.php'], ['app/Text.php', 'app/guarded.php']],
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
        $this->assertSame('/project(/', self::valueOf($project, ['app/Text.php', 'vendor/fix/Text.php'], 'App\\Text::RE'));

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['app'], []);
        $declarations->scanLibraries($project.'/vendor');
        $read = static fn (): array => self::readByTheEditor($declarations, $caller);
        $this->assertSame(['/project(/'], $read());

        $this->assertTrue($declarations->readDocument('file:///'.ltrim($project, '/').'/vendor/fix/Text.php', sprintf($declares, '/edited(/')));
        $this->assertSame(['/project(/'], $read(), 'the file of the library is open');
    }

    /**
     * A package linked from the project into vendor/ is read twice, once by
     * each path. The open document is the project's, so its edit is seen,
     * whatever stands around the declaration.
     */
    #[Test]
    #[DataProvider('provideLinkedDeclarations')]
    public function test_the_editor_reads_the_edit_of_a_package_linked_into_vendor(string $opens, string $closes): void
    {
        $mark = '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ';
        $source = "<?php\nnamespace Acme;\n".$opens.'function grep(%sstring $a) {}'.$closes."\n";
        $caller = "<?php\n\\Acme\\grep('/one(/');\n";
        $project = $this->makeProject([
            'app/caller.php' => $caller,
            'packages/a/composer.json' => '{"autoload": {"files": ["functions.php"]}}',
            'packages/a/functions.php' => sprintf($source, ''),
            'vendor/composer/installed.json' => '{}',
            'vendor/acme/.keep' => '',
        ]);
        $this->assertTrue(symlink($project.'/packages/a', $project.'/vendor/acme/a'));
        $this->assertSame([], self::parametersMarked($project, ['vendor/acme/a/functions.php'], 'Acme\\grep'));

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($project, ['.'], ['vendor']);
        $declarations->scanLibraries($project.'/vendor');
        $this->assertSame([], self::readByTheEditor($declarations, $caller));

        $this->assertTrue($declarations->readDocument('file:///'.ltrim($project, '/').'/packages/a/functions.php', sprintf($source, $mark)));
        $this->assertSame(['/one(/'], self::readByTheEditor($declarations, $caller), 'the attribute is typed');

        $this->assertNotFalse(file_put_contents($project.'/packages/a/functions.php', sprintf($source, $mark)));
        $this->assertSame([0], self::parametersMarked($project, ['vendor/acme/a/functions.php'], 'Acme\\grep'));
        $declarations->readFile($project.'/packages/a/functions.php');
        $this->assertSame(['/one(/'], self::readByTheEditor($declarations, $caller), 'the document is saved');
        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $this->assertSame(['/one(/'], self::patterns((new PatternExtractor($strategy))->extract([$project.'/app'], ['vendor'], vendorPaths: [$project.'/vendor'])), $name);
        }
    }

    /**
     * @return iterable<string, array{opens: string, closes: string}>
     */
    public static function provideLinkedDeclarations(): iterable
    {
        yield 'under no condition' => ['opens' => '', 'closes' => ''];
        yield 'where the function is missing' => ['opens' => "if (!\\function_exists('Acme\\grep')) {\n", 'closes' => "\n}"];
    }

    /**
     * The editor reads the declarations as the lint does, and again as the
     * files and the open documents change.
     *
     * @param string $declaration what declares the function or the method in both files, "%s" standing before each of its two
     *                            parameters
     * @param string $called      the function, or the class and its method, as PHP finds it
     * @param string $file        the file of the project
     * @param string $hidden      the one of the library, its second parameter marked
     */
    #[Test]
    #[DataProvider('provideDeclarationsOfTheProject')]
    public function test_the_editor_lets_the_first_declaration_hide_a_later_one(string $declaration, string $called, string $file, string $hidden): void
    {
        $first = sprintf($declaration, '', '');
        $marked = sprintf($declaration, '', '#[\\PHPRegex\\Parser\\Attribute\\RegexPattern] ');
        $site = $this->makeProjectCalling($called, [$file => $first, $hidden => $marked]);
        $caller = (string) file_get_contents($site.'/site/app/caller.php');
        $this->assertSame([], self::parametersMarked($site, [$file, $hidden], $called));
        $this->assertSame([], (new PatternExtractor(new TokenBasedExtractionStrategy()))->extract([$site.'/site/app'], vendorPaths: [$site.'/site/vendor']));

        $uri = 'file:///'.ltrim($site, '/').'/';
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($site.'/site', ['.'], ['vendor']);
        $declarations->scanLibraries($site.'/site/vendor');

        $this->assertSame([], self::readByTheEditor($declarations, $caller), 'the file of the project declares it');

        $this->assertTrue($declarations->readFile($site.'/'.$file, "<?php\n"));
        $this->assertSame(['/two(/'], self::readByTheEditor($declarations, $caller), 'the file no longer does');

        $this->assertTrue($declarations->readDocument($uri.$file, $first));
        $this->assertSame([], self::readByTheEditor($declarations, $caller), 'the open document does');

        $declarations->readDocument($uri.$hidden, $marked);
        $this->assertSame([], self::readByTheEditor($declarations, $caller), 'the file of the library is open too');

        $this->assertTrue($declarations->closeDocument($uri.$file));
        $this->assertSame(['/two(/'], self::readByTheEditor($declarations, $caller), 'the document is closed');

        $this->assertTrue($declarations->readFile($site.'/'.$file, $first));
        $this->assertSame([], self::readByTheEditor($declarations, $caller), 'the file declares it again');

        $this->assertTrue($declarations->forgetFile($site.'/'.$file));
        $this->assertSame(['/two(/'], self::readByTheEditor($declarations, $caller), 'the file is deleted');

        // A document opened before the libraries are read, as when Composer
        // installs them later.
        $this->assertTrue(unlink($site.'/'.$file));
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($site.'/site', ['.'], ['vendor']);
        $declarations->readDocument($uri.\dirname($file).'/new/'.basename($file), $first);
        $declarations->scanLibraries($site.'/site/vendor');
        $this->assertSame([], self::readByTheEditor($declarations, $caller), 'the document was open before');
    }

    /**
     * The rows whose two files stand in the project and in its libraries.
     *
     * @return iterable<string, array{declaration: string, called: string, file: string, hidden: string}>
     */
    public static function provideDeclarationsOfTheProject(): iterable
    {
        foreach (self::provideDeclarations() as $name => $row) {
            if (isset($row['places']['the project, before a library'])) {
                [$file, $hidden] = $row['places']['the project, before a library'];
                yield $name => ['declaration' => $row['declaration'], 'called' => $row['called'], 'file' => $file, 'hidden' => $hidden];
            }
        }
    }

    /**
     * A site that calls the function or the method with a pattern as each
     * of its two arguments, and links shared/, which autoloads its src/.
     *
     * @param array<string, string> $files
     */
    private function makeProjectCalling(string $called, array $files): string
    {
        $function = str_contains($called, '::') ? substr($called, (int) strrpos($called, '\\') + 1) : '\\'.$called;
        $project = $this->makeProject($files + [
            'site/app/caller.php' => "<?php\nnamespace App;\n".$function."('/one(/', '/two(/');\n",
            'site/helpers/.keep' => '',
            'site/vendor/.keep' => '',
            'shared/composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/reached.php", "src/other.php"]}}',
        ]);
        $this->assertTrue(symlink($project.'/shared', $project.'/site/helpers/shared'));

        return $project;
    }

    /**
     * What the lint of site/app reads, for each reader of the source.
     *
     * @return array<string, list<string>>
     */
    private static function readByTheLint(string $project): array
    {
        $read = [];
        foreach (['tokens' => new TokenBasedExtractionStrategy(), 'php-parser' => new PhpParserExtractionStrategy()] as $name => $strategy) {
            $read[$name] = self::patterns((new PatternExtractor($strategy))->extract([$project.'/site/app'], ['vendor'], declarationPaths: [$project.'/site/app', $project.'/site/helpers'], vendorPaths: [$project.'/site/vendor']));
        }

        return $read;
    }

    /**
     * @param array<PatternOccurrence> $occurrences
     *
     * @return list<string>
     */
    private static function patterns(array $occurrences): array
    {
        return array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences));
    }

    /**
     * @return list<string>
     */
    private static function readByTheEditor(PatternDeclarations $declarations, string $caller): array
    {
        return array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, (new RegexFinder())->find($caller, declarations: $declarations));
    }

    /**
     * The parameters of the function, or of the method, that carry an
     * attribute, by the declaration PHP has; null when it has none.
     *
     * @param list<string> $files   those that declare it
     * @param list<string> $options of the PHP that says it
     *
     * @return list<int>|null
     */
    private static function parametersMarked(string $project, array $files, string $called, array $options = []): ?array
    {
        /** @var list<int>|null $marked */
        $marked = self::afterTheAutoloader($project, $files, $called, '$called = explode("::", $argv[1]);'
            .' $missing = isset($called[1]) ? !method_exists(...$called) : !function_exists($called[0]);'
            .' $function = $missing ? null : (isset($called[1]) ? new ReflectionMethod(...$called) : new ReflectionFunction($called[0]));'
            .' echo json_encode($missing ? null : array_keys(array_filter($function->getParameters(), static fn ($parameter) => [] !== $parameter->getAttributes())));', $options);

        return $marked;
    }

    /**
     * The value PHP has of a constant, a string.
     *
     * @param list<string> $files those that declare it
     */
    private static function valueOf(string $project, array $files, string $name): ?string
    {
        $value = self::afterTheAutoloader($project, $files, $name, 'echo json_encode(constant($argv[1]), JSON_UNESCAPED_SLASHES);');

        return \is_string($value) ? $value : null;
    }

    /**
     * What PHP answers about a name once it has run what vendor/autoload.php
     * runs. The class loader is Composer's own, set as Composer sets it for
     * the namespace App: the directories of the project, then those of the
     * libraries, each holding Text.php. Any other file is one that "files"
     * names, the libraries' run before the project's. A script, a stub and
     * a test of a library are not run.
     *
     * @param list<string> $files   those that declare the name, each in the project, below shared/ or in vendor/
     * @param string       $name    a function or a constant, or a class with "::" and its method or its constant
     * @param list<string> $options of the PHP that answers
     */
    private static function afterTheAutoloader(string $project, array $files, string $name, string $code, array $options = []): mixed
    {
        $directories = [[], []];
        $run = [[], []];
        foreach ($files as $file) {
            $ofLibrary = str_contains($file, 'vendor/') ? 1 : 0;
            if (str_ends_with($file, '/Text.php')) {
                if (!str_contains($file, '/bin/')) {
                    $directories[$ofLibrary][] = $project.'/'.\dirname($file);
                }
            } elseif (1 !== preg_match('~/(?:bin|stubs|tests)/~', $file)) {
                $run[$ofLibrary][] = $project.'/'.$file;
            }
        }

        $loader = (string) (new \ReflectionClass(ClassLoader::class))->getFileName();
        $autoloader = 'require $argv[2]; $loader = new Composer\Autoload\ClassLoader(); $loader->setPsr4("App\\\\", explode(PATH_SEPARATOR, $argv[3])); $loader->register();'
            .' foreach (array_slice($argv, 4) as $file) { require_once $file; } ';
        $process = proc_open([\PHP_BINARY, '-n', '-d', 'error_reporting=0', ...$options, '-r', $autoloader.$code, '--', $name, $loader, implode(\PATH_SEPARATOR, [...$directories[0], ...$directories[1], $project]), ...$run[1], ...$run[0]], ProcessPipes::descriptors(), $pipes);
        self::assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);
        self::assertSame(0, proc_close($process), $output.$errors);

        return json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
    }
}
