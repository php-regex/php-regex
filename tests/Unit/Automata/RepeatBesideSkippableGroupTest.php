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

use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A repeat PCRE2 makes possessive before a group it may skip is named where
 * it may have to give back: what follows it may start with a character it
 * takes, or is not read. What follows the group where it stands is not all
 * the repeat may give back to: a call runs the part that holds it before
 * what follows the call, and the end of a conditional is not read.
 */
final class RepeatBesideSkippableGroupTest extends TestCase
{
    /**
     * @param list<string>         $subjects  the subjects the oracle reads
     * @param bool                 $toldApart whether the engine finds another match in one of them as written
     * @param array{int, int}|null $named     where the repeat and the group named start
     */
    #[Test]
    #[DataProvider('provideRepeats')]
    public function test_a_repeat_that_may_give_back_is_named(string $pattern, array $subjects, bool $toldApart, ?array $named): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49: with and without
        // "(*NO_AUTO_POSSESS)", with and without the JIT.
        $asWritten = $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        $differ = [];
        foreach ($subjects as $subject) {
            preg_match($pattern, $subject, $made, \PREG_OFFSET_CAPTURE);
            preg_match($asWritten, $subject, $written, \PREG_OFFSET_CAPTURE);
            preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted, \PREG_OFFSET_CAPTURE);
            preg_match(PcreInterpreter::pattern($asWritten), $subject, $interpretedAsWritten, \PREG_OFFSET_CAPTURE);
            $this->assertSame([$made, $written], [$interpreted, $interpretedAsWritten], 'Oracle, interpreter: '.$subject);
            $differ[] = $made !== $written;
        }
        $this->assertSame($toldApart, \in_array(true, $differ, true));

        $read = AutoPossession::repeatBesideSkippableGroup(RegexParser::create(['cache' => null])->parse($pattern), [QuantifierType::Greedy]);

        $this->assertSame($named, null === $read ? null : [$read[0]->getStartPosition(), $read[1]->getStartPosition()]);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>, toldApart: bool, named: array{int, int}|null}>
     */
    public static function provideRepeats(): iterable
    {
        yield 'a group a call runs, before the letter' => ['pattern' => '/(a+(?:b)?+)c(?1)a/', 'subjects' => ['acaa'], 'toldApart' => true, 'named' => [1, 3]];
        yield 'the pattern a call runs whole, before the letter' => ['pattern' => '/xa+(?:b)?+|y(?R)a/', 'subjects' => ['yxaa'], 'toldApart' => true, 'named' => [1, 3]];
        yield 'the same group run where it stands alone' => ['pattern' => '/(a+(?:b)?+)c/', 'subjects' => ['', 'a', 'aa', 'aaa', 'ac', 'aac', 'aaac', 'abc', 'aabc', 'abac', 'acaa'], 'toldApart' => false, 'named' => null];
        yield 'the next round of a counted group that starts with a lookahead, which is not read' => ['pattern' => '/(?:(?!x)a+(?:b)?+){2}c/', 'subjects' => ['ac', 'aac', 'aaac', 'abac'], 'toldApart' => true, 'named' => [8, 10]];
        yield 'a branch of a conditional, which is not read past its end' => ['pattern' => '/(?(?=x)xa+|y)(?:b)?+a/', 'subjects' => ['xaa'], 'toldApart' => true, 'named' => [8, 13]];
    }
}
