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

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Integration\Transpiler\Oracle\TargetEngine;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the warning on a match PCRE2 misses by a lookahead says, checked in
 * the engines: PCRE2 finds nothing where the target, which starts a match
 * anywhere, finds one, and finds the same under "(*NO_START_OPT)"; where no
 * warning is given the two agree.
 *
 * The engines are those of the transpiler oracle, Node 20 or later and
 * Python 3.11 or later, and the test runs with it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class LookaheadStartOracleTest extends TestCase
{
    /**
     * Each pattern with a subject, where the match stands in it, null where
     * there is none, and from which release PCRE2 finds it: every one where
     * null, none for "never", and up to 10.42 for "until 10.43".
     */
    private const PATTERNS = [
        '/(?=a)b?A/i' => ['subject' => 'xa', 'match' => [1, 2], 'from' => 'never'],
        '/(?=ab)b?A/i' => ['subject' => 'xab', 'match' => [1, 2], 'from' => 'never'],
        '/(?=(?:x|y){0})a?/' => ['subject' => 'a', 'match' => [0, 1], 'from' => 'never'],
        '/(?=A|[Aa])\w/' => ['subject' => 'a', 'match' => [0, 1], 'from' => 'never'],
        '/(?=a?a)b?[Aa]/' => ['subject' => 'xa', 'match' => [1, 2], 'from' => 'never'],
        '/(?=a)b?a/' => ['subject' => 'xa', 'match' => [1, 2], 'from' => '10.45'],
        '/(?=1)[+-]?1$/' => ['subject' => 'x1', 'match' => [1, 2], 'from' => '10.45'],
        '/(?=(?=(?=a)a))b?[Aa]/' => ['subject' => 'a', 'match' => [0, 1], 'from' => 'never'],
        '/(?=(?=\w)a)b?[Aa]/' => ['subject' => 'a', 'match' => [0, 1], 'from' => 'until 10.43'],
        '/a?(?=a)[Aa]/' => ['subject' => 'a', 'match' => [0, 1], 'from' => '10.43'],
        '/[Aa]{2}/' => ['subject' => 'xaa', 'match' => [1, 3], 'from' => '10.40'],
        '/(?=a)(?>b?)A/i' => ['subject' => 'xa', 'match' => [1, 2], 'from' => 'never'],
        '/(?=a)A/i' => ['subject' => 'xa', 'match' => [1, 2], 'from' => null],
        '/(?=a)b?\w/' => ['subject' => 'xa', 'match' => [1, 2], 'from' => null],
        '/(?=[Aa]|A)\w/' => ['subject' => 'a', 'match' => [0, 1], 'from' => null],
        '/(?=a)b?Ab/i' => ['subject' => 'xab', 'match' => [1, 3], 'from' => null],
        '/(?=b)b?A/i' => ['subject' => 'xa', 'match' => null, 'from' => null],
    ];

    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_finds_the_match_pcre_misses(string $target): void
    {
        $engine = 'python' === $target ? TargetEngine::python() : TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: TRANSPILER_ORACLE_NODE and TRANSPILER_ORACLE_PYTHON name other binaries.', $target, 'python' === $target ? 'Python 3.11 or later' : 'Node 20 or later'));

        $regex = Regex::create();
        $whole = 'html_pattern' === $target;
        $cases = [];
        $expected = [];
        foreach (self::PATTERNS as $pattern => ['subject' => $subject, 'match' => $match, 'from' => $from]) {
            $missed = match ($from) {
                null => false,
                'never' => true,
                'until 10.43' => PcreTarget::runtime()->pcreAtLeast('10.43'),
                default => !PcreTarget::runtime()->pcreAtLeast($from),
            };
            $found = null === $match ? 0 : 1;
            $this->assertSame([$missed ? 0 : $found, $found], [preg_match($pattern, $subject), preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $subject)], $pattern.' in PCRE');

            $result = $regex->transpile($pattern, $target);
            $this->assertSame($missed, [] !== preg_grep('/finds a match PCRE2 may miss/', $result->warnings), $pattern.' for '.$target);

            $cases[] = ['pattern' => $result->pattern, 'flags' => $whole ? 'v' : $result->flags, 'whole' => $whole, 'subjects' => [[$subject, 0]]];
            $expected[] = null !== $match && $whole ? [0, \strlen($subject)] : $match;
        }

        $patterns = array_keys(self::PATTERNS);
        foreach ($engine->run($cases) as $index => $outcome) {
            $this->assertNull($outcome['error'], $patterns[$index].' for '.$target);
            $this->assertFalse($outcome['timedOut'] ?? false, $patterns[$index].' for '.$target);
            $this->assertSame($expected[$index], $outcome['results'][0][0] ?? null, $patterns[$index].' for '.$target);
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
