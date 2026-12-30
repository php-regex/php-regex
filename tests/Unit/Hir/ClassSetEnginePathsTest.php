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
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassHir;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\ConcatHir;
use PHPRegex\Parser\Hir\HirTranslator;
use PHPRegex\Parser\Hir\LookHir;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A byte scan answers the set every path of the engine reads, and the
 * set of the target's release.
 *
 * Under another locale's tables without u, the interpreter compares a
 * character matched alone by the small letters of the tables
 * (pcre2_match.c, OP_CHARI), where the JIT and the interpreter's repeat of
 * it take the byte and the other case the tables give it, and PCRE2 reads
 * a class of a byte and that other case as the byte, caseless
 * (pcre2_compile.c). Where the paths read an atom apart, its set is not
 * known: under macOS's tr_TR.ISO8859-9 the dotless i "\xFD" takes "I" on
 * the JIT alone, "I" the dotted capital "\xDD" on the interpreter alone;
 * under el_GR.ISO8859-7 the final sigma "\xF2" takes the capital "\xD3" on
 * the JIT alone.
 *
 * Without UTF, (*UCP) gives a byte above ASCII the case of the character
 * of its value from PCRE2 10.35 alone: before it, the tables give the case
 * of every byte, as without (*UCP), none above ASCII under C, while
 * "\w" still reads Unicode's properties.
 *
 * Engine: PHP 8.4.28 / PCRE2 10.49 on macOS, the JIT in a process of its
 * own, the interpreter with "(*NO_JIT)"; the rows of PCRE2 10.34 on
 * php:7.4.10, with the JIT and without it, under C.
 */
final class ClassSetEnginePathsTest extends TestCase
{
    use InstalledLocales;
    use PcreGates;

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
     * @param list<array{int, int}>|null $ranges the bytes every path takes, null where the paths read the atom apart
     */
    #[Test]
    #[DataProvider('provideAtomsUnderLocaleTables')]
    public function test_an_atom_the_paths_of_the_engine_read_apart_is_not_known(string $atom, string $modifiers, string $locale, ?array $ranges): void
    {
        $this->requiresLocale($locale, $atom);
        $label = addcslashes($atom, "\200..\377").' under '.$locale;

        // Oracle: the bytes the atom takes alone on the interpreter, and
        // repeated, which reads them as the JIT does alone, and alone on
        // the JIT where this PHP has one.
        $alone = '/(*NO_START_OPT)^(?'.$modifiers.':'.$atom.')$/';
        $reads = self::bytesTaken([
            'interpreter' => ['/(*NO_JIT)'.substr($alone, 1), false],
            'repeated' => ['/(*NO_JIT)(*NO_START_OPT)^(?'.$modifiers.':'.$atom.'{2})$/', true],
        ], $locale);
        $onJit = self::bytesTakenOnTheJit($alone, $locale);
        if (null !== $onJit) {
            $reads['jit'] = $onJit;
        }

        $this->assertSame(null !== $ranges, 1 === \count(array_unique(array_map(serialize(...), $reads))), 'Oracle: the paths read '.$label.' alike.');
        if (null !== $ranges) {
            $this->assertSame($ranges, $reads['interpreter'], 'Oracle: '.$label);
        }

        $set = ClassSetProvider::query($atom, false, $modifiers, '', false, $locale);
        $this->assertSame($ranges, $set?->ranges, $label);
    }

    /**
     * @return iterable<string, array{atom: string, modifiers: string, locale: string, ranges: list<array{int, int}>|null}>
     */
    public static function provideAtomsUnderLocaleTables(): iterable
    {
        $turkish = 'tr_TR.ISO8859-9';
        $greek = 'el_GR.ISO8859-7';
        yield 'the dotless i, caseless' => ['atom' => '\x{FD}', 'modifiers' => 'i', 'locale' => $turkish, 'ranges' => null];
        yield 'I, caseless' => ['atom' => '\x{49}', 'modifiers' => 'i', 'locale' => $turkish, 'ranges' => null];
        yield 'a class of the dotless i and I' => ['atom' => '[\xFDI]', 'modifiers' => '', 'locale' => $turkish, 'ranges' => null];
        yield 'a class of i and I' => ['atom' => '[Ii]', 'modifiers' => '', 'locale' => $turkish, 'ranges' => null];
        yield 'the small c with cedilla, caseless' => ['atom' => '\x{E7}', 'modifiers' => 'i', 'locale' => $turkish, 'ranges' => [[0xC7, 0xC7], [0xE7, 0xE7]]];
        yield 'a class of the dotless i and the small s with cedilla' => ['atom' => '[\xFD\xFE]', 'modifiers' => '', 'locale' => $turkish, 'ranges' => [[0xFD, 0xFE]]];
        yield 'the final sigma, caseless' => ['atom' => '\x{F2}', 'modifiers' => 'i', 'locale' => $greek, 'ranges' => null];
        yield 'the small sigma, caseless' => ['atom' => '\x{F3}', 'modifiers' => 'i', 'locale' => $greek, 'ranges' => [[0xD3, 0xD3], [0xF3, 0xF3]]];
        yield 'a small e with acute, caseless' => ['atom' => '\x{E9}', 'modifiers' => 'i', 'locale' => 'fr_FR.ISO8859-1', 'ranges' => [[0xC9, 0xC9], [0xE9, 0xE9]]];
        yield 'a class of three bytes, I and i among them' => ['atom' => '[Iix]', 'modifiers' => '', 'locale' => $turkish, 'ranges' => [[0x49, 0x49], [0x69, 0x69], [0x78, 0x78]]];
        yield 'a class behind a lookahead, read alone' => ['atom' => '(?=[\x80-\xFF])[\xE7a]', 'modifiers' => '', 'locale' => $turkish, 'ranges' => [[0xE7, 0xE7]]];
    }

    /**
     * An atom the engine refuses repeated, which a repeat cannot read as
     * the JIT does, is not known under another locale's tables, and read
     * alone under PCRE2's own: "\b" reads no character, and "\b+" repeats
     * no item.
     */
    #[Test]
    public function test_an_atom_the_engine_refuses_repeated_is_not_known_under_another_locales_tables(): void
    {
        $locale = 'tr_TR.ISO8859-9';
        $this->requiresLocale($locale, 'An atom refused repeated');

        // Oracle: the engine takes "\b" alone and refuses it repeated.
        $this->assertTrue(EngineProbe::compiles('/(?:\b)++/'));
        $this->assertFalse(EngineProbe::compiles('/\b+/'));

        $this->assertNull(ClassSetProvider::query('\b', false, '', '', false, $locale));
        $this->assertSame([], ClassSetProvider::query('\b', false, '', '', false, CharacterTables::BUILT_IN)?->ranges);
    }

    /**
     * @param string|null           $pcre   the release of the target, null for the running one's
     * @param list<array{int, int}> $ranges the bytes the release's engine takes
     */
    #[Test]
    #[DataProvider('provideAtomsUnderUcpByRelease')]
    public function test_under_ucp_a_caseless_byte_takes_the_case_the_release_of_the_target_gives_it(string $atom, string $modifiers, ?string $pcre, array $ranges): void
    {
        $label = $atom.'/'.$modifiers.' under (*UCP) on '.($pcre ?? 'the running release');
        $folds = null === $pcre ? null : (new PcreTarget(\PHP_VERSION_ID, $pcre))->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf);
        // Oracle: the running engine, under C, where it reads (*UCP) as
        // the row's release does.
        if (null === $folds || PcreTarget::runtime()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf) === $folds) {
            $pattern = '/(*UCP)^(?'.$modifiers.':'.$atom.')$/';
            foreach ([$pattern, '/(*NO_JIT)'.substr($pattern, 1)] as $engine) {
                $this->assertSame($ranges, self::bytesTaken(['taken' => [$engine, false]], CharacterTables::BUILT_IN)['taken'], 'Oracle: '.$engine);
            }
        }

        $this->assertSame($ranges, ClassSetProvider::query($atom, false, $modifiers, '(*UCP)', false, CharacterTables::BUILT_IN, $folds)?->ranges, $label);
    }

    /**
     * @return iterable<string, array{atom: string, modifiers: string, pcre: string|null, ranges: list<array{int, int}>}>
     */
    public static function provideAtomsUnderUcpByRelease(): iterable
    {
        $word = [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A], [0xAA, 0xAA], [0xB2, 0xB3], [0xB5, 0xB5], [0xB9, 0xBA], [0xBC, 0xBE], [0xC0, 0xD6], [0xD8, 0xF6], [0xF8, 0xFF]];
        foreach ([
            'a Latin-1 capital' => ['\x{C9}', 'i', [[0xC9, 0xC9]], [[0xC9, 0xC9], [0xE9, 0xE9]]],
            'a class leaving a Latin-1 letter out' => ['[^\x{E9}]', 'i', [[0x00, 0xE8], [0xEA, 0xFF]], [[0x00, 0xC8], [0xCA, 0xE8], [0xEA, 0xFF]]],
            'a range of Latin-1 capitals' => ['[\x{C0}-\x{DE}]', 'i', [[0xC0, 0xDE]], [[0xC0, 0xDE], [0xE0, 0xF6], [0xF8, 0xFE]]],
            'the letter k' => ['\x{6B}', 'i', [[0x4B, 0x4B], [0x6B, 0x6B]], [[0x4B, 0x4B], [0x6B, 0x6B]]],
            'the small y with diaeresis' => ['\x{FF}', 'i', [[0xFF, 0xFF]], [[0xFF, 0xFF]]],
            'a sign' => ['\x{D7}', 'i', [[0xD7, 0xD7]], [[0xD7, 0xD7]]],
            'a range across the bound of ASCII' => ['[\x{7F}-\x{80}]', 'i', [[0x7F, 0x80]], [[0x7F, 0x80]]],
            'a word character or a Latin-1 letter' => ['[\w\x{E9}]', 'i', $word, $word],
            'a Latin-1 capital, case-sensitive' => ['\x{C9}', '', [[0xC9, 0xC9]], [[0xC9, 0xC9]]],
        ] as $name => [$atom, $modifiers, $before, $from]) {
            yield $name.', on 10.34' => ['atom' => $atom, 'modifiers' => $modifiers, 'pcre' => '10.34', 'ranges' => $before];
            yield $name.', on 10.35' => ['atom' => $atom, 'modifiers' => $modifiers, 'pcre' => '10.35', 'ranges' => $from];
            yield $name.', on the running release' => ['atom' => $atom, 'modifiers' => $modifiers, 'pcre' => null, 'ranges' => $from];
        }
    }

    /**
     * Under (*UCP), for a target whose release reads the case of a byte
     * otherwise than the running engine, a caseless atom is not known
     * under another locale's tables, whose case of a byte above ASCII the
     * engine reads only beside Unicode's types, nor where the engine
     * refuses it.
     */
    #[Test]
    public function test_under_ucp_an_atom_the_engine_cannot_read_as_the_release_of_the_target_is_not_known(): void
    {
        $latin1 = 'fr_FR.ISO8859-1';
        $this->requiresLocale($latin1, 'A caseless byte under (*UCP) and the Latin-1 tables');
        $before1035 = (new PcreTarget(70400, '10.34'))->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf);
        $from1035 = (new PcreTarget(80000, '10.35'))->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf);
        $releaseApart = PcreTarget::runtime()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf) ? $before1035 : $from1035;

        // Oracle: the engine refuses a range written backwards, and the
        // running one reads Unicode's case under (*UCP) and the Latin-1
        // tables.
        $this->assertFalse(EngineProbe::compiles('/(*UCP)(?i:[z-a])++/'));
        $this->assertSame([[0xC9, 0xC9], [0xE9, 0xE9]], self::bytesTaken(['taken' => ['/(*NO_JIT)(*UCP)^\xE9$/i', false]], $latin1)['taken']);

        $this->assertNull(ClassSetProvider::query('\x{E9}', false, 'i', '(*UCP)', false, $latin1, $releaseApart));
        $this->assertNull(ClassSetProvider::query('[z-a]', false, 'i', '(*UCP)', false, CharacterTables::BUILT_IN, $releaseApart));
        if (PcreTarget::runtime()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf)) {
            $this->assertSame([[0xC9, 0xC9], [0xE9, 0xE9]], ClassSetProvider::query('\x{E9}', false, 'i', '(*UCP)', false, $latin1)?->ranges);
        }
    }

    /**
     * The same atom is not known for such a target under any locale's
     * tables but PCRE2's own, which the engine cannot read as the release
     * of the target does: on every machine, the locale installed or not,
     * as the answer reads no table.
     */
    #[Test]
    public function test_under_ucp_an_atom_under_another_locales_tables_is_not_known_for_a_release_apart_on_every_machine(): void
    {
        $before1035 = (new PcreTarget(70400, '10.34'))->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf);
        $from1035 = (new PcreTarget(80000, '10.35'))->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf);
        $releaseApart = PcreTarget::runtime()->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf) ? $before1035 : $from1035;

        foreach (['fr_FR.ISO8859-1', 'fr_FR.ISO8859-15', 'el_GR.ISO8859-7', 'tr_TR.ISO8859-9', 'ru_RU.KOI8-R', 'xx_YY.NOWHERE'] as $locale) {
            $this->assertNull(ClassSetProvider::query('\x{C9}', false, 'i', '(*UCP)', false, $locale, $releaseApart), $locale);
        }
    }

    /**
     * Under "i", "\p{Lu}", "\p{Ll}" and "\p{Lt}" match every cased letter
     * from PCRE2 10.45, and as written before it: a caseless atom naming
     * one is read as the target's release reads it, whatever engine runs.
     * Under "r", which an engine before 10.43 refuses, it holds the same.
     *
     * Engine: "/(?i)\p{Lt}/u" and "/(?ir)(?=\p{Lt})A/u" on "A": 0 on PCRE2
     * 10.40 (the second refused) and 10.44, 1 on 10.50.
     */
    #[Test]
    public function test_a_caseless_case_category_is_read_as_the_release_of_the_target_reads_it(): void
    {
        $runningReads = PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters);
        $before1045 = new PcreTarget(80400, '10.44');
        $from1045 = new PcreTarget(80400, '10.45');
        $this->assertFalse($before1045->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters));
        $this->assertTrue($from1045->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters));

        // Oracle: the running engine reads "\p{Lt}" caselessly as its
        // release does.
        $this->assertSame($runningReads ? 1 : 0, preg_match('/(?i)\p{Lt}/u', 'A'));
        $this->assertSame(0, preg_match('/\p{Lt}/u', 'A'));

        // Each atom under "i" in words every release reads alike, before
        // 10.45 and from it.
        $asked = [0x21, 0x41, 0x4B, 0x58, 0x61, 0x6B, 0x78, 0x17F, 0x1C4, 0x1C5, 0x1C6, 0x2B0, 0x212A];
        foreach ([
            '\p{Lt}' => ['\p{Lt}', '\p{L&}'],
            '\p{Lu}' => ['\p{Lu}', '\p{L&}'],
            '\p{Ll}' => ['\p{Ll}', '\p{L&}'],
            '\P{Lt}' => ['\P{Lt}', '\P{L&}'],
            '\p{^Lt}' => ['\P{Lt}', '\P{L&}'],
            "\\p{ l\t_T }" => ['\p{Lt}', '\p{L&}'],
            '[\p{Lt}x]' => ['[\p{Lt}xX]', '[\p{L&}xX]'],
            '[^\p{Lt}]' => ['[^\p{Lt}]', '[^\p{L&}]'],
        ] as $atom => [$writtenBefore, $writtenFrom]) {
            foreach ([[$before1045, $writtenBefore], [$from1045, $writtenFrom]] as [$target, $written]) {
                $matched = array_values(array_filter($asked, static fn (int $codePoint): bool => 1 === preg_match('/^'.$written.'$/u', mb_chr($codePoint, 'UTF-8'))));
                foreach (['i', 'ir'] as $modifiers) {
                    $label = \sprintf('%s under %s on PCRE2 %s', json_encode($atom), $modifiers, $target->pcreVersion);
                    // PCRE2 before 10.40 refuses a name spelled loosely.
                    $readsName = !str_starts_with($atom, '\p{ ') || PcreTarget::runtime()->supports(PcreFeature::LoosePropertyNames);
                    if ($readsName && ('i' === $modifiers || PcreTarget::runtime()->supports(PcreFeature::CaselessRestrictModifier)) && $runningReads === $target->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters)) {
                        $this->assertSame($matched, array_values(array_filter($asked, static fn (int $codePoint): bool => 1 === preg_match('/^(?'.$modifiers.')'.$atom.'$/u', mb_chr($codePoint, 'UTF-8')))), 'Oracle: '.$label);
                    }

                    $set = ClassSetProvider::query($atom, true, $modifiers, '', true, null, null, $target);
                    // The set is read from the running engine: it is not
                    // known where that engine refuses the name.
                    if (null === $set && !$readsName) {
                        continue;
                    }

                    $this->assertInstanceOf(CharSet::class, $set, $label);
                    $this->assertSame($matched, array_values(array_filter($asked, $set->contains(...))), $label);
                }
            }
        }

        // Read as the running engine does: for its own release, without
        // "i", and for a category "i" leaves alone.
        $releaseApart = $runningReads ? $before1045 : $from1045;
        $this->assertTrue(ClassSetProvider::query('\p{Lt}', true, 'i', '', true, null, null, PcreTarget::runtime())?->contains(0x1C5));
        $this->assertFalse(ClassSetProvider::query('\p{Lt}', true, '', '', true, null, null, $releaseApart)?->contains(0x41));
        $this->assertTrue(ClassSetProvider::query('\p{Nd}', true, 'i', '', true, null, null, $releaseApart)?->contains(0x30));

        // The target the translator reads the atom for: "A" is no title
        // letter before 10.45, and one of every cased letter from it.
        foreach ([['/(?i)(?=\p{Lt})A/u', $before1045, false], ['/(?ir)(?=\p{Lt})A/u', $before1045, false], ['/(?i)(?=\p{Lt})A/u', $from1045, true], ['/(?ir)(?=\p{Lt})A/u', $from1045, true]] as [$pattern, $target, $takesTheLetter]) {
            $label = $pattern.' on PCRE2 '.$target->pcreVersion;
            $readsRestrict = !str_contains($pattern, '(?ir)') || PcreTarget::runtime()->supports(PcreFeature::CaselessRestrictModifier);
            if ($readsRestrict && $runningReads === $target->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters)) {
                $this->assertSame([$takesTheLetter ? 1 : 0, 0], [preg_match($pattern, 'A'), preg_match($pattern, '1')], 'Oracle: '.$label);
            }

            $look = (new HirTranslator($target))->translate(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $target->pcreVersion, 'runtime_pcre_validation' => false])->parse($pattern));
            $this->assertInstanceOf(ConcatHir::class, $look);
            $this->assertInstanceOf(LookHir::class, $look->parts[0]);
            $body = $look->parts[0]->body;
            $this->assertInstanceOf(ClassHir::class, $body, $label);
            $this->assertSame($takesTheLetter, $body->set->contains(0x41), $label);
        }
    }

    /**
     * Before 10.45 a negated type or POSIX class kept to ASCII loses what it
     * holds past U+00FF beside a member that reaches past it too, as "k" does
     * under "i", or a POSIX class: such a class is not known for a target the
     * running engine reads otherwise than.
     *
     * @param string $missed what no release finds in the class
     */
    #[Test]
    #[DataProvider('provideNegatedClassesKeptToAscii')]
    public function test_a_negated_class_kept_to_ascii_beside_a_member_is_read_for_its_own_release(string $atom, string $modifiers, string $startVerbs, bool $unicodeFlag, string $missed): void
    {
        $holds = PcreTarget::runtime()->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember);
        $pattern = '/'.$startVerbs.('' === $modifiers ? '' : '(?'.$modifiers.')').'^'.$atom.'$/'.($unicodeFlag ? 'u' : '');
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::AsciiOptions) || '' === $modifiers, EngineProbe::compiles($pattern));
        if (EngineProbe::compiles($pattern)) {
            $this->assertSame([$holds ? 1 : 0, 1, 0], [preg_match($pattern, "\u{660}"), preg_match($pattern, 'k'), preg_match($pattern, $missed)], 'PCRE2 '.\PCRE_VERSION);
        }

        $own = ClassSetProvider::query($atom, true, $modifiers, $startVerbs, $unicodeFlag, target: PcreTarget::runtime());
        if (null !== $own) {
            $this->assertSame([$holds, true, false], [$own->contains(0x660), $own->contains(0x6B), $own->contains(\ord($missed))]);
        }
        $this->assertSame(EngineProbe::compiles($pattern), null !== $own);
        $this->assertNull(ClassSetProvider::query($atom, true, $modifiers, $startVerbs, $unicodeFlag, target: new PcreTarget(80400, $holds ? '10.44' : '10.50')));
    }

    /**
     * @return iterable<string, array{atom: string, modifiers: string, startVerbs: string, unicodeFlag: bool, missed: string}>
     */
    public static function provideNegatedClassesKeptToAscii(): iterable
    {
        yield 'all but a word character' => ['atom' => '[\Wk]', 'modifiers' => 'ia', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => 'b'];
        yield 'all but a word character, with its own option' => ['atom' => '[\Wk]', 'modifiers' => 'iaW', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => 'b'];
        yield 'all but a digit' => ['atom' => '[\Dk]', 'modifiers' => 'ia', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => '1'];
        yield 'all but a digit, with its own option' => ['atom' => '[\Dk]', 'modifiers' => 'iaD', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => '1'];
        yield 'all but a space' => ['atom' => '[\Sk]', 'modifiers' => 'ia', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => ' '];
        yield 'all but a space, with its own option' => ['atom' => '[\Sk]', 'modifiers' => 'iaS', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => ' '];
        yield 'all but a letter' => ['atom' => '[[:^alpha:]k]', 'modifiers' => 'iaP', 'startVerbs' => '', 'unicodeFlag' => true, 'missed' => 'b'];
        yield 'a POSIX class, without the properties of Unicode' => ['atom' => '[\W[:digit:]k]', 'modifiers' => '', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'missed' => 'b'];
    }

    /**
     * "[:^ascii:]" is kept to ASCII by no option, and "[:^digit:]" by one of
     * its own: before 10.45 each loses what it holds past U+00FF beside a
     * class of ASCII alone.
     */
    #[Test]
    #[DataProvider('provideClassesOfAsciiAndAllButAscii')]
    public function test_a_class_of_ascii_beside_all_but_one_is_read_for_its_own_release(string $atom, string $modifiers, bool $negated): void
    {
        $holds = $negated !== PcreTarget::runtime()->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember);
        $pattern = '/'.('' === $modifiers ? '' : '(?'.$modifiers.')').'^'.$atom.'$/u';
        $this->assertSame('' === $modifiers || PcreTarget::runtime()->supports(PcreFeature::AsciiOptions), EngineProbe::compiles($pattern));
        // The running engine is asked for the set.
        if ('' !== $modifiers) {
            $this->requiresPcre2('10.43', 'The ASCII options');
        }
        $this->assertSame([$holds ? 1 : 0, $negated ? 0 : 1], [preg_match($pattern, "\u{101}"), preg_match($pattern, '1')], 'PCRE2 '.\PCRE_VERSION);

        $own = ClassSetProvider::query($atom, true, $modifiers, target: PcreTarget::runtime());
        $this->assertSame([$holds, !$negated], [$own?->contains(0x101), $own?->contains(0x31)]);
        $other = PcreTarget::runtime()->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember) ? '10.44' : '10.50';
        $this->assertNull(ClassSetProvider::query($atom, true, $modifiers, target: new PcreTarget(80400, $other)));
    }

    /**
     * @return iterable<string, array{atom: string, modifiers: string, negated: bool}>
     */
    public static function provideClassesOfAsciiAndAllButAscii(): iterable
    {
        yield 'all but ASCII, and ASCII' => ['atom' => '[[:^ascii:][:ascii:]]', 'modifiers' => '', 'negated' => false];
        yield 'neither all but ASCII, nor ASCII' => ['atom' => '[^[:^ascii:][:ascii:]]', 'modifiers' => '', 'negated' => true];
        yield 'all but a digit, and ASCII' => ['atom' => '[[:^digit:][:ascii:]]', 'modifiers' => 'aT', 'negated' => false];
        yield 'all but a digit, and a digit' => ['atom' => '[[:^digit:][:digit:]]', 'modifiers' => 'aT', 'negated' => false];
        yield 'all but ASCII, and a digit' => ['atom' => '[[:^ascii:][:digit:]]', 'modifiers' => 'aT', 'negated' => false];
        yield 'all but a hex digit, and a hex digit' => ['atom' => '[[:^xdigit:][:xdigit:]]', 'modifiers' => 'aT', 'negated' => false];
        yield 'neither all but a digit, nor a hex digit' => ['atom' => '[^[:^digit:][:xdigit:]]', 'modifiers' => 'aT', 'negated' => true];
    }

    /**
     * Beside another POSIX class "[:^ascii:]" is known for no release on the
     * other side of 10.45: up to 10.42 the JIT finds a tab in
     * "[[:^ascii:][:graph:]]", which no other engine does.
     *
     * @param bool $isMisread whether that JIT finds the tab
     */
    #[Test]
    #[DataProvider('providePosixClassesBesideAllButAscii')]
    public function test_a_posix_class_beside_all_but_ascii_is_read_for_its_own_release(string $atom, bool $isMisread): void
    {
        $this->assertSame([1, 0], [preg_match('/(*NO_JIT)^'.$atom.'$/u', "\u{101}"), preg_match('/(*NO_JIT)^'.$atom.'$/u', "\t")]);
        if (self::runsTheJit()) {
            $this->assertSame($isMisread && !PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0, preg_match('/^'.$atom.'$/u', "\t"));
        }

        $other = PcreTarget::runtime()->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember) ? '10.42' : '10.50';
        $this->assertNull(ClassSetProvider::query($atom, true, '', target: new PcreTarget(80300, $other)));
    }

    /**
     * @return iterable<string, array{atom: string, isMisread: bool}>
     */
    public static function providePosixClassesBesideAllButAscii(): iterable
    {
        yield 'what is drawn' => ['atom' => '[[:^ascii:][:graph:]]', 'isMisread' => true];
        yield 'what is drawn, and the space' => ['atom' => '[[:^ascii:][:print:]]', 'isMisread' => true];
        yield 'a letter or a digit' => ['atom' => '[[:^ascii:][:alnum:]_-]', 'isMisread' => false];
    }

    /**
     * Without the properties of Unicode, before 10.45, all but a negated type
     * and a property takes a character past U+00FF the type leaves out.
     */
    #[Test]
    #[DataProvider('provideNegatedTypesBesideAProperty')]
    public function test_a_negated_type_beside_a_property_is_read_for_its_own_release_without_the_properties_of_unicode(string $atom, string $wide, string $held, string $missed): void
    {
        $leavesOut = PcreTarget::runtime()->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember);
        $pattern = '/(*UTF)^'.$atom.'$/';
        $this->assertSame([$leavesOut ? 0 : 1, 1, 0], [preg_match($pattern, $wide), preg_match($pattern, $held), preg_match($pattern, $missed)], 'PCRE2 '.\PCRE_VERSION);

        $own = ClassSetProvider::query($atom, true, '', '(*UTF)', false, target: PcreTarget::runtime());
        $this->assertSame([!$leavesOut, true, false], [$own?->contains(mb_ord($wide, 'UTF-8')), $own?->contains(\ord($held)), $own?->contains(\ord($missed))]);
        $this->assertNull(ClassSetProvider::query($atom, true, '', '(*UTF)', false, target: new PcreTarget(80400, $leavesOut ? '10.44' : '10.50')));
    }

    /**
     * @return iterable<string, array{atom: string, wide: string, held: string, missed: string}>
     */
    public static function provideNegatedTypesBesideAProperty(): iterable
    {
        yield 'all but a space, and a digit' => ['atom' => '[^\S\p{Nd}]', 'wide' => "\u{3000}", 'held' => ' ', 'missed' => '1'];
        yield 'all but a digit, and a letter' => ['atom' => '[^\D\p{L}]', 'wide' => "\u{3000}", 'held' => '1', 'missed' => 'a'];
        yield 'all but a word character, and a letter' => ['atom' => '[^\W\p{L}]', 'wide' => "\u{3000}", 'held' => '1', 'missed' => 'a'];
        yield 'all but a space, and a digit, behind the end of a quote' => ['atom' => '[\E^\S\p{Nd}]', 'wide' => "\u{3000}", 'held' => ' ', 'missed' => '1'];
        yield 'all but a word character, and what is no letter' => ['atom' => '[^\W\P{L}]', 'wide' => "\u{4E00}", 'held' => 'a', 'missed' => '1'];
    }

    /**
     * Alone, or beside a character that reaches no further, it holds the same
     * in every release; so does one no option in force keeps to ASCII.
     *
     * @param int $held   a code point every release finds in the class
     * @param int $missed one that none does
     */
    #[Test]
    #[DataProvider('provideNegatedClassesReadAlike')]
    public function test_a_negated_class_that_loses_nothing_is_read_for_every_release(string $atom, string $startVerbs, bool $unicodeFlag, string $modifiers, int $held, int $missed): void
    {
        $pattern = '/'.$startVerbs.('' === $modifiers ? '' : '(?'.$modifiers.')').'^'.$atom.'$/'.($unicodeFlag ? 'u' : '');
        $this->assertSame(!str_contains($modifiers, 'a') || PcreTarget::runtime()->supports(PcreFeature::AsciiOptions), EngineProbe::compiles($pattern));
        // The running engine is asked for the set: one that does not know the
        // option knows no set either.
        if (str_contains($modifiers, 'a')) {
            $this->requiresPcre2('10.43', 'The ASCII options');
        }
        $this->assertSame([1, 0], [preg_match($pattern, mb_chr($held, 'UTF-8')), preg_match($pattern, mb_chr($missed, 'UTF-8'))]);

        foreach (['10.44', '10.50'] as $release) {
            $set = ClassSetProvider::query($atom, true, $modifiers, $startVerbs, $unicodeFlag, target: new PcreTarget(80400, $release));
            $this->assertSame([true, false], [$set?->contains($held), $set?->contains($missed)], $release);
        }
    }

    /**
     * @return iterable<string, array{atom: string, startVerbs: string, unicodeFlag: bool, modifiers: string, held: int, missed: int}>
     */
    public static function provideNegatedClassesReadAlike(): iterable
    {
        yield 'a type alone in its class' => ['atom' => '[\W]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'a', 'held' => 0x660, 'missed' => 0x62];
        yield 'a POSIX class alone' => ['atom' => '[[:^alpha:]]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'aP', 'held' => 0x660, 'missed' => 0x62];
        yield 'a POSIX class alone, without the properties of Unicode' => ['atom' => '[[:^alpha:]]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => '', 'held' => 0x660, 'missed' => 0x62];
        yield 'a type beside a letter, without the properties of Unicode' => ['atom' => '[\Wk]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => '', 'held' => 0x660, 'missed' => 0x62];
        yield 'all but a type' => ['atom' => '[^\W]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'a', 'held' => 0x62, 'missed' => 0x660];
        yield 'all but a space, of the spaces' => ['atom' => '[^\S]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'a', 'held' => 0x20, 'missed' => 0xA0];
        yield 'all but a POSIX class' => ['atom' => '[^[:^alpha:]]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'aP', 'held' => 0x62, 'missed' => 0x660];
        yield 'all but a POSIX class, without the properties of Unicode' => ['atom' => '[^[:^alpha:]]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => '', 'held' => 0x62, 'missed' => 0x660];
        yield 'a type another option leaves to Unicode' => ['atom' => '[\Wk]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'iaD', 'held' => 0x6B, 'missed' => 0x660];
        yield 'a POSIX class another option leaves to Unicode' => ['atom' => '[[:^print:]x]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'aS', 'held' => 0x78, 'missed' => 0x660];
        yield 'all but ASCII, beside a letter' => ['atom' => '[[:^ascii:]a]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => '', 'held' => 0x101, 'missed' => 0x62];
        yield 'a type beside a property, without the properties of Unicode' => ['atom' => '[\W\p{L}]', 'startVerbs' => '(*UTF)', 'unicodeFlag' => false, 'modifiers' => '', 'held' => 0x101, 'missed' => 0x31];
        yield 'a type no option keeps to ASCII' => ['atom' => '[\Wk]', 'startVerbs' => '', 'unicodeFlag' => true, 'modifiers' => 'i', 'held' => 0x6B, 'missed' => 0x660];
    }

    /**
     * Under "r" an atom gets one answer whatever engine runs, a PCRE2 older
     * than 10.43 refusing "r": a class is read from its members, and a type,
     * a property or a class made of those alone holds what it does under
     * "i", for "r" parts letters that are written. Any other atom is read
     * from its set under "i" when that set holds nothing "r" parts and the
     * atom negates nothing, null otherwise.
     *
     * @param list<array{int, int}>|string|null $ranges the set, or the atom that has the same without an option
     */
    #[Test]
    #[DataProvider('provideAtomsUnderCaselessRestrict')]
    public function test_under_caseless_restrict_an_atom_reads_alike_on_every_engine(string $atom, string $startVerbs, string $modifiers, array|string|null $ranges): void
    {
        $expected = \is_string($ranges) ? ClassSetProvider::query($ranges, true, '')?->ranges : $ranges;
        if (null !== $expected && PcreTarget::runtime()->pcreAtLeast('' === $startVerbs ? '10.43' : '10.45')) {
            foreach ([0x30, 0x4B, 0x53, 0x61, 0x6B, 0x73, 0x17F, 0x212A, 0x660] as $codePoint) {
                $inside = [] !== array_filter($expected, static fn (array $run): bool => $run[0] <= $codePoint && $codePoint <= $run[1]);
                $this->assertSame($inside ? 1 : 0, preg_match('/'.$startVerbs.'^(?'.$modifiers.')'.$atom.'$/u', mb_chr($codePoint, 'UTF-8')), \sprintf('Oracle: %s on U+%04X.', $atom, $codePoint));
            }
        }

        $this->assertSame(null === $ranges, null === $expected);
        $this->assertSame($expected, ClassSetProvider::query($atom, true, $modifiers, $startVerbs)?->ranges);
    }

    /**
     * @return iterable<string, array{atom: string, startVerbs: string, modifiers: string, ranges: list<array{int, int}>|string|null}>
     */
    public static function provideAtomsUnderCaselessRestrict(): iterable
    {
        yield 'members across the boundary' => ['atom' => '[\\x{17F}k]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => [[0x4B, 0x4B], [0x6B, 0x6B], [0x17F, 0x17F]]];
        yield 'negated members' => ['atom' => '[^k]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => [[0, 0x4A], [0x4C, 0x6A], [0x6C, 0xD7FF], [0xE000, 0x10FFFF]]];
        yield 'a type away from the folds' => ['atom' => '\\d', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\d'];
        yield 'a class of a type away from the folds' => ['atom' => '[\\d]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\d'];
        yield 'a property away from the folds' => ['atom' => '\\p{Nd}', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\p{Nd}'];
        yield 'a type beside k' => ['atom' => '[\\dk]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '[\\dKk]'];
        yield 'a type holding k' => ['atom' => '\\w', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\w'];
        yield 'all but a type holding k' => ['atom' => '\\W', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\W'];
        yield 'a property holding k' => ['atom' => '\\p{L}', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\p{L}'];
        yield 'any character but a newline' => ['atom' => '\\N', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\N'];
        yield 'a class of anything but a type' => ['atom' => '[^\\d]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\D'];
        yield 'a type and k negated, behind the end of a quote' => ['atom' => '[\\E^\\dk]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '[^\\dKk]'];
        yield 'a type and k negated, behind a space' => ['atom' => '[^ k\\d]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '[^ Kk\\d]'];
        yield 'a type holding k, beside a digit' => ['atom' => '[\\w1]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\w'];
        yield 'all but a type and a property' => ['atom' => '[^\\s\\p{Nd}]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '[^\\s\\p{Nd}]'];
        yield 'a range the engine refuses' => ['atom' => '[z-a]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => null];
        yield 'a POSIX class holding k' => ['atom' => '[[:alpha:]]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '[[:alpha:]]'];
        yield 'all but a POSIX class holding k' => ['atom' => '[^[:alpha:]]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '[^[:alpha:]]'];
        yield 'a type and a POSIX class holding k' => ['atom' => '[\\w[:alpha:]]', 'startVerbs' => '', 'modifiers' => 'ir', 'ranges' => '\\w'];
        yield 'k, where the pattern opens with the verb' => ['atom' => 'k', 'startVerbs' => '(*CASELESS_RESTRICT)', 'modifiers' => 'i', 'ranges' => [[0x4B, 0x4B], [0x6B, 0x6B]]];
        yield 'a type beside k, where the pattern opens with the verb' => ['atom' => '[k\\d]', 'startVerbs' => '(*CASELESS_RESTRICT)', 'modifiers' => 'i', 'ranges' => '[\\dKk]'];
    }

    /**
     * Under "(*TURKISH_CASING)" and "r" a class of characters and ranges is
     * read from its members: "r" parts the Turkish pairs that cross the
     * ASCII boundary, "i" and "I" hold each other again, and the capital
     * dotted I and the small dotless i hold themselves alone. A negated
     * class holds the rest.
     *
     * Engine: PCRE2 10.50, the JIT on and off; PCRE2 refuses the verb
     * before 10.45.
     *
     * @param list<array{int, int}> $ranges
     */
    #[Test]
    #[DataProvider('provideClassesUnderTurkishCasingAndRestrict')]
    public function test_under_turkish_casing_and_restrict_a_class_is_read_from_its_members(string $atom, array $ranges): void
    {
        $this->requiresPcre2('10.45', $atom);

        foreach (['', '(*NO_JIT)'] as $path) {
            foreach ([0x48, 0x49, 0x4A, 0x4B, 0x68, 0x69, 0x6A, 0x6B, 0x130, 0x131, 0x17F, 0x212A] as $codePoint) {
                $inside = [] !== array_filter($ranges, static fn (array $run): bool => $run[0] <= $codePoint && $codePoint <= $run[1]);
                $this->assertSame($inside ? 1 : 0, preg_match('/'.$path.'(*TURKISH_CASING)^(?ir)'.$atom.'$/u', mb_chr($codePoint, 'UTF-8')), \sprintf('Oracle: %s on U+%04X%s.', $atom, $codePoint, '' === $path ? '' : ' without the JIT'));
            }
        }

        $this->assertSame($ranges, ClassSetProvider::query($atom, true, 'ir', '(*TURKISH_CASING)')?->ranges);
    }

    /**
     * @return iterable<string, array{atom: string, ranges: list<array{int, int}>}>
     */
    public static function provideClassesUnderTurkishCasingAndRestrict(): iterable
    {
        $universe = static fn (array $out): array => CharSet::universe(true)->subtract(CharSet::fromRanges($out))->ranges;

        yield 'a small i' => ['atom' => '[i]', 'ranges' => [[0x49, 0x49], [0x69, 0x69]]];
        yield 'a capital I' => ['atom' => '[I]', 'ranges' => [[0x49, 0x49], [0x69, 0x69]]];
        yield 'a small i beside the long s' => ['atom' => '[i\\x{17F}]', 'ranges' => [[0x49, 0x49], [0x69, 0x69], [0x17F, 0x17F]]];
        yield 'a range across the small i' => ['atom' => '[h-j]', 'ranges' => [[0x48, 0x4A], [0x68, 0x6A]]];
        yield 'a range across the capital I' => ['atom' => '[H-J]', 'ranges' => [[0x48, 0x4A], [0x68, 0x6A]]];
        yield 'the capital dotted I beside a small i' => ['atom' => '[\\x{130}i]', 'ranges' => [[0x49, 0x49], [0x69, 0x69], [0x130, 0x130]]];
        yield 'the small dotless i' => ['atom' => '[\\x{131}]', 'ranges' => [[0x131, 0x131]]];
        yield 'both Turkish letters' => ['atom' => '[\\x{130}\\x{131}]', 'ranges' => [[0x130, 0x131]]];
        yield 'a small i beside a capital K' => ['atom' => '[iK]', 'ranges' => [[0x49, 0x49], [0x4B, 0x4B], [0x69, 0x69], [0x6B, 0x6B]]];
        yield 'anything but a small i' => ['atom' => '[^i]', 'ranges' => $universe([[0x49, 0x49], [0x69, 0x69]])];
        yield 'anything but either i' => ['atom' => '[^iI]', 'ranges' => $universe([[0x49, 0x49], [0x69, 0x69]])];
        yield 'anything but the capital dotted I' => ['atom' => '[^\\x{130}]', 'ranges' => $universe([[0x130, 0x130]])];
        yield 'anything but a capital letter' => ['atom' => '[^A-Z]', 'ranges' => $universe([[0x41, 0x5A], [0x61, 0x7A]])];
    }

    /**
     * The bytes each pattern takes under the locale, as ranges: a byte, or
     * the byte twice for a pattern that repeats it.
     *
     * @param array<string, array{string, bool}> $patterns each pattern, and whether it repeats the byte
     *
     * @return array<string, list<array{int, int}>>
     */
    private static function bytesTaken(array $patterns, string $locale): array
    {
        $taken = [];
        CharacterTables::under($locale, static function () use ($patterns, &$taken): void {
            foreach ($patterns as $name => [$pattern, $twice]) {
                $bytes = [];
                for ($byte = 0; $byte <= 0xFF; $byte++) {
                    if (1 === preg_match($pattern, str_repeat(\chr($byte), $twice ? 2 : 1))) {
                        $bytes[] = [$byte, $byte];
                    }
                }

                $taken[$name] = CharSet::fromRanges($bytes)->ranges;
            }
        });

        return $taken;
    }

    /**
     * The bytes the pattern takes on the JIT under the locale, in a process
     * of its own: PHP keeps a pattern compiled with the JIT, or without it,
     * whatever pcre.jit says later. Null where this PHP has no JIT.
     *
     * @return list<array{int, int}>|null
     */
    private static function bytesTakenOnTheJit(string $pattern, string $locale): ?array
    {
        $process = proc_open(
            [\PHP_BINARY, '-n', '-d', 'pcre.jit=1', '-r', 'setlocale(LC_CTYPE, $argv[1]); $t = []; for ($b = 0; $b < 256; $b++) { if (1 === preg_match(base64_decode($argv[2]), chr($b))) { $t[] = $b; } } echo json_encode(PCRE_JIT_SUPPORT ? $t : null);', $locale, base64_encode($pattern)],
            ProcessPipes::descriptors(),
            $pipes,
        );
        self::assertIsResource($process);
        $output = ProcessPipes::drain($pipes)[0];
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        /** @var list<int>|null $bytes */
        $bytes = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        return null === $bytes ? null : CharSet::fromRanges(array_map(static fn (int $byte): array => [$byte, $byte], $bytes))->ranges;
    }
}
