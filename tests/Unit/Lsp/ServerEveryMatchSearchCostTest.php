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

namespace PHPRegex\Tests\Unit\Lsp;

use PHPRegex\LanguageServer\Protocol\Transport;
use PHPRegex\LanguageServer\Server;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Parser\Text\Path;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\SearchCostCause;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\TestUtils\FileUri;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The search cost of the functions that look for every match, published
 * as `regex lint` reports it: regex.lint.redos.search at the calls that run
 * their loop, which PHP retries after each empty match; nothing at a call
 * that stops at the first match.
 */
final class ServerEveryMatchSearchCostTest extends TestCase
{
    private const SEARCH = 'regex.lint.redos.search';

    /**
     * @var resource
     */
    private $output;

    /**
     * @var resource
     */
    private $input;

    private string $root;

    protected function setUp(): void
    {
        $output = fopen('php://memory', 'r+');
        $input = fopen('php://memory', 'r+');
        if (false === $output || false === $input) {
            self::fail('Unable to open an in-memory stream.');
        }

        $this->output = $output;
        $this->input = $input;

        $this->root = Path::fromHost(sys_get_temp_dir()).'/regex-parser-lsp-every-match-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0o700, true);
        file_put_contents($this->root.'/regex.json', '{"checks": {"redos": {"enabled": true, "threshold": "medium"}}}');
    }

    protected function tearDown(): void
    {
        fclose($this->output);
        fclose($this->input);

        foreach (scandir($this->root) ?: [] as $entry) {
            if (!\in_array($entry, ['.', '..'], true)) {
                unlink($this->root.'/'.$entry);
            }
        }
        rmdir($this->root);
    }

    /**
     * @param list<string> $messages
     */
    #[Test]
    #[DataProvider('provideCalls')]
    public function test_the_every_match_search_cost_is_published_where_the_call_loops(string $code, array $messages): void
    {
        $pattern = PcreInterpreter::pattern('/(?:a+\d)?/');
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1002, preg_match_all($pattern, $subject), 'Oracle: preg_match_all() stops before the end of the run.');
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: preg_match() goes on.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:a+\d)?/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry does not read the run.');

        $published = array_values(array_filter($this->diagnostics($code), static fn (array $diagnostic): bool => self::SEARCH === $diagnostic['code']));

        // The message, then the evidence, a line each.
        $lines = array_map(static fn (mixed $message): array => explode("\n", \is_string($message) ? $message : ''), array_column($published, 'message'));
        $this->assertSame($messages, array_map(static fn (array $message): string => $message[0], $lines));
        foreach ($published as $index => $diagnostic) {
            $this->assertSame(2, $diagnostic['severity'], 'A warning.');
            $this->assertContains('Attack: "a" x n.', $lines[$index]);
        }
    }

    /**
     * @return iterable<string, array{code: string, messages: list<string>}>
     */
    public static function provideCalls(): iterable
    {
        yield 'preg_match_all' => ['code' => "preg_match_all('/(?:a+\\d)?/', \$s);", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried())]];
        yield 'preg_split' => ['code' => "preg_split('/(?:a+\\d)?/', \$s);", 'messages' => [RedosVerdict::everyMatchMessage('preg_split', self::retried())]];
        yield 'preg_match' => ['code' => "preg_match('/(?:a+\\d)?/', \$s);", 'messages' => []];
        yield 'preg_match_all of a pattern whose loop is linear' => ['code' => "preg_match_all('/a/', \$s);", 'messages' => []];
        yield 'preg_replace bounded by a limit' => ['code' => "preg_replace('/(?:a+\\d)?/', '', \$s, 1);", 'messages' => []];
        yield 'a literal preg_match_all reads through a variable' => ['code' => "\$p = '/(?:a+\\d)?/';\npreg_match_all(\$p, \$s);", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried())]];
        yield 'a literal preg_match reads before preg_match_all' => ['code' => "function f(\$s) {\n\$p = '/(?:a+\\d)?/';\npreg_match(\$p, \$s);\npreg_match_all(\$p, \$s);\n}", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried())]];
        yield 'a literal two loops read' => ['code' => "function f(\$s) {\n\$p = '/(?:a+\\d)?/';\npreg_match_all(\$p, \$s);\npreg_split(\$p, \$s);\n}", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried()), RedosVerdict::everyMatchMessage('preg_split', self::retried())]];
        yield 'a variable given another literal after the loop that reads it' => ['code' => "function f(\$s) {\n\$p = '/(?:a+\\d)?/';\npreg_match_all(\$p, \$s);\n\$p = '/(?:b+\\d)?/';\npreg_match(\$p, \$s);\n}", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried())]];
        yield 'a variable a branch may give another literal' => ['code' => "function f(\$s, \$c) {\n\$p = '/(?:a+\\d)?/';\nif (\$c) { \$p = '/(?:b+\\d)?/'; }\npreg_match_all(\$p, \$s);\n}", 'messages' => []];
        yield 'a constant preg_match reads before preg_replace' => ['code' => "const P = '/(?:a+\\d)?/';\nfunction f(\$s) { preg_match(P, \$s); return preg_replace(P, '', \$s); }", 'messages' => [RedosVerdict::everyMatchMessage('preg_replace', self::retried())]];
        yield 'a RegexIterator splitting' => ['code' => "new RegexIterator(\$it, '/(?:a+\\d)?/', RegexIterator::SPLIT);", 'messages' => [RedosVerdict::everyMatchMessage('preg_split', self::retried())]];
        yield 'a RegexIterator matching' => ['code' => "new RegexIterator(\$it, '/(?:a+\\d)?/', RegexIterator::GET_MATCH);", 'messages' => []];
        yield 'nette/utils matchAll' => ['code' => "Nette\\Utils\\Strings::matchAll(\$s, '/(?:a+\\d)?/');", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried())]];
        // The loop a lazy matchAll() runs itself pays another cost, which
        // the server does not price.
        yield 'nette/utils lazy matchAll' => ['code' => "Nette\\Utils\\Strings::matchAll(\$s, '/(?:a+\\d)?/', lazy: true);", 'messages' => []];
        // The search of preg_match() from an offset adds nothing to it.
        yield 'preg_match given an offset' => ['code' => "preg_match('/(?:a+\\d)?/', \$s, \$m, 0, \$offset);", 'messages' => []];
        // preg_match_all() given an offset runs the loop the cost of which
        // stands for it.
        yield 'preg_match_all given an offset' => ['code' => "preg_match_all('/(?:a+\\d)?/', \$s, \$m, 0, \$offset);", 'messages' => [RedosVerdict::everyMatchMessage('preg_match_all', self::retried())]];
        yield 'a literal a lazy matchAll and preg_split read' => ['code' => "function f(\$s) {\n\$p = '/(?:a+\\d)?/';\nNette\\Utils\\Strings::matchAll(\$s, \$p, lazy: true);\npreg_split(\$p, \$s);\n}", 'messages' => [RedosVerdict::everyMatchMessage('preg_split', self::retried())]];
        yield 'a callback through Laravel\'s Str' => ['code' => "Illuminate\\Support\\Str::replaceMatches('/(?:a+\\d)?/', static fn (array \$m): string => '', \$s);", 'messages' => [RedosVerdict::everyMatchMessage('preg_replace_callback', self::retried())]];
    }

    /**
     * Each short match of "a*b|a" on a run of "a" is found after "a*b"
     * read the rest of the run: published at the call that loops, in the
     * words of short matches, and not at preg_match().
     */
    #[Test]
    public function test_the_every_match_search_cost_of_short_matches_is_published_where_the_call_loops(): void
    {
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1000, preg_match_all(PcreInterpreter::pattern('/a*b|a/'), $subject), 'Oracle: preg_match_all() reads the run in one match.');
        $attempt = PcreAttemptSteps::pinned('/a*b|a/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt does not read the run.');

        $published = array_values(array_filter($this->diagnostics("preg_match_all('/a*b|a/', \$s);"), static fn (array $diagnostic): bool => self::SEARCH === $diagnostic['code']));

        $this->assertCount(1, $published);
        $lines = explode("\n", \is_string($published[0]['message']) ? $published[0]['message'] : '');
        $this->assertSame(RedosVerdict::everyMatchMessage('preg_match_all', new RedosSearchCost(2, SearchCostCause::ShortMatch, '', 'a', '', false)), $lines[0]);
        $this->assertContains('Attack: "a" x n.', $lines);
        $this->assertSame(2, $published[0]['severity'], 'A warning.');

        $this->assertNotContains(self::SEARCH, array_column($this->diagnostics("preg_match('/a*b|a/', \$s);"), 'code'));
    }

    /**
     * preg_match() given an offset past the subject's start searches from
     * there, and preg_match_all() runs its loop from there: published as
     * `regex lint` reports them, the attack naming the offset, and not at
     * a call given the offset 0.
     */
    #[Test]
    public function test_the_search_cost_from_an_offset_is_published_where_the_call_is_given_one(): void
    {
        $search = PcreInterpreter::pattern('/^\s*|\s+$/');
        $spaces = '!'.str_repeat(' ', 1000).'!';
        $this->assertSame([1, 0], [preg_match($search, $spaces), preg_match($search, $spaces, $matches, 0, 1)], 'Oracle: only the search from the start matches.');
        $attempt = PcreAttemptSteps::pinned('/^\s*|\s+$/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $spaces, 251) - PcreAttemptSteps::steps($attempt, $spaces, 501), 'Oracle: an attempt past the start does not read the rest of the run.');
        $loop = PcreInterpreter::pattern('/\G\B(?:a+\d)?/');
        $run = 'b'.str_repeat('a', 1000);
        $this->assertSame([0, 1000], [preg_match_all($loop, $run), preg_match_all($loop, $run, $matches, 0, 1)], 'Oracle: only the loop from the offset goes on.');

        foreach ([
            "preg_match('/^\\s*|\\s+\$/', \$s, \$m, 0, \$offset);" => [PregFunctions::OFFSET_CALL, 'Attack: "!" . " " x n . "!", from offset 1.'],
            "preg_match_all('/\\G\\B(?:a+\\d)?/', \$s, \$m, 0, \$offset);" => [PregFunctions::OFFSET_LOOP, 'Attack: "0" . "a" x n, from offset 1.'],
        ] as $code => [$call, $attack]) {
            $published = array_values(array_filter($this->diagnostics($code), static fn (array $diagnostic): bool => self::SEARCH === $diagnostic['code']));
            $this->assertCount(1, $published, $code);
            $lines = explode("\n", \is_string($published[0]['message']) ? $published[0]['message'] : '');
            $this->assertStringStartsWith(PregFunctions::OFFSET_CALL === $call ? 'Quadratic search from an offset:' : 'Quadratic search after an empty match:', $lines[0], $code);
            $this->assertContains($attack, $lines, $code);
            $this->assertSame(2, $published[0]['severity'], 'A warning.');
        }

        $this->assertNotContains(self::SEARCH, array_column($this->diagnostics("preg_match('/^\\s*|\\s+\$/', \$s, \$m, 0, 0);"), 'code'));
    }

    /**
     * A pattern the Regex the server was started with ignores has no
     * search cost from an offset either, as it has no verdict.
     */
    #[Test]
    public function test_the_search_cost_from_an_offset_is_not_published_for_a_pattern_the_regex_ignores(): void
    {
        $code = "preg_match('/^\\s*|\\s+\$/', \$s, \$m, 0, \$offset);";
        $this->assertContains(self::SEARCH, array_column($this->diagnostics($code, Regex::create()), 'code'));

        $this->assertNotContains(self::SEARCH, array_column($this->diagnostics($code, Regex::create(['redos_ignored_patterns' => ['/^\\s*|\\s+$/']])), 'code'));
    }

    /**
     * A pattern whose attempt is not linear has no search cost of its own
     * loop: the call that looks for every match publishes its verdict, as
     * one that stops at the first match does, and nothing more.
     */
    #[Test]
    public function test_a_call_that_loops_publishes_the_verdict_of_a_pattern_whose_attempt_is_not_linear(): void
    {
        $this->assertFalse(@preg_match(PcreInterpreter::pattern('/(a+)+$/'), str_repeat('a', 30).'!'), 'Oracle: one attempt backtracks past the limit.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        foreach (["preg_match_all('/(a+)+\$/', \$s);", "preg_match('/(a+)+\$/', \$s);"] as $code) {
            $codes = array_column($this->diagnostics($code), 'code');

            $this->assertContains(RedosVerdict::ISSUE_ID, $codes, 'The verdict, at '.$code);
            $this->assertNotContains(self::SEARCH, $codes, 'No search cost, at '.$code);
        }
    }

    /**
     * The lint rule of the search cost turns it off.
     */
    #[Test]
    public function test_the_every_match_search_cost_is_turned_off_with_the_search_cost(): void
    {
        $this->assertContains(self::SEARCH, array_column($this->diagnostics("preg_match_all('/(?:a+\\d)?/', \$s);"), 'code'), 'control: published');

        file_put_contents($this->root.'/regex.json', '{"checks": {"redos": {"enabled": true, "threshold": "medium"}, "lint": {"rules": {"redos.search": false}}}}');

        $this->assertNotContains(self::SEARCH, array_column($this->diagnostics("preg_match_all('/(?:a+\\d)?/', \$s);"), 'code'));
    }

    /**
     * A cost paid by the retry after each empty match.
     */
    private static function retried(): RedosSearchCost
    {
        return new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false);
    }

    /**
     * @return list<array<mixed>>
     */
    private function diagnostics(string $code, ?Regex $regex = null): array
    {
        ftruncate($this->output, 0);
        rewind($this->output);
        ftruncate($this->input, 0);
        rewind($this->input);
        foreach ([
            ['id' => 1, 'method' => 'initialize', 'params' => ['rootUri' => FileUri::of($this->root)]],
            ['method' => 'initialized', 'params' => []],
            ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => FileUri::of($this->root.'/a.php'),
                'languageId' => 'php',
                'version' => 1,
                'text' => "<?php\n".$code."\n",
            ]]],
        ] as $message) {
            $json = (string) json_encode(['jsonrpc' => '2.0'] + $message);
            fwrite($this->input, 'Content-Length: '.\strlen($json)."\r\n\r\n".$json);
        }
        rewind($this->input);

        (new Server($regex, $this->input, transport: new Transport($this->output)))->run();

        rewind($this->output);
        $published = [];
        foreach (preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($this->output)) ?: [] as $body) {
            $message = json_decode($body, true);
            if (!\is_array($message) || 'textDocument/publishDiagnostics' !== ($message['method'] ?? null) || !\is_array($message['params'] ?? null)) {
                continue;
            }

            $diagnostics = $message['params']['diagnostics'] ?? [];
            $this->assertIsArray($diagnostics);
            foreach ($diagnostics as $diagnostic) {
                $this->assertIsArray($diagnostic);
                $published[] = $diagnostic;
            }
        }

        return $published;
    }
}
