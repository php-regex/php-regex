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

namespace PHPRegex\Tests\Unit\Engine;

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Engine\PcreError;
use PHPRegex\Parser\Engine\PcreLimits;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Tests\Support\CpuClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The one door a pattern the library was given goes through to the running
 * engine: without the JIT, without a warning, with the limits it was asked
 * for and the ini left as it was found.
 *
 * Every expectation below is read from the running engine itself (the
 * oracle helpers), never written from memory.
 */
final class PcreEngineTest extends TestCase
{
    private string $jit = '';

    private string $backtrackLimit = '';

    private string $recursionLimit = '';

    /**
     * @var list<string>
     */
    private array $leaked = [];

    protected function setUp(): void
    {
        $this->jit = (string) \ini_get('pcre.jit');
        $this->backtrackLimit = (string) \ini_get('pcre.backtrack_limit');
        $this->recursionLimit = (string) \ini_get('pcre.recursion_limit');
        $this->leaked = [];
    }

    protected function tearDown(): void
    {
        \ini_set('pcre.jit', $this->jit);
        \ini_set('pcre.backtrack_limit', $this->backtrackLimit);
        \ini_set('pcre.recursion_limit', $this->recursionLimit);
    }

    #[Test]
    #[DataProvider('provideAnswersWithoutARun')]
    public function test_limits_were_not_set_reads_only_the_answer_of_no_run(PcreMatch $match, bool $notSet): void
    {
        $this->assertSame($notSet, PcreEngine::limitsWereNotSet($match));
    }

    /**
     * @return iterable<string, array{match: PcreMatch, notSet: bool}>
     */
    public static function provideAnswersWithoutARun(): iterable
    {
        yield 'ini_set() disabled' => ['match' => new PcreMatch(null, [], 'The PCRE limits could not be set: ini_set() is disabled', \PREG_INTERNAL_ERROR), 'notSet' => true];
        yield 'a limit refused' => ['match' => new PcreMatch(null, [], 'The PCRE limits could not be set: ini_set() refused pcre.recursion_limit', \PREG_INTERNAL_ERROR), 'notSet' => true];
        yield 'the engine\'s own internal error' => ['match' => new PcreMatch(null, [], 'Internal error', \PREG_INTERNAL_ERROR), 'notSet' => false];
        yield 'the same words under another code' => ['match' => new PcreMatch(null, [], 'The PCRE limits could not be set: ini_set() is disabled', \PREG_BACKTRACK_LIMIT_ERROR), 'notSet' => false];
        yield 'no error' => ['match' => new PcreMatch(true), 'notSet' => false];
    }

    #[Test]
    #[DataProvider('provideCompilablePatterns')]
    public function test_compile_returns_null_for_a_pattern_the_engine_compiles(string $pattern): void
    {
        $this->assertNull($this->oracleCompileError($pattern), 'The oracle refuses the case itself.');

        $this->assertNull($this->withoutWarnings(static fn (): ?PcreError => (new PcreEngine())->compile($pattern)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCompilablePatterns(): iterable
    {
        yield 'slash delimiter with flags' => ['/a(b)c/i'];
        yield 'bracket delimiter' => ['(a(b))'];
        yield 'star delimiter, held by the verb' => ['*a\\*+b*'];
        yield 'underscore delimiter, held by the verb' => ['_a\\_b_'];
        yield 'closing parenthesis delimiter, held by the verb' => [')a\\)b)'];
        yield 'leading white space before the delimiter' => [" \n/a/"];
        yield 'a start verb of its own' => ['/(*UTF)é/'];
        yield 'already without the JIT' => ['/(*NO_JIT)a/'];
        yield 'extended mode with a comment' => ["/a # comment\n b/x"];
        yield 'empty body' => ['//'];
    }

    /**
     * A match of the empty string compiles the pattern too, and may last for
     * ever: PCRE2 counts the steps of each attempt apart, and starts one
     * again for each "(*SKIP:n)" whose mark it did not find. Nothing is
     * matched to say that the pattern compiles.
     */
    #[Test]
    #[DataProvider('providePatternsWhoseEmptyMatchLasts')]
    public function test_compile_does_not_match_the_empty_string(string $few, string $many): void
    {
        foreach ([$few, $many] as $pattern) {
            $this->assertNull($this->oracleCompileError($pattern), 'The oracle refuses the case itself.');
            $this->assertNull((new PcreEngine())->compile($pattern), $pattern);
        }

        [$short, $long] = CpuClock::leastInTurn([
            static function () use ($few): void {
                (new PcreEngine())->compile($few);
            },
            static function () use ($many): void {
                (new PcreEngine())->compile($many);
            },
        ]);

        $this->assertLessThan(32 * $short, $long, \sprintf('%.2f then %.2f ms.', 1000 * $short, 1000 * $long));
    }

    /**
     * @return iterable<string, array{few: string, many: string}>
     */
    public static function providePatternsWhoseEmptyMatchLasts(): iterable
    {
        yield 'four choices more' => ['few' => '/(?:|(?=)){8}(*SKIP:n)(*F)/', 'many' => '/(?:|(?=)){12}(*SKIP:n)(*F)/'];
        // Each attempt walks one branch more than the one before it.
        yield 'an attempt again for each branch' => ['few' => '/(?:'.str_repeat('|', 600).')\G(*F)/', 'many' => '/(?:'.str_repeat('|', 600).')\G(*SKIP:n)(*F)/'];
    }

    /**
     * Under a limit no match gets past, the pattern compiles all the same,
     * and nothing is left in preg_last_error().
     */
    #[Test]
    public function test_compile_leaves_no_preg_error_and_the_callers_limit(): void
    {
        $pattern = '/(?:|(?=)){4}(*F)/';
        ini_set('pcre.backtrack_limit', '1');
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [preg_match('/(*NO_JIT)'.substr($pattern, 1), ''), preg_last_error()], 'The oracle ends the match.');

        $error = (new PcreEngine())->compile($pattern);
        $left = preg_last_error();

        $this->assertNull($error);
        $this->assertSame(\PREG_NO_ERROR, $left, 'The error of the match before it is gone too.');
        $this->assertSame('1', \ini_get('pcre.backtrack_limit'));
    }

    /**
     * The error is the one PHP reports for the pattern as the caller wrote
     * it: no "preg_match(): Compilation failed: " prefix, and an offset
     * counted in the caller's body, not in a body the engine lengthened with
     * "(*NO_JIT)" (nine bytes further on).
     */
    #[Test]
    #[DataProvider('provideRefusedPatterns')]
    public function test_compile_reports_the_error_php_reports_for_the_pattern_as_written(string $pattern): void
    {
        $expected = $this->oracleCompileError($pattern);
        $this->assertNotNull($expected, 'The oracle compiles the case itself.');

        $error = $this->withoutWarnings(static fn (): ?PcreError => (new PcreEngine())->compile($pattern));

        $this->assertInstanceOf(PcreError::class, $error);
        $this->assertSame($expected['offset'], $error->offset);
        $this->assertStringNotContainsString('preg_match()', $error->message);
        $this->assertStringNotContainsString('Compilation failed', $error->message);
        $this->assertSame($expected['message'], $error->message);
    }

    /**
     * Under "html_errors", where "docref_root" names a manual, PHP writes a
     * link to it between the name of the function and the text.
     */
    #[Test]
    #[DataProvider('provideRefusedPatterns')]
    public function test_compile_reports_the_same_error_where_php_links_to_its_manual(string $pattern): void
    {
        $expected = $this->oracleCompileError($pattern);
        $previous = [ini_set('docref_root', '/manual/'), ini_set('html_errors', '1')];
        $warning = '';
        set_error_handler(static function (int $severity, string $text) use (&$warning): bool {
            $warning = $text;

            return true;
        });

        try {
            preg_match($pattern, '');
            $error = (new PcreEngine())->compile($pattern);
        } finally {
            restore_error_handler();
            ini_set('docref_root', (string) $previous[0]);
            ini_set('html_errors', (string) $previous[1]);
        }

        $this->assertStringStartsWith("preg_match() [<a href='/manual/function.preg-match'>function.preg-match</a>]: ", $warning, 'Oracle: PHP links to its manual.');
        $this->assertNotNull($expected);
        $this->assertInstanceOf(PcreError::class, $error);
        $this->assertSame($expected, ['message' => $error->message, 'offset' => $error->offset]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusedPatterns(): iterable
    {
        yield 'subroutine to a missing group, offset 3' => ['/(?1)a/'];
        yield 'same error under a delimiter the verb holds' => ['_(?1)a_'];
        yield 'same error under a star delimiter' => ['*(?1)a*'];
        yield 'unterminated class' => ['/[a/'];
        yield 'error past the ninth byte' => ['/aaaaaaaaaaaa(/'];
        yield 'error after a multibyte character in UTF mode' => ['/é(?2)/u'];
        yield 'unknown modifier, no offset' => ['/a/Q'];
        yield 'no ending delimiter, no offset' => ['/abc'];
        yield 'alphanumeric delimiter, no offset' => ['abc'];
        yield 'empty pattern, no offset' => [''];
        yield 'white space only, no offset' => ['   '];
    }

    /**
     * The error is read out of PHP's warning by regexes of the library's
     * own, which run under at least PHP's default limits: under a caller's
     * backtrack limit of 0 or 1 the message and the offset are those the
     * default limits give. Run under the caller's limits instead, the
     * message came back empty and the offset null, with the JIT on or off.
     */
    #[Test]
    #[DataProvider('provideRefusedPatternsUnderTinyLimits')]
    public function test_compile_reports_the_same_error_under_the_callers_tiny_limits(string $pattern, string $backtrack, string $recursion): void
    {
        $expected = $this->oracleCompileError($pattern);
        $this->assertNotNull($expected, 'The oracle compiles the case itself.');

        $error = $this->withoutWarnings(function () use ($pattern, $backtrack, $recursion): ?PcreError {
            \ini_set('pcre.backtrack_limit', $backtrack);
            \ini_set('pcre.recursion_limit', $recursion);

            try {
                return (new PcreEngine())->compile($pattern);
            } finally {
                \ini_set('pcre.backtrack_limit', $this->backtrackLimit);
                \ini_set('pcre.recursion_limit', $this->recursionLimit);
            }
        });

        $this->assertInstanceOf(PcreError::class, $error);
        $this->assertSame($expected['message'], $error->message);
        $this->assertSame($expected['offset'], $error->offset);
    }

    /**
     * @return iterable<string, array{pattern: string, backtrack: string, recursion: string}>
     */
    public static function provideRefusedPatternsUnderTinyLimits(): iterable
    {
        $patterns = [
            'unclosed group' => '/(/',
            'range out of order' => '/[z-a]/',
            'repeat counts out of order' => '/a{2,1}/',
            'duplicate group name' => '/a(?<n>b)(?<n>c)/',
            'no ending delimiter' => '/abc',
            'unknown modifier' => '/a/Q',
        ];
        $limits = [
            'backtrack limit 0' => ['0', '100000'],
            'backtrack limit 1' => ['1', '100000'],
            'both limits 1' => ['1', '1'],
        ];

        foreach ($patterns as $patternName => $pattern) {
            foreach ($limits as $limitName => [$backtrack, $recursion]) {
                yield $patternName.', '.$limitName => ['pattern' => $pattern, 'backtrack' => $backtrack, 'recursion' => $recursion];
            }
        }
    }

    #[Test]
    public function test_compile_and_match_leave_the_caller_error_handler_in_place(): void
    {
        $handler = static fn (): bool => true;
        set_error_handler($handler);

        try {
            $engine = new PcreEngine();
            $engine->compile('/(?1)a/');
            $engine->match('/[a/', 'a');
            $engine->match('/a/', 'a');

            $current = set_error_handler(static fn (): bool => true);
            restore_error_handler();

            $this->assertSame($handler, $current);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The pattern run leads with "(*NO_JIT)" right after its delimiter; a
     * delimiter the verb holds moves to another, and the pattern still
     * matches what it matched.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('providePreparedPatterns')]
    public function test_prepare_puts_no_jit_after_the_delimiter(string $pattern, array $subjects): void
    {
        $prepared = (new PcreEngine())->prepare($pattern);

        $this->assertSame('(*NO_JIT)', substr($prepared, 1, 9), $prepared);
        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $expected), preg_match($prepared, $subject, $actual), $subject);
            $this->assertSame($expected, $actual, $subject);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providePreparedPatterns(): iterable
    {
        yield 'slash' => ['/a(b)/i', ['xAB', 'ab', 'b']];
        yield 'star' => ['*a\\*+(b)*', ['a**b', 'ab']];
        yield 'underscore' => ['_a\\_(b)_i', ['A_B', 'ab']];
        yield 'closing parenthesis' => [')a\\)b)i', ['A)B', 'ab']];
    }

    #[Test]
    public function test_prepare_keeps_the_flags_of_a_slash_pattern(): void
    {
        $this->assertSame('/(*NO_JIT)a/i', (new PcreEngine())->prepare('/a/i'));
    }

    /**
     * With the JIT on, "(?R)" on an empty subject exhausts the JIT stack;
     * without it the interpreter answers with its own error. The engine must
     * give the interpreter's answer, whatever the delimiter.
     */
    #[Test]
    #[DataProvider('provideRecursiveLoops')]
    public function test_match_never_runs_the_jit(string $pattern): void
    {
        \ini_set('pcre.jit', '1');
        $interpreter = $this->oracleMatch('/(*NO_JIT)(?R)/', '');

        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match($pattern, ''));

        $this->assertNull($match->matched);
        $this->assertNotSame('JIT stack limit exhausted', $match->error);
        $this->assertSame($interpreter['error'], $match->error);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRecursiveLoops(): iterable
    {
        yield 'slash delimiter' => ['/(?R)/'];
        yield 'star delimiter' => ['*(?R)*'];
        yield 'underscore delimiter' => ['_(?R)_'];
    }

    /**
     * @param array<int|string, string> $groups
     */
    #[Test]
    #[DataProvider('provideMatches')]
    public function test_match_reports_what_preg_match_reports(string $pattern, string $subject, bool $matched, array $groups): void
    {
        $oracle = $this->oracleMatch($pattern, $subject);
        $this->assertSame($matched ? 1 : 0, $oracle['result'], 'The oracle disagrees with the case itself.');
        $this->assertSame($groups, $oracle['groups'], 'The oracle disagrees with the case itself.');

        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match($pattern, $subject));

        $this->assertSame($matched, $match->matched);
        $this->assertNull($match->error);
        $this->assertSame($groups, $match->groups);
    }

    /**
     * @return iterable<string, array{string, string, bool, array<int|string, string>}>
     */
    public static function provideMatches(): iterable
    {
        yield 'match with a group' => ['/a(b)/', 'xab', true, ['ab', 'b']];
        yield 'no match' => ['/a(b)/', 'xyz', false, []];
        yield 'named group' => ['/(?<first>a)b/', 'ab', true, ['ab', 'first' => 'a', 1 => 'a']];
        yield 'trailing group left unset' => ['/a(b)?/', 'a', true, ['a']];
        yield 'star delimiter' => ['*a\\*+(b)*', 'a**b', true, ['a**b', 'b']];
        yield 'empty subject, empty pattern body' => ['//', '', true, ['']];
        yield 'UTF-8 subject in UTF mode' => ['/(é)/u', 'café', true, ['é', 'é']];
    }

    /**
     * The offset is where the search starts in the whole subject, as
     * preg_match() reads it: "\G" holds there, "^" does not, and "\b" and a
     * lookbehind still see the character before it.
     *
     * @param array<int|string, string> $groups
     */
    #[Test]
    #[DataProvider('provideMatchesAtAnOffset')]
    public function test_match_starts_at_the_offset_preg_match_starts_at(string $pattern, string $subject, int $offset, bool $matched, array $groups): void
    {
        $oracle = $this->oracleMatch($pattern, $subject, $offset);
        $this->assertSame($matched ? 1 : 0, $oracle['result'], 'The oracle disagrees with the case itself.');
        $this->assertSame($groups, $oracle['groups'], 'The oracle disagrees with the case itself.');

        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match($pattern, $subject, offset: $offset));

        $this->assertSame($matched, $match->matched);
        $this->assertSame($groups, $match->groups);
        $this->assertNull($match->error);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, offset: int, matched: bool, groups: array<int|string, string>}>
     */
    public static function provideMatchesAtAnOffset(): iterable
    {
        yield '\G holds at the offset' => ['pattern' => '/\Ga/', 'subject' => 'ba', 'offset' => 1, 'matched' => true, 'groups' => ['a']];
        yield '\G fails before the offset is reached' => ['pattern' => '/\Ga/', 'subject' => 'ba', 'offset' => 0, 'matched' => false, 'groups' => []];
        yield '^ does not hold at the offset' => ['pattern' => '/^a/', 'subject' => 'ba', 'offset' => 1, 'matched' => false, 'groups' => []];
        yield 'the A modifier pins the attempt at the offset' => ['pattern' => '/a/A', 'subject' => 'ba', 'offset' => 1, 'matched' => true, 'groups' => ['a']];
        yield 'a lookbehind sees the character before the offset' => ['pattern' => '/(?<=b)a/', 'subject' => 'ba', 'offset' => 1, 'matched' => true, 'groups' => ['a']];
        yield '\b sees the character before the offset' => ['pattern' => '/\ba/', 'subject' => 'ba', 'offset' => 1, 'matched' => false, 'groups' => []];
        yield 'the search skips what lies before the offset' => ['pattern' => '/(a)/', 'subject' => 'aba', 'offset' => 1, 'matched' => true, 'groups' => ['a', 'a']];
        yield 'the offset at the end of the subject' => ['pattern' => '/$/', 'subject' => 'ba', 'offset' => 2, 'matched' => true, 'groups' => ['']];
        yield 'a negative offset counts from the end' => ['pattern' => '/\Ga/', 'subject' => 'ba', 'offset' => -1, 'matched' => true, 'groups' => ['a']];
        yield 'under a delimiter the verb holds' => ['pattern' => '*\Ga*', 'subject' => 'ba', 'offset' => 1, 'matched' => true, 'groups' => ['a']];
    }

    /**
     * Oracle: preg_match('/a/', 'ba', $m, 0, 3) returns false with
     * PREG_INTERNAL_ERROR ("Internal error") and raises no warning.
     */
    #[Test]
    public function test_an_offset_past_the_subject_is_a_null_verdict(): void
    {
        $oracle = $this->oracleMatch('/a/', 'ba', 3);
        $this->assertFalse($oracle['result']);

        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match('/a/', 'ba', offset: 3));

        $this->assertNull($match->matched);
        $this->assertSame([], $match->groups);
        $this->assertSame($oracle['error'], $match->error);
        $this->assertSame(\PREG_INTERNAL_ERROR, $match->pcreError);
    }

    /**
     * preg_match() takes an offset only after $matches, and a call passing
     * $matches, even skipped by a named offset, is no longer the call
     * test() stands for. Oracle (JIT off): preg_match('/^(!+?)*?^/',
     * '!' x 20) fails on the backtrack limit, the same call with "offset: 0"
     * returns 1.
     */
    #[Test]
    public function test_test_takes_no_offset(): void
    {
        $pattern = '/^(!+?)*?^/';
        $subject = str_repeat('!', 20);
        $limits = new PcreLimits(backtrackLimit: 1000000, recursionLimit: 100000);
        $engine = new PcreEngine();

        $this->assertCount(3, (new \ReflectionMethod(PcreEngine::class, 'test'))->getParameters());
        $this->assertNull($this->withoutWarnings(static fn (): PcreMatch => $engine->test($pattern, $subject, $limits))->matched);
        $this->assertTrue($engine->match($pattern, $subject, limits: $limits)->matched);
    }

    /**
     * The offset runs under the limits given: an attempt pinned at the
     * offset finishes under the limit its own steps need, not those of the
     * attempts before it. Oracle (JIT off): "a*?b" pinned over fifty "a"
     * then "b" takes 53 steps from offset 0, 8 from offset 45.
     */
    #[Test]
    public function test_an_offset_runs_under_the_limits_given(): void
    {
        $pattern = '/(*NO_AUTO_POSSESS)a*?b/A';
        $subject = str_repeat('a', 50).'b';
        $engine = new PcreEngine();

        $this->assertTrue($engine->match($pattern, $subject, offset: 45, limits: new PcreLimits(backtrackLimit: 10, recursionLimit: 100000))->matched);

        $stopped = $this->withoutWarnings(static fn (): PcreMatch => $engine->match($pattern, $subject, limits: new PcreLimits(backtrackLimit: 10, recursionLimit: 100000)));

        $this->assertNull($stopped->matched);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $stopped->pcreError);
        $this->assertSame($this->backtrackLimit, \ini_get('pcre.backtrack_limit'));
    }

    #[Test]
    public function test_match_reports_an_engine_error_as_a_null_verdict(): void
    {
        $subject = "a\xFF";
        $oracle = $this->oracleMatch('/a/u', $subject);
        $this->assertFalse($oracle['result']);

        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match('/a/u', $subject));

        $this->assertNull($match->matched);
        $this->assertSame($oracle['error'], $match->error);
    }

    #[Test]
    public function test_match_on_a_refused_pattern_is_a_null_verdict_without_a_warning(): void
    {
        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match('/[a/', 'a'));

        $this->assertNull($match->matched);
        $this->assertNotNull($match->error);
        $this->assertSame([], $match->groups);
    }

    /**
     * Oracle (PCRE2 10.49, JIT off): preg_match('/^(!+?)*?^/', '!' x 20)
     * returns 1 with $matches and fails on the backtrack limit without it,
     * where PHP retries the empty match at the same offset with
     * NOTEMPTY_ATSTART | ANCHORED.
     */
    #[Test]
    public function test_test_calls_preg_match_without_matches(): void
    {
        $pattern = '/^(!+?)*?^/';
        $subject = str_repeat('!', 20);
        $engine = new PcreEngine();
        $limits = new PcreLimits(backtrackLimit: 1000000, recursionLimit: 100000);

        $this->assertTrue($engine->match($pattern, $subject, limits: $limits)->matched);

        $test = $this->withoutWarnings(static fn (): PcreMatch => $engine->test($pattern, $subject, $limits));

        $this->assertNull($test->matched);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $test->pcreError);
        $this->assertSame([], $test->groups);
        $this->assertSame($this->backtrackLimit, \ini_get('pcre.backtrack_limit'));
        $this->assertTrue($engine->test('/a/', 'xa')->matched);
        $this->assertFalse($engine->test('/a/', 'x')->matched);
    }

    #[Test]
    public function test_a_backtrack_limit_stops_a_catastrophic_pattern(): void
    {
        $subject = str_repeat('a', 20).'!';

        $match = $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match(
            '/(a+)+$/',
            $subject,
            limits: new PcreLimits(backtrackLimit: 10, recursionLimit: 100000),
        ));

        $this->assertNull($match->matched);
        $this->assertSame('Backtrack limit exhausted', $match->error);
        $this->assertSame($this->backtrackLimit, \ini_get('pcre.backtrack_limit'));
        $this->assertSame($this->recursionLimit, \ini_get('pcre.recursion_limit'));
    }

    /**
     * Oracle: without the JIT, "(a(?1)?)" over fifty "a" nests fifty calls;
     * a recursion limit of 2 stops it, the default limit does not.
     */
    #[Test]
    public function test_a_recursion_limit_stops_a_deep_recursion(): void
    {
        $subject = str_repeat('a', 50);
        $engine = new PcreEngine();

        $this->assertTrue($engine->match('/(a(?1)?)/', $subject)->matched);

        $match = $this->withoutWarnings(static fn (): PcreMatch => $engine->match(
            '/(a(?1)?)/',
            $subject,
            limits: new PcreLimits(backtrackLimit: 1000000, recursionLimit: 2),
        ));

        $this->assertNull($match->matched);
        $this->assertSame('Recursion limit exhausted', $match->error);
        $this->assertSame($this->backtrackLimit, \ini_get('pcre.backtrack_limit'));
        $this->assertSame($this->recursionLimit, \ini_get('pcre.recursion_limit'));
    }

    #[Test]
    public function test_the_limits_are_restored_after_a_refused_pattern(): void
    {
        $this->withoutWarnings(static fn (): PcreMatch => (new PcreEngine())->match(
            '/[a/',
            'a',
            limits: new PcreLimits(backtrackLimit: 10, recursionLimit: 2),
        ));

        $this->assertSame($this->backtrackLimit, \ini_get('pcre.backtrack_limit'));
        $this->assertSame($this->recursionLimit, \ini_get('pcre.recursion_limit'));
    }

    #[Test]
    public function test_a_match_without_limits_leaves_the_ini_alone(): void
    {
        \ini_set('pcre.backtrack_limit', '123456');

        $match = (new PcreEngine())->match('/a/', 'a');
        $left = \ini_get('pcre.backtrack_limit');
        // Read with the limit back: an assertion may run a regex of its own.
        \ini_set('pcre.backtrack_limit', $this->backtrackLimit);

        $this->assertTrue($match->matched);
        $this->assertSame('123456', $left);
    }

    /**
     * The warning a refused pattern raises is the engine's answer, not a
     * PHP error: nothing of it is left for error_get_last().
     */
    #[Test]
    public function test_a_refused_pattern_leaves_no_last_error(): void
    {
        error_clear_last();

        $error = (new PcreEngine())->compile('/(/');

        $this->assertInstanceOf(PcreError::class, $error);
        $this->assertNull(error_get_last());
    }

    /**
     * A caller's limit PHP reads loosely ("10x" is read as 10, with a
     * warning the caller got when setting it) is put back as written, and
     * putting it back raises nothing: error_get_last() stays empty.
     */
    #[Test]
    public function test_a_loosely_read_caller_limit_is_put_back_without_a_warning(): void
    {
        set_error_handler(static fn (): bool => true);

        try {
            \ini_set('pcre.backtrack_limit', '10x');
        } finally {
            restore_error_handler();
        }
        error_clear_last();

        $match = (new PcreEngine())->match('/a/', 'a', limits: new PcreLimits(backtrackLimit: 1000, recursionLimit: 1000));
        $left = \ini_get('pcre.backtrack_limit');
        $raised = error_get_last();
        // Read with the limit back: an assertion may run a regex of its own.
        \ini_set('pcre.backtrack_limit', $this->backtrackLimit);

        $this->assertTrue($match->matched);
        $this->assertSame('10x', $left);
        $this->assertNull($raised);
    }

    /**
     * Runs the callback with an error handler that records anything the
     * engine lets through, and fails on it.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withoutWarnings(callable $callback): mixed
    {
        $this->leaked = [];
        set_error_handler(function (int $errno, string $message): bool {
            $this->leaked[] = $errno.': '.$message;

            return true;
        });

        try {
            $result = $callback();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $this->leaked, 'The engine let a warning through.');

        return $result;
    }

    /**
     * What PHP itself says of the pattern as written: null when it
     * compiles, else its message without the function prefix and the
     * "Compilation failed: " prefix, and the offset it names.
     *
     * @return array{message: string, offset: int|null}|null
     */
    private function oracleCompileError(string $pattern): ?array
    {
        $warning = null;
        set_error_handler(static function (int $errno, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            $result = preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }

        if (false !== $result || null === $warning) {
            return null;
        }

        $message = (string) preg_replace('/^preg_match\(\):\s*(?:Compilation failed:\s*)?/', '', $warning);
        $offset = 1 === preg_match('/at offset (\d+)$/', $message, $digits) ? (int) $digits[1] : null;

        return ['message' => $message, 'offset' => $offset];
    }

    /**
     * @return array{result: int|false, error: string|null, groups: array<int|string, string>}
     */
    private function oracleMatch(string $pattern, string $subject, int $offset = 0): array
    {
        set_error_handler(static fn (): bool => true);

        try {
            $result = preg_match($pattern, $subject, $groups, 0, $offset);
        } finally {
            restore_error_handler();
        }

        return [
            'result' => $result,
            'error' => false === $result ? preg_last_error_msg() : null,
            'groups' => $groups,
        ];
    }
}
