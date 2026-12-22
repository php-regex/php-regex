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

namespace PHPRegex\Tests\Unit\Cache {
    use PHPRegex\Parser\Cache\AstSerializer;
    use PHPRegex\Parser\Cache\FilesystemCache;
    use PHPRegex\Parser\Exception\CacheException;
    use PHPRegex\Parser\Exception\InvalidRegexOptionException;
    use PHPRegex\Parser\Node\RegexNode;
    use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
    use PHPRegex\Toolkit\Regex;
    use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;

    final class FilesystemCacheTest extends TestCase
    {
        use PhpUnitForwardCompat;

        private string $cacheDir;

        protected function setUp(): void
        {
            $this->cacheDir = sys_get_temp_dir().'/regex-parser-cache-'.uniqid('', true);
        }

        protected function tearDown(): void
        {
            $this->removeDirectory($this->cacheDir);
            @unlink($this->cacheDir.'-file');
        }

        #[Test]
        public function test_write_and_load_cache_file(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/abc/');
            $tree = $this->tree('/abc/');

            $cache->write($key, $tree);

            $this->assertFileExists($key);
            $this->assertSame(AstSerializer::serialize($tree), file_get_contents($key));
            $this->assertEquals($tree, $cache->load($key));
            $this->assertSame(['hits' => 1, 'misses' => 0], $cache->getStats());
        }

        #[Test]
        public function test_generate_key_shards_the_sha256_of_the_given_string(): void
        {
            $cache = new FilesystemCache($this->cacheDir.'/');
            $hash = hash('sha256', '/test/');

            $this->assertSame(
                $this->cacheDir.\DIRECTORY_SEPARATOR.substr($hash, 0, 2).\DIRECTORY_SEPARATOR.substr($hash, 2).'.cache',
                $cache->generateKey('/test/'),
            );
        }

        #[Test]
        public function test_clear_removes_cached_entries(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/def/');

            $cache->write($key, $this->tree('/def/'));
            $cache->clear();

            $this->assertFileDoesNotExist($key);
            $this->assertDirectoryDoesNotExist($this->cacheDir);
        }

        #[Test]
        public function test_load_returns_null_for_nonexistent_file(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/nonexistent/');

            $this->assertNull($cache->load($key));
            $this->assertSame(['hits' => 0, 'misses' => 1], $cache->getStats());
        }

        // A read-only mode on a directory: Windows writes into it all the same.
        #[RequiresOperatingSystem('Linux|Darwin')]
        #[Test]
        public function test_write_throws_on_unwritable_directory(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/test/');
            $fileDir = \dirname($key);
            mkdir($fileDir, 0o755, true);
            chmod($fileDir, 0o444); // Make the file's directory read-only

            $this->expectException(CacheException::class);
            $this->expectExceptionMessageIsOrContains('Unable to write the cache file');

            $cache->write($key, $this->tree('/test/'));
        }

        #[Test]
        public function test_clear_removes_every_file(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key1 = $cache->generateKey('/abc/');
            $key2 = $cache->generateKey('/def/');
            $tree2 = $this->tree('/def/');

            $cache->write($key1, $this->tree('/abc/'));
            $cache->write($key2, $tree2);
            $this->assertEquals($tree2, $cache->load($key2));

            $cache->clear();

            $this->assertFileDoesNotExist($key1);
            $this->assertFileDoesNotExist($key2);
            $this->assertNull($cache->load($key2));
        }

        #[Test]
        public function test_clear_leaves_files_outside_the_cache(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/existing/');
            $tree = $this->tree('/existing/');
            $outside = $this->cacheDir.'/README';

            $cache->write($key, $tree);
            file_put_contents($outside, 'not a tree');

            $cache->clear();

            $this->assertFileExists($outside);
            $this->assertNull($cache->load($key));
        }

        /**
         * A write cut short leaves its temporary file beside the key: it is
         * the cache's, and goes; a file of any other name in the same
         * directory stays.
         */
        #[Test]
        public function test_clear_removes_a_leftover_temporary_file_and_keeps_others(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/existing/');
            $cache->write($key, $this->tree('/existing/'));
            $leftover = $key.'.0123456789ab.tmp';
            $foreign = \dirname($key).'/notes.cache';
            file_put_contents($leftover, 'half a tree');
            file_put_contents($foreign, 'not a tree');

            $cache->clear();

            $this->assertFileDoesNotExist($key);
            $this->assertFileDoesNotExist($leftover);
            $this->assertFileExists($foreign);
        }

        #[Test]
        public function test_clear_returns_when_directory_missing(): void
        {
            $cache = new FilesystemCache($this->cacheDir);

            $cache->clear();

            $this->assertDirectoryDoesNotExist($this->cacheDir);
        }

        #[Test]
        public function test_clear_skips_broken_symlink_paths(): void
        {
            // Owner-only, so the cache trusts the directory and clears it.
            $cacheDir = $this->cacheDir.'/sub';
            @mkdir($cacheDir, 0o700, true);
            $broken = $cacheDir.'/broken';
            @symlink($cacheDir.'/missing', $broken);

            $cache = new FilesystemCache($cacheDir);
            $cache->clear();

            $this->assertFileDoesNotExist($broken);
        }

        #[Test]
        public function test_create_directory_throws_when_path_is_file(): void
        {
            $filePath = $this->cacheDir.'-file';
            copy(__DIR__.'/../../Fixtures/Cache/x.txt', $filePath);

            $cache = new FilesystemCache($filePath);

            $this->expectException(CacheException::class);
            $this->expectExceptionMessageIsOrContains('Unable to create the cache directory');
            $cache->write($cache->generateKey('/file/'), $this->tree('/file/'));
        }

        /**
         * A directory no filesystem call takes, one holding a NUL byte: a
         * write that cannot happen, as on a directory that cannot be
         * created, and a parse that parses.
         */
        #[Test]
        public function test_a_directory_holding_a_nul_byte_is_one_it_cannot_write_to(): void
        {
            $cache = new FilesystemCache($this->cacheDir."\0sub");
            $key = $cache->generateKey('/nul/');

            $this->assertNull($cache->load($key));
            $cache->clear();
            $this->assertSame(['hits' => 0, 'misses' => 1], $cache->getStats());
            $this->assertSame('/', Regex::create(['cache' => $cache])->parse('/nul/')->delimiter);
            // Named as the option, the path is refused where it is read.
            try {
                Regex::create(['cache' => $this->cacheDir."\0sub"]);
                self::fail('A cache path holding a NUL byte was taken.');
            } catch (InvalidRegexOptionException $e) {
                $this->assertSame('cache', $e->option);
            }

            $this->expectException(CacheException::class);
            $this->expectExceptionMessageIsOrContains('Unable to create the cache directory');
            $cache->write($key, $this->tree('/nul/'));
        }

        #[Test]
        public function test_load_handles_corrupted_file(): void
        {
            $cache = new FilesystemCache($this->cacheDir);
            $key = $cache->generateKey('/test/');
            $tree = $this->tree('/test/');

            $cache->write($key, $tree);
            $data = AstSerializer::serialize($tree);
            file_put_contents($key, substr($data, 0, intdiv(\strlen($data), 2)));

            $this->assertNull($cache->load($key));
            $this->assertSame(['hits' => 0, 'misses' => 1], $cache->getStats());
        }

        private function tree(string $pattern): RegexNode
        {
            return Regex::create(['cache' => null])->parse($pattern);
        }

        private function removeDirectory(string $directory): void
        {
            if (!is_dir($directory)) {
                return;
            }

            // A test may leave a directory read-only (see the unwritable
            // directory test), which blocks deleting its children. Ownership
            // still allows restoring access, so do that before anything else.
            $directories = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($directories as $fileInfo) {
                if ($fileInfo instanceof \SplFileInfo && $fileInfo->isDir()) {
                    @chmod($fileInfo->getPathname(), 0o755);
                }
            }

            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($files as $fileInfo) {
                if (!$fileInfo instanceof \SplFileInfo) {
                    continue;
                }

                $path = $fileInfo->getRealPath();
                if (!\is_string($path)) {
                    continue;
                }

                if ($fileInfo->isDir()) {
                    @rmdir($path);
                } else {
                    @unlink($path);
                }
            }

            @rmdir($directory);
        }
    }
}
