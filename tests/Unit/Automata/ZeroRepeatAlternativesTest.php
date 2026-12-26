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
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 steps over the first alternative of a group repeated no time, and
 * only that one, when it reads which item the pattern opens with: it then
 * reads the second alternative as that item. A dot repeated from zero
 * without bound there makes the pattern start every match at the start of
 * the subject or of a line: "/(?:x|.*){0}a/" finds nothing in "ba", where
 * "/a/" finds "a", on PCRE2 10.39, 10.44 and 10.49, with and without the
 * JIT. Both solvers refuse such a group; one whose second alternative
 * opens otherwise, or repeats a dot from one, or up to a bound, or repeats
 * something else, reads as nothing and is answered.
 */
final class ZeroRepeatAlternativesTest extends TestCase
{
    use PcreGates;

    private const AUTOMATA = 'A dot repeated from zero without bound in an alternative after the first of a group repeated no time still moves where PCRE2 tries a match, "/(?:x|.*){0}a/" finding nothing in "ba", which the automata solver does not read.';

    private const MATCH = 'A dot repeated from zero without bound in an alternative after the first of a group repeated no time still moves where PCRE2 tries a match, "/(?:x|.*){0}a/" finding nothing in "ba", which the match solver does not read.';

    /**
     * The rows PCRE2 reads apart from a release on only: a class of every
     * character is the code of a dot under "s" from 10.45.
     */
    private const NEWER = ['10.45' => ['/(?:x|[\s\S]*){0}a/']];

    #[Test]
    #[DataProvider('provideRepeatsReadAsTheStart')]
    public function test_a_repeat_from_zero_in_a_later_alternative_of_a_group_repeated_no_time_is_refused(string $pattern, string $without, string $subject): void
    {
        $this->requiresPcre2For($pattern, self::NEWER);

        // Oracle: the engine finds otherwise than without the group, with
        // its interpreter and with its JIT.
        $this->assertNotSame(self::firstMatch($without, $subject), self::firstMatch($pattern, $subject), \sprintf('%s and %s find the same in "%s".', $pattern, $without, $subject));
        $this->assertNotSame(self::firstMatch(PcreInterpreter::pattern($without), $subject), self::firstMatch(PcreInterpreter::pattern($pattern), $subject), \sprintf('%s and %s find the same in "%s" without the JIT.', $pattern, $without, $subject));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matches($without, $subject), JitInAFreshProcess::matches($pattern, $subject), \sprintf('%s and %s find the same in "%s" with the JIT.', $pattern, $without, $subject));
        }

        // Before 10.44 the repeat in an atomic group is refused first,
        // wherever the group stands.
        $first = str_contains($pattern, '(?>') && !PcreTarget::runtime()->pcreAtLeast('10.44') ? RunInAtomicGroup::MESSAGE : null;

        $solver = new LanguageSolver();
        $this->assertSame($first ?? self::AUTOMATA, self::refusal(static fn () => $solver->equivalent($pattern, $without, new SolverOptions(matchMode: MatchMode::Partial))));
        $this->assertSame($first ?? self::AUTOMATA, self::refusal(static fn () => $solver->compile($pattern)));
        $this->assertSame($first ?? self::MATCH, self::refusal(static fn () => $solver->matchEquivalent($pattern, $without)));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideRepeatsReadAsTheStart(): iterable
    {
        yield 'a dot repeated from zero' => ['pattern' => '/(?:x|.*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a lazy dot repeated from zero' => ['pattern' => '/(?:x|.*?){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a possessive dot repeated from zero' => ['pattern' => '/(?:x|.*+){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a dot repeated from zero under s' => ['pattern' => '/(?:x|.*){0}a/s', 'without' => '/a/s', 'subject' => "b\na"];
        yield 'an open count from zero' => ['pattern' => '/(?:x|.{0,}){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'no newline repeated from zero after an empty alternative' => ['pattern' => '/(?:|\N*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a dot repeated in a group' => ['pattern' => '/(?:x|(?:.*)+){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a dot repeated after a group repeated no time' => ['pattern' => '/(?:x|(?:y){0}.*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'after a group of two alternatives' => ['pattern' => '/(?:(?:x|y)|.*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'an atomic group' => ['pattern' => '/(?>x|.*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'after a group repeated no time of one alternative' => ['pattern' => '/(?:y){0}(?:x|.*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'before a class' => ['pattern' => '/(?:x|.*){0}\w/', 'without' => '/\w/', 'subject' => "\tb"];
        yield 'a class of every character from PCRE2 10.45' => ['pattern' => '/(?:x|[\s\S]*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a dot under u' => ['pattern' => '/(?:x|.*){0}a/u', 'without' => '/a/u', 'subject' => 'ba'];
        yield 'any character' => ['pattern' => '/(?:x|\p{Any}*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'one byte' => ['pattern' => '/(?:x|\C*){0}a/', 'without' => '/a/', 'subject' => 'ba'];
        yield 'a dot under any newline' => ['pattern' => '/(*ANY)(?:x|.*){0}a/', 'without' => '/(*ANY)a/', 'subject' => 'ba'];
        yield 'a dot under the newline NUL' => ['pattern' => '/(*NUL)(?:x|.*){0}a/', 'without' => '/(*NUL)a/', 'subject' => 'ba'];
    }

    /**
     * Oracle: on every subject over "a", "b", "x" and "\n" up to three
     * characters, the engine finds what it finds without the group, with
     * and without the JIT.
     */
    #[Test]
    #[DataProvider('provideRepeatsReadAsNothing')]
    public function test_a_group_repeated_no_time_pcre2_steps_over_is_answered(string $pattern, string $without): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::firstMatch($without, $subject), self::firstMatch($pattern, $subject), \sprintf('%s and %s differ on %s.', $pattern, $without, json_encode($subject)));
            $this->assertSame(self::firstMatch(PcreInterpreter::pattern($without), $subject), self::firstMatch(PcreInterpreter::pattern($pattern), $subject), \sprintf('%s and %s differ on %s without the JIT.', $pattern, $without, json_encode($subject)));
        }

        $solver = new LanguageSolver();
        $this->assertTrue($solver->equivalent($pattern, $without, new SolverOptions(matchMode: MatchMode::Partial))->isEquivalent);
        $this->assertTrue($solver->matchEquivalent($pattern, $without)->isEquivalent);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideRepeatsReadAsNothing(): iterable
    {
        yield 'a group of one alternative' => ['pattern' => '/(?:.*){0}a/', 'without' => '/a/'];
        yield 'a dot repeated in the first alternative' => ['pattern' => '/(?:.*|x){0}a/', 'without' => '/a/'];
        yield 'a dot repeated from one' => ['pattern' => '/(?:x|.+){0}a/', 'without' => '/a/'];
        yield 'a dot repeated up to a bound' => ['pattern' => '/(?:x|.{0,3}){0}a/', 'without' => '/a/'];
        yield 'a dot repeated after a letter, in one alternative' => ['pattern' => '/(?:x.*){0}a/', 'without' => '/a/'];
        yield 'a letter repeated from zero' => ['pattern' => '/(?:x|a*){0}a/', 'without' => '/a/'];
        yield 'a class that leaves out a letter repeated from zero' => ['pattern' => '/(?:x|[^a]*){0}a/', 'without' => '/a/'];
        yield 'a word character repeated from zero' => ['pattern' => '/(?:x|\w*){0}a/', 'without' => '/a/'];
        yield 'a group repeated once at most' => ['pattern' => '/(?:x|.*)?a/', 'without' => '/(?:x|.*|)a/'];
    }

    /**
     * Every string over "a", "b", "x" and "\n", up to three characters.
     *
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = [''];
        $last = [''];
        for ($length = 1; $length <= 3; $length++) {
            $next = [];
            foreach ($last as $prefix) {
                foreach (['a', 'b', 'x', "\n"] as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            array_push($subjects, ...$next);
            $last = $next;
        }

        return $subjects;
    }

    /**
     * The first match and its offset, none where there is none.
     *
     * @return array<array{string, int}>
     */
    private static function firstMatch(string $pattern, string $subject): array
    {
        preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE);

        return $match;
    }

    /**
     * The message the call is refused with, or null when it answers.
     *
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call): ?string
    {
        try {
            $call();
        } catch (ComplexityException $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }
}
