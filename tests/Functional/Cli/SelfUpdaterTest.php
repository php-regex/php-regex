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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\Command\SelfUpdateCommand;
use PHPRegex\Cli\Exception\CliException;
use PHPRegex\Cli\GlobalOptions;
use PHPRegex\Cli\Input;
use PHPRegex\Cli\Output;
use PHPRegex\Cli\SelfUpdate\Downloader;
use PHPRegex\Cli\SelfUpdate\HttpDownloader;
use PHPRegex\Cli\SelfUpdate\SelfUpdater;
use PHPRegex\Tests\Support\LocalReleaseDownloader;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\SelfUpdateFunctionOverrides;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SelfUpdaterTest extends TestCase
{
    use PhpUnitForwardCompat;

    protected function tearDown(): void
    {
        SelfUpdateFunctionOverrides::reset();
    }

    #[Test]
    public function test_staging_is_private_and_cleaned_after_success_or_download_failure(): void
    {
        foreach ([false, true] as $fail) {
            $pharPath = $this->copyTemplatePhar();
            $downloader = new class($pharPath, $fail) implements Downloader {
                public ?string $destination = null;

                public function __construct(private readonly string $source, private readonly bool $fail) {}

                public function download(string $url, string $destination): void
                {
                    if (SelfUpdater::CHECKSUM_URL === $url) {
                        file_put_contents($destination, hash_file('sha256', $this->source));

                        return;
                    }

                    $this->destination = $destination;
                    TestCase::assertDirectoryExists(\dirname($destination));
                    TestCase::assertStringEndsWith('.phar', $destination);
                    (new HttpDownloader())->download($this->source, $destination);
                    if ($this->fail) {
                        throw new CliException('Download interrupted.');
                    }
                }
            };

            try {
                try {
                    (new SelfUpdater($downloader, $pharPath))->run(new Output(false, true));
                    $this->assertFalse($fail);
                } catch (CliException $e) {
                    $this->assertTrue($fail);
                    $this->assertSame('Download interrupted.', $e->getMessage());
                }
                $this->assertNotNull($downloader->destination);
                $this->assertFileDoesNotExist($downloader->destination);
                $this->assertDirectoryDoesNotExist(\dirname($downloader->destination));
            } finally {
                @unlink($pharPath);
                if (null !== $downloader->destination) {
                    @unlink($downloader->destination);
                    @rmdir(\dirname($downloader->destination));
                }
            }
        }
    }

    #[Test]
    public function test_run_throws_when_not_running_from_phar(): void
    {
        $updater = new SelfUpdater();
        $output = new Output(false, true);

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains('Self-update is only supported for phar installs.');

        $updater->run($output);
    }

    /**
     * A PHP that does not load the phar extension runs no phar: it is
     * refused as any install that is not a phar is, before Phar is named,
     * and nothing is downloaded.
     *
     * @return iterable<string, array{pharPath: bool}>
     */
    public static function providePharPaths(): iterable
    {
        yield 'the running phar' => ['pharPath' => false];
        yield 'a phar named' => ['pharPath' => true];
    }

    #[Test]
    #[DataProvider('providePharPaths')]
    public function test_run_throws_when_php_does_not_load_the_phar_extension(bool $pharPath): void
    {
        $path = $pharPath ? $this->copyTemplatePhar() : null;
        SelfUpdateFunctionOverrides::$missingClasses = [\Phar::class];
        $downloader = new class implements Downloader {
            public int $calls = 0;

            public function download(string $url, string $destination): void
            {
                $this->calls++;
            }
        };

        try {
            (new SelfUpdater($downloader, $path))->run(new Output(false, true));
            $this->fail('Self-update ran without the phar extension.');
        } catch (CliException $e) {
            $this->assertSame('Self-update is only supported for phar installs: this PHP does not load the phar extension.', $e->getMessage());
        } finally {
            if (null !== $path) {
                @unlink($path);
            }
        }

        $this->assertSame(0, $downloader->calls);
    }

    #[Test]
    public function test_parse_checksum_accepts_valid_input_and_rejects_invalid(): void
    {
        $updater = new SelfUpdater();
        $method = new \ReflectionMethod(SelfUpdater::class, 'parseChecksum');

        $checksum = str_repeat('A', 64);
        $this->assertSame(strtolower($checksum), $method->invoke($updater, $checksum.'  file.phar'));

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains('Invalid checksum format.');
        $method->invoke($updater, 'invalid');
    }

    #[Test]
    public function test_download_and_fetch_remote_string_from_local_file(): void
    {
        $updater = new SelfUpdater();
        $fetch = new \ReflectionMethod(SelfUpdater::class, 'fetchRemoteString');

        $source = tempnam(sys_get_temp_dir(), 'regex-src-');
        if (false === $source) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        $content = "payload\n";
        copy(__DIR__.'/../../Fixtures/Cli/payload.txt', $source);

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            @unlink($source);
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        try {
            (new HttpDownloader())->download('file://'.$source, $destination);
            $this->assertSame($content, file_get_contents($destination));

            $fetched = $fetch->invoke($updater, 'file://'.$source);
            $this->assertSame($content, $fetched);
        } finally {
            @unlink($source);
            @unlink($destination);
        }
    }

    #[Test]
    public function test_validate_downloaded_phar_rejects_invalid_file(): void
    {
        $updater = new SelfUpdater();
        $method = new \ReflectionMethod(SelfUpdater::class, 'validateDownloadedPhar');

        $file = tempnam(sys_get_temp_dir(), 'regex-phar-');
        if (false === $file) {
            $this->markTestSkipped('Unable to create temp file.');
        }
        copy(__DIR__.'/../../Fixtures/Cli/not_a_phar.txt', $file);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Downloaded phar is invalid');
            $method->invoke($updater, $file);
        } finally {
            @unlink($file);
        }
    }

    #[Test]
    public function test_validate_downloaded_phar_accepts_valid_phar(): void
    {
        if (\ini_get('phar.readonly')) {
            $this->markTestSkipped('Phar readonly is enabled.');
        }

        $this->expectNotToPerformAssertions();

        $updater = new SelfUpdater();
        $method = new \ReflectionMethod(SelfUpdater::class, 'validateDownloadedPhar');

        $tempBase = tempnam(sys_get_temp_dir(), 'regex-phar-');
        if (false === $tempBase) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase);
        $file = $tempBase.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/test.phar', $file);

        try {
            $method->invoke($updater, $file);
        } finally {
            @unlink($file);
        }
    }

    #[Test]
    public function test_download_file_with_invalid_url_throws_and_tries_exec(): void
    {
        $downloader = new HttpDownloader();

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Unable to download invalid://url.');
            $downloader->download('invalid://url', $destination);
        } finally {
            @unlink($destination);
        }
    }

    #[Test]
    public function test_run_updates_phar_successfully(): void
    {
        if (\ini_get('phar.readonly')) {
            $this->markTestSkipped('Phar readonly is enabled.');
        }

        // Create a temp phar to update
        $tempBase = tempnam(sys_get_temp_dir(), 'original-phar-');
        if (false === $tempBase) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase);
        $originalPhar = $tempBase.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/original.phar', $originalPhar);

        // Create a new phar to download
        $tempBase2 = tempnam(sys_get_temp_dir(), 'new-phar-');
        if (false === $tempBase2) {
            @unlink($originalPhar);
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase2);
        $newPhar = $tempBase2.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/updated.phar', $newPhar);

        // Create checksum file
        $checksumFile = tempnam(sys_get_temp_dir(), 'checksum-');
        if (false === $checksumFile) {
            @unlink($originalPhar);
            @unlink($newPhar);
            $this->markTestSkipped('Unable to create temp file.');
        }

        copy(__DIR__.'/../../Fixtures/Cli/checksum.txt', $checksumFile);

        $output = new Output(false, true);

        $updater = self::updater($originalPhar, 'file://'.$newPhar, 'file://'.$checksumFile);

        try {
            $updater->run($output);

            // Check that the original phar now has the new content
            $updatedPhar = new \Phar($originalPhar);
            $content = $updatedPhar['test.php']->getContent();
            $this->assertSame('<?php echo "updated";', $content);
        } finally {
            @unlink($originalPhar);
            @unlink($newPhar);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_run_throws_on_checksum_mismatch(): void
    {
        if (\ini_get('phar.readonly')) {
            $this->markTestSkipped('Phar readonly is enabled.');
        }

        // Create a temp phar to update
        $tempBase = tempnam(sys_get_temp_dir(), 'original-phar-');
        if (false === $tempBase) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase);
        $originalPhar = $tempBase.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/original.phar', $originalPhar);

        // Create a new phar to download
        $tempBase2 = tempnam(sys_get_temp_dir(), 'new-phar-');
        if (false === $tempBase2) {
            @unlink($originalPhar);
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase2);
        $newPhar = $tempBase2.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/updated.phar', $newPhar);

        // Create wrong checksum file
        $checksumFile = tempnam(sys_get_temp_dir(), 'checksum-');
        if (false === $checksumFile) {
            @unlink($originalPhar);
            @unlink($newPhar);
            $this->markTestSkipped('Unable to create temp file.');
        }

        copy(__DIR__.'/../../Fixtures/Cli/wrong_checksum.txt', $checksumFile);

        $output = new Output(false, true);

        $updater = self::updater($originalPhar, 'file://'.$newPhar, 'file://'.$checksumFile);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Checksum verification failed.');
            $updater->run($output);
        } finally {
            @unlink($originalPhar);
            @unlink($newPhar);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_run_throws_on_invalid_downloaded_phar(): void
    {
        if (\ini_get('phar.readonly')) {
            $this->markTestSkipped('Phar readonly is enabled.');
        }

        // Create a temp phar to update
        $tempBase = tempnam(sys_get_temp_dir(), 'original-phar-');
        if (false === $tempBase) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase);
        $originalPhar = $tempBase.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/original.phar', $originalPhar);

        // Create a invalid 'phar' to download
        $invalidPhar = tempnam(sys_get_temp_dir(), 'invalid-phar-');
        if (false === $invalidPhar) {
            @unlink($originalPhar);
            $this->markTestSkipped('Unable to create temp file.');
        }

        copy(__DIR__.'/../../Fixtures/Cli/not_a_phar.txt', $invalidPhar);

        $hash = hash_file('sha256', $invalidPhar);
        if (false === $hash) {
            @unlink($originalPhar);
            @unlink($invalidPhar);
            $this->markTestSkipped('Unable to hash file.');
        }

        // Create checksum file
        $checksumFile = tempnam(sys_get_temp_dir(), 'checksum-');
        if (false === $checksumFile) {
            @unlink($originalPhar);
            @unlink($invalidPhar);
            $this->markTestSkipped('Unable to create temp file.');
        }

        file_put_contents($checksumFile, $hash.'  regex.phar');

        $output = new Output(false, true);

        $updater = self::updater($originalPhar, 'file://'.$invalidPhar, 'file://'.$checksumFile);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Downloaded phar is invalid');
            $updater->run($output);
        } finally {
            @unlink($originalPhar);
            @unlink($invalidPhar);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_run_throws_when_phar_path_does_not_exist(): void
    {
        $nonExistentPath = sys_get_temp_dir().'/non-existent-phar.phar';

        $output = new Output(false, true);

        $updater = self::updater($nonExistentPath, 'file://'.$nonExistentPath, 'file://'.$nonExistentPath);

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains('Unable to locate the running phar.');
        $updater->run($output);
    }

    #[Test]
    public function test_run_throws_when_phar_path_is_not_writable(): void
    {
        if (\ini_get('phar.readonly')) {
            $this->markTestSkipped('Phar readonly is enabled.');
        }

        // Create a temp phar
        $tempBase = tempnam(sys_get_temp_dir(), 'readonly-phar-');
        if (false === $tempBase) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($tempBase);
        $readonlyPhar = $tempBase.'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/test.phar', $readonlyPhar);

        // Make it read-only
        @chmod($readonlyPhar, 0o444);

        $output = new Output(false, true);

        $updater = self::updater($readonlyPhar, 'file://'.$readonlyPhar, 'file://'.$readonlyPhar);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('The phar file is not writable');
            $updater->run($output);
        } finally {
            @chmod($readonlyPhar, 0o644); // Restore permissions for cleanup
            @unlink($readonlyPhar);
        }
    }

    #[Test]
    public function test_get_update_url_returns_expected_url(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath);
        // The checksum is served, the phar is not.
        $downloader = new LocalReleaseDownloader(['https://github.com/php-regex/php-regex/releases/latest/download/regex.phar.sha256' => $checksumFile]);

        try {
            (new SelfUpdater($downloader, $pharPath))->run(new Output(false, true));
            $this->fail('The phar was downloaded from an address nobody serves.');
        } catch (CliException $e) {
            $this->assertStringContainsString('Unable to download invalid://https://github.com/php-regex/php-regex/releases/latest/download/regex.phar.', $e->getMessage());
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }

        $this->assertSame('https://github.com/php-regex/php-regex/releases/latest/download/regex.phar', $downloader->requested[1] ?? null);
    }

    #[Test]
    public function test_get_checksum_url_returns_expected_url(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $downloader = new LocalReleaseDownloader([]);

        try {
            (new SelfUpdater($downloader, $pharPath))->run(new Output(false, true));
            $this->fail('The checksum was downloaded from an address nobody serves.');
        } catch (CliException) {
            $this->assertSame(['https://github.com/php-regex/php-regex/releases/latest/download/regex.phar.sha256'], $downloader->requested);
        } finally {
            @unlink($pharPath);
        }
    }

    #[Test]
    public function test_run_downloads_the_checksum_then_the_phar_of_the_latest_release(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath);
        $downloader = new LocalReleaseDownloader([SelfUpdater::UPDATE_URL => $pharPath, SelfUpdater::CHECKSUM_URL => $checksumFile]);

        try {
            (new SelfUpdater($downloader, $pharPath))->run(new Output(false, true));
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }

        $this->assertSame([SelfUpdater::CHECKSUM_URL, SelfUpdater::UPDATE_URL], $downloader->requested);
    }

    #[Test]
    public function test_run_throws_when_phar_not_writable_via_override(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $output = new Output(false, true);

        SelfUpdateFunctionOverrides::queueIsWritable(false);

        $updater = self::updater($pharPath, $pharPath, $pharPath);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('The phar file is not writable');
            $updater->run($output);
        } finally {
            @unlink($pharPath);
        }
    }

    /**
     * The phar is named with its hidden characters spelled: a right-to-left
     * override shows the end of a name backwards. Under -q, the error goes
     * to stderr alone, as every command's does.
     */
    #[Test]
    #[DataProvider('provideRunsThatFailOnThePhar')]
    public function test_the_error_names_the_phar_with_its_hidden_characters_spelled(bool $quiet, string $stdout, string $stderr): void
    {
        $directory = sys_get_temp_dir().'/regex-self-update-'.bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($directory));
        $pharPath = $directory."/a\u{202E}gvs.phar";
        $this->assertTrue(copy(__DIR__.'/../../Fixtures/Cli/template.phar', $pharPath));
        SelfUpdateFunctionOverrides::queueIsWritable(false);

        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);
        ob_start();

        try {
            $exitCode = (new SelfUpdateCommand(self::updater($pharPath, $pharPath, $pharPath)))->run(
                new Input('self-update', [], new GlobalOptions($quiet, false, false, false, null, null), []),
                new Output(false, $quiet, '#', '-', $errors),
            );
        } finally {
            $written = (string) ob_get_clean();
            @unlink($pharPath);
            @rmdir($directory);
        }

        $named = 'The phar file is not writable: '.$directory.'/a\x{202E}gvs.phar.';
        $this->assertSame(1, $exitCode);
        $this->assertSame(['' === $stdout ? '' : $stdout.$named."\n", '' === $stderr ? '' : $stderr.$named."\n"], [$written, stream_get_contents($errors, null, 0)]);
    }

    /**
     * @return iterable<string, array{quiet: bool, stdout: string, stderr: string}>
     */
    public static function provideRunsThatFailOnThePhar(): iterable
    {
        yield 'a run' => ['quiet' => false, 'stdout' => '  FAIL Self-update failed: ', 'stderr' => ''];
        yield 'a quiet run' => ['quiet' => true, 'stdout' => '', 'stderr' => 'Error: Self-update failed: '];
    }

    #[Test]
    public function test_run_throws_when_the_staging_directory_cannot_be_created(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath);
        $output = new Output(false, true);

        SelfUpdateFunctionOverrides::queueMkdir(false);

        $updater = self::updater($pharPath, $pharPath, $checksumFile);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Unable to create a temporary directory.');
            $updater->run($output);
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }
    }

    /**
     * Windows ignores the mode mkdir() is given: the check runs where the
     * mode is kept.
     */
    #[Test]
    #[RequiresOperatingSystem('Linux|Darwin')]
    public function test_the_staging_directory_is_private_to_its_owner(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $downloader = new class($pharPath) implements Downloader {
            public ?string $destination = null;

            public ?int $mode = null;

            public function __construct(private readonly string $source) {}

            public function download(string $url, string $destination): void
            {
                if (SelfUpdater::CHECKSUM_URL === $url) {
                    file_put_contents($destination, hash_file('sha256', $this->source));

                    return;
                }

                $this->destination = $destination;
                $this->mode = fileperms(\dirname($destination)) & 0o777;
                (new HttpDownloader())->download($this->source, $destination);
            }
        };

        try {
            (new SelfUpdater($downloader, $pharPath))->run(new Output(false, true));
            $this->assertSame(0o700, $downloader->mode);
        } finally {
            @unlink($pharPath);
        }
    }

    #[Test]
    public function test_run_throws_when_hash_file_fails(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath);
        $output = new Output(false, true);

        SelfUpdateFunctionOverrides::queueHashFile(false);

        $updater = self::updater($pharPath, $pharPath, $checksumFile);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Unable to hash the downloaded phar.');
            $updater->run($output);
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_run_throws_when_checksum_mismatch_without_phar_writes(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath, str_repeat('a', 64));
        $output = new Output(false, true);

        $updater = self::updater($pharPath, $pharPath, $checksumFile);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Checksum verification failed.');
            $updater->run($output);
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_run_throws_when_copy_fails_after_rename_failure(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath);
        $output = new Output(false, true);

        SelfUpdateFunctionOverrides::queueRename(false);
        SelfUpdateFunctionOverrides::queueCopy(false);

        $updater = self::updater($pharPath, $pharPath, $checksumFile);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Unable to replace the existing binary.');
            $updater->run($output);
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_run_uses_copy_when_rename_fails(): void
    {
        $pharPath = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($pharPath);
        $output = new Output(false, true);

        SelfUpdateFunctionOverrides::queueRename(false);
        SelfUpdateFunctionOverrides::queueCopy(true);

        $updater = self::updater($pharPath, $pharPath, $checksumFile);

        try {
            $updater->run($output);
            $this->assertFileExists($pharPath);
        } finally {
            @unlink($pharPath);
            @unlink($checksumFile);
        }
    }

    #[Test]
    public function test_download_file_throws_when_write_handle_fails(): void
    {
        $downloader = new HttpDownloader();

        $source = tempnam(sys_get_temp_dir(), 'regex-src-');
        if (false === $source) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        copy(__DIR__.'/../../Fixtures/Cli/payload_no_nl.txt', $source);

        $destinationDir = sys_get_temp_dir().'/regex-unwritable-'.bin2hex(random_bytes(4));
        @mkdir($destinationDir, 0o444, true);
        $destination = $destinationDir.'/file.phar';

        SelfUpdateFunctionOverrides::$forceFopenWriteFail = true;

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Unable to write to '.$destination.'.');
            $downloader->download('file://'.$source, $destination);
        } finally {
            SelfUpdateFunctionOverrides::$forceFopenWriteFail = null;
            @chmod($destinationDir, 0o755);
            @unlink($destination);
            @rmdir($destinationDir);
            @unlink($source);
        }
    }

    #[Test]
    public function test_download_file_throws_when_downloaded_file_empty(): void
    {
        $downloader = new HttpDownloader();

        $source = tempnam(sys_get_temp_dir(), 'regex-src-');
        if (false === $source) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        copy(__DIR__.'/../../Fixtures/empty.txt', $source);

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            @unlink($source);
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Downloaded file is empty.');
            $downloader->download('file://'.$source, $destination);
        } finally {
            @unlink($source);
            @unlink($destination);
        }
    }

    #[Test]
    public function test_download_file_exec_fallback_uses_curl_when_successful(): void
    {
        $downloader = new HttpDownloader();

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        SelfUpdateFunctionOverrides::$forceFopenReadFail = true;
        SelfUpdateFunctionOverrides::queueExecResult(0, $destination, 'payload');

        try {
            $downloader->download('https://example.com/file', $destination);
            $this->assertSame('payload', file_get_contents($destination));
        } finally {
            SelfUpdateFunctionOverrides::$forceFopenReadFail = null;
            @unlink($destination);
        }
    }

    #[Test]
    public function test_download_file_exec_fallback_curl_empty_file_throws(): void
    {
        $downloader = new HttpDownloader();

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        SelfUpdateFunctionOverrides::$forceFopenReadFail = true;
        SelfUpdateFunctionOverrides::queueExecResult(0, $destination, '');

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Downloaded file is empty.');
            $downloader->download('https://example.com/file', $destination);
        } finally {
            SelfUpdateFunctionOverrides::$forceFopenReadFail = null;
            @unlink($destination);
        }
    }

    #[Test]
    public function test_download_file_exec_fallback_uses_wget_when_successful(): void
    {
        $downloader = new HttpDownloader();

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        SelfUpdateFunctionOverrides::$forceFopenReadFail = true;
        SelfUpdateFunctionOverrides::queueExecResult(1);
        SelfUpdateFunctionOverrides::queueExecResult(0, $destination, 'payload');

        try {
            $downloader->download('https://example.com/file', $destination);
            $this->assertSame('payload', file_get_contents($destination));
        } finally {
            SelfUpdateFunctionOverrides::$forceFopenReadFail = null;
            @unlink($destination);
        }
    }

    #[Test]
    public function test_download_file_exec_fallback_wget_empty_file_throws(): void
    {
        $downloader = new HttpDownloader();

        $destination = tempnam(sys_get_temp_dir(), 'regex-dest-');
        if (false === $destination) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        @unlink($destination);

        SelfUpdateFunctionOverrides::$forceFopenReadFail = true;
        SelfUpdateFunctionOverrides::queueExecResult(1);
        SelfUpdateFunctionOverrides::queueExecResult(0, $destination, '');

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Downloaded file is empty.');
            $downloader->download('https://example.com/file', $destination);
        } finally {
            SelfUpdateFunctionOverrides::$forceFopenReadFail = null;
            @unlink($destination);
        }
    }

    #[Test]
    public function test_fetch_remote_string_throws_when_tempnam_fails(): void
    {
        $updater = new SelfUpdater();
        $method = new \ReflectionMethod(SelfUpdater::class, 'fetchRemoteString');

        SelfUpdateFunctionOverrides::queueTempnam(false);

        $this->expectException(CliException::class);
        $this->expectExceptionMessageIsOrContains('Unable to create a temporary file.');
        $method->invoke($updater, 'file://'.__FILE__);
    }

    #[Test]
    public function test_fetch_remote_string_throws_when_file_get_contents_fails(): void
    {
        $updater = new SelfUpdater();
        $method = new \ReflectionMethod(SelfUpdater::class, 'fetchRemoteString');

        $source = tempnam(sys_get_temp_dir(), 'regex-src-');
        if (false === $source) {
            $this->markTestSkipped('Unable to create temp file.');
        }

        copy(__DIR__.'/../../Fixtures/Cli/payload_no_nl.txt', $source);
        SelfUpdateFunctionOverrides::queueFileGetContents(false);

        try {
            $this->expectException(CliException::class);
            $this->expectExceptionMessageIsOrContains('Unable to read downloaded data.');
            $method->invoke($updater, 'file://'.$source);
        } finally {
            @unlink($source);
        }
    }

    /**
     * The version of the release, read from the phar downloaded, is
     * compared with the one installed, as version_compare() orders them, a
     * pre-release before its release: a newer release is installed, the
     * same one leaves the install as it is and says so, an older one is
     * refused, naming both versions, unless forced.
     */
    #[Test]
    #[DataProvider('provideInstalledVersions')]
    public function test_the_release_is_installed_only_when_it_is_newer_or_forced(string $installed, bool $force, ?string $refusal, bool $replaced, string $said): void
    {
        // The install is another phar than the release, 99.0.0, so that
        // replacing it shows.
        $pharPath = $this->copyFixturePhar('original.phar');
        $release = $this->copyTemplatePhar();
        $checksumFile = $this->writeChecksumFile($release);
        $installedHash = hash_file('sha256', $pharPath);
        $updater = new SelfUpdater(new LocalReleaseDownloader([SelfUpdater::UPDATE_URL => $release, SelfUpdater::CHECKSUM_URL => $checksumFile]), $pharPath, $installed);

        ob_start();

        try {
            // An update is forced only when asked.
            $force ? $updater->run(new Output(false, false), true) : $updater->run(new Output(false, false));
            $this->assertNull($refusal, 'The release was installed.');
        } catch (CliException $e) {
            $this->assertSame($refusal, $e->getMessage());
        } finally {
            $written = (string) ob_get_clean();
            $hash = hash_file('sha256', $pharPath);
            @unlink($pharPath);
            @unlink($release);
            @unlink($checksumFile);
        }

        $this->assertSame($replaced ? hash_file('sha256', __DIR__.'/../../Fixtures/Cli/template.phar') : $installedHash, $hash);
        $this->assertStringContainsString($said, $written);
    }

    /**
     * @return iterable<string, array{installed: string, force: bool, refusal: string|null, replaced: bool, said: string}>
     */
    public static function provideInstalledVersions(): iterable
    {
        yield 'an older version installed' => ['installed' => '98.1.0', 'force' => false, 'refusal' => null, 'replaced' => true, 'said' => 'PHPRegex updated successfully.'];
        yield 'a pre-release of the release installed' => ['installed' => '99.0.0-RC1', 'force' => false, 'refusal' => null, 'replaced' => true, 'said' => 'PHPRegex updated successfully.'];
        yield 'the release installed' => ['installed' => '99.0.0', 'force' => false, 'refusal' => null, 'replaced' => false, 'said' => "\n  PASS PHPRegex is already up to date (99.0.0).\n"];
        yield 'the release installed, forced' => ['installed' => '99.0.0', 'force' => true, 'refusal' => null, 'replaced' => false, 'said' => "\n  PASS PHPRegex is already up to date (99.0.0).\n"];
        yield 'a newer patch installed' => ['installed' => '99.0.1', 'force' => false, 'refusal' => 'The latest release, 99.0.0, is older than the installed 99.0.1: run self-update --force to install it.', 'replaced' => false, 'said' => 'Downloading latest release'];
        yield 'a pre-release of a newer major installed' => ['installed' => '100.0.0-RC1', 'force' => false, 'refusal' => 'The latest release, 99.0.0, is older than the installed 100.0.0-RC1: run self-update --force to install it.', 'replaced' => false, 'said' => 'Downloading latest release'];
        yield 'a newer version installed, forced' => ['installed' => '100.0.0', 'force' => true, 'refusal' => null, 'replaced' => true, 'said' => 'PHPRegex updated successfully.'];
    }

    /**
     * A release whose version cannot be read, from a phar that does not
     * carry it, is refused, unless forced.
     */
    #[Test]
    public function test_a_release_whose_version_cannot_be_read_is_installed_only_when_forced(): void
    {
        $release = $this->copyFixturePhar('original.phar');
        $checksumFile = $this->writeChecksumFile($release);

        foreach ([false, true] as $force) {
            $pharPath = $this->copyTemplatePhar();
            $updater = new SelfUpdater(new LocalReleaseDownloader([SelfUpdater::UPDATE_URL => $release, SelfUpdater::CHECKSUM_URL => $checksumFile]), $pharPath, '2.0.0');

            try {
                $updater->run(new Output(false, true), $force);
                $this->assertTrue($force);
                $this->assertSame(hash_file('sha256', $release), hash_file('sha256', $pharPath));
            } catch (CliException $e) {
                $this->assertFalse($force);
                $this->assertSame('The version of the latest release cannot be read: run self-update --force to install it anyway.', $e->getMessage());
                $this->assertSame(hash_file('sha256', __DIR__.'/../../Fixtures/Cli/template.phar'), hash_file('sha256', $pharPath));
            } finally {
                @unlink($pharPath);
            }
        }

        @unlink($release);
        @unlink($checksumFile);
    }

    /**
     * The version is read where a release phar holds it: Regex::VERSION, in
     * src/Toolkit/Regex.php, as the sources declare it.
     */
    #[Test]
    public function test_the_version_is_read_where_the_sources_declare_it(): void
    {
        $method = new \ReflectionMethod(SelfUpdater::class, 'releaseVersion');

        $this->assertSame(Regex::VERSION, $method->invoke(new SelfUpdater(), \dirname(__DIR__, 3)));
    }

    /**
     * An updater replacing $pharPath with the phar at $update, checked
     * against the checksum at $checksum.
     */
    private static function updater(string $pharPath, string $update, string $checksum): SelfUpdater
    {
        return new SelfUpdater(new LocalReleaseDownloader([SelfUpdater::UPDATE_URL => $update, SelfUpdater::CHECKSUM_URL => $checksum]), $pharPath);
    }

    /**
     * A copy of the template phar, a release of version 99.0.0.
     */
    private function copyTemplatePhar(): string
    {
        return $this->copyFixturePhar('template.phar');
    }

    private function copyFixturePhar(string $name): string
    {
        $target = sys_get_temp_dir().'/regex-parser-phar-'.bin2hex(random_bytes(4)).'.phar';

        copy(__DIR__.'/../../Fixtures/Cli/'.$name, $target);

        return $target;
    }

    private function writeChecksumFile(string $updatePath, ?string $overrideHash = null): string
    {
        $checksum = $overrideHash ?? hash_file('sha256', $updatePath);
        $checksumFile = sys_get_temp_dir().'/regex-checksum-'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($checksumFile, $checksum.'  regex.phar');

        return $checksumFile;
    }
}
