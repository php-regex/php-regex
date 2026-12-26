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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\ClassSetStore;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CacheOwnerFunctionOverrides;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The engine's answers kept between processes, in a directory a caller
 * names: what a Unicode scan found, and the general categories, each in a
 * file of its own under a directory named for the library, PHP and PCRE2.
 * A process that finds the file reads it instead of scanning; a file that
 * does not read as the answer to its key is not taken. A new process is
 * played by emptying the process caches.
 */
final class ClassSetStoreTest extends TestCase
{
    use InstalledLocales;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'php-regex-class-sets-'.bin2hex(random_bytes(6));
        StaticCaches::clear();
    }

    protected function tearDown(): void
    {
        ClassSetProvider::persistIn(null);
        StaticCaches::clear();
        self::remove($this->root);
    }

    #[Test]
    public function test_a_scan_is_kept_and_read_back_by_the_next_process(): void
    {
        ClassSetProvider::persistIn($this->root);
        $scanned = ClassSetProvider::query('\p{Han}', true, '');
        $this->assertInstanceOf(CharSet::class, $scanned);

        $files = self::files($this->root);
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('class-sets-', basename(\dirname($files[0])));

        // The next process takes what the file holds: a planted answer shows it.
        $planted = new ClassSetStore($this->root);
        $planted->save('u|:\p{Han}', ['set' => CharSet::range(0x41, 0x42)]);
        StaticCaches::clear();

        $this->assertSame([[0x41, 0x42]], ClassSetProvider::query('\p{Han}', true, '')?->ranges);
    }

    #[Test]
    public function test_only_the_engine_answers_are_kept(): void
    {
        ClassSetProvider::persistIn($this->root);
        $this->assertInstanceOf(CharSet::class, ClassSetProvider::query('[\p{Greek}\d-]', true, ''));
        $this->assertInstanceOf(CharSet::class, ClassSetProvider::query('\x{3A3}', true, 'i'));
        $this->assertInstanceOf(CharSet::class, ClassSetProvider::query('[a-z]', false, ''));

        $store = new ClassSetStore($this->root);
        $this->assertNotNull($store->load('u|:\p{Greek}'));
        $this->assertNotNull($store->load('u|:\d'));
        // The other cases of a character are asked over the characters that
        // may have one, which one scan finds: that scan is what is kept.
        $this->assertNotNull($store->load('u|:[^\p{Lo}\p{Cn}\p{Co}]'));
        $this->assertNull($store->load('u|i:\x{3A3}'), 'The other cases of one letter were kept.');
        $this->assertNull($store->load('u|:[\p{Greek}\d-]'), 'A composed set was kept.');
        $this->assertNull($store->load('|:[a-z]'), 'A byte scan was kept.');
        $this->assertCount(3, self::files($this->root));
    }

    /**
     * What the tables of a locale decide is asked again by each process: the
     * directory is named for PHP and PCRE2, and the tables of one name differ
     * from one system to another, and from one release of its C library to
     * the next.
     */
    #[Test]
    public function test_a_scan_the_tables_of_a_locale_decide_is_not_kept(): void
    {
        $locale = 'fr_FR.ISO8859-1';
        $this->requiresLocale($locale, '[[:ascii:]]');
        $previous = setlocale(\LC_CTYPE, '0');

        try {
            setlocale(\LC_CTYPE, $locale);
            $this->assertSame(1, preg_match('/^[[:ascii:]]$/u', 'é'));
            $this->assertSame(1, preg_match('/(*UTF)^\w$/', 'é'));
        } finally {
            setlocale(\LC_CTYPE, false === $previous ? 'C' : $previous);
        }

        ClassSetProvider::persistIn($this->root);
        $this->assertTrue(ClassSetProvider::query('[[:ascii:]]', true, '', locale: $locale)?->contains(0xE9));
        $this->assertTrue(ClassSetProvider::query('\w', true, '', '(*UTF)', false, $locale)?->contains(0xE9));
        $this->assertSame([], self::files($this->root));

        $this->assertFalse(ClassSetProvider::query('[[:ascii:]]', true, '', locale: 'C')?->contains(0xE9));
        $this->assertCount(1, self::files($this->root));
    }

    /**
     * The next process reads from the directory which characters may have
     * another case: no letter it reads caseless, seen before or not, has it
     * write every character there is.
     */
    #[Test]
    public function test_the_next_process_reads_the_cases_of_other_letters_without_the_whole_alphabet(): void
    {
        ClassSetProvider::persistIn($this->root);
        $this->assertSame(1, preg_match('/^(?i:[éà]){4}$/u', 'ÀÉàé'));
        $this->assertSame([[0xC0, 0xC0], [0xC9, 0xC9], [0xE0, 0xE0], [0xE9, 0xE9]], ClassSetProvider::query('[éà]', true, 'i')?->ranges);
        $this->assertTrue(self::wroteEveryCharacter());
        StaticCaches::clear();

        $this->assertSame(1, preg_match('/^(?i:[ñõ]){4}$/u', 'ÑñÕõ'));
        $this->assertSame([[0xD1, 0xD1], [0xD5, 0xD5], [0xF1, 0xF1], [0xF5, 0xF5]], ClassSetProvider::query('[ñõ]', true, 'i')?->ranges);
        $this->assertSame(1, preg_match('/^(?i:\x{3C3}){3}$/u', 'σΣς'));
        $this->assertSame([[0x3A3, 0x3A3], [0x3C2, 0x3C3]], ClassSetProvider::query('\x{3C3}', true, 'i')?->ranges);
        $this->assertFalse(self::wroteEveryCharacter());
    }

    #[Test]
    public function test_the_general_categories_are_kept_as_one_answer(): void
    {
        ClassSetProvider::persistIn($this->root);
        $letters = ClassSetProvider::query('\p{L}', true, '');
        $this->assertInstanceOf(CharSet::class, $letters);

        $kept = (new ClassSetStore($this->root))->load('general categories');
        $this->assertIsArray($kept);
        $this->assertCount(30, $kept);
        $this->assertEquals($letters, $kept['Lu']->union($kept['Ll'])->union($kept['Lt'])->union($kept['Lm'])->union($kept['Lo']));
        $this->assertCount(1, self::files($this->root));

        StaticCaches::clear();
        $this->assertEquals($letters, ClassSetProvider::query('\p{L}', true, ''));
    }

    #[Test]
    public function test_a_file_that_does_not_read_as_the_answer_is_not_taken(): void
    {
        ClassSetProvider::persistIn($this->root);
        $expected = ClassSetProvider::query('\p{Han}', true, '');
        $this->assertInstanceOf(CharSet::class, $expected);
        [$file] = self::files($this->root);
        $store = new ClassSetStore($this->root);

        $contents = [
            'empty' => '',
            'another format' => "class-set 0\nu|:\\p{Han}\nset 65-66\n",
            'another key' => "class-set 1\nu|:\\p{Hiragana}\nset 65-66\n",
            'ranges out of order' => "class-set 1\nu|:\\p{Han}\nset 70-80,65-66\n",
            'adjacent ranges' => "class-set 1\nu|:\\p{Han}\nset 65-66,67-68\n",
            'a range backwards' => "class-set 1\nu|:\\p{Han}\nset 66-65\n",
            'a surrogate' => "class-set 1\nu|:\\p{Han}\nset 55296-55296\n",
            'past the last code point' => "class-set 1\nu|:\\p{Han}\nset 65-1114112\n",
            'not a number' => "class-set 1\nu|:\\p{Han}\nset 65-x\n",
            'no set' => "class-set 1\nu|:\\p{Han}\n",
            'a name twice' => "class-set 1\nu|:\\p{Han}\nset 65-66\nset 70-71\n",
            // A file cut short where a range ends still reads as ranges: the
            // newline every line is written with says it is whole.
            'cut short after a range' => "class-set 1\nu|:\\p{Han}\nset 65-66,70-71",
        ];
        foreach ($contents as $case => $content) {
            file_put_contents($file, $content);
            $this->assertNull($store->load('u|:\p{Han}'), $case);
            StaticCaches::clear();
            $this->assertEquals($expected, ClassSetProvider::query('\p{Han}', true, ''), $case);
        }

        // The scan wrote its answer again.
        $this->assertEquals(['set' => $expected], $store->load('u|:\p{Han}'));
    }

    #[Test]
    public function test_each_engine_keeps_its_answers_apart(): void
    {
        $this->assertStringContainsString(RegexParser::CACHE_VERSION, ClassSetStore::engine());
        $this->assertStringContainsString(\PHP_VERSION, ClassSetStore::engine());
        $this->assertStringContainsString(\PCRE_VERSION, ClassSetStore::engine());

        $running = new ClassSetStore($this->root);
        $other = new ClassSetStore($this->root, 'another library, PHP or PCRE2');
        $running->save('u|:\p{Han}', ['set' => CharSet::single(0x41)]);

        $this->assertNotSame($running->directory(), $other->directory());
        $this->assertNull($other->load('u|:\p{Han}'));
        $this->assertEquals(['set' => CharSet::single(0x41)], $running->load('u|:\p{Han}'));
    }

    #[Test]
    public function test_nothing_is_kept_without_a_directory(): void
    {
        ClassSetProvider::persistIn($this->root);
        ClassSetProvider::persistIn(null);
        $this->assertInstanceOf(CharSet::class, ClassSetProvider::query('\p{Han}', true, ''));

        $this->assertDirectoryDoesNotExist($this->root);

        ClassSetProvider::persistIn('');
        StaticCaches::clear();
        $this->assertInstanceOf(CharSet::class, ClassSetProvider::query('\p{Greek}', true, ''));
        $this->assertDirectoryDoesNotExist($this->root);
    }

    /**
     * Written as the owner alone reads it: a directory others may write
     * into is neither read nor written, as the tree cache does.
     */
    #[Test]
    // POSIX modes: on Windows the store trusts its directory.
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_a_directory_others_may_write_is_left_alone(): void
    {
        $store = new ClassSetStore($this->root);
        $store->save('u|:\p{Han}', ['set' => CharSet::single(0x41)]);
        [$file] = self::files($this->root);
        $this->assertSame(0o600, fileperms($file) & 0o777);
        $this->assertSame(0o700, fileperms($store->directory()) & 0o777);

        chmod($store->directory(), 0o777);
        $this->assertNull($store->load('u|:\p{Han}'));
        $store->save('u|:\p{Greek}', ['set' => CharSet::single(0x42)]);
        $this->assertCount(1, self::files($this->root));
    }

    /**
     * A directory made by an earlier save, or by another process, is not
     * made again: the next answer is added to it.
     */
    #[Test]
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_answers_are_added_to_a_directory_already_made(): void
    {
        $store = new ClassSetStore($this->root);
        mkdir($store->directory(), 0o700, true);

        $store->save('u|:\\p{Han}', ['set' => CharSet::single(0x41)]);
        $store->save('u|:\\p{Greek}', ['set' => CharSet::single(0x42)]);

        $this->assertCount(2, self::files($this->root));
        $this->assertSame([[0x41, 0x41]], $store->load('u|:\\p{Han}')['set']->ranges ?? null);
    }

    /**
     * A directory that cannot be made is not written into: nothing is
     * tried, rather than a write that fails on its own.
     */
    #[Test]
    #[RequiresOperatingSystem('Linux|Darwin')]
    #[RequiresPhpExtension('posix')]
    public function test_a_directory_that_cannot_be_made_is_not_written_into(): void
    {
        $store = new ClassSetStore($this->root);
        CacheOwnerFunctionOverrides::reset();
        CacheOwnerFunctionOverrides::$mkdirFails = true;

        try {
            $store->save('u|:\\p{Han}', ['set' => CharSet::single(0x41)]);
            $writes = CacheOwnerFunctionOverrides::$writes;
        } finally {
            CacheOwnerFunctionOverrides::reset();
        }

        $this->assertSame(0, $writes);
        $this->assertDirectoryDoesNotExist($store->directory());
    }

    /**
     * Another process makes the directory between the check and mkdir():
     * mkdir() fails, the directory is there and is the owner's, and the
     * answer is written into it.
     */
    #[Test]
    #[RequiresOperatingSystem('Linux|Darwin')]
    #[RequiresPhpExtension('posix')]
    public function test_a_directory_another_process_made_first_is_written_into(): void
    {
        $store = new ClassSetStore($this->root);
        CacheOwnerFunctionOverrides::$madeFirst = true;

        try {
            $store->save('u|:\\p{Han}', ['set' => CharSet::single(0x41)]);
        } finally {
            CacheOwnerFunctionOverrides::reset();
        }

        $this->assertCount(1, self::files($this->root));
        $this->assertSame([[0x41, 0x41]], $store->load('u|:\\p{Han}')['set']->ranges ?? null);
    }

    /**
     * The directory is judged again once made: one that turns out to be
     * another user's, as when another process made it first, is not
     * written into.
     */
    #[Test]
    #[RequiresOperatingSystem('Linux|Darwin')]
    #[RequiresPhpExtension('posix')]
    public function test_a_directory_made_for_another_owner_is_not_written_into(): void
    {
        $store = new ClassSetStore($this->root);
        CacheOwnerFunctionOverrides::$anotherOwner = true;

        try {
            $store->save('u|:\\p{Han}', ['set' => CharSet::single(0x41)]);
        } finally {
            CacheOwnerFunctionOverrides::reset();
        }

        $this->assertDirectoryExists($store->directory());
        $this->assertSame([], self::files($this->root));

        $store->save('u|:\\p{Han}', ['set' => CharSet::single(0x41)]);
        $this->assertCount(1, self::files($this->root));
    }

    #[Test]
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_unverifiable_ownership_disables_persistence(): void
    {
        $store = new ClassSetStore($this->root);
        mkdir($store->directory(), 0o700, true);
        $key = 'u|:\p{Han}';
        $file = $store->directory().\DIRECTORY_SEPARATOR.hash('sha256', $key).'.set';
        $forged = "class-set 1\n".$key."\nset 65-66\n";
        file_put_contents($file, $forged);

        $script = 'require '.var_export(\dirname(__DIR__, 3).'/vendor/autoload.php', true).';'
            .'$root = '.var_export($this->root, true).';'
            .<<<'PHP_WRAP'
                $store = new PHPRegex\Parser\Hir\ClassSetStore($root);
                $loaded = $store->load('u|:\p{Han}');
                PHPRegex\Parser\Hir\ClassSetProvider::persistIn($root);
                $set = PHPRegex\Parser\Hir\ClassSetProvider::query('\p{Han}', true, '');
                $store->save('u|:\p{Han}', ['set' => PHPRegex\Parser\Hir\CharSet::single(67)]);
                $fresh = new PHPRegex\Parser\Hir\ClassSetStore($root, 'new engine');
                $fresh->save('key', ['set' => PHPRegex\Parser\Hir\CharSet::single(67)]);
                echo json_encode([
                    function_exists('posix_geteuid'),
                    $loaded,
                    $set?->contains(0x4E00),
                    $set?->contains(65),
                    is_dir($fresh->directory()),
                ]);
                PHP_WRAP;
        $process = proc_open(
            [\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'auto_prepend_file=', '-d', 'disable_functions=posix_geteuid', '-r', $script],
            ProcessPipes::descriptors(),
            $pipes,
        );
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors.$output);
        $this->assertSame([false, null, true, false, false], json_decode($output, true), $errors.$output);
        $this->assertSame($forged, file_get_contents($file));
        $this->assertSame([$file], self::files($this->root));
    }

    /**
     * A file that cannot take its name, a directory standing there, is not
     * kept, and leaves nothing behind it.
     */
    #[Test]
    public function test_an_answer_that_cannot_be_written_leaves_nothing(): void
    {
        $store = new ClassSetStore($this->root);
        $store->save('u|:\p{Greek}', ['set' => CharSet::single(0x42)]);
        [$file] = self::files($this->root);
        unlink($file);
        mkdir($file);
        $store->save('u|:\p{Greek}', ['set' => CharSet::single(0x42)]);

        $this->assertDirectoryExists($file);
        $this->assertNull($store->load('u|:\p{Greek}'));
        $this->assertSame(['.', '..', basename($file)], scandir($store->directory()));
    }

    /**
     * A directory that cannot be made, a file where the root should be,
     * fails no analysis: the answer is scanned and not kept.
     */
    #[Test]
    public function test_a_directory_that_cannot_be_written_is_ignored(): void
    {
        file_put_contents($this->root, 'not a directory');

        try {
            ClassSetProvider::persistIn($this->root);
            $this->assertInstanceOf(CharSet::class, ClassSetProvider::query('\p{Han}', true, ''));
            $this->assertNull((new ClassSetStore($this->root))->load('u|:\p{Han}'));
            $this->assertSame('not a directory', file_get_contents($this->root));
        } finally {
            @unlink($this->root);
        }
    }

    /**
     * Whether a scan wrote the subject that holds every character once.
     */
    private static function wroteEveryCharacter(): bool
    {
        return null !== (new \ReflectionClass(ClassSetProvider::class))->getStaticPropertyValue('unicodeSubject');
    }

    /**
     * @return list<string>
     */
    private static function files(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile()) {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private static function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        @chmod($path, 0o700);
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::remove($path.\DIRECTORY_SEPARATOR.$entry);
        }

        @rmdir($path);
    }
}
