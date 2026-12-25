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
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What bin/ci-answer says when GitHub or origin does not answer it, run in a
 * scratch checkout with a "gh" of its own: a refusal read as "no run" would
 * be taken for the change, and the workflow run again for nothing.
 */
// The scripts under bin/ are bash scripts, started without a shell.
#[RequiresOperatingSystem('Linux|Darwin')]
final class CiAnswerRefusalsTest extends TestCase
{
    /**
     * Answers what the script asks, each answer as its --jq would leave it.
     */
    private const GH = <<<'BASH'
        #!/usr/bin/env bash
        case "$*" in
            'run list'*"--commit $GH_REFUSES "*) exit 1 ;;
            'run list --workflow '"$GH_KNOWS_NOT "*)
                echo "HTTP 404: workflow $GH_KNOWS_NOT not found on the default branch (https://api.github.com/repos/o/r/actions/workflows/$GH_KNOWS_NOT)" >&2
                exit 1 ;;
            'run list'*) printf '%s' "$GH_RUN" ;;
            *'/pulls '*)
                [ "$GH_REFUSES" != pulls ] || exit 1
                [ -z "$GH_UNKNOWN" ] || { printf '{"message":"No commit found for SHA: %s","status":"422"}' "$GH_UNKNOWN"; exit 1; }
                printf '%s' "$GH_PULL" ;;
            *) exit 0 ;;
        esac
        BASH;

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/php-regex-answer-'.bin2hex(random_bytes(6));
        $this->write('bin/gh', self::GH);
        chmod($this->root.'/bin/gh', 0o755);
        $this->write('checkout/.github/workflows/ci.yml', "on:\n  pull_request:\n    paths:\n      - 'src/**'\n");
        $this->git('init', '-q', '-b', '2.x');
        $this->commit('Add the workflow');
        $this->write('checkout/src/a.php', "<?php\n");
        $this->commit('Add a file (#7)');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    #[Test]
    public function test_a_pull_request_github_does_not_name_is_said(): void
    {
        $sha = $this->git('rev-parse', '--short', 'HEAD');

        [$answer, $said] = $this->answer(['GH_REFUSES' => 'pulls']);

        $this->assertSame("unread $sha src/a.php\n", $answer);
        $this->assertSame("ci-answer: the pull request $sha came from could not be read from GitHub, so no pull request run answers for it\n", $said);
    }

    #[Test]
    public function test_a_commit_of_no_pull_request_says_nothing(): void
    {
        [$answer, $said] = $this->answer([]);

        $this->assertSame('unread '.$this->git('rev-parse', '--short', 'HEAD')." src/a.php\n", $answer);
        $this->assertSame('', $said);
    }

    #[Test]
    public function test_a_head_origin_does_not_give_is_said(): void
    {
        $sha = $this->git('rev-parse', '--short', 'HEAD');

        [$answer, $said] = $this->answer(['GH_PULL' => '7 '.str_repeat('a', 40)]);

        $this->assertSame("unread $sha src/a.php\n", $answer);
        $this->assertSame("ci-answer: the head of pull request #7, which $sha came from, could not be fetched from origin, so no pull request run answers for it\n", $said);
    }

    /**
     * GitHub knows nothing of a commit that was never pushed, and says so
     * with an error: there is no pull request to name, and nothing it
     * would not give.
     */
    #[Test]
    public function test_a_commit_github_does_not_hold_says_nothing(): void
    {
        [$answer, $said] = $this->answer(['GH_UNKNOWN' => $this->git('rev-parse', 'HEAD')]);

        $this->assertSame('unread '.$this->git('rev-parse', '--short', 'HEAD')." src/a.php\n", $answer);
        $this->assertSame('', $said);
    }

    /**
     * A workflow the default branch does not hold has no run to list, and
     * GitHub says so with an error: nothing answers for a name no commit
     * holds, and a workflow not merged yet answers for no file it reads.
     */
    #[Test]
    public function test_a_workflow_github_does_not_know_has_no_run(): void
    {
        [$answer, $said] = $this->answer(['GH_KNOWS_NOT' => 'nosuch.yml'], 'nosuch.yml');
        $this->assertSame("none 1\n", $answer);
        $this->assertSame('', $said);

        [$answer, $said] = $this->answer(['GH_KNOWS_NOT' => 'ci.yml']);
        $this->assertSame('unread '.$this->git('rev-parse', '--short', 'HEAD')." src/a.php\n", $answer);
        $this->assertSame('', $said);
    }

    /**
     * A run may have failed on the commit whose runs GitHub does not list:
     * the walk stops there, and the green run of an older commit does not
     * answer in its place.
     */
    #[Test]
    public function test_no_older_run_answers_for_a_commit_whose_runs_are_not_listed(): void
    {
        $this->write('checkout/notes.txt', "Read by no workflow.\n");
        $this->commit('Add a note');
        $before = $this->git('rev-parse', '--short', 'HEAD^');

        [$answer] = $this->answer(['GH_RUN' => 'completed success', 'GH_REFUSES' => $this->git('rev-parse', 'HEAD^')]);
        $this->assertSame('run '.$this->git('rev-parse', '--short', 'HEAD').' '.$this->git('rev-parse', '--short', 'HEAD')." completed success\n", $answer);

        [$answer, $said] = $this->answer(['GH_REFUSES' => $this->git('rev-parse', 'HEAD^')]);
        $this->assertSame("refused $before\n", $answer);
        $this->assertSame('', $said);

        [$answer] = $this->answer(['GH_RUN' => 'completed success', 'GH_REFUSES' => $this->git('rev-parse', 'HEAD')]);
        $this->assertSame('refused '.$this->git('rev-parse', '--short', 'HEAD')."\n", $answer);
    }

    /**
     * The release waits on it, and names the workflow and the commit.
     */
    #[Test]
    public function test_the_release_says_which_runs_are_not_listed(): void
    {
        $sha = $this->git('rev-parse', 'HEAD');
        $this->write('checkout/src/Toolkit/Regex.php', "<?php\n");

        [$code, , $said] = $this->execute([\dirname(__DIR__, 3).'/bin/release', '--dry-run', '--root', $this->root.'/checkout', '2.0.0-RC9'], self::github(['GH_REFUSES' => $sha]));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('  - Whether ci.yml passed on '.$this->git('rev-parse', '--short', 'HEAD')." is unknown: GitHub did not list its runs.\n", $said);
    }

    /**
     * The head of a squashed pull request is fetched when the checkout does
     * not hold it: its objects, and nothing a later command reads.
     */
    #[Test]
    public function test_fetching_a_head_moves_nothing_in_the_checkout(): void
    {
        $this->git('clone', '-q', '--bare', '.', '../origin.git');
        $this->git('--git-dir', '../origin.git', 'update-ref', 'refs/pull/7/head', $head = $this->squashedElsewhere());
        $this->git('remote', 'add', 'origin', '../origin.git');
        // As a checkout that follows the heads of pull requests maps them.
        $this->git('config', '--add', 'remote.origin.fetch', '+refs/pull/*/head:refs/remotes/origin/pr/*');
        $refs = $this->git('for-each-ref');

        [$answer, $said] = $this->answer(['GH_PULL' => '7 '.$head]);

        $this->assertSame('unread '.$this->git('rev-parse', '--short', 'HEAD')." src/a.php\n", $answer);
        $this->assertSame('', $said);
        $this->assertSame('commit', $this->git('cat-file', '-t', $head));
        $this->assertSame($refs, $this->git('for-each-ref'));
        $this->assertFileDoesNotExist($this->root.'/checkout/.git/FETCH_HEAD');
    }

    /**
     * A commit the checkout does not hold, made in origin.
     */
    private function squashedElsewhere(): string
    {
        $origin = ['--git-dir', '../origin.git'];

        return $this->git(...$origin, ...['commit-tree', '-m', 'Add a file', '-p', $this->git('rev-parse', 'HEAD^'), $this->git('rev-parse', 'HEAD^{tree}')]);
    }

    /**
     * @param array<string, string> $github what the "gh" of the test refuses or answers
     *
     * @return array{string, string} what the script printed, and what it said on the error output
     */
    private function answer(array $github, string $workflow = 'ci.yml'): array
    {
        [$code, $answer, $said] = $this->execute([\dirname(__DIR__, 3).'/bin/ci-answer', '--root', $this->root.'/checkout', $workflow], self::github($github));
        $this->assertSame(0, $code, $said);

        return [$answer, $said];
    }

    /**
     * What the "gh" of the test reads: a refusal names "pulls", or the
     * commit whose runs it does not list.
     *
     * @param array<string, string> $github
     *
     * @return array<string, string>
     */
    private static function github(array $github): array
    {
        return $github + ['GH_REFUSES' => 'nothing', 'GH_KNOWS_NOT' => 'nothing', 'GH_UNKNOWN' => '', 'GH_RUN' => '', 'GH_PULL' => ''];
    }

    private function commit(string $message): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '--no-gpg-sign', '-m', $message);
    }

    private function git(string ...$arguments): string
    {
        [$code, $output, $said] = $this->execute(['git', ...array_values($arguments)], []);
        $this->assertSame(0, $code, $said);

        return trim($output);
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     *
     * @return array{int, string, string} the exit code, the standard output, the standard error
     */
    private function execute(array $command, array $environment): array
    {
        foreach (['NAME' => 'Someone', 'EMAIL' => 'someone@example.org'] as $key => $value) {
            $environment['GIT_AUTHOR_'.$key] = $environment['GIT_COMMITTER_'.$key] = $value;
        }
        $environment += [
            'PATH' => $this->root.'/bin:'.getenv('PATH'),
            'HOME' => $this->root,
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
        ];

        $process = proc_open($command, ProcessPipes::descriptors(), $pipes, $this->root.'/checkout', $environment);
        $this->assertIsResource($process);
        [$output, $said] = ProcessPipes::drain($pipes);
        array_map(fclose(...), $pipes);

        return [proc_close($process), $output, $said];
    }

    private function write(string $path, string $content): void
    {
        $file = $this->root.'/'.$path;
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0o777, true);
        }
        file_put_contents($file, $content);
    }
}
