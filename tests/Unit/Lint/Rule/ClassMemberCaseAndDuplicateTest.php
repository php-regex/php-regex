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
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two rules that read the members of a class: "flag i is useless" and
 * "an element adds no new match". Each verdict is held to the engine,
 * every byte matched with the flag and without it, with the element and
 * without it: a rule may stay silent where it cannot read a member, never
 * claim what the engine contradicts.
 */
final class ClassMemberCaseAndDuplicateTest extends TestCase
{
    private const USELESS_I = 'regex.lint.flag.useless.i';

    private const DUPLICATE = 'regex.lint.charclass.duplicateChars';

    /**
     * @param bool $useless what the engine says: the pattern matches the same bytes without i
     */
    #[Test]
    #[DataProvider('provideCaselessClasses')]
    public function test_flag_i_is_called_useless_only_where_the_engine_agrees(string $pattern, bool $useless, bool $reported): void
    {
        $this->assertSame($useless, self::sameBytes($pattern, substr($pattern, 0, -1)), 'Oracle: the engine with i and without it.');

        $this->assertSame($reported, null !== $this->violation($pattern, self::USELESS_I));
    }

    /**
     * @return iterable<string, array{pattern: string, useless: bool, reported: bool}>
     */
    public static function provideCaselessClasses(): iterable
    {
        // \cA is \x01: the range holds the capitals, which i folds onto
        // the small letters the class does not hold.
        yield 'a range from a control character to the capitals' => ['pattern' => '/[\cA-Z]/i', 'useless' => false, 'reported' => false];
        // Both cases are in the range already: the flag adds nothing.
        yield 'a range from a control character over both cases' => ['pattern' => '/[\cA-z0]/i', 'useless' => true, 'reported' => true];
        // \cA to \cZ is \x01 to \x1A: no letter, read as PCRE reads it.
        yield 'a range of control characters' => ['pattern' => '/[\cA-\cZ]/i', 'useless' => true, 'reported' => true];
        yield 'a range of digits' => ['pattern' => '/[\x01-9]/i', 'useless' => true, 'reported' => true];
        yield 'a range from a hex escape to the capitals' => ['pattern' => '/[\x01-Z]/i', 'useless' => false, 'reported' => false];
    }

    /**
     * An element the others already match adds nothing: the engine
     * matches the same bytes without it.
     *
     * @param string $without the class without the element the rule names
     */
    #[Test]
    #[DataProvider('provideDuplicateElements')]
    public function test_an_element_the_others_match_is_a_duplicate(string $pattern, string $without): void
    {
        $this->assertTrue(self::sameBytes($pattern, $without), 'Oracle: the element adds no byte.');

        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, self::DUPLICATE));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideDuplicateElements(): iterable
    {
        yield 'a digit beside [:digit:]' => ['pattern' => '/[[:digit:]0]/', 'without' => '/[[:digit:]]/'];
        yield 'a small letter beside [:lower:]' => ['pattern' => '/[[:lower:]q]/', 'without' => '/[[:lower:]]/'];
        yield 'a capital beside [:upper:]' => ['pattern' => '/[[:upper:]Q]/', 'without' => '/[[:upper:]]/'];
        yield 'a letter beside [:alpha:]' => ['pattern' => '/[[:alpha:]q]/', 'without' => '/[[:alpha:]]/'];
        yield 'an underscore beside [:word:]' => ['pattern' => '/[[:word:]_]/', 'without' => '/[[:word:]]/'];
        yield 'a hex letter beside [:xdigit:]' => ['pattern' => '/[[:xdigit:]f]/', 'without' => '/[[:xdigit:]]/'];
        yield 'a letter beside what is no digit' => ['pattern' => '/[\Dq]/', 'without' => '/[\D]/'];
        yield 'a digit beside what is no space' => ['pattern' => '/[\S7]/', 'without' => '/[\S]/'];
    }

    /**
     * Every element the others cover is named, each in a finding of its
     * own, with the elements that cover it: the class matches the same
     * bytes without all of them.
     *
     * @param list<string> $messages the findings, in the order of their offsets
     * @param list<string> $hints    their hints, in the same order
     * @param string       $without  the class without the elements named
     */
    #[Test]
    #[DataProvider('provideCoveredElements')]
    public function test_each_element_the_others_cover_is_named_with_what_covers_it(string $pattern, array $messages, array $hints, string $without): void
    {
        $this->assertTrue(self::sameBytes($pattern, $without), 'Oracle: the elements named add no byte.');

        $violations = $this->violations($pattern, self::DUPLICATE);

        $this->assertSame($messages, array_map(static fn (RuleViolation $violation): string => $violation->message, $violations));
        $this->assertSame($hints, array_map(static fn (RuleViolation $violation): ?string => $violation->hint, $violations));
    }

    /**
     * @return iterable<string, array{pattern: string, messages: list<string>, hints: list<string>, without: string}>
     */
    public static function provideCoveredElements(): iterable
    {
        yield 'two escapes a shorthand covers' => [
            'pattern' => '/[\r\n\s]/',
            'messages' => [
                'Character class element "\r" at offset 1 is covered by "\s".',
                'Character class element "\n" at offset 3 is covered by "\s".',
            ],
            'hints' => [
                'Remove "\r": the class matches the same characters without it.',
                'Remove "\n": the class matches the same characters without it.',
            ],
            'without' => '/[\s]/',
        ];
        // Adyen's HeaderSelector: "." is in the range "+-^", which the
        // redundant-elements rule names.
        yield 'an underscore beside a word shorthand' => [
            'pattern' => '/[\w!#$&.+-^_]/',
            'messages' => ['Character class element "_" at offset 11 is covered by "\w".'],
            'hints' => ['Remove "_": the class matches the same characters without it.'],
            'without' => '/[\w!#$&+-^]/',
        ];
        // The range goes, the shorthand that says the same stays.
        yield 'a range of the digits after the shorthand' => [
            'pattern' => '/[\d0-9]/',
            'messages' => ['Character class element "0-9" at offset 3 is covered by "\d".'],
            'hints' => ['Remove "0-9": the class matches the same characters without it.'],
            'without' => '/[\d]/',
        ];
        yield 'a range two shorthands cover together' => [
            'pattern' => '/[\x00-\x7f\d\D]/',
            'messages' => ['Character class element "\x00-\x7f" at offset 1 is covered by "\d" and "\D".'],
            'hints' => ['Remove "\x00-\x7f": the class matches the same characters without it.'],
            'without' => '/[\d\D]/',
        ];
        yield 'a shorthand written twice' => [
            'pattern' => '/[\d\d]/',
            'messages' => ['Character class element "\d" at offset 1 is written twice in the class.'],
            'hints' => ['Remove one of the two.'],
            'without' => '/[\d]/',
        ];
        // "b" is in "a-z", which the redundant-elements rule names; "a-z"
        // is in "\w", which this rule names.
        yield 'a range a shorthand covers beside a letter' => [
            'pattern' => '/[a-z\wb]/',
            'messages' => ['Character class element "a-z" at offset 1 is covered by "\w".'],
            'hints' => ['Remove "a-z": the class matches the same characters without it.'],
            'without' => '/[\wb]/',
        ];
        // "a-c" is in "\D" under i too, which this rule names; "b" is in
        // "a-c", and is left to the redundant-elements rule.
        yield 'a range beside a letter of it, caselessly' => [
            'pattern' => '/[a-cb\D]/i',
            'messages' => ['Character class element "a-c" at offset 1 is covered by "\D".'],
            'hints' => ['Remove "a-c": the class matches the same characters without it.'],
            'without' => '/[b\D]/i',
        ];
        // "a-z" is in "[:alpha:]" too, which goes as well: each is named
        // with an element the class keeps.
        yield 'a range in a class that goes too' => [
            'pattern' => '/[[:alpha:]a-z\w]/',
            'messages' => [
                'Character class element "[:alpha:]" at offset 1 is covered by "\w".',
                'Character class element "a-z" at offset 10 is covered by "\w".',
            ],
            'hints' => [
                'Remove "[:alpha:]": the class matches the same characters without it.',
                'Remove "a-z": the class matches the same characters without it.',
            ],
            'without' => '/[\w]/',
        ];
    }

    /**
     * A character written twice, a range that holds another and two
     * ranges that overlap are the findings of the redundant-elements rule,
     * which names the range or the character it repeats: this rule leaves
     * them to it rather than report the same element a second time.
     */
    #[Test]
    #[DataProvider('provideElementsTheRedundantRuleNames')]
    public function test_an_element_the_redundant_elements_rule_names_is_left_to_it(string $pattern, string $without): void
    {
        $this->assertTrue(self::sameBytes($pattern, $without), 'Oracle: the class holds an element twice.');

        $this->assertInstanceOf(RuleViolation::class, $this->violation($pattern, 'regex.lint.charclass.redundant'));
        $this->assertSame([], $this->violations($pattern, self::DUPLICATE));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideElementsTheRedundantRuleNames(): iterable
    {
        yield 'a letter written as an escape and as it is' => ['pattern' => '/[\x41A]/', 'without' => '/[A]/'];
        yield 'the same, beside a shorthand' => ['pattern' => '/[\x41A\w]/', 'without' => '/[\w]/'];
        yield 'a letter written twice beside a shorthand' => ['pattern' => '/[aa\w]/', 'without' => '/[\w]/'];
        yield 'an escape written twice beside a shorthand' => ['pattern' => '/[\r\r\s]/', 'without' => '/[\s]/'];
        yield 'two ranges that overlap beside a shorthand' => ['pattern' => '/[a-mf-z\w]/', 'without' => '/[\w]/'];
        yield 'a range written twice beside a shorthand' => ['pattern' => '/[a-fa-f\w]/', 'without' => '/[\w]/'];
    }

    /**
     * The sets the rule reads hold ASCII only: an element that matches
     * more, a negated shorthand or POSIX class past ASCII, "\s" and a
     * POSIX class Unicode widens under u, stays, whatever covers its ASCII.
     */
    #[Test]
    #[DataProvider('provideElementsMatchingPastWhatIsRead')]
    public function test_an_element_matching_past_what_the_rule_reads_stays(string $pattern, string $element, string $without, string $subject): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: the element alone matches the subject.
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(0, preg_match($without, $subject));

        foreach ($this->violations($pattern, self::DUPLICATE) as $violation) {
            $this->assertStringStartsNotWith(\sprintf('Character class element "%s"', $element), $violation->message, $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, element: string, without: string, subject: string}>
     */
    public static function provideElementsMatchingPastWhatIsRead(): iterable
    {
        yield 'a POSIX class Unicode widens' => ['pattern' => '/[\r\s[:digit:][:xdigit:]]/u', 'element' => '[:digit:]', 'without' => '/[\r\s[:xdigit:]]/u', 'subject' => "\u{661}"];
        yield 'a space shorthand Unicode widens' => ['pattern' => '/[\s\x00-\x7f]/u', 'element' => '\s', 'without' => '/[\x00-\x7f]/u', 'subject' => "\u{a0}"];
        yield 'a negated shorthand past ASCII' => ['pattern' => '/[\S\x00-\x7f]/', 'element' => '\S', 'without' => '/[\x00-\x7f]/', 'subject' => "\x80"];
        yield 'a negated POSIX class past ASCII' => ['pattern' => '/[[:^digit:]\x00-\x7f]/', 'element' => '[:^digit:]', 'without' => '/[\x00-\x7f]/', 'subject' => "\x80"];
    }

    /**
     * A wide class costs the rule one pass over the bytes of each element:
     * sixteen times the elements take about sixteen times as long, where a
     * union of the others rebuilt for each element took 256 (2.1 s for
     * 2,000 "\d", 8.4 s for 4,000). The limit stands between the two, a
     * factor of four from each: on a busy machine one of the readings may
     * take twice its time.
     */
    #[Test]
    public function test_a_wide_class_is_read_in_time_linear_in_its_elements(): void
    {
        $short = Regex::create(['cache' => null])->parse('/['.str_repeat('\d', 500).']/');
        $long = Regex::create(['cache' => null])->parse('/['.str_repeat('\d', 8000).']/');
        $seconds = CpuClock::leastInTurn([
            'short' => static function () use ($short): void {
                (new PatternLinter())->analyze($short);
            },
            'long' => static function () use ($long): void {
                (new PatternLinter())->analyze($long);
            },
        ]);

        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.1f ms for 500 elements, %.1f ms for 8,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
        $this->assertCount(1999, $this->violations('/['.str_repeat('\d', 2000).']/', self::DUPLICATE));
    }

    /**
     * A range the rule cannot read, from a control character, is no proof
     * of a duplicate: the rule says nothing of the members it would cover.
     */
    #[Test]
    public function test_a_range_from_a_control_character_proves_no_duplicate(): void
    {
        $this->assertTrue(self::sameBytes('/[\cA-z0]/', '/[\cA-z]/'), 'Oracle: the digit is in the range.');

        $this->assertNull($this->violation('/[\cA-z0]/', self::DUPLICATE));
    }

    /**
     * Whether the two patterns match the same bytes, each of the 256.
     */
    private static function sameBytes(string $pattern, string $other): bool
    {
        for ($byte = 0; $byte < 256; $byte++) {
            if (preg_match($pattern, \chr($byte)) !== preg_match($other, \chr($byte))) {
                return false;
            }
        }

        return true;
    }

    private function violation(string $pattern, string $id): ?RuleViolation
    {
        return $this->violations($pattern, $id)[0] ?? null;
    }

    /**
     * @return list<RuleViolation> in the order of their offsets
     */
    private function violations(string $pattern, string $id): array
    {
        $linter = new PatternLinter();
        $violations = array_values(array_filter(
            $linter->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $violation): bool => $id === $violation->id,
        ));
        usort($violations, static fn (RuleViolation $one, RuleViolation $other): int => ($one->offset ?? -1) <=> ($other->offset ?? -1));

        return $violations;
    }
}
