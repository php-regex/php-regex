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
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A repeat of zero copies matches nothing, and is reported as removable
 * only where removing it changes nothing: a group it holds still takes its
 * number and may be called, and an assertion it holds still tells PCRE2
 * where a match may start, as the optimizer guards it. PCRE2 reads the
 * second alternative of such a group as the item the pattern opens with,
 * so no repeat of zero copies is reported in a pattern where that item
 * may anchor it.
 */
final class ZeroQuantifierRuleTest extends TestCase
{
    private const ID = 'regex.lint.quantifier.zero';

    #[Test]
    public function test_a_repeat_of_zero_copies_is_reported(): void
    {
        $violation = $this->violation('/ab{0}c/');

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertSame('Quantifier in "b{0}" at offset 1 always repeats zero times; it can be removed.', $violation->message);
    }

    /**
     * Oracle, PHP 8.4.27 / PCRE2 10.49: each pair matches otherwise once the
     * repeat is removed.
     */
    #[Test]
    #[DataProvider('provideRepeatsRemovingChanges')]
    public function test_a_repeat_whose_removal_changes_the_match_is_not_reported(string $pattern, string $removed, string $subject): void
    {
        preg_match($pattern, $subject, $kept);
        @preg_match($removed, $subject, $without);
        $this->assertNotSame($kept, $without, $pattern);

        $this->assertNull($this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string, subject: string}>
     */
    public static function provideRepeatsRemovingChanges(): iterable
    {
        yield 'a group it numbers' => ['pattern' => '/(x){0}(y)/', 'removed' => '/(y)/', 'subject' => 'y'];
        yield 'a group a call reaches' => ['pattern' => '/(?<d>\d){0}(?&d)+/', 'removed' => '/(?&d)+/', 'subject' => '12'];
        yield 'an assertion that gates the start' => ['pattern' => '/(?:x|(?=a)){0}\w/', 'removed' => '/\w/', 'subject' => "\tb"];
        yield 'a dot repeated in a later alternative' => ['pattern' => '/(?:x|.*){0}a/', 'removed' => '/a/', 'subject' => 'ba'];
        yield 'a group before one with a dot repeated in a later alternative' => ['pattern' => '/(?:a|b){0}(?:x|.*){0}a/', 'removed' => '/(?:x|.*){0}a/', 'subject' => 'ba'];
        yield 'a group before one with an anchor in a later alternative' => ['pattern' => '/(?:a|b){0}(?:x|^){0}a/', 'removed' => '/(?:x|^){0}a/', 'subject' => 'ba'];
        yield 'a group before one with an assertion in a later alternative' => ['pattern' => '/(?:a|b){0}(?:x|\A){0}a/', 'removed' => '/(?:x|\A){0}a/', 'subject' => 'ba'];
        yield 'a group before one with a lookahead in a later alternative' => ['pattern' => '/(?:a|b){0}(?:x|(?=b)){0}a/', 'removed' => '/(?:x|(?=b)){0}a/', 'subject' => 'ba'];
    }

    /**
     * Oracle: on every subject over "a", "b", "x" and "\n" up to three
     * characters, the engine finds what it finds once the first repeat of
     * zero copies is removed, with and without the JIT.
     */
    #[Test]
    #[DataProvider('provideRepeatsRemovingNothing')]
    public function test_a_repeat_whose_removal_changes_nothing_is_reported(string $pattern, string $removed): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::firstMatch($removed, $subject), self::firstMatch($pattern, $subject), $pattern.' on '.json_encode($subject));
            $this->assertSame(self::firstMatch(PcreInterpreter::pattern($removed), $subject), self::firstMatch(PcreInterpreter::pattern($pattern), $subject), $pattern.' on '.json_encode($subject).' without the JIT');
        }

        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string}>
     */
    public static function provideRepeatsRemovingNothing(): iterable
    {
        yield 'a dot repeated from one in a later alternative' => ['pattern' => '/(?:x|.+){0}a/', 'removed' => '/a/'];
        yield 'a dot repeated up to a bound in a later alternative' => ['pattern' => '/(?:x|.{0,3}){0}a/', 'removed' => '/a/'];
        yield 'a dot repeated in the first alternative' => ['pattern' => '/(?:.*|x){0}a/', 'removed' => '/a/'];
        yield 'a dot repeated in a group of one alternative' => ['pattern' => '/(?:x.*){0}a/', 'removed' => '/a/'];
        yield 'a dot repeated in a later alternative of a group repeated once at most' => ['pattern' => '/(?:x|.*)?b(?:y){0}a/', 'removed' => '/(?:x|.*)?ba/'];
        yield 'a group before one with an anchor in its first alternative' => ['pattern' => '/(?:a|b){0}(?:^|x){0}a/', 'removed' => '/(?:^|x){0}a/'];
    }

    /**
     * Every string over "a", "b", "x" and "\n", up to three characters.
     *
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = [''];
        $last = [''];
        for ($length = 1; $length <= 3; $length++) {
            $next = [];
            foreach ($last as $prefix) {
                foreach (['a', 'b', 'x', "\n"] as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            array_push($subjects, ...$next);
            $last = $next;
        }

        return $subjects;
    }

    /**
     * The first match and its offset, none where there is none.
     *
     * @return array<array{string, int}>
     */
    private static function firstMatch(string $pattern, string $subject): array
    {
        preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE);

        return $match;
    }

    private function violation(string $pattern): ?RuleViolation
    {
        $linter = new PatternLinter();
        $issues = $linter->analyze(Regex::create()->parse($pattern));

        foreach ($issues as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
