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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under UTF, PCRE2 compares a letter of ASCII written alone, "i", "\x69",
 * "[i]", "[i-i]" or "[^i]", by the tables of the locale it compiles under,
 * where a class of several characters, "[ij]", "[ii]" or "[i-j]", reads
 * Unicode's cases; the proof and the heuristics read them so. Under glibc's
 * tr_TR.UTF-8, whose tables give "i" and "I" no other case, the branches
 * of "(?:i|I)+$" take no character in common and the loop is linear, where
 * under C it is exponential; "[^i]" takes "I" there, and "(?:[^i]+I)+$" is
 * exponential, where under C it is linear. "k" and "s" keep both cases,
 * Unicode pairing them with the Kelvin sign and the long s whatever the
 * tables say, and so does a character past ASCII.
 *
 * Engine, glibc's tr_TR.UTF-8 (Debian, locale-gen): PHP 8.2.36 with PCRE2
 * 10.40, 8.3.37 with 10.42, 8.4.28 and 8.5.13 with 10.44, 8.4.28 and 8.5.4
 * with the system's 10.46, the JIT on and off: "/^I$/iu" does not match
 * "i", "[i]", "[i-i]" and "[^i]" are read as "i", "[ij]", "[ii]" and
 * "[i-j]" take "I", "k", "[k]" and "s" take "K" and "S", "/^\x{e9}$/iu"
 * matches "\u{c9}". One attempt without the JIT nor the
 * possession PCRE2 adds, on 8, 16 then 32 times the unit and "!", PHP
 * 8.4.28 with PCRE2 10.44, takes 19, 35 then 67 steps for "(?:i|I)+$" on
 * "i" (1,023 then 262,143 on 8 then 16 under C), 10, 18 then 34 for
 * "(?:i+I)+$" on "iI" (3,194 then 7,049,156 under C), 1, 1 then 1 for
 * "i+I+$" on "I" (30, 122 then 498 under C), and 89 then 4,181 for
 * "(?:[^i]+I)+$" on "I" (2, 2 then 2 under C); after "x", 1,024 steps on 8
 * then more than ten times as many on 16 for "^([m-y])(?:[ij]|I)+\1$" on "I",
 * and 32, 124 then 500 for "^([m-y])[ij]+I+\1$" on "I". macOS's kk_KZ.PT154,
 * whose tables pair no letter, reads every letter but "k" and "s" so with
 * PHP 8.4.28 and PCRE2 10.49, "(?:j|J)+$" among them.
 */
final class RedosLettersOfOneCaseUnderUtfTest extends TestCase
{
    use InstalledLocales;

    /**
     * The locales whose tables may give a letter no other case: glibc's
     * tr_TR.UTF-8 leaves "i" and "I" alone, macOS's pairs them; macOS's
     * kk_KZ.PT154 pairs no letter. The engine says which, row by row.
     */
    private const LOCALES = [CharacterTables::BUILT_IN, 'tr_TR.UTF-8', 'kk_KZ.PT154'];

    /**
     * The tables a test gives, ASCII's cases but for "i" and "I", which
     * have no other case, as under glibc's tr_TR.UTF-8.
     */
    private const GIVEN = 'xx_XX.UTF8TR';

    /**
     * The letters whose case a set is compared on, and one with none.
     */
    private const LETTERS = ['i', 'I', 'j', 'J', 'k', 'K', 's', 'S', 'x'];

    #[Test]
    #[DataProvider('provideLoopsTheEngineDecides')]
    public function test_a_letter_written_alone_is_read_as_the_engine_reads_it_under_the_locale(string $pattern, string $unit, string $locale): void
    {
        if (CharacterTables::BUILT_IN !== $locale) {
            $this->requiresLocale($locale, $pattern);
        }

        // Oracle: one attempt on 8, 16 then 32 times the unit and "!". Ten
        // times the steps from 8 to 16 is exponential; three times from
        // each length to the next, quadratic.
        $steps = [];
        $exponential = false;
        CharacterTables::under($locale, static function () use ($pattern, $unit, &$steps, &$exponential): void {
            $pinned = PcreAttemptSteps::pinned($pattern);
            $steps[] = PcreAttemptSteps::steps($pinned, str_repeat($unit, 8).'!');
            $exponential = false === PcreAttemptSteps::searchUnderLimit($pinned, str_repeat($unit, 16).'!', 10 * $steps[0]);
            if (!$exponential) {
                $steps[] = PcreAttemptSteps::steps($pinned, str_repeat($unit, 16).'!');
                $steps[] = PcreAttemptSteps::steps($pinned, str_repeat($unit, 32).'!');
            }
        });

        $expected = match (true) {
            $exponential => RedosSeverity::Critical,
            $steps[2] >= 3 * $steps[1] && $steps[1] >= 3 * $steps[0] => RedosSeverity::Medium,
            default => RedosSeverity::Safe,
        };

        $analysis = Regex::create(['cache' => null, 'locale' => $locale])->redos($pattern);
        $this->assertSame($expected, $analysis->severity, \sprintf('%s under %s, where the engine takes %s steps%s', $pattern, $locale, implode(', ', $steps), $exponential ? ' then more than ten times as many' : ''));
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string, locale: string}>
     */
    public static function provideLoopsTheEngineDecides(): iterable
    {
        $rows = [
            'a small and a capital i, as branches' => ['/(?:i|I)+$/iu', 'i'],
            'a small and a capital j, as branches' => ['/(?:j|J)+$/iu', 'j'],
            'a small and a capital k, as branches' => ['/(?:k|K)+$/iu', 'k'],
            'a class of a small i alone and a capital I, as branches' => ['/(?:[i]|I)+$/iu', 'i'],
            'a range of a small i alone and a capital I, as branches' => ['/(?:[i-i]|I)+$/iu', 'i'],
            'an escaped small i and a capital I, as branches' => ['/(?:\x69|I)+$/iu', 'i'],
            'a class of two letters and a capital I, as branches' => ['/(?:[ij]|I)+$/iu', 'I'],
            'a small i in its own case and a capital read caselessly, as branches' => ['/(?:i|(?i:I))+$/u', 'i'],
            'a small and a capital e with an acute accent, as branches' => ['/(?:é|É)+$/iu', 'é'],
            'a run of small i, then a capital, in a loop' => ['/(?:i+I)+$/iu', 'iI'],
            'a run of anything but a small i, then a capital I, in a loop' => ['/(?:[^i]+I)+$/iu', 'I'],
            'a run of anything but a capital I, then a small i, in a loop' => ['/(?:[^I]+i)+$/iu', 'i'],
            'a run of small i, then a run of capitals' => ['/i+I+$/iu', 'I'],
        ];

        foreach (self::LOCALES as $locale) {
            foreach ($rows as $name => [$pattern, $unit]) {
                yield $name.', '.$locale => ['pattern' => $pattern, 'unit' => $unit, 'locale' => $locale];
            }
        }
    }

    /**
     * Under tables a test gives, as few machines hold a locale that gives
     * a letter no other case: "i" and "I" match themselves alone there,
     * every other letter both its cases.
     * The engine cannot be asked: preg_match reads only the tables of a
     * locale the machine holds. Rows of the same kinds are checked against
     * it under the installed locales, in
     * test_a_letter_written_alone_is_read_as_the_engine_reads_it_under_the_locale().
     */
    #[Test]
    #[DataProvider('provideLoopsUnderGivenTables')]
    public function test_a_letter_written_alone_is_read_from_given_tables(string $pattern, RedosSeverity $severity): void
    {
        self::giveTables();

        $analysis = Regex::create(['cache' => null, 'locale' => self::GIVEN])->redos($pattern);
        $this->assertSame($severity, $analysis->severity, $pattern.' is "'.$analysis->headline().'"');
    }

    /**
     * @return iterable<string, array{pattern: string, severity: RedosSeverity}>
     */
    public static function provideLoopsUnderGivenTables(): iterable
    {
        yield 'a small and a capital i, as branches' => ['pattern' => '/(?:i|I)+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a small and a capital j, as branches' => ['pattern' => '/(?:j|J)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a small and a capital k, as branches' => ['pattern' => '/(?:k|K)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a class of a small i alone and a capital I, as branches' => ['pattern' => '/(?:[i]|I)+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a range of a small i alone and a capital I, as branches' => ['pattern' => '/(?:[i-i]|I)+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a range of two letters and a capital I, as branches' => ['pattern' => '/(?:[i-j]|I)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'an escaped small i and a capital I, as branches' => ['pattern' => '/(?:\x69|I)+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a class of two letters and a capital I, as branches' => ['pattern' => '/(?:[ij]|I)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a small i in its own case and a capital read caselessly, as branches' => ['pattern' => '/(?:i|(?i:I))+$/u', 'severity' => RedosSeverity::Safe];
        yield 'a small and a capital e with an acute accent, as branches' => ['pattern' => '/(?:é|É)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a run of small i, then a capital, in a loop' => ['pattern' => '/(?:i+I)+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a run of small j, then a capital, in a loop' => ['pattern' => '/(?:j+J)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a run of anything but a small i, then a capital I, in a loop' => ['pattern' => '/(?:[^i]+I)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a run of anything but a capital I, then a small i, in a loop' => ['pattern' => '/(?:[^I]+i)+$/iu', 'severity' => RedosSeverity::Critical];
        yield 'a run of anything but a small j, then a capital J, in a loop' => ['pattern' => '/(?:[^j]+J)+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a run of small i, then a run of capitals' => ['pattern' => '/i+I+$/iu', 'severity' => RedosSeverity::Safe];
        yield 'a run of small j, then a run of capitals' => ['pattern' => '/j+J+$/iu', 'severity' => RedosSeverity::Medium];
    }

    /**
     * Outside the proof, a backreference among them, the heuristics read
     * the same cases: the branches or the runs of a loop meet where the
     * engine reads a character both take.
     */
    #[Test]
    #[DataProvider('provideHeuristicLoopsTheEngineDecides')]
    public function test_the_heuristics_read_a_letter_written_alone_as_the_engine_reads_it_under_the_locale(string $pattern, string $unit, string $locale): void
    {
        if (CharacterTables::BUILT_IN !== $locale) {
            $this->requiresLocale($locale, $pattern);
        }

        // Oracle: one attempt on "x", then 8, 16 then 32 times the unit
        // and "!", read as above.
        $steps = [];
        $exponential = false;
        CharacterTables::under($locale, static function () use ($pattern, $unit, &$steps, &$exponential): void {
            $pinned = PcreAttemptSteps::pinned($pattern);
            $steps[] = PcreAttemptSteps::steps($pinned, 'x'.str_repeat($unit, 8).'!');
            $exponential = false === PcreAttemptSteps::searchUnderLimit($pinned, 'x'.str_repeat($unit, 16).'!', 10 * $steps[0]);
            if (!$exponential) {
                $steps[] = PcreAttemptSteps::steps($pinned, 'x'.str_repeat($unit, 16).'!');
                $steps[] = PcreAttemptSteps::steps($pinned, 'x'.str_repeat($unit, 32).'!');
            }
        });

        $expected = match (true) {
            $exponential => RedosSeverity::Critical,
            $steps[2] >= 3 * $steps[1] && $steps[1] >= 3 * $steps[0] => RedosSeverity::Medium,
            default => RedosSeverity::Safe,
        };

        $analysis = Regex::create(['cache' => null, 'locale' => $locale])->redos($pattern);
        $this->assertSame($expected, $analysis->severity, \sprintf('%s under %s, where the engine takes %s steps%s', $pattern, $locale, implode(', ', $steps), $exponential ? ' then more than ten times as many' : ''));
    }

    /**
     * @return iterable<string, array{pattern: string, unit: string, locale: string}>
     */
    public static function provideHeuristicLoopsTheEngineDecides(): iterable
    {
        $rows = [
            'a small and a capital i, as branches' => ['/^([m-y])(?:i|I)+\1$/iu', 'i'],
            'a class of a small i alone and a capital I, as branches' => ['/^([m-y])(?:[i]|I)+\1$/iu', 'i'],
            'a range of a small i alone and a capital I, as branches' => ['/^([m-y])(?:[i-i]|I)+\1$/iu', 'i'],
            'a class of two letters and a capital I, as branches' => ['/^([m-y])(?:[ij]|I)+\1$/iu', 'I'],
            'a range of two letters and a capital I, as branches' => ['/^([m-y])(?:[i-j]|I)+\1$/iu', 'I'],
            'a small and a capital k, as branches' => ['/^([m-y])(?:k|K)+\1$/iu', 'k'],
            'a class of two letters and a capital K, as branches' => ['/^([m-y])(?:[jk]|K)+\1$/iu', 'K'],
            'a run of two letters, then a run of capital I' => ['/^([m-y])[ij]+I+\1$/iu', 'I'],
            'a run of small i, then a run of two capitals' => ['/^([m-y])i+[IJ]+\1$/iu', 'i'],
            'a run of small k, then a run of capitals' => ['/^([m-y])k+K+\1$/iu', 'K'],
        ];

        foreach (self::LOCALES as $locale) {
            foreach ($rows as $name => [$pattern, $unit]) {
                yield $name.', '.$locale => ['pattern' => $pattern, 'unit' => $unit, 'locale' => $locale];
            }
        }
    }

    /**
     * The characters the heuristics read an atom with are those the engine
     * matches with it, among the letters: a letter alone has the case of
     * the tables, "k" and "s" Unicode's, and a class of several characters
     * Unicode's.
     */
    #[Test]
    #[DataProvider('provideAtomsTheEngineDecides')]
    public function test_a_set_holds_the_letters_the_engine_matches_under_the_locale(string $atom, string $locale): void
    {
        if (CharacterTables::BUILT_IN !== $locale) {
            $this->requiresLocale($locale, $atom);
        }

        // Oracle: the letters the atom matches under the locale, by the JIT
        // where it is on and by the interpreter.
        $matched = ['' => [], '(*NO_JIT)' => []];
        CharacterTables::under($locale, static function () use ($atom, &$matched): void {
            foreach (array_keys($matched) as $path) {
                foreach (self::LETTERS as $letter) {
                    if (1 === preg_match('/'.$path.'^'.$atom.'$/iu', $letter)) {
                        $matched[$path][] = $letter;
                    }
                }
            }
        });

        $label = \sprintf('%s under %s', $atom, $locale);
        $this->assertSame($matched[''], $matched['(*NO_JIT)'], \sprintf('Oracle: both paths of the engine read %s alike, matching %s.', $label, json_encode($matched)));

        $this->assertSame($matched[''], self::lettersOf($atom, $locale), $label);
    }

    /**
     * @return iterable<string, array{atom: string, locale: string}>
     */
    public static function provideAtomsTheEngineDecides(): iterable
    {
        foreach (self::LOCALES as $locale) {
            foreach (self::atoms() as $name => $atom) {
                yield $name.', '.$locale => ['atom' => $atom, 'locale' => $locale];
            }
        }
    }

    /**
     * Under tables a test gives, as above.
     * The engine cannot be asked: preg_match reads only the tables of a
     * locale the machine holds. The same atoms are checked against it under
     * the installed locales, in
     * test_a_set_holds_the_letters_the_engine_matches_under_the_locale().
     *
     * @param list<string> $letters the letters the atom's set holds
     */
    #[Test]
    #[DataProvider('provideAtomsUnderGivenTables')]
    public function test_a_set_holds_the_letters_given_tables_match(string $atom, array $letters): void
    {
        self::giveTables();

        $this->assertSame($letters, self::lettersOf($atom, self::GIVEN), $atom);
    }

    /**
     * @return iterable<string, array{atom: string, letters: list<string>}>
     */
    public static function provideAtomsUnderGivenTables(): iterable
    {
        $letters = [
            'a small i' => ['i'],
            'a capital I' => ['I'],
            'a class of a small i alone' => ['i'],
            'a class of a capital I alone' => ['I'],
            'a range of a small i alone' => ['i'],
            'an escaped small i' => ['i'],
            'anything but a small i' => ['I', 'j', 'J', 'k', 'K', 's', 'S', 'x'],
            'a class of two letters' => ['i', 'I', 'j', 'J'],
            'a class of two capitals' => ['i', 'I', 'j', 'J'],
            'a range of two letters' => ['i', 'I', 'j', 'J'],
            'a class of a small i twice' => ['i', 'I'],
            'a quoted class of two letters' => ['i', 'I', 'j', 'J'],
            'anything but two letters' => ['k', 'K', 's', 'S', 'x'],
            'anything but a small and a capital i' => ['j', 'J', 'k', 'K', 's', 'S', 'x'],
            'a small j' => ['j', 'J'],
            'a small k' => ['k', 'K'],
            'a class of a small k alone' => ['k', 'K'],
            'a capital S' => ['s', 'S'],
            'a class of a small k and a small s' => ['k', 'K', 's', 'S'],
        ];

        foreach (self::atoms() as $name => $atom) {
            yield $name => ['atom' => $atom, 'letters' => $letters[$name]];
        }
    }

    /**
     * Each atom read alone under iu: letters written alone, and classes of
     * several characters.
     *
     * @return array<string, string>
     */
    private static function atoms(): array
    {
        return [
            'a small i' => 'i',
            'a capital I' => 'I',
            'a class of a small i alone' => '[i]',
            'a class of a capital I alone' => '[I]',
            'a range of a small i alone' => '[i-i]',
            'an escaped small i' => '\x69',
            'anything but a small i' => '[^i]',
            'a class of two letters' => '[ij]',
            'a class of two capitals' => '[IJ]',
            'a range of two letters' => '[i-j]',
            'a class of a small i twice' => '[ii]',
            'a quoted class of two letters' => '[\Qij\E]',
            'anything but two letters' => '[^ij]',
            'anything but a small and a capital i' => '[^iI]',
            'a small j' => 'j',
            'a small k' => 'k',
            'a class of a small k alone' => '[k]',
            'a capital S' => 'S',
            'a class of a small k and a small s' => '[ks]',
        ];
    }

    /**
     * The letters of LETTERS the heuristics read the atom with, under iu
     * and the locale.
     *
     * @return list<string>
     */
    private static function lettersOf(string $atom, string $locale): array
    {
        $regex = RegexParser::create(['cache' => null])->parse('/'.$atom.'/iu');
        $set = CharSetAnalyzer::forRegex($regex, true, $locale)->firstChars($regex);

        return array_values(array_filter(self::LETTERS, static fn (string $letter): bool => $set->intersects(ByteCharSet::fromChar($letter))));
    }

    /**
     * Gives tables under GIVEN: ASCII's cases but for "i" and "I", which
     * have no other case.
     */
    private static function giveTables(): void
    {
        $table = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $table .= \chr(0x49 === $byte || 0x69 === $byte || !Ascii::isAlpha(\chr($byte)) ? $byte : $byte ^ 0x20);
        }

        CharacterTables::useTables(self::GIVEN, $table);
    }
}
