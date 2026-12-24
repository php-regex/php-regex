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

namespace PHPRegex\Tests\Unit\Release;

use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\TestUtils\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What stops bin/bump, run against a scratch copy of the files it rewrites:
 * the version the code reports is written last, so a page the bump could
 * not clean keeps it from moving, and the same command runs again.
 */
// The scripts under bin/ are bash scripts, started without a shell.
#[RequiresOperatingSystem('Linux|Darwin')]
#[Group('documentation')]
final class BumpStopsTest extends TestCase
{
    private const GUIDE = 'UPGRADE-2.0.md';
    private const PROFILE = '.github/organization/profile/README.md';

    private const BLOCK = "<!-- dev-channel -->\nPin the development branch.\n<!-- /dev-channel -->\n";

    /**
     * The files of the scratch checkout, as they stand before the bump.
     */
    private const FILES = [
        'src/Toolkit/Regex.php' => "<?php\n\nfinal class Regex\n{\n    public const VERSION = '2.0.0-DEV';\n    public const VERSION_ID = 20000;\n}\n",
        'CHANGELOG.md' => "# Changelog\n\n## [2.0.0] - Unreleased\n\n- Something.\n",
        'docs/_data/product.yml' => "release: 2.x\nversion: 2.0.0-DEV\nstable: false\nversion_label: 2.x pre-release\n",
        'README.md' => "# PHPRegex\n\n## 2.0 is coming\n\nTry it.\n\n## Getting started\n\ncomposer require --dev php-regex/regex-cli:2.x-dev\n",
        'docs/llms.txt' => "# PHPRegex\n\ncomposer require --dev php-regex/regex-cli:2.x-dev\n",
        self::GUIDE => "# Upgrading\n\n".self::BLOCK."\nThe rest of the guide.\n",
        self::PROFILE => "# PHPRegex\n\n".self::BLOCK."\nThe rest of the profile.\n",
    ];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/php-regex-bump-'.bin2hex(random_bytes(6));
        foreach (self::FILES as $path => $content) {
            $this->write($path, $content);
        }
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    /**
     * As many comments open as close in each of these, or the count alone
     * would refuse it: the order is what would take the rest of the page
     * away, or leave a part of the block behind.
     *
     * @return iterable<string, array{path: string, content: string}>
     */
    public static function provideBlocksOutOfOrder(): iterable
    {
        $open = "<!-- dev-channel -->\n";
        $close = "<!-- /dev-channel -->\n";
        foreach ([self::GUIDE, self::PROFILE] as $path) {
            yield $path.', closed before it opens' => ['path' => $path, 'content' => "# Title\n\n".$close."Kept.\n".$open."The rest.\n"];
            yield $path.', one block in another' => ['path' => $path, 'content' => "# Title\n\n".$open."Pin it.\n".$open."Or not.\n".$close."Pinned.\n".$close."\nThe rest.\n"];
            yield $path.', a block, then one closed before it opens' => ['path' => $path, 'content' => "# Title\n\n".self::BLOCK."\nKept.\n".$close.$open."The rest.\n"];
            yield $path.', left open' => ['path' => $path, 'content' => "# Title\n\n".$open."Pin it.\n\nThe rest.\n"];
            yield $path.', closed alone' => ['path' => $path, 'content' => "# Title\n\nPin it.\n".$close."\nThe rest.\n"];
        }
    }

    #[Test]
    #[DataProvider('provideBlocksOutOfOrder')]
    public function test_a_page_whose_dev_channel_comments_do_not_pair_stops_the_bump_before_it_writes(string $path, string $content): void
    {
        $this->write($path, $content);
        $before = $this->files();

        foreach ([['--dry-run', '2.0.0'], ['--date', '2026-10-01', '2.0.0']] as $arguments) {
            [$code, $output] = $this->bump($arguments);

            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($path, $output);
            $this->assertStringContainsString('dev-channel', $output);
            $this->assertSame($before, $this->files());
        }
    }

    #[Test]
    public function test_every_dev_channel_block_of_a_page_goes(): void
    {
        $this->write(self::GUIDE, "# Title\n\n".self::BLOCK."\nKept.\n\n".self::BLOCK."\nThe rest.\n");

        [$code, $output] = $this->bump(['--date', '2026-10-01', '2.0.0']);

        $this->assertSame(0, $code, $output);
        $this->assertSame("# Title\n\nKept.\n\nThe rest.\n", $this->files()[self::GUIDE]);
    }

    /**
     * One rewrite each, by the words its command holds, in their order: the
     * command writes the start of the file, then fails, as on a full disk.
     *
     * @return iterable<string, array{path: string, tool: string, words: list<string>}>
     */
    public static function provideRewritesThatFail(): iterable
    {
        yield 'the section the README loses' => ['path' => 'README.md', 'tool' => 'awk', 'words' => ['is coming', 'README.md']];
        yield 'the dev channel of llms.txt' => ['path' => 'docs/llms.txt', 'tool' => 'sed', 'words' => ['docs/llms.txt']];
        yield 'the block of the upgrade guide' => ['path' => self::GUIDE, 'tool' => 'awk', 'words' => ['blank = ', self::GUIDE]];
        yield 'the block of the profile' => ['path' => self::PROFILE, 'tool' => 'awk', 'words' => ['blank = ', self::PROFILE]];
        yield 'the install story of product.yml' => ['path' => 'docs/_data/product.yml', 'tool' => 'sed', 'words' => ['stable: true']];
        yield 'the version the docs print' => ['path' => 'docs/_data/product.yml', 'tool' => 'sed', 'words' => ['s/^version: ']];
        yield 'the changelog put in place' => ['path' => 'CHANGELOG.md', 'tool' => 'mv', 'words' => ['CHANGELOG.md']];
        yield 'the guide put in place' => ['path' => self::GUIDE, 'tool' => 'mv', 'words' => [self::GUIDE]];
        yield 'the class put in place' => ['path' => 'src/Toolkit/Regex.php', 'tool' => 'mv', 'words' => ['src/Toolkit/Regex.php']];
        yield 'the version the code reports' => ['path' => 'src/Toolkit/Regex.php', 'tool' => 'sed', 'words' => ['s/(public const VERSION']];
    }

    /**
     * @param list<string> $words
     */
    #[Test]
    #[DataProvider('provideRewritesThatFail')]
    public function test_a_rewrite_that_fails_stops_the_bump_before_the_version_moves(string $path, string $tool, array $words): void
    {
        $this->failing($tool, $words);
        chmod($this->root.'/'.$path, 0o640);

        [$code, $output] = $this->bump(['--date', '2026-10-01', '2.0.0'], $this->root.'/fake:');

        $this->assertFileExists($this->root.'/failed', 'The rewrite the row names never ran.');
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($path, $output);
        $files = $this->files();
        $this->assertStringContainsString("VERSION = '2.0.0-DEV'", $files['src/Toolkit/Regex.php']);
        $this->assertStringNotContainsString('cut short', implode('', $files), 'A file whose rewrite failed stays whole.');
        $this->assertSame([], glob($this->root.'/'.$path.'.*'), 'A rewrite that failed leaves no copy behind.');
        $this->assertSame(0o640, fileperms($this->root.'/'.$path) & 0o777);

        // The same command again, once the rewrite can be made.
        [$code, $output] = $this->bump(['--date', '2026-10-01', '2.0.0']);

        $this->assertSame(0, $code, $output);
        $this->assertSame([
            'src/Toolkit/Regex.php' => "<?php\n\nfinal class Regex\n{\n    public const VERSION = '2.0.0';\n    public const VERSION_ID = 20000;\n}\n",
            'CHANGELOG.md' => "# Changelog\n\n## [2.0.0] - 2026-10-01\n\n- Something.\n",
            'docs/_data/product.yml' => "release: 2.x\nversion: 2.0.0\nstable: true\nversion_label: 2.0.0\n",
            'README.md' => "# PHPRegex\n\n## Getting started\n\ncomposer require --dev php-regex/regex-cli\n",
            'docs/llms.txt' => "# PHPRegex\n\ncomposer require --dev php-regex/regex-cli\n",
            self::GUIDE => "# Upgrading\n\nThe rest of the guide.\n",
            self::PROFILE => "# PHPRegex\n\nThe rest of the profile.\n",
        ], $this->files());
        $this->assertSame(0o640, fileperms($this->root.'/'.$path) & 0o777, 'A rewritten file keeps its mode.');
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root.'/'.$path;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o777, true);
        }
        file_put_contents($file, $content);
    }

    /**
     * @return array<string, string>
     */
    private function files(): array
    {
        $files = [];
        foreach (array_keys(self::FILES) as $path) {
            $files[$path] = (string) file_get_contents($this->root.'/'.$path);
        }

        return $files;
    }

    /**
     * A tool that fails partway when its arguments hold the words given, and
     * is the real one otherwise: the bump also reads with the same tools.
     *
     * @param list<string> $words
     */
    private function failing(string $tool, array $words): void
    {
        $real = trim((string) shell_exec('command -v '.$tool));
        $this->write('fake/'.$tool, "#!/usr/bin/env bash\n"
            .'if [[ "$*" == *'.implode('*', array_map(escapeshellarg(...), $words))."* ]]; then\n"
            .'    touch '.escapeshellarg($this->root.'/failed')."\n"
            ."    echo 'cut short'\n    exit 1\nfi\n"
            .'exec '.escapeshellarg($real)." \"\$@\"\n");
        chmod($this->root.'/fake/'.$tool, 0o755);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function bump(array $arguments, string $path = ''): array
    {
        $process = proc_open(
            [\dirname(__DIR__, 3).'/bin/bump', '--root', $this->root, ...$arguments],
            ProcessPipes::descriptors(),
            $pipes,
            null,
            ['PATH' => $path.getenv('PATH'), 'HOME' => (string) getenv('HOME')],
        );
        $this->assertIsResource($process);
        $output = implode('', ProcessPipes::drain($pipes));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
