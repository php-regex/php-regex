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
use PHPRegex\Linter\CallAnalyzer;
use PHPRegex\Linter\Extraction\PhpStringLiteral;
use PHPRegex\Linter\Extraction\QuotedTextFact;
use PHPRegex\Linter\Extraction\ReplacementFact;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\Rule\RuleCatalog;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the lint says of a fact of a call, in words that can be read and
 * copied whatever the bytes of the pattern.
 */
final class CallAnalyzerTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * @return iterable<string, array{delimiter: string, named: string, written: string}>
     */
    public static function provideDelimiters(): iterable
    {
        yield 'a slash' => ['delimiter' => '/', 'named' => '"/"', 'written' => "'/'"];
        yield 'a tilde' => ['delimiter' => '~', 'named' => '"~"', 'written' => "'~'"];
        yield 'a double quote' => ['delimiter' => '"', 'named' => '\'"\'', 'written' => '\'"\''];
        yield 'a single quote' => ['delimiter' => "'", 'named' => '"\'"', 'written' => '"\'"'];
        yield 'a control character' => ['delimiter' => "\x01", 'named' => '"\x01"', 'written' => '"\x01"'];
        yield 'the delete character' => ['delimiter' => "\x7F", 'named' => '"\x7F"', 'written' => '"\x7F"'];
        // PHP asks the C library whether the byte is a letter: it is one in
        // the locale macOS starts with, and none on Linux.
        yield 'a byte above ASCII' => ['delimiter' => "\xE9", 'named' => '"\xE9"', 'written' => '"\xE9"'];
    }

    #[Test]
    #[DataProvider('provideDelimiters')]
    public function test_the_delimiter_is_named_and_written_as_php_reads_it(string $delimiter, string $named, string $written): void
    {
        $this->requiresCompile($delimiter.'a'.$delimiter, 'a pattern between two bytes '.bin2hex($delimiter));
        $this->assertFalse(@preg_match($delimiter.preg_quote('a'.$delimiter.'b').$delimiter, ''), 'Oracle: the text ends the pattern early.');
        $this->assertSame(1, preg_match($delimiter.preg_quote('a'.$delimiter.'b', $delimiter).$delimiter, 'a'.$delimiter.'b'), 'Oracle: the hint is right.');
        $this->assertSame($delimiter, PhpStringLiteral::decode($written));

        $issues = $this->issuesOf(new QuotedTextFact($delimiter));

        $this->assertCount(1, $issues);
        $this->assertSame('preg_quote() does not escape '.$named.', the delimiter of the pattern: a text that holds '.$named.' ends the pattern early.', $issues[0]->message);
        $this->assertSame('Pass the delimiter as its second argument: preg_quote($text, '.$written.').', $issues[0]->hint);
    }

    #[Test]
    public function test_a_replacement_is_judged_with_the_patterns_it_may_go_with(): void
    {
        $this->assertSame(['[]', '[c]'], [self::replaced('/(a)/', '[$2]', 'a'), self::replaced('/(b)(c)/', '[$2]', 'bc')]);
        $this->assertSame('[]', self::replaced('/b/', '[$2]', 'b'));
        $this->assertFalse(EngineProbe::compiles('/(b/'), 'Oracle: PCRE2 refuses the pattern.');

        $this->assertCount(1, $this->issuesOf(new ReplacementFact([[['/(a)/', '/b/'], ['$2']]])));
        $this->assertSame([], $this->issuesOf(new ReplacementFact([[['/(a)/', '/(b)(c)/'], ['$2']]])));
        // A pattern the engine refuses may have any group.
        $this->assertSame([], $this->issuesOf(new ReplacementFact([[['/(a)/', '/(b/'], ['$2']]])));
    }

    /**
     * Each pair of the call is judged on its own, and a mistake two texts
     * make in the same words is told once.
     */
    #[Test]
    public function test_each_text_is_judged_with_its_own_patterns(): void
    {
        $this->assertSame(['', '[]'], array_map(static fn (string $text): ?string => self::replaced('/(a)/', $text, 'a'), ['$2', '[$2]']));
        $this->assertSame(['c', ''], array_map(static fn (string $text): ?string => self::replaced('/(b)(c)/', $text, 'bc'), ['$2', '$3']));

        $issues = $this->issuesOf(new ReplacementFact([[['/(a)/'], ['$2', '[$2]']], [['/(b)(c)/'], ['$2']], [['/(b)(c)/'], ['$3']]]));

        $this->assertSame([
            'Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.',
            'Replacement reference $3 names group 3, but /(b)(c)/ has 2 capturing groups: preg_replace() substitutes an empty string.',
        ], array_map(static fn (LintIssue $issue): string => $issue->message, $issues));
    }

    /**
     * One of the texts is right with the pattern: the code may choose that
     * one where it reads the pattern, and nothing is said of the others.
     */
    #[Test]
    public function test_texts_one_of_which_is_right_are_left_alone(): void
    {
        $this->assertSame(['a-', 'a'], array_map(static fn (string $text): ?string => self::replaced('/(a)/', $text, 'a'), ['$1-$2', '$1']));

        $this->assertSame([], $this->issuesOf(new ReplacementFact([[['/(a)/'], ['$1-$2', '$1']]])));
        $this->assertSame([], $this->issuesOf(new ReplacementFact([[['/(a)/'], ['$0', '$2']]])));
        $this->assertCount(1, $this->issuesOf(new ReplacementFact([[['/(a)/'], ['$1-$2', '$2']]])));
    }

    /**
     * The patterns of a file come with the facts of its calls: one that
     * holds no fact is judged by the rules on patterns.
     */
    #[Test]
    public function test_a_pattern_with_no_fact_of_its_call_is_left_out(): void
    {
        $this->assertSame('', self::replaced('/(a)/', '$2', 'a'));

        $pattern = new PatternOccurrence('/(a)/', 'a.php', 3, 'preg_replace()');
        $call = PatternOccurrence::aroundPattern(new ReplacementFact([[['/(a)/'], ['$2']]]), 'a.php', 4, 5, 40, 'preg_replace()', "'$2'");
        $this->assertSame([4], array_map(static fn (LintIssue $issue): int => $issue->line, (new CallAnalyzer(RegexParser::create()))->analyze([$pattern, $call])));
    }

    #[Test]
    public function test_a_run_with_the_lint_off_says_nothing_of_a_call(): void
    {
        $this->assertSame('', self::replaced('/(a)/', '$2', 'a'));

        $call = PatternOccurrence::aroundPattern(new ReplacementFact([[['/(a)/'], ['$2']]]), 'a.php', 3, 5, 40, 'preg_replace()', "'$2'");
        $this->assertCount(1, (new AnalysisService(RegexParser::create()))->lintCalls([$call]));
        $this->assertSame([], (new AnalysisService(RegexParser::create(), lintEnabled: false))->lintCalls([$call]));
    }

    /**
     * One replacement for each of the patterns of an array is read once,
     * whatever the number of patterns and of references.
     */
    #[Test]
    public function test_a_replacement_of_many_patterns_is_read_in_linear_time(): void
    {
        $this->assertSame('', self::replaced('/a1/', '$9$9', 'a1'));

        $this->assertLinearTime(function (int $size): void {
            $text = str_repeat('$9', $size);
            $pairs = [[['/a0/'], [$text]]];
            for ($i = 1; $i < $size; $i++) {
                $pairs[] = [['/a'.$i.'/'], [$text]];
            }

            $this->assertCount($size, $this->issuesOf(new ReplacementFact($pairs)));
        }, 250, 'A pattern beside a reference to a missing group');
    }

    /**
     * A pattern a constant holds is read once for all the calls that give
     * it a replacement.
     */
    #[Test]
    public function test_a_pattern_of_many_calls_is_read_in_linear_time(): void
    {
        $this->assertSame('a', self::replaced('/(?:a|b)/', '$0', 'a'));

        $this->assertLinearTime(function (int $size): void {
            $call = PatternOccurrence::aroundPattern(new ReplacementFact([[['/'.str_repeat('(?:a|b)', $size).'/'], ['$0']]]), 'a.php', 3, 5, 40, 'preg_replace()', '$x');

            $this->assertSame([], (new CallAnalyzer(RegexParser::create()))->analyze(array_fill(0, $size, $call)));
        }, 512, 'A call that reads one pattern');
    }

    /**
     * Each call is told of its own pattern, and under its own name, where
     * several give one replacement to patterns of the same groups.
     */
    #[Test]
    public function test_calls_that_share_a_replacement_are_told_of_their_own_pattern(): void
    {
        $this->assertSame(['', ''], [self::replaced('/(a)/', '$2', 'a'), self::replaced('/(b)/', '$2', 'b')]);

        $calls = [];
        foreach ([['/(a)/', 'preg_replace()'], ['/(b)/', 'preg_replace()'], ['/(b)/', 'preg_filter()'], ['/(b)(c)/', 'preg_filter()'], ['/(a)/', 'preg_replace()']] as $line => [$pattern, $source]) {
            $calls[] = PatternOccurrence::aroundPattern(new ReplacementFact([[[$pattern], ['$2']]]), 'a.php', $line, 5, 40, $source, "'$2'");
        }

        $this->assertSame([
            [0, 'Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.'],
            [1, 'Replacement reference $2 names group 2, but /(b)/ has 1 capturing group: preg_replace() substitutes an empty string.'],
            [2, 'Replacement reference $2 names group 2, but /(b)/ has 1 capturing group: preg_filter() substitutes an empty string.'],
            [4, 'Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.'],
        ], array_map(static fn (LintIssue $issue): array => [$issue->line, $issue->message], (new CallAnalyzer(RegexParser::create()))->analyze($calls)));
    }

    /**
     * The names a replacement writes are read once for all the calls that
     * give it, and looked for in the groups of each pattern.
     */
    #[Test]
    public function test_the_names_of_a_replacement_are_read_in_linear_time(): void
    {
        $this->assertSame('$n1 $n2', self::replaced('/a/', '$n1 $n2', 'a'));

        $texts = static fn (int $size): string => implode(' ', array_map(static fn (int $i): string => '$n'.$i, range(1, $size)));
        $this->assertLinearTime(function (int $size) use ($texts): void {
            $call = PatternOccurrence::aroundPattern(new ReplacementFact([[['/a/'], [$texts($size)]]]), 'a.php', 3, 5, 40, 'preg_replace()', '$x');

            $this->assertSame([], (new CallAnalyzer(RegexParser::create()))->analyze(array_fill(0, $size, $call)));
        }, 512, 'A call that gives the text to one pattern');

        $this->assertLinearTime(function (int $size) use ($texts): void {
            $text = $texts($size);
            $pairs = [[['/(?<n0>a)/'], [$text]]];
            for ($i = 1; $i < $size; $i++) {
                $pairs[] = [['/a'.$i.'/'], [$text]];
            }

            $this->assertSame([], $this->issuesOf(new ReplacementFact($pairs)));
        }, 512, 'A pattern of the call beside a name');
    }

    /**
     * Nothing said of a text and a pattern is kept past the call: 256 calls
     * that read their text in one list of 256 make 65,536 pairs, for a
     * source of 17 KB. A rule turned off reads none.
     */
    #[Test]
    public function test_calls_that_share_a_list_of_texts_keep_nothing_of_it(): void
    {
        $this->assertSame('a', self::replaced('/(a)/', '$1', 'a'));

        $texts = array_map(static fn (int $i): string => '<b'.$i.'>$2</b>', range(1, 255));
        $calls = [];
        for ($i = 0; $i < 256; $i++) {
            $calls[] = PatternOccurrence::aroundPattern(new ReplacementFact([[['/(w'.$i.')/'], [...$texts, '$1']]]), 'a.php', 3, 5, 40, 'preg_replace()', '$x');
        }

        // The classes a first call loads are not what it keeps.
        (new CallAnalyzer(RegexParser::create()))->analyze([$calls[0]]);

        foreach ([[4 * 1024 * 1024, []], [64 * 1024, [RuleCatalog::REPLACEMENT_UNDEFINED_GROUP => false]]] as [$budget, $rules]) {
            $analyzer = new CallAnalyzer(RegexParser::create(), $rules);
            gc_collect_cycles();
            $before = memory_get_usage();
            $this->assertSame([], $analyzer->analyze($calls));
            gc_collect_cycles();
            $grown = memory_get_usage() - $before;

            $this->assertLessThan($budget, $grown, 'The analyzer kept '.$grown.' bytes.');
        }
    }

    /**
     * What a text writes is kept for the calls that share it, and not for
     * a whole tree of texts written once: it weighs more than the text.
     *
     * @param \Closure(int): string $text
     */
    #[Test]
    #[DataProvider('provideTextsOfALargeTree')]
    public function test_the_texts_of_a_large_tree_are_not_all_kept_read(int $calls, \Closure $text): void
    {
        $this->assertStringStartsWith('a $n1 ${n1} ', (string) self::replaced('/(a)(b)/', $text(0), 'ab'));

        $analyzer = new CallAnalyzer(RegexParser::create());
        $lint = static fn (int $i): array => $analyzer->analyze([PatternOccurrence::aroundPattern(new ReplacementFact([[['/(a)(b)/'], [$text($i)]]]), 'a.php', 3, 5, 40, 'preg_replace()', '$x')]);
        $lint(0);
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 1; $i < $calls; $i++) {
            $lint($i);
        }
        gc_collect_cycles();
        $grown = memory_get_usage() - $before;

        $this->assertLessThan(16 * 1024 * 1024, $grown, 'The analyzer kept '.$grown.' bytes.');
    }

    /**
     * @return iterable<string, array{calls: int, text: \Closure(int): string}>
     */
    public static function provideTextsOfALargeTree(): iterable
    {
        yield 'names no other text writes' => ['calls' => 4000, 'text' => static fn (int $i): string => '$1 $n1 ${n1} '.implode(' ', array_map(static fn (int $name): string => '$n'.$name, range(100 * $i, 100 * $i + 99)))];
        yield 'every way to write a number' => ['calls' => 1500, 'text' => static fn (int $i): string => '$1 $n1 ${n1} '.$i.' '.implode(' ', array_map(static fn (int $group): string => '$'.$group.' \\'.$group.' ${'.$group.'}', range(0, 99)))];
    }

    /**
     * Long lists that calls give in turn are read for the first call of
     * each only, however many patterns they hold together.
     */
    #[Test]
    public function test_long_lists_of_patterns_given_in_turn_are_read_once_each(): void
    {
        $this->assertSame('', self::replaced('/(a0)(b+)x/', '$3', 'a0bx'));

        $lists = array_map(static fn (string $letter): array => array_map(static fn (int $i): string => '/('.$letter.$i.')(b+)x/', range(0, 1099)), ['a', 'c']);
        $analyzer = new CallAnalyzer(RegexParser::create());
        $lint = static function (string $text) use ($analyzer, $lists): array {
            $issues = [];
            foreach ($lists as $patterns) {
                array_push($issues, ...$analyzer->analyze([PatternOccurrence::aroundPattern(new ReplacementFact([[$patterns, [$text]]]), 'a.php', 3, 5, 40, 'preg_replace()', '$x')]));
            }

            return $issues;
        };

        $this->assertCount(2, CpuClock::timed(static fn (): array => $lint('$3'), $first));
        $this->assertCount(0, CpuClock::timed(static fn (): array => [...$lint('$0'), ...$lint('$1'), ...$lint('$2'), ...$lint('$1$2')], $others));
        $this->assertLessThan($first, $others);
    }

    /**
     * One list of texts that each of a thousand patterns may be given is
     * not copied for each of them.
     */
    #[Test]
    public function test_a_list_of_texts_many_patterns_share_is_not_copied_for_each(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a call', 'has no memory_reset_peak_usage()');
        $this->assertSame([' 0', 'b 0'], [self::replaced('/(z)/', '$2 0', 'z'), self::replaced('/(a)(b)1/', '$2 0', 'ab1')]);

        $texts = array_map(static fn (int $i): string => '$2 '.$i, range(0, 1099));
        $pairs = [[['/(z)/'], $texts]];
        for ($i = 1; $i < 1000; $i++) {
            $pairs[] = [['/(a)(b)'.$i.'/'], $texts];
        }
        $call = PatternOccurrence::aroundPattern(new ReplacementFact($pairs), 'a.php', 3, 5, 40, 'preg_replace()', '$x');
        $analyzer = new CallAnalyzer(RegexParser::create());
        $issues = $analyzer->analyze([$call]);
        $this->assertNotSame([], $issues);

        gc_collect_cycles();
        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $this->assertCount(\count($issues), $analyzer->analyze([$call]));
        $grown = memory_get_peak_usage() - $before;

        $this->assertLessThan(4 * 1024 * 1024, $grown, 'The analysis grew the memory by '.$grown.' bytes.');
    }

    /**
     * A table of 1,100 patterns and their replacements, read in a loop:
     * which goes with which is not told apart, and each pattern is read
     * once all the same.
     */
    #[Test]
    public function test_a_table_read_in_a_loop_reads_each_pattern_once(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a table', 'has no memory_reset_peak_usage()');

        $patterns = [];
        $texts = [];
        for ($i = 0; $i < 1100; $i++) {
            $patterns[] = '/(a'.$i.')(b+)x'.$i.'y/';
            $texts[] = '$1-$2-'.$i.' $'.(3 + $i % 90);
        }
        $this->assertSame('a0-b-0 ', self::replaced($patterns[0], $texts[0], 'a0bx0y'));

        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $issues = CpuClock::timed(fn (): array => $this->issuesOf(new ReplacementFact([[$patterns, $texts]])), $seconds);
        $grown = memory_get_peak_usage() - $before;

        $this->assertCount(90, $issues);
        $this->assertStringContainsString('$3 names group 3, but /(a0)(b+)x0y/ has 2 capturing groups', $issues[0]->message);
        $this->assertLessThan(32 * 1024 * 1024, $grown, 'The analysis grew the memory by '.$grown.' bytes.');
        $this->assertLessThan(5.0, $seconds);
    }

    /**
     * What PHP makes of a replacement; the mistake is meant.
     */
    private static function replaced(string $pattern, string $replacement, string $subject): ?string
    {
        return preg_replace($pattern, $replacement, $subject);
    }

    /**
     * @return list<LintIssue>
     */
    private function issuesOf(QuotedTextFact|ReplacementFact $fact): array
    {
        return (new CallAnalyzer(RegexParser::create()))->analyze([PatternOccurrence::aroundPattern($fact, 'a.php', 3, 5, 40, 'preg_replace()', '$x')]);
    }
}
