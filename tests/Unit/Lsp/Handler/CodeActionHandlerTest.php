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

use PHPRegex\LanguageServer\Converter\PatternSpan;
use PHPRegex\LanguageServer\Converter\PositionConverter;
use PHPRegex\LanguageServer\Document\DocumentManager;
use PHPRegex\LanguageServer\Document\RegexFinder;
use PHPRegex\LanguageServer\Handler\CodeActionHandler;
use PHPRegex\LanguageServer\Protocol\Message;
use PHPRegex\LanguageServer\Protocol\Transport;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Cache\CacheInterface;
use PHPRegex\Parser\Cache\NullCache;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharLiteralType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PatternEquivalence;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CodeActionHandlerTest extends TestCase
{
    use PcreGates;

    private const URI = 'file:///a.php';

    private const OTHER_URI = 'file:///b.php';

    private const FORMAT = 'Format pattern over lines';

    private const COMPACT = 'Compact pattern to one line';

    private const URL = '#^(?<scheme>https?)://(?:(?<user>[^:@/]+)(?::(?<pass>[^@/]*))?@)?(?<host>\[[0-9a-f:.]+\]|[^:/?\#]+)(?::(?<port>\d+))?(?<path>/[^?\#]*)?(?:\?(?<query>[^\#]*))?(?:\#(?<fragment>.*))?$#i';

    private const URL_FORMATTED = <<<'REGEX'
        #
            ^
            (?<scheme>https?)
            ://
            (?:
                (?<user>[^:@/]+)
                (?::(?<pass>[^@/]*))?
                @
            )?
            (?<host>\[[0-9a-f:.]+\]|[^:/?\#]+)
            (?::(?<port>\d+))?
            (?<path>/[^?\#]*)?
            (?:\?(?<query>[^\#]*))?
            (?:\#(?<fragment>.*))?
            $
        #ix
        REGEX;

    /**
     * The URL literal on a line indented 8 spaces, once the format action
     * is applied: every line after the first indented by 8 + 4 more, and the
     * pattern written back the way the existing rewrite actions write one,
     * var_export() of the string.
     */
    private const URL_FORMATTED_IN_SOURCE = <<<'PHP'
        <?php

                preg_match('#
                        ^
                        (?<scheme>https?)
                        ://
                        (?:
                            (?<user>[^:@/]+)
                            (?::(?<pass>[^@/]*))?
                            @
                        )?
                        (?<host>\\[[0-9a-f:.]+\\]|[^:/?\\#]+)
                        (?::(?<port>\\d+))?
                        (?<path>/[^?\\#]*)?
                        (?:\\?(?<query>[^\\#]*))?
                        (?:\\#(?<fragment>.*))?
                        $
                    #ix', $s);

        PHP;

    /**
     * Laid out by the formatter, comments included, as it lands on a line
     * indented 8 spaces.
     */
    private const LAID_OUT_AT_8 = "/\n                (?<year>\\d{4})  # year\n                -\n                (?<month>\\d{2})  # month\n            /x";

    /**
     * 91 bytes, not under x: too long to fit, and a{ 1,2 } is a quantifier
     * from PCRE2 10.43 on but a literal before it, so x cannot be added.
     */
    private const SPACED_QUANTIFIER = '/a{ 1,2 }bcdefghijklmnopqrstuvwxyz0123456789abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJ/';

    private CodeActionHandler $handler;

    private DocumentManager $documents;

    /**
     * @var resource
     */
    private $output;

    protected function setUp(): void
    {
        $output = fopen('php://memory', 'w+');
        if (false === $output) {
            self::fail('Unable to open an in-memory stream.');
        }

        $this->output = $output;
        $this->documents = new DocumentManager(new RegexFinder());
        $this->handler = new CodeActionHandler(new Transport($this->output), $this->documents, Regex::create());
    }

    protected function tearDown(): void
    {
        fclose($this->output);
    }

    /**
     * A pattern past a limit of the library is not analyzed: no action is
     * offered on it, and the request is still answered.
     */
    #[Test]
    public function test_no_action_is_offered_on_a_pattern_past_a_limit(): void
    {
        $this->handler = new CodeActionHandler(new Transport($this->output), $this->documents, Regex::create(['max_nesting_depth' => 3]));

        $this->assertSame([], $this->codeActions("<?php\npreg_match('/((((a))))/', \$s);\n", ['line' => 1, 'character' => 12], ['line' => 1, 'character' => 24]));
    }

    /**
     * The quick fix offers a rewrite only once the automata prove it, as the
     * lint checks the rewrites it suggests: a class respelled reads as the
     * pattern does, a run spelled as a repeat beside a back reference, which
     * the match solver does not read, is proven alone, the same run beside a
     * call of a group is proven by the match solver, which runs the body of
     * the group where the call stands, while beside a group that calls
     * itself it is not proven. A backslash no one needs and a flag nothing
     * reads go along with a rewrite, and are none on their own.
     *
     * @param string $alphabet the characters of the subjects, the pattern matching some of them and not others
     */
    #[Test]
    #[DataProvider('provideOptimizationsToProve')]
    public function test_the_optimization_action_offers_only_a_proven_rewrite(string $pattern, string $alphabet, string $rewritten, bool $isOffered): void
    {
        $matches = [0 => 0, 1 => 0];
        foreach (self::subjects($alphabet, 7) as $subject) {
            $matched = (int) preg_match($pattern, $subject, $expected, \PREG_OFFSET_CAPTURE);
            $matches[$matched]++;
            $this->assertSame($matched, preg_match($rewritten, $subject, $actual, \PREG_OFFSET_CAPTURE), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $rewritten, $subject));
            $this->assertSame($expected, $actual, \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $rewritten, $subject));
        }
        $this->assertGreaterThan(0, min($matches), 'The subjects tell the two apart.');

        $this->assertNotSame($pattern, Regex::create()->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized, 'Unchecked, the pattern is rewritten.');

        $action = self::action($this->codeActionsOnLiteral(self::source($pattern, 0)), 'Apply regex optimization');

        if (!$isOffered) {
            $this->assertNull($action);

            return;
        }

        $this->assertNotNull($action);
        $this->assertSame(var_export($rewritten, true), self::singleEdit($action)['newText']);
    }

    /**
     * @return iterable<string, array{pattern: string, alphabet: string, rewritten: string, isOffered: bool}>
     */
    public static function provideOptimizationsToProve(): iterable
    {
        yield 'a backslash no one needs, and nothing else' => ['pattern' => '/a\\%b/', 'alphabet' => 'a%b', 'rewritten' => '/a%b/', 'isOffered' => false];
        yield 'one beside a rewrite' => ['pattern' => '/a\\%b{1}/', 'alphabet' => 'a%b', 'rewritten' => '/a%b/', 'isOffered' => true];
        yield 'a class respelled' => ['pattern' => '/[0-9]+/', 'alphabet' => 'a0b', 'rewritten' => '/\d+/', 'isOffered' => true];
        yield 'a class respelled beside a back reference' => ['pattern' => '/(a)\1[0-9]/', 'alphabet' => 'a0b', 'rewritten' => '/(a)\1\d/', 'isOffered' => true];
        yield 'a run spelled as a repeat beside a back reference' => ['pattern' => '/(a)\1[0-9]aaaa/', 'alphabet' => 'a0b', 'rewritten' => '/(a)\1\da{4}/', 'isOffered' => true];
        yield 'a run spelled as a repeat beside a subroutine call' => ['pattern' => '/(a)(?1)[0-9]aaaa/', 'alphabet' => 'a0b', 'rewritten' => '/(a)(?1)\da{4}/', 'isOffered' => true];
        yield 'a run spelled as a repeat beside a group calling itself' => ['pattern' => '/(a(?1)?b)[0-9]aaaa/', 'alphabet' => 'a0b', 'rewritten' => '/(a(?1)?b)\da{4}/', 'isOffered' => false];
        yield 'a run spelled as a repeat, and a flag nothing reads' => ['pattern' => '/2*+[^\w][^\w][^\w][^\w][^\w]*?2/i', 'alphabet' => '2-a', 'rewritten' => '/2*+[^\w]{4}[^\w]*?2/', 'isOffered' => true];
        yield 'a flag nothing reads, and nothing else' => ['pattern' => '/a+(?:b)?+a/m', 'alphabet' => 'a0b', 'rewritten' => '/a+(?:b)?+a/', 'isOffered' => false];
    }

    /**
     * A request without a document or a range is answered with no action;
     * a notification, with or without them, is never answered.
     */
    #[Test]
    public function test_a_request_without_a_document_or_a_range_is_offered_no_action(): void
    {
        $range = ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 1]];
        foreach ([[4, ['textDocument' => ['uri' => self::URI]]], [5, ['range' => $range]], [null, []], [null, ['textDocument' => ['uri' => self::URI], 'range' => $range]]] as [$id, $params]) {
            $this->handler->handle(new Message(jsonrpc: '2.0', method: 'textDocument/codeAction', id: $id, params: $params));
        }

        rewind($this->output);
        $frames = preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($this->output), -1, \PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($frames);
        $this->assertSame([
            ['jsonrpc' => '2.0', 'id' => 4, 'result' => []],
            ['jsonrpc' => '2.0', 'id' => 5, 'result' => []],
        ], array_map(static fn (string $frame): mixed => json_decode($frame, true, 512, \JSON_THROW_ON_ERROR), $frames));
    }

    /**
     * A context that names no diagnostics, or names them null, sends none:
     * the request is answered as one without a context, the linter finding
     * what the quick fix answers.
     */
    #[Test]
    public function test_a_context_without_diagnostics_is_answered_as_none_sent(): void
    {
        $this->documents->open(self::URI, self::source('/\p{L}+/', 0));
        $range = ['start' => ['line' => 2, 'character' => 12], 'end' => ['line' => 2, 'character' => 12]];
        foreach ([6 => ['only' => ['quickfix']], 7 => ['diagnostics' => null], 8 => null] as $id => $context) {
            $this->handler->handle(new Message(jsonrpc: '2.0', method: 'textDocument/codeAction', id: $id, params: ['textDocument' => ['uri' => self::URI], 'range' => $range, 'context' => $context]));
        }

        rewind($this->output);
        $frames = preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($this->output), -1, \PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($frames);
        $this->assertCount(3, $frames);
        foreach ($frames as $frame) {
            $answer = json_decode($frame, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertIsArray($answer);
            $this->assertIsArray($answer['result'] ?? null, $frame);
            $actions = [];
            foreach ($answer['result'] as $action) {
                $this->assertIsArray($action);
                $actions[] = $action;
            }
            $this->assertNotNull(self::action($actions, 'Add /u flag for Unicode support'), $frame);
        }
    }

    #[Test]
    public function test_handler_can_be_instantiated(): void
    {
        $this->expectNotToPerformAssertions();
        new CodeActionHandler(new Transport($this->output), $this->documents, Regex::create());
    }

    #[Test]
    #[DataProvider('provideAddUnicodeFlagPatterns')]
    public function test_add_unicode_flag_correctly(string $input, string $expected): void
    {
        // Use reflection to test the private addUnicodeFlag method
        $reflection = new \ReflectionClass($this->handler);
        $method = $reflection->getMethod('addUnicodeFlag');

        $result = $method->invoke($this->handler, $input);

        $this->assertSame($expected, $result);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAddUnicodeFlagPatterns(): iterable
    {
        yield 'simple pattern' => ['/\\w+/', '/\\w+/u'];
        yield 'pattern with flags' => ['/\\w+/i', '/\\w+/ui'];
        yield 'pattern with multiple flags' => ['/\\w+/im', '/\\w+/uim'];
        yield 'hash delimiter' => ['#\\w+#', '#\\w+#u'];
        yield 'hash with flags' => ['#\\w+#i', '#\\w+#ui'];
        yield 'tilde delimiter' => ['~\\w+~', '~\\w+~u'];
    }

    #[Test]
    public function test_add_unicode_flag_returns_null_for_already_unicode(): void
    {
        $reflection = new \ReflectionClass($this->handler);
        $method = $reflection->getMethod('addUnicodeFlag');

        $result = $method->invoke($this->handler, '/\\w+/u');

        $this->assertNull($result);
    }

    #[Test]
    public function test_add_unicode_flag_returns_null_for_short_pattern(): void
    {
        $reflection = new \ReflectionClass($this->handler);
        $method = $reflection->getMethod('addUnicodeFlag');

        $result = $method->invoke($this->handler, '/');

        $this->assertNull($result);
    }

    #[Test]
    public function test_ranges_overlap_detection(): void
    {
        $reflection = new \ReflectionClass($this->handler);
        $method = $reflection->getMethod('rangesOverlap');

        // Overlapping ranges
        $result = $method->invoke(
            $this->handler,
            ['line' => 0, 'character' => 0],
            ['line' => 0, 'character' => 10],
            ['line' => 0, 'character' => 5],
            ['line' => 0, 'character' => 15],
        );
        $this->assertTrue($result);

        // Non-overlapping ranges (range1 ends before range2 starts)
        $result = $method->invoke(
            $this->handler,
            ['line' => 0, 'character' => 0],
            ['line' => 0, 'character' => 5],
            ['line' => 0, 'character' => 10],
            ['line' => 0, 'character' => 15],
        );
        $this->assertFalse($result);
    }

    #[Test]
    public function test_ranges_overlap_on_different_lines(): void
    {
        $reflection = new \ReflectionClass($this->handler);
        $method = $reflection->getMethod('rangesOverlap');

        // Non-overlapping: range1 on line 0, range2 on line 2
        $result = $method->invoke(
            $this->handler,
            ['line' => 0, 'character' => 0],
            ['line' => 0, 'character' => 10],
            ['line' => 2, 'character' => 0],
            ['line' => 2, 'character' => 10],
        );
        $this->assertFalse($result);

        // Overlapping across lines
        $result = $method->invoke(
            $this->handler,
            ['line' => 0, 'character' => 0],
            ['line' => 2, 'character' => 10],
            ['line' => 1, 'character' => 0],
            ['line' => 1, 'character' => 10],
        );
        $this->assertTrue($result);
    }

    #[Test]
    #[DataProvider('providePatternsToQuote')]
    public function test_a_replacement_is_php_the_editor_can_parse(string $pattern): void
    {
        $method = (new \ReflectionClass($this->handler))->getMethod('asPhpString');
        $literal = $method->invoke($this->handler, $pattern);

        $this->assertIsString($literal);

        // The literal has to read back as the pattern it came from, and the
        // file it lands in has to stay valid PHP. The answer carries it as
        // JSON, which holds UTF-8 only.
        $evaluated = eval('return '.$literal.';');
        $this->assertSame($pattern, $evaluated);
        $this->assertTrue(mb_check_encoding($literal, 'UTF-8'), $literal);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsToQuote(): iterable
    {
        yield 'a plain pattern' => ['pattern' => '/\\d+/u'];

        // A regex is free to hold the quote that would delimit it.
        yield 'a pattern holding a quote' => ['pattern' => "/it's/u"];
        yield 'a pattern holding a backslash and a quote' => ['pattern' => "/\\d'\\w/u"];
        yield 'a pattern ending on a backslash' => ['pattern' => '/a\\\\/u'];
        // A byte that is no part of a UTF-8 character is written \xHH, in a
        // double-quoted literal whose backslashes, quotes and dollars are
        // escaped.
        yield 'a pattern holding a byte that is no UTF-8' => ['pattern' => "/[\u{e9}]\xff/"];
        yield 'a pattern holding such a byte, a backslash, a quote and a dollar' => ['pattern' => "/\\d\xC3\"{\$x}'\\\\$/"];
    }

    /**
     * A literal holding a byte that is no UTF-8 is answered: the answer is
     * JSON, and every replacement spells such a byte. Adding u would make
     * PCRE refuse the pattern, so that fix is not offered.
     */
    #[Test]
    #[DataProvider('provideLiteralsHoldingBytesThatAreNoUtf8')]
    public function test_a_literal_holding_a_byte_that_is_no_utf8_is_answered_without_the_unicode_fix(string $pattern, string $literal): void
    {
        $this->assertSame(0, preg_match($pattern, 'a'));
        $this->assertFalse(@preg_match($pattern.'u', 'a'));

        $source = "<?php\npreg_match(".$literal.", \$s);\n";
        $this->assertSame($pattern, eval('return '.$literal.';'));
        $actions = $this->codeActions($source, ['line' => 1, 'character' => 13], ['line' => 1, 'character' => 13]);

        $this->assertNull(self::action($actions, 'Add /u flag for Unicode support'));
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string}>
     */
    public static function provideLiteralsHoldingBytesThatAreNoUtf8(): iterable
    {
        yield 'a letter in a class and a byte after it' => ['pattern' => "/[\u{e9}]\xff/", 'literal' => "\"/[\u{e9}]\\xff/\""];
    }

    #[Test]
    public function test_format_action_lays_out_a_long_literal_under_the_cursor(): void
    {
        $source = self::source(self::URL, 8);

        $actions = $this->codeActionsOnLiteral($source);
        $format = self::action($actions, self::FORMAT);

        $this->assertNotNull($format, 'No "'.self::FORMAT.'" action among: '.implode(', ', self::titles($actions)));
        $this->assertSame('refactor.rewrite', $format['kind'] ?? null);
        $this->assertSame(self::URL_FORMATTED_IN_SOURCE, self::applyEdit($source, $format));
    }

    /**
     * The edit replaces the whole string literal, quotes included, and
     * nothing else: the range the document manager reports for it.
     */
    #[Test]
    public function test_format_action_replaces_the_string_literal(): void
    {
        $source = self::source(self::URL, 8);

        $format = self::action($this->codeActionsOnLiteral($source), self::FORMAT);
        $this->assertNotNull($format);

        $occurrences = $this->documents->getOccurrences(self::URI);
        $this->assertCount(1, $occurrences);
        $edit = self::singleEdit($format);
        $this->assertSame(['start' => $occurrences[0]->start, 'end' => $occurrences[0]->end], $edit['range']);
    }

    /**
     * Every line break the formatter writes is layout, so the continuation
     * lines may be shifted to the literal's own indentation plus 4: the
     * replacement still reads back as a PHP string, and that string is the
     * formatted pattern with the shift, matching what the original matched.
     */
    #[Test]
    #[DataProvider('provideLineIndentations')]
    public function test_format_action_indents_continuation_lines_to_the_literal_line_plus_four(int $indent): void
    {
        $source = self::source(self::URL, $indent);

        $format = self::action($this->codeActionsOnLiteral($source), self::FORMAT);
        $this->assertNotNull($format);

        $newText = self::singleEdit($format)['newText'];
        $pattern = eval('return '.$newText.';');

        $expected = str_replace("\n", "\n".str_repeat(' ', $indent + 4), self::URL_FORMATTED);
        $this->assertSame($expected, $pattern);

        // The engine agrees the shift is only layout.
        $subject = 'https://bob:secret@[::1]:8080/a/b?x=1#frag';
        $this->assertSame(1, preg_match(self::URL, $subject, $before));
        $this->assertSame(1, preg_match($expected, $subject, $after));
        $this->assertSame($before, $after);
    }

    /**
     * @return iterable<string, array{indent: int}>
     */
    public static function provideLineIndentations(): iterable
    {
        yield 'a literal on an unindented line' => ['indent' => 0];
        yield 'a literal on a line indented 4 spaces' => ['indent' => 4];
        yield 'a literal on a line indented 8 spaces' => ['indent' => 8];
    }

    /**
     * The literal's own indentation comes first, tabs included, then the
     * four spaces of a continuation line. On the first line of a document,
     * behind the indentation of a template's "<?php", that indentation is
     * the line's too.
     */
    #[Test]
    #[DataProvider('provideLiteralLines')]
    public function test_format_action_shifts_continuation_lines_by_the_literal_line_indentation_then_four_spaces(string $source, string $indent): void
    {
        $format = self::action($this->codeActionsOnLiteral($source), self::FORMAT);
        $this->assertNotNull($format);

        $pattern = eval('return '.self::singleEdit($format)['newText'].';');

        $this->assertSame(str_replace("\n", "\n".$indent.'    ', self::URL_FORMATTED), $pattern);
        $subject = 'https://bob:secret@[::1]:8080/a/b?x=1#frag';
        $this->assertSame(1, preg_match(self::URL, $subject, $before));
        $this->assertSame(1, preg_match((string) $pattern, $subject, $after), 'The engine agrees the shift is only layout.');
        $this->assertSame($before, $after);
    }

    /**
     * @return iterable<string, array{source: string, indent: string}>
     */
    public static function provideLiteralLines(): iterable
    {
        $call = 'preg_match('.var_export(self::URL, true).', $s);';

        yield 'a line indented with a tab' => ['source' => "<?php\n\n\t{$call}\n", 'indent' => "\t"];
        yield 'a line indented with spaces, then a tab' => ['source' => "<?php\n\n  \t{$call}\n", 'indent' => "  \t"];
        yield 'the first line of the document' => ['source' => "  <?php {$call}\n", 'indent' => '  '];
    }

    /**
     * A literal laid out over lines another way than the format action lays
     * it out gets both actions, the format action first.
     */
    #[Test]
    public function test_both_layout_actions_are_offered_for_a_literal_laid_out_another_way(): void
    {
        $pattern = str_replace('    ', '  ', self::URL_FORMATTED);
        $subject = 'https://bob:secret@[::1]:8080/a/b?x=1#frag';
        $this->assertSame(1, preg_match(self::URL, $subject, $expected));
        $this->assertSame(1, preg_match($pattern, $subject, $matches), 'The oracle on the input.');
        $this->assertSame($expected, $matches);

        $actions = $this->codeActionsOnLiteral(self::source($pattern, 0));

        $layout = array_values(array_filter(self::titles($actions), static fn (string $title): bool => \in_array($title, [self::FORMAT, self::COMPACT], true)));
        $this->assertSame([self::FORMAT, self::COMPACT], $layout);
        $compact = self::action($actions, self::COMPACT);
        $this->assertNotNull($compact);
        $this->assertSame(self::URL, eval('return '.self::singleEdit($compact)['newText'].';'));
    }

    /**
     * Once the format action is applied, the literal is what the action
     * would write: it is not offered again, and compact takes it back to
     * the pattern it came from.
     */
    #[Test]
    public function test_format_action_is_not_offered_again_once_applied(): void
    {
        $actions = $this->codeActionsOnLiteral(self::URL_FORMATTED_IN_SOURCE);

        $this->assertNull(self::action($actions, self::FORMAT), 'The literal is already laid out the way the action would lay it out.');
        $compact = self::action($actions, self::COMPACT);
        $this->assertNotNull($compact, 'No "'.self::COMPACT.'" action among: '.implode(', ', self::titles($actions)));
        $this->assertSame(self::URL, eval('return '.self::singleEdit($compact)['newText'].';'));
    }

    #[Test]
    public function test_compact_action_puts_a_laid_out_literal_on_one_line(): void
    {
        $actions = $this->codeActionsOnLiteral(self::source(self::LAID_OUT_AT_8, 8));

        $compact = self::action($actions, self::COMPACT);
        $this->assertNotNull($compact, 'No "'.self::COMPACT.'" action among: '.implode(', ', self::titles($actions)));
        $this->assertSame('refactor.rewrite', $compact['kind'] ?? null);

        $newText = self::singleEdit($compact)['newText'];
        $this->assertStringNotContainsString("\n", $newText);
        $this->assertSame('/(?<year>\d{4})-(?<month>\d{2})/', eval('return '.$newText.';'));

        $this->assertNull(self::action($actions, self::FORMAT), 'The literal is already laid out the way the format action would lay it out.');
    }

    /**
     * A tree that disagrees with itself, as a cache could give back: "\x41"
     * spelled for the code point 0x42. The formatter cannot prove its output
     * the same pattern and throws, and the handler offers neither action
     * instead of failing.
     */
    #[Test]
    public function test_neither_layout_action_is_offered_when_the_formatter_cannot_prove_its_output(): void
    {
        $parsed = Regex::create(['cache' => null])->parse(self::URL);
        $pattern = new SequenceNode([new CharLiteralNode('\x41', 0x42, CharLiteralType::Unicode, 0, 4), $parsed->pattern], 0, $parsed->endPosition);
        $lying = new RegexNode($pattern, $parsed->flags, $parsed->delimiter, $parsed->startPosition, $parsed->endPosition);
        $cache = new class($lying) implements CacheInterface {
            public function __construct(private readonly RegexNode $ast) {}

            public function generateKey(string $seed): string
            {
                return 'key';
            }

            public function write(string $key, RegexNode $ast): void {}

            public function load(string $key): RegexNode
            {
                return $this->ast;
            }
        };
        $this->handler = new CodeActionHandler(new Transport($this->output), $this->documents, Regex::create(['cache' => $cache]));

        $actions = $this->codeActionsOnLiteral(self::source(self::URL, 8));

        $this->assertNull(self::action($actions, self::FORMAT));
        $this->assertNull(self::action($actions, self::COMPACT));
    }

    /**
     * A literal neither action would change gets neither action, in a file
     * where the other literals get theirs: the URL its format action, the
     * laid-out one its compact action, each exactly once and on its own
     * literal. A pattern that does not parse costs its own actions only.
     */
    #[Test]
    #[DataProvider('provideLiteralsLeftAlone')]
    public function test_neither_layout_action_is_offered_for_a_literal_it_would_not_change(string $pattern, int|false $engine): void
    {
        $this->assertSame($engine, @preg_match($pattern, ''), 'What PCRE makes of the literal.');

        $source = "<?php\n\n";
        foreach ([$pattern, self::URL, self::LAID_OUT_AT_8] as $literal) {
            $source .= '        preg_match('.var_export($literal, true).", \$s);\n";
        }
        $this->documents->open(self::URI, $source);
        $ranges = [];
        foreach ($this->documents->getOccurrences(self::URI) as $occurrence) {
            $ranges[$occurrence->pattern] = ['start' => $occurrence->start, 'end' => $occurrence->end];
        }
        $this->assertArrayHasKey(self::URL, $ranges);
        $this->assertArrayHasKey(self::LAID_OUT_AT_8, $ranges);

        $actions = $this->codeActions($source, ['line' => 0, 'character' => 0], ['line' => substr_count($source, "\n"), 'character' => 0]);

        $format = self::actionsTitled($actions, self::FORMAT);
        $this->assertCount(1, $format, 'One format action, for the URL only.');
        $this->assertSame($ranges[self::URL], self::singleEdit($format[0])['range']);

        $compact = self::actionsTitled($actions, self::COMPACT);
        $this->assertCount(1, $compact, 'One compact action, for the laid-out literal only.');
        $this->assertSame($ranges[self::LAID_OUT_AT_8], self::singleEdit($compact[0])['range']);
    }

    /**
     * @return iterable<string, array{pattern: string, engine: int|false}>
     */
    public static function provideLiteralsLeftAlone(): iterable
    {
        // It fits, and it is on one line already.
        yield 'a short pattern' => ['pattern' => '/^\d{3}-\d{4}$/', 'engine' => 0];
        // It compiles: the refusal is the formatter's, and compact has
        // nothing to remove.
        yield 'a pattern format refuses' => ['pattern' => self::SPACED_QUANTIFIER, 'engine' => 0];
        // PCRE refuses it too.
        yield 'a pattern that does not parse' => ['pattern' => '/(a/', 'engine' => false];
        // The lexer refuses it before the parser does.
        yield 'a pattern with a class left open' => ['pattern' => '/[a/', 'engine' => false];
    }

    /**
     * A raw line break in a pattern that is not under x where it stands is
     * a literal, not layout: shifted to the literal's indentation, it would
     * carry spaces into the pattern. A layout action is either not offered
     * or keeps what the literal matches, subject for subject.
     *
     * @param array<string, int> $subjects
     */
    #[Test]
    #[DataProvider('provideLiteralsHoldingARawLineBreak')]
    public function test_no_layout_action_changes_what_a_literal_holding_a_raw_line_break_matches(string $pattern, array $subjects): void
    {
        foreach ($subjects as $subject => $expected) {
            $this->assertSame($expected, preg_match($pattern, (string) $subject), 'The oracle on the input, '.json_encode((string) $subject));
        }

        $actions = $this->codeActionsOnLiteral(self::source($pattern, 8));

        foreach ([self::FORMAT, self::COMPACT] as $title) {
            $action = self::action($actions, $title);
            if (null === $action) {
                continue;
            }

            $rewritten = eval('return '.self::singleEdit($action)['newText'].';');
            $this->assertIsString($rewritten);
            foreach ($subjects as $subject => $expected) {
                $this->assertSame($expected, preg_match($rewritten, (string) $subject), $title.': '.json_encode($rewritten).' on '.json_encode((string) $subject));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: array<string, int>}>
     */
    public static function provideLiteralsHoldingARawLineBreak(): iterable
    {
        $shifted = "\n".str_repeat(' ', 12);

        yield 'a short pattern without x' => ['pattern' => "/a\nb/", 'subjects' => ["a\nb" => 1, "a{$shifted}b" => 0, 'ab' => 0]];
        yield 'after (?-x) in a group of an x pattern' => ['pattern' => "/(?:(?-x)a\nb)(c)(d)/x", 'subjects' => ["a\nbcd" => 1, "a{$shifted}bcd" => 0, 'abcd' => 0]];
    }

    /**
     * A blank line the formatter keeps stays empty once the continuation
     * lines are shifted: no line of the edit is indentation alone.
     */
    #[Test]
    public function test_format_action_writes_no_line_of_indentation_only(): void
    {
        $pattern = "/^a # one\n\n b # two\n\n\n c\$/x";
        $this->assertSame(1, preg_match($pattern, 'abc'), 'The oracle on the input.');

        $actions = $this->codeActionsOnLiteral(self::source($pattern, 8));
        $format = self::action($actions, self::FORMAT);
        $this->assertNotNull($format, 'No "'.self::FORMAT.'" action among: '.implode(', ', self::titles($actions)));

        $rewritten = eval('return '.self::singleEdit($format)['newText'].';');
        $this->assertIsString($rewritten);
        foreach (explode("\n", $rewritten) as $number => $line) {
            $this->assertDoesNotMatchRegularExpression('/^[ \t]+$/', $line, \sprintf('Line %d of %s', $number + 1, json_encode($rewritten)));
        }
        $this->assertStringContainsString("\n\n", (string) $rewritten, 'The blank line the author left is kept.');
        $this->assertSame(1, preg_match($rewritten, 'abc'));
    }

    /**
     * The handler formats for the target its Regex reads for: for PCRE2
     * 10.40 "{,2}" is literal text, a quantifier from 10.43 on. The action
     * is offered, and its pattern is the literal's for that target.
     */
    #[Test]
    public function test_format_action_is_offered_for_the_target_the_handler_reads_for(): void
    {
        // The oracle: "/^b{,2}$/" matches "b{,2}" only before 10.43.
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43') ? 0 : 1, preg_match('/^b{,2}$/', 'b{,2}'));
        $regex = Regex::create(['cache' => new NullCache(), 'pcre_version' => '10.40']);
        $this->handler = new CodeActionHandler(new Transport($this->output), $this->documents, $regex);
        $pattern = '/'.str_repeat('(?:ab)', 14).'b{,2}/';

        $actions = $this->codeActionsOnLiteral(self::source($pattern, 8));
        $format = self::action($actions, self::FORMAT);

        $this->assertNotNull($format, 'No "'.self::FORMAT.'" action among: '.implode(', ', self::titles($actions)));
        $rewritten = eval('return '.self::singleEdit($format)['newText'].';');
        $this->assertIsString($rewritten);
        $this->assertSame(PatternEquivalence::structure($regex->parse($pattern)), PatternEquivalence::structure($regex->parse($rewritten)));
    }

    /**
     * The line breaks inside a "(?#...)" comment are layout too: once the
     * format action is applied, the literal is what the action writes, so
     * applying it again changes nothing, however far the continuation lines
     * were shifted. A comment matches nothing: PCRE reads the result as the
     * input.
     */
    #[Test]
    public function test_format_action_applied_twice_leaves_a_comment_group_holding_a_line_feed_where_the_first_put_it(): void
    {
        $pattern = "/^(?<year>\\d{4})-(?<month>\\d{2})-(?<day>\\d{2})(?#the date,\n   then the time)T(?<hour>\\d{2}):(?<minute>\\d{2})\$/";
        $subject = '2026-10-14T09:30';
        $this->assertSame(1, preg_match($pattern, $subject, $expected), 'The oracle on the input.');
        // A literal holding a raw line break, single-quoted as an editor has it.
        $source = "<?php\n\n        preg_match('".$pattern."', \$s);\n";

        $first = self::action($this->codeActionsOnLiteral($source), self::FORMAT);
        $this->assertNotNull($first, 'No "'.self::FORMAT.'" action on the literal.');
        $once = self::applyEdit($source, $first);

        $second = self::action($this->codeActionsOnLiteral($once), self::FORMAT);
        $twice = null === $second ? $once : self::applyEdit($once, $second);

        $this->assertSame($once, $twice, 'A second format action moved the comment.');
        $rewritten = eval('return '.self::singleEdit($first)['newText'].';');
        $this->assertIsString($rewritten);
        $this->assertSame(1, preg_match($rewritten, $subject, $matches), json_encode($rewritten, \JSON_THROW_ON_ERROR));
        $this->assertSame($expected, $matches);
    }

    /**
     * The format action is withheld from a pattern the formatter refuses
     * for its spaced quantifier, whatever PCRE2 the handler reads for.
     */
    #[Test]
    #[DataProvider('provideTargets')]
    public function test_format_action_is_not_offered_for_a_spaced_quantifier_whatever_the_target(?string $pcreVersion): void
    {
        $this->assertSame(0, preg_match(self::SPACED_QUANTIFIER, ''), 'The pattern compiles.');
        $this->handler = new CodeActionHandler(new Transport($this->output), $this->documents, Regex::create(null === $pcreVersion ? ['cache' => new NullCache()] : ['cache' => new NullCache(), 'pcre_version' => $pcreVersion]));

        $actions = $this->codeActionsOnLiteral(self::source(self::SPACED_QUANTIFIER, 8));

        $this->assertNull(self::action($actions, self::FORMAT), 'Offered: '.implode(', ', self::titles($actions)));
    }

    /**
     * @return iterable<string, array{pcreVersion: ?string}>
     */
    public static function provideTargets(): iterable
    {
        yield 'the running engine' => ['pcreVersion' => null];
        yield 'PCRE2 10.40' => ['pcreVersion' => '10.40'];
    }

    /**
     * A Unicode diagnostic the client sends is answered with the quick fix
     * adding u, which names the Unicode diagnostics it fixes and only
     * those. Without u, \p{L} reads bytes: the engine finds no letter in
     * "é" until the flag is there.
     */
    #[Test]
    public function test_the_unicode_quick_fix_answers_the_diagnostics_the_client_sends(): void
    {
        $this->assertSame(0, preg_match('/^\p{L}+$/', 'é'));
        $this->assertSame(1, preg_match('/^\p{L}+$/u', 'é'));

        $unicode = ['code' => 'regex.lint.unicode.propertyWithoutU', 'message' => 'Unicode property without u'];
        $other = ['code' => 'regex.lint.flag.useless.i', 'message' => 'Useless i'];
        $source = self::source('/\p{L}+/', 0);
        $this->documents->open(self::URI, $source);
        $occurrence = $this->documents->getOccurrences(self::URI)[0];
        $unicode['range'] = ['start' => $occurrence->start, 'end' => $occurrence->end];

        $fix = self::action($this->codeActionsOnLiteral($source, [$other, $unicode]), 'Add /u flag for Unicode support');

        $this->assertNotNull($fix);
        $this->assertSame('quickfix', $fix['kind'] ?? null);
        $this->assertTrue($fix['isPreferred'] ?? null);
        $this->assertSame([$unicode], $fix['diagnostics'] ?? null);
        $this->assertSame(self::source('/\p{L}+/u', 0), self::applyEdit($source, $fix));
    }

    #[Test]
    public function test_unicode_diagnostics_are_attached_only_to_their_occurrence(): void
    {
        // Without /u, \p{L} reads the two bytes of "é" one by one and the
        // second is no letter; [a-z] means the same with or without /u.
        $this->assertSame(0, preg_match('/^\p{L}+$/', 'é'));
        $this->assertSame(1, preg_match('/^\p{L}+$/u', 'é'));
        $this->assertSame(1, preg_match('/^[a-z]+$/', 'abc'));
        $this->assertSame(preg_match('/^[a-z]+$/', 'é'), preg_match('/^[a-z]+$/u', 'é'));

        // Include two literals on each line and diagnostics inside their bodies.
        $source = "<?php\n".str_repeat("preg_match('/\\p{L}+/', \$s); preg_match('/[a-z]+/', \$s);\n", 24);
        $this->documents->open(self::URI, $source);
        $diagnostics = [];
        foreach ($this->documents->getOccurrences(self::URI) as $i => $occurrence) {
            if (0 !== $i % 2) {
                continue;
            }
            $start = $occurrence->start;
            $start['character'] += 2;
            $end = $start;
            $end['character'] += 5;
            $diagnostics[] = [
                'code' => 'regex.lint.unicode.propertyWithoutU',
                'range' => ['start' => $start, 'end' => $end],
                'message' => 'Unicode property without u',
            ];
        }
        $unrelated = [
            ['code' => 'regex.lint.unicode.propertyWithoutU'],
            ['code' => 'regex.lint.unicode.propertyWithoutU', 'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 100, 'character' => 0]]],
        ];
        $actions = $this->codeActions($source, ['line' => 0, 'character' => 0], ['line' => 25, 'character' => 0], [...array_reverse($diagnostics), ...$unrelated]);
        $fixes = self::actionsTitled($actions, 'Add /u flag for Unicode support');

        $this->assertCount(24, $fixes);
        foreach ($fixes as $i => $fix) {
            $this->assertSame([$diagnostics[$i]], $fix['diagnostics']);
        }
    }

    /**
     * Without a diagnostic from the client, the handler lints the literal
     * itself: the fix is offered all the same, naming no diagnostic. A
     * literal that already has u, or whose delimiters leave no room for a
     * flag, is offered none.
     */
    #[Test]
    #[DataProvider('provideUnicodeQuickFixes')]
    public function test_the_unicode_quick_fix_is_offered_where_the_linter_finds_a_unicode_issue(string $pattern, ?string $fixed): void
    {
        $source = self::source($pattern, 0);

        $fix = self::action($this->codeActionsOnLiteral($source), 'Add /u flag for Unicode support');

        if (null === $fixed) {
            $this->assertNull($fix);

            return;
        }

        $this->assertNotNull($fix);
        $this->assertSame([], $fix['diagnostics'] ?? null);
        $this->assertSame(self::source($fixed, 0), self::applyEdit($source, $fix));
    }

    /**
     * @return iterable<string, array{pattern: string, fixed: string|null}>
     */
    public static function provideUnicodeQuickFixes(): iterable
    {
        yield 'a property' => ['pattern' => '/\p{L}+/', 'fixed' => '/\p{L}+/u'];
        yield 'a property after flags' => ['pattern' => '/\p{L}+/i', 'fixed' => '/\p{L}+/ui'];
        // "/u" in the body is no flag: the engine reads "#/users/\p{L}+#"
        // in bytes and finds no letter in "/users/é" without the flag.
        yield 'a path holding "/u" in its body' => ['pattern' => '#/users/\p{L}+#', 'fixed' => '#/users/\p{L}+#u'];
        yield 'a literal that already has u' => ['pattern' => '/\p{L}+/u', 'fixed' => null];
        yield 'a literal without a Unicode issue' => ['pattern' => '/[a-z]+/', 'fixed' => null];
    }

    /**
     * An option of "a" keeps a shorthand to ASCII under UCP, which /u turns
     * on: "(?aW)" for \w, "(?a)" for all of them. Adding u leaves that
     * shorthand ASCII, so the quick fix is offered neither for the
     * diagnostic the client sends for it nor where the handler lints the
     * literal itself.
     */
    #[Test]
    #[DataProvider('provideShorthandsAnOptionOfAKeepsToAscii')]
    public function test_the_unicode_quick_fix_is_not_offered_for_a_shorthand_an_option_of_a_keeps_to_ascii(string $pattern, string $subject, int $offset): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: with u added, the shorthand
        // still refuses the character past ASCII.
        $this->assertSame(0, preg_match($pattern, $subject));
        $this->assertSame(0, preg_match($pattern.'u', $subject));

        $source = self::source($pattern, 0);
        $diagnostic = $this->shorthandDiagnostic($source, $offset);

        $this->assertNull(self::action($this->codeActionsOnLiteral($source, [$diagnostic]), 'Add /u flag for Unicode support'));

        $this->handler = new CodeActionHandler(new Transport($this->output), $this->documents, Regex::create(), ['unicode.shorthandWithoutU' => true]);
        $this->assertNull(self::action($this->codeActionsOnLiteral($source), 'Add /u flag for Unicode support'));
        $this->assertNotNull(self::action($this->codeActionsOnLiteral(self::source('/\w/', 0)), 'Add /u flag for Unicode support'));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, offset: int}>
     */
    public static function provideShorthandsAnOptionOfAKeepsToAscii(): iterable
    {
        yield 'word under (?aW)' => ['pattern' => '/(?aW)\w/', 'subject' => 'é', 'offset' => 5];
        yield 'word under (*UCP) and (?aW)' => ['pattern' => '/(*UCP)(?aW)\w/', 'subject' => 'é', 'offset' => 11];
        yield 'space under (?a)' => ['pattern' => '/(?a)\s/', 'subject' => "\u{A0}", 'offset' => 4];
        yield 'word in a scoped (?iaW:' => ['pattern' => '/(?iaW:\w)/', 'subject' => 'é', 'offset' => 6];
    }

    /**
     * The diagnostics are told apart in time that follows their number:
     * eight times the shorthands under "(?aW)" take about eight times as
     * long, where placing every issue again for each diagnostic took
     * sixty-four. The limit stands between the two.
     */
    #[Test]
    public function test_the_diagnostics_u_leaves_are_told_apart_in_time_linear_in_their_number(): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: with u, \w under (?aW) still
        // refuses é.
        $this->assertSame(0, preg_match('/(?aW)\w/u', 'é'));

        $requests = [];
        foreach (['short' => 250, 'long' => 2000] as $name => $count) {
            $source = self::source('/(?aW)'.str_repeat('\w-', $count).'/', 0);
            $this->documents->open(self::URI, $source);
            $span = PatternSpan::of($this->documents->getOccurrences(self::URI)[0], new PositionConverter($source));
            $diagnostics = [];
            for ($i = 0; $i < $count; $i++) {
                $diagnostics[] = ['code' => 'regex.lint.unicode.shorthandWithoutU', 'range' => $span->range(5 + 3 * $i, 7 + 3 * $i), 'message' => 'Matches only ASCII'];
            }
            $requests[$name] = function () use ($source, $diagnostics): void {
                $this->assertNull(self::action($this->codeActionsOnLiteral($source, $diagnostics), 'Add /u flag for Unicode support'));
            };
        }

        $seconds = CpuClock::leastInTurn($requests);

        $this->assertLessThan(24 * $seconds['short'], $seconds['long'], \sprintf('%.1f ms for 250 diagnostics, %.1f ms for 2,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
    }

    /**
     * Where u lifts some of the Unicode diagnostics of a literal and not the
     * shorthand an option of "a" keeps to ASCII, the quick fix is offered
     * for the ones it lifts and names only those.
     */
    #[Test]
    public function test_the_unicode_quick_fix_names_only_the_diagnostics_u_lifts(): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: with u, the first \w reads é and
        // the one under (?aW) does not; \p{L} reads é with u only.
        $this->assertSame(1, preg_match('/^\w(?aW:\w)$/u', 'éa'));
        $this->assertSame(0, preg_match('/^\w(?aW:\w)$/u', 'aé'));
        $this->assertSame(0, preg_match('/^\p{L}$/', 'é'));
        $this->assertSame(1, preg_match('/^(?aW)\p{L}$/u', 'é'));

        $source = self::source('/\w(?aW:\w)/', 0);
        $lifted = $this->shorthandDiagnostic($source, 0);
        $kept = $this->shorthandDiagnostic($source, 7);
        $fix = self::action($this->codeActionsOnLiteral($source, [$lifted, $kept]), 'Add /u flag for Unicode support');
        $this->assertNotNull($fix);
        $this->assertSame([$lifted], $fix['diagnostics'] ?? null);
        $this->assertSame(self::source('/\w(?aW:\w)/u', 0), self::applyEdit($source, $fix));

        $source = self::source('/(?aW)\w\p{L}/', 0);
        $kept = $this->shorthandDiagnostic($source, 5);
        $property = $this->shorthandDiagnostic($source, 7, 'regex.lint.unicode.propertyWithoutU', 12);
        $fix = self::action($this->codeActionsOnLiteral($source, [$kept, $property]), 'Add /u flag for Unicode support');
        $this->assertNotNull($fix);
        $this->assertSame([$property], $fix['diagnostics'] ?? null);
    }

    /**
     * The quick fix adds the flag and nothing else: the literal keeps its
     * quotes and every escape it spells, a NUL byte, a line break or a flag
     * included, rather than being written again from its value, which
     * splits a NUL into a concatenation and a "\n" into a raw line break.
     */
    #[Test]
    #[DataProvider('provideLiteralsTheUnicodeFixKeeps')]
    public function test_the_unicode_quick_fix_inserts_the_flag_alone(string $literal, string $fixed): void
    {
        $pattern = eval('return '.$literal.';');
        $this->assertIsString($pattern);
        $expected = eval('return '.$fixed.';');
        // The fixed literal spells the pattern with u right after its
        // closing delimiter, which the engine compiles.
        $this->assertSame(substr_replace($pattern, 'u', (int) strrpos($pattern, '/') + 1, 0), $expected);
        // PHP before 8.2 refuses a NUL byte written raw in a pattern; its
        // "\0" escape is the same byte to the engine.
        $this->assertSame(0, preg_match(\PHP_VERSION_ID >= 80200 ? $expected : str_replace("\0", '\0', $expected), ''));

        $source = "<?php\n\npreg_match(".$literal.", \$s);\n";
        $fix = self::action($this->codeActions($source, ['line' => 2, 'character' => 12], ['line' => 2, 'character' => 12]), 'Add /u flag for Unicode support');

        if (\PHP_VERSION_ID < 80200 && str_contains($pattern, "\0")) {
            // The engine refuses the pattern there: no fix is offered on it.
            $this->assertNull($fix);

            return;
        }

        $this->assertNotNull($fix);
        $edit = self::singleEdit($fix);
        $this->assertSame('u', $edit['newText']);
        $this->assertSame($edit['range']['start'], $edit['range']['end'], 'An insertion: nothing of the literal is replaced.');
        $this->assertSame("<?php\n\npreg_match(".$fixed.", \$s);\n", self::applyEdit($source, $fix));
    }

    /**
     * @return iterable<string, array{literal: string, fixed: string}>
     */
    public static function provideLiteralsTheUnicodeFixKeeps(): iterable
    {
        yield 'a line break spelled \n' => ['literal' => '"/\p{L}\n/"', 'fixed' => '"/\p{L}\n/u"'];
        yield 'a NUL byte spelled \0' => ['literal' => '"/\0?\p{L}/"', 'fixed' => '"/\0?\p{L}/u"'];
        yield 'a binary string' => ['literal' => "b'/\\p{L}/'", 'fixed' => "b'/\\p{L}/u'"];
        yield 'a flag spelled \x69' => ['literal' => '"/\p{L}/\x69"', 'fixed' => '"/\p{L}/u\x69"'];
        yield 'an escaped quote' => ['literal' => "'/it\\'s|\\p{L}/'", 'fixed' => "'/it\\'s|\\p{L}/u'"];
    }

    /**
     * Nette's Strings::match(..., utf8: true) adds u to the pattern its
     * literal spells: a rewrite of what the call reads is written back
     * without it, as the literal held it.
     */
    #[Test]
    public function test_a_rewrite_leaves_out_the_modifiers_the_call_adds(): void
    {
        foreach (['ac', 'bc', 'cc', 'éc'] as $subject) {
            $this->assertSame(preg_match('/(?:a|b)c/u', $subject), preg_match('/[ab]c/u', $subject));
        }

        $source = "<?php\n\nuse Nette\\Utils\\Strings;\nStrings::match(\$s, '/(?:a|b)c/i', utf8: true);\n";
        $this->documents->open(self::URI, $source);
        $this->assertSame('/(?:a|b)c/iu', $this->documents->getOccurrences(self::URI)[0]->pattern, 'The call reads the literal with u.');

        $actions = $this->codeActions($source, ['line' => 3, 'character' => 21], ['line' => 3, 'character' => 21]);

        $optimization = self::action($actions, 'Apply regex optimization');
        $this->assertNotNull($optimization);
        $this->assertSame("'/[ab]c/i'", self::singleEdit($optimization)['newText']);
    }

    /**
     * One of each modifier the call adds is taken from the flags, the last
     * written; a rewrite whose flags no longer hold one is not written.
     */
    #[Test]
    #[DataProvider('provideModifiersTheCallAdds')]
    public function test_the_modifiers_the_call_adds_are_taken_from_the_flags(string $pattern, string $added, ?string $written): void
    {
        $method = (new \ReflectionClass($this->handler))->getMethod('withoutAddedModifiers');

        $this->assertSame($written, $method->invoke(null, $pattern, $added));
    }

    /**
     * @return iterable<string, array{pattern: string, added: string, written: string|null}>
     */
    public static function provideModifiersTheCallAdds(): iterable
    {
        yield 'none added' => ['pattern' => '/a/i', 'added' => '', 'written' => '/a/i'];
        yield 'u added' => ['pattern' => '/[ab]c/iu', 'added' => 'u', 'written' => '/[ab]c/i'];
        yield 'u added to a literal holding u' => ['pattern' => '/a/uxu', 'added' => 'u', 'written' => '/a/ux'];
        yield 'a "u" in the body is no flag' => ['pattern' => '#/u#', 'added' => 'u', 'written' => null];
        yield 'flags without it' => ['pattern' => '/a/x', 'added' => 'u', 'written' => null];
    }

    /**
     * A literal two calls read, one adding u: a rewrite is written once,
     * and only when both calls read the same new literal. Writing what
     * the call with u reads would change what preg_match() matches: "é{2}"
     * repeats the second byte of "é" without u, the whole letter with it.
     */
    #[Test]
    public function test_a_literal_two_calls_read_is_rewritten_only_as_both_read_it(): void
    {
        $this->assertSame(1, preg_match('/^é{2}$/', "é\xA9"));
        $this->assertSame(0, preg_match('/^é{2}$/', 'éé'));
        $this->assertSame(1, preg_match('/^é{2}$/u', 'éé'));

        $pattern = '/^(?:alpha|beta|gamma)é{2}(?:delta|epsilon|zeta)(?:eta|theta|iota)(?:kappa|lambda|mu)(?:nu|xi)$/';
        $shared = "<?php\n\nuse Nette\\Utils\\Strings;\nconst RE = '".$pattern."';\npreg_match(RE, \$s); Strings::match(\$s, RE, utf8: true);\n";
        $this->documents->open(self::URI, $shared);
        $this->assertSame([$pattern, $pattern.'u'], array_map(static fn ($occurrence): string => $occurrence->pattern, $this->documents->getOccurrences(self::URI)));

        $formats = self::actionsTitled($this->codeActions($shared, ['line' => 3, 'character' => 14], ['line' => 3, 'character' => 14]), self::FORMAT);

        $this->assertCount(1, $formats);
        $formatted = eval('return '.self::singleEdit($formats[0])['newText'].';');
        $this->assertIsString($formatted);
        $this->assertStringEndsWith('/x', $formatted);
        $subject = "alphaé\xA9deltaetakappanu";
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($formatted, $subject), 'preg_match() reads the layout as it read the literal.');

        // A raw byte above 0x7F: the call with u refuses the literal, so
        // it reads no rewrite, and none is written for preg_match() alone.
        $refused = "<?php\n\nuse Nette\\Utils\\Strings;\nconst RE = \"/(?:a|b)\\xff/\";\npreg_match(RE, \$s); Strings::match(\$s, RE, utf8: true);\n";
        $alone = "<?php\n\nuse Nette\\Utils\\Strings;\nconst RE = \"/(?:a|b)\\xff/\";\npreg_match(RE, \$s);\n";
        $this->documents->open(self::URI, $refused);
        $readings = array_map(static fn ($occurrence): string => $occurrence->pattern, $this->documents->getOccurrences(self::URI));
        $this->assertCount(2, $readings);
        $this->assertStringEndsWith("\xff/", $readings[0]);
        $this->assertSame($readings[0].'u', $readings[1], 'The second call reads the literal with u.');
        $this->assertSame(0, preg_match($readings[0], 'a'));
        $this->assertFalse(@preg_match($readings[1], 'a'));

        $this->assertNull(self::action($this->codeActions($refused, ['line' => 3, 'character' => 14], ['line' => 3, 'character' => 14]), 'Apply regex optimization'));
        $this->assertNotNull(self::action($this->codeActions($alone, ['line' => 3, 'character' => 14], ['line' => 3, 'character' => 14]), 'Apply regex optimization'));
    }

    /**
     * The other open documents read the literal too, through the constant
     * that holds it: a rewrite is offered only when each of those calls
     * reads the same new literal. Under u, \d takes every decimal digit
     * where [0-9] takes ten, so the rewrite preg_match() reads alike would
     * change what the call adding u matches.
     *
     * @param string|null $other   the other document, open; null when none is
     * @param string|null $offered the rewrite offered on the literal; null when none is
     */
    #[Test]
    #[DataProvider('provideCallsOfOtherOpenDocuments')]
    public function test_a_literal_another_open_document_reads_is_rewritten_only_as_both_read_it(string $declaration, ?string $other, ?string $offered): void
    {
        $this->assertSame([0, 0], [preg_match('/^[0-9]+$/', '٣'), preg_match('/^\d+$/', '٣')]);
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);

        if (null !== $other) {
            $this->documents->open(self::OTHER_URI, $other);
        }

        $action = self::action($this->actionsOnTheDigits($declaration), 'Apply regex optimization');

        $this->assertSame($offered, null === $action ? null : self::singleEdit($action)['newText']);
    }

    /**
     * @return iterable<string, array{declaration: string, other: string|null, offered: string|null}>
     */
    public static function provideCallsOfOtherOpenDocuments(): iterable
    {
        $strings = "<?php\n\nuse Nette\\Utils\\Strings;\n\n";
        $digits = "const RE = '/^[0-9]+$/';";

        yield 'no other document open' => ['declaration' => $digits, 'other' => null, 'offered' => "'/^\\\\d+$/'"];
        yield 'a call reading the literal with u' => ['declaration' => $digits, 'other' => $strings.'Strings::match($s, P::RE, utf8: true);', 'offered' => null];
        yield 'a call reading the literal as it is' => ['declaration' => $digits, 'other' => $strings.'Strings::match($s, P::RE);', 'offered' => "'/^\\\\d+$/'"];
        yield 'two calls, one reading the literal with u' => ['declaration' => $digits, 'other' => $strings.'preg_match(P::RE, $s); Strings::match($s, P::RE, utf8: true);', 'offered' => null];
        yield 'a call reading the literal through a constant of its own' => ['declaration' => $digits, 'other' => $strings.'final class Q { const ALIAS = P::RE; function q($s) { Strings::match($s, self::ALIAS, utf8: true); } }', 'offered' => null];
        yield 'a call reading another literal with u' => ['declaration' => $digits." const LETTERS = '/^[a-c]+$/';", 'other' => $strings.'Strings::match($s, P::LETTERS, utf8: true);', 'offered' => "'/^\\\\d+$/'"];
        yield 'a call reading a literal spelled alike on another line' => ['declaration' => $digits."\n    const SAME = '/^[0-9]+$/';", 'other' => $strings.'Strings::match($s, P::SAME, utf8: true);', 'offered' => "'/^\\\\d+$/'"];
    }

    /**
     * A call may read the literal and give no pattern of it: what it adds,
     * or the function it calls, is known at run time only, or the value is
     * the default of a parameter. No rewrite is offered then, unless what
     * the call reads is known and reads the rewrite alike.
     *
     * @param string      $also    what follows the class that declares the literal, in its document
     * @param string|null $other   the other document, open; null when none is
     * @param bool        $offered whether the rewrite preg_match() reads alike is offered
     */
    #[Test]
    #[DataProvider('provideCallsKnownAtRunTime')]
    public function test_a_literal_a_call_may_read_otherwise_is_not_rewritten(string $also, ?string $other, bool $offered): void
    {
        $this->assertSame([0, 0], [preg_match('/^[0-9]+$/', '٣'), preg_match('/^\d+$/', '٣')]);
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);

        if (null !== $other) {
            $this->documents->open(self::OTHER_URI, $other);
        }

        $action = self::action($this->actionsOnTheDigits("const RE = '/^[0-9]+$/';", $also), 'Apply regex optimization');

        $this->assertSame($offered, null !== $action);
        $this->assertCount(1, $this->documents->getOccurrences(self::URI), 'The document holds the pattern preg_match() reads, and no other.');
    }

    /**
     * @return iterable<string, array{also: string, other: string|null, offered: bool}>
     */
    public static function provideCallsKnownAtRunTime(): iterable
    {
        $strings = "<?php\n\nuse Nette\\Utils\\Strings;\n\n";
        $calls = [
            'a flag of a variable' => ['Strings::match($s, P::RE, utf8: $u);', false],
            'a flag of a property' => ['Strings::match($s, P::RE, utf8: $this->utf8);', false],
            'a spread' => ['Strings::match($s, P::RE, ...$options);', false],
            'a call of $m' => ['preg_match("/a/", $s); $m($s, P::RE, utf8: true);', false],
            'u joined to the literal' => ["preg_match(P::RE . 'u', \$s);", false],
            'the default of a parameter, read with u' => ['function f($s, $re = P::RE) { Strings::match($s, $re, utf8: true); }', false],
            'the default of a parameter, read with a flag of a variable' => ['function f($s, $u, $re = P::RE) { Strings::match($s, $re, utf8: $u); }', false],
            'the default of a parameter, read as it is' => ['function f($s, $re = P::RE) { preg_match($re, $s); }', true],
            'a flag of a variable on another literal' => ["Strings::match(\$s, '/^[a-c]+$/', utf8: \$u);", true],
        ];
        foreach ($calls as $name => [$call, $offered]) {
            yield $name.', in the other document' => ['also' => '', 'other' => $strings.$call, 'offered' => $offered];
            if ('a flag of a variable on another literal' !== $name && 'a call of $m' !== $name) {
                yield $name.', in the same document' => ['also' => ' '.str_replace('Strings::', '\Nette\Utils\Strings::', $call), 'other' => null, 'offered' => $offered];
            }
        }
        yield 'a call of $m, in the same document' => ['also' => ' $m($s, P::RE, utf8: true);', 'other' => null, 'offered' => false];
        // A literal another document holds, spelled alike on the same line.
        yield 'a flag of a variable on a literal of the other document' => ['also' => '', 'other' => "<?php\n\nfinal class Q {\n    const RE = '/^[0-9]+$/';\n    function q(\$s, \$u) { \\Nette\\Utils\\Strings::match(\$s, self::RE, utf8: \$u); }\n}\n", 'offered' => true];
        // The literal of another line, spelled alike, is another literal.
        yield 'a flag of a variable on a literal of another line' => ['also' => " }\n    const SAME = '/^[0-9]+$/';\n    function q() {", 'other' => $strings.'Strings::match($s, P::SAME, utf8: $u);', 'offered' => true];
    }

    /**
     * What a call may read is read again with each text of its document,
     * and with the declarations of the others.
     */
    #[Test]
    public function test_a_reading_known_at_run_time_follows_the_edits_and_the_closing_of_its_document(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);

        $other = static fn (string $flag): string => "<?php\n\n\\Nette\\Utils\\Strings::match(\$s, P::RE, utf8: ".$flag.");\n";
        $offered = fn (): bool => null !== self::action($this->actionsOnTheDigits("const RE = '/^[0-9]+$/';"), 'Apply regex optimization');

        $this->documents->open(self::OTHER_URI, $other('$u'));
        $this->assertFalse($offered());
        $this->documents->update(self::OTHER_URI, $other('false'));
        $this->assertTrue($offered());
        $this->documents->update(self::OTHER_URI, $other('$u'));
        $this->assertFalse($offered());
        $this->documents->close(self::OTHER_URI);
        $this->assertTrue($offered());

        // The constant the call names is declared by a third document,
        // opened after the call was read.
        $this->documents->open(self::OTHER_URI, "<?php\n\n\\Nette\\Utils\\Strings::match(\$s, Q::ALIAS, utf8: \$u);\n");
        $this->assertTrue($offered());
        $this->documents->open('file:///c.php', "<?php\n\nfinal class Q { const ALIAS = P::RE; }\n");
        $this->assertFalse($offered());
    }

    /**
     * A document may read its own literal through a constant of another
     * file: that call counts as one of another document does.
     */
    #[Test]
    public function test_a_literal_read_back_through_another_file_is_rewritten_only_as_both_read_it(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);

        $this->documents->open(self::OTHER_URI, "<?php\n\nfinal class Q { const ALIAS = P::RE; }\n");

        $this->assertNotNull(self::action($this->actionsOnTheDigits("const RE = '/^[0-9]+$/';"), 'Apply regex optimization'));
        $this->assertNull(self::action($this->actionsOnTheDigits("const RE = '/^[0-9]+$/';", ' \Nette\Utils\Strings::match($s, Q::ALIAS, utf8: true);'), 'Apply regex optimization'));
    }

    /**
     * An edit that moves the literal along its line changes no pattern the
     * other document reads, which is not read again: the call still counts.
     * Once that document is closed, nothing is known of its calls.
     */
    #[Test]
    public function test_a_call_of_another_document_counts_after_the_literal_moved_and_until_it_is_closed(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);

        $this->documents->open(self::URI, self::digitsReadBy("const RE = '/^[0-9]+$/';"));
        $this->documents->open(self::OTHER_URI, "<?php\n\n\\Nette\\Utils\\Strings::match(\$s, P::RE, utf8: true);\n");
        $moved = "/* ten digits */ const RE = '/^[0-9]+$/';";
        $this->assertSame([], $this->documents->update(self::URI, self::digitsReadBy($moved)), 'No other document is read again.');

        $this->assertNull(self::action($this->actionsOnTheDigits($moved), 'Apply regex optimization'));

        $this->documents->close(self::OTHER_URI);

        $this->assertNotNull(self::action($this->actionsOnTheDigits($moved), 'Apply regex optimization'));
    }

    /**
     * An edit inside a pattern of the other document is read in place: the
     * calls after it are kept as they were read, the literal they read too.
     */
    #[Test]
    public function test_a_call_of_another_document_counts_after_an_edit_read_in_place_before_it(): void
    {
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);

        $other = static fn (string $pattern): string => "<?php\n\npreg_match('".$pattern."', \$s);\n\\Nette\\Utils\\Strings::match(\$s, P::RE, utf8: true);\n";
        $this->documents->open(self::URI, self::digitsReadBy("const RE = '/^[0-9]+$/';"));
        $this->documents->open(self::OTHER_URI, $other('/a/'));
        $this->documents->update(self::OTHER_URI, $other('/ab/'));

        $this->assertNull(self::action($this->actionsOnTheDigits("const RE = '/^[0-9]+$/';"), 'Apply regex optimization'));
    }

    /**
     * A rewrite both documents read alike is offered: the layout of a
     * pattern under x reads the same with u and without it.
     */
    #[Test]
    public function test_a_layout_every_open_document_reads_alike_is_offered(): void
    {
        $pattern = '/^(?:alpha|beta|gamma)-(?:delta|epsilon|zeta)-(?:eta|theta|iota)-(?:kappa|lambda|mu)-(?:nu|xi)$/';
        // Two subjects it matches; one with a space, which a layout must not
        // let in, and others it refuses.
        $subjects = ['alpha-delta-eta-kappa-nu', "gamma-zeta-iota-mu-xi\n", 'alpha - delta-eta-kappa-nu', "alpha-\n delta-eta-kappa-nu", 'alpha-delta-eta-kappa', 'ALPHA-delta-eta-kappa-nu', ''];
        $answers = static fn (string $read): array => array_map(static fn (string $subject): int|false => preg_match($read, $subject), $subjects);
        $this->assertSame([1, 1, 0, 0, 0, 0, 0], $answers($pattern));
        $this->assertSame([1, 1, 0, 0, 0, 0, 0], $answers($pattern.'u'));

        $this->documents->open(self::OTHER_URI, "<?php\n\n\\Nette\\Utils\\Strings::match(\$s, P::RE, utf8: true);\n");

        $format = self::action($this->actionsOnTheDigits("const RE = '".$pattern."';"), self::FORMAT);

        $this->assertNotNull($format);
        $formatted = eval('return '.self::singleEdit($format)['newText'].';');
        $this->assertIsString($formatted);
        $this->assertNotSame($pattern, $formatted);
        $this->assertSame([1, 1, 0, 0, 0, 0, 0], $answers($formatted));
        $this->assertSame([1, 1, 0, 0, 0, 0, 0], $answers($formatted.'u'));
    }

    #[Test]
    public function test_the_engine_reads_a_path_holding_slash_u_in_bytes_without_the_flag(): void
    {
        $this->assertSame(0, preg_match('#^/users/\p{L}+$#', '/users/é'));
        $this->assertSame(1, preg_match('#^/users/\p{L}+$#u', '/users/é'));
    }

    /**
     * A pattern the parser refuses gets no action from the linter's route,
     * nor any other; a Unicode diagnostic the client sends for a literal
     * with no closing delimiter is answered with no fix either, there being
     * no place for the flag.
     *
     * @param list<array<string, mixed>> $diagnostics
     */
    #[Test]
    #[DataProvider('provideLiteralsWithoutAFix')]
    public function test_no_action_is_offered_on_a_literal_the_parser_refuses(string $pattern, array $diagnostics): void
    {
        $this->assertFalse(@preg_match($pattern, ''), 'Oracle: PHP refuses the pattern.');

        $this->assertSame([], $this->codeActionsOnLiteral(self::source($pattern, 0), $diagnostics));
    }

    /**
     * @return iterable<string, array{pattern: string, diagnostics: list<array<string, mixed>>}>
     */
    public static function provideLiteralsWithoutAFix(): iterable
    {
        yield 'an unclosed group' => ['pattern' => '/(\p{L}/', 'diagnostics' => []];
        yield 'no closing delimiter, a Unicode diagnostic sent' => ['pattern' => '/\p{L}', 'diagnostics' => [['code' => 'regex.lint.unicode.propertyWithoutU']]];
    }

    /**
     * Thousands of letters before one repeated in its last byte: the
     * optimizer gave up on them, and the answer to the editor with it.
     */
    #[Test]
    public function test_a_literal_of_thousands_of_letters_is_offered_its_actions(): void
    {
        $pattern = '/^'.str_repeat('éèà', 1500).'é{1}é*é{1}\xC3/';
        $shorter = '/^'.str_repeat('éèà', 1500).'éé*é\xC3/';
        // Without u the "*" repeats the last byte of the letter alone.
        foreach (["é\xC3é\xC3" => 1, "ééé\xC3" => 1, "éé\xC3" => 0] as $end => $found) {
            $subject = str_repeat('éèà', 1500).$end;
            $this->assertSame([$found, $found], [preg_match($pattern, $subject), preg_match($shorter, $subject)], 'Oracle: '.bin2hex($end));
        }

        $actions = $this->codeActionsOnLiteral(self::source($pattern, 0), []);
        $this->assertNotNull(self::action($actions, 'Format pattern over lines'));
        $optimization = self::action($actions, 'Apply regex optimization');
        $this->assertNotNull($optimization);
        $this->assertSame(var_export($shorter, true), self::singleEdit($optimization)['newText']);
    }

    /**
     * A range that ends before the literal starts, or starts after it
     * ends, offers nothing; one on the literal offers its actions.
     */
    #[Test]
    public function test_only_a_range_reaching_the_literal_is_offered_its_actions(): void
    {
        $source = "<?php\n\n\$x = 1; preg_match('/\\p{L}+/', \$s); \$y = 2;\n";

        $before = $this->codeActions($source, ['line' => 2, 'character' => 0], ['line' => 2, 'character' => 3]);
        $after = $this->codeActions($source, ['line' => 2, 'character' => 40], ['line' => 2, 'character' => 42]);
        $on = $this->codeActions($source, ['line' => 2, 'character' => 20], ['line' => 2, 'character' => 22]);

        $this->assertSame([], $before);
        $this->assertSame([], $after);
        $this->assertNotNull(self::action($on, 'Add /u flag for Unicode support'));
    }

    /**
     * A class whose constant RE preg_match() reads, $also running after it.
     */
    private static function digitsReadBy(string $declaration, string $also = ''): string
    {
        return "<?php\n\nfinal class P {\n    ".$declaration."\n    function p(\$s) { preg_match(self::RE, \$s);".$also." }\n}\n";
    }

    /**
     * The code actions offered with the cursor in the literal of RE.
     *
     * @return list<array<mixed>>
     */
    private function actionsOnTheDigits(string $declaration, string $also = ''): array
    {
        $position = ['line' => 3, 'character' => 4 + (int) strpos($declaration, "RE = '") + \strlen("RE = '") + 1];

        return $this->codeActions(self::digitsReadBy($declaration, $also), $position, $position);
    }

    /**
     * The diagnostic the server publishes for the body bytes $offset to
     * $end of the file's only literal, two bytes, a shorthand, by default.
     *
     * @return array{code: string, range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, message: string}
     */
    private function shorthandDiagnostic(string $source, int $offset, string $code = 'regex.lint.unicode.shorthandWithoutU', ?int $end = null): array
    {
        $this->documents->open(self::URI, $source);
        $occurrence = $this->documents->getOccurrences(self::URI)[0];

        return [
            'code' => $code,
            'range' => PatternSpan::of($occurrence, new PositionConverter($source))->range($offset, $end ?? $offset + 2),
            'message' => 'Matches only ASCII',
        ];
    }

    /**
     * A one-statement PHP file: the literal on a line indented $indent spaces.
     */
    private static function source(string $pattern, int $indent): string
    {
        return "<?php\n\n".str_repeat(' ', $indent).'preg_match('.var_export($pattern, true).", \$s);\n";
    }

    /**
     * The code actions offered with the cursor just inside the opening quote
     * of the file's only preg_match() literal, the client sending the
     * diagnostics given in the request's context.
     *
     * @param list<array<string, mixed>> $diagnostics
     *
     * @return list<array<mixed>>
     */
    private function codeActionsOnLiteral(string $source, array $diagnostics = []): array
    {
        $offset = strpos($source, "preg_match('");
        $this->assertIsInt($offset);
        $offset += \strlen("preg_match('");
        $line = substr_count($source, "\n", 0, $offset);
        $character = $offset - (int) strrpos("\n".substr($source, 0, $offset), "\n");
        $position = ['line' => $line, 'character' => $character];

        return $this->codeActions($source, $position, $position, $diagnostics);
    }

    /**
     * The code actions offered on a range of the document, the client
     * sending the diagnostics given in the request's context.
     *
     * @param array{line: int, character: int} $start
     * @param array{line: int, character: int} $end
     * @param list<array<string, mixed>>       $diagnostics
     *
     * @return list<array<mixed>>
     */
    private function codeActions(string $source, array $start, array $end, array $diagnostics = []): array
    {
        $this->documents->open(self::URI, $source);

        // The answer to this request alone.
        $stream = $this->output;
        ftruncate($stream, 0);
        rewind($stream);

        $this->handler->handle(new Message(
            jsonrpc: '2.0',
            method: 'textDocument/codeAction',
            id: 1,
            params: [
                'textDocument' => ['uri' => self::URI],
                'range' => ['start' => $start, 'end' => $end],
                'context' => ['diagnostics' => $diagnostics],
            ],
        ));

        rewind($stream);
        $output = (string) stream_get_contents($stream);
        $body = json_decode(substr($output, (int) strpos($output, "\r\n\r\n") + 4), true);
        $this->assertIsArray($body);
        $this->assertIsArray($body['result'] ?? null);

        $actions = [];
        foreach ($body['result'] as $action) {
            $this->assertIsArray($action);
            $actions[] = $action;
        }

        return $actions;
    }

    /**
     * @param list<array<mixed>> $actions
     *
     * @return array<mixed>|null
     */
    private static function action(array $actions, string $title): ?array
    {
        foreach ($actions as $action) {
            if ($title === ($action['title'] ?? null)) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @param list<array<mixed>> $actions
     *
     * @return list<array<mixed>>
     */
    private static function actionsTitled(array $actions, string $title): array
    {
        return array_values(array_filter($actions, static fn (array $action): bool => $title === ($action['title'] ?? null)));
    }

    /**
     * @param list<array<mixed>> $actions
     *
     * @return list<string>
     */
    private static function titles(array $actions): array
    {
        return array_map(static fn (array $action): string => \is_string($action['title'] ?? null) ? $action['title'] : '?', $actions);
    }

    /**
     * The one text edit of an action, on the one document.
     *
     * @param array<mixed> $action
     *
     * @return array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}
     */
    private static function singleEdit(array $action): array
    {
        $edit = $action['edit'] ?? null;
        self::assertIsArray($edit);
        $changes = $edit['changes'] ?? null;
        self::assertIsArray($changes);
        self::assertSame([self::URI], array_keys($changes));
        $edits = $changes[self::URI];
        self::assertIsArray($edits);
        self::assertCount(1, $edits);
        $single = $edits[0];
        self::assertIsArray($single);
        $newText = $single['newText'] ?? null;
        self::assertIsString($newText);
        $range = $single['range'] ?? null;
        self::assertIsArray($range);

        return [
            'range' => ['start' => self::position($range['start'] ?? null), 'end' => self::position($range['end'] ?? null)],
            'newText' => $newText,
        ];
    }

    /**
     * @return array{line: int, character: int}
     */
    private static function position(mixed $position): array
    {
        self::assertIsArray($position);
        $line = $position['line'] ?? null;
        $character = $position['character'] ?? null;
        self::assertIsInt($line);
        self::assertIsInt($character);

        return ['line' => $line, 'character' => $character];
    }

    /**
     * The source with the action's edit applied (ASCII only, so LSP
     * characters are bytes).
     *
     * @param array<mixed> $action
     */
    private static function applyEdit(string $source, array $action): string
    {
        $edit = self::singleEdit($action);
        $lines = explode("\n", $source);
        $offset = static function (array $position) use ($lines): int {
            $before = 0;
            for ($i = 0; $i < $position['line']; $i++) {
                $before += \strlen($lines[$i]) + 1;
            }

            return $before + $position['character'];
        };
        $start = $offset($edit['range']['start']);
        $end = $offset($edit['range']['end']);

        return substr($source, 0, $start).$edit['newText'].substr($source, $end);
    }

    /**
     * Every string over the letters, up to the length.
     *
     * @return list<string>
     */
    private static function subjects(string $letters, int $length): array
    {
        $all = [''];
        $layer = [''];
        for ($size = 1; $size <= $length; $size++) {
            $next = [];
            foreach ($layer as $prefix) {
                foreach (str_split($letters) as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            $all = [...$all, ...$next];
            $layer = $next;
        }

        return $all;
    }
}
