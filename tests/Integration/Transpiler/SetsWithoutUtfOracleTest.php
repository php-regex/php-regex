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
 * What the warning on a set without u says, checked in the engines: PCRE
 * takes one byte for the set and the target one character, so preg_match()
 * and the target differ on a character outside ASCII, agree on an ASCII
 * one, and agree on both under u, where no warning is given. The same is
 * checked of "\B" and of a negative lookaround, which PCRE finds between
 * two bytes of a character.
 *
 * The engines are those of the transpiler oracle, Node 20 or later and
 * Python 3.11 or later, and the test runs with it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class SetsWithoutUtfOracleTest extends TestCase
{
    /**
     * Each set with a character outside ASCII the target takes for it,
     * which PCRE reads as two bytes without u, and an ASCII character with
     * whether the set takes it.
     */
    private const SETS = [
        '.' => ['character' => 'é', 'ascii' => 'x', 'takesAscii' => true],
        '[^a]' => ['character' => 'é', 'ascii' => 'x', 'takesAscii' => true],
        '\D' => ['character' => 'é', 'ascii' => 'x', 'takesAscii' => true],
        '\W' => ['character' => "\u{A0}", 'ascii' => '-', 'takesAscii' => true],
        '\S' => ['character' => 'é', 'ascii' => 'x', 'takesAscii' => true],
        '\h' => ['character' => "\u{A0}", 'ascii' => "\t", 'takesAscii' => true],
        '\v' => ['character' => "\u{85}", 'ascii' => "\x0B", 'takesAscii' => true],
        '[\Da]' => ['character' => 'é', 'ascii' => '1', 'takesAscii' => false],
        '[^\x00-\x7F]' => ['character' => 'é', 'ascii' => 'x', 'takesAscii' => false],
        '\p{L}' => ['character' => 'é', 'ascii' => 'x', 'takesAscii' => true],
    ];

    #[Test]
    #[DataProvider('provideTargets')]
    public function test_the_target_takes_a_character_where_pcre_takes_a_byte(string $target): void
    {
        $engine = 'python' === $target ? TargetEngine::python() : TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: TRANSPILER_ORACLE_NODE and TRANSPILER_ORACLE_PYTHON name other binaries.', $target, 'python' === $target ? 'Python 3.11 or later' : 'Node 20 or later'));

        $regex = Regex::create();
        $whole = 'html_pattern' === $target;
        $cases = [];
        $expected = [];
        foreach (self::SETS as $set => ['character' => $character, 'ascii' => $ascii, 'takesAscii' => $takesAscii]) {
            foreach (['', 'u'] as $flag) {
                $pattern = '/^'.$set.'$/'.$flag;

                try {
                    $result = $regex->transpile($pattern, $target);
                } catch (TranspileException $refusal) {
                    // Python's re has no property, and no "\w" as PCRE reads it under u.
                    $this->assertContains([$target, $set, $flag], [['python', '\p{L}', ''], ['python', '\p{L}', 'u'], ['python', '\W', 'u']], $refusal->getMessage());

                    continue;
                }

                $warned = [] !== array_filter($result->warnings, static fn (string $warning): bool => str_contains($warning, 'takes one byte in PCRE and one character in this target'));
                $this->assertSame('' === $flag, $warned, $pattern.' for '.$target);

                // Without u the character is two bytes to PCRE, and one byte is all the set takes.
                $this->assertSame('u' === $flag ? 1 : 0, preg_match($pattern, $character), $pattern.' on the character');
                $this->assertSame($takesAscii ? 1 : 0, preg_match($pattern, $ascii), $pattern.' on ASCII');

                $cases[] = ['pattern' => $result->pattern, 'flags' => $whole ? 'v' : $result->flags, 'whole' => $whole, 'subjects' => [[$character, 0], [$ascii, 0]]];
                $expected[] = [$pattern, $takesAscii];
            }
        }

        $this->assertGreaterThanOrEqual(15, \count($cases));
        foreach ($engine->run($cases) as $index => $outcome) {
            [$pattern, $takesAscii] = $expected[$index];
            $this->assertNull($outcome['error'], $pattern.' for '.$target);
            $this->assertFalse($outcome['timedOut'] ?? false, $pattern.' for '.$target);

            // The target takes the character whole, with u and without.
            $this->assertNotNull($outcome['results'][0], $pattern.' for '.$target.' on the character');
            $this->assertSame($takesAscii, null !== $outcome['results'][1], $pattern.' for '.$target.' on ASCII');
        }
    }

    /**
     * PCRE finds the empty string between the bytes of a character. The
     * target goes past "é", and finds it between the two UTF-16 units of
     * "\u{1F600}", which JavaScript reads one by one without a flag.
     */
    #[Test]
    public function test_javascript_stands_inside_a_character_past_the_basic_plane_alone(): void
    {
        $engine = TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), 'The javascript oracle needs Node 20 or later: TRANSPILER_ORACLE_NODE names another binary.');

        // What is said, and the match found from the unit after "é", where "b" stands.
        $patterns = [
            '/\B-?/' => ['said' => 'stands inside one past U+FFFF alone', 'afterE' => null],
            '/[a-z]*(?:[\x80-\xFF]+x)?/' => ['said' => 'or to the middle of one past U+FFFF', 'afterE' => [[1, 2]]],
        ];
        $cases = [];
        foreach ($patterns as $pattern => ['said' => $said]) {
            foreach (['é' => 2, "\u{1F600}" => 4] as $character => $bytes) {
                $this->assertSame(1, preg_match($pattern, $character.'b', $matches, \PREG_OFFSET_CAPTURE, 1));
                $this->assertSame(['', 1], $matches[0], $pattern.' stands after the first byte of '.$bytes.' in PCRE');
            }

            $result = Regex::create()->transpile($pattern, 'javascript');
            $this->assertStringContainsString($said, implode("\n", [...$result->warnings, ...$result->notes]), $pattern);
            $cases[] = ['pattern' => $result->pattern, 'flags' => $result->flags, 'whole' => false, 'subjects' => [['éb', 1], ["\u{1F600}b", 1]]];
        }

        foreach ($engine->run($cases) as $index => $outcome) {
            $pattern = array_keys($patterns)[$index];
            $this->assertNull($outcome['error'], $pattern);
            $this->assertSame($patterns[$pattern]['afterE'], $outcome['results'][0], $pattern.' after a character of one unit');
            $this->assertSame([[1, 1]], $outcome['results'][1], $pattern.' inside a character of two');
        }
    }

    /**
     * PCRE finds a negative lookaround between the bytes of a character,
     * and the target at the end of it, as PCRE does under u; where no
     * warning is given both find the same match.
     */
    #[Test]
    #[DataProvider('provideTargetsThatSearch')]
    public function test_the_target_finds_a_negative_lookaround_past_the_character(string $target): void
    {
        $engine = 'python' === $target ? TargetEngine::python() : TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), \sprintf('The %s oracle needs %s: TRANSPILER_ORACLE_NODE and TRANSPILER_ORACLE_PYTHON name other binaries.', $target, 'python' === $target ? 'Python 3.11 or later' : 'Node 20 or later'));

        $patterns = [
            '/(?!^)/' => ['subject' => 'é', 'warned' => true],
            '/(?!é)/' => ['subject' => 'é', 'warned' => true],
            '/(?<![a-z])(?![a-z])/' => ['subject' => 'bé', 'warned' => true],
            '/(?>é|)(?!1)/' => ['subject' => 'é1', 'warned' => true],
            '/(?!a)b?/' => ['subject' => 'aé', 'warned' => false],
            '/(?!^)(?=é)/' => ['subject' => 'éé', 'warned' => false],
            '/(?!(?!é))-?/' => ['subject' => 'aé', 'warned' => false],
            '/(?=(?!^))[a-z]+/' => ['subject' => 'éa', 'warned' => false],
            '/(?:\B-?)*/' => ['subject' => 'aé', 'warned' => false],
        ];
        $cases = [];
        $expected = [];
        foreach ($patterns as $pattern => ['subject' => $subject, 'warned' => $warned]) {
            $this->assertSame(1, preg_match($pattern, $subject, $byBytes, \PREG_OFFSET_CAPTURE), $pattern);
            $this->assertSame(1, preg_match($pattern.'u', $subject, $byCharacters, \PREG_OFFSET_CAPTURE), $pattern);
            $this->assertSame($warned, !mb_check_encoding(substr($subject, 0, $byBytes[0][1]), 'UTF-8'), $pattern.' stands inside a character');
            $this->assertSame($warned, $byBytes !== $byCharacters, $pattern);

            $result = Regex::create()->transpile($pattern, $target);
            $this->assertSame($warned, [] !== preg_grep('/also holds between two bytes of a character in PCRE/', $result->warnings), $pattern.' for '.$target);

            $cases[] = ['pattern' => $result->pattern, 'flags' => $result->flags, 'whole' => false, 'subjects' => [[$subject, 0]]];
            $at = mb_strlen(substr($subject, 0, $byCharacters[0][1]), 'UTF-8');
            $expected[] = [$at, $at + mb_strlen($byCharacters[0][0], 'UTF-8')];
        }

        $patterns = array_keys($patterns);
        foreach ($engine->run($cases) as $index => $outcome) {
            $this->assertNull($outcome['error'], $patterns[$index].' for '.$target);
            $this->assertSame($expected[$index], $outcome['results'][0][0] ?? null, $patterns[$index].' for '.$target);
        }
    }

    /**
     * The pattern attribute accepts a value or refuses it: a warning says it
     * may refuse one PCRE finds a match in between two bytes, and none is
     * given where the match past the character, or at an end of the value,
     * gives the same answer.
     */
    #[Test]
    public function test_the_pattern_attribute_answers_as_pcre_does_where_no_warning_is_given(): void
    {
        $engine = TargetEngine::node();
        $this->assertTrue($engine->isAvailable(), 'The html_pattern oracle needs Node 20 or later: TRANSPILER_ORACLE_NODE names another binary.');

        $patterns = [
            '/(?!^)(?!$)/' => 'é',
            '/(?!^)(?<!é)/' => 'é',
            '/(?<!b)(?!b)(?!^)/' => 'éb',
            '/\B/' => 'aéa',
            '/(?!^)/' => null,
            '/(?!é)/' => null,
            '/(?<!é)/' => null,
            '/(?<!a)/' => null,
            '/(?<!^)-?/' => null,
            '/a|(?!^)/' => null,
        ];
        $values = ['é', 'a', 'éb', 'aé', 'aéa', 'éé', 'béb', "\u{1F600}", "a\u{1F600}b"];
        $cases = [];
        foreach ($patterns as $pattern => $differs) {
            $result = Regex::create()->transpile($pattern, 'html_pattern');
            $this->assertSame(null !== $differs, [] !== preg_grep('/also holds between two bytes of a character in PCRE, where this target never stands, so the two may differ/', $result->warnings), $pattern);
            $cases[] = ['pattern' => $result->pattern, 'flags' => 'v', 'whole' => true, 'subjects' => array_map(static fn (string $value): array => [$value, 0], $values)];
        }

        $written = array_keys($patterns);
        foreach ($engine->run($cases) as $index => $outcome) {
            $pattern = $written[$index];
            $this->assertNull($outcome['error'], $pattern);

            $unlike = [];
            foreach ($values as $at => $value) {
                if (preg_match($pattern, $value) !== (null === $outcome['results'][$at] ? 0 : 1)) {
                    $unlike[] = $value;
                }
            }

            if (null === $patterns[$pattern]) {
                $this->assertSame([], $unlike, $pattern);
            } else {
                $this->assertContains($patterns[$pattern], $unlike, $pattern);
            }
        }
    }

    /**
     * An HTML pattern matches the whole value, and searches nothing: its
     * answers have a test of their own.
     *
     * @return iterable<string, array{target: string}>
     */
    public static function provideTargetsThatSearch(): iterable
    {
        yield 'javascript' => ['target' => 'javascript'];
        yield 'python' => ['target' => 'python'];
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
