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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * quantifier.lazyEnd after an empty match: preg_match_all(), preg_replace()
 * and preg_split() try an empty match again at the same offset, refusing an
 * empty one (PCRE2_NOTEMPTY_ATSTART | PCRE2_ANCHORED), and there a lazy
 * quantifier takes more than its minimum: /x|b*?/ finds "", "b", "", "b",
 * "" in "bb" where /x|/ finds "", "", "". The rule cannot know the call, so
 * it reports a lazy quantifier only where no match that runs it is empty
 * once it has matched its minimum, or where an atomic group holds it.
 */
final class LazyEndEmptyMatchRetryTest extends TestCase
{
    private const ID = 'regex.lint.quantifier.lazyEnd';

    #[Test]
    #[DataProvider('provideLazyEndsAnEmptyMatchRuns')]
    public function test_a_lazy_end_an_empty_match_runs_is_not_reported(string $pattern, string $minimum, string $subject): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, JIT on and off alike:
        // preg_match() reads both alike, the retry after an empty match
        // takes the quantifier past its minimum.
        $runs = self::runs($pattern, $subject);
        $written = self::runs($minimum, $subject);
        $this->assertSame($written['match'], $runs['match'], $pattern);
        $this->assertNotSame($written['all'], $runs['all'], $pattern);
        $this->assertNotSame($written['replace'], $runs['replace'], $pattern);
        $this->assertNotSame($written['split'], $runs['split'], $pattern);

        $this->assertNull($this->violation($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, minimum: string, subject: string}>
     */
    public static function provideLazyEndsAnEmptyMatchRuns(): iterable
    {
        yield 'beside an alternative' => ['pattern' => '/x|b*?/', 'minimum' => '/x|/', 'subject' => 'bb'];
        yield 'alone' => ['pattern' => '/b*?/', 'minimum' => '//', 'subject' => 'bb'];
        yield 'in a group' => ['pattern' => '/(b*?)/', 'minimum' => '/()/', 'subject' => 'bb'];
        yield 'after an optional item' => ['pattern' => '/a?b{0,2}?/', 'minimum' => '/a?/', 'subject' => 'bb'];
        yield 'before items that may match nothing' => ['pattern' => '/a*?b*/', 'minimum' => '/b*/', 'subject' => 'ab'];
        yield 'after a reference that may match nothing' => ['pattern' => '/(a?)\1b*?/', 'minimum' => '/(a?)\1/', 'subject' => 'bb'];
        yield 'after a lookahead' => ['pattern' => '/(?=b)b*?/', 'minimum' => '/(?=b)/', 'subject' => 'bb'];
        // The pattern the corpus holds: tests/Fixtures/Corpus/lint-expectations.json.
        yield 'after a start anchor' => ['pattern' => '#^\??&*?#', 'minimum' => '#^\??#', 'subject' => '&&'];
        // Each one ends the pattern where the others match nothing; at their
        // minimum together they leave the empty pattern.
        yield 'beside other lazy repeats that may match nothing' => ['pattern' => '/a*?a*?/', 'minimum' => '//', 'subject' => 'aa'];
        yield 'after a match start reset' => ['pattern' => '/\Kb*?/', 'minimum' => '/\K/', 'subject' => 'bb'];
        yield 'lazy under the U flag' => ['pattern' => '/x|b*/U', 'minimum' => '/x|/U', 'subject' => 'bb'];
    }

    #[Test]
    #[DataProvider('provideLazyEndsNoEmptyMatchRuns')]
    public function test_a_lazy_end_no_empty_match_runs_is_reported(string $pattern, string $minimum, string $subject, string $quantifier): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, JIT on and off alike: every
        // call reads the quantifier and its minimum alike.
        $this->assertSame(self::runs($minimum, $subject), self::runs($pattern, $subject), $pattern);

        $violation = $this->violation($pattern);
        $this->assertInstanceOf(RuleViolation::class, $violation, $pattern);
        $this->assertStringContainsString('"'.$quantifier.'"', $violation->message);
    }

    /**
     * @return iterable<string, array{pattern: string, minimum: string, subject: string, quantifier: string}>
     */
    public static function provideLazyEndsNoEmptyMatchRuns(): iterable
    {
        yield 'its minimum reads a character' => ['pattern' => '/b+?/', 'minimum' => '/b/', 'subject' => 'bb', 'quantifier' => '+?'];
        yield 'a character before it' => ['pattern' => '/ab*?/', 'minimum' => '/a/', 'subject' => 'abab', 'quantifier' => '*?'];
        yield 'a character before it in its branch' => ['pattern' => '/(?:x|a)b{1,3}?/', 'minimum' => '/(?:x|a)b/', 'subject' => 'abbxbb', 'quantifier' => '{1,3}?'];
        yield 'its branch reads a character beside an empty one' => ['pattern' => '/(?:|x)|ab*?/', 'minimum' => '/(?:|x)|a/', 'subject' => 'xabb', 'quantifier' => '*?'];
        yield 'a character before a match start reset' => ['pattern' => '/a\Kb*?/', 'minimum' => '/a\K/', 'subject' => 'abab', 'quantifier' => '*?'];
        yield 'in an atomic group' => ['pattern' => '/(?>b*?)/', 'minimum' => '/(?>)/', 'subject' => 'bb', 'quantifier' => '*?'];
        yield 'in an atomic group before items that may match nothing' => ['pattern' => '/x|(?>b*?)c*/', 'minimum' => '/x|(?>)c*/', 'subject' => 'bbcc', 'quantifier' => '*?'];
        yield 'lazy under the U flag' => ['pattern' => '/ab*/U', 'minimum' => '/a/U', 'subject' => 'abb', 'quantifier' => '*'];
    }

    /**
     * What each call writes for the pattern on the subject.
     *
     * @return array{match: array<mixed>, all: array<mixed>, replace: string|null, split: array<mixed>|false}
     */
    private static function runs(string $pattern, string $subject): array
    {
        preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE);
        preg_match_all($pattern, $subject, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);

        return [
            'match' => $match,
            'all' => $all,
            'replace' => preg_replace($pattern, '[$0]', $subject),
            'split' => preg_split($pattern, $subject, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_OFFSET_CAPTURE),
        ];
    }

    private function violation(string $pattern): ?RuleViolation
    {
        $issues = (new PatternLinter())->analyze(Regex::create()->parse($pattern));

        foreach ($issues as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
