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

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Match\MatchRun;
use PHPRegex\Automata\Match\PriorityNfaBuilder;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\IntersectionResult;
use PHPRegex\Automata\Solver\SubsetResult;
use PHPRegex\Automata\Transform\HirToNfaTransformer;
use PHPRegex\Automata\Transform\LookbehindWithoutLength;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Automata\Transform\VaryingLookbehind;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\AssertionHir;
use PHPRegex\Parser\Hir\AssertionKind;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\PeakMemory;
use PHPRegex\Tests\Support\ConditionPatterns;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\MatchRunOracle;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lookaround, a word boundary, an anchor of a line and an atomic group are
 * conditions on the text around a position: the match solver answers for
 * patterns that hold them, in every run of a call. The engine answers first,
 * on every subject the letters spell up to a length, from every offset, with
 * its JIT and without.
 */
final class MatchConditionsTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * What a php.ini may say of the limits: the defaults, none, a unit, and
     * less than any search takes.
     */
    private const HOST_LIMITS = [
        [],
        ['pcre.backtrack_limit' => '-1', 'pcre.recursion_limit' => '-1'],
        ['pcre.backtrack_limit' => '10M', 'pcre.recursion_limit' => '100K'],
        ['pcre.backtrack_limit' => '1', 'pcre.recursion_limit' => '1'],
    ];

    #[Test]
    #[DataProvider('provideLookarounds')]
    public function test_lookarounds_are_answered_as_the_engine_runs_them(string $left, string $right, string $letters, bool $alike): void
    {
        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string, alike: bool}>
     */
    public static function provideLookarounds(): iterable
    {
        yield 'a negative lookahead the next character settles' => ['left' => '/(?!a)b/', 'right' => '/b/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookahead that contradicts what follows' => ['left' => '/(?=a)b/', 'right' => '/c/', 'letters' => 'abc', 'alike' => false];
        yield 'a lookahead that contradicts what follows, and a class of nothing' => ['left' => '/(?=a)b/', 'right' => '/[^\s\S]/', 'letters' => 'abc', 'alike' => true];
        yield 'a required digit ahead' => ['left' => '/^(?=.*\d)\w+$/', 'right' => '/^\w*\d\w*$/', 'letters' => "a1-\n", 'alike' => true];
        yield 'a required digit ahead, forgotten' => ['left' => '/^(?=.*\d)\w+$/', 'right' => '/^\w+$/', 'letters' => 'a1-', 'alike' => false];
        yield 'two required characters ahead' => ['left' => '/^(?=.*a)(?=.*b)[ab]+$/', 'right' => '/^(?:a+b|b+a)[ab]*$/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookahead at the end of the match' => ['left' => '/a+(?=b)/', 'right' => '/a+/', 'letters' => 'abc', 'alike' => false];
        yield 'a lookahead that takes any end' => ['left' => '/a(?=b|c|)/', 'right' => '/a/', 'letters' => 'abc', 'alike' => true];
        yield 'an alternation and a class ahead' => ['left' => '/ab(?=a|b)/', 'right' => '/ab(?=[ab])/', 'letters' => 'abc', 'alike' => true];
        yield 'a negative lookahead under a repeat' => ['left' => '/(?:(?!b)[ab])+/', 'right' => '/a+/', 'letters' => 'abc', 'alike' => true];
        yield 'a tempered repeat up to a word' => ['left' => '/x(?:(?!ab)[abx])*ab/', 'right' => '/x[abx]*?ab/', 'letters' => 'abx', 'alike' => true];
        yield 'a tempered repeat and a greedy one' => ['left' => '/x(?:(?!ab)[abx])*ab/', 'right' => '/x[abx]*ab/', 'letters' => 'abx', 'alike' => false];
        yield 'a lookahead inside a lookahead' => ['left' => '/(?=a(?!b))[ab]c?/', 'right' => '/a(?!b)c?/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookbehind inside a lookahead' => ['left' => '/(?=(?<=a)b)b/', 'right' => '/(?<=a)b/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookahead inside a lookbehind' => ['left' => '/(?<=(?=ab)a)b/', 'right' => '/(?<=a)b/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookbehind the previous character settles' => ['left' => '/a(?<=a)b/', 'right' => '/ab/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookbehind before the match' => ['left' => '/(?<=a)b/', 'right' => '/b/', 'letters' => 'abc', 'alike' => false];
        yield 'a negative lookbehind before the match' => ['left' => '/(?<!a)b/', 'right' => '/b/', 'letters' => 'abc', 'alike' => false];
        yield 'two spellings of a lookbehind of two characters' => ['left' => '/(?<=ab)c/', 'right' => '/(?<=a[b])c/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookbehind branch another one covers' => ['left' => '/(?<=b|ab)c/', 'right' => '/(?<=b)c/', 'letters' => 'abc', 'alike' => true];
        yield 'a start of the subject inside a lookbehind' => ['left' => '/(?<=^a)b/', 'right' => '/(?<=a)b/', 'letters' => 'abc', 'alike' => false];
        yield 'a negative lookbehind of any character' => ['left' => '/(?<![\s\S])a/', 'right' => '/^a/', 'letters' => 'ab', 'alike' => true];
        yield 'a group a negative lookahead holds' => ['left' => '/(?!(b)c)[ab](x)?/', 'right' => '/(?!(b)[c])[ab](x)?/', 'letters' => 'abcx', 'alike' => true];
        yield 'groups beside a lookahead' => ['left' => '/(?=[ab]c)(a|b)(c)/', 'right' => '/(a|b)(c)/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookahead of the last character' => ['left' => '/a(?=b)/', 'right' => '/a/', 'letters' => 'abc', 'alike' => false];
        yield 'a lookahead and a negative one' => ['left' => '/(?=a)[ab]/', 'right' => '/(?!a)[ab]/', 'letters' => 'abc', 'alike' => false];
        yield 'a lookahead and a lookbehind' => ['left' => '/b(?=a)[ab]/', 'right' => '/b(?<=a)[ab]/', 'letters' => 'abc', 'alike' => false];
        yield 'a lookbehind and a negative one' => ['left' => '/(?<=a)b/', 'right' => '/(?<!a)b/', 'letters' => 'abc', 'alike' => false];
        yield 'a lookahead on the left only' => ['left' => '/(?=a)a/', 'right' => '/a/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookahead on the right only' => ['left' => '/a/', 'right' => '/b(?=a)a/', 'letters' => 'abc', 'alike' => false];
        yield 'the first of two lookaheads' => ['left' => '/x(?=a)(?=[ab])a/', 'right' => '/x(?=a)(?=a|b)a/', 'letters' => 'abx', 'alike' => true];
        yield 'a class for an alternation after a lookbehind' => ['left' => '/(?<=x)(?:a|b)c/', 'right' => '/(?<=x)[ab]c/', 'letters' => 'abcx', 'alike' => true];
        yield 'another character after a lookbehind' => ['left' => '/(?<=x)a/', 'right' => '/(?<=x)b/', 'letters' => 'abx', 'alike' => false];
        yield 'a non-atomic lookahead' => ['left' => '/(*napla:a|b)[abc]/', 'right' => '/[ab]/', 'letters' => 'abc', 'alike' => true];
    }

    #[Test]
    #[DataProvider('provideEndAnchorsBeforeMore')]
    public function test_an_end_anchor_before_more_of_the_pattern_is_answered_as_the_engine_runs_it(string $left, string $right, string $letters, bool $alike): void
    {
        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string, alike: bool}>
     */
    public static function provideEndAnchorsBeforeMore(): iterable
    {
        yield 'a letter after a dollar' => ['left' => '/a$b/', 'right' => '/[^\s\S]/', 'letters' => "ab\n", 'alike' => true];
        yield 'a letter after a dollar, forgotten' => ['left' => '/a$b/', 'right' => '/ab/', 'letters' => "ab\n", 'alike' => false];
        yield 'an optional letter after a dollar' => ['left' => '/a$(?:b|)/', 'right' => '/a$/', 'letters' => "ab\n", 'alike' => true];
        yield 'a final newline after a dollar' => ['left' => '/a$\n/', 'right' => '/a\n\z/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar in a loop of at least one' => ['left' => '/(?:a$)+\n/', 'right' => '/a\n\z/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar in a loop of any count' => ['left' => '/(?:a$)*\n/', 'right' => '/\n/', 'letters' => "ab\n", 'alike' => false];
        yield 'a dollar in a lazy loop of any count' => ['left' => '/(?:a$)*?\n/', 'right' => '/a\n\z|\n/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar in an open count from zero' => ['left' => '/(?:a$){0,}\n/', 'right' => '/\n/', 'letters' => "ab\n", 'alike' => false];
        yield 'a dollar in a loop that iterates once at most' => ['left' => '/(?:a$)*/', 'right' => '/(?:a$)?/', 'letters' => "ab\n", 'alike' => true];
        yield 'a letter after a dollar that may be skipped' => ['left' => '/a$(?:b|)/', 'right' => '/a/', 'letters' => "ab\n", 'alike' => false];
        yield 'a dollar in a loop of at least one, forgotten' => ['left' => '/(?:a$)+\n/', 'right' => '/\n/', 'letters' => "ab\n", 'alike' => false];
        yield 'a dollar in a lazy loop of any count, forgotten' => ['left' => '/(?:a$)*?\n/', 'right' => '/\n/', 'letters' => "ab\n", 'alike' => false];
        yield 'a letter on a sibling after shared empty branches' => ['left' => '/$(?:'.str_repeat('(?:|)', 10).'|a)/', 'right' => '/$/', 'letters' => "a\n", 'alike' => true];
        yield 'the start of the subject after shared empty branches' => ['left' => '/$'.str_repeat('(?:|)', 10).'\A/', 'right' => '/$/', 'letters' => "a\n", 'alike' => false];
        yield 'an end of the subject before a newline' => ['left' => '/a\z\n/', 'right' => '/[^\s\S]/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar twice' => ['left' => '/a$\n?$/', 'right' => '/a\n?\z/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar before the start of the subject' => ['left' => '/$\A/', 'right' => '/\A$/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar written as a lookahead' => ['left' => '/a$/', 'right' => '/a(?=\n?\z)/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar written as a negative lookahead' => ['left' => '/a\Z/', 'right' => '/a(?!\n?[^\n]|\n\n)/', 'letters' => "ab\n", 'alike' => true];
        yield 'a dollar inside a lookahead, before more of it' => ['left' => '/(?=a$(?:\n|))a/', 'right' => '/a$/', 'letters' => "ab\n", 'alike' => true];
    }

    #[Test]
    #[DataProvider('provideWordBoundariesAndLines')]
    public function test_word_boundaries_and_line_anchors_are_answered_as_the_engine_runs_them(string $left, string $right, string $letters, bool $alike): void
    {
        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string, alike: bool}>
     */
    public static function provideWordBoundariesAndLines(): iterable
    {
        yield 'a word between boundaries' => ['left' => '/\bfoo\b/', 'right' => '/(?<!\w)foo(?!\w)/', 'letters' => 'fo-', 'alike' => true];
        yield 'a boundary before a letter, forgotten' => ['left' => '/\ba/', 'right' => '/a/', 'letters' => 'ab-', 'alike' => false];
        yield 'a boundary before a word, forgotten' => ['left' => '/\bfoo/', 'right' => '/foo/', 'letters' => 'xfo', 'alike' => false];
        yield 'a boundary alone' => ['left' => '/\b/', 'right' => '/(?<!\w)(?=\w)|(?<=\w)(?!\w)/', 'letters' => 'ab-', 'alike' => true];
        yield 'no boundary' => ['left' => '/\B/', 'right' => '/(?!\b)/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary and none' => ['left' => '/\b\Ba?/', 'right' => '/[^\s\S]/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary after a run of word characters' => ['left' => '/\w+\b/', 'right' => '/\w+/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary inside a run of word characters' => ['left' => '/a\Bb/', 'right' => '/ab/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary between a letter and a dash' => ['left' => '/a\b-\ba/', 'right' => '/a-a/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary in a loop' => ['left' => '/(?:\ba-?)+/', 'right' => '/\ba(?:-a)*-?/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary in a lookahead' => ['left' => '/(?=\b)a/', 'right' => '/\ba/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary in a lookbehind' => ['left' => '/(?<=\ba)b/', 'right' => '/(?<=(?<!\w)a)b/', 'letters' => 'ab-', 'alike' => true];
        yield 'a boundary around a branch' => ['left' => '/\b(?:a|ab)\b/', 'right' => '/\bab?\b/', 'letters' => 'ab-', 'alike' => true];
        yield 'a line of one letter' => ['left' => '/^a$/m', 'right' => '/(?<![^\n])a(?![^\n])/', 'letters' => "ab\n", 'alike' => true];
        yield 'a line and a subject' => ['left' => '/^a$/m', 'right' => '/^a$/', 'letters' => "ab\n", 'alike' => false];
        yield 'the start of a line alone' => ['left' => '/^/m', 'right' => '/\A|(?<=\n)(?=[\s\S])/', 'letters' => "ab\n", 'alike' => true];
        yield 'the start of a line past the last newline' => ['left' => '/^/m', 'right' => '/(?<![^\n])/', 'letters' => "ab\n", 'alike' => false];
        yield 'the end of a line alone' => ['left' => '/$/m', 'right' => '/(?![^\n])/', 'letters' => "ab\n", 'alike' => true];
        yield 'the end of a line and of the subject' => ['left' => '/a$/m', 'right' => '/a$/', 'letters' => "ab\n", 'alike' => false];
        yield 'two lines' => ['left' => '/a$\n^b/m', 'right' => '/a\nb/', 'letters' => "ab\n", 'alike' => true];
        yield 'a run of lines' => ['left' => '/(?:^a\n)+/m', 'right' => '/^(?:a\n)+/m', 'letters' => "ab\n", 'alike' => true];
        yield 'the end of a line after a dot' => ['left' => '/^.*$/m', 'right' => '/^.*/m', 'letters' => "ab\n", 'alike' => true];
        yield 'the start of a line and of the subject, in one branch' => ['left' => '/^a|b/m', 'right' => '/^a|b/', 'letters' => "ab\n", 'alike' => false];
        yield 'a run that may be empty between boundaries' => ['left' => '/\ba*\b/', 'right' => '/(?<!\w)a+(?!\w)|\b/', 'letters' => 'a-', 'alike' => true];
        yield 'a line anchor written inline' => ['left' => '/(?m:^)a/', 'right' => '/^a/m', 'letters' => "ab\n", 'alike' => true];
        yield 'an m nothing reads' => ['left' => '/a+b/m', 'right' => '/a+b/', 'letters' => 'ab', 'alike' => true];
    }

    /**
     * "\b" reads the word characters of the options in force: under "u" a
     * letter past ASCII is one, under "(?aW)" it is not.
     */
    #[Test]
    public function test_a_word_boundary_reads_the_word_characters_in_force(): void
    {
        $solver = new LanguageSolver();
        $this->assertSame([1, 0], [preg_match("/\\b\u{E9}/u", "a\u{E9} \u{E9}"), preg_match("/\\b\u{E9}/u", "a\u{E9}")], 'Oracle: a letter past ASCII is a word character under "u".');
        $this->assertTrue($solver->matchEquivalent("/\\b\u{E9}/u", "/(?<!\\w)\u{E9}/u")->isEquivalent);
        $this->assertSame("a\u{E9}", $solver->matchEquivalent("/\\b\u{E9}/u", "/(?<![a-c])\\b\u{E9}|a\\B\u{E9}/u")->counterExample);

        $this->requiresCompile('/(?aW)\b/u');
        $this->assertSame([1, 0], [preg_match("/\\b\u{E9}/u", "\u{E9}"), preg_match("/(?aW)\\b\u{E9}/u", "\u{E9}")], 'Oracle: "(?aW)" leaves it out.');
        $this->assertSame("\u{E9}", $solver->matchEquivalent("/\\b\u{E9}/u", "/(?aW)\\b\u{E9}/u")->counterExample);
        $this->assertTrue($solver->matchEquivalent("/(?aW)\\b\u{E9}/u", "/(?<=[a-zA-Z0-9_])\u{E9}/u")->isEquivalent);
    }

    /**
     * In a lookbehind that has a branch of more than one length, the JIT
     * takes the subject as ending where the lookbehind stands: what reads
     * further on there, a boundary, an end anchor or a lookahead, finds
     * nothing. A group is all that makes "(?<=(?:\b|xy))" such a one, and
     * "(?<=\b|xy)" none.
     */
    #[Test]
    #[DataProvider('provideLookbehindsOfSeveralLengths')]
    public function test_a_lookbehind_of_several_lengths_that_reads_ahead_is_refused(string $left, string $right, string $witness): void
    {
        $this->requiresCompile($left);
        $this->requiresCompile($right);
        $this->assertSame(self::found(PcreInterpreter::pattern($left), $witness), self::found(PcreInterpreter::pattern($right), $witness), 'Oracle: the interpreter finds the same match.');
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matches($left, $witness), JitInAFreshProcess::matches($right, $witness), 'Oracle: the JIT does not.');
        }

        foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
            $this->assertFalse((new LanguageSolver())->readAlike($one, $other));
            $this->assertFalse((new LanguageSolver())->rewritesAlikeInPlace($one, $other));

            try {
                (new LanguageSolver())->matchEquivalent($one, $other);
                $this->fail(\sprintf('%s and %s were compared.', $one, $other));
            } catch (ComplexityException $refusal) {
                $this->assertStringContainsString('the JIT of PCRE2 takes the subject as ending where it stands', $refusal->getMessage());
                $this->assertSame($left, $refusal->pattern);
                $this->assertSame(0, $refusal->offset);
            }
        }
    }

    /**
     * Where the group stands in both, the engine runs the lookbehind alike.
     */
    #[Test]
    public function test_a_lookbehind_of_several_lengths_written_alike_reads_alike(): void
    {
        [$left, $right] = ['/(?<=(?:\b|xy))[0-9]/', '/(?<=(?:\b|xy))\d/'];
        $this->requiresCompile($left);
        foreach (['1', 'xy1', 'x1', '-1', 'xy-1', "\n1"] as $subject) {
            $this->assertSame(self::found($left, $subject), self::found($right, $subject));
            $this->assertSame(self::found(PcreInterpreter::pattern($left), $subject), self::found(PcreInterpreter::pattern($right), $subject));
        }

        $this->assertTrue((new LanguageSolver())->readAlike($left, $right));
        $this->assertSame([], (new LanguageSolver())->runsOfEveryCall($left, $right));
        $this->assertTrue((new LanguageSolver())->readAlike('/(?<=(?:a|bc))[0-9]/', '/(?<=a|bc)\d/'), 'Nothing reads ahead in it.');
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string}>
     */
    public static function provideLookbehindsOfSeveralLengths(): iterable
    {
        yield 'a boundary or two letters, in a group' => ['left' => '/(?<=(?:\b|xy))a/', 'right' => '/(?<=\b|xy)a/', 'witness' => 'a'];
        yield 'a lookahead or two letters, in a group' => ['left' => '/(?<=(?:(?=a)|xy))a/', 'right' => '/(?<=(?=a)|xy)a/', 'witness' => 'a'];
        yield 'a negative lookahead, in a negative lookbehind' => ['left' => '/(?<!(?:(?!a)|xy))a/', 'right' => '/(?<!(?!a)|xy)a/', 'witness' => 'a'];
        yield 'the start of a line or a comma, in a group' => ['left' => '/(?<=(?:^|,))a/m', 'right' => '/(?<=^|,)a/m', 'witness' => "\na"];
        yield 'a boundary after an optional letter' => ['left' => '/(?<=x?\b)a/', 'right' => '/(?<=\b)a/', 'witness' => 'a'];
        yield 'a boundary beside a branch of two lengths' => ['left' => '/(?<=x?y|\b)a/', 'right' => '/(?<=xy|y|\b)a/', 'witness' => 'a'];
        yield 'a boundary in a lookbehind inside' => ['left' => '/(?<=x?(?<=\b))a/', 'right' => '/(?<=\b)a/', 'witness' => 'a'];
        yield 'an end of the subject' => ['left' => '/(?<=(?:x|xy)$)a?/', 'right' => '/(?<=x$|xy$)a?/', 'witness' => 'xa'];
        yield 'no boundary, non-atomic' => ['left' => '/(*naplb:x?\B)a/', 'right' => '/(*naplb:\B)a/', 'witness' => 'xa'];
    }

    /**
     * Past a non-atomic lookbehind of several lengths, the JIT of PCRE2 10.44
     * still takes the subject as ending where it stands; that of 10.50 does
     * not. It is refused for every target.
     */
    #[Test]
    public function test_a_non_atomic_lookbehind_of_several_lengths_is_refused(): void
    {
        $varying = '/(*naplb:\w{0,2})(?!a)/';
        $this->requiresCompile($varying);
        $this->assertSame([['', 2]], self::found(PcreInterpreter::pattern($varying), 'aa'));
        $this->assertSame([['', 2]], self::found('/(?!a)/', 'aa'));
        if (self::runsTheJit() && !PcreTarget::runtime()->pcreAtLeast('10.45')) {
            $this->assertSame([['a', 1]], JitInAFreshProcess::matches($varying, 'aa'), 'Oracle: the JIT reads the end of the subject after the first "a", and goes on from there.');
        }
        $this->assertTrue((new LanguageSolver())->matchEquivalent('/(*naplb:\w\w)(?!a)/', '/(?<=\w\w)(?!a)/')->isEquivalent, 'One length is read.');

        $this->expectException(ComplexityException::class);
        $this->expectExceptionMessageIsOrContains(VaryingLookbehind::MESSAGE);

        (new LanguageSolver())->matchEquivalent($varying, '/(?!a)/');
    }

    /**
     * Every branch of one length each, or nothing that reads ahead: the JIT
     * and the interpreter read alike.
     */
    #[Test]
    #[DataProvider('provideLookbehindsTheEngineReadsAsWritten')]
    public function test_a_lookbehind_the_engine_reads_as_written_is_answered(string $left, string $right, string $letters, bool $alike): void
    {
        $this->requiresCompile($left);
        $this->requiresCompile($right);

        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string, alike: bool}>
     */
    public static function provideLookbehindsTheEngineReadsAsWritten(): iterable
    {
        yield 'the start of a line or a comma' => ['left' => '/(?<=^|,)a/m', 'right' => '/(?<=,|^)a/m', 'letters' => "a,\n", 'alike' => true];
        yield 'the start of the subject or a comma, in a group' => ['left' => '/(?<=(?:^|,))a/', 'right' => '/(?<=^|,)a/', 'letters' => 'a,b', 'alike' => true];
        yield 'two branches of two lengths' => ['left' => '/(?<=\b|-a)a/', 'right' => '/\ba|(?<=-a)a/', 'letters' => 'a-', 'alike' => true];
        yield 'letters of two lengths, in a group' => ['left' => '/(?<=(?:b|ab))c/', 'right' => '/(?<=b)c/', 'letters' => 'abc', 'alike' => true];
        yield 'an optional letter' => ['left' => '/(?<=ab?)c/', 'right' => '/(?<=a|ab)c/', 'letters' => 'abc', 'alike' => true];
        yield 'a boundary after a group of one length' => ['left' => '/(?<=(?:a|b)\b)-/', 'right' => '/(?<=[ab])-/', 'letters' => 'ab-', 'alike' => true];
        yield 'a letter and the end, one length a branch' => ['left' => '/(?<=a$|ab$)\n?/', 'right' => '/(?<=a$)\n?|(?<=ab$)\n?/', 'letters' => "ab\n", 'alike' => true];
    }

    /**
     * An atomic group takes the first way its body matches and no other,
     * and a possessive quantifier is one around its repeat. Before PCRE2
     * 10.44 some are refused (see RunInAtomicGroup).
     */
    #[Test]
    #[DataProvider('provideAtomicGroups')]
    public function test_atomic_groups_are_answered_as_the_engine_runs_them(string $left, string $right, string $letters, bool $alike, bool $from1044 = false): void
    {
        if ($from1044 && !PcreTarget::runtime()->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched)) {
            $this->expectException(ComplexityException::class);
            $this->expectExceptionMessageIsOrContains(RunInAtomicGroup::MESSAGE);
        }

        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string, alike: bool, from1044?: true}>
     */
    public static function provideAtomicGroups(): iterable
    {
        yield 'what the group gives back is never needed' => ['left' => '/(?>a+)b/', 'right' => '/a+b/', 'letters' => 'ab', 'alike' => true];
        yield 'the first branch, then no other' => ['left' => '/(?>a|ab)c/', 'right' => '/ac/', 'letters' => 'abc', 'alike' => true];
        yield 'the branch it does not go back to' => ['left' => '/(?>a|ab)c/', 'right' => '/(?:a|ab)c/', 'letters' => 'abc', 'alike' => false];
        yield 'the longer branch first' => ['left' => '/(?>ab|a)c/', 'right' => '/ab?c/', 'letters' => 'abc', 'alike' => true];
        yield 'a run that keeps what follows needs' => ['left' => '/(?>a+)a/', 'right' => '/[^\s\S]/', 'letters' => 'ab', 'alike' => true];
        yield 'a possessive that gives back' => ['left' => '/a++a/', 'right' => '/a+a/', 'letters' => 'ab', 'alike' => false];
        yield 'a possessive that may take nothing' => ['left' => '/a*+b/', 'right' => '/a*b/', 'letters' => 'ab', 'alike' => true];
        yield 'a possessive option' => ['left' => '/a?+a/', 'right' => '/aa/', 'letters' => 'ab', 'alike' => true];
        yield 'a possessive counted range' => ['left' => '/a{1,2}+a/', 'right' => '/a{3}/', 'letters' => 'ab', 'alike' => true];
        yield 'a possessive over a choice' => ['left' => '/(?:a|ab)++c/', 'right' => '/a+c/', 'letters' => 'abc', 'alike' => true];
        yield 'a possessive over a possessive' => ['left' => '/(?>a+|b)++a/', 'right' => '/[^\s\S]/', 'letters' => 'ab', 'alike' => true, 'from1044' => true];
        yield 'a group repeated' => ['left' => '/(?>a|b)+c/', 'right' => '/[ab]+c/', 'letters' => 'abc', 'alike' => true];
        yield 'a group repeated, kept whole' => ['left' => '/(?>a*b)*+c/', 'right' => '/(?:a*b)*c/', 'letters' => 'abc', 'alike' => true, 'from1044' => true];
        yield 'a lazy run in the group' => ['left' => '/(?>a+?)b/', 'right' => '/ab/', 'letters' => 'ab', 'alike' => true, 'from1044' => true];
        yield 'a lazy option in the group' => ['left' => '/(?>a??)b/', 'right' => '/b/', 'letters' => 'ab', 'alike' => true];
        yield 'a lazy option the group itself needs' => ['left' => '/(?>a??b)/', 'right' => '/a?b/', 'letters' => 'ab', 'alike' => true];
        yield 'an empty branch' => ['left' => '/(?>a|)b/', 'right' => '/a?b/', 'letters' => 'ab', 'alike' => true];
        yield 'a group in a group' => ['left' => '/(?>(?>a|ab)c|abd)/', 'right' => '/ac|abd/', 'letters' => 'abcd', 'alike' => true];
        yield 'a run that takes the end of the subject' => ['left' => '/(?>.*)b/', 'right' => '/[^\s\S]/', 'letters' => 'ab', 'alike' => true];
        yield 'a run that takes the last of a letter' => ['left' => '/(?>.*b)/', 'right' => '/.*b/', 'letters' => 'ab', 'alike' => true];
        yield 'a run that takes the last of a letter, and what follows it' => ['left' => '/(?>.*b)a/', 'right' => '/.*ba/', 'letters' => 'ab', 'alike' => false];
        yield 'what the group captures' => ['left' => '/(?>(a|ab)(b)?)c/', 'right' => '/(a)(b)?c/', 'letters' => 'abc', 'alike' => true];
        yield 'what follows the group captures' => ['left' => '/(?>(a|ab))(b)?/', 'right' => '/(a)(b)?/', 'letters' => 'ab', 'alike' => true];
        yield 'a group in a lookahead' => ['left' => '/(?=(?>a|ab)c)a/', 'right' => '/(?=ac)a/', 'letters' => 'abc', 'alike' => true];
        yield 'a lookahead in the group' => ['left' => '/(?>a(?=b)|ab)/', 'right' => '/a(?=b)/', 'letters' => 'ab', 'alike' => true];
        yield 'the end of a line in the group' => ['left' => '/(?>a$|ab)/m', 'right' => '/a$|ab/m', 'letters' => "ab\n", 'alike' => true];
        yield 'a possessive word before its end' => ['left' => '/\w++\b/', 'right' => '/\w+/', 'letters' => 'ab-', 'alike' => true];
        yield 'a word that never ends inside' => ['left' => '/(?>\w+)\B/', 'right' => '/[^\s\S]/', 'letters' => 'ab-', 'alike' => true];
        yield 'a newline sequence' => ['left' => '/\Ra/', 'right' => '/(?>\r\n|[\n\x0B\f\r\x85])a/', 'letters' => "a\r\n", 'alike' => true];
        yield 'a newline sequence, then a newline' => ['left' => '/\R\n/', 'right' => '/\r\n\n|[\n\x0B\f\x85]\n/', 'letters' => "\r\n", 'alike' => true];
        yield 'a newline sequence and its characters' => ['left' => '/\R\n/', 'right' => '/(?:\r\n|\n|\r)\n/', 'letters' => "\r\n", 'alike' => false];
        // The way ends with the group: what holds past the last iteration
        // alone settles the branch the group keeps.
        yield 'a possessive in the group, before a negative lookahead' => ['left' => '/(?>a*+(?!b)|a+)b/', 'right' => '/(?>a*(?!b)|a+)b/', 'letters' => 'ab', 'alike' => false, 'from1044' => true];
        yield 'a possessive option in the group, before a negative lookahead' => ['left' => '/(?>a?+(?!b)|a)b/', 'right' => '/[^\s\S]/', 'letters' => 'ab', 'alike' => false];
        yield 'a possessive in a possessive, before a lookbehind' => ['left' => '/b(?:bc?+(?<=b))?+b/', 'right' => '/b(?:bc?(?<=b))?+b/', 'letters' => 'bc', 'alike' => false];
        yield 'a possessive before a negative lookahead, in a group that gives back' => ['left' => '/(?:a*+(?!b)|a+)b/', 'right' => '/(?:a*(?!b)|a+)b/', 'letters' => 'ab', 'alike' => true];
    }

    /**
     * "\R" keeps the "\n" of a "\r\n", which no tables of a locale change:
     * beside a class or a word boundary they decide it is read, where an
     * atomic group is refused.
     */
    #[Test]
    #[DataProvider('provideNewlineSequencesBesideAClassOfTheLocale')]
    public function test_a_newline_sequence_beside_a_class_of_the_locale_is_read(string $left, string $right, bool $alike): void
    {
        $letters = "\r\na\xE9";
        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);

        $this->requiresLocale('en_IE.ISO8859-1', 'The locale oracle');
        $under = new \ArrayObject();
        CharacterTables::under('en_IE.ISO8859-1', static function () use ($left, $right, $letters, $under): void {
            $under[] = MatchRunOracle::apart(MatchRun::Search, $left, $right, $letters, 4);
        });
        $this->assertSame([MatchRunOracle::apart(MatchRun::Search, $left, $right, $letters, 4)], $under->getArrayCopy(), 'Oracle: the locale changes nothing.');
    }

    /**
     * @return iterable<string, array{left: string, right: string, alike: bool}>
     */
    public static function provideNewlineSequencesBesideAClassOfTheLocale(): iterable
    {
        yield 'a word character' => ['left' => '/\R\w/', 'right' => '/(?:\r\n|[\n\x0B\f\r\x85])\w/', 'alike' => true];
        yield 'a word boundary' => ['left' => '/\R\b/', 'right' => '/(?:\r\n|[\n\x0B\f\r\x85])\b/', 'alike' => true];
        yield 'a character that is none, the newline one' => ['left' => '/\R[^\w]/', 'right' => '/(?:\r\n|[\n\x0B\f\r\x85])[^\w]/', 'alike' => false];
        yield 'a space, the newline one' => ['left' => '/\R\s/', 'right' => '/(?:\r\n|[\n\x0B\f\r\x85])\s/', 'alike' => false];
        yield 'a word character before it' => ['left' => '/\w\R/', 'right' => '/[\w](?:\r\n|[\n\x0B\f\r\x85])/', 'alike' => true];
    }

    /**
     * The automata read "\R" beside such a class as well.
     */
    #[Test]
    public function test_the_automata_read_a_newline_sequence_beside_a_class_of_the_locale(): void
    {
        $this->assertNull(MatchRunOracle::apart(MatchRun::Search, '/^\R\w$/D', '/^(?:\r\n|[\n\x0B\f\r\x85])\w$/D', "\r\na\xE9", 4), 'Oracle: the two match the same.');

        $this->assertTrue((new LanguageSolver())->equivalent('/^\R\w$/D', '/^(?:\r\n|[\n\x0B\f\r\x85])\w$/D')->isEquivalent);
    }

    /**
     * In a lookbehind "\R" is refused as an atomic group is, by its name.
     */
    #[Test]
    public function test_a_newline_sequence_in_a_lookbehind_is_refused_by_its_name(): void
    {
        $this->expectException(ComplexityException::class);
        $this->expectExceptionMessageIsOrContains('Atomic groups and possessive quantifiers, and "\R", which keeps the "\n" of a "\r\n",');

        self::solverFor('10.50')->matchEquivalent('/(?<=\R)a/', '/a/');
    }

    /**
     * The JIT of PCRE2 10.39 to 10.42 misreads a character repeated without
     * an upper bound in an atomic group, or in one repeated by "{1}+",
     * "{1,2}+" or "{2,}+" (see RunInAtomicGroup): it goes on through a later
     * branch the group never tried, or finds nothing. 10.44 reads it as the
     * interpreter does. 10.43, which no PHP release bundles, is not checked.
     */
    #[Test]
    #[DataProvider('provideRunsInAtomicGroups')]
    public function test_a_run_in_an_atomic_group_is_refused_before_pcre2_10_44(string $left, string $right, string $witness): void
    {
        $this->assertSame(self::found(PcreInterpreter::pattern($right), $witness), self::found(PcreInterpreter::pattern($left), $witness), 'Oracle: the interpreter finds the same match.');
        if (self::runsTheJit()) {
            $running = PcreTarget::runtime();
            if ($running->pcreAtLeast('10.44')) {
                $this->assertSame(JitInAFreshProcess::matches($right, $witness), JitInAFreshProcess::matches($left, $witness), 'Oracle: so does the JIT.');
            } elseif (!$running->pcreAtLeast('10.43')) {
                $this->assertNotSame(JitInAFreshProcess::matches($right, $witness), JitInAFreshProcess::matches($left, $witness), 'Oracle: the JIT does not.');
            }
        }

        $this->assertTrue(self::solverFor('10.44')->matchEquivalent($left, $right)->isEquivalent);
        foreach (['10.39', '10.40', '10.42', '10.43'] as $release) {
            $solver = self::solverFor($release);
            $this->assertSame(RunInAtomicGroup::MESSAGE, self::refusalOf(static fn () => $solver->compile($left)));
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $this->assertFalse($solver->readAlike($one, $other));
                $this->assertFalse($solver->rewritesAlikeInPlace($one, $other));
                $this->assertNotSame([], $solver->runsOfEveryCall($one, $other));

                try {
                    $solver->matchEquivalent($one, $other);
                    $this->fail(\sprintf('%s and %s were compared for PCRE2 %s.', $one, $other, $release));
                } catch (ComplexityException $refusal) {
                    $this->assertSame(RunInAtomicGroup::MESSAGE, $refusal->getMessage());
                    $this->assertSame($left, $refusal->pattern);
                }
            }
        }
    }

    /**
     * A part that changed runs alike wherever it stands, but where the JIT
     * reads the group around it by how it is written.
     */
    #[Test]
    public function test_a_part_beside_a_run_in_an_atomic_group_is_proven_in_place_from_pcre2_10_44(): void
    {
        [$left, $right, $witness] = ['/(?>(?:a|b)+c|b)a/', '/(?>[ab]+c|b)a/', 'abac'];
        $this->assertSame(self::found(PcreInterpreter::pattern($right), $witness), self::found(PcreInterpreter::pattern($left), $witness), 'Oracle: the interpreter finds the same match.');
        $running = PcreTarget::runtime();
        if (self::runsTheJit() && ($running->pcreAtLeast('10.44') || !$running->pcreAtLeast('10.43'))) {
            $this->assertSame($running->pcreAtLeast('10.44'), JitInAFreshProcess::matches($left, $witness) === JitInAFreshProcess::matches($right, $witness), 'Oracle: the JIT finds the same match from 10.44 only.');
        }

        $this->assertTrue(self::solverFor('10.44')->rewritesAlikeInPlace($left, $right));
        $this->assertFalse(self::solverFor('10.42')->rewritesAlikeInPlace($left, $right));
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string}>
     */
    public static function provideRunsInAtomicGroups(): iterable
    {
        yield 'a run or nothing' => ['left' => '/(?>b+|)b/', 'right' => '/(?>(?:b)+|)b/', 'witness' => 'bb'];
        yield 'a run or nothing, which finds nothing' => ['left' => '/(?>a+|)a/', 'right' => '/(?!)/', 'witness' => 'aa'];
        yield 'a run that may be empty, then another branch' => ['left' => '/(?>a*|b)a/', 'right' => '/(?!)/', 'witness' => 'aba'];
        yield 'a run of a class before a letter, or nothing' => ['left' => '/(?>[ab]+c|)b/', 'right' => '/(?>(?:a|b)+c|)b/', 'witness' => 'abc'];
        yield 'a possessive run before a letter, or nothing' => ['left' => '/(?>b++a|)b/', 'right' => '/(?>(?:b)++a|)b/', 'witness' => 'bba'];
        yield 'a run before a letter, or the letter it repeats' => ['left' => '/(?>b+a|b)b/', 'right' => '/(?>(?:b)+a|b)b/', 'witness' => 'bbba'];
        yield 'a run before another letter, or the letter it repeats' => ['left' => '/(?>a+c|a)a/', 'right' => '/(?>(?:a)+c|a)a/', 'witness' => 'aaac'];
        yield 'a run of a class, or one of its letters' => ['left' => '/(?>[ab]+c|b)a/', 'right' => '/(?>(?:a|b)+c|b)a/', 'witness' => 'abac'];
        yield 'a run or another letter' => ['left' => '/(?>b*+..+|c)b/', 'right' => '/(?>(?:b)*+.(?:.)+|c)b/', 'witness' => 'acb'];
        yield 'two runs after an option' => ['left' => '/b?(?>.+a+)b/', 'right' => '/b?(?>(?:.)+(?:a)+)b/', 'witness' => 'baba'];
        yield 'a run in a group repeated once possessively' => ['left' => '/(?:b+a|){1}+b/', 'right' => '/(?:(?:b)+a|){1}+b/', 'witness' => 'bba'];
        yield 'a run in a group repeated up to twice possessively' => ['left' => '/(?:a+|.){1,2}+b/', 'right' => '/(?:(?:a)+|.){1,2}+b/', 'witness' => 'aaab'];
        yield 'a run in a group repeated possessively, a space before the sign' => ['left' => '/(?:b+a|){1} +b/x', 'right' => '/(?:(?:b)+a|){1} +b/x', 'witness' => 'bba'];
        yield 'a run in an atomic group spelled by its name' => ['left' => '/(*atomic:b+|)b/', 'right' => '/(*atomic:(?:b)+|)b/', 'witness' => 'bb'];
        yield 'a lazy run' => ['left' => '/(?>a+?)b/', 'right' => '/ab/', 'witness' => 'aab'];
        yield 'a lazy run in a group of the group' => ['left' => '/(?>(?>a+?)b)/', 'right' => '/ab/', 'witness' => 'aab'];
        yield 'a lazy run of a class' => ['left' => '/(?>\w+?)b/', 'right' => '/\wb/', 'witness' => 'aab'];
    }

    /**
     * What the JIT of PCRE2 10.39 to 10.42 reads right in an atomic group
     * is answered for those releases too, but where another repeat stands
     * past a run the JIT may refuse: those are answered from 10.41 only.
     */
    #[Test]
    #[DataProvider('provideAtomicGroupsReadRightBefore1044')]
    public function test_an_atomic_group_the_jit_reads_right_is_answered_before_pcre2_10_44(string $left, string $right, string $letters, bool $alike, bool $refused = false): void
    {
        $this->assertAnswersAsTheEngine($left, $right, $letters, $alike);
        foreach (['10.41', '10.42', '10.43'] as $release) {
            $this->assertSame($alike, self::solverFor($release)->matchEquivalent($left, $right)->isEquivalent);
        }
        foreach (['10.39', '10.40'] as $release) {
            if ($refused) {
                try {
                    self::solverFor($release)->matchEquivalent($left, $right);
                    $this->fail('PCRE2 '.$release.' is answered.');
                } catch (ComplexityException $refusal) {
                    $this->assertStringContainsString('The JIT of the PCRE2 judged may miss a match', $refusal->getMessage());
                }
            } else {
                $this->assertSame($alike, self::solverFor($release)->matchEquivalent($left, $right)->isEquivalent);
            }
        }
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string, alike: bool, refused?: bool}>
     */
    public static function provideAtomicGroupsReadRightBefore1044(): iterable
    {
        yield 'no repeat' => ['left' => '/(?>a|ab)c/', 'right' => '/ac/', 'letters' => 'abc', 'alike' => true];
        yield 'a repeat with an upper bound' => ['left' => '/(?>[ab]{2}|)b/', 'right' => '/(?>(?:a|b){2}|)b/', 'letters' => 'abc', 'alike' => true];
        yield 'a repeat of a group' => ['left' => '/(?>(?:b)+|)b/', 'right' => '/(?!)/', 'letters' => 'ab', 'alike' => true];
        yield 'one run opening the pattern' => ['left' => '/(?>a+)b/', 'right' => '/a+b/', 'letters' => 'ab', 'alike' => true];
        yield 'a run after possessive ones, in the last branch' => ['left' => '/(?>|b*+..+)b/', 'right' => '/b/', 'letters' => 'ab', 'alike' => true, 'refused' => true];
        yield 'a run in a group repeated possessively any number of times' => ['left' => '/a?(?:b+c|b)*+b/', 'right' => '/a?(?:(?:b)+c|b)*+b/', 'letters' => 'abc', 'alike' => true];
        yield 'a run in a group repeated possessively at least once' => ['left' => '/a(?:b+c|b)++b/', 'right' => '/(?!)/', 'letters' => 'abc', 'alike' => true];
        yield 'a run in a group that may be skipped possessively' => ['left' => '/a(?:b+c|b)?+b/', 'right' => '/a(?>(?:b)+c|b|)b/', 'letters' => 'abc', 'alike' => true];
        yield 'a run in a lookahead of the group' => ['left' => '/(?>(?=b+c)b|a)[ac]/', 'right' => '/(?:bc|a[ac])/', 'letters' => 'abc', 'alike' => true];
        yield 'a run after a call repeated possessively' => ['left' => '/(?1){1}+b+|(?!)(ab|a)/', 'right' => '/(?>ab|a)b+|(?!)(ab|a)/', 'letters' => 'ab', 'alike' => true, 'refused' => true];
        yield 'one run opening a branch' => ['left' => '/(?:(?>b*+..+)|)b/', 'right' => '/(?:(?>(?:b)*+..+)|)b/', 'letters' => 'ab', 'alike' => true, 'refused' => true];
    }

    /**
     * Before PCRE2 10.34 a possessive "{1}+" on a group was ignored, as
     * "{1}" is: the group gives back there.
     */
    #[Test]
    public function test_a_group_repeated_once_possessively_is_refused_where_the_release_ignores_the_repeat(): void
    {
        // No PHP this suite runs on bundles a PCRE2 before 10.34.
        $this->assertSame([], self::found('/(?:a|ab){1}+c/', 'abc'), 'Oracle: the group keeps its first branch.');
        $this->assertSame([], self::found('/ac/', 'abc'));

        foreach (['/ac/', '/(?>a|ab)c/'] as $right) {
            $this->assertTrue(self::solverFor('10.34')->matchEquivalent('/(?:a|ab){1}+c/', $right)->isEquivalent);
            foreach (['10.32', '10.33'] as $release) {
                $this->assertFalse(self::solverFor($release)->readAlike('/(?:a|ab){1}+c/', $right));

                try {
                    self::solverFor($release)->matchEquivalent('/(?:a|ab){1}+c/', $right);
                    $this->fail(\sprintf('The two were compared for PCRE2 %s.', $release));
                } catch (ComplexityException $refusal) {
                    $this->assertSame(PriorityNfaBuilder::POSSESSIVE_ONCE_MESSAGE, $refusal->getMessage());
                    $this->assertSame(0, $refusal->offset);
                }
            }
        }

        $this->assertTrue(self::solverFor('10.32')->matchEquivalent('/(?:ab){1}+c/', '/abc/')->isEquivalent, 'Nothing is given back.');
    }

    /**
     * PCRE2 10.43 and 10.44 without the JIT read nothing, or not enough,
     * through a branch of more than one length that follows a first one of
     * one length in a lookbehind; a group around the branches is one branch.
     * 10.46 and 10.50 read them as the JIT does, 10.45 is not checked.
     */
    #[Test]
    #[DataProvider('provideLookbehindsOfOneLengthThenMore')]
    public function test_a_lookbehind_branch_of_several_lengths_after_one_of_one_length_is_refused_before_10_46(string $left, string $right, string $witness): void
    {
        $this->requiresCompile($left);
        $running = PcreTarget::runtime();
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matches($right, $witness), JitInAFreshProcess::matches($left, $witness), 'Oracle: the JIT finds the same match.');
        }
        if ($running->pcreAtLeast('10.46')) {
            $this->assertSame(self::found(PcreInterpreter::pattern($right), $witness), self::found(PcreInterpreter::pattern($left), $witness), 'Oracle: so does the interpreter.');
        } elseif (!$running->pcreAtLeast('10.45')) {
            $this->assertNotSame(self::found(PcreInterpreter::pattern($right), $witness), self::found(PcreInterpreter::pattern($left), $witness), 'Oracle: the interpreter does not.');
        }

        $this->assertTrue(self::solverFor('10.46')->matchEquivalent($left, $right)->isEquivalent);
        $this->assertTrue(self::solverFor('10.46')->equivalent($left, $right)->isEquivalent);
        foreach (['10.43', '10.44', '10.45'] as $release) {
            $solver = self::solverFor($release);
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $this->assertFalse($solver->readAlike($one, $other));
                $this->assertFalse($solver->rewritesAlikeInPlace($one, $other));

                foreach (['matchEquivalent', 'equivalent'] as $question) {
                    try {
                        $solver->{$question}($one, $other);
                        $this->fail(\sprintf('%s and %s were compared for PCRE2 %s by %s().', $one, $other, $release, $question));
                    } catch (ComplexityException $refusal) {
                        $this->assertSame(VaryingLookbehind::AFTER_ONE_LENGTH_MESSAGE, $refusal->getMessage());
                        $this->assertSame($left, $refusal->pattern);
                        $this->assertSame(0, $refusal->offset);
                    }
                }
            }
        }
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string}>
     */
    public static function provideLookbehindsOfOneLengthThenMore(): iterable
    {
        yield 'the branches the other way round' => ['left' => '/(?<=x|b{1,2})b/', 'right' => '/(?<=b{1,2}|x)b/', 'witness' => 'bb'];
        yield 'the branches in a group' => ['left' => '/(?<=x|b{1,2})b/', 'right' => '/(?<=(?:x|b{1,2}))b/', 'witness' => 'bb'];
        yield 'a negative lookbehind' => ['left' => '/(?<!x|b{1,2})b$/', 'right' => '/(?<!b{1,2}|x)b$/', 'witness' => 'bb'];
        yield 'an optional letter' => ['left' => '/(?<=x|ab?)\w/', 'right' => '/(?<=ab?|x)\w/', 'witness' => 'abc'];
        yield 'a run of digits' => ['left' => '/(?<=\s|\d{1,3})\d/', 'right' => '/(?<=\d{1,3}|\s)\d/', 'witness' => '123'];
    }

    /**
     * A negative lookbehind that reads too little holds where it should not:
     * the interpreter of PCRE2 10.43 and 10.44 finds matches the language of
     * the pattern does not hold. That it shares none with another pattern,
     * or holds none the other does not, is no answer for them either.
     */
    #[Test]
    public function test_a_lookbehind_that_reads_too_little_leaves_no_empty_answer_before_10_46(): void
    {
        $pattern = '/(?<!x|b{1,2})b$/D';
        $options = new SolverOptions(matchMode: MatchMode::Partial);
        if (EngineProbe::compiles($pattern)) {
            $running = PcreTarget::runtime();
            $this->assertSame(1, preg_match('/^bb$/D', 'bb'), 'Oracle.');
            $this->assertSame(0, preg_match('/(?<![xb])b$/D', 'bb'), 'Oracle.');
            $this->assertSame(1, preg_match($pattern, 'ab'), 'Oracle.');
            if (self::runsTheJit()) {
                $this->assertSame(0, JitInAFreshProcess::matched($pattern, 'bb'), 'Oracle: the JIT.');
            }
            if ($running->pcreAtLeast('10.46') || !$running->pcreAtLeast('10.45')) {
                $this->assertSame($running->pcreAtLeast('10.46') ? 0 : 1, preg_match(PcreInterpreter::pattern($pattern), 'bb'), 'Oracle: the interpreter.');
            }
        }

        $this->assertTrue(self::solverFor('10.46')->intersection($pattern, '/^bb$/D', $options)->isEmpty);
        $this->assertTrue(self::solverFor('10.46')->subsetOf($pattern, '/(?<![xb])b$/D', $options)->isSubset);
        foreach (['10.43', '10.44', '10.45'] as $release) {
            $solver = self::solverFor($release);
            foreach ([
                static fn (): IntersectionResult => $solver->intersection($pattern, '/^bb$/D', $options),
                static fn (): IntersectionResult => $solver->intersection('/^bb$/D', $pattern, $options),
                static fn (): SubsetResult => $solver->subsetOf($pattern, '/(?<![xb])b$/D', $options),
            ] as $question) {
                try {
                    $question();
                    $this->fail('PCRE2 '.$release.' finds a match in "bb" without the JIT.');
                } catch (ComplexityException $refusal) {
                    $this->assertSame(VaryingLookbehind::AFTER_ONE_LENGTH_MESSAGE, $refusal->getMessage());
                    $this->assertSame($pattern, $refusal->pattern);
                    $this->assertSame(0, $refusal->offset);
                }
            }
        }
    }

    /**
     * Without the JIT, a first search from an offset under "u" looks back as
     * far as the longest lookbehind is long: one that reads before where it
     * starts, through another or a word boundary, is told that the subject
     * starts there. PHP keeps on a string that it is valid UTF-8, and PCRE2
     * then looks no less far back: each answer is asked of a string of its
     * own, by strrev(), as the string implode() gives is marked from PHP 8.6.
     */
    #[Test]
    #[DataProvider('provideLookbehindsThatReadBeforeTheyStart')]
    public function test_a_lookbehind_that_reads_before_it_starts_is_refused_past_the_start_under_u(string $left, string $right): void
    {
        $found = static fn (string $pattern): int|false => preg_match($pattern, strrev('cab'), $matches, 0, 2);
        $this->assertSame($found($right), $found($left), 'Oracle: without "u" both find the same.');
        $this->assertNotSame($found(PcreInterpreter::pattern($right.'u')), $found(PcreInterpreter::pattern($left.'u')), 'Oracle: under "u" the interpreter tells them apart.');
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matched($right.'u', 'bac', 2), JitInAFreshProcess::matched($left.'u', 'bac', 2), 'Oracle: the JIT does not.');
        }

        $solver = new LanguageSolver();
        $this->assertTrue($solver->matchEquivalentIn(MatchRun::SearchPastSubjectStart, $left, $right)->isEquivalent);
        $this->assertTrue($solver->matchEquivalent($left.'u', $right.'u')->isEquivalent, 'From the start of the subject.');
        foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
            $this->assertSame(PriorityNfaBuilder::BEHIND_A_LOOKBEHIND_MESSAGE, self::refusalOf(static fn () => $solver->matchEquivalentIn(MatchRun::SearchPastSubjectStart, $one.'u', $other.'u')));
        }

        // The retry of preg_match_all() comes after a first search, which read the string.
        $this->assertTrue($solver->matchEquivalentIn(MatchRun::EmptyMatchRetryPastSubjectStart, $left.'u', $right.'u')->isEquivalent);
    }

    /**
     * @return iterable<string, array{left: string, right: string}>
     */
    public static function provideLookbehindsThatReadBeforeTheyStart(): iterable
    {
        yield 'a lookbehind in a lookbehind' => ['left' => '/(?<=(?<=b)a)c/', 'right' => '/(?<=ba)c/'];
        yield 'a negative one' => ['left' => '/(?<=(?<!b)a)c/', 'right' => '/(?<=[^b]a|^a)c/'];
        yield 'one in a lookahead' => ['left' => '/(?<=(?=(?<=b)a)a)c/', 'right' => '/(?<=ba)c/'];
        yield 'no word boundary' => ['left' => '/(?<=\Ba)c/', 'right' => '/(?<=\wa)c/'];
        yield 'a word boundary' => ['left' => '/(?<=\ba)c/', 'right' => '/(?<=\Wa|^a)c/'];
    }

    /**
     * Before PCRE2 10.34 a lookbehind inside a lookahead, itself in a
     * lookbehind, is given no length, and moves back by nothing. On 10.34 so
     * is one after a DEFINE group that opens on a group. Checked on PHP
     * 7.3.33 (10.32), 7.4.0 and 7.4.5 (10.33), 7.4.6 and 7.4.10 (10.34) and
     * 7.4.33 (10.35), which this suite does not run on.
     *
     * @param list<string> $misread
     * @param list<string> $read
     */
    #[Test]
    #[DataProvider('provideLookbehindsWithoutALength')]
    public function test_a_lookbehind_old_releases_give_no_length_is_refused_for_them(string $left, string $right, string $subject, array $misread, array $read): void
    {
        $this->assertSame(1, preg_match($right, $subject, $expected, \PREG_OFFSET_CAPTURE), 'Oracle.');
        $this->assertSame(1, preg_match($left, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle.');
        $this->assertSame($expected, $matches);

        foreach ($read as $release) {
            $this->assertTrue(self::solverFor($release)->matchEquivalent($left, $right)->isEquivalent, $release);
        }

        foreach ($misread as $release) {
            $solver = self::solverFor($release);
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $this->assertFalse($solver->readAlike($one, $other));
                $this->assertFalse($solver->rewritesAlikeInPlace($one, $other));
                foreach (['matchEquivalent', 'equivalent'] as $question) {
                    $this->assertSame(LookbehindWithoutLength::MESSAGE, self::refusalOf(static fn () => $solver->{$question}($one, $other)), $release.' '.$question);
                }
                // The automata read no lookaround inside another, on any release.
                $this->assertContains(self::refusalOf(static fn () => $solver->subsetOf($one, $other)), [LookbehindWithoutLength::MESSAGE, HirToNfaTransformer::NESTED_LOOKAROUND_MESSAGE], $release);
            }
            $this->assertContains(self::refusalOf(static fn () => $solver->intersection($left, '/^z$/')), [LookbehindWithoutLength::MESSAGE, HirToNfaTransformer::NESTED_LOOKAROUND_MESSAGE], $release);
        }
    }

    /**
     * @return iterable<string, array{left: string, right: string, subject: string, misread: list<string>, read: list<string>}>
     */
    public static function provideLookbehindsWithoutALength(): iterable
    {
        yield 'in a lookahead in a lookbehind' => ['left' => '/(?<=(?=(?<=b)a)a)c/', 'right' => '/(?<=ba)c/', 'subject' => 'bac', 'misread' => ['10.32', '10.33'], 'read' => ['10.34', '10.35']];
        yield 'after a DEFINE group' => ['left' => '/(?(DEFINE)(?<n>a))(?<=b)c/', 'right' => '/(?<n>a){0}(?:(?<=b)|(?!))c/', 'subject' => 'bc', 'misread' => ['10.34'], 'read' => ['10.33', '10.35']];
    }

    /**
     * Each choice of an atomic group is a condition, told by what the rest
     * of the group is: the characters a state reads are written there by a
     * number, not spelled again for each choice. A hundred optional letters
     * of any script then take what a hundred of one letter do.
     */
    #[Test]
    public function test_the_conditions_of_a_large_set_take_the_memory_of_a_small_one(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');

        $grown = static function (string $set): int {
            [$left, $right] = ['~(?>'.str_repeat($set.'?', 100).')-~u', '~(?>'.str_repeat($set.'?', 100).')_~u'];
            self::assertSame([1, 0], [preg_match($left, 'a-'), preg_match($right, 'a-')], 'Oracle.');
            PeakMemory::reset();
            $before = memory_get_peak_usage();
            self::assertFalse((new LanguageSolver())->matchEquivalent($left, $right)->isEquivalent);

            return memory_get_peak_usage() - $before;
        };

        // The sets of the two are read once before they are compared.
        $grown('\p{L}');
        $this->assertLessThan($grown('a') + 8 * 1024 * 1024, $grown('\p{L}'));
    }

    /**
     * What a thread carries is work too: the positions of three hundred
     * groups, for each of the starts under way, took 260 MB where the
     * threads alone were counted, and a fatal error under the 128 MB PHP
     * gives by default.
     */
    #[Test]
    public function test_the_groups_a_thread_carries_count_as_work(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');

        [$left, $right] = ['/'.str_repeat('(\w)', 300).'(?:a|b)+(?>c|d)/', '/'.str_repeat('(\w)', 300).'[ab]+(?>[cd])/'];
        $subject = str_repeat('x', 300).'abad';
        $this->assertSame([1, 1], [preg_match($left, $subject, $matches), preg_match($right, $subject, $others)], 'Oracle.');
        $this->assertSame($matches, $others, 'Oracle.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        PeakMemory::reset();
        $before = memory_get_peak_usage();

        try {
            $solver->matchEquivalent($left, $right, new SolverOptions(maxDfaStates: 1_000, maxTransitionsProcessed: 200_000));
            $this->fail('The groups were carried for nothing.');
        } catch (ComplexityException $refusal) {
            $this->assertTrue($refusal->isLimitReached());
            $this->assertSame('match exploration', $refusal->phase);
        }

        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * What a step leaves counts before it is kept: from one thread, each of a
     * hundred letters leaves two hundred that carry three hundred groups.
     */
    #[Test]
    public function test_the_threads_a_step_leaves_count_as_work(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');

        $letters = implode('|', array_map(static fn (int $letter): string => '('.mb_chr($letter, 'UTF-8').')', range(0x100, 0x163)));
        $words = implode('|', array_map(static fn (int $letter): string => mb_chr($letter, 'UTF-8').'a', range(0x4E00, 0x4EC7)));
        [$left, $right] = array_map(static fn (string $end): string => '/^(?:'.$letters.')'.str_repeat('()', 300).'(?:'.$words.')'.$end.'/u', ['(?:x|y|z)', '[x-z]']);
        $subject = mb_chr(0x100, 'UTF-8').mb_chr(0x4E00, 'UTF-8').'ay';
        $this->assertSame([1, 1], [preg_match($left, $subject, $matches), preg_match($right, $subject, $others)], 'Oracle.');
        $this->assertSame($matches, $others, 'Oracle.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $refusal = self::refusalOf(static fn () => $solver->matchEquivalent($left, $right, new SolverOptions(maxDfaStates: 1_000, maxTransitionsProcessed: 200_000)));

        $this->assertStringStartsWith('Automata work budget exceeded during match exploration', (string) $refusal);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * What is kept of a configuration counts by its length: nine hundred
     * words are under way at once, each a thread, after every way to write
     * twelve letters.
     */
    #[Test]
    public function test_the_length_of_what_is_kept_counts_as_work(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');

        $words = implode('|', array_map(static fn (int $word): string => strtr(\sprintf('%04d', $word), '0123456789', 'cdefghijkl'), range(0, 899)));
        [$left, $right] = array_map(static fn (string $end): string => '/^(?:[ab]{12}(?:'.$words.')'.$end.'|[ab]*a.{15}q)/', ['(?:x|y|z)', '[x-z]']);
        $subject = str_repeat('ab', 6).'cccdy';
        $this->assertSame([1, 1], [preg_match($left, $subject), preg_match($right, $subject)], 'Oracle.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $this->assertStringStartsWith('Automata work budget exceeded during match exploration', (string) self::refusalOf(static fn () => $solver->matchEquivalent($left, $right)));

        $this->assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * So does what is kept at the first position, where each lookahead is
     * guessed both ways: thirteen of them are eight thousand ways.
     */
    #[Test]
    public function test_the_length_of_what_is_kept_at_the_first_position_counts_as_work(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');

        $words = implode('|', array_map(static fn (int $word): string => strtr(\sprintf('%04d', $word), '0123456789', 'cdefghijkl'), range(0, 899)));
        $lookaheads = implode('|', array_map(static fn (int $length): string => '(?=[^m]{'.$length.'}n)o', range(3, 15)));
        [$left, $right] = array_map(static fn (string $end): string => '/^(?:'.$lookaheads.'|(?:'.$words.')'.$end.')/', ['(?:x|y|z)', '[x-z]']);
        $this->assertSame([1, 1], [preg_match($left, 'cccdy'), preg_match($right, 'cccdy')], 'Oracle.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $this->assertStringStartsWith('Automata work budget exceeded during match exploration', (string) self::refusalOf(static fn () => $solver->matchEquivalent($left, $right)));

        $this->assertLessThan(80 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * A step that leads where the search has been costs what it builds: four
     * hundred counts of a letter, then any of eight others, all lead to the
     * same sixteen hundred threads.
     */
    #[Test]
    public function test_the_threads_that_lead_where_the_search_has_been_count_as_work(): void
    {
        $pair = static fn (int $words): array => array_map(
            static fn (string $end): string => '/^a{0,400}(?:'.implode('|', array_map(static fn (string $letter): string => $letter.'(?:)', range('b', 'i'))).')(?:'.str_repeat('0|', $words).'0{2})'.$end.'/',
            ['(?:x|y|z)', '[x-z]'],
        );
        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $options = new SolverOptions(maxDfaStates: 1_000, maxTransitionsProcessed: 200_000);

        [$left, $right] = $pair(1_600);
        $this->assertSame([1, 1], [preg_match($left, 'aab0y'), preg_match($right, 'aab0y')], 'Oracle.');
        $this->assertStringStartsWith('Automata work budget exceeded during match exploration', (string) self::refusalOf(static fn () => $solver->matchEquivalent($left, $right, $options)));

        [$left, $right] = $pair(20);
        $this->assertSame([1, 1], [preg_match($left, 'aab0y'), preg_match($right, 'aab0y')], 'Oracle.');
        $this->assertTrue($solver->matchEquivalent($left, $right, $options)->isEquivalent);
    }

    /**
     * The states a step goes through count, those that leave no thread too:
     * nine hundred branches stand under "^", asked at each position.
     */
    #[Test]
    public function test_the_states_that_leave_no_thread_count_as_work(): void
    {
        $words = static fn (int $count): string => implode('|', array_map(static fn (int $word): string => '^'.strtr(\sprintf('%03d', $word), '0123456789', 'abcdefghij'), range(1, $count)));
        $pair = static fn (int $count): array => ['/(?:'.$words($count).')0|1[01]{6}(?:23|24)/', '/(?:'.$words($count).')0|1[01]{6}2[34]/'];
        $options = new SolverOptions(maxTransitionsProcessed: 200_000);
        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        foreach ([3, 900] as $count) {
            [$left, $right] = $pair($count);
            $this->assertSame([1, 1, 1, 1], [preg_match($left, 'x101010124'), preg_match($right, 'x101010124'), preg_match($left, 'aac0'), preg_match($right, 'aac0')], 'Oracle.');
        }

        $this->assertNull(self::refusalOf(static fn () => $solver->matchEquivalent(...[...$pair(3), $options])));
        $this->assertStringStartsWith('Automata work budget exceeded during match exploration', (string) self::refusalOf(static fn () => $solver->matchEquivalent(...[...$pair(900), $options])));
    }

    /**
     * The configurations a search has met are kept to its end, each as the
     * text that tells it from the others: forty words of other lengths, all
     * under way at once, took 100 MB before the search gave up.
     */
    #[Test]
    public function test_the_configurations_met_are_kept_as_text(): void
    {
        $this->requiresPhp('8.2', 'The peak memory of a comparison', 'has no memory_reset_peak_usage()');

        $words = implode('|', array_map(static fn (int $length): string => '\b\w{'.$length.'}\b', range(1, 40)));
        [$left, $right] = ['/(?:'.$words.')+z/', '/(?:'.$words.')++z/'];
        $this->assertSame([0, 0], [preg_match($left, 'abz'), preg_match($right, 'abz')], 'Oracle: a boundary stands before each "z".');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        PeakMemory::reset();
        $before = memory_get_peak_usage();
        $this->assertStringStartsWith('Automata work budget exceeded during match exploration', (string) self::refusalOf(static fn () => $solver->matchEquivalent($left, $right)));

        $this->assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * Drawn pairs, each asked in every run a call may make, against the
     * engine on every subject of up to four letters: the solver says alike
     * where the engine never tells them apart there, and names a subject
     * that does otherwise, no longer than the engine's first.
     */
    #[Test]
    #[DataProvider('provideSeeds')]
    public function test_drawn_pairs_are_answered_as_the_engine_runs_them(int $seed): void
    {
        $solver = new LanguageSolver();
        $answers = ['alike' => 0, 'apart' => 0];
        foreach ((new ConditionPatterns($seed))->pairs(300) as ['left' => $left, 'right' => $right, 'letters' => $letters]) {
            if (false === @preg_match($left, '') || false === @preg_match($right, '')) {
                continue;
            }

            // None named says that every run reads the two alike.
            $runs = $solver->runsOfEveryCall($left, $right) ?? [];
            foreach ([] === $runs ? MatchRun::cases() : $runs as $run) {
                try {
                    $result = $solver->matchEquivalentIn($run, $left, $right);
                } catch (ComplexityException) {
                    continue;
                }

                $witness = MatchRunOracle::apart($run, $left, $right, $letters, 4);
                $named = $result->counterExample;
                if (null === $named) {
                    $this->assertNull($witness, \sprintf('%s and %s are no match for each other on %s in the %s run.', $left, $right, json_encode($witness), $run->name));
                    $answers['alike']++;

                    continue;
                }

                $this->assertTrue(self::toldApart($run, $left, $right, $named), \sprintf('%s and %s run alike on %s in the %s run.', $left, $right, json_encode($named), $run->name));
                if (null !== $witness) {
                    $this->assertLessThanOrEqual(\strlen($witness), \strlen($named));
                }
                $answers['apart']++;
            }
        }

        // Most are answered, either way.
        $this->assertGreaterThan(200, $answers['alike']);
        $this->assertGreaterThan(70, $answers['apart']);
    }

    /**
     * @return iterable<string, array{seed: int}>
     */
    public static function provideSeeds(): iterable
    {
        yield 'one seed' => ['seed' => 1];
        yield 'another seed' => ['seed' => 22];
    }

    /**
     * What the conditions walk is counted with what the threads step: a
     * pattern whose positions ask many of them is refused at the same
     * budget, whatever the configurations.
     */
    #[Test]
    #[DataProvider('provideConditionsThatPileUp')]
    public function test_conditions_that_pile_up_stop_at_the_budget(string $left, string $right): void
    {
        $this->assertNotFalse(preg_match($left, ''));
        $this->assertNotFalse(preg_match($right, ''));

        try {
            (new LanguageSolver())->matchEquivalent($left, $right, new SolverOptions(maxDfaStates: 1_000_000, maxTransitionsProcessed: 50_000));
            $this->fail('The search went on past its budget.');
        } catch (ComplexityException $refusal) {
            $this->assertTrue($refusal->isLimitReached());
            $this->assertSame('match exploration', $refusal->phase);
            $this->assertSame(50_000, $refusal->limit);
        }
    }

    /**
     * @return iterable<string, array{left: string, right: string}>
     */
    public static function provideConditionsThatPileUp(): iterable
    {
        $lookaheads = '';
        for ($index = 0; $index < 12; $index++) {
            $lookaheads .= '(?=.{'.$index.'}[ab])';
        }
        yield 'lookaheads of many lengths at one position' => ['left' => '/(?:'.$lookaheads.'.)+/', 'right' => '/(?:'.$lookaheads.'[^\n])+c?/'];
        yield 'negative lookaheads of long runs' => ['left' => '/(?!(?:.a){200})(?!(?:.b){200})[ab]/', 'right' => '/(?!(?:.b){200})(?!(?:.a){200})[ab]/'];
        yield 'atomic groups in atomic groups' => ['left' => '/'.str_repeat('(?>a?', 40).'b'.str_repeat('|c)', 40).'d/', 'right' => '/'.str_repeat('(?>a?', 40).'b'.str_repeat('|c)', 40).'(?:d|[^\s\S])/'];
        yield 'a run of optional choices kept' => ['left' => '/(?>(?:a|ab){1,40})c/', 'right' => '/(?>(?:a|ab){1,40}(?:))c|[^\s\S]/'];
    }

    /**
     * Where the characters "\w" takes for a target are not known, a word
     * boundary is refused: read against no word character, it would never
     * hold.
     */
    #[Test]
    public function test_a_word_boundary_whose_characters_are_not_known_is_refused(): void
    {
        $tree = RegexParser::create(['cache' => null])->parse('/\b/')->pattern;

        $this->expectException(ComplexityException::class);
        $this->expectExceptionMessageIsOrContains('The characters "\w" takes for this target are not known, which the match solver needs to read a word boundary.');

        (new PriorityNfaBuilder(100, '/\b/'))->build(new AssertionHir(AssertionKind::WordBoundary), false, $tree, []);
    }

    /**
     * The engine counts its steps for each start of a search alone, and a
     * search has as many starts as the subject has bytes: what it takes to
     * confirm a subject is bounded over all of them. Where the engine gives
     * up, nothing says that the two patterns differ there.
     */
    #[Test]
    public function test_a_counterexample_that_costs_the_engine_too_much_is_not_returned(): void
    {
        $solver = new LanguageSolver();
        $slow = '(?:a|a){18}[xy]';
        $subject = str_repeat('a', 400);
        $this->assertSame([1, 0], [preg_match('/^a{400}$|'.$slow.'/', $subject), preg_match('/'.$slow.'/', $subject)], 'Oracle: the engine tells them apart, in some hundred million steps.');

        foreach (self::HOST_LIMITS as $limits) {
            $refusal = self::underLimits($limits, static fn (): ?string => self::refusalOf(static fn () => $solver->matchEquivalent('/^a{400}$|'.$slow.'/', '/'.$slow.'/')));

            $this->assertSame('The running engine does not confirm that these patterns differ on "'.$subject.'", the first subject the match solver tells them apart on, so the solver gives no answer.', $refusal, (string) json_encode($limits));
        }
    }

    /**
     * A subject as long takes the engine many steps where nothing is slow:
     * one for each alternative of a loop, at each byte.
     */
    #[Test]
    public function test_a_long_counterexample_is_confirmed(): void
    {
        foreach (['(a|b)*[xy]' => 2_000, '(?:b|c|d|e|f|g|h|i|j|k|l|m|n|o|p|q|r|s|t|a)*[xy]' => 600] as $loop => $length) {
            [$left, $right] = ['/'.$loop.'|^a{'.$length.'}$/', '/'.$loop.'/'];
            $subject = str_repeat('a', $length);
            $this->assertSame([1, 0], [preg_match($left, $subject), preg_match($right, $subject)], 'Oracle.');

            $this->assertSame($subject, (new LanguageSolver())->matchEquivalent($left, $right)->counterExample, $loop);
        }
    }

    /**
     * From one start the engine takes the million steps PHP gives it by
     * default, however short the subject: a pattern of a rule on by default
     * is asked about several times.
     */
    #[Test]
    public function test_a_start_of_the_confirmation_takes_no_more_than_php_gives_it(): void
    {
        $subject = str_repeat('a', 26);
        foreach ([10 => true, 21 => false] as $count => $confirmed) {
            $slow = '(?:a|a){'.$count.'}[xy]';
            if ($confirmed) {
                $this->assertSame([1, 0], [preg_match('/'.$slow.'|^a{26}$/', $subject), preg_match('/'.$slow.'/', $subject)], 'Oracle.');
                $this->assertSame($subject, (new LanguageSolver())->matchEquivalent('/'.$slow.'|^a{26}$/', '/'.$slow.'/')->counterExample);

                continue;
            }

            // Two million ways to fail from the first start, and the default
            // limit of PHP is a million steps.
            $this->assertSame([false, 'Backtrack limit exhausted'], self::underLimits(['pcre.backtrack_limit' => '1000000'], static fn (): array => [@preg_match('/'.$slow.'/', $subject), preg_last_error_msg()]), 'Oracle.');
            $this->assertStringStartsWith('The running engine does not confirm', (string) self::refusalOf(static fn () => (new LanguageSolver())->matchEquivalent('/'.$slow.'|^a{26}$/', '/'.$slow.'/')));
        }
    }

    /**
     * The confirmation runs under its own limits: those of the host, however
     * they are written, change no answer.
     */
    #[Test]
    public function test_the_limits_of_the_host_change_no_answer(): void
    {
        $subject = str_repeat('a', 20).'b';
        $this->assertSame([1, 0], [preg_match('/a{20}b/', $subject), preg_match('/a{20}c/', $subject)], 'Oracle.');

        foreach (self::HOST_LIMITS as $limits) {
            $answer = self::underLimits($limits, static fn (): ?string => (new LanguageSolver())->matchEquivalent('/a{20}b/', '/a{20}c/')->counterExample);

            $this->assertSame($subject, $answer, (string) json_encode($limits));
        }
    }

    /**
     * @template T
     *
     * @param array<string, string> $limits
     * @param \Closure(): T         $call
     *
     * @return T
     */
    private static function underLimits(array $limits, \Closure $call): mixed
    {
        $host = [];
        foreach ($limits as $key => $value) {
            $host[$key] = (string) \ini_get($key);
            ini_set($key, $value);
        }

        try {
            return $call();
        } finally {
            foreach ($host as $key => $value) {
                ini_set($key, $value);
            }
        }
    }

    /**
     * @param \Closure(): mixed $question
     */
    private static function refusalOf(\Closure $question): ?string
    {
        try {
            $question();
        } catch (ComplexityException $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }

    private static function solverFor(string $pcre): LanguageSolver
    {
        return new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => $pcre]));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function found(string $pattern, string $subject): array
    {
        preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);

        return $matches;
    }

    /**
     * Whether the run tells the patterns apart on the subject. One past the
     * start of the subject may be named what follows its start alone, which
     * any character may stand before.
     */
    private static function toldApart(MatchRun $run, string $left, string $right, string $subject): bool
    {
        return MatchRunOracle::differ($run, $left, $right, $subject)
            || (!$run->atSubjectStart() && MatchRunOracle::differ($run, $left, $right, 'a'.$subject));
    }

    /**
     * The verdict in every run, the first difference no longer than the
     * engine's own.
     */
    private function assertAnswersAsTheEngine(string $left, string $right, string $letters, bool $alike): void
    {
        $this->requiresCompile($left);
        $this->requiresCompile($right);

        $solver = new LanguageSolver();
        $runs = $solver->runsOfEveryCall($left, $right);
        $this->assertNotNull($runs, \sprintf('No run was found for %s and %s.', $left, $right));
        $all = true;
        // None named says that every run reads the two alike.
        foreach ([] === $runs ? MatchRun::cases() : $runs as $run) {
            $witness = MatchRunOracle::apart($run, $left, $right, $letters, 5);
            $all = $all && null === $witness;
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $result = $solver->matchEquivalentIn($run, $one, $other);
                $this->assertSame(null === $witness, $result->isEquivalent, \sprintf('%s and %s in the %s run: the engine says %s, the solver %s.', $one, $other, $run->name, json_encode($witness), json_encode($result->counterExample)));
                if (null !== $result->counterExample) {
                    $this->assertTrue(self::toldApart($run, $one, $other, $result->counterExample), \sprintf('%s and %s run alike on %s in the %s run.', $one, $other, json_encode($result->counterExample), $run->name));
                    $this->assertLessThanOrEqual(\strlen((string) $witness), \strlen($result->counterExample));
                }
            }
        }
        $this->assertSame($alike, $all, 'The engine tells what the row says.');
    }
}
