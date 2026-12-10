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

namespace PHPRegex\Tests\Unit\Lint\Rule\Support;

use PHPRegex\Linter\Rule\GroupIndex;
use PHPRegex\Linter\Rule\LintContext;
use PHPRegex\Linter\Rule\PatternInfo;
use PHPRegex\Linter\Rule\Support\EscapeJoin;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Node\LiteralNode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether brackets or a count keep a token apart from the text beside them
 * is read from the end of the text before them and the start of the text
 * after them, wherever they stand in the pattern. Each answer is the one a
 * reading of the whole text gives: the tokens looked for by regexes run
 * over all the text before the place and all the text after it, as the
 * rules read them when each rewrite copied the pattern on both sides.
 */
final class EscapeJoinTest extends TestCase
{
    /**
     * One byte of each kind the tokens are written with, and two they are
     * not: a backslash, a digit, a hex letter, the letters of "\x", "\g"
     * and "\N", a sign, an open brace, a comma and a space, then "}" and
     * "z".
     */
    private const KINDS = ['\\', '1', 'a', 'x', 'g', '+', 'N', '{', ',', ' ', '}', 'z'];

    /**
     * Texts that end with a token, or with what looks like one: escaped
     * and not, with every length of a reference, of a hex escape and of an
     * open count.
     */
    private const TOKENS = [
        '\\1', '\\12', '\\0', '\\01', '\\g1', '\\g-1', '\\g+12', '\\g', '\\g-', '\\x', '\\x4', '\\xA', '\\xf', '\\x41', '\\xg',
        '\\N', '\\\\N', '\\\\\\N', '\\\\1', '\\\\\\1', '\\\\\\\\1', 'z\\1', '\\\\x', '\\\\\\x4', 'z\\\\\\g-1',
        '{', '{2', '{2,', '{2,3', '{,', '{,3', '{ 2 , 3 ', "{\t2\t,\t", '\\{', '\\\\{', '\\\\\\{2', '\\\\\\\\{2,', 'a{2',
        '{2}', '{{', '{2{', '{a', '{-1', '{2,3,', '1', 'a',
    ];

    /**
     * Texts a token may go on with, or not: a digit, a hex digit, a count
     * in braces and what looks like one.
     */
    private const NEXTS = [
        '', '0', '9', 'a', 'F', 'g', 'G', 'z', '{', '{2}', '{2,}', '{2,3}', '{,3}', '{ 2 , 3 }', "{\t2\t}", '{,}', '{}',
        '{U+41}', '{x}', '{2', '{2,3', '}', ',', ',3}', ' 2', ' }', "\t,", ' z', '0z', 'az', 'z0', '\\', '+',
    ];

    /**
     * Pieces of tokens and of the text around them, for the sources drawn
     * at random: every byte a token is written with stands in one.
     */
    private const PIECES = [
        '\\', '\\\\', '\\1', '\\12', '\\0', '\\g', '\\g1', '\\g-1', '\\g+2', '\\x', '\\x4', '\\xA', '\\xf', '\\N',
        '{', '{2', '{2,', '{2,3', '{,', '{,3', '{ 2 , 3 ', "{\t2\t", '}', ',', ' ', "\t", '+', '-',
        '0', '3', '9', '5', '6', '7', '8', 'b', 'c', 'd', 'e', 'B', 'C', 'D', 'E', 'F', 'g', 'x', 'N', 'U', 'G', 'X',
        'z', '(', ')', '[', ']', '*', '?', '|', "\n", "\0", "\xC3\xA9", '{U+41}', '{2}', '{2,3}', '{,3}', '{ 2 }',
    ];

    /**
     * What a rewrite may write in place of the brackets or the count.
     */
    private const INSIDES = ['', '0', '7', 'a', 'F', 'g', 'z', '{2}', '{x}', '2}', ',3}', ' 2', '}', '\\1', '\\g-1', '\\x', '\\xa', '\\N', '{', '{2,', 'a{', '\\\\1', '\\\\\\1'];

    private const OPEN_BRACES = '/(?<!\\\\)(?:\\\\\\\\)*+\{[ \t]*+(?:[0-9]++[ \t]*+)?(?:,[ \t]*+(?:[0-9]++[ \t]*+)?)?\z/';

    private const BRACE_CONTINUATION = '/^[ \t]*+[0-9,}]/';

    private const MATCH_ANYTHING_ESCAPE = '/(?<!\\\\)(?:\\\\\\\\)*+\\\\N\z/';

    private const COUNT = '/^\{[ \t]*+(?:[0-9]++[ \t]*+(?:,[ \t]*+(?:[0-9]++[ \t]*+)?)?|,[ \t]*+[0-9]++[ \t]*+)\}/';

    private const ESCAPE = '/(?<!\\\\)(?:\\\\\\\\)*+\\\\(?<escape>[0-9]+|g[+-]?[0-9]+|x[0-9A-Fa-f]?)\z/';

    /**
     * Every source of up to three bytes, one of each kind, with every two
     * offsets from before its start to past its end: a token that starts
     * the source, one that ends it, and the offsets outside it.
     */
    #[Test]
    public function test_every_place_of_a_short_source_is_read_as_the_whole_text_reads_it(): void
    {
        $differences = [];
        $places = 0;
        $separated = 0;
        foreach (self::textsOfUpTo(3) as $source) {
            $length = \strlen($source);
            for ($start = -1; $start <= $length + 1; $start++) {
                for ($end = -1; $end <= $length + 1; $end++) {
                    $places++;
                    $expected = self::wholeTextSeparates($source, $start, $end, '');
                    $separated += (int) $expected;
                    if ($expected !== EscapeJoin::separatesBetween($source, $start, $end, '')) {
                        $differences[] = \sprintf('%s from %d to %d', var_export($source, true), $start, $end);
                    }
                }
            }
        }

        $this->assertSame([], \array_slice($differences, 0, 10));
        // The tokens are found: the two readings do not agree on "no".
        $this->assertSame([66_009, 621], [$places, $separated]);
    }

    /**
     * Every text of up to three bytes before each kind of byte, then each
     * token before each text it may go on with: read alone, read where
     * they stand in a source on either side of brackets, and read with one
     * of the two written in place of the brackets.
     */
    #[Test]
    public function test_every_token_is_read_as_the_whole_text_reads_it(): void
    {
        $pairs = [];
        foreach (self::textsOfUpTo(3) as $text) {
            foreach (self::textsOfUpTo(1) as $next) {
                $pairs[] = [$text, $next];
            }
        }

        foreach (self::TOKENS as $text) {
            foreach (self::NEXTS as $next) {
                $pairs[] = [$text, $next];
            }
        }

        $differences = [];
        $joined = 0;
        foreach ($pairs as [$text, $next]) {
            $expected = self::wholeTextExtends($text, $next);
            $joined += (int) $expected;
            $start = 1 + \strlen($text);
            $readings = [
                'alone' => EscapeJoin::extends($text, $next),
                'on either side of brackets' => EscapeJoin::separatesBetween('z'.$text.'()'.$next, $start, $start + 2, ''),
                'the next text written' => EscapeJoin::separatesBetween('z'.$text.'()', $start, $start + 2, $next),
                'the text written' => EscapeJoin::separatesBetween('()'.$next, 0, 2, $text),
            ];
            foreach ($readings as $reading => $answer) {
                if ($expected !== $answer) {
                    $differences[] = var_export($text, true).' before '.var_export($next, true).', '.$reading;
                }
            }
        }

        $this->assertSame([], \array_slice($differences, 0, 10));
        $this->assertSame([26_023, 812], [\count($pairs), $joined]);
    }

    /**
     * Sources of pieces of tokens drawn at random, each byte a token is
     * written with among them, a rewrite written at each of their offsets:
     * nothing, or a text that may end with a token or go on one. The
     * entry that takes the offsets of a node answers alike.
     */
    #[Test]
    public function test_random_sources_are_read_as_the_whole_text_reads_them(): void
    {
        mt_srand(20261209);
        $differences = [];
        $separated = 0;
        for ($round = 0; $round < 3000; $round++) {
            $source = '';
            for ($pieces = mt_rand(0, 8); $pieces > 0; $pieces--) {
                $source .= self::PIECES[mt_rand(0, \count(self::PIECES) - 1)];
            }

            $context = new LintContext(new PatternInfo('', '/', '', false, $source), new GroupIndex(0, [], [], [], false), new CharSetAnalyzer());
            for ($start = 0, $length = \strlen($source); $start <= $length; $start++) {
                $end = mt_rand($start, $length);
                $inside = self::INSIDES[mt_rand(0, \count(self::INSIDES) - 1)];
                $expected = self::wholeTextSeparates($source, $start, $end, $inside);
                $separated += (int) $expected;
                if ($expected !== EscapeJoin::separatesBetween($source, $start, $end, $inside)
                    || $expected !== EscapeJoin::separates(new LiteralNode('', $start, $end), $inside, $context)
                ) {
                    $differences[] = \sprintf('%s from %d to %d, %s written', var_export($source, true), $start, $end, var_export($inside, true));
                }
            }
        }

        $this->assertSame([], \array_slice($differences, 0, 10));
        $this->assertGreaterThan(1000, $separated);
    }

    /**
     * A tree may come without the source it was parsed from: its offsets
     * then point past the end of an empty text, which holds no token, and
     * no byte is read there.
     */
    #[Test]
    public function test_offsets_past_the_end_of_the_source_read_no_text(): void
    {
        $context = new LintContext(new PatternInfo('', '/', '', false), new GroupIndex(0, [], [], [], false), new CharSetAnalyzer());
        $node = new LiteralNode('', 4, 9);

        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        });

        try {
            $answers = [
                EscapeJoin::separates($node, '0', $context),
                EscapeJoin::separates($node, '\1', $context),
                EscapeJoin::separates($node, '', $context),
                // The token ends the source: an offset past it reads it whole.
                EscapeJoin::separatesBetween('\1', 9, 9, '0'),
            ];
        } finally {
            restore_error_handler();
        }

        $this->assertSame([false, false, false, true], $answers);
    }

    /**
     * Every text of up to $length bytes, one of each kind.
     *
     * @return list<string>
     */
    private static function textsOfUpTo(int $length): array
    {
        $texts = [''];
        $longest = [''];
        for ($size = 1; $size <= $length; $size++) {
            $longer = [];
            foreach ($longest as $text) {
                foreach (self::KINDS as $kind) {
                    $longer[] = $text.$kind;
                }
            }

            array_push($texts, ...$longer);
            $longest = $longer;
        }

        return $texts;
    }

    /**
     * EscapeJoin::separatesBetween() over the whole text on each side of
     * the place.
     */
    private static function wholeTextSeparates(string $source, int $start, int $end, string $inside): bool
    {
        $before = substr($source, 0, max(0, $start));
        $after = substr($source, max(0, $end));

        if ('' === $inside) {
            return self::wholeTextExtends($before, $after);
        }

        return self::wholeTextExtends($before, $inside) || self::wholeTextExtends($inside, $after);
    }

    /**
     * EscapeJoin::extends() with each regex run over all of the text.
     */
    private static function wholeTextExtends(string $text, string $next): bool
    {
        if ('' === $next) {
            return false;
        }

        if (str_starts_with($next, '{') && 1 === preg_match(self::MATCH_ANYTHING_ESCAPE, $text)) {
            return 1 !== preg_match(self::COUNT, $next);
        }

        if (1 === preg_match(self::OPEN_BRACES, $text) && 1 === preg_match(self::BRACE_CONTINUATION, $next)) {
            return true;
        }

        if (1 !== preg_match(self::ESCAPE, $text, $matches)) {
            return false;
        }

        return str_starts_with($matches['escape'], 'x') ? ctype_xdigit($next[0]) : ctype_digit($next[0]);
    }
}
