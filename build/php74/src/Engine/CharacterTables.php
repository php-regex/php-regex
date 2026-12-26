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

namespace PHPRegex\Parser\Engine;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Text\Bytes;

/**
 * The character tables PCRE2 compiles a pattern with, as PHP hands them to
 * it: PCRE2's own under "C", and under any other LC_CTYPE locale a call of
 * setlocale() names, those pcre2_maketables() builds from what the C
 * library says of each byte under it. They decide the other case of each
 * byte, and the bytes each type and POSIX name holds without UCP.
 *
 * The tables of a locale are read from the engine itself, once a process:
 * LC_CTYPE is set to the locale for the time of the read, and set back
 * after it. PHP starts under "C.UTF-8" with PCRE2's own tables, which the
 * name does not bring back where the C library reads that locale past
 * ASCII, as macOS does: "C" is set back there, which keeps the tables PHP
 * compiled with before the read.
 *
 * @internal
 */
final class CharacterTables
{
    private static ?self $builtIn = null;
    /**
     * The tables read, by the locale name asked for and the one the C
     * library gave: as many as there are locales named.
     *
     * @var array<string, self>
     */
    private static array $read = [];
    /**
     * What pairsEveryLetter() answers, null before it is first asked.
     */
    private ?bool $pairsEveryLetter = null;
    public string $locale;
    private string $casesBefore143;
    /**
     * The locale whose tables are PCRE2's own.
     */
    public const BUILT_IN = 'C';

    /**
     * The names whose bytes the tables give, each with the class member
     * that reads them.
     */
    private const MEMBERS = [
        'd' => '\d',
        's' => '\s',
        'w' => '\w',
        'alpha' => '[:alpha:]',
        'lower' => '[:lower:]',
        'upper' => '[:upper:]',
        'alnum' => '[:alnum:]',
        'ascii' => '[:ascii:]',
        'blank' => '[:blank:]',
        'cntrl' => '[:cntrl:]',
        'digit' => '[:digit:]',
        'graph' => '[:graph:]',
        'print' => '[:print:]',
        'punct' => '[:punct:]',
        'space' => '[:space:]',
        'word' => '[:word:]',
        'xdigit' => '[:xdigit:]',
    ];

    /**
     * The bytes of each name in PCRE2's own tables (pcre2_chartables.c).
     */
    private const BUILT_IN_BYTES = [
        'd' => [[0x30, 0x39]],
        's' => [[0x09, 0x0D], [0x20, 0x20]],
        'w' => [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]],
        'alpha' => [[0x41, 0x5A], [0x61, 0x7A]],
        'lower' => [[0x61, 0x7A]],
        'upper' => [[0x41, 0x5A]],
        'alnum' => [[0x30, 0x39], [0x41, 0x5A], [0x61, 0x7A]],
        'ascii' => [[0x00, 0x7F]],
        'blank' => [[0x09, 0x09], [0x20, 0x20]],
        'cntrl' => [[0x00, 0x1F], [0x7F, 0x7F]],
        'digit' => [[0x30, 0x39]],
        'graph' => [[0x21, 0x7E]],
        'print' => [[0x20, 0x7E]],
        'punct' => [[0x21, 0x2F], [0x3A, 0x40], [0x5B, 0x60], [0x7B, 0x7E]],
        'space' => [[0x09, 0x0D], [0x20, 0x20]],
        'word' => [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]],
        'xdigit' => [[0x30, 0x39], [0x41, 0x46], [0x61, 0x66]],
    ];

    /**
     * The names PHP starts under, with PCRE2's own tables.
     */
    private const STARTING_LOCALES = ['C', 'POSIX', 'C.UTF-8', 'C.utf8'];

    /**
     * The longest locale name setlocale() takes.
     */
    private const MAX_NAME_LENGTH = 254;

    private string $casesFrom1043;

    /**
     * @var array<string, list<array{0: int, 1: int}>>
     */
    private array $bytes;

    /**
     * @var array<int, true>
     */
    private array $unsettled = [];

    /**
     * @param string                                     $locale         the name the C library gives the locale
     * @param string                                     $casesBefore143 the other case of each byte, one byte each, as
     *                                                                   pcre2_maketables() before 10.43 writes it
     * @param string                                     $casesFrom1043  the same, as 10.43 and later write it
     * @param array<string, list<array{0: int, 1: int}>> $bytes          the bytes of each name, as ranges
     * @param array<int, true>                           $unsettled      the bytes whose other case the interpreter
     *                                                                   reads otherwise than a class
     */
    private function __construct(string $locale, string $casesBefore143, string $casesFrom1043, array $bytes, array $unsettled = [])
    {
        $this->locale = $locale;
        $this->casesBefore143 = $casesBefore143;
        $this->casesFrom1043 = $casesFrom1043;
        $this->bytes = $bytes;
        $this->unsettled = $unsettled;
    }

    /**
     * PCRE2's own tables, which PHP compiles with under "C".
     */
    public static function builtIn(): self
    {
        if (null === self::$builtIn) {
            $otherCases = '';
            for ($byte = 0; $byte < 256; ++$byte) {
                $otherCases .= \chr((function () use ($byte) {
                    switch (true) {
                        case true === ($byte >= 0x41 && $byte <= 0x5A):
                            return $byte + 0x20;
                        case true === ($byte >= 0x61 && $byte <= 0x7A):
                            return $byte - 0x20;
                        default:
                            return $byte;
                    }
                })());
            }

            self::$builtIn = new self(self::BUILT_IN, $otherCases, $otherCases, self::BUILT_IN_BYTES);
        }

        return self::$builtIn;
    }

    /**
     * The tables PHP compiles with under the locale, read once a process.
     *
     * @throws InvalidRegexOptionException when the machine cannot set the locale
     */
    public static function forLocale(string $locale): self
    {
        if (self::BUILT_IN === $locale) {
            return self::builtIn();
        }

        if (isset(self::$read[$locale])) {
            return self::$read[$locale];
        }

        StaticCaches::register(self::class, static function (): void {
            self::$read = [];
        });

        $tables = self::read($locale);
        self::$read[$tables->locale] = $tables;

        return self::$read[$locale] = $tables;
    }

    /**
     * Tables given for a locale, which forLocale() answers in place of
     * those the engine would build under it: the other case of each byte,
     * one byte each, as 10.43 and later write it, and before 10.43 when it
     * differs; the bytes of each name given, PCRE2's own for the others.
     *
     * @internal a test asks for tables this machine cannot build
     *
     * @param list<int>                                  $unsettled the bytes whose other case the interpreter
     *                                                              reads otherwise than a class
     * @param array<string, list<array{0: int, 1: int}>> $bytes     the bytes of a name, as ranges
     */
    public static function useTables(string $locale, string $casesFrom1043, array $unsettled = [], ?string $casesBefore143 = null, array $bytes = []): void
    {
        self::$read[$locale] = new self($locale, $casesBefore143 ?? $casesFrom1043, $casesFrom1043, $bytes + self::BUILT_IN_BYTES, array_fill_keys($unsettled, true));
    }

    /**
     * The locale PHP compiles under now, as the C library names it: "C"
     * where PHP uses PCRE2's own tables, as it does from its start. A
     * program that names a starting locale to setlocale(), "C.UTF-8", has
     * PHP compile with the tables the C library gives it, which macOS's
     * read past ASCII: the name is then the locale's.
     */
    public static function current(): string
    {
        $locale = \function_exists('setlocale') ? setlocale(\LC_CTYPE, '0') : false;
        if (false === $locale || self::BUILT_IN === $locale) {
            return self::BUILT_IN;
        }

        return \in_array($locale, self::STARTING_LOCALES, true) && !self::readsPastAscii() ? self::BUILT_IN : $locale;
    }

    /**
     * The other case of a byte, or the byte itself, as the tables of the
     * release judged hold it.
     */
    public function otherCase(int $byte, PcreTarget $target): int
    {
        $other = $this->casesFrom1043[$byte];

        return \ord($other === $this->casesBefore143[$byte] || $target->supports(PcreFeature::CasePastOneByteLeftOutOfTheTables()) ? $other : $this->casesBefore143[$byte]);
    }

    /**
     * The other case of a byte, or the byte itself, where every caseless
     * item reads it alike on every release: null where the tables of
     * either side of 10.43 hold it otherwise, or where the interpreter,
     * which compares a character matched alone by the small letters of the
     * tables, takes a byte a class of it leaves out.
     */
    public function settledOtherCase(int $byte): ?int
    {
        return isset($this->unsettled[$byte]) || $this->casesBefore143[$byte] !== $this->casesFrom1043[$byte] ? null : \ord($this->casesFrom1043[$byte]);
    }

    /**
     * The other case of a byte, or the byte itself, as a class of several
     * bytes is compiled with it on every release: null where the tables of
     * either side of 10.43 hold it otherwise. What the interpreter reads
     * of a character matched alone, which settledOtherCase() answers for,
     * does not reach such a class.
     */
    public function classOtherCase(int $byte): ?int
    {
        return $this->casesBefore143[$byte] !== $this->casesFrom1043[$byte] ? null : \ord($this->casesFrom1043[$byte]);
    }

    /**
     * Whether the tables of either side of 10.43 give the second byte as
     * the other case of the first.
     */
    public function mayPair(int $byte, int $other): bool
    {
        return \chr($other) === $this->casesFrom1043[$byte] || \chr($other) === $this->casesBefore143[$byte];
    }

    /**
     * The letters of ASCII that match themselves alone when they are read
     * alone under i and UTF, small and capital, as keys. PCRE2 compares a
     * letter written alone, "i", "\x69", "[i]" or "[^i]", by these tables,
     * UTF or not, where a class of several characters and a back-reference
     * read Unicode's cases: under glibc's tr_TR.UTF-8, whose tables give
     * "i" and "I" no other case, "/^I$/iu" does not match "i", and
     * "/^[IJ]$/iu" does. A letter is one of them where the tables settle
     * its case and its capital's, and pair neither with the other nor both
     * with one byte. "k" and "s", which Unicode also pairs with the Kelvin
     * sign and the long s, are compared by Unicode's cases whatever the
     * tables say.
     *
     * @return array<int, true>
     */
    public function lettersOfOneCase(): array
    {
        $letters = [];
        foreach (Bytes::split('abcdefghijlmnopqrtuvwxyz') as $letter) {
            $small = \ord($letter);
            $capital = $small - 0x20;
            $ofSmall = $this->settledOtherCase($small);
            $ofCapital = $this->settledOtherCase($capital);
            if (null !== $ofSmall && null !== $ofCapital && $capital !== $ofSmall && $small !== $ofCapital && $ofSmall !== $ofCapital) {
                $letters[$capital] = true;
                $letters[$small] = true;
            }
        }

        return $letters;
    }

    /**
     * The locale whose tables decide the other case of a letter of ASCII
     * read alone under "i" and UTF: the one named, or the one in force; "C"
     * where its tables pair each letter with its capital, as PCRE2's own do
     * and those of most locales. Those that leave letters of one case
     * (see lettersOfOneCase()) do not, nor those that do not settle one, as
     * "a" under macOS's kk_KZ.PT154.
     */
    public static function pairingLetters(?string $locale): string
    {
        $locale ??= \function_exists('setlocale') ? setlocale(\LC_CTYPE, '0') : false;
        if (false === $locale || \in_array($locale, self::STARTING_LOCALES, true)) {
            return self::BUILT_IN;
        }

        return self::forLocale($locale)->pairsEveryLetter() ? self::BUILT_IN : $locale;
    }

    /**
     * Whether every caseless item reads the other case of every byte alike
     * on every release: no byte's settledOtherCase() is null. Those of
     * glibc's tr_TR.ISO-8859-9 settle them all; those of macOS's
     * tr_TR.ISO8859-9 leave "I", "i" and 0xDD, which its interpreter reads
     * otherwise.
     */
    public function settlesEveryCase(): bool
    {
        return [] === $this->unsettled && $this->casesBefore143 === $this->casesFrom1043;
    }

    /**
     * The bytes a type ("d", "s", "w") or a POSIX name holds, as ranges.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function bytesOf(string $name): array
    {
        return $this->bytes[$name] ?? [];
    }

    /**
     * Runs the read with the engine compiling under the locale's tables:
     * LC_CTYPE set to the locale for the time of the read, then set back as
     * the tables are read. Where the locale is the current one, the read
     * runs as it is.
     *
     * @param \Closure(): void $read
     *
     * @throws InvalidRegexOptionException when the machine cannot set the locale
     */
    public static function under(string $locale, \Closure $read): void
    {
        if ($locale === self::current()) {
            $read();

            return;
        }

        self::withLocale($locale, static function () use ($read): void {
            $read();
        });
    }

    /**
     * Whether the tables settle each letter of ASCII and its capital as the
     * other case of one another: worked out once, for it is asked before
     * each answer kept is looked for.
     */
    private function pairsEveryLetter(): bool
    {
        if (null === $this->pairsEveryLetter) {
            $this->pairsEveryLetter = true;
            for ($capital = 0x41; $this->pairsEveryLetter && $capital <= 0x5A; ++$capital) {
                $small = $capital + 0x20;
                $this->pairsEveryLetter = $this->settledOtherCase($capital) === $small && $this->settledOtherCase($small) === $capital;
            }
        }

        return $this->pairsEveryLetter;
    }

    /**
     * Whether the tables PHP compiles with now give a byte past ASCII a
     * class: PCRE2's own give none.
     */
    private static function readsPastAscii(): bool
    {
        $bytes = '';
        for ($byte = 0x80; $byte <= 0xFF; ++$byte) {
            $bytes .= \chr($byte);
        }

        return 1 === LibraryPcre::match('/[[:graph:][:space:][:cntrl:]]/', $bytes);
    }

    /**
     * @throws InvalidRegexOptionException when the machine cannot set the locale
     */
    private static function read(string $locale): self
    {
        $tables = self::builtIn();
        self::withLocale($locale, static function (string $set) use (&$tables): void {
            if (self::BUILT_IN !== $set) {
                $tables = self::probe($set, self::readsOneByteACharacter());
            }
        });

        return $tables;
    }

    /**
     * @param \Closure(string): void $read given the name the C library gives the locale
     *
     * @throws InvalidRegexOptionException when the machine cannot set the locale
     */
    private static function withLocale(string $locale, \Closure $read): void
    {
        $refused = new InvalidRegexOptionException(\sprintf('"locale" names "%s", which this machine cannot set: install it, or name one that "locale -a" lists.', $locale), 'locale');
        // "0" asks setlocale() for the current locale, and "" for the one
        // the environment names: neither names one.
        if (\in_array($locale, ['', '0'], true) || \strlen($locale) > self::MAX_NAME_LENGTH || false !== strpos($locale, "\0") || !\function_exists('setlocale')) {
            throw $refused;
        }

        $previous = setlocale(\LC_CTYPE, '0');
        $before = self::BUILT_IN === $previous ? null : self::probe();

        try {
            $set = setlocale(\LC_CTYPE, $locale);
            if (false === $set) {
                throw $refused;
            }

            $read($set);
        } finally {
            self::restore($previous, $before);
        }
    }

    /**
     * Set the locale back, and with it the tables PHP compiled with: the
     * tables a starting locale's name brings differ from PCRE2's own where
     * the C library reads it past ASCII, which "C" brings back.
     *
     * @param string|false $previous
     */
    private static function restore($previous, ?self $before): void
    {
        if (false === $previous || false === setlocale(\LC_CTYPE, $previous)) {
            setlocale(\LC_CTYPE, self::BUILT_IN);

            return;
        }

        if (null !== $before && $before->sameAs(self::builtIn()) && !self::probe()->sameAs($before)) {
            setlocale(\LC_CTYPE, self::BUILT_IN);
        }
    }

    /**
     * The tables the engine compiles with now: the bytes each name holds,
     * matched in a subject of every byte, and the other case of each byte
     * a caseless class of it adds. A byte that is neither a capital nor a
     * small letter is its own other case. The tables of a locale named
     * know too the letters the interpreter reads otherwise than a class;
     * those in force, read under "C" to be set back, need not.
     *
     * @param bool $oneByte whether the C library reads the locale one byte a
     *                      character, where the case of a byte is a byte
     */
    private static function probe(string $locale = self::BUILT_IN, bool $oneByte = true): self
    {
        $subject = '';
        for ($byte = 0; $byte < 256; ++$byte) {
            $subject .= \chr($byte);
        }

        $bytes = [];
        foreach (self::MEMBERS as $name => $member) {
            $bytes[$name] = self::ranges((string) LibraryPcre::replace('/[^'.$member.']/', '', $subject));
        }

        $otherCases = $subject;
        $unsettled = [];
        foreach (array_merge($bytes['upper'] ?? [], $bytes['lower'] ?? []) as [$low, $high]) {
            for ($byte = $low; $byte <= $high; ++$byte) {
                // The class holds the byte, its other case, and the NUL byte
                // with its own.
                $held = (string) LibraryPcre::replace(\sprintf('/[^\x00\x%02x]/i', $byte), '', $subject);
                $other = trim(str_replace(\chr($byte), '', $held), "\0");
                $otherCases[$byte] = '' === $other ? \chr($byte) : $other[0];

                // The interpreter compares a letter matched alone by the
                // small letters of the tables (pcre2_match.c), which may
                // lower a third byte to the same one: "\xDD" with "I" to "i"
                // under tr_TR.ISO8859-9 on macOS.
                if (self::BUILT_IN !== $locale && '' !== str_replace([\chr($byte), $otherCases[$byte]], '', (string) LibraryPcre::replace(\sprintf('/(*NO_JIT)(*NO_START_OPT)(?!\x%02x)[\x00-\xff]/i', $byte), '', $subject))) {
                    $unsettled[$byte] = true;
                }
            }
        }

        // Before 10.43 pcre2_maketables() keeps the low byte of a case past
        // 255, from 10.43 the small letter itself. Where the C library reads
        // more than one byte a character, as under UTF-8 on macOS, it gives
        // a byte read as a code point its Unicode capital, which may be past
        // 255 (ÿ, U+0178): the tables of the other side of 10.43 than the
        // engine read hold that byte otherwise.
        $before = $from = $otherCases;
        $running = PcreTarget::runtime()->supports(PcreFeature::CasePastOneByteLeftOutOfTheTables());
        foreach ($oneByte ? [] : $bytes['lower'] ?? [] as [$low, $high]) {
            for ($byte = $low; $byte <= $high; ++$byte) {
                $capital = mb_ord(mb_convert_case((string) mb_chr($byte, 'UTF-8'), \MB_CASE_UPPER_SIMPLE, 'UTF-8'), 'UTF-8');
                if (false === $capital || $capital <= 0xFF) {
                    continue;
                }

                $lowByte = \chr($capital % 0x100);
                if ($running && \chr($byte) === $otherCases[$byte]) {
                    $before[$byte] = $lowByte;
                } elseif (!$running && $lowByte === $otherCases[$byte]) {
                    $from[$byte] = \chr($byte);
                }
            }
        }

        return new self($locale, $before, $from, $bytes, $unsettled);
    }

    /**
     * Whether the C library reads the current locale one byte a character,
     * as it reads ASCII, the ISO 8859 sets, the Windows code pages and
     * KOI8: the case it gives a byte is then a byte.
     */
    private static function readsOneByteACharacter(): bool
    {
        $codeset = \function_exists('nl_langinfo') && \defined('CODESET') ? nl_langinfo(\CODESET) : false;

        return \is_string($codeset) && 1 === LibraryPcre::match('/^(?:(?:US-)?ASCII|ANSI_X3\.4-1968|ISO[-_]?8859-[0-9]+|CP12[0-9]{2}|WINDOWS-12[0-9]{2}|KOI8-[A-Z]+)$/i', $codeset);
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private static function ranges(string $held): array
    {
        $ranges = [];
        $start = null;
        $end = -2;
        for ($index = 0, $length = \strlen($held); $index < $length; ++$index) {
            $byte = \ord($held[$index]);
            if ($end + 1 !== $byte) {
                if (null !== $start) {
                    $ranges[] = [$start, $end];
                }

                $start = $byte;
            }

            $end = $byte;
        }

        if (null !== $start) {
            $ranges[] = [$start, $end];
        }

        return $ranges;
    }

    private function sameAs(self $other): bool
    {
        return $this->casesFrom1043 === $other->casesFrom1043 && $this->bytes === $other->bytes;
    }
}
