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
use PHPRegex\Optimizer\RewriteKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the "simplify" option takes out of a pattern: the class around one
 * character, a member another one covers, a flag "i" with no letter to
 * read, a backslash that says nothing, and an item written once more before
 * its own repeat.
 */
final class SimplerPatternTest extends TestCase
{
    /**
     * @param non-empty-list<string> $subjects texts the pattern finds something in, and texts it does not
     * @param list<RewriteKind>      $kinds
     */
    #[Test]
    #[DataProvider('provideClassesOfOneCharacter')]
    #[DataProvider('provideCoveredMembers')]
    #[DataProvider('provideFlagsWithNothingToRead')]
    #[DataProvider('provideIdleBackslashes')]
    #[DataProvider('provideItemsBeforeTheirRepeat')]
    public function test_a_simpler_pattern_is_written(string $pattern, string $expected, array $subjects, array $kinds): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $result = (new Optimizer())->optimize($pattern);
        $this->assertSame($expected, $result->optimized);
        $this->assertSame($kinds, $result->kinds);

        // The option off, another rewrite may still be made: "_____+" is "_{4}_+".
        $this->assertNotSame($expected, (new Optimizer())->optimize($pattern, new OptimizerOptions(simplify: false))->optimized);
        $this->assertSame($expected, (new Optimizer())->optimize($expected)->optimized, 'A second call has nothing left to do.');
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideClassesOfOneCharacter(): iterable
    {
        $kinds = [RewriteKind::ClassOfOne];
        yield 'a type' => ['pattern' => '/a[\s]+b/', 'expected' => '/a\s+b/', 'subjects' => ['a b', "a\t\nb", 'ab'], 'kinds' => $kinds];
        yield 'a type, negated' => ['pattern' => '/a[^\d]b/', 'expected' => '/a\Db/', 'subjects' => ['axb', 'a1b'], 'kinds' => $kinds];
        yield 'a negated type, negated' => ['pattern' => '/a[^\S]b/', 'expected' => '/a\sb/', 'subjects' => ['a b', 'axb'], 'kinds' => $kinds];
        yield 'a type under u' => ['pattern' => '/[\w]+/u', 'expected' => '/\w+/u', 'subjects' => ['é_1', '-'], 'kinds' => $kinds];
        yield 'a letter' => ['pattern' => '/x[a]*y/', 'expected' => '/xa*y/', 'subjects' => ['xaay', 'xy', 'xby'], 'kinds' => $kinds];
        yield 'a letter under i' => ['pattern' => '/x[k]y/i', 'expected' => '/xky/i', 'subjects' => ['XKY', 'xky', 'xy'], 'kinds' => $kinds];
        yield 'a digit' => ['pattern' => '/v[1]\.x/', 'expected' => '/v1\.x/', 'subjects' => ['v1.x', 'v2.x'], 'kinds' => $kinds];
        yield 'an underscore' => ['pattern' => '/a[_]b/', 'expected' => '/a_b/', 'subjects' => ['a_b', 'a-b'], 'kinds' => $kinds];
        yield 'a letter past ASCII under u' => ['pattern' => '/x[é]y/u', 'expected' => '/xéy/u', 'subjects' => ['xéy', 'xey'], 'kinds' => $kinds];
        yield 'a property' => ['pattern' => '/^[\p{L}]+$/u', 'expected' => '/^\p{L}+$/u', 'subjects' => ['été', 'a1'], 'kinds' => $kinds];
        yield 'a property, negated' => ['pattern' => '/^[^\p{L}]+$/', 'expected' => '/^\P{L}+$/', 'subjects' => ['1-', 'a1'], 'kinds' => $kinds];
        yield 'a negated property, negated' => ['pattern' => '/^[^\P{L}]+$/', 'expected' => '/^\p{L}+$/', 'subjects' => ['ab', 'a1'], 'kinds' => $kinds];
        yield 'a property of one letter, negated' => ['pattern' => '/^[^\pN]+$/', 'expected' => '/^\PN+$/', 'subjects' => ['ab', 'a1'], 'kinds' => $kinds];
        yield 'an escaped line feed' => ['pattern' => '/a[\n]b/', 'expected' => '/a\nb/', 'subjects' => ["a\nb", 'ab'], 'kinds' => $kinds];
        yield 'a letter written by its number' => ['pattern' => '/a[\x41]b/', 'expected' => '/a\x41b/', 'subjects' => ['aAb', 'aab'], 'kinds' => $kinds];
        yield 'two of them' => ['pattern' => '/[\d]+[\s]*/', 'expected' => '/\d+\s*/', 'subjects' => ['12 ', 'a'], 'kinds' => $kinds];
        yield 'one in a capture' => ['pattern' => '/([\w])-/', 'expected' => '/(\w)-/', 'subjects' => ['ab-', '-'], 'kinds' => $kinds];
        yield 'laid out under x' => ['pattern' => "/a [\\s] # one\n b/x", 'expected' => "/a \\s # one\n b/x", 'subjects' => ['a b', 'ab'], 'kinds' => $kinds];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideCoveredMembers(): iterable
    {
        $kinds = [RewriteKind::CoveredMember];
        yield 'white space beside its type' => ['pattern' => '/[\s\t\n;]+/', 'expected' => '/[\s;]+/', 'subjects' => ["a \t\n;b", 'ab'], 'kinds' => $kinds];
        yield 'digits and the underscore beside a word character' => ['pattern' => '/[\w\d_-]+/', 'expected' => '/[\w-]+/', 'subjects' => ['a_1-', '+'], 'kinds' => $kinds];
        yield 'letters beside a word character' => ['pattern' => '/[a-z\w.]+/', 'expected' => '/[\w.]+/', 'subjects' => ['aB.', '+'], 'kinds' => $kinds];
        yield 'digits beside a word character, negated' => ['pattern' => '/[^\w\d.]+/', 'expected' => '/[^\w.]+/', 'subjects' => ['+-', 'a1.'], 'kinds' => $kinds];
        yield 'capitals under i' => ['pattern' => '/^[a-fA-F-]+$/i', 'expected' => '/^[a-f-]+$/i', 'subjects' => ['aB-', '1'], 'kinds' => $kinds];
        yield 'capitals first, under i' => ['pattern' => '/^[J-Zj-z.]+$/i', 'expected' => '/^[J-Z.]+$/i', 'subjects' => ['kR.', '1'], 'kinds' => $kinds];
        yield 'letters beside a word character, by name' => ['pattern' => '/^[\w[:alpha:]-]+$/', 'expected' => '/^[\w-]+$/', 'subjects' => ['aB-', '+'], 'kinds' => $kinds];
        yield 'small letters and capitals beside every letter' => ['pattern' => '/^[[:upper:][:lower:][:alpha:]-]+$/', 'expected' => '/^[[:alpha:]-]+$/', 'subjects' => ['aB-', '1'], 'kinds' => $kinds];
        yield 'all but a word character beside all but a letter' => ['pattern' => '/^[\W[:^alpha:]_]+$/', 'expected' => '/^[[:^alpha:]]+$/', 'subjects' => ['1_-', 'a'], 'kinds' => $kinds];
        yield 'capitals under i and u' => ['pattern' => '/^[a-zA-Z.]+$/iu', 'expected' => '/^[a-z.]+$/iu', 'subjects' => ['aB.', "\u{212A}\u{17F}", '1'], 'kinds' => $kinds];
        yield 'one letter in both cases under i' => ['pattern' => '/[aA.]b/i', 'expected' => '/[a.]b/i', 'subjects' => ['AB', '.b', 'b'], 'kinds' => $kinds];
        yield 'a letter beside a property' => ['pattern' => '/[\p{L}a-z.]+/u', 'expected' => '/[\p{L}.]+/u', 'subjects' => ['éa.', '1'], 'kinds' => $kinds];
        yield 'the ten digits beside those of Unicode' => ['pattern' => '/[\d0-9a-f]+/u', 'expected' => '/[\da-f]+/u', 'subjects' => ["\u{663}a", '-'], 'kinds' => $kinds];
        yield 'all but a type, then the type alone' => ['pattern' => '/x[\s\t]+y/', 'expected' => '/x\s+y/', 'subjects' => ["x\t y", 'xy'], 'kinds' => [RewriteKind::CoveredMember, RewriteKind::ClassOfOne]];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideFlagsWithNothingToRead(): iterable
    {
        $kinds = [RewriteKind::UnusedFlag];
        yield 'i beside a type' => ['pattern' => '/\W+/i', 'expected' => '/\W+/', 'subjects' => ['a-b', 'ab'], 'kinds' => $kinds];
        yield 'i beside digits and signs' => ['pattern' => '/^\d{2}:[0-5]\d$/i', 'expected' => '/^\d{2}:[0-5]\d$/', 'subjects' => ['12:34', '12:74'], 'kinds' => $kinds];
        yield 'i under u' => ['pattern' => '/^\s+|\s+$/iu', 'expected' => '/^\s+|\s+$/u', 'subjects' => [' a ', 'a'], 'kinds' => $kinds];
        yield 'i beside a flag that is read' => ['pattern' => '/<.+>/si', 'expected' => '/<.+>/s', 'subjects' => ["<a\nb>", 'a'], 'kinds' => $kinds];
        yield 'i beside a property in a class of its own' => ['pattern' => '/^[\p{L}]+-$/i', 'expected' => '/^\p{L}+-$/', 'subjects' => ['aB-', '1-'], 'kinds' => [RewriteKind::UnusedFlag, RewriteKind::ClassOfOne]];
        yield 'i, then all but a property' => ['pattern' => '/^[^\p{L}]{1,}$/i', 'expected' => '/^\P{L}+$/', 'subjects' => ['12', 'a1'], 'kinds' => [RewriteKind::ShortQuantifier, RewriteKind::UnusedFlag, RewriteKind::ClassOfOne]];
        yield 'i beside letters a type holds' => ['pattern' => '/^[\D[:^space:]a-z]+-$/i', 'expected' => '/^[\D[:^space:]]+-$/', 'subjects' => ['aB-', '-'], 'kinds' => [RewriteKind::CoveredMember, RewriteKind::UnusedFlag]];
        yield 'i beside a capture' => ['pattern' => '/^(\d+)-(.*)$/i', 'expected' => '/^(\d+)-(.*)$/', 'subjects' => ['12-aB', 'x'], 'kinds' => $kinds];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideIdleBackslashes(): iterable
    {
        $kinds = [RewriteKind::Respelled];
        yield 'a percent sign' => ['pattern' => '/^\%/', 'expected' => '/^%/', 'subjects' => ['%a', 'a%'], 'kinds' => $kinds];
        yield 'a dot in a class' => ['pattern' => '/[^\.]+/', 'expected' => '/[^.]+/', 'subjects' => ['a.b', '.'], 'kinds' => $kinds];
        yield 'several backslashes' => ['pattern' => '/\<a\ href\=\"[^\"]+\"\>/', 'expected' => '/<a href="[^"]+">/', 'subjects' => ['<a href="b">', '<a>'], 'kinds' => $kinds];
        yield 'a slash under another delimiter' => ['pattern' => '~\/a\-b~', 'expected' => '~/a-b~', 'subjects' => ['/a-b', 'ab'], 'kinds' => $kinds];
        yield 'beside a capture and a reference' => ['pattern' => '/([\'\"])\:\1/', 'expected' => '/([\'"]):\1/', 'subjects' => ['":"', '":\''], 'kinds' => $kinds];
        yield 'one in each of two branches' => ['pattern' => '/\@a|b\#/', 'expected' => '/@a|b#/', 'subjects' => ['@a', 'b#', 'a'], 'kinds' => $kinds];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideItemsBeforeTheirRepeat(): iterable
    {
        $kinds = [RewriteKind::RunCounted];
        yield 'before a star' => ['pattern' => '/\.\.*x/', 'expected' => '/\.+x/', 'subjects' => ['...x', '.x', 'x'], 'kinds' => $kinds];
        yield 'before a lazy star' => ['pattern' => '/\d\d*?x/', 'expected' => '/\d+?x/', 'subjects' => ['12x', 'x'], 'kinds' => $kinds];
        yield 'before a possessive star' => ['pattern' => '/\d\d*+x/', 'expected' => '/\d++x/', 'subjects' => ['12x', 'x'], 'kinds' => $kinds];
        yield 'five times' => ['pattern' => '/_____+/', 'expected' => '/_{5,}/', 'subjects' => ['______', '____'], 'kinds' => $kinds];
        yield 'before a range' => ['pattern' => '/^\d\d{1,2}$/', 'expected' => '/^\d{2,3}$/', 'subjects' => ['12', '123', '1', '1234'], 'kinds' => $kinds];
        yield 'a group' => ['pattern' => '/^(?:ab)(?:ab)*$/', 'expected' => '/^(?:ab)+$/', 'subjects' => ['abab', 'ab', ''], 'kinds' => [RewriteKind::GroupRemoved, RewriteKind::RunCounted]];
        yield 'the end of a word' => ['pattern' => '/^foo*$/', 'expected' => '/^fo+$/', 'subjects' => ['fo', 'fooo', 'f'], 'kinds' => $kinds];
        yield 'the end of a word, several times' => ['pattern' => '/^a-----+$/', 'expected' => '/^a-{5,}$/', 'subjects' => ['a-----', 'a----'], 'kinds' => $kinds];
    }

    /**
     * What looks as if it said nothing, and changes what the pattern finds
     * when it goes.
     */
    #[Test]
    #[DataProvider('provideWhatSaysSomething')]
    public function test_what_says_something_stays(string $pattern, string $without, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        preg_match($without, $subject, $others);
        $this->assertSame('No error', preg_last_error_msg());
        $this->assertNotSame($matches, $others);

        $this->assertSame($pattern, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideWhatSaysSomething(): iterable
    {
        yield 'a number sign under x' => ['pattern' => '/a[#]b/x', 'without' => '/a#b/x', 'subject' => 'a#b'];
        yield 'a backspace' => ['pattern' => '/a[\b]/', 'without' => '/a\b/', 'subject' => "a\x08"];
        yield 'a digit after a reference' => ['pattern' => '/(a)\1[2]/', 'without' => '/(a)\12/', 'subject' => 'aa2'];
        yield 'a digit that would be a count' => ['pattern' => '/a{[2]}/', 'without' => '/a{2}/', 'subject' => 'a{2}'];
        yield 'a digit of a longer escape' => ['pattern' => '/\x4[1]/', 'without' => '/\x41/', 'subject' => "\x041"];
        yield 'an i a letter reads' => ['pattern' => '/\d+px/i', 'without' => '/\d+px/', 'subject' => '12PX'];
        yield 'an i a letter of a class reads' => ['pattern' => '/\d+[pq]*;/i', 'without' => '/\d+[pq]*;/', 'subject' => '12Pq;'];
        yield 'an i a letter written by its number reads' => ['pattern' => '/\d\x{70}/i', 'without' => '/\d\x{70}/', 'subject' => '1P'];
        yield 'an i a letter past ASCII reads under u' => ['pattern' => '/^é+$/iu', 'without' => '/^é+$/u', 'subject' => 'éÉ'];
        yield 'a backslash before a space under x' => ['pattern' => '/a\ b/x', 'without' => '/a b/x', 'subject' => 'a b'];
        yield 'one before a quantifier' => ['pattern' => '/a\{2}/', 'without' => '/a{2}/', 'subject' => 'a{2}'];
        yield 'an item before one that may not be there' => ['pattern' => '/aa?/', 'without' => '/a+/', 'subject' => 'aaa'];
        yield 'a capture before its repeat' => ['pattern' => '/^(a)(a)*$/', 'without' => '/^(a)+$/', 'subject' => 'aaa'];
    }

    /**
     * What is put there to be seen, or has no shorter spelling.
     */
    #[Test]
    #[DataProvider('provideWhatIsWrittenToBeSeen')]
    public function test_what_is_written_to_be_seen_stays(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));

        $this->assertSame($pattern, (new Optimizer())->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideWhatIsWrittenToBeSeen(): iterable
    {
        yield 'a dot in a class' => ['pattern' => '/a[.]b/', 'subject' => 'a.b'];
        yield 'a space in a class' => ['pattern' => '/a[ ]b/', 'subject' => 'a b'];
        yield 'all but one character' => ['pattern' => '/a[^b]/', 'subject' => 'ac'];
        yield 'a POSIX class' => ['pattern' => '/[[:alpha:]]b/', 'subject' => 'ab'];
        yield 'an i beside an option that takes it off' => ['pattern' => '/\d(?-i)-/i', 'subject' => '1-'];
        yield 'a backslash before the delimiter' => ['pattern' => '~a\~b~', 'subject' => 'a~b'];
        yield 'an item before a repeat of another' => ['pattern' => '/ab*/', 'subject' => 'abb'];
        yield 'a quoted run, and what follows it' => ['pattern' => '/^\Qa[b]\E\-c/', 'subject' => 'a[b]-c'];
    }

    /**
     * A flag that goes takes nothing out of a quoted run, and none of the
     * backslashes beside it.
     */
    #[Test]
    public function test_a_quoted_run_stays_where_a_flag_goes(): void
    {
        $this->assertFindTheSame('/^\Qa[b]\E\d/s', '/^\Qa[b]\E\d/', ['a[b]1', 'ab1']);

        $this->assertSame('/^\Qa[b]\E\d/', (new Optimizer())->optimize('/^\Qa[b]\E\d/s')->optimized);
    }

    /**
     * A pattern the check refuses with these rewrites is still given the
     * others, as it is where the option is off.
     *
     * @param non-empty-list<string> $subjects
     * @param list<RewriteKind>      $kinds
     */
    #[Test]
    #[DataProvider('provideRefusedRewrites')]
    public function test_the_option_costs_no_other_rewrite(string $pattern, string $expected, array $subjects, array $kinds): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $result = (new Optimizer())->optimize($pattern);
        $this->assertSame($expected, $result->optimized);
        $this->assertSame($kinds, $result->kinds);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>, kinds: list<RewriteKind>}>
     */
    public static function provideRefusedRewrites(): iterable
    {
        yield 'a repeat of a type before another repeat' => ['pattern' => '/x*+[^\w][^\w][^\w][^\w][^\w]*?ab/', 'expected' => '/x*+[^\w]{4}[^\w]*?ab/', 'subjects' => ['----ab', '---ab'], 'kinds' => [RewriteKind::RunCounted]];
        yield 'one that loses a flag and a backslash too' => ['pattern' => '/\%x*+[^\w][^\w][^\w][^\w][^\w]*?ab/s', 'expected' => '/%x*+[^\w]{4}[^\w]*?ab/', 'subjects' => ['%----ab', '%---ab'], 'kinds' => [RewriteKind::RunCounted, RewriteKind::UnusedFlag]];
    }

    /**
     * With no check of the result, a rewrite is made only where nothing in
     * the pattern may tell the two apart.
     */
    #[Test]
    #[DataProvider('provideRewritesOnlyACheckWouldRefuse')]
    public function test_an_unchecked_rewrite_finds_what_the_pattern_does(string $pattern, string $without, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(0, preg_match($without, $subject));

        $this->assertSame($pattern, (new Optimizer())->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideRewritesOnlyACheckWouldRefuse(): iterable
    {
        // The first of two branches may be tried again, and not one of a
        // possessive repeat.
        yield 'an alternation before its own possessive repeat' => ['pattern' => '/(?:a|ab)(?:a|ab)*+c/', 'without' => '/(?:a|ab)++c/', 'subject' => 'abc'];
        yield 'one that may match nothing' => ['pattern' => '/^(?:|a)(?:|a)*+b/', 'without' => '/^(?:|a)++b/', 'subject' => 'ab'];
        yield 'a repeat before its own possessive repeat' => ['pattern' => '/(?:ab?)(?:ab?)*+b/', 'without' => '/(?:ab?)++b/', 'subject' => 'ab'];
        // PCRE2 makes "\R*" possessive before "\s", and not before a class.
        yield 'a class of a space after a newline sequence' => ['pattern' => '/a\R*[\s]b/', 'without' => '/a\R*\sb/', 'subject' => "a\nb"];
    }

    /**
     * The same rewrites, where nothing tells the two apart.
     *
     * @param non-empty-list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideRewritesThatNeedNoCheck')]
    public function test_an_unchecked_rewrite_is_made_where_nothing_tells_the_two_apart(string $pattern, string $expected, array $subjects): void
    {
        $this->assertFindTheSame($pattern, $expected, $subjects);

        $this->assertSame($expected, (new Optimizer())->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: non-empty-list<string>}>
     */
    public static function provideRewritesThatNeedNoCheck(): iterable
    {
        yield 'a word before its own possessive repeat' => ['pattern' => '/(?:ab)(?:ab)*+c/', 'expected' => '/(?:ab)++c/', 'subjects' => ['ababc', 'abc', 'ac']];
        yield 'an alternation before its own greedy repeat' => ['pattern' => '/(?:a|ab)(?:a|ab)*c/', 'expected' => '/(?:a|ab)+c/', 'subjects' => ['abac', 'abc', 'bc']];
        yield 'a class of a digit after a newline sequence' => ['pattern' => '/a\R*[\d]b/', 'expected' => '/a\R*\db/', 'subjects' => ["a\n1b", "a\r\n\n1b", 'a1b', "a\nb"]];
    }

    /**
     * @param non-empty-list<string> $subjects
     */
    private function assertFindTheSame(string $pattern, string $expected, array $subjects): void
    {
        $found = 0;
        foreach ($subjects as $subject) {
            $count = preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
            $this->assertIsInt($count, preg_last_error_msg());
            $this->assertSame($count, preg_match_all($expected, $subject, $kept, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL), $expected.' on '.json_encode($subject));
            $this->assertSame($matches, $kept, $expected.' on '.json_encode($subject));
            $found += $count > 0 ? 1 : 0;
        }
        $this->assertGreaterThan(0, $found, 'No subject shows what the pattern finds.');
        $this->assertLessThan(\count($subjects), $found, 'No subject shows what the pattern leaves.');
    }
}
