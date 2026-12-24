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
use PHPRegex\Tests\Support\MatchRunOracle;
use PHPRegex\Tests\Support\PcreGates;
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
    use PcreGates;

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

    /**
     * A subject that tells two patterns apart was run on the engine: where
     * the engine gives up, nothing says the two differ there.
     */
    #[Test]
    public function test_a_counterexample_the_engine_gives_up_on_is_not_returned(): void
    {
        $solver = new LanguageSolver();
        $this->assertSame('ab', $solver->matchEquivalent('/a+b/', '/a+c/')->counterExample);

        $limit = (string) \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $gaveUp = preg_match('/(*NO_JIT)a+b/', 'ab');
            $refusal = null;
            $solver->matchEquivalent('/a+b/', '/a+c/');
        } catch (ComplexityException $refusal) {
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertFalse($gaveUp, 'Oracle: past the limit the engine gives no answer.');
        $this->assertSame('The running engine does not confirm the first subject the match solver tells these patterns apart on, so the solver gives no answer.', $refusal?->getMessage());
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
        foreach ($runs as $run) {
            $witness = MatchRunOracle::apart($run, $left, $right, $letters, 5);
            $all = $all && null === $witness;
            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $result = $solver->matchEquivalentIn($run, $one, $other);
                $this->assertSame(null === $witness, $result->isEquivalent, \sprintf('%s and %s in the %s run: the engine says %s, the solver %s.', $one, $other, $run->name, json_encode($witness), json_encode($result->counterExample)));
                if (null !== $result->counterExample) {
                    $subject = MatchRun::Search === $run ? $result->counterExample : 'a'.$result->counterExample;
                    $this->assertTrue(MatchRunOracle::differ($run, $one, $other, $result->counterExample) || MatchRunOracle::differ($run, $one, $other, $subject), \sprintf('%s and %s run alike on %s in the %s run.', $one, $other, json_encode($result->counterExample), $run->name));
                    $this->assertLessThanOrEqual(\strlen((string) $witness), \strlen($result->counterExample));
                }
            }
        }
        $this->assertSame($alike, $all, 'The engine tells what the row says.');
    }
}
