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
     * @return list<string>
     */
    private function issueIds(string $pattern): array
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        return array_map(static fn ($issue): string => $issue->id, $issues);
    }
}
