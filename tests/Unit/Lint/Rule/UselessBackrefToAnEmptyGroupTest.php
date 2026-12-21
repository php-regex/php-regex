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
 * A reference to a group that always captures an empty string adds nothing
 * only where the group has always taken part by then: a reference to an
 * unset group fails, so where the group may be skipped the reference
 * refuses what the pattern without it takes.
 */
final class UselessBackrefToAnEmptyGroupTest extends TestCase
{
    private const ID = 'regex.lint.backref.useless';

    private const SUBJECTS = ['', 'a', 'ba', 'a b', '-a', 'ab-', ' a', 'xy', 'axy'];

    #[Test]
    #[DataProvider('provideGroupsThatMayNotTakePart')]
    public function test_a_reference_to_an_empty_group_that_may_be_unset_is_not_reported(string $pattern, string $without, string $subject): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: the reference refuses a subject
        // the pattern without it matches.
        $this->assertSame(0, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($without, $subject));

        $this->assertNotContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideGroupsThatMayNotTakePart(): iterable
    {
        yield 'optional group' => ['pattern' => '/(\b)?a\1/', 'without' => '/(\b)?a/', 'subject' => 'ba'];
        yield 'optional group under (*UCP)' => ['pattern' => '/(*UCP)(\B)?\1/i', 'without' => '/(*UCP)(\B)?/i', 'subject' => 'a'];
        yield 'group counted from zero' => ['pattern' => '/(*CR)($\A){0,1}\1++/', 'without' => '/(*CR)($\A){0,1}/', 'subject' => 'a'];
        yield 'group in one alternative' => ['pattern' => '/(?:(\b)|x)y\1/', 'without' => '/(?:(\b)|x)y/', 'subject' => 'axy'];
        yield 'group in a negative lookahead' => ['pattern' => '/(?!(\b))a\1/', 'without' => '/(?!(\b))a/', 'subject' => 'ba'];
        yield 'group an earlier iteration may set' => ['pattern' => '/(?:x\1|(\b))+y/', 'without' => '/(?:x|(\b))+y/', 'subject' => 'xy'];
    }

    #[Test]
    #[DataProvider('provideGroupsThatAlwaysTakePart')]
    public function test_a_reference_to_an_empty_group_that_always_takes_part_is_reported(string $pattern, string $without): void
    {
        // Oracle, PHP 8.4.29 / PCRE2 10.50: the pattern matches what the one
        // without the reference matches.
        foreach (self::SUBJECTS as $subject) {
            preg_match_all($pattern, $subject, $with, \PREG_OFFSET_CAPTURE);
            preg_match_all($without, $subject, $plain, \PREG_OFFSET_CAPTURE);
            $this->assertSame($plain[0], $with[0], $pattern.' on '.json_encode($subject));
        }

        $this->assertContains(self::ID, $this->issueIds($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideGroupsThatAlwaysTakePart(): iterable
    {
        yield 'group before the reference' => ['pattern' => '/(\b)a\1/', 'without' => '/(\b)a/'];
        yield 'group in a positive lookahead' => ['pattern' => '/(?=(\b))a\1/', 'without' => '/(?=(\b))a/'];
        yield 'group repeated at least once' => ['pattern' => '/(?:(\b)){1,2}a\1/', 'without' => '/(?:(\b)){1,2}a/'];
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
