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

namespace PHPRegex\Tests\Unit;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What changed in which PCRE2 release is one table: a rule asks whether its
 * target has a behaviour, never whether it runs a release written by hand.
 */
final class PcreFeatureTest extends TestCase
{
    #[Test]
    public function test_every_feature_names_the_release_it_arrived_in(): void
    {
        foreach (PcreFeature::cases() as $feature) {
            $this->assertMatchesRegularExpression('/^10\.\d{2}$/', $feature->release(), $feature->name);
        }
    }

    #[Test]
    #[DataProvider('provideReleases')]
    public function test_a_target_has_a_feature_from_its_release_on(PcreFeature $feature, string $before, string $from): void
    {
        $this->assertFalse((new PcreTarget(80400, $before))->supports($feature));
        $this->assertTrue((new PcreTarget(80400, $from))->supports($feature));
    }

    /**
     * @return iterable<string, array{feature: PcreFeature, before: string, from: string}>
     */
    public static function provideReleases(): iterable
    {
        yield 'alphabetic assertion names' => ['feature' => PcreFeature::AlphabeticAssertionNames, 'before' => '10.32', 'from' => '10.33'];
        yield 'large open count as text' => ['feature' => PcreFeature::LargeOpenCountIsText, 'before' => '10.36', 'from' => '10.37'];
        yield 'script runs' => ['feature' => PcreFeature::ScriptRuns, 'before' => '10.32', 'from' => '10.33'];
        yield 'group names past ASCII' => ['feature' => PcreFeature::NonAsciiGroupNames, 'before' => '10.32', 'from' => '10.33'];
        yield 'bad escape in a class stays refused' => ['feature' => PcreFeature::BadEscapeInClassStaysRefused, 'before' => '10.32', 'from' => '10.33'];
        yield 'names read whole' => ['feature' => PcreFeature::NamesReadWhole, 'before' => '10.32', 'from' => '10.33'];
        yield 'repeated accept' => ['feature' => PcreFeature::QuantifiedAccept, 'before' => '10.33', 'from' => '10.34'];
        yield 'possessive repeat once' => ['feature' => PcreFeature::PossessiveRepeatOnceIsAtomic, 'before' => '10.33', 'from' => '10.34'];
        yield 'non-atomic assertion names' => ['feature' => PcreFeature::NonAtomicAssertionNames, 'before' => '10.33', 'from' => '10.34'];
        yield 'lookbehind in a lookahead measured' => ['feature' => PcreFeature::LookbehindInLookaheadMeasured, 'before' => '10.33', 'from' => '10.34'];
        // php:7.4.5 (10.33): the search of "/a.*+x/s" on 2,000 then 8,000
        // "a" and an "x" takes 0.68 then 10.7 ms with the JIT; php:7.4.10
        // (10.34), 0.02 then 0.08 ms.
        yield 'an asserted first byte the two cases share' => ['feature' => PcreFeature::AssertedFirstByteSharedByBothCases, 'before' => '10.33', 'from' => '10.34'];
        yield 'a run of any character moved in one step by the JIT' => ['feature' => PcreFeature::JitMovesAnyCharacterRunInOneStep, 'before' => '10.33', 'from' => '10.34'];
        yield 'DEFINE skipped in a lookbehind' => ['feature' => PcreFeature::DefineSkippedInLookbehind, 'before' => '10.34', 'from' => '10.35'];
        yield 'non-atomic assertion short syntax' => ['feature' => PcreFeature::NonAtomicAssertionShortSyntax, 'before' => '10.34', 'from' => '10.35'];
        // gcc:13, PCRE2 built with its JIT: "/(*napla:a)a/" runs in the JIT
        // of 10.35, not in that of 10.34.
        yield 'non-atomic assertions compiled by the JIT' => ['feature' => PcreFeature::JitCompilesNonAtomicAssertions, 'before' => '10.34', 'from' => '10.35'];
        yield 'overflowing backslash number as octal' => ['feature' => PcreFeature::OverflowingBackslashNumberIsOctal, 'before' => '10.36', 'from' => '10.37'];
        yield 'scan substring' => ['feature' => PcreFeature::ScanSubstring, 'before' => '10.44', 'from' => '10.45'];
        yield 'caseless case properties' => ['feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'before' => '10.44', 'from' => '10.45'];
        // gcc:13, PCRE2 built with its JIT: "/[^s]b/iu" finds nothing in "一b"
        // up to 10.39, and finds it from 10.40; the interpreter always does.
        yield 'all but a letter of three cases read right by the JIT' => ['feature' => PcreFeature::JitReadsAllButALetterOfThreeCases, 'before' => '10.39', 'from' => '10.40'];
        // php:8.1-cli (10.39): "/[Aa]{2}/" finds nothing in "aa";
        // php:8.2-cli (10.40) finds it.
        yield 'a repeated class of two cases looked for in either' => ['feature' => PcreFeature::RepeatedCasePairSoughtInEitherCase, 'before' => '10.39', 'from' => '10.40'];
        // php:8.3-cli (10.42): "/a?(?=a)[Aa]/" finds nothing in "a" and
        // "/(?=(?=\w)a)b?[Aa]/" finds it; php:8.4-cli (10.44), the other way
        // round. set_start_bits() has read lookaheads so from 10.43.
        yield 'a lookahead the study passes over' => ['feature' => PcreFeature::StudyPassesOverLookaheadBeforeCharacter, 'before' => '10.42', 'from' => '10.43'];
        // php:8.5-cli (10.44): "/(?=[^\x00-\x60b-\x{10FFFF}])b?[Aa]/u" finds
        // "a" in "a"; Debian's 10.46 finds nothing. 10.45, not measured,
        // is the release that rewrote how a class is compiled.
        yield 'a class of no character past ASCII read by the study' => ['feature' => PcreFeature::StudyReadsClassOfNoCharacterPastAscii, 'before' => '10.44', 'from' => '10.45'];
        yield 'asserted first character checked against the required one' => ['feature' => PcreFeature::AssertedFirstCharacterCheckedAgainstRequired, 'before' => '10.44', 'from' => '10.45'];
        // "/[\p{L}\p{Any}]/" on "1": php:8.4-cli (10.44) matches it, Debian's
        // 10.46 does not.
        yield 'any character beside another property' => ['feature' => PcreFeature::AnyAddsNothingBesideAProperty, 'before' => '10.44', 'from' => '10.45'];
        yield 'Unicode 16 tables' => ['feature' => PcreFeature::UnicodeSixteenTables, 'before' => '10.44', 'from' => '10.45'];
        // php:8.4-cli (10.44): "/(*napla:(*COMMIT))a/" makes PHP warn
        // "Allocation of JIT memory failed" under pcre.jit=1; 10.45 compiles
        // it with the JIT.
        yield 'cut verbs in a non-atomic assertion compiled by the JIT' => ['feature' => PcreFeature::JitCompilesCutVerbsInNonAtomicAssertions, 'before' => '10.44', 'from' => '10.45'];
        yield 'a lookbehind branch of several lengths after one of one length' => ['feature' => PcreFeature::LookbehindBranchReadAfterOneOfOneLength, 'before' => '10.45', 'from' => '10.46'];
        yield 'group list errors' => ['feature' => PcreFeature::GroupListErrors, 'before' => '10.46', 'from' => '10.47'];
        yield 'substring scan listing each group once' => ['feature' => PcreFeature::ScanSubstringListsEachGroupOnce, 'before' => '10.46', 'from' => '10.47'];
        yield 'offsets past the fault' => ['feature' => PcreFeature::ErrorOffsetPastTheFault, 'before' => '10.46', 'from' => '10.47'];
        yield 'branch count off the condition name' => ['feature' => PcreFeature::BranchCountErrorOffTheConditionName, 'before' => '10.46', 'from' => '10.47'];
        yield 'variable-length lookbehind' => ['feature' => PcreFeature::VariableLengthLookbehind, 'before' => '10.42', 'from' => '10.43'];
        yield 'long group names' => ['feature' => PcreFeature::LongGroupNames, 'before' => '10.43', 'from' => '10.44'];
        // php:8.3-cli (10.42): "/a(a)*+b/" writes "a" to group 1 on "aacab"
        // with the JIT; php:8.4-cli (10.44) leaves it unset.
        yield 'groups of a possessive repeat cleared at each start' => ['feature' => PcreFeature::PossessiveRepeatGroupsClearedEachStart, 'before' => '10.43', 'from' => '10.44'];
        // php:8.3-cli (10.42): an atomic group of "b*+..+" and an empty
        // branch, then "b", finds "b" in "bbaa" with the JIT; php:8.4-cli
        // (10.44) finds nothing.
        yield 'a branch an atomic group never tried taken by the JIT' => ['feature' => PcreFeature::JitGoesOnThroughABranchNotTried, 'before' => '10.34', 'from' => '10.35'];
        yield 'an atomic group left once a branch matched' => ['feature' => PcreFeature::AtomicGroupLeftOnceABranchMatched, 'before' => '10.43', 'from' => '10.44'];
        // php:8.3-cli (10.42): "/(?:19|1)\d+99/" finds nothing in "1999" with
        // the JIT; PHP 8.3 linked to 10.43 (alpine:3.21) finds "1999".
        yield 'a repeat tried from an earlier place' => ['feature' => PcreFeature::JitTriesARepeatFromAnEarlierPlace, 'before' => '10.42', 'from' => '10.43'];
        // The releases of PCRE2 from 10.35 to 10.40, as published: "/-?\w+a/"
        // finds nothing in "b ba" with the JIT; 10.41 finds "ba". PHP brought
        // the correction back into its 10.39 (8.1.25) and its 10.40 (8.2.12).
        yield 'a repeat tried past a short run' => ['feature' => PcreFeature::JitTriesARepeatPastAShortRun, 'before' => '10.40', 'from' => '10.41'];
        // The releases of PCRE2 from 10.32 to 10.49, as published, and
        // php:8.4-cli (10.44) find "1" with "\w*a(*PRUNE)a|." in "a1a", the
        // JIT on, where the interpreter finds nothing; 10.50 finds nothing.
        yield 'a repeat a verb gave up' => ['feature' => PcreFeature::JitTriesARepeatAVerbGaveUp, 'before' => '10.49', 'from' => '10.50'];
        // PCRE2 10.32 to 10.49 find nothing with "(aa|a){2,}+" in "aa", the
        // JIT on, and 10.50 finds "aa": its ChangeLog, item 107, says so.
        yield 'a capture counted possessively entered again' => ['feature' => PcreFeature::JitGoesBackIntoACountedCapture, 'before' => '10.49', 'from' => '10.50'];
        // PCRE2 10.44 and 10.45 built with their JIT from the sources in the
        // history of php-src: "/(?:ab|b)\w{2}/u" finds "baa" with the first,
        // and nothing with the second.
        yield 'a count kept past its alternative' => ['feature' => PcreFeature::JitKeepsACountPastItsAlternative, 'before' => '10.44', 'from' => '10.45'];
        // PCRE2 10.45 and 10.47 built with their JIT find nothing with
        // "abcd[ef]{0,2}|wxyz" in "wxyz"; 10.48 finds it, its scan_prefix()
        // counting from one again past a class the match may skip.
        yield 'a count let go past a class the match may skip' => ['feature' => PcreFeature::JitForgetsTheCountOfASkippedClass, 'before' => '10.47', 'from' => '10.48'];
        // php:8.3-cli (10.42): "/^\w$/u" does not match "\u{301}"; php:8.4-cli (10.44) does.
        yield 'marks and connectors in a word under UCP' => ['feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'before' => '10.42', 'from' => '10.43'];
        yield 'fullwidth hex digits under UCP' => ['feature' => PcreFeature::UcpHexDigitTakesFullwidthForms, 'before' => '10.42', 'from' => '10.43'];
        // php:8.3-cli (10.42): "/[[:print:]\s]/u" does not match "\n" with the
        // JIT, and does under "(*NO_JIT)"; php:8.5-cli (10.44) matches it.
        yield 'a printing class beside another under UCP' => ['feature' => PcreFeature::JitReadsPrintingClassesBesideAnother, 'before' => '10.42', 'from' => '10.43'];
        // pcre2_maketables.c: the case past 255 of a letter is cut to a byte
        // in 10.42, and left out in 10.43.
        yield 'a case past one byte left out of the tables' => ['feature' => PcreFeature::CasePastOneByteLeftOutOfTheTables, 'before' => '10.42', 'from' => '10.43'];
        // php:8.5-cli (10.44): "/(?aS)[\Sk]/iu" does not match "\u{100}";
        // 10.46 (trixie) does.
        yield 'a negated class kept to ASCII beside a member' => ['feature' => PcreFeature::NegatedAsciiClassHeldBesideAMember, 'before' => '10.44', 'from' => '10.45'];
        // Measured on 10.42 and 10.44, then on 10.45 to 10.50.
        yield 'a wide class the interpreter takes every byte for' => ['feature' => PcreFeature::WideClassMayTakeEveryByte, 'before' => '10.44', 'from' => '10.45'];
        yield 'extended class beside a lookbehind' => ['feature' => PcreFeature::ExtendedClassBesideLookbehindCompiles, 'before' => '10.47', 'from' => '10.48'];
        yield 'unclosed brace at the end' => ['feature' => PcreFeature::UnclosedBraceAtPatternEnd, 'before' => '10.47', 'from' => '10.48'];
        yield 'too large at the start' => ['feature' => PcreFeature::TooLargeAtPatternStart, 'before' => '10.46', 'from' => '10.47'];
        yield 'too large at a group end' => ['feature' => PcreFeature::TooLargeAtGroupEndReportedAtPatternEnd, 'before' => '10.47', 'from' => '10.48'];
        // pcre2test 10.49 makes "\P{L}+" possessive before "\P{N}" and
        // finds nothing in "!!"; 10.50 finds "!!".
        yield 'two refused properties of one kind sharing a character' => ['feature' => PcreFeature::RefusedPropertiesOfOneKindShareACharacter, 'before' => '10.49', 'from' => '10.50'];
        // pcre2test 10.49 counts groups 1 and 2 unset after "(?&r(2))" in
        // "/(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/" on "a"; 10.50 counts none.
        yield 'a group a call returns counted where it is set' => ['feature' => PcreFeature::ReturnedGroupsCountedWhereSet, 'before' => '10.49', 'from' => '10.50'];
        yield 'the JIT sizing a group a call returns' => ['feature' => PcreFeature::JitSizesAGroupACallReturns, 'before' => '10.49', 'from' => '10.50'];
        // pcre2test 10.49 finds "" with "/x(?R)a|a*/" on "xaa"; 10.50 "xaa".
        yield 'a repeat ending a pattern that calls itself kept as written' => ['feature' => PcreFeature::RepeatEndingAPatternThatCallsItselfKeptAsWritten, 'before' => '10.49', 'from' => '10.50'];
        // PHP linked to 10.49, the JIT on: "/(*NO_START_OPT)(?i)(a+)\1{2,}+\x00a/u"
        // gives no answer on "aaa\0a"; linked to 10.50 it matches.
        yield 'the JIT sizing a possessive reference range' => ['feature' => PcreFeature::JitSizesAPossessiveReferenceRange, 'before' => '10.49', 'from' => '10.50'];
    }

    /**
     * What a target answers depends on its release alone, never on the
     * targets asked before it: releases are walked up, then down, every
     * feature asked of each, and each answer held to the release it names.
     */
    #[Test]
    public function test_a_target_answers_for_its_own_release_whatever_was_asked_before(): void
    {
        $releases = array_map(static fn (int $minor): string => '10.'.$minor, range(30, 50));

        foreach ([$releases, array_reverse($releases)] as $walk) {
            foreach ($walk as $release) {
                $target = new PcreTarget(80400, $release);
                foreach (PcreFeature::cases() as $feature) {
                    $expected = version_compare($release, $feature->release(), '>=');
                    $this->assertSame($expected, $target->supports($feature), $release.' '.$feature->name);
                    $this->assertSame($expected, $target->pcreAtLeast($feature->release()), $release.' '.$feature->name);
                }
            }
        }
    }

    #[Test]
    public function test_a_target_answers_the_same_once_the_process_caches_are_emptied(): void
    {
        $older = new PcreTarget(80400, '10.44');
        $newer = new PcreTarget(80400, '10.45');
        $this->assertFalse($older->supports(PcreFeature::ScanSubstring));
        $this->assertTrue($newer->supports(PcreFeature::ScanSubstring));

        StaticCaches::clear();

        $this->assertTrue($newer->supports(PcreFeature::ScanSubstring));
        $this->assertFalse($older->supports(PcreFeature::ScanSubstring));
    }

    #[Test]
    public function test_a_malformed_release_is_still_refused_after_supports_answered(): void
    {
        $target = new PcreTarget(80400, '10.40');
        $target->supports(PcreFeature::ScanSubstring);

        $this->expectException(InvalidRegexOptionException::class);

        $target->pcreAtLeast('10.4');
    }

    /**
     * "10.4" is no release: read as 10.04, it would hold for every target.
     */
    #[Test]
    public function test_a_release_spelled_short_is_refused(): void
    {
        $this->expectException(InvalidRegexOptionException::class);

        (new PcreTarget(80400, '10.40'))->pcreAtLeast('10.4');
    }

    /**
     * No rule in the code names a release by hand, nor by a constant that
     * holds one: each asks for a feature. A table read by release is passed
     * the keys of it, and the one constant left is past every release.
     */
    #[Test]
    public function test_no_rule_names_a_release_by_hand(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src', \FilesystemIterator::SKIP_DOTS));
        $found = [];
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()
                && 0 < preg_match_all('/pcreAtLeast\(\s*(?:[\'"]|[A-Za-z_\\\\]+::(?!PAST_THE_NEWEST\))[A-Z_\d]+\s*\))/', (string) file_get_contents($file->getPathname()), $calls)) {
                $found[$file->getFilename()] = \count($calls[0]);
            }
        }

        $this->assertSame([], $found);
    }
}
