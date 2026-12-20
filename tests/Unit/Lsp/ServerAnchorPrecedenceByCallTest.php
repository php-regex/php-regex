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
use PHPRegex\Parser\Text\Path;
use PHPRegex\Tests\TestUtils\FileUri;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The language server reports two alternatives anchored on one side each,
 * "^<|>$", where the call matches and not where it replaces or splits, as
 * `regex lint` does: one pattern, in one document, read by both kinds of
 * call, is judged for each, after an edit too, and when a constant of
 * another file holds it.
 */
final class ServerAnchorPrecedenceByCallTest extends TestCase
{
    private const ID = 'regex.lint.anchor.alternationPrecedence';

    private const DOCUMENT = "<?php\npreg_replace('/^<|>\$/', '', \$subject);\npreg_split('/^<|>\$/', \$subject);\npreg_match('/^<|>\$/', \$subject);\npreg_replace('/^<|>\$/', '', \$subject);\n";

    private const PATTERNS = <<<'CODE'
        <?php

        namespace App\Support;

        final class Patterns
        {
            public const STRIP = '/^<|>$/';

            public const TEST = '/^<|]$/';
        }
        CODE;

    private const CALLS = <<<'CODE'
        <?php

        namespace App\Http;

        use App\Support\Patterns;

        $stripped = preg_replace(Patterns::STRIP, '', $subject);
        $tested = preg_match(Patterns::TEST, $subject);
        CODE;

    /**
     * @var resource
     */
    private $output;

    /**
     * @var resource
     */
    private $input;

    private string $root;

    private ?Server $server = null;

    protected function setUp(): void
    {
        $output = fopen('php://memory', 'r+');
        $input = fopen('php://memory', 'r+');
        if (false === $output || false === $input) {
            self::fail('Unable to open an in-memory stream.');
        }

        $this->output = $output;
        $this->input = $input;

        $this->root = Path::fromHost(sys_get_temp_dir()).'/regex-parser-lsp-anchors-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/src', 0o700, true);
    }

    protected function tearDown(): void
    {
        fclose($this->output);
        fclose($this->input);

        self::remove($this->root);
    }

    #[Test]
    public function test_the_finding_speaks_on_the_call_that_matches_only(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: a test matches a subject opening
        // with "<" alone; a replacement strips both ends, a split cuts there.
        $this->assertSame(1, preg_match('/^<|>$/', '<abc'));
        $this->assertSame('a', preg_replace('/^<|>$/', '', '<a>'));
        $this->assertSame(['', 'a', ''], preg_split('/^<|>$/', '<a>'));

        $this->initialize();
        $this->send($this->didOpen($this->uri('a.php'), self::DOCUMENT));

        // Zero-based lines: preg_match() is on the fourth line.
        $this->assertSame([3], $this->linesOf($this->uri('a.php')));
    }

    /**
     * An edit inside a literal reads the document again in place: each
     * call keeps what it does with its pattern.
     */
    #[Test]
    public function test_an_edit_inside_a_literal_keeps_the_use_of_each_call(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the edited pattern still strips
        // both ends, and still matches a subject opening with "<" alone.
        $this->assertSame('a', preg_replace('/^<|]$/', '', '<a]'));
        $this->assertSame(1, preg_match('/^<|>$/', '<abc'));

        $this->initialize();
        $this->send($this->didOpen($this->uri('a.php'), self::DOCUMENT));
        // The findings read below are the ones published after the edit.
        $opened = $this->written();
        $this->send($this->didChange($this->uri('a.php'), "<?php\npreg_replace('/^<|]\$/', '', \$subject);\npreg_split('/^<|>\$/', \$subject);\npreg_match('/^<|>\$/', \$subject);\npreg_replace('/^<|>\$/', '', \$subject);\n"));

        $this->assertGreaterThan($opened, $this->written());
        $this->assertSame([3], $this->linesOf($this->uri('a.php'), $opened));
    }

    /**
     * A pattern another file writes, read through one of its constants,
     * is judged for the call that names it.
     */
    #[Test]
    public function test_a_pattern_of_another_file_is_judged_for_the_call_naming_it(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the replacement strips both ends;
        // the test matches a subject opening with "<" alone.
        $this->assertSame('a', preg_replace('/^<|>$/', '', '<a>'));
        $this->assertSame(1, preg_match('/^<|]$/', '<abc'));
        $this->write('src/Support/Patterns.php', self::PATTERNS);

        $this->initialize();
        $this->send($this->didOpen($this->uri('src/Http/Controller.php'), self::CALLS));

        // Zero-based lines: the preg_match() call is on the eighth line.
        $this->assertSame([7], $this->linesOf($this->uri('src/Http/Controller.php')));
    }

    /**
     * The code actions offered on each call answer the findings published
     * for that call only: none answers the anchor finding, which a quick fix
     * judging the pattern without its call would offer where the call
     * replaces or splits, and the same pattern gets the same actions
     * whatever the call does with it.
     */
    #[Test]
    public function test_the_code_actions_answer_only_the_findings_published_for_the_call(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: a test matches a subject opening
        // with a letter alone; a replacement strips both ends; without u,
        // \p{L} reads the two bytes of "é" one by one, and the second is no
        // letter.
        $this->assertSame(1, preg_match('/^\p{L}+|>$/', 'a-'));
        $this->assertSame('<b', preg_replace('/^\p{L}+|>$/', '', 'a<b>'));
        $this->assertSame(0, preg_match('/^\p{L}+$/', 'é'));
        $this->assertSame(1, preg_match('/^\p{L}+$/u', 'é'));

        $this->initialize();
        $this->send($this->didOpen($this->uri('a.php'), "<?php\npreg_replace('/^\\p{L}+|>\$/', '', \$subject);\npreg_split('/^\\p{L}+|>\$/', \$subject);\npreg_match('/^\\p{L}+|>\$/', \$subject);\n"));
        $published = $this->published($this->uri('a.php'));

        $titles = [];
        foreach ([1, 2, 3] as $line) {
            $diagnostics = array_values(array_filter($published, static fn (array $diagnostic): bool => \is_array($diagnostic['range'] ?? null) && \is_array($diagnostic['range']['start'] ?? null) && $line === ($diagnostic['range']['start']['line'] ?? null)));
            $codes = array_map(static fn (array $diagnostic): mixed => $diagnostic['code'] ?? null, $diagnostics);
            $this->assertSame(3 === $line, \in_array(self::ID, $codes, true), 'Line '.$line.' is published the anchor finding where the call matches only.');
            $this->assertContains('regex.lint.unicode.propertyWithoutU', $codes, 'Line '.$line.' is published the Unicode finding whatever the call.');

            $titles[$line] = [];
            foreach ($this->codeActions($this->uri('a.php'), 10 + $line, $line, $diagnostics) as $action) {
                $this->assertIsArray($action);
                foreach (\is_array($action['diagnostics'] ?? null) ? $action['diagnostics'] : [] as $answered) {
                    $this->assertIsArray($answered);
                    $this->assertNotSame(self::ID, $answered['code'] ?? null, 'No action of line '.$line.' answers the anchor finding.');
                    $this->assertContains($answered['code'] ?? null, $codes, 'An action of line '.$line.' answers a finding published there.');
                }
                $titles[$line][] = $action['title'] ?? null;
            }
        }

        $this->assertContains('Add /u flag for Unicode support', $titles[3], 'The test is offered the Unicode quick fix.');
        $this->assertSame($titles[3], $titles[1], 'A replacement of the pattern is offered what a test of it is.');
        $this->assertSame($titles[3], $titles[2], 'A split of the pattern is offered what a test of it is.');
    }

    /**
     * The diagnostics last published for a document.
     *
     * @return list<array<mixed>>
     */
    private function published(string $uri): array
    {
        rewind($this->output);
        $published = null;
        foreach (preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($this->output)) ?: [] as $body) {
            $message = json_decode($body, true);
            if (\is_array($message) && 'textDocument/publishDiagnostics' === ($message['method'] ?? null) && \is_array($message['params'] ?? null)
                && $uri === ($message['params']['uri'] ?? null) && \is_array($message['params']['diagnostics'] ?? null)) {
                $published = $message['params']['diagnostics'];
            }
        }
        $this->assertIsArray($published, 'The server published no diagnostics for '.$uri.'.');

        $diagnostics = [];
        foreach ($published as $diagnostic) {
            $this->assertIsArray($diagnostic);
            $diagnostics[] = $diagnostic;
        }

        return $diagnostics;
    }

    /**
     * The code actions the server answers for a whole line of the
     * document, the client sending the diagnostics given.
     *
     * @param list<array<mixed>> $diagnostics
     *
     * @return list<mixed>
     */
    private function codeActions(string $uri, int $id, int $line, array $diagnostics): array
    {
        $from = $this->written();
        $this->send(['id' => $id, 'method' => 'textDocument/codeAction', 'params' => [
            'textDocument' => ['uri' => $uri],
            'range' => ['start' => ['line' => $line, 'character' => 0], 'end' => ['line' => $line, 'character' => 80]],
            'context' => ['diagnostics' => $diagnostics],
        ]]);

        fseek($this->output, $from);
        foreach (preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($this->output)) ?: [] as $body) {
            $message = json_decode($body, true);
            if (\is_array($message) && $id === ($message['id'] ?? null)) {
                $this->assertIsArray($message['result'] ?? null, 'The server answers the code action request.');

                return array_values($message['result']);
            }
        }

        self::fail('The server did not answer the code action request '.$id.'.');
    }

    private function initialize(): void
    {
        $this->server = new Server(null, $this->input, transport: new Transport($this->output));
        $this->send(
            ['id' => 1, 'method' => 'initialize', 'params' => ['rootUri' => FileUri::of($this->root)]],
            ['method' => 'initialized', 'params' => []],
        );
    }

    /**
     * Hands the server the messages and lets it read them: the input
     * stream is written past what it has read.
     *
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): void
    {
        $this->assertInstanceOf(Server::class, $this->server);

        $start = ftell($this->input);
        foreach ($messages as $message) {
            $json = (string) json_encode(['jsonrpc' => '2.0'] + $message);
            fwrite($this->input, 'Content-Length: '.\strlen($json)."\r\n\r\n".$json);
        }
        fseek($this->input, (int) $start);

        $this->server->run();
    }

    /**
     * @return array<string, mixed>
     */
    private function didOpen(string $uri, string $text): array
    {
        return ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
            'uri' => $uri,
            'languageId' => 'php',
            'version' => 1,
            'text' => $text,
        ]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function didChange(string $uri, string $text): array
    {
        return ['method' => 'textDocument/didChange', 'params' => [
            'textDocument' => ['uri' => $uri, 'version' => 2],
            'contentChanges' => [['text' => $text]],
        ]];
    }

    /**
     * The bytes the server has written so far.
     */
    private function written(): int
    {
        $stat = fstat($this->output);

        return false === $stat ? 0 : $stat['size'];
    }

    private function uri(string $relative): string
    {
        return FileUri::of($this->root.'/'.$relative);
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root.'/'.$relative;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0o700, true);
        }
        file_put_contents($path, $content);
    }

    /**
     * The zero-based lines of the findings of the rule last published for
     * a document, in order, read from the byte $from of the output on.
     *
     * @return list<int>
     */
    private function linesOf(string $uri, int $from = 0): array
    {
        fseek($this->output, $from);
        $published = null;
        foreach (preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($this->output)) ?: [] as $body) {
            $message = json_decode($body, true);
            if (\is_array($message) && 'textDocument/publishDiagnostics' === ($message['method'] ?? null) && \is_array($message['params'] ?? null)
                && $uri === ($message['params']['uri'] ?? null) && \is_array($message['params']['diagnostics'] ?? null)) {
                $published = $message['params']['diagnostics'];
            }
        }
        $this->assertIsArray($published, 'The server published no diagnostics for '.$uri.'.');

        $lines = [];
        foreach ($published as $diagnostic) {
            $this->assertIsArray($diagnostic);
            if (self::ID !== ($diagnostic['code'] ?? null)) {
                continue;
            }
            $this->assertIsArray($diagnostic['range'] ?? null);
            $this->assertIsArray($diagnostic['range']['start'] ?? null);
            $line = $diagnostic['range']['start']['line'] ?? null;
            $this->assertIsInt($line);
            $lines[] = $line;
        }
        sort($lines);

        return $lines;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ('.' !== $entry && '..' !== $entry) {
                    self::remove($path.'/'.$entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
