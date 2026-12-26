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

use PHPRegex\Linter\Rule\DuplicateDisjunctionRule;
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
        // Once a character itself, the class is where the match starts, and
        // the letter of the repeat is looked for past it.
        yield 'a member written twice before a repeat of the two cases' => ['pattern' => '/[aAa][Aa]{2}/', 'advised' => '/[aA][Aa]{2}/', 'subject' => 'Aaa', 'rule' => RedundantCharClassRule::ID];
        yield 'a letter written twice before such a repeat' => ['pattern' => '/[aa][aA]{2}/', 'advised' => '/[a][aA]{2}/', 'subject' => 'aAA', 'rule' => RedundantCharClassRule::ID];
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
        yield 'a member written twice under i' => ['pattern' => '/[aAa]{2}/i', 'advised' => '/[aA]{2}/i', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice under an option' => ['pattern' => '/(?i)[aAa]{2}/', 'advised' => '/(?i)[aA]{2}/', 'subject' => 'AA', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice before a group of the two cases' => ['pattern' => '/[aAa](?:[Aa]){2}/', 'advised' => '/[aA](?:[Aa]){2}/', 'subject' => 'Aaa', 'rule' => RedundantCharClassRule::ID];
        yield 'a member written twice of a letter of three cases' => ['pattern' => '/[kKk]{2}/', 'advised' => '/[kK]{2}/', 'subject' => 'KK', 'rule' => RedundantCharClassRule::ID];
    }

    /**
     * PCRE2 starts a match at the letter a lookahead asserts and looks for
     * the one it requires past it. It takes that letter from "[a]", and from
     * "[aa]" only for the last one: written once, the class loses the match
     * where the two are one character.
     *
     * @param list<string> $said the releases that read the two alike, of those asked
     */
    #[Test]
    #[DataProvider('provideAClassALookaheadAsserts')]
    public function test_a_class_whose_letter_a_lookahead_asserts_is_not_advised_where_it_loses_the_match(string $pattern, string $advised, array $said): void
    {
        $runtime = PcreTarget::runtime();
        $alike = match (true) {
            $runtime->pcreAtLeast('10.45') => \in_array('10.50', $said, true),
            $runtime->pcreAtLeast('10.34') => \in_array('10.44', $said, true),
            default => \in_array('10.33', $said, true),
        };
        $this->assertSame([1, $alike ? 1 : 0], [preg_match($pattern, 'a'), preg_match($advised, 'a')]);

        foreach (['10.33', '10.35', '10.42', '10.44', '10.50'] as $release) {
            $this->assertSame(\in_array($release, $said, true), \in_array(RedundantCharClassRule::ID, self::rulesOn($pattern, $release), true), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, advised: string, said: list<string>}>
     */
    public static function provideAClassALookaheadAsserts(): iterable
    {
        yield 'the letter in the other case, on every release' => ['pattern' => '/(?=[aa])b?A/i', 'advised' => '/(?=[a])b?A/i', 'said' => []];
        yield 'the letter as written, before 10.45' => ['pattern' => '/(?=[aa])b?a/', 'advised' => '/(?=[a])b?a/', 'said' => ['10.50']];
        yield 'the two cases, from 10.34' => ['pattern' => '/(?=[aAa])b?[Aa]/', 'advised' => '/(?=[aA])b?[Aa]/', 'said' => ['10.33']];
        yield 'no lookahead' => ['pattern' => '/[aa]b?A?/i', 'advised' => '/[a]b?A?/i', 'said' => ['10.33', '10.35', '10.42', '10.44', '10.50']];
        yield 'two letters asserted' => ['pattern' => '/(?=[aab])b?A/i', 'advised' => '/(?=[ab])b?A/i', 'said' => ['10.33', '10.35', '10.42', '10.44', '10.50']];
    }

    /**
     * From PCRE2 10.35 to 10.43 the JIT may go on through a branch an
     * atomic group never tried, where a character repeated without an upper
     * bound stands in the group: it takes a match by a branch in the group
     * or before it. Up to 10.34 it does not.
     */
    #[Test]
    #[DataProvider('provideBranchesTheJitTakesBesideAnAtomicGroup')]
    public function test_a_branch_the_jit_takes_beside_an_atomic_group_is_not_reported_from_pcre2_10_35_to_10_43(string $pattern, string $without, string $subject, string $rule = UnreachableBranchRule::ID): void
    {
        $runtime = PcreTarget::runtime();
        if (self::runsTheJit()) {
            $goesBack = $runtime->supports(PcreFeature::JitGoesOnThroughABranchNotTried) && !$runtime->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched);
            $this->assertSame([$goesBack ? 1 : 0, 0], [preg_match($pattern, $subject), preg_match($without, $subject)]);
        }

        foreach (['10.32' => true, '10.33' => true, '10.34' => true, '10.35' => false, '10.39' => false, '10.42' => false, '10.44' => true, '10.50' => true] as $release => $said) {
            $this->assertSame($said, \in_array($rule, self::rulesOn($pattern, $release), true), $release);
        }

        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, rule?: string}>
     */
    public static function provideBranchesTheJitTakesBesideAnAtomicGroup(): iterable
    {
        yield 'the letter of the run' => ['pattern' => '/(?>b+|b)b/', 'without' => '/(?>b+)b/', 'subject' => 'bbb'];
        yield 'a letter of a wider run' => ['pattern' => '/(?>[ab]+|b)b/', 'without' => '/(?>[ab]+)b/', 'subject' => 'abb'];
        yield 'in a group of the atomic group' => ['pattern' => '/(?>(?:b+|b))b/', 'without' => '/(?>(?:b+))b/', 'subject' => 'bbb'];
        yield 'in a group taken once, possessive' => ['pattern' => '/(?:b+|b){1}+b/', 'without' => '/(?:b+){1}+b/', 'subject' => 'bbb'];
        yield 'before the atomic group' => ['pattern' => '/(?:.|b)(?>a+|)a/', 'without' => '/(?:.)(?>a+|)a/', 'subject' => 'ba'];
        yield 'written twice before the atomic group' => ['pattern' => '/(?:a|a)(?>b+|)b/', 'without' => '/(?:a)(?>b+|)b/', 'subject' => 'ab', 'rule' => DuplicateDisjunctionRule::ID];
    }

    /**
     * No run stands in an atomic group of these patterns, and every release
     * leaves the branch out.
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
        yield 'before an atomic group whose repeat has an upper bound' => ['pattern' => '/(?:.|b)(?>a{1,9}|)a/', 'without' => '/(?:.)(?>a{1,9}|)a/', 'subject' => 'ba'];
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
