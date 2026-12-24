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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the lint says of a fact of a call, in words that can be read and
 * copied whatever the bytes of the pattern.
 */
final class CallAnalyzerTest extends TestCase
{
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
        $this->assertSame('[]', preg_replace('/(a)/', '[$2]', 'a'));

        $this->assertCount(1, $this->issuesOf(new ReplacementFact(['/(a)/', '/b/'], '$2')));
        $this->assertSame([], $this->issuesOf(new ReplacementFact(['/(a)/', '/(b)(c)/'], '$2')));
        // A pattern the engine refuses may have any group.
        $this->assertSame([], $this->issuesOf(new ReplacementFact(['/(a)/', '/(b/'], '$2')));
    }

    /**
     * @return list<LintIssue>
     */
    private function issuesOf(QuotedTextFact|ReplacementFact $fact): array
    {
        return (new CallAnalyzer(RegexParser::create()))->analyze([PatternOccurrence::aroundPattern($fact, 'a.php', 3, 5, 40, 'preg_replace()', '$x')]);
    }
}
