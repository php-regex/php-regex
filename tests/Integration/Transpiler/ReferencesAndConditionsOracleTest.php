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
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A relative reference, "\g{-1}", is written with the number of the group
 * it stands for, and a condition on a group, "(?(1)", "(?(<n>)", "(?(-1)",
 * is written for Python as re spells it. Each pattern, transpiled, finds
 * in the engine the match and the groups preg_match() finds, on every
 * subject.
 *
 * The engines are those of the transpiler oracle, Node 20 or later and
 * Python 3.11 or later, and the test runs with it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class ReferencesAndConditionsOracleTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'aa', 'ab', 'aba', 'abab', 'abba', 'ac', 'acab', 'b', 'ba', 'bb', 'c', 'ca', 'caba', 'cb', 'C', 'abcb', 'aa0', 'xaa', 'a(', 'ad', 'd', 'bab'];

    /**
     * The patterns both targets write.
     */
    private const BOTH = [
        '/(a)\g{-1}/', '/(a)(b)\g-2/', '/(a)(b)\g{-1}/', '/(a)(b)((c)\g{-3})/', '/(a)\g{-1}0/', '/(?<n>a)(b)\g{-2}/',
        '/(a)(?:b\g{-1})+/', '/(?:(a)\g{-1})+/', '/(a)|b(c)\g{-1}/', '/(?=(a))\g{-1}b/',
    ];

    /**
     * JavaScript reads a reference in a lookbehind, where Python refuses it.
     */
    private const JAVASCRIPT = ['/(a)(?<=\g{-1})b/', '/(a)(b)(?<=\g{-2}\g{-1})/'];

    /**
     * The patterns Python alone writes: a condition, and a reference
     * JavaScript reads before its group has matched, as the empty string.
     */
    private const PYTHON = [
        '/(a)?(?(1)b|c)/', '/(?<n>a)?(?(<n>)b|c)/', "/(?<n>a)?(?('n')b)/", '/(?<n>a)?(?(n)b|c)/', '/(a)?(?(-1)b|c)/',
        '/(?(+1)b|c)(a)/', '/(a)?(?(01)b)/', '/(?:(?(1)b|c)(a))+/', '/(a(?(1)b|c))+/', '/(a)?(?(1)a(?i)b|c)/',
        '/(a)?(?(1)(?(1)b|c)|a)/', '/(?:(a)|b)(?(1)b|a)/', '/(a)?(?(1)|c)/', '/(a)?b(?(-1)a)$/', '/(a)?\g{-1}b/',
        '/(?:(a)|b(?(1)a|c))+/', '/(?(n)b|c)(?<n>a)/', '/(?<n>a)?(?<=(?(n)a|b))b/', '/(a)?(?(1)(?:b|c)|d)/', '/(a)?(?(1)[(]|\B)/',
    ];

    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_matches_what_preg_match_matches(string $target): void
    {
        $engine = 'python' === $target ? TargetEngine::python() : TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: TRANSPILER_ORACLE_NODE and TRANSPILER_ORACLE_PYTHON name other binaries.', $target, 'python' === $target ? 'Python 3.11 or later' : 'Node 20 or later'));

        $regex = Regex::create(['cache' => null]);
        $patterns = 'python' === $target ? [...self::BOTH, ...self::PYTHON] : [...self::BOTH, ...self::JAVASCRIPT];
        $cases = [];
        $expected = [];
        foreach ($patterns as $pattern) {
            $result = $regex->transpile($pattern, $target);
            $cases[] = ['pattern' => $result->pattern, 'flags' => $result->flags, 'whole' => false, 'subjects' => array_map(static fn (string $subject): array => [$subject, 0], self::SUBJECTS)];
            // Oracle: what PCRE finds on each subject, the subjects being ASCII.
            $expected[] = array_map(static fn (string $subject): ?array => self::spans($pattern, $subject), self::SUBJECTS);
        }

        foreach ($engine->run($cases) as $index => $outcome) {
            $pattern = $patterns[$index];
            $this->assertNull($outcome['error'], $pattern.' as '.$cases[$index]['pattern'].' for '.$target);
            $this->assertFalse($outcome['timedOut'] ?? false, $pattern.' for '.$target);
            foreach (self::SUBJECTS as $i => $subject) {
                $this->assertSame($expected[$index][$i], $outcome['results'][$i], \sprintf('%s as %s for %s on "%s"', $pattern, $cases[$index]['pattern'], $target, $subject));
            }
        }
    }

    #[Test]
    public function test_python_refuses_the_conditions_left_untranslated(): void
    {
        $engine = TargetEngine::python();
        $this->assertTrue($engine->isAvailable(), 'The python oracle needs Python 3.11 or later: TRANSPILER_ORACLE_PYTHON names another binary.');

        // Each condition re cannot read, and the pattern as it would be
        // written for re.
        $refused = [
            '/(?(?=a)ab|c)/' => '(?(?=a)ab|c)',
            '/(?(R)a|b)/' => '(?(R)a|b)',
            '/(?<=(a)(?(1)a|b))/' => '(?<=(a)(?(1)a|b))',
            '/(a(?<=(?(1)a|b)))/' => '(a(?<=(?(1)a|b)))',
            '/(?<=(?(<n>)a|b))(?<n>c)/' => '(?<=(?(1)a|b))(?P<n>c)',
        ];

        $regex = Regex::create(['cache' => null]);
        $cases = [];
        foreach ($refused as $pattern => $python) {
            // Oracle: PCRE compiles the pattern.
            $this->assertNotFalse(@preg_match($pattern, ''), $pattern.' in PCRE');

            try {
                $regex->transpile($pattern, 'python');
                $this->fail('Transpiled '.$pattern.' to Python.');
            } catch (TranspileException $e) {
                $this->assertStringContainsString('cannot be carried into Python re', $e->getMessage());
            }

            $cases[] = ['pattern' => $python, 'flags' => 'a', 'whole' => false, 'subjects' => [['a', 0]]];
        }

        $patterns = array_keys($refused);
        foreach ($engine->run($cases) as $index => $outcome) {
            // re refuses the pattern.
            $this->assertNotNull($outcome['error'], $patterns[$index].' as '.$cases[$index]['pattern']);
        }
    }

    /**
     * @return iterable<string, array{target: string}>
     */
    public static function provideTargets(): iterable
    {
        yield 'javascript' => ['target' => 'javascript'];
        yield 'python' => ['target' => 'python'];
    }

    /**
     * @return list<?array{int, int}>|null
     */
    private static function spans(string $pattern, string $subject): ?array
    {
        if (1 !== preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        return array_values(array_map(static fn (array $match): ?array => null === $match[0] ? null : [$match[1], $match[1] + \strlen($match[0])], array_filter($matches, is_int(...), \ARRAY_FILTER_USE_KEY)));
    }
}
