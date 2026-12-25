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

namespace PHPRegex\Tests\Functional\Release;

use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Tests\TestUtils\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How the jobs of CI install their dependencies: GitHub refuses an archive
 * now and then with HTTP 429, and one refusal turns a job red for a change
 * that has nothing to do with it. The script is run with a "composer" and a
 * "sleep" of its own.
 */
// The script is bash, and so are the two commands it finds on its path.
#[RequiresOperatingSystem('Linux|Darwin')]
final class ComposerInCiTest extends TestCase
{
    private const SCRIPT = '.github/actions/setup-php-project/composer.sh';

    private const REFUSED = 'The "https://codeload.github.com/o/r/legacy.zip/0a" file could not be downloaded (HTTP/2 429 )';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/php-regex-composer-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/bin', 0o777, true);
        // Each call takes the next answer: its exit code, then what it says.
        $this->command('composer', 'echo "composer $*" >> "$ROOT/calls"; read -r code said < "$ROOT/answer$(grep -c ^composer "$ROOT/calls")"; echo "$said" >&2; exit "$code"');
        $this->command('sleep', 'echo "sleep $*" >> "$ROOT/calls"');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    /**
     * @param list<string> $answers
     * @param list<string> $calls
     */
    #[Test]
    #[DataProvider('provideAnswersOfComposer')]
    public function test_a_refused_archive_is_asked_for_again(array $answers, int $code, array $calls): void
    {
        foreach ($answers as $index => $answer) {
            file_put_contents($this->root.'/answer'.($index + 1), $answer."\n");
        }

        $process = proc_open(
            ['bash', \dirname(__DIR__, 3).'/'.self::SCRIPT, 'install', '-d', 'tools/a tool'],
            ProcessPipes::descriptors(),
            $pipes,
            $this->root,
            ['PATH' => $this->root.'/bin:'.getenv('PATH'), 'ROOT' => $this->root],
        );
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);

        $this->assertSame($code, proc_close($process), $output.$errors);
        $this->assertSame($calls, file($this->root.'/calls', \FILE_IGNORE_NEW_LINES));
        foreach ($answers as $answer) {
            $this->assertStringContainsString(explode(' ', $answer, 2)[1], $output);
        }
    }

    /**
     * @return iterable<string, array{answers: list<string>, code: int, calls: list<string>}>
     */
    public static function provideAnswersOfComposer(): iterable
    {
        $install = 'composer install -d tools/a tool';

        yield 'every archive given' => ['answers' => ['0 Generating autoload files'], 'code' => 0, 'calls' => [$install]];
        yield 'refused once' => ['answers' => ['100 '.self::REFUSED, '0 Generating autoload files'], 'code' => 0, 'calls' => [$install, 'sleep 60', $install]];
        yield 'refused every time' => ['answers' => ['100 '.self::REFUSED, '100 '.self::REFUSED, '100 '.self::REFUSED], 'code' => 100, 'calls' => [$install, 'sleep 60', $install, 'sleep 120', $install]];
        yield 'packages that do not go together' => ['answers' => ['2 Your requirements could not be resolved to an installable set of packages.'], 'code' => 2, 'calls' => [$install]];
        yield 'an archive that is not there' => ['answers' => ['100 The "https://codeload.github.com/o/r/legacy.zip/0a" file could not be downloaded (HTTP/2 404 )'], 'code' => 100, 'calls' => [$install]];
    }

    /**
     * An installation started another way turns its job red on the first
     * refusal.
     */
    #[Test]
    public function test_every_job_installs_through_the_script(): void
    {
        $github = \dirname(__DIR__, 3).'/.github';
        $files = [...(glob($github.'/workflows/*.yml') ?: []), ...(glob($github.'/actions/*/action.yml') ?: [])];
        $this->assertContains($github.'/actions/setup-php-project/action.yml', $files);

        $direct = [];
        $through = 0;
        foreach ($files as $file) {
            foreach (file($file, \FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                if (1 === preg_match('/^(?!\s*#).*(?<![\w\/.-])composer (?:install|update|require|create-project)\b/', $line)) {
                    $direct[] = basename($file).':'.($index + 1).' '.trim($line);
                }
                $through += preg_match_all('/setup-php-project\/composer\.sh"? (?:install|update)\b/', $line);
            }
        }

        $this->assertSame([], $direct);
        $this->assertGreaterThan(10, $through);
    }

    /**
     * A pull request that changes the script alone starts what installs
     * through it: the last run answers for a commit that changes nothing
     * the workflow lists.
     */
    #[Test]
    public function test_a_workflow_that_lists_its_paths_lists_the_script(): void
    {
        $listing = [];
        foreach (glob(\dirname(__DIR__, 3).'/.github/workflows/*.yml') ?: [] as $file) {
            $workflow = (string) file_get_contents($file);
            if (1 !== preg_match('/^    paths:\n((?:      .*\n)+)/m', $workflow, $paths) || !str_contains($workflow, 'setup-php-project/composer.sh')) {
                continue;
            }

            $listing[] = basename($file);
            $this->assertStringContainsString("      - '.github/actions/setup-php-project/composer.sh'\n", $paths[1], $file);
        }

        $this->assertSame(['demo.yml'], $listing);
    }

    private function command(string $name, string $body): void
    {
        file_put_contents($this->root.'/bin/'.$name, "#!/usr/bin/env bash\n".$body."\n");
        chmod($this->root.'/bin/'.$name, 0o755);
    }
}
