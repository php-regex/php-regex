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

namespace PHPRegex\Tests\Unit\Visitor;

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ModernizerTest extends TestCase
{
    use PcreGates;

    private Regex $regexService;

    protected function setUp(): void
    {
        $this->regexService = Regex::create();
    }

    #[Test]
    public function test_modernizes_digit_range(): void
    {
        $original = '/[0-9]+/';
        $modernized = $this->modernize($original);

        $this->assertSame('/\d+/', $modernized);
        $this->assertMatchesOriginalBehavior($original, $modernized);
    }

    #[Test]
    public function test_removes_unnecessary_escaping(): void
    {
        $original = '/\@name\:/';
        $modernized = $this->modernize($original);

        $this->assertSame('/@name:/', $modernized);
        $this->assertMatchesOriginalBehavior($original, $modernized);
    }

    #[Test]
    public function test_modernizes_backref(): void
    {
        $original = '/(a)\1/';
        $modernized = $this->modernize($original);

        $this->assertSame('/(a)\g{1}/', $modernized);
        $this->assertMatchesOriginalBehavior($original, $modernized);
    }

    /**
     * Every PCRE2 from 10.32 to 10.49 matches "\N" and "\g{N}" alike: caseless,
     * forward, in a lookbehind, past nine groups, in a branch-reset group.
     */
    #[Test]
    #[DataProvider('provideNumericBackrefs')]
    public function test_numeric_backref_becomes_braced_reference(string $pattern, string $expected, string $subject): void
    {
        $modernized = $this->modernize($pattern);

        $this->assertSame($expected, $modernized);
        $this->assertSame(preg_match($pattern, $subject, $original), preg_match($modernized, $subject, $rewritten));
        $this->assertSame($original, $rewritten);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string}>
     */
    public static function provideNumericBackrefs(): iterable
    {
        yield 'caseless' => ['pattern' => '/(a)\1/i', 'expected' => '/(a)\g{1}/i', 'subject' => 'aA'];
        yield 'forward reference' => ['pattern' => '/(?:\1b|(a))+/', 'expected' => '/(?:\g{1}b|(a))+/', 'subject' => 'aab'];
        yield 'in a lookbehind' => ['pattern' => '/(a)(?<=\1)/', 'expected' => '/(a)(?<=\g{1})/', 'subject' => 'a'];
        yield 'eleventh group' => ['pattern' => '/(a)(b)(c)(d)(e)(f)(g)(h)(i)(j)(k)\11/', 'expected' => '/(a)(b)(c)(d)(e)(f)(g)(h)(i)(j)(k)\g{11}/', 'subject' => 'abcdefghijkk'];
        yield 'branch reset' => ['pattern' => '/(?|(a)|(b))\1/', 'expected' => '/(?|(a)|(b))\g{1}/', 'subject' => 'bb'];
        yield 'quantified' => ['pattern' => '/(a)\1{2,}+/', 'expected' => '/(a)\g{1}{2,}+/', 'subject' => 'aaaa'];
    }

    /**
     * "(?(\g{1})b)" is no condition: PCRE2 refuses it. The reference of a
     * condition keeps the spelling it was written with.
     */
    #[Test]
    #[DataProvider('provideConditionReferences')]
    public function test_condition_reference_is_left_as_written(string $pattern): void
    {
        $modernized = $this->modernize($pattern);

        $this->assertSame($pattern, $modernized);
        $this->assertNotFalse(@preg_match($modernized, ''));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideConditionReferences(): iterable
    {
        yield 'absolute' => ['pattern' => '/(a)?(?(1)b|c)/'];
        yield 'relative forward' => ['pattern' => '/(?(+1)b|c)(a)/'];
        yield 'relative backward' => ['pattern' => '/(a)?(?(-1)b|c)/'];
        yield 'recursion' => ['pattern' => '/(a(?(R1)b|c))/'];
    }

    #[Test]
    public function test_complex_modernization(): void
    {
        $original = '/^[0-9]+\-[a-z]+\@(?:gmail)\.com$/';
        $modernized = $this->modernize($original);

        // Expected: ^\d+-[a-z]+@gmail\.com$
        $this->assertSame('/^\d+-[a-z]+@gmail\.com$/', $modernized);
        $this->assertMatchesOriginalBehavior($original, $modernized);
    }

    /**
     * Under "/u" or "(*UCP)", "\d" matches every decimal digit, as U+0663.
     */
    #[Test]
    #[DataProvider('provideUnicodeDigitClasses')]
    public function test_digit_range_stays_a_class_under_unicode_properties(string $pattern): void
    {
        $modernized = $this->modernize($pattern);

        $this->assertSame($pattern, $modernized);
        $this->assertSame(0, preg_match($modernized, "\u{663}"));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideUnicodeDigitClasses(): iterable
    {
        yield 'under u' => ['pattern' => '/[0-9]/u'];
        yield 'under UCP' => ['pattern' => '/(*UCP)[0-9]/'];
        yield 'under UCP after other options' => ['pattern' => '/(*UTF)(*LIMIT_MATCH=10)(*UCP)[0-9]/'];
    }

    /**
     * "\s" matches HT, LF, VT, FF, CR and the space on every PCRE2 from 10.32
     * to 10.49, and nothing else below 256 under the C locale; under "/u" or
     * "(*UCP)" it also matches U+0085, U+00A0, U+2028 and U+3000.
     */
    #[Test]
    #[DataProvider('provideWhitespaceClasses')]
    public function test_whitespace_class_becomes_shorthand_only_when_it_matches_alike(string $pattern, bool $shorthand): void
    {
        $modernized = $this->modernize($pattern, 'C');

        $this->assertSame($shorthand, str_contains($modernized, '\s'), $modernized);
        $subjects = array_map(chr(...), range(0, 255));
        if (str_ends_with($pattern, 'u') || str_contains($pattern, '(*UCP)')) {
            $subjects = ["\u{85}", "\u{A0}", "\u{2028}", "\u{3000}", ' ', "\v"];
        }

        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($pattern, $subject), preg_match($modernized, $subject), \sprintf('%s and %s on %s', $pattern, $modernized, bin2hex($subject)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, shorthand: bool}>
     */
    public static function provideWhitespaceClasses(): iterable
    {
        yield 'six members' => ['pattern' => '/[\t\n\x0B\f\r ]/', 'shorthand' => true];
        yield 'six members in another order' => ['pattern' => '/[ \r\f\x0B\n\t]/', 'shorthand' => true];
        yield 'a range and the space' => ['pattern' => '/[\t-\r ]/', 'shorthand' => true];
        yield 'a member written twice' => ['pattern' => '/[\t\n\x0B\f\r \x20]/', 'shorthand' => true];
        yield 'raw controls and the space' => ['pattern' => "/[\t\n\r\f\v ]/", 'shorthand' => true];
        yield 'raw controls without the space' => ['pattern' => "/[\t\n\r\f\v]/", 'shorthand' => false];
        yield 'without the vertical tab' => ['pattern' => '/[\t\n\f\r ]/', 'shorthand' => false];
        yield 'escaped v is vertical space' => ['pattern' => '/[\t\n\v\f\r ]/', 'shorthand' => false];
        yield 'one more member' => ['pattern' => '/[\t\n\x0B\f\r a]/', 'shorthand' => false];
        yield 'under u' => ['pattern' => '/[\t\n\x0B\f\r ]/u', 'shorthand' => false];
        yield 'under UCP' => ['pattern' => '/(*UCP)[\t\n\x0B\f\r ]/', 'shorthand' => false];
        yield 'under UCP after other options' => ['pattern' => '/(*LIMIT_MATCH=10)(*UCP)[\t\n\x0B\f\r ]/', 'shorthand' => false];
        yield 'negated' => ['pattern' => '/[^\t\n\x0B\f\r ]/', 'shorthand' => false];
    }

    #[Test]
    #[DataProvider('provideGroupedAlternations')]
    public function test_preserves_grouped_alternation_behavior(string $pattern, string $accepted, string $rejected): void
    {
        $modernized = $this->modernize($pattern);

        $this->assertSame(1, preg_match($pattern, $accepted));
        $this->assertSame(0, preg_match($pattern, $rejected));
        foreach ([$accepted, $rejected] as $subject) {
            $this->assertSame(preg_match($pattern, $subject, $original), preg_match($modernized, $subject, $rewritten));
            $this->assertSame($original, $rewritten);
        }
    }

    #[Test]
    #[DataProvider('provideLiteralBackslashes')]
    public function test_preserves_literal_backslashes(string $pattern): void
    {
        $ast = $this->regexService->parse($pattern);
        $modernized = $ast->accept(new Modernizer());

        foreach ([PatternPrinter::normalized(), PatternPrinter::asWritten()] as $printer) {
            $printed = $modernized->accept($printer);
            $this->assertNotFalse(preg_match($printed, ''));
            foreach (['', 'a', '@', '/', '\\', 'a\\b', '\\@'] as $subject) {
                $expected = preg_match($pattern, $subject);
                $this->assertNotFalse($expected);
                $this->assertSame($expected, preg_match($printed, $subject), $printed.' on '.var_export($subject, true));
            }
        }
    }

    /**
     * A quantifier binds to the last item before it: "(?:a+)?" is no
     * "a+?", which is lazy, "(?:ab)+" no "ab+", "(?:){3}" no "{3}", and
     * "a**", "a{2}{2}" or "\b+" do not compile.
     */
    #[Test]
    #[DataProvider('provideQuantifiedGroups')]
    public function test_quantified_group_keeps_its_parentheses_unless_it_holds_one_item(string $pattern, string $expected): void
    {
        $modernized = $this->modernize($pattern);

        $this->assertSame($expected, $modernized);
        $this->assertNotFalse(@preg_match($modernized, ''), $modernized.' does not compile');
        foreach (['', 'a', 'b', 'ab', 'aab', 'aaab', 'aaaab', 'abab', 'abbb', 'ba', ' ', '  x', 'ab{3}', 'xaab', "\u{E9}", "\u{E9}\u{E9}", "\xC3\xA9\xA9"] as $subject) {
            $this->assertSame(
                preg_match_all($pattern, $subject, $original, \PREG_OFFSET_CAPTURE),
                preg_match_all($modernized, $subject, $rewritten, \PREG_OFFSET_CAPTURE),
                $pattern.' and '.$modernized.' on '.bin2hex($subject),
            );
            $this->assertSame($original, $rewritten, $pattern.' and '.$modernized.' on '.bin2hex($subject));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideQuantifiedGroups(): iterable
    {
        yield 'optional greedy quantifier' => ['pattern' => '/(?:\s+)?/', 'expected' => '/(?:\s+)?/'];
        yield 'optional before a literal' => ['pattern' => '/(?:a+)?b/', 'expected' => '/(?:a+)?b/'];
        yield 'possessive reading' => ['pattern' => '/(?:a?)+/', 'expected' => '/(?:a?)+/'];
        yield 'star of a star' => ['pattern' => '/(?:a*)*b/', 'expected' => '/(?:a*)*b/'];
        yield 'count of a count' => ['pattern' => '/(?:a{2}){2}/', 'expected' => '/(?:a{2}){2}/'];
        yield 'lazy inside' => ['pattern' => '/(?:a+?)+b/', 'expected' => '/(?:a+?)+b/'];
        yield 'possessive inside' => ['pattern' => '/(?:a++)?b/', 'expected' => '/(?:a++)?b/'];
        yield 'nested plain groups' => ['pattern' => '/(?:(?:a+))+b/', 'expected' => '/(?:a+)+b/'];
        yield 'empty group' => ['pattern' => '/ab(?:){3}/', 'expected' => '/ab(?:){3}/'];
        yield 'empty quote' => ['pattern' => '/(?:\Q\E)+a/', 'expected' => '/(?:)+a/'];
        yield 'quoted run' => ['pattern' => '/(?:\Qab\E)+/', 'expected' => '/(?:ab)+/'];
        yield 'two bytes without u' => ['pattern' => "/(?:\u{E9})+/", 'expected' => '/(?:\xC3\xA9)+/'];
        yield 'start anchor' => ['pattern' => '/(?:^)*a/', 'expected' => '/(?:^)*a/'];
        yield 'word boundary' => ['pattern' => '/(?:\b)+a/', 'expected' => '/(?:\b)+a/'];
        yield 'match start reset' => ['pattern' => '/(?:\K)?a/', 'expected' => '/(?:\K)?a/'];
        yield 'comment' => ['pattern' => '/(?:(?#c))+a/', 'expected' => '/(?:(?#c))+a/'];
        yield 'option setting' => ['pattern' => '/(?:(?i))+a/', 'expected' => '/(?:(?i))+a/'];
        yield 'option scope' => ['pattern' => '/(?:(?i:a))+b/', 'expected' => '/(?i:a)+b/'];
        yield 'one literal' => ['pattern' => '/(?:a)+/', 'expected' => '/a+/'];
        yield 'one character under u' => ['pattern' => "/(?:\u{E9})+/u", 'expected' => "/\u{E9}+/u"];
        yield 'one class' => ['pattern' => '/(?:[0-9])+/', 'expected' => '/\d+/'];
        yield 'one capturing group' => ['pattern' => '/(?:(a))+b/', 'expected' => '/(a)+b/'];
        yield 'grouped alternation' => ['pattern' => '/(?:(?:a|b))+/', 'expected' => '/(?:a|b)+/'];
        yield 'one dot' => ['pattern' => '/(?:.)+/', 'expected' => '/.+/'];
        yield 'one class kept' => ['pattern' => '/(?:[ab])+/', 'expected' => '/[ab]+/'];
        yield 'one property' => ['pattern' => '/(?:\pL)+/', 'expected' => '/\pL+/'];
        yield 'one control character' => ['pattern' => '/(?:\cA)+/', 'expected' => '/\cA+/'];
        yield 'one reference' => ['pattern' => '/(a)(?:\1)+/', 'expected' => '/(a)\g{1}+/'];
        yield 'one call' => ['pattern' => '/(a)(?:(?1))+/', 'expected' => '/(a)(?1)+/'];
        yield 'one conditional' => ['pattern' => '/(a)?(?:(?(1)b|c)){1,4}/', 'expected' => '/(a)?(?(1)b|c){1,4}/'];
        yield 'one script run' => ['pattern' => '/(?:(*sr:a))+/', 'expected' => '/(*script_run:a)+/'];
        yield 'option scope over a sequence' => ['pattern' => '/(?:(?i:a.))+b/', 'expected' => '/(?i:a.)+b/'];
    }

    /**
     * An option set with no colon, "(?i)", holds to the end of the group
     * it stands in: unwrapped, "(?:(?i)a)b" would read "b" without case too.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideGroupsSettingOptions')]
    public function test_group_keeps_its_parentheses_when_it_sets_an_option(string $pattern, string $expected, array $subjects): void
    {
        $modernized = $this->modernize($pattern);

        $this->assertSame($expected, $modernized);
        foreach ($subjects as $subject) {
            $this->assertSame(
                [preg_match($pattern, $subject, $original), $original],
                [preg_match($modernized, $subject, $rewritten), $rewritten],
                \sprintf('%s modernized as %s differs on %s.', $pattern, $modernized, json_encode($subject)),
            );
        }
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: list<string>}>
     */
    public static function provideGroupsSettingOptions(): iterable
    {
        yield 'caseless' => ['pattern' => '/(?:(?i)a)b/', 'expected' => '/(?:(?i)a)b/', 'subjects' => ['aB', 'AB', 'Ab']];
        yield 'no auto capture' => ['pattern' => '/(?:(?n)a)(b)/', 'expected' => '/(?:(?n)a)(b)/', 'subjects' => ['ab']];
        yield 'reset' => ['pattern' => '/(?i)(?:(?^)a)b/', 'expected' => '/(?i)(?:(?^)a)b/', 'subjects' => ['aB', 'AB']];
        yield 'ungreedy' => ['pattern' => '/(?:(?U)a+)a+/', 'expected' => '/(?:(?U)a+)a+/', 'subjects' => ['aaaa']];
        yield 'dot all' => ['pattern' => '/(?:(?s)a)./', 'expected' => '/(?:(?s)a)./', 'subjects' => ["a\n", 'ab']];
        yield 'an option alone' => ['pattern' => '/(?:(?i))b/', 'expected' => '/(?:(?i))b/', 'subjects' => ['B', 'b']];
        yield 'an option set and unset' => ['pattern' => '/(?:(?i)a(?-i))b/', 'expected' => '/(?:(?i)a(?-i))b/', 'subjects' => ['aB', 'Ab']];
        yield 'before an alternative' => ['pattern' => '/(?:(?i)a)|b/', 'expected' => '/(?:(?i)a)|b/', 'subjects' => ['B', 'A']];
        yield 'in an alternative' => ['pattern' => '/(?:a(?i)|b)c/', 'expected' => '/(?:a(?i)|b)c/', 'subjects' => ['aC', 'bC']];
        yield 'after a character' => ['pattern' => '/x(?:(?i)a)b/', 'expected' => '/x(?:(?i)a)b/', 'subjects' => ['xaB', 'xAb']];
        yield 'in a nested group' => ['pattern' => '/(?:x(?:y(?i)))z/', 'expected' => '/x(?:y(?i))z/', 'subjects' => ['xyZ', 'xyz']];
        yield 'in a group nested first' => ['pattern' => '/(?:(?:(?i)a)b)c/', 'expected' => '/(?:(?i)a)bc/', 'subjects' => ['abC', 'aBc', 'Abc']];
        yield 'in a group with options' => ['pattern' => '/(?i:(?:(?s)a)b.)/', 'expected' => '/(?i:(?:(?s)a)b.)/', 'subjects' => ["ab\n", 'aBc']];
        yield 'in a nested sequence' => ['pattern' => '/(?:(?:a.)(?i)b)c/', 'expected' => '/(?:a.(?i)b)c/', 'subjects' => ['axbC', 'axBc']];
        yield 'in a lookahead' => ['pattern' => '/(?=(?:(?i)a))a/', 'expected' => '/(?=(?:(?i)a))a/', 'subjects' => ['a', 'A']];
        yield 'in a quantified group' => ['pattern' => '/(?:(?i)a)+b/', 'expected' => '/(?:(?i)a)+b/', 'subjects' => ['AaB', 'Aab']];
    }

    /**
     * In a lookbehind, "(?(c)X)" has the length of X alone, where
     * "(?(c)X|)" may also be empty: a modernized "yes" branch writes no
     * "|" its source did not write.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideConditionalsWithoutNoBranch')]
    public function test_conditional_keeps_writing_no_bar_it_did_not_write(string $pattern, string $expected, array $subjects): void
    {
        // Before PCRE2 10.43 a lookbehind whose conditional may be empty has
        // no fixed length: the match results compared below would both be
        // false.
        $this->requiresCompile($pattern);

        $modernized = $this->regexService->parse($pattern)->accept(new Modernizer());

        foreach ([PatternPrinter::normalized(), PatternPrinter::asWritten()] as $printer) {
            $printed = $modernized->accept($printer);
            $this->assertSame($expected, $printed);
            foreach ($subjects as $subject) {
                $this->assertSame(
                    [preg_match($pattern, $subject, $original), $original],
                    [preg_match($printed, $subject, $rewritten), $rewritten],
                    \sprintf('%s modernized as %s differs on %s.', $pattern, $printed, json_encode($subject)),
                );
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: list<string>}>
     */
    public static function provideConditionalsWithoutNoBranch(): iterable
    {
        yield 'a lookahead condition and a grouped "yes" branch' => ['pattern' => '/(?<!(?(?=b)(?:bb)))c/', 'expected' => '/(?<!(?(?=b)bb))c/', 'subjects' => ['c', 'bc', 'bbc']];
        yield 'a group condition and a grouped "yes" branch' => ['pattern' => '/(a)?(?<!(?(1)(?:a)))c/', 'expected' => '/(a)?(?<!(?(1)a))c/', 'subjects' => ['c', 'ac']];
        yield 'a "no" branch written empty' => ['pattern' => '/(a)?(?<!(?(1)(?:a)|))c/', 'expected' => '/(a)?(?<!(?(1)a|))c/', 'subjects' => ['c', 'ac']];
        yield 'a "no" branch written' => ['pattern' => '/(a)?(?<!(?(1)(?:a)|b))c/', 'expected' => '/(a)?(?<!(?(1)a|b))c/', 'subjects' => ['c', 'ac', 'bc']];
        yield 'no "|" after a space x skips' => ['pattern' => '/(a)?(?<!(?(1)(?:a) ))c/x', 'expected' => '/(a)?(?<!(?(1)a))c/x', 'subjects' => ['c', 'ac']];
        yield 'a "no" branch written empty after a space x skips' => ['pattern' => '/(a)?(?<!(?(1)(?:a) |))c/x', 'expected' => '/(a)?(?<!(?(1)a|))c/x', 'subjects' => ['c', 'ac']];
        yield 'a conditional with no "|" in the "no" branch of another' => ['pattern' => '/(a)?(?<!(?(1)(?:a)|(?(?=x)(?:xx))))c/', 'expected' => '/(a)?(?<!(?(1)a|(?(?=x)xx)))c/', 'subjects' => ['c', 'ac', 'xxc']];
        yield 'a conditional with a "no" branch written empty in the "no" branch of another' => ['pattern' => '/(a)?(?<!(?(1)(?:a)|(?(?=x)(?:xx)|)))c/', 'expected' => '/(a)?(?<!(?(1)a|(?(?=x)xx|)))c/', 'subjects' => ['c', 'ac', 'xxc']];
    }

    /**
     * @return iterable<string, array{pattern: string, accepted: string, rejected: string}>
     */
    public static function provideGroupedAlternations(): iterable
    {
        yield 'anchored validation' => ['pattern' => '/^(?:admin|user)$/', 'accepted' => 'admin', 'rejected' => 'admin-evil'];
        yield 'absolute anchors' => ['pattern' => '/\\A(?:admin|user)\\z/', 'accepted' => 'user', 'rejected' => 'evil-user'];
        yield 'nested groups' => ['pattern' => '/^(?:(?:admin|user))$/', 'accepted' => 'user', 'rejected' => 'evil-user'];
        yield 'sequence prefix and suffix' => ['pattern' => '/^pre(?:foo|bar)post$/', 'accepted' => 'prebarpost', 'rejected' => 'prefoo'];
        yield 'empty alternative' => ['pattern' => '/^(?:admin|)$/', 'accepted' => '', 'rejected' => 'admin-evil'];
        yield 'quantified alternative' => ['pattern' => '/^(?:ab|cd)+$/', 'accepted' => 'abcd', 'rejected' => 'ab-evil'];
        yield 'modernized children' => ['pattern' => '/^(?:[0-9]|user)$/', 'accepted' => '1', 'rejected' => '1-evil'];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLiteralBackslashes(): iterable
    {
        yield 'negated validation class' => ['pattern' => '~\A[^/\\\\]+\z~'];
        yield 'positive class' => ['pattern' => '~\A[/\\\\]+\z~'];
        yield 'standalone' => ['pattern' => '~\A\\\\\z~'];
        yield 'before punctuation' => ['pattern' => '~\A\\\\@\z~'];
        yield 'quoted run' => ['pattern' => '~\A\Q\@\E\z~'];
    }

    private function assertMatchesOriginalBehavior(string $original, string $modernized): void
    {
        // Simple test: both should match or not match the same test strings
        $testStrings = ['123', 'abc', '123-abc@gmail.com', '@name:', 'aa'];

        foreach ($testStrings as $test) {
            $originalMatches = preg_match($original, $test) > 0;
            $modernizedMatches = preg_match($modernized, $test) > 0;
            $this->assertSame($originalMatches, $modernizedMatches, "Mismatch for test string: $test");
        }
    }

    private function modernize(string $pattern, ?string $locale = null): string
    {
        $ast = $this->regexService->parse($pattern);
        $modernized = $ast->accept(new Modernizer(null === $locale ? null : PcreTarget::runtime()->withLocale($locale)));

        return $modernized->accept(new PatternPrinter());
    }
}
