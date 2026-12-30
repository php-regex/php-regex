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
use PHPRegex\Linter\Rule\DuplicateCharClassElementsRule;
use PHPRegex\Linter\Rule\RedundantCharClassRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\SuspiciousCharClassRangeRule;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An element of a class is covered by the others under the options in force
 * there: "i" gives "a" the "A" that [:lower:] leaves out under u, and the
 * options of "a" keep a shorthand or a POSIX class to ASCII. What a finding
 * says to remove adds no character to what the class matches.
 */
final class CoveredClassElementOptionsTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    /**
     * Every kind of member the two rules read, and those that may cover
     * one.
     */
    private const MEMBERS = [
        'a', 'K', 's', '_', '5', '\t', '\xE9', 'a-z', 'A-F', '0-9', 'A-z', '\x00-\x7f',
        '\d', '\D', '\s', '\S', '\w', '\W', '\h',
        '[:lower:]', '[:upper:]', '[:alpha:]', '[:digit:]', '[:xdigit:]', '[:space:]', '[:word:]', '[:^lower:]', '[:^alpha:]',
        '\p{L}', '\p{Lu}', '\P{Lu}',
    ];

    /**
     * @param string $without the pattern without the element the ASCII of the others covers
     * @param string $subject what the element alone matches
     */
    #[Test]
    #[DataProvider('provideElementsThatAddACharacter')]
    public function test_an_element_that_adds_a_character_under_the_options_is_not_covered(string $pattern, string $without, string $subject, bool $later = false): void
    {
        if ($later) {
            $this->requiresPcre2('10.43', 'What the row reads');
        }

        $this->assertSame([1, 1], self::engines($pattern, $subject), 'Oracle: the class matches the subject.');
        $this->assertSame([0, 0], self::engines($without, $subject), 'Oracle: it does not without the element.');

        $this->assertSame([], array_column(self::violations($pattern), 'message'));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, later?: bool}>
     */
    public static function provideElementsThatAddACharacter(): iterable
    {
        yield 'a small letter beside [:lower:], under i and u' => ['pattern' => '/[[:lower:]a]/iu', 'without' => '/[[:lower:]]/iu', 'subject' => 'A'];
        yield 'a capital beside [:upper:], under i and u' => ['pattern' => '/[A[:upper:]]/iu', 'without' => '/[[:upper:]]/iu', 'subject' => 'a'];
        yield 'a range beside [:lower:], under i and u' => ['pattern' => '/[[:lower:]a-f]/iu', 'without' => '/[[:lower:]]/iu', 'subject' => 'F'];
        yield 'a small letter beside [:lower:], under i and UCP' => ['pattern' => '/(*UCP)[[:lower:]a]/i', 'without' => '/(*UCP)[[:lower:]]/i', 'subject' => 'A'];
        yield 'a capital beside [:^lower:], under i' => ['pattern' => '/[[:^lower:]A]/i', 'without' => '/[[:^lower:]]/i', 'subject' => 'A'];
        yield 'a small letter beside [:^upper:], under i' => ['pattern' => '/[[:^upper:]a]/i', 'without' => '/[[:^upper:]]/i', 'subject' => 'a'];
        yield 'an inline i' => ['pattern' => '/(?i)[[:^lower:]A]/', 'without' => '/(?i)[[:^lower:]]/', 'subject' => 'a'];
        yield 'k beside [:alpha:] kept to ASCII, under i and u' => ['pattern' => '/(?a)[k[:alpha:]]/iu', 'without' => '/(?a)[[:alpha:]]/iu', 'subject' => "\u{212A}", 'later' => true];
        yield 'a range beside [:alpha:] kept to ASCII, under i and u' => ['pattern' => '/(?aP)[a-z[:alpha:]]/iu', 'without' => '/(?aP)[[:alpha:]]/iu', 'subject' => "\u{17F}", 'later' => true];
        // From PCRE2 10.43, [:xdigit:] takes the wide digits under u.
        yield '[:xdigit:] beside the ASCII range, under u' => ['pattern' => '/[[:xdigit:]\x00-\x7f]/u', 'without' => '/[\x00-\x7f]/u', 'subject' => "\u{FF11}", 'later' => true];
        yield '[:lower:] beside \w kept to ASCII, under UCP' => ['pattern' => '/(*UCP)(?aW)[[:lower:]\w]/', 'without' => '/(*UCP)(?aW)[\w]/', 'subject' => "\xE9", 'later' => true];
    }

    /**
     * The members of a class are read together: under the tables that give
     * "i" no other case, "[i]" alone does not match "I" under i and u, and a
     * class of two members does. The other member leaves "I" out: the
     * letter is not covered by it.
     */
    #[Test]
    #[DataProvider('provideLocalesWhereIStandsAlone')]
    public function test_a_letter_of_a_class_is_not_read_as_it_is_alone(string $locale): void
    {
        $this->requiresLocale($locale, '/[[:lower:]i]/iu');
        $previous = setlocale(\LC_CTYPE, '0');

        try {
            setlocale(\LC_CTYPE, $locale);
            $matches = array_map(static fn (string $pattern): int|false => preg_match($pattern, 'I'), ['/[[:lower:]i]/iu', '/[[:lower:]]/iu']);
        } finally {
            setlocale(\LC_CTYPE, false === $previous ? 'C' : $previous);
        }
        $this->assertSame([1, 0], $matches, 'Oracle: the letter adds "I" to the class.');

        $violations = (new PatternLinter(new PcreTarget(\PHP_VERSION_ID, \PCRE_VERSION, $locale)))->analyze(RegexParser::create(['cache' => null])->parse('/[[:lower:]i]/iu'));
        $this->assertNotContains(DuplicateCharClassElementsRule::ID, array_column($violations, 'id'));
    }

    /**
     * @return iterable<string, array{locale: string}>
     */
    public static function provideLocalesWhereIStandsAlone(): iterable
    {
        yield 'macOS' => ['locale' => 'kk_KZ.PT154'];
        yield 'glibc' => ['locale' => 'tr_TR.UTF-8'];
    }

    /**
     * The same options, where they leave the element covered.
     *
     * @param string $without the pattern without the element
     */
    #[Test]
    #[DataProvider('provideElementsStillCovered')]
    public function test_an_element_the_others_cover_under_the_options_is_reported(string $pattern, string $without, string $message, bool $later = false): void
    {
        if ($later) {
            $this->requiresPcre2('10.43', 'What the row reads');
        }

        $this->assertSame(self::matched($without), self::matched($pattern), 'Oracle: the element adds no character.');

        $this->assertSame([$message], array_column(self::violations($pattern), 'message'));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, message: string, later?: bool}>
     */
    public static function provideElementsStillCovered(): iterable
    {
        yield 'a letter beside [:alpha:], under i and u' => ['pattern' => '/[[:alpha:]a]/iu', 'without' => '/[[:alpha:]]/iu', 'message' => 'Character class element "a" at offset 10 is covered by "[:alpha:]".'];
        yield 'k beside [:alpha:], under i and u' => ['pattern' => '/[[:alpha:]k]/iu', 'without' => '/[[:alpha:]]/iu', 'message' => 'Character class element "k" at offset 10 is covered by "[:alpha:]".'];
        yield 'a small letter beside [:lower:], under i' => ['pattern' => '/[[:lower:]a]/i', 'without' => '/[[:lower:]]/i', 'message' => 'Character class element "a" at offset 10 is covered by "[:lower:]".'];
        yield 'a small letter beside [:lower:], under u' => ['pattern' => '/[[:lower:]a]/u', 'without' => '/[[:lower:]]/u', 'message' => 'Character class element "a" at offset 10 is covered by "[:lower:]".'];
        yield 'a small letter beside [:lower:], i off again' => ['pattern' => '/(?-i:[[:lower:]a])/iu', 'without' => '/(?-i:[[:lower:]])/iu', 'message' => 'Character class element "a" at offset 15 is covered by "[:lower:]".'];
        yield 'a range two elements cover together, under i and u' => ['pattern' => '/[A-z[:alpha:][:^alpha:]]/iu', 'without' => '/[[:alpha:][:^alpha:]]/iu', 'message' => 'Character class element "A-z" at offset 1 is covered by "[:alpha:]" and "[:^alpha:]".'];
        yield 'a small and a capital letter beside \w, under i' => ['pattern' => '/[a\w]/i', 'without' => '/[\w]/i', 'message' => 'Character class element "a" at offset 1 is covered by "\w".'];
        yield 'a hexadecimal letter beside [:xdigit:], under i and u' => ['pattern' => '/[[:xdigit:]a]/iu', 'without' => '/[[:xdigit:]]/iu', 'message' => 'Character class element "a" at offset 11 is covered by "[:xdigit:]".'];
        yield 'k beside [:alpha:], r keeping it to ASCII too' => ['pattern' => '/(?aPr)[k[:alpha:]]/iu', 'without' => '/(?aPr)[[:alpha:]]/iu', 'message' => 'Character class element "k" at offset 7 is covered by "[:alpha:]".', 'later' => true];
        yield 'a letter beside [:alpha:] kept to ASCII' => ['pattern' => '/(?a)[a[:alpha:]]/iu', 'without' => '/(?a)[[:alpha:]]/iu', 'message' => 'Character class element "a" at offset 5 is covered by "[:alpha:]".', 'later' => true];
        yield '[:lower:] beside \w, under UCP' => ['pattern' => '/(*UCP)[[:lower:]\w]/', 'without' => '/(*UCP)[\w]/', 'message' => 'Character class element "[:lower:]" at offset 7 is covered by "\w".'];
        // [:word:] goes, not the \w that matches more.
        yield '[:word:] kept to ASCII beside \w, under UCP' => ['pattern' => '/(*UCP)(?aP)[\w[:word:]]/', 'without' => '/(*UCP)(?aP)[\w]/', 'message' => 'Character class element "[:word:]" at offset 14 is covered by "\w".', 'later' => true];
        yield 'k beside [:alpha:], under r, i and u' => ['pattern' => '/(?r)[k[:alpha:]]/iu', 'without' => '/(?r)[[:alpha:]]/iu', 'message' => 'Character class element "k" at offset 5 is covered by "[:alpha:]".', 'later' => true];
        yield '[:lower:] beside \w, both kept to ASCII' => ['pattern' => '/(*UCP)(?a)[[:lower:]\w]/', 'without' => '/(*UCP)(?a)[\w]/', 'message' => 'Character class element "[:lower:]" at offset 11 is covered by "\w".', 'later' => true];
    }

    /**
     * Before PCRE2 10.45, a negated shorthand or POSIX class kept to ASCII
     * under UTF loses the characters past U+00FF beside another member:
     * nothing is said of such a class for a target of one of those releases.
     */
    #[Test]
    #[DataProvider('provideClassesAnOlderReleaseMisreads')]
    public function test_a_class_an_older_release_misreads_is_not_reported_for_it(string $pattern, string $without, bool $options): void
    {
        if ($options) {
            $this->requiresPcre2('10.43', 'What the row reads');
        }

        // Oracle, on whichever side of 10.45 the running engine stands: the
        // class without the element takes the euro sign, and the class with
        // it does not before 10.45.
        $late = PcreTarget::runtime()->pcreAtLeast('10.45');
        $this->assertSame([[$late ? 1 : 0, $late ? 1 : 0], [1, 1]], [self::engines($pattern, "\u{20AC}"), self::engines($without, "\u{20AC}")]);

        $this->assertFalse(self::isReportedFor('10.44', $pattern));
        $this->assertTrue(self::isReportedFor('10.50', $pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, options: bool}>
     */
    public static function provideClassesAnOlderReleaseMisreads(): iterable
    {
        yield 'a shorthand an option keeps to ASCII' => ['pattern' => '/(?aS)[\Ss]/iu', 'without' => '/(?aS)[\S]/iu', 'options' => true];
        yield 'a POSIX class an option keeps to ASCII' => ['pattern' => '/(?aP)[[:^space:]s]/iu', 'without' => '/(?aP)[[:^space:]]/iu', 'options' => true];
        yield 'a digit class an option keeps to ASCII' => ['pattern' => '/(?aP)[[:^digit:]s]/iu', 'without' => '/(?aP)[[:^digit:]]/iu', 'options' => true];
        yield 'POSIX classes under UTF alone' => ['pattern' => '/(*UTF)[ \W[:word:][:^lower:][:xdigit:]]/', 'without' => '/(*UTF)[ \W[:word:][:^lower:]]/', 'options' => false];
    }

    /**
     * Before PCRE2 10.43, the JIT does not read [:print:] and [:graph:] as
     * the interpreter does beside another class, and an element the others
     * cover may be all that makes it match.
     */
    #[Test]
    #[DataProvider('provideClassesAnOlderJitMisreads')]
    public function test_a_class_an_older_jit_misreads_is_not_reported_for_it(string $pattern, string $without, string $subject): void
    {
        // Oracle, on whichever side of 10.43 the running engine stands: the
        // class takes the character with the element, and the JIT does not
        // take it without before 10.43.
        $jit = PcreTarget::runtime()->pcreAtLeast('10.43') || !self::runsTheJit();
        $this->assertSame([[1, 1], [$jit ? 1 : 0, 1]], [self::engines($pattern, $subject), self::engines($without, $subject)]);

        $this->assertFalse(self::isReportedFor('10.42', $pattern));
        $this->assertTrue(self::isReportedFor('10.50', $pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideClassesAnOlderJitMisreads(): iterable
    {
        yield 'a line feed beside [:print:] and \s' => ['pattern' => '/[[:print:]\s\n]/u', 'without' => '/[[:print:]\s]/u', 'subject' => "\n"];
        yield 'a tab beside [:graph:] and [:space:], under UCP' => ['pattern' => '/(*UCP)[\t[:graph:][:space:]]/', 'without' => '/(*UCP)[[:graph:][:space:]]/', 'subject' => "\t"];
        yield 'an underscore beside [:^print:] and [:word:]' => ['pattern' => '/[[:^print:][:word:]_]/u', 'without' => '/[[:^print:][:word:]]/u', 'subject' => '_'];
    }

    /**
     * "(*NO_JIT)" leaves the class to the interpreter, which reads it right
     * in every release.
     */
    #[Test]
    #[DataProvider('provideClassesAnOlderJitMisreads')]
    public function test_a_class_the_interpreter_alone_reads_is_reported_for_an_older_release(string $pattern, string $without, string $subject): void
    {
        $pattern = substr_replace($pattern, '(*NO_JIT)', 1, 0);
        $without = substr_replace($without, '(*NO_JIT)', 1, 0);
        $this->assertSame([[1, 1], [1, 1]], [self::engines($pattern, $subject), self::engines($without, $subject)]);

        $this->assertTrue(self::isReportedFor('10.42', $pattern));
        $this->assertTrue(self::isReportedFor('10.50', $pattern));
    }

    /**
     * From PCRE2 10.43, [:xdigit:] under UCP holds the fullwidth digits too:
     * whether ASCII covers it is the target's to say, whatever engine runs.
     */
    #[Test]
    #[DataProvider('provideClassesALaterReleaseWidened')]
    public function test_what_a_class_covers_is_read_as_the_release_of_the_target_reads_it(string $pattern, string $without, string $message): void
    {
        // Oracle, on whichever side of 10.43 the running engine stands: the
        // class adds the fullwidth digits from 10.43, and nothing before.
        $late = PcreTarget::runtime()->pcreAtLeast('10.43');
        $this->assertSame(!$late, self::matched($without) === self::matched($pattern));

        $this->assertSame([$message], self::messagesFor('10.42', $pattern));
        $this->assertSame([], self::messagesFor('10.43', $pattern));
        $this->assertSame([], self::messagesFor('10.50', $pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, message: string}>
     */
    public static function provideClassesALaterReleaseWidened(): iterable
    {
        yield '[:xdigit:] beside the ASCII range' => ['pattern' => '/[[:xdigit:]\x00-\x7f]/u', 'without' => '/[\x00-\x7f]/u', 'message' => 'Character class element "[:xdigit:]" at offset 1 is covered by "\x00-\x7f".'];
        yield '[:xdigit:] beside the ASCII range, under i and UCP' => ['pattern' => '/(*UTF)(*UCP)[[:xdigit:]\x00-\x7f]/i', 'without' => '/(*UTF)(*UCP)[\x00-\x7f]/i', 'message' => 'Character class element "[:xdigit:]" at offset 13 is covered by "\x00-\x7f".'];
    }

    /**
     * Without UTF, no byte is a fullwidth digit: every release reads the
     * class alike.
     */
    #[Test]
    public function test_the_bytes_a_class_covers_are_the_same_for_every_release(): void
    {
        $pattern = '/(*UCP)[[:xdigit:]\x00-\x7f]/';
        $this->assertSame(self::matched('/(*UCP)[\x00-\x7f]/'), self::matched($pattern));

        $message = 'Character class element "[:xdigit:]" at offset 7 is covered by "\x00-\x7f".';
        $this->assertSame([$message], self::messagesFor('10.42', $pattern));
        $this->assertSame([$message], self::messagesFor('10.50', $pattern));
    }

    /**
     * An option of "a" keeps the class to ASCII in each release that knows
     * it.
     */
    #[Test]
    public function test_a_class_an_option_keeps_to_ascii_is_covered_by_it(): void
    {
        $this->requiresPcre2('10.43', 'The option "aT"');
        $pattern = '/(?aT)[[:xdigit:]\x00-\x7f]/u';
        $this->assertSame(self::matched('/(?aT)[\x00-\x7f]/u'), self::matched($pattern));

        $this->assertSame(['Character class element "[:xdigit:]" at offset 6 is covered by "\x00-\x7f".'], self::messagesFor('10.43', $pattern));
    }

    /**
     * Without the element, a bare "-" after it joins what stands before to
     * what follows, and a bare "^" after the first one negates the class:
     * the hint says to escape it.
     *
     * @param string $removed the pattern without the element alone
     * @param string $escaped the pattern as the hint leaves it
     */
    #[Test]
    #[DataProvider('provideElementsBeforeASign')]
    public function test_the_hint_says_to_escape_the_sign_a_removal_would_turn_into_syntax(string $pattern, string $removed, string $escaped, string $hint): void
    {
        $matched = self::matched($pattern);
        $this->assertNotSame($matched, self::matched($removed), 'Oracle: without the element alone, the class reads otherwise.');
        $this->assertSame($matched, self::matched($escaped), 'Oracle: with the sign escaped, it reads the same.');

        $this->assertSame([$hint], self::coveredHints($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string, escaped: string, hint: string}>
     */
    public static function provideElementsBeforeASign(): iterable
    {
        yield 'a hyphen after a shorthand, which PCRE2 refuses' => ['pattern' => '/[\d0-9-.]/', 'removed' => '/[\d-.]/', 'escaped' => '/[\d\-.]/', 'hint' => 'Remove "0-9" and escape the "-" after it: the class matches the same characters.'];
        yield 'a hyphen after a character, a range' => ['pattern' => '/[+0-9-.\d]/', 'removed' => '/[+-.\d]/', 'escaped' => '/[+\-.\d]/', 'hint' => 'Remove "0-9" and escape the "-" after it: the class matches the same characters.'];
        yield 'a range that starts at a hyphen' => ['pattern' => '/[\d0-9--.]/', 'removed' => '/[\d--.]/', 'escaped' => '/[\d\--.]/', 'hint' => 'Remove "0-9" and escape the "-" after it: the class matches the same characters.'];
        yield 'a caret after the first element' => ['pattern' => '/[a^[:lower:]]/', 'removed' => '/[^[:lower:]]/', 'escaped' => '/[\^[:lower:]]/', 'hint' => 'Remove "a" and escape the "^" after it: the class matches the same characters.'];
    }

    /**
     * PCRE reads "[.", "[=" and "[:" that a ".]", "=]" or ":]" closes as a
     * POSIX item, which it refuses or takes for a named class.
     */
    #[Test]
    #[DataProvider('provideElementsAPosixItemIsLeftWithout')]
    public function test_the_hint_says_to_escape_the_sign_a_removal_would_open_a_posix_item_with(string $pattern, string $removed, string $escaped, string $hint): void
    {
        $matched = self::matched($pattern);
        $this->assertNotSame($matched, self::matched($removed), 'Oracle: without the element alone, the class reads otherwise.');
        $this->assertSame($matched, self::matched($escaped), 'Oracle: with the sign escaped, it reads the same.');

        $this->assertSame([$hint], self::coveredHints($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string, escaped: string, hint: string}>
     */
    public static function provideElementsAPosixItemIsLeftWithout(): iterable
    {
        yield 'a dot the class then starts with' => ['pattern' => '/[a.\w.]/', 'removed' => '/[.\w.]/', 'escaped' => '/[\.\w.]/', 'hint' => 'Remove "a" and escape the "." at offset 2: the class matches the same characters.'];
        yield 'an equals sign' => ['pattern' => '/[0-9=\d=]/', 'removed' => '/[=\d=]/', 'escaped' => '/[\=\d=]/', 'hint' => 'Remove "0-9" and escape the "=" at offset 4: the class matches the same characters.'];
        yield 'a colon' => ['pattern' => '/[a:\w:]/', 'removed' => '/[:\w:]/', 'escaped' => '/[\:\w:]/', 'hint' => 'Remove "a" and escape the ":" at offset 2: the class matches the same characters.'];
        yield 'a dot the class then ends with' => ['pattern' => '/[.\w.a]/', 'removed' => '/[.\w.]/', 'escaped' => '/[\.\w.]/', 'hint' => 'Remove "a" and escape the "." at offset 1: the class matches the same characters.'];
        yield 'an escaped dot the class then ends with' => ['pattern' => '/[.\w\.a]/', 'removed' => '/[.\w\.]/', 'escaped' => '/[\.\w\.]/', 'hint' => 'Remove "a" and escape the "." at offset 1: the class matches the same characters.'];
        yield 'a bracket in the class' => ['pattern' => '/[\w[a.,.]/', 'removed' => '/[\w[.,.]/', 'escaped' => '/[\w\[.,.]/', 'hint' => 'Remove "a" and escape the "[" at offset 3: the class matches the same characters.'];
        yield 'a POSIX class after the colon that then ends the class' => ['pattern' => '/[:\w:[:digit:]]/', 'removed' => '/[:\w:]/', 'escaped' => '/[\:\w:]/', 'hint' => 'Remove "[:digit:]" and escape the ":" at offset 1: the class matches the same characters.'];
        yield 'a bracket in a class that starts with the sign too' => ['pattern' => '/[.-9[..\d]/', 'removed' => '/[.-9[..]/', 'escaped' => '/[.-9\[..]/', 'hint' => 'Remove "\d" and escape the "[" at offset 4: the class matches the same characters.'];
        yield 'a bracket in a negated class' => ['pattern' => '/[^\w[a.,.]/', 'removed' => '/[^\w[.,.]/', 'escaped' => '/[^\w\[.,.]/', 'hint' => 'Remove "a" and escape the "[" at offset 4: the class matches the same characters.'];
    }

    /**
     * Each finding names one element, and the hints are followed one after
     * the other.
     */
    #[Test]
    public function test_the_sign_a_posix_item_opens_with_once_two_elements_go_is_escaped(): void
    {
        $this->assertNotSame(self::matched('/[a0-9.\w.]/'), self::matched('/[.\w.]/'), 'Oracle: without both, PCRE2 refuses the class.');
        $this->assertSame(self::matched('/[a0-9.\w.]/'), self::matched('/[\.\w.]/'), 'Oracle: with the dot escaped, it reads the same.');

        $this->assertSame([
            'Remove "a": the class matches the same characters without it.',
            'Remove "0-9" and escape the "." at offset 5: the class matches the same characters.',
        ], self::coveredHints('/[a0-9.\w.]/'));
    }

    /**
     * Of an element written twice, the finding is on the first: the sign
     * after that one is the one to escape.
     */
    #[Test]
    #[DataProvider('provideElementsWrittenTwiceBeforeASign')]
    public function test_the_hint_of_an_element_written_twice_says_which_goes_with_the_sign(string $pattern, string $removed, string $escaped, string $hint): void
    {
        $matched = self::matched($pattern);
        $this->assertNotSame($matched, self::matched($removed), 'Oracle: without the first alone, the class reads otherwise.');
        $this->assertSame($matched, self::matched($escaped), 'Oracle: with the sign escaped, it reads the same.');

        $this->assertSame([$hint], self::coveredHints($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string, escaped: string, hint: string}>
     */
    public static function provideElementsWrittenTwiceBeforeASign(): iterable
    {
        yield 'a caret' => ['pattern' => '/[\w^\w]/', 'removed' => '/[^\w]/', 'escaped' => '/[\^\w]/', 'hint' => 'Remove the first and escape the "^" after it: the class matches the same characters.'];
        yield 'a dot' => ['pattern' => '/[\w.\w.]/', 'removed' => '/[.\w.]/', 'escaped' => '/[\.\w.]/', 'hint' => 'Remove the first and escape the "." at offset 3: the class matches the same characters.'];
    }

    #[Test]
    public function test_the_caret_the_class_starts_with_once_two_elements_go_is_escaped(): void
    {
        $this->assertNotSame(self::matched('/[a0-9^\w]/'), self::matched('/[^\w]/'), 'Oracle: without both, the class is negated.');
        $this->assertSame(self::matched('/[a0-9^\w]/'), self::matched('/[\^\w]/'), 'Oracle: with the caret escaped, it reads the same.');

        $this->assertSame([
            'Remove "a": the class matches the same characters without it.',
            'Remove "0-9" and escape the "^" after it: the class matches the same characters.',
        ], self::coveredHints('/[a0-9^\w]/'));
    }

    /**
     * Where the sign stays a character of its own, the element alone goes.
     */
    #[Test]
    #[DataProvider('provideElementsBeforeASignThatStays')]
    public function test_the_hint_leaves_a_sign_that_stays_a_character_alone(string $pattern, string $removed, string $hint): void
    {
        $this->assertSame(self::matched($pattern), self::matched($removed), 'Oracle: without the element, the class reads the same.');

        $this->assertSame([$hint], self::coveredHints($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, removed: string, hint: string}>
     */
    public static function provideElementsBeforeASignThatStays(): iterable
    {
        yield 'a hyphen that ends the class' => ['pattern' => '/[\d0-9-]/', 'removed' => '/[\d-]/', 'hint' => 'Remove "0-9": the class matches the same characters without it.'];
        yield 'a hyphen the class then starts with' => ['pattern' => '/[0-9-.\d]/', 'removed' => '/[-.\d]/', 'hint' => 'Remove "0-9": the class matches the same characters without it.'];
        yield 'a hyphen a negated class then starts with' => ['pattern' => '/[^0-9-.\d]/', 'removed' => '/[^-.\d]/', 'hint' => 'Remove "0-9": the class matches the same characters without it.'];
        yield 'an escaped hyphen' => ['pattern' => '/[\d0-9\-.]/', 'removed' => '/[\d\-.]/', 'hint' => 'Remove "0-9": the class matches the same characters without it.'];
        yield 'a caret after another element' => ['pattern' => '/[\da^[:lower:]]/', 'removed' => '/[\d^[:lower:]]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'a caret in a negated class' => ['pattern' => '/[^a^[:lower:]]/', 'removed' => '/[^^[:lower:]]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'a dot no other closes' => ['pattern' => '/[a.\w]/', 'removed' => '/[.\w]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'two dots in a negated class' => ['pattern' => '/[^a.\w.]/', 'removed' => '/[^.\w.]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'two colons a POSIX class follows' => ['pattern' => '/[b::[:lower:]]/', 'removed' => '/[::[:lower:]]/', 'hint' => 'Remove "b": the class matches the same characters without it.'];
        yield 'a quoted bracket' => ['pattern' => '/[\w\Q[a.,.\E.]/', 'removed' => '/[\w\Q[.,.\E.]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'a control character written with a bracket' => ['pattern' => '/[\w\c[a.,.]/', 'removed' => '/[\w\c[.,.]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'a control character written with a caret' => ['pattern' => '/[\w\c^a.,.]/', 'removed' => '/[\w\c^.,.]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'an escaped dot' => ['pattern' => '/[a\.\w.]/', 'removed' => '/[\.\w.]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'a dot and an equals sign' => ['pattern' => '/[a.\w=]/', 'removed' => '/[.\w=]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
        yield 'an escaped caret' => ['pattern' => '/[a\^[:lower:]]/', 'removed' => '/[\^[:lower:]]/', 'hint' => 'Remove "a": the class matches the same characters without it.'];
    }

    /**
     * Every pair of members, under each option: without the element a
     * finding names, the class matches the same characters.
     */
    #[Test]
    #[DataProvider('provideOptions')]
    public function test_what_a_finding_names_adds_no_character(string $before, string $modifiers, int $atLeast, bool $later = false): void
    {
        if ($later) {
            $this->requiresPcre2('10.43', 'What the row reads');
        }

        $apart = [];
        $reported = 0;
        foreach (self::MEMBERS as $first) {
            foreach (self::MEMBERS as $second) {
                $pattern = '/'.$before.'['.$first.$second.']/'.$modifiers;
                foreach (self::violations($pattern) as $violation) {
                    $reported++;
                    if (DuplicateCharClassElementsRule::ID === $violation->id) {
                        // The element at the offset the finding gives.
                        $left = \strlen($before) + 1 === $violation->offset ? $second : $first;
                    } else {
                        // Of the two, the one the other repeats or holds.
                        $left = self::matched('/'.$before.'['.$first.']/'.$modifiers) === self::matched($pattern) ? $first : $second;
                    }

                    if (self::matched('/'.$before.'['.$left.']/'.$modifiers) !== self::matched($pattern)) {
                        $apart[] = $pattern.' against ['.$left.']: '.$violation->message;
                    }
                }
            }
        }

        $this->assertSame([], $apart);
        $this->assertGreaterThan($atLeast, $reported);
    }

    /**
     * @return iterable<string, array{before: string, modifiers: string, atLeast: int, later?: bool}>
     */
    public static function provideOptions(): iterable
    {
        yield 'no option' => ['before' => '', 'modifiers' => '', 'atLeast' => 100];
        yield 'i' => ['before' => '', 'modifiers' => 'i', 'atLeast' => 100];
        yield 'u' => ['before' => '', 'modifiers' => 'u', 'atLeast' => 40];
        yield 'i and u' => ['before' => '', 'modifiers' => 'iu', 'atLeast' => 30];
        yield 'UCP' => ['before' => '(*UCP)', 'modifiers' => '', 'atLeast' => 100];
        yield 'UCP and i' => ['before' => '(*UCP)', 'modifiers' => 'i', 'atLeast' => 80];
        yield 'UTF and i' => ['before' => '(*UTF)', 'modifiers' => 'i', 'atLeast' => 40];
        yield 'r, i and u' => ['before' => '(?r)', 'modifiers' => 'iu', 'atLeast' => 20, 'later' => true];
        yield 'every option of "a", i and u' => ['before' => '(?a)', 'modifiers' => 'iu', 'atLeast' => 20, 'later' => true];
        yield 'aP, i and u' => ['before' => '(?aP)', 'modifiers' => 'iu', 'atLeast' => 20, 'later' => true];
        yield 'aS and u' => ['before' => '(?aS)', 'modifiers' => 'u', 'atLeast' => 20, 'later' => true];
        yield 'aW and UCP' => ['before' => '(*UCP)(?aW)', 'modifiers' => '', 'atLeast' => 60, 'later' => true];
        yield 'aW without UCP' => ['before' => '(?aW)', 'modifiers' => '', 'atLeast' => 100, 'later' => true];
    }

    /**
     * What a pattern reads in a text of every character the members tell
     * apart: the bytes without UTF, ASCII and the characters that fold with
     * it, a letter, a digit, a space and a sign past it, with UTF.
     *
     * @return array{list<string>|false, list<string>|false} on the JIT and on the interpreter
     */
    private static function matched(string $pattern): array
    {
        $unicode = str_contains($pattern, '(*UTF)') || str_contains(substr($pattern, (int) strrpos($pattern, '/')), 'u');
        $text = implode('', array_map(\chr(...), range(0, $unicode ? 0x7F : 0xFF)));
        if ($unicode) {
            $text .= "\u{E9}\u{C9}\u{17F}\u{212A}\u{661}\u{A0}\u{2028}\u{1C5}\u{20AC}\u{FF11}\u{FF21}\u{FF41}";
        }

        $matched = [];
        foreach (['', '(*NO_JIT)'] as $engine) {
            $matched[] = false === @preg_match_all('/'.$engine.substr($pattern, 1), $text, $characters) ? false : $characters[0];
        }

        return $matched;
    }

    /**
     * @return array{int|false, int|false} on the JIT and on the interpreter
     */
    private static function engines(string $pattern, string $subject): array
    {
        return [preg_match($pattern, $subject), preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject)];
    }

    private static function isReportedFor(string $pcre, string $pattern): bool
    {
        return [] !== self::messagesFor($pcre, $pattern);
    }

    /**
     * What the covered-elements rule says for a release of PCRE2.
     *
     * @return list<string>
     */
    private static function messagesFor(string $pcre, string $pattern): array
    {
        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $pcre, 'runtime_pcre_validation' => false]);
        $violations = (new PatternLinter(new PcreTarget(80400, $pcre, 'C')))->analyze($parser->parse($pattern));

        return array_values(array_column(array_filter(
            $violations,
            static fn (RuleViolation $violation): bool => DuplicateCharClassElementsRule::ID === $violation->id,
        ), 'message'));
    }

    /**
     * The hints of the covered-elements rule: the redundant-elements one
     * names a dot or a sign the class writes twice.
     *
     * @return list<string|null>
     */
    private static function coveredHints(string $pattern): array
    {
        return array_values(array_map(
            static fn (RuleViolation $violation): ?string => $violation->hint,
            array_filter(self::violations($pattern), static fn (RuleViolation $violation): bool => DuplicateCharClassElementsRule::ID === $violation->id),
        ));
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern): array
    {
        // "A-z" is left to the rule on suspicious ranges where it is on.
        return array_values(array_filter(
            (new PatternLinter(rules: [SuspiciousCharClassRangeRule::ID => false]))->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $violation): bool => \in_array($violation->id, [DuplicateCharClassElementsRule::ID, RedundantCharClassRule::ID], true),
        ));
    }
}
