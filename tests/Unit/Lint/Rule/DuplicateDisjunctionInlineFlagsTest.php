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
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A standalone setting in a branch holds for the branches after it. Two
 * branches read with the same flags are the same, whether a setting at the
 * head of one of them or one in a branch before it set those flags; and a
 * branch whose setting reaches the branches after it cannot go without
 * changing how they read.
 */
final class DuplicateDisjunctionInlineFlagsTest extends TestCase
{
    use PcreGates;

    private const ID = 'regex.lint.alternation.duplicateDisjunction';

    private const SUBJECTS = ['', 'a', 'A', 'b', 'B', 'x', 'X'];

    #[Test]
    #[DataProvider('provideDuplicates')]
    public function test_a_branch_read_with_the_flags_of_an_earlier_one_is_reported(string $pattern, string $without): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: the pattern without the
        // reported branch matches the same subjects.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match($without, $subject), preg_match($pattern, $subject), $pattern.' on '.json_encode($subject));
        }

        $this->assertContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideDuplicates(): iterable
    {
        yield 'the setting of the first branch reaches the second' => ['pattern' => '/^(?:(?i)a|a)$/', 'without' => '/^(?:(?i)a)$/'];
        yield 'a setting written at the head of both' => ['pattern' => '/^(?:(?i)a|(?i)a)$/', 'without' => '/^(?:(?i)a)$/'];
    }

    #[Test]
    #[DataProvider('provideBranchesThatDiffer')]
    public function test_a_branch_that_cannot_go_is_not_reported(string $pattern, string $without, string $subject): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: without the branch, the pattern
        // answers otherwise on the subject.
        $this->assertNotSame(preg_match($without, $subject), preg_match($pattern, $subject));

        $this->assertNotContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideBranchesThatDiffer(): iterable
    {
        yield 'the second branch alone reads caselessly' => ['pattern' => '/^(?:a|(?i)a)$/', 'without' => '/^(?:a)$/', 'subject' => 'A'];
        yield 'the setting of the repeated branch reaches a later one' => ['pattern' => '/^(?:(?i)a|(?-i)x|(?i)a|b)$/', 'without' => '/^(?:(?i)a|(?-i)x|b)$/', 'subject' => 'B'];
    }

    /**
     * The options of "a" a branch reads with are those of each group before
     * it: a branch whose "\d" takes the digits past ASCII is no duplicate
     * of one whose "\d" does not, however the options were set.
     */
    #[Test]
    #[DataProvider('provideBranchesUnderTheOptionsOfA')]
    public function test_a_branch_is_read_with_each_option_of_a_before_it(string $pattern, string $without, int $matches, bool $reported): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        // Oracle, PHP 8.4.29 / PCRE2 10.50: whether the pattern reads the
        // Arabic digit as it does without the branch.
        $this->assertSame($matches, preg_match($pattern, "\u{663}"));
        $this->assertSame($reported, preg_match($without, "\u{663}") === $matches);
        $this->assertSame(1, preg_match($without, '5'));

        $this->assertSame($reported, \in_array(self::ID, $this->issueIds($pattern), true));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, matches: int, reported: bool}>
     */
    public static function provideBranchesUnderTheOptionsOfA(): iterable
    {
        yield '(?-aD) after an option of (?a) taken off' => ['pattern' => '/^(?a)(?-aS)(?:\d|(?-aD)\d)$/u', 'without' => '/^(?a)(?-aS)(?:\d)$/u', 'matches' => 1, 'reported' => false];
        yield '(?-aD) after (?a)' => ['pattern' => '/^(?a)(?:\d|(?-aD)\d)$/u', 'without' => '/^(?a)(?:\d)$/u', 'matches' => 1, 'reported' => false];
        yield '(?aD) after (?a)' => ['pattern' => '/^(?a)(?:\d|(?aD)\d)$/u', 'without' => '/^(?a)(?:\d)$/u', 'matches' => 0, 'reported' => true];
        yield '(?a) after each of its parts' => ['pattern' => '/^(?aPaWaSaD)(?:\d|(?a)\d)$/u', 'without' => '/^(?aPaWaSaD)(?:\d)$/u', 'matches' => 0, 'reported' => true];
    }

    /**
     * @return list<string>
     */
    private function issueIds(string $pattern): array
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        return array_map(static fn ($issue): string => $issue->id, $issues);
    }
}
