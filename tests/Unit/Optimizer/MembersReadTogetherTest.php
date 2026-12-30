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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the members of a class match together, as the PCRE2 of the target
 * reads them: its tables of Unicode, which know fewer letters in an older
 * release, and the classes it misreads beside others.
 */
final class MembersReadTogetherTest extends TestCase
{
    use JitReadings;
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * "\u{A7DC}" is a letter from Unicode 16 on, which PCRE2 reads from
     * 10.45: before, "\w" does not hold it, and the class that names it does.
     */
    #[Test]
    #[DataProvider('provideClassesOfALateLetter')]
    public function test_a_character_the_target_may_not_know_stays(string $pattern, string $shorter): void
    {
        $known = PcreTarget::runtime()->supports(PcreFeature::UnicodeSixteenTables);
        $this->assertSame(1, preg_match($pattern, "\u{A7DC}"));
        $this->assertSame($known ? 1 : 0, preg_match($shorter, "\u{A7DC}"));

        $this->assertSame($pattern, self::optimized($pattern, '10.42'));
        $this->assertSame($pattern, self::optimized($pattern, '10.44'));
        $this->assertSame($known ? $shorter : $pattern, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string}>
     */
    public static function provideClassesOfALateLetter(): iterable
    {
        yield 'beside a word character, by its number' => ['pattern' => '/^[\w\x{A7DC}]+$/u', 'shorter' => '/^\w+$/u'];
        yield 'beside every letter, as itself' => ['pattern' => "/^[\\p{L}\u{A7DC}]+\$/u", 'shorter' => '/^\p{L}+$/u'];
        yield 'beside every capital' => ['pattern' => '/^[a-z\p{Lu}\x{A7DC}]+$/u', 'shorter' => '/^[a-z\p{Lu}]+$/u'];
        yield 'beside every letter and digit' => ['pattern' => '/^[[:alnum:]\x{A7DC}-]+$/u', 'shorter' => '/^[[:alnum:]-]+$/u'];
    }

    /**
     * From Unicode 16 on the letters of a script take the middle dot of
     * Catalan with them, and more properties hold what others do: PCRE2 reads
     * it from 10.45, and an older target leaves out what the class names.
     */
    #[Test]
    #[DataProvider('provideMembersHeldFromUnicodeSixteen')]
    public function test_a_member_the_target_holds_in_no_other_stays(string $pattern, string $shorter, string $subject): void
    {
        $known = PcreTarget::runtime()->supports(PcreFeature::UnicodeSixteenTables);
        $isRead = PcreTarget::runtime()->pcreAtLeast('10.40');
        if ($isRead) {
            $this->assertSame([1, 0], [preg_match($pattern, $subject), preg_match($pattern, '+')]);
            $this->assertSame([$known ? 1 : 0, 0], [preg_match($shorter, $subject), preg_match($shorter, '+')]);
        }

        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            foreach (['10.40', '10.42', '10.44'] as $release) {
                $this->assertSame($pattern, (new Optimizer(self::parser($release)))->optimize($pattern, $options)->optimized, $release);
            }
            if ($isRead) {
                $this->assertSame($known ? $shorter : $pattern, (new Optimizer())->optimize($pattern, $options)->optimized);
            }
        }

        $this->requiresPcre2('10.40', $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideMembersHeldFromUnicodeSixteen(): iterable
    {
        yield 'the middle dot beside Latin' => ['pattern' => '/^[\p{Latin}·]+$/u', 'shorter' => '/^\p{Latin}+$/u', 'subject' => 'col·lecció'];
        yield 'the middle dot by its number, beside Greek' => ['pattern' => '/^[\p{Greek}\x{B7}-]+$/u', 'shorter' => '/^[\p{Greek}-]+$/u', 'subject' => 'α·β'];
        yield 'a letter that took a capital' => ['pattern' => '/^[\p{Changes_When_Uppercased}ƛ-]+$/u', 'shorter' => '/^[\p{Changes_When_Uppercased}-]+$/u', 'subject' => 'aƛ'];
        yield 'the joiners beside what goes on a name' => ['pattern' => '/^[\p{ID_Continue}\p{Join_Control}]+$/u', 'shorter' => '/^\p{ID_Continue}+$/u', 'subject' => "a\u{200D}b"];
        yield 'the middle dot, a byte at a time' => ['pattern' => '/^[\p{Latin}\xB7]$/', 'shorter' => '/^\p{Latin}$/', 'subject' => "\xB7"];
    }

    /**
     * Without "u" a member may hold no byte. A class keeps one of those that
     * hold none: with none left, "[^]a[bc]" is one class of six characters.
     */
    #[Test]
    #[DataProvider('provideClassesOfMembersThatHoldNoByte')]
    public function test_a_class_of_members_that_hold_no_byte_keeps_one(string $pattern, string $shorter, string $matched, string $refused): void
    {
        $this->assertSame([1, 0], [preg_match($pattern, $matched), preg_match($pattern, $refused)]);
        $this->assertSame([1, 0], [preg_match($shorter, $matched), preg_match($shorter, $refused)]);

        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $this->assertSame($shorter, (new Optimizer())->optimize($pattern, $options)->optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, matched: string, refused: string}>
     */
    public static function provideClassesOfMembersThatHoldNoByte(): iterable
    {
        yield 'all but two scripts' => ['pattern' => '/[^\p{Cyrillic}\p{Arabic}]a[bc]/', 'shorter' => '/\P{Cyrillic}a[bc]/', 'matched' => 'xab', 'refused' => 'xb'];
        yield 'two scripts' => ['pattern' => '/^[\p{Cyrillic}\p{Arabic}]?a/', 'shorter' => '/^\p{Cyrillic}?a/', 'matched' => 'a', 'refused' => 'xa'];
        yield 'one of them, beside a letter' => ['pattern' => '/[^\p{Cyrillic}y]a[bc]/', 'shorter' => '/[^y]a[bc]/', 'matched' => 'xab', 'refused' => 'yab'];
    }

    /**
     * The JIT up to 10.39 reads "[^s]" under "iu" without the characters of
     * three and four bytes, and so all but the micro sign and most Greek
     * letters of three cases. It reads "[^sS]" and "[^ss]" right.
     */
    #[Test]
    #[DataProvider('provideAllButALetterOfThreeCases')]
    public function test_all_but_a_letter_of_three_cases_stays_as_written(string $pattern, string $shorter): void
    {
        foreach (['一b' => 1, "\u{1F600}b" => 1, 'sb' => 0] as $subject => $found) {
            $this->assertSame([$found, $found], [preg_match($pattern, $subject), preg_match(PcreInterpreter::pattern($shorter), $subject)], $subject);
            if (self::runsTheJit()) {
                $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.40') ? $found : 0, preg_match($shorter, $subject), 'PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            foreach (['10.33' => $pattern, '10.39' => $pattern, '10.40' => $shorter] as $release => $expected) {
                $this->assertSame($expected, (new Optimizer(self::parser($release)))->optimize($pattern, $options)->optimized, $release);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string}>
     */
    public static function provideAllButALetterOfThreeCases(): iterable
    {
        yield 'the two cases of s' => ['pattern' => '/^[^sS]b/iu', 'shorter' => '/^[^s]b/iu'];
        yield 'the capital first' => ['pattern' => '/^[^Ss]b/iu', 'shorter' => '/^[^S]b/iu'];
        yield 's written again' => ['pattern' => '/^[^ss]b/iu', 'shorter' => '/^[^s]b/iu'];
        yield 'under an i of its own' => ['pattern' => '/^(?i:[^ss])b/u', 'shorter' => '/^(?i:[^s])b/u'];
    }

    /**
     * Any other class of all but one letter is read right by every release.
     */
    #[Test]
    #[DataProvider('provideAllButOneLetter')]
    public function test_all_but_a_letter_every_release_reads_right_is_written_once(string $pattern, string $shorter, string $matched, string $refused): void
    {
        foreach ([$matched => 1, $refused => 0] as $subject => $found) {
            $this->assertSame([$found, $found], [preg_match($pattern, $subject), preg_match($shorter, $subject)], $subject);
        }

        foreach (['10.33', '10.39', '10.40'] as $release) {
            $this->assertSame($shorter, self::optimized($pattern, $release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, matched: string, refused: string}>
     */
    public static function provideAllButOneLetter(): iterable
    {
        yield 'k, whose third case is a sign' => ['pattern' => '/^[^kK]b/iu', 'shorter' => '/^[^k]b/iu', 'matched' => '一b', 'refused' => 'kb'];
        yield 'a letter of two cases' => ['pattern' => '/^[^aA]b/iu', 'shorter' => '/^[^a]b/iu', 'matched' => '一b', 'refused' => 'Ab'];
        yield 's without its third case' => ['pattern' => '/^[^sS]b/i', 'shorter' => '/^[^s]b/i', 'matched' => 'xb', 'refused' => 'sb'];
        yield 's in one case' => ['pattern' => '/^[^ss]b/u', 'shorter' => '/^[^s]b/u', 'matched' => '一b', 'refused' => 'sb'];
    }

    /**
     * "\w" takes the marks that combine and the connectors from 10.43 on.
     */
    #[Test]
    #[DataProvider('provideMembersAWordCharacterTakesLater')]
    public function test_a_property_goes_where_the_target_holds_it_in_another(string $pattern, string $shorter, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors) ? 1 : 0, preg_match($shorter, $subject));

        $this->assertSame($pattern, self::optimized($pattern, '10.42'));
        $this->assertSame($shorter, self::optimized($pattern, '10.43'));
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideMembersAWordCharacterTakesLater(): iterable
    {
        yield 'the marks beside a type' => ['pattern' => '/^[\w\p{Mn}]+$/u', 'shorter' => '/^\w+$/u', 'subject' => "e\u{300}"];
        yield 'the connectors beside a property' => ['pattern' => '/^[\p{Xwd}\p{Pc}-]+$/u', 'shorter' => '/^[\p{Xwd}-]+$/u', 'subject' => "a\u{203F}b"];
    }

    /**
     * A letter every release reads as one goes for each of them. What a
     * script holds is not told across 10.40, from which its name takes the
     * script extensions: the letter stays.
     */
    #[Test]
    #[DataProvider('provideClassesOfAnOldLetter')]
    public function test_a_letter_every_release_knows_goes(string $pattern, string $shorter, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($shorter, $subject));
        $this->assertSame([0, 0], [preg_match($pattern, '+'), preg_match($shorter, '+')]);
        // The letters every release holds in its tables, and the Kelvin sign.
        foreach ([...range(0, 0x24F), 0x212A] as $codePoint) {
            $character = (string) mb_chr($codePoint, 'UTF-8');
            $this->assertSame(preg_match($pattern, $character), preg_match($shorter, $character), \sprintf('%s and %s on U+%04X.', $pattern, $shorter, $codePoint));
        }

        $isTold = !str_contains($pattern, '\p{Latin}') || PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames);
        foreach (['10.40', '10.42', '10.50'] as $release) {
            $this->assertSame($isTold ? $shorter : $pattern, self::optimized($pattern, $release), $release);
        }

        $this->assertSame($shorter, self::optimized($pattern, PcreTarget::runtime()->pcreVersion));
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideClassesOfAnOldLetter(): iterable
    {
        yield 'a letter of Latin-1' => ['pattern' => '/^[\wé-]+$/u', 'shorter' => '/^[\w-]+$/u', 'subject' => 'é-'];
        yield 'letters of Latin Extended' => ['pattern' => '/^[\p{L}Ā-ſ-]+$/u', 'shorter' => '/^[\p{L}-]+$/u', 'subject' => 'œĀ-'];
        yield 'a letter beside its script' => ['pattern' => '/^[\p{Latin}é-]+$/u', 'shorter' => '/^[\p{Latin}-]+$/u', 'subject' => 'é-'];
        yield 'letters of ASCII beside their script' => ['pattern' => '/^[a-z\p{Latin}-]+$/u', 'shorter' => '/^[\p{Latin}-]+$/u', 'subject' => 'az-'];
        yield 'digits beside every number' => ['pattern' => '/^[\d\p{N}-]+$/u', 'shorter' => '/^[\p{N}-]+$/u', 'subject' => '1½-'];
        yield 'a letter whose other case is the Kelvin sign' => ['pattern' => '/^[\wk-]+$/iu', 'shorter' => '/^[\w-]+$/u', 'subject' => "K\u{212A}-"];
    }

    /**
     * With Unicode's properties, PCRE2 before 10.43 misreads "[:print:]"
     * beside another class, or a character past U+00FF, under the JIT: what
     * stands apart is not made one class.
     */
    #[Test]
    #[DataProvider('provideAlternativesMisreadTogether')]
    public function test_classes_misread_together_stay_alternatives(string $pattern, string $merged, string $subject): void
    {
        $misread = self::runsTheJit() && !PcreTarget::runtime()->supports(PcreFeature::JitReadsPrintingClassesBesideAnother);
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame($misread ? 0 : 1, preg_match($merged, $subject));

        $this->assertSame($pattern, self::optimized($pattern, '10.42'));
        // The check of a rewrite asks the engine at hand what a class holds.
        $this->assertSame($merged, (new Optimizer(self::parser('10.43')))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: !$misread))->optimized);
        // The option that takes out what says nothing has no part in it.
        $this->assertSame($pattern, (new Optimizer(self::parser('10.42')))->optimize($pattern, new OptimizerOptions(simplify: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, merged: string, subject: string}>
     */
    public static function provideAlternativesMisreadTogether(): iterable
    {
        yield 'two classes' => ['pattern' => '/^(?:[[:print:]]|[[:space:]^2])$/u', 'merged' => '/^[[:print:][:space:]]$/u', 'subject' => "\t"];
        yield 'a class and a type' => ['pattern' => '/^(?:[[:graph:]]|[\s\x00])$/u', 'merged' => '/^[[:graph:]\s\x00]$/u', 'subject' => "\t"];
        yield 'a class of all but, and a letter past Latin-1' => ['pattern' => '/^(?:[[:^print:]]|Ω)$/u', 'merged' => '/^[[:^print:]Ω]$/u', 'subject' => 'Ω'];
        yield 'a class of all but, and a range past Latin-1' => ['pattern' => '/^(?:[[:^graph:]]|[€-₮])$/u', 'merged' => '/^[[:^graph:]€-₮]$/u', 'subject' => '€'];
        yield 'a class and a character no table knows' => ['pattern' => '/^(?:[[:graph:]]|\x{378})$/u', 'merged' => '/^[[:graph:]\x{378}]$/u', 'subject' => "\u{378}"];
        yield 'a class of all but, and a letter whose other case is past Latin-1' => ['pattern' => '/^(?:[[:^print:]]|[k!])$/iu', 'merged' => '/^[[:^print:]k!]$/iu', 'subject' => "\u{212A}"];
    }

    /**
     * "[:^ascii:]" and "[:^xdigit:]" are kept to ASCII whatever says what a
     * character is: beside "[:ascii:]" or "[:xdigit:]", PCRE2 loses every
     * character past U+00FF, before 10.45 for the first and before 10.43 for
     * the second.
     */
    #[Test]
    #[DataProvider('provideClassesOfAsciiAlone')]
    public function test_a_member_beside_two_classes_of_ascii_stays(string $pattern, string $shorter, string $readSince): void
    {
        $this->assertSame(1, preg_match($pattern, 'Ā'));
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast($readSince) ? 1 : 0, preg_match($shorter, 'Ā'), 'PCRE2 '.\PCRE_VERSION);

        $unchecked = new OptimizerOptions(verifyWithAutomata: false);
        foreach (['10.42', '10.44'] as $release) {
            $this->assertSame($pattern, (new Optimizer(self::parser($release)))->optimize($pattern, $unchecked)->optimized, $release);
        }
        $this->assertSame($shorter, (new Optimizer(self::parser('10.45')))->optimize($pattern, $unchecked)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, readSince: string}>
     */
    public static function provideClassesOfAsciiAlone(): iterable
    {
        yield 'every character of ASCII and every other' => ['pattern' => '/^[Ā[:^ascii:][:ascii:]]$/u', 'shorter' => '/^[[:^ascii:][:ascii:]]$/u', 'readSince' => '10.45'];
        yield 'hexadecimal digits and all but them' => ['pattern' => '/^[Ā[:^xdigit:][:xdigit:]]$/u', 'shorter' => '/^[[:^xdigit:][:xdigit:]]$/u', 'readSince' => '10.43'];
    }

    /**
     * The same class made of two branches.
     */
    #[Test]
    public function test_two_classes_of_ascii_stay_branches(): void
    {
        $this->assertSame(1, preg_match('/^(?:[[:^ascii:]]|[[:ascii:]é])$/u', 'Ω'));
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, preg_match('/^[[:^ascii:][:ascii:]é]$/u', 'Ω'));

        $unchecked = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertSame('/^(?:[[:^ascii:]]|[[:ascii:]é])$/u', (new Optimizer(self::parser('10.44')))->optimize('/^(?:[[:^ascii:]]|[[:ascii:]é])$/u', $unchecked)->optimized);
        $this->assertSame('/^[[:^ascii:][:ascii:]é]$/u', (new Optimizer(self::parser('10.45')))->optimize('/^(?:[[:^ascii:]]|[[:ascii:]é])$/u', $unchecked)->optimized);
    }

    /**
     * "\p{Any}" beside another property is dropped by PCRE2 from 10.45 on
     * without u: "[\p{L}\p{Any}]" is read as "[\p{L}]", which says less than
     * "\p{Any}" does.
     */
    #[Test]
    public function test_any_character_beside_a_property_stays(): void
    {
        if (self::runsAReleaseRead()) {
            $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::AnyAddsNothingBesideAProperty) ? 0 : 1, preg_match('/[\p{L}\p{Any}]/', '1'));
        }
        $this->assertSame(1, preg_match('/\p{Any}/', '1'));

        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $this->assertSame('/[\p{L}\p{Any}]/', (new Optimizer(self::parser('10.45')))->optimize('/[\p{L}\p{Any}]/', $options)->optimized);
        }

        // Where the target reads the two together, the check of the result
        // still asks the running engine.
        $unchecked = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertSame('/\p{Any}/', (new Optimizer(self::parser('10.44')))->optimize('/[\p{L}\p{Any}]/', $unchecked)->optimized);
    }

    /**
     * Under "(*UCP)" a type and a POSIX class are properties to PCRE2, which
     * drops "\p{Any}" beside one from 10.45 on.
     */
    #[Test]
    #[DataProvider('provideMembersReadAsProperties')]
    public function test_any_character_beside_a_type_read_by_its_property_stays(string $member): void
    {
        $pattern = '/(*UCP)['.$member.'\p{Any}]/';
        if (self::runsAReleaseRead()) {
            $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::AnyAddsNothingBesideAProperty) ? 0 : 1, preg_match($pattern, '%'));
        }
        $this->assertSame(1, preg_match('/(*UCP)\p{Any}/', '%'));

        $unchecked = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertSame($pattern, (new Optimizer(self::parser('10.45')))->optimize($pattern, $unchecked)->optimized);
        // Without "(*UCP)" the member is of ASCII, and no property.
        $this->assertSame(1, preg_match('/['.$member.'\p{Any}]/', '%'));
        $this->assertSame('/\p{Any}/', (new Optimizer(self::parser('10.45')))->optimize('/['.$member.'\p{Any}]/', $unchecked)->optimized);
    }

    /**
     * @return iterable<string, array{member: string}>
     */
    public static function provideMembersReadAsProperties(): iterable
    {
        yield 'a space' => ['member' => '\s'];
        yield 'a word character' => ['member' => '\w'];
        yield 'a letter' => ['member' => '[:alpha:]'];
    }

    /**
     * The JIT of PCRE2 10.43 and 10.44 matches nothing with a class that
     * holds "\P{Any}" and a character.
     */
    #[Test]
    #[DataProvider('provideClassesOfNoCharacter')]
    public function test_no_character_beside_a_member_stays(string $pattern, string $shorter, string $subject): void
    {
        $this->assertSame(1, preg_match($shorter, $subject));
        $this->assertSame(1, preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject));
        if (self::runsTheJit()) {
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43') && !PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, preg_match($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach ([new OptimizerOptions(), new OptimizerOptions(verifyWithAutomata: false)] as $options) {
            $this->assertSame($pattern, (new Optimizer(self::parser('10.44')))->optimize($pattern, $options)->optimized);
        }
        $this->assertSame($shorter, (new Optimizer(self::parser('10.45')))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string}>
     */
    public static function provideClassesOfNoCharacter(): iterable
    {
        yield 'a digit' => ['pattern' => '/^[\P{Any}0]$/', 'shorter' => '/^0$/', 'subject' => '0'];
        yield 'a type, under u' => ['pattern' => '/^[\p{^Any}a]$/u', 'shorter' => '/^a$/u', 'subject' => 'a'];
        yield 'two branches' => ['pattern' => '/^(?:\t|[\P{Any}!])$/', 'shorter' => '/^[\t!]$/', 'subject' => '!'];
    }

    /**
     * A member that 10.44 loses nothing beside goes: with the JIT turned off
     * for the one, with no other POSIX class for the second.
     */
    #[Test]
    #[DataProvider('provideMembersReadTogetherByThatRelease')]
    public function test_a_member_that_changes_nothing_goes(string $pattern, string $shorter, string $matched, string $refused): void
    {
        foreach ([$matched => 1, $refused => 0] as $subject => $found) {
            $this->assertSame([$found, $found], [preg_match($pattern, (string) $subject), preg_match($shorter, (string) $subject)], (string) $subject);
        }

        $this->assertSame($shorter, (new Optimizer(self::parser('10.44')))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, matched: string, refused: string}>
     */
    public static function provideMembersReadTogetherByThatRelease(): iterable
    {
        yield 'no character, without the JIT' => ['pattern' => '/(*NO_JIT)^[\P{Any}0]$/', 'shorter' => '/(*NO_JIT)^0$/', 'matched' => '0', 'refused' => '1'];
        yield 'a character past ASCII, beside one class of them' => ['pattern' => '/[[:^ascii:]\x{100}]/u', 'shorter' => '/[[:^ascii:]]/u', 'matched' => 'Ā', 'refused' => 'a'];
    }

    /**
     * What the others of a class hold is added up once for all of them, and
     * not once for each.
     */
    #[Test]
    public function test_a_class_of_dozens_of_properties_is_read_in_one_pass(): void
    {
        $scripts = ['Latin', 'Greek', 'Cyrillic', 'Hebrew', 'Arabic', 'Thai', 'Lao', 'Tibetan', 'Georgian', 'Hangul', 'Khmer', 'Mongolian', 'Hiragana', 'Katakana', 'Bopomofo', 'Han'];
        $class = '['.implode('', array_map(static fn (int $at): string => '\p{'.$scripts[$at % 16].'}'.['\p{Lu}', '\p{Nd}', '\p{Ps}', '\p{Sc}'][intdiv($at, 16) % 4], range(0, 31)));
        // A class written again is read once: each has a sign of its own.
        $pattern = static fn (int $size): string => '/'.implode('\b', array_map(static fn (int $at): string => $class.mb_chr(0x2500 + $at, 'UTF-8').']', range(1, $size))).'/u';
        $this->assertSame(1, preg_match($pattern(1), 'Ω'));

        $optimizer = new Optimizer();
        $options = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertLinearTime(static function (int $size) use ($optimizer, $options, $pattern): void {
            $optimizer->optimize($pattern($size), $options);
        }, 12, 'Classes of dozens of properties');
    }

    /**
     * A class written again says again what the first of them did.
     */
    #[Test]
    public function test_a_class_written_again_is_read_once(): void
    {
        $scripts = ['Latin', 'Greek', 'Cyrillic', 'Hebrew', 'Arabic', 'Thai', 'Georgian', 'Hangul', 'Han', 'Hiragana'];
        $class = '['.implode('', array_map(static fn (string $script): string => '\p{'.$script.'}', $scripts)).'\p{Lu}\p{Ll}\p{Nd}!]';
        $pattern = static fn (int $size): string => '/'.str_repeat($class.'\b', $size).'/u';
        $this->assertSame(1, preg_match($pattern(1), 'Ω'));

        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'max_pattern_length' => 1_000_000]));
        $options = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertLinearTime(static function (int $size) use ($optimizer, $options, $pattern): void {
            $optimizer->optimize($pattern($size), $options);
        }, 800, 'A class written again');
    }

    /**
     * Each range that looks like a slip asked every member whether another
     * range has a punctuation end.
     */
    #[Test]
    public function test_a_class_of_many_ranges_is_read_in_one_pass(): void
    {
        $class = static fn (int $size): string => '/['.str_repeat('a', $size).str_repeat('+-_', $size).']/';
        $this->assertSame(1, preg_match($class(10), 'a'));

        $optimizer = new Optimizer();
        $options = new OptimizerOptions(verifyWithAutomata: false);
        $this->assertLinearTime(static function (int $size) use ($optimizer, $options, $class): void {
            $optimizer->optimize($class($size), $options);
        }, 3000, 'Ranges that look like slips');
    }

    private static function optimized(string $pattern, string $release): string
    {
        return (new Optimizer(self::parser($release)))->optimize($pattern)->optimized;
    }

    private static function parser(string $release): RegexParser
    {
        return RegexParser::create(['cache' => null, 'pcre_version' => $release]);
    }
}
