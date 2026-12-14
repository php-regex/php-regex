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
use PHPRegex\Transpiler\Target\LinearTime\SharedRepeatPrefix;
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
        // A set of one character is that character to the crate, whichever way
        // it is written: under i a character that has no other case, a class
        // that names or leaves one, a property of one.
        yield 'a character with no other case, folded in the other alternative' => ['pattern' => '/中*中|(?i:中)*é/u', 'before' => '(?:中+)?中|(?:(?i:中))*é', 'from' => '中*中|(?:(?i:中))*é', 'subjects' => ['中é', '中中', '中', 'é', '中中é'], 'spans' => [[0, 3]], 'items' => [['中*', 0, '(?:中+)?']]];
        yield 'a character with no other case, folded in the first alternative' => ['pattern' => '/(?i:€)*€|€*x/u', 'before' => '(?:(?:(?i:€))+)?€|€*x', 'from' => '(?:(?i:€))*€|€*x', 'subjects' => ['€x', '€€', '€', 'x', '€€x'], 'spans' => [[0, 3]], 'items' => [['(?i:€)*', 0, '(?:(?:(?i:€))+)?']]];
        yield 'a pattern folded but for one alternative' => ['pattern' => '/(?i)€*€|(?-i)€*x/u', 'before' => '(?:(?i:€)+)?(?i:€)|€*x', 'from' => '(?i:€)*(?i:€)|€*x', 'subjects' => ['€x', '€€', '€', 'x', '€€x'], 'spans' => [[0, 3]], 'items' => [['€*', 4, '(?:(?i:€)+)?']]];
        yield 'a property of one character and the character folded' => ['pattern' => '/\p{Zl}*\x{2028}|(?i:\x{2028})*x/u', 'before' => '(?:\p{Zl}+)?\x{2028}|(?:(?i:\x{2028}))*x', 'from' => '\p{Zl}*\x{2028}|(?:(?i:\x{2028}))*x', 'subjects' => ["\u{2028}x", "\u{2028}\u{2028}", 'x', "\u{2028}\u{2028}x"], 'spans' => [[0, 3]], 'items' => [['\p{Zl}*', 0, '(?:\p{Zl}+)?']]];
        yield 'a folded character before the repeat' => ['pattern' => '/(?i:中)1*1|中1*2/u', 'before' => '(?:(?i:中))(?:1+)?1|中1*2', 'from' => '(?:(?i:中))1*1|中1*2', 'subjects' => ['中112', '中12', '中2', '中11'], 'spans' => [[0, 5]], 'items' => [['1*', 8, '(?:1+)?']]];
        yield 'a whole alternative folded' => ['pattern' => '/(?i:中1*1)|中1*2/u', 'before' => '(?:(?i:中)(?:(?i:1)+)?(?i:1))|中1*2', 'from' => '(?:(?i:中)(?i:1)*(?i:1))|中1*2', 'subjects' => ['中112', '中12', '中2', '中11'], 'spans' => [[0, 5]], 'items' => [['1*', 7, '(?:(?i:1)+)?']]];
        yield 'one alternative left out of i' => ['pattern' => '/中1*1|(?-i:中)1*2/iu', 'before' => '中(?:1+)?1|(?:(?-i:中))1*2', 'from' => '中1*1|(?:(?-i:中))1*2', 'subjects' => ['中112', '中12', '中2', '中11'], 'spans' => [[0, 5]], 'items' => [['1*', 3, '(?:1+)?']]];
        yield 'a folded sign before digits' => ['pattern' => '/(?i:№)\d*1|№\d*2/u', 'before' => '(?:(?i:№))(?:\p{Nd}+)?1|№\p{Nd}*2', 'from' => '(?:(?i:№))\p{Nd}*1|№\p{Nd}*2', 'subjects' => ['№112', '№12', '№2', '№11'], 'spans' => [[0, 5]], 'items' => [['\d*', 8, '(?:\p{Nd}+)?']]];
        yield 'the folded character repeated' => ['pattern' => '/(?i:中)*中|中*a/u', 'before' => '(?:(?:(?i:中))+)?中|中*a', 'from' => '(?:(?i:中))*中|中*a', 'subjects' => ['中a', '中中', 'a', '中中a'], 'spans' => [[0, 3]], 'items' => [['(?i:中)*', 0, '(?:(?:(?i:中))+)?']]];
        // Characters that follow each other are one run to the crate, folded or not.
        yield 'folded characters that follow each other' => ['pattern' => '/(?i:中1)x*x|中1x*y/u', 'before' => '(?:(?i:中)(?i:1))(?:x+)?x|中1x*y', 'from' => '(?:(?i:中)(?i:1))x*x|中1x*y', 'subjects' => ['中1xy', '中1xx', '中1y', '中1x'], 'spans' => [[0, 5]], 'items' => [['x*', 9, '(?:x+)?']]];
        yield 'a folded character before another' => ['pattern' => '/(?i:中)a1*1|中a1*2/u', 'before' => '(?:(?i:中))a(?:1+)?1|中a1*2', 'from' => '(?:(?i:中))a1*1|中a1*2', 'subjects' => ['中a12', '中a112', '中a2', '中a11'], 'spans' => [[0, 5]], 'items' => [['1*', 9, '(?:1+)?']]];
        yield 'a class that leaves one character, under i' => ['pattern' => '/(?i)[^\x00-0\x32-\x{10FFFF}]a*a|(?-i:1)a*b/u', 'before' => '(?i:[^\x00-0\x32-\x{10FFFF}])(?:(?i:a)+)?(?i:a)|(?:1)(?i:a)*(?i:b)', 'from' => '(?i:[^\x00-0\x32-\x{10FFFF}])(?i:a)*(?i:a)|(?:1)(?i:a)*(?i:b)', 'subjects' => ['1ab', '1aa', '1b', '1aab'], 'spans' => [[0, 2]], 'items' => [['a*', 28, '(?:(?i:a)+)?']]];
        yield 'a class that leaves a property of one character out' => ['pattern' => '/[^\P{Zl}]a*a|\x{2028}a*b/u', 'before' => '[^\P{Zl}](?:a+)?a|\x{2028}a*b', 'from' => '[^\P{Zl}]a*a|\x{2028}a*b', 'subjects' => ["\u{2028}aab", "\u{2028}ab", "\u{2028}b", "\u{2028}aa"], 'spans' => [[0, 5]], 'items' => [['a*', 9, '(?:a+)?']]];
        yield 'a class that leaves the paragraph separator alone' => ['pattern' => '/[^\P{Zp}]a*a|\x{2029}a*b/u', 'before' => '[^\P{Zp}](?:a+)?a|\x{2029}a*b', 'from' => '[^\P{Zp}]a*a|\x{2029}a*b', 'subjects' => ["\u{2029}aab", "\u{2029}ab", "\u{2029}b", "\u{2029}aa"], 'spans' => [[0, 5]], 'items' => [['a*', 9, '(?:a+)?']]];
        yield 'a class of one character in a class, under i' => ['pattern' => '/(?i:[中])1*1|\x{4E2D}1*2/u', 'before' => '(?:(?i:[中]))(?:1+)?1|\x{4E2D}1*2', 'from' => '(?:(?i:[中]))1*1|\x{4E2D}1*2', 'subjects' => ['中112', '中12', '中2', '中11'], 'spans' => [[0, 5]], 'items' => [['1*', 10, '(?:1+)?']]];
        // A folded letter is the set of its cases, near it or far from it.
        yield 'a folded letter and the class of its cases' => ['pattern' => '/(?i:é)1*1|[éÉ]1*2/u', 'before' => '(?:(?i:é))(?:1+)?1|[éÉ]1*2', 'from' => '(?:(?i:é))1*1|[éÉ]1*2', 'subjects' => ['é112', 'É112', 'é12', 'É2', 'é11'], 'spans' => [[0, 4]], 'items' => [['1*', 7, '(?:1+)?']]];
        yield 'a folded letter whose cases are far, and their class' => ['pattern' => '/(?i:µ)x*x|[µμΜ]x*y/u', 'before' => '(?:(?i:µ))(?:x+)?x|[µμΜ]x*y', 'from' => '(?:(?i:µ))x*x|[µμΜ]x*y', 'subjects' => ['µxy', 'μxy', 'Μxy', 'µy', 'µxx'], 'spans' => [[0, 3]], 'items' => [['x*', 7, '(?:x+)?']]];
        // A class the tables are asked for may be one character: among alternatives of one character each it leaves
        // them a class or alternatives, which get an alternative that never matches rather than their last one again.
        yield 'a class that may leave one character among alternatives' => ['pattern' => '/(?:[^\P{Zl}]|a)x*x|[\x{2028}a]x*y/u', 'before' => '(?:[^\P{Zl}]|a|[^\x00-\x{10FFFF}]{2})x*x|[\x{2028}a]x*y', 'from' => '(?:[^\P{Zl}]|a)x*x|[\x{2028}a]x*y', 'subjects' => ["\u{2028}xy", 'axy', "\u{2028}y", 'axx'], 'spans' => [[0, 4]], 'items' => [['[^\P{Zl}]|a', 3, '[^\P{Zl}]|a|[^\x00-\x{10FFFF}]{2}']]];
        // Alternatives of one character each in a group of their own are one class to the crate, where it reads them
        // all as classes, beside the other alternatives: the class written among those is the same item.
        yield 'a class and the group of its characters among other alternatives' => ['pattern' => '/(?:[kK\x{212A}]|K|ab)x*x|(?:(?:k|K|\x{212A})|K|ab)x*y/iu', 'before' => '(?:[kK\x{212A}]|K|ab|ab)x*x|(?:(?:k|K|\x{212A})|K|ab)x*y', 'from' => '(?:[kK\x{212A}]|K|ab)x*x|(?:(?:k|K|\x{212A})|K|ab)x*y', 'subjects' => ['kxy', 'abxy', "\u{212A}xx", 'Ky'], 'spans' => [[0, 2]], 'items' => [['[kK\x{212A}]|K|ab', 3, '[kK\x{212A}]|K|ab|ab']]];
        yield 'a class and the group of its characters beside a digit' => ['pattern' => '/(?:[kK\x{212A}]|1)x*x|(?:(?:k|\x{212A})|1)x*y/iu', 'before' => '(?:[kK\x{212A}]|1|1)x*x|(?:(?:k|\x{212A})|1)x*y', 'from' => '(?:[kK\x{212A}]|1)x*x|(?:(?:k|\x{212A})|1)x*y', 'subjects' => ['kxy', '1xy', "\u{212A}xx", '1y'], 'spans' => [[0, 2]], 'items' => [['[kK\x{212A}]|1', 3, '[kK\x{212A}]|1|1']]];
        yield 'the group of its characters beside a digit, and the class' => ['pattern' => '/(?:(?:k|\x{212A})|1)x*x|(?:[kK\x{212A}]|1)x*y/iu', 'before' => '(?:(?:k|\x{212A})|1|[^\x00-\x{10FFFF}]{2})x*x|(?:[kK\x{212A}]|1)x*y', 'from' => '(?:(?:k|\x{212A})|1)x*x|(?:[kK\x{212A}]|1)x*y', 'subjects' => ['kxy', '1xy', "\u{212A}xx", '1y'], 'spans' => [[0, 2]], 'items' => [['(?:k|\x{212A})|1', 3, '(?:k|\x{212A})|1|[^\x00-\x{10FFFF}]{2}']]];
        // Alternatives of single characters are a class, folded or not.
        yield 'alternatives of a folded character and another' => ['pattern' => '/(?:(?i:中)|a)x*x|[中a]x*y/u', 'before' => '(?:(?:(?i:中))|a)(?:x+)?x|[中a]x*y', 'from' => '(?:(?:(?i:中))|a)x*x|[中a]x*y', 'subjects' => ['中xy', 'axy', '中y', 'axx'], 'spans' => [[0, 4]], 'items' => [['x*', 14, '(?:x+)?']]];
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

    /**
     * The other cases of a letter are read from the tables of the running
     * PCRE2, and the crate has its own, of Unicode 15 before regex 1.11:
     * a letter that got its other case since is one character there, and
     * the set of two here. A folded letter then counts as the letter alone
     * and as any class between the letter and its cases: the item written
     * another way without need matches the same, where one left as it is
     * would not.
     *
     * Alternatives of one character or one set each are one set to the
     * crate when it reads them all as characters, or all as sets, and stay
     * alternatives otherwise: with such a letter among them it may read
     * either. Their last one again would leave the set as it is: they get
     * an alternative that is neither a character nor a set and never
     * matches, which leaves them alternatives in every release.
     *
     * @param list<?array{int, int}> $spans what preg_match() finds in the subject, byte offsets
     */
    #[Test]
    #[DataProvider('provideLettersTheCrateMayReadAlone')]
    public function test_rewrites_where_the_crate_may_read_a_folded_letter_alone(string $pattern, string $before, string $subject, array $spans): void
    {
        // The capital of U+019B came with Unicode 16, which PCRE2 reads from 10.45: before, the letter is a character here too.
        $this->requiresPcre2For($pattern, ['10.45' => ['/(?:(?i:ƛ)|1)x*x|[ƛ1]x*y/u', '/(?:(?i:ƛ)|1)x*x|(?:[ƛꟜ]|1)x*y/u', '/(?:(?i:ƛ)|1|ab)x*x|(?:[ƛꟜ]|1|ab)x*y/u']]);

        // Oracle: what PCRE finds, and that it reads the written pattern alike.
        $this->assertSame($spans, self::spans($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $before, [$subject]);

        $regex = Regex::create(['cache' => null]);

        $this->assertSame($before, $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'))->pattern);
        $this->assertSame([], $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'))->notes);
    }

    /**
     * @return iterable<string, array{pattern: string, before: string, subject: string, spans: list<?array{int, int}>}>
     */
    public static function provideLettersTheCrateMayReadAlone(): iterable
    {
        // U+A7DC, the capital of U+019B, and U+1C89, the capital of U+1C8A, came with Unicode 16.
        yield 'a letter whose capital came with Unicode 16' => ['pattern' => '/(?i:ƛ)1*1|ƛ1*2/u', 'before' => '(?:(?i:ƛ))(?:1+)?1|ƛ1*2', 'subject' => 'ƛ112', 'spans' => [[0, 4]]];
        yield 'the same before another character' => ['pattern' => '/(?i:ƛ)a1*1|ƛa1*2/u', 'before' => '(?:(?i:ƛ))a(?:1+)?1|ƛa1*2', 'subject' => 'ƛa112', 'spans' => [[0, 5]]];
        yield 'the same after another character' => ['pattern' => '/a(?i:ƛ)1*1|aƛ1*2/u', 'before' => 'a(?:(?i:ƛ))(?:1+)?1|aƛ1*2', 'subject' => 'aƛ112', 'spans' => [[0, 5]]];
        yield 'the same, repeated' => ['pattern' => '/(?i:ƛ)*ƛ|ƛ*a/u', 'before' => '(?:(?:(?i:ƛ))+)?ƛ|ƛ*a', 'subject' => 'ƛa', 'spans' => [[0, 2]]];
        yield 'a letter that came with its capital in Unicode 16' => ['pattern' => '/(?i:\x{1C8A})1*1|\x{1C8A}1*2/u', 'before' => '(?:(?i:\x{1C8A}))(?:1+)?1|\x{1C8A}1*2', 'subject' => "\u{1C8A}112", 'spans' => [[0, 5]]];
        yield 'the letter in a class beside another' => ['pattern' => '/(?i:[ƛ1])x*x|[ƛ1]x*y/u', 'before' => '(?:(?i:[ƛ1]))(?:x+)?x|[ƛ1]x*y', 'subject' => '1xy', 'spans' => [[0, 2]]];
        // A letter every release knows the two cases of: the crate reads a set and a character, two items.
        yield 'a letter of two cases and the letter alone' => ['pattern' => '/(?i:é)x*x|éx*y/u', 'before' => '(?:(?i:é))(?:x+)?x|éx*y', 'subject' => 'éxy', 'spans' => [[0, 3]]];
        // Among alternatives of one character or one set each, the letter leaves them a set or alternatives.
        yield 'the letter among alternatives of one character' => ['pattern' => '/(?:(?i:ƛ)|1)x*x|[ƛ1]x*y/u', 'before' => '(?:(?:(?i:ƛ))|1|[^\x00-\x{10FFFF}]{2})x*x|[ƛ1]x*y', 'subject' => '1xy', 'spans' => [[0, 2]]];
        yield 'the letter among alternatives, and the class of its cases among others' => ['pattern' => '/(?:(?i:ƛ)|1)x*x|(?:[ƛꟜ]|1)x*y/u', 'before' => '(?:(?:(?i:ƛ))|1|[^\x00-\x{10FFFF}]{2})x*x|(?:[ƛꟜ]|1)x*y', 'subject' => 'ƛxy', 'spans' => [[0, 3]]];
        yield 'a letter of two cases among alternatives written alike' => ['pattern' => '/(?:(?i:é)|1)x*x|(?:(?i:é)|1)x*y/u', 'before' => '(?:(?:(?i:é))|1|[^\x00-\x{10FFFF}]{2})x*x|(?:(?:(?i:é))|1)x*y', 'subject' => 'éxy', 'spans' => [[0, 3]]];
        yield 'a letter of two cases among alternatives of classes' => ['pattern' => '/(?:(?i:é)|[ab])x*x|[éÉab]x*y/u', 'before' => '(?:(?:(?i:é))|[ab]|[^\x00-\x{10FFFF}]{2})x*x|[éÉab]x*y', 'subject' => 'axy', 'spans' => [[0, 2]]];
        // In a group of their own they are one set to a crate that reads the letter alone, beside the other alternatives.
        yield 'the letter among alternatives of one character in a group of their own' => ['pattern' => '/(?:(?:(?i:ƛ)|1)|ab)x*x|(?:[ƛ1]|ab)x*y/u', 'before' => '(?:(?:(?:(?i:ƛ))|1)|ab|ab)x*x|(?:[ƛ1]|ab)x*y', 'subject' => '1xy', 'spans' => [[0, 2]]];
        yield 'the same alternatives beside the class of the cases' => ['pattern' => '/(?:(?i:ƛ)|1|ab)x*x|(?:[ƛꟜ]|1|ab)x*y/u', 'before' => '(?:(?:(?i:ƛ))|1|ab|ab)x*x|(?:[ƛꟜ]|1|ab)x*y', 'subject' => 'ƛxy', 'spans' => [[0, 3]]];
        yield 'such alternatives counted exactly' => ['pattern' => '/(?:(?i:é)|1){2}x|(?:(?i:é)|1){2}y/u', 'before' => '(?:(?:(?i:é))|1|[^\x00-\x{10FFFF}]{2}){2}x|(?:(?:(?i:é))|1){2}y', 'subject' => 'é1y', 'spans' => [[0, 4]]];
        // An ASCII letter has its other case in every release: a set beside a character, alternatives that get their last one again.
        yield 'an ASCII letter among alternatives of one character' => ['pattern' => '/(?:a|1)x*x|(?:a|1)x*y/iu', 'before' => '(?:a|1|1)x*x|(?:a|1)x*y', 'subject' => 'Axy', 'spans' => [[0, 2]]];
    }

    /**
     * A property the running PCRE2 does not read is a set its tables
     * cannot tell: it is taken for any other set, and the item is written
     * another way, which matches the same, rather than left where the
     * crate may read it once for every alternative.
     */
    #[Test]
    #[DataProvider('provideSetsTheTablesCannotTell')]
    public function test_takes_a_set_the_tables_cannot_tell_for_any_other(string $unread, string $alternatives, string $flags, string $expected): void
    {
        // Oracle: PCRE2 does not compile the property, which the crate reads, and reads the others.
        $this->assertFalse(@preg_match($unread, ''));
        $this->assertSame(1, preg_match('/\p{Mn}/u', "\u{301}"));

        $this->assertSame($expected, (SharedRepeatPrefix::rewrite($alternatives, $flags) ?? [null])[0]);
        // Two properties it reads are told apart.
        $this->assertNull(SharedRepeatPrefix::rewrite('\p{Mn}*a|\p{Nd}*b', $flags));
    }

    /**
     * @return iterable<string, array{unread: string, alternatives: string, flags: string, expected: string}>
     */
    public static function provideSetsTheTablesCannotTell(): iterable
    {
        yield 'a property and a class that holds it' => ['unread' => '/\p{gcb:Extend}/u', 'alternatives' => '\p{gcb=Extend}*a|[\p{gcb=Extend}x]*b', 'flags' => '', 'expected' => '(?:\p{gcb=Extend}+)?a|[\p{gcb=Extend}x]*b'];
        yield 'a negated class that holds it and a letter, under i' => ['unread' => '/\p{gcb:Extend}/u', 'alternatives' => '[^\p{gcb=Extend}]*a|x*b', 'flags' => 'i', 'expected' => '(?:[^\p{gcb=Extend}]+)?a|x*b'];
        yield 'its complement and a property the tables tell, under i' => ['unread' => '/\P{wb:Numeric}/u', 'alternatives' => '\P{wb=Numeric}*a|\p{Mn}*b', 'flags' => 'i', 'expected' => '(?:\P{wb=Numeric}+)?a|\p{Mn}*b'];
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
        // A folded character joins the run it stands in: the runs differ.
        yield 'runs that differ past a folded character' => ['pattern' => '/(?i:中)ab*b|中cb*c/u', 'expected' => '(?:(?i:中))ab*b|中cb*c', 'subject' => '中cbc', 'match' => '中cbc'];
        yield 'a folded character and another one' => ['pattern' => '/(?i:中)b*b|文b*c/u', 'expected' => '(?:(?i:中))b*b|文b*c', 'subject' => '文bc', 'match' => '文bc'];
        // The cases of a folded letter are not every class that holds them.
        yield 'a folded letter and a wider class' => ['pattern' => '/(?i:é)x*x|[éÉe]x*y/u', 'expected' => '(?:(?i:é))x*x|[éÉe]x*y', 'subject' => 'exy', 'match' => 'exy'];
        yield 'a folded letter and its other case alone' => ['pattern' => '/(?i:é)x*x|Éx*y/u', 'expected' => '(?:(?i:é))x*x|Éx*y', 'subject' => 'Éxy', 'match' => 'Éx'];
        yield 'folded classes that differ' => ['pattern' => '/(?i:[a-z])+x|(?i:a)+y/u', 'expected' => '(?:(?i:[a-z]))+x|(?:(?i:a))+y', 'subject' => 'aay', 'match' => 'aay'];
        yield 'repeats of runs of another length' => ['pattern' => '/(?:ab)*a|(?:abc)*b/', 'expected' => '(?:ab)*a|(?:abc)*b', 'subject' => 'abcb', 'match' => 'a'];
        yield 'a property and one of its categories' => ['pattern' => '/\p{L}+1|\p{Lu}+2/u', 'expected' => '\p{L}+1|\p{Lu}+2', 'subject' => 'AB2', 'match' => 'AB2'];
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
     * neither assertion. "[[:<:]]" and "[[:>:]]" are refused as what the
     * pattern writes, where it writes it, and never as the "\b" and the
     * lookaround PCRE2 reads them as, which the pattern does not hold;
     * those two written by hand are refused where they stand.
     */
    #[Test]
    #[DataProvider('provideWordEdgesNotWritten')]
    public function test_refuses_them_under_u(string $pattern, string $dialect, string $message, int $offset): void
    {
        // Oracle: PCRE compiles the pattern.
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: '.$pattern);

        foreach ([null, '1.9', '1.13.2'] as $version) {
            try {
                Regex::create(['cache' => null])->transpile($pattern, $dialect, new TranspileOptions(rustRegexVersion: $version));
                $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
            } catch (TranspileException $e) {
                $this->assertSame($message, $e->getMessage(), (string) $version);
                $this->assertSame($offset, $e->offset, (string) $version);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, dialect: string, message: string, offset: int}>
     */
    public static function provideWordEdgesNotWritten(): iterable
    {
        $underU = 'Rust regex reads \b otherwise than PCRE under u, which reads a word character with UCP, and has no lookaround to write it with: without u, both read it in ASCII.';

        $startUnderU = 'Rust regex reads the start of a word, "[[:<:]]", otherwise than PCRE under u, which reads a word character with UCP: without u, both read it in ASCII.';
        $endUnderU = 'Rust regex reads the end of a word, "[[:>:]]", otherwise than PCRE under u, which reads a word character with UCP: without u, both read it in ASCII.';
        $startForGo = 'Go regexp has no start of a word, "[[:<:]]", and no lookaround to write it with.';
        $endForGo = 'Go regexp has no end of a word, "[[:>:]]", and no lookaround to write it with.';

        yield 'a word start under u' => ['pattern' => '/a[[:<:]]b/u', 'dialect' => 'rust', 'message' => $startUnderU, 'offset' => 1];
        yield 'a word end under u' => ['pattern' => '/ab[[:>:]]/u', 'dialect' => 'rust', 'message' => $endUnderU, 'offset' => 2];
        yield 'a word start alone under u' => ['pattern' => '/[[:<:]]/u', 'dialect' => 'rust', 'message' => $startUnderU, 'offset' => 0];
        yield 'a word end in a group under u' => ['pattern' => '/(a|b[[:>:]])/u', 'dialect' => 'rust', 'message' => $endUnderU, 'offset' => 4];
        yield 'a word start under an inline u' => ['pattern' => '/(*UTF)(*UCP)a[[:<:]]b/', 'dialect' => 'rust', 'message' => 'PCRE verbs are not supported in Rust regex.', 'offset' => 0];
        yield 'a word start by hand under u' => ['pattern' => '/a\b(?=\w)/u', 'dialect' => 'rust', 'message' => $underU, 'offset' => 1];
        yield 'a word end by hand under u' => ['pattern' => '/\b(?<=\w)/u', 'dialect' => 'rust', 'message' => $underU, 'offset' => 0];
        yield 'a word start by hand in a group under u' => ['pattern' => '/a(?:\b(?=\w))/u', 'dialect' => 'rust', 'message' => $underU, 'offset' => 4];
        yield 'a word start for Go' => ['pattern' => '/[[:<:]]a/', 'dialect' => 'go', 'message' => $startForGo, 'offset' => 0];
        yield 'a word end for Go' => ['pattern' => '/ab[[:>:]]/', 'dialect' => 'go', 'message' => $endForGo, 'offset' => 2];
        yield 'a word start under u for Go' => ['pattern' => '/a[[:<:]]b/u', 'dialect' => 'go', 'message' => $startForGo, 'offset' => 1];
        yield 'a word end under i for Go' => ['pattern' => '/a[[:>:]]/i', 'dialect' => 'go', 'message' => $endForGo, 'offset' => 1];
        yield 'a word start by hand for Go' => ['pattern' => '/a\b(?=\w)/', 'dialect' => 'go', 'message' => 'Lookaheads are not supported in Go regexp, which matches in linear time and never looks around.', 'offset' => 3];
        yield 'a word end by hand for Go' => ['pattern' => '/\b(?<=\w)/', 'dialect' => 'go', 'message' => 'Lookbehinds are not supported in Go regexp, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'a word start by hand in a group for Go' => ['pattern' => '/a(?:\b(?=\w))/', 'dialect' => 'go', 'message' => 'Lookaheads are not supported in Go regexp, which matches in linear time and never looks around.', 'offset' => 6];
        // Shapes other than the two PCRE2 gives "[[:<:]]" and "[[:>:]]".
        yield 'a word boundary before what is no word' => ['pattern' => '/\b(?!\w)/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'a word boundary before a class' => ['pattern' => '/\b(?=[\w])/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'a lookahead repeated after a word boundary' => ['pattern' => '/\b(?=\w)+/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'no word boundary before the lookbehind' => ['pattern' => '/\B(?<=\w)/', 'dialect' => 'rust', 'message' => 'Lookbehinds are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
    }

    /**
     * A newline convention is refused for Rust and for Go, "(*ANYCRLF)" as
     * the others: Rust's CRLF mode is not it.
     */
    #[Test]
    #[DataProvider('provideNewlineConventions')]
    public function test_refuses_a_newline_convention(string $pattern, string $dialect, string $message, int $offset): void
    {
        // Oracle: PCRE compiles the pattern.
        $this->assertNotFalse(preg_match($pattern, ''), 'Oracle: '.$pattern);

        foreach ([null, '1.9', '1.13.2'] as $version) {
            try {
                Regex::create(['cache' => null])->transpile($pattern, $dialect, new TranspileOptions(rustRegexVersion: $version));
                $this->fail('Transpiled '.$pattern.' to '.$dialect.'.');
            } catch (TranspileException $e) {
                $this->assertSame($message, $e->getMessage());
                $this->assertSame($offset, $e->offset);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, dialect: string, message: string, offset: int}>
     */
    public static function provideNewlineConventions(): iterable
    {
        foreach (['rust' => 'Rust regex', 'go' => 'Go regexp'] as $dialect => $label) {
            foreach (['CR', 'LF', 'CRLF', 'ANYCRLF', 'ANY', 'NUL'] as $convention) {
                yield '(*'.$convention.') for '.$label => ['pattern' => '/(*'.$convention.')a.b/', 'dialect' => $dialect, 'message' => 'PCRE verbs are not supported in '.$label.'.', 'offset' => 0];
            }

            yield '(*ANYCRLF) under m for '.$label => ['pattern' => '/(*ANYCRLF)^.+$/m', 'dialect' => $dialect, 'message' => 'PCRE verbs are not supported in '.$label.'.', 'offset' => 0];
            yield 'a second convention for '.$label => ['pattern' => '/(*ANYCRLF)(*CR)a.b/', 'dialect' => $dialect, 'message' => 'PCRE verbs are not supported in '.$label.'.', 'offset' => 0];
            yield 'what a line break is for '.$label => ['pattern' => '/(*BSR_ANYCRLF)a.b/', 'dialect' => $dialect, 'message' => 'PCRE verbs are not supported in '.$label.'.', 'offset' => 0];
        }
    }

    /**
     * Under (*ANYCRLF) PCRE2 looks for no match from between the "\r" and
     * the "\n" of "\r\n", unless the pattern writes one of the two: a
     * space before "b" stands there, and the interpreter finds none, where
     * Rust's CRLF mode finds it. The JIT of PCRE2 does not always agree
     * with the interpreter there, so the convention has no spelling.
     */
    #[Test]
    public function test_refuses_anycrlf_which_the_crlf_mode_of_rust_is_not(): void
    {
        // Oracle: without the convention the "\n" before "b" is found; under
        // it the interpreter finds nothing.
        $this->assertSame(1, preg_match('/(*NO_JIT)[[:space:]]b/', "a\r\nb", $found, \PREG_OFFSET_CAPTURE));
        $this->assertSame([["\nb", 2]], $found);
        $this->assertSame(0, preg_match('/(*NO_JIT)(*ANYCRLF)[[:space:]]b/', "a\r\nb"));

        $regex = Regex::create(['cache' => null]);
        $this->assertSame('[[:space:]]b', $regex->transpile('/[[:space:]]b/', 'rust')->pattern);

        foreach (['rust' => 'Rust regex', 'go' => 'Go regexp'] as $dialect => $label) {
            try {
                $regex->transpile('/(*ANYCRLF)[[:space:]]b/', $dialect);
                $this->fail('Transpiled (*ANYCRLF) to '.$dialect.'.');
            } catch (TranspileException $e) {
                $this->assertSame('PCRE verbs are not supported in '.$label.'.', $e->getMessage());
                $this->assertSame(0, $e->offset);
            }
        }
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
        // A number is written without a leading zero: "1.09" is no way to say 1.9.
        yield 'a minor with a leading zero' => ['version' => '1.09'];
        yield 'a minor with a leading zero, 1.10 read as a number' => ['version' => '1.010'];
        yield 'a patch with a leading zero' => ['version' => '1.10.01'];
        yield 'a patch of two zeros' => ['version' => '1.10.00'];
        yield 'a major with a leading zero' => ['version' => '01.10'];
        yield 'a trailing carriage return' => ['version' => "1.10\r"];
        yield 'a newline before the patch' => ['version' => "1.10\n.2"];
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
                $this->assertSame('Go regexp has no start of a word, "[[:<:]]", and no lookaround to write it with.', $e->getMessage());
                $this->assertSame(0, $e->offset);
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
