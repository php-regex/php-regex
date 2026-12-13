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

namespace PHPRegex\Tests\Unit\Parser\Printer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Printer\PatternFormatter;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PatternEquivalence;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every printer writes back a pattern PHP compiles and that matches what
 * the pattern it was given matches. Each row is a pattern some printer
 * once wrote back as another pattern, or as one PHP refused, with subjects
 * that tell the two apart; each is checked against preg_match_all, here
 * with PHP 8.4.26 and PCRE2 10.49.
 */
final class PatternPrinterRoundTripTest extends TestCase
{
    use PcreGates;

    #[Test]
    public function test_bracket_markers_stay_bounded_when_source_contains_long_collisions(): void
    {
        $controls = "\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";
        $collision = "\x03".str_repeat("\x04", 4096);
        // Also occupy the first two numbered fallback markers.
        $collision .= "\x03\x04".str_repeat('0', 2 * \PHP_INT_SIZE)."\x04";
        $collision .= "\x03\x04".str_repeat('0', 2 * \PHP_INT_SIZE - 1)."1\x04";
        $pattern = '{(?#'.$controls.$collision.')'.str_repeat('\\{\\}', 512).'}';
        $this->assertSame(1, preg_match($pattern, str_repeat('{}', 512)));
        $this->assertSame(0, preg_match($pattern, 'different'));
        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $printer = PatternPrinter::pretty();
        $printed = $regex->accept($printer);
        $mark = (new \ReflectionProperty(PatternPrinter::class, 'bracketMark'))->getValue($printer);

        $this->assertIsString($mark);
        $this->assertLessThanOrEqual(3 + 2 * \PHP_INT_SIZE, \strlen($mark));
        $this->assertStringNotContainsString($mark, $pattern);
        $this->assertSame(1, preg_match($printed, str_repeat('{}', 512)));
        $this->assertSame(0, preg_match($printed, 'different'));
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideClassBrackets')]
    public function test_a_class_bracket_next_to_a_range_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideClassBrackets(): iterable
    {
        // Unescaped before ":", "." or "=", a "[" opens a POSIX class,
        // whatever the member after it: a range starting with one too.
        yield 'a quoted "[" before a range from ":"' => ['pattern' => '~[\Q[\E:-;:]~', 'subjects' => ['[', ':', ';', 'a']];
        yield 'a quoted "[" before a range from "."' => ['pattern' => '~[\Q[\E.-/.]~', 'subjects' => ['[', '.', '/', 'a']];
        yield 'a quoted "[" before a range from "="' => ['pattern' => '%[\Q[\E=->=]%', 'subjects' => ['[', '=', '>', 'a']];
        yield 'an escaped "[" before a range from ":", under a bracket delimiter' => ['pattern' => '([\[:-;:])', 'subjects' => ['[', ':', ';', 'a']];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideExtendedClassOperations')]
    public function test_an_extended_class_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideExtendedClassOperations(): iterable
    {
        // PCRE2 refuses parentheses nested past a depth in "(?[...])": an
        // operation in parentheses where its precedence needs none counts.
        $nested = str_repeat('\n+[a]&\n+(', 14).'\n&\n'.str_repeat(')', 14);
        yield 'operations nested as deep as PCRE2 reads them' => ['pattern' => '/(?['.$nested.'])/', 'subjects' => ['a', "\n", 'b']];
        // "&" binds tighter than "+", "|", "-" and "^", which bind left to
        // right; "!" binds tightest.
        yield 'an intersection after a union' => ['pattern' => '/(?[[a]+[b]&[c]])/', 'subjects' => ['a', 'b', 'c']];
        yield 'a union in parentheses before an intersection' => ['pattern' => '/(?[([a]+[b])&[b]])/', 'subjects' => ['a', 'b', 'c']];
        yield 'a difference of a difference' => ['pattern' => '/(?[[ab]-[b]-[a]])/', 'subjects' => ['a', 'b']];
        yield 'a difference from a difference in parentheses' => ['pattern' => '/(?[[ab]-([b]-[a])])/', 'subjects' => ['a', 'b']];
        yield 'a complement of an intersection' => ['pattern' => '/(?[!([a]&[ab])&[ab]])/', 'subjects' => ['a', 'b', 'c']];
        yield 'a complement before an intersection' => ['pattern' => '/(?[![a]&[ab]])/', 'subjects' => ['a', 'b', 'c']];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideQuotedBrackets')]
    public function test_a_quoted_bracket_of_the_delimiter_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideQuotedBrackets(): iterable
    {
        // PHP counts the "{" of "\Q{\E": spelled "\{" it would not, and
        // the "}" after it would end the pattern.
        yield 'a quoted brace before a count' => ['pattern' => '{^a\Q{\E2}$}', 'subjects' => ['a{2}', 'aa', 'a{2', '{2}']];
        yield 'a quoted brace before a closing one' => ['pattern' => '{\Q{\E}}', 'subjects' => ['{}', '{', '}']];
        yield 'a quoted run holding a brace and a line break' => ['pattern' => "{\\Q{a\nb\\E}}", 'subjects' => ["{a\nb}", "{a\nb", 'ab}']];
        yield 'a quoted angle bracket before a closing one' => ['pattern' => '<a\Q<\E>b>', 'subjects' => ['a<>b', 'a<b', 'ab']];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideCountedBrackets')]
    public function test_a_bracket_php_counts_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideCountedBrackets(): iterable
    {
        // PHP counts the brackets of the delimiter that a comment, a verb
        // name, a class or a group writes, which no backslash may take:
        // the literal brackets of the body balance them.
        yield 'a brace a comment holds' => ['pattern' => '{a(?#{)b}c}', 'subjects' => ['ab}c', 'abc', 'a}c']];
        yield 'a brace a comment holds, before an escaped star' => ['pattern' => '{(?#{)\*}}', 'subjects' => ['*}', '*', '}']];
        yield 'a brace a verb name holds' => ['pattern' => '{{a(*MARK:})}', 'subjects' => ['{a', 'a', '{']];
        yield 'a brace a control character holds' => ['pattern' => '{\c{}}u', 'subjects' => ['{}', ';}', ';', '}']];
        yield 'a class nested in a class' => ['pattern' => '[[a-d[m-p]]]', 'subjects' => ['a', 'n', '[', ']', 'x']];
        yield 'a class after an intersection, read as text' => ['pattern' => '[[a-z&&[def]]]', 'subjects' => ['a', '&', '[', 'z', '-']];
        yield 'an escaped square bracket starting a range' => ['pattern' => '[[a\[-c]]', 'subjects' => ['[', 'a', 'b', '\\', ']', 'd']];
        yield 'a square bracket a comment holds, after a class' => ['pattern' => '[[\Q[\E:-;:](?#])]', 'subjects' => ['[', ':', ';', 'a']];
        yield 'quoted square brackets the verb names close' => ['pattern' => '[\Q[[\E(*MARK:])(*MARK:])]', 'subjects' => ['[[', '[', 'a']];
        yield 'a negated class of ranges ending a line' => ['pattern' => '[^[!-\/:-@\[-`{-~ ]$]', 'subjects' => ['a', '!', '[', 'a ', '1']];
        yield 'a control backslash before a class' => ['pattern' => '[[^(?1){,2}\.\c\[a] ]', 'subjects' => ['a ', 'b ', "\x1C ", '[ ']];
        yield 'a comment in parentheses under x' => ['pattern' => "(#(\n(*MARK:x)\\.|\\07\\Q{\\nb\\E\\c\\(?R){(*FAIL))xx", 'subjects' => ['.', "\x07{\\nb", 'a']];
        // A lookbehind or an atomic group written by name holds no bracket;
        // its symbol holds a "<" or a ">", which PHP counts under "<>".
        yield 'a lookbehind by name' => ['pattern' => '<b(*plb:a)>', 'subjects' => ['ab', 'b', 'ba']];
        yield 'a negative lookbehind by name' => ['pattern' => '<b(*nlb:a)>', 'subjects' => ['ab', 'b', 'cb']];
        yield 'an atomic group by name' => ['pattern' => '<(*atomic:a|ab)c>', 'subjects' => ['abc', 'ac']];
        yield 'a lookbehind by name in a lookahead' => ['pattern' => '<(*pla:(*plb:a))>', 'subjects' => ['a', 'b']];
        yield 'a lookbehind by name as a condition after a callout' => ['pattern' => '<x(?(?C1)(*plb:x)ab|cd)$>', 'subjects' => ['xab', 'xcd', 'ab']];
        yield 'a non-atomic lookbehind by name' => ['pattern' => '<(*naplb:(.)..|(.)...)(\1|\2)>', 'subjects' => ['abcb', 'abca', 'abcd']];
        yield 'a lookbehind by name holding the bracket a verb name needs' => ['pattern' => '<\[(*MARK:<)\Q[\E(*plb:\Q>\E)(*MARK:[)>', 'subjects' => ['[[>', '[[', '[>']];
        yield 'the word boundaries of a POSIX spelling' => ['pattern' => '<[[:<:]]été[[:>:]]>u', 'subjects' => ['été', 'aété', 'étéa']];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideCommentBrackets')]
    public function test_a_comment_holding_a_bracket_php_counts_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideCommentBrackets(): iterable
    {
        // A comment collapsed to "(?#...)" would drop the bracket that pairs
        // with one of a verb name, which no literal can stand for.
        yield 'a "#" comment closing a brace of a verb name' => ['pattern' => "{(*MARK:{)a # }\n}x", 'subjects' => ['a', 'b']];
        yield 'a "#" comment closing a parenthesis of a verb name' => ['pattern' => "((*MARK:()a # )\n)x", 'subjects' => ['a', 'b']];
        yield 'a "#" comment closing an angle bracket of a verb name' => ['pattern' => "<(*MARK:<)a # >\n>x", 'subjects' => ['a', 'b']];
        yield 'two "#" comment brackets closing two verb names' => ['pattern' => "{(*MARK:{)(*MARK:{) a # }}\n}x", 'subjects' => ['a', 'b']];
        yield 'a "(?#...)" comment opening a brace a verb name closes' => ['pattern' => '{(?#{)\0101\pL.\0(*MARK:})\x{7B}}xu', 'subjects' => ["\x081a.\0{", 'a']];
        yield 'a "(?#...)" comment and a "#" one, under pretty printing' => ['pattern' => "{(?#{)\\10#}\n(?<!b)(?x)(?#c)\\o{7}[ ]}x", 'subjects' => ["\x08\x07 ", 'a']];
        yield 'an escaped bracket in a comment, which PHP does not count' => ['pattern' => "{(*MARK:{)a # \\} }\n}x", 'subjects' => ['a', 'b']];
    }

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideControlBackslashBeforeDelimiter')]
    public function test_a_delimiter_a_control_backslash_hides_from_php_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideControlBackslashBeforeDelimiter(): iterable
    {
        // PHP reads "\c\#" as "\c" then "\#", PCRE as a control character
        // then the "#" that opens a comment: no other spelling of the comment
        // lets PHP read past its "#".
        yield 'a comment after a control backslash' => ['pattern' => '#\c\#c#x', 'subjects' => ["\x1C", 'c', "\x1Cc"]];
        yield 'a comment after a control backslash, in a long pattern' => ['pattern' => '#aaaaaaaaaaaaaaaaaaaaaaaaaaa\c\#c#x', 'subjects' => ["aaaaaaaaaaaaaaaaaaaaaaaaaaa\x1C", 'a']];
        // Laid out, "\c\" no longer hides the ")" closing the group from PHP,
        // which the ")" of the comment then leaves alone: pretty printing
        // writes it on one line.
        yield 'a closing parenthesis after a control backslash, under x' => ['pattern' => "((?:# )\na\\c\\)# {\n:)x", 'subjects' => ["a\x1C:", 'a:']];
        yield 'a parenthesis after a control backslash' => ['pattern' => '(\N\10(?#()(?#c){[a]\101[]]\]\x{100}\c\(?<!b))u', 'subjects' => ["x\x08{aA]]Ā\x1C", 'a']];
    }

    /**
     * The optimizer compares the normalized prints of a pattern and of its
     * rewrite, reading each back: a print PHP would not end where written
     * made it throw.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideOptimizedBrackets')]
    public function test_the_optimizer_reads_back_what_the_printer_writes(string $pattern, array $subjects): void
    {
        $optimized = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern)->optimized;

        $this->assertNotFalse(@preg_match($optimized, ''), $optimized);
        foreach ($subjects as $subject) {
            $this->assertSame(PatternEquivalence::engineRun($pattern, $subject), PatternEquivalence::engineRun($optimized, $subject), $optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideOptimizedBrackets(): iterable
    {
        yield 'a class nested in a class' => ['pattern' => '[[a-d[m-p]]]', 'subjects' => ['a', 'n', '[', ']']];
        yield 'a brace a comment holds' => ['pattern' => '{a(?#{)b}c}', 'subjects' => ['ab}c', 'abc']];
        yield 'a brace a verb name holds' => ['pattern' => '{{a(*MARK:})}', 'subjects' => ['{a', 'a']];
        yield 'an atomic group by name' => ['pattern' => '<(*atomic:a|ab)c>', 'subjects' => ['abc', 'ac']];
        yield 'a quoted brace before a count' => ['pattern' => '{\Q{a\E\nb(*MARK:})}', 'subjects' => ["{a\nb", 'a']];
    }

    /**
     * In a lookbehind, a conditional whose "no" branch is written empty,
     * "(?(c)X|)", is not the one written with no "|": PCRE gives the
     * second the length of its "yes" branch alone.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideEmptyNoBranches')]
    public function test_a_conditional_with_an_empty_no_branch_prints_back_the_same_pattern(string $pattern, array $subjects): void
    {
        $this->assertEveryPrinterKeepsThePattern($pattern, $subjects);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>}>
     */
    public static function provideEmptyNoBranches(): iterable
    {
        yield 'an empty "no" branch in a negative lookbehind' => ['pattern' => '/(?<!(?(?=a)bb|))c/', 'subjects' => ['c', 'bbc']];
        yield 'an empty "no" branch in a lookbehind' => ['pattern' => '/(?<=(?(?=a)bb|))c/', 'subjects' => ['c', 'bbc']];
        yield 'a "no" branch holding only a comment' => ['pattern' => '/(?<!(?(?=a)bb|(?#x)))c/', 'subjects' => ['c', 'bbc']];
        yield 'an empty "no" branch laid out over lines' => ['pattern' => '/(?<!(?(?=a)bbbbbbbbbbbbbbbbbbbbbbbbbb|))c/', 'subjects' => ['c', 'bbc']];
        yield 'no "no" branch in a lookbehind' => ['pattern' => '/(?<!(?(?=a)bb))c/', 'subjects' => ['c', 'bbc']];
        yield 'no "no" branch laid out over lines' => ['pattern' => '/(?<!(?(?=a)bbbbbbbbbbbbbbbbbbbbbbbbbb))c/', 'subjects' => ['c', 'bbc']];
    }

    #[Test]
    #[DataProvider('provideSpellings')]
    public function test_a_printer_writes_the_spelling_it_names(string $printer, string $pattern, string $expected): void
    {
        $this->requiresCompile($pattern);
        $written = RegexParser::create(['cache' => null])->parse($pattern)->accept(match ($printer) {
            'as written' => PatternPrinter::asWritten(),
            'normalized' => PatternPrinter::normalized(),
            'pretty' => PatternPrinter::pretty(),
            default => new PatternPrinter(false, true),
        });

        $this->assertSame($expected, $written);
        $this->assertNotFalse(@preg_match($written, ''), $written);
        foreach (['A', 'a', '1'] as $subject) {
            $this->assertSame(@preg_match($pattern, $subject), @preg_match($written, $subject), \sprintf('Oracle: %s and %s on "%s".', $pattern, $written, $subject));
        }
    }

    /**
     * @return iterable<string, array{printer: string, pattern: string, expected: string}>
     */
    public static function provideSpellings(): iterable
    {
        // A collapsed comment writes a bracket it held only where a verb name
        // needs it, and a ")" in a "#" comment, which ends as it did.
        yield 'a collapsed comment closing a verb name' => ['printer' => 'collapsed', 'pattern' => "{(*MARK:{)a # }\n}x", 'expected' => '{(*MARK:{)a(?#...})}x'];
        yield 'a collapsed comment holding a pair' => ['printer' => 'collapsed', 'pattern' => "{a # {}\n}x", 'expected' => '{a(?#...)}x'];
        yield 'a collapsed "#" comment closing a parenthesis' => ['printer' => 'collapsed', 'pattern' => "((*MARK:()a # )\nb)x", 'expected' => "((*MARK:()a#...)\nb)x"];
        // An extended class has parentheses only where precedence needs them.
        yield 'a complement of a complement' => ['printer' => 'normalized', 'pattern' => '/(?[!![a]])/', 'expected' => '/(?[!![a]])/'];
        yield 'a complement of an intersection' => ['printer' => 'normalized', 'pattern' => '/(?[!([a]&[ab])])/', 'expected' => '/(?[!([a]&[ab])])/'];
        yield 'a complement in parentheses' => ['printer' => 'normalized', 'pattern' => '/(?[(![a])&[ab]])/', 'expected' => '/(?[![a]&[ab]])/'];
        yield 'an intersection on the right of one' => ['printer' => 'normalized', 'pattern' => '/(?[[a]&([b]&[c])])/', 'expected' => '/(?[[a]&([b]&[c])])/'];
        yield 'an intersection on the left of one' => ['printer' => 'normalized', 'pattern' => '/(?[([a]&[b])&[c]])/', 'expected' => '/(?[[a]&[b]&[c]])/'];
        yield 'an intersection in a union' => ['printer' => 'normalized', 'pattern' => '/(?[[a]+([b]&[c])])/', 'expected' => '/(?[[a]+[b]&[c]])/'];
        yield 'a union in an intersection' => ['printer' => 'normalized', 'pattern' => '/(?[([a]+[b])&[c]])/', 'expected' => '/(?[([a]+[b])&[c]])/'];
        yield 'a difference on the right of one' => ['printer' => 'normalized', 'pattern' => '/(?[[a]-([b]-[c])])/', 'expected' => '/(?[[a]-([b]-[c])])/'];
        yield 'a difference on the left of one' => ['printer' => 'normalized', 'pattern' => '/(?[([a]-[b])-[c]])/', 'expected' => '/(?[[a]-[b]-[c]])/'];
        // A "[" that starts a range keeps the spelling it was written with.
        yield 'an escaped "[" starting a range, as written' => ['printer' => 'as written', 'pattern' => '/[a\[-c]/', 'expected' => '/[a\[-c]/'];
        yield 'an escaped "[" starting a range, pretty printed under "["' => ['printer' => 'pretty', 'pattern' => '[[\[-c]\]]', 'expected' => '[[\[-c]\]]'];
        // A property keeps the spaces PCRE2 skips before its "^", which x
        // does not read; the normalized spelling has none.
        yield 'a property with a space before its "^"' => ['printer' => 'as written', 'pattern' => '/\P{ ^Lu}/u', 'expected' => '/\P{ ^Lu}/u'];
        yield 'a property with a tab before its "^"' => ['printer' => 'as written', 'pattern' => "/\\p{\t^Lu}/u", 'expected' => "/\\p{\t^Lu}/u"];
        yield 'a property with spaces around its name' => ['printer' => 'as written', 'pattern' => '/\p{ ^L_u }/u', 'expected' => '/\p{ ^L_u }/u'];
        yield 'a property with a space before its "^", under x' => ['printer' => 'as written', 'pattern' => '/\P{ ^Lu}/xu', 'expected' => '/\P{ ^Lu}/xu'];
        yield 'a property with a space before its "^", in a class' => ['printer' => 'as written', 'pattern' => '/[\P{ ^Lu}]/u', 'expected' => '/[\P{ ^Lu}]/u'];
        yield 'a property with a space before its "^", normalized' => ['printer' => 'normalized', 'pattern' => '/\P{ ^Lu}/u', 'expected' => '/\P{^Lu}/u'];
        // A line feed there would break the line of a pattern written on one.
        yield 'a property with a line feed before its "^"' => ['printer' => 'as written', 'pattern' => "/\\p{\n^Lu}/u", 'expected' => '/\p{^Lu}/u'];
    }

    /**
     * A tree a rewrite built may hold a property over text that is not its
     * own: the printer spells it from the node, as it does with no source.
     * "\p{L}" matches "A" and "\p{^L}" does not, so a node that says one
     * over the text of the other must not print that text back. PCRE2
     * skips the space before a "^" from 10.45.
     */
    #[Test]
    #[DataProvider('providePropertiesOverTextOfAnother')]
    public function test_a_property_is_spelled_from_the_node_where_the_text_under_it_is_not_its_own(string $source, string $prop, bool $negatedSyntax, string $expected, int $matchesA): void
    {
        $this->requiresCompile($expected);
        $this->assertSame($matchesA, preg_match($expected, 'A'), 'Oracle: '.$expected);

        $regex = new RegexNode(new UnicodePropNode($prop, true, 0, \strlen($source), $negatedSyntax), 'u', '/', 0, \strlen($source), $source);

        $this->assertSame($expected, $regex->accept(PatternPrinter::asWritten()));
    }

    /**
     * @return iterable<string, array{source: string, prop: string, negatedSyntax: bool, expected: string, matchesA: int}>
     */
    public static function providePropertiesOverTextOfAnother(): iterable
    {
        yield 'the text of its negation' => ['source' => '\p{L}', 'prop' => '{^L}', 'negatedSyntax' => false, 'expected' => '/\p{^L}/u', 'matchesA' => 0];
        yield 'the text of another escape' => ['source' => '\w{L}', 'prop' => '{L}', 'negatedSyntax' => false, 'expected' => '/\p{L}/u', 'matchesA' => 1];
        yield 'the text of the other letter' => ['source' => '\p{L}', 'prop' => '{L}', 'negatedSyntax' => true, 'expected' => '/\P{^L}/u', 'matchesA' => 1];
        yield 'its own text' => ['source' => '\P{ ^L}', 'prop' => '{L}', 'negatedSyntax' => true, 'expected' => '/\P{ ^L}/u', 'matchesA' => 1];
    }

    #[Test]
    #[DataProvider('provideGroupsByName')]
    public function test_a_group_written_by_name_keeps_it_under_angle_brackets(string $pattern, string $name, string $formatted): void
    {
        $this->requiresCompile($pattern);
        $regex = RegexParser::create(['cache' => null])->parse($pattern);

        $this->assertSame($pattern, $regex->accept(PatternPrinter::asWritten()));
        $this->assertSame($formatted, $regex->accept(PatternPrinter::forFormatting(20)));
        $this->assertStringContainsString($name, $regex->accept(PatternPrinter::forCompacting()));
    }

    /**
     * @return iterable<string, array{pattern: string, name: string, formatted: string}>
     */
    public static function provideGroupsByName(): iterable
    {
        yield 'a lookbehind' => ['pattern' => '<(*positive_lookbehind:foo)bar>', 'name' => '(*positive_lookbehind:', 'formatted' => "<\n    (*positive_lookbehind:\n        foo\n    )\n    bar\n>x"];
        yield 'a negative lookbehind' => ['pattern' => '<b(*negative_lookbehind:a)>', 'name' => '(*negative_lookbehind:', 'formatted' => "<\n    b\n    (*negative_lookbehind:\n        a\n    )\n>x"];
        yield 'an atomic group' => ['pattern' => '<(*atomic:a+)\w>', 'name' => '(*atomic:', 'formatted' => '<(*atomic:a+)\w>'];
        yield 'a non-atomic lookbehind' => ['pattern' => '<(*non_atomic_positive_lookbehind:(.)..|(.)...)(\1|\2)>', 'name' => '(*non_atomic_positive_lookbehind:', 'formatted' => "<\n    (*non_atomic_positive_lookbehind:\n        (.)..\n      | (.)...\n    )\n    (\\1|\\2)\n>x"];
    }

    /**
     * @param list<string> $subjects
     */
    private function assertEveryPrinterKeepsThePattern(string $pattern, array $subjects): void
    {
        $this->requiresCompile($pattern);
        $regex = RegexParser::create(['cache' => null])->parse($pattern);

        $printers = [
            'as written' => PatternPrinter::asWritten(),
            'normalized' => PatternPrinter::normalized(),
            'with its comments collapsed' => new PatternPrinter(false, true),
            'pretty' => PatternPrinter::pretty(),
            'pretty with its comments collapsed' => new PatternPrinter(true, true),
            'formatted at 20' => PatternPrinter::forFormatting(20),
            'formatted at 40' => PatternPrinter::forFormatting(40),
            'formatted at 80' => PatternPrinter::forFormatting(80),
            'compacted' => PatternPrinter::forCompacting(),
        ];

        foreach ($printers as $name => $printer) {
            $printed = $regex->accept($printer);
            $this->assertNotFalse(@preg_match($printed, ''), \sprintf('Printed %s, %s gives %s, which PHP refuses.', $name, $pattern, $printed));
            foreach ($subjects as $subject) {
                $this->assertSame(
                    PatternEquivalence::engineRun($pattern, $subject),
                    PatternEquivalence::engineRun($printed, $subject),
                    \sprintf('Printed %s, %s gives %s, which matches %s otherwise.', $name, $pattern, $printed, json_encode($subject)),
                );
            }
        }

        // The formatter reads its output back, and throws where it is
        // another pattern.
        $formatter = new PatternFormatter(20);
        $this->assertNotSame('', $formatter->format($regex)->pattern);
        $this->assertNotSame('', $formatter->compact($regex)->pattern);
    }
}
