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
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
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
     * Under a backtrack limit of 2, the raise refused, the probe "\x{61}"
     * gives up on the first block (the probe is asked to run without the
     * JIT, whose count of the limit no small pattern reaches, so the limit
     * bites whatever ran before). Nothing is kept: the second query
     * asks the engine again, and once the limit is back the third one gets
     * the set. A class of characters and ranges needs no probe at all: it
     * is read from its members.
     */
    #[Test]
    public function test_query_scans_again_after_the_engine_gave_up(): void
    {
        self::useJit(false);
        $raises = 0;
        $work = static function () use (&$raises): array {
            LibraryPcre::useIniSetter(static function () use (&$raises): bool {
                $raises++;

                return false;
            });

            $first = ClassSetProvider::query('\x{61}', true, '');
            $askedFirst = $raises;
            $second = ClassSetProvider::query('\x{61}', true, '');

            return [$first, $askedFirst, $second, $raises - $askedFirst];
        };
        [$first, $askedFirst, $second, $askedSecond] = self::underBacktrackLimit('2', $work);
        $third = ClassSetProvider::query('\x{61}', true, '');

        $this->assertNull($first);
        $this->assertGreaterThan(0, $askedFirst);
        $this->assertNull($second);
        $this->assertGreaterThan(0, $askedSecond, 'The failed scan was kept: the engine was not asked again.');
        $this->assertInstanceOf(CharSet::class, $third);
        $this->assertSame([[0x61, 0x61]], $third->ranges);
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
     * and the class is parsed already, its answer gone from a full cache:
     * the question of its other cases is what the engine gives up on.
     */
    #[Test]
    #[DataProvider('provideCaselessClasses')]
    public function test_a_caseless_class_is_not_kept_when_the_question_of_its_cases_gave_up(string $atom): void
    {
        self::useJit(false);
        $provider = new \ReflectionClass(ClassSetProvider::class);
        $expected = ClassSetProvider::query($atom, true, 'i');
        $this->assertInstanceOf(CharSet::class, $expected);
        $provider->setStaticPropertyValue('sets', []);

        $composes = new \ReflectionMethod(ClassSetProvider::class, 'composed');
        $work = static function () use ($atom, $composes): array {
            LibraryPcre::useIniSetter(static fn (): bool => false);

            return [ClassSetProvider::query($atom, true, 'i'), $composes->invoke(null, $atom, '', '', true) instanceof CharSet];
        };
        [$set, $parsed] = self::underBacktrackLimit('2', $work);

        $this->assertNull($set);
        $this->assertSame(str_starts_with($atom, '['), $parsed, 'The class was not read from the parser.');
        $this->assertSame([], $provider->getStaticPropertyValue('sets'));
        $this->assertEquals($expected, ClassSetProvider::query($atom, true, 'i'));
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
