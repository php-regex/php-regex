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
use PHPRegex\LanguageServer\Document\RegexFinder;
use PHPRegex\LanguageServer\Document\RegexOccurrence;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Parser\Text\Path;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An unqualified call in a namespace reaches that namespace's function
 * first, marked or not, and the global one only when there is none: a
 * namespace's own grep() shadows a global pattern function grep(), as
 * `regex lint` reads it.
 */
final class RegexFinderShadowedFunctionTest extends TestCase
{
    private const CALLS = "<?php\nnamespace App;\ngrep('/unqualified/');\n\\grep('/global/');\n";

    private const SHADOW = "<?php\nnamespace App;\nfunction grep(string \$subject) {}\n";

    #[Test]
    public function test_a_configured_global_function_is_read_until_a_namespace_shadows_it(): void
    {
        $finder = new RegexFinder(PatternFunctionRegistry::create([], ['grep']));
        $declarations = new PatternDeclarations();

        $this->assertSame(['/unqualified/', '/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

        $declarations->readDocument('untitled:Shadow', self::SHADOW);
        $this->assertSame(['/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

        $declarations->closeDocument('untitled:Shadow');
        $this->assertSame(['/unqualified/', '/global/'], self::patterns($finder->find(self::CALLS, $declarations)));
    }

    #[Test]
    public function test_a_declared_global_function_is_shadowed_the_same_way(): void
    {
        $finder = new RegexFinder();
        $declarations = new PatternDeclarations();
        $declarations->readDocument('untitled:Global', "<?php\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\nfunction grep(#[RegexPattern] string \$regex) {}\n");

        $this->assertSame(['/unqualified/', '/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

        $declarations->readDocument('untitled:Shadow', self::SHADOW);
        $this->assertSame(['/global/'], self::patterns($finder->find(self::CALLS, $declarations)));
    }

    /**
     * The workspace files and the libraries shadow as the open documents
     * do; a file read again or forgotten is followed.
     */
    #[Test]
    public function test_a_file_on_the_disk_shadows_too(): void
    {
        $root = Path::fromHost(sys_get_temp_dir()).'/regex-parser-lsp-shadow-'.bin2hex(random_bytes(6));
        mkdir($root.'/src', 0o700, true);
        mkdir($root.'/vendor/acme', 0o700, true);

        try {
            file_put_contents($root.'/vendor/acme/Shadow.php', self::SHADOW);
            $finder = new RegexFinder(PatternFunctionRegistry::create([], ['grep']));
            $declarations = new PatternDeclarations();
            $declarations->scanWorkspace($root, ['src'], ['vendor']);
            $declarations->scanLibraries($root.'/vendor');

            $this->assertSame(['/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

            $this->assertTrue($declarations->forgetFile($root.'/vendor/acme/Shadow.php'));
            $this->assertSame(['/unqualified/', '/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

            file_put_contents($root.'/src/Shadow.php', self::SHADOW);
            $this->assertTrue($declarations->readFile($root.'/src/Shadow.php'));
            $this->assertSame(['/global/'], self::patterns($finder->find(self::CALLS, $declarations)));
        } finally {
            foreach (['/vendor/acme/Shadow.php', '/src/Shadow.php'] as $file) {
                if (is_file($root.$file)) {
                    unlink($root.$file);
                }
            }
            foreach (['/vendor/acme', '/vendor', '/src', ''] as $directory) {
                rmdir($root.$directory);
            }
        }
    }

    /**
     * The text an editor saves is read as given, not from the disk: it
     * shadows, then stops shadowing once the function is gone from it.
     */
    #[Test]
    public function test_a_saved_text_shadows_until_its_function_is_removed(): void
    {
        $root = Path::fromHost(sys_get_temp_dir()).'/regex-parser-lsp-saved-'.bin2hex(random_bytes(6));
        mkdir($root.'/src', 0o700, true);
        $file = $root.'/src/Shadow.php';
        $empty = "<?php\nnamespace App;\n";

        try {
            file_put_contents($file, $empty);
            $finder = new RegexFinder(PatternFunctionRegistry::create([], ['grep']));
            $declarations = new PatternDeclarations();
            $declarations->scanWorkspace($root, ['src'], []);

            $this->assertSame(['/unqualified/', '/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

            // The disk still holds no function: only the saved text does.
            $declarations->readFile($file, self::SHADOW);
            $this->assertSame(['/global/'], self::patterns($finder->find(self::CALLS, $declarations)));

            $declarations->readFile($file, $empty);
            $this->assertSame(['/unqualified/', '/global/'], self::patterns($finder->find(self::CALLS, $declarations)));
        } finally {
            unlink($file);
            rmdir($root.'/src');
            rmdir($root);
        }
    }

    /**
     * A function of the project named as a native one shadows it the same
     * way, from an open document or a workspace file; one of a library,
     * Safe\preg_match(), stays a drop-in, read as preg_match(). PHP runs
     * the files: the call of namespace App reaches the function of the
     * project, the qualified one the function of the library.
     */
    #[Test]
    public function test_a_function_of_the_project_named_as_a_native_one_shadows_it(): void
    {
        $calls = "<?php\nnamespace App;\npreg_match('/shadowed/', 'x');\n\\preg_match('/native/', 'x');\n\\Safe\\preg_match('/drop-in/', 'x');\n";
        $own = "<?php\nnamespace App;\nfunction preg_match(\$pattern, \$subject) { echo \"own:\$pattern\\n\"; return 0; }\n";
        $safe = "<?php\nnamespace Safe;\nfunction preg_match(\$pattern, \$subject) { echo \"safe:\$pattern\\n\"; return 0; }\n";
        $root = Path::fromHost(sys_get_temp_dir()).'/regex-parser-lsp-native-'.bin2hex(random_bytes(6));
        mkdir($root.'/src', 0o700, true);
        mkdir($root.'/vendor/safe', 0o700, true);

        try {
            file_put_contents($root.'/vendor/safe/functions.php', $safe);
            $finder = new RegexFinder();
            $declarations = new PatternDeclarations();
            $declarations->scanWorkspace($root, ['src'], ['vendor']);
            $declarations->scanLibraries($root.'/vendor');

            $this->assertSame(['/shadowed/', '/native/', '/drop-in/'], self::patterns($finder->find($calls, $declarations)));

            $declarations->readDocument('untitled:Own', $own);
            $this->assertSame(['/native/', '/drop-in/'], self::patterns($finder->find($calls, $declarations)));

            $declarations->closeDocument('untitled:Own');
            $this->assertSame(['/shadowed/', '/native/', '/drop-in/'], self::patterns($finder->find($calls, $declarations)));

            file_put_contents($root.'/src/functions.php', $own);
            file_put_contents($root.'/calls.php', $calls);
            $this->assertSame("own:/shadowed/\nsafe:/drop-in/\n", self::runPhp($root, ['vendor/safe/functions.php', 'src/functions.php', 'calls.php']));
            $this->assertTrue($declarations->readFile($root.'/src/functions.php'));
            $this->assertSame(['/native/', '/drop-in/'], self::patterns($finder->find($calls, $declarations)));

            $declarations->forgetFile($root.'/src/functions.php');
            $this->assertSame(['/shadowed/', '/native/', '/drop-in/'], self::patterns($finder->find($calls, $declarations)));
        } finally {
            foreach (['/vendor/safe/functions.php', '/src/functions.php', '/calls.php'] as $file) {
                if (is_file($root.$file)) {
                    unlink($root.$file);
                }
            }
            foreach (['/vendor/safe', '/vendor', '/src', ''] as $directory) {
                rmdir($root.$directory);
            }
        }
    }

    /**
     * What PHP prints running the files one after the other.
     *
     * @param list<string> $files relative to the root
     */
    private static function runPhp(string $root, array $files): string
    {
        $code = implode('', array_map(static fn (string $file): string => 'require '.var_export($root.'/'.$file, true).';', $files));
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        self::assertSame(0, \proc_close($process), $err);

        return $out;
    }

    /**
     * @param list<RegexOccurrence> $occurrences
     *
     * @return list<string>
     */
    private static function patterns(array $occurrences): array
    {
        return array_map(static fn (RegexOccurrence $occurrence): string => $occurrence->pattern, $occurrences);
    }
}
