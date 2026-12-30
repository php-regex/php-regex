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
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rewrite a lint run suggests drops every flag the run calls useless:
 * the verdict of the useless-flag rules goes into the optimization, which
 * never keeps a flag the warning above it says to remove.
 */
final class UselessFlagSuggestionTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'A', 'ab', '_', '-', '1', ' ', "\n", "<svg>\n", '<SVG ', 'http://x', 'HTTPS://x', 'FTP:', '//', "<pre>a</pre>\n", "  <PRE>\nx</PRE>", 'x9Z', '%41'];

    /**
     * @param list<string> $useless the flags the run calls useless
     */
    #[Test]
    #[DataProvider('provideUselessFlags')]
    public function test_the_suggestion_drops_the_flags_the_run_calls_useless(string $pattern, array $useless, string $optimized): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the rewrite finds what the pattern
        // finds, the same groups at the same offsets.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($subject, true)));
        }

        $analysis = new AnalysisService(RegexParser::create());
        $occurrences = [new PatternOccurrence($pattern, 'file.php', 1, 'preg_match()')];

        [$issues, $analyzed] = $analysis->lintForSuggestions($occurrences);
        $suggestions = $analysis->suggestOptimizations($occurrences, 1, analyzed: $analyzed);

        $flagIssues = array_values(array_filter(array_map(static fn (LintIssue $issue): ?string => $issue->issueId, $issues), static fn (?string $id): bool => str_starts_with((string) $id, 'regex.lint.flag.useless.')));
        $this->assertEqualsCanonicalizing(array_map(static fn (string $flag): string => 'regex.lint.flag.useless.'.$flag, $useless), $flagIssues);
        $this->assertCount(1, $suggestions);
        $this->assertSame($optimized, $suggestions[0]['optimization']->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, useless: list<string>, optimized: string}>
     */
    public static function provideUselessFlags(): iterable
    {
        yield 'an i beside an s' => ['pattern' => '#[^a-zA-Z0-9\-\_]#is', 'useless' => ['i', 's'], 'optimized' => '#[^a-zA-Z0-9\-_]#'];
        yield 'a D' => ['pattern' => '/^<svg[\s>]/iD', 'useless' => ['D'], 'optimized' => '/^<svg[\s>]/i'];
        yield 'a D beside an s' => ['pattern' => '%[^:/@?&=#]+%usD', 'useless' => ['s', 'D'], 'optimized' => '%[^:/@?&=#]+%u'];
        yield 'an x' => ['pattern' => '~^((https?|ftp|file):)?//~xi', 'useless' => ['x'], 'optimized' => '~^((https?|ftp|file):)?//~i'];
        yield 'an x beside a dot that reads s' => ['pattern' => '{(\s*<pre>.+?</pre>)}sx', 'useless' => ['x'], 'optimized' => '{(\s*<pre>.+?</pre>)}s'];
        yield 'an x beside another rewrite' => ['pattern' => '/x[0-9]{1}Z/xi', 'useless' => ['x'], 'optimized' => '/x\dZ/i'];
        yield 'an i beside another rewrite and a word boundary' => ['pattern' => '/[0-9]-\b/i', 'useless' => ['i'], 'optimized' => '/\d-\b/'];
    }

    /**
     * A rule the configuration turns off gives no verdict: the flag stays.
     */
    #[Test]
    public function test_a_rule_turned_off_keeps_its_flag(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: "i" changes nothing here.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(self::matched('#[^a-zA-Z\_]#is', $subject), self::matched('#[^a-zA-Z\_]#', $subject));
            $this->assertSame(self::matched('#[^a-zA-Z\_]#is', $subject), self::matched('#[^a-zA-Z_]#i', $subject));
        }

        $analysis = new AnalysisService(RegexParser::create(), lintRules: ['regex.lint.flag.useless.i' => false]);
        $occurrences = [new PatternOccurrence('#[^a-zA-Z\_]#is', 'file.php', 1, 'preg_match()')];

        [, $analyzed] = $analysis->lintForSuggestions($occurrences);
        $suggestions = $analysis->suggestOptimizations($occurrences, 1, analyzed: $analyzed);

        $this->assertCount(1, $suggestions);
        $this->assertSame('#[^a-zA-Z_]#i', $suggestions[0]['optimization']->optimized);
    }

    /**
     * A route requirement is matched under the router's flags, which it
     * cannot drop: its rewrite is made under them.
     */
    #[Test]
    public function test_a_route_requirement_keeps_the_flags_of_the_router(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the router's "i" changes nothing
        // in the requirement, which the run calls useless.
        foreach (['1', '12', "1\n", 'a', ''] as $subject) {
            $this->assertSame(self::matched('{^[0-9]{1}$}sDi', $subject), self::matched('{^\d$}D', $subject));
        }

        $analysis = new AnalysisService(RegexParser::create());
        $occurrences = [new PatternOccurrence('{^[0-9]{1}$}sDi', 'routes.yaml', 1, 'route:home:id')];

        [$issues, $analyzed] = $analysis->lintForSuggestions($occurrences);
        $suggestions = $analysis->suggestOptimizations($occurrences, 1, analyzed: $analyzed);

        $this->assertContains('regex.lint.flag.useless.i', array_map(static fn (LintIssue $issue): ?string => $issue->issueId, $issues));
        $this->assertCount(1, $suggestions);
        $this->assertSame('{^\d$}Di', $suggestions[0]['optimization']->optimized);

        // Nor is it simplified: "[\s\t]" stays, and the "i" with it, which
        // is the router's to drop.
        $this->assertSame([1, 1], [preg_match('{^\d[\s\t]$}sDi', '1 '), preg_match('{^\d\s$}D', '1 ')]);
        foreach (['1 ', "1\t", "1\n", "1 \n", '1', '1a', 'a ', '11'] as $subject) {
            $this->assertSame(self::matched('{^\d[\s\t]$}sDi', $subject), self::matched('{^\d[\s\t]$}Di', $subject), 'Under the flags of the router, on '.json_encode($subject));
            $this->assertSame(self::matched('{^\d[\s\t]$}sDi', $subject), self::matched('{^\d\s$}D', $subject), 'Without them, on '.json_encode($subject));
        }
        [$suggestion] = $analysis->suggestOptimizations([new PatternOccurrence('{^\d[\s\t]$}sDi', 'routes.yaml', 1, 'route:home:id')], 1);
        $this->assertSame('{^\d[\s\t]$}Di', $suggestion['optimization']->optimized);
        [$suggestion] = $analysis->suggestOptimizations([new PatternOccurrence('{^\d[\s\t]$}sDi', 'file.php', 1, 'preg_match()')], 1);
        $this->assertSame('{^\d\s$}D', $suggestion['optimization']->optimized);
    }

    /**
     * @return array{int|false, array<int|string, array{string, int}>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);

        return [$result, $matches];
    }
}
