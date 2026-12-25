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

namespace PHPRegex\Tests\Integration\Transpiler;

use PHPRegex\Tests\Integration\Transpiler\Oracle\TargetEngine;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the warning on a lookbehind of several lengths says, checked in the
 * engines: the target reads it as the interpreter of PCRE2 does, and the
 * JIT otherwise; where no warning is given the three agree.
 *
 * The engines are those of the transpiler oracle, Node 20 or later and
 * Python 3.11 or later, and the test runs with it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class LookbehindUnderTheJitOracleTest extends TestCase
{
    use PcreGates;

    /**
     * Each pattern with a subject, where the match stands in it by the
     * interpreter, null where there is none, and whether the JIT says the
     * opposite.
     */
    private const PATTERNS = [
        '/(?<=[a-z]{1,3}(?=[A-Z]))[A-Z]/' => ['subject' => 'abC', 'match' => [2, 3], 'warned' => true],
        '/(?<=a{1,2}(?!b))b/' => ['subject' => 'ab', 'match' => null, 'warned' => true],
        '/(?<!a{1,2}(?!b))b/' => ['subject' => 'ab', 'match' => [1, 2], 'warned' => true],
        '/(?<=\w{1,3}\b)b/' => ['subject' => 'ab', 'match' => null, 'warned' => true],
        '/(?<=a{1,2}$)b/D' => ['subject' => 'ab', 'match' => null, 'warned' => true],
        '/(?<=a(?=b)|cc?)b/' => ['subject' => 'ab', 'match' => [1, 2], 'warned' => true],
        '/(?<=(?:é|漢)(?!b))b/' => ['subject' => 'éb', 'match' => null, 'warned' => true],
        '/(?<=a(?=b)|bb(?=c))b/' => ['subject' => 'ab', 'match' => [1, 2], 'warned' => false],
        '/(?<=a{1,2}(?=a)a)b/' => ['subject' => 'aab', 'match' => [2, 3], 'warned' => false],
        '/(?<=\w{1,3})\bb/' => ['subject' => 'ab', 'match' => null, 'warned' => false],
    ];

    /**
     * Those Python takes, whose branches have one length each in characters.
     */
    private const FOR_PYTHON = ['/(?<=(?:é|漢)(?!b))b/', '/(?<=a(?=b)|bb(?=c))b/'];

    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_reads_the_lookbehind_as_the_interpreter_does(string $target): void
    {
        $this->requiresPcre2('10.43', 'A lookbehind of several lengths');
        $engine = 'python' === $target ? TargetEngine::python() : TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: TRANSPILER_ORACLE_NODE and TRANSPILER_ORACLE_PYTHON name other binaries.', $target, 'python' === $target ? 'Python 3.11 or later' : 'Node 20 or later'));

        $regex = Regex::create();
        $whole = 'html_pattern' === $target;
        $patterns = 'python' === $target ? array_intersect_key(self::PATTERNS, array_flip(self::FOR_PYTHON)) : self::PATTERNS;
        $cases = [];
        $expected = [];
        foreach ($patterns as $pattern => ['subject' => $subject, 'match' => $match, 'warned' => $warned]) {
            $found = null === $match ? 0 : 1;
            if (self::runsTheJit()) {
                $this->assertSame($warned ? 1 - $found : $found, preg_match($pattern, $subject), $pattern.' by the JIT');
            }

            $this->assertSame($found, preg_match(PcreInterpreter::pattern($pattern), $subject), $pattern.' by the interpreter');

            $result = $regex->transpile($pattern, $target);
            $this->assertSame($warned, [] !== preg_grep('/^In the lookbehind .* the JIT of PCRE2 10\.43 and later reads/', $result->warnings), $pattern.' for '.$target);

            $cases[] = ['pattern' => $result->pattern, 'flags' => $whole ? 'v' : $result->flags, 'whole' => $whole, 'subjects' => [[$subject, 0]]];
            $expected[] = null !== $match && $whole ? [0, mb_strlen($subject, 'UTF-8')] : $match;
        }

        $written = array_keys($patterns);
        foreach ($engine->run($cases) as $index => $outcome) {
            $this->assertNull($outcome['error'], $written[$index].' for '.$target);
            $this->assertSame($expected[$index], $outcome['results'][0][0] ?? null, $written[$index].' for '.$target);
        }
    }

    /**
     * @return iterable<string, array{target: string}>
     */
    public static function provideTargets(): iterable
    {
        yield 'javascript' => ['target' => 'javascript'];
        yield 'html_pattern' => ['target' => 'html_pattern'];
        yield 'python' => ['target' => 'python'];
    }
}
