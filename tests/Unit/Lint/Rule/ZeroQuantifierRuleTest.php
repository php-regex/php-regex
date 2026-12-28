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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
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
     *
     * @param list<string> $silentOn the releases whose JIT may misread the pattern as it is written, the repeat of
     *                               no copies counted with the rest: nothing is said to go there
     */
    #[Test]
    #[DataProvider('provideRepeatsRemovingNothing')]
    public function test_a_repeat_whose_removal_changes_nothing_is_reported(string $pattern, string $removed, array $silentOn = []): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::firstMatch($removed, $subject), self::firstMatch($pattern, $subject), $pattern.' on '.json_encode($subject));
            $this->assertSame(self::firstMatch(PcreInterpreter::pattern($removed), $subject), self::firstMatch(PcreInterpreter::pattern($pattern), $subject), $pattern.' on '.json_encode($subject).' without the JIT');
        }

        foreach (['10.39', '10.40', '10.42', '10.44', '10.46', '10.47', '10.50'] as $release) {
            $this->assertSame(!\in_array($release, $silentOn, true), $this->violation($pattern, ['pcre_version' => $release]) instanceof RuleViolation, 'PCRE2 '.$release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string, silentOn?: list<string>}>
     */
    public static function provideRepeatsRemovingNothing(): iterable
    {
        yield 'a dot repeated from one in a later alternative' => ['pattern' => '/(?:x|.+){0}a/', 'removed' => '/a/'];
        // The JIT of 10.45 to 10.47 may misread a dot counted from none beside
        // another choice, as a class in "/abcd[ef]{0,2}|wxyz/".
        yield 'a dot repeated up to a bound in a later alternative' => ['pattern' => '/(?:x|.{0,3}){0}a/', 'removed' => '/a/', 'silentOn' => ['10.46', '10.47']];
        yield 'a dot repeated in the first alternative' => ['pattern' => '/(?:.*|x){0}a/', 'removed' => '/a/'];
        yield 'a dot repeated in a group of one alternative' => ['pattern' => '/(?:x.*){0}a/', 'removed' => '/a/'];
        yield 'a dot repeated in a later alternative of a group repeated once at most' => ['pattern' => '/(?:x|.*)?b(?:y){0}a/', 'removed' => '/(?:x|.*)?ba/'];
        yield 'a group before one with an anchor in its first alternative' => ['pattern' => '/(?:a|b){0}(?:^|x){0}a/', 'removed' => '/(?:^|x){0}a/'];
    }

    /**
     * Before PCRE2 10.45 a character the lookahead a pattern opens on
     * asserts is looked for, then the one the pattern requires past it: a
     * repeat of no copies between the two makes them two characters, where
     * the pattern without it reads one. "/(?=a)(?:x){0}a+/" finds nothing in
     * "a", "/(?=a)a+/" finds it.
     */
    #[Test]
    #[DataProvider('provideRepeatsAfterAnAssertedCharacter')]
    public function test_a_repeat_after_an_asserted_character_is_reported_from_pcre2_10_45_only(string $pattern, string $removed): void
    {
        $agrees = PcreTarget::runtime()->pcreAtLeast('10.45');
        $this->assertSame(1, preg_match($removed, 'a'), $removed);
        $this->assertSame($agrees ? 1 : 0, preg_match($pattern, 'a'), $pattern);
        $this->assertSame($agrees ? 1 : 0, preg_match(PcreInterpreter::pattern($pattern), 'a'), $pattern.' without the JIT');

        $this->assertNull($this->violation($pattern, ['php_version' => '8.4', 'pcre_version' => '10.44', 'runtime_pcre_validation' => false]));
        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, ['php_version' => '8.5', 'pcre_version' => '10.47', 'runtime_pcre_validation' => false]));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string}>
     */
    public static function provideRepeatsAfterAnAssertedCharacter(): iterable
    {
        yield 'before a repeat' => ['pattern' => '/(?=a)(?:x){0}a+/', 'removed' => '/(?=a)a+/'];
        yield 'before a character' => ['pattern' => '/(?=a)x{0}a/', 'removed' => '/(?=a)a/'];
        yield 'before a group' => ['pattern' => '/(?=a)x{0,0}(?:a)/', 'removed' => '/(?=a)(?:a)/'];
        yield 'under i' => ['pattern' => '/(?=a)x{0}a/i', 'removed' => '/(?=a)a/i'];
    }

    /**
     * The other case of the asserted letter is still looked for past it:
     * the repeat stays, whatever the PCRE2.
     */
    #[Test]
    public function test_a_repeat_before_the_other_case_of_an_asserted_letter_is_never_reported(): void
    {
        $this->assertSame(0, preg_match('/(?=a)x{0}A/i', 'a'));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern('/(?=a)x{0}A/i'), 'a'));
        $this->assertSame(1, preg_match('/(?=a)A/i', 'a'));

        $this->assertNull($this->violation('/(?=a)x{0}A/i'));
        $this->assertNull($this->violation('/(?=a)x{0}A/i', ['php_version' => '8.4', 'pcre_version' => '10.44', 'runtime_pcre_validation' => false]));
        $this->assertNull($this->violation('/(?=a)x{0}A/i', ['php_version' => '8.5', 'pcre_version' => '10.47', 'runtime_pcre_validation' => false]));
    }

    /**
     * A pattern that holds "(*ACCEPT)" requires no character, and PCRE2 then
     * looks for none past the asserted one: a repeat of no copies that holds
     * the only one is what lets "a" be found before 10.45.
     */
    #[Test]
    public function test_a_repeat_that_holds_the_only_accept_is_reported_from_pcre2_10_45_only(): void
    {
        $pattern = '/(?=a)b?a(?:(*ACCEPT)){0}/';
        $found = PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0;
        $this->assertSame([1, $found], [preg_match($pattern, 'a'), preg_match('/(?=a)b?a/', 'a')]);
        $this->assertSame([1, $found], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern('/(?=a)b?a/'), 'a')], 'without the JIT');

        foreach (['10.32', '10.42', '10.44'] as $release) {
            $this->assertNull($this->violation($pattern, ['php_version' => '8.4', 'pcre_version' => $release, 'runtime_pcre_validation' => false]), $release);
        }
        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, ['php_version' => '8.5', 'pcre_version' => '10.45', 'runtime_pcre_validation' => false]));
    }

    /**
     * PCRE2 reads the second alternative of a group repeated no time as what
     * the lookahead opens on: "/(?=(?:x|y){0})a?/" matches at a "y" alone in
     * every release, and without the group everywhere. One of a single
     * alternative is passed over, and may go.
     */
    #[Test]
    public function test_a_group_repeated_no_time_a_lookahead_opens_on_is_never_reported(): void
    {
        $this->assertSame([0, 1], [preg_match('/(?=(?:x|y){0})a?/', 'a'), preg_match('/(?=)a?/', 'a')]);
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern('/(?=(?:x|y){0})a?/'), 'a'), preg_match(PcreInterpreter::pattern('/(?=)a?/'), 'a')], 'without the JIT');
        $this->assertSame(1, preg_match('/(?=(?:xy){0})a?/', 'a'));

        foreach ([['8.4', '10.44'], ['8.5', '10.45'], ['8.5', '10.50']] as [$php, $release]) {
            $target = ['php_version' => $php, 'pcre_version' => $release, 'runtime_pcre_validation' => false];
            $this->assertNull($this->violation('/(?=(?:x|y){0})a?/', $target), $release);
            $this->assertInstanceOf(RuleViolation::class, $this->violation('/(?=(?:xy){0})a?/', $target), $release);
        }
    }

    /**
     * Followed alone, the advice about one repeat must leave the pattern
     * finding what it finds: the group around another, or the one after it,
     * may be what PCRE2 then reads the character from.
     */
    #[Test]
    #[DataProvider('provideRepeatsBesideAnotherThatMovesTheSearch')]
    public function test_a_repeat_whose_removal_leaves_another_to_read_is_not_reported(string $pattern, string $removed): void
    {
        $this->assertNotSame(preg_match($pattern, 'a'), preg_match($removed, 'a'), $pattern);
        $this->assertNotSame(preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern($removed), 'a'), $pattern.' without the JIT');

        foreach ([['8.4', '10.44'], ['8.5', '10.45'], ['8.5', '10.50']] as [$php, $release]) {
            $this->assertNull($this->violation($pattern, ['php_version' => $php, 'pcre_version' => $release, 'runtime_pcre_validation' => false]), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string}>
     */
    public static function provideRepeatsBesideAnotherThatMovesTheSearch(): iterable
    {
        yield 'alone in a group' => ['pattern' => '/(?=(?:(?:x|y){0})a).?/', 'removed' => '/(?=(?:)a).?/'];
        yield 'alone in two groups' => ['pattern' => '/(?=(?:(?:(?:x|y){0}))a).?/', 'removed' => '/(?=(?:(?:))a).?/'];
        yield 'the first of two' => ['pattern' => '/(?=(?:x|a){0}(?:x|y){0}a).?/', 'removed' => '/(?=(?:x|y){0}a).?/'];
        yield 'the first of three' => ['pattern' => '/(?=(?:x|a){0}(?:b){0}(?:x|y){0}a).?/', 'removed' => '/(?=(?:b){0}(?:x|y){0}a).?/'];
        yield 'the first of two, the other in a group' => ['pattern' => '/(?=(?:x|a){0}(?:(?:x|y){0})a).?/', 'removed' => '/(?=(?:(?:x|y){0})a).?/'];
        yield 'before a condition repeated no time' => ['pattern' => '/(?=(?:x|a){0}(?(R)x|y){0}a).?/', 'removed' => '/(?=(?(R)x|y){0}a).?/'];
    }

    /**
     * The second alternative of a group repeated no time that starts with
     * the character that follows leaves the search in place, whatever other
     * letters a class of the pattern holds: the group is reported.
     */
    #[Test]
    #[DataProvider('provideRepeatsThatStartWithWhatFollows')]
    public function test_a_repeat_whose_second_alternative_starts_with_what_follows_is_reported(string $pattern, string $removed): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::firstMatch($removed, $subject), self::firstMatch($pattern, $subject), $pattern.' on '.json_encode($subject));
            $this->assertSame(self::firstMatch(PcreInterpreter::pattern($removed), $subject), self::firstMatch(PcreInterpreter::pattern($pattern), $subject), $pattern.' on '.json_encode($subject).' without the JIT');
        }

        foreach ([['8.4', '10.44'], ['8.5', '10.45'], ['8.5', '10.50']] as [$php, $release]) {
            $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, ['php_version' => $php, 'pcre_version' => $release, 'runtime_pcre_validation' => false]), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string}>
     */
    public static function provideRepeatsThatStartWithWhatFollows(): iterable
    {
        yield 'before a class of other letters' => ['pattern' => '/(?=(?:x|a){0}a)[bc]?/', 'removed' => '/(?=a)[bc]?/'];
        yield 'before another character' => ['pattern' => '/(?=(?:x|a){0}a)b?/', 'removed' => '/(?=a)b?/'];
        yield 'under i' => ['pattern' => '/(?=(?:x|a){0}a)[bc]?/i', 'removed' => '/(?=a)[bc]?/i'];
        yield 'twice' => ['pattern' => '/(?=(?:x|a){0}(?:b|a){0}a)[bc]?/', 'removed' => '/(?=(?:b|a){0}a)[bc]?/'];
        yield 'an anchor first' => ['pattern' => '/^(?=(?:x|a){0}a)[bc]?/', 'removed' => '/^(?=a)[bc]?/'];
        yield 'a character before the lookahead' => ['pattern' => '/b(?=(?:x|y){0}a)/', 'removed' => '/b(?=a)/'];
    }

    /**
     * Where the characters differ, the repeat is removable for every PCRE2.
     */
    #[Test]
    public function test_a_repeat_after_another_asserted_character_is_reported_before_pcre2_10_45(): void
    {
        foreach (['/(?=a)x{0}[ab]/' => '/(?=a)[ab]/', '/(?=[ab])x{0}a/' => '/(?=[ab])a/', '/b(?=a)x{0}a/' => '/b(?=a)a/'] as $pattern => $removed) {
            foreach (self::subjects() as $subject) {
                $this->assertSame(self::firstMatch($removed, $subject), self::firstMatch($pattern, $subject), $pattern.' on '.json_encode($subject));
            }

            $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, ['php_version' => '8.4', 'pcre_version' => '10.44', 'runtime_pcre_validation' => false]), $pattern);
        }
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

    /**
     * @param array{php_version?: string, pcre_version?: string, runtime_pcre_validation?: bool} $target the options that name a PHP and its PCRE2, the running ones when none is given
     */
    private function violation(string $pattern, array $target = []): ?RuleViolation
    {
        $parser = RegexParser::create($target);
        $linter = new PatternLinter(target: $parser->target());
        $issues = $linter->analyze($parser->parse($pattern));

        foreach ($issues as $violation) {
            if (self::ID === $violation->id) {
                return $violation;
            }
        }

        return null;
    }
}
