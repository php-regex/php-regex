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

namespace PHPRegex\Cli\SelfUpdate;

use PHPRegex\Cli\Exception\CliException;
use PHPRegex\Cli\Output;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Toolkit\Regex;

/**
 * @internal
 */
final class SelfUpdater
{
    /**
     * The phar of the latest release, and its SHA-256 checksum.
     */
    public const UPDATE_URL = 'https://github.com/php-regex/php-regex/releases/latest/download/regex.phar';

    public const CHECKSUM_URL = self::UPDATE_URL.'.sha256';

    /**
     * Where a release phar declares its version: Regex::VERSION, in the
     * sources it packs, as the PHP compactor leaves them.
     */
    private const VERSION_FILE = '/src/Toolkit/Regex.php';

    private const VERSION_DECLARATION = "/\\bconst\\s+VERSION\\s*=\\s*'(\\d+\\.\\d+\\.\\d+(?:-[0-9A-Za-z.]+)?)'/";

    /**
     * @param ?string $pharPath the phar to replace, the one running when null
     * @param string  $version  the version installed
     */
    public function __construct(
        private readonly Downloader $downloader = new HttpDownloader(),
        private readonly ?string $pharPath = null,
        private readonly string $version = Regex::VERSION
    ) {}

    /**
     * The latest release replaces the phar when it is newer, as
     * version_compare() orders them: the same one leaves it as it is, an
     * older one, or one whose version cannot be read, is refused unless
     * forced.
     */
    public function run(Output $output, bool $force = false): void
    {
        // A PHP that does not load the phar extension runs no phar, and
        // could neither check nor install the one downloaded.
        if (!class_exists(\Phar::class, false)) {
            throw new CliException('Self-update is only supported for phar installs: this PHP does not load the phar extension.');
        }

        $pharPath = $this->pharPath ?? \Phar::running(false);
        $this->validatePharPath($pharPath);

        $output->write('  '.$output->dim('Downloading latest release...')."\n");

        $checksum = $this->parseChecksum($this->fetchRemoteString(self::CHECKSUM_URL));

        $tempPath = $this->createTempFile();

        try {
            $this->downloader->download(self::UPDATE_URL, $tempPath);

            $this->verifyChecksum($tempPath, $checksum);
            $this->validateDownloadedPhar($tempPath);

            // The version of the release is read from the phar downloaded,
            // the very bytes the checksum vouches for: no other request,
            // and no redirect or API answer to trust apart from them.
            $release = $this->releaseVersion('phar://'.$tempPath);
            if (null === $release && !$force) {
                throw new CliException('The version of the latest release cannot be read: run self-update --force to install it anyway.');
            }

            $order = null === $release ? 1 : version_compare($release, $this->version);
            if (0 === $order) {
                $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->success(\sprintf('PHPRegex is already up to date (%s).', $this->version))."\n");

                return;
            }

            if ($order < 0 && !$force) {
                throw new CliException(\sprintf('The latest release, %s, is older than the installed %s: run self-update --force to install it.', $release, $this->version));
            }

            $this->replacePhar($pharPath, $tempPath);
        } finally {
            @unlink($tempPath);
            @rmdir(\dirname($tempPath));
        }

        $output->write('  '.$output->badge('PASS', Output::WHITE, Output::BG_GREEN).' '.$output->success('PHPRegex updated successfully.')."\n");
    }

    /**
     * The version the sources under $root declare, a release phar's root
     * among them; null when they declare none that can be read.
     */
    private function releaseVersion(string $root): ?string
    {
        $source = @file_get_contents($root.self::VERSION_FILE);

        return false !== $source && 1 === LibraryPcre::match(self::VERSION_DECLARATION, $source, $match) ? $match[1] : null;
    }

    private function validatePharPath(string $pharPath): void
    {
        if ('' === $pharPath) {
            throw new CliException('Self-update is only supported for phar installs.');
        }

        if (!file_exists($pharPath)) {
            throw new CliException('Unable to locate the running phar.');
        }

        if (!is_writable($pharPath)) {
            throw new CliException('The phar file is not writable: '.$pharPath.'.');
        }
    }

    private function createTempFile(): string
    {
        $directory = sys_get_temp_dir().'/regex-phar-'.bin2hex(random_bytes(16));
        // mkdir reserves the directory atomically; never reuse an existing path.
        if (!@mkdir($directory, 0o700)) {
            throw new CliException('Unable to create a temporary directory.');
        }

        return $directory.'/regex.phar';
    }

    private function verifyChecksum(string $tempPath, string $expectedChecksum): void
    {
        $hash = hash_file('sha256', $tempPath);
        if (false === $hash) {
            @unlink($tempPath);

            throw new CliException('Unable to hash the downloaded phar.');
        }

        if (Ascii::lower($hash) !== Ascii::lower($expectedChecksum)) {
            @unlink($tempPath);

            throw new CliException('Checksum verification failed.');
        }
    }

    private function replacePhar(string $pharPath, string $tempPath): void
    {
        $permissions = @fileperms($pharPath);
        if (false !== $permissions) {
            @chmod($tempPath, $permissions & 0o777);
        }

        if (!@rename($tempPath, $pharPath)) {
            if (!@copy($tempPath, $pharPath)) {
                @unlink($tempPath);

                throw new CliException('Unable to replace the existing binary.');
            }
            @unlink($tempPath);
        }
    }

    private function fetchRemoteString(string $url): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'regex-update-');
        if (false === $tempFile) {
            throw new CliException('Unable to create a temporary file.');
        }

        try {
            $this->downloader->download($url, $tempFile);
            $data = file_get_contents($tempFile);
            if (false === $data) {
                throw new CliException('Unable to read downloaded data.');
            }
        } finally {
            @unlink($tempFile);
        }

        return $data;
    }

    private function parseChecksum(string $contents): string
    {
        $line = trim($contents, " \t\n\r\0\x0B");
        $first = (LibraryPcre::split('/\s+/', $line) ?: [])[0] ?? '';
        $checksum = Ascii::lower($first);

        if (!LibraryPcre::match('/^[a-f0-9]{64}$/', $checksum)) {
            throw new CliException('Invalid checksum format.');
        }

        return $checksum;
    }

    private function validateDownloadedPhar(string $path): void
    {
        try {
            new \Phar($path);
        } catch (\Exception $e) {
            throw new CliException('Downloaded phar is invalid: '.$e->getMessage(), 0, $e);
        }
    }
}
