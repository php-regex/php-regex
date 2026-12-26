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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\ResourceLimitException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\BacktrackProver;
use PHPRegex\Redos\Backtrack\SearchCostProver;
use PHPRegex\Redos\Backtrack\SearchCostReplayer;
use PHPRegex\Redos\Backtrack\SearchCostReplayerInterface;
use PHPRegex\Redos\ConfirmationOptions;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\SearchCostCause;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The search cost: one attempt is linear, but an unanchored search retries it
 * at every start position inside a run, so the search is quadratic in PCRE2's
 * interpreter. The verdict is a witness, a run word repeated n times then a
 * breaking suffix; RedosSearchCostEngineTest replays every row on the engine.
 *
 * Oracle: PHP 8.4.26, PCRE2 10.49; anchoring facts read with pcre2test 10.49
 * ("-i"); per-attempt step counts in RedosSearchCostEngineTest.
 */
final class RedosSearchCostTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    /**
     * The rows whose class of every character PCRE2 compiles to its
     * any-character item from 10.45, which it anchors when it leads the
     * pattern and moves to the end of the subject in one step when
     * possessive; earlier releases read it one character at a time
     * (RedosLeadingRunSearchStartTest, RedosPossessiveAnyRunTest). Those
     * that spell a property loosely, "\p{A_ny}", PCRE2 reads from 10.40.
     */
    private const CLASSES_OF_EVERY_CHARACTER = [
        '/[\s\S]*\d$/', '/[\p{Any}]*\d$/u', '/[\p{A_ny}]*\d$/u', '/[\p{ Any }]*\d$/u', '/[\p{a-n-y}]*\d$/u', '/[\P{^A_ny}]*\d$/u',
        '/[\x00-\x{10FFFF}]*\d$/u', '/[\x{0}-\x{10FFFF}]*[xy]/u', '/[\x00-\x{10FFFF}\d]*\d$/u', '/[\h\H]*\d$/u', '/[\v\V]*\d$/u',
        '/[\x00-\x{10FFFF}\pL]*\d$/u', '/[^\P{Any}]*\d$/u', '/[^\P{a_ny}]*\d$/u', '/[[:^ascii:]\x00-\x7F]*\d$/u', '/[[:^blank:]\h]*\d$/u',
        '/[[:blank:][:^blank:]]*\d$/u', '/[[:^blank:]\x00-\x{FF}\x{1680}\x{180E}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]*\d$/u',
        '/[\x00-\x40\x42-\x{10FFFF}]*\d$/iu',
        '/a[\x00-\x{10FFFF}]*+b/u', '/a[\p{A_ny}]*+b/u', '/a[\s\S\p{ any}]*+b/u', '/a[\P{^A_ny}]*+b/u',
        '/a+(?=[\s\S]*+x)/',
    ];

    #[Test]
    #[DataProvider('provideQuadraticSearches')]
    public function test_search_cost_witness_is_reported_for_an_unanchored_linear_attempt(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame(2, $cost->degree, $pattern);
        $this->assertSame(SearchCostCause::UnanchoredSearch, $cost->cause, $pattern);
        $this->assertNotSame('', $cost->run, $pattern);
        // Without confirmation nothing ran on the engine.
        $this->assertNull($cost->replayed, $pattern);
        $this->assertArrayNotHasKey('jit_linear', $cost->toArray(), $pattern);
    }

    /**
     * One attempt stays linear and proven: headline() and the severity speak
     * of one attempt and do not move. The pattern is not proven safe: its
     * search is quadratic.
     */
    #[Test]
    #[DataProvider('provideQuadraticSearches')]
    public function test_search_cost_leaves_the_per_attempt_verdict_unchanged(string $pattern): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertInstanceOf(RedosSearchCost::class, $analysis->searchCost, $pattern);
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertSame(RedosSeverity::Safe, $analysis->severity, $pattern);
        $this->assertSame('safe (proven)', $analysis->headline(), $pattern);
        $this->assertNull($analysis->witness, $pattern);
        $this->assertTrue($analysis->hasQuadraticSearch(), $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
    }

    /**
     * /\s*$/ on " " x n . "!": one attempt reads the rest of the run and
     * fails, at each start inside it; the steps of the attempt grow with
     * what is left of the run (PcreAttemptSteps, interpreter). The severity
     * of one attempt stays safe.
     */
    #[Test]
    public function test_a_pattern_whose_search_is_quadratic_is_not_proven_safe(): void
    {
        $pinned = PcreAttemptSteps::pinned('/\s*$/');
        $subject = str_repeat(' ', 1000).'!';
        $this->assertSame(0, preg_match($pinned, $subject, $matches, 0, 500), 'Oracle: the attempt half-way through the run matches.');
        $this->assertGreaterThanOrEqual(500, PcreAttemptSteps::steps($pinned, $subject) - PcreAttemptSteps::steps($pinned, $subject, 500), 'Oracle: the attempt does not read the rest of the run.');

        $analysis = (new RedosAnalyzer())->analyze('/\s*$/');

        $this->assertSame(RedosSeverity::Safe, $analysis->severity);
        $this->assertSame('safe (proven)', $analysis->headline());
        $this->assertInstanceOf(RedosSearchCost::class, $analysis->searchCost);
        $this->assertTrue($analysis->hasQuadraticSearch());
        $this->assertFalse($analysis->isProvenSafe());

        $anchored = (new RedosAnalyzer())->analyze('/^\s*$/');
        $this->assertFalse($anchored->hasQuadraticSearch());
        $this->assertTrue($anchored->isProvenSafe());
    }

    /**
     * Each row: a run of n characters every attempt inside it consumes, then
     * a suffix it fails on. RedosSearchCostEngineTest measures the steps.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideQuadraticSearches(): iterable
    {
        yield 'trailing whitespace' => ['pattern' => '/\s+$/'];
        yield 'class run then a digit' => ['pattern' => '/[a-z]+\d/'];
        yield 'literal run then a literal' => ['pattern' => '/a+b/'];
        yield 'lazy loop' => ['pattern' => '/a+?b/'];
        yield 'optional item before the loop' => ['pattern' => '/x?a+b/'];
        yield 'two-character run word' => ['pattern' => '/(?:ab)+c/'];
        yield 'alternation inside the loop' => ['pattern' => '/(?:a|b)+c/'];
        yield 'multibyte run under u' => ['pattern' => '/[é]+x/u'];
        yield 'literal prefix inside the run' => ['pattern' => '/a\w+;/'];
        yield 'capture around the loop' => ['pattern' => '/(\w+)\s*=/'];
        yield 'counted loop' => ['pattern' => '/a{2,}b/'];
        yield 'D modifier' => ['pattern' => '/\s+$/D'];
        yield 'm modifier on the dollar' => ['pattern' => '/\s+$/m'];
        yield 'x modifier' => ['pattern' => '/ a+ b /x'];
        yield 'U modifier' => ['pattern' => '/a+b/U'];
        yield 'i modifier' => ['pattern' => '/a+b/i'];
        // A dot-star after the start is not anchored: it jumps to the end
        // under s, then backtracks over the run looking for the class.
        yield 'dot-star after a literal under s' => ['pattern' => '/a.*[xy]/s'];
        // A caret under m holds at every line start, and a newline run makes
        // every position one.
        yield 'caret under m, newline run' => ['pattern' => '/^\s+x/m'];
        // An inline m holds up to the end of its group, the alternatives
        // after it included.
        yield 'caret under an inline m, newline run' => ['pattern' => '/(?m)^\s+x/'];
        yield 'caret in an option group setting m, newline run' => ['pattern' => '/(?m:^\s+x)/'];
        yield 'caret after an inline m in an earlier alternative, newline run' => ['pattern' => '/(?m)z|^\s+x/'];
        // A leading dot-star without s is anchored at line starts only
        // (pcre2test: "First code unit at start or follows newline"): a
        // newline run makes every position one.
        yield 'leading dot-star without s, newline run' => ['pattern' => '/.*\n+x/'];
        // Under (*CR) a line starts after a carriage return.
        yield 'leading dot-star under (*CR), carriage return run' => ['pattern' => '/(*CR).*\r+x/'];
        // (*NO_DOTSTAR_ANCHOR) keeps PCRE2 from anchoring a leading dot-star
        // (pcre2test 10.49: neither "anchored" nor "follows newline"), and
        // (*NO_START_OPT) from starting it at line starts only, under s it
        // stays anchored: every position starts an attempt.
        yield 'dot-star under s with (*NO_DOTSTAR_ANCHOR)' => ['pattern' => '/(*NO_DOTSTAR_ANCHOR).*[xy]/s'];
        yield 'dot-star without s with (*NO_DOTSTAR_ANCHOR)' => ['pattern' => '/(*NO_DOTSTAR_ANCHOR).*[xy]/'];
        yield 'dot-star without s with (*NO_START_OPT)' => ['pattern' => '/(*NO_START_OPT).*[xy]/'];
        yield 'dot-star with (*NO_DOTSTAR_ANCHOR) after another option' => ['pattern' => '/(*NO_JIT)(*NO_DOTSTAR_ANCHOR).*[xy]/'];
        // The trim regex: the first attempt matches the bare run, a prefix
        // takes it away (743 / 2970 ms on "x"." "x10k/20k."x", pcre.jit=0).
        yield 'trim regex' => ['pattern' => '/^\s+|\s+$/'];
        yield 'trim regex under u' => ['pattern' => '/^[\s\x{200c}]+|[\s\x{200c}]+$/u'];
        yield 'trim regex with \A and \z' => ['pattern' => '/\A\s+|\s+\z/'];
        // A star loop before a literal of two characters or more: the
        // breaker holds only PCRE2's last required code unit.
        yield 'star loop before a fat arrow' => ['pattern' => '/\s*=>/'];
        yield 'star loop before a word' => ['pattern' => '/\w*Exception/'];
        yield 'star loop before a unit' => ['pattern' => '/\d*px/'];
        yield 'star loop before an extension' => ['pattern' => '/\S*\.png/'];
        // A word boundary before a loop over word and non-word characters:
        // the run word mixes both, so the boundary holds once per word.
        yield 'e-mail' => ['pattern' => '/\b[\w.%+-]+@[\w.-]+\.[a-z]{2,}\b/i'];
        yield 'word boundary before a non-space run' => ['pattern' => '/\b\S+\.png/'];
        // A possessive any-character repeat jumps to the end, but the run is
        // read by another loop.
        yield 'possessive dot-star after the run' => ['pattern' => '/(\w+)\s*=\s*(.*+)/s'];
        yield 'possessive dot-star after a literal' => ['pattern' => '/\s+x.*+/s'];
        yield 'possessive dot-star in another alternative' => ['pattern' => '/\s+$|x.*+y/s'];
        // Under u, \s and \S are Unicode properties: PCRE2 does not anchor
        // the leading [\s\S]* (pcre2test 10.49, utf and ucp: no "anchored").
        yield 'leading [\s\S]* under u' => ['pattern' => '/[\s\S]*\d$/u'];
        // Under u, a POSIX class other than "[:ascii:]" and "[:blank:]" is a
        // property, which counts for nothing there (pcre2test 10.49, utf and
        // ucp: no "anchored").
        yield 'leading class of POSIX classes under u' => ['pattern' => '/[[:^alpha:][:alpha:]]*\d$/u'];
        yield 'leading class of "[:^cntrl:]" and a range under u' => ['pattern' => '/[[:^cntrl:]\x00-\x{FF}]*\d$/u'];
        yield 'leading class of "[:^blank:]" and a range missing U+180E under u' => ['pattern' => '/[[:^blank:]\x00-\x{FF}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]*\d$/u'];
        // The dollar holds before a final newline, which \n then reads.
        yield 'dollar then a newline after digits' => ['pattern' => '/\d+$\n/'];
        yield 'dollar then a newline after whitespace' => ['pattern' => '/\s+$\n/'];
        // Under m the dollar only looks at the next character: a run of
        // newlines ends the subject (12.8 / 199.8 ms on 1,500 / 6,000).
        yield 'dollar under m after a newline run' => ['pattern' => '/\s*.+$/m'];
        // Under i the run "A" holds the required "a" for PCRE2, and an "a"
        // after the breaker would complete a match (15.0 / 239.9 ms).
        yield 'caseless run holding the required code unit' => ['pattern' => '/-?(a+)\b/ix'];
        // The same with the last ASCII letter: "Z" holds the required "z".
        yield 'caseless run holding the last letter' => ['pattern' => '/-?(z+)\b/ix'];
        // An anchored alternative leaves the others unanchored.
        yield 'trailing whitespace or an anchored alternative' => ['pattern' => '/\s+$|^x/'];
        // A dot loop with a lower bound is no leading dot-star: a newline
        // after the run breaks every attempt.
        yield 'dot loop with a lower bound' => ['pattern' => '/.+;/'];
        yield 'leading [\s\S]* under u before a whitespace loop' => ['pattern' => '/[\s\S]*\s+/u'];
        yield 'leading [\p{Any}]* in one alternative only' => ['pattern' => '/(?:[\p{Any}]*|y)\d$/u'];
        // A negated class of "\P{Any}" alone is "\p{Any}": read, not left
        // undecided (pcre2test 10.49: not anchored; 178.6 / 723.8 / 2887.7
        // ms on "!"x5k/10k/20k, pcre.jit=0).
        yield 'leading [^\P{Any}]* in one alternative only' => ['pattern' => '/(?:[^\P{Any}]*|y)\d$/u'];
        // PCRE2 anchors no dot-star behind an empty group (154.0 / 615.8 /
        // 2462.1 ms on "!"x5k/10k/20k, pcre.jit=0), nor one behind an item.
        yield 'empty group before a dot-star under s' => ['pattern' => '/(?:).*[xy]/s'];
        yield 'option group around the first item' => ['pattern' => '/(?i:a).*[xy]/'];
        yield 'version numbers' => ['pattern' => '/(\.\d+)+$/'];
        yield 'line breaks at the end' => ['pattern' => '~(<br\s*/?>)+$~u'];
        yield 'words on lines under m' => ['pattern' => '/(?:^\w+\n?)+!/m'];
        yield 'caret under m, whitespace before the end' => ['pattern' => '/^\s*x$/m'];
        yield 'caret under m before a loop of word and non-word characters' => ['pattern' => '/^(?:\w+\W)+\.png/m'];
        // Friedl's unrolled string literal: the run word is a quote then an
        // escaped character, the quote escaped in the next word.
        yield 'string literal, unrolled loop' => ['pattern' => '/"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"/'];
        yield 'lazy dot-star before the dollar' => ['pattern' => '/a.*?$/'];
        yield 'alternation of words before a word' => ['pattern' => '/(?:foo|bar)*baz/'];
        // The run word avoids the characters that complete another
        // alternative: "bc", not "ac"; "ad", not "ac" nor "bd".
        yield 'run word kept from another alternative' => ['pattern' => '/(?:[ab]c)+d|ac/'];
        yield 'two-step run word kept from two alternatives' => ['pattern' => '/(?:[ab][cd])+e|ac|bd/'];
        // A bounded possessive repeat of any character does not move to the
        // end of the subject: the run goes through it (78.7 / 316.0 / 1268.3
        // ms on "aaaa"x5k/10k/20k."!!!!;", pcre.jit=0).
        yield 'possessive any character a fixed number of times in the loop' => ['pattern' => '/(?:a.{3}+)+;/s'];
        // PCRE2 anchors a leading ".*" at line starts, not a class that
        // reads the same characters: 156.3 / 625.2 / 2502.4 ms on
        // "!"x5k/10k/20k against 0.1 / 0.2 / 0.3 ms for /.*\d$/ (pcre.jit=0).
        yield 'leading [^\n]*, not the dot' => ['pattern' => '/[^\n]*\d$/'];
        // Nor a bounded leading repeat of any character: 493.6 / 1987.3 /
        // 7982.3 ms on " "x5k/10k/20k."!".
        yield 'bounded leading repeat of any character under s' => ['pattern' => '/.{0,3}\s+$/s'];
        // trim()'s characters, the NUL among them: the prefix is none of them
        // (118.0 / 464.6 / 1875.4 ms on "!"." "x5k/10k/20k."!").
        yield 'trim regex with the characters of trim()' => ['pattern' => '/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/'];
        // John Gruber's liberal URL regex: the run word mixes a word
        // character and a hyphen under \b.
        yield 'liberal URL regex' => ['pattern' => '/\b((?:[a-z][\w\-]+:(?:\/{1,3}|[a-z0-9%])|www\d{0,3}[.]|[a-z0-9.\-]+[.][a-z]{2,4}\/)(?:[^\s()<>]|\((?:[^\s()<>]|(?:\([^\s()<>]+\)))*\))+(?:\((?:[^\s()<>]|(?:\([^\s()<>]+\)))*\)|[^\s`!()\[\]{};:\'".,<>?\x{00ab}\x{00bb}\x{201c}\x{201d}\x{2018}\x{2019}]))/iu'];
        yield 'word boundary before a non-space run and a word' => ['pattern' => '/\b\S+Exception/'];
        // Every alternative ends with the same character, the last code unit
        // PCRE2 requires (pcre2test 10.49): the breaker carries it. Without
        // it the search fails before any attempt (0.0 ms on "a"x20k); with
        // it, 6.2 / 23.9 / 97.9 ms on "a"x5k/10k/20k."!b" (pcre.jit=0).
        yield 'alternatives ending with the same literal' => ['pattern' => '/a+b|cb/'];
        yield 'alternatives ending with the same sign' => ['pattern' => '/\s+=|x=/'];
        yield 'alternatives of classes ending with the same literal' => ['pattern' => '/[a-z]+;|\d+;/'];
        yield 'group of alternatives ending with the same literal' => ['pattern' => '/a+(?:b|cb)/'];
        // Without u, a caseless "k" is a required code unit: 115.8 / 463.6 /
        // 1860.4 ms on "A"x5k/10k/20k."!k". Under u it matches the Kelvin
        // sign too and PCRE2 requires nothing: 154.1 / 621.0 / 2465.4 ms on
        // "A"x5k/10k/20k alone.
        yield 'caseless alternatives ending with a k' => ['pattern' => '/[a-z]+k|\d+k/i'];
        yield 'caseless alternatives ending with a k under u' => ['pattern' => '/[a-z]+k|\d+k/iu'];
        // A class of every character but the surrogates is no universe for
        // PCRE2, which reads its ranges over every code point: not anchored
        // (pcre2test 10.49, utf and ucp), 153.7 / 623.7 / 2457.8 ms on
        // "!"x5k/10k/20k (pcre.jit=0).
        yield 'leading class of every character but the surrogates under u' => ['pattern' => '/[\x00-\x{D7FF}\x{E000}-\x{10FFFF}]*\d$/u'];
        // Nor a class of a property and its negation (212.8 / 850.5 / 3402.6
        // ms on "!"x5k/10k/20k).
        yield 'leading class of a property and its negation under u' => ['pattern' => '/[\pL\PL]*\d$/u'];
        // One alternative matches the required code unit alone at the end
        // (pcre2test 10.49: "Last code unit = 'b'"): the witness carries it
        // inside the breaker, after a character that fails the run, and the
        // attempt at it matches once every attempt of the run has failed.
        // 6.5 / 27.3 / 100.4 ms on "a"x5k/10k/20k."!b", each other row alike
        // (pcre.jit=0).
        yield 'alternative matching the required code unit at the end' => ['pattern' => '/a+b|b$/'];
        yield 'alternative matching the required sign at the end' => ['pattern' => '/\s+=|=$/'];
        yield 'alternative matching the required semicolon at the end' => ['pattern' => '/\w+;|;$/'];
        yield 'alternative matching the required unit letter at the very end' => ['pattern' => '/\d+px|x\z/'];
        yield 'alternative matching the required code unit at a line end under m' => ['pattern' => '/a+b|b$/m'];
    }

    /**
     * The attack is a valid witness: the search matches nowhere before the
     * breaker, whatever the number of run words. An attempt the breaker
     * starts may match it, after every attempt of the run: "/a+b|b$/"
     * matches the "b" of "!b".
     */
    #[Test]
    #[DataProvider('provideQuadraticSearches')]
    public function test_search_cost_witness_is_matched_nowhere_before_the_breaker(string $pattern): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);

        foreach ([1, 2, 3, 100] as $words) {
            $subject = $cost->build($words);
            $found = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);
            $this->assertTrue(0 === $found || $matches[0][1] >= \strlen($subject) - \strlen($cost->breaker), \sprintf('%s on %d run words matches at %d.', $pattern, $words, $matches[0][1] ?? -1));
        }
    }

    /**
     * The first attempt of the search matches the bare run: the witness
     * opens with a prefix it fails on, and the attempts inside the run read
     * to its end.
     */
    #[Test]
    #[DataProvider('provideSearchesNeedingAPrefix')]
    public function test_search_cost_witness_opens_with_a_prefix_when_the_bare_run_matches(string $pattern): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertNotSame('', $cost->prefix, $pattern);
        $this->assertSame(1, preg_match($pattern, str_repeat($cost->run, 100).$cost->breaker), 'control: the bare run matches');
        $this->assertSame(0, preg_match($pattern, $cost->build(100)), $pattern);
        $this->assertSame($cost->prefix.str_repeat($cost->run, 3).$cost->breaker, $cost->build(3));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSearchesNeedingAPrefix(): iterable
    {
        yield 'trim regex' => ['pattern' => '/^\s+|\s+$/'];
        yield 'trim regex under u' => ['pattern' => '/^[\s\x{200c}]+|[\s\x{200c}]+$/u'];
        yield 'trim regex with \A and \z' => ['pattern' => '/\A\s+|\s+\z/'];
        // The NUL is one of the trimmed characters: the prefix is not.
        yield 'trim regex with the characters of trim()' => ['pattern' => '/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/'];
    }

    /**
     * PCRE2 gives up on a subject without the last code unit every match
     * requires (pcre2test 10.49, "Last code unit"), and only on that one:
     * the breaker is that code unit, not the whole literal.
     */
    #[Test]
    #[DataProvider('provideLastRequiredCodeUnits')]
    public function test_search_cost_breaker_is_the_last_required_code_unit(string $pattern, string $breaker): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame($breaker, $cost->breaker, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, breaker: string}>
     */
    public static function provideLastRequiredCodeUnits(): iterable
    {
        yield 'fat arrow' => ['pattern' => '/\s*=>/', 'breaker' => '>'];
        yield 'word' => ['pattern' => '/\w*Exception/', 'breaker' => 'n'];
        yield 'unit' => ['pattern' => '/\d*px/', 'breaker' => 'x'];
        yield 'extension' => ['pattern' => '/\S*\.png/', 'breaker' => 'g'];
    }

    /**
     * A word boundary holds only where the word class changes: a run of one
     * class gives one long attempt, a run word of word and non-word
     * characters one per word.
     */
    #[Test]
    #[DataProvider('provideBoundaryRuns')]
    public function test_search_cost_run_word_mixes_classes_under_a_word_boundary(string $pattern): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertGreaterThanOrEqual(2, \strlen($cost->run), $pattern);
        $this->assertLessThanOrEqual(4, \strlen($cost->run), $pattern);
        $this->assertSame(1, preg_match('/\w/', $cost->run), $pattern.': the run holds a word character');
        $this->assertSame(1, preg_match('/\W/', $cost->run), $pattern.': the run holds a non-word character');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideBoundaryRuns(): iterable
    {
        yield 'e-mail' => ['pattern' => '/\b[\w.%+-]+@[\w.-]+\.[a-z]{2,}\b/i'];
        yield 'word boundary before a non-space run' => ['pattern' => '/\b\S+\.png/'];
    }

    /**
     * Every match of /.++;/ needs a ";" (its last required code unit) after
     * a run the possessive loop never gives back, and /[a-z]+$x/m an "x"
     * after a "$" that, under m, holds only before a newline: neither can
     * match, yet PCRE2 still requires the code unit. A witness carries it,
     * or there is none. Without it PCRE2 fails the search before any attempt
     * (/[a-z]+$x/m: 0.0 ms on "a"x20k, 2436.2 ms on "a"x20k."x", pcre.jit=0).
     */
    #[Test]
    #[DataProvider('providePatternsThatCannotMatch')]
    public function test_search_cost_breaker_carries_the_required_code_unit_of_a_pattern_that_cannot_match(string $pattern, string $unit): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertTrue(null === $cost || str_contains($cost->build(1), $unit), \sprintf('the witness of %s lacks the required "%s"', $pattern, $unit));
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function providePatternsThatCannotMatch(): iterable
    {
        yield 'possessive loop over the required character' => ['pattern' => '/.++;/', 'unit' => ';'];
        yield 'dollar under m before a letter of the run' => ['pattern' => '/[a-z]+$x/m', 'unit' => 'x'];
        // The required "a" is case-sensitive though the run is caseless
        // (pcre2test 10.49: "Last code unit = 'a'", no "caseless"): an "A"
        // is not it. "A"x5k/10k/20k alone: 0.0 ms; with an "a" after it:
        // 8.1 / 31.6 / 125.5 ms (pcre.jit=0).
        yield 'case-sensitive unit after a class of both cases' => ['pattern' => '/[aA]++a/', 'unit' => 'a'];
        yield 'case-sensitive unit after a caseless group' => ['pattern' => '/(?i:a++)a/', 'unit' => 'a'];
        yield 'case-sensitive unit after i is taken off' => ['pattern' => '/a++(?-i)a/i', 'unit' => 'a'];
    }

    /**
     * PCRE2 requires the last code unit every alternative ends with, as it
     * does the last literal of one alternative (pcre2test 10.49, "Last code
     * unit"): the witness holds it, or the search fails before any attempt.
     */
    #[Test]
    #[DataProvider('provideCodeUnitsEveryAlternativeEndsWith')]
    public function test_search_cost_witness_holds_the_code_unit_every_alternative_ends_with(string $pattern, string $unit): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertStringContainsString($unit, $cost->build(1), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string}>
     */
    public static function provideCodeUnitsEveryAlternativeEndsWith(): iterable
    {
        yield 'same literal' => ['pattern' => '/a+b|cb/', 'unit' => 'b'];
        yield 'same sign' => ['pattern' => '/\s+=|x=/', 'unit' => '='];
        yield 'classes before the same literal' => ['pattern' => '/[a-z]+;|\d+;/', 'unit' => ';'];
        yield 'group of alternatives' => ['pattern' => '/a+(?:b|cb)/', 'unit' => 'b'];
        yield 'caseless k without u' => ['pattern' => '/[a-z]+k|\d+k/i', 'unit' => 'k'];
        yield 'alternative matching the unit alone at the end' => ['pattern' => '/a+b|b$/', 'unit' => 'b'];
    }

    /**
     * The breakers come shortest first: one character after the run when
     * one character fails every attempt.
     */
    #[Test]
    #[DataProvider('provideOneCharacterBreakers')]
    public function test_search_cost_breaker_is_one_character_when_one_suffices(string $pattern): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame(1, \strlen($cost->breaker), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideOneCharacterBreakers(): iterable
    {
        yield 'trailing whitespace' => ['pattern' => '/\s+$/'];
        yield 'literal run before the end' => ['pattern' => '/a+$/'];
    }

    /**
     * Under u, a class of every character mixing properties with other
     * items is undecided for PCRE2's anchoring: the search proof gives up on
     * it (a known gap: /[\s\Sd]*\d$/u costs 223.2 / 943.0 / 3410.4 ms on
     * "!"x5k/10k/20k, pcre.jit=0), and the attempt stays proven linear.
     */
    #[Test]
    public function test_search_cost_leaves_the_attempt_proven_when_the_start_is_undecided(): void
    {
        $analysis = (new RedosAnalyzer())->analyze('/[\s\Sd]*\d$/u');

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity);
    }

    /**
     * A bounded repeat above the unrolling cutoff is read as unbounded; on
     * the engine each attempt reads at most its bound (/\s{1,100}$/: 10 / 20
     * ms on " "x10k/20k."x", /\s{1,300}$/: 15 / 30 / 60 ms on 10k/20k/40k,
     * pcre.jit=0, linear). No witness through it, in either mode.
     */
    #[Test]
    #[DataProvider('provideBoundedRepeats')]
    public function test_search_cost_is_not_reported_through_a_bounded_repeat_read_as_unbounded(string $pattern): void
    {
        $analyzer = new RedosAnalyzer();

        $theoretical = $analyzer->analyze($pattern);
        $this->assertTrue($theoretical->isProvenSafe(), $pattern);
        $this->assertNull(self::searchCostOf($theoretical), $pattern);
        $this->assertNull(self::searchCostOf($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideBoundedRepeats(): iterable
    {
        yield 'just above the cutoff' => ['pattern' => '/\s{1,17}$/'];
        yield 'a hundred' => ['pattern' => '/\s{1,100}$/'];
        yield 'above the replay subject' => ['pattern' => '/\s{1,300}$/'];
    }

    /**
     * A possessive bounded repeat above the unrolling cutoff is read as a
     * possessive run without a bound, which leaves only before a character
     * it does not read. On the engine it also leaves at its bound, and the
     * pattern may match from there: on a run longer than the bound the
     * first attempt matches the whole run, and each function finds one
     * match. Such a repeat is kept whole, as an atomic group: a witness
     * through it is not read exactly, and none is reported in either mode,
     * for the search of preg_match() nor for the loop of every match.
     */
    #[Test]
    #[DataProvider('provideBoundedPossessiveRunsTheEngineLeaves')]
    public function test_search_cost_is_not_reported_through_a_possessive_bounded_repeat_read_as_unbounded(string $pattern): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $subject = str_repeat('a', 1000);
        $this->assertSame(1, preg_match($interpreted, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern.' finds no match in 1,000 "a".');
        $this->assertGreaterThanOrEqual(999, \strlen($matches[0][0]), 'Oracle: the first match of '.$pattern.' stops inside the run.');
        $this->assertLessThanOrEqual(2, preg_match_all($interpreted, $subject), 'Oracle: the loop of every match of '.$pattern.' goes on inside the run.');

        $analyzer = new RedosAnalyzer();
        foreach ([$analyzer->analyze($pattern), $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))] as $analysis) {
            $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
            $this->assertNull($analysis->searchCost, $pattern.' in '.$analysis->mode->value.' mode');
            $this->assertNull($analysis->everyMatchSearchCost, $pattern.' in '.$analysis->mode->value.' mode');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideBoundedPossessiveRunsTheEngineLeaves(): iterable
    {
        yield 'a possessive repeat before its own character' => ['pattern' => '/a+\d|a{1,300}+aa*/'];
        yield 'just above the cutoff' => ['pattern' => '/a+\d|a{1,17}+aa*/'];
        yield 'an atomic group around the repeat' => ['pattern' => '/a+\d|(?>a{1,300})aa*/'];
        yield 'a possessive repeat of an alternation of characters' => ['pattern' => '/a+\d|(?:a|b){1,300}+aa*/'];
        yield 'in an optional group' => ['pattern' => '/(?:a+\d|a{1,300}+aa*)?/'];
        yield 'after a character, in an optional group' => ['pattern' => '/a(?:a+\d|a{1,300}+aa*)?/'];
    }

    /**
     * Such a repeat keeps no witness away when it reads no character of
     * the witness, when it is unrolled, or when it gives back: the repeat
     * before "$" under m or before "\z" leaves through a check of its own.
     */
    #[Test]
    #[DataProvider('provideBoundedRepeatsBesideTheRun')]
    public function test_search_cost_is_reported_beside_a_bounded_repeat_the_run_does_not_cross(string $pattern, string $run): void
    {
        $subject = str_repeat($run, 1000).'!';
        $pinned = PcreAttemptSteps::pinned($pattern);
        $far = PcreAttemptSteps::steps($pinned, $subject, 250);
        $near = PcreAttemptSteps::steps($pinned, $subject, 500);
        $this->assertGreaterThanOrEqual(250, $far - $near, \sprintf('Oracle: the attempts of %s take %d then %d steps.', $pattern, $far, $near));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' matches its run.');

        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame($run, $cost->run, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideBoundedRepeatsBesideTheRun(): iterable
    {
        yield 'a possessive repeat of another character' => ['pattern' => '/a+b|c{1,300}+d/', 'run' => 'a'];
        // Kept with every way through it, the group reads none of the run.
        yield 'an atomic group of another character' => ['pattern' => '/a+b|(?>c{1,300})d/', 'run' => 'a'];
        yield 'a group a repeat of one character stands before' => ['pattern' => '/a+b|x*(?:y)?+z/', 'run' => 'a'];
        yield 'a possessive repeat at the cutoff, unrolled' => ['pattern' => '/a+b|a{1,16}+c/', 'run' => 'a'];
        yield 'a repeat that gives back before the end of a line' => ['pattern' => '/a+b|a{1,100}$/m', 'run' => 'a'];
        yield 'a repeat that gives back before the end of the subject' => ['pattern' => '/a+b|a{1,100}\z/', 'run' => 'a'];
    }

    /**
     * The code unit the pattern requires last is one the possessive repeat
     * reads: every breaker holds it, and a witness one of whose characters
     * a body kept whole reads is not read exactly. The attempts of the run
     * grow all the same on the engine, which the analysis leaves
     * unreported rather than vouch for a breaker the repeat may cross: the
     * search goes unread.
     */
    #[Test]
    public function test_search_cost_is_not_reported_when_every_breaker_holds_a_character_of_the_possessive_bounded_repeat(): void
    {
        $pattern = '/(?:a+b|c{1,300}+d)c/';
        $subject = str_repeat('a', 1000).'!c';
        $pinned = PcreAttemptSteps::pinned($pattern);
        $far = PcreAttemptSteps::steps($pinned, $subject, 250);
        $near = PcreAttemptSteps::steps($pinned, $subject, 500);
        $this->assertGreaterThanOrEqual(250, $far - $near, \sprintf('Oracle: the attempts of %s take %d then %d steps.', $pattern, $far, $near));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: '.$pattern.' matches its run.');

        $analyzer = new RedosAnalyzer();
        $this->assertInstanceOf(RedosSearchCost::class, $analyzer->analyze('/(?:a+b|c{1,300}d)c/')->searchCost, 'control: the repeat that gives back keeps the witness');
        $this->assertNull($analyzer->analyze($pattern)->searchCost, $pattern);
        $this->assertSearchUnread($analyzer->analyze($pattern), $pattern);
    }

    /**
     * \G holds wherever an attempt is pinned, so a pinned replay would
     * count the \G alternative at every offset; the search tries it only at
     * its start. Not confirmed, not reported.
     */
    #[Test]
    public function test_search_cost_is_not_confirmed_by_a_pinned_replay_of_a_continuation_anchor(): void
    {
        $analyzer = new RedosAnalyzer();

        $this->assertNull(self::searchCostOf($analyzer->analyze('/\G\s+$|(?<=y)\s+z/')));
        $this->assertNull(self::searchCostOf($analyzer->analyze('/\G\s+$|(?<=y)\s+z/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))));
    }

    /**
     * A possessive or atomic loop never backtracks, yet still reads the run
     * at every start: the search is quadratic all the same. The step counter
     * does not see inside them (PcreAttemptSteps), so these rows rest on the
     * clock: 24.0 / 94.2 ms for /a++b/ on "a"x10k/20k."cb", 24.4 / 95.2 ms
     * for /(?>a+)+$/ on "a"x10k/20k."x", 16.1 / 62.9 / 252.9 ms for
     * /(?>.*)[xy]/ on "!"x5k/10k/20k (without s, the atomic dot-star stops at
     * each line end), pcre.jit=0 (measured, not asserted).
     */
    #[Test]
    #[DataProvider('provideNonBacktrackingLoops')]
    public function test_search_cost_is_reported_through_a_loop_that_never_backtracks(string $pattern, string $run): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame(2, $cost->degree, $pattern);
        $this->assertSame($run, $cost->run, $pattern);
        $this->assertSame(0, preg_match($pattern, $cost->build(100)), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideNonBacktrackingLoops(): iterable
    {
        yield 'possessive loop' => ['pattern' => '/a++b/', 'run' => 'a'];
        yield 'atomic loop repeated' => ['pattern' => '/(?>a+)+$/', 'run' => 'a'];
        yield 'atomic dot-star without s' => ['pattern' => '/(?>.*)[xy]/', 'run' => '!'];
        // Under u PCRE2 reads these classes one character at a time, not as
        // its any character, which moves to the end in one step: 96.4 /
        // 385.8 / 1550.0 ms and 29.8 / 119.6 / 475.4 ms on "a"x5k/10k/20k."b".
        yield 'possessive [\s\S]* under u' => ['pattern' => '/a[\s\S]*+b/u', 'run' => 'a'];
        yield 'possessive class of every character but the surrogates under u' => ['pattern' => '/a[\x00-\x{D7FF}\x{E000}-\x{10FFFF}]*+b/u', 'run' => 'a'];
    }

    /**
     * The run word is read from the loop of the automaton, a word and not
     * only one character, a prefix that lies in the run included.
     */
    #[Test]
    #[DataProvider('provideRunWords')]
    public function test_search_cost_run_is_the_word_of_the_loop(string $pattern, string $run): void
    {
        $cost = (new RedosAnalyzer())->analyze($pattern)->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame($run, $cost->run, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideRunWords(): iterable
    {
        yield 'literal loop' => ['pattern' => '/a+b/', 'run' => 'a'];
        yield 'lazy loop' => ['pattern' => '/a+?b/', 'run' => 'a'];
        yield 'optional item before the loop' => ['pattern' => '/x?a+b/', 'run' => 'a'];
        yield 'counted loop' => ['pattern' => '/a{2,}b/', 'run' => 'a'];
        yield 'U modifier' => ['pattern' => '/a+b/U', 'run' => 'a'];
        yield 'two-character run word' => ['pattern' => '/(?:ab)+c/', 'run' => 'ab'];
        // Raw bytes: the two UTF-8 bytes of U+00E9.
        yield 'multibyte character under u' => ['pattern' => '/[é]+x/u', 'run' => 'é'];
        yield 'newline run under m' => ['pattern' => '/^\s+x/m', 'run' => "\n"];
        yield 'newline run under an inline m' => ['pattern' => '/(?m)^\s+x/', 'run' => "\n"];
        yield 'newline run after a leading dot-star' => ['pattern' => '/.*\n+x/', 'run' => "\n"];
    }

    /**
     * The run an attempt reads into its loop from where it starts: each "a"
     * of "a0" x n starts an attempt of "a0[^x]++.", which reads "a0" into
     * "[^x]++"; that loop reads the rest of the run, and "." fails at its
     * end. No word of the loop alone makes such a run: "a" fails on the
     * second "a", and PCRE2 starts no attempt at "0", as every match starts
     * with "a". The engine reads the rest of the run at each word, some
     * sixteen times as long on four times the run in the interpreter (PHP
     * 8.4.28, PCRE2 10.49): 2.0 then 32 ms for "a0[^x]++." on 2,000 then
     * 8,000 "a0", 60 then 970 ms for "foo\w+\d" on 2,000 then 8,000 "foo".
     * The oracle asks for sixty-four times as long on sixteen times the
     * witness itself, and confirmed mode replays it.
     */
    #[Test]
    #[DataProvider('provideRunsReadIntoTheLoop')]
    public function test_search_cost_run_is_the_word_an_attempt_reads_into_its_loop(string $pattern, string $run, string $breaker, int $words): void
    {
        [$short, $long] = self::searchSeconds(PcreInterpreter::pattern($pattern), str_repeat($run, $words).$breaker, str_repeat($run, 16 * $words).$breaker);
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: the search of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $short, 1e3 * $long));

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear, 'safe (proven)'], [$analysis->proof, $analysis->complexity, $analysis->headline()], $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', $run, $breaker, null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, breaker: string, words: int}>
     */
    public static function provideRunsReadIntoTheLoop(): iterable
    {
        yield 'two characters before a possessive loop' => ['pattern' => '/a0[^x]++./', 'run' => 'a0', 'breaker' => '', 'words' => 500];
        yield 'a character and a class before the loop' => ['pattern' => '/a\d[^x]++./', 'run' => 'a0', 'breaker' => '', 'words' => 500];
        yield 'three characters before the loop' => ['pattern' => '/foo\w+\d/', 'run' => 'foo', 'breaker' => '', 'words' => 125];
        yield 'two characters before a loop of a class' => ['pattern' => '/ab[a-z]+\d/', 'run' => 'ab', 'breaker' => '', 'words' => 500];
        yield 'a dollar after the loop' => ['pattern' => '/a0\w+$/', 'run' => 'a0', 'breaker' => '!', 'words' => 500];
        // The breaker holds a newline, which the dot does not read, then a
        // character "$" does not hold before.
        yield 'a loop of the dot before a dollar' => ['pattern' => '/ab.+$/', 'run' => 'ab', 'breaker' => "\n!", 'words' => 125];
        // Only the second branch reads a word the loop reads again.
        yield 'the second of two branches before the loop' => ['pattern' => '/(?:x|a0)[^x]++./', 'run' => 'a0', 'breaker' => '', 'words' => 500];
        // Forty-seven loops of one letter, each attempt of which matches at
        // once, come first: their words stay short of the most tried, and
        // the loop of "y[^!]+z" gives its own.
        yield 'a loop after forty-seven others' => ['pattern' => self::lettersThen(47, 'y[^!]+z'), 'run' => 'y', 'breaker' => '', 'words' => 250];
    }

    /**
     * The run words tried stop at forty-eight: past them, the runs are read
     * over the attempts alive at each character, whatever their word.
     * Forty-eight loops of one letter, each attempt of which matches at
     * once, give their forty-eight words first; the loop of "y[^!]+z" gives
     * none, and reads the rest of a run of "y" at each attempt: 20 then
     * 330 ms for "a+|b+|c+|y[^!]+z" on 2,000 then 8,000 "y" in the
     * interpreter (PHP 8.4.28, PCRE2 10.49). The oracle reads the steps of
     * the attempts, and confirmed mode replays the witness.
     */
    #[Test]
    public function test_search_cost_run_is_read_past_the_run_words_tried(): void
    {
        $pattern = self::lettersThen(48, 'y[^!]+z');
        $this->assertEachAttemptReadsTheRestOfTheRun($pattern, 'y');

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear, 'safe (proven)'], [$analysis->proof, $analysis->complexity, $analysis->headline()], $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', 'y', '', null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * A loop gives its first eight words before the words of the loops
     * after it, and the rest after them all. "[a-p]+q" reads nine classes,
     * "a" to "h" one each, as the branches before it name them, then "i"
     * to "p" together. Each attempt on a run of one of the first eight
     * matches at once; on a run of "i", it reads the rest of the run: 1.3
     * then 18 ms on 2,000 then 8,000 "i" in the interpreter (PHP 8.4.28,
     * PCRE2 10.49). The oracle reads the steps of the attempts, and
     * confirmed mode replays the witness.
     */
    #[Test]
    public function test_search_cost_run_is_a_word_a_loop_gives_past_its_first_eight(): void
    {
        $pattern = '/a|b|c|d|e|f|g|h|[a-p]+q/';
        $this->assertEachAttemptReadsTheRestOfTheRun($pattern, 'i');

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', 'i', '', null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * A loop's words past its first eight are tried up to forty-eight: past
     * them, the runs are read over the attempts alive at each character,
     * whatever their word. "[0-9A-Za-z]+!" reads fifty-seven classes, "0"
     * to "9", "A" to "Z" and "a" to "t" one each, as the branches before it
     * name them, then "u" to "z" together. Each attempt on a run of one of
     * the first fifty-six matches at once; on a run of "u", it tries the
     * fifty-six branches, then reads the rest of the run: 4.1 then 167 ms
     * on 3,000 then 24,000 "u" in the interpreter (PHP 8.4.28, PCRE2
     * 10.49), forty-one times as long, and thirty-six to forty-one on
     * 10.39, 10.40 and 10.44. The branches weigh on the shorter run: on
     * four times the run the search took eleven times as long only, near
     * the eight asked for. The oracle asks for sixteen times as long on
     * eight times the run, where a linear search takes eight, and
     * confirmed mode replays the witness.
     */
    #[Test]
    public function test_search_cost_run_is_read_where_a_loop_gives_more_run_words_than_are_tried(): void
    {
        $pattern = '/'.implode('|', [...str_split('0123456789'), ...range('A', 'Z'), ...range('a', 't')]).'|[0-9A-Za-z]+!/';
        [$short, $long] = self::searchSeconds(PcreInterpreter::pattern($pattern), str_repeat('u', 3000), str_repeat('u', 24000));
        $this->assertGreaterThanOrEqual(16 * $short, $long, \sprintf('Oracle: the search of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $short, 1e3 * $long));

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear, 'safe (proven)'], [$analysis->proof, $analysis->complexity, $analysis->headline()], $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', 'u', '', null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $this->assertNotContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * A run may alternate the classes one step of a loop reads. "[ab]+c"
     * reads "a" and "b", which "aa" and "bb" tell apart: each attempt on a
     * run of "a" matches "aa" at once, and on a run of "b" "bb". On a run of
     * "ab" neither matches, and "[ab]+c" reads the rest of the run at each
     * attempt. So does "[ab][ab]*c", whose loop starts no attempt, on "ab";
     * "(?:[ab]a)+c", whose second step reads "a" alone, on "ba", where its
     * first words give "aa" alone; and "(?:[ab]xy)+z" on "axybxy", two
     * rounds of its three steps. In the interpreter (PHP 8.4.28, PCRE2
     * 10.49): 1.2 then 18, 1.2 then 19 and 9.4 then 152 ms on 1,000 then
     * 4,000 "ab", "ab" and "ba", 4.2 then 69 ms on 333 then 1,333 "axybxy".
     * The oracle reads the steps of the attempts, and confirmed mode replays
     * the witness.
     */
    #[Test]
    #[DataProvider('provideRunsThatAlternateClasses')]
    public function test_search_cost_run_alternates_the_classes_a_loop_reads(string $pattern, string $run): void
    {
        $this->assertEachAttemptReadsTheRestOfTheRun($pattern, $run);

        $analyzer = new RedosAnalyzer();
        $analysis = $analyzer->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
        $cost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '', $run, '', null], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker, $cost->replayed], $pattern);

        $replayed = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed, $pattern.' in confirmed mode');
        $this->assertTrue($replayed->replayed, $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideRunsThatAlternateClasses(): iterable
    {
        yield 'a loop of two classes' => ['pattern' => '/aa|bb|[ab]+c/', 'run' => 'ab'];
        yield 'a loop after its first round' => ['pattern' => '/aa|bb|[ab][ab]*c/', 'run' => 'ab'];
        yield 'a step of two classes beside a step of one' => ['pattern' => '/aa|(?:[ab]a)+c/', 'run' => 'ba'];
        yield 'two rounds of three steps' => ['pattern' => '/(?:[ab]xy)+z|axyaxy|bxybxy/', 'run' => 'axybxy'];
    }

    /**
     * The attack as the per-attempt witness writes it: each part a PHP
     * double-quoted literal, the run "x n", an empty prefix or breaker left
     * out.
     */
    #[Test]
    public function test_search_cost_renders_the_attack_like_the_attempt_witness(): void
    {
        $this->assertSame('"x" . " " x n . "!"', (new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, 'x', ' ', '!', false))->render());
        $this->assertSame('" " x n . "!"', (new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, '', ' ', '!', false))->render());
        $this->assertSame('"\u{E9}" x n', (new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, '', 'é', '', true))->render());
    }

    #[Test]
    public function test_search_cost_builds_the_run_repeated_then_the_breaker(): void
    {
        $cost = (new RedosAnalyzer())->analyze('/(?:ab)+c/')->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame('ababab'.$cost->breaker, $cost->build(3));
        $this->assertSame($cost->breaker, $cost->build(0));
        // A negative count is no run at all, never an error.
        $this->assertSame($cost->breaker, $cost->build(-1));
    }

    /**
     * Every attempt is tied to the search start: an unanchored search makes
     * one long attempt, not n. Proven linear per attempt, so the null is a
     * claim and not a fallback.
     */
    #[Test]
    #[DataProvider('provideAnchoredSearches')]
    public function test_search_cost_is_not_reported_when_every_attempt_is_tied_to_the_search_start(string $pattern): void
    {
        // PCRE2 up to 10.47 reads a class that combines characters at or
        // below U+00FF with characters at U+0100 and above incorrectly
        // (pcre2test 10.44: no match on U+0100): the scan of the leading
        // class misses code points, and the search reads as unanchored.
        if ('/[[:^ascii:][:ascii:]]*\d$/u' === $pattern) {
            $this->requiresPcre2('10.48', $pattern);
        }

        $this->requiresPcre2For($pattern, ['10.45' => self::CLASSES_OF_EVERY_CHARACTER]);

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertNull(self::searchCostOf($analysis), $pattern);
    }

    /**
     * pcre2test 10.49 reports "anchored" for the caret, \A, \G, A and the
     * leading dot-star under s rows, and "First code unit at start or follows
     * newline" for the caret under m and the leading dot-star without s.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideAnchoredSearches(): iterable
    {
        yield 'caret without m' => ['pattern' => '/^a+b/'];
        yield '\A' => ['pattern' => '/\Aa+b/'];
        yield '\G' => ['pattern' => '/\Ga+b/'];
        yield 'A modifier' => ['pattern' => '/a+b/A'];
        yield 'leading dot-star under s' => ['pattern' => '/.*[xy]/s'];
        yield 'leading lazy dot-star under s' => ['pattern' => '/.*?[xy]/s'];
        yield 'leading possessive dot-star under s' => ['pattern' => '/.*+[xy]/s'];
        yield 'leading dot-star in a capture under s, no back reference' => ['pattern' => '/(.*)[xy]/s'];
        // The run cannot hold a newline: one line start inside it.
        yield 'caret under m, newline-free run' => ['pattern' => '/^[a-z]+\d/m'];
        // An inline option taking m off: "^" holds at the subject's start only.
        yield 'caret under m taken off inline' => ['pattern' => '/(?-m)^\s+x/m'];
        yield 'caret under m reset inline' => ['pattern' => '/(?^)^\s+x/m'];
        // An option set inside a group ends with it.
        yield 'caret after a group holding only an inline m' => ['pattern' => '/(?:(?m)(?#c))^\s+x/'];
        yield 'leading dot-star without s, newline-free run' => ['pattern' => '/.*[xy]/'];
        yield 'caret then a run, alternatives both anchored' => ['pattern' => '/^a+b|\Ac+d/'];
        // A start option reads nothing: the dot-star after it still leads
        // (pcre2test 10.49: "anchored" under s, "follows newline" without;
        // under (*CR) and (*ANY) the newline is theirs). (*NO_START_OPT)
        // keeps the anchor under s.
        yield 'leading dot-star under s after (*UCP)' => ['pattern' => '/(*UCP).*[xy]/s'];
        yield 'leading dot-star after (*UCP), newline-free run' => ['pattern' => '/(*UCP).*[xy]/'];
        yield 'leading dot-star under s after a match limit' => ['pattern' => '/(*LIMIT_MATCH=1000000).*[xy]/s'];
        yield 'leading dot-star under s with (*NO_START_OPT)' => ['pattern' => '/(*NO_START_OPT).*[xy]/s'];
        yield 'leading dot-star under (*CR), newline-free run' => ['pattern' => '/(*CR).*[xy]/'];
        yield 'leading dot-star under (*ANY), newline-free run' => ['pattern' => '/(*ANY).*[xy]/'];
        yield 'leading dot-star after (*UCP), before a top-level alternation' => ['pattern' => '/(*UCP).*[xy]|^z/s'];
        // Without u, a class of every character is PCRE2's any character
        // from 10.45: the leading [\s\S]* is anchored like ".*" under s
        // (pcre2test 10.49: "anchored"; not under utf and ucp, see the
        // quadratic rows). Each class row below holds from 10.45.
        yield 'leading [\s\S]* without u' => ['pattern' => '/[\s\S]*\d$/'];
        // Each row below takes 0.1 / 0.2 / 0.3 ms or less on "!"x5k/10k/20k
        // with pcre.jit=0: one long attempt.
        yield 'dot-star or caret' => ['pattern' => '/.*=|^x/'];
        yield 'dot-star or caret, under s' => ['pattern' => '/.*=|^x/s'];
        yield 'leading dot-star in a group under s' => ['pattern' => '/(?:.*)\w+/s'];
        yield 'leading dot-star in a named group under s' => ['pattern' => '/(?<n>.*)\w+/s'];
        yield 'leading dot-star in a branch reset group under s' => ['pattern' => '/(?|.*)\w+/s'];
        yield 'leading dot-star in an option group setting s' => ['pattern' => '/(?s:.*)\w+/'];
        yield 'comment before a leading dot-star under s' => ['pattern' => '/(?#c).*[xy]/s'];
        yield 'leading \N* under m, newline-free run' => ['pattern' => '/\N*\s+/m'];
        yield 'leading [\p{Any}]* under u' => ['pattern' => '/[\p{Any}]*\d$/u'];
        // PCRE2 reads a property name loosely: case, spaces, "-" and "_"
        // aside, and "\P" with "^" is "\p" (pcre2test 10.49, utf and ucp:
        // "anchored"). Each row takes 0.1 / 0.1 / 0.2 ms on "!"x5k/10k/20k
        // (pcre.jit=0).
        yield 'leading [\p{A_ny}]* under u' => ['pattern' => '/[\p{A_ny}]*\d$/u'];
        yield 'leading [\p{ Any }]* under u' => ['pattern' => '/[\p{ Any }]*\d$/u'];
        yield 'leading [\p{a-n-y}]* under u' => ['pattern' => '/[\p{a-n-y}]*\d$/u'];
        yield 'leading [\P{^A_ny}]* under u' => ['pattern' => '/[\P{^A_ny}]*\d$/u'];
        // A class whose ranges cover every code point, the surrogates
        // included, is PCRE2's any character under u, whatever else it holds
        // (pcre2test 10.49, utf and ucp: "anchored"); so is a negated class
        // of "\P{Any}" alone. Each row takes 0.1 / 0.1 / 0.2 ms on
        // "!"x5k/10k/20k (pcre.jit=0).
        yield 'leading class of every code point under u' => ['pattern' => '/[\x00-\x{10FFFF}]*\d$/u'];
        yield 'leading class of every code point in braces under u' => ['pattern' => '/[\x{0}-\x{10FFFF}]*[xy]/u'];
        yield 'leading class of every code point and a property under u' => ['pattern' => '/[\x00-\x{10FFFF}\d]*\d$/u'];
        yield 'leading class of every horizontal space and the rest under u' => ['pattern' => '/[\h\H]*\d$/u'];
        yield 'leading class of every vertical space and the rest under u' => ['pattern' => '/[\v\V]*\d$/u'];
        yield 'leading class of every code point and a property, the range first, under u' => ['pattern' => '/[\x00-\x{10FFFF}\pL]*\d$/u'];
        yield 'leading negated class of no character under u' => ['pattern' => '/[^\P{Any}]*\d$/u'];
        yield 'leading negated class of no character, loosely spelled, under u' => ['pattern' => '/[^\P{a_ny}]*\d$/u'];
        // Under u, "[:ascii:]" is U+0000-U+007F and "[:^ascii:]" every code
        // point above, "[:blank:]" is "\h" and "[:^blank:]" is "\H"
        // (pcre2test 10.49, utf and ucp: "anchored").
        yield 'leading class of POSIX classes under u' => ['pattern' => '/[[:^ascii:][:ascii:]]*\d$/u'];
        yield 'leading class of "[:^ascii:]" and a range under u' => ['pattern' => '/[[:^ascii:]\x00-\x7F]*\d$/u'];
        yield 'leading class of "[:^blank:]" and "\h" under u' => ['pattern' => '/[[:^blank:]\h]*\d$/u'];
        yield 'leading class of "[:blank:]" and its negation under u' => ['pattern' => '/[[:blank:][:^blank:]]*\d$/u'];
        yield 'leading class of "[:^blank:]" and a range under u' => ['pattern' => '/[[:^blank:]\x00-\x{FF}\x{1680}\x{180E}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]*\d$/u'];
        // PCRE2 anchors these too; under i a class whose gaps the other
        // cases may fill is not read: undecided, no witness.
        yield 'leading caseless class whose gap the other case fills under u' => ['pattern' => '/[\x00-\x40\x42-\x{10FFFF}]*\d$/iu'];
    }

    /**
     * Under (*CRLF) the dot without s and "\N" take any character but a
     * carriage return a line feed follows. PCRE2 starts a leading ".*" or
     * "\N*" at the subject's start and after "\r\n" only, never after a
     * lone line feed, which the dot reads: "/(*CRLF).*[xy]/" reads a run of
     * "!" or of "!\n" in one attempt. After a literal, or where the pattern
     * reads on past the newline a line starts after, an attempt starts
     * inside the run and reads the rest of it, as in "/a.*[xy]/". The oracle
     * times the search in the interpreter on n then 16n run words and a "!":
     * some sixteen times as long when it is linear, 256 times when it is
     * quadratic (PHP 8.4, PCRE2 10.50: 0.09 then 23 ms on 125 then 2,000 "a"
     * for "/(*CRLF)a.*[xy]/", 0.06 then 1 ms on 2,500 then 40,000 "!\n"
     * for "/(*CRLF).*[xy]/"), of which sixty-four are asked.
     */
    #[Test]
    #[DataProvider('provideSearchesUnderCrlf')]
    public function test_search_cost_reads_the_dot_and_n_under_crlf(string $pattern, string $run, int $words, bool $quadratic): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$short, $long] = self::searchSeconds($counted, str_repeat($run, $words).'!', str_repeat($run, 16 * $words).'!', $quadratic ? 0.0004 : 0.001);
        $this->assertSame($quadratic, $long >= 64 * $short, \sprintf('Oracle disagrees with the row %s: %.2f then %.2f ms.', $pattern, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertSame($quadratic, $analysis->hasQuadraticSearch(), $pattern);
        $this->assertSame(!$quadratic, $analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int, quadratic: bool}>
     */
    public static function provideSearchesUnderCrlf(): iterable
    {
        yield 'a dot-star after a literal' => ['pattern' => '/(*CRLF)a.*[xy]/', 'run' => 'a', 'words' => 125, 'quadratic' => true];
        yield 'a \N-star after a literal' => ['pattern' => '/(*CRLF)a\N*[xy]/', 'run' => 'a', 'words' => 125, 'quadratic' => true];
        yield 'a leading dot-star' => ['pattern' => '/(*CRLF).*[xy]/', 'run' => '!', 'words' => 5000, 'quadratic' => false];
        yield 'a leading \N-star' => ['pattern' => '/(*CRLF)\N*[xy]/', 'run' => '!', 'words' => 5000, 'quadratic' => false];
        yield 'a leading dot-star over lone line feeds' => ['pattern' => '/(*CRLF).*[xy]/', 'run' => "!\n", 'words' => 2500, 'quadratic' => false];
        yield 'a leading dot-star read on past each newline' => ['pattern' => '/(*CRLF).*(?:\r\n.*)*[xy]/', 'run' => "!\r\n", 'words' => 75, 'quadratic' => true];
    }

    /**
     * An atomic group or a possessive repeat whose body is no run of one
     * set is kept with every way through it, and a witness through it is
     * reported only once the replay confirms it. A run of the dot or "\N"
     * is one under (*CRLF), where it stops before a carriage return a line
     * feed follows: in the theoretical mode its search would go unread, and
     * the pattern keeps the heuristics' verdict. The engine reads the rest
     * of the run at each attempt (in the interpreter, some sixteen times as
     * long on four times the run: 0.9 then 13 ms on 1,000 then 4,000 "a"
     * for "/(*CRLF)a.*+[xy]/"). The oracle asks for sixty-four times as long
     * on sixteen times the run, where a linear search takes sixteen times as
     * long and a quadratic one 256.
     */
    #[Test]
    #[DataProvider('provideRunsKeptWholeUnderCrlf')]
    public function test_a_run_of_the_dot_or_n_kept_whole_under_crlf_is_not_proven(string $pattern, string $run, int $words): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        [$short, $long] = self::searchSeconds($counted, str_repeat($run, $words).'!', str_repeat($run, 16 * $words).'!');
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: the search of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $short, 1e3 * $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, words: int}>
     */
    public static function provideRunsKeptWholeUnderCrlf(): iterable
    {
        yield 'a possessive dot-star' => ['pattern' => '/(*CRLF)a.*+[xy]/', 'run' => 'a', 'words' => 500];
        yield 'a possessive \N-plus' => ['pattern' => '/(*CRLF)a\N++[xy]/', 'run' => 'a', 'words' => 500];
        yield 'an atomic \N-star' => ['pattern' => '/(*CRLF)a(?>\N*)[xy]/', 'run' => 'a', 'words' => 500];
        yield 'a possessive repeat of a dot or a newline' => ['pattern' => '/(*CRLF)a(?:.|\r\n)*+[xy]/', 'run' => 'a', 'words' => 150];
        yield 'possessive dot-stars over lines' => ['pattern' => '/(*CRLF)\r\n.*+(?:\r\n.*+)*[xy]/', 'run' => "\r\naa", 'words' => 50];
    }

    /**
     * No breaking suffix makes every attempt inside the run fail after
     * consuming it: the loop accepts inside the run, the only character that
     * breaks the run is the one the pattern requires, or the run must be
     * entered by something else than itself.
     */
    #[Test]
    #[DataProvider('provideSearchesWithoutWitness')]
    public function test_search_cost_is_not_reported_without_a_breaking_suffix(string $pattern): void
    {
        $this->requiresPcre2For($pattern, ['10.45' => self::CLASSES_OF_EVERY_CHARACTER]);

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern);
        $this->assertNull(self::searchCostOf($analysis), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSearchesWithoutWitness(): iterable
    {
        // The attempt accepts after one character.
        yield 'loop alone' => ['pattern' => '/a+/'];
        yield 'class loop alone' => ['pattern' => '/[0-9]+/'];
        // Only " breaks [^"]+, and it completes the match; without a " the
        // required-code-unit check fails every attempt in one step.
        yield 'negated class closed by its own complement' => ['pattern' => '/[^"]+"/'];
        // Only the attempt at "=" enters the run.
        yield 'run entered by another character' => ['pattern' => '/=\s+$/'];
        // Only the attempt at the last "a" reaches the "b": 0.1 / 0.2 / 0.4
        // ms on "a"x5k/10k/20k."b" (pcre.jit=0).
        yield 'literal pair the run does not repeat' => ['pattern' => '/ab\w+/'];
        // A run holding a newline gives $ a match before it; a run without
        // one has a single line start: at most two long attempts.
        yield 'caret and dollar under m' => ['pattern' => '/^\s+$/m'];
        // PCRE2 moves a greedy any-character repeat under s to the end in one
        // step; atomic, nothing backtracks into it. Not anchored, yet each
        // attempt is constant: 0.4 ms / 0.7 ms on a×10k / a×20k with
        // pcre.jit=0 (measured, not asserted), against 62.8 / 251.2 ms for
        // the same pattern without s.
        yield 'atomic leading dot-star under s' => ['pattern' => '/(?>.*)[xy]/s'];
        // A class of every code point is PCRE2's any character under u from
        // 10.45: the possessive repeat moves to the end in one step (0.2 /
        // 0.3 / 0.5 ms on "a"x5k/10k/20k."b", pcre.jit=0).
        yield 'possessive class of every code point under u' => ['pattern' => '/a[\x00-\x{10FFFF}]*+b/u'];
        // So is a class holding "\p{Any}" loosely spelled (0.1 / 0.3 / 0.5 ms
        // on "a"x5k/10k/20k."b", pcre.jit=0).
        yield 'possessive class of \p{A_ny} under u' => ['pattern' => '/a[\p{A_ny}]*+b/u'];
        yield 'possessive class of [\s\S] and \p{ any} under u' => ['pattern' => '/a[\s\S\p{ any}]*+b/u'];
        yield 'possessive class of \P{^A_ny} under u' => ['pattern' => '/a[\P{^A_ny}]*+b/u'];
    }

    /**
     * The search cost is computed only when one attempt is proven linear: a
     * worse per-attempt verdict already covers the search, and an unproven
     * one gives nothing to build on. Null means "no witness found", never "a
     * linear search".
     */
    #[Test]
    #[DataProvider('provideAttemptsNotProvenLinear')]
    public function test_search_cost_is_computed_only_on_an_attempt_proven_linear(string $pattern, RedosMode $mode, RedosProof $proof): void
    {
        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions($mode));

        $this->assertSame($proof, $analysis->proof, $pattern);
        $this->assertNull(self::searchCostOf($analysis), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, mode: RedosMode, proof: RedosProof}>
     */
    public static function provideAttemptsNotProvenLinear(): iterable
    {
        yield 'quadratic attempt' => ['pattern' => '/a*a*$/', 'mode' => RedosMode::Theoretical, 'proof' => RedosProof::Proven];
        yield 'exponential attempt' => ['pattern' => '/(a+)+$/', 'mode' => RedosMode::Theoretical, 'proof' => RedosProof::Proven];
        yield 'back reference, heuristic' => ['pattern' => '/(a+)\1+/', 'mode' => RedosMode::Theoretical, 'proof' => RedosProof::Heuristic];
        yield 'analysis off' => ['pattern' => '/\s+$/', 'mode' => RedosMode::Off, 'proof' => RedosProof::NotAnalyzed];
        yield 'start option outside the model' => ['pattern' => '/(*CR).*[xy]$/', 'mode' => RedosMode::Theoretical, 'proof' => RedosProof::Heuristic];
    }

    /**
     * A witness through a lookaround the model does not read is reported
     * only once the engine replay confirms it: never in the theoretical mode,
     * with replayed true in the confirmed one.
     */
    #[Test]
    #[DataProvider('provideLookaroundSearches')]
    public function test_lookaround_witness_is_reported_only_once_the_engine_replay_confirms_it(string $pattern): void
    {
        $analyzer = new RedosAnalyzer();

        $this->assertNull(self::searchCostOf($analyzer->analyze($pattern)), $pattern);

        $cost = $analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost, $pattern);
        $this->assertSame(2, $cost->degree, $pattern);
        $this->assertTrue($cost->replayed, $pattern);
    }

    /**
     * Interpreter: 990 / 3960 ms and 962 / 3844 ms at n = 10k / 20k
     * (pcre.jit=0); the step counts are in RedosSearchCostEngineTest.
     *
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaroundSearches(): iterable
    {
        yield 'lookahead at the end' => ['pattern' => '/\s+(?=x$)/'];
        yield 'lookahead on a digit' => ['pattern' => '/[a-z]+(?=\d)/'];
    }

    /**
     * The search of preg_match() through a shape the model does not read
     * exactly: a lookaround, whose body may read the run where the model
     * counts no success behind it; an atomic body it keeps with every way
     * through it, which may succeed where the engine, committed to its first
     * way, fails; a bounded repeat it reads as unbounded. A witness found so,
     * or a run such a body reads, stands on the replay alone: in theoretical
     * mode, and in confirmed mode above the threshold of the replay, the
     * search goes unread. One attempt stays proven linear, with its severity
     * and its headline; the pattern is no longer proven safe, and the
     * abstractions say why. The engine reads the rest of the run at each
     * attempt, some sixteen times as long on four times the run in the
     * interpreter (PHP 8.4.28, PCRE2 10.49): 1.1 then 16 ms for "(?! +)[^x]"
     * on 2,000 then 8,000 spaces, 2.0 then 32 ms for "(?i:a)*+x!\d" on 500
     * then 2,000 "a" and "x!". The oracle asks for sixty-four times as long
     * on sixteen times the run, where a linear search takes sixteen times as
     * long and a quadratic one 256.
     */
    #[Test]
    #[DataProvider('provideSearchesNotReadExactly')]
    public function test_search_through_a_shape_the_model_does_not_read_exactly_goes_unread(string $pattern, string $run, string $breaker, int $words): void
    {
        // Before PCRE2 10.45 a possessive class of every character is read
        // one character at a time: one attempt of "/a+(?=[\s\S]*+x)/" alone
        // then takes some four times as long on twice the run (10.40, 10.42
        // and 10.44, without the JIT), and is not proven. The row skips
        // there before the oracle, whose search of 2,000 "a" takes 1.4 s on
        // 10.44, 84 ms on 10.49.
        $this->requiresPcre2For($pattern, ['10.45' => self::CLASSES_OF_EVERY_CHARACTER]);

        [$short, $long] = self::searchSeconds(PcreInterpreter::pattern($pattern), str_repeat($run, $words).$breaker, str_repeat($run, 16 * $words).$breaker);
        $this->assertGreaterThanOrEqual(64 * $short, $long, \sprintf('Oracle: the search of %s is not quadratic: %.2f then %.2f ms.', $pattern, 1e3 * $short, 1e3 * $long));

        $analyzer = new RedosAnalyzer();
        $this->assertSearchUnread($analyzer->analyze($pattern), $pattern);
        $this->assertSearchUnread($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::High)), $pattern.' above the threshold of the replay');
        $this->assertFalse($analyzer->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->isProvenSafe(), $pattern.' in confirmed mode');
    }

    /**
     * @return iterable<string, array{pattern: string, run: string, breaker: string, words: int}>
     */
    public static function provideSearchesNotReadExactly(): iterable
    {
        yield 'a lookahead whose body reads the run' => ['pattern' => '/(?! +)[^x]/', 'run' => ' ', 'breaker' => '', 'words' => 1000];
        yield 'a lookahead that reads to the end after the run' => ['pattern' => '/a+(?=[\s\S]*+x)/', 'run' => 'a', 'breaker' => '', 'words' => 125];
        // PCRE2 makes "a*" possessive before the group it may skip: the
        // lookahead fails at every position of the run.
        yield 'a lookahead failing at every position' => ['pattern' => '/(?=a*(?:b)?+a)(?:a+\d)?/', 'run' => 'a', 'breaker' => '', 'words' => 1000];
        yield 'lookaheads in a loop' => ['pattern' => '/(?=a+)(?:c|\w(?=[^b]c)[^b]){2,}(?:b|)/', 'run' => 'a', 'breaker' => '', 'words' => 1000];
        yield 'a lookbehind in a loop' => ['pattern' => '/(?:a|b(?=a))*(?:a(?<=\r))+.?/s', 'run' => 'a', 'breaker' => '', 'words' => 125];
        // "^" without m holds at the subject's start alone: the lazy loop
        // reads the rest of the run at each attempt before it fails.
        yield 'a negative lookahead in a lazy loop before a caret' => ['pattern' => '/\r(?:c|\s(?!ab)|a)*?^/', 'run' => "\rc", 'breaker' => '', 'words' => 60];
        yield 'a negative lookbehind in a lazy loop before a caret' => ['pattern' => '/\r(?:c|\s(?<!b)|a)*?^/', 'run' => "\rc", 'breaker' => '', 'words' => 60];
        yield 'a possessive repeat of a caseless group' => ['pattern' => '/(?i:a)*+x!\d/', 'run' => 'a', 'breaker' => 'x!', 'words' => 125];
        yield 'a possessive repeat of the dot under s' => ['pattern' => '/(?s:.)*+x!\d/', 'run' => '!', 'breaker' => '', 'words' => 125];
        yield 'an atomic alternation in a loop' => ['pattern' => '/(?>a|ab)*x!\d/', 'run' => 'a', 'breaker' => 'x!', 'words' => 125];
        yield 'a possessive repeat of a group setting an option' => ['pattern' => '/(?:(?i)a)*+x!\d/', 'run' => 'a', 'breaker' => 'x!', 'words' => 125];
        // Kept with every way through it, the repeat of pairs may stop
        // early and leave "[ab]" a character to match.
        yield 'a possessive repeat of pairs' => ['pattern' => '/a(?:[ab][ab])++[ab]/m', 'run' => 'ab', 'breaker' => 'b', 'words' => 125];
        yield 'a possessive bounded repeat in a loop' => ['pattern' => '/(?:a{1,300}+b)*!/', 'run' => 'ab', 'breaker' => 'a!', 'words' => 125];
        // Each word of the run enters the bounded repeat afresh, and goes
        // round it once.
        yield 'a bounded repeat in a loop' => ['pattern' => '/(?:a{1,300}b)*!/', 'run' => 'ab', 'breaker' => 'a!', 'words' => 125];
        yield 'a bounded repeat of a class in a loop' => ['pattern' => '/(?:[a-z]{1,30}\.)*com!/', 'run' => 'a.', 'breaker' => '!', 'words' => 125];
        yield 'a bounded repeat in a possessive loop' => ['pattern' => '/(?:(?:a{1,20} )*+)?+\w{64}!/', 'run' => 'a ', 'breaker' => '!', 'words' => 125];
        // The "b" after the run is the code unit PCRE2 requires before it
        // tries any attempt. Each attempt reads the run once: 1.1 then
        // 16 ms on 2,000 then 8,000 "a". On fewer, what an attempt costs
        // beside the run it reads would hide the square.
        yield 'an atomic loop in a lookahead' => ['pattern' => '/(?=(?>a+)+b)/', 'run' => 'a', 'breaker' => '!b', 'words' => 1000];
        // The atomic group is kept with every way through it: its first
        // branch reads "a0" into "[^x]++", which reads the rest of the run.
        yield 'a word read into a loop of an atomic group' => ['pattern' => '/a(?>(?:\d++[^x]++|c*!)|(?=ac{2,5})a{1,100})./', 'run' => 'a0', 'breaker' => '', 'words' => 500];
        // Read in place, the lookahead's "\B" looks at the character before
        // each attempt, which starts after each kind of character.
        yield 'a lookahead holding \B whose body reads the run' => ['pattern' => '/(?=\Ba*!)\w/', 'run' => 'a', 'breaker' => '', 'words' => 1000];
    }

    /**
     * The price of that reading: with no success counted behind a
     * lookaround, a search whose first attempt matches through a lookahead
     * that holds goes unread too. Its first attempt matches at the start of
     * the run, where the search stops.
     */
    #[Test]
    #[DataProvider('provideLinearSearchesNotReadExactly')]
    public function test_search_through_a_lookahead_that_holds_goes_unread_too(string $pattern): void
    {
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), str_repeat('a', 2000).'!b', $matches, \PREG_OFFSET_CAPTURE), 'Oracle: the search of '.$pattern.' finds no match.');
        $this->assertSame(0, $matches[0][1], 'Oracle: the first attempt of '.$pattern.' finds no match.');

        $this->assertSearchUnread((new RedosAnalyzer())->analyze($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLinearSearchesNotReadExactly(): iterable
    {
        yield 'a lookahead that holds at once' => ['pattern' => '/(?=a+)/'];
        yield 'a lookahead after a match that reads the run' => ['pattern' => '/a+(?=a|$)/'];
    }

    #[Test]
    public function test_confirmed_mode_replays_the_search_cost_witness(): void
    {
        $cost = (new RedosAnalyzer())->analyze('/\s+$/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low))->searchCost;

        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertTrue($cost->replayed);
        // The JIT is not measured, with or without it.
        $this->assertArrayNotHasKey('jit_linear', $cost->toArray());
    }

    #[Test]
    public function test_search_cost_json_is_degree_witness_and_replayed(): void
    {
        $json = self::encode((new RedosAnalyzer())->analyze('/a+b/'));

        $this->assertArrayHasKey('search_cost', $json);
        $cost = $json['search_cost'];
        $this->assertIsArray($cost);
        $this->assertSame(['degree', 'cause', 'witness', 'replayed'], array_keys($cost));
        $this->assertSame(2, $cost['degree']);
        $this->assertSame('unanchored_search', $cost['cause']);
        $this->assertIsArray($cost['witness']);
        $this->assertSame(['prefix', 'run', 'breaker'], array_keys($cost['witness']));
        $this->assertSame('', $cost['witness']['prefix']);
        $this->assertSame('a', $cost['witness']['run']);
        $this->assertIsString($cost['witness']['breaker']);
        $this->assertNull($cost['replayed']);
        $this->assertArrayNotHasKey('jit_linear', $cost);

        // 2.0.0-RC1 wrote "1" beside verdicts that changed since.
        $this->assertSame('2', RedosAnalyzer::ANALYSIS_VERSION);
        $this->assertSame('2', $json['analysis_version']);
    }

    /**
     * The witness parts are the inside of PHP double-quoted literals, like
     * the per-attempt witness: a multibyte character is escaped.
     */
    #[Test]
    public function test_search_cost_json_escapes_the_witness_like_the_attempt_witness(): void
    {
        $json = self::encode((new RedosAnalyzer())->analyze('/[é]+x/u'));

        $cost = $json['search_cost'] ?? null;
        $this->assertIsArray($cost);
        $this->assertIsArray($cost['witness']);
        $this->assertSame('\u{E9}', $cost['witness']['run']);
    }

    /**
     * The key is always there, null when no witness was found.
     */
    #[Test]
    #[DataProvider('provideAnalysesWithoutSearchCost')]
    public function test_search_cost_json_key_is_null_without_a_witness(string $pattern, RedosMode $mode): void
    {
        $json = self::encode((new RedosAnalyzer())->analyze($pattern, new RedosOptions($mode)));

        $this->assertArrayHasKey('search_cost', $json);
        $this->assertNull($json['search_cost']);
    }

    /**
     * @return iterable<string, array{pattern: string, mode: RedosMode}>
     */
    public static function provideAnalysesWithoutSearchCost(): iterable
    {
        yield 'anchored' => ['pattern' => '/^a+b/', 'mode' => RedosMode::Theoretical];
        yield 'exponential' => ['pattern' => '/(a+)+$/', 'mode' => RedosMode::Theoretical];
        yield 'heuristic' => ['pattern' => '/(a+)\1+/', 'mode' => RedosMode::Theoretical];
        yield 'not analyzed' => ['pattern' => '/\s+$/', 'mode' => RedosMode::Off];
    }

    #[Test]
    public function test_search_cost_defaults_to_null_on_a_hand_built_analysis(): void
    {
        $analysis = new RedosAnalysis(RedosSeverity::Safe, 0, complexity: RedosComplexity::Linear, proof: RedosProof::Proven);

        $this->assertNull(self::searchCostOf($analysis));
        $this->assertNull($analysis->jsonSerialize()['search_cost']);
    }

    /**
     * The search proof spends what the per-attempt proof left of the budget
     * and never takes from it: the smallest maxSteps that proves one attempt
     * linear is the one the per-attempt proof needs alone (measured
     * 2026-11-23), and an exhausted budget gives no witness, never an error.
     */
    #[Test]
    #[DataProvider('provideBudgetThresholds')]
    public function test_search_cost_does_not_raise_the_budget_of_the_per_attempt_proof(string $pattern, int $firstProvenAt): void
    {
        $below = (new RedosAnalyzer(options: new RedosOptions(maxSteps: $firstProvenAt - 1)))->analyze($pattern);
        $this->assertSame(RedosProof::BudgetExceeded, $below->proof, $pattern);
        $this->assertNull(self::searchCostOf($below), $pattern);

        $at = (new RedosAnalyzer(options: new RedosOptions(maxSteps: $firstProvenAt)))->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $at->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $at->complexity, $pattern);
        $this->assertTrue(null === $at->searchCost || 2 === $at->searchCost->degree, $pattern);

        $this->assertInstanceOf(RedosSearchCost::class, (new RedosAnalyzer())->analyze($pattern)->searchCost, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, firstProvenAt: int}>
     */
    public static function provideBudgetThresholds(): iterable
    {
        yield 'trailing whitespace' => ['pattern' => '/\s+$/', 'firstProvenAt' => 76];
        yield 'literal run' => ['pattern' => '/a+b/', 'firstProvenAt' => 43];
        yield 'two-character run word' => ['pattern' => '/(?:ab)+c/', 'firstProvenAt' => 60];
    }

    /**
     * The search proof pays its own steps out of the shared budget: one step
     * short of what it needs (measured 2026-11-25), one attempt stays proven
     * linear and no witness comes, never an error, and the search goes
     * unread; with them, the witness.
     */
    #[Test]
    #[DataProvider('provideSearchBudgetThresholds')]
    public function test_search_cost_is_charged_to_the_shared_budget(string $pattern, int $firstFoundAt): void
    {
        $below = (new RedosAnalyzer(options: new RedosOptions(maxSteps: $firstFoundAt - 1)))->analyze($pattern);
        $this->assertSame(RedosProof::Proven, $below->proof, $pattern);
        $this->assertSame(RedosComplexity::Linear, $below->complexity, $pattern);
        $this->assertNull(self::searchCostOf($below), $pattern);
        $this->assertSearchUnread($below, $pattern.' one step short of the budget');

        $at = (new RedosAnalyzer(options: new RedosOptions(maxSteps: $firstFoundAt)))->analyze($pattern);
        $this->assertInstanceOf(RedosSearchCost::class, $at->searchCost, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, firstFoundAt: int}>
     */
    public static function provideSearchBudgetThresholds(): iterable
    {
        yield 'trailing whitespace' => ['pattern' => '/\s+$/', 'firstFoundAt' => 112];
        yield 'literal run' => ['pattern' => '/a+b/', 'firstFoundAt' => 81];
        yield 'two-character run word' => ['pattern' => '/(?:ab)+c/', 'firstFoundAt' => 113];
    }

    /**
     * A library exception inside the search proof says nothing of one
     * attempt: the search proof gives no witness and RedosAnalyzer keeps the
     * per-attempt verdict it proved, never "not analyzed". Nor does it read
     * the search: it goes unread. The replay is where the proof meets the
     * running engine; a replayer that throws a library exception stands for
     * any such failure there.
     */
    #[Test]
    public function test_search_goes_unread_when_its_proof_throws_a_library_exception(): void
    {
        $this->assertInstanceOf(RedosSearchCost::class, self::findSearchCost('/\s+$/', new SearchCostReplayer()), 'control: the witness is found and replayed');

        $failing = new class implements SearchCostReplayerInterface {
            public bool $called = false;

            public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): bool
            {
                $this->called = true;

                throw new ResourceLimitException('The replay ran out of its limits.', ErrorCode::PatternTooLong);
            }

            public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of every match is not asked.');
            }

            public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of short matches is not asked.');
            }

            public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of a loop of preg_match() calls is not asked.');
            }

            public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): bool
            {
                throw new \LogicException('The replay of a later call is not asked.');
            }

            public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array
            {
                throw new \LogicException('The replay from the start is not asked.');
            }
        };

        $this->assertFalse(self::findSearchCost('/\s+$/', $failing));
        $this->assertTrue($failing->called, 'The failure was met inside the search proof.');
    }

    /**
     * The replay a test replaces is the interface, never a subclass of the
     * engine's replayer.
     */
    #[Test]
    public function test_the_engine_replayer_is_final_behind_its_interface(): void
    {
        $replayer = new \ReflectionClass(SearchCostReplayer::class);

        $this->assertTrue($replayer->isFinal());
        $this->assertTrue($replayer->implementsInterface(SearchCostReplayerInterface::class));
    }

    /**
     * After a retry that finds nothing, the loop goes one character on,
     * under u, and that character may be the last of the subject: no byte is
     * asked for past it, as ord('') is, which PHP 8.6 deprecates. A run the
     * analysis replays holds 256 bytes or more, all of them after the last
     * retry it follows: only an empty run leads there.
     */
    #[Test]
    #[DataProvider('provideLastCharacters')]
    public function test_replay_of_a_later_call_reads_no_byte_past_the_last_character(string $character): void
    {
        $this->assertSame(2, preg_match_all('/b?/u', $character), 'Oracle: an empty match before the character, and one after it.');

        $this->assertFalse((new SearchCostReplayer())->replaysLaterCall('/b?/u', $character, '', ''));
    }

    /**
     * @return iterable<string, array{character: string}>
     */
    public static function provideLastCharacters(): iterable
    {
        yield 'one byte' => ['character' => 'a'];
        yield 'two bytes' => ['character' => "\u{E9}"];
    }

    /**
     * Anything else is a bug: it surfaces.
     */
    #[Test]
    public function test_search_cost_proof_lets_an_exception_from_outside_the_library_through(): void
    {
        $failing = new class implements SearchCostReplayerInterface {
            public function replays(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null): bool
            {
                throw new \LogicException('A bug in the replay.');
            }

            public function replaysEveryMatch(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of every match is not asked.');
            }

            public function replaysShortMatches(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of short matches is not asked.');
            }

            public function replaysMatchLoop(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, ?array $calls = null): bool
            {
                throw new \LogicException('The replay of a loop of preg_match() calls is not asked.');
            }

            public function replaysLaterCall(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, ?int $offset = null): bool
            {
                throw new \LogicException('The replay of a later call is not asked.');
            }

            public function callsFromTheStart(string $pattern, string $prefix, string $run, string $breaker, ?ConfirmationOptions $options = null, bool $retries = true, int $offset = 0): array
            {
                throw new \LogicException('The replay from the start is not asked.');
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('A bug in the replay.');

        self::findSearchCost('/\s+$/', $failing);
    }

    /**
     * Confirmed mode replays the search cost only when its severity, medium,
     * reaches the threshold, like the per-attempt replay; below it the
     * witness stays as the model found it.
     */
    #[Test]
    public function test_confirmed_mode_replays_the_search_cost_only_from_its_threshold(): void
    {
        $analyzer = new RedosAnalyzer();

        $replayed = $analyzer->analyze('/\s+$/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::Medium))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $replayed);
        $this->assertTrue($replayed->replayed);

        $kept = $analyzer->analyze('/\s+$/', new RedosOptions(RedosMode::Confirmed, RedosSeverity::High))->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $kept);
        $this->assertNull($kept->replayed);
        $this->assertArrayNotHasKey('jit_linear', $kept->toArray());
    }

    /**
     * A pattern of so many loops of one letter, "a+|b+|…", then the branch.
     */
    private static function lettersThen(int $loops, string $branch): string
    {
        return '/'.implode('|', array_map(static fn (string $letter): string => $letter.'+', \array_slice([...range('a', 'x'), ...range('A', 'X')], 0, $loops))).'|'.$branch.'/';
    }

    /**
     * What the search proof finds after a fresh per-attempt proof, replayed
     * by the replayer given.
     */
    private static function findSearchCost(string $pattern, SearchCostReplayerInterface $replayer): RedosSearchCost|false|null
    {
        $ast = RegexParser::create()->parse($pattern);
        $options = new RedosOptions();
        $prover = new BacktrackProver($options->maxStates, $options->maxSteps, $options->boundedRepeatCutoff);
        $outcome = $prover->prove($ast);
        self::assertSame(RedosComplexity::Linear, $outcome->result?->complexity, $pattern);

        return (new SearchCostProver($replayer))->find($pattern, $ast, $outcome, true);
    }

    /**
     * @return array<mixed>
     */
    private static function encode(RedosAnalysis $analysis): array
    {
        $decoded = json_decode(json_encode($analysis, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The search of preg_match() went unread: one attempt keeps its proven
     * linear verdict, and no proof of safety stands on the search.
     */
    private function assertSearchUnread(RedosAnalysis $analysis, string $pattern): void
    {
        $this->assertSame(RedosProof::Proven, $analysis->proof, $pattern.': one attempt stays proven.');
        $this->assertSame(RedosComplexity::Linear, $analysis->complexity, $pattern.': one attempt stays proven linear.');
        $this->assertSame(RedosSeverity::Safe, $analysis->severity, $pattern);
        $this->assertSame('safe (proven)', $analysis->headline(), $pattern.': the headline speaks of one attempt.');
        $this->assertNull($analysis->searchCost, $pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.': the proof of safety goes.');
        $this->assertContains(SearchCostProver::UNREAD_SEARCH, $analysis->abstractions, $pattern);
    }

    /**
     * The search is quadratic on the run: it finds nothing, so it starts an
     * attempt at each word, and the attempts pinned 750, 500 and 250 words
     * before the end fail, each after one more step for each word at least
     * than the next.
     */
    private function assertEachAttemptReadsTheRestOfTheRun(string $pattern, string $run): void
    {
        $subject = str_repeat($run, 1000);
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject), 'Oracle: the search of '.$pattern.' finds a match in the run.');
        $pinned = PcreAttemptSteps::pinned($pattern);
        $steps = [];
        foreach ([250, 500, 750] as $words) {
            $this->assertSame(0, preg_match($pinned, $subject, $matches, 0, $words * \strlen($run)), \sprintf('Oracle: the attempt of %s past %d words matches.', $pattern, $words));
            $steps[] = PcreAttemptSteps::steps($pinned, $subject, $words * \strlen($run));
        }

        $this->assertGreaterThanOrEqual(250, $steps[0] - $steps[1], \sprintf('Oracle: the search of %s is not quadratic, its attempts take %s steps.', $pattern, implode(', ', $steps)));
        $this->assertGreaterThanOrEqual(250, $steps[1] - $steps[2], \sprintf('Oracle: the search of %s is not quadratic, its attempts take %s steps.', $pattern, implode(', ', $steps)));
    }

    /**
     * The search cost of an analysis, failing when RedosAnalysis has no such
     * property: reading a missing one gives null with a warning, and a null
     * is what the negative rows expect.
     */
    private static function searchCostOf(RedosAnalysis $analysis): ?RedosSearchCost
    {
        self::assertObjectHasProperty('searchCost', $analysis, 'RedosAnalysis has no searchCost property.');

        return $analysis->searchCost;
    }

    /**
     * The CPU time of the search of the short subject, then of the long
     * one, each the least of three readings timed in turn, each reading as
     * many searches in a row as last $atLeast seconds on the short subject:
     * four tenths of a millisecond where the search is to be quadratic,
     * whose long subject takes 256 times that.
     *
     * @return array{float, float}
     */
    private static function searchSeconds(string $pattern, string $short, string $long, float $atLeast = 0.0004): array
    {
        self::assertNotFalse(preg_match($pattern, $long), 'Oracle: '.$pattern.': '.preg_last_error_msg());
        $seconds = CpuClock::leastPerRunInTurn([
            'short' => static function () use ($pattern, $short): void {
                preg_match($pattern, $short);
            },
            'long' => static function () use ($pattern, $long): void {
                preg_match($pattern, $long);
            },
        ], $atLeast);

        return [$seconds['short'], $seconds['long']];
    }
}
