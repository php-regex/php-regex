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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\DiagnosticType;
use PHPRegex\Linter\Extraction\PregFunctions;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\SearchCostCause;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The search cost of the functions that look for every match, raised as
 * regex.lint.redos.search at the calls that run their loop: after each
 * empty match PHP retries the same offset with PCRE2_NOTEMPTY_ATSTART |
 * PCRE2_ANCHORED, and on a run of "a" each retry of "(?:a+\d)?" reads what
 * is left of it. PHP 8.4.28, PCRE2 10.49, on 2 000 to 16 000 "a" with
 * pcre.jit=0: preg_match_all() 2.27, 8.61, 34.08, 130.96 ms; preg_replace()
 * 2.24, 8.75, 34.82, 130.75 ms; preg_split() 2.31, 8.91, 33.23, 127.15 ms;
 * preg_match() and preg_grep() 0.01 ms.
 */
final class AnalysisServiceEveryMatchSearchCostTest extends TestCase
{
    private const SEARCH = 'regex.lint.redos.search';

    private const PATTERN = '/(?:a+\d)?/';

    #[Test]
    #[DataProvider('provideEveryMatchFunctions')]
    public function test_every_match_search_cost_is_raised_at_the_calls_that_loop(string $function): void
    {
        $this->assertGreaterThanOrEqual(100, self::matchesMade($function, str_repeat('a', 100).'!'), 'Oracle: '.$function.'() stops before the end of the run.');
        self::assertRetriesGrow();

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence(self::PATTERN, 'file.php', 1, $function.'()', everyMatch: $function));

        $this->assertCount(1, $issues);
        $this->assertSame('warning', $issues[0]->severity->level());
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $this->assertNull($analysis->searchCost);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame(RedosVerdict::everyMatchMessage($function, $cost), $issues[0]->message);
        $this->assertStringContainsString($function.'()', (string) $issues[0]->message);
        $this->assertStringStartsWith('Quadratic search after an empty match:', (string) $issues[0]->message);
        $this->assertSame(RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion), $issues[0]->hints);
        $this->assertSame(implode(' ', $issues[0]->hints), $issues[0]->hint);
        $this->assertGreaterThanOrEqual(50, self::matchesMade($function, $cost->build(100)), 'The attack stops '.$function.'() before the end of the run.');
    }

    /**
     * @return iterable<string, array{function: string}>
     */
    public static function provideEveryMatchFunctions(): iterable
    {
        foreach (['preg_match_all', 'preg_replace', 'preg_filter', 'preg_replace_callback', 'preg_replace_callback_array', 'preg_split'] as $function) {
            yield $function => ['function' => $function];
        }
    }

    /**
     * A call that stops at the first match, or a pattern read without a
     * call, keeps the verdict of one search: nothing.
     */
    #[Test]
    #[DataProvider('provideCallsStoppingAtTheFirstMatch')]
    public function test_every_match_search_cost_is_not_raised_where_the_call_stops_at_the_first_match(string $source, string $function): void
    {
        $this->assertSame(1, self::matchesMade($function, str_repeat('a', 100).'!'), 'Oracle: '.$function.'() goes on after the first match.');

        $issues = self::service('low')->lint([new PatternOccurrence(self::PATTERN, 'file.php', 1, $source)]);

        $this->assertSame([], self::issuesWithId($issues, self::SEARCH));
        $this->assertSame([], self::issuesWithId($issues, RedosVerdict::ISSUE_ID));
    }

    /**
     * @return iterable<string, array{source: string, function: string}>
     */
    public static function provideCallsStoppingAtTheFirstMatch(): iterable
    {
        yield 'preg_match' => ['source' => 'preg_match()', 'function' => 'preg_match'];
        yield 'preg_grep' => ['source' => 'preg_grep()', 'function' => 'preg_grep'];
        yield 'no call' => ['source' => 'php', 'function' => 'preg_match'];
    }

    /**
     * A literal several calls read is one occurrence, at its first call:
     * each other call that looks for every match gets the cost of its own
     * loop, named in its own issue, and a function named twice is raised
     * once.
     */
    #[Test]
    public function test_every_match_search_cost_is_raised_for_each_loop_the_literal_runs_in(): void
    {
        foreach (['preg_match_all', 'preg_split'] as $function) {
            $this->assertGreaterThanOrEqual(100, self::matchesMade($function, str_repeat('a', 100).'!'), 'Oracle: '.$function.'() stops before the end of the run.');
        }
        $this->assertSame(1, self::matchesMade('preg_match', str_repeat('a', 100).'!'), 'Oracle: preg_match() goes on after the first match.');
        self::assertRetriesGrow();

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence(self::PATTERN, 'file.php', 1, 'preg_match()', everyMatchElsewhere: ['preg_match_all', 'preg_split']));

        $this->assertSame([RedosVerdict::everyMatchMessage('preg_match_all', new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false)), RedosVerdict::everyMatchMessage('preg_split', new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false))], array_map(static fn (LintIssue $issue): string => $issue->message, $issues));
        foreach ($issues as $issue) {
            $this->assertSame('warning', $issue->severity->level());
            $this->assertSame([1, 'file.php'], [$issue->line, $issue->file], 'Raised where the literal is written.');
        }

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence(self::PATTERN, 'file.php', 1, 'preg_split()', everyMatch: 'preg_split', everyMatchElsewhere: ['preg_split']));
        $this->assertSame([RedosVerdict::everyMatchMessage('preg_split', new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false))], array_map(static fn (LintIssue $issue): string => $issue->message, $issues));
    }

    #[Test]
    public function test_every_match_search_cost_is_hidden_by_the_default_threshold(): void
    {
        $occurrence = self::looping();
        $this->assertCount(1, self::searchIssues(self::service('medium'), $occurrence), 'control: raised at medium');

        $this->assertSame([], self::searchIssues(new AnalysisService(RegexParser::create(), redosEnabled: true), $occurrence));
        $this->assertSame([], self::searchIssues(self::service('high'), $occurrence));
    }

    #[Test]
    public function test_every_match_search_cost_needs_the_redos_check(): void
    {
        $this->assertCount(1, self::searchIssues(self::service('low'), self::looping()), 'control: raised with the check on');

        $this->assertSame([], self::searchIssues(new AnalysisService(RegexParser::create(), redosThreshold: 'low', redosEnabled: false), self::looping()));
    }

    #[Test]
    public function test_every_match_search_cost_is_turned_off_with_the_search_cost(): void
    {
        $this->assertCount(1, self::searchIssues(self::service('low'), self::looping()), 'control: raised with the rule on');

        $service = new AnalysisService(RegexParser::create(), redosThreshold: 'low', redosEnabled: true, lintRules: [self::SEARCH => false]);

        $this->assertSame([], self::searchIssues($service, self::looping()));
    }

    #[Test]
    public function test_every_match_search_cost_follows_the_redos_ignore_list(): void
    {
        $this->assertCount(1, self::searchIssues(self::service('low'), self::looping()), 'control: raised when not ignored');

        $service = new AnalysisService(RegexParser::create(), redosThreshold: 'low', redosIgnoredPatterns: [self::PATTERN], redosEnabled: true);

        $this->assertSame([], self::searchIssues($service, self::looping()));
    }

    /**
     * Confirmed mode keeps it a warning and says what the step replay of
     * the retry found.
     */
    #[Test]
    public function test_every_match_search_cost_stays_a_warning_in_confirmed_mode(): void
    {
        self::assertRetriesGrow();
        $service = new AnalysisService(RegexParser::create(), redosThreshold: 'low', redosMode: RedosMode::Confirmed, redosEnabled: true);

        $issues = self::searchIssues($service, self::looping());

        $this->assertCount(1, $issues);
        $this->assertSame('warning', $issues[0]->severity->level());
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $this->assertTrue($analysis->everyMatchSearchCost?->replayed);
        $this->assertContains(\sprintf('Replayed on PCRE2 %s without the JIT: the retry at a position further from the end of the run takes more steps.', $analysis->pcreVersion), $issues[0]->hints);
    }

    /**
     * The reports that keep the message and its snippet (GitHub,
     * Checkstyle, JUnit) show the attack of the retry.
     */
    #[Test]
    public function test_every_match_search_cost_diagnostic_carries_its_evidence(): void
    {
        $issues = self::searchIssues(self::service('medium'), self::looping());
        $this->assertCount(1, $issues);
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);

        $diagnostic = $issues[0]->diagnostic();

        $this->assertSame(DiagnosticType::Security, $diagnostic->type);
        $this->assertSame(self::SEARCH, $diagnostic->code);
        $this->assertSame(implode("\n", RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion)), $diagnostic->snippet);
    }

    /**
     * The words of the finding, frozen in the hints a report shows.
     */
    #[Test]
    public function test_every_match_search_cost_words(): void
    {
        $this->assertSame(
            "Quadratic search after an empty match: one attempt is linear (proven), but preg_split() finds an empty match at each position of the run and, as PHP does after every empty match, tries that position again for a non-empty one, which reads to the end of the run; PHP runs that retry in PCRE2's interpreter, whatever pcre.jit. Severity: MEDIUM.",
            RedosVerdict::everyMatchMessage('preg_split', new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false)),
        );

        $this->assertSame([
            'Attack: "a" x n.',
            'pcre.backtrack_limit does not stop it: the limit counts each call apart.',
            'preg_match() and preg_grep() stop at the first match and make no such retry.',
            'Make every match read at least one character, or bound the length of the run; ^ or \A before every alternative stops it, \G and the A modifier do not.',
        ], RedosVerdict::everyMatchEvidence(new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false), '10.49'));

        $this->assertContains('Not confirmed by the step replay on PCRE2 10.49.', RedosVerdict::everyMatchEvidence(new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false, false), '10.49'));
    }

    /**
     * The words of the finding when each short match pays the run, frozen
     * in the hints a report shows.
     */
    #[Test]
    public function test_every_match_search_cost_words_of_short_matches(): void
    {
        $cost = new RedosSearchCost(2, SearchCostCause::ShortMatch, '', 'a', '', false);

        $this->assertSame(
            "Quadratic search over short matches: one attempt is linear (proven), but preg_split() finds a short match at each position of the run, and each attempt reads to the end of the run before it settles on it; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: MEDIUM.",
            RedosVerdict::everyMatchMessage('preg_split', $cost),
        );

        $this->assertSame([
            'Attack: "a" x n.',
            'pcre.backtrack_limit does not stop it: the limit counts each call apart.',
            'preg_match() and preg_grep() stop at the first match and read the run once.',
            'Bound the length of the run; ^ or \A before every alternative stops it, \G and the A modifier do not.',
        ], RedosVerdict::everyMatchEvidence($cost, '10.49'));

        $this->assertContains('Replayed on PCRE2 10.49 without the JIT: the attempt at a position further from the end of the run takes more steps.', RedosVerdict::everyMatchEvidence(new RedosSearchCost(2, SearchCostCause::ShortMatch, '', 'a', '', false, true), '10.49'));
        $this->assertContains('Not confirmed by the step replay on PCRE2 10.49.', RedosVerdict::everyMatchEvidence(new RedosSearchCost(2, SearchCostCause::ShortMatch, '', 'a', '', false, false), '10.49'));
    }

    /**
     * The words of the finding when a call of the loop past the first
     * searches the run, frozen in the hints a report shows.
     */
    #[Test]
    public function test_every_match_search_cost_words_of_a_later_call(): void
    {
        $cost = new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, '!', ' ', '!', false);

        $this->assertSame(
            "Quadratic search past the first match: one attempt is linear (proven), and preg_match() stops at its first match, but preg_replace() starts its next calls where the last match ended, where \"^\" and \"\\A\" no longer hold, \"^\" under m holds after a newline alone and \"\\b\" at the edge of a word, and one of them searches the run with what is left of the pattern, each of its attempts reading to the end of the run; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: MEDIUM.",
            RedosVerdict::everyMatchMessage('preg_replace', $cost),
        );

        $this->assertSame([
            'Attack: "!" . " " x n . "!".',
            'pcre.backtrack_limit does not stop it: the limit counts each attempt apart.',
            'preg_match() and preg_grep() stop at the first match, before the run.',
            'Bound the length of the run; an alternative tied to the subject\'s start does not protect the others past it.',
        ], RedosVerdict::everyMatchEvidence($cost, '10.49'));

        $this->assertContains('Replayed on PCRE2 10.49 without the JIT: an attempt of that call started further from the end of the run takes more steps.', RedosVerdict::everyMatchEvidence(new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, '!', ' ', '!', false, true), '10.49'));
        $this->assertContains('Not confirmed by the step replay on PCRE2 10.49.', RedosVerdict::everyMatchEvidence(new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, '!', ' ', '!', false, false), '10.49'));
    }

    /**
     * "^\s*|\s+$" ends its first call on the empty match "^\s*" makes at
     * the subject's start; the next call starts past it, where "^" fails,
     * and "\s+$" reads the rest of the run from each of its positions: the
     * cost is raised at the calls that loop, in the words of a later call.
     */
    #[Test]
    public function test_every_match_search_cost_of_a_later_call_is_raised_at_the_calls_that_loop(): void
    {
        $pattern = '/^\s*|\s+$/';
        $subject = 'x'.str_repeat(' ', 1000).'x';
        $this->assertSame(1, preg_match_all(PcreInterpreter::pattern($pattern), $subject), 'Oracle: preg_match_all() finds more than the empty match at the subject\'s start.');
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 251) - PcreAttemptSteps::steps($attempt, $subject, 501), 'Oracle: the attempts of the second call do not read the run.');

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_replace()', everyMatch: 'preg_replace'));

        $this->assertCount(1, $issues);
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame(SearchCostCause::UnanchoredSearch, $cost->cause);
        $this->assertStringStartsWith('Quadratic search past the first match:', (string) $issues[0]->message);
        $this->assertSame(RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion), $issues[0]->hints);

        $this->assertSame([], self::searchIssues(self::service('low'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match()')));
    }

    /**
     * preg_match() given an offset past the subject's start searches from
     * there, where "^" fails: "\s+$" in "^\s*|\s+$" reads the rest of the
     * run from each attempt. The cost is raised at that call, in the words
     * of a call given an offset, and not at one from the subject's start.
     */
    #[Test]
    public function test_offset_search_cost_is_raised_at_preg_match_given_an_offset(): void
    {
        $pattern = '/^\s*|\s+$/';
        $subject = '!'.str_repeat(' ', 1000).'!';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject, $matches, 0, 1), 'Oracle: the search from offset 1 finds nothing.');
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 251) - PcreAttemptSteps::steps($attempt, $subject, 501), 'Oracle: an attempt past the start does not read the rest of the run.');
        // A call at offset 5 takes five characters before the run, and costs the same.
        $later = '!!!!'.$subject;
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $later, $matches, 0, 5), 'Oracle: the search from offset 5 finds nothing.');
        $this->assertSame(PcreAttemptSteps::steps($attempt, $subject, 251), PcreAttemptSteps::steps($attempt, $later, 255), 'Oracle: the attempts after offset 5 cost something else.');

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match()', everyMatch: PregFunctions::OFFSET_CALL));

        $this->assertCount(1, $issues);
        $this->assertSame('warning', $issues[0]->severity->level());
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame([SearchCostCause::UnanchoredSearch, '!', ' ', '!'], [$cost->cause, $cost->prefix, $cost->run, $cost->breaker]);
        $this->assertSame(RedosVerdict::everyMatchMessage(PregFunctions::OFFSET_CALL, $cost), $issues[0]->message);
        $this->assertSame(RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion, PregFunctions::OFFSET_CALL), $issues[0]->hints);
        // The reports show the same evidence, the offset named.
        $this->assertSame(implode("\n", $issues[0]->hints), $issues[0]->diagnostic()->snippet);
        $this->assertStringContainsString("Attack: \"!\" . \" \" x n . \"!\", from offset 1.\nA call at a later offset is as slow with as much text before the run.", (string) $issues[0]->diagnostic()->snippet);

        $this->assertSame([], self::searchIssues(self::service('medium'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match()')));
    }

    /**
     * preg_match_all() given an offset runs its loop from there: where the
     * loop from the start costs nothing, as "\G\B(?:a+\d)?" whose first
     * call fails, the loop from the offset is read, its retries included;
     * where the loop from the start costs as much, its finding stands for
     * the call, named preg_match_all().
     */
    #[Test]
    public function test_offset_loop_search_cost_is_raised_at_preg_match_all_given_an_offset(): void
    {
        $pattern = '/\G\B(?:a+\d)?/';
        $engine = PcreInterpreter::pattern($pattern);
        $subject = 'b'.str_repeat('a', 1000);
        $this->assertSame([0, 1000], [preg_match_all($engine, $subject), preg_match_all($engine, $subject, $matches, 0, 1)], 'Oracle: the loop from the start ends at once, the one from offset 1 matches empty at each position.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)\G\B(?:a+\d)?/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 251) - PcreAttemptSteps::steps($retry, $subject, 501), 'Oracle: the retry does not read the run.');

        $this->assertSame([], self::searchIssues(self::service('medium'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match_all()', everyMatch: 'preg_match_all')));

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match_all()', everyMatch: PregFunctions::OFFSET_LOOP));
        $this->assertCount(1, $issues);
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame([SearchCostCause::EmptyMatchRetry, 'a'], [$cost->cause, $cost->run]);
        $this->assertSame(RedosVerdict::everyMatchMessage(PregFunctions::OFFSET_LOOP, $cost), $issues[0]->message);
        $this->assertStringContainsString('preg_match_all() given an offset finds an empty match', $issues[0]->message);
        $this->assertSame(RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion, PregFunctions::OFFSET_LOOP), $issues[0]->hints);
        $this->assertStringEndsWith(', from offset 1.', $issues[0]->hints[0]);
        $this->assertSame('A call at a later offset is as slow with as much text before the run.', $issues[0]->hints[1]);

        // The loop from the start reads the run of "(?:a+\d)?" as well.
        self::assertRetriesGrow();
        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence(self::PATTERN, 'file.php', 1, 'preg_match_all()', everyMatch: PregFunctions::OFFSET_LOOP, everyMatchElsewhere: ['preg_match_all']));
        $this->assertSame([RedosVerdict::everyMatchMessage('preg_match_all', new RedosSearchCost(2, SearchCostCause::EmptyMatchRetry, '', 'a', '', false))], array_map(static fn (LintIssue $issue): string => $issue->message, $issues));
    }

    /**
     * The words of the finding at preg_match() given an offset, frozen in
     * the hints a report shows.
     */
    #[Test]
    public function test_offset_search_cost_words(): void
    {
        $cost = new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, '!', ' ', '!', false);

        $this->assertSame(
            "Quadratic search from an offset: one attempt is linear (proven), and the search from the subject's start stops at its first match, but preg_match() given an offset past the subject's start searches from there, where \"^\" and \"\\A\" no longer hold, \"^\" under m holds after a newline alone and \"\\b\" at the edge of a word, with what is left of the pattern, each of its attempts reading to the end of the run; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: MEDIUM.",
            RedosVerdict::everyMatchMessage(PregFunctions::OFFSET_CALL, $cost),
        );

        $this->assertSame([
            'Attack: "!" . " " x n . "!", from offset 1.',
            'A call at a later offset is as slow with as much text before the run.',
            'pcre.backtrack_limit does not stop it: the limit counts each attempt apart.',
            'The search from the subject\'s start stops at the first match, before the run.',
            'Bound the length of the run; an alternative tied to the subject\'s start does not protect the others past it.',
        ], RedosVerdict::everyMatchEvidence($cost, '10.49', PregFunctions::OFFSET_CALL));

        $this->assertSame(
            "Quadratic search from an offset: one attempt is linear (proven), and the search from the subject's start stops at its first match, but preg_match_all() given an offset past the subject's start searches from there, where \"^\" and \"\\A\" no longer hold, \"^\" under m holds after a newline alone and \"\\b\" at the edge of a word, with what is left of the pattern, each of its attempts reading to the end of the run; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: MEDIUM.",
            RedosVerdict::everyMatchMessage(PregFunctions::OFFSET_LOOP, $cost),
        );
        $this->assertSame('The first call from that offset reads the rest of the run at each of its attempts.', RedosVerdict::everyMatchEvidence($cost, '10.49', PregFunctions::OFFSET_LOOP)[3]);
        $short = new RedosSearchCost(2, SearchCostCause::ShortMatch, 'b', 'a', '', false);
        $this->assertStringContainsString('but preg_match_all() given an offset finds a short match at each position of the run', RedosVerdict::everyMatchMessage(PregFunctions::OFFSET_LOOP, $short));
        $this->assertSame('Attack: "b" . "a" x n, from offset 1.', RedosVerdict::everyMatchEvidence($short, '10.49', PregFunctions::OFFSET_LOOP)[0]);

        // Under u the offset is past the bytes of the first character.
        $unicode = new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, 'é', 'a', '!', true);
        $this->assertSame('Attack: '.$unicode->render().', from offset 2.', RedosVerdict::everyMatchEvidence($unicode, '10.49', PregFunctions::OFFSET_CALL)[0]);
        foreach (['€' => 3, '😀' => 4, 'a' => 1] as $character => $offset) {
            $this->assertSame($offset, \strlen($character), 'Oracle: the bytes of '.$character);
            $cost = new RedosSearchCost(2, SearchCostCause::UnanchoredSearch, $character, 'a', '!', true);
            $this->assertStringEndsWith(', from offset '.$offset.'.', RedosVerdict::everyMatchEvidence($cost, '10.49', PregFunctions::OFFSET_CALL)[0], $character);
        }
    }

    /**
     * Each short match of "a*b|a" on a run of "a" is found after "a*b"
     * read the rest of the run: the cost is raised at the calls that loop,
     * in the words of short matches, and not at preg_match().
     */
    #[Test]
    public function test_every_match_search_cost_of_short_matches_is_raised_at_the_calls_that_loop(): void
    {
        $pattern = '/a*b|a/';
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1000, preg_match_all(PcreInterpreter::pattern($pattern), $subject), 'Oracle: preg_match_all() reads the run in one match.');
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt does not read the run.');

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match_all()', everyMatch: 'preg_match_all'));

        $this->assertCount(1, $issues);
        $this->assertSame('warning', $issues[0]->severity->level());
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame(SearchCostCause::ShortMatch, $cost->cause);
        $this->assertSame(RedosVerdict::everyMatchMessage('preg_match_all', $cost), $issues[0]->message);
        $this->assertStringStartsWith('Quadratic search over short matches:', (string) $issues[0]->message);
        $this->assertSame(RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion), $issues[0]->hints);

        $this->assertSame([], self::searchIssues(self::service('low'), new PatternOccurrence($pattern, 'file.php', 1, 'preg_match()')));
    }

    /**
     * A call that runs the loop itself, through preg_match() from the end
     * of each match, as nette/utils' lazy Strings::matchAll() does, gets
     * the cost of that loop, in its own words: each attempt reads the rest
     * of the run before it settles on the empty match of "(?:a+\d)?".
     */
    #[Test]
    public function test_match_loop_search_cost_is_raised_at_a_call_that_runs_the_loop_itself(): void
    {
        $subject = str_repeat('a', 1000).'!';
        $this->assertSame(1001, self::matchLoop(self::PATTERN, $subject), 'Oracle: the loop stops before the end of the run.');
        $attempt = PcreAttemptSteps::pinned(self::PATTERN);
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 250) - PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt does not read the run.');

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence(self::PATTERN, 'file.php', 1, 'Strings::matchAll()', everyMatch: PregFunctions::MATCH_LOOP));

        $this->assertCount(1, $issues);
        $this->assertSame('warning', $issues[0]->severity->level());
        $analysis = $issues[0]->analysis;
        $this->assertInstanceOf(RedosAnalysis::class, $analysis);
        $cost = $analysis->everyMatchSearchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $cost);
        $this->assertSame(SearchCostCause::ShortMatch, $cost->cause);
        $this->assertSame(RedosVerdict::everyMatchMessage(PregFunctions::MATCH_LOOP, $cost), $issues[0]->message);
        $this->assertSame("Quadratic search over short matches: one attempt is linear (proven), but the loop that calls preg_match() again where each match ends finds a short or an empty match at each position of the run, and each attempt reads to the end of the run before it settles on it; that is quadratic in PCRE2's interpreter (pcre.jit=0, a build without JIT, or (*NO_JIT)), and the JIT may avoid it for some patterns. Severity: MEDIUM.", $issues[0]->message);
        $this->assertSame(RedosVerdict::everyMatchEvidence($cost, $analysis->pcreVersion), $issues[0]->hints);
        $this->assertSame(implode("\n", $issues[0]->hints), $issues[0]->diagnostic()->snippet);
        $this->assertGreaterThanOrEqual(1000, self::matchLoop(self::PATTERN, $cost->build(1000)), 'The attack stops the loop before the end of the run.');

        // Below the threshold, as the other costs of a search.
        $this->assertSame([], self::searchIssues(self::service('high'), new PatternOccurrence(self::PATTERN, 'file.php', 1, 'Strings::matchAll()', everyMatch: PregFunctions::MATCH_LOOP)));
    }

    /**
     * The loop makes no retry after an empty match: "(?:a+\d)??", whose
     * empty match comes before the run, costs it nothing, where
     * preg_match_all() pays PHP's retry after each one. A literal both
     * calls read gets the finding of the function alone.
     */
    #[Test]
    public function test_match_loop_search_cost_is_not_the_cost_of_the_retry_after_an_empty_match(): void
    {
        $pattern = '/(?:a+\d)??/';
        $subject = str_repeat('a', 1000).'!';
        $attempt = PcreAttemptSteps::pinned($pattern);
        $this->assertSame(PcreAttemptSteps::steps($attempt, $subject, 250), PcreAttemptSteps::steps($attempt, $subject, 500), 'Oracle: the attempt reads the run.');
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:a+\d)??/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry does not read the run.');

        $service = self::service('medium');
        $this->assertSame([], self::searchIssues($service, new PatternOccurrence($pattern, 'file.php', 1, 'Strings::matchAll()', everyMatch: PregFunctions::MATCH_LOOP)));

        $issues = self::searchIssues($service, new PatternOccurrence($pattern, 'file.php', 1, 'preg_match_all()', everyMatch: 'preg_match_all', everyMatchElsewhere: [PregFunctions::MATCH_LOOP]));
        $this->assertCount(1, $issues);
        $this->assertStringContainsString('but preg_match_all() finds an empty match', (string) $issues[0]->message);
    }

    /**
     * A literal both loops read, on a pattern that costs each: one finding
     * for the function, in the words of its retry, and one for the loop,
     * in its own, each with the analysis of its loop.
     */
    #[Test]
    public function test_match_loop_search_cost_is_raised_beside_the_cost_of_the_functions_that_look_for_every_match(): void
    {
        $this->assertSame(1002, self::matchesMade('preg_match_all', str_repeat('a', 1000).'!'), 'Oracle: preg_match_all() stops before the end of the run.');
        $this->assertSame(1001, self::matchLoop(self::PATTERN, str_repeat('a', 1000).'!'), 'Oracle: the loop stops before the end of the run.');
        self::assertRetriesGrow();

        $issues = self::searchIssues(self::service('medium'), new PatternOccurrence(self::PATTERN, 'file.php', 1, 'preg_match_all()', everyMatch: 'preg_match_all', everyMatchElsewhere: [PregFunctions::MATCH_LOOP]));

        $this->assertCount(2, $issues);
        $this->assertSame([SearchCostCause::EmptyMatchRetry, SearchCostCause::ShortMatch], [$issues[0]->analysis?->everyMatchSearchCost?->cause, $issues[1]->analysis?->everyMatchSearchCost?->cause]);
        $this->assertStringContainsString('but preg_match_all() finds an empty match', (string) $issues[0]->message);
        $this->assertStringContainsString('but the loop that calls preg_match() again', (string) $issues[1]->message);
    }

    /**
     * How many matches the loop of nette/utils' Strings::matchAll() makes
     * under lazy, as its generator runs it (nette/utils 4.1,
     * src/Utils/Strings.php), in PCRE2's interpreter.
     */
    private static function matchLoop(string $pattern, string $subject): int
    {
        $pattern = PcreInterpreter::pattern($pattern);
        $offset = 0;
        $counter = 0;
        $m = [];
        while ($offset <= \strlen($subject) - ($counter ? 1 : 0) && preg_match($pattern, $subject, $m, \PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $m[0][1] + max(1, \strlen($m[0][0]));
            $counter++;
        }

        return $counter;
    }

    private static function service(string $redosThreshold): AnalysisService
    {
        return new AnalysisService(RegexParser::create(), redosThreshold: $redosThreshold, redosEnabled: true);
    }

    private static function looping(): PatternOccurrence
    {
        return new PatternOccurrence(self::PATTERN, 'file.php', 1, 'preg_match_all()', everyMatch: 'preg_match_all');
    }

    /**
     * The retry PHP makes after the empty match at a quarter, then half-way
     * through 1 000 "a", reads what is left of the run: 752 then 502 steps
     * with auto-possession off.
     */
    private static function assertRetriesGrow(): void
    {
        $subject = str_repeat('a', 1000).'!';
        $retry = PcreAttemptSteps::pinned('/(*NOTEMPTY_ATSTART)(?:a+\d)?/');
        self::assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($retry, $subject, 250) - PcreAttemptSteps::steps($retry, $subject, 500), 'Oracle: the retry does not read the run.');
    }

    /**
     * How many matches the function makes with the pattern on the subject,
     * in PCRE2's interpreter.
     */
    private static function matchesMade(string $function, string $subject): int
    {
        $pattern = PcreInterpreter::pattern(self::PATTERN);
        $count = 0;
        $replace = static fn (array $matches): string => '';
        $made = match ($function) {
            'preg_match' => preg_match($pattern, $subject),
            'preg_grep' => preg_grep($pattern, [$subject]),
            'preg_match_all' => preg_match_all($pattern, $subject),
            'preg_replace' => null === preg_replace($pattern, '', $subject, -1, $count) ? false : $count,
            'preg_filter' => null === preg_filter($pattern, '', $subject, -1, $count) ? false : $count,
            'preg_replace_callback' => null === preg_replace_callback($pattern, $replace, $subject, -1, $count) ? false : $count,
            'preg_replace_callback_array' => null === preg_replace_callback_array([$pattern => $replace], $subject, -1, $count) ? false : $count,
            'preg_split' => preg_split($pattern, $subject),
            default => false,
        };
        // The pieces of preg_split() are one more than its matches.
        if (\is_array($made)) {
            $made = \count($made) - ('preg_split' === $function ? 1 : 0);
        }
        self::assertIsInt($made, 'Oracle: '.$function.' failed.');

        return $made;
    }

    /**
     * @return list<LintIssue>
     */
    private static function searchIssues(AnalysisService $service, PatternOccurrence $occurrence): array
    {
        return self::issuesWithId($service->lint([$occurrence]), self::SEARCH);
    }

    /**
     * @param array<LintIssue> $issues
     *
     * @return list<LintIssue>
     */
    private static function issuesWithId(array $issues, string $id): array
    {
        return array_values(array_filter($issues, static fn (LintIssue $issue): bool => $id === $issue->issueId));
    }
}
