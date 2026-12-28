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
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a character repeated before a possessive or atomic group
 * that may match nothing possessive; a repeat after every such group runs
 * as written, and the match solver reads it so.
 */
final class RepeatsMadePossessiveTest extends TestCase
{
    use InstalledLocales;

    #[Test]
    #[DataProvider('provideRepeatsAfterEverySkippableGroup')]
    public function test_a_repeat_after_every_group_the_engine_may_skip_runs_as_written(string $left, string $right): void
    {
        foreach (['', 'a', 'aa', 'aaa', 'baa', 'ba', 'bb'] as $subject) {
            $this->assertSame(preg_match($left, $subject, $leftMatch), preg_match($right, $subject, $rightMatch), 'Oracle: '.$subject);
            $this->assertSame($leftMatch, $rightMatch, 'Oracle: '.$subject);
        }
        $this->assertSame(1, preg_match($left, 'aa'), 'Oracle: the repeat gives a character back.');

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $this->assertTrue((new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->matchEquivalent($left, $right)->isEquivalent);
    }

    /**
     * @return iterable<string, array{left: string, right: string}>
     */
    public static function provideRepeatsAfterEverySkippableGroup(): iterable
    {
        yield 'after a possessive optional group' => ['left' => '/(?:b)?+a+a/', 'right' => '/(?:b)?+aa+/'];
        yield 'after a possessive optional group and a repeat before it' => ['left' => '/c*+(?:b)?+a+a/', 'right' => '/c*+(?:b)?+aa+/'];
    }

    #[Test]
    #[DataProvider('provideRepeatsRunOtherwise')]
    public function test_a_repeat_the_engine_makes_possessive_is_said_to_run_otherwise(string $pattern, string $subject): void
    {
        $asWritten = '/(*NO_AUTO_POSSESS)'.substr($pattern, 1);
        $this->assertSame([0, 1], [preg_match($pattern, $subject), preg_match($asWritten, $subject)], 'Oracle: the repeat gives nothing back.');

        $this->assertTrue(AutoPossession::runsARepeatOtherwise(self::parsed($pattern), PcreTarget::runtime()));
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideRepeatsRunOtherwise(): iterable
    {
        yield 'before a group the engine may skip' => ['pattern' => '/a+(?:b)?+a/', 'subject' => 'aa'];
        yield 'beside a character that is no space' => ['pattern' => '/^\v+\S\z/', 'subject' => "\x85\x85"];
        yield 'beside a newline sequence' => ['pattern' => '/^.*\R\z/', 'subject' => "a\r"];
    }

    #[Test]
    public function test_a_repeat_beside_the_last_byte_is_said_to_run_otherwise_where_the_tables_are_not_known(): void
    {
        $pattern = "/\xFF+\\w/";
        $matched = new \ArrayObject();

        try {
            CharacterTables::under('fr_FR.ISO8859-1', static function () use ($pattern, $matched): void {
                $matched[] = preg_match($pattern, "\xFF\xFF");
                $matched[] = preg_match("/(?:\xFF)+\\w/", "\xFF\xFF");
            });
            $this->assertSame([0, 1], $matched->getArrayCopy(), 'Oracle: the repeat gives nothing back, and "\w" takes the byte.');
        } catch (InvalidRegexOptionException) {
            // The machine has no such locale: the test ends as skipped, once
            // the library has answered.
        }

        $this->assertTrue(AutoPossession::runsARepeatOtherwise(self::parsed($pattern), new PcreTarget(80400, '10.49')));

        $this->requiresLocale('fr_FR.ISO8859-1', '/\xFF+\w/');
    }

    #[Test]
    public function test_a_repeat_the_engine_runs_as_written_is_not_said_to_run_otherwise(): void
    {
        foreach (['/a+b?+a/' => 'aab', '/^\d+\S\z/' => '12', '/^[^\n]*\R\z/' => "a\r"] as $pattern => $subject) {
            $this->assertSame(preg_match('/(*NO_AUTO_POSSESS)'.substr($pattern, 1), $subject), preg_match($pattern, $subject), 'Oracle: '.$pattern);

            $this->assertFalse(AutoPossession::runsARepeatOtherwise(self::parsed($pattern), PcreTarget::runtime()), $pattern);
        }
    }

    private static function parsed(string $pattern): RegexNode
    {
        return RegexParser::create(['cache' => null])->parse($pattern);
    }
}
