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
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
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
    use PhpUnitForwardCompat;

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
     * The solver reads a class of characters alone without the engine. One
     * the interpreter takes every character below U+0100 for is not read:
     * where a match may open with it, PCRE2 may refuse the character before
     * it tries one.
     */
    #[Test]
    #[DataProvider('provideClassesOfCharactersAlone')]
    public function test_the_solver_reads_a_class_of_characters_as_the_interpreter_does(string $class, string $flags, string $release, bool $isRead, bool $takesALetter): void
    {
        $this->assertSame([1, 1], [preg_match('/^a$/u', 'a'), preg_match('/^xab$/u', 'xab')]);
        $newer = PcreTarget::runtime()->pcreAtLeast('10.45');
        if ($newer === (new PcreTarget(80400, $release))->pcreAtLeast('10.45') && self::runsAReleaseRead()) {
            $this->assertSame($takesALetter ? 1 : 0, preg_match('/(*NO_JIT)^'.$class.'$/'.$flags, 'a'), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame($isRead ? $takesALetter : !$takesALetter, 1 === preg_match('/(*NO_JIT)^x'.$class.'b$/'.$flags, 'xab'), 'PCRE2 '.\PCRE_VERSION);
        }

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $release]));
        foreach (['/(*NO_JIT)^'.$class.'$/'.$flags => '/^a$/u', '/(*NO_JIT)^x'.$class.'b$/'.$flags => '/^xab$/u'] as $pattern => $asked) {
            try {
                $isEmpty = $solver->intersection($pattern, $asked)->isEmpty;
            } catch (ComplexityException) {
                $isEmpty = null;
            }
            $this->assertSame($isRead ? !$takesALetter : null, $isEmpty, $pattern);
        }

        // The JIT, left on, reads the class right.
        if (self::runsTheJit()) {
            $this->assertSame($takesALetter ? 1 : 0, preg_match('/^x'.$class.'b$/'.$flags, 'xab'));
        }
        $this->assertSame(!$takesALetter, $solver->intersection('/^x'.$class.'b$/'.$flags, '/^xab$/u')->isEmpty);
    }

    /**
     * @return iterable<string, array{class: string, flags: string, release: string, isRead: bool, takesALetter: bool}>
     */
    public static function provideClassesOfCharactersAlone(): iterable
    {
        $wide = '\x{100}\x{101}\x{103}\x{105}\x{107}\x{109}\x{10B}';
        yield 'in six places, for a release that misreads it' => ['class' => '['.$wide.']', 'flags' => 'u', 'release' => '10.50', 'isRead' => false, 'takesALetter' => false];
        yield 'the same for one that does not' => ['class' => '['.$wide.']', 'flags' => 'u', 'release' => '10.44', 'isRead' => true, 'takesALetter' => false];
        yield 'in six places with the other cases' => ['class' => '[\x{100}\x{3F4}-\x{520}]', 'flags' => 'iu', 'release' => '10.50', 'isRead' => false, 'takesALetter' => false];
        yield 'negated, for one that does not misread it' => ['class' => '[^'.$wide.']', 'flags' => 'u', 'release' => '10.44', 'isRead' => true, 'takesALetter' => true];
        yield 'in five places' => ['class' => '[\x{100}\x{101}\x{103}\x{105}\x{107}\x{109}]', 'flags' => 'u', 'release' => '10.50', 'isRead' => true, 'takesALetter' => false];
        yield 'with a digit' => ['class' => '[0'.$wide.']', 'flags' => 'u', 'release' => '10.50', 'isRead' => true, 'takesALetter' => false];
    }

    /**
     * All but the characters of such a class: the interpreter takes none
     * below U+0100, wherever the class stands.
     */
    #[Test]
    public function test_the_solver_does_not_read_all_but_a_class_the_interpreter_misreads(): void
    {
        $class = '[^\x{100}\x{101}\x{103}\x{105}\x{107}\x{109}\x{10B}]';
        if (self::runsAReleaseRead()) {
            $found = PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1;
            $this->assertSame([$found, $found], [preg_match('/(*NO_JIT)^'.$class.'$/u', 'a'), preg_match('/(*NO_JIT)^x'.$class.'b$/u', 'xab')], 'PCRE2 '.\PCRE_VERSION);
        }

        $this->expectException(ComplexityException::class);
        (new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50'])))->intersection('/(*NO_JIT)^x'.$class.'b$/u', '/^xab$/u');
    }

    /**
     * "(*CASELESS_RESTRICT)" parts U+212A from "k" as the modifier "r" does:
     * the class writes no character below U+0100.
     */
    #[Test]
    public function test_the_solver_reads_the_case_restriction_a_pattern_opens_with(): void
    {
        $class = '[\x{100}\x{200}\x{204}\x{208}\x{20C}\x{212A}]';
        $this->assertSame([0, 1], [preg_match('/(*NO_JIT)^x'.$class.'b$/iu', 'xzb'), preg_match('/(*NO_JIT)^x'.$class.'b$/iu', 'xkb')]);
        if (self::runsAReleaseRead() && PcreTarget::runtime()->pcreAtLeast('10.45')) {
            $this->assertSame(1, preg_match('/(*NO_JIT)(*CASELESS_RESTRICT)^x'.$class.'b$/iu', 'xzb'));
        }

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertTrue($solver->intersection('/(*NO_JIT)^x'.$class.'b$/iu', '/^xzb$/u')->isEmpty);

        $this->expectException(ComplexityException::class);
        $this->expectExceptionMessageIsOrContains('Which characters this class matches is not known for the PCRE2 of the target, so the automata solver does not read it.');
        $solver->intersection('/(*NO_JIT)(*CASELESS_RESTRICT)^x'.$class.'b$/iu', '/^xzb$/u');
    }

    /**
     * Beside a digit, which PCRE2 has it try wherever the class stands, the
     * characters a class takes are known.
     */
    #[Test]
    #[DataProvider('provideRestrictedClassesWithAType')]
    public function test_the_solver_reads_the_case_restriction_beside_a_type(string $class, int $restricted, int $folded): void
    {
        if (self::runsAReleaseRead()) {
            $this->assertSame($folded, preg_match('/(*NO_JIT)^x'.$class.'b$/iu', 'xzb'));
            if (PcreTarget::runtime()->pcreAtLeast('10.45')) {
                $this->assertSame($restricted, preg_match('/(*NO_JIT)(*CASELESS_RESTRICT)^x'.$class.'b$/iu', 'xzb'));
            }
        }

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertSame(1 === $folded, !$solver->intersection('/(*NO_JIT)^x'.$class.'b$/iu', '/^xzb$/u')->isEmpty);

        // A class beside a type is asked of the PCRE2 that runs, and an
        // older one reads this one otherwise than the target.
        $this->requiresPcre2('10.45', 'A class under "(*CASELESS_RESTRICT)"');
        $this->assertSame(1 === $restricted, !$solver->intersection('/(*NO_JIT)(*CASELESS_RESTRICT)^x'.$class.'b$/iu', '/^xzb$/u')->isEmpty);
    }

    /**
     * A type, a property and a POSIX class hold a letter under the
     * restriction as without it.
     */
    #[Test]
    #[DataProvider('provideAtomsThatHoldALetter')]
    public function test_the_solver_reads_what_holds_a_letter_under_the_case_restriction(string $atom): void
    {
        $this->assertSame([1, 0], [preg_match('/^x'.$atom.'c$/iu', 'xbc'), preg_match('/^x'.$atom.'c$/iu', 'xb')]);
        $pattern = '/(*CASELESS_RESTRICT)^x'.$atom.'c$/iu';
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45'), EngineProbe::compiles($pattern));

        // The atom is asked of the PCRE2 that runs, under the restriction.
        $this->requiresPcre2('10.45', '"(*CASELESS_RESTRICT)"');
        $this->assertSame([1, 0], [preg_match($pattern, 'xbc'), preg_match($pattern, 'xb')]);

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertSame([false, true], [$solver->intersection($pattern, '/^xbc$/u')->isEmpty, $solver->intersection($pattern, '/^xb$/u')->isEmpty]);
    }

    /**
     * @return iterable<string, array{atom: string}>
     */
    public static function provideAtomsThatHoldALetter(): iterable
    {
        yield 'any character' => ['atom' => '.'];
        yield 'a word character' => ['atom' => '\w'];
        yield 'all but a digit' => ['atom' => '\D'];
        yield 'all but a newline' => ['atom' => '\N'];
        yield 'a word character and a sign' => ['atom' => '[\w-]'];
        yield 'a letter' => ['atom' => '\p{L}'];
        yield 'a POSIX class' => ['atom' => '[[:alpha:]]'];
        yield 'every character, as two types' => ['atom' => '[\s\S]'];
        yield 'all but a space and a digit' => ['atom' => '[^\s\d]'];
        yield 'a letter of a script, in a class' => ['atom' => '[\p{Latin}\d]'];
    }

    /**
     * An extended class parts "k" from the Kelvin sign under the restriction,
     * as "[k]" does.
     */
    #[Test]
    #[DataProvider('provideOptionsThatRestrict')]
    public function test_the_solver_reads_an_extended_class_under_the_case_restriction(string $verbs, string $flags): void
    {
        $pattern = '/'.$verbs.'^x(?[ [a-z] & [k-m] ])b$/'.$flags;
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45'), EngineProbe::compiles($pattern));

        // The library asks the engine that runs what such a class holds.
        $this->requiresPcre2('10.45', 'An extended class');
        $found = [preg_match($pattern, 'xKb'), preg_match($pattern, "x\u{212A}b"), preg_match($pattern, 'xab')];
        $this->assertSame([1, 0, 0], $found);

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertSame($found, array_map(static fn (string $asked): int => $solver->intersection($pattern, $asked)->isEmpty ? 0 : 1, ['/^xKb$/u', '/^x\x{212A}b$/u', '/^xab$/u']));
    }

    /**
     * @return iterable<string, array{verbs: string, flags: string}>
     */
    public static function provideOptionsThatRestrict(): iterable
    {
        yield 'the verb' => ['verbs' => '(*CASELESS_RESTRICT)', 'flags' => 'iu'];
        yield 'the verb, under (*UTF)' => ['verbs' => '(*UTF)(*CASELESS_RESTRICT)', 'flags' => 'i'];
        yield 'the option' => ['verbs' => '(?r)', 'flags' => 'iu'];
    }

    /**
     * "(?-r:" and "(?^i:" take off the restriction the pattern opens with,
     * for the class they hold.
     */
    #[Test]
    #[DataProvider('provideClassesTheRestrictionIsLiftedFor')]
    public function test_the_solver_reads_the_case_restriction_lifted_around_a_class(string $class, string $subject, int $lifted): void
    {
        [$pattern, $asked] = ['/(*NO_JIT)(*CASELESS_RESTRICT)^x'.$class.'b$/iu', '/^x'.$subject.'b$/u'];
        if (self::runsAReleaseRead() && PcreTarget::runtime()->pcreAtLeast('10.45')) {
            $this->assertSame($lifted, preg_match($pattern, 'x'.$subject.'b'));
        }

        $solver = new LanguageSolver(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.50']));
        $this->assertSame(1 === $lifted, !$solver->intersection($pattern, $asked)->isEmpty);
    }

    /**
     * @return iterable<string, array{class: string, subject: string, lifted: int}>
     */
    public static function provideClassesTheRestrictionIsLiftedFor(): iterable
    {
        $wide = '\x{100}\x{200}\x{204}\x{208}\x{20C}\x{212A}';
        yield 'taken off' => ['class' => '(?-r:[\d'.$wide.'])', 'subject' => 'z', 'lifted' => 0];
        yield 'every option taken off but i' => ['class' => '(?^i:[\d'.$wide.'])', 'subject' => 'z', 'lifted' => 0];
        yield 'taken off around all but the class' => ['class' => '(?-r:[^\d'.$wide.'])', 'subject' => 'z', 'lifted' => 1];
        yield 'taken off around a letter' => ['class' => '(?-r:k)', 'subject' => "\u{212A}", 'lifted' => 1];
        yield 'taken off, then set again' => ['class' => '(?-r)(?r)k', 'subject' => "\u{212A}", 'lifted' => 0];
    }

    /**
     * @return iterable<string, array{class: string, restricted: int, folded: int}>
     */
    public static function provideRestrictedClassesWithAType(): iterable
    {
        $wide = '\x{100}\x{200}\x{204}\x{208}\x{20C}\x{212A}';
        yield 'a digit' => ['class' => '[\d'.$wide.']', 'restricted' => 1, 'folded' => 0];
        yield 'all but a digit' => ['class' => '[^\d'.$wide.']', 'restricted' => 0, 'folded' => 1];
        yield 'a space' => ['class' => '[\s'.$wide.']', 'restricted' => 1, 'folded' => 0];
        yield 'a POSIX class' => ['class' => '[[:digit:]'.$wide.']', 'restricted' => 1, 'folded' => 0];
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
