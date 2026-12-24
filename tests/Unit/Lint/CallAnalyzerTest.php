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

use PHPRegex\Linter\CallAnalyzer;
use PHPRegex\Linter\Extraction\PhpStringLiteral;
use PHPRegex\Linter\Extraction\QuotedTextFact;
use PHPRegex\Linter\Extraction\ReplacementFact;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\CpuClock;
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
        yield 'a byte above ASCII' => ['delimiter' => "\xE9", 'named' => '"\xE9"', 'written' => '"\xE9"'];
    }

    #[Test]
    #[DataProvider('provideDelimiters')]
    public function test_the_delimiter_is_named_and_written_as_php_reads_it(string $delimiter, string $named, string $written): void
    {
        $this->assertFalse(@preg_match($delimiter.preg_quote('a'.$delimiter.'b').$delimiter, ''), 'Oracle: the text ends the pattern early.');
        $this->assertStringContainsString('\\'.$delimiter, preg_quote('a'.$delimiter.'b', $delimiter));
        $this->assertSame($delimiter, PhpStringLiteral::decode($written));

        $issues = $this->issuesOf(new QuotedTextFact($delimiter));

        $this->assertCount(1, $issues);
        $this->assertSame('preg_quote() does not escape '.$named.', the delimiter of the pattern: a text that holds '.$named.' ends the pattern early.', $issues[0]->message);
        $this->assertSame('Pass the delimiter as its second argument: preg_quote($text, '.$written.').', $issues[0]->hint);
    }

    #[Test]
    public function test_a_replacement_is_judged_with_the_patterns_it_may_go_with(): void
    {
        $this->assertSame('[]', self::replaced('/(a)/', '[$2]', 'a'));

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
        $issues = $this->issuesOf(new ReplacementFact([[['/(a)/'], ['$1', '$2', '[$2]']], [['/(b)(c)/'], ['$2', '$3']]]));

        $this->assertSame([
            'Replacement reference $2 names group 2, but /(a)/ has 1 capturing group: preg_replace() substitutes an empty string.',
            'Replacement reference $3 names group 3, but /(b)(c)/ has 2 capturing groups: preg_replace() substitutes an empty string.',
        ], array_map(static fn (LintIssue $issue): string => $issue->message, $issues));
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
