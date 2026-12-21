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
 * A conditional is a way through the pattern as an alternation is: in a
 * loop, its other branch can set the group an earlier iteration leaves for
 * the reference to read.
 */
final class UselessBackrefInConditionalTest extends TestCase
{
    private const ID = 'regex.lint.backref.useless';

    private const SUBJECTS = ['', 'a', 'aa', 'aaa', 'b', 'ab', 'ba', 'aba', 'abab'];

    #[Test]
    #[DataProvider('provideReferencesAnEarlierIterationFills')]
    public function test_a_reference_in_a_conditional_an_earlier_iteration_fills_is_not_reported(string $pattern, string $failing, string $subject): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: the reference reads what the
        // first iteration captured; a reference that always fails, in its
        // place, loses the match.
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(0, preg_match($failing, $subject));

        $this->assertNotContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, failing: string, subject: string}>
     */
    public static function provideReferencesAnEarlierIterationFills(): iterable
    {
        yield 'yes branch, the group in the no branch' => ['pattern' => '/^(?(1)\1|(a))+$/', 'failing' => '/^(?(1)(?!)|(a))+$/', 'subject' => 'aa'];
        yield 'yes branch, the group in the no branch, a count' => ['pattern' => '/^(?(1)\1|(a)){2}$/', 'failing' => '/^(?(1)(?!)|(a)){2}$/', 'subject' => 'aa'];
        yield 'yes branch, no no branch, the group after it' => ['pattern' => '/^(?:(?(1)\1)(a))+$/', 'failing' => '/^(?:(?(1)(?!))(a))+$/', 'subject' => 'aaa'];
        yield 'yes branch inside the group it reads' => ['pattern' => '/^((?(1)\1|a))+$/', 'failing' => '/^((?(1)(?!)|a))+$/', 'subject' => 'aa'];
        yield 'named group' => ['pattern' => '/^(?(<n>)\k<n>|(?<n>a))+$/', 'failing' => '/^(?(<n>)(?!)|(?<n>a))+$/', 'subject' => 'aa'];
        yield 'no branch of a condition on another group' => ['pattern' => '/^(?:(?(2)c|\1)d|(a)|(x))+$/', 'failing' => '/^(?:(?(2)c|(?!))d|(a)|(x))+$/', 'subject' => 'aad'];
        yield 'no branch of a lookahead condition' => ['pattern' => '/^(?:(?(?=b)b|\1)(a))+$/', 'failing' => '/^(?:(?(?=b)b|(?!))(a))+$/', 'subject' => 'baaa'];
    }

    #[Test]
    #[DataProvider('provideReferencesThatNeverMatch')]
    public function test_a_reference_in_a_conditional_that_never_matches_is_still_reported(string $pattern, string $failing): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: the pattern matches as the one
        // whose reference always fails.
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match($failing, $subject), preg_match($pattern, $subject), $pattern.' '.json_encode($subject));
        }

        $this->assertContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, failing: string}>
     */
    public static function provideReferencesThatNeverMatch(): iterable
    {
        // The "no" branch runs only while the group is unset.
        yield 'no branch of a condition on the group' => ['pattern' => '/(?:(?(1)b|\1)(a))+/', 'failing' => '/(?:(?(1)b|(?!))(a))+/'];
        yield 'no branch of a condition on the named group' => ['pattern' => '/(?:(?(<n>)b|\k<n>)(?<n>a))+/', 'failing' => '/(?:(?(<n>)b|(?!))(?<n>a))+/'];
        yield 'no branch of a condition on the group after it' => ['pattern' => '/(?:(?(+1)b|\1)(a))+/', 'failing' => '/(?:(?(+1)b|(?!))(a))+/'];
        // No loop runs the conditional again once the group is set.
        yield 'no loop' => ['pattern' => '/(?(1)\1|(a))/', 'failing' => '/(?(1)(?!)|(a))/'];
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
