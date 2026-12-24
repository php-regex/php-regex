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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\DuplicateDisjunctionRule;
use PHPRegex\Linter\Rule\ImpossibleLookaroundRule;
use PHPRegex\Linter\Rule\NestedQuantifierRule;
use PHPRegex\Linter\Rule\OverlappingAlternationRule;
use PHPRegex\Linter\Rule\QuantifierConcatenationRule;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under "(*TURKISH_CASING)", PCRE2 10.45 and later pair "i" with the
 * capital dotted I, U+0130, and "I" with the small dotless i, U+0131, read
 * caselessly under UTF, and no longer "i" with "I". A lookahead is
 * impossible where the engine matches nothing through it, read on the
 * characters themselves. The rules that compare what branches and runs
 * start with read bytes, where the dotted I and the dotless i start with
 * one byte, 0xC4: they cannot tell "i" from "I" there, and say nothing of
 * a pattern read caselessly under the verb.
 *
 * Engine: PHP 8.4.28 with the system's PCRE2 10.46 (Debian trixie) and
 * with PCRE2 10.49 (macOS), the JIT on and off: "(?!i)I" matches "I",
 * "(?=i)I" and "(?!I)\x{131}" match nothing, "(?=i)\x{130}" matches the
 * dotted I; "(?:i|I)+$" on "i" 8 then 16 times and "!" is linear, and
 * "(?:I|\x{131})+$" on "I" exponential.
 */
final class TurkishCasingTest extends TestCase
{
    use PcreGates;

    /**
     * The characters the patterns are tried on: the letters, the Turkish
     * ones, and others.
     */
    private const CANDIDATES = ['i', 'I', "\u{130}", "\u{131}", 'j', 'J', 'x'];

    /**
     * The rules that compare what branches and runs start with.
     */
    private const COMPARING = [
        OverlappingAlternationRule::ID_OVERLAP,
        OverlappingAlternationRule::ID_CHARSET,
        NestedQuantifierRule::ID,
        QuantifierConcatenationRule::ID,
    ];

    #[Test]
    #[DataProvider('provideLookaheads')]
    public function test_a_lookahead_is_impossible_where_the_engine_matches_nothing_through_it(string $pattern): void
    {
        $this->requiresPcre2('10.45', $pattern);

        // Oracle: the characters the pattern matches, by the JIT where it
        // is on and by the interpreter.
        $matched = [];
        foreach (['', '(*NO_JIT)'] as $path) {
            $matched[$path] = array_values(array_filter(self::CANDIDATES, static fn (string $character): bool => 1 === preg_match('/'.$path.substr($pattern, 1), $character)));
        }

        $this->assertSame($matched[''], $matched['(*NO_JIT)'], \sprintf('Oracle: both paths of the engine read %s alike, matching %s.', $pattern, json_encode($matched)));

        $reported = \in_array(ImpossibleLookaroundRule::ID, self::reported($pattern), true);
        $this->assertSame([] === $matched[''], $reported, \sprintf('%s, which matches %s', $pattern, json_encode($matched[''])));
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaheads(): iterable
    {
        yield 'a capital I, which a small i may not start' => ['pattern' => '/(*TURKISH_CASING)(?!i)I/iu'];
        yield 'a capital I, which a small i starts' => ['pattern' => '/(*TURKISH_CASING)(?=i)I/iu'];
        yield 'the capital dotted I, which a small i starts' => ['pattern' => '/(*TURKISH_CASING)(?=i)\x{130}/iu'];
        yield 'the capital dotted I, which a small i may not start' => ['pattern' => '/(*TURKISH_CASING)(?!i)\x{130}/iu'];
        yield 'the small dotless i, which a capital I may not start' => ['pattern' => '/(*TURKISH_CASING)(?!I)\x{131}/iu'];
        yield 'a capital I, which anything but a small i may not start' => ['pattern' => '/(*TURKISH_CASING)(?![^i])I/iu'];
        yield 'a capital I, which a class of two letters may not start' => ['pattern' => '/(*TURKISH_CASING)(?![ij])I/iu'];
        yield 'a capital J, which a small j may not start' => ['pattern' => '/(*TURKISH_CASING)(?!j)J/iu'];
        yield 'a capital I, which a small i may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?!i)I/iu'];
        yield 'the capital dotted I, which only itself may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?!\x{130})\x{130}/iu'];
        yield 'the small dotless i, which a capital I does not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?!I)\x{131}/iu'];
        yield 'the capital dotted I, which a small i does not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?!i)\x{130}/iu'];
        yield 'a capital I, which a class of a small i may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?![i])I/iu'];
        yield 'a capital I, which anything but a small i must start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?=[^i])I/iu'];
        yield 'a capital I, which a range across the small i may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?![h-j])I/iu'];
        yield 'a small i, which a range of capitals may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?![A-Z])i/iu'];
        yield 'a capital I, which the dotted I beside a small i may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?![\x{130}i])I/iu'];
        yield 'a capital I, which anything but the dotted I may not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?![^\x{130}])I/iu'];
        yield 'a capital I, which a class of the dotless i must start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?=[\x{131}])I/iu'];
        yield 'the small dotless i, which a class of both i must start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?=[iI])\x{131}/iu'];
        yield 'the capital dotted I, which anything but either i starts, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?=[^iI])\x{130}/iu'];
        yield 'a capital I, which a class of the dotless i does not start, under r' => ['pattern' => '/(*TURKISH_CASING)(?r)(?![\x{131}])I/iu'];
    }

    /**
     * @param list<string>          $rules    the rules that compare what branches and runs start with that report the pattern
     * @param array{string, string} $compared the two parts the rules compare, each read alone under the pattern's options
     * @param list<string>          $shared   the characters both parts match
     */
    #[Test]
    #[DataProvider('provideComparisons')]
    public function test_the_rules_that_compare_bytes_say_nothing_of_a_pattern_read_caselessly_under_turkish_casing(string $pattern, array $rules, array $compared, array $shared): void
    {
        $this->requiresPcre2('10.45', $pattern);

        // Oracle: the characters both parts match, by the JIT where it is
        // on and by the interpreter.
        foreach (['', '(*NO_JIT)'] as $path) {
            $both = array_values(array_filter(self::CANDIDATES, static fn (string $character): bool => 1 === preg_match('/'.$path.substr($compared[0], 1), $character)
                && 1 === preg_match('/'.$path.substr($compared[1], 1), $character)));
            $this->assertSame($shared, $both, \sprintf('Oracle: %s and %s both match %s, read %s.', $compared[0], $compared[1], json_encode($both), '' === $path ? 'as the engine runs' : 'by the interpreter'));
        }

        $reported = array_values(array_intersect(self::COMPARING, self::reported($pattern)));
        $this->assertSame($rules, $reported, $pattern);
        // A warning missed, never a false one: the rules speak only of
        // parts that match a character in common.
        $this->assertTrue([] === $reported || [] !== $shared, \sprintf('%s is reported, its parts sharing no character.', $pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, rules: list<string>, compared: array{string, string}, shared: list<string>}>
     */
    public static function provideComparisons(): iterable
    {
        yield 'a small and a capital i, as branches' => ['pattern' => '/(*TURKISH_CASING)(?:i|I)+$/iu', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^i$/iu', '/(*TURKISH_CASING)^I$/iu'], 'shared' => []];
        yield 'a class of two letters and a capital I, as branches' => ['pattern' => '/(*TURKISH_CASING)(?:[ij]|I)+$/iu', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^[ij]$/iu', '/(*TURKISH_CASING)^I$/iu'], 'shared' => []];
        yield 'a run of small i, then a capital, in a loop' => ['pattern' => '/(*TURKISH_CASING)(?:i+I)+$/iu', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^i$/iu', '/(*TURKISH_CASING)^I$/iu'], 'shared' => []];
        yield 'a run of small i, then a run of capitals' => ['pattern' => '/(*TURKISH_CASING)i+I+$/iu', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^i$/iu', '/(*TURKISH_CASING)^I$/iu'], 'shared' => []];
        yield 'a capital I and the small dotless i, as branches' => ['pattern' => '/(*TURKISH_CASING)(?:I|\x{131})+$/iu', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^I$/iu', '/(*TURKISH_CASING)^\x{131}$/iu'], 'shared' => ['I', "\u{131}"]];
        yield 'a small and a capital i, as branches read caselessly in a group' => ['pattern' => '/(*TURKISH_CASING)(?i:i|I)+$/u', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^(?i)i$/u', '/(*TURKISH_CASING)^(?i)I$/u'], 'shared' => []];
        // Read in their own case, the letters are compared as without
        // the verb.
        yield 'a small j twice, as branches read in their own case' => ['pattern' => '/(*TURKISH_CASING)(?:j|j)+$/u', 'rules' => [OverlappingAlternationRule::ID_CHARSET], 'compared' => ['/(*TURKISH_CASING)^j$/u', '/(*TURKISH_CASING)^j$/u'], 'shared' => ['j']];
        yield 'a small i twice, as branches read in their own case' => ['pattern' => '/(*TURKISH_CASING)(?:i|i)+$/u', 'rules' => [OverlappingAlternationRule::ID_CHARSET], 'compared' => ['/(*TURKISH_CASING)^i$/u', '/(*TURKISH_CASING)^i$/u'], 'shared' => ['i']];
        yield 'two runs of small i, read in their own case' => ['pattern' => '/(*TURKISH_CASING)i+i+$/u', 'rules' => [QuantifierConcatenationRule::ID], 'compared' => ['/(*TURKISH_CASING)^i$/u', '/(*TURKISH_CASING)^i$/u'], 'shared' => ['i']];
        // Read caselessly, the whole pattern goes unsaid, the letters
        // Turkish casing leaves alone included: a warning missed, never a
        // false one.
        yield 'a small and a capital j, as branches' => ['pattern' => '/(*TURKISH_CASING)(?:j|J)+$/iu', 'rules' => [], 'compared' => ['/(*TURKISH_CASING)^j$/iu', '/(*TURKISH_CASING)^J$/iu'], 'shared' => ['j', 'J']];
        yield 'a small and a capital j, as branches, without the verb' => ['pattern' => '/(?:j|J)+$/iu', 'rules' => [OverlappingAlternationRule::ID_OVERLAP], 'compared' => ['/^j$/iu', '/^J$/iu'], 'shared' => ['j', 'J']];
    }

    /**
     * The rules that report the pattern, for the running PHP and PCRE2.
     *
     * @return list<string>
     */
    private static function reported(string $pattern): array
    {
        $regex = Regex::create(['cache' => null]);
        // A branch written twice is left to its own rule where it is on.
        $issues = (new PatternLinter($regex->target(), [DuplicateDisjunctionRule::ID => false]))->analyze($regex->parse($pattern));

        return array_values(array_unique(array_map(static fn ($issue): string => $issue->id, $issues)));
    }
}
