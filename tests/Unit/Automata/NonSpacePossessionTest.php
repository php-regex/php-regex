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
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a repeat of "\h" or "\v" possessive before "\S", and a repeat
 * of "\S" possessive before "\h", "\v" or "\R", lazy ones too, as if they
 * shared no character. Where "\s" reads the character tables, without UCP
 * or under an ASCII option, "\S" takes each byte they leave out of "\s":
 * C's leave out 0x85, which "\v" and "\R" take, and 0xA0, which "\h"
 * takes, and under UTF "\S" takes the characters of "\h" and "\v" past
 * 0xFF. "/^\v+\S\z/" finds nothing in "\x85\x85" and "/^\S+\h\z/" nothing
 * in "a\xA0", where "/^(?:\v)+\S\z/", "/^[\S]+\h\z/" and
 * "(*NO_AUTO_POSSESS)" find them. "\R" repeated before "\S", a class, a
 * repeat written as a group, and "u" or "(*UCP)", under which "\s" reads
 * the Unicode properties and takes both, are read as written.
 *
 * Checked on PHP 8.4.28 with PCRE2 10.49, and in the php:8.1-cli to
 * php:8.4-cli images with PCRE2 10.39, 10.40, 10.42 and 10.44, the JIT on
 * and off, under C; on macOS under fr_FR.ISO8859-1, whose tables leave
 * both bytes out of "\s", and fr_FR.UTF-8, whose tables hold 0xA0 in it.
 */
final class NonSpacePossessionTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    private const FLAGS = \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL;

    private const NON_SPACE = 'as if they shared no character, yet "\S" takes 0x85 and 0xA0';

    /**
     * C's tables but for "\s", which takes 0xA0, as the tables of macOS
     * give it under a UTF-8 locale, under a name no machine sets.
     */
    private const GIVEN_NBSP = 'xx_XX.NBSPSPACE';

    /**
     * C's tables but for "\s", which takes 0x85, under a name no machine
     * sets.
     */
    private const GIVEN_NEL = 'xx_XX.NELSPACE';

    /**
     * C's tables but for "\s", which takes 0x85 and 0xA0, under a name no
     * machine sets.
     */
    private const GIVEN_BOTH = 'xx_XX.BOTHSPACES';

    /**
     * What each name given held before the test gave it its tables, null
     * where it held none: tearDown() puts it back.
     *
     * @var array<string, CharacterTables|null>
     */
    private array $tablesBefore = [];

    /**
     * The tables given are set back through the property that keeps them:
     * StaticCaches::clear() reaches it only once a real read has registered
     * it, and would drop the tables read for real as well.
     */
    protected function tearDown(): void
    {
        if ([] === $this->tablesBefore) {
            return;
        }

        $read = self::tablesRead();
        foreach ($this->tablesBefore as $locale => $tables) {
            unset($read[$locale]);
            if (null !== $tables) {
                $read[$locale] = $tables;
            }
        }

        (new \ReflectionClass(CharacterTables::class))->setStaticPropertyValue('read', $read);
    }

    /**
     * The engine tells each pair apart on the witness, with the JIT and
     * without, and reads the left one as the right once it makes no repeat
     * possessive: a target that names no locale but C refuses the left
     * pattern in both solvers, and the pair never reads alike.
     */
    #[Test]
    #[DataProvider('provideRepeatsMadePossessive')]
    public function test_a_repeat_made_possessive_beside_a_non_space_is_refused(string $left, string $right, string $witness): void
    {
        $this->requiresCompile($left);

        $read = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($left, $right, $witness, $read): void {
            $read[] = self::matchesOf($left, $witness) !== self::matchesOf($right, $witness);
            $read[] = self::matchesOf(PcreInterpreter::pattern($left), $witness) !== self::matchesOf(PcreInterpreter::pattern($right), $witness);
            $read[] = self::matchesOf(self::unpossessed($left), $witness) === self::matchesOf($right, $witness);
        });
        $this->assertSame([true, true, true], $read->getArrayCopy(), \sprintf('%s and %s write the same matches on %s.', $left, $right, json_encode(bin2hex($witness))));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertNotSame(JitInAFreshProcess::matched($left, $witness), JitInAFreshProcess::matched($right, $witness));
        }

        foreach ([[], ['locale' => CharacterTables::BUILT_IN]] as $target) {
            $solver = new LanguageSolver(RegexParser::create(['cache' => null] + $target));
            $this->assertRefused($solver, $left, $right);

            foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
                $this->assertFalse($solver->readAlike($one, $other), \sprintf('%s and %s read alike.', $one, $other));
                $this->assertNotSame([], $solver->runsOfEveryCall($one, $other), \sprintf('%s and %s need no run.', $one, $other));
                $this->assertFalse($solver->rewritesAlikeInPlace($one, $other), \sprintf('%s and %s were proven alike in place.', $one, $other));
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($left);
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string}>
     */
    public static function provideRepeatsMadePossessive(): iterable
    {
        yield '"\v" repeated before "\S"' => ['left' => '/^\v+\S\z/', 'right' => '/^(?:\v)+\S\z/', 'witness' => "\x85\x85"];
        yield '"\h" repeated before "\S"' => ['left' => '/^\h+\S\z/', 'right' => '/^(?:\h)+\S\z/', 'witness' => "\xA0\xA0"];
        yield '"\S" repeated before "\h"' => ['left' => '/^\S+\h\z/', 'right' => '/^[\S]+\h\z/', 'witness' => "a\xA0"];
        yield '"\S" repeated before "\v"' => ['left' => '/^\S+\v\z/', 'right' => '/^(?:\S)+\v\z/', 'witness' => "a\x85"];
        yield '"\S" repeated before "\R"' => ['left' => '/^\S+\R\z/', 'right' => '/^(?:\S)+\R\z/', 'witness' => "a\x85"];
        yield 'a lazy repeat' => ['left' => '/^\v+?\S\z/', 'right' => '/^(?:\v)+?\S\z/', 'witness' => "\x85\x85"];
        yield 'an optional one' => ['left' => '/^\h?\S\z/', 'right' => '/^(?:\h)?\S\z/', 'witness' => "\xA0"];
        yield 'as few as may be' => ['left' => '/^\S*?\R\z/', 'right' => '/^(?:\S)*?\R\z/', 'witness' => "\x85"];
        yield 'a count between two bounds' => ['left' => '/^\S{1,3}\h\z/', 'right' => '/^(?:\S){1,3}\h\z/', 'witness' => "a\xA0"];
        yield 'a count from two' => ['left' => '/^\v{2,}\S\z/', 'right' => '/^(?:\v){2,}\S\z/', 'witness' => "\x85\x85\x85"];
        yield 'the repeat at the end of a capture' => ['left' => '/^(\S+)\h\z/', 'right' => '/^((?:\S)+)\h\z/', 'witness' => "a\xA0"];
        yield 'the other one in a branch' => ['left' => '/^\S+(?:\h|\n)\z/', 'right' => '/^(?:\S)+(?:\h|\n)\z/', 'witness' => "a\xA0"];
        yield 'a letter that may be skipped between' => ['left' => '/^\h+x?\S\z/', 'right' => '/^(?:\h)+x?\S\z/', 'witness' => "\xA0\xA0"];
        // A group counted twice is written twice: the repeat that ends the
        // first copy stands before the "\S" that opens the second.
        yield 'the next round of a group counted twice' => ['left' => '/^(?:\S\v+){2}\z/', 'right' => '/^(?:\S(?:\v)+){2}\z/', 'witness' => "a\x85\x85\x85"];
        yield 'inside a lookahead' => ['left' => '/^(?=\S+\h)/', 'right' => '/^(?=(?:\S)+\h)/', 'witness' => "a\xA0"];
        yield 'caseless' => ['left' => '/^\v+\S\z/i', 'right' => '/^(?:\v)+\S\z/i', 'witness' => "\x85\x85"];
        yield 'ungreedy' => ['left' => '/^\h+\S\z/U', 'right' => '/^(?:\h)+\S\z/U', 'witness' => "\xA0\xA0"];
        // Under UTF without UCP, "\S" takes every character past 0xFF.
        yield 'U+00A0 under (*UTF)' => ['left' => '/(*UTF)^\h+\S\z/', 'right' => '/(*UTF)^(?:\h)+\S\z/', 'witness' => "\u{A0}\u{A0}"];
        yield 'U+1680 under (*UTF)' => ['left' => '/(*UTF)^\S+\h\z/', 'right' => '/(*UTF)^[\S]+\h\z/', 'witness' => "a\u{1680}"];
        yield 'U+2028 under (*UTF)' => ['left' => '/(*UTF)^\S+\R\z/', 'right' => '/(*UTF)^(?:\S)+\R\z/', 'witness' => "a\u{2028}"];
        yield 'U+2028 repeated under (*UTF)' => ['left' => '/(*UTF)^\v+\S\z/', 'right' => '/(*UTF)^(?:\v)+\S\z/', 'witness' => "\u{2028}\u{2028}"];
        // An ASCII option makes "\s" read the tables under UCP, from PCRE2
        // 10.43.
        yield 'U+00A0 under u and (?aS)' => ['left' => '/(?aS)^\S+\h\z/u', 'right' => '/(?aS)^[\S]+\h\z/u', 'witness' => "a\u{A0}"];
        yield 'U+0085 under u and (?a)' => ['left' => '/(?a)^\v+\S\z/u', 'right' => '/(?a)^(?:\v)+\S\z/u', 'witness' => "\u{85}\u{85}"];
        yield '0xA0 under (*UCP) and (?aS)' => ['left' => '/(*UCP)(?aS)^\h+\S\z/', 'right' => '/(*UCP)(?aS)^(?:\h)+\S\z/', 'witness' => "\xA0\xA0"];
    }

    /**
     * Where the engine reads the repeat as written, the pair writes the
     * same matches on every subject over its letters, with the JIT and
     * without, and the questions a rewrite is checked through prove it.
     */
    #[Test]
    #[DataProvider('provideRepeatsReadAsWritten')]
    public function test_a_repeat_the_engine_reads_as_written_is_proven(string $left, string $right, string $letters): void
    {
        // The ASCII options compile from PCRE2 10.43.
        $this->requiresCompile($left);
        $alike = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($left, $right, $letters, $alike): void {
            foreach (self::subjects($letters, 4) as $subject) {
                $alike[] = self::matchesOf($left, $subject) === self::matchesOf($right, $subject);
                $alike[] = self::matchesOf(PcreInterpreter::pattern($left), $subject) === self::matchesOf(PcreInterpreter::pattern($right), $subject);
            }
        });
        $this->assertNotContains(false, $alike->getArrayCopy(), \sprintf('%s and %s write other matches.', $left, $right));

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $this->assertNotRefusedForANonSpace($solver, $left);
        $this->assertTrue($solver->rewritesAlikeInPlace($left, $right), \sprintf('%s and %s were not proven alike in place.', $left, $right));
        $this->assertSame([], $solver->runsOfEveryCall($left, $right), \sprintf('%s and %s need a run.', $left, $right));
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string}>
     */
    public static function provideRepeatsReadAsWritten(): iterable
    {
        yield '"\S" repeated before "\h" under u' => ['left' => '/^\S+\h\z/u', 'right' => '/^(?:\S)+\h\z/u', 'letters' => "a\u{A0} "];
        yield '"\v" repeated before "\S" under u' => ['left' => '/^\v+\S\z/u', 'right' => '/^(?:\v)+\S\z/u', 'letters' => "\u{85}a\n"];
        yield '"\h" repeated before "\S" under (*UCP)' => ['left' => '/(*UCP)^\h+\S\z/', 'right' => '/(*UCP)^(?:\h)+\S\z/', 'letters' => "\xA0a "];
        yield '"\S" repeated before "\R" under (*UTF) and (*UCP)' => ['left' => '/(*UTF)(*UCP)^\S+\R\z/', 'right' => '/(*UTF)(*UCP)^(?:\S)+\R\z/', 'letters' => "a\u{85}\u{2028}"];
        yield 'an option that names no ASCII under u' => ['left' => '/(?i)^\S+\h\z/u', 'right' => '/(?i)^(?:\S)+\h\z/u', 'letters' => "a\u{A0} "];
        yield 'an option that unsets ASCII under u' => ['left' => '/(?i-a)^\S+\h\z/u', 'right' => '/(?i-a)^(?:\S)+\h\z/u', 'letters' => "a\u{A0} "];
        yield 'an option that names ASCII words under u' => ['left' => '/(?aW)^\h+\S\z/u', 'right' => '/(?aW)^(?:\h)+\S\z/u', 'letters' => "\u{A0}a "];
        yield '"\R" repeated before "\S"' => ['left' => '/^\R+\S\z/', 'right' => '/^(?:\R)+\S\z/', 'letters' => "\x85\na"];
        yield 'a class of no space repeated before "\h"' => ['left' => '/^[\S]+\h\z/', 'right' => '/^(?:[\S])+\h\z/', 'letters' => "a\xA0 "];
        yield '"\h" repeated before a class of no space' => ['left' => '/^\h+[\S]\z/', 'right' => '/^(?:\h)+[\S]\z/', 'letters' => "\xA0 a"];
        yield '"\S" counted twice before "\h"' => ['left' => '/^\S{2}\h\z/', 'right' => '/^(?:\S){2}\h\z/', 'letters' => "a\xA0 "];
        yield 'a letter between' => ['left' => '/^\S+x\h\z/', 'right' => '/^(?:\S)+x\h\z/', 'letters' => "ax\xA0"];
        yield '"\h" before "\S" repeated' => ['left' => '/^\h\S+\z/', 'right' => '/^\h(?:\S)+\z/', 'letters' => "\xA0a "];
        yield '"\S" repeated before "\s"' => ['left' => '/^\S+\s\z/', 'right' => '/^(?:\S)+\s\z/', 'letters' => "a\xA0 "];
        yield '"\S" repeated before "\S"' => ['left' => '/^\S+\S\z/', 'right' => '/^(?:\S)+\S\z/', 'letters' => "a\xA0 "];
        yield '"\h" repeated before "\v"' => ['left' => '/^\h+\v\z/', 'right' => '/^(?:\h)+\v\z/', 'letters' => "\xA0\x85 \n"];
        yield '"\h" repeated before "\h"' => ['left' => '/^\h+\h\z/', 'right' => '/^(?:\h)+\h\z/', 'letters' => "\xA0 a"];
        yield '"\S" repeated before the byte 0x85' => ['left' => '/^\S+\x85\z/', 'right' => '/^(?:\S)+\x85\z/', 'letters' => "a\x85\n"];
        yield 'the byte 0xA0 repeated before "\S"' => ['left' => '/^\xA0+\S\z/', 'right' => '/^(?:\xA0)+\S\z/', 'letters' => "\xA0a "];
    }

    /**
     * Under a locale a target names, the engine reads each pair by the
     * tables of that locale: it tells them apart where the tables leave the
     * byte the pair shares out of "\s", and reads them alike where they
     * hold it, as macOS's fr_FR.UTF-8 holds 0xA0 and leaves out 0x85. The
     * solvers follow the tables: they refuse the pair in the first case and
     * prove it in the second.
     */
    #[Test]
    #[DataProvider('provideRepeatsUnderALocale')]
    public function test_a_repeat_beside_a_non_space_follows_the_tables_of_the_locale_a_target_names(string $left, string $right, string $witness, int $byte, string $locale): void
    {
        $held = CharSet::fromRanges($this->requiresLocale($locale, $left)->bytesOf('s'))->contains($byte);

        $apart = new \ArrayObject();
        CharacterTables::under($locale, static function () use ($left, $right, $witness, $apart): void {
            $apart[] = self::matchesOf($left, $witness) !== self::matchesOf($right, $witness);
            $apart[] = self::matchesOf(PcreInterpreter::pattern($left), $witness) !== self::matchesOf(PcreInterpreter::pattern($right), $witness);
        });
        $this->assertSame([!$held, !$held], $apart->getArrayCopy(), \sprintf('%s and %s on %s under %s.', $left, $right, json_encode(bin2hex($witness)), $locale));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame($held, JitInAFreshProcess::matched($left, $witness, 0, $locale) === JitInAFreshProcess::matched($right, $witness, 0, $locale));
        }

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'locale' => $locale]));
        if ($held) {
            $this->assertTrue($solver->equivalent($left, $right)->isEquivalent, 'The strings.');
            $this->assertTrue($solver->matchEquivalent($left, $right)->isEquivalent, 'The matches.');
            $this->assertTrue($solver->rewritesAlikeInPlace($left, $right), 'In place.');
            $this->assertSame([], $solver->runsOfEveryCall($left, $right), 'The runs.');
        } else {
            $this->assertRefused($solver, $left, $right);
            $this->assertFalse($solver->rewritesAlikeInPlace($left, $right), 'In place.');
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($left);
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string, byte: int, locale: string}>
     */
    public static function provideRepeatsUnderALocale(): iterable
    {
        $pairs = [
            '"\h" repeated before "\S"' => ['left' => '/^\h+\S\z/', 'right' => '/^(?:\h)+\S\z/', 'witness' => "\xA0\xA0", 'byte' => 0xA0],
            '"\S" repeated before "\h"' => ['left' => '/^\S+\h\z/', 'right' => '/^[\S]+\h\z/', 'witness' => "a\xA0", 'byte' => 0xA0],
            '"\v" repeated before "\S"' => ['left' => '/^\v+\S\z/', 'right' => '/^(?:\v)+\S\z/', 'witness' => "\x85\x85", 'byte' => 0x85],
            '"\S" repeated before "\R"' => ['left' => '/^\S+\R\z/', 'right' => '/^(?:\S)+\R\z/', 'witness' => "a\x85", 'byte' => 0x85],
        ];
        foreach (['fr_FR.ISO8859-1', 'fr_FR.UTF-8'] as $locale) {
            foreach ($pairs as $name => $pair) {
                yield $name.' under '.$locale => $pair + ['locale' => $locale];
            }
        }
    }

    /**
     * The repeat PCRE2 may make possessive is found where "\S" may take a
     * character of the other one: under C's tables, or tables that leave
     * the byte the pair shares out of "\s", and under UTF whatever the
     * tables; none is found under "u" or "(*UCP)" but for an option that
     * names "a". The pattern written as a group holds none.
     *
     * @param list<string> $foundUnder the tables the repeat is found under
     */
    #[Test]
    #[DataProvider('provideRepeatsFoundUnderTables')]
    public function test_the_repeat_made_possessive_is_found_where_the_tables_may_leave_its_byte_out_of_a_space(string $pattern, array $foundUnder): void
    {
        $this->requiresCompile($pattern);
        $this->giveTables();
        $parser = RegexParser::create(['cache' => null]);
        $grouped = preg_replace('/\\\\([hvS])([+?*])/', '(?:\\\\$1)$2', $pattern);
        $this->assertIsString($grouped);
        foreach ([CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH] as $locale) {
            $target = new PcreTarget(\PHP_VERSION_ID, \PCRE_VERSION, $locale);
            $found = AutoPossession::repeatMadePossessiveBesideNonSpace($parser->parse($pattern), $target);
            if (\in_array($locale, $foundUnder, true)) {
                $this->assertInstanceOf(QuantifierNode::class, $found, $pattern.' under '.$locale);
            } else {
                $this->assertNull($found, $pattern.' under '.$locale);
            }

            $this->assertNull(AutoPossession::repeatMadePossessiveBesideNonSpace($parser->parse($grouped), $target), $grouped.' under '.$locale);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, foundUnder: list<string>}>
     */
    public static function provideRepeatsFoundUnderTables(): iterable
    {
        yield '"\h" repeated before "\S"' => ['pattern' => '/\h+\S/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NEL]];
        yield '"\S" repeated before "\h"' => ['pattern' => '/\S+\h/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NEL]];
        yield '"\v" repeated before "\S"' => ['pattern' => '/\v+\S/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP]];
        yield '"\S" repeated before "\v"' => ['pattern' => '/\S+\v/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP]];
        yield '"\S" repeated before "\R"' => ['pattern' => '/\S*\R/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP]];
        yield '"\h" repeated before "\S" under (*UTF)' => ['pattern' => '/(*UTF)\h?\S/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
        yield '"\S" repeated before "\v" under (*UTF)' => ['pattern' => '/(*UTF)\S+\v/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
        yield '"\S" repeated before "\R" under (*UTF)' => ['pattern' => '/(*UTF)\S+\R/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
        yield '"\S" repeated before "\h" under u and (?aS)' => ['pattern' => '/(?aS)\S+\h/u', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
        yield '"\h" repeated before "\S" under (*UCP) and (?a)' => ['pattern' => '/(*UCP)(?a)\h+\S/', 'foundUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NEL]];
        yield '"\S" repeated before "\h" under u' => ['pattern' => '/\S+\h/u', 'foundUnder' => []];
        yield '"\v" repeated before "\S" under (*UCP)' => ['pattern' => '/(*UCP)\v+\S/', 'foundUnder' => []];
        yield '"\S" repeated before "\h" under u and (?i)' => ['pattern' => '/(?i)\S+\h/u', 'foundUnder' => []];
    }

    /**
     * Read alone, each pair runs alike, but spliced into a larger pattern,
     * as a router splices each requirement into a group of its own, PCRE2
     * reads "\S", "\h" or "\v" against what stands around it as if they
     * shared no character: C's tables tell the two splices apart, the JIT
     * on and off, and the pair reads apart, whichever side is read first.
     * Under "u", whose "\s" takes both bytes, the splices write the same
     * matches and the pair reads alike.
     */
    #[Test]
    #[DataProvider('provideSplicedParts')]
    public function test_a_part_beside_a_non_space_reads_apart_where_it_is_spliced(string $left, string $right, string $splice, string $witness): void
    {
        [$leftSpliced, $rightSpliced] = [\sprintf($splice, self::body($left)), \sprintf($splice, self::body($right))];
        $unicodeWitness = mb_convert_encoding($witness, 'UTF-8', 'ISO-8859-1');
        $read = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($leftSpliced, $rightSpliced, $witness, $unicodeWitness, $read): void {
            $read[] = self::matchesOf($leftSpliced, $witness) !== self::matchesOf($rightSpliced, $witness);
            $read[] = self::matchesOf(PcreInterpreter::pattern($leftSpliced), $witness) !== self::matchesOf(PcreInterpreter::pattern($rightSpliced), $witness);
            $read[] = self::matchesOf($leftSpliced.'u', $unicodeWitness) === self::matchesOf($rightSpliced.'u', $unicodeWitness);
            $read[] = self::matchesOf(PcreInterpreter::pattern($leftSpliced).'u', $unicodeWitness) === self::matchesOf(PcreInterpreter::pattern($rightSpliced).'u', $unicodeWitness);
        });
        $this->assertSame([true, true, true, true], $read->getArrayCopy(), \sprintf('%s and %s on %s.', $leftSpliced, $rightSpliced, json_encode(bin2hex($witness))));

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $this->assertFalse($solver->readAlike($left, $right), \sprintf('%s and %s read alike.', $left, $right));
        $this->assertFalse($solver->readAlike($right, $left), \sprintf('%s and %s read alike.', $right, $left));
        $this->assertTrue($solver->readAlike($left.'u', $right.'u'), \sprintf('%s and %s read apart under u.', $left, $right));
    }

    /**
     * @return iterable<string, array{left: string, right: string, splice: string, witness: string}>
     */
    public static function provideSplicedParts(): iterable
    {
        yield '"\S" repeated, before "\h"' => ['left' => '/\S+/', 'right' => '/[\S]+/', 'splice' => '/(?P<a>%s)(?P<b>\h)/', 'witness' => "a\xA0"];
        yield '"\h", after "\S" repeated' => ['left' => '/\h/', 'right' => '/[\h]/', 'splice' => '/(?P<b>\S+)(?P<a>%s)/', 'witness' => "a\xA0"];
        yield '"\S", after "\v" repeated' => ['left' => '/\S/', 'right' => '/[\S]/', 'splice' => '/(?P<b>\v+)(?P<a>%s)/', 'witness' => "\x85\x85"];
        // PCRE2 reads "\h" past "\w?" and stops at a class.
        yield '"\S" after an optional word character, after "\h" repeated' => ['left' => '/\w?\S/', 'right' => '/[\w]?\S/', 'splice' => '/(?P<b>\h+)(?P<a>%s)/', 'witness' => "\xA0\xA0"];
    }

    /**
     * A part that holds neither "\S" nor "\h", "\v" or "\R" outside a
     * class meets nothing where it is spliced: the splices write the same
     * matches on every subject over their letters, the JIT on and off, and
     * the pair reads alike. So does a pair that holds one where no table
     * makes "\S" share a character with the others, under "u".
     */
    #[Test]
    #[DataProvider('providePartsThatMeetNoNonSpace')]
    public function test_a_part_that_meets_no_non_space_where_spliced_still_reads_alike(string $left, string $right, string $splice, string $letters): void
    {
        [$leftSpliced, $rightSpliced] = [\sprintf($splice, self::body($left)), \sprintf($splice, self::body($right))];
        $alike = new \ArrayObject();
        CharacterTables::under(CharacterTables::BUILT_IN, static function () use ($leftSpliced, $rightSpliced, $letters, $alike): void {
            foreach (self::subjects($letters, 4) as $subject) {
                $alike[] = self::matchesOf($leftSpliced, $subject) === self::matchesOf($rightSpliced, $subject);
                $alike[] = self::matchesOf(PcreInterpreter::pattern($leftSpliced), $subject) === self::matchesOf(PcreInterpreter::pattern($rightSpliced), $subject);
            }
        });
        $this->assertNotContains(false, $alike->getArrayCopy(), \sprintf('%s and %s write other matches.', $leftSpliced, $rightSpliced));

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $this->assertTrue($solver->readAlike($left, $right), \sprintf('%s and %s read apart.', $left, $right));
        $this->assertTrue($solver->readAlike($right, $left), \sprintf('%s and %s read apart.', $right, $left));
    }

    /**
     * @return iterable<string, array{left: string, right: string, splice: string, letters: string}>
     */
    public static function providePartsThatMeetNoNonSpace(): iterable
    {
        yield 'two classes of no space, before "\h"' => ['left' => '/[^\s]+/', 'right' => '/[\S]+/', 'splice' => '/(?P<a>%s)(?P<b>\h)/', 'letters' => "a\xA0 "];
        yield 'digits, between "\S" repeated and "\h"' => ['left' => '/[0-9]+/', 'right' => '/\d+/', 'splice' => '/(?P<b>\S+)(?P<a>%s)(?P<c>\h)/', 'letters' => "a1\xA0"];
        yield '"\S" repeated under u, before "\h"' => ['left' => '/\S+/u', 'right' => '/[\S]+/u', 'splice' => '/(?P<a>%s)(?P<b>\h)/u', 'letters' => "a\u{A0} "];
        // PCRE2 reads "\S" no further than a digit or a letter.
        yield '"\v" after an optional digit, after "\S" repeated' => ['left' => '/[0-9]?\v/', 'right' => '/\d?\v/', 'splice' => '/(?P<b>\S+)(?P<a>%s)/', 'letters' => "a1\x85"];
        yield '"\v" after a letter, after "\S" repeated' => ['left' => '/x\v/', 'right' => '/x[\v]/', 'splice' => '/(?P<b>\S+)(?P<a>%s)/', 'letters' => "ax\x85"];
        yield '"\S" repeated before a letter, before "\h"' => ['left' => '/x\S+y/', 'right' => '/x[\S]+y/', 'splice' => '/(?P<a>%s)(?P<b>\h)/', 'letters' => "xy\xA0"];
    }

    /**
     * Where the part is spliced, "\S" outside a class meets the text around
     * it where the tables leave either byte out of "\s", and "\h", "\v" or
     * "\R" where they leave out the byte each shares with "\S": 0xA0 for
     * "\h", 0x85 for the others. Under UTF without UCP each meets it
     * whatever the tables; under "u" or "(*UCP)", and in a class, none does.
     * Each meets it where it may start the part, nothing before it taking a
     * character, nor, before "\h", "\v" or "\R", one "\S" takes whatever
     * the tables; and a repeat of "\S", "\h" or "\v" where it may end it.
     *
     * @param list<string> $meetsUnder the tables the part meets "\S" or its partner under
     */
    #[Test]
    #[DataProvider('providePartsSpliced')]
    public function test_a_part_meets_a_non_space_where_the_tables_leave_its_byte_out_of_a_space(string $pattern, array $meetsUnder): void
    {
        $this->requiresCompile($pattern);
        $this->giveTables();
        $parser = RegexParser::create(['cache' => null]);
        foreach ([CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH] as $locale) {
            $target = new PcreTarget(\PHP_VERSION_ID, \PCRE_VERSION, $locale);
            $this->assertSame(\in_array($locale, $meetsUnder, true), AutoPossession::meetsNonSpaceWhereSpliced($parser->parse($pattern), $target), $pattern.' under '.$locale);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, meetsUnder: list<string>}>
     */
    public static function providePartsSpliced(): iterable
    {
        yield '"\S" repeated' => ['pattern' => '/\S+/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL]];
        yield '"\h"' => ['pattern' => '/\h/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NEL]];
        yield '"\v" after an optional space' => ['pattern' => '/\s?\v/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP]];
        yield '"\R" in a branch' => ['pattern' => '/(?:a|\R)/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP]];
        yield '"\S" after an optional digit' => ['pattern' => '/\d?\S/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL]];
        yield '"\S" repeated at the end' => ['pattern' => '/x\S+/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL]];
        yield '"\S" repeated before an optional letter' => ['pattern' => '/x\S*y?/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL]];
        yield '"\h" repeated lazily at the end' => ['pattern' => '/x\h+?/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NEL]];
        yield '"\v" repeated in the last round' => ['pattern' => '/(?:x\v+){2}/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP]];
        yield '"\v" after a letter' => ['pattern' => '/x\v/', 'meetsUnder' => []];
        yield '"\v" after an optional class of digits' => ['pattern' => '/[0-9]?\v/', 'meetsUnder' => []];
        yield '"\h" after an optional digit' => ['pattern' => '/\d?\h/', 'meetsUnder' => []];
        yield '"\h" after an optional space' => ['pattern' => '/ ?\h/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NEL]];
        yield '"\h" after the first punctuation, optional' => ['pattern' => '/!?\h/', 'meetsUnder' => []];
        yield '"\h" after the last punctuation, optional' => ['pattern' => '/~?\h/', 'meetsUnder' => []];
        yield '"\R" after an optional letter' => ['pattern' => '/(?:a)?\R/', 'meetsUnder' => []];
        yield '"\S" repeated before a letter' => ['pattern' => '/x\S+y/', 'meetsUnder' => []];
        yield '"\S" repeated possessively at the end' => ['pattern' => '/x\S++/', 'meetsUnder' => []];
        yield '"\S" counted twice at the end' => ['pattern' => '/x\S{2}/', 'meetsUnder' => []];
        yield '"\R" repeated at the end' => ['pattern' => '/x\R+/', 'meetsUnder' => []];
        yield '"\h" under (*UTF)' => ['pattern' => '/(*UTF)\h/', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
        yield '"\S" under u and (?aS)' => ['pattern' => '/(?aS)\S/u', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
        yield 'a class of no space' => ['pattern' => '/[\S]+/', 'meetsUnder' => []];
        yield 'a class of both' => ['pattern' => '/[\h\v]/', 'meetsUnder' => []];
        yield 'a letter' => ['pattern' => '/x/', 'meetsUnder' => []];
        yield '"\s"' => ['pattern' => '/\s+/', 'meetsUnder' => []];
        yield '"\S" repeated under u' => ['pattern' => '/\S+/u', 'meetsUnder' => []];
        yield '"\h" under (*UCP)' => ['pattern' => '/(*UCP)\h/', 'meetsUnder' => []];
        yield '"\h" under u and (?aD)' => ['pattern' => '/(?aD)\h/u', 'meetsUnder' => []];
        yield '"\h" under u and (?aW)' => ['pattern' => '/(?aW)\h/u', 'meetsUnder' => []];
        yield '"\h" under u and (?i-a)' => ['pattern' => '/(?i-a)\h/u', 'meetsUnder' => []];
        yield '"\h" under u and (?a-i)' => ['pattern' => '/(?a-i)\h/u', 'meetsUnder' => [CharacterTables::BUILT_IN, self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH]];
    }

    /**
     * The refusal names the repeat PCRE2 reads against the other one: the
     * second of two repeats of "\S", which the first stands before, and the
     * first where it stands before a repeat of "\h" that "\S" follows.
     */
    #[Test]
    #[DataProvider('provideRefusalPositions')]
    public function test_the_refusal_names_the_repeat_made_possessive(string $pattern, int $position, string $witness): void
    {
        $this->assertNotSame(self::matchesOf($pattern, $witness), self::matchesOf(self::unpossessed($pattern), $witness));

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $proofs = [
            'matches' => static fn (): bool => $solver->matchEquivalent($pattern, '/x/')->isEquivalent,
            'strings' => static fn (): bool => $solver->equivalent($pattern, '/x/')->isEquivalent,
        ];
        foreach ($proofs as $read => $proof) {
            try {
                $proof();
                $this->fail(\sprintf('The %s of %s were read.', $read, $pattern));
            } catch (ComplexityException $refusal) {
                $this->assertStringContainsString(self::NON_SPACE, $refusal->getMessage());
                $this->assertSame($position, $refusal->offset, \sprintf('The %s of %s.', $read, $pattern));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, position: int, witness: string}>
     */
    public static function provideRefusalPositions(): iterable
    {
        yield '"\S" repeated twice before "\h"' => ['pattern' => '/ab\S+\S+\h/', 'position' => 5, 'witness' => "abcd\xA0"];
        yield '"\v" repeated twice before "\S"' => ['pattern' => '/ab\v+\v+\S/', 'position' => 5, 'witness' => "ab\n\x85\x85"];
        yield '"\S" repeated before "\h" repeated before "\S"' => ['pattern' => '/ab\S+\h+\S/', 'position' => 2, 'witness' => "abc\xA0\xA0"];
    }

    /**
     * A possessive repeat is compiled possessive whatever the tables say:
     * the engine reads it as written, and a target of no locale refuses it
     * for what a possessive quantifier does where it may give back, not
     * for a non-space.
     */
    #[Test]
    public function test_a_possessive_repeat_beside_a_non_space_is_refused_for_what_it_gives_back(): void
    {
        $this->assertSame(0, preg_match('/^\S++\h\z/', "a\xA0"));
        $this->assertSame(0, preg_match('/(*NO_AUTO_POSSESS)^\S++\h\z/', "a\xA0"));
        $this->assertSame(1, preg_match('/(*NO_AUTO_POSSESS)^\S+\h\z/', "a\xA0"));

        try {
            (new LanguageSolver(RegexParser::create(['cache' => null])))->matchEquivalent('/^\S++\h\z/', '/^[\S]++\h\z/');
            $this->fail('/^\S++\h\z/ and /^[\S]++\h\z/ were proven alike.');
        } catch (ComplexityException $refusal) {
            $this->assertStringNotContainsString(self::NON_SPACE, $refusal->getMessage());
            $this->assertStringContainsString('possessive quantifiers', $refusal->getMessage());
        }
    }

    /**
     * The optimizer would take out the group around the repeated item, which
     * the engine reads otherwise on the witness, the JIT on and off: the
     * check of the rewrite refuses it, and the pattern stays as written.
     */
    #[Test]
    #[DataProvider('provideGroupsTheOptimizerKeeps')]
    public function test_the_optimizer_keeps_a_group_around_a_repeat_beside_a_non_space(string $pattern, string $unchecked, string $witness): void
    {
        $this->assertNotSame(self::matchesOf($pattern, $witness), self::matchesOf($unchecked, $witness));
        $this->assertNotSame(self::matchesOf(PcreInterpreter::pattern($pattern), $witness), self::matchesOf(PcreInterpreter::pattern($unchecked), $witness));

        $this->assertSame($pattern, (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, unchecked: string, witness: string}>
     */
    public static function provideGroupsTheOptimizerKeeps(): iterable
    {
        yield '"\v" repeated before "\S"' => ['pattern' => '/^(?:\v)+\S\z/', 'unchecked' => '/^\v+\S\z/', 'witness' => "\x85\x85"];
        yield '"\h" repeated before "\S"' => ['pattern' => '/^(?:\h)+\S\z/', 'unchecked' => '/^\h+\S\z/', 'witness' => "\xA0\xA0"];
        yield '"\S" repeated before "\h"' => ['pattern' => '/^(?:\S)+\h\z/', 'unchecked' => '/^\S+\h\z/', 'witness' => "a\xA0"];
        yield '"\S" repeated before "\v"' => ['pattern' => '/^(?:\S)+\v\z/', 'unchecked' => '/^\S+\v\z/', 'witness' => "a\x85"];
        yield '"\S" repeated before "\R"' => ['pattern' => '/^(?:\S)+\R\z/', 'unchecked' => '/^\S+\R\z/', 'witness' => "a\x85"];
    }

    private function assertRefused(LanguageSolver $solver, string $left, string $right): void
    {
        $proofs = [
            'automaton' => static fn (): object => $solver->compile($left, new SolverOptions(matchMode: MatchMode::Full)),
            'matches' => static fn (): object => $solver->matchEquivalent($left, $right),
            'strings' => static fn (): object => $solver->equivalent($left, $right),
        ];
        foreach ($proofs as $read => $proof) {
            try {
                $proof();
                $this->fail(\sprintf('The %s of %s and %s were read.', $read, $left, $right));
            } catch (ComplexityException $refusal) {
                $this->assertStringContainsString(self::NON_SPACE, $refusal->getMessage(), \sprintf('The %s of %s.', $read, $left));
            }
        }
    }

    private function assertNotRefusedForANonSpace(LanguageSolver $solver, string $pattern): void
    {
        try {
            $solver->compile($pattern, new SolverOptions(matchMode: MatchMode::Full));
        } catch (ComplexityException $refusal) {
            $this->assertStringNotContainsString(self::NON_SPACE, $refusal->getMessage(), $pattern);
        }
    }

    /**
     * Gives the tables of GIVEN_NBSP, GIVEN_NEL and GIVEN_BOTH: C's, but
     * for the bytes "\s" takes past ASCII. What the names held before is
     * kept for tearDown().
     */
    private function giveTables(): void
    {
        $read = self::tablesRead();
        foreach ([self::GIVEN_NBSP, self::GIVEN_NEL, self::GIVEN_BOTH] as $locale) {
            if (!\array_key_exists($locale, $this->tablesBefore)) {
                $before = $read[$locale] ?? null;
                $this->tablesBefore[$locale] = $before instanceof CharacterTables ? $before : null;
            }
        }

        $c = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $c .= \chr(($byte >= 0x41 && $byte <= 0x5A) || ($byte >= 0x61 && $byte <= 0x7A) ? $byte ^ 0x20 : $byte);
        }

        $spaces = [[0x09, 0x0D], [0x20, 0x20]];
        CharacterTables::useTables(self::GIVEN_NBSP, $c, [], null, ['s' => [...$spaces, [0xA0, 0xA0]], 'space' => [...$spaces, [0xA0, 0xA0]]]);
        CharacterTables::useTables(self::GIVEN_NEL, $c, [], null, ['s' => [...$spaces, [0x85, 0x85]], 'space' => [...$spaces, [0x85, 0x85]]]);
        CharacterTables::useTables(self::GIVEN_BOTH, $c, [], null, ['s' => [...$spaces, [0x85, 0x85], [0xA0, 0xA0]], 'space' => [...$spaces, [0x85, 0x85], [0xA0, 0xA0]]]);
    }

    /**
     * The tables CharacterTables keeps, by the locale name asked for.
     *
     * @return array<array-key, mixed>
     */
    private static function tablesRead(): array
    {
        $read = (new \ReflectionClass(CharacterTables::class))->getStaticPropertyValue('read');
        self::assertIsArray($read);

        return $read;
    }

    /**
     * What the pattern holds between its delimiters.
     */
    private static function body(string $pattern): string
    {
        return substr($pattern, 1, (int) strrpos($pattern, $pattern[0]) - 1);
    }

    /**
     * The pattern with "(*NO_AUTO_POSSESS)" after its opening delimiter.
     */
    private static function unpossessed(string $pattern): string
    {
        return $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
    }

    /**
     * @return array<int|string, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, self::FLAGS) ? false : $matches;
    }

    /**
     * Every string over the letters, up to the length.
     *
     * @return list<string>
     */
    private static function subjects(string $letters, int $length): array
    {
        $all = [''];
        $layer = [''];
        for ($size = 1; $size <= $length; $size++) {
            $next = [];
            foreach ($layer as $prefix) {
                foreach (mb_str_split($letters, 1, mb_check_encoding($letters, 'UTF-8') ? 'UTF-8' : '8bit') as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            $all = [...$all, ...$next];
            $layer = $next;
        }

        return $all;
    }
}
