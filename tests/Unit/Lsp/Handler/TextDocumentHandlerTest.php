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

namespace PHPRegex\Tests\Unit\Lsp\Handler;

use PHPRegex\LanguageServer\Document\DocumentManager;
use PHPRegex\LanguageServer\Document\RegexFinder;
use PHPRegex\LanguageServer\Handler\TextDocumentHandler;
use PHPRegex\LanguageServer\Protocol\Message;
use PHPRegex\LanguageServer\Protocol\Transport;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TextDocumentHandlerTest extends TestCase
{
    private DocumentManager $documents;

    protected function setUp(): void
    {
        $this->documents = new DocumentManager(new RegexFinder());
    }

    /**
     * The versions a "@regex-target" marker keeps are judged with the
     * server's options, its locale included, by one Regex per version kept,
     * whichever marker asks for it.
     */
    #[Test]
    public function test_a_marker_keeps_the_options_of_the_server_and_one_regex_per_version(): void
    {
        $regex = Regex::create(['cache' => null, 'max_nesting_depth' => 64, 'locale' => 'C']);
        $target = ProjectTarget::fromSources(['composer.json' => '8.2'], [], null, [], ['regex.json' => 'C']);
        $handler = new TextDocumentHandler(new Transport(), $this->documents, $regex->withTarget($target->target()), judged: $target->judgedRange($regex->parser()));
        $regexFor = new \ReflectionMethod($handler, 'regexFor');

        $narrowed = $regexFor->invoke($handler, TargetConstraint::phpFrom(80205, null));
        $this->assertInstanceOf(Regex::class, $narrowed);
        $this->assertSame(80205, $narrowed->target()->phpVersionId);
        $this->assertSame('C', $narrowed->target()->locale);
        $this->assertSame(64, (new \ReflectionProperty($narrowed->parser(), 'maxNestingDepth'))->getValue($narrowed->parser()));
        $this->assertSame($narrowed, $regexFor->invoke($handler, TargetConstraint::phpFrom(80205, 80250)));
    }

    /**
     * @return iterable<string, array{pattern: string, code: string}>
     */
    public static function provideUnparsablePatterns(): iterable
    {
        yield 'parser error' => ['pattern' => '/a(/', 'code' => 'regex.group.unclosed'];
        yield 'lexer error' => ['pattern' => '/(*scs:(/', 'code' => 'regex.groupList.itemExpected'];
    }

    #[Test]
    #[DataProvider('provideUnparsablePatterns')]
    public function test_a_pattern_that_fails_to_parse_is_published_with_its_error_code(string $pattern, string $code): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        // A substring scan is read from PCRE2 10.45: judged for 10.49.
        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'pcre_version' => '10.49'])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///a.php', 'text' => "<?php\npreg_match('".$pattern."', \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);

        $this->assertSame('textDocument/publishDiagnostics', $payload['method'] ?? null);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $this->assertIsArray($diagnostics[0] ?? null);
        $this->assertSame($code, $diagnostics[0]['code'] ?? null);
    }

    /**
     * The hover explains a pattern for the target the server judges it for:
     * "\w" under u takes a non-spacing mark from PCRE2 10.43 (php:8.3-cli,
     * PCRE2 10.42: "/^\w$/u" does not match "\u{301}"; php:8.4-cli, 10.44,
     * does).
     */
    #[Test]
    public function test_hovering_a_pattern_explains_it_for_the_target_of_the_server(): void
    {
        foreach (['10.42' => 'or an underscore', '10.44' => 'a non-spacing mark (\p{Mn})'] as $release => $reading) {
            $stream = fopen('php://memory', 'w+');
            $this->assertIsResource($stream);
            $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $release]));
            $this->documents->open('file:///a.php', "<?php\npreg_match('/\\w/u', \$s);\n");

            $handler->hover(new Message(
                jsonrpc: '2.0',
                method: 'textDocument/hover',
                id: 1,
                params: ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => 1, 'character' => 13]],
            ));

            rewind($stream);
            $written = (string) stream_get_contents($stream);
            $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
            $this->assertIsArray($payload);
            $result = $payload['result'] ?? null;
            $this->assertIsArray($result);
            $contents = $result['contents'] ?? null;
            $this->assertIsArray($contents);
            $this->assertIsString($contents['value'] ?? null);
            $this->assertStringContainsString($reading, (string) $contents['value'], $release);
            $this->assertStringNotContainsString('from PCRE2 10.43', (string) $contents['value'], $release);
        }
    }

    /**
     * Hovering a pattern past a limit says it was not analyzed, not that it
     * holds an error.
     */
    #[Test]
    public function test_hovering_a_pattern_past_a_limit_says_it_was_not_analyzed(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'max_nesting_depth' => 3]));
        $this->documents->open('file:///a.php', "<?php\npreg_match('/((((a))))/', \$s);\n");

        $handler->hover(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/hover',
            id: 1,
            params: ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => 1, 'character' => 15]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $result = $payload['result'] ?? null;
        $this->assertIsArray($result);
        $contents = $result['contents'] ?? null;
        $this->assertIsArray($contents);
        $this->assertSame("**Not analyzed**\n\nNesting limit of 3 exceeded\\.", $contents['value'] ?? null);
    }

    /**
     * The hover is markdown, and the pattern and its explanation are text
     * of the file: each stands in a code fence longer than any run of
     * backticks it holds, so that a line "```" of the pattern does not close
     * its fence and a link written in a comment is not drawn as one.
     */
    #[Test]
    public function test_hovering_a_pattern_quotes_its_text_inside_fences_it_cannot_close(): void
    {
        $pattern = "~a\n```\nb # [y](https://e.vil/)\n~x";
        // The engine reads the line of backticks as three literals and the rest of the line as a comment.
        $this->assertSame(1, preg_match($pattern, 'a```b', $match));
        $this->assertSame(['a```b'], $match);

        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]));
        $this->documents->open('file:///a.php', "<?php\npreg_match(\"~a\\n```\\nb # [y](https://e.vil/)\\n~x\", \$s);\n");

        $handler->hover(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/hover',
            id: 1,
            params: ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => 1, 'character' => 14]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $result = $payload['result'] ?? null;
        $this->assertIsArray($result);
        $contents = $result['contents'] ?? null;
        $this->assertIsArray($contents);
        $this->assertSame(
            "**Regex Pattern**\n\n````\n{$pattern}\n````\n\n**Explanation**\n\n```text\nRegex matches (with flags: x)\n  'a'\n  '`'\n  '`'\n  '`'\n  'b'\n  Comment: '# [y](https://e.vil/)\\n'\n```",
            $contents['value'] ?? null,
        );
    }

    /**
     * The error of a hovered pattern quotes the pattern, and the hover is
     * markdown: the quote is escaped, so a link written in it is drawn as
     * its text.
     */
    #[Test]
    public function test_hovering_a_pattern_quotes_its_error_as_written(): void
    {
        $pattern = '~(?C{[x](https://e.vil/) <img src=x> `a`~';
        // The engine refuses the callout string, which its delimiter never closes.
        $this->assertFalse(EngineProbe::compiles($pattern));
        $this->assertStringContainsString('missing terminating delimiter for callout', (string) EngineProbe::warning($pattern));

        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]));
        $this->documents->open('file:///a.php', "<?php\npreg_match('{$pattern}', \$s);\n");

        $handler->hover(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/hover',
            id: 1,
            params: ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => 1, 'character' => 14]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame(
            ['contents' => ['kind' => 'markdown', 'value' => "**Regex Error**\n\nInvalid callout argument\\: {\\[x\\]\\(https\\://e\\.vil/ at position 3\\: the callout string is not closed by its delimiter\\."]],
            $payload['result'] ?? null,
        );
    }

    /**
     * Hovering a pattern that does not parse, or that the lexer refuses,
     * says its error; hovering outside every pattern answers nothing.
     */
    #[Test]
    public function test_hovering_answers_the_error_of_a_pattern_and_nothing_outside_one(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]));
        $this->documents->open('file:///a.php', "<?php\npreg_match('/a(/', \$s);\npreg_match('/\\c/', \$s);\n");

        foreach ([1 => [1, 14], 2 => [1, 2], 3 => [2, 13]] as $id => [$line, $character]) {
            $handler->hover(new Message(
                jsonrpc: '2.0',
                method: 'textDocument/hover',
                id: $id,
                params: ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => $line, 'character' => $character]],
            ));
        }

        rewind($stream);
        $frames = preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($stream), -1, \PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($frames);
        $this->assertSame([
            ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['contents' => ['kind' => 'markdown', 'value' => "**Regex Error**\n\nExpected \\) at end of input \\(found eof\\)\\."]]],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => null],
            ['jsonrpc' => '2.0', 'id' => 3, 'result' => ['contents' => ['kind' => 'markdown', 'value' => "**Regex Error**\n\n\\\\c must be followed by a character it can read\\."]]],
        ], array_map(static fn (string $frame): mixed => json_decode($frame, true, 512, \JSON_THROW_ON_ERROR), $frames));
    }

    /**
     * A pattern holding bytes that are no UTF-8, a JPEG signature read as
     * bytes, is hovered and diagnosed: the protocol speaks JSON, which holds
     * UTF-8 only, so each such byte is spelled \xHH, in the hover and in a
     * diagnostic quoting it.
     */
    #[Test]
    public function test_a_pattern_holding_bytes_that_are_no_utf8_is_hovered_and_diagnosed(): void
    {
        // The engine reads both patterns as bytes and refuses them as
        // UTF-8; the group around "\xFF" changes no match.
        $this->assertSame(1, preg_match("/^\xff\xd8\xff(?:\xe0|\xe1)/", "\xff\xd8\xff\xe1"));
        $this->assertStringContainsString('UTF-8 error', (string) EngineProbe::warning("/^\xff\xd8\xff(?:\xe0|\xe1)/u"));
        $this->assertStringContainsString('UTF-8 error', (string) EngineProbe::warning("/(?:\xff)/u"));
        foreach (['', "\xff", "a\xff", "\xfe", "\xff\xff"] as $subject) {
            $this->assertSame([preg_match("/\xff/", $subject, $plain, \PREG_OFFSET_CAPTURE), $plain], [preg_match("/(?:\xff)/", $subject, $grouped, \PREG_OFFSET_CAPTURE), $grouped], bin2hex($subject));
        }

        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]));
        $handler->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///a.php', 'text' => "<?php\npreg_match(\"/^\\xff\\xd8\\xff(?:\\xe0|\\xe1)/\", \$s);\npreg_match(\"/(?:\\xff)/\", \$s);\n"]],
        ));
        $handler->hover(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/hover',
            id: 1,
            params: ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => 1, 'character' => 14]],
        ));

        rewind($stream);
        $frames = preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($stream), -1, \PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($frames);
        $this->assertCount(2, $frames);
        [$push, $hover] = array_map(static fn (string $frame): mixed => json_decode($frame, true, 512, \JSON_THROW_ON_ERROR), $frames);
        $this->assertIsArray($push);
        $this->assertIsArray($hover);

        $messages = array_column(JsonContract::asArray(JsonContract::asArray($push['params'] ?? null)['diagnostics'] ?? null), 'message');
        $this->assertContains('Redundant non-capturing group "(?:\xFF)" at offset 0; it can be removed without changing behavior.', $messages);

        $value = JsonContract::asArray(JsonContract::asArray($hover['result'] ?? null)['contents'] ?? null)['value'] ?? null;
        $this->assertIsString($value);
        $this->assertStringContainsString("```\n/^\\xFF\\xD8\\xFF(?:\\xE0|\\xE1)/\n```", (string) $value);
    }

    /**
     * A hover request without a document or a position is answered with
     * nothing, as a completion or a code action request is: a request is
     * always answered. A notification never is.
     */
    #[Test]
    public function test_a_hover_request_without_a_document_or_a_position_is_answered_with_nothing(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]));
        $this->documents->open('file:///a.php', "<?php\npreg_match('/a/', \$s);\n");

        foreach ([
            [1, ['textDocument' => ['uri' => 'file:///a.php']]],
            [2, ['position' => ['line' => 1, 'character' => 13]]],
            [3, ['textDocument' => ['uri' => 'file:///a.php'], 'position' => 'here']],
            [null, ['textDocument' => ['uri' => 'file:///a.php'], 'position' => ['line' => 1, 'character' => 13]]],
            [null, []],
        ] as [$id, $params]) {
            $handler->hover(new Message(jsonrpc: '2.0', method: 'textDocument/hover', id: $id, params: $params));
        }

        rewind($stream);
        $frames = preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($stream), -1, \PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($frames);
        $this->assertSame([
            ['jsonrpc' => '2.0', 'id' => 1, 'result' => null],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => null],
            ['jsonrpc' => '2.0', 'id' => 3, 'error' => ['code' => -32602, 'message' => 'Invalid params: "position" must be a position, {"line": n, "character": n}.']],
        ], array_map(static fn (string $frame): mixed => json_decode($frame, true, 512, \JSON_THROW_ON_ERROR), $frames));
    }

    /**
     * A limit of the library is no error in the pattern: the editor shows
     * it as a warning — the severity `regex lint` reports for the same
     * "Not analyzed" outcome — never as an error.
     */
    #[Test]
    public function test_a_pattern_past_a_limit_is_published_as_not_analyzed(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'max_nesting_depth' => 3])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///a.php', 'text' => "<?php\npreg_match('/((((a))))/', \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $this->assertCount(1, $diagnostics);
        $this->assertIsArray($diagnostics[0]);
        $this->assertSame('regex.nesting.tooDeep', $diagnostics[0]['code'] ?? null);
        $this->assertSame(2, $diagnostics[0]['severity'] ?? null, 'Warning, as `regex lint` reports it, never an Error.');
        $this->assertIsString($diagnostics[0]['message'] ?? null);
        $this->assertStringStartsWith('Not analyzed: ', $diagnostics[0]['message']);
        $this->assertStringContainsString('Nesting limit of 3 exceeded', (string) $diagnostics[0]['message']);
    }

    /**
     * A pattern that parses yet fails validation is published with the
     * validator's error, and no lint issue beside it.
     *
     * @return iterable<string, array{pattern: string, code: string, character: int}>
     */
    public static function provideInvalidPatterns(): iterable
    {
        // "preg_match('/" is 13 characters: the body starts at 13.
        yield 'unbounded lookbehind' => ['pattern' => '/(?<=a+)b/', 'code' => 'regex.lookbehind.unbounded', 'character' => 13];
        yield 'reference to a missing name' => ['pattern' => '/\\k<n>/', 'code' => 'regex.backref.missingNamedGroup', 'character' => 16];
    }

    #[Test]
    #[DataProvider('provideInvalidPatterns')]
    public function test_a_pattern_that_fails_validation_is_published_with_its_error_code(string $pattern, string $code, int $character): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'pcre_version' => '10.49'])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///c.php', 'text' => "<?php\npreg_match('".$pattern."', \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $this->assertCount(1, $diagnostics);
        $this->assertIsArray($diagnostics[0]);
        $this->assertSame($code, $diagnostics[0]['code'] ?? null);
        $range = $diagnostics[0]['range'] ?? null;
        $this->assertIsArray($range);
        $this->assertSame(['line' => 1, 'character' => $character], $range['start'] ?? null);
    }

    /**
     * The fix the validation names reads on the line under the error, once:
     * a near miss the message already suggests is not repeated.
     *
     * @return iterable<string, array{pattern: string, message: string}>
     */
    public static function provideMistakesWithAFix(): iterable
    {
        yield 'parse error' => ['pattern' => '/[abc/', 'message' => "Unclosed character class \"]\" at end of input.\nClose the class with \"]\", or write \"\\[\" to match a literal \"[\"."];
        yield 'validation error' => ['pattern' => '/a{2,1}/', 'message' => "Invalid quantifier range \"{2,1}\": min > max.\nWrite the smaller count first: \"{1,2}\"."];
        yield 'near miss already suggested' => ['pattern' => '/(?<name>a)\\k<nam>/', 'message' => 'Backreference to non-existent named group: "nam". Did you mean: name?'];
    }

    #[Test]
    #[DataProvider('provideMistakesWithAFix')]
    public function test_an_invalid_pattern_is_published_with_its_fix(string $pattern, string $message): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'pcre_version' => '10.49'])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///fix.php', 'text' => "<?php\npreg_match('".$pattern."', \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $this->assertCount(1, $diagnostics);
        $this->assertIsArray($diagnostics[0]);
        $this->assertSame($message, $diagnostics[0]['message'] ?? null);
    }

    /**
     * Offsets count from the pattern body: the diagnostic starts on the
     * character at fault, past the quote and the opening delimiter.
     */
    #[Test]
    public function test_a_diagnostic_starts_on_the_character_at_fault(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'pcre_version' => '10.49'])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///b.php', 'text' => "<?php\npreg_match('/ab)/', \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $this->assertIsArray($diagnostics[0] ?? null);

        // "preg_match('" is 12 characters: the "/" is at 12 and the body
        // starts at 13. PCRE2 10.49 reports the ")" past it, at offset 3.
        $this->assertSame('regex.group.unmatchedClose', $diagnostics[0]['code'] ?? null);
        $range = $diagnostics[0]['range'] ?? null;
        $this->assertIsArray($range);
        $this->assertSame(['line' => 1, 'character' => 16], $range['start'] ?? null);
        // The range ends with the pattern, at the closing quote.
        $this->assertSame(['line' => 1, 'character' => 17], $range['end'] ?? null);
    }

    /**
     * What the editor underlines, read back from the line in UTF-16 code
     * units: an error marks the character `regex validate` puts its caret
     * under (the closing delimiter when the input ended), a lint issue the
     * whole node it names, a limit the whole body, a ReDoS verdict the risky
     * part. Offsets go through the literal's escapes and multibyte text.
     *
     * @return iterable<string, array{line: string, code: string, underlined: string, options?: array{max_nesting_depth?: int}}>
     */
    public static function provideUnderlinedText(): iterable
    {
        yield 'a ")" PCRE2 reports past itself' => ['line' => "preg_match('/abc)/i', \$s);", 'code' => 'regex.group.unmatchedClose', 'underlined' => '/'];
        yield 'a reversed quantifier range' => ['line' => "preg_match('/a{2,1}/', \$s);", 'code' => 'regex.quantifier.invalidRange', 'underlined' => '}'];
        yield 'multibyte text before the error' => ['line' => "preg_match('/é(a/u', \$s);", 'code' => 'regex.group.unclosed', 'underlined' => '/'];
        yield 'an escape the literal spells' => ['line' => 'preg_match("/\t(a/", $s);', 'code' => 'regex.group.unclosed', 'underlined' => '/'];
        yield 'a surrogate pair before and in the pattern' => ['line' => "\$e = '😀'; preg_match('/😀ab)/u', \$s);", 'code' => 'regex.group.unmatchedClose', 'underlined' => '/'];
        yield 'a lint issue over its node' => ['line' => "preg_match('/x[aa]/', \$s);", 'code' => 'regex.lint.charclass.redundant', 'underlined' => '[aa]'];
        yield 'a lint issue over a node an escape opens' => ['line' => 'preg_match("/x\x5baa]/", $s);', 'code' => 'regex.lint.charclass.redundant', 'underlined' => '\x5baa]'];
        yield 'a nested quantifier' => ['line' => "preg_match('/(a+)+\$/', \$s);", 'code' => 'regex.lint.quantifier.nested', 'underlined' => '(a+)+'];
        yield 'an error on a multibyte character, whole' => ['line' => "preg_match('/a)é/u', \$s);", 'code' => 'regex.group.unmatchedClose', 'underlined' => 'é'];
        yield 'a node starting inside a character, without u' => ['line' => "preg_match('/é+/', \$s);", 'code' => 'regex.lint.unicode.quantifiedMultibyteWithoutU', 'underlined' => 'é+'];
        yield 'a limit over the body' => ['line' => "preg_match('/((((a))))/i', \$s);", 'code' => 'regex.nesting.tooDeep', 'underlined' => '((((a))))', 'options' => ['max_nesting_depth' => 3]];
        yield 'a "|" delimiter' => ['line' => "preg_match('|(a|', \$s);", 'code' => 'regex.group.unclosed', 'underlined' => '|'];
        yield 'a "+" delimiter' => ['line' => "preg_match('+x[aa]+i', \$s);", 'code' => 'regex.lint.charclass.redundant', 'underlined' => '[aa]'];
        yield 'a double-quote delimiter' => ['line' => "preg_match('\"x[aa]\"', \$s);", 'code' => 'regex.lint.charclass.redundant', 'underlined' => '[aa]'];
        yield 'the spaces PHP skips before the delimiter' => ['line' => "preg_match(' /x[aa]/', \$s);", 'code' => 'regex.lint.charclass.redundant', 'underlined' => '[aa]'];
        yield 'an error after the spaces PHP skips' => ['line' => 'preg_match("\\t |a)|", $s);', 'code' => 'regex.group.unmatchedClose', 'underlined' => '|'];
    }

    /**
     * @param array{max_nesting_depth?: int} $options
     */
    #[Test]
    #[DataProvider('provideUnderlinedText')]
    public function test_a_diagnostic_underlines_the_text_at_fault(string $line, string $code, string $underlined, array $options = []): void
    {
        $diagnostic = null;
        foreach ($this->publish($line, $options) as $published) {
            if (\is_array($published) && $code === ($published['code'] ?? null)) {
                $diagnostic = $published;
            }
        }

        $this->assertIsArray($diagnostic, 'No '.$code.' diagnostic was published.');
        $this->assertSame($underlined, self::underlined($line, $diagnostic));
    }

    /**
     * A string with no delimiter PHP accepts, after the spaces it skips, is
     * not taken for a pattern: nothing is published on it.
     *
     * @return iterable<string, array{line: string}>
     */
    public static function provideStringsThatAreNotPatterns(): iterable
    {
        yield 'a word' => ['line' => "preg_match('abc', \$s);"];
        yield 'one letter' => ['line' => "preg_match('a', \$s);"];
        yield 'a digit first' => ['line' => "preg_match('1a1', \$s);"];
        yield 'a backslash first' => ['line' => "preg_match('\\\\d\\\\', \$s);"];
        yield 'an empty string' => ['line' => "preg_match('', \$s);"];
        yield 'spaces only' => ['line' => "preg_match('  ', \$s);"];
        yield 'a NUL byte first' => ['line' => 'preg_match("\0(a\0", $s);'];
    }

    #[Test]
    #[DataProvider('provideStringsThatAreNotPatterns')]
    public function test_a_string_that_is_not_a_pattern_is_not_published(string $line): void
    {
        $this->assertSame([], $this->publish($line));
    }

    #[Test]
    public function test_a_redos_verdict_underlines_the_risky_part(): void
    {
        $line = "preg_match('/x(a+)+\$/', \$s);";
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]), [], RedosMode::Theoretical, RedosSeverity::Low))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///r.php', 'text' => "<?php\n".$line."\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $redos = array_values(array_filter($diagnostics, static fn (mixed $diagnostic): bool => \is_array($diagnostic) && 'regex.lint.redos' === ($diagnostic['code'] ?? null)));
        $this->assertCount(1, $redos);
        $this->assertIsArray($redos[0]);
        // The loop the proven attack pumps: its rounds split the run of "a".
        $this->assertSame('(a+)+', self::underlined($line, $redos[0]));
    }

    /**
     * The rule on branches leaves a loop to the rule guessing its risk: it
     * names the branch where the analysis drops the guess.
     */
    #[Test]
    public function test_a_branch_never_taken_is_reported_once_the_loop_is_proven_linear(): void
    {
        $this->assertSame([1, 1], [preg_match('/^(?:\s|\t)+/', " \t x", $matches), preg_match('/^(?:\s)+/', " \t x", $without)]);
        $this->assertSame($without, $matches, 'Oracle: the branch changes nothing.');

        $codes = [];
        foreach ([RedosMode::Off, RedosMode::Theoretical] as $mode) {
            $stream = fopen('php://memory', 'w+');
            $this->assertIsResource($stream);
            (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]), [], $mode))->didOpen(new Message(
                jsonrpc: '2.0',
                method: 'textDocument/didOpen',
                id: null,
                params: ['textDocument' => ['uri' => 'file:///b.php', 'text' => "<?php\npreg_match('/^(?:\\s|\\t)+/', \$s);\n"]],
            ));
            rewind($stream);
            $written = (string) stream_get_contents($stream);
            $this->assertSame(1, preg_match_all('/"code":"(regex\.lint\.[^"]+)"/', $written, $found), $written);
            $codes[] = $found[1];
        }

        $this->assertSame([['regex.lint.overlap.charset'], ['regex.lint.alternation.unreachable']], $codes);
    }

    /**
     * @return iterable<string, array{identifier: string, lintRules: array<string, bool>, reported: bool}>
     */
    public static function provideLeftOffIdentifiers(): iterable
    {
        yield 'the search cost, its rule off' => ['identifier' => 'regex.lint.redos.search', 'lintRules' => ['redos.search' => false], 'reported' => false];
        yield 'the search cost, its rule off by its full name' => ['identifier' => 'regex.lint.redos.search', 'lintRules' => ['regex.lint.redos.search' => false], 'reported' => false];
        yield 'the search cost, its rule on' => ['identifier' => 'regex.lint.redos.search', 'lintRules' => [], 'reported' => true];
        yield 'the complexity score, never reported' => ['identifier' => 'regex.lint.complexity', 'lintRules' => [], 'reported' => false];
        yield 'the change of meaning, never reported' => ['identifier' => 'regex.lint.compat.meaningChanges', 'lintRules' => [], 'reported' => false];
        yield 'a mistake of the call, never reported' => ['identifier' => 'regex.lint.quote.missingDelimiter', 'lintRules' => [], 'reported' => false];
        yield 'a lint rule turned off' => ['identifier' => 'regex.lint.charclass.single', 'lintRules' => ['charclass.single' => false], 'reported' => false];
        yield 'a lint rule turned on' => ['identifier' => 'regex.lint.charclass.single', 'lintRules' => ['charclass.single' => true], 'reported' => true];
        yield 'no rule' => ['identifier' => 'regex.lint.no.such.rule', 'lintRules' => [], 'reported' => true];
    }

    /**
     * An identifier of a check the editor leaves off is passed over; one
     * that names no check is reported, even turned off in the rules map.
     *
     * @param array<string, bool> $lintRules
     */
    #[Test]
    #[DataProvider('provideLeftOffIdentifiers')]
    public function test_an_identifier_of_a_check_left_off_is_passed_over(string $identifier, array $lintRules, bool $reported): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]), $lintRules, RedosMode::Theoretical))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///i.php', 'text' => "<?php\npreg_match('/x/', \$s); // @regex-ignore ".$identifier."\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $codes = array_map(static fn (mixed $diagnostic): mixed => \is_array($diagnostic) ? ($diagnostic['code'] ?? null) : null, $diagnostics);
        $this->assertSame($reported ? ['regex.ignore.unmatched'] : [], $codes);
    }

    /**
     * A lint issue is placed from the body too: "[aa]" starts at offset 1
     * of the body "x[aa]".
     */
    #[Test]
    public function test_a_lint_issue_starts_on_the_character_it_names(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///c.php', 'text' => "<?php\npreg_match('/x[aa]/', \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);
        $this->assertIsArray($diagnostics[0] ?? null);

        // The body starts at 13: "x" at 13, "[aa]" from 14 to 18.
        $this->assertSame('regex.lint.charclass.redundant', $diagnostics[0]['code'] ?? null);
        $range = $diagnostics[0]['range'] ?? null;
        $this->assertIsArray($range);
        $this->assertSame(['line' => 1, 'character' => 14], $range['start'] ?? null);
        $this->assertSame(['line' => 1, 'character' => 18], $range['end'] ?? null);
    }

    /**
     * A double-quoted "\t" reaches the pattern as a raw tab, though the
     * document spells it: the raw character is reported only where the
     * literal holds it as written. The code is built with PHP's own escapes,
     * so that this file holds no raw tab.
     *
     * @return iterable<string, array{literal: string, reported: bool}>
     */
    public static function provideTabSpellings(): iterable
    {
        yield 'a raw tab in single quotes' => ['literal' => "'/a\tb/'", 'reported' => true];
        yield 'a tab escape in double quotes' => ['literal' => '"/a\tb/"', 'reported' => false];
    }

    #[Test]
    #[DataProvider('provideTabSpellings')]
    public function test_a_raw_character_is_published_only_where_the_document_holds_it_raw(string $literal, bool $reported): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///d.php', 'text' => "<?php\npreg_match(".$literal.", \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);

        $codes = array_map(static fn (mixed $diagnostic): mixed => \is_array($diagnostic) ? ($diagnostic['code'] ?? null) : null, $diagnostics);
        $this->assertSame($reported, \in_array('regex.lint.literal.invisible', $codes, true));
    }

    /**
     * An escaped tab drops its own report alone: the issue after it in the
     * pattern is still published.
     */
    #[Test]
    public function test_an_escaped_character_keeps_the_issues_after_it(): void
    {
        // The source spells "\t", which the engine reads as a tab.
        $this->assertSame(1, preg_match('/\ta{1}/', "\ta"));
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///e.php', 'text' => "<?php\npreg_match(\"/\\ta{1}/\", \$s);\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);

        $this->assertSame(['regex.lint.quantifier.useless'], array_map(static fn (mixed $diagnostic): mixed => \is_array($diagnostic) ? ($diagnostic['code'] ?? null) : null, $diagnostics));
    }

    /**
     * The pushes carry the version of the document they diagnose, as the
     * client numbered it: the editor drops a push that names a version the
     * document no longer has.
     */
    #[Test]
    public function test_a_push_carries_the_version_of_the_document_it_diagnoses(): void
    {
        $text = "<?php\npreg_match('/(/', \$s);\n";
        [$open] = $this->handle(
            new Message(jsonrpc: '2.0', method: 'textDocument/didOpen', id: null, params: ['textDocument' => ['uri' => 'file:///v.php', 'text' => $text, 'version' => 3]]),
        );

        $this->assertSame(3, $open['version'] ?? null);

        [$change] = $this->handle(
            new Message(jsonrpc: '2.0', method: 'textDocument/didChange', id: null, params: [
                'textDocument' => ['uri' => 'file:///v.php', 'version' => 4],
                'contentChanges' => [['text' => $text]],
            ]),
        );

        $this->assertSame(4, $change['version'] ?? null);
    }

    /**
     * The changes of one didChange are applied in order: under full sync
     * each change is the whole text, so the last one is the document. A
     * change that names a range holds part of the text only, and is not
     * the document.
     *
     * @param list<array<string, mixed>> $changes
     */
    #[Test]
    #[DataProvider('provideContentChanges')]
    public function test_the_last_full_text_change_is_the_document(array $changes, string $expected): void
    {
        [, $change] = $this->handle(
            new Message(jsonrpc: '2.0', method: 'textDocument/didOpen', id: null, params: ['textDocument' => ['uri' => 'file:///c.php', 'text' => "<?php\n", 'version' => 1]]),
            new Message(jsonrpc: '2.0', method: 'textDocument/didChange', id: null, params: [
                'textDocument' => ['uri' => 'file:///c.php', 'version' => 2],
                'contentChanges' => $changes,
            ]),
        );

        $this->assertSame($expected, $this->documents->getContent('file:///c.php'));
        $this->assertIsArray($change['diagnostics'] ?? null);
        $this->assertCount(str_contains($expected, '/(/') ? 1 : 0, $change['diagnostics']);
    }

    /**
     * @return iterable<string, array{changes: list<array<string, mixed>>, expected: string}>
     */
    public static function provideContentChanges(): iterable
    {
        $valid = "<?php\npreg_match('/a/', \$s);\n";
        $invalid = "<?php\npreg_match('/(/', \$s);\n";

        yield 'the last of two full texts' => ['changes' => [['text' => $valid], ['text' => $invalid]], 'expected' => $invalid];
        yield 'the last of two full texts, the other way round' => ['changes' => [['text' => $invalid], ['text' => $valid]], 'expected' => $valid];
        yield 'a full text before a change naming a range' => [
            'changes' => [['text' => $invalid], ['range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0]], 'text' => '//']],
            'expected' => $invalid,
        ];
    }

    /**
     * A version that is not an integer names no document state: none is
     * invented for the push.
     *
     * @return iterable<string, array{textDocument: array<string, mixed>}>
     */
    public static function provideVersionsThatAreNoInt(): iterable
    {
        yield 'absent' => ['textDocument' => ['uri' => 'file:///v.php', 'text' => "<?php\npreg_match('/(/', \$s);\n"]];
        yield 'a string' => ['textDocument' => ['uri' => 'file:///v.php', 'text' => "<?php\npreg_match('/(/', \$s);\n", 'version' => '3']];
        yield 'null' => ['textDocument' => ['uri' => 'file:///v.php', 'text' => "<?php\npreg_match('/(/', \$s);\n", 'version' => null]];
    }

    /**
     * @param array<string, mixed> $textDocument
     */
    #[Test]
    #[DataProvider('provideVersionsThatAreNoInt')]
    public function test_a_version_that_is_no_int_is_left_out(array $textDocument): void
    {
        [$push] = $this->handle(new Message(jsonrpc: '2.0', method: 'textDocument/didOpen', id: null, params: ['textDocument' => $textDocument]));

        $this->assertIsArray($push);
        $this->assertArrayNotHasKey('version', $push);
    }

    /**
     * The push that clears a closed document is empty and carries no
     * version: VS Code ignores one there, and the empty push is all the
     * editor needs to drop the diagnostics it holds.
     */
    #[Test]
    public function test_the_push_that_clears_a_closed_document_is_empty_and_has_no_version(): void
    {
        [, $clear] = $this->handle(
            new Message(jsonrpc: '2.0', method: 'textDocument/didOpen', id: null, params: ['textDocument' => ['uri' => 'file:///v.php', 'text' => "<?php\npreg_match('/(/', \$s);\n", 'version' => 3]]),
            new Message(jsonrpc: '2.0', method: 'textDocument/didClose', id: null, params: ['textDocument' => ['uri' => 'file:///v.php']]),
        );

        $this->assertIsArray($clear);
        $this->assertSame(['uri' => 'file:///v.php', 'diagnostics' => []], $clear);
    }

    /**
     * The params of the publishDiagnostics pushes a sequence of messages
     * writes, in order.
     *
     * @return non-empty-list<array<string, mixed>>
     */
    private function handle(Message ...$messages): array
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        $handler = new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null]));
        foreach ($messages as $message) {
            $method = substr((string) $message->method, (int) strrpos((string) $message->method, '/') + 1);
            $handler->{$method}($message);
        }

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $params = [];
        foreach (preg_split('/Content-Length: \d+\r\n\r\n/', $written) ?: [] as $body) {
            $decoded = json_decode($body, true);
            if (\is_array($decoded) && 'textDocument/publishDiagnostics' === ($decoded['method'] ?? null) && \is_array($decoded['params'] ?? null)) {
                /** @var array<string, mixed> $push */
                $push = $decoded['params'];
                $params[] = $push;
            }
        }

        $this->assertNotSame([], $params, 'No diagnostics were published.');

        return $params;
    }

    /**
     * The diagnostics published for a document holding the line after
     * "<?php".
     *
     * @param array{max_nesting_depth?: int} $options
     *
     * @return array<mixed>
     */
    private function publish(string $line, array $options = []): array
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        (new TextDocumentHandler(new Transport($stream), $this->documents, Regex::create(['cache' => null, 'pcre_version' => '10.49', ...$options])))->didOpen(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/didOpen',
            id: null,
            params: ['textDocument' => ['uri' => 'file:///u.php', 'text' => "<?php\n".$line."\n"]],
        ));

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        $payload = json_decode(substr($written, (int) strpos($written, "\r\n\r\n") + 4), true);
        $this->assertIsArray($payload);
        $params = $payload['params'] ?? null;
        $this->assertIsArray($params);
        $diagnostics = $params['diagnostics'] ?? null;
        $this->assertIsArray($diagnostics);

        return $diagnostics;
    }

    /**
     * The text a diagnostic's range covers on the line, the columns read
     * as UTF-16 code units as the protocol counts them.
     *
     * @param array<mixed> $diagnostic
     */
    private static function underlined(string $line, array $diagnostic): string
    {
        $range = $diagnostic['range'] ?? null;
        self::assertIsArray($range);
        $start = $range['start'] ?? null;
        $end = $range['end'] ?? null;
        self::assertIsArray($start);
        self::assertIsArray($end);
        self::assertSame(1, $start['line'] ?? null);
        self::assertSame(1, $end['line'] ?? null);
        self::assertIsInt($start['character'] ?? null);
        self::assertIsInt($end['character'] ?? null);

        $units = mb_convert_encoding($line, 'UTF-16LE', 'UTF-8');

        return mb_convert_encoding(substr($units, 2 * $start['character'], 2 * ($end['character'] - $start['character'])), 'UTF-8', 'UTF-16LE');
    }
}
