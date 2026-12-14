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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Tests\Support\WrittenPatternOracle;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pattern written for the oldest release of Rust's regex crate it runs
 * on, from 1.9 to 1.13.2. What an old release reads otherwise is written
 * otherwise for it, and what only a newer one reads is refused before it:
 *
 * - before 1.13.2 the crate reads an item every alternative starts with
 *   once for all of them, "ab*b|ab*c" as "ab*(?:b|c)", and finds "abbc"
 *   in "abbc" where PCRE finds "abb": the item is written another way in
 *   the first alternative, which the crate no longer takes for the same;
 * - before 1.13.1 it may report a match that starts too late, which no
 *   spelling avoids: the result says so in a note;
 * - "\b{start}" and "\b{end}" come with 1.10, the Unicode 16 scripts with
 *   1.11, and no release knows the Unicode 17 ones.
 *
 * Each pattern below was run by the transpiler oracle in the crate as a
 * project locked it on the day of 1.9.6, of 1.13.0 and of 1.13.2, on the
 * subjects preg_match() is run on.
 */
final class RustRegexVersionTest extends TestCase
{
    use PcreGates;
    use PhpUnitForwardCompat;
    use WrittenPatternOracle;

    private const LATE_START = 'Before 1.13.1 the regex crate may report a match that starts too late: "(baa|a+)" finds "aa" in "xbaax", where PCRE finds "baa", and no spelling of a pattern avoids it. regex-automata 0.4.16 fixes it: run "cargo update -p regex-automata" (regex 1.10 or later), then name regex 1.13.1 or later as the version to write for, and this note goes.';

    private const REWRITTEN = 'Wrote "%s" at offset %d as "%s": every alternative starts with it, and before 1.13.2 the regex crate then reads it once for all of them, which may change the match found. For regex 1.13.2 or later it is written as it is.';

    private const ASCII_TYPES = 'Wrote \d, \w, \s and \b for ASCII: without u PCRE reads them in ASCII, where Rust regex reads Unicode.';

    private const CRLF_MODE = 'Wrote (*ANYCRLF) as the flag R, the CRLF mode of Rust regex: "." takes neither "\r" nor "\n", and under m "^" and "$" read a line ended by "\r\n", "\r" or "\n".';

    private const INSIDE_CRLF = 'Under (*ANYCRLF) PCRE2 also reads a line start after the "\r" of "\r\n" and a line end before its "\n", where Rust regex reads neither between the two: the two differ on a subject holding "\r\n", as "\s$" under m finds the "\r" of "a\r\nb" in PCRE2 and nothing in Rust regex.';

    private const MALFORMED = '"rustRegexVersion" must be a release of the regex crate from 1.9 on, as "1.10" or "1.13.2", "%s" given.';

    #[Test]
    public function test_no_version_reads_as_the_oldest_accepted(): void
    {
        $this->assertNull((new TranspileOptions())->rustRegexVersion);
        $this->assertSame('1.10', (new TranspileOptions(rustRegexVersion: '1.10'))->rustRegexVersion);

        // Oracle: PCRE stops at the first alternative that matches, and reads
        // the pattern written for an old release alike.
        $this->assertSame('abb', $this->pcreMatch('/ab*b|ab*c/', 'abbc'));
        $this->assertPcreReadsTheWrittenPatternAlike('/ab*b|ab*c/', 'a(?:b+)?b|ab*c', ['abbc', 'abc', 'ac', 'ab']);

        $regex = Regex::create(['cache' => null]);
        $default = $regex->transpile('/ab*b|ab*c/', 'rust');
        $this->assertSame('a(?:b+)?b|ab*c', $default->pattern);
        $this->assertSame('r"a(?:b+)?b|ab*c"', $default->literal);
        $this->assertSame([\sprintf(self::REWRITTEN, 'b*', 1, '(?:b+)?'), self::LATE_START], $default->notes);
        $this->assertSame([], $default->warnings);

        foreach ([null, '1.9', '1.9.0'] as $version) {
            $result = $regex->transpile('/ab*b|ab*c/', 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($default->pattern, $result->pattern, 'Rust regex '.var_export($version, true));
            $this->assertSame($default->notes, $result->notes, 'Rust regex '.var_export($version, true));
        }
    }

    /**
     * @param list<string>                     $subjects the first one a subject the crate reads otherwise before 1.13.2 with the item left as written
     * @param list<?array{int, int}>           $spans    what preg_match() finds in the first subject, byte offsets
     * @param list<array{string, int, string}> $items    each item written another way: as the pattern writes it, where, and as written
     */
    #[Test]
    #[DataProvider('provideSharedLeadingItems')]
    public function test_rewrites_a_repeat_every_branch_starts_with_before_1_13_2(string $pattern, string $before, string $from, array $subjects, array $spans, array $items): void
    {
        // The two letters fold to each other in the PCRE2 the row was read on.
        $this->requiresPcre2For($pattern, ['10.40' => ["/\u{DF}x*x|\\x{1E9E}x*y/iu"]]);

        // Oracle: what PCRE finds, and that it reads both spellings alike.
        $this->assertSame($spans, self::spans($pattern, $subjects[0]), 'Oracle: '.$pattern);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $before, $subjects);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $from, $subjects);

        $regex = Regex::create(['cache' => null]);
        foreach (['1.9', '1.9.6', '1.10', '1.11.3', '1.13', '1.13.0', '1.13.1'] as $version) {
            $result = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($before, $result->pattern, 'Rust regex '.$version);
            foreach ($items as [$item, $offset, $written]) {
                $this->assertContains(\sprintf(self::REWRITTEN, $item, $offset, $written), $result->notes, 'Rust regex '.$version);
            }
        }

        foreach (['1.13.2', '1.13.3', '1.14'] as $version) {
            $result = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($from, $result->pattern, 'Rust regex '.$version);
            $this->assertSame([], array_values(array_filter($result->notes, static fn (string $note): bool => str_starts_with($note, 'Wrote "') || str_starts_with($note, 'Before 1.13.1'))), 'Rust regex '.$version);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, before: string, from: string, subjects: list<string>, spans: list<?array{int, int}>, items: list<array{string, int, string}>}>
     */
    public static function provideSharedLeadingItems(): iterable
    {
        yield 'a star' => ['pattern' => '/ab*b|ab*c/', 'before' => 'a(?:b+)?b|ab*c', 'from' => 'ab*b|ab*c', 'subjects' => ['abbc', 'abc', 'ac', 'abbb'], 'spans' => [[0, 3]], 'items' => [['b*', 1, '(?:b+)?']]];
        yield 'a star of the dot' => ['pattern' => '/.*foo|.*bar/', 'before' => '(?:.+)?foo|.*bar', 'from' => '.*foo|.*bar', 'subjects' => ['foo bar', 'bar foo', 'xbar'], 'spans' => [[0, 3]], 'items' => [['.*', 0, '(?:.+)?']]];
        yield 'a plus' => ['pattern' => '/ab+b|ab+c/', 'before' => 'abb*b|ab+c', 'from' => 'ab+b|ab+c', 'subjects' => ['abbc', 'abc', 'abb'], 'spans' => [[0, 3]], 'items' => [['b+', 1, 'bb*']]];
        yield 'an option' => ['pattern' => '/ab?b|ab?c/', 'before' => 'a(?:b|)b|ab?c', 'from' => 'ab?b|ab?c', 'subjects' => ['abc', 'abb', 'ac'], 'spans' => [[0, 2]], 'items' => [['b?', 1, '(?:b|)']]];
        yield 'a count from one' => ['pattern' => '/ab{1,3}b|ab{1,3}c/', 'before' => 'abb{0,2}b|ab{1,3}c', 'from' => 'ab{1,3}b|ab{1,3}c', 'subjects' => ['abbc', 'abbbbc', 'abc'], 'spans' => [[0, 3]], 'items' => [['b{1,3}', 1, 'bb{0,2}']]];
        yield 'a count from two' => ['pattern' => '/ab{2,4}b|ab{2,4}c/', 'before' => 'ab{2}b{0,2}b|ab{2,4}c', 'from' => 'ab{2,4}b|ab{2,4}c', 'subjects' => ['abbbc', 'abbc', 'abbbbbc'], 'spans' => [[0, 4]], 'items' => [['b{2,4}', 1, 'b{2}b{0,2}']]];
        yield 'a count from zero' => ['pattern' => '/ab{0,3}b|ab{0,3}c/', 'before' => 'a(?:b{1,3})?b|ab{0,3}c', 'from' => 'ab{0,3}b|ab{0,3}c', 'subjects' => ['abbc', 'abc', 'ac'], 'spans' => [[0, 3]], 'items' => [['b{0,3}', 1, '(?:b{1,3})?']]];
        yield 'a count without bound' => ['pattern' => '/ab{2,}b|ab{2,}c/', 'before' => 'ab{2}b*b|ab{2,}c', 'from' => 'ab{2,}b|ab{2,}c', 'subjects' => ['abbbc', 'abbc', 'abbb'], 'spans' => [[0, 4]], 'items' => [['b{2,}', 1, 'b{2}b*']]];
        yield 'a count that is a plus' => ['pattern' => '/a{1,}a|a+c/', 'before' => 'aa*a|a+c', 'from' => 'a{1,}a|a+c', 'subjects' => ['aac', 'aaac', 'aa'], 'spans' => [[0, 2]], 'items' => [['a{1,}', 0, 'aa*']]];
        yield 'a count that is a star' => ['pattern' => '/a{0,}a|a*c/', 'before' => '(?:a+)?a|a*c', 'from' => 'a{0,}a|a*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['a{0,}', 0, '(?:a+)?']]];
        yield 'a lazy star' => ['pattern' => '/a*?b|a*?a/', 'before' => '(?:a+?)??b|a*?a', 'from' => 'a*?b|a*?a', 'subjects' => ['ab', 'aab', 'a'], 'spans' => [[0, 2]], 'items' => [['a*?', 0, '(?:a+?)??']]];
        yield 'a lazy plus' => ['pattern' => '/a+?b|a+?a/', 'before' => 'aa*?b|a+?a', 'from' => 'a+?b|a+?a', 'subjects' => ['aab', 'aa', 'ab'], 'spans' => [[0, 3]], 'items' => [['a+?', 0, 'aa*?']]];
        yield 'a lazy option' => ['pattern' => '/a??ab|a??a/', 'before' => '(?:|a)ab|a??a', 'from' => 'a??ab|a??a', 'subjects' => ['aab', 'aaba', 'a'], 'spans' => [[0, 3]], 'items' => [['a??', 0, '(?:|a)']]];
        yield 'a lazy count' => ['pattern' => '/a{1,3}?ab|a{1,3}?a/', 'before' => 'aa{0,2}?ab|a{1,3}?a', 'from' => 'a{1,3}?ab|a{1,3}?a', 'subjects' => ['aaab', 'aaaab', 'aa'], 'spans' => [[0, 4]], 'items' => [['a{1,3}?', 0, 'aa{0,2}?']]];
        yield 'a lazy count from zero' => ['pattern' => '/a{0,3}?ab|a{0,3}?a/', 'before' => '(?:a{1,3}?)??ab|a{0,3}?a', 'from' => 'a{0,3}?ab|a{0,3}?a', 'subjects' => ['aab', 'aaab', 'a'], 'spans' => [[0, 3]], 'items' => [['a{0,3}?', 0, '(?:a{1,3}?)??']]];
        yield 'a lazy count without bound' => ['pattern' => '/a{2,}?ab|a{2,}?a/', 'before' => 'a{2}a*?ab|a{2,}?a', 'from' => 'a{2,}?ab|a{2,}?a', 'subjects' => ['aaaab', 'aaaaab', 'aaa'], 'spans' => [[0, 5]], 'items' => [['a{2,}?', 0, 'a{2}a*?']]];
        yield 'a group of alternatives' => ['pattern' => '/(?:a|ab)c|(?:a|ab)b/', 'before' => '(?:a|ab|ab)c|(?:a|ab)b', 'from' => '(?:a|ab)c|(?:a|ab)b', 'subjects' => ['abc', 'abb', 'ac'], 'spans' => [[0, 3]], 'items' => [['a|ab', 3, 'a|ab|ab']]];
        yield 'a count of a group of alternatives' => ['pattern' => '/(?:a|ab){2}c|(?:a|ab){2}b/', 'before' => '(?:a|ab|ab){2}c|(?:a|ab){2}b', 'from' => '(?:a|ab){2}c|(?:a|ab){2}b', 'subjects' => ['aabc', 'abab', 'aac'], 'spans' => [[0, 4]], 'items' => [['a|ab', 3, 'a|ab|ab']]];
        yield 'equal classes' => ['pattern' => '/[ab]*b|[ba]*c/', 'before' => '(?:[ab]+)?b|[ba]*c', 'from' => '[ab]*b|[ba]*c', 'subjects' => ['abbc', 'abc', 'c'], 'spans' => [[0, 3]], 'items' => [['[ab]*', 0, '(?:[ab]+)?']]];
        yield 'a class of one character and the character' => ['pattern' => '/[a]*a|a*c/', 'before' => '(?:[a]+)?a|a*c', 'from' => '[a]*a|a*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['[a]*', 0, '(?:[a]+)?']]];
        yield 'a character by its code and the character' => ['pattern' => '/\x61*a|a*c/', 'before' => '(?:\x61+)?a|a*c', 'from' => '\x61*a|a*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['\x61*', 0, '(?:\x61+)?']]];
        yield 'a POSIX class and its ranges' => ['pattern' => '/[[:alpha:]]*a|[a-zA-Z]*b/', 'before' => '(?:[[:alpha:]]+)?a|[a-zA-Z]*b', 'from' => '[[:alpha:]]*a|[a-zA-Z]*b', 'subjects' => ['ab', 'aab', 'b'], 'spans' => [[0, 1]], 'items' => [['[[:alpha:]]*', 0, '(?:[[:alpha:]]+)?']]];
        yield 'alternatives of one character and their class' => ['pattern' => '/(?:a|b)c*c|[ab]c*b/', 'before' => '(?:a|b)(?:c+)?c|[ab]c*b', 'from' => '(?:a|b)c*c|[ab]c*b', 'subjects' => ['acb', 'bcb', 'ab'], 'spans' => [[0, 2]], 'items' => [['c*', 7, '(?:c+)?']]];
        yield 'a group that holds the repeat' => ['pattern' => '/a(?:b*)b|ab*c/', 'before' => 'a(?:(?:b+)?)b|ab*c', 'from' => 'a(?:b*)b|ab*c', 'subjects' => ['abbc', 'abc', 'ac'], 'spans' => [[0, 3]], 'items' => [['b*', 4, '(?:b+)?']]];
        yield 'a group the repeat holds' => ['pattern' => '/(?:b)*b|b*c/', 'before' => '(?:(?:b)+)?b|b*c', 'from' => '(?:b)*b|b*c', 'subjects' => ['bbc', 'bc', 'c'], 'spans' => [[0, 2]], 'items' => [['(?:b)*', 0, '(?:(?:b)+)?']]];
        yield 'a repeat counted once' => ['pattern' => '/(?:a*){1}a|a*c/', 'before' => '(?:(?:a+)?){1}a|a*c', 'from' => '(?:a*){1}a|a*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['a*', 3, '(?:a+)?']]];
        yield 'groups around the alternatives' => ['pattern' => '/(?:ab*b)|(?:ab*c)/', 'before' => '(?:a(?:b+)?b)|(?:ab*c)', 'from' => '(?:ab*b)|(?:ab*c)', 'subjects' => ['abc', 'abbc', 'ac'], 'spans' => [[0, 2]], 'items' => [['b*', 4, '(?:b+)?']]];
        yield 'after a line start' => ['pattern' => '/^a*a|^a*c/', 'before' => '^(?:a+)?a|^a*c', 'from' => '^a*a|^a*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['a*', 1, '(?:a+)?']]];
        yield 'after a repeat counted exactly' => ['pattern' => '/a{2}b*b|a{2}b*c/', 'before' => 'a{2}(?:b+)?b|a{2}b*c', 'from' => 'a{2}b*b|a{2}b*c', 'subjects' => ['aabc', 'aabbc', 'aac'], 'spans' => [[0, 3]], 'items' => [['b*', 4, '(?:b+)?']]];
        yield 'three alternatives' => ['pattern' => '/a*a|a*b|a*c/', 'before' => '(?:a+)?a|a*b|a*c', 'from' => 'a*a|a*b|a*c', 'subjects' => ['ab', 'ac', 'aab'], 'spans' => [[0, 1]], 'items' => [['a*', 0, '(?:a+)?']]];
        yield 'in a capturing group' => ['pattern' => '/x(a*a|a*c)/', 'before' => 'x((?:a+)?a|a*c)', 'from' => 'x(a*a|a*c)', 'subjects' => ['xac', 'axac', 'xc'], 'spans' => [[0, 2], [1, 2]], 'items' => [['a*', 2, '(?:a+)?']]];
        yield 'in a named group' => ['pattern' => '/(?<n>a*a|a*c)/', 'before' => '(?P<n>(?:a+)?a|a*c)', 'from' => '(?P<n>a*a|a*c)', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1], [0, 1]], 'items' => [['a*', 5, '(?:a+)?']]];
        yield 'alternatives in an alternative' => ['pattern' => '/a*a|(?:a*c|a*d)/', 'before' => 'a*a|(?:(?:a+)?c|a*d)', 'from' => 'a*a|(?:a*c|a*d)', 'subjects' => ['ac', 'ad', 'aad'], 'spans' => [[0, 1]], 'items' => [['a*', 7, '(?:a+)?']]];
        yield 'alternatives that start alike in both' => ['pattern' => '/(?:xa*a|xa*c)b|(?:xa*a|xa*c)a/', 'before' => '(?:x(?:a+)?a|xa*c|xa*c)b|(?:x(?:a+)?a|xa*c)a', 'from' => '(?:xa*a|xa*c)b|(?:xa*a|xa*c)a', 'subjects' => ['xaaca', 'xaacb', 'xab'], 'spans' => [[0, 3]], 'items' => [['a*', 4, '(?:a+)?'], ['xa*a|xa*c', 3, 'x(?:a+)?a|xa*c|xa*c'], ['a*', 19, '(?:a+)?']]];
        yield 'a repeat of what may match empty' => ['pattern' => '/(?:a?)*a|(?:a?)*c/', 'before' => '(?:(?:a?)+)?a|(?:a?)*c', 'from' => '(?:a?)*a|(?:a?)*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['(?:a?)*', 0, '(?:(?:a?)+)?']]];
        yield 'capturing groups after the repeat' => ['pattern' => '/a*(?<n>a)|a*(?<m>c)/', 'before' => '(?:a+)?(?P<n>a)|a*(?P<m>c)', 'from' => 'a*(?P<n>a)|a*(?P<m>c)', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1], [0, 1], null], 'items' => [['a*', 0, '(?:a+)?']]];
        yield 'after the start of the subject' => ['pattern' => '/\Aa*a|\Aa*c/', 'before' => '\A(?:a+)?a|\Aa*c', 'from' => '\Aa*a|\Aa*c', 'subjects' => ['ac', 'aac', 'c'], 'spans' => [[0, 1]], 'items' => [['a*', 2, '(?:a+)?']]];
        yield 'after a repeat counted no time' => ['pattern' => '/a{0}b*b|a{0}b*c/', 'before' => 'a{0}(?:b+)?b|a{0}b*c', 'from' => 'a{0}b*b|a{0}b*c', 'subjects' => ['bc', 'bbc', 'c'], 'spans' => [[0, 1]], 'items' => [['b*', 4, '(?:b+)?']]];
        yield 'a character after a backslash' => ['pattern' => '/\.*\.|\.*c/', 'before' => '(?:\.+)?\.|\.*c', 'from' => '\.*\.|\.*c', 'subjects' => ['.c', '..c', 'c'], 'spans' => [[0, 1]], 'items' => [['\.*', 0, '(?:\.+)?']]];
        yield 'characters by their code in a class' => ['pattern' => '/[\t\x41]*A|[\x41\t]*\t/', 'before' => '(?:[\t\x41]+)?A|[\x41\t]*\t', 'from' => '[\t\x41]*A|[\x41\t]*\t', 'subjects' => ["A\t", "AA\t", "\t"], 'spans' => [[0, 1]], 'items' => [['[\t\x41]*', 0, '(?:[\t\x41]+)?']]];
        yield 'a negated POSIX class and its ranges' => ['pattern' => '/[[:^alpha:]]*1|[^a-zA-Z]*2/', 'before' => '(?:[[:^alpha:]]+)?1|[^a-zA-Z]*2', 'from' => '[[:^alpha:]]*1|[^a-zA-Z]*2', 'subjects' => ['12', '112', '2'], 'spans' => [[0, 1]], 'items' => [['[[:^alpha:]]*', 0, '(?:[[:^alpha:]]+)?']]];
        yield 'three classes written otherwise' => ['pattern' => '/[ab]*a|[ba]*b|[a-b]*c/', 'before' => '(?:[ab]+)?a|[ba]*b|[a-b]*c', 'from' => '[ab]*a|[ba]*b|[a-b]*c', 'subjects' => ['abc', 'bac', 'c'], 'spans' => [[0, 1]], 'items' => [['[ab]*', 0, '(?:[ab]+)?']]];
        yield 'a repeat of a class and characters' => ['pattern' => '/(?:[ab]c)*a|(?:[ba]c)*b/', 'before' => '(?:(?:[ab]c)+)?a|(?:[ba]c)*b', 'from' => '(?:[ab]c)*a|(?:[ba]c)*b', 'subjects' => ['acb', 'acbcb', 'b'], 'spans' => [[0, 1]], 'items' => [['(?:[ab]c)*', 0, '(?:(?:[ab]c)+)?']]];
        // Alternatives of classes are one class to the crate, and alternatives that hold a class are compared by its characters.
        yield 'alternatives of classes and their class' => ['pattern' => '/(?:[ab]|[cd])x*x|[a-d]x*y/', 'before' => '(?:[ab]|[cd])(?:x+)?x|[a-d]x*y', 'from' => '(?:[ab]|[cd])x*x|[a-d]x*y', 'subjects' => ['axy', 'dxy', 'cy'], 'spans' => [[0, 2]], 'items' => [['x*', 13, '(?:x+)?']]];
        yield 'alternatives that hold classes written otherwise' => ['pattern' => '/(?:[ab]|cd)x*x|(?:[ba]|cd)x*y/', 'before' => '(?:[ab]|cd|cd)x*x|(?:[ba]|cd)x*y', 'from' => '(?:[ab]|cd)x*x|(?:[ba]|cd)x*y', 'subjects' => ['axy', 'cdxy', 'by'], 'spans' => [[0, 2]], 'items' => [['[ab]|cd', 3, '[ab]|cd|cd']]];
        yield 'alternatives that hold a property and its class' => ['pattern' => '/(?:\dx|cd)y*y|(?:[\d]x|cd)y*z/u', 'before' => '(?:\p{Nd}x|cd|cd)y*y|(?:[\p{Nd}]x|cd)y*z', 'from' => '(?:\p{Nd}x|cd)y*y|(?:[\p{Nd}]x|cd)y*z', 'subjects' => ['1xyz', 'cdyz', '1xz'], 'spans' => [[0, 3]], 'items' => [['\dx|cd', 3, '\p{Nd}x|cd|cd']]];
        yield 'three classes of a property written otherwise' => ['pattern' => '/\d*1|[\d]*2|[\d\d]*3/u', 'before' => '(?:\p{Nd}+)?1|[\p{Nd}]*2|[\p{Nd}\p{Nd}]*3', 'from' => '\p{Nd}*1|[\p{Nd}]*2|[\p{Nd}\p{Nd}]*3', 'subjects' => ['12', '13', '3'], 'spans' => [[0, 1]], 'items' => [['\d*', 0, '(?:\p{Nd}+)?']]];
        // U+2028 is the one character of "\p{Zl}", which the crate keeps as the character.
        yield 'a property of one character and the character' => ['pattern' => '/\p{Zl}x*x|\x{2028}x*y/u', 'before' => '\p{Zl}(?:x+)?x|\x{2028}x*y', 'from' => '\p{Zl}x*x|\x{2028}x*y', 'subjects' => ["\u{2028}xy", "\u{2028}xxy", "\u{2028}y"], 'spans' => [[0, 4]], 'items' => [['x*', 6, '(?:x+)?']]];
        yield 'a property of one character in a class' => ['pattern' => '/[\p{Zl}a]*a|[a\x{2028}]*\x{2028}/u', 'before' => '(?:[\p{Zl}a]+)?a|[a\x{2028}]*\x{2028}', 'from' => '[\p{Zl}a]*a|[a\x{2028}]*\x{2028}', 'subjects' => ["a\u{2028}", "aa\u{2028}", "\u{2028}"], 'spans' => [[0, 1]], 'items' => [['[\p{Zl}a]*', 0, '(?:[\p{Zl}a]+)?']]];
        // Under i and u the flag is the crate's: a letter is the set of its cases, and a class takes those of its characters.
        yield 'a character without case under i' => ['pattern' => '/1*1|1*2/iu', 'before' => '(?:1+)?1|1*2', 'from' => '1*1|1*2', 'subjects' => ['12', '112', '2'], 'spans' => [[0, 1]], 'items' => [['1*', 0, '(?:1+)?']]];
        yield 'a letter in another case under i' => ['pattern' => '/Ax*x|ax*y/iu', 'before' => 'A(?:x+)?x|ax*y', 'from' => 'Ax*x|ax*y', 'subjects' => ['axy', 'Axy', 'ay'], 'spans' => [[0, 2]], 'items' => [['x*', 1, '(?:x+)?']]];
        yield 'a letter another one folds to under i' => ['pattern' => "/\u{DF}x*x|\\x{1E9E}x*y/iu", 'before' => "\u{DF}(?:x+)?x|\\x{1E9E}x*y", 'from' => "\u{DF}x*x|\\x{1E9E}x*y", 'subjects' => ["\u{DF}xy", "\u{1E9E}xy", "\u{DF}y"], 'spans' => [[0, 3]], 'items' => [['x*', 2, '(?:x+)?']]];
        yield 'a letter past ASCII in another case under i' => ['pattern' => '/\x{E9}x*x|\x{C9}x*y/iu', 'before' => '\xE9(?:x+)?x|\xC9x*y', 'from' => '\xE9x*x|\xC9x*y', 'subjects' => ["\u{E9}xy", "\u{C9}xy", "\u{E9}y"], 'spans' => [[0, 3]], 'items' => [['x*', 6, '(?:x+)?']]];
        yield 'characters without case past ASCII under i' => ['pattern' => '/(?:\x{4E2D}|\x{6587})x*x|[\x{6587}\x{4E2D}]x*y/iu', 'before' => '(?:\x{4E2D}|\x{6587})(?:x+)?x|[\x{6587}\x{4E2D}]x*y', 'from' => '(?:\x{4E2D}|\x{6587})x*x|[\x{6587}\x{4E2D}]x*y', 'subjects' => ["\u{4E2D}xy", "\u{6587}xy", "\u{4E2D}y"], 'spans' => [[0, 4]], 'items' => [['x*', 21, '(?:x+)?']]];
        yield 'a class of one letter and the letter under i' => ['pattern' => '/[a]x*x|ax*y/iu', 'before' => '[a](?:x+)?x|ax*y', 'from' => '[a]x*x|ax*y', 'subjects' => ['axy', 'Axy', 'ay'], 'spans' => [[0, 2]], 'items' => [['x*', 3, '(?:x+)?']]];
        yield 'classes of letters in another case under i' => ['pattern' => '/[ab]x*x|[AB]x*y/iu', 'before' => '[ab](?:x+)?x|[AB]x*y', 'from' => '[ab]x*x|[AB]x*y', 'subjects' => ['axy', 'Bxy', 'by'], 'spans' => [[0, 2]], 'items' => [['x*', 4, '(?:x+)?']]];
        yield 'negated classes of a letter in another case under i' => ['pattern' => '/[^a]x*x|[^A]x*y/iu', 'before' => '[^a](?:x+)?x|[^A]x*y', 'from' => '[^a]x*x|[^A]x*y', 'subjects' => ['bxy', 'axy', 'by'], 'spans' => [[0, 2]], 'items' => [['x*', 4, '(?:x+)?']]];
        yield 'a property and its class under i' => ['pattern' => '/\d+1|[\d]+2/iu', 'before' => '\p{Nd}\p{Nd}*1|[\p{Nd}]+2', 'from' => '\p{Nd}+1|[\p{Nd}]+2', 'subjects' => ['112', '12', '1112'], 'spans' => [[0, 2]], 'items' => [['\d+', 0, '\p{Nd}\p{Nd}*']]];
        yield 'a negated property and its class under i' => ['pattern' => '/\D+x|[^\d]+y/iu', 'before' => '\P{Nd}\P{Nd}*x|[^\p{Nd}]+y', 'from' => '\P{Nd}+x|[^\p{Nd}]+y', 'subjects' => ['xxy', 'xy', 'xxxy'], 'spans' => [[0, 2]], 'items' => [['\D+', 0, '\P{Nd}\P{Nd}*']]];
    }

    /**
     * The flags are read before the item is written another way: U swaps
     * greedy and lazy, x leaves the spaces out, and i without u spells the
     * letters, each alternative the same way.
     */
    #[Test]
    public function test_rewrites_the_repeat_as_the_flags_have_it_written(): void
    {
        // Oracle: under U the star is lazy, and "b" is tried with no "a" first.
        $this->assertSame([[0, 2]], self::spans('/a*b|a*a/U', 'ab'));
        $this->assertSame([[0, 1]], self::spans('/a* a | a* c/x', 'ac'));
        $this->assertSame([[0, 1]], self::spans('/a*a|a*b/i', 'Ab'));
        $this->assertSame([[0, 1]], self::spans('/k*k|k*c/iu', 'kc'));
        $this->assertSame([[0, 2]], self::spans('/(?s).*a|.*c/', "\nac"));
        $this->assertSame([[0, 3]], self::spans('/\d+0|\d+5/', '1005'));
        $this->assertSame([[0, 3]], self::spans('/(?>a*)b|(?>a*)c/', 'aac'));

        $regex = Regex::create(['cache' => null]);

        $this->assertSame('(?:a+?)??b|a*?a', $regex->transpile('/a*b|a*a/U', 'rust')->pattern);
        $this->assertSame('(?:a+)?a|a*c', $regex->transpile('/a* a | a* c/x', 'rust')->pattern);
        $this->assertSame('(?:[aA]+)?[aA]|[aA]*[bB]', $regex->transpile('/a*a|a*b/i', 'rust')->pattern);
        $this->assertSame('r"(?i)(?:k+)?k|k*c"', $regex->transpile('/k*k|k*c/iu', 'rust')->literal);
        $this->assertSame('(?:(?s:.)+)?a|(?s:.)*c', $regex->transpile('/(?s).*a|.*c/', 'rust')->pattern);
        $this->assertSame('[0-9][0-9]*0|[0-9]+5', $regex->transpile('/\d+0|\d+5/', 'rust')->pattern);
        // An atomic group that commits to nothing is a group as any other.
        $this->assertSame('(?:(?:a+)?)b|(?:a*)c', $regex->transpile('/(?>a*)b|(?>a*)c/', 'rust')->pattern);
    }

    /**
     * Two classes written otherwise that take the same characters are the
     * same item to the crate, whatever names them.
     */
    #[Test]
    public function test_rewrites_a_repeat_of_classes_that_take_the_same_characters(): void
    {
        // Oracle: the letters are the five categories PCRE names for them.
        $this->assertSame([[0, 1]], self::spans('/\p{L}*a|[\p{Lu}\p{Ll}\p{Lt}\p{Lm}\p{Lo}]*b/u', 'ab'));
        $this->assertSame(0, preg_match('/[^\p{Lu}\p{Ll}\p{Lt}\p{Lm}\p{Lo}]/u', 'aÉǅʰא'));
        $this->assertSame([[0, 1]], self::spans('/[^\D]*1|\d*2/u', '12'));
        $this->assertSame([[0, 1]], self::spans('/.*a|[^\n]*b/', 'ab'));
        $this->assertSame([[0, 2]], self::spans('/[\W]+-|[^\w]+!/u', '--!'));

        $regex = Regex::create(['cache' => null]);

        $this->assertSame('(?:\p{L}+)?a|[\p{Lu}\p{Ll}\p{Lt}\p{Lm}\p{Lo}]*b', $regex->transpile('/\p{L}*a|[\p{Lu}\p{Ll}\p{Lt}\p{Lm}\p{Lo}]*b/u', 'rust')->pattern);
        $this->assertSame('(?:[^\P{Nd}]+)?1|\p{Nd}*2', $regex->transpile('/[^\D]*1|\d*2/u', 'rust')->pattern);
        $this->assertSame('(?:.+)?a|[^\n]*b', $regex->transpile('/.*a|[^\n]*b/', 'rust')->pattern);
        // A class in a class, which the crate reads and PCRE does not, is the
        // characters it takes: "\W" is written as the running PCRE2 reads it.
        $notAWord = $regex->transpile('/\W/u', 'rust')->pattern;
        $this->assertStringStartsWith('[^\p{L}\p{N}_', $notAWord);
        $this->assertSame('['.$notAWord.']['.$notAWord.']*-|'.$notAWord.'+!', $regex->transpile('/[\W]+-|[^\w]+!/u', 'rust')->pattern);
        // Classes that differ by a character are two items.
        $this->assertSame('\p{L}*a|\p{Lu}*b', $regex->transpile('/\p{L}*a|\p{Lu}*b/u', 'rust')->pattern);
    }

    #[Test]
    #[DataProvider('provideNothingLifted')]
    public function test_leaves_alone_what_regex_syntax_does_not_lift(string $pattern, string $expected, string $subject, ?string $match): void
    {
        // Oracle: what PCRE finds, with the pattern as it is written too.
        $this->assertSame($match, $this->pcreMatch($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $expected, [$subject]);

        $result = Regex::create(['cache' => null])->transpile($pattern, 'rust');

        $this->assertSame($expected, $result->pattern);
        $this->assertSame([self::LATE_START], $result->notes);
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string, match: ?string}>
     */
    public static function provideNothingLifted(): iterable
    {
        yield 'no alternative' => ['pattern' => '/ab*c/', 'expected' => 'ab*c', 'subject' => 'abbc', 'match' => 'abbc'];
        yield 'alternatives of characters' => ['pattern' => '/foo|far/', 'expected' => 'foo|far', 'subject' => 'far', 'match' => 'far'];
        // Two groups that capture are never the same item: each has its number.
        yield 'captures around the alternatives' => ['pattern' => '/(x*a)|(x*b)/', 'expected' => '(x*a)|(x*b)', 'subject' => 'xxb', 'match' => 'xxb'];
        yield 'captures that are the repeated item' => ['pattern' => '/(a)*a|(a)*c/', 'expected' => '(a)*a|(a)*c', 'subject' => 'ac', 'match' => 'a'];
        yield 'an alternative of one item' => ['pattern' => '/a*|a*b/', 'expected' => 'a*|a*b', 'subject' => 'aab', 'match' => 'aa'];
        yield 'an alternative that is the repeat and no more' => ['pattern' => '/a*b|a*/', 'expected' => 'a*b|a*', 'subject' => 'aac', 'match' => 'aa'];
        yield 'alternatives that differ on their first item' => ['pattern' => '/a*b|c*d/', 'expected' => 'a*b|c*d', 'subject' => 'ccd', 'match' => 'ccd'];
        yield 'characters before the repeat that differ' => ['pattern' => '/xa*b|ya*c/', 'expected' => 'xa*b|ya*c', 'subject' => 'yaac', 'match' => 'yaac'];
        // A run of characters is one item: "a" is not "ab".
        yield 'runs of characters of another length' => ['pattern' => '/ab*b|abb*c/', 'expected' => 'ab*b|abb*c', 'subject' => 'abbc', 'match' => 'abb'];
        yield 'a repeat counted exactly' => ['pattern' => '/a{2}b|a{2}c/', 'expected' => 'a{2}b|a{2}c', 'subject' => 'aac', 'match' => 'aac'];
        yield 'a repeat counted exactly of a group' => ['pattern' => '/(?:ab){2}c|(?:ab){2}d/', 'expected' => '(?:ab){2}c|(?:ab){2}d', 'subject' => 'ababd', 'match' => 'ababd'];
        yield 'repeats of other bounds' => ['pattern' => '/a*b|a+c/', 'expected' => 'a*b|a+c', 'subject' => 'aac', 'match' => 'aac'];
        yield 'a greedy and a lazy repeat' => ['pattern' => '/a*?b|a*a/', 'expected' => 'a*?b|a*a', 'subject' => 'aab', 'match' => 'aab'];
        yield 'classes that differ' => ['pattern' => '/[ab]*b|[bc]*c/', 'expected' => '[ab]*b|[bc]*c', 'subject' => 'bcc', 'match' => 'b'];
        yield 'the first alternative alone starts otherwise' => ['pattern' => '/ba*a|a*b|a*c/', 'expected' => 'ba*a|a*b|a*c', 'subject' => 'aac', 'match' => 'aac'];
        // Alternatives of several characters are not a class: nothing is lifted from them.
        yield 'alternatives of runs before the repeat' => ['pattern' => '/(?:ab|ac)a*a|a[bc]a*b/', 'expected' => '(?:ab|ac)a*a|a[bc]a*b', 'subject' => 'acab', 'match' => 'aca'];
        yield 'a class of several characters alone' => ['pattern' => '/[ab]|[cd]/', 'expected' => '[ab]|[cd]', 'subject' => 'd', 'match' => 'd'];
        yield 'a repeat of an assertion' => ['pattern' => '/(?:\A)*a|(?:\A)*c/', 'expected' => '(?:\A)*a|(?:\A)*c', 'subject' => 'c', 'match' => 'c'];
    }

    #[Test]
    public function test_leaves_the_other_dialects_and_the_newest_release_alone(): void
    {
        // Oracle: Go, as PCRE, stops at the first alternative that matches.
        $this->assertSame('abb', $this->pcreMatch('/ab*b|ab*c/', 'abbc'));

        $regex = Regex::create(['cache' => null]);
        $go = $regex->transpile('/ab*b|ab*c/', 'go', new TranspileOptions(rustRegexVersion: '1.9'));
        $this->assertSame('ab*b|ab*c', $go->pattern);
        $this->assertSame([], $go->notes);

        $newest = $regex->transpile('/ab*b|ab*c/', 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $this->assertSame('ab*b|ab*c', $newest->pattern);
        $this->assertSame([], $newest->notes);
    }

    #[Test]
    public function test_the_rewrite_takes_one_copy_of_the_item_at_most(): void
    {
        $item = '(?:'.str_repeat('[a-f]x', 200).')';
        $pattern = '/'.$item.'+y|'.$item.'+z/';

        // Oracle: PCRE finds the second alternative.
        $subject = str_repeat('ax', 400).'z';
        $this->assertSame($subject, $this->pcreMatch($pattern, $subject));

        $result = Regex::create(['cache' => null])->transpile($pattern, 'rust');

        $this->assertSame($item.$item.'*y|'.$item.'+z', $result->pattern);
        $this->assertCount(2, $result->notes);
    }

    #[Test]
    public function test_notes_the_reverse_suffix_bug_before_1_13_1(): void
    {
        // Oracle: PCRE finds the leftmost match, "baa".
        $this->assertSame([[1, 4], [1, 4]], self::spans('/(baa|a+)/', 'xbaax'));

        $regex = Regex::create(['cache' => null]);
        foreach ([null, '1.9', '1.9.6', '1.10', '1.10.1', '1.12', '1.13', '1.13.0'] as $version) {
            $result = $regex->transpile('/(baa|a+)/', 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame('(baa|a+)', $result->pattern);
            $this->assertSame([self::LATE_START], $result->notes, 'Rust regex '.var_export($version, true));
            $this->assertSame([], $result->warnings);
        }

        // Once per result, after the notes on what was written.
        $this->assertSame([self::ASCII_TYPES, 'Applied /D: "$" is written for the end of the subject alone.', self::LATE_START], $regex->transpile('/^\d+$/D', 'rust')->notes);
    }

    #[Test]
    public function test_notes_the_reverse_suffix_bug_not_from_1_13_1(): void
    {
        // Oracle: PCRE finds the leftmost match, "baa".
        $this->assertSame([[1, 4], [1, 4]], self::spans('/(baa|a+)/', 'xbaax'));

        $regex = Regex::create(['cache' => null]);
        foreach (['1.13.1', '1.13.2', '1.14', '1.20.3'] as $version) {
            $result = $regex->transpile('/(baa|a+)/', 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame('(baa|a+)', $result->pattern);
            $this->assertSame([], $result->notes, 'Rust regex '.$version);
        }

        // 1.13.1 fixes the late start, and still reads a shared repeat once.
        $this->assertSame([\sprintf(self::REWRITTEN, 'b*', 1, '(?:b+)?')], $regex->transpile('/ab*b|ab*c/', 'rust', new TranspileOptions(rustRegexVersion: '1.13.1'))->notes);
    }

    /**
     * @param list<array{string, int}> $found what preg_match_all() finds in the subject, each match with its byte offset
     */
    #[Test]
    #[DataProvider('provideWordEdges')]
    public function test_writes_word_start_and_end_from_1_10(string $pattern, string $expected, string $subject, array $found): void
    {
        // Oracle: where PCRE reads a word start or a word end.
        $this->assertSame(\count($found), preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern);
        $this->assertSame($found, $matches[0], 'Oracle: '.$pattern);

        $regex = Regex::create(['cache' => null]);
        foreach (['1.10', '1.10.0', '1.11', '1.13.2', '1.14'] as $version) {
            $result = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($expected, $result->pattern, 'Rust regex '.$version);
            $this->assertContains(self::ASCII_TYPES, $result->notes, 'Rust regex '.$version);
            $this->assertSame([], $result->warnings, 'Rust regex '.$version);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string, found: list<array{string, int}>}>
     */
    public static function provideWordEdges(): iterable
    {
        yield 'a word start' => ['pattern' => '/[[:<:]][a-z]/', 'expected' => '(?-u:\b{start})[a-z]', 'subject' => 'foo bar', 'found' => [['f', 0], ['b', 4]]];
        yield 'a word end' => ['pattern' => '/[a-z][[:>:]]/', 'expected' => '[a-z](?-u:\b{end})', 'subject' => 'foo bar', 'found' => [['o', 2], ['r', 6]]];
        yield 'a word start by hand' => ['pattern' => '/\b(?=\w)[a-z_]+/', 'expected' => '(?-u:\b{start})[a-z_]+', 'subject' => '-x- a_b', 'found' => [['x', 1], ['a_b', 4]]];
        yield 'a word end by hand' => ['pattern' => '/[a-z]+\b(?<=\w)/', 'expected' => '[a-z]+(?-u:\b{end})', 'subject' => 'foo bar', 'found' => [['foo', 0], ['bar', 4]]];
        yield 'both around a word' => ['pattern' => '/[[:<:]]\w+[[:>:]]/', 'expected' => '(?-u:\b{start})[[:word:]]+(?-u:\b{end})', 'subject' => 'é a_b', 'found' => [['a_b', 3]]];
        yield 'a word start repeated' => ['pattern' => '/[[:<:]]+a/', 'expected' => '(?-u:\b{start})+a', 'subject' => 'ba a', 'found' => [['a', 3]]];
        yield 'a word start under x' => ['pattern' => '/\b (?=\w) a/x', 'expected' => '(?-u:\b{start})a', 'subject' => 'ba a', 'found' => [['a', 3]]];
        yield 'word ends in alternatives' => ['pattern' => '/a[[:>:]]|b\b(?<=\w)/', 'expected' => 'a(?-u:\b{end})|b(?-u:\b{end})', 'subject' => 'ab ba', 'found' => [['b', 1], ['a', 4]]];
    }

    #[Test]
    #[DataProvider('provideWordEdgesRefused')]
    public function test_refuses_them_before_1_10(string $pattern, string $message, int $offset): void
    {
        // Oracle: PCRE compiles the pattern.
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: '.$pattern);

        foreach ([null, '1.9', '1.9.6'] as $version) {
            try {
                Regex::create(['cache' => null])->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));
                $this->fail('Transpiled '.$pattern.' to Rust regex '.var_export($version, true).'.');
            } catch (TranspileException $e) {
                $this->assertSame($message, $e->getMessage());
                $this->assertSame($offset, $e->offset);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, message: string, offset: int}>
     */
    public static function provideWordEdgesRefused(): iterable
    {
        $start = 'The start of a word is "\b{start}" in Rust regex from 1.10, and has no spelling before: write the pattern for regex 1.10 or later.';
        $end = 'The end of a word is "\b{end}" in Rust regex from 1.10, and has no spelling before: write the pattern for regex 1.10 or later.';

        yield 'a word start' => ['pattern' => '/a[[:<:]]b/', 'message' => $start, 'offset' => 1];
        yield 'a word end' => ['pattern' => '/[[:>:]]/', 'message' => $end, 'offset' => 0];
        yield 'a word start by hand' => ['pattern' => '/a\b(?=\w)/', 'message' => $start, 'offset' => 1];
        yield 'a word end by hand' => ['pattern' => '/\b(?<=\w)/', 'message' => $end, 'offset' => 0];
    }

    /**
     * Under u PCRE reads a word character with UCP, which Rust's Unicode
     * word is not: the word start and end are refused as "\b" is. Go has
     * neither assertion, and what is close to one is refused as before.
     */
    #[Test]
    #[DataProvider('provideWordEdgesNotWritten')]
    public function test_refuses_them_under_u(string $pattern, string $dialect, string $message, int $offset): void
    {
        // Oracle: PCRE compiles the pattern.
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: '.$pattern);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $dialect, new TranspileOptions(rustRegexVersion: '1.13.2'));
            $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
        } catch (TranspileException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, dialect: string, message: string, offset: int}>
     */
    public static function provideWordEdgesNotWritten(): iterable
    {
        $underU = 'Rust regex reads \b otherwise than PCRE under u, which reads a word character with UCP, and has no lookaround to write it with: without u, both read it in ASCII.';

        yield 'a word start under u' => ['pattern' => '/a[[:<:]]b/u', 'dialect' => 'rust', 'message' => $underU, 'offset' => 2];
        yield 'a word end by hand under u' => ['pattern' => '/\b(?<=\w)/u', 'dialect' => 'rust', 'message' => $underU, 'offset' => 0];
        yield 'a word start for Go' => ['pattern' => '/[[:<:]]a/', 'dialect' => 'go', 'message' => 'Lookaheads are not supported in Go regexp, which matches in linear time and never looks around.', 'offset' => 1];
        // Shapes other than the two PCRE2 gives "[[:<:]]" and "[[:>:]]".
        yield 'a word boundary before what is no word' => ['pattern' => '/\b(?!\w)/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'a word boundary before a class' => ['pattern' => '/\b(?=[\w])/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'a lookahead repeated after a word boundary' => ['pattern' => '/\b(?=\w)+/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'no word boundary before the lookbehind' => ['pattern' => '/\B(?<=\w)/', 'dialect' => 'rust', 'message' => 'Lookbehinds are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
    }

    /**
     * @param list<string>                   $subjects
     * @param list<list<array{string, int}>> $found    what preg_match_all() finds in each subject
     */
    #[Test]
    #[DataProvider('provideAnyCrLf')]
    public function test_writes_crlf_mode_for_anycrlf(string $pattern, string $literal, array $subjects, array $found): void
    {
        // Oracle: a line ends at "\r\n", at "\r" or at "\n", never between
        // the two of "\r\n".
        foreach ($subjects as $index => $subject) {
            preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);
            $this->assertSame($found[$index], $matches[0], 'Oracle: '.$pattern.' on '.json_encode($subject));
        }

        $regex = Regex::create(['cache' => null]);
        foreach ([null, '1.9', '1.13.2'] as $version) {
            $result = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($literal, $result->literal, 'Rust regex '.var_export($version, true));
            $this->assertSame('Regex::new('.$literal.').unwrap()', $result->constructor);
            $this->assertStringStartsWith('R', $result->flags);
            $this->assertContains(self::CRLF_MODE, $result->notes);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string, subjects: list<string>, found: list<list<array{string, int}>>}>
     */
    public static function provideAnyCrLf(): iterable
    {
        yield 'lines under m' => ['pattern' => '/(*ANYCRLF)^.+$/m', 'literal' => 'r"(?Rm)^.+$"', 'subjects' => ["a\r\nb", "a\rb", "a\n\rb", "a\r\r\nb"], 'found' => [[['a', 0], ['b', 3]], [['a', 0], ['b', 2]], [['a', 0], ['b', 3]], [['a', 0], ['b', 4]]]];
        yield 'a line start under m' => ['pattern' => '/(*ANYCRLF)^b/m', 'literal' => 'r"(?Rm)^b"', 'subjects' => ["a\r\nb", "a\rb", "a\nb", 'ab'], 'found' => [[['b', 3]], [['b', 2]], [['b', 2]], []]];
        yield 'the dot' => ['pattern' => '/(*ANYCRLF)a.?/', 'literal' => 'r"(?R)a.?"', 'subjects' => ["a\rb", "a\nb", 'ab'], 'found' => [[['a', 0]], [['a', 0]], [['ab', 0]]]];
        yield 'the dot under s' => ['pattern' => '/(*ANYCRLF)a.b/s', 'literal' => 'r"(?Rs)a.b"', 'subjects' => ["a\rb", "a\nb", "a\r\nb"], 'found' => [[["a\rb", 0]], [["a\nb", 0]], []]];
        yield 'the end under D' => ['pattern' => '/(*ANYCRLF)^a.$/D', 'literal' => 'r"(?R)^a.$"', 'subjects' => ['ab', "a\r", "ab\r\n"], 'found' => [[['ab', 0]], [], []]];
        yield 'the dot under an inline s' => ['pattern' => '/(*ANYCRLF)a(?s:.)b.?/', 'literal' => 'r"(?R)a(?:(?s:.))b.?"', 'subjects' => ["a\rb\n", 'axbx'], 'found' => [[["a\rb", 0]], [['axbx', 0]]]];
    }

    #[Test]
    public function test_keeps_the_warnings_of_an_end_and_of_a_line_start_under_anycrlf(): void
    {
        // Oracle: without D "$" also matches before the newline that ends the
        // subject, and under m "^" does not match after it.
        $this->assertSame(1, preg_match('/(*ANYCRLF)a$/', "a\r\n"));
        $this->assertSame(1, preg_match_all('/(*ANYCRLF)^/m', "a\r"));

        $regex = Regex::create(['cache' => null]);

        $end = $regex->transpile('/(*ANYCRLF)a$/', 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $this->assertSame('r"(?R)a$"', $end->literal);
        $this->assertSame(['Without the D flag "$" at offset 11 also matches before a newline that ends the subject, where Rust regex reads the end alone and has no lookahead to say more: the two differ on a subject that ends with a newline. Add D, which leaves "$" the end alone, and the two agree.'], $end->warnings);
        $this->assertSame([self::CRLF_MODE], $end->notes);

        $start = $regex->transpile('/(*ANYCRLF)^a*/m', 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $this->assertSame('r"(?Rm)^a*"', $start->literal);
        $this->assertSame(['Under m "^" at offset 10 does not match after a newline that ends the subject, where Rust regex reads a line start there: the two differ on a subject that ends with a newline.', self::INSIDE_CRLF], $start->warnings);
    }

    /**
     * PCRE2 reads a line start after any "\r" and a line end before any
     * "\n", between the two of "\r\n" as elsewhere; Rust's CRLF mode
     * reads neither there. A pattern under m that reads a line start or a
     * line end says so, once.
     *
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('provideLinesInsideCrLf')]
    public function test_warns_of_a_line_start_or_end_read_between_cr_and_lf(string $pattern, string $literal, array $warnings): void
    {
        // Oracle: a line end before the "\n" of "\r\n", a line start after its "\r".
        $this->assertSame(3, preg_match_all('/(*ANYCRLF)$/m', "a\r\nb", $ends, \PREG_OFFSET_CAPTURE));
        $this->assertSame([['', 1], ['', 2], ['', 4]], $ends[0]);
        $this->assertSame(1, preg_match('/(*ANYCRLF)\s$/m', "a\r\nb", $end, \PREG_OFFSET_CAPTURE));
        $this->assertSame([["\r", 1]], $end);
        $this->assertSame(1, preg_match('/(*ANYCRLF)^(?:\n|b)/m', "a\r\nb", $start, \PREG_OFFSET_CAPTURE));
        $this->assertSame([["\n", 2]], $start);
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: '.$pattern);

        foreach ([null, '1.13.2'] as $version) {
            $result = Regex::create(['cache' => null])->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($literal, $result->literal);
            $this->assertSame($warnings, $result->warnings);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, literal: string, warnings: list<string>}>
     */
    public static function provideLinesInsideCrLf(): iterable
    {
        yield 'a line end under m' => ['pattern' => '/(*ANYCRLF)\s$/m', 'literal' => 'r"(?Rm)[[:space:]]$"', 'warnings' => [self::INSIDE_CRLF]];
        yield 'lines under m, once' => ['pattern' => '/(*ANYCRLF)^a+$|^b$/m', 'literal' => 'r"(?Rm)^a+$|^b$"', 'warnings' => [self::INSIDE_CRLF]];
        yield 'a line start under an inline m' => ['pattern' => '/(*ANYCRLF)(?m)^b/', 'literal' => 'r"(?R)(?m:^)b"', 'warnings' => [self::INSIDE_CRLF]];
        yield 'a line end in a group under m' => ['pattern' => '/(*ANYCRLF)a(?m:b$)/D', 'literal' => 'r"(?R)a(?:b(?m:$))"', 'warnings' => [self::INSIDE_CRLF]];
        yield 'no line start or end' => ['pattern' => '/(*ANYCRLF)a[a-z]b\s/m', 'literal' => 'r"(?Rm)a[a-z]b[[:space:]]"', 'warnings' => []];
        yield 'the start and the end of the subject' => ['pattern' => '/(*ANYCRLF)^a[a-z]b$/D', 'literal' => 'r"(?R)^a[a-z]b$"', 'warnings' => []];
        yield 'the start and the end of the subject under m' => ['pattern' => '/(*ANYCRLF)\Aa[a-z]b\z/m', 'literal' => 'r"(?Rm)\Aa[a-z]b\z"', 'warnings' => []];
    }

    #[Test]
    #[DataProvider('provideNewlinesRefused')]
    public function test_writes_crlf_mode_for_anycrlf_other_conventions_refused(string $pattern, string $dialect, string $message, int $offset): void
    {
        // Oracle: PCRE compiles the pattern.
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: '.$pattern);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $dialect);
            $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
        } catch (TranspileException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($offset, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, dialect: string, message: string, offset: int}>
     */
    public static function provideNewlinesRefused(): iterable
    {
        foreach (['CR', 'LF', 'CRLF', 'ANY', 'NUL'] as $convention) {
            yield '(*'.$convention.') for Rust' => ['pattern' => '/(*'.$convention.')a.b/', 'dialect' => 'rust', 'message' => 'PCRE verbs are not supported in Rust regex.', 'offset' => 0];
        }

        yield 'a newline convention after (*ANYCRLF)' => ['pattern' => '/(*ANYCRLF)(*CR)a.b/', 'dialect' => 'rust', 'message' => 'PCRE verbs are not supported in Rust regex.', 'offset' => 10];
        yield 'what a line break is' => ['pattern' => '/(*BSR_ANYCRLF)a.b/', 'dialect' => 'rust', 'message' => 'PCRE verbs are not supported in Rust regex.', 'offset' => 0];
        yield '\N under (*ANYCRLF)' => ['pattern' => '/(*ANYCRLF)a\Nb/', 'dialect' => 'rust', 'message' => 'Unsupported character type in Rust regex: \N.', 'offset' => 11];
        // Go has no CRLF mode.
        yield '(*ANYCRLF) for Go' => ['pattern' => '/(*ANYCRLF)a.b/', 'dialect' => 'go', 'message' => 'PCRE verbs are not supported in Go regexp.', 'offset' => 0];
    }

    #[Test]
    #[DataProvider('provideUnicode16Scripts')]
    public function test_unicode_16_scripts_from_1_11(string $pattern, string $expected, string $script, int $offset): void
    {
        // The pattern is read as PCRE2 10.49 reads it, whatever engine runs the test.
        $regex = Regex::create(['cache' => null, 'pcre_version' => '10.49']);
        foreach ([null, '1.9', '1.10', '1.10.6'] as $version) {
            try {
                $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));
                $this->fail('Transpiled '.$pattern.' to Rust regex '.var_export($version, true).'.');
            } catch (TranspileException $e) {
                $this->assertSame('The script '.$script.' came with Unicode 16, which Rust regex reads from 1.11: write the pattern for regex 1.11 or later.', $e->getMessage());
                $this->assertSame($offset, $e->offset);
            }
        }

        foreach (['1.11', '1.11.0', '1.12', '1.13.2', '1.14'] as $version) {
            $this->assertSame($expected, $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version))->pattern, 'Rust regex '.$version);
        }

        // Oracle, where the running PCRE2 reads the script, from 10.45: no Latin letter is of it.
        $this->requiresPcre2('10.45', $pattern);
        $this->assertSame(0, preg_match($pattern, 'b'));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, script: string, offset: int}>
     */
    public static function provideUnicode16Scripts(): iterable
    {
        foreach (['Garay', 'Gurung_Khema', 'Kirat_Rai', 'Ol_Onal', 'Sunuwar', 'Todhri', 'Tulu_Tigalari'] as $script) {
            yield $script => ['pattern' => '/\p{sc:'.$script.'}/u', 'expected' => '\p{sc='.$script.'}', 'script' => $script, 'offset' => 0];
        }

        yield 'a four-letter code' => ['pattern' => '/\p{sc:Gara}/u', 'expected' => '\p{sc=Garay}', 'script' => 'Garay', 'offset' => 0];
        yield 'the extensions' => ['pattern' => '/a\p{scx:Todhri}/u', 'expected' => 'a\p{scx=Todhri}', 'script' => 'Todhri', 'offset' => 1];
        yield 'in a class' => ['pattern' => '/[\p{sc:Sunuwar}a]/u', 'expected' => '[\p{sc=Sunuwar}a]', 'script' => 'Sunuwar', 'offset' => 1];
    }

    /**
     * The scripts Unicode 16 added match in PCRE2 from 10.45, which reads
     * them, as the pattern written for regex 1.11 does there.
     */
    #[Test]
    public function test_unicode_16_scripts_from_1_11_match_what_pcre_matches(): void
    {
        $this->requiresCompile('/\p{sc:Garay}/u');

        // Oracle: U+10D40 is the Garay digit zero, and no Latin letter is Garay.
        $this->assertSame([1, 0], [preg_match('/^\p{sc:Garay}$/u', "\u{10D40}"), preg_match('/\p{sc:Garay}/u', 'a')]);

        $this->assertSame('^\p{sc=Garay}$', Regex::create(['cache' => null])->transpile('/^\p{sc:Garay}$/Du', 'rust', new TranspileOptions(rustRegexVersion: '1.11'))->pattern);
    }

    #[Test]
    #[DataProvider('provideUnicode17Scripts')]
    public function test_unicode_17_scripts_refused_for_every_release(string $pattern, string $script, int $offset): void
    {
        foreach ([null, '1.9', '1.11', '1.13.2', '1.14'] as $version) {
            try {
                // The pattern is read as PCRE2 10.49 reads it, whatever engine runs the test.
                Regex::create(['cache' => null, 'pcre_version' => '10.49'])->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));
                $this->fail('Transpiled '.$pattern.' to Rust regex '.var_export($version, true).'.');
            } catch (TranspileException $e) {
                $this->assertSame('The script '.$script.' came with Unicode 17, which no released Rust regex knows.', $e->getMessage());
                $this->assertSame($offset, $e->offset);
            }
        }

        // Oracle, where the running PCRE2 reads the script, from 10.48: the engine compiles the pattern.
        $this->requiresPcre2('10.48', $pattern);
        $this->assertNotFalse(preg_match($pattern, 'a'));
    }

    /**
     * @return iterable<string, array{pattern: string, script: string, offset: int}>
     */
    public static function provideUnicode17Scripts(): iterable
    {
        foreach (['Beria_Erfe', 'Sidetic', 'Tai_Yo', 'Tolong_Siki'] as $script) {
            yield $script => ['pattern' => '/a\p{sc:'.$script.'}/u', 'script' => $script, 'offset' => 1];
        }

        yield 'a four-letter code' => ['pattern' => '/\p{sc:Sidt}/u', 'script' => 'Sidetic', 'offset' => 0];
        yield 'the extensions' => ['pattern' => '/\P{scx:Tai_Yo}/u', 'script' => 'Tai_Yo', 'offset' => 0];
    }

    #[Test]
    public function test_reads_a_version_above_the_newest_known_as_the_newest(): void
    {
        // Oracle: PCRE finds "abb", and a word start before each word.
        $this->assertSame('abb', $this->pcreMatch('/ab*b|ab*c/', 'abbc'));
        $this->assertSame(2, preg_match_all('/[[:<:]]/', 'foo bar'));

        $regex = Regex::create(['cache' => null]);
        $newest = $regex->transpile('/[[:<:]](?:ab*b|ab*c)/', 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));
        $this->assertSame('(?-u:\b{start})(?:ab*b|ab*c)', $newest->pattern);
        $this->assertSame([self::ASCII_TYPES], $newest->notes);

        foreach (['1.13.3', '1.14', '1.14.0', '1.20.3', '1.99999999999999999999'] as $version) {
            $result = $regex->transpile('/[[:<:]](?:ab*b|ab*c)/', 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($version, (new TranspileOptions(rustRegexVersion: $version))->rustRegexVersion);
            $this->assertSame($newest->pattern, $result->pattern, 'Rust regex '.$version);
            $this->assertSame($newest->notes, $result->notes, 'Rust regex '.$version);
        }
    }

    #[Test]
    #[DataProvider('provideMalformedVersions')]
    public function test_refuses_a_malformed_version(string $version): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf(self::MALFORMED, $version));

        new TranspileOptions(rustRegexVersion: $version);
    }

    /**
     * @return iterable<string, array{version: string}>
     */
    public static function provideMalformedVersions(): iterable
    {
        yield 'a word' => ['version' => 'latest'];
        yield 'a major version alone' => ['version' => '1'];
        yield 'a release before 1.9' => ['version' => '1.8.4'];
        yield 'the minor before 1.9' => ['version' => '1.8'];
        yield 'another major' => ['version' => '2.0'];
        yield 'the major before 1' => ['version' => '0.9'];
        yield 'a leading space' => ['version' => ' 1.10'];
        yield 'a patch that is no number' => ['version' => '1.10.x'];
        yield 'an empty string' => ['version' => ''];
        yield 'a trailing dot' => ['version' => '1.10.'];
        yield 'a trailing newline' => ['version' => "1.10\n"];
        yield 'a fourth number' => ['version' => '1.10.0.1'];
        yield 'a leading v' => ['version' => 'v1.10'];
    }

    #[Test]
    public function test_the_python_version_is_checked_as_before_beside_the_rust_one(): void
    {
        $options = new TranspileOptions(false, '3.11', '1.10');

        $this->assertFalse($options->allowLookbehind);
        $this->assertSame('3.11', $options->pythonVersion);
        $this->assertSame('1.10', $options->rustRegexVersion);

        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"pythonVersion" must be a Python release, as "3.11" or "3.11.4", "three" given.');

        new TranspileOptions(pythonVersion: 'three', rustRegexVersion: '1.10');
    }

    #[Test]
    public function test_the_rust_version_leaves_other_dialects_alone(): void
    {
        // Oracle: PCRE finds a word start before each word.
        $this->assertSame(2, preg_match_all('/[[:<:]]\w/', 'foo bar'));

        $regex = Regex::create(['cache' => null]);
        $options = new TranspileOptions(rustRegexVersion: '1.9');

        foreach (['javascript', 'html_pattern', 'python', 'go'] as $dialect) {
            try {
                $plain = $regex->transpile('/[[:<:]]\w/', $dialect);
                $versioned = $regex->transpile('/[[:<:]]\w/', $dialect, $options);

                $this->assertSame($plain->pattern, $versioned->pattern, $dialect);
                $this->assertSame($plain->notes, $versioned->notes, $dialect);
                $this->assertSame($plain->warnings, $versioned->warnings, $dialect);
            } catch (TranspileException $e) {
                $this->assertSame('go', $dialect);
                $this->assertSame('Lookaheads are not supported in Go regexp, which matches in linear time and never looks around.', $e->getMessage());
            }
        }

        $this->assertSame('a(?:b|ab)c', $regex->transpile('/a(?:b|ab)c/', 'javascript', $options)->pattern);
    }

    /**
     * @return list<?array{int, int}>|null
     */
    private static function spans(string $pattern, string $subject): ?array
    {
        if (1 !== preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        return array_values(array_map(static fn (array $match): ?array => null === $match[0] ? null : [$match[1], $match[1] + \strlen($match[0])], array_filter($matches, is_int(...), \ARRAY_FILTER_USE_KEY)));
    }
}
