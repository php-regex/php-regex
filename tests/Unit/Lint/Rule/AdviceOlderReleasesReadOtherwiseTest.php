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

use PHPRegex\Linter\Rule\RedundantCharClassRule;
use PHPRegex\Linter\Rule\UnreachableBranchRule;
use PHPRegex\Linter\Rule\UselessIFlagRule;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a rule says is of no use may decide a match on a release that reads
 * the pattern without it otherwise: the advice is held back for a target of
 * that release, and given for the others.
 */
final class AdviceOlderReleasesReadOtherwiseTest extends TestCase
{
    use PcreGates;

    /**
     * From PCRE2 10.34 to 10.39 a class of the two cases of a letter
     * repeated twice or more has the letter looked for in the case written
     * first: "/[aA]{2}/" finds nothing in "AA". "i", or a member written
     * twice, has it found.
     */
    #[Test]
    #[DataProvider('provideAdviceToAClassOfTwoCases')]
    public function test_a_class_of_two_cases_is_not_advised_from_pcre2_10_34_to_10_39(string $pattern, string $advised, string $subject, string $rule): void
    {
        $runtime = PcreTarget::runtime();
        $misread = $runtime->pcreAtLeast('10.34') && !$runtime->pcreAtLeast('10.40');
        $this->assertSame([1, $misread ? 0 : 1], [preg_match($pattern, $subject), preg_match($advised, $subject)]);

        foreach (['10.33' => true, '10.34' => false, '10.39' => false, '10.40' => true, '10.50' => true] as $release => $said) {
            $this->assertSame($said, \in_array($rule, self::rulesOn($pattern, $release), true), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, advised: string, subject: string, rule: string}>
     */
    public static function provideAdviceToAClassOfTwoCases(): iterable
    {
        yield 'without i' => ['pattern' => '/[aA]{2}/i', 'advised' => '/[aA]{2}/', 'subject' => 'AA', 'rule' => UselessIFlagRule::ID];
        yield 'without i, from two on' => ['pattern' => '/\d[aA]{2,}/i', 'advised' => '/\d[aA]{2,}/', 'subject' => '1AA', 'rule' => UselessIFlagRule::ID];
        yield 'a member written twice' => ['pattern' => '/[aAa]{2}/', 'advised' => '/[aA]{2}/', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
        yield 'the other member written twice' => ['pattern' => '/[AaA]{2,3}/', 'advised' => '/[Aa]{2,3}/', 'subject' => 'aa', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written as a range of one' => ['pattern' => '/[a-aAa]{2}/', 'advised' => '/[a-aA]{2}/', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
        yield 'both members written twice' => ['pattern' => '/[aAaA]{2}/', 'advised' => '/[aA]{2}/', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
    }

    /**
     * Those releases read these as the others do.
     */
    #[Test]
    #[DataProvider('provideAdviceEveryReleaseReads')]
    public function test_advice_every_release_reads_alike_is_given(string $pattern, string $advised, string $subject, string $rule): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $subject), preg_match($advised, $subject)]);

        foreach (['10.33', '10.34', '10.39', '10.40', '10.50'] as $release) {
            $this->assertContains($rule, self::rulesOn($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, advised: string, subject: string, rule: string}>
     */
    public static function provideAdviceEveryReleaseReads(): iterable
    {
        yield 'without i, taken once' => ['pattern' => '/[aA]/i', 'advised' => '/[aA]/', 'subject' => 'A', 'rule' => UselessIFlagRule::ID];
        yield 'without i, from one on' => ['pattern' => '/[aA]+/i', 'advised' => '/[aA]+/', 'subject' => 'AA', 'rule' => UselessIFlagRule::ID];
        yield 'without i, in a group' => ['pattern' => '/(?:[aA]){2}/i', 'advised' => '/(?:[aA]){2}/', 'subject' => 'AA', 'rule' => UselessIFlagRule::ID];
        yield 'without i, two letters' => ['pattern' => '/[aAbB]{2}/i', 'advised' => '/[aAbB]{2}/', 'subject' => 'AB', 'rule' => UselessIFlagRule::ID];
        yield 'i set again in the pattern' => ['pattern' => '/(?i)[aA]{2}/i', 'advised' => '/(?i)[aA]{2}/', 'subject' => 'AA', 'rule' => UselessIFlagRule::ID];
        yield 'a member written twice, taken once' => ['pattern' => '/[aAa]/', 'advised' => '/[aA]/', 'subject' => 'A', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice beside a third' => ['pattern' => '/[aAba]{2}/', 'advised' => '/[aAb]{2}/', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice beside a type' => ['pattern' => '/[\daa]{2}/', 'advised' => '/[\da]{2}/', 'subject' => 'aa', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice beside a range' => ['pattern' => '/[a-caA]{2}/', 'advised' => '/[a-cA]{2}/', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
        yield 'a letter written twice alone' => ['pattern' => '/[aa]{2}/', 'advised' => '/[a]{2}/', 'subject' => 'aa', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice of a letter of three cases' => ['pattern' => '/[kKk]{2}/', 'advised' => '/[kK]{2}/', 'subject' => 'KK', 'rule' => RedundantCharClassRule::ID];
    }

    /**
     * Before PCRE2 10.44 the JIT may go on through a branch an atomic group
     * never tried, where a character repeated without an upper bound stands
     * in the group.
     */
    #[Test]
    #[DataProvider('provideBranchesOfAnAtomicGroupTheJitTakes')]
    public function test_a_branch_the_jit_goes_back_to_in_an_atomic_group_is_not_reported_before_pcre2_10_44(string $pattern, string $without, string $subject): void
    {
        if (self::runsTheJit()) {
            $this->assertSame([PcreTarget::runtime()->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched) ? 0 : 1, 0], [preg_match($pattern, $subject), preg_match($without, $subject)]);
        }

        foreach (['10.35' => false, '10.39' => false, '10.42' => false, '10.44' => true, '10.50' => true] as $release => $said) {
            $this->assertSame($said, \in_array(UnreachableBranchRule::ID, self::rulesOn($pattern, $release), true), $release);
        }

        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideBranchesOfAnAtomicGroupTheJitTakes(): iterable
    {
        yield 'the letter of the run' => ['pattern' => '/(?>b+|b)b/', 'without' => '/(?>b+)b/', 'subject' => 'bbb'];
        yield 'a letter of a wider run' => ['pattern' => '/(?>[ab]+|b)b/', 'without' => '/(?>[ab]+)b/', 'subject' => 'abb'];
        yield 'in a group of the atomic group' => ['pattern' => '/(?>(?:b+|b))b/', 'without' => '/(?>(?:b+))b/', 'subject' => 'bbb'];
        yield 'in a group taken once, possessive' => ['pattern' => '/(?:b+|b){1}+b/', 'without' => '/(?:b+){1}+b/', 'subject' => 'bbb'];
    }

    /**
     * No run stands in an atomic group around these branches, which every
     * release leaves out.
     */
    #[Test]
    #[DataProvider('provideBranchesNoReleaseTakes')]
    public function test_a_branch_no_release_takes_is_reported_on_each(string $pattern, string $without, string $subject): void
    {
        $this->assertSame(preg_match($without, $subject), preg_match($pattern, $subject));

        foreach (['10.35', '10.39', '10.42', '10.44', '10.50'] as $release) {
            $this->assertContains(UnreachableBranchRule::ID, self::rulesOn($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideBranchesNoReleaseTakes(): iterable
    {
        yield 'a run with an upper bound' => ['pattern' => '/(?>b{1,9}|b)b/', 'without' => '/(?>b{1,9})b/', 'subject' => 'bbb'];
        yield 'no atomic group' => ['pattern' => '/(?:b+|b)c/', 'without' => '/(?:b+)c/', 'subject' => 'bbc'];
        yield 'beside an atomic group with a run' => ['pattern' => '/(?>c+|)(?:b+|b)d/', 'without' => '/(?>c+|)(?:b+)d/', 'subject' => 'cbbd'];
    }

    /**
     * PCRE2 makes "\w+" possessive before "\p{Pc}" as if the two shared no
     * character, "_" being in both: the branch behind it takes "a_".
     */
    #[Test]
    #[DataProvider('provideBranchesBesideAProperty')]
    public function test_a_branch_taken_where_a_repeat_gives_nothing_back_beside_a_property_is_not_reported(string $pattern, string $without, string $subject): void
    {
        $this->assertSame([1, 0], [preg_match($pattern, $subject), preg_match($without, $subject)]);

        foreach (['10.35', '10.39', '10.42', '10.44', '10.50'] as $release) {
            $this->assertNotContains(UnreachableBranchRule::ID, self::rulesOn($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideBranchesBesideAProperty(): iterable
    {
        yield 'a letter' => ['pattern' => '/^(?:\w+|a)\p{Pc}$/u', 'without' => '/^\w+\p{Pc}$/u', 'subject' => 'a_'];
        yield 'any word character' => ['pattern' => '/^(?:\w+|\w)\p{Pc}$/u', 'without' => '/^\w+\p{Pc}$/u', 'subject' => 'a_'];
        yield 'two letters' => ['pattern' => '/^(?:\w+|ab)\p{Pc}$/u', 'without' => '/^\w+\p{Pc}$/u', 'subject' => 'ab_'];
    }

    /**
     * @return list<string> the rules that report something of the pattern for that release
     */
    private static function rulesOn(string $pattern, string $release): array
    {
        $rules = [];
        foreach (Regex::create(['cache' => null, 'pcre_version' => $release])->lint($pattern) as $violation) {
            $rules[] = $violation->id;
        }

        return $rules;
    }
}
