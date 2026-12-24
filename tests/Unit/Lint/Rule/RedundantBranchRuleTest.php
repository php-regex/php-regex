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

use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RedundantBranchRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A branch the pattern matches alike without, a later one matching all it
 * matches.
 */
final class RedundantBranchRuleTest extends TestCase
{
    #[Test]
    #[DataProvider('provideBranchesALaterOneMakesUseless')]
    public function test_a_branch_a_later_one_makes_useless_is_reported(string $pattern, string $without, string $branch, int $offset): void
    {
        foreach (['core', 'corex', 'x', 'ac', 'bc', 'aac', '1', '12', 'foobar', 'fooxbar'] as $subject) {
            $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the pattern writes the same matches without the branch.');
        }

        $violations = self::violationsFor($pattern);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Alternation branch "%s" at offset %d changes nothing: without it the pattern gives the same matches.', $branch, $offset), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($branch), $violations[0]->end);
        $this->assertSame('Remove it, unless it is there for the reader.', $violations[0]->hint);
        $this->assertSame(LintSeverity::Style, $violations[0]->severity);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, branch: string, offset: int}>
     */
    public static function provideBranchesALaterOneMakesUseless(): iterable
    {
        yield 'a word a class of words holds' => ['pattern' => '/^(core|[a-z][a-z0-9_]+)$/', 'without' => '/^([a-z][a-z0-9_]+)$/', 'branch' => 'core', 'offset' => 2];
        yield 'a character a class holds' => ['pattern' => '/(?:a|[ab])c/', 'without' => '/(?:[ab])c/', 'branch' => 'a', 'offset' => 3];
        yield 'a repeat a longer one holds' => ['pattern' => '/^(?:\d|\d+)$/', 'without' => '/^(?:\d+)$/', 'branch' => '\d', 'offset' => 4];
        yield 'before an optional character' => ['pattern' => '/foo(?:x|x?)bar/', 'without' => '/foo(?:x?)bar/', 'branch' => 'x', 'offset' => 6];
        yield 'beside a branch never taken' => ['pattern' => '/^(?:core|[a-z]+|foo)$/', 'without' => '/^(?:[a-z]+|foo)$/', 'branch' => 'core', 'offset' => 4];
        yield 'beside a branch written twice' => ['pattern' => '/^(?:core|[a-z]+|1|1)$/', 'without' => '/^(?:[a-z]+|1|1)$/', 'branch' => 'core', 'offset' => 4];
    }

    #[Test]
    #[DataProvider('provideBranchesThatChangeTheMatches')]
    public function test_a_branch_that_changes_the_matches_is_not_reported(string $pattern, string $without, string $subject): void
    {
        $this->assertNotSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the branch changes the matches.');

        $this->assertSame([], self::violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideBranchesThatChangeTheMatches(): iterable
    {
        yield 'a word that wins first' => ['pattern' => '/(core|[a-z]+)/', 'without' => '/([a-z]+)/', 'subject' => 'corex'];
        yield 'a word with a group of its own' => ['pattern' => '/^(?:(core)|[a-z]+)$/', 'without' => '/^(?:[a-z]+)$/', 'subject' => 'core'];
        yield 'a word no other branch matches' => ['pattern' => '/^(core|\d+)$/', 'without' => '/^(\d+)$/', 'subject' => 'core'];
        yield 'an empty match found once more' => ['pattern' => '/(?:|a?)/', 'without' => '/(?:a?)/', 'subject' => 'a'];
    }

    /**
     * One of two branches is enough: the later one is named by the rule that
     * says it is never taken, or written twice, and the one that stays is not
     * reported for it.
     */
    #[Test]
    #[DataProvider('provideBranchesThatStayWithoutALaterOne')]
    public function test_the_branch_that_stays_without_a_later_one_is_not_reported(string $pattern, string $rule): void
    {
        $this->assertNotFalse(@preg_match($pattern, ''));

        $this->assertSame([$rule], array_map(static fn (RuleViolation $violation): string => $violation->id, self::everyViolation($pattern)));
    }

    /**
     * @return iterable<string, array{pattern: string, rule: string}>
     */
    public static function provideBranchesThatStayWithoutALaterOne(): iterable
    {
        yield 'the same word in the other case' => ['pattern' => '/^(?:foo|FOO)$/i', 'rule' => 'regex.lint.alternation.unreachable'];
        yield 'the same word' => ['pattern' => '/^(?:foo|foo)$/', 'rule' => 'regex.lint.alternation.duplicateDisjunction'];
        yield 'the same class, a character of it between' => ['pattern' => '/^(?:[ab]|c|[ab])$/', 'rule' => 'regex.lint.alternation.duplicateDisjunction'];
        yield 'a character a loop reads in two ways' => ['pattern' => '/^(?:q|[a-z])+$/', 'rule' => 'regex.lint.overlap.charset'];
        yield 'a line break and a dot that reads it' => ['pattern' => '/^(?:\n|.)$/s', 'rule' => 'regex.lint.alternation.dotNewline'];
    }

    #[Test]
    public function test_a_branch_a_later_one_makes_useless_is_not_reported_by_default(): void
    {
        $this->assertSame([], (new PatternLinter())->analyze(Regex::create()->parse('/^(core|[a-z][a-z0-9_]+)$/')));
    }

    /**
     * @return array{int|false, array<mixed>}
     */
    private static function everyMatch(string $pattern, string $subject): array
    {
        return [preg_match_all($pattern, $subject, $matches, \PREG_SET_ORDER), $matches];
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violationsFor(string $pattern): array
    {
        return array_values(array_filter(self::everyViolation($pattern), static fn (RuleViolation $violation): bool => RedundantBranchRule::ID === $violation->id));
    }

    /**
     * @return list<RuleViolation>
     */
    private static function everyViolation(string $pattern): array
    {
        return (new PatternLinter(rules: [RedundantBranchRule::ID => true]))->analyze(Regex::create()->parse($pattern));
    }
}
