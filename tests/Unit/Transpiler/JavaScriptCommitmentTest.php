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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\Analysis\InertCommitments;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\LookaheadCommitments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * JavaScript has no possessive quantifier and no atomic group, and no "\R".
 * Where nothing that follows the commitment can take back what it matched,
 * the plain spelling finds the same matches, and is printed; elsewhere a
 * lookahead keeps what it matched, where one can. The oracle is PCRE itself:
 * on every subject, the pattern and what is written for it, read by
 * preg_match(), give the same span. Each literal and attribute was also
 * run under Node 22, exec() and new RegExp("^(?:" + value + ")$", "v"),
 * on the same subjects.
 */
final class JavaScriptCommitmentTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideInertCommitments')]
    public function test_prints_a_commitment_that_changes_nothing_plain(string $pattern, string $plain, string $literal, string $attribute, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::span($plain, $subject), self::span($pattern, $subject), $pattern.' on '.json_encode($subject));
        }

        $regex = Regex::create(['cache' => null]);
        $result = $regex->transpile($pattern, 'javascript');
        $this->assertSame($literal, $result->literal);
        $this->assertMatchesRegularExpression('/^Printed (the atomic group|the possessive quantifier|\\\R) without its commitment: nothing that follows it can take back what it matched\.$/m', implode("\n", $result->notes));

        $this->assertSame($attribute, $regex->transpile($pattern, 'html_pattern')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, literal: string, attribute: string, subjects: list<string>}>
     */
    public static function provideInertCommitments(): iterable
    {
        yield 'a possessive run to the end' => ['pattern' => '/^\d++$/', 'plain' => '/^\d+$/', 'literal' => '/^\d+(?=\n?$)/', 'attribute' => '^\d+$', 'subjects' => ['12', "12\n", '1a', '', '007']];
        yield 'an atomic run before a dash' => ['pattern' => '/^(?>\d+)-x$/', 'plain' => '/^\d+-x$/', 'literal' => '/^(?:\d+)-x(?=\n?$)/', 'attribute' => '^(?:\d+)-x$', 'subjects' => ['1-x', '12-x', '-x', '1-xx', "1-x\n"]];
        yield 'a line break before a letter' => ['pattern' => '/^a\Rb$/', 'plain' => '/^a(?:\r\n|[\n\x0B\f\r\x85])b$/', 'literal' => '/^a(?:\r\n|[\x0A-\x0D\x85])b(?=\n?$)/', 'attribute' => '^a(?:\r\n|[\x0A-\x0D\x85])b$', 'subjects' => ["a\r\nb", "a\nb", "a\rb", "a\r\rb", 'ab', "a\x0Bb"]];
        yield 'a line break under u' => ['pattern' => '/^a\Rb$/u', 'plain' => '/^a(?:\r\n|[\n\x0B\f\r\x{85}\x{2028}\x{2029}])b$/u', 'literal' => '/^a(?:\r\n|[\x0A-\x0D\x85\u2028\u2029])b(?=\n?$)/u', 'attribute' => '^a(?:\r\n|[\x0A-\x0D\x85\u2028\u2029])b$', 'subjects' => ["a\r\nb", "a\u{2028}b", "a\rb", "a\r\rb"]];
        yield 'an atomic letter in a search' => ['pattern' => '/(?>a)b/', 'plain' => '/ab/', 'literal' => '/(?:a)b/', 'attribute' => '[\s\S]*(?:(?:a)b)[\s\S]*', 'subjects' => ['xab', 'ab', 'b']];
        yield 'a possessive group' => ['pattern' => '/^(?:ab)++c$/', 'plain' => '/^(?:ab)+c$/', 'literal' => '/^(?:ab)+c(?=\n?$)/', 'attribute' => '^(?:ab)+c$', 'subjects' => ['abc', 'ababc', 'abac']];
        yield 'an atomic pair in a negative lookbehind' => ['pattern' => '/(?<!(?>ab))c/', 'plain' => '/(?<!(?:ab))c/', 'literal' => '/(?<!(?:ab))c/', 'attribute' => '[\s\S]*(?:(?<!(?:ab))c)[\s\S]*', 'subjects' => ['abc', 'xc', 'c', 'ab']];
        yield 'a possessive run in a search' => ['pattern' => '/\d++px/', 'plain' => '/\d+px/', 'literal' => '/\d+px/', 'attribute' => '[\s\S]*(?:\d+px)[\s\S]*', 'subjects' => ['12px', 'x1px', '12p']];
    }

    /**
     * Without u, "\R" takes the byte NEL as "\v" does, where JavaScript
     * reads a character: printed plain, it is warned of as "\v" is.
     */
    #[Test]
    public function test_warns_of_a_line_break_without_u_as_of_a_vertical_space(): void
    {
        $result = Regex::create(['cache' => null])->transpile('/^\R$/', 'javascript');

        $this->assertSame('/^(?:\r\n|[\x0A-\x0D\x85])(?=\n?$)/', $result->literal);
        $this->assertStringContainsString('Without the u flag "\R" at offset 1 takes one byte in PCRE', implode("\n", $result->warnings));
    }

    /**
     * A commitment that keeps a match a follower needed otherwise, or one
     * a zero-width follower may refuse where the plain spelling would have
     * stopped earlier, finds other matches than the plain spelling: a
     * lookahead holds the repeat to its longest, or an alternative to those
     * tried before it. The literal is a PCRE pattern too, and reads the same
     * matches there, groups included.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideCommitmentsThatMatter')]
    public function test_writes_a_commitment_that_changes_the_match_with_a_lookahead(string $pattern, string $plain, string $literal, string $attribute, array $subjects): void
    {
        $differs = false;
        foreach ($subjects as $subject) {
            $differs = $differs || self::spans($plain, $subject) !== self::spans($pattern, $subject);
            $this->assertSame(self::spans($pattern, $subject), self::spans($literal, $subject), $pattern.' on '.json_encode($subject));
        }

        $this->assertTrue($differs, $pattern.' reads as its plain spelling.');

        $regex = Regex::create(['cache' => null]);
        $result = $regex->transpile($pattern, 'javascript');
        $this->assertSame($literal, $result->literal);
        $this->assertMatchesRegularExpression('/^Wrote the (atomic group|possessive quantifier) in another form, which still gives back nothing it matched\.$/m', implode("\n", $result->notes));
        $this->assertSame($attribute, $regex->transpile($pattern, 'html_pattern')->pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, literal: string, attribute: string, subjects: list<string>}>
     */
    public static function provideCommitmentsThatMatter(): iterable
    {
        yield 'a shorter branch first' => ['pattern' => '/^(?>a|ab)c$/', 'plain' => '/^(?:a|ab)c$/', 'literal' => '/^(?:a|(?!a)ab)c(?=\n?$)/', 'attribute' => '^(?:a|(?!a)ab)c$', 'subjects' => ['abc', 'ac', 'c']];
        yield 'three branches' => ['pattern' => '/^(?>a|b|ab|)b/', 'plain' => '/^(?:a|b|ab|)b/', 'literal' => '/^(?:a|b|(?!a)ab|(?!a|b|ab))b/', 'attribute' => '(?:^(?:a|b|(?!a)ab|(?!a|b|ab))b)[\s\S]*', 'subjects' => ['abb', 'bb', 'b', 'ab', '']];
        yield 'a run the follower shares' => ['pattern' => '/^a*+a$/', 'plain' => '/^a*a$/', 'literal' => '/^a*(?!a)a(?=\n?$)/', 'attribute' => '^a*(?!a)a$', 'subjects' => ['aa', 'a', '']];
        yield 'an option the follower shares' => ['pattern' => '/^a?+a/', 'plain' => '/^a?a/', 'literal' => '/^(?:a|(?!a))a/', 'attribute' => '(?:^(?:a|(?!a))a)[\s\S]*', 'subjects' => ['aa', 'a', '']];
        yield 'a bounded run the follower shares' => ['pattern' => '/^a{2,4}+a/', 'plain' => '/^a{2,4}a/', 'literal' => '/^(?:a{4}|a{2,3}(?!a))a/', 'attribute' => '(?:^(?:a{4}|a{2,3}(?!a))a)[\s\S]*', 'subjects' => ['a', 'aa', 'aaa', 'aaaa', 'aaaaa', 'aaaaaa']];
        yield 'a pair at most' => ['pattern' => '/^a{1,2}+a/', 'plain' => '/^a{1,2}a/', 'literal' => '/^(?:a{2}|a(?!a))a/', 'attribute' => '(?:^(?:a{2}|a(?!a))a)[\s\S]*', 'subjects' => ['a', 'aa', 'aaa', 'aaaa']];
        yield 'a lookahead the run feeds' => ['pattern' => '/^a++(?=a)/', 'plain' => '/^a+(?=a)/', 'literal' => '/^a+(?!a)(?=a)/', 'attribute' => '(?:^a+(?!a)(?=a))[\s\S]*', 'subjects' => ['aa', 'a']];
        yield 'a word boundary given back' => ['pattern' => '/^(?>a+)\B/', 'plain' => '/^a+\B/', 'literal' => '/^(?:a+(?!a))\B/', 'attribute' => '(?:^(?:a+(?!a))\B)[\s\S]*', 'subjects' => ['aa', 'ab', 'a!']];
        yield 'a line end under m' => ['pattern' => '/^b\s++$/m', 'plain' => '/^b\s+$/m', 'literal' => '/(?:^|(?<=\n)(?!$))b[\t-\r ]+(?![\t-\r ])(?=\n|$)/', 'attribute' => '^b[\t-\r ]+(?![\t-\r ])$', 'subjects' => ["b \n x", "b \n", 'b ']];
        yield 'a group keeps its number and its last turn' => ['pattern' => '/^(a|b)*+b(c)?/', 'plain' => '/^(a|b)*b(c)?/', 'literal' => '/^(a|b)*(?!a|b)b(c)?/', 'attribute' => '(?:^(a|b)*(?!a|b)b(c)?)[\s\S]*', 'subjects' => ['aab', 'abc', 'b', 'bc']];
        yield 'a named group in an atomic one' => ['pattern' => '/^(?>(?<n>a)|ab)c(b)?/', 'plain' => '/^(?:(?<n>a)|ab)c(b)?/', 'literal' => '/^(?:(?<n>a)|(?!a)ab)c(b)?/', 'attribute' => '(?:^(?:(?<n>a)|(?!a)ab)c(b)?)[\s\S]*', 'subjects' => ['abc', 'ac', 'acb']];
        yield 'a lazy run repeats its least' => ['pattern' => '/^(?>a+?)b/', 'plain' => '/^(?:a+?)b/', 'literal' => '/^(?:a)b/', 'attribute' => '(?:^(?:a)b)[\s\S]*', 'subjects' => ['ab', 'aab', 'b']];
        yield 'greedy under U' => ['pattern' => '/^a++a/U', 'plain' => '/^a+a/U', 'literal' => '/^a+(?!a)a/', 'attribute' => '(?:^a+(?!a)a)[\s\S]*', 'subjects' => ['aa', 'aaa']];
    }

    /**
     * A commitment inside another one keeps the first way it tries, and
     * where a lazy repeat or an empty branch tries a shorter way first, what
     * follows may come after a later way alone: PCRE fails there, and so
     * must the form written.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideNestedCommitmentsThatTryAShorterWayFirst')]
    public function test_keeps_the_first_way_of_a_commitment_inside_another(string $pattern, string $plain, string $literal, array $subjects): void
    {
        $differs = false;
        foreach ($subjects as $subject) {
            $differs = $differs || self::spans($plain, $subject) !== self::spans($pattern, $subject);
            $this->assertSame(self::spans($pattern, $subject), self::spans($literal, $subject), $pattern.' on '.json_encode($subject));
        }

        $this->assertTrue($differs, $pattern.' reads as its plain spelling.');
        $this->assertSame($literal, Regex::create(['cache' => null])->transpile($pattern, 'javascript')->literal);
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, literal: string, subjects: list<string>}>
     */
    public static function provideNestedCommitmentsThatTryAShorterWayFirst(): iterable
    {
        yield 'a lazy option' => ['pattern' => '/^(?:(?>a??)c)++/', 'plain' => '/^(?:(?:a??)c)+/', 'literal' => '/^(?:(?:a{0})c)+(?!(?:a{0})c)/', 'subjects' => ['ac', 'c', 'cac', 'cc']];
        yield 'a lazy run between quotes' => ['pattern' => '/^(?:(?>"[^"]*?)")++/', 'plain' => '/^(?:(?:"[^"]*?)")+/', 'literal' => '/^(?:(?:"[^"]{0})")+(?!(?:"[^"]{0})")/', 'subjects' => ['"ab"', '""', '"""a"', '']];
        yield 'an empty branch before another' => ['pattern' => '/^(?>(?>a?|b)c)c?/', 'plain' => '/^(?:(?:a?|b)c)c?/', 'literal' => '/^(?:(?:(?:a|(?!a))|(?!)b)c)c?/', 'subjects' => ['bc', 'ac', 'c', 'acc']];
        yield 'a lazy run in an option' => ['pattern' => '/^(?>(?:b+?)?+c)c?/', 'plain' => '/^(?:(?:b+?)?c)c?/', 'literal' => '/^(?:(?:(?:b)|(?!b))c)c?/', 'subjects' => ['bbc', 'bc', 'c', 'bcc']];
        yield 'a run made lazy by U' => ['pattern' => '/^(?U:(?:(?>a+)c)++)/', 'plain' => '/^(?U:(?:(?:a+)c)+)/', 'literal' => '/^(?:(?:(?:a)c)+(?!(?:a)c))/', 'subjects' => ['aac', 'ac', 'acac']];
        yield 'an empty branch that ends the content' => ['pattern' => '/^(?>(?>a(?:|b))c)c?/', 'plain' => '/^(?:(?:a(?:|b))c)c?/', 'literal' => '/^(?:(?:a(?:|(?!)b))c)c?/', 'subjects' => ['abc', 'ac', 'acc', 'ab']];
    }

    /**
     * What follows a lazy repeat inside the commitment is what it stops at,
     * and an empty branch that comes last is tried last: the first way is
     * the only one there, and the plain form keeps it.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideNestedCommitmentsWithOneWay')]
    public function test_writes_a_commitment_inside_another_plain_where_its_first_way_is_the_only_one(string $pattern, string $literal, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::spans($pattern, $subject), self::spans($literal, $subject), $pattern.' on '.json_encode($subject));
        }

        $this->assertSame($literal, Regex::create(['cache' => null])->transpile($pattern, 'javascript')->literal);
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string, subjects: list<string>}>
     */
    public static function provideNestedCommitmentsWithOneWay(): iterable
    {
        yield 'a lazy run before its own quote' => ['pattern' => '/^(?>(?>"[^"]*?"a*)b)b?/', 'literal' => '/^(?:(?:"[^"]*?"a*)b)b?/', 'subjects' => ['"x"aab', '""b', '""a"b', '"x"bb']];
        yield 'an empty branch tried last' => ['pattern' => '/^(?>(?>a|b|)c)c?/', 'literal' => '/^(?:(?:a|b|)c)c?/', 'subjects' => ['ac', 'bc', 'c', 'abc']];
    }

    /**
     * A run of runs reads the same matches as its plain spelling, but
     * written plain a backtracking engine tries every split of the run
     * before it rejects "aaaa…a!": each run is held to its longest.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideRunsOfRuns')]
    public function test_holds_each_run_of_a_run_of_runs(string $pattern, string $plain, string $literal, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::spans($plain, $subject), self::spans($pattern, $subject), $pattern.' on '.json_encode($subject));
            $this->assertSame(self::spans($pattern, $subject), self::spans($literal, $subject), $pattern.' on '.json_encode($subject));
        }

        $this->assertSame($literal, Regex::create(['cache' => null])->transpile($pattern, 'javascript')->literal);
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, literal: string, subjects: list<string>}>
     */
    public static function provideRunsOfRuns(): iterable
    {
        yield 'a possessive run of a letter' => ['pattern' => '/^(?:a+)++b$/', 'plain' => '/^(?:a+)+b$/', 'literal' => '/^(?:a+(?!a))+(?!a)b(?=\n?$)/', 'subjects' => ['aab', 'b', 'aaa!', 'ab']];
        yield 'a run of runs and of nested ones' => ['pattern' => '/^(?:[^{}]++|{[^{}]*+})++}/', 'plain' => '/^(?:[^{}]+|{[^{}]*})+}/', 'literal' => '/^(?:[^{}]+(?![^{}])|\{[^{}]*\})+(?![^{}]|\{[^{}]*\})\}/', 'subjects' => ['a{b}}', 'ab}', 'a{', '}', '{}{}}']];
        yield 'an atomic run of a letter' => ['pattern' => '/(?>(?:a+)+)b/', 'plain' => '/(?:(?:a+)+)b/', 'literal' => '/(?:(?:a+(?!a))+(?!a))b/', 'subjects' => ['aab', 'b', 'aaa!', 'ab']];
    }

    /**
     * Where the first match of the item is not the one the repeat keeps, or
     * where its copy in the lookahead would need a group of its own, no
     * such form exists: refused, with what to write by hand.
     */
    #[Test]
    #[DataProvider('provideCommitmentsWithoutALookahead')]
    public function test_refuses_a_commitment_a_lookahead_cannot_hold(string $pattern, string $plain, string $subject, string $message): void
    {
        $this->assertNotSame(self::spans($plain, $subject), self::spans($pattern, $subject), $pattern.' on '.json_encode($subject));

        foreach (['javascript', 'html_pattern'] as $target) {
            try {
                Regex::create(['cache' => null])->transpile($pattern, $target);
                $this->fail($pattern.' was printed for '.$target.'.');
            } catch (TranspileException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, subject: string, message: string}>
     */
    public static function provideCommitmentsWithoutALookahead(): iterable
    {
        $atomic = 'Atomic groups are not supported in JavaScript. Write "(?=(...))\1" for "(?>...)", where \1 names the group this adds: the groups after it move by one.';
        $possessive = 'Possessive quantifiers are not supported in JavaScript. Write "(?=(a+))\1" for "a++", where \1 names the group this adds: the groups after it move by one.';

        yield 'a run that gives back inside the group' => ['pattern' => '/^(?>a*ab?)b/', 'plain' => '/^(?:a*ab?)b/', 'subject' => 'aab', 'message' => $atomic];
        yield 'a lazy run repeated in an atomic group' => ['pattern' => '/(?>(?:a+?){2})b/', 'plain' => '/(?:a+?){2}b/', 'subject' => 'aaab', 'message' => $atomic];
        yield 'a lazy run repeated possessively' => ['pattern' => '/(?:a+?){2}+b/', 'plain' => '/(?:a+?){2}b/', 'subject' => 'aaab', 'message' => $possessive];
        yield 'an item that may match nothing' => ['pattern' => '/^(?:a?)*+a/', 'plain' => '/^(?:a?)*a/', 'subject' => 'a', 'message' => $possessive];
        yield 'a bounded run of a group' => ['pattern' => '/^(a){1,2}+a/', 'plain' => '/^(a){1,2}a/', 'subject' => 'aa', 'message' => $possessive];
        yield 'an item that reads its own group' => ['pattern' => '/^(?:(a)\1)++aa/', 'plain' => '/^(?:(a)\1)+aa/', 'subject' => 'aaaa', 'message' => $possessive];
        yield 'an option set in the group' => ['pattern' => '/^(?>(?s)a+)a/', 'plain' => '/^(?:(?s)a+)a/', 'subject' => 'aa', 'message' => $atomic];
    }

    #[Test]
    public function test_writes_a_line_break_before_a_newline_with_a_lookahead(): void
    {
        $regex = Regex::create(['cache' => null]);
        $result = $regex->transpile("/^\\R\n$/", 'javascript');

        $this->assertSame('/^(?:\r\n|(?!\r\n)[\x0A-\x0D\x85])\n(?=\n?$)/', $result->literal);
        $this->assertContains('Wrote \R in another form, which still keeps "\r\n" whole.', $result->notes);
        $this->assertSame('^(?:\r\n|(?!\r\n)[\x0A-\x0D\x85])\n$', $regex->transpile("/^\\R\n$/", 'html_pattern')->pattern);
        foreach (["\r\n" => false, "\r\n\n" => true, "\r\r\n" => false, "\n\n" => true, "\r\n\n\n" => true, "\x0B\n" => true] as $subject => $matches) {
            $this->assertSame($matches ? 1 : 0, preg_match("/^\\R\n$/", $subject), bin2hex($subject));
            $this->assertSame($matches ? 1 : 0, preg_match($result->literal, $subject), bin2hex($subject));
        }
    }

    /**
     * Any item of the run may be left out, so what may follow one is read
     * to the end of the run.
     */
    #[Test]
    public function test_reads_a_run_of_items_that_may_be_left_out_once(): void
    {
        $regex = Regex::create(['cache' => null]);
        $this->assertLinearTime(static function (int $size) use ($regex): void {
            $ast = $regex->parse('/(?>'.str_repeat('a?b*', $size).')c/');
            LookaheadCommitments::rewrite($ast, InertCommitments::of($ast));
        }, 600, 'a?b*');
    }

    /**
     * Each group of a nest is read once, whatever stands around it: sixteen
     * times the depth takes about sixteen times as long, where reading all
     * that a group holds again at each level took over four hundred, and
     * less than twice as long around a body that does not grow, where it
     * took over ten. The limits stand between the two, a factor of four
     * past the linear one: on a busy machine one of the readings may take
     * twice its time. JavaScript, the HTML pattern attribute and Python
     * before 3.11 print what is rewritten here.
     *
     * @param \Closure(int): string $nest
     * @param \Closure(int): string $subject
     */
    #[Test]
    #[DataProvider('provideNests')]
    public function test_a_nest_of_groups_is_rewritten_in_time_that_follows_its_depth(\Closure $nest, \Closure $subject, bool $written, int $limit): void
    {
        // Oracle: the engine reads both, and finds the whole subject.
        foreach ([15, 240] as $depth) {
            $this->assertSame([0, \strlen($subject($depth))], self::span($nest($depth), $subject($depth)));
        }

        $this->assertRewrittenInTimeUnder($limit, $nest, 15, 240, $written);
    }

    /**
     * @return iterable<string, array{nest: \Closure(int): string, subject: \Closure(int): string, written: bool, limit: int}>
     */
    public static function provideNests(): iterable
    {
        $subject = static fn (int $depth): string => str_repeat('x', $depth).'a'.str_repeat('y', $depth).'z';
        yield 'groups that end with an optional letter' => ['nest' => static fn (int $depth): string => '/(?>'.str_repeat('(?:x', $depth).'(?:a|ab)'.str_repeat('y?)', $depth).')z/', 'subject' => $subject, 'written' => true, 'limit' => 64];
        yield 'groups around a long body' => ['nest' => static fn (int $depth): string => '/(?>'.str_repeat('(?:x', $depth).str_repeat('(?:a|b)', 1600).'(?:a|ab)'.str_repeat('y?)', $depth).')z/', 'subject' => static fn (int $depth): string => str_repeat('x', $depth).str_repeat('a', 1601).str_repeat('y', $depth).'z', 'written' => true, 'limit' => 6];
        yield 'groups with a branch of their own' => ['nest' => static fn (int $depth): string => '/(?>'.str_repeat('(?:w|x', $depth).'(?:a|ab)'.str_repeat('y?|v)', $depth).')z/', 'subject' => $subject, 'written' => true, 'limit' => 64];
        yield 'atomic groups' => ['nest' => static fn (int $depth): string => '/'.str_repeat('(?>x', $depth).'(?:a|ab)'.str_repeat('y?)', $depth).'z/', 'subject' => $subject, 'written' => true, 'limit' => 64];
        yield 'atomic groups with no such form' => ['nest' => static fn (int $depth): string => '/'.str_repeat('(?>x', $depth).'(?:a|ab)a?'.str_repeat('y)', $depth).'z/', 'subject' => $subject, 'written' => false, 'limit' => 64];
    }

    /**
     * An alternative is compared with the earlier ones it shares a start
     * with, found in one pass over the starts in order: sixteen times the
     * alternatives take about twenty times as long, where comparing each
     * with every earlier one took over a hundred and forty.
     *
     * @param \Closure(int): string $group
     */
    #[Test]
    #[DataProvider('provideAlternatives')]
    public function test_alternatives_are_compared_in_time_that_follows_their_number(\Closure $group, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match($group(120), $subject), preg_match($group(1920), $subject)]);

        $this->assertRewrittenInTimeUnder(64, $group, 120, 1920, true);
    }

    /**
     * @return iterable<string, array{group: \Closure(int): string, subject: string}>
     */
    public static function provideAlternatives(): iterable
    {
        $letters = static fn (int $count, string $after): string => implode('|', array_map(static fn (int $index): string => mb_chr(0x4E00 + 2 * $index, 'UTF-8').$after, range(0, $count - 1)));
        yield 'each shares its start with one other' => ['group' => static fn (int $count): string => '/(?>'.$letters(intdiv($count, 2), '').'|'.$letters(intdiv($count, 2), 'b').')/u', 'subject' => mb_chr(0x4E00, 'UTF-8')];
        yield 'none shares its start' => ['group' => static fn (int $count): string => '/(?>'.$letters($count, '').')/u', 'subject' => mb_chr(0x4E00, 'UTF-8')];
    }

    /**
     * Each turn of nested repeats copies its item: past a size, the copies
     * are refused rather than doubled again.
     */
    #[Test]
    public function test_refuses_a_nest_whose_copies_grow_without_end(): void
    {
        $nest = static fn (int $depth): string => '/^'.str_repeat('(?:', $depth).'a'.str_repeat('a?b)++', $depth).'b/';
        $regex = Regex::create(['cache' => null]);
        $this->assertStringContainsString('(?!', $regex->transpile($nest(3), 'javascript')->pattern);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Possessive quantifiers are not supported in JavaScript');
        $regex->transpile($nest(40), 'javascript');
    }

    /**
     * Each alternative is written after the earlier ones it shares a start
     * with: past a number of copies, or of ranges to compare, the group is
     * refused.
     *
     * @param string $alternative a sprintf() format of the alternative's number
     * @param string $refused     a subject the group keeps too much of, or nothing of
     */
    #[Test]
    #[DataProvider('provideAlternativesOfOneStart')]
    public function test_refuses_alternatives_that_share_their_starts_past_a_number(string $alternative, string $flags, int $many, string $refused): void
    {
        $group = static fn (int $count): string => '/(?>'.implode('|', array_map(static fn (int $index): string => \sprintf($alternative, $index), range(1, $count))).'|a)0/'.$flags;
        $this->assertSame([1, 1, 0, 0], [preg_match($group(9), 'a0'), preg_match($group($many), 'a0'), preg_match($group(9), $refused), preg_match($group($many), $refused)]);

        $regex = Regex::create(['cache' => null]);
        $this->assertStringContainsString('(?!', $regex->transpile($group(9), 'javascript')->pattern);

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains('Atomic groups are not supported in JavaScript.');
        $regex->transpile($group($many), 'javascript');
    }

    /**
     * @return iterable<string, array{alternative: string, flags: string, many: int, refused: string}>
     */
    public static function provideAlternativesOfOneStart(): iterable
    {
        yield 'one letter' => ['alternative' => 'a%03d', 'flags' => '', 'many' => 64, 'refused' => 'a001'];
        yield 'nothing, or anything after it' => ['alternative' => '(?:|a%03d)', 'flags' => '', 'many' => 64, 'refused' => 'a1'];
        yield 'a set of many ranges' => ['alternative' => '\p{L}%03d', 'flags' => 'u', 'many' => 170, 'refused' => 'a001'];
    }

    /**
     * A lookbehind's body must end where the lookbehind stands. The
     * interpreter lets a commitment the body ends with run past that place
     * and fail there, where the plain spelling stops in time; the JIT does
     * not. Refused, never printed plain.
     */
    #[Test]
    #[DataProvider('provideLookbehindCommitments')]
    public function test_refuses_a_commitment_a_lookbehind_ends_with(string $pattern, string $plain, string $subject, string $message): void
    {
        $this->requiresPcre2('10.43', 'A lookbehind branch of more than one length');

        $interpreted = static fn (string $pattern): string => $pattern[0].'(*NO_JIT)'.substr($pattern, 1);
        $this->assertNotSame(self::span($interpreted($plain), $subject), self::span($interpreted($pattern), $subject), $pattern.' on '.json_encode($subject));

        foreach (['javascript', 'html_pattern'] as $target) {
            try {
                Regex::create(['cache' => null])->transpile($pattern, $target);
                $this->fail($pattern.' was printed for '.$target.'.');
            } catch (TranspileException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, subject: string, message: string}>
     */
    public static function provideLookbehindCommitments(): iterable
    {
        yield 'a line break' => ['pattern' => '/(?<=\R)/', 'plain' => '/(?<=(?:\r\n|[\n\x0B\f\r\x85]))/', 'subject' => "\r\n", 'message' => '\R in a lookbehind is not supported in JavaScript.'];
        yield 'a bounded run' => ['pattern' => '/(?<=a{1,2}+)/', 'plain' => '/(?<=a{1,2})/', 'subject' => 'aa', 'message' => 'Possessive quantifiers are not supported in JavaScript. In a lookbehind PCRE2 matches one differently with its JIT and without it: write the lengths out, as "(?<=aa|a)" for "(?<=a{1,2}+)".'];
    }

    /**
     * The spans of the match and of each group, null for a group unset.
     *
     * @return array<array-key, array{string|null, int}>|null
     */
    private static function spans(string $pattern, string $subject): ?array
    {
        $matched = preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        self::assertNotFalse($matched, $pattern);

        return 1 === $matched ? $match : null;
    }

    /**
     * @param \Closure(int): string $pattern
     */
    private function assertRewrittenInTimeUnder(int $limit, \Closure $pattern, int $short, int $long, bool $written): void
    {
        $forms = [];
        $regex = Regex::create(['cache' => null]);
        $rewrite = static function (int $size) use ($regex, $pattern, &$forms): \Closure {
            $ast = $regex->parse($pattern($size));

            return static function () use ($ast, $size, &$forms): void {
                // None is held inert: what the group commits to is read here.
                $forms[$size] = LookaheadCommitments::rewrite($ast, new InertCommitments())[1];
            };
        };

        $seconds = CpuClock::leastInTurn(['short' => $rewrite($short), 'long' => $rewrite($long)]);

        $this->assertSame($written, [] !== $forms[$short] && [] !== $forms[$long]);
        $this->assertLessThan($limit * $seconds['short'], $seconds['long'], \sprintf('%.5f s for %d, %.5f s for %d', $seconds['short'], $short, $seconds['long'], $long));
    }

    /**
     * @return array{int, int}|null
     */
    private static function span(string $pattern, string $subject): ?array
    {
        if (1 !== preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return [$match[0][1], $match[0][1] + \strlen($match[0][0])];
    }
}
