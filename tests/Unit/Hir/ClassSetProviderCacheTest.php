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
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\ProbeDelimiters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the class scan keeps for the process: a probe PCRE refuses, or an
 * atom that leaves no delimiter free, is answered once and for all; a scan
 * the engine gave up on under its limits is not, the next query scans
 * again.
 *
 * Whether the engine is asked is seen through the raise of the limits: with
 * the caller's backtrack limit below the floor, each library regex run
 * outside a window asks for the raise first. The work runs in a closure
 * that sets everything back before any assertion: PHPUnit runs regexes of
 * its own while it reports.
 */
final class ClassSetProviderCacheTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

    /**
     * @var array<string, string|false>
     */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['pcre.backtrack_limit', 'pcre.recursion_limit'] as $key) {
            $this->saved[$key] = ini_get($key);
        }
        StaticCaches::clear();
        // A command or a plugin run earlier in this process may have left the
        // answers kept on disk, where another process wrote them: these
        // tests ask the engine.
        ClassSetProvider::persistIn(null);
        LibraryPcre::useIniSetter(null);
        self::useJit(true);
    }

    protected function tearDown(): void
    {
        LibraryPcre::useIniSetter(null);
        self::useJit(true);
        foreach ($this->saved as $key => $value) {
            if (false !== $value) {
                ini_set($key, $value);
            }
        }
        StaticCaches::clear();
    }

    /**
     * Under a backtrack limit of 2, the raise refused, the probe "\h"
     * gives up on the first block (the probe is asked to run without the
     * JIT, whose count of the limit no small pattern reaches, so the limit
     * bites whatever ran before). Nothing is kept: the second query
     * asks the engine again, and once the limit is back the third one gets
     * the set. A character, or a class of characters and ranges, needs no
     * probe at all: it is read as written.
     */
    #[Test]
    public function test_query_scans_again_after_the_engine_gave_up(): void
    {
        $this->assertSame([1, 0], [preg_match('/^\h{4}$/u', "\t \u{A0}\u{3000}"), preg_match('/\h/u', "a\n\v\u{200B}")]);
        self::useJit(false);
        $raises = 0;
        $work = static function () use (&$raises): array {
            LibraryPcre::useIniSetter(static function () use (&$raises): bool {
                $raises++;

                return false;
            });

            $first = ClassSetProvider::query('\h', true, '');
            $askedFirst = $raises;
            $second = ClassSetProvider::query('\h', true, '');

            return [$first, $askedFirst, $second, $raises - $askedFirst];
        };
        [$first, $askedFirst, $second, $askedSecond] = self::underBacktrackLimit('2', $work);
        $third = ClassSetProvider::query('\h', true, '');

        $this->assertNull($first);
        $this->assertGreaterThan(0, $askedFirst);
        $this->assertNull($second);
        $this->assertGreaterThan(0, $askedSecond, 'The failed scan was kept: the engine was not asked again.');
        $this->assertInstanceOf(CharSet::class, $third);
        $this->assertSame([[0x09, 0x09], [0x20, 0x20], [0xA0, 0xA0], [0x1680, 0x1680], [0x180E, 0x180E], [0x2000, 0x200A], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000]], $third->ranges);
        $this->assertSame([[0x61, 0x61]], ClassSetProvider::query('\x{61}', true, '')?->ranges);
        $this->assertSame([[0x61, 0x7A]], ClassSetProvider::query('[a-z]', true, '')?->ranges);
    }

    /**
     * The other cases of the characters of a class are asked of the engine:
     * a scan it gave up on under its limits leaves the class unread, and
     * nothing is kept.
     */
    #[Test]
    #[DataProvider('provideCaselessClasses')]
    public function test_a_caseless_class_is_not_kept_when_a_member_scan_gave_up(string $atom): void
    {
        self::useJit(false);
        $work = static function () use ($atom): ?CharSet {
            LibraryPcre::useIniSetter(static fn (): bool => false);

            return ClassSetProvider::query($atom, true, 'i');
        };

        $this->assertNull(self::underBacktrackLimit('2', $work));
        $this->assertInstanceOf(CharSet::class, ClassSetProvider::query($atom, true, 'i'));
    }

    /**
     * The same where the characters that may have another case are known
     * and the class is parsed already, its answers gone from full caches:
     * the question of its other cases is what the engine gives up on.
     */
    #[Test]
    #[DataProvider('provideCaselessClasses')]
    public function test_a_caseless_class_is_not_kept_when_the_question_of_its_cases_gave_up(string $atom): void
    {
        self::useJit(false);
        $provider = new \ReflectionClass(ClassSetProvider::class);
        $matched = array_values(array_filter(range(0, 0x2FFF), static fn (int $codePoint): bool => 1 === preg_match('/^(?i:'.$atom.')$/uD', (string) mb_chr($codePoint, 'UTF-8'))));
        $expected = ClassSetProvider::query($atom, true, 'i');
        $this->assertInstanceOf(CharSet::class, $expected);
        $this->assertSame($matched, array_values(array_filter(range(0, 0x2FFF), $expected->contains(...))));

        // Read once before the limit, the class is kept by the parser: its
        // regexes would give up too where the JIT does not run them.
        $composes = new \ReflectionMethod(ClassSetProvider::class, 'composed');
        $this->assertSame(str_starts_with($atom, '['), $composes->invoke(null, $atom, true, '', '', true, 'C') instanceof CharSet);
        $provider->setStaticPropertyValue('sets', []);
        $provider->setStaticPropertyValue('cases', []);

        $work = static function () use ($atom, $composes): array {
            LibraryPcre::useIniSetter(static fn (): bool => false);

            return [ClassSetProvider::query($atom, true, 'i'), $composes->invoke(null, $atom, true, '', '', true, 'C') instanceof CharSet];
        };
        [$set, $parsed] = self::underBacktrackLimit('2', $work);

        $this->assertNull($set);
        $this->assertSame(str_starts_with($atom, '['), $parsed, 'The class was not read from the parser.');
        $this->assertSame([], $provider->getStaticPropertyValue('sets'));
        $this->assertSame([], $provider->getStaticPropertyValue('cases'));
        $this->assertSame($expected->ranges, ClassSetProvider::query($atom, true, 'i')?->ranges);
    }

    /**
     * @return iterable<string, array{atom: string}>
     */
    public static function provideCaselessClasses(): iterable
    {
        yield 'a character past ASCII' => ['atom' => "[\u{E9}a]"];
        yield 'a character past ASCII, no class' => ['atom' => '\x{E9}'];
        yield 'an ASCII range holding k' => ['atom' => '[j-l_]'];
    }

    /**
     * The same for a letter of ASCII read alone whose case the tables of the
     * locale do not settle: the engine is asked, and gives up. The scan of
     * every character, which the JIT finishes, does not take its place: it
     * would read the letter under the locale of the process, where the
     * paths may differ under the one named.
     */
    #[Test]
    #[DataProvider('provideFormsOfALetterAlone')]
    public function test_a_letter_is_not_kept_when_the_question_of_it_gave_up(string $atom): void
    {
        $locale = 'tr_TR.ISO8859-9';
        $this->assertNotContains($this->requiresLocale($locale, $atom)->settledOtherCase(0x69), [0x49, 0x69]);
        $provider = new \ReflectionClass(ClassSetProvider::class);
        $expected = ClassSetProvider::query($atom, true, 'i', locale: $locale);
        $provider->setStaticPropertyValue('sets', []);

        [$matched, $error, $set] = self::underBacktrackLimit('2', static function () use ($atom, $locale): array {
            LibraryPcre::useIniSetter(static fn (): bool => false);

            return [preg_match_all('/(*NO_JIT)(?i:'.$atom.')++/u', 'xix'), preg_last_error(), ClassSetProvider::query($atom, true, 'i', locale: $locale)];
        });

        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], [$matched, $error], 'Oracle: the interpreter gives up.');
        $this->assertNull($set);
        $this->assertSame([], $provider->getStaticPropertyValue('sets'));
        $this->assertSame($expected?->ranges, ClassSetProvider::query($atom, true, 'i', locale: $locale)?->ranges);
        $this->assertNotSame([], $provider->getStaticPropertyValue('sets'));
    }

    /**
     * @return iterable<string, array{atom: string}>
     */
    public static function provideFormsOfALetterAlone(): iterable
    {
        yield 'the letter' => ['atom' => '\x{69}'];
        yield 'a class of it' => ['atom' => '[i]'];
        yield 'the class negated' => ['atom' => '[^i]'];
        yield 'the letter by two digits, which is scanned' => ['atom' => '\x69'];
    }

    /**
     * A kept answer is found under a locale about as fast as under C: which
     * tables decide the letters of ASCII is worked out once for the locale,
     * and not by its 26 pairs at each query. Under tables that pair them
     * all, as fr_FR.UTF-8 has them, a query took 5 to 7 times the one under
     * C, and takes 1.1 times.
     */
    #[Test]
    public function test_a_kept_answer_is_found_as_fast_whatever_the_locale(): void
    {
        $cases = implode('', array_map(static fn (int $byte): string => \chr(match (true) {
            $byte >= 0x41 && $byte <= 0x5A => $byte + 0x20,
            $byte >= 0x61 && $byte <= 0x7A => $byte - 0x20,
            default => $byte,
        }), range(0x00, 0xFF)));
        CharacterTables::useTables('every.PAIR', $cases);
        $this->assertSame(1, preg_match('/^(?i:[ab]){4}$/u', 'aAbB'));

        $asked = static fn (string $locale): \Closure => static function () use ($locale): void {
            for ($time = 0; $time < 2000; $time++) {
                ClassSetProvider::query('[ab]', true, 'i', locale: $locale);
            }
        };
        $this->assertSame([[0x41, 0x42], [0x61, 0x62]], ClassSetProvider::query('[ab]', true, 'i', locale: 'every.PAIR')?->ranges);
        $least = CpuClock::leastInTurn(['C' => $asked('C'), 'every.PAIR' => $asked('every.PAIR')]);

        $this->assertLessThan(2.0, $least['every.PAIR'] / $least['C']);
    }

    /**
     * PCRE2 refuses a number no character has. The engine PHP 7.4 bundles
     * reads it as its text, "x{110000}", and in a class as the characters of
     * that text: it is asked as written, never as a member of a class.
     */
    #[Test]
    #[DataProvider('provideNumbersOfNoCharacter')]
    public function test_a_number_of_no_character_is_asked_as_written_alone(string $atom): void
    {
        $this->assertFalse(@preg_match('/(?i:'.$atom.')/u', ''));
        $this->assertSame(\PREG_INTERNAL_ERROR, preg_last_error());

        $questions = static fn (string $modifiers): int => self::underBacktrackLimit('2', static function () use ($atom, $modifiers): int {
            StaticCaches::clear();
            $raises = 0;
            LibraryPcre::useIniSetter(static function (string $key, string $value) use (&$raises): string|false {
                $raises++;

                return ini_set($key, $value);
            });
            ClassSetProvider::query($atom, true, $modifiers);

            return $raises;
        });
        // Under C itself: that C.UTF-8 reads as C is one more question.
        $previous = setlocale(\LC_CTYPE, '0');

        try {
            setlocale(\LC_CTYPE, 'C');
            $caseSensitive = $questions('');
            $caseless = $questions('i');
        } finally {
            setlocale(\LC_CTYPE, false === $previous ? 'C' : $previous);
        }

        $this->assertGreaterThan(0, $caseSensitive);
        $this->assertSame($caseSensitive, $caseless);
    }

    /**
     * @return iterable<string, array{atom: string}>
     */
    public static function provideNumbersOfNoCharacter(): iterable
    {
        yield 'a surrogate' => ['atom' => '\x{D800}'];
        yield 'past the last code point' => ['atom' => '\x{110000}'];
    }

    /**
     * What the engine folds a character with is asked once: a class that
     * writes it again beside other letters of ASCII costs no question more
     * than a class of letters whose other case needs none. A class holding
     * a k or an s is the common one, "[a-z]" under iu.
     */
    #[Test]
    #[DataProvider('provideClassesOfKnownCases')]
    public function test_the_other_cases_already_asked_are_not_asked_again(string $first, string $second, string $subject): void
    {
        $this->assertSame(1, preg_match('/^(?i:'.$second.')++$/u', $subject));

        $questions = static function (string $first, string $second): int {
            StaticCaches::clear();

            return self::underBacktrackLimit('2', static function () use ($first, $second): int {
                $raises = 0;
                LibraryPcre::useIniSetter(static function (string $key, string $value) use (&$raises): string|false {
                    $raises++;

                    return ini_set($key, $value);
                });
                // The first class read makes the parser, whatever is asked.
                ClassSetProvider::query('[xyz]', true, 'i');
                ClassSetProvider::query($first, true, 'i');
                $before = $raises;
                ClassSetProvider::query($second, true, 'i');

                return $raises - $before;
            });
        };
        $ofNoQuestion = $questions('[jab]', '[jcd]');
        $asked = $questions($first, $second);
        $matched = ClassSetProvider::query($second, true, 'i');

        $this->assertGreaterThan(0, $ofNoQuestion, 'The class is read by regexes of the library, which are counted.');
        $this->assertSame($ofNoQuestion, $asked);
        $this->assertInstanceOf(CharSet::class, $matched);
        foreach (mb_str_split($subject, 1, 'UTF-8') as $character) {
            $this->assertTrue($matched->contains(mb_ord($character, 'UTF-8')), $character);
        }
    }

    /**
     * @return iterable<string, array{first: string, second: string, subject: string}>
     */
    public static function provideClassesOfKnownCases(): iterable
    {
        yield 'a k' => ['first' => '[kab]', 'second' => '[kcd]', 'subject' => "kK\u{212A}cD"];
        yield 'a capital K' => ['first' => '[kab]', 'second' => '[Kcd]', 'subject' => "kK\u{212A}cD"];
        yield 'an s' => ['first' => '[sab]', 'second' => '[scd]', 'subject' => "sS\u{17F}cD"];
        yield 'a k and an s' => ['first' => '[ksb]', 'second' => '[a-z]', 'subject' => "kK\u{212A}sS\u{17F}zA"];
        yield 'a k alone' => ['first' => '\x{6B}', 'second' => '[kcd]', 'subject' => "kK\u{212A}cD"];
        yield 'a letter past ASCII' => ['first' => '[éab]', 'second' => '[écd]', 'subject' => 'éÉcD'];
        yield 'a letter past ASCII, negated' => ['first' => '[éab]', 'second' => '[^écd]', 'subject' => 'aèÈ'];
        yield 'letters past ASCII beside a k' => ['first' => '[kéàab]', 'second' => '[kéà]', 'subject' => "éÉàÀkK\u{212A}"];
        yield 'letters past ASCII in another order' => ['first' => '[aéà]', 'second' => '[àbé]', 'subject' => 'éÉàÀbB'];
    }

    /**
     * An atom PCRE refuses to compile: the first query asks the engine, the
     * second does not, and the warning the engine raises reaches no handler
     * and is not left as PHP's last error.
     */
    #[Test]
    #[DataProvider('provideRefusedAtoms')]
    public function test_query_keeps_a_probe_pcre_refuses(string $atom): void
    {
        $this->assertFalse(@preg_match('/'.$atom.'/u', ''), 'Oracle: PCRE refuses the atom.');

        $raises = 0;
        $work = static function () use ($atom, &$raises): array {
            LibraryPcre::useIniSetter(static function (string $key, string $value) use (&$raises): string|false {
                $raises++;

                return ini_set($key, $value);
            });

            // The oracle above left its own warning there.
            error_clear_last();
            $first = ClassSetProvider::query($atom, true, '');
            $askedFirst = $raises;
            $second = ClassSetProvider::query($atom, true, '');

            return [$first, $askedFirst, $second, $raises - $askedFirst, error_get_last()];
        };
        [$first, $askedFirst, $second, $askedSecond, $lastError] = self::underBacktrackLimit('2', $work);

        $this->assertNull($first);
        $this->assertGreaterThan(0, $askedFirst);
        $this->assertNull($second);
        $this->assertSame(0, $askedSecond, 'The refusal was not kept: the engine was asked again.');
        $this->assertNull($lastError, 'The refused probe left a warning behind.');
    }

    /**
     * @return iterable<string, array{atom: string}>
     */
    public static function provideRefusedAtoms(): iterable
    {
        yield 'range out of order' => ['atom' => '[z-a]'];
        yield 'unknown POSIX class' => ['atom' => '[[:foo:]]'];
        yield 'unknown property' => ['atom' => '\\p{Nope}'];
    }

    /**
     * A class holding the usual delimiters is probed with another one: its
     * members are the set PCRE gives.
     */
    #[Test]
    public function test_query_answers_for_an_atom_holding_the_usual_delimiters(): void
    {
        $atom = "[/#~%!@;\x01]";
        $members = ['/', '#', '~', '%', '!', '@', ';', "\x01"];
        foreach ($members as $member) {
            $this->assertSame(1, preg_match('{'.$atom.'}', $member), 'Oracle: '.bin2hex($member));
        }
        $this->assertSame(0, preg_match('{'.$atom.'}', 'a'));

        $set = ClassSetProvider::query($atom, false, '');

        $this->assertInstanceOf(CharSet::class, $set);
        $expected = CharSet::empty();
        foreach ($members as $member) {
            $expected = $expected->union(CharSet::single(\ord($member)));
        }
        $this->assertSame($expected->key(), $set->key());
    }

    /**
     * Every delimiter the probe can use stands in the atom, a class PCRE
     * reads well with brace delimiters: no probe can be written, the engine
     * is never asked, and the answer is null.
     */
    #[Test]
    public function test_query_answers_null_for_an_atom_holding_every_delimiter(): void
    {
        $atom = ProbeDelimiters::classOfEveryOne();
        $this->assertSame(1, preg_match('{'.$atom.'}', "\x01"), 'Oracle: PCRE reads the atom.');
        $this->assertSame(0, preg_match('{'.$atom.'}', 'a'));

        $raises = 0;
        [$first, $second] = self::underBacktrackLimit('2', static function () use ($atom, &$raises): array {
            LibraryPcre::useIniSetter(static function (string $key, string $value) use (&$raises): string|false {
                $raises++;

                return ini_set($key, $value);
            });

            return [ClassSetProvider::query($atom, true, ''), ClassSetProvider::query($atom, true, '')];
        });

        $this->assertNull($first);
        $this->assertNull($second);
        $this->assertSame(0, $raises, 'The engine was asked for an atom no probe can hold.');
    }

    /**
     * "r" travels with the other options of the scope, in any order. Under
     * "r" a caseless "k" stops matching the Kelvin sign U+212A ("/(?i)k/ur"
     * on U+212A: 0; without r: 1). A PCRE2 older than 10.43 refuses "r",
     * and gets the same answer.
     */
    #[Test]
    public function test_query_reads_caseless_restrict_from_the_scope(): void
    {
        $restricted = ClassSetProvider::query('k', true, 'ir');
        $alreadyThere = ClassSetProvider::query('k', true, 'ri');
        $unrestricted = ClassSetProvider::query('k', true, 'i');

        $this->assertInstanceOf(CharSet::class, $unrestricted);
        $this->assertSame(1, preg_match('/(?i)k/u', "\u{212A}"));
        $this->assertTrue($unrestricted->contains(0x212A));

        if (PcreTarget::runtime()->supports(PcreFeature::CaselessRestrictModifier)) {
            // The inline "(?r)" works on every PHP; the /r flag only from 8.4.
            $this->assertSame(0, preg_match('/(?ir)k/u', "\u{212A}"), 'Oracle: r keeps the Kelvin sign out.');
            $this->assertSame(1, preg_match('/(?ir)k/u', 'K'));
        }

        $this->assertInstanceOf(CharSet::class, $restricted);
        $this->assertSame([[0x4B, 0x4B], [0x6B, 0x6B]], $restricted->ranges);
        $this->assertInstanceOf(CharSet::class, $alreadyThere);
        $this->assertSame($restricted->ranges, $alreadyThere->ranges);
    }

    private static function useJit(bool $jit): void
    {
        (new \ReflectionClass(ClassSetProvider::class))->setStaticPropertyValue('jit', $jit);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private static function underBacktrackLimit(string $limit, \Closure $work): mixed
    {
        $saved = (string) ini_get('pcre.backtrack_limit');

        try {
            ini_set('pcre.backtrack_limit', $limit);

            return $work();
        } finally {
            LibraryPcre::useIniSetter(null);
            ini_set('pcre.backtrack_limit', $saved);
        }
    }
}
