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

namespace PHPRegex\Tests\Unit\Lsp\Document;

use PHPRegex\LanguageServer\Document\PatternDeclarations;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\TestUtils\FileUri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The functions and static methods of the workspace that declare a pattern
 * parameter: read from the PHP files regex.json's "paths" and "exclude"
 * select, and from the open documents, which stand for their file while
 * they are open.
 */
final class PatternDeclarationsTest extends TestCase
{
    private const GREP = "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(string \$subject, #[RegexPattern] string \$regex) {}\n";

    private const PHPSTORM = "<?php\nnamespace App;\nfunction look(#[\\JetBrains\\PhpStorm\\Language('RegExp')] string \$regex) {}\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = Path::fromHost(sys_get_temp_dir()).'/regex-parser-lsp-declarations-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        self::remove($this->root);
    }

    #[Test]
    public function test_the_workspace_files_are_read_for_declarations(): void
    {
        $this->write('src/Grep.php', self::GREP);
        $this->write('src/Deep/Look.php', self::PHPSTORM);

        $declarations = new PatternDeclarations();

        $this->assertTrue($declarations->scanWorkspace($this->root, ['.'], ['vendor']));
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
        $this->assertSame(1, $declarations->functionArgument('\APP\GREP'), 'PHP names are case-insensitive.');
        $this->assertSame(0, $declarations->functionArgument('App\look'));
        $this->assertNull($declarations->functionArgument('App\other'));
    }

    #[Test]
    public function test_the_excluded_directories_templates_and_other_paths_are_not_read(): void
    {
        $this->write('vendor/lib/Grep.php', self::GREP);
        $this->write('src/test/resources/Grep.php', self::GREP);
        $this->write('src/view.blade.php', self::GREP);
        $this->write('src/grep.txt', self::GREP);
        $this->write('lib/Grep.php', self::GREP);

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src', $this->root.'/missing'], ['vendor', '/src/test/resources/']);

        $this->assertNull($declarations->functionArgument('App\grep'));
        $this->assertTrue($declarations->isEmpty());
    }

    #[Test]
    public function test_a_path_may_name_a_file(): void
    {
        $this->write('lib/Grep.php', self::GREP);

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['lib/Grep.php'], []);

        $this->assertSame(1, $declarations->functionArgument('App\grep'));
    }

    /**
     * A file of the workspace too large to tokenize in the memory left is
     * passed over silently, and the scan goes on with the others.
     */
    #[Test]
    public function test_a_file_too_large_for_the_memory_left_is_passed_over(): void
    {
        $this->write('src/Grep.php', self::GREP);
        $this->write('src/Huge.php', str_replace('grep', 'huge', self::GREP).str_repeat("// padding\n", 100_000));
        $declarations = new PatternDeclarations();
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));

        try {
            $complete = $declarations->scanWorkspace($this->root, ['src'], []);
        } finally {
            ini_set('memory_limit', \is_string($limit) ? $limit : '-1');
        }

        $this->assertTrue($complete);
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
        $this->assertNull($declarations->functionArgument('App\huge'));
    }

    /**
     * The scan stops at the file limit, and says so.
     */
    #[Test]
    public function test_the_scan_stops_at_the_file_limit(): void
    {
        $this->write('src/A.php', '<?php');
        $this->write('src/B.php', '<?php');

        $this->assertFalse((new PatternDeclarations(1))->scanWorkspace($this->root, ['src'], []));
        $this->assertTrue((new PatternDeclarations(2))->scanWorkspace($this->root, ['src'], []));
    }

    #[Test]
    public function test_a_file_of_the_workspace_is_read_again_or_forgotten(): void
    {
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], ['vendor']);

        $path = $this->write('src/Grep.php', self::GREP);
        $this->assertTrue($declarations->readFile($path));
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
        $this->assertFalse($declarations->readFile($path), 'Nothing changed.');

        $this->assertTrue($declarations->readFile($path, "<?php\nnamespace App;\nfunction grep(\$regex) {}\n"), 'The text given is read, not the file.');
        $this->assertNull($declarations->functionArgument('App\grep'));

        $this->assertTrue($declarations->readFile($path));
        $this->assertTrue($declarations->forgetFile($path));
        $this->assertNull($declarations->functionArgument('App\grep'));
        $this->assertFalse($declarations->forgetFile($path));
    }

    #[Test]
    public function test_a_file_outside_the_workspace_is_not_read(): void
    {
        $declarations = new PatternDeclarations();
        $this->assertFalse($declarations->readFile($this->write('src/Grep.php', self::GREP)), 'No workspace was read.');
        unlink($this->root.'/src/Grep.php');

        $declarations->scanWorkspace($this->root, ['src'], ['vendor']);

        $this->assertFalse($declarations->readFile($this->write('vendor/Grep.php', self::GREP)));
        $this->assertFalse($declarations->readFile($this->write('lib/Grep.php', self::GREP)));
        $this->assertFalse($declarations->readFile($this->write('src/grep.blade.php', self::GREP)));
        $this->assertNull($declarations->functionArgument('App\grep'));
    }

    /**
     * An open document stands for its file: its text, saved or not, holds
     * the declarations, until it is closed.
     */
    #[Test]
    public function test_an_open_document_stands_for_its_file(): void
    {
        $path = $this->write('src/Grep.php', self::GREP);
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $uri = FileUri::of($path);

        $this->assertTrue($declarations->readDocument($uri, "<?php\nnamespace App;\nfunction grep(\$regex) {}\n"));
        $this->assertNull($declarations->functionArgument('App\grep'));

        $this->assertTrue($declarations->closeDocument($uri));
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
        $this->assertFalse($declarations->closeDocument($uri));
    }

    #[Test]
    public function test_an_open_document_outside_the_workspace_counts(): void
    {
        $declarations = new PatternDeclarations();

        $this->assertTrue($declarations->readDocument('untitled:Untitled-1', self::GREP));
        $this->assertFalse($declarations->readDocument('untitled:Untitled-1', self::GREP), 'Nothing changed.');
        $this->assertFalse($declarations->readDocument('untitled:Untitled-2', "<?php\nfunction plain(\$text) {}\n"));
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
    }

    /**
     * A group import never spells the attribute's namespace in one piece:
     * an open document, or the text an editor saves, is read all the same,
     * as the workspace scan reads the file on the disk.
     */
    #[Test]
    public function test_a_group_import_of_the_attribute_is_read(): void
    {
        $grouped = "<?php\nnamespace App;\nuse PHPRegex\\{Parser\\Attribute\\RegexPattern};\nfunction grep(string \$subject, #[RegexPattern] string \$regex) {}\n";
        $nested = "<?php\nnamespace App;\nuse PHPRegex\\Parser\\{Attribute\\RegexPattern};\nfunction find(#[RegexPattern] string \$regex) {}\n";

        $declarations = new PatternDeclarations();
        $this->assertTrue($declarations->readDocument('untitled:Untitled-1', $grouped));
        $this->assertTrue($declarations->readDocument('untitled:Untitled-2', $nested));
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
        $this->assertSame(0, $declarations->functionArgument('App\find'));

        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $this->assertTrue($declarations->readFile($this->write('src/Grep.php', self::GREP), $grouped));
        $this->assertSame(1, $declarations->functionArgument('App\grep'));
    }

    #[Test]
    public function test_a_static_method_is_declared_with_its_class(): void
    {
        $declarations = new PatternDeclarations();
        $declarations->readDocument('file:///workspace/Str.php', "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nclass Str { public static function matches(string \$s, #[RegexPattern] string \$regex) {} }\n");

        $this->assertSame(1, $declarations->methodArgument('App\Str', 'matches'));
        $this->assertSame(1, $declarations->methodArgument('\app\str', 'MATCHES'));
        $this->assertNull($declarations->methodArgument('App\Other', 'matches'));
        $this->assertNull($declarations->functionArgument('App\Str::matches'));
    }

    #[Test]
    public function test_a_new_workspace_scan_forgets_the_declarations_of_the_last(): void
    {
        $path = $this->write('src/Grep.php', self::GREP);
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $this->assertSame(1, $declarations->functionArgument('App\grep'));

        unlink($path);
        $declarations->scanWorkspace($this->root, ['src'], []);

        $this->assertNull($declarations->functionArgument('App\grep'));
        $this->assertSame([], $declarations->specs());
    }

    /**
     * The namespaced functions named as a global pattern function, in
     * lowercase, sorted, each once: from the files and from the open
     * documents.
     */
    #[Test]
    public function test_the_shadowing_functions_are_lowercase_sorted_and_listed_once(): void
    {
        $this->write('src/One.php', "<?php\nnamespace Alpha;\nfunction GREP() {}\n");
        $this->write('src/Two.php', "<?php\nnamespace Alpha;\nfunction grep() {}\n");
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $declarations->readDocument('untitled:Untitled-1', "<?php\nnamespace Gamma;\nfunction Grep() {}\n");
        $declarations->readDocument('untitled:Untitled-2', "<?php\nnamespace Beta;\nfunction grep() {}\n");

        $this->assertSame(['alpha\grep', 'beta\grep', 'gamma\grep'], $declarations->plainFunctions(['Grep']));
    }

    /**
     * An open document stands for its file among the shadowing functions
     * too: the file's function, gone from the text, is no longer one.
     */
    #[Test]
    public function test_an_open_document_stands_for_its_file_among_the_shadowing_functions(): void
    {
        $path = $this->write('src/Grep.php', "<?php\nnamespace App;\nfunction grep() {}\n");
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $this->assertSame(['app\grep'], $declarations->plainFunctions(['grep']));

        $declarations->readDocument(FileUri::of($path), "<?php\nnamespace App;\nfunction find() {}\n");

        $this->assertSame([], $declarations->plainFunctions(['grep']));
    }

    /**
     * A file read again, from the disk or from the text an editor saved,
     * gives its shadowing functions anew.
     */
    #[Test]
    public function test_a_file_read_again_gives_its_shadowing_functions_anew(): void
    {
        $path = $this->write('src/Grep.php', "<?php\nnamespace App;\nfunction find() {}\n");
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $this->assertSame([], $declarations->plainFunctions(['grep']));

        $this->assertTrue($declarations->readFile($path, "<?php\nnamespace App;\nfunction grep() {}\n"));
        $this->assertSame(['app\\grep'], $declarations->plainFunctions(['grep']));

        unlink($path);
        $this->assertTrue($declarations->readFile($path));
        $this->assertSame([], $declarations->plainFunctions(['grep']));
    }

    /**
     * After a new scan, the shadowing functions are unknown until they are
     * read again: forgetting a file that declares no pattern parameter
     * changes nothing the documents are read with.
     */
    #[Test]
    public function test_forgetting_a_file_before_the_shadowing_functions_are_read_again_changes_nothing(): void
    {
        $path = $this->write('src/Grep.php', "<?php\nnamespace App;\nfunction grep() {}\n");
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $this->assertSame(['app\grep'], $declarations->plainFunctions(['grep']));

        $declarations->scanWorkspace($this->root, ['src'], []);

        $this->assertFalse($declarations->forgetFile($path));
    }

    #[Test]
    public function test_a_file_uri_is_read_as_a_path(): void
    {
        $this->assertSame('/work space/src/A.php', PatternDeclarations::pathOf('file:///work%20space/src/A.php'));
        $this->assertSame('C:/project/A.php', PatternDeclarations::pathOf('file:///C:/project/A.php'));
        // VS Code percent-encodes the colon of the drive, which parse_url()
        // then leaves behind the slash of the root.
        $this->assertSame('c:/project/A.php', PatternDeclarations::pathOf('file:///c%3A/project/A.php'));
        $this->assertSame('C:/work space/A.php', PatternDeclarations::pathOf(FileUri::of('C:/work space/A.php')));
        $this->assertSame('/home/a/x.php', PatternDeclarations::pathOf(FileUri::of('/home/a/x.php')));
        $this->assertNull(PatternDeclarations::pathOf('untitled:Untitled-1'));
    }

    /**
     * The constants of the workspace and of its libraries follow their
     * files: a file that declares none any more gives none, and an edit
     * that moves a constant along its line changes nothing a call reads.
     */
    #[Test]
    public function test_the_constants_follow_the_files_and_the_libraries(): void
    {
        $constants = "<?php\nnamespace App;\nfinal class Patterns\n{\n    public const RE = '/re/';\n}\n";
        $file = $this->write('src/Patterns.php', $constants);
        $library = $this->write('vendor/acme/Patterns.php', str_replace('namespace App', 'namespace Acme', $constants));
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $declarations->scanLibraries($this->root.'/vendor');

        $this->assertSame('/re/', $declarations->constants()->constant('app\\patterns', 'RE')[0]->value ?? null);
        $this->assertTrue($declarations->constants()->has('acme\\patterns'));

        $this->assertFalse($declarations->readFile($file, str_replace("= '/re/'", "=   '/re/'", $constants)), 'The constant moved along its line.');
        $this->assertTrue($declarations->readFile($file, "<?php\n"));
        $this->assertFalse($declarations->constants()->has('app\\patterns'));

        $this->assertTrue($declarations->readFile($library, "<?php\n"));
        $this->assertFalse($declarations->constants()->has('acme\\patterns'));

        $this->assertSame('src/Patterns.php', $declarations->displayPath($file));
        $this->assertSame('/elsewhere/Patterns.php', $declarations->displayPath('/elsewhere/Patterns.php'));
    }

    /**
     * The constants are gathered once, until a file changes what they say;
     * a path beside the root that only starts like it is not under it.
     */
    #[Test]
    public function test_the_constants_are_gathered_once(): void
    {
        $this->write('src/Patterns.php', "<?php\nnamespace App;\nfinal class Patterns\n{\n    public const RE = '/re/';\n}\n");
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);

        $this->assertSame($declarations->constants(), $declarations->constants());
        $this->assertSame($this->root.'-other/A.php', $declarations->displayPath($this->root.'-other/A.php'));
    }

    /**
     * An open document stands for a library's file too: emptied, it takes
     * that file's constants away.
     */
    #[Test]
    public function test_an_open_document_stands_for_a_library_file(): void
    {
        $library = $this->write('vendor/acme/Patterns.php', "<?php\nnamespace Acme;\nfinal class Patterns\n{\n    public const RE = '/re/';\n}\n");
        $declarations = new PatternDeclarations();
        $declarations->scanLibraries($this->root.'/vendor');
        $this->assertTrue($declarations->constants()->has('acme\\patterns'));

        $this->assertTrue($declarations->readDocument(FileUri::of($library), "<?php\n"));
        $this->assertFalse($declarations->constants()->has('acme\\patterns'));
    }

    /**
     * Opened as it is on the disk, a file changes nothing the documents are
     * read with, a library's as a workspace's.
     */
    #[Test]
    public function test_a_document_opened_as_its_file_is_changes_nothing(): void
    {
        $constants = "<?php\nnamespace Acme;\nfinal class Patterns\n{\n    public const RE = '/re/';\n}\n";
        $library = $this->write('vendor/acme/Patterns.php', $constants);
        $file = $this->write('src/Patterns.php', str_replace('Acme', 'App', $constants));
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $declarations->scanLibraries($this->root.'/vendor');

        $this->assertFalse($declarations->readDocument(FileUri::of($library), $constants));
        $this->assertFalse($declarations->readDocument(FileUri::of($file), str_replace('Acme', 'App', $constants)));
        $this->assertTrue($declarations->readDocument(FileUri::of($library), str_replace("'/re/'", "'/other/'", $constants)));
    }

    /**
     * A vendor path the workspace lists is the project's code: a function
     * it declares under the name of a native one is its own, on the disk
     * and in an open document alike. A library's is a drop-in.
     */
    #[Test]
    public function test_an_open_document_of_a_vendor_path_the_workspace_lists_declares_its_own_functions(): void
    {
        $own = "<?php\nnamespace Acme;\nfunction preg_match(\$pattern, \$subject) {}\n";
        $listed = $this->write('vendor/acme/functions.php', $own);
        $library = $this->write('vendor/safe/functions.php', str_replace('Acme', 'Safe', $own));
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src', 'vendor/acme'], []);
        $declarations->scanLibraries($this->root.'/vendor');
        $this->assertSame(['acme\\preg_match'], $declarations->plainFunctions([]));

        $this->assertFalse($declarations->readDocument(FileUri::of($listed), $own), 'The documents are opened as their files are.');
        $this->assertFalse($declarations->readDocument(FileUri::of($library), str_replace('Acme', 'Safe', $own)));
        $this->assertSame(['acme\\preg_match'], $declarations->plainFunctions([]));

        $this->assertTrue($declarations->readDocument(FileUri::of($listed), "<?php\nnamespace Acme;\n"));
        $this->assertSame([], $declarations->plainFunctions([]));
    }

    /**
     * Whose a document is follows the workspace and the libraries read
     * since it was opened.
     */
    #[Test]
    public function test_a_document_opened_before_the_libraries_are_read_declares_drop_ins_once_they_are(): void
    {
        $safe = "<?php\nnamespace Safe;\nfunction preg_match(\$pattern, \$subject) {}\n";
        $library = $this->write('vendor/safe/functions.php', $safe);
        $declarations = new PatternDeclarations();
        $declarations->readDocument(FileUri::of($library), $safe);
        $this->assertSame(['safe\\preg_match'], $declarations->plainFunctions([]));

        $this->assertTrue($declarations->scanLibraries($this->root.'/vendor'));
        $this->assertSame([], $declarations->plainFunctions([]));

        $this->assertTrue($declarations->scanWorkspace($this->root, ['vendor/safe'], []));
        $this->assertSame(['safe\\preg_match'], $declarations->plainFunctions([]));
    }

    /**
     * An open document that declares nothing stands for its file still: the
     * file changed on the disk, by a checkout say, says nothing until the
     * document is closed.
     *
     * @param \Closure(PatternDeclarations): bool $declares
     */
    #[Test]
    #[DataProvider('provideDeclarationsWrittenToTheDisk')]
    public function test_an_open_document_declaring_nothing_stands_for_a_file_written_since(string $path, string $written, \Closure $declares): void
    {
        $file = $this->write($path, "<?php\nnamespace App;\n");
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);
        $declarations->scanLibraries($this->root.'/vendor');
        $this->assertFalse($declarations->readDocument(FileUri::of($file), "<?php\nnamespace App;\n"), 'The document is opened as its file is.');

        $this->write($path, $written);
        $this->assertFalse($declarations->readFile($file));
        $this->assertFalse($declares($declarations));

        $this->assertTrue($declarations->closeDocument(FileUri::of($file)));
        $this->assertTrue($declares($declarations));
    }

    /**
     * @return iterable<string, array{path: string, written: string, declares: \Closure(PatternDeclarations): bool}>
     */
    public static function provideDeclarationsWrittenToTheDisk(): iterable
    {
        $constants = "<?php\nnamespace App;\nfinal class Patterns\n{\n    public const RE = '/re/';\n}\n";
        $class = static fn (PatternDeclarations $declarations): bool => $declarations->constants()->has('app\\patterns');

        yield 'a function named as a native one' => [
            'path' => 'src/functions.php',
            'written' => "<?php\nnamespace App;\nfunction preg_match(\$pattern, \$subject) {}\n",
            'declares' => static fn (PatternDeclarations $declarations): bool => ['app\\preg_match'] === $declarations->plainFunctions([]),
        ];
        yield 'a class constant' => ['path' => 'src/Patterns.php', 'written' => $constants, 'declares' => $class];
        yield 'a class constant of a library' => ['path' => 'vendor/acme/Patterns.php', 'written' => $constants, 'declares' => $class];
        yield 'a function that takes a pattern' => [
            'path' => 'src/Grep.php',
            'written' => self::GREP,
            'declares' => static fn (PatternDeclarations $declarations): bool => 1 === $declarations->functionArgument('App\\grep'),
        ];
        yield 'a function a configured one is shadowed by' => [
            'path' => 'src/Look.php',
            'written' => "<?php\nnamespace App;\nfunction look() {}\n",
            'declares' => static fn (PatternDeclarations $declarations): bool => ['app\\look'] === $declarations->plainFunctions(['look']),
        ];
    }

    /**
     * What a call reads through a constant changes the documents; where it
     * stands on its line does not.
     *
     * @return iterable<string, array{before: string, after: string, changed: bool}>
     */
    public static function provideConstantEdits(): iterable
    {
        $class = static fn (string $body, string $final = 'final '): string => "<?php\nnamespace App;\n".$final."class Patterns\n{\n".$body."\n}\n";

        yield 'a concatenation moved along its line' => ['before' => $class("    public const RE = '/'.'a'.'/';"), 'after' => $class("    public const RE =   '/'.'a'.'/';"), 'changed' => false];
        yield 'a concatenation through another constant moved along its line' => ['before' => $class("    public const PART = 'a';\n    public const RE = '/'.self::PART.'/';"), 'after' => $class("    public const PART = 'a';\n    public const RE =   '/'.self::PART.'/';"), 'changed' => false];
        yield 'an array moved along its line' => ['before' => $class("    public const RES = ['/a/', 'k' => '/b/'];"), 'after' => $class("    public const RES =   ['/a/', 'k' => '/b/'];"), 'changed' => false];
        yield 'a key renamed' => ['before' => $class("    public const RES = ['k' => '/b/'];"), 'after' => $class("    public const RES = ['j' => '/b/'];"), 'changed' => true];
        yield 'a part of a concatenation changed' => ['before' => $class("    public const RE = '/'.'a'.'/';"), 'after' => $class("    public const RE = '/'.'b'.'/';"), 'changed' => true];
        yield 'the class no longer final' => ['before' => $class("    public const RE = '/a/';"), 'after' => $class("    public const RE = '/a/';", ''), 'changed' => true];
    }

    #[Test]
    #[DataProvider('provideConstantEdits')]
    public function test_an_edit_changes_the_documents_when_it_changes_a_constant(string $before, string $after, bool $changed): void
    {
        $file = $this->write('src/Patterns.php', $before);
        $declarations = new PatternDeclarations();
        $declarations->scanWorkspace($this->root, ['src'], []);

        $this->assertSame($changed, $declarations->readFile($file, $after));
    }

    private function write(string $relative, string $content): string
    {
        $path = $this->root.'/'.$relative;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o700, true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ('.' !== $entry && '..' !== $entry) {
                    self::remove($path.'/'.$entry);
                }
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
