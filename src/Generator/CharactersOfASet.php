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

namespace PHPRegex\Generator;

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Engine\PcreEngine;

/**
 * The characters a set matches, a class, an escape or a property, as the
 * running engine answers for a few it is asked about: usual ones first, so
 * that a string drawn from them reads well.
 *
 * A set is asked about once: written with the modes it is read under, it
 * holds the same characters whatever the pattern it stands in.
 *
 * @internal
 */
final class CharactersOfASet
{
    /**
     * Characters from the common scripts and categories, tried first.
     */
    public const COMMON = "aZ09_ .,!+\t\n\x00\u{7f}éÀÿ×αΩЖжאب٣कক中あアク한ก\u{301}\u{200b}\u{2028}\u{a0}\u{3000}€∑«»¿\u{e000}\u{378}😀Ａ\u{ff10}";

    /**
     * The printable characters of ASCII: a wider draw gives those of them
     * a set holds, each as often as the others.
     */
    public const PRINTABLE = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';

    /**
     * Printable characters, letters, digits and marks in turn: tried first
     * where a character must also fit what stands beside it.
     */
    private const USUAL = "a b-c.x,Y:Z!0?1/2_9+@#=*%&~'\"()[]{}<>|\\^\$;\t\n\r";

    /**
     * What was found, by the set, its modes and what was asked of it.
     *
     * @var array<string, list<string>>
     */
    private static array $found = [];

    /**
     * @var array<int, string>
     */
    private static array $codePointChunks = [];

    public function __construct(private readonly PcreEngine $engine) {}

    /**
     * Up to eight characters the escape "\p{...}", or an extended class,
     * matches: common ones first, then the whole range, one chunk at a time;
     * bytes without UTF mode. None when the engine refuses it. The usual
     * characters come before them all where $usualFirst asks: a character
     * that must also fit what stands beside it is a printable one where
     * one fits. A wider draw asks for more than eight.
     *
     * @return list<string>
     */
    public function heldBy(string $set, bool $unicode, string $delimiter = '/', bool $usualFirst = false, int $most = 8): array
    {
        $key = ($unicode ? 'u' : 'b').($usualFirst ? '+' : '').(8 === $most ? '' : $most.'*').$set;
        if (isset(self::$found[$key])) {
            return self::$found[$key];
        }

        // A written class escapes its "/", so "/" delimits it.
        $pattern = $delimiter.$set.$delimiter.($unicode ? 'u' : '');
        $found = [];
        foreach (self::chunks($unicode, $usualFirst) as $chunk) {
            $matches = $this->engine->matchAll($pattern, $chunk);
            if (null === $matches) {
                break;
            }

            foreach ($matches as $character) {
                $found[$character] = true;
                if (\count($found) >= $most) {
                    break 2;
                }
            }
        }

        return self::keep($key, array_map(strval(...), array_keys($found)));
    }

    /**
     * What a negated class gives: the first usual character it holds;
     * where it holds none of them, as a class of a few control characters,
     * up to eight of the characters the engine finds in it. None where the
     * class cannot be compiled into a pattern of its own.
     *
     * @return list<string>
     */
    public function outside(string $negatedClass, bool $unicode, bool $caseless): array
    {
        $key = ($unicode ? 'u' : 'b').($caseless ? '^i' : '^').$negatedClass;

        return self::$found[$key] ?? self::keep($key, $this->charactersOutside($negatedClass, $unicode, $caseless));
    }

    /**
     * Whether no character matches the set, read under the options a
     * pattern opens with and its modifiers. False too where the engine
     * gives no answer.
     */
    public function holdsNothing(string $set, string $opening, string $modifiers, bool $unicode): bool
    {
        $key = ($unicode ? 'u' : 'b').'?'.$modifiers.' '.$opening.$set;
        if (isset(self::$found[$key])) {
            return [] === self::$found[$key];
        }

        foreach (self::chunks($unicode, false) as $chunk) {
            $match = $this->engine->match("\x01".$opening.$set."\x01".$modifiers, $chunk);
            if (null === $match->matched) {
                return false;
            }
            if ($match->matched) {
                self::keep($key, ['one']);

                return false;
            }
        }

        return [] === self::keep($key, []);
    }

    /**
     * The characters a wider draw takes one of for a set: the printable
     * characters of ASCII it holds and, where they are fewer than eight, up
     * to sixty-four the engine finds in it.
     *
     * @return list<string>
     */
    public function printableFirst(string $set, bool $unicode): array
    {
        $key = ($unicode ? 'u' : 'b').'*'.$set;
        if (isset(self::$found[$key])) {
            return self::$found[$key];
        }

        $found = [];
        foreach ($this->engine->matchAll("\x01".$set."\x01".($unicode ? 'u' : ''), self::PRINTABLE) ?? [] as $character) {
            $found[$character] = true;
        }
        if (\count($found) < 8) {
            foreach ($this->heldBy($set, $unicode, "\x01", false, 64) as $character) {
                $found[$character] = true;
            }
        }

        // A digit alone is a number as a key: a string again.
        return self::keep($key, array_map(strval(...), array_keys($found)));
    }

    /**
     * @return list<string>
     */
    private function charactersOutside(string $negatedClass, bool $unicode, bool $caseless): array
    {
        $candidates = [
            'a', 'b', 'c', 'd', 'e',
            'A', 'B', 'C', 'D', 'E',
            '0', '1', '2', '3', '4',
            '!', '?', '_', '-', ' ', "\t",
        ];
        if ($unicode) {
            // One character each under "u" alone: read as bytes, the class
            // would take the first of them and the others would follow it
            // into the sample. A class of bytes that holds none of the
            // above is asked for its bytes, the high ones included.
            $candidates = [...$candidates, 'é', '☃'];
        }

        // The class as it reads where it stands: caseless under "i". Written
        // back, it holds no control character but as its escape.
        $classPattern = "\x01".$negatedClass."\x01".($caseless ? 'i' : '').($unicode ? 'u' : '');
        foreach ($candidates as $candidate) {
            if (true === $this->engine->match($classPattern, $candidate)->matched) {
                return [$candidate];
            }
        }

        return $this->heldBy(($caseless ? '(?i)' : '').$negatedClass, $unicode, "\x01");
    }

    /**
     * @param list<string> $characters
     *
     * @return list<string>
     */
    private static function keep(string $key, array $characters): array
    {
        self::$found = StaticCaches::makeRoom(self::$found);
        StaticCaches::register(self::class, self::clearCaches(...));

        return self::$found[$key] = $characters;
    }

    /**
     * The chunks are bounded by the code points, 272 of them; what was
     * found by StaticCaches::MAX_ENTRIES.
     */
    private static function clearCaches(): void
    {
        self::$found = [];
        self::$codePointChunks = [];
    }

    /**
     * The texts the engine is asked about, in turn: the usual characters
     * where asked, then every code point in UTF mode, every byte without.
     *
     * @return \Generator<int, string>
     */
    private static function chunks(bool $unicode, bool $usualFirst): \Generator
    {
        if ($usualFirst) {
            yield self::USUAL;
        }

        if (!$unicode) {
            yield implode('', array_map(\chr(...), range(0, 255)));

            return;
        }

        foreach (self::codePointChunks() as $chunk) {
            yield $chunk;
        }
    }

    /**
     * Common characters first, then every code point but the surrogates,
     * 4096 at a time, built once.
     *
     * @return \Generator<int, string>
     */
    private static function codePointChunks(): \Generator
    {
        yield self::COMMON;

        for ($start = 0; $start <= 0x10FFFF; $start += 4096) {
            if (!isset(self::$codePointChunks[$start])) {
                $chunk = '';
                for ($codePoint = $start; $codePoint < $start + 4096 && $codePoint <= 0x10FFFF; $codePoint++) {
                    if ($codePoint < 0xD800 || $codePoint > 0xDFFF) {
                        $chunk .= mb_chr($codePoint, 'UTF-8');
                    }
                }
                StaticCaches::register(self::class, self::clearCaches(...));
                self::$codePointChunks[$start] = $chunk;
            }

            yield self::$codePointChunks[$start];
        }
    }
}
