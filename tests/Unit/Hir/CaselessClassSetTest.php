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

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The other cases of the characters a class writes are asked of the engine
 * once for the class, over the characters that may have one: a letter of a
 * script without case, a private use or an unassigned character has none.
 * Asked once for each letter, over every character there is, a class of two
 * hundred letters took seconds.
 */
final class CaselessClassSetTest extends TestCase
{
    use PcreGates;

    protected function setUp(): void
    {
        StaticCaches::clear();
        // A command or a plugin run earlier in this process may have left the
        // answers kept on disk: these tests ask the engine.
        ClassSetProvider::persistIn(null);
    }

    protected function tearDown(): void
    {
        ClassSetProvider::persistIn(null);
        StaticCaches::clear();
    }

    #[Test]
    #[DataProvider('provideCaselessAtoms')]
    public function test_a_caseless_atom_holds_what_the_engine_matches(string $atom, string $startVerbs, bool $unicodeFlag, string $modifiers): void
    {
        $pattern = '/'.$startVerbs.'(?'.$modifiers.':'.$atom.')++/'.($unicodeFlag ? 'u' : '');
        $this->requiresCompile($pattern);
        $matched = '';
        foreach (mb_str_split(self::everyCharacter(), 16384, 'UTF-8') as $block) {
            $this->assertNotFalse(preg_match_all($pattern, $block, $runs), 'Oracle: '.preg_last_error_msg());
            $matched .= implode('', $runs[0]);
        }

        $set = ClassSetProvider::query($atom, true, $modifiers, $startVerbs, $unicodeFlag);

        $this->assertInstanceOf(CharSet::class, $set);
        // Compared by their digests: a difference would print megabytes.
        $this->assertSame([mb_strlen($matched, 'UTF-8'), md5($matched)], [mb_strlen(self::textOf($set), 'UTF-8'), md5(self::textOf($set))], $pattern);
    }

    /**
     * @return iterable<string, array{atom: string, startVerbs: string, unicodeFlag: bool, modifiers: string}>
     */
    public static function provideCaselessAtoms(): iterable
    {
        yield 'letters three apart' => ['atom' => self::classOfLetters(50), 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'letters three apart, negated' => ['atom' => '[^'.substr(self::classOfLetters(50), 1), 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'letters three apart, none in ASCII, and ASCII ones' => ['atom' => '[a-z0-9_'.substr(self::classOfLetters(50), 1), 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'ASCII letters alone' => ['atom' => '[aeiou]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'ASCII letters that Unicode folds past ASCII' => ['atom' => '[a-z]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'every ASCII character' => ['atom' => '[\x00-\x7F]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'a range over cased letters and the long s' => ['atom' => '[\x{100}-\x{17F}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'a range of ideographs' => ['atom' => '[\x{4E00}-\x{9FFF}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'a range over most characters' => ['atom' => '[\x{80}-\x{10FFFF}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'a range over most characters, negated' => ['atom' => '[^\x{80}-\x{10FFFF}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // Characters of three cases or more.
        yield 'the Kelvin sign' => ['atom' => '[\x{212A}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the letter k, left out' => ['atom' => '[^k]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the long s' => ['atom' => "[\u{17F}]", 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the small theta, its symbol and two capitals' => ['atom' => '[\x{3B8}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the micro sign' => ['atom' => '[\x{B5}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the digraphs with a title case' => ['atom' => '[\x{1C5}\x{1CB}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the iota below, a mark that folds with a letter' => ['atom' => '[\x{345}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // The numbers and the symbols that have two.
        yield 'a Roman numeral' => ['atom' => '[\x{2160}\x{2175}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'a circled letter' => ['atom' => '[\x{24B6}\x{24E9}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // Past the basic plane, and pairs far apart.
        yield 'Deseret letters' => ['atom' => '[\x{10400}-\x{1040F}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'Cherokee letters' => ['atom' => '[\x{13A0}\x{AB71}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'Georgian letters' => ['atom' => '[\x{10D0}\x{1C91}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // What has no other case stands for itself.
        yield 'letters without case, a private use and an unassigned character' => ['atom' => '[\x{AA}\x{BA}\x{5D0}\x{4E2D}\x{E000}\x{378}\x{10FFFD}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'digits, punctuation and symbols' => ['atom' => '[\x{D7}\x{F7}\x{660}\x{2014}\x{20AC}\x{1F600}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // The characters beside other members.
        yield 'letters beside a type' => ['atom' => '[\x{E9}\d]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'letters beside a property' => ['atom' => '[\x{E9}\p{Greek}k]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'letters beside a case property, negated' => ['atom' => '[^\x{E9}\p{Lu}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'letters beside a POSIX class' => ['atom' => '[\x{E9}[:punct:]]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // One character, no class.
        yield 'one letter' => ['atom' => '\x{E9}', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'one letter written as itself' => ['atom' => "\u{DF}", 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'one letter without case' => ['atom' => '\x{5D0}', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'one k' => ['atom' => '\x{6B}', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];

        // The letters of ASCII that hold more than their pair, beside others.
        yield 'k and s beside a letter past ASCII' => ['atom' => '[xK\x{E9}s]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the Kelvin sign beside k' => ['atom' => '[k\x{212A}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'k and i under (*TURKISH_CASING)' => ['atom' => '[kI\x{E9}]', 'startVerbs' => '(*TURKISH_CASING)', 'unicodeFlag' => true, 'modifiers' => 'i'];

        yield 'one letter under (*UTF) without UCP' => ['atom' => '\x{E9}', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => 'i'];
        yield 'letters under (*UTF) without UCP' => ['atom' => '[\x{E9}Kz]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => 'i'];
        // Before 10.45, a class loses characters past ASCII to a negated type
        // among its members, which holds them alone.
        yield 'a negated type and letters under (*UTF) without UCP' => ['atom' => '[\W[:alpha:]\x{A755}]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => 'i'];
        yield 'a negated type beside a range under (*UTF) without UCP' => ['atom' => '[\x{30}-\x{32}\p{L}\D]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => 'i'];
        yield 'a type and its negation, negated, under (*UTF) without UCP' => ['atom' => '[^\s\S]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => ''];
        yield 'a negated type alone under (*UTF) without UCP' => ['atom' => '[^\W]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => 'i'];
        yield 'letters under (*UCP)' => ['atom' => '[\x{E9}K]', 'startVerbs' => '(*UCP)', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the dotted and the dotless i' => ['atom' => '[\x{130}\x{131}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the dotted I under (*TURKISH_CASING)' => ['atom' => '[\x{130}]', 'startVerbs' => '(*TURKISH_CASING)', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the letter i under (*TURKISH_CASING)' => ['atom' => '[i]', 'startVerbs' => '(*TURKISH_CASING)', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'one I under (*TURKISH_CASING)' => ['atom' => '\x{49}', 'startVerbs' => '(*TURKISH_CASING)', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'ASCII and other letters under (*CASELESS_RESTRICT)' => ['atom' => '[ks\x{E9}]', 'startVerbs' => '(*CASELESS_RESTRICT)', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'the Kelvin sign under (*CASELESS_RESTRICT)' => ['atom' => '[\x{212A}]', 'startVerbs' => '(*CASELESS_RESTRICT)', 'unicodeFlag' => true, 'modifiers' => 'i'];
        yield 'ASCII and other letters under r' => ['atom' => '[ks\x{E9}]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'ir'];
        foreach ([
            'behind an empty quote' => ['[\Q\E^k]', 'ir'],
            'behind the end of a quote' => ['[\E^k]', 'ir'],
            'behind the end of a quote, with a type' => ['[\E^ks\d]', 'ir'],
            'behind a space under xx' => ['[ ^k]', 'irxx'],
            'behind a space under xx, with other letters' => ['[ ^ k \x{E9}]', 'irxx'],
            'at the start' => ['[^ks\d]', 'ir'],
        ] as $where => [$atom, $modifiers]) {
            yield 'a class under r whose caret is '.$where => ['atom' => $atom, 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => $modifiers];
        }

        yield 'a caret under r that negates nothing' => ['atom' => '[k^\d]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'ir'];
        yield 'a space under x, which is no character' => ['atom' => ' ', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'ix'];
    }

    /**
     * A character PCRE refuses, alone or in a class, has no set: it is not
     * taken for one that stands for itself.
     */
    #[Test]
    #[DataProvider('provideRefusedAtoms')]
    public function test_an_atom_the_engine_refuses_has_no_set(string $atom, string $startVerbs, string $modifiers): void
    {
        $this->assertFalse(@preg_match('/'.$startVerbs.'(?'.$modifiers.':'.$atom.')/u', ''));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());

        $this->assertNull(ClassSetProvider::query($atom, true, $modifiers, $startVerbs));
        $this->assertNull(ClassSetProvider::query($atom, true, $modifiers, $startVerbs));
    }

    /**
     * @return iterable<string, array{atom: string, startVerbs: string, modifiers: string}>
     */
    public static function provideRefusedAtoms(): iterable
    {
        foreach (['caseless' => 'i', 'without an option' => '', 'under an ASCII option' => 'aD'] as $scope => $modifiers) {
            yield 'a surrogate, '.$scope => ['atom' => '\x{D800}', 'startVerbs' => '', 'modifiers' => $modifiers];
            yield 'the last surrogate, '.$scope => ['atom' => '\x{DFFF}', 'startVerbs' => '', 'modifiers' => $modifiers];
            yield 'a surrogate in a class, '.$scope => ['atom' => '[a\x{D800}]', 'startVerbs' => '', 'modifiers' => $modifiers];
            yield 'past the last code point, '.$scope => ['atom' => '\x{110000}', 'startVerbs' => '', 'modifiers' => $modifiers];
            yield 'past the largest integer, '.$scope => ['atom' => '\x{10000000000000000}', 'startVerbs' => '', 'modifiers' => $modifiers];
            yield 'past the last code point in a class, '.$scope => ['atom' => '[a-\x{110000}]', 'startVerbs' => '', 'modifiers' => $modifiers];
            yield 'a range out of order, '.$scope => ['atom' => '[\x{E9}-\x{E0}]', 'startVerbs' => '', 'modifiers' => $modifiers];
        }

        yield 'a letter after an option that does not exist' => ['atom' => '\x{E9}', 'startVerbs' => '(*NOPE)', 'modifiers' => 'i'];
        yield 'a class after an option that does not exist' => ['atom' => '[\x{E9}]', 'startVerbs' => '(*NOPE)', 'modifiers' => 'i'];
    }

    /**
     * What the class of the characters that may have another case rests on:
     * the engine folds none of those it leaves out, written one by one as a
     * class writes them, with any it holds, and says of none that a change
     * of case changes it. That no two of those left out fold together was
     * run in full on PCRE2 10.39, 10.40, 10.42, 10.44, 10.46 and 10.50.
     */
    #[Test]
    public function test_the_characters_left_unasked_have_no_other_case(): void
    {
        $asked = (new \ReflectionClassConstant(ClassSetProvider::class, 'MAY_HAVE_OTHER_CASES'))->getValue();
        $this->assertIsString($asked);
        $this->assertSame('[^\p{Lo}\p{Cn}\p{Co}]', $asked);

        $held = preg_replace('/[\p{Lo}\p{Cn}\p{Co}]++/u', '', self::everyCharacter());
        $this->assertIsString($held);
        $leftOut = preg_replace('/'.$asked.'++/u', '', self::everyCharacter());
        $this->assertIsString($leftOut);
        $this->assertSame(0x110000 - 0x800, mb_strlen($held, 'UTF-8') + mb_strlen($leftOut, 'UTF-8'));

        // Members written by code point: PCRE2 folds those, and not what a
        // property names.
        $ranges = self::rangesOf($leftOut);
        $withoutTheIotaBelow = str_replace("\u{345}", '', $held);
        $this->assertSame(1, preg_match('/(?i:['.$ranges.'\x{345}])/u', $withoutTheIotaBelow, $found), 'The question finds an other case where there is one.');
        $this->assertSame(["\u{399}"], $found);
        $this->assertSame(0, preg_match('/(?i:['.$ranges.'])/u', $held));
        if (PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames)) {
            $this->assertSame(1, preg_match('/[\p{CWCM}\p{CWCF}]/u', $held));
            $this->assertSame(0, preg_match('/[\p{CWCM}\p{CWCF}]/u', $leftOut));
        }
    }

    /**
     * A character read with no option is itself, and the ASCII options
     * change what a type or a POSIX class holds, never a character: neither
     * is worth a scan of every character there is.
     */
    #[Test]
    #[DataProvider('providePlainCharacters')]
    public function test_plain_characters_are_read_without_a_scan_of_every_character(string $atom, string $modifiers): void
    {
        // An engine older than 10.43 has no ASCII option, and reads the
        // characters alike without.
        $written = PcreTarget::runtime()->supports(PcreFeature::AsciiOptions) ? $modifiers : str_replace(['aD', 'aP', 'a'], '', $modifiers);
        $matched = '';
        foreach (mb_str_split(self::everyCharacter(), 16384, 'UTF-8') as $block) {
            $this->assertNotFalse(preg_match_all('/(?'.$written.':'.$atom.')++/u', $block, $runs), 'Oracle: '.preg_last_error_msg());
            $matched .= implode('', $runs[0]);
        }

        // One scan says which characters may have another case.
        $this->assertSame([[0xC9, 0xC9], [0xE9, 0xE9]], ClassSetProvider::query('\x{E9}', true, 'i')?->ranges);
        $provider = new \ReflectionClass(ClassSetProvider::class);
        $provider->setStaticPropertyValue('unicodeSubject', null);

        $set = ClassSetProvider::query($atom, true, $modifiers);

        $this->assertSame('null', get_debug_type($provider->getStaticPropertyValue('unicodeSubject')), 'Every character was written, to be scanned.');
        $this->assertInstanceOf(CharSet::class, $set);
        $this->assertSame([mb_strlen($matched, 'UTF-8'), md5($matched)], [mb_strlen(self::textOf($set), 'UTF-8'), md5(self::textOf($set))]);
    }

    /**
     * @return iterable<string, array{atom: string, modifiers: string}>
     */
    public static function providePlainCharacters(): iterable
    {
        yield 'a letter' => ['atom' => '\x{E8}', 'modifiers' => ''];
        yield 'a letter written as itself' => ['atom' => 'è', 'modifiers' => ''];
        yield 'an ASCII letter' => ['atom' => '\x{6B}', 'modifiers' => ''];
        yield 'the last character before the surrogates' => ['atom' => '\x{D7FF}', 'modifiers' => ''];
        yield 'the first one after them' => ['atom' => '\x{E000}', 'modifiers' => ''];
        yield 'the last code point' => ['atom' => '\x{10FFFF}', 'modifiers' => ''];
        yield 'a letter under an ASCII option' => ['atom' => '\x{E8}', 'modifiers' => 'aD'];
        yield 'a class under an ASCII option' => ['atom' => '[èa-f]', 'modifiers' => 'aD'];
        yield 'a caseless class under an ASCII option' => ['atom' => '[èk]', 'modifiers' => 'iaD'];
        yield 'a caseless class under every ASCII option' => ['atom' => '[\x{100}-\x{17F}]', 'modifiers' => 'ia'];
        yield 'a negated class under two ASCII options' => ['atom' => '[^èk]', 'modifiers' => 'iaDaP'];
    }

    /**
     * The ASCII options do bear on a class that holds a type or a POSIX
     * class: it is read under them, beside whatever characters.
     */
    #[Test]
    public function test_an_ascii_option_still_bears_on_a_type_beside_characters(): void
    {
        $this->requiresCompile('/(?aD:[è\d])/u');
        $this->assertSame([0, 1], [preg_match('/^(?aD:[è\d])$/u', "\u{660}"), preg_match('/^[è\d]$/u', "\u{660}")]);
        $this->assertSame([0, 1], [preg_match('/^(?aP:[è[:digit:]])$/u', "\u{660}"), preg_match('/^[è[:digit:]]$/u', "\u{660}")]);

        foreach (['[è\d]' => 'aD', '[è[:digit:]]' => 'aP'] as $atom => $option) {
            $this->assertSame([[0x30, 0x39], [0xE8, 0xE8]], ClassSetProvider::query($atom, true, $option)?->ranges);
            $this->assertTrue(ClassSetProvider::query($atom, true, '')?->contains(0x660));
        }
    }

    /**
     * On its interpreter, PCRE2 10.46 to 10.50 takes every character below
     * U+0100 for some caseless classes that hold none: "a" for
     * "[\x{100}\x{3F4}-\x{520}]", and for neither of the two members read
     * alone. The set is the one of the members, as the JIT reads the class.
     */
    #[Test]
    #[DataProvider('provideClassesPastLatin1')]
    public function test_a_class_past_latin1_holds_what_its_members_hold_without_the_jit(string $class, string $members): void
    {
        $matched = '';
        foreach (mb_str_split(self::everyCharacter(), 16384, 'UTF-8') as $block) {
            $this->assertNotFalse(preg_match_all('/(*NO_JIT)(?i:'.$members.')/u', $block, $found), 'Oracle: '.preg_last_error_msg());
            $matched .= implode('', $found[0]);
        }
        $this->assertStringNotContainsString('a', $matched, 'Oracle');
        if (self::runsTheJit()) {
            $onTheJit = '';
            foreach (mb_str_split(self::everyCharacter(), 16384, 'UTF-8') as $block) {
                $this->assertNotFalse(preg_match_all('/(?i:'.$class.')/u', $block, $found), 'Oracle: '.preg_last_error_msg());
                $onTheJit .= implode('', $found[0]);
            }
            $this->assertSame(self::rangesOf($matched), self::rangesOf($onTheJit), 'Oracle: the JIT reads the class as its members.');
        }

        $provider = new \ReflectionClass(ClassSetProvider::class);
        $provider->setStaticPropertyValue('jit', false);

        try {
            $set = ClassSetProvider::query($class, true, 'i');
        } finally {
            $provider->setStaticPropertyValue('jit', true);
        }

        $this->assertInstanceOf(CharSet::class, $set);
        $this->assertSame(self::rangesOf($matched), self::rangesOf(self::textOf($set)));
    }

    /**
     * "(*NO_JIT)" leaves the pattern to the interpreter: the set is then what
     * that one matches, on every release. "(*NO_START_OPT)" stands for a
     * class with something before it: at the start of a pattern, the study
     * of its first bytes hides some of what the interpreter would match.
     */
    #[Test]
    #[DataProvider('provideClassesPastLatin1')]
    public function test_a_class_past_latin1_behind_no_jit_holds_what_the_interpreter_matches(string $class, string $members): void
    {
        foreach ([$class, '[^'.substr($class, 1)] as $atom) {
            $matched = '';
            foreach (mb_str_split(self::everyCharacter(), 16384, 'UTF-8') as $block) {
                $this->assertNotFalse(preg_match_all('/(*NO_JIT)(*NO_START_OPT)(?i:'.$atom.')/u', $block, $found), 'Oracle: '.preg_last_error_msg());
                $matched .= implode('', $found[0]);
            }

            $set = ClassSetProvider::query($atom, true, 'i', '(*NO_JIT)');
            $this->assertInstanceOf(CharSet::class, $set, $members);
            $this->assertSame(self::rangesOf($matched), self::rangesOf(self::textOf($set)), $atom);
        }
    }

    /**
     * @return iterable<string, array{class: string, members: string}>
     */
    public static function provideClassesPastLatin1(): iterable
    {
        yield 'a letter and a range' => ['class' => '[\x{100}\x{3F4}-\x{520}]', 'members' => '\x{100}|[\x{3F4}-\x{520}]'];
        yield 'two ranges' => ['class' => '[\x{101}-\x{102}\x{243}-\x{36F}]', 'members' => '[\x{101}-\x{102}]|[\x{243}-\x{36F}]'];
        yield 'three letters and a range' => ['class' => '[\x{101}\x{10C1}\x{41E}-\x{485}\x{AB8D}]', 'members' => '\x{101}|\x{10C1}|[\x{41E}-\x{485}]|\x{AB8D}'];
        yield 'a class with an ASCII digit too' => ['class' => '[0\x{100}\x{3F4}-\x{520}]', 'members' => '0|\x{100}|[\x{3F4}-\x{520}]'];
    }

    /**
     * What the engine folds a character with is kept for the start options
     * it was asked under and no other. Each atom is asked for twice, in two
     * spellings: the second time its cases are kept, and not its set.
     */
    #[Test]
    public function test_the_cases_of_a_character_are_kept_for_each_start_option(): void
    {
        $this->requiresCompile('/(*TURKISH_CASING)i/iu');
        $this->requiresCompile('/(*CASELESS_RESTRICT)i/iu');
        $subject = "IKik\u{C9}\u{E9}\u{130}\u{131}\u{212A}";
        $read = [
            '' => ['69' => 'Ii', '6B' => "Kk\u{212A}", '130' => "\u{130}", '131' => "\u{131}", '212A' => "Kk\u{212A}"],
            '(*TURKISH_CASING)' => ['69' => "i\u{130}", '6B' => "Kk\u{212A}", '130' => "i\u{130}", '131' => "I\u{131}", '212A' => "Kk\u{212A}"],
            '(*CASELESS_RESTRICT)' => ['69' => 'Ii', '6B' => 'Kk', '130' => "\u{130}", '131' => "\u{131}", '212A' => "\u{212A}"],
        ];
        foreach (['\x{%s}', '[\x{%s}]', '[\x{E9}\x{%s}]', '[\x{%s}\x{E9}]'] as $spelling) {
            foreach ($read as $startVerbs => $cases) {
                foreach ($cases as $letter => $expected) {
                    $atom = \sprintf($spelling, $letter);
                    $expected = str_contains($spelling, 'E9') ? self::textOf(CharSet::fromRanges(array_map(static fn (string $character): array => [mb_ord($character, 'UTF-8'), mb_ord($character, 'UTF-8')], [...mb_str_split($expected, 1, 'UTF-8'), "\u{C9}", "\u{E9}"]))) : $expected;
                    preg_match_all('/'.$startVerbs.$atom.'/iu', $subject, $found);
                    $this->assertSame($expected, implode('', $found[0]), 'Oracle: '.$startVerbs.$atom);

                    $set = ClassSetProvider::query($atom, true, 'i', $startVerbs);
                    $this->assertInstanceOf(CharSet::class, $set, $startVerbs.$atom);
                    $this->assertSame($expected, self::textOf($set), $startVerbs.$atom);
                }
            }
        }
    }

    /**
     * A class behind a start option is read from its members, as any other:
     * one scan says which characters may have another case, and none reads
     * the class.
     */
    #[Test]
    #[DataProvider('provideStartOptions')]
    public function test_a_class_behind_a_start_option_is_read_without_a_scan_of_every_character(string $startVerbs, bool $unicodeFlag): void
    {
        $this->requiresCompile('/'.$startVerbs.'k/'.($unicodeFlag ? 'u' : ''));
        $this->assertSame([[0xC9, 0xC9], [0xE9, 0xE9]], ClassSetProvider::query('\x{E9}', true, 'i')?->ranges);
        $provider = new \ReflectionClass(ClassSetProvider::class);
        foreach (['[\x{E9}i-l0]', '[^\x{17F}\x{3B8}-\x{3BA}s]', '[\x{100}-\x{17F}\x{2160}]'] as $atom) {
            $matched = '';
            foreach (mb_str_split(self::everyCharacter(), 16384, 'UTF-8') as $block) {
                $this->assertNotFalse(preg_match_all('/'.$startVerbs.'(?i:'.$atom.')++/'.($unicodeFlag ? 'u' : ''), $block, $found), 'Oracle: '.preg_last_error_msg());
                $matched .= implode('', $found[0]);
            }

            $provider->setStaticPropertyValue('unicodeSubject', null);
            $set = ClassSetProvider::query($atom, true, 'i', $startVerbs, $unicodeFlag);

            $this->assertSame('null', get_debug_type($provider->getStaticPropertyValue('unicodeSubject')), 'Every character was written, to be scanned for '.$atom);
            $this->assertInstanceOf(CharSet::class, $set, $atom);
            $this->assertSame([mb_strlen($matched, 'UTF-8'), md5($matched)], [mb_strlen(self::textOf($set), 'UTF-8'), md5(self::textOf($set))], $atom);
        }
    }

    /**
     * @return iterable<string, array{startVerbs: string, unicodeFlag: bool}>
     */
    public static function provideStartOptions(): iterable
    {
        foreach (array_keys(StartOptions::NAMES) as $name) {
            $option = '(*'.$name.(str_starts_with($name, 'LIMIT_') ? '=1000000' : '').')';
            yield $option.' under u' => ['startVerbs' => $option, 'unicodeFlag' => true];
            yield $option.' under (*UTF)' => ['startVerbs' => \in_array($name, ['UTF', 'UTF8'], true) ? $option : '(*UTF)'.$option, 'unicodeFlag' => false];
        }

        yield 'three options' => ['startVerbs' => '(*UTF)(*UCP)(*ANYCRLF)', 'unicodeFlag' => false];
    }

    /**
     * One engine question for the class, and one answer kept: each letter
     * kept its own, and a thousand of them emptied the cache of the rest.
     */
    #[Test]
    public function test_a_caseless_class_keeps_one_answer(): void
    {
        $this->assertSame(1, preg_match('/^(?i:[éàk]){6}$/u', "ÉéÀàK\u{212A}"));

        $this->assertSame([[0x4B, 0x4B], [0x6B, 0x6B], [0xC0, 0xC0], [0xC9, 0xC9], [0xE0, 0xE0], [0xE9, 0xE9], [0x212A, 0x212A]], ClassSetProvider::query('[éàk]', true, 'i')?->ranges);

        $kept = (new \ReflectionClass(ClassSetProvider::class))->getStaticPropertyValue('sets');
        $this->assertIsArray($kept);
        $this->assertSame(['u|i:[éàk]'], array_keys($kept));
    }

    /**
     * Two hundred letters cost what one scan of every character costs, and
     * little more: each cost a scan of its own.
     */
    #[Test]
    public function test_a_wide_caseless_class_costs_about_one_scan(): void
    {
        $class = self::classOfLetters(200);
        $this->assertSame(1, preg_match('/^(?i:'.$class.')+$/u', "\u{100}\u{101}\u{103}\u{102}"));
        $this->assertTrue(ClassSetProvider::query($class, true, 'i')?->contains(0x101));

        $times = CpuClock::leastInTurn([
            'one scan' => static function (): void {
                StaticCaches::clear();
                ClassSetProvider::query('\p{Han}', true, '');
            },
            'the class' => static function () use ($class): void {
                StaticCaches::clear();
                ClassSetProvider::query($class, true, 'i');
            },
        ]);

        $this->assertGreaterThan(0.0003, $times['one scan']);
        $this->assertLessThan(8.0, $times['the class'] / $times['one scan'], \sprintf('One scan: %.1f ms; the class: %.1f ms.', 1000 * $times['one scan'], 1000 * $times['the class']));
    }

    /**
     * The members are joined once, not one by one to all the ones before.
     */
    #[Test]
    public function test_a_class_is_read_in_time_linear_in_its_members(): void
    {
        $short = self::classOfLetters(500);
        $long = self::classOfLetters(8000);
        $this->assertSame([1, 0], [preg_match('/'.$long.'/u', "\u{100}"), preg_match('/'.$long.'/u', "\u{101}")]);
        $this->assertCount(8000, ClassSetProvider::query($long, true, '')->ranges ?? []);

        $read = static fn (string $class): \Closure => static function () use ($class): void {
            StaticCaches::clear();
            ClassSetProvider::query($class, true, '');
        };
        $times = CpuClock::leastInTurn(['short' => $read($short), 'long' => $read($long)]);

        $this->assertGreaterThan(0.0003, $times['short']);
        $this->assertLessThan(64.0, $times['long'] / $times['short'], \sprintf('500 letters: %.1f ms; 8000 letters: %.1f ms.', 1000 * $times['short'], 1000 * $times['long']));
    }

    /**
     * A class of letters and other characters three code points apart from
     * U+0100 on, the surrogates left out.
     */
    private static function classOfLetters(int $count): string
    {
        $members = '';
        for ($index = 0; $index < $count; $index++) {
            $codePoint = 0x100 + 3 * $index;
            $members .= mb_chr($codePoint < 0xD800 ? $codePoint : $codePoint + 0x800, 'UTF-8');
        }

        return '['.$members.']';
    }

    /**
     * The characters of a text in order, as the ranges a class writes them
     * with.
     */
    private static function rangesOf(string $text): string
    {
        $ranges = '';
        $from = $to = null;
        foreach (mb_str_split($text, 4096, 'UTF-8') as $block) {
            foreach (mb_str_split($block, 1, 'UTF-8') as $character) {
                $codePoint = mb_ord($character, 'UTF-8');
                if (null !== $from && $codePoint !== $to + 1) {
                    $ranges .= \sprintf('\x{%X}-\x{%X}', $from, $to);
                    $from = null;
                }

                $from ??= $codePoint;
                $to = $codePoint;
            }
        }

        return $ranges.(null === $from ? '' : \sprintf('\x{%X}-\x{%X}', $from, $to));
    }

    private static function everyCharacter(): string
    {
        return self::textOf(CharSet::universe(true));
    }

    private static function textOf(CharSet $set): string
    {
        $text = '';
        foreach ($set->ranges as [$from, $to]) {
            for ($start = $from; $start <= $to; $start += 0x10000) {
                $text .= mb_convert_encoding(pack('N*', ...range($start, min($start + 0xFFFF, $to))), 'UTF-8', 'UTF-32BE');
            }
        }

        return $text;
    }
}
