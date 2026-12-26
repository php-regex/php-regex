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

use PHPRegex\Parser\Cache\StaticCaches;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\Hir\ClassSetProvider;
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
     * The other cases of a class the alternatives share are asked over the
     * characters that may have one, as those of any class are, and not over
     * every character there is: before PCRE2 10.45 the engine takes most of
     * a second to read two thousand letters so.
     */
    #[Test]
    public function test_the_cases_of_a_shared_class_are_asked_without_a_scan_of_every_character(): void
    {
        $pattern = '/(?:[éà]*b|[éà\x{103}]*c)/iu';
        $this->assertSame('ÉàéB', $this->pcreMatch($pattern, 'ÉàéB'));

        StaticCaches::clear();
        ClassSetProvider::persistIn(null);
        // One scan says which characters may have another case.
        $this->assertSame([[0xC9, 0xC9], [0xE9, 0xE9]], ClassSetProvider::query('\x{E9}', true, 'i')?->ranges);
        $provider = new \ReflectionClass(ClassSetProvider::class);
        $provider->setStaticPropertyValue('unicodeSubject', null);

        $written = Regex::create(['cache' => null])->transpile($pattern, 'rust')->pattern;

        $this->assertSame('null', get_debug_type($provider->getStaticPropertyValue('unicodeSubject')), 'Every character was written, to be scanned.');
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $written, ['ÉàéB', "\u{102}éC", "\u{102}b", 'ÀC', 'x']);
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
        // The two letters fold to each other in the PCRE2 the row was read on. Before 10.45 the tables may be older than
        // the crate's, which may know another case for a character past ASCII: the alternatives that hold one are then
        // written another way, not the repeat after them (provideCasesOlderTablesDoNotKnow has both).
        $this->requiresPcre2For($pattern, [
            '10.40' => ["/\u{DF}x*x|\\x{1E9E}x*y/iu"],
            '10.45' => ['/(?:\x{4E2D}|\x{6587})x*x|[\x{6587}\x{4E2D}]x*y/iu', '/(?:(?i:中)|a)x*x|[中a]x*y/u'],
        ]);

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
        // Beside a digit alone the class and the digit are, with the digit again, the set they were to a crate that
        // reads the group as one: they get the alternative that never matches, on whichever side the group stands.
        yield 'a class and the group of its characters beside a digit' => ['pattern' => '/(?:[kK\x{212A}]|1)x*x|(?:(?:k|\x{212A})|1)x*y/iu', 'before' => '(?:[kK\x{212A}]|1|[^\x00-\x{10FFFF}]{2})x*x|(?:(?:k|\x{212A})|1)x*y', 'from' => '(?:[kK\x{212A}]|1)x*x|(?:(?:k|\x{212A})|1)x*y', 'subjects' => ['kxy', '1xy', "\u{212A}xx", '1y'], 'spans' => [[0, 2]], 'items' => [['[kK\x{212A}]|1', 3, '[kK\x{212A}]|1|[^\x00-\x{10FFFF}]{2}']]];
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
        // Classes of listed characters that differ by one are two items.
        $this->assertSame([[0, 1]], self::spans('/[a-c]*a|[a-d]*b/', 'ab'));
        $this->assertSame('[a-c]*a|[a-d]*b', $regex->transpile('/[a-c]*a|[a-d]*b/', 'rust')->pattern);
        // Two properties are the crate's to tell apart, by its own tables: the first is written another way.
        $this->assertSame([[0, 1]], self::spans('/\p{L}*a|\p{Lu}*b/u', 'ab'));
        $this->assertSame('(?:\p{L}+)?a|\p{Lu}*b', $regex->transpile('/\p{L}*a|\p{Lu}*b/u', 'rust')->pattern);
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
     * The tables may be older here as well: PCRE2 reads Unicode 16 from
     * 10.45, and the crate from 1.11. The capital of U+019B is then a
     * character no table here knows, which the letter may fold to there:
     * the rows read the same on every PCRE2.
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
        // The class of the two cases is what regex 1.11 reads for the folded letter, whatever the running PCRE2 knows of the capital.
        yield 'the letter, and the class of its two cases' => ['pattern' => '/(?i:ƛ)x*x|[ƛꟜ]x*y/u', 'before' => '(?:(?i:ƛ))(?:x+)?x|[ƛꟜ]x*y', 'subject' => 'ƛxy', 'spans' => [[0, 3]]];
        yield 'every character but the letter, and every one but its two cases' => ['pattern' => '/(?i:[^ƛ])x*x|[^ƛꟜ]x*y/u', 'before' => '(?:(?i:[^ƛ]))(?:x+)?x|[^ƛꟜ]x*y', 'subject' => 'axy', 'spans' => [[0, 2]]];
        // The capital is no character to a PCRE2 before 10.45, and may be a case of any other past ASCII to the crate.
        yield 'the capital, and the class of the two cases' => ['pattern' => '/(?i:Ƛ)x*x|[ƛꟜ]x*y/u', 'before' => '(?:(?i:Ƛ))(?:x+)?x|[ƛꟜ]x*y', 'subject' => 'Ƛxy', 'spans' => [[0, 4]]];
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
     * Alternatives every one of the alternatives around them starts with
     * are written another way as a repeat is: with their last one again
     * they are other alternatives to the crate. Where one of them, or of
     * those they are compared with, may be a character or a set, the crate
     * may read them as one set of characters, the same with their last one
     * again: they get the alternative that never matches as well.
     *
     * Written so they are taken out no more, whatever stands around them:
     * a repeat the alternatives around them start with is written another
     * way in its turn, and nothing is left that the crate reads once for
     * every alternative.
     *
     * @param list<?array{int, int}>           $spans what preg_match() finds in the subject, byte offsets
     * @param list<array{string, int, string}> $items each item written another way: as the pattern writes it, where, and as written
     */
    #[Test]
    #[DataProvider('provideAlternativesThatStayOneSet')]
    public function test_rewrites_alternatives_that_stay_one_set_with_their_last_one_again(string $pattern, string $before, string $subject, array $spans, array $items): void
    {
        // Oracle: what PCRE finds, and that it reads the written pattern alike.
        $this->assertSame($spans, self::spans($pattern, $subject), 'Oracle: '.$pattern);
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $before, [$subject]);

        $regex = Regex::create(['cache' => null]);
        $result = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));

        $this->assertSame($before, $result->pattern);
        $this->assertSame(
            array_map(static fn (array $item): string => \sprintf(self::REWRITTEN, ...$item), $items),
            array_values(array_filter($result->notes, static fn (string $note): bool => str_starts_with($note, 'Wrote "'))),
        );
        // Nothing is left that the crate takes out, with tables older than its own or not.
        $this->assertNull(SharedRepeatPrefix::rewrite($before, '', true));
        $this->assertNull(SharedRepeatPrefix::rewrite($before, '', false));
        $this->assertSame([], $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'))->notes);
    }

    /**
     * @return iterable<string, array{pattern: string, before: string, subject: string, spans: list<?array{int, int}>, items: list<array{string, int, string}>}>
     */
    public static function provideAlternativesThatStayOneSet(): iterable
    {
        yield 'a character and a class, beside a letter that may be either and the character' => ['pattern' => '/(?:中|[ƛꟜ])x|(?:(?i:ƛ)|中)y/u', 'before' => '(?:中|[ƛꟜ]|[^\x00-\x{10FFFF}]{2})x|(?:(?:(?i:ƛ))|中)y', 'subject' => 'ƛy', 'spans' => [[0, 3]], 'items' => [['中|[ƛꟜ]', 3, '中|[ƛꟜ]|[^\x00-\x{10FFFF}]{2}']]];
        yield 'the same after a repeat the alternatives around them start with' => ['pattern' => '/[a中]*((?:中|[ƛꟜ])x|(?:(?i:ƛ)|中)y)|[a中]*xq/u', 'before' => '(?:[a中]+)?((?:中|[ƛꟜ]|[^\x00-\x{10FFFF}]{2})x|(?:(?:(?i:ƛ))|中)y)|[a中]*xq', 'subject' => '中中xq', 'spans' => [[0, 7], [3, 7]], 'items' => [['中|[ƛꟜ]', 11, '中|[ƛꟜ]|[^\x00-\x{10FFFF}]{2}'], ['[a中]*', 0, '(?:[a中]+)?']]];
        yield 'the same, counted exactly' => ['pattern' => '/(?:中|[ƛꟜ]){2}x|(?:(?i:ƛ)|中){2}y/u', 'before' => '(?:中|[ƛꟜ]|[^\x00-\x{10FFFF}]{2}){2}x|(?:(?:(?i:ƛ))|中){2}y', 'subject' => 'ƛ中y', 'spans' => [[0, 6]], 'items' => [['中|[ƛꟜ]', 3, '中|[ƛꟜ]|[^\x00-\x{10FFFF}]{2}']]];
        yield 'a character and a class, beside a class that may leave the character and the class' => ['pattern' => '/(?:\x{2028}|[ab])x|(?:[^\P{Zl}]|[ab])y/u', 'before' => '(?:\x{2028}|[ab]|[^\x00-\x{10FFFF}]{2})x|(?:[^\P{Zl}]|[ab])y', 'subject' => "\u{2028}y", 'spans' => [[0, 4]], 'items' => [['\x{2028}|[ab]', 3, '\x{2028}|[ab]|[^\x00-\x{10FFFF}]{2}']]];
        yield 'the same after a repeat the alternatives around them start with, no letter under i' => ['pattern' => '/[a\x{2028}]*((?:\x{2028}|[ab])x|(?:[^\P{Zl}]|[ab])y)|[a\x{2028}]*xq/u', 'before' => '(?:[a\x{2028}]+)?((?:\x{2028}|[ab]|[^\x00-\x{10FFFF}]{2})x|(?:[^\P{Zl}]|[ab])y)|[a\x{2028}]*xq', 'subject' => "\u{2028}\u{2028}xq", 'spans' => [[0, 7], [3, 7]], 'items' => [['\x{2028}|[ab]', 16, '\x{2028}|[ab]|[^\x00-\x{10FFFF}]{2}'], ['[a\x{2028}]*', 0, '(?:[a\x{2028}]+)?']]];
        yield 'alternatives written alike, of several characters, a letter that may be either and a character' => ['pattern' => '/(?:ab|(?i:ƛ)|c)x|(?:ab|(?i:ƛ)|c)y/u', 'before' => '(?:ab|(?:(?i:ƛ))|c|[^\x00-\x{10FFFF}]{2})x|(?:ab|(?:(?i:ƛ))|c)y', 'subject' => 'ƛy', 'spans' => [[0, 3]], 'items' => [['ab|(?i:ƛ)|c', 3, 'ab|(?:(?i:ƛ))|c|[^\x00-\x{10FFFF}]{2}']]];
        yield 'the same after a repeat the alternatives around them start with, written alike' => ['pattern' => '/a*((?:ab|(?i:ƛ)|c)x|(?:ab|(?i:ƛ)|c)y)|a*bxq/u', 'before' => '(?:a+)?((?:ab|(?:(?i:ƛ))|c|[^\x00-\x{10FFFF}]{2})x|(?:ab|(?:(?i:ƛ))|c)y)|a*bxq', 'subject' => 'aabxq', 'spans' => [[0, 4], [1, 4]], 'items' => [['ab|(?i:ƛ)|c', 6, 'ab|(?:(?i:ƛ))|c|[^\x00-\x{10FFFF}]{2}'], ['a*', 0, '(?:a+)?']]];
        // Their last one again leaves no set where none of them may be either, or where it is several characters.
        yield 'alternatives none of which may be either, after such a repeat' => ['pattern' => '/a*((?:ab|c)x|(?:ab|c)y)|a*bxq/', 'before' => '(?:a+)?((?:ab|c|c)x|(?:ab|c)y)|a*bxq', 'subject' => 'aabxq', 'spans' => [[0, 4], [1, 4]], 'items' => [['ab|c', 6, 'ab|c|c'], ['a*', 0, '(?:a+)?']]];
        yield 'alternatives that end on several characters, with a letter that may be either' => ['pattern' => '/a*((?:(?i:ƛ)|c|ab)x|(?:(?i:ƛ)|c|ab)y)|a*bxq/u', 'before' => '(?:a+)?((?:(?:(?i:ƛ))|c|ab|ab)x|(?:(?:(?i:ƛ))|c|ab)y)|a*bxq', 'subject' => 'aabxq', 'spans' => [[0, 4], [1, 4]], 'items' => [['(?i:ƛ)|c|ab', 6, '(?:(?i:ƛ))|c|ab|ab'], ['a*', 0, '(?:a+)?']]];
    }

    /**
     * Each item is written another way in its turn until the crate takes
     * none out: alternatives it may read in two ways, which the ones
     * around them take up, in the first alternative and then in the
     * second. Each has its note, with the offset the item has in the
     * pattern.
     */
    #[Test]
    public function test_writes_every_item_the_crate_may_take_out_another_way(): void
    {
        $pattern = '/(?:(?i:é)a|(?i:é)b)|(?:(?i:é)c|(?i:é)d)/u';
        $written = '(?:(?:(?i:é))a|(?:(?i:é))b|[^\x00-\x{10FFFF}]{2})|(?:(?:(?i:é))c|(?:(?i:é))d|[^\x00-\x{10FFFF}]{2})';
        // Oracle: PCRE reads the written pattern alike, and the second alternatives stand 25 bytes into the pattern.
        $this->assertSame([[0, 3]], self::spans($pattern, 'Éd'));
        $this->assertSame(25, strpos(substr($pattern, 1), '(?i:é)c'));
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $written, ['Éd', 'éa', 'ébéc']);

        $result = Regex::create(['cache' => null])->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'));

        $this->assertSame($written, $result->pattern);
        $this->assertSame([
            \sprintf(self::REWRITTEN, '(?i:é)a|(?i:é)b', 3, '(?:(?i:é))a|(?:(?i:é))b|[^\x00-\x{10FFFF}]{2}'),
            \sprintf(self::REWRITTEN, '(?i:é)c|(?i:é)d', 25, '(?:(?i:é))c|(?:(?i:é))d|[^\x00-\x{10FFFF}]{2}'),
        ], array_values(array_filter($result->notes, static fn (string $note): bool => str_starts_with($note, 'Wrote "'))));
        $this->assertNull(SharedRepeatPrefix::rewrite($written, '', true));
        $this->assertNull(SharedRepeatPrefix::rewrite($written, '', false));
    }

    /**
     * The crate reads Unicode 16 from 1.11, and a PCRE2 before 10.45 an
     * older one: a character past ASCII folded under "(?i)" may have, for
     * the crate, a case the tables here do not know. Such a case can only
     * be a character they leave unassigned, since two characters that are
     * no cases of each other never become so. With older tables a folded
     * character past ASCII is therefore taken for any class that holds it
     * and characters the tables do not know besides; one the tables do
     * not know may be a case of any other past ASCII, and is taken for any
     * class of it and such characters. A character the tables know still
     * keeps two items apart, and an ASCII letter has the cases every
     * PCRE2 knows.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideCasesOlderTablesDoNotKnow')]
    public function test_takes_a_folded_character_past_ascii_for_the_cases_older_tables_do_not_know(string $alternatives, string $flags, ?string $older, ?string $current, array $subjects): void
    {
        // Oracle: U+FDD0 is no character in any Unicode and U+E1000 is none so far: the tables leave both unassigned, and know the others.
        $this->assertSame(1, preg_match('/\p{Cn}/u', "\u{FDD0}"));
        $this->assertSame(1, preg_match('/\p{Cn}/u', "\u{E1000}"));
        $this->assertSame(0, preg_match('/\p{Cn}/u', '中文日本éüÉ'));
        foreach (array_filter([$older, $current], is_string(...)) as $written) {
            $this->assertPcreReadsTheWrittenPatternAlike('/'.$alternatives.'/u'.$flags, $written, $subjects);
        }

        $this->assertSame($older, (SharedRepeatPrefix::rewrite($alternatives, $flags, true) ?? [null])[0], 'With tables older than the crate\'s');
        $this->assertSame($current, (SharedRepeatPrefix::rewrite($alternatives, $flags, false) ?? [null])[0], 'With tables that know every case the crate knows');
    }

    /**
     * @return iterable<string, array{alternatives: string, flags: string, older: ?string, current: ?string, subjects: list<string>}>
     */
    public static function provideCasesOlderTablesDoNotKnow(): iterable
    {
        yield 'a character, and a class of it and one the tables do not know' => ['alternatives' => '(?:(?i:中))x*x|[中\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:中))(?:x+)?x|[中\x{FDD0}]x*y', 'current' => null, 'subjects' => ['中xy', '中xx', "\u{FDD0}xy"]];
        yield 'a character, and a class of it and one the tables know' => ['alternatives' => '(?:(?i:中))x*x|[中文]x*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['中xy']];
        yield 'two letters the tables know' => ['alternatives' => 'éx*x|üx*y', 'flags' => 'i', 'older' => null, 'current' => null, 'subjects' => ['éxy']];
        yield 'two repeats of letters the tables know' => ['alternatives' => 'é+a|ü+b', 'flags' => 'i', 'older' => null, 'current' => null, 'subjects' => ['éa']];
        yield 'a letter the tables know the cases of, and a class of them and one more' => ['alternatives' => '(?:(?i:é))x*x|[éÉ\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:é))(?:x+)?x|[éÉ\x{FDD0}]x*y', 'current' => null, 'subjects' => ['éxy', 'Éxy', "\u{FDD0}xy"]];
        // One the tables do not know may be, to the crate, a case of any character past ASCII, and of no ASCII one.
        yield 'a character the tables do not know, and a class of it and another' => ['alternatives' => '(?:(?i:\x{FDD0}))x*x|[\x{FDD0}中]x*y', 'flags' => '', 'older' => '(?:(?i:\x{FDD0}))(?:x+)?x|[\x{FDD0}中]x*y', 'current' => null, 'subjects' => ["\u{FDD0}xy", '中xy', "\u{FDD0}xx"]];
        yield 'a character the tables do not know, and a class of it and an ASCII letter' => ['alternatives' => '(?:(?i:\x{FDD0}))x*x|[\x{FDD0}a]x*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ["\u{FDD0}xy", 'axy']];
        yield 'a character the tables do not know, and another one' => ['alternatives' => '\x{FDD0}x*x|中x*y', 'flags' => 'i', 'older' => '\x{FDD0}(?:x+)?x|中x*y', 'current' => null, 'subjects' => ["\u{FDD0}xy", '中xy', '中xx']];
        yield 'a character the tables do not know, and an ASCII letter' => ['alternatives' => '\x{FDD0}x*x|ax*y', 'flags' => 'i', 'older' => null, 'current' => null, 'subjects' => ["\u{FDD0}xy", 'axy']];
        yield 'a class, and the class with one more' => ['alternatives' => '(?:(?i:[中文]))x*x|[中文\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:[中文]))(?:x+)?x|[中文\x{FDD0}]x*y', 'current' => null, 'subjects' => ['文xy', "\u{FDD0}xy"]];
        yield 'a negated class, and the class with one more' => ['alternatives' => '(?:(?i:[^中]))x*x|[^中\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:[^中]))(?:x+)?x|[^中\x{FDD0}]x*y', 'current' => null, 'subjects' => ['axy', '中xy', "\u{FDD0}xy"]];
        yield 'a class that names a character the tables do not know, and the class with another' => ['alternatives' => '(?:(?i:[中\x{FDD0}]))x*x|[中文\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:[中\x{FDD0}]))(?:x+)?x|[中文\x{FDD0}]x*y', 'current' => null, 'subjects' => ['中xy', '文xy']];
        yield 'a class of many characters, some the tables do not know, and the class with another' => ['alternatives' => '(?:(?i:[\x{E0100}-\x{E1000}]))x*x|[\x{E0100}-\x{E1000}中]x*y', 'flags' => '', 'older' => '(?:(?i:[\x{E0100}-\x{E1000}]))(?:x+)?x|[\x{E0100}-\x{E1000}中]x*y', 'current' => null, 'subjects' => ['中xy', "\u{E0100}xy"]];
        // A property is the crate's to tell, whichever tables are asked here.
        yield 'a property, and a class of it with one more' => ['alternatives' => '(?:(?i:\p{Zs}))x*x|[\p{Zs}\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:\p{Zs}))(?:x+)?x|[\p{Zs}\x{FDD0}]x*y', 'current' => '(?:(?i:\p{Zs}))(?:x+)?x|[\p{Zs}\x{FDD0}]x*y', 'subjects' => [' xy', "\u{FDD0}xy"]];
        yield 'a class of many characters the tables know, and the class with one more' => ['alternatives' => '(?:(?i:[\x{4E00}-\x{9FEF}]))x*x|[\x{4E00}-\x{9FEF}\x{FDD0}]x*y', 'flags' => '', 'older' => '(?:(?i:[\x{4E00}-\x{9FEF}]))(?:x+)?x|[\x{4E00}-\x{9FEF}\x{FDD0}]x*y', 'current' => null, 'subjects' => ['中xy', "\u{FDD0}xy"]];
        yield 'every character but one, and a letter' => ['alternatives' => '(?:(?i:[^中]))x*x|ax*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['axy', '文xy']];
        // Such a character may be a class to the crate: among alternatives of one character each it leaves them a class or alternatives.
        yield 'a character among alternatives of one character' => ['alternatives' => '(?:(?:(?i:中))|1)x*x|(?:[中\x{FDD0}]|1)x*y', 'flags' => '', 'older' => '(?:(?:(?i:中))|1|[^\x00-\x{10FFFF}]{2})x*x|(?:[中\x{FDD0}]|1)x*y', 'current' => null, 'subjects' => ['中xy', '1xy', '1xx']];
        yield 'characters among alternatives, and the class of them' => ['alternatives' => '(?:\x{4E2D}|\x{6587})x*x|[\x{6587}\x{4E2D}]x*y', 'flags' => 'i', 'older' => '(?:\x{4E2D}|\x{6587}|[^\x00-\x{10FFFF}]{2})x*x|[\x{6587}\x{4E2D}]x*y', 'current' => '(?:\x{4E2D}|\x{6587})(?:x+)?x|[\x{6587}\x{4E2D}]x*y', 'subjects' => ['中xy', '文xy', '中y']];
        yield 'a character among alternatives, and the class of them' => ['alternatives' => '(?:(?:(?i:中))|a)x*x|[中a]x*y', 'flags' => '', 'older' => '(?:(?:(?i:中))|a|[^\x00-\x{10FFFF}]{2})x*x|[中a]x*y', 'current' => '(?:(?:(?i:中))|a)(?:x+)?x|[中a]x*y', 'subjects' => ['中xy', 'axy', '中y', 'axx']];
        yield 'characters that follow each other, and the run of them' => ['alternatives' => '(?:(?i:日)(?i:本))x*x|日本x*y', 'flags' => '', 'older' => '(?:(?i:日)(?i:本))(?:x+)?x|日本x*y', 'current' => '(?:(?i:日)(?i:本))(?:x+)?x|日本x*y', 'subjects' => ['日本xy', '日本xx']];
        // An ASCII letter has, up to Unicode 16, the cases every PCRE2 knows.
        yield 'an ASCII letter, and a class of its cases and one more' => ['alternatives' => '(?:(?i:a))x*x|[aA\x{FDD0}]x*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['axy', 'Axy']];
        yield 'a class of ASCII letters, and the class with one more' => ['alternatives' => '(?:(?i:[ab]))x*x|[abAB\x{FDD0}]x*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['axy', 'Bxy']];
    }

    /**
     * A set that may be one character makes, with the characters around
     * it, one run or several items, and two sets read from the tables may
     * be the same for one crate only: what the crate takes out of
     * alternatives that start with such ones depends on its tables. Where
     * an item written otherwise may be what they are, or what they start
     * with, and where the alternatives around them take theirs up, they
     * get the alternative that never matches, with which every crate
     * reads them as they are. Written alike, compared with nothing, or
     * beside an item no crate takes for theirs, they are left as they
     * are.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideAlternativesReadInTwoWays')]
    public function test_writes_alternatives_the_crate_may_read_in_two_ways_so_that_it_reads_them_in_one(string $alternatives, string $flags, ?string $older, ?string $current, array $subjects): void
    {
        // Oracle: the tables give the two letters their capitals, and PCRE reads the written pattern alike.
        $this->assertSame(1, preg_match('/^(?i:éü)$/u', 'ÉÜ'));
        foreach (array_filter([$older, $current], is_string(...)) as $written) {
            $this->assertPcreReadsTheWrittenPatternAlike('/'.$alternatives.'/u'.$flags, $written, $subjects);
        }

        $this->assertSame($older, (SharedRepeatPrefix::rewrite($alternatives, $flags, true) ?? [null])[0], 'With tables older than the crate\'s');
        $this->assertSame($current, (SharedRepeatPrefix::rewrite($alternatives, $flags, false) ?? [null])[0], 'With tables that know every case the crate knows');
    }

    /**
     * @return iterable<string, array{alternatives: string, flags: string, older: ?string, current: ?string, subjects: list<string>}>
     */
    public static function provideAlternativesReadInTwoWays(): iterable
    {
        // A character that may be a class makes, with the one after it, one run or two items: the crate takes out what
        // alternatives start with when each is several items, and reads alternatives of such runs in two ways.
        yield 'alternatives of a character and a digit, repeated, and the runs of them' => ['alternatives' => '(?:(?:(?i:中))1|(?:(?i:中))2)*x|(?:中1|中2)*y', 'flags' => '', 'older' => '(?:(?:(?i:中))1|(?:(?i:中))2|[^\x00-\x{10FFFF}]{2})*x|(?:中1|中2)*y', 'current' => '(?:(?:(?:(?i:中))1|(?:(?i:中))2)+)?x|(?:中1|中2)*y', 'subjects' => ['中1x', '中2中1y', '中1中2xy']];
        yield 'the same under i, and the runs without it' => ['alternatives' => '(?:中1|中2)*x|(?:(?:(?-i:中))1|(?:(?-i:中))2)*y', 'flags' => 'i', 'older' => '(?:中1|中2|[^\x00-\x{10FFFF}]{2})*x|(?:(?:(?-i:中))1|(?:(?-i:中))2)*y', 'current' => '(?:(?:中1|中2)+)?x|(?:(?:(?-i:中))1|(?:(?-i:中))2)*y', 'subjects' => ['中1x', '中2中1y', '中1中2xy']];
        // A letter of two cases may be one character to the tables of the crate, whichever tables are asked here.
        yield 'alternatives of a letter and a digit, repeated, and the classes of its cases' => ['alternatives' => '(?:(?:(?i:é))1|(?:(?i:é))2)*x|(?:[éÉ]1|[éÉ]2)*y', 'flags' => '', 'older' => '(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})*x|(?:[éÉ]1|[éÉ]2)*y', 'current' => '(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})*x|(?:[éÉ]1|[éÉ]2)*y', 'subjects' => ['é1x', 'É2é1y', 'é1É2xy']];
        yield 'alternatives of a letter and a digit, repeated, and the runs of them' => ['alternatives' => '(?:(?:(?i:é))1|(?:(?i:é))2)*x|(?:é1|é2)*y', 'flags' => '', 'older' => '(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})*x|(?:é1|é2)*y', 'current' => '(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})*x|(?:é1|é2)*y', 'subjects' => ['é1x', 'é2é1y', 'é1é2xy']];
        yield 'such alternatives before a repeat, and the runs of them' => ['alternatives' => '(?:(?:(?i:é))1|(?:(?i:é))2)x*x|(?:é1|é2)x*y', 'flags' => '', 'older' => '(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*x|(?:é1|é2)x*y', 'current' => '(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*x|(?:é1|é2)x*y', 'subjects' => ['é1xy', 'é2xx', 'é1y']];
        yield 'the runs before a repeat, and such alternatives' => ['alternatives' => '(?:é1|é2)x*x|(?:(?:(?i:é))1|(?:(?i:é))2)x*y', 'flags' => '', 'older' => '(?:é1|é2)x*x|(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*y', 'current' => '(?:é1|é2)x*x|(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*y', 'subjects' => ['é1xy', 'é2xx', 'é1y']];
        // So are alternatives whose start is a character before such a letter, one run with it or two items; those
        // that start with the letter and with the character it may be; and those that take up such alternatives,
        // which are written first.
        yield 'alternatives that start with a character before such a letter' => ['alternatives' => '(?:c(?:(?i:é))x*|cy*)*p|(?:c[éÉ]x*|cy*)*q', 'flags' => '', 'older' => '(?:c(?:(?i:é))x*|cy*|[^\x00-\x{10FFFF}]{2})*p|(?:c[éÉ]x*|cy*)*q', 'current' => '(?:c(?:(?i:é))x*|cy*|[^\x00-\x{10FFFF}]{2})*p|(?:c[éÉ]x*|cy*)*q', 'subjects' => ['céxp', 'cycÉq', 'cq']];
        yield 'alternatives that start with such a letter, and with the letter alone' => ['alternatives' => '(?:(?:(?i:é))x*|éy*)*p|(?:[éÉ]x*|éy*)*q', 'flags' => '', 'older' => '(?:(?:(?i:é))x*|éy*|[^\x00-\x{10FFFF}]{2})*p|(?:[éÉ]x*|éy*)*q', 'current' => '(?:(?:(?i:é))x*|éy*|[^\x00-\x{10FFFF}]{2})*p|(?:[éÉ]x*|éy*)*q', 'subjects' => ['éxp', 'éyÉq', 'éq']];
        yield 'alternatives that take up such alternatives' => ['alternatives' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2)|zx*)*p|(?:é1|é2|zx*)*q', 'flags' => '', 'older' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})|zx*)*p|(?:é1|é2|zx*)*q', 'current' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})|zx*)*p|(?:é1|é2|zx*)*q', 'subjects' => ['é1p', 'zxé2q', 'zq']];
        yield 'alternatives that start with such alternatives, and with the runs of them' => ['alternatives' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2)a*|(?:é1|é2)b*)*p|q*r', 'flags' => '', 'older' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})a*|(?:é1|é2)b*)*p|q*r', 'current' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})a*|(?:é1|é2)b*)*p|q*r', 'subjects' => ['é1ap', 'é2bp', 'qr']];
        // Taken up by others they are their alternatives, and with their start taken out one alternative, which may
        // start as another does: they are written first there too, compared with it or not.
        yield 'such alternatives, a whole alternative beside one that starts as they do' => ['alternatives' => '(?:(?:(?:(?i:é))a*|(?:(?i:é))b)|(?:(?i:é))(?:a*|b)c)(?:a|d)', 'flags' => '', 'older' => '(?:(?:(?:(?i:é))a*|(?:(?i:é))b|[^\x00-\x{10FFFF}]{2})|(?:(?i:é))(?:a*|b)c)(?:a|d)', 'current' => '(?:(?:(?:(?i:é))a*|(?:(?i:é))b|[^\x00-\x{10FFFF}]{2})|(?:(?i:é))(?:a*|b)c)(?:a|d)', 'subjects' => ['éaacd', 'ébd', 'ébcd', 'éaa']];
        yield 'such alternatives, each a whole alternative' => ['alternatives' => '(?:(?:(?i:é))(?s:.)|(?:(?i:é))b)|(?:(?:(?i:é))(?s:.)|(?:(?i:é))[b])', 'flags' => '', 'older' => '(?:(?:(?i:é))(?s:.)|(?:(?i:é))b|[^\x00-\x{10FFFF}]{2})|(?:(?:(?i:é))(?s:.)|(?:(?i:é))[b])', 'current' => '(?:(?:(?i:é))(?s:.)|(?:(?i:é))b|[^\x00-\x{10FFFF}]{2})|(?:(?:(?i:é))(?s:.)|(?:(?i:é))[b])', 'subjects' => ['éb', 'éz']];
        // What they start with may be the same to one crate only: a letter and the letter under i, a class and the
        // class under i. The crate that tells them apart reads the alternatives as those beside them.
        yield 'alternatives that start with a letter and with the letter under i' => ['alternatives' => '(?:é[0-9]1|(?:(?i:é))[0-9]2)x*x|(?:é[0-9]1|[éÉ][0-9]2)x*y', 'flags' => '', 'older' => '(?:é[0-9]1|(?:(?i:é))[0-9]2|[^\x00-\x{10FFFF}]{2})x*x|(?:é[0-9]1|[éÉ][0-9]2)x*y', 'current' => '(?:é[0-9]1|(?:(?i:é))[0-9]2|[^\x00-\x{10FFFF}]{2})x*x|(?:é[0-9]1|[éÉ][0-9]2)x*y', 'subjects' => ['é01xxy', 'É02xy', 'é01y']];
        yield 'alternatives that start with a class and with the class under i' => ['alternatives' => '(?:[éü][0-9]1|(?:(?i:[éü]))[0-9]2)x*x|(?:[éü][0-9]1|[éüÉÜ][0-9]2)x*y', 'flags' => '', 'older' => '(?:[éü][0-9]1|(?:(?i:[éü]))[0-9]2|[^\x00-\x{10FFFF}]{2})x*x|(?:[éü][0-9]1|[éüÉÜ][0-9]2)x*y', 'current' => '(?:[éü][0-9]1|(?:(?i:[éü]))[0-9]2|[^\x00-\x{10FFFF}]{2})x*x|(?:[éü][0-9]1|[éüÉÜ][0-9]2)x*y', 'subjects' => ['ü01xxy', 'Ü02xy', 'é01y']];
        // So may two groups of as many alternatives, split otherwise: sets in one, characters in the other.
        yield 'groups of as many alternatives split otherwise' => ['alternatives' => '(?:(?:(?i:é))|É|ab|(?:(?i:ü)))x*x|(?:(?:(?i:é))|ab|ü|Ü)x*y', 'flags' => '', 'older' => '(?:(?:(?i:é))|É|ab|(?:(?i:ü))|[^\x00-\x{10FFFF}]{2})x*x|(?:(?:(?i:é))|ab|ü|Ü)x*y', 'current' => '(?:(?:(?i:é))|É|ab|(?:(?i:ü))|[^\x00-\x{10FFFF}]{2})x*x|(?:(?:(?i:é))|ab|ü|Ü)x*y', 'subjects' => ['éxxy', 'abxxy', 'Üxxy', 'üxx']];
        // With their start taken out they are items, the first of which stands where they did: an assertion, a
        // counted repeat, whatever another alternative starts with.
        yield 'such alternatives that start with an assertion, beside one that starts with it' => ['alternatives' => '(?:\A(?:(?i:é))1|\A(?:(?i:é))2)x*x|\A[éÉ][12]x*y', 'flags' => '', 'older' => '(?:\A(?:(?i:é))1|\A(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*x|\A[éÉ][12]x*y', 'current' => '(?:\A(?:(?i:é))1|\A(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*x|\A[éÉ][12]x*y', 'subjects' => ['é1xxy', 'É2xy', 'é1y']];
        yield 'such alternatives that start with a counted repeat, beside one that starts with it' => ['alternatives' => '(?:a{2}(?:(?i:é))1|a{2}(?:(?i:é))2)x*x|a{2}[éÉ][12]x*y', 'flags' => '', 'older' => '(?:a{2}(?:(?i:é))1|a{2}(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*x|a{2}[éÉ][12]x*y', 'current' => '(?:a{2}(?:(?i:é))1|a{2}(?:(?i:é))2|[^\x00-\x{10FFFF}]{2})x*x|a{2}[éÉ][12]x*y', 'subjects' => ['aaé1xxy', 'aaÉ2xy', 'aaé1y']];
        yield 'such alternatives beside one that starts otherwise' => ['alternatives' => '(?:(?:(?i:é))1|(?:(?i:é))2)x*x|ab*x*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['é1xxy', 'abxy']];
        // Written alike they are read alike, and the repeat of them is written another way; compared with nothing, or
        // with a repeat counted otherwise, they are left as they are.
        yield 'such alternatives, repeated, written alike' => ['alternatives' => '(?:(?:(?i:é))1|(?:(?i:é))2)*x|(?:(?:(?i:é))1|(?:(?i:é))2)*y', 'flags' => '', 'older' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2)+)?x|(?:(?:(?i:é))1|(?:(?i:é))2)*y', 'current' => '(?:(?:(?:(?i:é))1|(?:(?i:é))2)+)?x|(?:(?:(?i:é))1|(?:(?i:é))2)*y', 'subjects' => ['é1x', 'é2é1y']];
        yield 'such alternatives after another character' => ['alternatives' => 'a(?:(?:(?i:é))1|(?:(?i:é))2)x*x|b(?:é1|é2)x*y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['aé1xy', 'bé2xy']];
        yield 'such alternatives alone' => ['alternatives' => '(?:(?i:é))1|(?:(?i:é))2', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['é1', 'É2']];
        yield 'such alternatives, repeated, and the runs repeated otherwise' => ['alternatives' => '(?:(?:(?i:é))1|(?:(?i:é))2)*x|(?:é1|é2)+y', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['é1x', 'é2é1y']];
        // An ASCII letter has its cases in every Unicode, and a negated class that lists all but many characters is
        // no character: alternatives that start with such ones are read in one way.
        yield 'alternatives that start with an ASCII letter under i and with the class of its cases' => ['alternatives' => '(?:(?:(?i:[a]))(?:b)|[aA][b])|z', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['ab', 'Ab', 'z']];
        yield 'the same with every letter under i' => ['alternatives' => '(?:(?:a|a)\z|[a]\z)|z', 'flags' => 'i', 'older' => null, 'current' => null, 'subjects' => ['a', 'A', 'z']];
        yield 'alternatives that start with a counted repeat of an ASCII letter under i and of the class of its cases' => ['alternatives' => '(?:(?:(?i:a)){2}b|[aA]{2}c)|z', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['aAb', 'Aac', 'z']];
        yield 'alternatives of a letter, a negated class of many characters and a digit' => ['alternatives' => '(?:A[^\x00-\x2F\x3A-\x{65F}\x{66A}-\x{10FFFF}]1|A[0-9]2)|z', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['A11', 'A52', "A\u{661}1", 'z']];
        yield 'alternatives of a letter, a negated class under i that leaves many letters and a digit' => ['alternatives' => '(?:A(?:(?i:[^\x00-\x40\x5B-\x60\x7B-\x{10FFFF}]))1|A[a-z]2)|z', 'flags' => '', 'older' => null, 'current' => null, 'subjects' => ['Ab1', 'AB1', 'Ab2', 'z']];
        // What a negated class leaves of a property is the crate's to tell, one character or many: the tables here
        // are not asked, and the alternatives are read in one way with any of them.
        yield 'alternatives of a letter, a negated class of a property and a digit' => ['alternatives' => '(?:A[^\P{Nd}]1|A[0-9]2)|z', 'flags' => '', 'older' => '(?:A[^\P{Nd}]1|A[0-9]2|[^\x00-\x{10FFFF}]{2})|z', 'current' => '(?:A[^\P{Nd}]1|A[0-9]2|[^\x00-\x{10FFFF}]{2})|z', 'subjects' => ['A11', 'A52', 'z']];
    }

    /**
     * A property the running PCRE2 does not read is a set its tables
     * cannot tell: it is taken for any other set, and the item is written
     * another way, which matches the same, rather than left where the
     * crate may read it once for every alternative. So is a property it
     * reads, which the tables of the crate tell: two of them are not told
     * apart here either. And so is a class under "(?i)" the engine refuses
     * to fold, as one that names the code points kept for UTF-16.
     */
    #[Test]
    #[DataProvider('provideSetsTheTablesCannotTell')]
    public function test_takes_a_set_the_tables_cannot_tell_for_any_other(string $unread, string $alternatives, string $flags, string $expected): void
    {
        // Oracle: PCRE2 does not compile the property, which the crate reads, nor the class, and reads the others.
        $this->assertFalse(@preg_match($unread, ''));
        $this->assertSame(1, preg_match('/\p{Mn}/u', "\u{301}"));

        $this->assertSame($expected, (SharedRepeatPrefix::rewrite($alternatives, $flags, false) ?? [null])[0]);
        // Two properties it reads are the crate's to tell apart as well.
        $this->assertSame('(?:\p{Mn}+)?a|\p{Nd}*b', (SharedRepeatPrefix::rewrite('\p{Mn}*a|\p{Nd}*b', $flags, false) ?? [null])[0]);
    }

    /**
     * @return iterable<string, array{unread: string, alternatives: string, flags: string, expected: string}>
     */
    public static function provideSetsTheTablesCannotTell(): iterable
    {
        yield 'a property and a class that holds it' => ['unread' => '/\p{gcb:Extend}/u', 'alternatives' => '\p{gcb=Extend}*a|[\p{gcb=Extend}x]*b', 'flags' => '', 'expected' => '(?:\p{gcb=Extend}+)?a|[\p{gcb=Extend}x]*b'];
        yield 'a negated class that holds it and a letter, under i' => ['unread' => '/\p{gcb:Extend}/u', 'alternatives' => '[^\p{gcb=Extend}]*a|x*b', 'flags' => 'i', 'expected' => '(?:[^\p{gcb=Extend}]+)?a|x*b'];
        yield 'its complement and a property the tables tell, under i' => ['unread' => '/\P{wb:Numeric}/u', 'alternatives' => '\P{wb=Numeric}*a|\p{Mn}*b', 'flags' => 'i', 'expected' => '(?:\P{wb=Numeric}+)?a|\p{Mn}*b'];
        yield 'a class under i of code points that are no characters, and another class' => ['unread' => '/[\x{D800}-\x{DFFF}a]/u', 'alternatives' => '(?:(?i:[\x{D800}-\x{DFFF}a]))x*x|[ab]x*y', 'flags' => '', 'expected' => '(?:(?i:[\x{D800}-\x{DFFF}a]))(?:x+)?x|[ab]x*y'];
    }

    /**
     * What a property holds is read from the tables of the crate, which
     * are of another Unicode than those of the running PCRE2 as often as
     * not: a script and its extensions are one set in one Unicode and two
     * in another, and the characters none assigns yet are fewer in each.
     * A property, and a class that holds one, is therefore taken for any
     * character or class written otherwise, whatever the tables here say
     * of both, and the item is written another way, which matches the
     * same. Two written alike are the same item, and classes of listed
     * characters are told apart by what they list. The rows read the same
     * on every PCRE2 that compiles them: "sc:" and "scx:" from 10.40.
     *
     * The line and the paragraph separators are each the one character of
     * their property in every Unicode: such a property is that character.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('providePropertiesTheCrateReadsFromItsOwnTables')]
    public function test_takes_a_property_for_any_item_written_otherwise(string $pattern, string $before, array $subjects): void
    {
        $this->requiresPcre2For($pattern, ['10.40' => ['/\p{sc:Thai}x*x|\p{scx:Thai}x*y/u', '/\p{sc:Newa}x*x|\p{scx:Newa}x*y/u']]);

        // Oracle: PCRE reads the written pattern as it reads the pattern.
        $this->assertPcreReadsTheWrittenPatternAlike($pattern, $before, $subjects);

        $regex = Regex::create(['cache' => null]);
        $asItIs = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.13.2'));

        $this->assertSame($before, $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: '1.9'))->pattern);
        // Whatever Unicode the tables of the running PCRE2 are taken for.
        foreach ([true, false] as $laterCases) {
            $this->assertSame($before, (SharedRepeatPrefix::rewrite($asItIs->pattern, $asItIs->flags, $laterCases) ?? [$asItIs->pattern])[0]);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, before: string, subjects: list<string>}>
     */
    public static function providePropertiesTheCrateReadsFromItsOwnTables(): iterable
    {
        // One set in Unicode 15 and two in Unicode 16 or 17: the crate of an older Unicode reads the same class twice.
        yield 'a script and its extensions' => ['pattern' => '/\p{sc:Thai}x*x|\p{scx:Thai}x*y/u', 'before' => '\p{sc=Thai}(?:x+)?x|\p{scx=Thai}x*y', 'subjects' => ['กxy', 'กxx', 'กy']];
        yield 'a script and its extensions, two sets from Unicode 17' => ['pattern' => '/\p{sc:Newa}x*x|\p{scx:Newa}x*y/u', 'before' => '\p{sc=Newa}(?:x+)?x|\p{scx=Newa}x*y', 'subjects' => ["\u{11400}xy", "\u{11400}xx", "\u{11400}y"]];
        // U+A7DC is a letter from Unicode 16, and no character before.
        yield 'the characters no Unicode assigns, and a class of them with one Unicode 16 assigned' => ['pattern' => '/\p{Cn}x*x|[\p{Cn}\x{A7DC}]x*y/u', 'before' => '\p{Cn}(?:x+)?x|[\p{Cn}\x{A7DC}]x*y', 'subjects' => ["\u{378}xy", "\u{378}xx", "\u{378}y"]];
        // Whatever the item written otherwise: the tables of the crate are not asked what a property cannot hold.
        yield 'two properties' => ['pattern' => '/\p{L}x*x|\p{Lu}x*y/u', 'before' => '\p{L}(?:x+)?x|\p{Lu}x*y', 'subjects' => ['Axy', 'axy', 'Axx']];
        yield 'a property and one of its categories, repeated' => ['pattern' => '/\p{L}+1|\p{Lu}+2/u', 'before' => '\p{L}\p{L}*1|\p{Lu}+2', 'subjects' => ['AB2', 'ab1', 'AB1']];
        yield 'a property and a class of some of its characters' => ['pattern' => '/\dx*x|[0-9]x*y/u', 'before' => '\p{Nd}(?:x+)?x|[0-9]x*y', 'subjects' => ['1xy', '1xx', '1y']];
        yield 'a property and a class of characters it cannot hold, not told apart either' => ['pattern' => '/\p{Nd}x*x|[a-c]x*y/u', 'before' => '\p{Nd}(?:x+)?x|[a-c]x*y', 'subjects' => ['1xy', 'axy', 'axx']];
        yield 'a property and a character it cannot be, not told apart either' => ['pattern' => '/\p{Nd}x*x|ax*y/u', 'before' => '\p{Nd}(?:x+)?x|ax*y', 'subjects' => ['1xy', 'axy', '1xx']];
        yield 'a class that holds a property, and the class with a character more' => ['pattern' => '/[\p{L}_]x*x|[\p{L}_-]x*y/u', 'before' => '[\p{L}_](?:x+)?x|[\p{L}_\-]x*y', 'subjects' => ['axy', '-xy', '_xx']];
        // Among alternatives of one set each the crate makes one set of, and where a negated class may leave one character.
        yield 'alternatives of a property and a class, and the class alone' => ['pattern' => '/(?:\p{Nd}|[ab])x*x|[ab]x*y/u', 'before' => '(?:\p{Nd}|[ab])(?:x+)?x|[ab]x*y', 'subjects' => ['axy', '1xy', 'bxx']];
        yield 'alternatives of what a negated class leaves of a property and a character' => ['pattern' => '/(?:[^\P{Nd}]|a)x*x|[\p{Nd}a]x*y/u', 'before' => '(?:[^\P{Nd}]|a|[^\x00-\x{10FFFF}]{2})x*x|[\p{Nd}a]x*y', 'subjects' => ['1xy', 'axy', 'axx']];
        yield 'a property under i, and a class of listed characters' => ['pattern' => '/\dx*x|[0-9]x*y/iu', 'before' => '\p{Nd}(?:x+)?x|[0-9]x*y', 'subjects' => ['1xy', '1XY', '1xx']];
        // Written alike they are the same item; a class that leaves out all but the property is not told from it.
        yield 'the same property twice' => ['pattern' => '/\p{L}x*x|\p{L}x*y/u', 'before' => '\p{L}(?:x+)?x|\p{L}x*y', 'subjects' => ['axy', 'axx']];
        yield 'a property, and the class that leaves out all but it' => ['pattern' => '/\p{L}x*x|[^\P{L}]x*y/u', 'before' => '\p{L}(?:x+)?x|[^\P{L}]x*y', 'subjects' => ['axy', 'axx']];
        // The line separator is the one character of its property in every Unicode: it is that character.
        yield 'the line separator and the character' => ['pattern' => '/\p{Zl}x*x|\x{2028}x*y/u', 'before' => '\p{Zl}(?:x+)?x|\x{2028}x*y', 'subjects' => ["\u{2028}xy", "\u{2028}xx"]];
        yield 'the line separator and a class that does not hold it' => ['pattern' => '/\p{Zl}x*x|[a-c]x*y/u', 'before' => '\p{Zl}x*x|[a-c]x*y', 'subjects' => ["\u{2028}xy", 'axy']];
        yield 'every character but the line separator, and the class of them' => ['pattern' => '/\P{Zl}x*x|[^\x{2028}]x*y/u', 'before' => '\P{Zl}(?:x+)?x|[^\x{2028}]x*y', 'subjects' => ['axy', 'axx']];
        yield 'every character but the line separator, and every one but another' => ['pattern' => '/\P{Zl}x*x|[^a]x*y/u', 'before' => '\P{Zl}x*x|[^a]x*y', 'subjects' => ["\u{2028}xy", 'bxy', 'axy']];
        // Classes of listed characters are what the pattern lists, in every Unicode.
        yield 'classes of listed characters that differ by one' => ['pattern' => '/[a-c]x*x|[a-d]x*y/u', 'before' => '[a-c]x*x|[a-d]x*y', 'subjects' => ['axy', 'dxy']];
        yield 'a class of listed characters past ASCII and the class with one more' => ['pattern' => '/[\x{E01}-\x{E2E}]x*x|[\x{E01}-\x{E2F}]x*y/u', 'before' => '[\x{E01}-\x{E2E}]x*x|[\x{E01}-\x{E2F}]x*y', 'subjects' => ['กxy', "\u{E2F}xy"]];
    }

    /**
     * The reader asks the tables of the running PCRE2 as little as it can:
     * nothing of a property, which is the crate's to tell, under "(?i)" or
     * not, and one question of a class of listed characters under "(?i)",
     * whole, whatever it lists. A question the tables answer by trying
     * every code point is a scan: the scans are counted by the files a
     * store keeps for the next process.
     */
    #[Test]
    #[DataProvider('provideQuestionsPutToTheTables')]
    public function test_asks_the_tables_nothing_of_a_property_and_once_of_a_folded_class(string $alternatives, string $flags, ?string $expected, int $scans): void
    {
        // Oracle: PCRE folds the letters of the rows, and reads their properties.
        $this->assertSame(1, preg_match('/^(?i:[\x{C0}-\x{D6}\x{100}\x{102}])+$/u', "\u{E0}\u{F6}\u{101}\u{103}"));
        $this->assertSame(1, preg_match('/^[\p{L}\p{N}]\p{Nd}\p{Mn}\p{Pc}$/u', "a1\u{301}_"));

        foreach ([false, true] as $laterCases) {
            $root = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'php-regex-rust-reader-'.bin2hex(random_bytes(6));
            StaticCaches::clear();
            ClassSetProvider::persistIn($root);

            try {
                $written = SharedRepeatPrefix::rewrite($alternatives, $flags, $laterCases);
                $kept = self::filesIn($root);
            } finally {
                ClassSetProvider::persistIn(null);
                StaticCaches::clear();
                self::remove($root);
            }

            $this->assertSame($expected, $written[0] ?? null, $alternatives);
            $this->assertCount($scans, $kept, $alternatives);
        }
    }

    /**
     * @return iterable<string, array{alternatives: string, flags: string, expected: ?string, scans: int}>
     */
    public static function provideQuestionsPutToTheTables(): iterable
    {
        // As the printer writes /(?i:\p{L})x*x|(?i:\p{L})x*y/u, /\p{L}+a|\p{L}+b/iu and /[\p{L}\p{N}]+a|\w+b/iu.
        yield 'a property twice' => ['alternatives' => '(?:\p{L})x*x|(?:\p{L})x*y', 'flags' => '', 'expected' => '(?:\p{L})(?:x+)?x|(?:\p{L})x*y', 'scans' => 0];
        yield 'a property twice, repeated' => ['alternatives' => '(?-i:\p{L})+a|(?-i:\p{L})+b', 'flags' => 'i', 'expected' => '(?-i:\p{L})(?-i:\p{L})*a|(?-i:\p{L})+b', 'scans' => 0];
        yield 'two classes of properties' => ['alternatives' => '(?-i:[\p{L}\p{N}])+a|(?-i:[\p{L}\p{N}_\p{Mn}\p{Pc}])+b', 'flags' => 'i', 'expected' => '(?-i:[\p{L}\p{N}])(?-i:[\p{L}\p{N}])*a|(?-i:[\p{L}\p{N}_\p{Mn}\p{Pc}])+b', 'scans' => 0];
        // Under "(?i)", where the other cases of every letter would be asked for.
        yield 'a property under i, and the property' => ['alternatives' => '(?:(?i:\p{L}))x*x|\p{L}x*y', 'flags' => '', 'expected' => '(?:(?i:\p{L}))(?:x+)?x|\p{L}x*y', 'scans' => 0];
        yield 'the digits under i, and the ASCII ones' => ['alternatives' => '\p{Nd}x*x|[0-9]x*y', 'flags' => 'i', 'expected' => '\p{Nd}(?:x+)?x|[0-9]x*y', 'scans' => 0];
        yield 'two classes of properties under i' => ['alternatives' => '[\p{L}\p{N}]+a|[\p{L}\p{N}_\p{Mn}\p{Pc}]+b', 'flags' => 'i', 'expected' => '[\p{L}\p{N}][\p{L}\p{N}]*a|[\p{L}\p{N}_\p{Mn}\p{Pc}]+b', 'scans' => 0];
        // Five ranges past ASCII, whose other cases are asked for at once.
        yield 'a class of listed letters under i, and the class of their cases' => ['alternatives' => '(?:(?i:[\x{C0}-\x{D6}\x{D8}-\x{DE}\x{100}\x{102}\x{104}]))x*x|[\x{C0}-\x{D6}\x{D8}-\x{DE}\x{E0}-\x{F6}\x{F8}-\x{FE}\x{100}-\x{105}]x*y', 'flags' => '', 'expected' => '(?:(?i:[\x{C0}-\x{D6}\x{D8}-\x{DE}\x{100}\x{102}\x{104}]))(?:x+)?x|[\x{C0}-\x{D6}\x{D8}-\x{DE}\x{E0}-\x{F6}\x{F8}-\x{FE}\x{100}-\x{105}]x*y', 'scans' => 1];
        yield 'the white space under i, and two of its characters' => ['alternatives' => '[\t-\r \x85\xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]x*x|[ \t]x*y', 'flags' => 'i', 'expected' => null, 'scans' => 1];
        // Nothing is asked of classes that list their characters without "(?i)".
        yield 'classes of listed characters' => ['alternatives' => '[\x{C0}-\x{D6}\x{100}]x*x|[\x{C0}-\x{D6}\x{101}]x*y', 'flags' => '', 'expected' => null, 'scans' => 0];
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
        yield 'a class and one of half its characters' => ['pattern' => '/[A-Za-z]+1|[A-Z]+2/', 'expected' => '[A-Za-z]+1|[A-Z]+2', 'subject' => 'AB2', 'match' => 'AB2'];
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
        // A quantifier after "[[:<:]]" or "[[:>:]]" repeats the lookaround
        // PCRE2 reads there, after a "\b" the match never skips: repeated
        // once or more, the edge is asked once.
        yield 'a word start repeated' => ['pattern' => '/[[:<:]]+a/', 'expected' => '(?-u:\b{start})a', 'subject' => 'ba a', 'found' => [['a', 3]]];
        yield 'a word start repeated lazily' => ['pattern' => '/[[:<:]]+?a/', 'expected' => '(?-u:\b{start})a', 'subject' => 'ba a', 'found' => [['a', 3]]];
        yield 'a word start counted' => ['pattern' => '/[[:<:]]{2,3}a/', 'expected' => '(?-u:\b{start})a', 'subject' => 'ba a', 'found' => [['a', 3]]];
        // Repeated from none, the match may skip the lookaround, and the
        // word boundary alone is left.
        yield 'a word start the match may skip' => ['pattern' => '/a[[:<:]]*/', 'expected' => 'a(?-u:\b)', 'subject' => 'a b ab', 'found' => [['a', 0]]];
        yield 'a word end the match may skip' => ['pattern' => '/[[:>:]]?b/', 'expected' => '(?-u:\b)b', 'subject' => 'ab b', 'found' => [['b', 3]]];
        yield 'a word start counted from none' => ['pattern' => '/a[[:<:]]{0,2}/', 'expected' => 'a(?-u:\b)', 'subject' => 'a b ab', 'found' => [['a', 0]]];
        yield 'a word start counted none' => ['pattern' => '/a[[:<:]]{0}/', 'expected' => 'a(?-u:\b)', 'subject' => 'a b ab', 'found' => [['a', 0]]];
        yield 'a word end skipped possessively' => ['pattern' => '/a[[:>:]]*+/', 'expected' => 'a(?-u:\b)', 'subject' => 'ab a', 'found' => [['a', 3]]];
        yield 'a word start under x' => ['pattern' => '/\b (?=\w) a/x', 'expected' => '(?-u:\b{start})a', 'subject' => 'ba a', 'found' => [['a', 3]]];
        yield 'word ends in alternatives' => ['pattern' => '/a[[:>:]]|b\b(?<=\w)/', 'expected' => 'a(?-u:\b{end})|b(?-u:\b{end})', 'subject' => 'ab ba', 'found' => [['b', 1], ['a', 4]]];
    }

    /**
     * An edge the match may skip is the word boundary alone, which every
     * release of Rust regex and Go write: no release is asked for, and
     * nothing is refused.
     */
    #[Test]
    #[DataProvider('provideWordEdgesTheMatchMaySkip')]
    public function test_writes_an_edge_the_match_may_skip_as_the_word_boundary(string $pattern, string $boundary, string $rust, string $go, string $subject): void
    {
        // Oracle: PCRE finds with the edge what it finds with "\b" alone.
        $found = preg_match_all($boundary, $subject, $expected, \PREG_OFFSET_CAPTURE);
        $this->assertGreaterThan(0, $found, 'Oracle: '.$boundary);
        $this->assertSame($found, preg_match_all($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE), 'Oracle: '.$pattern);
        $this->assertSame($expected[0], $matches[0], 'Oracle: '.$pattern);

        $regex = Regex::create(['cache' => null]);
        foreach ([null, '1.9', '1.9.6', '1.10', '1.13.2'] as $version) {
            $result = $regex->transpile($pattern, 'rust', new TranspileOptions(rustRegexVersion: $version));

            $this->assertSame($rust, $result->pattern, 'Rust regex '.var_export($version, true));
            $this->assertContains(self::ASCII_TYPES, $result->notes, 'Rust regex '.var_export($version, true));
            $this->assertSame([], $result->warnings, 'Rust regex '.var_export($version, true));
        }

        $result = $regex->transpile($pattern, 'go');
        $this->assertSame($go, $result->pattern);
        $this->assertSame([], $result->warnings);
    }

    /**
     * @return iterable<string, array{pattern: string, boundary: string, rust: string, go: string, subject: string}>
     */
    public static function provideWordEdgesTheMatchMaySkip(): iterable
    {
        yield 'a word start repeated from none' => ['pattern' => '/a[[:<:]]*/', 'boundary' => '/a\b/', 'rust' => 'a(?-u:\b)', 'go' => 'a\b', 'subject' => 'a b ab'];
        yield 'an optional word end' => ['pattern' => '/[[:>:]]?b/', 'boundary' => '/\bb/', 'rust' => '(?-u:\b)b', 'go' => '\bb', 'subject' => 'ab b'];
        yield 'a word end counted from none' => ['pattern' => '/a[[:>:]]{0,3}/', 'boundary' => '/a\b/', 'rust' => 'a(?-u:\b)', 'go' => 'a\b', 'subject' => 'ab a'];
        yield 'a word start skipped lazily' => ['pattern' => '/[[:<:]]*?b/', 'boundary' => '/\bb/', 'rust' => '(?-u:\b)b', 'go' => '\bb', 'subject' => 'ab b'];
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
        yield 'a word start repeated' => ['pattern' => '/a[[:<:]]+b/', 'message' => $start, 'offset' => 1];
        yield 'a word end counted' => ['pattern' => '/[[:>:]]{2}/', 'message' => $end, 'offset' => 0];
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
        yield 'a word start by hand for Go' => ['pattern' => '/a\b(?=\w)/', 'dialect' => 'go', 'message' => 'Lookaheads are not supported in Go regexp, which matches in linear time and never looks around. Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".', 'offset' => 3];
        yield 'a word end by hand for Go' => ['pattern' => '/\b(?<=\w)/', 'dialect' => 'go', 'message' => 'Lookbehinds are not supported in Go regexp, which matches in linear time and never looks around. Match what it looks for too, and read the group after it, as "a(b)" for "(?<=a)b".', 'offset' => 2];
        yield 'a word start by hand in a group for Go' => ['pattern' => '/a(?:\b(?=\w))/', 'dialect' => 'go', 'message' => 'Lookaheads are not supported in Go regexp, which matches in linear time and never looks around. Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".', 'offset' => 6];
        // With a quantifier after it, the edge is still refused as what
        // the pattern writes, where it writes it.
        yield 'a word start repeated under u' => ['pattern' => '/a[[:<:]]+b/u', 'dialect' => 'rust', 'message' => $startUnderU, 'offset' => 1];
        yield 'a word start the match may skip under u' => ['pattern' => '/a[[:<:]]*b/u', 'dialect' => 'rust', 'message' => $startUnderU, 'offset' => 1];
        yield 'a word end counted under u' => ['pattern' => '/ab[[:>:]]{2,3}/u', 'dialect' => 'rust', 'message' => $endUnderU, 'offset' => 2];
        yield 'a word start repeated for Go' => ['pattern' => '/[[:<:]]+a/', 'dialect' => 'go', 'message' => $startForGo, 'offset' => 0];
        yield 'a word end counted for Go' => ['pattern' => '/ab[[:>:]]{2}/', 'dialect' => 'go', 'message' => $endForGo, 'offset' => 2];
        yield 'a word start the match may skip under u for Go' => ['pattern' => '/a[[:<:]]*b/u', 'dialect' => 'go', 'message' => $startForGo, 'offset' => 1];
        // Shapes other than the two PCRE2 gives "[[:<:]]" and "[[:>:]]".
        yield 'a word boundary before what is no word' => ['pattern' => '/\b(?!\w)/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around.', 'offset' => 2];
        yield 'a word boundary before a class' => ['pattern' => '/\b(?=[\w])/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around. Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".', 'offset' => 2];
        yield 'a lookahead repeated after a word boundary' => ['pattern' => '/\b(?=\w)+/', 'dialect' => 'rust', 'message' => 'Lookaheads are not supported in Rust regex, which matches in linear time and never looks around. Match what it looks for too, and read the group before it, as "(a)b" for "a(?=b)".', 'offset' => 2];
        yield 'no word boundary before the lookbehind' => ['pattern' => '/\B(?<=\w)/', 'dialect' => 'rust', 'message' => 'Lookbehinds are not supported in Rust regex, which matches in linear time and never looks around. Match what it looks for too, and read the group after it, as "a(b)" for "(?<=a)b".', 'offset' => 2];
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

    /**
     * @return list<string>
     */
    private static function filesIn(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile()) {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }

    private static function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        foreach (is_dir($path) ? array_diff(scandir($path) ?: [], ['.', '..']) : [] as $entry) {
            self::remove($path.\DIRECTORY_SEPARATOR.$entry);
        }

        @rmdir($path);
    }
}
