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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Transform\JitEarlyFail;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JIT of PCRE2 10.35 to 10.42 keeps where the last run of a repeated
 * character ended, and takes a later try that reaches the repeat before
 * that place to fail there. It is wrong where the later try starts the
 * repeat earlier: "/(?:19|1)\d+99/" finds nothing in "1999", which the
 * interpreter, and the JIT from 10.43, find. A verb that gives up what was
 * read before it leads the JIT there up to 10.49, and up to 10.37 a run may
 * stop after its first character.
 */
final class JitEarlyFailTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.49'];

    /**
     * @param string       $subject one the JIT of the releases named reads otherwise than the interpreter
     * @param list<string> $misread the releases (JitReadings)
     */
    #[Test]
    #[DataProvider('providePatternsARepeatIsMisreadIn')]
    public function test_a_repeat_a_later_try_may_start_earlier_is_misread(string $pattern, string $subject, array $misread = self::BEFORE_10_43): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);

        // Oracle: the JIT parts from the interpreter on those releases only.
        if (self::runsTheJit()) {
            $this->assertSame(self::runsOneOf($misread), $read !== JitInAFreshProcess::matches($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertSame(self::countsFor($release, $misread) ? 1 : 0, JitEarlyFail::misreadRepeats(self::tree($pattern), self::target($release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, misread?: list<string>}>
     */
    public static function providePatternsARepeatIsMisreadIn(): iterable
    {
        yield 'after a longer alternative, then a shorter one' => ['pattern' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'the group captures' => ['pattern' => '/(19|1)\d+99/', 'subject' => '1999'];
        yield 'the group is named' => ['pattern' => '/(?<year>19|1)\d+99/', 'subject' => '1999'];
        yield 'the group resets its numbers' => ['pattern' => '/(?|19|1)\d+99/', 'subject' => '1999'];
        yield 'the group is counted once' => ['pattern' => '/(?:19|1){1}\d+99/', 'subject' => '1999'];
        yield 'the group a group holds' => ['pattern' => '/((?:19|1))\d+99/', 'subject' => '1999'];
        yield 'the repeat stands in a group' => ['pattern' => '/(?:19|1)(\d+)99/', 'subject' => '1999'];
        yield 'an alternative is empty' => ['pattern' => '/(b|)b*b/', 'subject' => 'b'];
        yield 'an alternative is an anchor' => ['pattern' => '/(?:b|^)x*b/', 'subject' => 'b'];
        yield 'the shorter alternative starts further on' => ['pattern' => '/(?:abac|b)a*c.d/', 'subject' => 'abaccd'];
        yield 'an atomic group, two characters apart' => ['pattern' => '/(?>abac|b)a*c.d/', 'subject' => 'abaccd'];
        yield 'the repeat is lazy' => ['pattern' => '/(?:19|1)\d+?99/', 'subject' => '1999'];
        yield 'the repeat is possessive' => ['pattern' => '/(a|)b*+a/', 'subject' => 'a'];
        yield 'a count from one' => ['pattern' => '/(?:19|1)\d{1,}99/', 'subject' => '1999'];
        yield 'a class' => ['pattern' => '/(?:19|1)[0-9]+99/', 'subject' => '1999'];
        yield 'a dot' => ['pattern' => '/(?:19|1).+99/', 'subject' => '1999'];
        yield 'any character' => ['pattern' => '/(?:19|1)[\s\S]+99/', 'subject' => '1999'];
        yield 'under u' => ['pattern' => '/(?:é|^)x*é/u', 'subject' => 'é'];
        yield 'in bytes' => ['pattern' => '/(?:é|^)x*é/', 'subject' => 'é'];
        yield 'under i' => ['pattern' => '/(?:b|^)X*b/i', 'subject' => 'b'];
        yield 'an assertion comes first' => ['pattern' => '/\b(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a character comes first' => ['pattern' => '/x(?:19|1)\d+99/', 'subject' => 'x1999'];
        yield 'an empty group between' => ['pattern' => '/(?:19|1)(?:)\d+99/', 'subject' => '1999'];
        yield 'a start of line' => ['pattern' => '/^(?:19|1)\d+99/m', 'subject' => '1999'];
        yield 'a start of line set inside' => ['pattern' => '/(?m)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'an empty group before the anchor' => ['pattern' => '/(?:)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'no auto-possession' => ['pattern' => '/(*NO_AUTO_POSSESS)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'another newline' => ['pattern' => '/(*CRLF)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'four groups deep' => ['pattern' => '/((((?:19|1)\d+)))99/', 'subject' => '1999'];
        yield 'an alternative left once it matched' => ['pattern' => '/(?>9+1|9)91/', 'subject' => '9991'];
        yield 'a character read once between' => ['pattern' => '/(?:19|1)\d{1}\d+99/', 'subject' => '19199'];
        yield 'a lazy repeat in a group counted possessively' => ['pattern' => '/(?:9+?){2}+1/', 'subject' => '9991'];
        yield 'a lazy repeat in an atomic group' => ['pattern' => '/(?>9+?)1/', 'subject' => '991'];
        yield 'under U, a greedy spelling in an atomic group' => ['pattern' => '/(?>9+)1/U', 'subject' => '991'];
        yield 'an alternative of an atomic group an atomic group holds' => ['pattern' => '/(?>(?>9+)1|9)91/', 'subject' => '9991'];
        yield 'a lazy repeat in a group repeated possessively, twice or more' => ['pattern' => '/(?:a+?a){2,}+b/', 'subject' => 'aaaaab'];
        yield 'a start of line set in the alternative before' => ['pattern' => '/^(?m)x|^(?:19|1)\d+99/', 'subject' => "\n1999"];
        yield 'a count from two that starts an atomic group again' => ['pattern' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'misread' => ['10.42']];
        yield 'a count from two of any character but one' => ['pattern' => '/(?>[^b]{2,}|a)a/', 'subject' => 'aaa', 'misread' => ['10.42']];

        // What the atomic group would have left alone is read another way.
        yield 'an item before the repeat of an atomic group' => ['pattern' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'misread' => ['10.42']];
        yield 'an atomic group in an atomic group' => ['pattern' => '/(?>.??(?>b*))aa/', 'subject' => 'bxaa', 'misread' => ['10.42']];
        yield 'an item before the repeat of a group counted possessively' => ['pattern' => '/(?:.??b*){2}+a/', 'subject' => 'bxa', 'misread' => ['10.42']];
        yield 'an empty alternative before the repeat of an atomic group' => ['pattern' => '/(?>(?:|x)b*)aa/', 'subject' => 'bxaa'];

        // Up to 10.36 the depth of a group of one alternative counts for none.
        yield 'five groups deep' => ['pattern' => '/(((((?:19|1)\d+))))99/', 'subject' => '1999', 'misread' => ['10.35']];

        // Up to 10.37 a run of one character no literal follows ends the search.
        $before1038 = ['10.35', '10.37'];
        yield 'digits after an optional character' => ['pattern' => '/(?:19|1)a?\d+99/', 'subject' => '11 1199', 'misread' => $before1038];
        yield 'digits after a grapheme cluster' => ['pattern' => '/(?:19|1)\X\d+99/', 'subject' => '111 199', 'misread' => $before1038];
        yield 'a run after an optional character' => ['pattern' => '/x?[^b]+a/', 'subject' => 'abaa', 'misread' => $before1038];
        yield 'word characters after a sign' => ['pattern' => '/-?\w+a/', 'subject' => 'b ba', 'misread' => $before1038];
        yield 'a run before a letter of either case' => ['pattern' => '/x?[^b]+A/i', 'subject' => 'abaa', 'misread' => $before1038];
        yield 'a run before a class of one character' => ['pattern' => '/x?[^b]+[a]/', 'subject' => 'abaa', 'misread' => $before1038];
        yield 'a run before a character once or twice' => ['pattern' => '/x?[^b]+a{1,2}/', 'subject' => 'abaa', 'misread' => $before1038];
        yield 'a run before a comment and a character' => ['pattern' => '/x?[^b]+(?#c)(?i)x{0}a{1}/', 'subject' => 'abaa', 'misread' => $before1038];
        yield 'a dot that stops at a newline' => ['pattern' => '/x?.+a/', 'subject' => "b\nba", 'misread' => $before1038];

        // A verb gives up the start of the match, and the run with it.
        yield 'a prune after a lazy repeat' => ['pattern' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'misread' => self::BEFORE_10_50];
        yield 'a named then after a lazy repeat' => ['pattern' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'misread' => self::BEFORE_10_50];
        yield 'a skip after a lazy repeat, before an alternative' => ['pattern' => '/b+?(*SKIP)ba|/', 'subject' => 'bb', 'misread' => self::BEFORE_10_50];
        yield 'an item before a repeat a prune gives up' => ['pattern' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'misread' => ['10.42', '10.49']];
        yield 'a prune before an alternative' => ['pattern' => '/.*(*PRUNE)b|/', 'subject' => 'a', 'misread' => self::BEFORE_10_50];
        yield 'a prune after a count and a lazy repeat' => ['pattern' => '/[xb]{2}b+?(*PRUNE)ab/', 'subject' => 'bbbbab', 'misread' => ['10.49']];
    }

    /**
     * Beside the patterns above, what makes the JIT read a pattern as the
     * interpreter does.
     *
     * @param list<string> $subjects
     * @param list<string> $misread  the releases a repeat of the pattern is misread on, for other subjects (JitReadings)
     */
    #[Test]
    #[DataProvider('providePatternsNoRepeatIsMisreadIn')]
    public function test_a_repeat_every_try_starts_no_earlier_is_read_right(string $pattern, array $subjects, array $misread = []): void
    {
        // Oracle, PCRE2 10.35, 10.37, 10.39, 10.40, 10.42, 10.44 and 10.50:
        // the JIT finds what the interpreter finds.
        if (self::runsTheJit()) {
            foreach ($subjects as $subject) {
                $this->assertSame(self::matchesOf(PcreInterpreter::pattern($pattern), $subject), JitInAFreshProcess::matches($pattern, $subject), $subject);
            }
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertSame(self::countsFor($release, $misread) ? 1 : 0, JitEarlyFail::misreadRepeats(self::tree($pattern), self::target($release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>, misread?: list<string>}>
     */
    public static function providePatternsNoRepeatIsMisreadIn(): iterable
    {
        yield 'a group is repeated' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'subjects' => ['1999', '19999']];
        yield 'a repeat of a repeat' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'subjects' => ['b', 'bb']];
        yield 'a group repeated no time between' => ['pattern' => '/(b(?:x){0}|)b*b/', 'subjects' => ['b', 'bb']];
        yield 'the shorter alternative comes first' => ['pattern' => '/(?:1|19)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the empty alternative comes first' => ['pattern' => '/(?:^|b)x*b/', 'subjects' => ['b', 'bb']];
        yield 'alternatives of one length' => ['pattern' => '/(?:99|19)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'one character apart in an atomic group' => ['pattern' => '/(?>19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'a count from two' => ['pattern' => '/(?:19|1)\d{2,}99/', 'subjects' => ['19999', '199']];
        yield 'a count with an end' => ['pattern' => '/(?:19|1)\d{1,9}99/', 'subjects' => ['1999', '19999']];
        yield 'an optional character' => ['pattern' => '/(?:19|1)\d?99/', 'subjects' => ['1999', '199']];
        yield 'grapheme clusters' => ['pattern' => '/(?:19|1)\X+99/', 'subjects' => ['1999', '19999']];
        yield 'a grapheme cluster between' => ['pattern' => '/(?:19|1)\X\d*99/', 'subjects' => ['1999', '19199']];
        yield 'a line break' => ['pattern' => '/(?:b|^)\R*b/', 'subjects' => ['b', "b\nb"]];
        yield 'a repeated reference between' => ['pattern' => '/(?:19|1)\1*\d+99(x)?/', 'subjects' => ['1999', '19999']];
        yield 'a callout in a pattern whose group captures' => ['pattern' => '/(19|1)\d+99(?C1)/', 'subjects' => ['1999', '19999']];
        yield 'an alternative that sets an option only comes first' => ['pattern' => '/(?:(?i)(?#c)|b)b*b/', 'subjects' => ['b', 'bb']];
        yield 'an optional group' => ['pattern' => '/(?:19|1)?\d+99/', 'subjects' => ['1999', '199']];
        yield 'an optional character between' => ['pattern' => '/(?:19|1)a?\d*99/', 'subjects' => ['1999', '19999']];
        yield 'a repeat before' => ['pattern' => '/9*(?:19|1)\d*99/', 'subjects' => ['1999', '91999']];
        yield 'a lookahead between' => ['pattern' => '/(?:19|1)(?=\d)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'a match starts at the start of the subject' => ['pattern' => '/^(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the anchor stands in a group' => ['pattern' => '/(?i:^(?:19|1)\d+99)/', 'subjects' => ['1999', '19999']];
        yield 'every alternative is anchored' => ['pattern' => '/\A(?:19|1)\d+99|(^x)/', 'subjects' => ['1999', 'x']];
        yield 'under A' => ['pattern' => '/(?:19|1)\d+99/A', 'subjects' => ['1999', '19999']];
        yield 'm turned off before the anchor' => ['pattern' => '/(?-m)^(?:19|1)\d+99/m', 'subjects' => ['1999', "\n1999"]];
        yield 'without the JIT' => ['pattern' => '/(*NO_JIT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'without the start optimizations' => ['pattern' => '/(*NO_START_OPT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999']];
        yield 'the group is read again by a reference' => ['pattern' => '/(19|1)\d+99\1?/', 'subjects' => ['1999', '19999']];
        yield 'the group is asked by its number, after relative references' => ['pattern' => '/(19|1)\d+99(x)?\g{-1}?\g{-1}?(?(1)z|)/', 'subjects' => ['1999z', '19999z']];
        yield 'the group is read again by its name' => ['pattern' => '/(?<year>19|1)\d+99\k<year>?/', 'subjects' => ['1999', '19999']];
        yield 'the group is asked by a condition' => ['pattern' => '/(19|1)\d+99(?(1)|x)/', 'subjects' => ['1999', '19999']];
        yield 'the last alternative of an atomic group' => ['pattern' => '/(?>1|9*)9/', 'subjects' => ['19', '919']];
        yield 'a greedy repeat alone in an atomic group' => ['pattern' => '/(?>9+)1/', 'subjects' => ['991', '919']];
        yield 'an atomic group before the repeat of another' => ['pattern' => '/(?>(?>.??)b*)aa/', 'subjects' => ['bxaa', 'xbaa']];
        yield 'an item before an atomic group' => ['pattern' => '/.??(?>b*)aa/', 'subjects' => ['bxaa', 'xbaa']];
        yield 'a count from two of a class' => ['pattern' => '/(?>[ab]{2,}|a)a/', 'subjects' => ['aaa', 'aba']];
        yield 'a count with an end in an atomic group' => ['pattern' => '/(?>a{2,3}|a)a/', 'subjects' => ['aaa', 'aaaa']];
        yield 'a prune after a group counted possessively' => ['pattern' => '/[xb]{2}(?:b){2}+b+?(*PRUNE)ab/', 'subjects' => ['bbbbbbab', 'bbbbbab']];
        yield 'a run before a class' => ['pattern' => '/x?[^b]+[ac]/', 'subjects' => ['abaa', 'aabaa']];
        yield 'a run before a group' => ['pattern' => '/x?[^b]+(?:a)/', 'subjects' => ['abaa', 'aabaa']];
        yield 'a run that ends a group' => ['pattern' => '/x?(?:[^b]+)a/', 'subjects' => ['abaa', 'aabaa']];
        yield 'a run from two characters' => ['pattern' => '/x?[^b]{2,}a/', 'subjects' => ['aabaaa', 'abaa']];
        yield 'a run that may take none' => ['pattern' => '/x?[^b]*a/', 'subjects' => ['abaa', 'aabaa']];
        yield 'a run of the character itself' => ['pattern' => '/x?a+a/', 'subjects' => ['abaa', 'aabaa']];
        yield 'a lazy run' => ['pattern' => '/x?[^b]+?a/', 'subjects' => ['abaa', 'aabaa']];
        yield 'a run that is the first item of more than one length' => ['pattern' => '/x[^b]+a/', 'subjects' => ['xabxaa', 'xaa']];
        yield 'a commit after a lazy repeat' => ['pattern' => '/b+?(*COMMIT)ab/', 'subjects' => ['bbab', 'bab']];
        yield 'a mark after a lazy repeat' => ['pattern' => '/b+?(*:n)ab/', 'subjects' => ['bbab', 'bab']];
    }

    /**
     * An edit asks what the item it takes out keeps apart: the brackets, or
     * the item repeated no time, after which the JIT remembers no repeat.
     *
     * @param bool $on1035 whether the JIT of 10.35 reads the two as that of 10.42 does
     */
    #[Test]
    #[DataProvider('provideItemsThatStay')]
    public function test_an_item_the_jit_would_misread_a_repeat_without_stays(string $pattern, string $without, string $item, string $subject, bool $stays, bool $on1035 = true): void
    {
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($without), $subject));

        // Oracle: the JIT reads the pattern right, and the one without the
        // item otherwise before 10.43 where the item stays.
        if (self::runsTheJit() && ($on1035 || !self::runsOneOf(['10.35']))) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(
                $stays && !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $read !== JitInAFreshProcess::matches($without, $subject),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $offset = strpos($pattern, $item);
        $this->assertIsInt($offset);
        $this->assertSame($stays, self::edits($pattern)->needsTheItemAt($offset - 1));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, item: string, subject: string, stays: bool, on1035?: bool}>
     */
    public static function provideItemsThatStay(): iterable
    {
        yield 'the brackets of the repeat' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'without' => '/(?:19|1)\d+99/', 'item' => '(?:\d)', 'subject' => '1999', 'stays' => true];
        yield 'a repeat of a repeat' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'without' => '/(?:b|^)x*b/', 'item' => '(?:x*)', 'subject' => 'b', 'stays' => true];
        yield 'an optional character, twice or more' => ['pattern' => '/(?:b|^)(?:x?){2,}b/', 'without' => '/(?:b|^)x*b/', 'item' => '(?:x?)', 'subject' => 'b', 'stays' => true];
        yield 'a choice of characters' => ['pattern' => '/(?:19|1)(?:.|\n)+99/', 'without' => '/(?:19|1)[\s\S]+99/', 'item' => '(?:.', 'subject' => '1999', 'stays' => true];
        yield 'an item repeated no time' => ['pattern' => '/(b(?:x){0}|)b*b/', 'without' => '/(b|)b*b/', 'item' => '(?:x)', 'subject' => 'b', 'stays' => true];
        yield 'an item repeated no time before digits, once or twice' => ['pattern' => '/(?:19|1)(?:x){0}(?:\d+){1,2}99/', 'without' => '/(?:19|1)(?:\d+){1,2}99/', 'item' => '(?:x)', 'subject' => '1999', 'stays' => true];
        yield 'an item repeated no time before a repeat of a repeat, twice or more' => ['pattern' => '/(?:b|^)(?:x){0}(?:x*){2,}b/', 'without' => '/(?:b|^)(?:x*){2,}b/', 'item' => '(?:x)', 'subject' => 'b', 'stays' => true];
        yield 'an assertion the match may skip' => ['pattern' => '/(?:b|^)(?=x)?y*b/', 'without' => '/(?:b|^)y*b/', 'item' => '(?=x)', 'subject' => 'b', 'stays' => true];
        yield 'brackets five groups deep' => ['pattern' => '/(?:19|1)(((((?:9)))))\d+99/', 'without' => '/(?:19|1)((((9))))\d+99/', 'item' => '(?:9)', 'subject' => '19999', 'stays' => true, 'on1035' => false];
        yield 'a choice of characters five groups deep' => ['pattern' => '/(?:19|1)(((((?:.|\n)))))\d+99/', 'without' => '/(?:19|1)(((([\s\S]))))\d+99/', 'item' => '(?:.', 'subject' => '19199', 'stays' => true, 'on1035' => false];
        yield 'an empty group five groups deep' => ['pattern' => '/(?:19|1)(((((?:)))))\d+99/', 'without' => '/(?:19|1)(((())))\d+99/', 'item' => '(?:)', 'subject' => '1999', 'stays' => true, 'on1035' => false];
        yield 'brackets in brackets' => ['pattern' => '/(?:19|1)(?:(?:\d))+99/', 'without' => '/(?:19|1)\d+99/', 'item' => '(?:(?:', 'subject' => '1999', 'stays' => true];
        yield 'an item repeated no time after a group of two lengths, repeated' => ['pattern' => '/(?:19|1)(?:9|99)*(?:x){0}\d+99/', 'without' => '/(?:19|1)(?:9|99)*\d+99/', 'item' => '(?:x)', 'subject' => '1999', 'stays' => false];
        yield 'an item repeated no time after a group of two lengths, five groups deep' => ['pattern' => '/(?:19|1)(((((?:9|99)))))(?:x){0}\d+99/', 'without' => '/(?:19|1)(((((?:9|99)))))\d+99/', 'item' => '(?:x)', 'subject' => '19199', 'stays' => false];
        yield 'a repeat of a repeat before an atomic group' => ['pattern' => '/(?:x*)+(?>9*..+|1)9/', 'without' => '/x*(?>9*..+|1)9/', 'item' => '(?:x*)', 'subject' => '119', 'stays' => true, 'on1035' => false];
        yield 'a reference to an empty group' => ['pattern' => '/()(?:19|1)\1\d+99/', 'without' => '/()(?:19|1)\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => true];
        yield 'a repeated reference to an empty group' => ['pattern' => '/()(?:19|1)\1+\d+99/', 'without' => '/()(?:19|1)\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => true];
        yield 'a reference after the repeat, to a group before it' => ['pattern' => '/(\b)(?:19|1)\d+99\1/', 'without' => '/(\b)(?:19|1)\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => true];
        yield 'the first of two references to a group' => ['pattern' => '/()(?:19|1)\1\1\d+99/', 'without' => '/()(?:19|1)\1\d+99/', 'item' => '\1', 'subject' => '1999', 'stays' => false];
        yield 'a reference to a group a condition reads too' => ['pattern' => '/(\b)(?:19|1)\d+99\1(?(1)|x)/', 'without' => '/(\b)(?:19|1)\d+99(?(1)|x)/', 'item' => '\1', 'subject' => '1999', 'stays' => false];
        yield 'brackets after the repeat' => ['pattern' => '/(?:1|19)(?:\d)+99(?:9)?/', 'without' => '/(?:1|19)\d+99(?:9)?/', 'item' => '(?:\d)', 'subject' => '1999', 'stays' => false];
        yield 'brackets the match starts before' => ['pattern' => '/(?:9)*(?:19|1)\d+99/', 'without' => '/9*(?:19|1)\d+99/', 'item' => '(?:9)', 'subject' => '1999', 'stays' => false];
        yield 'optional brackets, which leave the repeat after them alone' => ['pattern' => '/(?:19|1)(?:a)?\d+99/', 'without' => '/(?:19|1)a?\d+99/', 'item' => '(?:a)', 'subject' => '1999', 'stays' => false];
    }

    /**
     * One of two items is enough to keep the JIT from remembering the
     * repeat: the one next to it stays, and the other may go.
     */
    #[Test]
    public function test_of_two_items_the_one_next_to_the_repeat_stays(): void
    {
        $pattern = '/(?:19|1)(?:x){0}(?:\d)+99/';

        // Oracle, PCRE2 10.35 to 10.50: either alone keeps the match.
        $kept = [$pattern, '/(?:19|1)(?:\d)+99/', '/(?:19|1)(?:x){0}\d+99/'];
        foreach ([...$kept, '/(?:19|1)\d+99/'] as $read) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($read), '1999'), $read);
        }
        if (self::runsTheJit()) {
            foreach ($kept as $read) {
                $this->assertSame([['1999', 0]], JitInAFreshProcess::matches($read, '1999'), $read);
            }
            $this->assertSame(!PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace), [] === JitInAFreshProcess::matches('/(?:19|1)\d+99/', '1999'));
        }

        $edits = self::edits($pattern);
        $this->assertFalse($edits->needsTheItemAt((int) strpos($pattern, '(?:x)') - 1));
        $this->assertTrue($edits->needsTheItemAt((int) strpos($pattern, '(?:\d)') - 1));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * What a rule says to take out for a reason of its own, a group that
     * captures nothing, is read with the pattern without it.
     */
    #[Test]
    #[DataProvider('provideCapturesToTakeOut')]
    public function test_a_capture_that_keeps_a_repeat_from_being_remembered_is_told(string $pattern, string $without, string $subject, bool $keeps): void
    {
        // Oracle: the interpreter finds the same text with and without the
        // group, and so does the JIT, but before 10.43 where the group keeps
        // the match.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $other = self::matchesOf(PcreInterpreter::pattern($without), $subject);
        $this->assertIsArray($read);
        $this->assertIsArray($other);
        $this->assertSame($read[0] ?? null, $other[0] ?? null);
        if (self::runsTheJit()) {
            $found = JitInAFreshProcess::matches($pattern, $subject)[0] ?? null;
            $this->assertSame(
                $keeps && !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $found !== (JitInAFreshProcess::matches($without, $subject)[0] ?? null),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $this->assertSame($keeps, self::misreadsMoreWithoutTheCapture($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, keeps: bool}>
     */
    public static function provideCapturesToTakeOut(): iterable
    {
        yield 'before a repeat after two lengths' => ['pattern' => '/(?:19|1)(9??)\d+99/', 'without' => '/(?:19|1)\d+99/', 'subject' => '1999', 'keeps' => true];
        yield 'before a repeat after the shorter alternative' => ['pattern' => '/(?:1|19)(9??)\d+99/', 'without' => '/(?:1|19)\d+99/', 'subject' => '1999', 'keeps' => false];
        yield 'after the repeat' => ['pattern' => '/(?:1|19)\d+(9??)99/', 'without' => '/(?:1|19)\d+99/', 'subject' => '1999', 'keeps' => false];
    }

    /**
     * A repeat whose count cannot be read may be of any number of copies:
     * no repeat after it is remembered. Only a tree built by hand has one.
     */
    #[Test]
    public function test_a_group_repeated_by_a_count_that_cannot_be_read_ends_the_reading(): void
    {
        // Oracle: a repeat of the group ends it for the JIT too, which finds
        // "1999" with it and, before 10.43, not without it.
        $this->assertSame(1, preg_match('/(?:19|1)(?:ab){0,2}\d+99/', '1999'));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(?:19|1)\d+99/'), '1999'));

        $alternatives = self::tree('/(?:19|1)\d+99/')->pattern;
        $this->assertInstanceOf(SequenceNode::class, $alternatives);
        [$choice, $digits, $rest] = $alternatives->children;
        $group = new GroupNode(new LiteralNode('ab', 0, 0), GroupType::NonCapturing);

        foreach (['{two}' => 0, '{1}' => 1] as $count => $misread) {
            $tree = new RegexNode(new SequenceNode([$choice, new QuantifierNode($group, $count, QuantifierType::Greedy, 0, 0), $digits, $rest], 0, 0), '', '/', 0, 0);
            $this->assertSame($misread, JitEarlyFail::misreadRepeats($tree, self::target('10.42')), $count);
        }
    }

    /**
     * The repeat misread without the group is another than the one misread
     * with it, and which of them loses more is not asked: the group stays.
     */
    #[Test]
    public function test_a_repeat_misread_in_the_place_of_another_is_told(): void
    {
        // Oracle: the interpreter finds "1999" with and without the group,
        // and the JIT before 10.43 with neither.
        foreach (['/(?:19|1)([0-9]*?)\d+99/', '/(?:19|1)\d+99/'] as $read) {
            $this->assertSame(['1999', 0], self::matchesOf(PcreInterpreter::pattern($read), '1999')[0] ?? null, $read);
            if (self::runsTheJit()) {
                $this->assertSame(self::runsOneOf(self::BEFORE_10_43) ? null : ['1999', 0], JitInAFreshProcess::matches($read, '1999')[0] ?? null, $read.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        $this->assertTrue(self::misreadsMoreWithoutTheCapture('/(?:19|1)([0-9]*?)\d+99/'));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/');
    }

    /**
     * "\d?" before "\d*" may match nothing already; the JIT remembers the
     * first repeat of a pattern that way and not the ones after it.
     */
    #[Test]
    #[DataProvider('provideRunsBeforeARepeat')]
    public function test_a_run_before_a_repeat_may_keep_the_match(string $pattern, string $without, string $subject, int $offset, bool $keeps): void
    {
        // Oracle: the interpreter reads the two alike, and the JIT reads the
        // shorter one otherwise before 10.43 where the run keeps the match.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertSame($read, self::matchesOf(PcreInterpreter::pattern($without), $subject));
        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject));
            $this->assertSame(
                $keeps && !PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace),
                $read !== JitInAFreshProcess::matches($without, $subject),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $this->assertSame($keeps, self::edits($pattern)->needsTheRunAt($offset));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string, offset: int, keeps: bool}>
     */
    public static function provideRunsBeforeARepeat(): iterable
    {
        yield 'an optional digit' => ['pattern' => '/(?:19|1)\d?\d*99/', 'without' => '/(?:19|1)\d*99/', 'subject' => '199', 'offset' => 8, 'keeps' => true];
        yield 'one digit or two' => ['pattern' => '/(?:19|1)\d{1,2}\d*99/', 'without' => '/(?:19|1)\d\d*99/', 'subject' => '1999', 'offset' => 8, 'keeps' => true];
        yield 'two digits or three, counted still' => ['pattern' => '/(?:19|1)\d{2,3}\d*99/', 'without' => '/(?:19|1)\d{2}\d*99/', 'subject' => '19999', 'offset' => 8, 'keeps' => false];
        yield 'an optional group' => ['pattern' => '/(?:19|1)(?:\d)?\d*99/', 'without' => '/(?:19|1)\d*99/', 'subject' => '199', 'offset' => 8, 'keeps' => true];
        yield 'an optional group that looks ahead' => ['pattern' => '/(?:19|1)(?:\d(?!x))?\d*99/', 'without' => '/(?:19|1)\d*99/', 'subject' => '199', 'offset' => 8, 'keeps' => true];
        yield 'a repeated group, once' => ['pattern' => '/(?:19|1)(?:\d)+\d*99/', 'without' => '/(?:19|1)(?:\d)\d*99/', 'subject' => '1999', 'offset' => 8, 'keeps' => true];
        yield 'a group counted from two, twice' => ['pattern' => '/(?:19|1)(?:\d){2,3}\d*99/', 'without' => '/(?:19|1)(?:\d){2}\d*99/', 'subject' => '19199', 'offset' => 8, 'keeps' => true];
        yield 'a lazy repeat before one in an atomic group' => ['pattern' => '/(?>9*?9+?)1/', 'without' => '/(?>9+?)1/', 'subject' => '991', 'offset' => 3, 'keeps' => true];
        yield 'a group repeated lazily before one in an atomic group' => ['pattern' => '/(?>(?:9)*?9+?)1/', 'without' => '/(?>9+?)1/', 'subject' => '991', 'offset' => 3, 'keeps' => true];
        yield 'after alternatives of one length' => ['pattern' => '/(?:19|99)\d?\d*99/', 'without' => '/(?:19|99)\d*99/', 'subject' => '1999', 'offset' => 9, 'keeps' => false];
    }

    #[Test]
    public function test_a_rewrite_misses_more_for_a_target_before_10_43_only(): void
    {
        // Oracle: the interpreter finds "1999" with both, and the JIT with
        // the rewrite from 10.43 only.
        foreach (['/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/'] as $read) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($read), '1999'), $read);
        }
        if (self::runsTheJit()) {
            $this->assertSame([['1999', 0]], JitInAFreshProcess::matches('/(?:19|1)(?:\d)+99/', '1999'));
            $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace), [['1999', 0]] === JitInAFreshProcess::matches('/(?:19|1)\d+99/', '1999'));
        }

        $rewrite = self::tree('/(?:19|1)\d+99/');
        $written = self::tree('/(?:19|1)(?:\d)+99/');
        foreach (['10.33', '10.35', '10.37', '10.39', '10.40', '10.42'] as $release) {
            $this->assertTrue(JitEarlyFail::misreadsMoreIn($rewrite, $written, self::target($release)), $release);
        }
        foreach (['10.43', '10.44', '10.50'] as $release) {
            $this->assertSame([], JitEarlyFail::readings(self::target($release), '/(?:19|1)(?:\d)+99/'), $release);
            $this->assertFalse(JitEarlyFail::misreadsMoreIn($rewrite, $written, self::target($release)), $release);
        }
        $this->assertTrue(JitEarlyFail::misreadsMoreIn($rewrite, $written, null), 'The release unknown.');

        // A pattern that loses the match as written loses no more.
        $this->assertFalse(JitEarlyFail::misreadsMoreIn($rewrite, self::tree('/(?:19|1)[0-9]+99/'), null));
        $this->assertFalse(JitEarlyFail::misreadsMoreIn($written, $rewrite, null));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)(?:\d)+99/');
    }

    /**
     * Sixteen times the pattern takes about sixteen times as long, for every
     * release: looking the groups of a name up at each reference to it, or
     * measuring what a group holds again for each group around it, took more
     * than 128. The pattern is parsed in what is timed.
     *
     * @param \Closure(int): string $pattern
     */
    #[Test]
    #[DataProvider('provideWidePatterns')]
    public function test_reading_a_wide_pattern_takes_time_in_line_with_its_length(\Closure $pattern, int $units): void
    {
        $read = static fn (string $source): \Closure => static function () use ($source): void {
            $tree = RegexParser::create(['cache' => null])->parse($source);
            foreach (JitEarlyFail::readings(null, null) as $reading) {
                JitEarlyFail::ofEdits($tree->pattern, $tree->flags, $reading);
            }
            JitEarlyFail::misreadRepeats($tree, self::target('10.35'));
            JitEarlyFail::misreadRepeats($tree, self::target('10.42'));
        };
        [$short, $long] = [$pattern($units), $pattern(16 * $units)];
        // Oracle: the engine compiles both.
        $this->assertNotFalse(preg_match(PcreInterpreter::pattern($short), ''));
        $this->assertNotFalse(preg_match(PcreInterpreter::pattern($long), ''));

        $seconds = CpuClock::leastInTurn(['short' => $read($short), 'long' => $read($long)]);

        $this->assertGreaterThan(3e-4, $seconds['short']);
        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.1f ms for %d units, %.1f ms for %d.', 1e3 * $seconds['short'], $units, 1e3 * $seconds['long'], 16 * $units));
    }

    /**
     * @return iterable<string, array{pattern: \Closure(int): string, units: int}>
     */
    public static function provideWidePatterns(): iterable
    {
        yield 'alternatives that each hold a misread repeat' => ['pattern' => static fn (int $units): string => '/x'.str_repeat('|(?:19|1)(?:\d)+99', $units).'/', 'units' => 50];
        yield 'items repeated no time' => ['pattern' => static fn (int $units): string => '/(?:b|^)'.str_repeat('(?:x){0}', $units).'x*b/', 'units' => 100];
        yield 'copies of a group' => ['pattern' => static fn (int $units): string => '/(?:'.str_repeat('(?:19|1)', $units).'){9}\d+99/', 'units' => 25];
        yield 'references to an empty group' => ['pattern' => static fn (int $units): string => '/()(?:19|1)'.str_repeat('\g{-1}', $units).'\d+99/', 'units' => 200];
        yield 'empty groups, each referred to' => ['pattern' => static fn (int $units): string => '/(?:19|1)'.str_repeat('(\b)\g{-1}', $units).'\d+99/', 'units' => 100];
        yield 'empty groups in one another, each referred to' => ['pattern' => static fn (int $units): string => '/'.str_repeat('(', $units).str_repeat('\b', 20 * $units).str_repeat(')', $units).implode('', array_map(static fn (int $group): string => '\g{'.$group.'}', range(1, $units))).'\d+99/', 'units' => 12];
        yield 'references to a number many groups share' => ['pattern' => static fn (int $units): string => '/(?|'.str_repeat('()\g{-1}|', $units).'x)\d+/', 'units' => 100];
        yield 'references to one name' => ['pattern' => static fn (int $units): string => '/(?<n>19|1)\d+'.str_repeat('\k<n>', $units).'/', 'units' => 200];
        yield 'groups that share a name, each referred to' => ['pattern' => static fn (int $units): string => '/(?J)x'.str_repeat('|(?<n>a)\k<n>', $units).'\d+/', 'units' => 200];
    }

    private static function target(string $release): PcreTarget
    {
        return new PcreTarget(80400, $release);
    }

    /**
     * The pattern read for the edits that take an item out, as the JIT of
     * 10.38 to 10.42 does.
     */
    private static function edits(string $pattern): JitEarlyFail
    {
        $tree = self::tree($pattern);
        [$reading] = JitEarlyFail::readings(self::target('10.42'), $pattern);

        return JitEarlyFail::ofEdits($tree->pattern, $tree->flags, $reading);
    }

    /**
     * Whether the JIT of 10.42 misreads a repeat of the pattern once its
     * first capture is taken out, that it reads right with it.
     */
    private static function misreadsMoreWithoutTheCapture(string $pattern): bool
    {
        $tree = self::tree($pattern);
        $captures = NodeFinder::findInstanceOf($tree, GroupNode::class);
        $capture = array_values(array_filter($captures, static fn (GroupNode $group): bool => GroupType::Capturing === $group->type))[0];
        [$reading] = JitEarlyFail::readings(self::target('10.42'), $pattern);

        // A repeat is the same node in both.
        $written = JitEarlyFail::ofEdits($tree->pattern, $tree->flags, $reading);

        return JitEarlyFail::ofEdits($tree->pattern, $tree->flags, $reading, [$capture])->misreadsMoreThan($written);
    }

    private static function tree(string $pattern): RegexNode
    {
        return RegexParser::create(['cache' => null])->parse($pattern);
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
