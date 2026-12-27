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

namespace PHPRegex\Tests\Integration\Infection;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Infection\Judge\Budget;
use PHPRegex\Infection\Judge\EquivalenceJudge;
use PHPRegex\Infection\Mutation\Family;
use PHPRegex\Infection\Mutation\MutationPipeline;
use PHPRegex\Infection\Site\Observation;
use PHPRegex\Infection\Site\PatternCall;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A mutant the automata prove alike changes what a test sees where the JIT
 * misses a match of one of the two: a test can kill it, and it is produced.
 */
final class MutantsTheJitReadsApartTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * @param string $subject one the interpreter finds with both, and the JIT up to 10.50 with the mutant alone
     */
    #[Test]
    #[DataProvider('provideMutantsTheJitReadsApart')]
    public function test_a_mutant_the_jit_may_read_apart_is_not_judged_alike(Observation $observation, string $pattern, string $mutant, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($mutant), $subject)]);
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame([0, 1], [JitInAFreshProcess::matched($pattern, $subject), JitInAFreshProcess::matched($mutant, $subject)], 'PCRE2 '.\PCRE_VERSION);
        }

        $this->assertNull((new EquivalenceJudge())->judge($observation, $pattern, $mutant, new Budget())->alike);
        $this->assertNull(self::judgedAlike($observation, $pattern, $mutant, '8.4', '10.50'));
        $this->assertTrue(self::judgedAlike($observation, PcreInterpreter::pattern($pattern), PcreInterpreter::pattern($mutant), '8.4', '10.50'), 'Only the JIT keeps it from being judged alike.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{observation: Observation, pattern: string, mutant: string, subject: string}>
     */
    public static function provideMutantsTheJitReadsApart(): iterable
    {
        yield 'a counted capture that holds another, with its matches' => ['observation' => Observation::Matches, 'pattern' => '/(aa|(a)){2,}+/', 'mutant' => '/(aa|(a)){2,}/', 'subject' => 'aa'];
        yield 'a property of a class that a match may skip, matches or none' => ['observation' => Observation::Match, 'pattern' => '/aaaa[\pL]?/', 'mutant' => '/aaaa/', 'subject' => 'aaaa'];
    }

    #[Test]
    #[DataProvider('provideMutantsTheJitReadsAlike')]
    public function test_a_mutant_the_jit_reads_alike_is_still_judged_alike(Observation $observation, string $pattern, string $mutant, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($mutant), $subject)]);
        if (self::runsTheJit()) {
            $this->assertSame([1, 1], [JitInAFreshProcess::matched($pattern, $subject), JitInAFreshProcess::matched($mutant, $subject)], 'PCRE2 '.\PCRE_VERSION);
        }

        $this->assertTrue((new EquivalenceJudge())->judge($observation, $pattern, $mutant, new Budget())->alike);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{observation: Observation, pattern: string, mutant: string, subject: string}>
     */
    public static function provideMutantsTheJitReadsAlike(): iterable
    {
        yield 'a counted group that captures nothing' => ['observation' => Observation::Matches, 'pattern' => '/(?:b|a){2,}+/', 'mutant' => '/(?:b|a){2,}/', 'subject' => 'aa'];
        yield 'a property in no class' => ['observation' => Observation::Match, 'pattern' => '/aaaa\pL?/', 'mutant' => '/aaaa/', 'subject' => 'aaaa'];
        yield 'a property the match reads' => ['observation' => Observation::Match, 'pattern' => '/aaaa[\pL]+/', 'mutant' => '/aaaa[\pL]/', 'subject' => 'aaaab'];
    }

    /**
     * PCRE2 10.45 and 10.47 as released find nothing in "aa1b" with the
     * mutant: its "[ab]{0,2}" counts from none after an item the match may
     * skip. The other releases find it with both.
     */
    #[Test]
    public function test_a_mutant_the_jit_of_the_target_may_read_apart_is_not_judged_alike(): void
    {
        [$pattern, $mutant] = ['/[ab]{0,2}b[ab]{0,2}/i', '/[ab]{0,1}b[ab]{0,2}/i'];
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), 'aa1b'), preg_match(PcreInterpreter::pattern($mutant), 'aa1b')]);
        if (self::runsTheJit() && self::isKnownFor(['10.47'])) {
            $this->assertSame([1, 1], [JitInAFreshProcess::matched($pattern, 'aa1b'), JitInAFreshProcess::matched($mutant, 'aa1b')], 'PCRE2 '.\PCRE_VERSION);
        }

        $alike = [];
        foreach (['10.44' => '8.4', '10.45' => '8.5', '10.47' => '8.5', '10.48' => '8.5'] as $release => $php) {
            $alike[$release] = self::judgedAlike(Observation::Match, $pattern, $mutant, $php, $release);
        }
        $this->assertSame(['10.44' => true, '10.45' => null, '10.47' => null, '10.48' => true], $alike);
        $this->assertTrue(self::judgedAlike(Observation::Match, PcreInterpreter::pattern($pattern), PcreInterpreter::pattern($mutant), '8.5', '10.47'), 'Only the JIT keeps it from being judged alike.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    #[Test]
    public function test_a_mutant_the_jit_may_read_apart_is_produced(): void
    {
        [$pattern, $mutant] = ['/(aa|(a)){2,}+/', '/(aa|(a)){2,}/'];
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), 'aa'), preg_match(PcreInterpreter::pattern($mutant), 'aa')]);
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame([0, 1], [JitInAFreshProcess::matched($pattern, 'aa'), JitInAFreshProcess::matched($mutant, 'aa')], 'PCRE2 '.\PCRE_VERSION);
        }

        $call = PatternCall::fromNode(new FuncCall(new Name('preg_match'), [new Arg(new String_($pattern)), new Arg(new Variable('subject')), new Arg(new Variable('matches'))]));
        $this->assertInstanceOf(PatternCall::class, $call);
        $mutants = [];
        foreach ((new MutationPipeline(Family::Quantifier))->mutants($call) as $produced) {
            // The subject that kills a mutant is written in a comment.
            $mutants[] = preg_replace('/\(\?#[^)]*\)/', '', $produced);
        }
        $this->assertContains($mutant, $mutants);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * What the judge answers for the PHP and the PCRE2 named.
     */
    private static function judgedAlike(Observation $observation, string $pattern, string $mutant, string $php, string $release): ?bool
    {
        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => $php, 'pcre_version' => $release]));

        return (new EquivalenceJudge($solver))->judge($observation, $pattern, $mutant, new Budget())->alike;
    }
}
