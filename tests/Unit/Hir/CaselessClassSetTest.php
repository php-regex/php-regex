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
    public function test_a_caseless_atom_holds_what_the_engine_matches(string $atom, string $startVerbs = '', bool $unicodeFlag = true, string $modifiers = 'i'): void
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
     * @return iterable<string, array{atom: string, startVerbs?: string, unicodeFlag?: bool, modifiers?: string}>
     */
    public static function provideCaselessAtoms(): iterable
    {
        yield 'letters three apart' => ['atom' => self::classOfLetters(50)];
        yield 'letters three apart, negated' => ['atom' => '[^'.substr(self::classOfLetters(50), 1)];
        yield 'letters three apart, none in ASCII, and ASCII ones' => ['atom' => '[a-z0-9_'.substr(self::classOfLetters(50), 1)];
        yield 'ASCII letters alone' => ['atom' => '[aeiou]'];
        yield 'ASCII letters that Unicode folds past ASCII' => ['atom' => '[a-z]'];
        yield 'every ASCII character' => ['atom' => '[\x00-\x7F]'];
        yield 'a range over cased letters and the long s' => ['atom' => '[\x{100}-\x{17F}]'];
        yield 'a range of ideographs' => ['atom' => '[\x{4E00}-\x{9FFF}]'];
        yield 'a range over most characters' => ['atom' => '[\x{80}-\x{10FFFF}]'];
        yield 'a range over most characters, negated' => ['atom' => '[^\x{80}-\x{10FFFF}]'];

        // Characters of three cases or more.
        yield 'the Kelvin sign' => ['atom' => '[\x{212A}]'];
        yield 'the letter k, left out' => ['atom' => '[^k]'];
        yield 'the long s' => ['atom' => "[\u{17F}]"];
        yield 'the small theta, its symbol and two capitals' => ['atom' => '[\x{3B8}]'];
        yield 'the micro sign' => ['atom' => '[\x{B5}]'];
        yield 'the digraphs with a title case' => ['atom' => '[\x{1C5}\x{1CB}]'];
        yield 'the iota below, a mark that folds with a letter' => ['atom' => '[\x{345}]'];

        // The numbers and the symbols that have two.
        yield 'a Roman numeral' => ['atom' => '[\x{2160}\x{2175}]'];
        yield 'a circled letter' => ['atom' => '[\x{24B6}\x{24E9}]'];

        // Past the basic plane, and pairs far apart.
        yield 'Deseret letters' => ['atom' => '[\x{10400}-\x{1040F}]'];
        yield 'Cherokee letters' => ['atom' => '[\x{13A0}\x{AB71}]'];
        yield 'Georgian letters' => ['atom' => '[\x{10D0}\x{1C91}]'];

        // What has no other case stands for itself.
        yield 'letters without case, a private use and an unassigned character' => ['atom' => '[\x{AA}\x{BA}\x{5D0}\x{4E2D}\x{E000}\x{378}\x{10FFFD}]'];
        yield 'digits, punctuation and symbols' => ['atom' => '[\x{D7}\x{F7}\x{660}\x{2014}\x{20AC}\x{1F600}]'];

        // The characters beside other members.
        yield 'letters beside a type' => ['atom' => '[\x{E9}\d]'];
        yield 'letters beside a property' => ['atom' => '[\x{E9}\p{Greek}k]'];
        yield 'letters beside a case property, negated' => ['atom' => '[^\x{E9}\p{Lu}]'];
        yield 'letters beside a POSIX class' => ['atom' => '[\x{E9}[:punct:]]'];

        // One character, no class.
        yield 'one letter' => ['atom' => '\x{E9}'];
        yield 'one letter written as itself' => ['atom' => "\u{DF}"];
        yield 'one letter without case' => ['atom' => '\x{5D0}'];
        yield 'one k' => ['atom' => '\x{6B}'];

        yield 'letters under (*UTF) without UCP' => ['atom' => '[\x{E9}Kz]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false];
        yield 'letters under (*UCP)' => ['atom' => '[\x{E9}K]', 'startVerbs' => '(*UCP)'];
        yield 'the dotted and the dotless i' => ['atom' => '[\x{130}\x{131}]'];
        yield 'the dotted I under (*TURKISH_CASING)' => ['atom' => '[\x{130}]', 'startVerbs' => '(*TURKISH_CASING)'];
        yield 'the letter i under (*TURKISH_CASING)' => ['atom' => '[i]', 'startVerbs' => '(*TURKISH_CASING)'];
        yield 'one I under (*TURKISH_CASING)' => ['atom' => '\x{49}', 'startVerbs' => '(*TURKISH_CASING)'];
        yield 'ASCII and other letters under (*CASELESS_RESTRICT)' => ['atom' => '[ks\x{E9}]', 'startVerbs' => '(*CASELESS_RESTRICT)'];
        yield 'the Kelvin sign under (*CASELESS_RESTRICT)' => ['atom' => '[\x{212A}]', 'startVerbs' => '(*CASELESS_RESTRICT)'];
        yield 'ASCII and other letters under r' => ['atom' => '[ks\x{E9}]', 'modifiers' => 'ir'];
    }

    /**
     * A character PCRE refuses, alone or in a class, has no set: it is not
     * taken for one that stands for itself.
     */
    #[Test]
    #[DataProvider('provideRefusedAtoms')]
    public function test_a_caseless_atom_the_engine_refuses_has_no_set(string $atom, string $startVerbs = ''): void
    {
        $this->assertFalse(@preg_match('/'.$startVerbs.'(?i:'.$atom.')/u', ''));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());

        $this->assertNull(ClassSetProvider::query($atom, true, 'i', $startVerbs));
        $this->assertNull(ClassSetProvider::query($atom, true, 'i', $startVerbs));
    }

    /**
     * @return iterable<string, array{atom: string, startVerbs?: string}>
     */
    public static function provideRefusedAtoms(): iterable
    {
        yield 'a surrogate' => ['atom' => '\x{D800}'];
        yield 'a surrogate in a class' => ['atom' => '[a\x{D800}]'];
        yield 'past the last code point' => ['atom' => '\x{110000}'];
        yield 'past the largest integer' => ['atom' => '\x{10000000000000000}'];
        yield 'past the last code point in a class' => ['atom' => '[a-\x{110000}]'];
        yield 'a range out of order' => ['atom' => '[\x{E9}-\x{E0}]'];
        yield 'a letter after an option that does not exist' => ['atom' => '\x{E9}', 'startVerbs' => '(*NOPE)'];
        yield 'a class after an option that does not exist' => ['atom' => '[\x{E9}]', 'startVerbs' => '(*NOPE)'];
    }

    /**
     * What the class of the characters that may have another case rests on:
     * the engine folds nothing it leaves out with anything it holds, and
     * says of none left out that a change of case changes it. That no two
     * letters it leaves out fold together was run in full on PCRE2 10.39,
     * 10.40, 10.42, 10.44 and 10.50.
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

        $this->assertSame(1, preg_match('/(?i:[\p{Lo}k])/u', $held), 'The question finds an other case where there is one.');
        $this->assertSame(0, preg_match('/(?i:[\p{Lo}\p{Cn}\p{Co}])/u', $held));
        if (PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames)) {
            $this->assertSame(1, preg_match('/[\p{CWCM}\p{CWCF}]/u', $held));
            $this->assertSame(0, preg_match('/[\p{CWCM}\p{CWCF}]/u', $leftOut));
        }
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
