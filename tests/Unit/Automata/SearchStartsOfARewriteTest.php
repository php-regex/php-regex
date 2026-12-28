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

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under (*CRLF), (*ANYCRLF) and (*ANY) the starts a search tries hang on
 * how the pattern is written: on a "\r" or a "\n" it spells, on what leads
 * it, and for the JIT on the characters it looks for first. Two spellings
 * of one pattern may try other starts, and a rewrite is proven only where
 * both surely try the same.
 */
final class SearchStartsOfARewriteTest extends TestCase
{
    use PcreGates;

    /**
     * The first spelling tries the start between the "\r" and the "\n" of
     * the witness, and finds a match there; the second goes past it, or is
     * searched by lines, and finds none without the JIT. No question a
     * rewrite is checked through holds the two alike, and the optimizer
     * keeps the first as written.
     */
    #[Test]
    #[DataProvider('provideSpellingsThatTryOtherStarts')]
    public function test_two_spellings_that_try_other_starts_are_told_apart(string $left, string $right, string $witness, int $withJit): void
    {
        $this->assertSame(1, preg_match('/(*NO_JIT)'.substr($left, 1), $witness, $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame((int) strpos($witness, "\r\n") + 1, $matches[0][1]);
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($right, 1), $witness));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($left, $witness));
            $this->assertSame($withJit, JitInAFreshProcess::matched($right, $witness));
        }

        $solver = new LanguageSolver();
        $this->assertFalse($solver->readAlike($left, $right));
        $this->assertFalse($solver->rewritesAlikeInPlace($left, $right));
        $this->assertNotSame([], $solver->runsOfEveryCall($left, $right));
        $this->assertSame($left, (new Optimizer(RegexParser::create()))->optimize($left)->optimized);
        $this->assertSame('/(*NO_JIT)'.substr($left, 1), (new Optimizer(RegexParser::create()))->optimize('/(*NO_JIT)'.substr($left, 1))->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($left);
    }

    /**
     * Neither spelling writes a "\r" or a "\n", and each matches two
     * characters or more: the interpreter tries the "\r" of the witness
     * and goes past the "\n", and the JIT, which looks for a later
     * character of the pattern, finds the match that starts between the
     * two with the second spelling. Which starts it tries hangs on how
     * each character is spelled, a class or an escape: nothing proves the
     * two alike.
     */
    #[Test]
    #[DataProvider('provideSpellingsTheJitMayReadApart')]
    public function test_two_spellings_of_starts_the_jit_chooses_are_not_proven_alike(string $left, string $right, string $witness): void
    {
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($left, 1), $witness));
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($right, 1), $witness));
        $this->assertSame(1, preg_match($left, $witness, $matches, 0, 1));
        $this->assertSame(1, preg_match($right, $witness, $matches, 0, 1));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($right, $witness));
        }

        $solver = new LanguageSolver();
        $this->assertFalse($solver->readAlike($left, $right));
        $this->assertFalse($solver->rewritesAlikeInPlace($left, $right));
        $this->assertNotSame([], $solver->runsOfEveryCall($left, $right));
        $this->assertSame($left, (new Optimizer(RegexParser::create()))->optimize($left)->optimized);
        $this->assertSame('/(*NO_JIT)'.substr($left, 1), (new Optimizer(RegexParser::create()))->optimize('/(*NO_JIT)'.substr($left, 1))->optimized);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($right);
    }

    /**
     * Both spellings try every start, both go past the one between a "\r"
     * and the "\n" after it, or no match of either starts there: the
     * engine writes the same $matches with both on every subject, with the
     * JIT and without, and the rewrite is proven as under any convention.
     *
     * The optimizer writes it where the JIT is off. Elsewhere it keeps the
     * pattern: it writes none under these newlines that PCRE2 compiles
     * otherwise, whether the JIT reads the two alike or not.
     */
    #[Test]
    #[DataProvider('provideSpellingsThatTryTheSameStarts')]
    public function test_two_spellings_that_try_the_same_starts_are_still_proven_alike(string $left, string $right): void
    {
        foreach (self::subjects(['a', 'b', '1', "\r", "\n"], 4) as $subject) {
            preg_match($left, $subject, $written, \PREG_OFFSET_CAPTURE);
            preg_match($right, $subject, $other, \PREG_OFFSET_CAPTURE);
            $this->assertSame($written, $other, \sprintf('%s and %s on %s.', $left, $right, json_encode($subject)));
            preg_match('/(*NO_JIT)'.substr($left, 1), $subject, $withoutJit, \PREG_OFFSET_CAPTURE);
            $this->assertSame($written, $withoutJit, \sprintf('%s on %s, without the JIT.', $left, json_encode($subject)));
            preg_match('/(*NO_JIT)'.substr($right, 1), $subject, $withoutJit, \PREG_OFFSET_CAPTURE);
            $this->assertSame($written, $withoutJit, \sprintf('%s on %s, without the JIT.', $right, json_encode($subject)));
        }

        $solver = new LanguageSolver();
        $this->assertTrue($solver->readAlike($left, $right));
        $this->assertTrue($solver->rewritesAlikeInPlace($left, $right));
        $this->assertSame([], $solver->runsOfEveryCall($left, $right));
        $optimizer = new Optimizer(RegexParser::create());
        $this->assertSame('/(*NO_JIT)'.substr($right, 1), $optimizer->optimize('/(*NO_JIT)'.substr($left, 1))->optimized);
        $this->assertSame($left, $optimizer->optimize($left)->optimized);
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string, withJit: int}>
     */
    public static function provideSpellingsThatTryOtherStarts(): iterable
    {
        // A "\n" counted no time is still written: the search tries every
        // start with it, and goes past the one between without it.
        foreach (['(*ANYCRLF)', '(*CRLF)', '(*ANY)'] as $convention) {
            yield 'a line feed counted no time before two characters, under '.$convention => ['left' => '/'.$convention.'\n{0}\sa/', 'right' => '/'.$convention.'\sa/', 'witness' => "\r\na", 'withJit' => 1];
            // A run of dots leads a search by lines, a group of one does not.
            yield 'a dot in a group, any number of times, under '.$convention => ['left' => '/'.$convention.'(?:.)*\n/', 'right' => '/'.$convention.'.*\n/', 'witness' => "\r\n", 'withJit' => 0];
        }
        // One tries every start, the other goes past the one between.
        yield 'a line feed counted no time before one character' => ['left' => '/(*ANYCRLF)\n{0}\s\z/', 'right' => '/(*ANYCRLF)\s\z/', 'witness' => "\r\n", 'withJit' => 0];
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string}>
     */
    public static function provideSpellingsTheJitMayReadApart(): iterable
    {
        foreach (['(*ANYCRLF)', '(*CRLF)', '(*ANY)'] as $convention) {
            // The JIT of PCRE2 10.49 finds nothing with the class, where
            // the ones before it find the same match with both.
            yield 'a class of digits and a digit, under '.$convention => ['left' => '/'.$convention.'\s[0-9]a/', 'right' => '/'.$convention.'\s\da/', 'witness' => "\r\n1a"];
        }
        yield 'a space in a class and a space' => ['left' => '/(*ANYCRLF)[\s]a/', 'right' => '/(*ANYCRLF)\sa/', 'witness' => "\r\na"];
        yield 'a group of one letter and the letter' => ['left' => '/(*ANYCRLF)\s(?:a)/', 'right' => '/(*ANYCRLF)\sa/', 'witness' => "\r\na"];
    }

    /**
     * @return iterable<string, array{left: string, right: string}>
     */
    public static function provideSpellingsThatTryTheSameStarts(): iterable
    {
        yield 'both write a line feed' => ['left' => '/(*ANYCRLF)\n[0-9]b/', 'right' => '/(*ANYCRLF)\n\db/'];
        yield 'both write a line feed under (*CRLF)' => ['left' => '/(*CRLF)\n[0-9]b/', 'right' => '/(*CRLF)\n\db/'];
        yield 'both of one character that writes neither' => ['left' => '/(*ANYCRLF)(?:\s)\z/', 'right' => '/(*ANYCRLF)\s\z/'];
        yield 'both of one character after a digit or none' => ['left' => '/(*ANY)[0-9]?\v\z/', 'right' => '/(*ANY)\d?\v\z/'];
        yield 'neither starts with a line feed' => ['left' => '/(*ANYCRLF)a[0-9]b/', 'right' => '/(*ANYCRLF)a\db/'];
        yield 'neither starts with a line feed under (*ANY)' => ['left' => '/(*ANY)a[0-9]\s/', 'right' => '/(*ANY)a\d\s/'];
    }

    /**
     * @param list<string> $letters
     *
     * @return list<string>
     */
    private static function subjects(array $letters, int $length): array
    {
        $all = [''];
        $layer = [''];
        for ($size = 1; $size <= $length; $size++) {
            $next = [];
            foreach ($layer as $prefix) {
                foreach ($letters as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            array_push($all, ...$next);
            $layer = $next;
        }

        return $all;
    }
}
