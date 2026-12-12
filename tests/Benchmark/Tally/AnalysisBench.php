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

namespace PHPRegex\Tests\Benchmark\Tally;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Benchmark\Support\ColdStart;
use PHPRegex\Tests\Benchmark\Support\Workloads;
use PHPRegex\Tests\Benchmark\Tally\Support\Cases;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;

/**
 * The analyses a consumer asks for by name: the ReDoS verdict the linter
 * and the PHPStan rule read, and the automaton the language questions
 * build. The hook runs the work once, which must take the case's expected
 * path, so a change that moves a case onto another path (a proof onto the
 * budget, a construction onto a guard) stops the case instead of counting
 * other work under its name.
 */
final class AnalysisBench
{
    private RegexParser $parser;

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function redosCases(): iterable
    {
        return Cases::outcomes('redos');
    }

    /**
     * subset-blowup-12 builds a DFA of 8,193 states, half a second natively
     * and too long under the simulation: the timed benchmarks keep it.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function automataCases(): iterable
    {
        return Cases::outcomes('automata', 'subset-blowup-12');
    }

    #[Before]
    public function load(string $group, string $pattern, string $expected): void
    {
        Workloads::warmUp($group, $pattern, $expected, ColdStart::regex()->parser());
        $this->parser = ColdStart::regex()->parser();
    }

    #[DataProvider('redosCases')]
    #[ExpectedFor('bounded-alternation-200', instructions: '164.4M', cycles: '221.7M', memory: '749.4KiB')]
    #[ExpectedFor('email-exponential', instructions: '15.10M', cycles: '22.45M', memory: '128.0KiB')]
    #[ExpectedFor('nested-bounded-repeats', instructions: '39.74M', cycles: '50.43M', memory: '536.8KiB')]
    #[ExpectedFor('nested-bounded-repeats-then-loop', instructions: '40.76M', cycles: '52.83M', memory: '541.4KiB')]
    #[ExpectedFor('nested-plus', instructions: '2.196M', cycles: '4.796M', memory: '47.35KiB')]
    #[ExpectedFor('same-alternation-star', instructions: '2.487M', cycles: '5.034M', memory: '48.43KiB')]
    #[ExpectedFor('unicode-scripts', instructions: '723.1M', cycles: '778.6M', memory: '6.422MiB')]
    #[ExpectedFor('every-match-retry', instructions: '2.422M', cycles: '5.118M', memory: '38.73KiB')]
    #[ExpectedFor('empty-groups-around-loops', instructions: '723.0M', cycles: '818.4M', memory: '3.301MiB')]
    #[ExpectedFor('loop-chain', instructions: '510.7M', cycles: '557.5M', memory: '2.409MiB')]
    public function benchRedos(string $group, string $pattern, string $expected): void
    {
        Workloads::redos($pattern, $this->parser);
    }

    #[DataProvider('automataCases')]
    #[ExpectedFor('arabic-block', instructions: '1.732M', cycles: '3.728M', memory: '28.01KiB')]
    #[ExpectedFor('counted-past-budget', instructions: '25.03M', cycles: '31.80M', memory: '2.657MiB')]
    #[ExpectedFor('mixed-blocks', instructions: '2.112M', cycles: '4.257M', memory: '29.47KiB')]
    #[ExpectedFor('nested-same-alternation', instructions: '6.387M', cycles: '9.293M', memory: '324.9KiB')]
    #[ExpectedFor('same-alternation-counted', instructions: '6.978M', cycles: '9.837M', memory: '488.0KiB')]
    public function benchAutomata(string $group, string $pattern, string $expected): void
    {
        try {
            Workloads::automata($pattern, $this->parser);
        } catch (ComplexityException) {
            // The guard is the path this case is expected to take.
        }
    }
}
