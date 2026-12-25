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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 looks two properties up in a table that holds some pairs apart
 * though they share a character, and makes a repeat of the first possessive
 * before the second: "/^\w+\p{Pc}$/u" finds nothing in "a_", where
 * "/^(?:\w)+\p{Pc}$/u", "/^\w+[\p{Pc}]$/u" and "(*NO_AUTO_POSSESS)" find it.
 *
 * Checked with the JIT and without on PCRE2 10.35, 10.39, 10.40, 10.42,
 * 10.43, 10.44, 10.46, 10.49 and 10.50.
 */
final class PropertyPossessionTest extends TestCase
{
    use PcreGates;

    private const REFUSAL = 'in a table that holds some apart though they share a character';

    /**
     * The engine tells each pair apart on the witness from the release that
     * brought the shared character, and before the one that mended the
     * table: both solvers refuse the left pattern there, and the pair never
     * reads alike.
     */
    #[Test]
    #[DataProvider('provideRepeatsMadePossessive')]
    public function test_a_repeat_made_possessive_beside_a_property_is_refused(string $left, string $right, string $witness, string $from = '10.32', string $before = '99.0'): void
    {
        $this->requiresCompile($left);
        $release = explode(' ', \PCRE_VERSION)[0];
        $misread = version_compare($release, $from, '>=') && version_compare($release, $before, '<');
        foreach (['JIT' => [$left, $right], 'interpreter' => [PcreInterpreter::pattern($left), PcreInterpreter::pattern($right)]] as $run => [$one, $other]) {
            $this->assertSame($misread, self::matchesOf($one, $witness) !== self::matchesOf($other, $witness), \sprintf('Oracle: %s and %s with the %s.', $left, $right, $run));
        }

        if (!$misread) {
            return;
        }

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        foreach (['matches' => $solver->matchEquivalent(...), 'strings' => $solver->equivalent(...)] as $read => $proof) {
            try {
                $proof($left, $right);
                $this->fail(\sprintf('The %s of %s and %s were read.', $read, $left, $right));
            } catch (ComplexityException $refusal) {
                $this->assertStringContainsString(self::REFUSAL, $refusal->getMessage(), \sprintf('The %s of %s.', $read, $left));
            }
        }

        foreach ([[$left, $right], [$right, $left]] as [$one, $other]) {
            $this->assertFalse($solver->readAlike($one, $other), \sprintf('%s and %s read alike.', $one, $other));
            $this->assertNotSame([], $solver->runsOfEveryCall($one, $other), \sprintf('%s and %s need no run.', $one, $other));
            $this->assertFalse($solver->rewritesAlikeInPlace($one, $other), \sprintf('%s and %s were proven alike in place.', $one, $other));
        }
    }

    /**
     * @return iterable<string, array{left: string, right: string, witness: string, from?: string, before?: string}>
     */
    public static function provideRepeatsMadePossessive(): iterable
    {
        yield 'a word character before a connector' => ['left' => '/^\w+\p{Pc}$/u', 'right' => '/^(?:\w)+\p{Pc}$/u', 'witness' => 'a_'];
        yield 'a word character before a connector in a class' => ['left' => '/^\w+\p{Pc}$/u', 'right' => '/^\w+[\p{Pc}]$/u', 'witness' => 'a_'];
        yield 'a word character before a connector under (*UCP)' => ['left' => '/(*UCP)^\w+\p{Pc}$/', 'right' => '/(*UCP)^(?:\w)+\p{Pc}$/', 'witness' => 'a_'];
        yield 'the word property before a connector, without u' => ['left' => '/^\p{Xwd}+\p{Pc}$/', 'right' => '/^(?:\p{Xwd})+\p{Pc}$/', 'witness' => 'a_'];
        yield 'a connector before a word character' => ['left' => '/^\p{Pc}+\w$/u', 'right' => '/^(?:\p{Pc})+\w$/u', 'witness' => '__'];
        yield 'a word character before a mark' => ['left' => '/^\w+\p{M}$/u', 'right' => '/^(?:\w)+\p{M}$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a word character before a mark in a class' => ['left' => '/^\w+\p{M}$/u', 'right' => '/^\w+[\p{M}]$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a word character before a mark of one kind' => ['left' => '/^\w+\p{Mn}$/u', 'right' => '/^(?:\w)+\p{Mn}$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a mark before a word character' => ['left' => '/^\p{M}+\w$/u', 'right' => '/^(?:\p{M})+\w$/u', 'witness' => "\u{301}\u{301}", 'from' => '10.43'];
        yield 'a word character before a mark written out' => ['left' => '/^\w+\x{301}$/u', 'right' => '/^(?:\w)+\x{301}$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a word character before a mark written as itself' => ['left' => "/^\\w+\u{301}$/u", 'right' => "/^(?:\\w)+\u{301}$/u", 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a word character before a class of one mark' => ['left' => '/^\w+[\x{301}]$/u', 'right' => '/^(?:\w)+[\x{301}]$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a word character before a class of a range of one mark' => ['left' => '/^\w+[\x{301}-\x{301}]$/u', 'right' => '/^(?:\w)+[\x{301}-\x{301}]$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'a word character before an extended class of one mark' => ['left' => '/^\w+(?[\x{301}])$/u', 'right' => '/^(?:\w)+(?[\x{301}])$/u', 'witness' => "a\u{301}", 'from' => '10.45'];
        yield 'a word character before a connector past ASCII' => ['left' => '/^\w+\x{203F}$/u', 'right' => '/^(?:\w)+\x{203F}$/u', 'witness' => "a\u{203F}", 'from' => '10.43'];
        yield 'a mark written out before a word character' => ['left' => '/^\x{301}+\w$/u', 'right' => '/^(?:\x{301})+\w$/u', 'witness' => "\u{301}\u{301}", 'from' => '10.43'];
        yield 'a space before a format character' => ['left' => '/^\s+\p{Cf}$/u', 'right' => '/^(?:\s)+\p{Cf}$/u', 'witness' => " \u{180E}"];
        yield 'a format character before the space property' => ['left' => '/^\p{Cf}+\p{Xps}$/u', 'right' => '/^(?:\p{Cf})+\p{Xps}$/u', 'witness' => "\u{180E}\u{180E}"];
        yield 'no cased letter before a letter or a digit' => ['left' => '/^\P{L&}+\p{Xan}$/', 'right' => '/^(?:\P{L&})+\p{Xan}$/', 'witness' => '11'];
        yield 'a letter or a digit before no cased letter' => ['left' => '/^\p{Xan}+\P{L&}$/u', 'right' => '/^(?:\p{Xan})+\P{L&}$/u', 'witness' => '11'];
        // Under i a category of cased letters is every cased letter, from 10.45.
        yield 'a letter or a digit before no capital, caseless' => ['left' => '/^\p{Xan}+\P{Lu}$/iu', 'right' => '/^(?:\p{Xan})+\P{Lu}$/iu', 'witness' => '11', 'from' => '10.45'];
        yield 'a letter or a digit before no small letter, caseless by an option' => ['left' => '/^(?i)\p{Xan}+\P{Ll}$/u', 'right' => '/^(?i)(?:\p{Xan})+\P{Ll}$/u', 'witness' => '11', 'from' => '10.45'];
        yield 'no title case letter before a letter or a digit, caseless in a group' => ['left' => '/^(?x:(?i:\P{Lt}+\p{Xan}))$/u', 'right' => '/^(?x:(?i:(?:\P{Lt})+\p{Xan}))$/u', 'witness' => '11', 'from' => '10.45'];
        yield 'no letter before no number' => ['left' => '/^\P{L}+\P{N}$/', 'right' => '/^(?:\P{L})+\P{N}$/', 'witness' => '!!', 'from' => '10.32', 'before' => '10.50'];
        yield 'no letter before no number, each spelled with a circumflex' => ['left' => '/^\p{^L}+\p{^N}$/u', 'right' => '/^(?:\p{^L})+\p{^N}$/u', 'witness' => '!!', 'from' => '10.32', 'before' => '10.50'];
        yield 'no digit before no capital' => ['left' => '/^\D+\P{Lu}$/u', 'right' => '/^(?:\D)+\P{Lu}$/u', 'witness' => '!!', 'from' => '10.32', 'before' => '10.50'];
        yield 'two refused scripts' => ['left' => '/^\P{Greek}+\P{Latin}$/u', 'right' => '/^(?:\P{Greek})+\P{Latin}$/u', 'witness' => '!!', 'from' => '10.32', 'before' => '10.50'];
        yield 'two scripts that share a character' => ['left' => '/^\p{Han}+\p{Hiragana}$/u', 'right' => '/^(?:\p{Han})+\p{Hiragana}$/u', 'witness' => "\u{3001}\u{3001}", 'from' => '10.40'];
        yield 'a script before none of the characters it alone holds' => ['left' => '/^\p{Greek}+\P{sc:Greek}$/u', 'right' => '/^(?:\p{Greek})+\P{sc:Greek}$/u', 'witness' => "α\u{342}", 'from' => '10.40'];
        // How the repeat is written, and where the other item stands.
        yield 'a repeat of a few' => ['left' => '/^\w{1,3}\p{Pc}$/u', 'right' => '/^(?:\w){1,3}\p{Pc}$/u', 'witness' => 'a_'];
        yield 'a lazy repeat' => ['left' => '/^\w+?\p{Pc}$/u', 'right' => '/^(?:\w)+?\p{Pc}$/u', 'witness' => 'a__'];
        yield 'a repeat that ends a group' => ['left' => '/^(\w+)\p{Pc}$/u', 'right' => '/^((?:\w)+)\p{Pc}$/u', 'witness' => 'a_'];
        yield 'the other item past one that may be skipped' => ['left' => '/^\w+-?\p{Pc}$/u', 'right' => '/^(?:\w)+-?\p{Pc}$/u', 'witness' => 'a_'];
        yield 'the other item past an empty branch' => ['left' => '/^\w+(?:|-)\p{Pc}$/u', 'right' => '/^(?:\w)+(?:|-)\p{Pc}$/u', 'witness' => 'a_'];
        yield 'the other item in an atomic group' => ['left' => '/^\w+(?>\p{Pc})$/u', 'right' => '/^(?:\w)+(?>\p{Pc})$/u', 'witness' => 'a_'];
        yield 'the next round of a group counted twice' => ['left' => '/^(?:\p{Pc}\w+){2}$/u', 'right' => '/^(?:\p{Pc}(?:\w)+){2}$/u', 'witness' => '_a_a'];
        yield 'caseless' => ['left' => '/^\w+\p{Pc}$/iu', 'right' => '/^(?:\w)+\p{Pc}$/iu', 'witness' => 'a_'];
    }

    /**
     * Every pair of items the engine at hand reads apart though they share
     * a character is found: the repeat of the first misses the second on a
     * character of both, where "(*NO_AUTO_POSSESS)" finds it.
     */
    #[Test]
    #[DataProvider('provideFlags')]
    public function test_every_pair_the_engine_holds_apart_is_found(string $flags): void
    {
        $items = self::items();
        $characters = ['a', 'A', '1', '_', ' ', "\n", '!', '+', 'é', "\u{A0}", "\u{180E}", "\u{301}", "\u{345}", "\u{903}", "\u{20DD}", "\u{203F}", "\u{3001}", "\u{30FC}", "\u{640}", "\u{660}", "\u{951}", 'α', "\u{342}", '中', 'ª', '²', 'ǅ', 'Ⅷ', "\u{E000}"];
        $held = array_fill_keys($items, []);
        foreach ($items as $item) {
            foreach ($characters as $character) {
                if (1 === preg_match('/^(?:'.$item.')\z/'.$flags, $character)) {
                    $held[$item][$character] = $character;
                }
            }
        }

        $parser = RegexParser::create(['cache' => null]);
        $target = PcreTarget::runtime();
        $misread = 0;
        $missed = [];
        foreach ($items as $first) {
            foreach ($items as $second) {
                foreach (array_intersect_key($held[$first], $held[$second]) as $character) {
                    $subject = $character.$character;
                    if (0 === preg_match('/^'.$first.'+'.$second.'\z/'.$flags, $subject) && 1 === preg_match('/(*NO_AUTO_POSSESS)^'.$first.'+'.$second.'\z/'.$flags, $subject)) {
                        $misread++;
                        if (null === AutoPossession::repeatMadePossessiveBesideProperty($parser->parse('/^'.$first.'+'.$second.'\z/'.$flags), $target)) {
                            $missed[$first.'+'.$second] = bin2hex($character);
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(10, $misread, 'Oracle: the engine at hand misreads some pairs.');
        $this->assertSame([], $missed);
    }

    /**
     * @return iterable<string, array{flags: string}>
     */
    public static function provideFlags(): iterable
    {
        yield 'under u' => ['flags' => 'u'];
        yield 'caseless under u' => ['flags' => 'iu'];
    }

    /**
     * The engine reads each repeat as written, on every subject over its
     * letters, and the pair is proven to write the same matches.
     */
    #[Test]
    #[DataProvider('provideRepeatsReadAsWritten')]
    public function test_a_repeat_the_engine_reads_as_written_is_proven(string $left, string $right, string $letters): void
    {
        $this->requiresCompile($left);
        $this->assertSame([], self::subjectsReadApart($left, $right, $letters), \sprintf('Oracle: %s and %s write other matches.', $left, $right));

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $this->assertTrue($solver->matchEquivalent($left, $right)->isEquivalent);
        $this->assertTrue($solver->rewritesAlikeInPlace($left, $right), \sprintf('%s and %s were not proven alike in place.', $left, $right));
    }

    /**
     * @return iterable<string, array{left: string, right: string, letters: string}>
     */
    public static function provideRepeatsReadAsWritten(): iterable
    {
        yield 'a word character before a letter' => ['left' => '/^\w+\p{L}$/u', 'right' => '/^(?:\w)+\p{L}$/u', 'letters' => 'a_1'];
        yield 'a word character before a character' => ['left' => '/^\w+a$/u', 'right' => '/^(?:\w)+a$/u', 'letters' => 'a_1'];
        yield 'a word character before the underscore' => ['left' => '/^\w+_$/u', 'right' => '/^(?:\w)+_$/u', 'letters' => 'a_1'];
        yield 'a word character before no letter' => ['left' => '/^\w+\P{L}$/u', 'right' => '/^(?:\w)+\P{L}$/u', 'letters' => 'a_1'];
        yield 'a word character before no mark' => ['left' => '/^\w+\P{M}$/u', 'right' => '/^(?:\w)+\P{M}$/u', 'letters' => "a_\u{301}"];
        yield 'a word character counted twice before a connector' => ['left' => '/^\w{2}\p{Pc}$/u', 'right' => '/^(?:\w){2}\p{Pc}$/u', 'letters' => 'a_1'];
        yield 'a word character before a letter, then a connector' => ['left' => '/^\w+b\p{Pc}$/u', 'right' => '/^(?:\w)+b\p{Pc}$/u', 'letters' => 'ab_'];
        yield 'a class of word characters before a connector' => ['left' => '/^[\w]+\p{Pc}$/u', 'right' => '/^(?:[\w])+\p{Pc}$/u', 'letters' => 'a_1'];
        yield 'a word character before a class of marks' => ['left' => '/^\w+[\x{300}-\x{302}]$/u', 'right' => '/^(?:\w)+[\x{300}-\x{302}]$/u', 'letters' => "a_\u{301}"];
        yield 'a word character before a connector, without u' => ['left' => '/^\w+\p{Pc}$/', 'right' => '/^(?:\w)+\p{Pc}$/', 'letters' => 'a_1'];
        yield 'a letter before a capital' => ['left' => '/^\p{L}+\p{Lu}$/u', 'right' => '/^(?:\p{L})+\p{Lu}$/u', 'letters' => 'aB1'];
        yield 'no letter before a number' => ['left' => '/^\P{L}+\p{N}$/u', 'right' => '/^(?:\P{L})+\p{N}$/u', 'letters' => 'a1!'];
        yield 'no letter before no capital' => ['left' => '/^\P{L}+\P{Lu}$/u', 'right' => '/^(?:\P{L})+\P{Lu}$/u', 'letters' => 'aB!'];
        yield 'a letter or a digit before no capital' => ['left' => '/^\p{Xan}+\P{Lu}$/u', 'right' => '/^(?:\p{Xan})+\P{Lu}$/u', 'letters' => 'aB1'];
        yield 'a letter or a digit before no small letter' => ['left' => '/^\p{Xan}+\P{Ll}$/u', 'right' => '/^(?:\p{Xan})+\P{Ll}$/u', 'letters' => 'aB1'];
        yield 'no title case letter before a letter or a digit' => ['left' => '/^\P{Lt}+\p{Xan}$/u', 'right' => '/^(?:\P{Lt})+\p{Xan}$/u', 'letters' => 'aǅ1'];
        yield 'a letter or a digit before no capital, an option taking i back' => ['left' => '/^(?-i)\p{Xan}+\P{Lu}$/u', 'right' => '/^(?-i)(?:\p{Xan})+\P{Lu}$/u', 'letters' => 'aB1'];
        yield 'a space before a space' => ['left' => '/^\s+\p{Zs}$/u', 'right' => '/^(?:\s)+\p{Zs}$/u', 'letters' => " \na"];
        yield 'a script before a letter' => ['left' => '/^\p{Greek}+\p{L}$/u', 'right' => '/^(?:\p{Greek})+\p{L}$/u', 'letters' => "αa\u{342}"];
    }

    /**
     * The table is judged by the release of the target: 10.50 finds two
     * refused properties sharing a character.
     */
    #[Test]
    public function test_two_refused_properties_are_refused_up_to_the_release_that_reads_them(): void
    {
        $left = '/^\P{L}+\P{N}$/u';
        $right = '/^(?:\P{L})+\P{N}$/u';
        $mended = version_compare(explode(' ', \PCRE_VERSION)[0], '10.50', '>=');
        $this->assertSame([$mended ? 1 : 0, 1], [preg_match($left, '!!'), preg_match($right, '!!')], 'Oracle: the release at hand.');

        $this->assertTrue((new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => '10.50'])))->matchEquivalent($left, $right)->isEquivalent);

        $this->expectException(ComplexityException::class);
        (new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => '10.49'])))->matchEquivalent($left, $right);
    }

    /**
     * Under i, "\p{Lu}" is every cased letter from 10.45, and the table
     * holds "\P{L&}" apart from "\p{Xan}"; before, it is the capitals.
     */
    #[Test]
    public function test_a_cased_category_is_every_cased_letter_under_i_from_the_release_that_reads_it_so(): void
    {
        $left = '/^\p{Xan}+\P{Lu}$/iu';
        $right = '/^(?:\p{Xan})+\P{Lu}$/iu';
        $caseless = version_compare(explode(' ', \PCRE_VERSION)[0], '10.45', '>=');
        $this->assertSame([$caseless ? 0 : 1, 1], [preg_match($left, '11'), preg_match($right, '11')], 'Oracle: the release at hand.');

        $this->assertTrue((new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->matchEquivalent($left, $right)->isEquivalent);
        $reported = [];
        foreach (['10.44', '10.45'] as $release) {
            $reported[$release] = self::groupsReported(Regex::create(['cache' => null, 'pcre_version' => $release]), $right);
        }
        $this->assertSame(['10.44' => ['regex.lint.group.redundant'], '10.45' => []], $reported);

        $this->expectException(ComplexityException::class);
        (new LanguageSolver(RegexParser::create(['cache' => null, 'pcre_version' => '10.45'])))->matchEquivalent($left, $right);
    }

    /**
     * The linter asks at each group: the pairs of the pattern are judged
     * once for its flags and its release, not once a group.
     */
    #[Test]
    public function test_the_pairs_of_a_pattern_are_judged_once_whatever_its_groups(): void
    {
        $this->assertSame([1, 0, 0], [preg_match('/^\w+\p{Pc}$/', 'a_'), preg_match('/^\w+\p{Pc}$/u', 'a_'), preg_match('/(*UCP)^\w+\p{Pc}$/', 'a_')], 'Oracle: the repeat gives the connector back without u and (*UCP).');

        $target = PcreTarget::runtime();
        $asked = [];
        foreach ([500, 2_000] as $groups) {
            $source = str_repeat('(?:\w)+\p{Pc}', $groups);
            $tree = RegexParser::create(['cache' => null])->parse('/'.$source.'/')->pattern;
            $this->assertFalse(AutoPossession::bracketsDecideBesideProperty($tree, '', $source, $target));
            $this->assertTrue(AutoPossession::bracketsDecideBesideProperty($tree, 'u', $source, $target));
            $this->assertTrue(AutoPossession::bracketsDecideBesideProperty($tree, '', '(*UCP)'.$source, $target));
            $this->assertFalse(AutoPossession::bracketsDecideBesideProperty($tree, '', $source, $target));

            $asked[$groups] = static function () use ($tree, $source, $target, $groups): void {
                for ($group = 0; $group < $groups; $group++) {
                    AutoPossession::bracketsDecideBesideProperty($tree, '', $source, $target);
                }
            };
        }

        $seconds = CpuClock::leastInTurn($asked);
        $this->assertLessThan(8.0, $seconds[2_000] / $seconds[500]);
    }

    /**
     * The optimizer and the Modernizer keep a group the engine reads
     * otherwise than its body, whether or not the options ask the automata
     * to check the rewrite, and the linter does not report it.
     */
    #[Test]
    #[DataProvider('provideGroupsTheEngineReads')]
    public function test_a_group_around_a_repeat_beside_a_property_stays(string $pattern, string $unchecked, string $witness, string $from = '10.32', string $before = '99.0'): void
    {
        $release = explode(' ', \PCRE_VERSION)[0];
        $misread = version_compare($release, $from, '>=') && version_compare($release, $before, '<');
        $this->assertSame($misread, self::matchesOf($pattern, $witness) !== self::matchesOf($unchecked, $witness), 'Oracle: the engine reads the brackets.');
        $this->assertSame($misread, self::matchesOf(PcreInterpreter::pattern($pattern), $witness) !== self::matchesOf(PcreInterpreter::pattern($unchecked), $witness), 'Oracle: so does the interpreter.');

        $judged = '99.0' === $before ? [] : ['pcre_version' => '10.49'];
        $parser = RegexParser::create(['cache' => null] + $judged);
        foreach ([true, false] as $verify) {
            $this->assertSame($pattern, (new Optimizer($parser))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verify))->optimized, \sprintf('verifyWithAutomata: %s', $verify ? 'true' : 'false'));
        }

        $this->assertSame($pattern, $parser->parse($pattern)->accept(new Modernizer($parser->target()))->accept(PatternPrinter::asWritten()));

        $regex = Regex::create(['cache' => null] + $judged);
        $this->assertSame([], self::groupsReported($regex, $pattern));
        $this->assertNotSame([], self::groupsReported($regex, str_replace(['\w', '\p{Pc}', '\p{M}', '\P{L}', '\P{N}'], ['x', 'y', 'y', 'x', 'y'], $pattern)));
    }

    /**
     * @return iterable<string, array{pattern: string, unchecked: string, witness: string, from?: string, before?: string}>
     */
    public static function provideGroupsTheEngineReads(): iterable
    {
        yield 'a word character before a connector' => ['pattern' => '/^(?:\w)+\p{Pc}$/u', 'unchecked' => '/^\w+\p{Pc}$/u', 'witness' => 'a_'];
        yield 'a word character before a mark' => ['pattern' => '/^(?:\w)+\p{M}$/u', 'unchecked' => '/^\w+\p{M}$/u', 'witness' => "a\u{301}", 'from' => '10.43'];
        yield 'an empty group between a lazy repeat and a connector' => ['pattern' => '/^\w+?(?:)\p{Pc}$/u', 'unchecked' => '/^\w+?\p{Pc}$/u', 'witness' => 'a__'];
        yield 'no letter before no number' => ['pattern' => '/^(?:\P{L})+\P{N}$/', 'unchecked' => '/^\P{L}+\P{N}$/', 'witness' => '!!', 'from' => '10.32', 'before' => '10.50'];
    }

    /**
     * Read alone the two parts run alike. Spliced into a larger pattern, as
     * a router splices each requirement, PCRE2 reads one of them against
     * the connector beside it, and the splices write other matches.
     */
    #[Test]
    #[DataProvider('provideSplicedParts')]
    public function test_a_part_beside_a_property_reads_apart_where_it_is_spliced(string $left, string $right, string $splice, string $witness): void
    {
        [$leftSpliced, $rightSpliced] = [\sprintf($splice, substr($left, 1, -2)), \sprintf($splice, substr($right, 1, -2))];
        $this->assertNotSame(self::matchesOf($leftSpliced, $witness), self::matchesOf($rightSpliced, $witness), 'Oracle: the splices write other matches.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $this->assertFalse($solver->readAlike($left, $right), \sprintf('%s and %s read alike.', $left, $right));
        $this->assertFalse($solver->readAlike($right, $left), \sprintf('%s and %s read alike.', $right, $left));
    }

    /**
     * @return iterable<string, array{left: string, right: string, splice: string, witness: string}>
     */
    public static function provideSplicedParts(): iterable
    {
        yield 'a repeat before the connector' => ['left' => '/\w+/u', 'right' => '/[\w]+/u', 'splice' => '/^(?P<a>%s)(?P<b>\p{Pc})$/u', 'witness' => 'a_'];
        yield 'digits read past, between the connectors and a word character' => ['left' => '/\d*/u', 'right' => '/[\d]*/u', 'splice' => '/^(?P<b>\p{Pc}+)(?P<a>%s)(?P<c>\w)$/u', 'witness' => '__'];
        yield 'an item after the connectors' => ['left' => '/\w/u', 'right' => '/[\w]/u', 'splice' => '/^(?P<b>\p{Pc}+)(?P<a>%s)$/u', 'witness' => '__'];
    }

    /**
     * Two parts whose ends are written alike meet the text around them
     * alike, and so do two whose items no property misreads.
     */
    #[Test]
    #[DataProvider('providePartsThatReadAlike')]
    public function test_two_parts_whose_ends_are_written_alike_still_read_alike(string $left, string $right, string $splice, string $letters): void
    {
        [$leftSpliced, $rightSpliced] = [\sprintf($splice, substr($left, 1, -2)), \sprintf($splice, substr($right, 1, -2))];
        $this->assertSame([], self::subjectsReadApart($leftSpliced, $rightSpliced, $letters), 'Oracle: the splices write the same matches.');

        $solver = new LanguageSolver(RegexParser::create(['cache' => null]));
        $this->assertTrue($solver->readAlike($left, $right), \sprintf('%s and %s read apart.', $left, $right));
        $this->assertTrue($solver->readAlike($right, $left), \sprintf('%s and %s read apart.', $right, $left));
    }

    /**
     * @return iterable<string, array{left: string, right: string, splice: string, letters: string}>
     */
    public static function providePartsThatReadAlike(): iterable
    {
        yield 'a group taken out before a repeat' => ['left' => '/(?:x)\w+/u', 'right' => '/x\w+/u', 'splice' => '/^(?P<a>%s)(?P<b>\p{Pc})$/u', 'letters' => 'xa_'];
        yield 'a word character that "\S" may stand for, after the connectors' => ['left' => '/\w?\S/u', 'right' => '/[\w]?\S/u', 'splice' => '/^(?P<b>\p{Pc}+)(?P<a>%s)$/u', 'letters' => 'a_ '];
        yield 'letters' => ['left' => '/(?:b)a+/u', 'right' => '/ba+/u', 'splice' => '/^(?P<a>%s)(?P<b>\p{L})$/u', 'letters' => 'ab_'];
    }

    /**
     * @return list<string>
     */
    private static function groupsReported(Regex $regex, string $pattern): array
    {
        return array_values(array_intersect(array_column($regex->lint($pattern), 'id'), ['regex.lint.group.redundant', 'regex.lint.group.empty']));
    }

    /**
     * The items the sweep pairs: the types and properties PCRE2 looks up in
     * its table, and characters some of them hold.
     *
     * @return list<string>
     */
    private static function items(): array
    {
        $items = ['\w', '\W', '\d', '\D', '\s', '\S', '\h', '\v', '\x{301}', '\x{345}', '\x{203F}', '_', '\x{180E}', '[\w]', '[\p{M}]', '[^\p{L}]', '[\x{301}]'];
        $properties = ['L', 'Lu', 'Lt', 'Lo', 'L&', 'M', 'Mn', 'Mc', 'Me', 'N', 'Nd', 'Nl', 'P', 'Pc', 'Po', 'S', 'Sm', 'Z', 'Zs', 'C', 'Cf', 'Co', 'Any', 'Xan', 'Xps', 'Xsp', 'Xwd', 'Latin', 'Greek', 'Han', 'Hiragana', 'Inherited', 'sc:Greek', 'scx:Greek', 'Alphabetic', 'Lowercase', 'bidi_class:NSM'];
        foreach ($properties as $property) {
            foreach (['\p{'.$property.'}', '\P{'.$property.'}'] as $item) {
                if (false !== @preg_match('/'.$item.'/u', '')) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * The subjects over the letters, up to four, the two patterns write
     * other matches on, the JIT on or off.
     *
     * @return list<string>
     */
    private static function subjectsReadApart(string $left, string $right, string $letters): array
    {
        $apart = [];
        $layer = [''];
        for ($size = 0; $size <= 4; $size++) {
            $next = [];
            foreach ($layer as $subject) {
                if (self::matchesOf($left, $subject) !== self::matchesOf($right, $subject)
                    || self::matchesOf(PcreInterpreter::pattern($left), $subject) !== self::matchesOf(PcreInterpreter::pattern($right), $subject)) {
                    $apart[] = $subject;
                }

                foreach (mb_str_split($letters, 1, 'UTF-8') as $letter) {
                    $next[] = $subject.$letter;
                }
            }
            $layer = $next;
        }

        return $apart;
    }

    /**
     * @return array<int|string, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
