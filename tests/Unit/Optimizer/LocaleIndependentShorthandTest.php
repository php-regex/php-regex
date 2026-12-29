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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteHazards;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A shorthand class is written for a class only where the two match the
 * same characters whatever the program does. Without "u", PHP builds the
 * tables of "\w" from LC_CTYPE once a program calls setlocale(): under a
 * Latin-1 locale "\w" takes "\xE9" and "[a-zA-Z0-9_]" does not, so a word
 * class is never written "\w". "\d" stays the ten ASCII digits under every
 * locale, as C's isdigit() is; under "(*UCP)" it reads Unicode properties,
 * as under "u". A class whose members would only move keeps the order it
 * is written in.
 */
final class LocaleIndependentShorthandTest extends TestCase
{
    use JitReadings;
    use LinearTimeAssertions;

    /**
     * The locales that read "\xE9" as a letter, under the names systems
     * give them.
     */
    private const LATIN1_LOCALES = ['fr_FR.ISO8859-1', 'fr_FR.iso88591', 'fr_FR.ISO-8859-1', 'de_DE.ISO8859-1', 'en_US.ISO8859-1', 'fr_FR'];

    /**
     * The locales whose tables call every byte from 0xC0 to 0xFF a letter.
     */
    private const CYRILLIC_LOCALES = ['ru_RU.KOI8-R', 'ru_RU.koi8r', 'uk_UA.KOI8-U', 'ru_RU.CP1251', 'uk_UA.CP1251'];

    /**
     * The locales whose tables pair "i" with no "I", as glibc's Turkish does
     * and macOS's does not.
     */
    private const TURKISH_LOCALES = ['tr_TR.utf8', 'tr_TR.UTF-8', 'tr_TR.ISO8859-9', 'tr_TR.iso88599', 'tr_TR'];

    /**
     * The locales that read the byte of the no-break space as a space, on
     * macOS and not under glibc.
     */
    private const SPACING_LOCALES = ['en_US.UTF-8', 'fr_FR.UTF-8'];

    /**
     * The locales that read the bytes of the no-break space and of the next
     * line as letters.
     */
    private const LETTER_A0_LOCALES = ['ru_RU.CP866', 'be_BY.CP1131'];

    /**
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_the_rewrite_keeps_the_class_where_the_shorthand_may_differ(string $pattern, string $expected, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($pattern, $subject), preg_match($expected, $subject), \sprintf('%s rewritten as %s differs on %s.', $pattern, $expected, bin2hex($subject)));
        }

        $this->assertSame($expected, Regex::create(['cache' => null])->optimize($pattern)->optimized);
    }

    /**
     * Run apart: once setlocale() named a locale, PHP keeps building PCRE's
     * tables from LC_CTYPE, even after the previous name is set back. Where
     * the machine has no Latin-1 locale, the C locale stays, and the answer
     * must be the same.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_the_rewrite_matches_what_the_class_matches_under_a_latin1_locale(): void
    {
        setlocale(\LC_CTYPE, self::LATIN1_LOCALES);
        $regex = Regex::create(['cache' => null]);

        foreach (self::provideClasses() as ['pattern' => $pattern, 'subjects' => $subjects]) {
            $optimized = $regex->optimize($pattern)->optimized;
            foreach ($subjects as $subject) {
                $this->assertSame(
                    preg_match($pattern, $subject),
                    preg_match($optimized, $subject),
                    \sprintf('%s rewritten as %s differs on %s under %s.', $pattern, $optimized, bin2hex($subject), (string) setlocale(\LC_CTYPE, '0')),
                );
            }
        }
    }

    /**
     * What a member holds beside the others, some locale alone tells: the
     * tables of C, which a target that names no locale reads, do not. Run
     * apart, as above. A machine that has no such locale compares the two
     * under C.
     *
     * @param non-empty-list<string> $locales
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideMembersALocaleTakesOut')]
    public function test_a_member_some_locale_takes_out_of_the_others_stays(string $pattern, string $shorter, string $subject, array $locales): void
    {
        $this->assertSame(preg_match($shorter, $subject), preg_match($pattern, $subject), 'The tables of C tell the two apart.');
        $optimized = Regex::create(['cache' => null])->optimize($pattern)->optimized;

        setlocale(\LC_CTYPE, $locales);
        $told = 0 === match ($locales) {
            self::TURKISH_LOCALES => preg_match('/i/i', 'I'),
            self::SPACING_LOCALES => preg_match('/[^[:space:]]/', "\xA0"),
            default => preg_match('/[^[:alpha:]]/', "\xE9"),
        };
        // A later PCRE2 may read a class and a type by the same tables.
        if (self::runsAReleaseRead()) {
            $this->assertSame($told, preg_match($shorter, $subject) !== preg_match($pattern, $subject), \sprintf('%s and %s on %s under %s.', $pattern, $shorter, bin2hex($subject), (string) setlocale(\LC_CTYPE, '0')));
        }

        $this->assertSame($pattern, $optimized);
    }

    /**
     * A letter alone is compared by its small letter without the JIT, and a
     * class holds its other case: the final sigma of Greek finds its capital
     * in a class alone. Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_letter_past_ascii_is_joined_to_no_branch_under_i(): void
    {
        $regex = Regex::create(['cache' => null]);
        $joinings = ['/x(?:\xF2|\+)/i' => '/x[\xF2+]/i', '/x(?:\xF2|a)/i' => '/x[\xF2a]/i', '/x(?:\d|\xF2)/i' => '/x[\d\xF2]/i'];
        foreach ($joinings as $pattern => $joined) {
            $this->assertSame([1, 1, 0, 0], [preg_match($pattern, "x\xF2"), preg_match($joined, "x\xF2"), preg_match($pattern, "x\xD3"), preg_match($joined, "x\xD3")]);
            foreach ([true, false] as $verified) {
                $this->assertSame($pattern, $regex->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verified))->optimized);
            }
        }
        // A class of the letter alone is that letter.
        $this->assertSame([1, 1], [preg_match('/x(?:\d|[\xF2])/i', "x\xF2"), preg_match('/x(?:\d|\xF2)/i', "x\xF2")]);
        $this->assertSame('/x(?:\d|\xF2)/i', $regex->optimize('/x(?:\d|[\xF2])/i')->optimized);
        // Without "i" nothing compares it with another, nor is a range one letter.
        $this->assertSame([1, 0], [preg_match('/x(?:\xF2|\+)/', 'x+'), preg_match('/x(?:\xF2|\+)/', "x\xD3")]);
        $this->assertSame('/x[\xF2+]/', $regex->optimize('/x(?:\xF2|\+)/')->optimized);
        $this->assertSame([1, 0], [preg_match('/x(?:[\xF2-\xF4]|\+)/i', "x\xF3"), preg_match('/x(?:[\xF2-\xF4]|\+)/i', 'xa')]);
        $this->assertSame('/x[\xF2-\xF4+]/i', $regex->optimize('/x(?:[\xF2-\xF4]|\+)/i')->optimized);

        setlocale(\LC_CTYPE, ['el_GR.ISO8859-7', 'el_GR.iso88597']);
        $isGreek = 1 === preg_match('/[\xF2!]/i', "\xD3");
        foreach ($joinings as $pattern => $joined) {
            // A later PCRE2 may compare the two alike.
            if (self::runsAReleaseRead()) {
                $this->assertSame([0, $isGreek ? 1 : 0], [preg_match(PcreInterpreter::pattern($pattern), "x\xD3"), preg_match(PcreInterpreter::pattern($joined), "x\xD3")], (string) setlocale(\LC_CTYPE, '0'));
            }
        }
    }

    /**
     * "(?aW)" leaves "\w" to the tables of the locale under "u" too, in a
     * class alone. Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_word_character_kept_to_ascii_stays_in_its_class(): void
    {
        setlocale(\LC_CTYPE, self::LATIN1_LOCALES);
        $isLetter = 0 === preg_match('/[^[:alpha:]]/', "\xE9");
        [$pattern, $shorter] = ['/(?aW)[\w]/u', '/(?aW)\w/u'];
        if (self::runsAReleaseRead() && PcreTarget::runtime()->pcreAtLeast('10.43')) {
            $this->assertSame([$isLetter ? 1 : 0, 0], [preg_match($pattern, 'é'), preg_match($shorter, 'é')], (string) setlocale(\LC_CTYPE, '0'));
        }

        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.50']);
        $this->assertSame($pattern, $regex->optimize($pattern)->optimized);

        // Neither "\D" nor "\S" is read apart, and no other option keeps "\w".
        foreach (['/(?i)[\w]b/u' => '/(?i)\wb/u', '/(*UTF)[^\d]b/' => '/(*UTF)\Db/', '/(*UTF)[^\s]b/' => '/(*UTF)\Sb/'] as $class => $alone) {
            $this->assertSame([preg_match($class, 'éb'), 0], [preg_match($alone, 'éb'), preg_match($class, 'b')]);
            $this->assertSame($alone, $regex->optimize($class)->optimized);
        }
    }

    /**
     * Without the JIT PCRE2 reads "\w", "\W", "\s" and "\S" repeated by the
     * bytes of the character, where a locale says what they match: a repeat
     * stays as it is written. So does one of a character past ASCII beside
     * them, which PCRE2 makes possessive by the tables of the locale. Run
     * apart, as above.
     *
     * @param non-empty-list<string> $locales
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideRepeatsOfATypeOfTheLocale')]
    public function test_a_repeat_of_a_type_the_locale_decides_stays_as_written(string $pattern, string $shorter, string $subject, int $found, array $locales): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.50']);
        $optimized = [$regex->optimize($pattern)->optimized, $regex->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized];

        setlocale(\LC_CTYPE, $locales);
        $isTaken = 0 === match ($locales) {
            self::SPACING_LOCALES => preg_match('/[^[:space:]]/', "\xA0"),
            self::LETTER_A0_LOCALES => preg_match('/[^[:alpha:]]/', "\xA0"),
            default => preg_match('/[^[:alpha:]]/', "\xE9"),
        };
        $isCompiled = !str_contains($pattern, '(?a') || PcreTarget::runtime()->supports(PcreFeature::AsciiOptions);
        if ($isCompiled && self::runsAReleaseRead()) {
            $asked = [preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject), preg_match('/(*NO_JIT)'.substr($shorter, 1), $subject)];
            $this->assertSame($isTaken, $asked[0] !== $asked[1], (string) setlocale(\LC_CTYPE, '0'));
            $this->assertSame($isTaken ? $found : $asked[1], $asked[0]);
        }
        $this->assertSame([$isCompiled, $isCompiled], array_map(EngineProbe::compiles(...), [$pattern, $shorter]));

        $this->assertSame([$pattern, $pattern], $optimized);
        // Unicode says what "\w" matches under "u", and the repeat is read right.
        $this->assertSame([1, 1], [preg_match('/(*NO_JIT)x\w\w*b/u', 'xéb'), preg_match('/(*NO_JIT)x\w+b/u', 'xéb')]);
        $this->assertSame('/x\w+b/u', $regex->optimize('/x\w\w*b/u')->optimized);
        // Nor does a locale decide anything in a pattern without a type.
        $this->assertSame([1, 1], [preg_match('/(*NO_JIT)(*UTF)x(?:é|è)+z/', 'xéèz'), preg_match('/(*NO_JIT)(*UTF)x[éè]+z/', 'xéèz')]);
        $this->assertSame('/(*UTF)x[éè]+z/', $regex->optimize('/(*UTF)x(?:é|è)+z/')->optimized);
    }

    /**
     * A class of a character past ASCII, however it is written, stays as it
     * is repeated beside a type of the locale. Before a repeat of the type
     * the engine tells the two spellings apart; before the type alone no
     * text was found that does, and the class is held back all the same. Run
     * apart, as above.
     *
     * @param bool $isTold whether the engine tells them apart before a repeat
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideClassesOfAWrittenCharacter')]
    public function test_a_class_of_a_character_past_ascii_stays_repeated_as_written(string $class, bool $isTold): void
    {
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50']));
        $patterns = ['/(*UTF)x(?:'.$class.')+\W/', '/(*UTF)x(?:'.$class.')+\W+/'];
        $optimized = [$optimizer->optimize($patterns[0])->optimized, $optimizer->optimize($patterns[1])->optimized];

        setlocale(\LC_CTYPE, self::LATIN1_LOCALES);
        $isLetter = 0 === preg_match('/[^[:alpha:]]/', "\xE9");
        $asked = static fn (string $type): array => [preg_match('/(*NO_JIT)(*UTF)x(?:'.$class.')+'.$type.'/', 'xéé'), preg_match('/(*NO_JIT)(*UTF)x'.$class.'+'.$type.'/', 'xéé')];
        if (self::runsAReleaseRead()) {
            $this->assertCount($isTold && $isLetter ? 2 : 1, array_unique($asked('\W+')), (string) setlocale(\LC_CTYPE, '0'));
        }
        $this->assertCount(1, array_unique($asked('\W')));
        $this->assertSame([1, 0], [preg_match($patterns[0], 'xé-'), preg_match($patterns[0], 'x-')]);

        $this->assertSame($patterns, $optimized);
    }

    /**
     * @return iterable<string, array{class: string, isTold: bool}>
     */
    public static function provideClassesOfAWrittenCharacter(): iterable
    {
        yield 'as itself' => ['class' => '[éè]', 'isTold' => true];
        yield 'by its number' => ['class' => '[\x{E9}]', 'isTold' => true];
        yield 'by its code point' => ['class' => '[\N{U+E9}]', 'isTold' => true];
        yield 'by its octal number' => ['class' => '[\o{351}a]', 'isTold' => true];
        yield 'by three octal digits' => ['class' => '[\351]', 'isTold' => true];
        yield 'by a property' => ['class' => '[\p{Ll}]', 'isTold' => false];
        yield 'by what a property leaves out' => ['class' => '[\P{Lu}]', 'isTold' => false];
    }

    /**
     * Under "(*TURKISH_CASING)" "i" too has a case past ASCII: repeated, it
     * hides what may come first, as "k" and "s" do. Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_i_stays_repeated_as_written_under_turkish_casing(): void
    {
        [$pattern, $shorter] = ['/(*UTF)(*TURKISH_CASING)(?:i)?\w/i', '/(*UTF)(*TURKISH_CASING)i?\w/i'];
        $optimized = Regex::create(['cache' => null, 'pcre_version' => '10.50'])->optimize($pattern)->optimized;

        setlocale(\LC_CTYPE, self::LATIN1_LOCALES);
        if (self::runsAReleaseRead() && EngineProbe::compiles($pattern)) {
            $isLetter = 0 === preg_match('/[^[:alpha:]]/', "\xE9");
            $this->assertSame([0, $isLetter ? 1 : 0, 1, 1], [preg_match($pattern, 'é'), preg_match($shorter, 'é'), preg_match($pattern, 'ia'), preg_match($shorter, 'ia')]);
        }
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45'), EngineProbe::compiles($pattern));

        $this->assertSame($pattern, $optimized);
    }

    /**
     * Where a lookahead asserts what a match starts with, PCRE2 from 10.43
     * looks for it from the tables of the locale, and what stands around the
     * lookahead decides whether it does. Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideLookaheadsOfATypeOfTheLocale')]
    public function test_a_pattern_that_asserts_a_type_the_locale_decides_stays_as_written(string $pattern, string $shorter): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.50']);
        $optimized = [$regex->optimize($pattern)->optimized, $regex->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized];

        setlocale(\LC_CTYPE, self::LATIN1_LOCALES);
        $isTold = 0 === preg_match('/[^[:alpha:]]/', "\xE9") && PcreTarget::runtime()->pcreAtLeast('10.43');
        foreach (['', '(*NO_JIT)'] as $verb) {
            [$written, $rewritten] = ['/'.$verb.substr($pattern, 1), '/'.$verb.substr($shorter, 1)];
            if (self::runsAReleaseRead()) {
                $this->assertSame($isTold, preg_match($written, 'é') !== preg_match($rewritten, 'é'), $verb.setlocale(\LC_CTYPE, '0'));
            }
            $this->assertSame([1, 1, 0, 0], [preg_match($written, ' a_'), preg_match($rewritten, ' a_'), preg_match($written, ' '), preg_match($rewritten, ' ')]);
        }

        $this->assertSame([$pattern, $pattern], $optimized);
        // Unicode says what the lookahead asserts under "u".
        [$unicode, $alone] = ['/'.substr($pattern, 7).'u', '/'.substr($shorter, 7).'u'];
        $this->assertSame([preg_match($unicode, 'é'), 0], [preg_match($alone, 'é'), preg_match($unicode, ' ')]);
        $this->assertSame($alone, $regex->optimize($unicode)->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string}>
     */
    public static function provideLookaheadsOfATypeOfTheLocale(): iterable
    {
        yield 'a word character, in a group of its own' => ['pattern' => '/(*UTF)(?:(?=\w))\S/', 'shorter' => '/(*UTF)(?=\w)\S/'];
        yield 'a word character, before a group' => ['pattern' => '/(*UTF)(?=\w)(?:\D)/', 'shorter' => '/(*UTF)(?=\w)\D/'];
        yield 'the start of a word' => ['pattern' => '/(*UTF)[[:<:]](?:\D)/', 'shorter' => '/(*UTF)[[:<:]]\D/'];
        yield 'a word character, in a group with a boundary' => ['pattern' => '/(*UTF)(?:(?=\w)\b)\D/', 'shorter' => '/(*UTF)(?=\w)\b\D/'];
    }

    /**
     * What no locale reads otherwise is rewritten: a repeat of digits or of
     * characters of ASCII beside a type of the locale, and a type an option
     * leaves to Unicode. Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideRepeatsNoLocaleDecides')]
    public function test_a_repeat_no_locale_decides_leaves_the_rest_to_be_rewritten(string $pattern, string $shorter, string $found, string $missed): void
    {
        $optimized = Regex::create(['cache' => null, 'pcre_version' => '10.50'])->optimize($pattern)->optimized;
        foreach (['C', ...self::LATIN1_LOCALES, ...self::LETTER_A0_LOCALES] as $locale) {
            if (EngineProbe::compiles($pattern) && false !== setlocale(\LC_CTYPE, $locale)) {
                foreach (['', '(*NO_JIT)'] as $verb) {
                    [$written, $rewritten] = ['/'.$verb.substr($pattern, 1), '/'.$verb.substr($shorter, 1)];
                    $this->assertSame([1, 1, 0, 0], [preg_match($written, $found), preg_match($rewritten, $found), preg_match($written, $missed), preg_match($rewritten, $missed)], $verb.$locale);
                }
            }
        }
        $this->assertSame(!str_starts_with($pattern, '/(?a') || PcreTarget::runtime()->supports(PcreFeature::AsciiOptions), EngineProbe::compiles($pattern));

        $this->assertSame($shorter, $optimized);
    }

    /**
     * A pattern of two thousand bytes with no POSIX class: the options are
     * read once, however many there are.
     */
    #[Test]
    public function test_the_options_of_a_pattern_are_read_once(): void
    {
        $options = '(?'.str_repeat('aP', 1000).')';
        [$pattern, $shorter] = ['/'.$options.'(?:a|b)\w/u', '/'.$options.'[ab]\w/u'];
        if (EngineProbe::compiles($pattern)) {
            $this->assertSame([1, 0, 1, 0], [preg_match($pattern, 'bc'), preg_match($pattern, 'cc'), preg_match($shorter, 'bc'), preg_match($shorter, 'cc')]);
        }
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::AsciiOptions), EngineProbe::compiles($pattern));

        $this->assertSame($shorter, Regex::create(['cache' => null, 'pcre_version' => '10.50'])->optimize($pattern)->optimized);

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.50', 'max_pattern_length' => 1_000_000]);
        $this->assertLinearTime(static function (int $size) use ($parser): void {
            RewriteHazards::readsWordsByTheLocale($parser->parse('/(?'.str_repeat('aP', $size).')\w/u'), true);
        }, 32_000, 'the options of a pattern');
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, found: string, missed: string}>
     */
    public static function provideRepeatsNoLocaleDecides(): iterable
    {
        yield 'digits' => ['pattern' => '/(*UTF)^\d+(?:a|b)\w$/', 'shorter' => '/(*UTF)^\d+[ab]\w$/', 'found' => '12bc', 'missed' => '12cc'];
        yield 'a letter of ASCII' => ['pattern' => '/(*UTF)^x+(?:a|b)\w$/', 'shorter' => '/(*UTF)^x+[ab]\w$/', 'found' => 'xxbc', 'missed' => 'xxcc'];
        yield 'a class of ASCII' => ['pattern' => '/(*UTF)^[x-z_]+(?:a|b)\w$/', 'shorter' => '/(*UTF)^[x-z_]+[ab]\w$/', 'found' => 'x_bc', 'missed' => 'x_cc'];
        yield 'a letter with a third case, where case counts' => ['pattern' => '/(*UTF)^s+(?:a|b)\w$/', 'shorter' => '/(*UTF)^s+[ab]\w$/', 'found' => 'ssbc', 'missed' => 'sscc'];
        yield 'a letter of two cases, under i' => ['pattern' => '/(*UTF)^x+(?:a|b)\w$/i', 'shorter' => '/(*UTF)^x+[ab]\w$/i', 'found' => 'xXbc', 'missed' => 'xXcc'];
        yield 'a sign behind a backslash' => ['pattern' => '/(*UTF)^\/?\.+(?:a|b)\w$/', 'shorter' => '/(*UTF)^\/?\.+[ab]\w$/', 'found' => '/..bc', 'missed' => '/..cc'];
        yield 'a tab, and all but a sign' => ['pattern' => '/(*UTF)^\t*[^,]*,(?:a|b)\w$/', 'shorter' => '/(*UTF)^\t*[^,]*,[ab]\w$/', 'found' => "\té,bc", 'missed' => "\té,cc"];
        yield 'digits and a sign' => ['pattern' => '/(*UTF)^[\d.\/]+(?:a|b)\w$/', 'shorter' => '/(*UTF)^[\d.\/]+[ab]\w$/', 'found' => '1.5bc', 'missed' => '1.5cc'];
        yield 'a dot' => ['pattern' => '/(*UTF)^.+(?:a|b)\w$/', 'shorter' => '/(*UTF)^.+[ab]\w$/', 'found' => 'xébc', 'missed' => 'xécc'];
        yield 'a word character in a group of its own, under the properties of Unicode' => ['pattern' => '/(*UTF)(*UCP)^x(?:\w)+b$/', 'shorter' => '/(*UTF)(*UCP)^x\w+b$/', 'found' => 'xéb', 'missed' => 'x-b'];
        yield 'a POSIX class in a group of its own' => ['pattern' => '/(*UTF)^x(?:[[:alpha:]])+[[:^alpha:]]$/', 'shorter' => '/(*UTF)^x[[:alpha:]]+[[:^alpha:]]$/', 'found' => 'xbc-', 'missed' => 'x-'];
        yield 'spaces of a POSIX class, and what is none' => ['pattern' => '/(*UTF)^x(?:[[:space:]])?[[:^space:]]$/', 'shorter' => '/(*UTF)^x[[:space:]]?[[:^space:]]$/', 'found' => 'x b', 'missed' => 'x  b'];
        yield 'letters before the end of a word' => ['pattern' => '/(*UTF)^x(?:é|è)+b[[:>:]]/', 'shorter' => '/(*UTF)^x[éè]+b[[:>:]]/', 'found' => 'xéèb', 'missed' => 'x-b'];
        yield 'a word character, where digits alone are kept to ASCII' => ['pattern' => '/(?aD)^\w+-(?:a|b)$/u', 'shorter' => '/(?aD)^\w+-[ab]$/u', 'found' => 'xé-b', 'missed' => 'xé-c'];
        yield 'a word character, where digits of the POSIX classes are' => ['pattern' => '/(?aT)^\w+-(?:a|b)$/u', 'shorter' => '/(?aT)^\w+-[ab]$/u', 'found' => 'xé-b', 'missed' => 'xé-c'];
        yield 'a word character, after an optional bracket and an a' => ['pattern' => '/(?i)^\(?a(?:\w)+-$/u', 'shorter' => '/(?i)^\(?a\w+-$/u', 'found' => '(aé-', 'missed' => '(a-'];
        yield 'an s where case counts, after an optional bracket and an i' => ['pattern' => '/(*UTF)^\(?i(?:s)+\w$/', 'shorter' => '/(*UTF)^\(?is+\w$/', 'found' => '(isb', 'missed' => '(isB-'];
        yield 'a POSIX class, where those are kept to ASCII' => ['pattern' => '/(?aP)^[[:alpha:]]+-(?:a|b)$/u', 'shorter' => '/(?aP)^[[:alpha:]]+-[ab]$/u', 'found' => 'x-b', 'missed' => 'x-c'];
        yield 'a word character, where the POSIX classes are' => ['pattern' => '/(?aP)^\w+-(?:a|b)$/u', 'shorter' => '/(?aP)^\w+-[ab]$/u', 'found' => 'xé-b', 'missed' => 'xé-c'];
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string, found: int, locales: non-empty-list<string>}>
     */
    public static function provideRepeatsOfATypeOfTheLocale(): iterable
    {
        yield 'written before its own repeat' => ['pattern' => '/(*UTF)x\w\w*b/', 'shorter' => '/(*UTF)x\w+b/', 'subject' => 'xéb', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'in a group of its own' => ['pattern' => '/(*UTF)x(?:\w)+b/', 'shorter' => '/(*UTF)x\w+b/', 'subject' => 'xéb', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'a run of the others' => ['pattern' => '/(*UTF)x\W\W\W\Wb/', 'shorter' => '/(*UTF)x\W{4}b/', 'subject' => 'xééééb', 'found' => 0, 'locales' => self::LATIN1_LOCALES];
        yield 'a space before its own repeat' => ['pattern' => '/(*UTF)x\s\s*b/', 'shorter' => '/(*UTF)x\s+b/', 'subject' => "x\u{A0}b", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a class of the space in a group of its own' => ['pattern' => '/(*UTF)x(?:[\s])+\S+/', 'shorter' => '/(*UTF)x[\s]+\S+/', 'subject' => "x \u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a POSIX class of the space in a group of its own' => ['pattern' => '/(*UTF)(?:[[:space:]])?\S+/', 'shorter' => '/(*UTF)[[:space:]]?\S+/', 'subject' => "\u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a class of the word character in a group of its own' => ['pattern' => '/(*UTF)x(?:[\w])+\W+/', 'shorter' => '/(*UTF)x[\w]+\W+/', 'subject' => 'xéé', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'letters in a group of their own' => ['pattern' => '/(*UTF)x(?:é|è)+\W+/', 'shorter' => '/(*UTF)x[éè]+\W+/', 'subject' => 'xéé', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'a class of one letter, before its own repeat' => ['pattern' => '/(*UTF)x[é][é]*\W+/', 'shorter' => '/(*UTF)x(?:é)+\W+/', 'subject' => 'xéé', 'found' => 0, 'locales' => self::LATIN1_LOCALES];
        yield 'the no-break space in a group of its own' => ['pattern' => '/(*UTF)x(?:\x{A0})?\S+/', 'shorter' => '/(*UTF)x\x{A0}?\S+/', 'subject' => "x\u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a character written by its octal number' => ['pattern' => '/(*UTF)x(?:\o{240})?\S+/', 'shorter' => '/(*UTF)x\o{240}?\S+/', 'subject' => "x\u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a character written by three octal digits' => ['pattern' => '/(*UTF)x(?:\240)?\S+/', 'shorter' => '/(*UTF)x\240?\S+/', 'subject' => "x\u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a character written by its code point' => ['pattern' => '/(*UTF)x(?:\N{U+A0})?\S+/', 'shorter' => '/(*UTF)x\N{U+A0}?\S+/', 'subject' => "x\u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'what keeps a repeat of letters from the type' => ['pattern' => '/(*UTF)x[éè]+(?:y|z){0}\W+/', 'shorter' => '/(*UTF)x[éè]+\W+/', 'subject' => 'xéé', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'what keeps a repeat of spaces from the type' => ['pattern' => '/(*UTF)x[\s]+(?:y|z){0}\S+/', 'shorter' => '/(*UTF)x[\s]+\S+/', 'subject' => "x \u{A0}", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 'a horizontal space in a group of its own' => ['pattern' => '/(*UTF)x(?:\h)+\w/', 'shorter' => '/(*UTF)x\h+\w/', 'subject' => "x\u{A0}\u{A0}", 'found' => 1, 'locales' => self::LETTER_A0_LOCALES];
        yield 'a class of the horizontal space in a group of its own' => ['pattern' => '/(*UTF)x(?:[\h])+\w/', 'shorter' => '/(*UTF)x\h+\w/', 'subject' => "x\u{A0}\u{A0}", 'found' => 1, 'locales' => self::LETTER_A0_LOCALES];
        yield 'a vertical space in a group of its own' => ['pattern' => '/(*UTF)x(?:\v)+\w/', 'shorter' => '/(*UTF)x\v+\w/', 'subject' => "x\u{85}\u{85}", 'found' => 1, 'locales' => self::LETTER_A0_LOCALES];
        yield 'a newline sequence in a group of its own' => ['pattern' => '/(*UTF)x(?:\R)+\w/', 'shorter' => '/(*UTF)x\R+\w/', 'subject' => "x\u{85}\u{85}", 'found' => 1, 'locales' => self::LETTER_A0_LOCALES];
        yield 'a class of the micro sign, which has a third case' => ['pattern' => '/(*UTF)[µ]?\w/i', 'shorter' => '/(*UTF)(?:µ)?\w/i', 'subject' => 'é', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 's, which has a third case' => ['pattern' => '/(*UTF)(?:s)?\w/i', 'shorter' => '/(*UTF)s?\w/i', 'subject' => 'é', 'found' => 0, 'locales' => self::LATIN1_LOCALES];
        yield 'k under an i of its own, before a repeat no locale decides' => ['pattern' => '/(*UTF)(?i)(?:K)*\w[^,]*/', 'shorter' => '/(*UTF)(?i)K*\w[^,]*/', 'subject' => 'é', 'found' => 0, 'locales' => self::LATIN1_LOCALES];
        yield 'a word character an option keeps to ASCII, in a group of its own' => ['pattern' => '/(?aW)x(?:\w)+b/u', 'shorter' => '/(?aW)x\w+b/u', 'subject' => 'xéb', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'a word character every option keeps to ASCII, in a group of its own' => ['pattern' => '/(?a)x(?:\w)+b/u', 'shorter' => '/(?a)x\w+b/u', 'subject' => 'xéb', 'found' => 1, 'locales' => self::LATIN1_LOCALES];
        yield 'a space an option keeps to ASCII, before its own repeat' => ['pattern' => '/(?aS)x\s\s*b/u', 'shorter' => '/(?aS)x\s+b/u', 'subject' => "x\u{A0}b", 'found' => 1, 'locales' => self::SPACING_LOCALES];
        yield 's, before a word character an option keeps to ASCII' => ['pattern' => '/(?aW)(?:s)?\w/iu', 'shorter' => '/(?aW)s?\w/iu', 'subject' => 'é', 'found' => 0, 'locales' => self::LATIN1_LOCALES];
        yield 'all but a space, in a class' => ['pattern' => '/(*UTF)^[^\s]+$/', 'shorter' => '/(*UTF)^\S+$/', 'subject' => "\u{A0}", 'found' => 0, 'locales' => self::SPACING_LOCALES];
    }

    /**
     * @return iterable<string, array{pattern: string, shorter: string, subject: string, locales: non-empty-list<string>}>
     */
    public static function provideMembersALocaleTakesOut(): iterable
    {
        yield 'a byte beside all but a word character' => ['pattern' => '/[\W\xE9]/', 'shorter' => '/\W/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'the bytes past ASCII' => ['pattern' => '/[\W\x80-\xFF]/', 'shorter' => '/\W/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'a byte in a class of all but' => ['pattern' => '/[^\W\xE9]/', 'shorter' => '/\w/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'a character beside all but a word character, under UTF alone' => ['pattern' => '/(*UTF)^[\W\x{E9}]$/', 'shorter' => '/(*UTF)^\W$/', 'subject' => "\u{E9}", 'locales' => self::LATIN1_LOCALES];
        yield 'a word character alone in its class, under UTF alone' => ['pattern' => '/(*UTF)[\w]/', 'shorter' => '/(*UTF)\w/', 'subject' => "\u{E9}", 'locales' => self::LATIN1_LOCALES];
        yield 'a word character out of a class, under UTF alone' => ['pattern' => '/(*UTF)(?:\w|-)/', 'shorter' => '/(*UTF)[\w-]/', 'subject' => "\u{E9}", 'locales' => self::LATIN1_LOCALES];
        yield 'all but what is no word character, under UTF alone' => ['pattern' => '/(*UTF)[^\W]/', 'shorter' => '/(*UTF)\w/', 'subject' => "\u{E9}", 'locales' => self::LATIN1_LOCALES];
        yield 'all but a word character, under UTF alone' => ['pattern' => '/(*UTF)(?:^|[^\w])\w/', 'shorter' => '/(*UTF)(?:^|\W)\w/', 'subject' => "\u{E9}", 'locales' => self::CYRILLIC_LOCALES];
        yield 'what is no word character alone in its class, under UTF alone' => ['pattern' => '/(*UTF)(?:^|[\W])\w/', 'shorter' => '/(*UTF)(?:^|\W)\w/', 'subject' => "\u{E9}", 'locales' => self::CYRILLIC_LOCALES];
        yield 'what is no word character out of a class, under UTF alone' => ['pattern' => '/(*UTF)\w|(?:\W|-)x/', 'shorter' => '/(*UTF)\w|[\W-]x/', 'subject' => "\u{E9}", 'locales' => self::CYRILLIC_LOCALES];
        yield 'a byte beside all but a letter' => ['pattern' => '/[[:^alpha:]\xE9]/', 'shorter' => '/[[:^alpha:]]/', 'subject' => "\xE9", 'locales' => self::LATIN1_LOCALES];
        yield 'the no-break space beside all but a space' => ['pattern' => '/[\S\xA0]/', 'shorter' => '/\S/', 'subject' => "\xA0", 'locales' => self::SPACING_LOCALES];
        yield 'capitals beside small letters, under i' => ['pattern' => '/[a-zA-Z.]/i', 'shorter' => '/[a-z.]/i', 'subject' => 'I', 'locales' => self::TURKISH_LOCALES];
        yield 'small letters beside capitals, under i' => ['pattern' => '/[A-Za-z.]/i', 'shorter' => '/[A-Z.]/i', 'subject' => 'i', 'locales' => self::TURKISH_LOCALES];
        yield 'i in both cases, under i' => ['pattern' => '/[iI]/i', 'shorter' => '/i/i', 'subject' => 'I', 'locales' => self::TURKISH_LOCALES];
        yield 'i in both cases, the capital first, under i and u' => ['pattern' => '/[Ii]/iu', 'shorter' => '/I/iu', 'subject' => 'i', 'locales' => self::TURKISH_LOCALES];
        yield 'i in both cases, under i and u' => ['pattern' => '/[iI]/iu', 'shorter' => '/i/iu', 'subject' => 'I', 'locales' => self::TURKISH_LOCALES];
        yield 'a letter beside all but ASCII, under u' => ['pattern' => '/[é[:^ascii:]]/u', 'shorter' => '/[[:^ascii:]]/u', 'subject' => 'é', 'locales' => self::LATIN1_LOCALES];
        yield 'a letter beside all but ASCII, in a class of all but' => ['pattern' => '/[^é[:^ascii:]]/u', 'shorter' => '/[^[:^ascii:]]/u', 'subject' => 'é', 'locales' => self::LATIN1_LOCALES];
    }

    /**
     * Under "iu" PCRE2 reads the other case of an ASCII letter from the
     * tables of the locale where the letter stands alone, in a class or not,
     * and from Unicode in a class of several members. For a target that is
     * not C the two stay apart. Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideLettersReadAlone')]
    public function test_a_letter_read_alone_joins_no_other_for_a_locale(string $pattern, string $joined): void
    {
        $this->assertSame(preg_match($joined, 'I'), preg_match($pattern, 'I'), 'The tables of C tell the two apart.');
        $locale = setlocale(\LC_CTYPE, self::TURKISH_LOCALES);
        $told = 0 === preg_match('/i/i', 'I');
        $this->assertSame($told, preg_match($joined, 'I') !== preg_match($pattern, 'I'), \sprintf('%s and %s under %s.', $pattern, $joined, (string) $locale));

        // A machine with no such locale reads the target through another that is not C.
        $locale = false === $locale ? setlocale(\LC_CTYPE, 'C.UTF-8', 'C.utf8', 'en_US.UTF-8') : $locale;
        $this->assertIsString($locale);
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'locale' => $locale]));
        foreach ([true, false] as $verified) {
            $this->assertSame($pattern, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verified))->optimized);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, joined: string}>
     */
    public static function provideLettersReadAlone(): iterable
    {
        yield 'a class of a letter and a type' => ['pattern' => '/^(?:[i]|\d)$/iu', 'joined' => '/^[i\d]$/iu'];
        yield 'a type and a class of a letter' => ['pattern' => '/^(?:\d|[i])$/iu', 'joined' => '/^[\di]$/iu'];
        yield 'a class of a letter written as a range' => ['pattern' => '/^(?:[i-i]|\d)$/iu', 'joined' => '/^[i-i\d]$/iu'];
        yield 'two classes of a letter' => ['pattern' => '/^(?:[i]|[k])$/iu', 'joined' => '/^[ik]$/iu'];
        yield 'a class of a letter and one of two' => ['pattern' => '/^(?:[i]|[ab])$/iu', 'joined' => '/^[abi]$/iu'];
        yield 'two letters' => ['pattern' => '/^(?:i|k)$/iu', 'joined' => '/^[ik]$/iu'];
        yield 'a letter and a sign' => ['pattern' => '/^(?:i|=)$/iu', 'joined' => '/^[i=]$/iu'];
        yield 'a class of a letter written twice' => ['pattern' => '/^[ii]$/iu', 'joined' => '/^[i]$/iu'];
    }

    /**
     * Which letters a class holds under "iu" is not known for such a target:
     * beside a word character, which holds them all, they stay. Run apart, as
     * above.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_letters_beside_a_word_character_stay_for_a_locale(): void
    {
        foreach (['a' => 1, 'I' => 1, '-' => 0] as $subject => $found) {
            $this->assertSame($found, preg_match('/^[a-z\w]$/iu', $subject), $subject);
            $this->assertSame($found, preg_match('/^\w$/u', $subject), $subject);
        }
        $this->assertSame('/^\w$/u', (new Optimizer(RegexParser::create(['cache' => null])))->optimize('/^[a-z\w]$/iu')->optimized);

        $locale = setlocale(\LC_CTYPE, [...self::TURKISH_LOCALES, 'C.UTF-8', 'C.utf8', 'en_US.UTF-8']);
        $this->assertIsString($locale);
        $this->assertSame('/^[a-z\w]$/iu', (new Optimizer(RegexParser::create(['cache' => null, 'locale' => $locale])))->optimize('/^[a-z\w]$/iu')->optimized);
    }

    /**
     * What such a target loses is the letters alone: signs and digits join,
     * and so do letters no table of a locale reads, without "u" or "i".
     * Run apart, as above.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[DataProvider('provideWhatAnyLocaleJoins')]
    public function test_what_every_locale_reads_alike_is_joined(string $pattern, string $expected, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertSame(1, preg_match($expected, $subject));

        $locale = setlocale(\LC_CTYPE, [...self::TURKISH_LOCALES, 'C.UTF-8', 'C.utf8', 'en_US.UTF-8']);
        $this->assertIsString($locale);
        // Where the tables pair "i" with no "I", these tell a letter read
        // alone from one of a class.
        foreach ([$subject, 'i', 'I', 'j', 'J', 'k', 'K', 'l', 'L', '1K', '2k', '3k', '-'] as $read) {
            $this->assertSame(preg_match($pattern, $read), preg_match($expected, $read), \sprintf('%s and %s on "%s" under %s.', $pattern, $expected, $read, $locale));
        }
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'locale' => $locale]));
        $this->assertSame($expected, $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: false))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string}>
     */
    public static function provideWhatAnyLocaleJoins(): iterable
    {
        yield 'two digits' => ['pattern' => '/^(?:1|2)k$/iu', 'expected' => '/^[12]k$/iu', 'subject' => '2K'];
        yield 'two letters without u' => ['pattern' => '/^(?:i|k)$/i', 'expected' => '/^[ik]$/i', 'subject' => 'K'];
        yield 'two letters without i' => ['pattern' => '/^(?:i|k)$/u', 'expected' => '/^[ik]$/u', 'subject' => 'k'];
        yield 'two classes of letters' => ['pattern' => '/^(?:[ij]|[kl])$/iu', 'expected' => '/^[i-l]$/iu', 'subject' => 'L'];
    }

    /**
     * The rewriter merges the members of a word class, keeps their order
     * where they would only move, and never writes it "\w": no change it
     * records names a shorthand for it.
     */
    #[Test]
    #[DataProvider('provideWordClasses')]
    public function test_the_word_class_stays_a_class_for_the_rewriter(string $pattern, string $expected): void
    {
        $rewriter = new Rewriter();
        $rewritten = Regex::create(['cache' => null])->parse($pattern)->accept($rewriter);

        $this->assertSame($expected, $rewritten->accept(PatternPrinter::asWritten()));
        $this->assertSame([], array_values(array_filter($rewriter->changes(), static fn (string $change): bool => str_contains($change, '\\w'))));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string}>
     */
    public static function provideWordClasses(): iterable
    {
        yield 'the word class' => ['pattern' => '/[a-zA-Z0-9_]/', 'expected' => '/[a-zA-Z0-9_]/'];
        yield 'negated' => ['pattern' => '/[^_0-9A-Za-z]/', 'expected' => '/[^_0-9A-Za-z]/'];
        yield 'a member written twice' => ['pattern' => '/[a-zA-Z0-9__]/', 'expected' => '/[0-9A-Z_a-z]/'];
        yield 'one member more' => ['pattern' => '/[a-zA-Z0-9_-]/', 'expected' => '/[a-zA-Z0-9_-]/'];
        yield 'the underscore missing' => ['pattern' => '/[a-zA-Z0-9]/', 'expected' => '/[a-zA-Z0-9]/'];
        yield 'under u' => ['pattern' => '/[a-zA-Z0-9_]/u', 'expected' => '/[a-zA-Z0-9_]/u'];
        yield 'under (*UCP)' => ['pattern' => '/(*UCP)[a-zA-Z0-9_]/', 'expected' => '/(*UCP)[a-zA-Z0-9_]/'];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subjects: list<string>}>
     */
    public static function provideClasses(): iterable
    {
        yield 'the word class without u' => [
            'pattern' => '/^[a-zA-Z0-9_]+$/',
            'expected' => '/^[a-zA-Z0-9_]+$/',
            'subjects' => ["caf\xE9", 'cafe_1', '-'],
        ];

        yield 'the negated word class without u' => [
            'pattern' => '/^[^a-zA-Z0-9_]$/',
            'expected' => '/^[^a-zA-Z0-9_]$/',
            'subjects' => ["\xE9", '-', 'a'],
        ];

        yield 'the word class under u' => [
            'pattern' => '/^[a-zA-Z0-9_]+$/u',
            'expected' => '/^[a-zA-Z0-9_]+$/u',
            'subjects' => ['café', 'cafe_1'],
        ];

        yield 'the digits without u' => [
            'pattern' => '/^[0-9]+$/',
            'expected' => '/^\d+$/',
            'subjects' => ['2026', "\xB2", "\xBD"],
        ];

        yield 'the digits under (*UCP) in UTF mode' => [
            'pattern' => '/(*UTF)(*UCP)^[0-9]$/',
            'expected' => '/(*UTF)(*UCP)^[0-9]$/',
            'subjects' => ["\u{0663}", '3'],
        ];

        yield 'the digits merged into a class under (*UCP) in UTF mode' => [
            'pattern' => '/(*UTF)(*UCP)^(?:\d|[a])$/',
            'expected' => '/(*UTF)(*UCP)^[\da]$/',
            'subjects' => ["\u{0663}", '3', 'a'],
        ];
    }
}
