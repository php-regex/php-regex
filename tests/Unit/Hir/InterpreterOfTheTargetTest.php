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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Behind "(*NO_JIT)" a class is read by the interpreter of the target, not
 * by the running one. They differ in two ways: up to PCRE2 10.44 "[\p{Lu}]"
 * holds no small letter under i, and from 10.45 the interpreter takes every
 * character below U+0100, or none, for some classes that write no such
 * character, as "[\x{100}\x{3F4}-\x{520}]" under i.
 */
final class InterpreterOfTheTargetTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * One character of each kind the readings tell apart.
     */
    private const ASKED = 'aA1é É';

    protected function setUp(): void
    {
        StaticCaches::clear();
        ClassSetProvider::persistIn(null);
    }

    protected function tearDown(): void
    {
        StaticCaches::clear();
    }

    /**
     * Read for the running release, for the last one before the change and
     * for one after it: one of the two is read by another engine, whose
     * answer the running one checks when it is its turn to run the test.
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_class_is_read_by_the_interpreter_of_the_target(string $startVerbs, string $modifiers, string $atom, string $before, string $since, bool $knownBefore): void
    {
        $pattern = '/'.$startVerbs.'(*NO_START_OPT)(?'.$modifiers.':'.$atom.')/u';
        $this->requiresCompile($pattern);
        $newer = PcreTarget::runtime()->pcreAtLeast('10.45');
        $this->assertNotFalse(preg_match_all($pattern, self::ASKED, $matches));
        // A later release may read these classes right again.
        $isKnown = self::runsAReleaseRead();
        if ($isKnown) {
            $this->assertSame($newer ? $since : $before, implode('', $matches[0]), 'Oracle: what the running engine matches.');
        }

        foreach ([[new PcreTarget(80300, '10.42'), $before], [new PcreTarget(80500, '10.44'), $before], [new PcreTarget(80400, '10.46'), $since], [new PcreTarget(80400, '10.50'), $since], [null, $newer ? $since : $before]] as [$target, $wanted]) {
            $set = ClassSetProvider::query($atom, true, $modifiers, $startVerbs, true, 'C', null, $target);
            $release = $target->pcreVersion ?? 'the running release';
            if (!$knownBefore && !$newer && true === $target?->pcreAtLeast('10.45')) {
                $this->assertNull($set, 'An engine without the defect cannot tell where '.$release.' has it.');

                continue;
            }

            $this->assertInstanceOf(CharSet::class, $set, $release);
            $this->assertSame($wanted, implode('', array_filter(mb_str_split(self::ASKED), static fn (string $character): bool => $set->contains((int) mb_ord($character, 'UTF-8')))), $release);
        }
    }

    /**
     * @return iterable<string, array{startVerbs: string, modifiers: string, atom: string, before: string, since: string, knownBefore: bool}>
     */
    public static function provideClasses(): iterable
    {
        foreach (['(*NO_JIT)', '(*NO_JIT)(*UCP)', '(*ANYCRLF)(*NO_JIT)'] as $startVerbs) {
            foreach ([
                ['[\p{Lu}]', 'AÉ', 'aAéÉ', true],
                ['[\p{Ll}\d]', 'a1é', 'aA1éÉ', true],
                ['[\P{Lu}]', 'a1é ', '1 ', true],
                ['[^\p{Lt}]', 'aA1é É', '1 ', true],
                ['[\p{Lu}1]', 'A1É', 'aA1éÉ', true],
                ['[\x{100}\x{3F4}-\x{520}]', '', 'aA1é É', false],
                ['[^\x{100}\x{3F4}-\x{520}]', 'aA1é É', '', false],
                ['[\d\x{100}\x{3F4}-\x{520}]', '1', 'aA1é É', false],
                ['[\p{Lu}\x{100}\x{3F4}-\x{520}]', 'AÉ', 'aA1é É', false],
                ['[1\x{100}\x{3F4}-\x{520}]', '1', '1', true],
                ['[é\x{100}\x{3F4}-\x{520}]', 'éÉ', 'éÉ', true],
                ['[a\d]', 'aA1', 'aA1', true],
                ['[[:punct:]]', '', '', true],
            ] as [$atom, $before, $since, $knownBefore]) {
                yield $atom.' behind '.$startVerbs => ['startVerbs' => $startVerbs, 'modifiers' => 'i', 'atom' => $atom, 'before' => $before, 'since' => $since, 'knownBefore' => $knownBefore];
            }
        }

        yield '[\x{100}\x{3F4}-\x{520}] under r' => ['startVerbs' => '(*NO_JIT)', 'modifiers' => 'ir', 'atom' => '[\x{100}\x{3F4}-\x{520}]', 'before' => '', 'since' => 'aA1é É', 'knownBefore' => false];
        yield 'letters in octal, each in two places' => ['startVerbs' => '(*NO_JIT)', 'modifiers' => 'i', 'atom' => '[\d\400\422\442\462\502\522\542]', 'before' => '1', 'since' => 'aA1é É', 'knownBefore' => false];
        yield '[\p{Lu}] with the JIT' => ['startVerbs' => '', 'modifiers' => 'i', 'atom' => '[\p{Lu}]', 'before' => 'AÉ', 'since' => 'aAéÉ', 'knownBefore' => true];
        yield '[\x{100}\x{3F4}-\x{520}] in a case' => ['startVerbs' => '(*NO_JIT)', 'modifiers' => '', 'atom' => '[\x{100}\x{3F4}-\x{520}]', 'before' => '', 'since' => '', 'knownBefore' => true];

        // Without i, the class writes its characters in six places itself.
        $even = '\x{200}\x{202}\x{204}\x{206}\x{208}';
        foreach ([
            ['[\d\x{100}-\x{105}'.$even.']', '1', 'aA1é É', false],
            ['[^\x{100}-\x{105}'.$even.']', 'aA1é É', '', false],
            ['[\d\x{100}\x{101}'.$even.']', '1', 'aA1é É', false],
            ['[\d\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}]', '1', '1', true],
            ['[\d\x{102}-\x{105}'.$even.'\x{20A}]', '1', '1', true],
            ['[a\d\x{100}-\x{105}'.$even.']', 'a1', 'a1', true],
            ['[\d\400-\405\700\702\704\706\710]', '1', 'aA1é É', false],
            ['[\d\o{400}-\o{405}\o{1000}\o{1002}\o{1004}\o{1006}\o{1010}]', '1', 'aA1é É', false],
            ['[\d\N{U+100}-\N{U+105}\N{U+200}\N{U+202}\N{U+204}\N{U+206}\N{U+208}]', '1', 'aA1é É', false],
            ['[\dĀ-ąȀȂȄȆȈ]', '1', 'aA1é É', false],
            ['[\d\402-\405\700\702\704\706\710\712]', '1', '1', true],
        ] as [$atom, $before, $since, $knownBefore]) {
            yield $atom.' in a case' => ['startVerbs' => '(*NO_JIT)', 'modifiers' => '', 'atom' => $atom, 'before' => $before, 'since' => $since, 'knownBefore' => $knownBefore];
        }
    }

    /**
     * The solver reads a class of characters alone without the engine, but
     * for one the interpreter takes every character below U+0100 for.
     */
    #[Test]
    #[DataProvider('provideClassesOfCharactersAlone')]
    public function test_the_solver_reads_a_class_of_characters_as_the_interpreter_does(string $class, string $release, bool $takesALetter): void
    {
        $pattern = '/(*NO_JIT)^x'.$class.'b$/u';
        $isRunning = PcreTarget::runtime()->pcreAtLeast('10.45') === (new PcreTarget(80400, $release))->pcreAtLeast('10.45');
        $this->assertSame(1, preg_match('/^xab$/u', 'xab'));
        if ($isRunning && self::runsAReleaseRead()) {
            $this->assertSame($takesALetter ? 1 : 0, preg_match($pattern, 'xab'), 'PCRE2 '.\PCRE_VERSION);
        }

        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $release]);

        try {
            $this->assertSame(!$takesALetter, (new LanguageSolver($parser))->intersection($pattern, '/^xab$/u')->isEmpty);
        } catch (ComplexityException) {
            $this->assertFalse($isRunning, 'Only an engine that reads the class otherwise cannot tell.');
        }
    }

    /**
     * @return iterable<string, array{class: string, release: string, takesALetter: bool}>
     */
    public static function provideClassesOfCharactersAlone(): iterable
    {
        $wide = '\x{100}\x{101}\x{103}\x{105}\x{107}\x{109}\x{10B}';
        yield 'in six places, for a release that misreads it' => ['class' => '['.$wide.']', 'release' => '10.50', 'takesALetter' => true];
        yield 'the same for one that does not' => ['class' => '['.$wide.']', 'release' => '10.44', 'takesALetter' => false];
        yield 'negated, for a release that misreads it' => ['class' => '[^'.$wide.']', 'release' => '10.50', 'takesALetter' => false];
        yield 'negated, for one that does not' => ['class' => '[^'.$wide.']', 'release' => '10.44', 'takesALetter' => true];
        yield 'in five places' => ['class' => '[\x{100}\x{101}\x{103}\x{105}\x{107}\x{109}]', 'release' => '10.50', 'takesALetter' => false];
        yield 'with a digit' => ['class' => '[0'.$wide.']', 'release' => '10.50', 'takesALetter' => false];
    }

    /**
     * An extended class the pattern leaves to the JIT is asked of the JIT:
     * the interpreter would take every character below U+0100 for it.
     */
    #[Test]
    #[DataProvider('provideExtendedClasses')]
    public function test_an_extended_class_is_read_by_the_jit_that_runs_it(string $atom, string $matched): void
    {
        $this->requiresCompile('/(?i:'.$atom.')/u');
        $this->requiresJit($atom);
        $this->assertNotFalse(preg_match_all('/(*NO_START_OPT)(?i:'.$atom.')/u', self::ASKED, $matches));
        $this->assertSame($matched, implode('', $matches[0]), 'Oracle: what the JIT matches.');

        $set = ClassSetProvider::query($atom, true, 'i');

        $this->assertInstanceOf(CharSet::class, $set);
        $this->assertSame($matched, implode('', array_filter(mb_str_split(self::ASKED), static fn (string $character): bool => $set->contains((int) mb_ord($character, 'UTF-8')))));
    }

    /**
     * @return iterable<string, array{atom: string, matched: string}>
     */
    public static function provideExtendedClasses(): iterable
    {
        yield 'a class that writes no character below U+0100' => ['atom' => '(?[[\x{100}\x{3F4}-\x{520}]])', 'matched' => ''];
        yield 'that class and the digits' => ['atom' => '(?[[\x{100}\x{3F4}-\x{520}] + \d])', 'matched' => '1'];
        yield 'what it leaves out' => ['atom' => '(?[ ! [\x{100}\x{3F4}-\x{520}] ])', 'matched' => 'aA1é É'];
        yield 'a class that writes a parenthesis' => ['atom' => '[(\x{100}\x{3F4}-\x{520}[:^alpha:]]', 'matched' => '1 '];
    }
}
