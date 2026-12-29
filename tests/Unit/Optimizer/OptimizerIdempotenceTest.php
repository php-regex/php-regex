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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What one call gives, the next gives back as it is, with no change to
 * report: the shapes a rewrite left for the call after it.
 */
final class OptimizerIdempotenceTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_output_optimized_again_is_unchanged(string $pattern, string $optimized, string $subject): void
    {
        $this->assertGreaterThan(0, preg_match_all($pattern, $subject, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE));
        $this->assertGreaterThan(0, preg_match_all($optimized, $subject, $rewritten, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE));
        $this->assertSame($matches, $rewritten);

        $regex = Regex::create(['cache' => null]);

        $once = $regex->optimize($pattern);
        $this->assertSame($optimized, $once->optimized);

        $twice = $regex->optimize($once->optimized);
        $this->assertSame($once->optimized, $twice->optimized);
        $this->assertSame([], $twice->changes);
    }

    /**
     * From 10.43 on PCRE2 skips spaces in the braces of a repeat.
     */
    #[Test]
    public function test_the_spaces_of_a_repeat_go_in_one_call(): void
    {
        [$pattern, $optimized] = ['/[^\S]{ 2 }/', '/\s{2}/'];
        if (PcreTarget::runtime()->pcreAtLeast('10.43')) {
            $this->assertSame([1, 0], [preg_match($pattern, " \t"), preg_match($pattern, ' ')]);
        }
        $this->assertSame([1, 0], [preg_match($optimized, " \t"), preg_match($optimized, ' ')]);

        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.44']);
        $this->assertSame([$optimized, $optimized], [$regex->optimize($pattern)->optimized, $regex->optimize($optimized)->optimized]);
        $this->requiresPcre2('10.43', $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, subject: string}>
     */
    public static function providePatterns(): iterable
    {
        // The branches become a class, the class a range, and the group
        // around one character goes, all in one pass.
        yield 'repeated branches of one letter' => ['pattern' => '/(?:a|b|c)*d/', 'optimized' => '/[a-c]*d/', 'subject' => 'xabcd'];
        yield 'branches of one letter' => ['pattern' => '/(?:a|b|c)d/', 'optimized' => '/[a-c]d/', 'subject' => 'xbd'];
        yield 'a group of one class' => ['pattern' => '/(?:[abc])+d/', 'optimized' => '/[a-c]+d/', 'subject' => 'xacbd'];
        // A capture keeps its group: factorizing "et" out would change $1.
        yield 'a capture of two words' => ['pattern' => '/^(get|set)/', 'optimized' => '/^(get|set)/', 'subject' => 'set'];
        // The group of an item taken once went on the second call alone.
        yield 'a word taken once' => ['pattern' => '/(?:ab){1}c/', 'optimized' => '/abc/', 'subject' => 'xabcab'];
        yield 'a word taken once, lazily' => ['pattern' => '/x(?:ab){1,1}?/', 'optimized' => '/xab/', 'subject' => 'axabab'];
        yield 'one taken once in another' => ['pattern' => '/(?:(?:ab){1}c){1}d/', 'optimized' => '/abcd/', 'subject' => 'xabcd'];
        yield 'one taken once in a repeat' => ['pattern' => '/(?:(?:ab){1}c)+d/', 'optimized' => '/(?:abc)+d/', 'subject' => 'abcabcd'];
        yield 'branches taken once' => ['pattern' => '/(?:ab|cd){1}e/', 'optimized' => '/(?:ab|cd)e/', 'subject' => 'xcde'];
        yield 'an option set in what is taken once' => ['pattern' => '/(?:(?i)a){1}a/', 'optimized' => '/(?:(?i)a)a/', 'subject' => 'aAa'];
        yield 'a letter that goes on a counted run, out of its group' => ['pattern' => '/a{2}(?:ab)c/', 'optimized' => '/a{3}bc/', 'subject' => 'aaaabc'];
        yield 'one before the run' => ['pattern' => '/(?:ba)a{2}/', 'optimized' => '/ba{3}/', 'subject' => 'abaaaa'];
        yield 'one in two groups' => ['pattern' => '/a{2}(?:a(?:b)c)d/', 'optimized' => '/a{3}bcd/', 'subject' => 'aaaabcd'];
        yield 'one beside an escape' => ['pattern' => '/a{2}(?:a\$)b/', 'optimized' => '/a{3}\$b/', 'subject' => 'aaaa$b'];
        yield 'a letter past ASCII under u' => ['pattern' => '/é{2}(?:éa)b/u', 'optimized' => '/é{3}ab/u', 'subject' => 'éééab'];
        yield 'digits written twice' => ['pattern' => '/[90-9]x/', 'optimized' => '/\dx/', 'subject' => 'a7x'];
        yield 'digits written twice, repeated' => ['pattern' => '/[0-9][00-9]{0,}x/', 'optimized' => '/\d+x/', 'subject' => 'a905x'];
        yield 'the same bound twice after a quoted run' => ['pattern' => '/(?:\Qa[\E[1\.]{2,2}[+][)]{2}){1}?/', 'optimized' => '/a\[[1.]{2}[+][)]{2}/', 'subject' => 'xa[1.+)))'];
        yield 'digits taken once after a backreference' => ['pattern' => '/(a)\\1(?:23){1}/', 'optimized' => '/(a)\\1(?:23)/', 'subject' => 'aa23'];
        // An empty group written between the two would say nothing less.
        yield 'a digit in a group after a backreference' => ['pattern' => '/(a)\\1(?:2)/', 'optimized' => '/(a)\\1(?:2)/', 'subject' => 'aa2'];
        yield 'a digit in a repeated group after a backreference' => ['pattern' => '/(a)\\1(?:2)+b/', 'optimized' => '/(a)\\1(?:2)+b/', 'subject' => 'aa22b'];
        yield 'a digit in two groups after a backreference' => ['pattern' => '/(a)\\1(?:(?:2)b)/', 'optimized' => '/(a)\\1(?:2b)/', 'subject' => 'aa2b'];
        yield 'a digit in a group after a backreference in a capture' => ['pattern' => '/(a)(?:(\\1(?:2)))b/', 'optimized' => '/(a)(\\1(?:2))b/', 'subject' => 'aa2b'];
        yield 'a class of one digit in a group after a backreference' => ['pattern' => '/(a)\\1(?:[2])b/', 'optimized' => '/(a)\\1[2]b/', 'subject' => 'aa2b'];
        yield 'a letter in a group after a backreference' => ['pattern' => '/(a)\\1(?:b)2/', 'optimized' => '/(a)\\1b2/', 'subject' => 'aab2'];
        yield 'a digit in a group after a backreference closed by a brace' => ['pattern' => '/(a)\\g{1}(?:2)/', 'optimized' => '/(a)\\g{1}2/', 'subject' => 'aa2'];
        // Sorted, the class would take a backslash: written again under its
        // new quantifier with that backslash, it was sorted the next time.
        yield 'a class left as written under a new quantifier' => ['pattern' => '/[>=<^~]{1,}x/', 'optimized' => '/[>=<^~]+x/', 'subject' => 'a>=~x'];
        yield 'one out of its group' => ['pattern' => '/(?:[>=<^~])+/', 'optimized' => '/[>=<^~]+/', 'subject' => 'a<^=b'];
        yield 'one of parentheses' => ['pattern' => '/[)(*^]{1,}/', 'optimized' => '/[)(*^]+/', 'subject' => 'a(*)b'];
        yield 'one beside backslashes that said nothing' => ['pattern' => '/[>=<^~]{1,}\-\-\-x/', 'optimized' => '/[>=<^~]+---x/', 'subject' => 'a>^---x'];
        yield 'a sign alone in a class, with a backslash' => ['pattern' => '/[\_]x/', 'optimized' => '/_x/', 'subject' => 'a_x'];
        yield 'a digit alone in a class, with a backslash' => ['pattern' => '/[\8]a/', 'optimized' => '/8a/', 'subject' => 'x8a'];
        yield 'one between characters, and a sign that stays in its class' => ['pattern' => '/a[\_]b[\-]c/', 'optimized' => '/a_b[-]c/', 'subject' => 'xa_b-c'];
        yield 'the end of a quote that quotes nothing, before a repeat taken once' => ['pattern' => '/\Eab{1}/', 'optimized' => '/ab/', 'subject' => 'xab'];
        yield 'branches after an item repeated no time, in a capture' => ['pattern' => '/(a{0}(?:a\d|ab))/', 'optimized' => '/(a\d|ab)/', 'subject' => 'xab'];
        yield 'branches after an item repeated no time, in a branch' => ['pattern' => '/x|a{0}(?:b\d|ab)/', 'optimized' => '/x|b\d|ab/', 'subject' => 'yab'];
        yield 'branches after an item repeated no time' => ['pattern' => '/a{0}(?:a|ab)/', 'optimized' => '/a|ab/', 'subject' => 'xab'];
        yield 'digits that go on out of the group of a word' => ['pattern' => '/^(?:FR\d\d)\d\d$/', 'optimized' => '/^FR\d{4}$/', 'subject' => 'FR2026'];
        yield 'three that go on in a repeat' => ['pattern' => '/(?:id:\d\d\d)\d+/', 'optimized' => '/id:\d{4,}/', 'subject' => 'xid:20261'];
        yield 'digits that go on into the group of a word' => ['pattern' => '/\d\d(?:\d\dab)/', 'optimized' => '/\d{4}ab/', 'subject' => 'x1234ab'];
        yield 'classes that go on out of the group of a word' => ['pattern' => '/(?:0x[a-f][a-f])[a-f][a-f]/', 'optimized' => '/0x[a-f]{4}/', 'subject' => '0xcafe'];
        yield 'groups that go on out of the group of a word' => ['pattern' => '/^(?:ab(?:\d|cd)(?:\d|cd))(?:\d|cd)(?:\d|cd)$/', 'optimized' => '/^ab(?:\d|cd){4}$/', 'subject' => 'ab1cd2cd'];
        yield 'digits in two groups' => ['pattern' => '/^(?:(?:FR\d\d)\d)\d$/', 'optimized' => '/^FR\d{4}$/', 'subject' => 'FR2026'];
        yield 'captures that go on out of the group of a word' => ['pattern' => '/^(?:\d\d\d\dx(\d)(\d))(\d)(\d)$/', 'optimized' => '/^\d{4}x(\d)(\d)(\d)(\d)$/', 'subject' => '1234x5678'];
        yield 'edges that go on out of the group of a word' => ['pattern' => '/^(?:\d\d\d\dx\b\b)\b\b-/', 'optimized' => '/^\d{4}x\b\b\b\b-/', 'subject' => '1234x-y'];
        yield 'a backslash that says nothing beside a repeat written shorter' => ['pattern' => '/(?:\%é+){1,}/', 'optimized' => '/(?:%é+)+/', 'subject' => 'x%éé%é'];
        yield 'a flag that goes, with a newline before the delimiter' => ['pattern' => "\n /\\d-/i", 'optimized' => "\n /\\d-/", 'subject' => '1-'];
        yield 'one with a newline after it' => ['pattern' => "/\\d-/im\n", 'optimized' => "/\\d-/\n", 'subject' => '1-'];
        yield 'branches read again and written as they stood, with a newline before them' => ['pattern' => "\n /(?:ftp|https?|feed):\\/\\//xi", 'optimized' => "\n /(?:ftp|https?|feed):\\/\\//xi", 'subject' => 'https://a'];
        yield 'the edges of a word, each in a group' => ['pattern' => '/(?:[[:<:]])foo(?:[[:>:]])/', 'optimized' => '/[[:<:]]foo[[:>:]]/', 'subject' => 'a foo.'];
        yield 'one that loses its own' => ['pattern' => '/[\>=<^~]{1,}x/', 'optimized' => '/[>=<^~]+x/', 'subject' => 'a>~x'];
    }
}
