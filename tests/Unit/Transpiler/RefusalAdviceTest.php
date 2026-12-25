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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A construct a target lacks is refused with what to write instead, where
 * PCRE has another way to say the same.
 */
final class RefusalAdviceTest extends TestCase
{
    private const LABELS = ['javascript' => 'JavaScript', 'html_pattern' => 'JavaScript', 'python' => 'Python re', 'go' => 'Go regexp', 'rust' => 'Rust regex'];

    /**
     * @param list<string> $targets
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideAdvice')]
    public function test_a_refusal_says_what_to_write(string $pattern, string $instead, int $group, array $targets, string $message, array $subjects): void
    {
        // Oracle: the text the pattern matches is the one the advice reads.
        foreach ($subjects as $subject) {
            $found = preg_match($pattern, $subject, $matches);
            $this->assertSame($found, preg_match($instead, $subject, $advised), $subject);
            $this->assertSame($matches[0] ?? null, $advised[$group] ?? null, $subject);
        }

        foreach ($targets as $target) {
            Regex::create()->transpile($instead, $target);

            try {
                Regex::create()->transpile($pattern, $target);
                $this->fail('Transpiled '.$pattern.' to '.$target.'.');
            } catch (TranspileException $e) {
                $this->assertSame(str_replace('%s', self::LABELS[$target], $message), $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, instead: string, group: int, targets: list<string>, message: string, subjects: list<string>}>
     */
    public static function provideAdvice(): iterable
    {
        $all = array_keys(self::LABELS);

        yield 'a match start reset' => [
            'pattern' => '/a\Kb/', 'instead' => '/a(b)/', 'group' => 1, 'targets' => $all,
            'message' => '\K is not supported in %s. Capture what follows it and read the group, as "a(b)" for "a\Kb".',
            'subjects' => ['ab', 'b', 'cab'],
        ];
        yield 'the place the search starts at' => [
            'pattern' => '/\Ga/', 'instead' => '/a/A', 'group' => 0, 'targets' => $all,
            'message' => '\G is not supported in %s. Where it opens the pattern, write the A flag instead, as "/a/A" for "/\Ga/".',
            'subjects' => ['ab', 'ba', ''],
        ];
        yield 'a condition on a group' => [
            'pattern' => '/(a)?(?(1)b|c)/', 'instead' => '/(?:(a)b|c)/', 'group' => 0, 'targets' => ['javascript', 'html_pattern', 'go', 'rust'],
            'message' => 'Conditional subpatterns are not supported in %s. Write each case as an alternative, as "(?:(a)b|c)" for "(a)?(?(1)b|c)".',
            'subjects' => ['ab', 'c', 'ac', 'b'],
        ];
        yield 'a condition on what stands ahead' => [
            'pattern' => '/(?(?=a)ab|c)/', 'instead' => '/(?:(?=a)ab|(?!a)c)/', 'group' => 0, 'targets' => ['javascript', 'html_pattern'],
            'message' => 'Conditional subpatterns are not supported in %s. Write each case after the assertion or its opposite, as "(?:(?=a)ab|(?!a)c)" for "(?(?=a)ab|c)".',
            'subjects' => ['ab', 'c', 'ac', 'aab', 'b'],
        ];
        yield 'a condition on what stands ahead, for a target that tests groups' => [
            'pattern' => '/(?(?=a)ab|c)/', 'instead' => '/(?:(?=a)ab|(?!a)c)/', 'group' => 0, 'targets' => ['python'],
            'message' => 'A condition on an assertion cannot be carried into %s, which tests whether a group has matched alone. Write each case after the assertion or its opposite, as "(?:(?=a)ab|(?!a)c)" for "(?(?=a)ab|c)".',
            'subjects' => ['ab', 'c', 'ac', 'aab', 'b'],
        ];
        yield 'a call to a group' => [
            'pattern' => '/(a|b)(?1)/', 'instead' => '/(a|b)(?:a|b)/', 'group' => 0, 'targets' => $all,
            'message' => 'Subroutine calls are not supported in %s. Write the pattern of the group in place of the call, as "(a|b)(?:a|b)" for "(a|b)(?1)", unless the group calls itself.',
            'subjects' => ['ab', 'aa', 'ac'],
        ];
        yield 'a group defined to be called' => [
            'pattern' => '/(?(DEFINE)(?<n>a|b))(?&n)c/', 'instead' => '/(?:a|b)c/', 'group' => 0, 'targets' => $all,
            'message' => 'DEFINE subpatterns are not supported in %s. Write the pattern of each group it defines where the group is called, unless the group calls itself.',
            'subjects' => ['ac', 'bc', 'c'],
        ];
        yield 'groups of one number' => [
            'pattern' => '/(?|(a)|(b))/', 'instead' => '/(?:(a)|(b))/', 'group' => 0, 'targets' => $all,
            'message' => 'Branch reset groups are not supported in %s. Write "(?:(a)|(b))" for "(?|(a)|(b))", and read the group that matched.',
            'subjects' => ['a', 'b', 'c'],
        ];
        yield 'a backreference' => [
            'pattern' => '/([ab])\1/', 'instead' => '/aa|bb/', 'group' => 0, 'targets' => ['go', 'rust'],
            'message' => 'Backreferences are not supported in %s, which matches in linear time and keeps no text to match again. Write an alternative for each text the group may match, as "aa|bb" for "([ab])\1".',
            'subjects' => ['aa', 'abb', 'ab'],
        ];
        yield 'a run that gives back' => [
            'pattern' => '/a++[ab]/', 'instead' => '/a+b/', 'group' => 0, 'targets' => ['go', 'rust'],
            'message' => 'Possessive quantifiers are not supported in %s, which never commits to what it matched: plain, this may give characters back to what follows. Write what follows so that it starts with none of them.',
            'subjects' => ['aab', 'aa', 'b'],
        ];
        yield 'a later alternative' => [
            'pattern' => '/(?>a|ab)c/', 'instead' => '/(?:a)c/', 'group' => 0, 'targets' => ['go', 'rust'],
            'message' => 'Atomic groups are not supported in %s, which never commits to what it matched: plain, this may go on to a later alternative. Write alternatives of which one at most matches from any place, as "a" for "a|ab".',
            'subjects' => ['ac', 'abc', 'aac'],
        ];
        yield 'a lazy run that ends its group' => [
            'pattern' => '/^(?>a+?)b/', 'instead' => '/^(?:a)b/', 'group' => 0, 'targets' => ['go', 'rust'],
            'message' => 'Atomic groups are not supported in %s, which never commits to what it matched: plain, its lazy repeat may go on past its least. Write the least alone, as "a" for "a+?".',
            'subjects' => ['ab', 'aab', 'b'],
        ];
        yield 'a lazy run before what stops it' => [
            'pattern' => '/^(?>.*?,)x/', 'instead' => '/^(?:[^,\n]*,)x/', 'group' => 0, 'targets' => ['go', 'rust'],
            'message' => 'Atomic groups are not supported in %s, which never commits to what it matched: plain, its lazy repeat may go on past what stops it. Write a repeat that leaves out what stops it, as "[^,\n]*," for ".*?,".',
            'subjects' => ['a,x', 'a,b,x', ',x', "a\n,x"],
        ];
        yield 'a lookahead' => [
            'pattern' => '/a(?=b)/', 'instead' => '/(a)b/', 'group' => 1, 'targets' => ['go', 'rust'],
            'message' => 'Lookaheads are not supported in %s, which matches in linear time and never looks around. Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".',
            'subjects' => ['ab', 'aab', 'ac'],
        ];
        yield 'a lookbehind' => [
            'pattern' => '/(?<=a)b/', 'instead' => '/a(b)/', 'group' => 1, 'targets' => ['go', 'rust'],
            'message' => 'Lookbehinds are not supported in %s, which matches in linear time and never looks around. Match what it looks for too, and read the group after it, as "a(b)" for "(?<=a)b".',
            'subjects' => ['ab', 'aab', 'cb'],
        ];
        yield 'an option inside the pattern' => [
            'pattern' => '/(?i:a)b/', 'instead' => '/[aA]b/', 'group' => 0, 'targets' => ['javascript'],
            'message' => 'The inline flags (?i) cannot be carried into %s. Leave i out and write both cases where it holds, as "[aA]b" for "(?i:a)b".',
            'subjects' => ['Ab', 'ab', 'aB'],
        ];
        yield 'an item repeated too many times' => [
            'pattern' => '/^a{1001}/', 'instead' => '/^a{1000}a/', 'group' => 0, 'targets' => ['go'],
            'message' => '%s repeats an item 1000 times at most, the counts of the repeats it stands in multiplied. Write the repeat as two, as "a{1000}a{500}" for "a{1500}".',
            'subjects' => [str_repeat('a', 1000), str_repeat('a', 1001)],
        ];
    }

    /**
     * No pattern of the target says these: the refusal stops at the reason.
     */
    #[Test]
    #[DataProvider('provideConstructsWithNoOtherWay')]
    public function test_a_refusal_with_nothing_to_write_says_why_alone(string $pattern, string $target, string $message): void
    {
        $this->assertNotFalse(preg_match($pattern, ''));

        try {
            Regex::create()->transpile($pattern, $target);
            $this->fail('Transpiled '.$pattern.' to '.$target.'.');
        } catch (TranspileException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string, target: string, message: string}>
     */
    public static function provideConstructsWithNoOtherWay(): iterable
    {
        yield 'the whole pattern called inside itself' => ['pattern' => '/a(?R)?b/', 'target' => 'javascript', 'message' => 'Subroutine calls are not supported in JavaScript.'];
        yield 'a negative lookahead' => ['pattern' => '/a(?!b)/', 'target' => 'go', 'message' => 'Lookaheads are not supported in Go regexp, which matches in linear time and never looks around.'];
        yield 'a run before what reads the text behind' => ['pattern' => '/a++\B/', 'target' => 'go', 'message' => 'Possessive quantifiers are not supported in Go regexp, which never commits to what it matched: plain, this may stop earlier, where what follows reads the text before it.'];
        yield 'a run under U' => ['pattern' => '/a++a/U', 'target' => 'rust', 'message' => 'Possessive quantifiers are not supported in Rust regex, which never commits to what it matched: plain, this may find another match.'];
        // Nothing written for the run makes these run there.
        yield 'a run around a call to the whole pattern' => ['pattern' => '/\[(?:[^\[\]]|(?R))*+\]/', 'target' => 'go', 'message' => 'Subroutine calls are not supported in Go regexp.'];
        yield 'a run that gives back before a negative lookahead' => ['pattern' => '/a++a(?!b)/', 'target' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.'];
        yield 'a negative lookbehind' => ['pattern' => '/(?<!a)b/', 'target' => 'rust', 'message' => 'Lookbehinds are not supported in Rust regex, which matches in linear time and never looks around.'];
    }
}
