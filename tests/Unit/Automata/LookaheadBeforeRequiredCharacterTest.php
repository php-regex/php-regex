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
use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Options\SolverStrategy;
use PHPRegex\Automata\Transform\AssertedFirstCharacter;
use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\PhpVersionGates;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where a pattern sets no first character of its own, PCRE2 looks for the
 * one a lookahead opening it asserts, then for the character the pattern
 * requires, from past the first. Where the two are one character, PCRE2
 * 10.32 to 10.44 miss a match that holds it once, with the JIT and
 * without: "/(?=a)b?a/" finds nothing in "a" (PCRE2 ChangeLog 10.45, item
 * 16, pull request #444). From 10.45 the asserted character is left out
 * when the required one has the same value; one in the other case still
 * counts, and "/(?=a)b?A/i" finds nothing in "a" in every release up to
 * 10.49. "(*NO_START_OPT)" brings the match back.
 *
 * The rows were measured in the official images php:8.1-cli (PCRE2 10.39),
 * php:8.2-cli (10.40), php:8.3-cli (10.42) and php:8.4-cli (10.44), with
 * pcre.jit=0 and pcre.jit=1, and on PCRE2 10.49; the first rows in
 * php:7.3-cli (10.32), php:7.4-cli and php:8.0-cli (10.35) and php:8.5-cli
 * (10.44) too.
 */
final class LookaheadBeforeRequiredCharacterTest extends TestCase
{
    use PcreGates;

    private const MESSAGE = 'PCRE2 looks for the character a lookahead opening the pattern asserts, then for the one the pattern requires past it, and misses a match where the two are one character: the same before PCRE2 10.45, "/(?=a)b?a/" finding nothing in "a", or one in the other case, "/(?=a)b?A/i" nothing in "a"; it takes the case of the first alternative of the lookahead that starts with the character, "/(?=A|[Aa])/" finding nothing in "a"; it takes the character from the second alternative of a group repeated no time the lookahead opens on, "/(?=(?:x|y){0})a?/" finding nothing in "a"; and before 10.34 it takes the first byte of a letter past ASCII read in either case as it is written, "/(?=ÿ)./iu" finding nothing in "Ÿ", which the automata solver does not read.';

    private const MATCH_MESSAGE = 'PCRE2 looks for the character a lookahead opening the pattern asserts, then for the one the pattern requires past it, and misses a match where the two are one character: the same before PCRE2 10.45, "/(?=a)b?a/" finding nothing in "a", or one in the other case, "/(?=a)b?A/i" nothing in "a"; it takes the case of the first alternative of the lookahead that starts with the character, "/(?=A|[Aa])/" finding nothing in "a"; it takes the character from the second alternative of a group repeated no time the lookahead opens on, "/(?=(?:x|y){0})a?/" finding nothing in "a"; and before 10.34 it takes the first byte of a letter past ASCII read in either case as it is written, "/(?=ÿ)./iu" finding nothing in "Ÿ", which the match solver does not read.';

    /**
     * PCRE2 10.39 to 10.44 find nothing in the witness, with the JIT and
     * without, where 10.45 and later find a match, as the pattern does once
     * no start of match is skipped: refused for a target before 10.45, read
     * for one from it.
     */
    #[Test]
    #[DataProvider('provideCharactersRequiredAgain')]
    public function test_a_lookahead_on_a_character_the_pattern_requires_again_is_refused_before_pcre2_10_45(string $pattern, string $witness): void
    {
        $found = PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0;
        $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), $witness));
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $witness));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame($found, JitInAFreshProcess::matched($pattern, $witness));
        }

        $partial = new SolverOptions(matchMode: MatchMode::Partial);
        $this->assertTrue(self::accepts((new LanguageSolver(self::parser('10.45')))->compile($pattern, $partial), $witness));

        $refusal = self::refusal(static fn () => (new LanguageSolver(self::parser('10.44')))->compile($pattern, $partial));
        $this->assertInstanceOf(ComplexityException::class, $refusal, $pattern.' is read for PCRE2 10.44.');
        $this->assertStringContainsString(self::MESSAGE, $refusal->getMessage());

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string}>
     */
    public static function provideCharactersRequiredAgain(): iterable
    {
        yield 'a letter' => ['pattern' => '/(?=a)b?a/', 'witness' => 'a'];
        yield 'the report of the issue' => ['pattern' => '/(?=ba)b?b/', 'witness' => 'ba'];
        yield 'a caret under m' => ['pattern' => '/(?=b)^b/m', 'witness' => "a\nb"];
        yield 'more after the character' => ['pattern' => '/(?=a)b?a./', 'witness' => 'ab'];
        yield 'the character later in the lookahead' => ['pattern' => '/(?=ab)b?a/', 'witness' => 'ab'];
        yield 'caseless, written alike' => ['pattern' => '/(?=a)b?a/i', 'witness' => 'A'];
        yield 'under u' => ['pattern' => '/(?=a)b?a/u', 'witness' => 'a'];
        yield 'a byte past ASCII' => ['pattern' => '/(?=\xE9)b?\xE9/', 'witness' => "\xE9"];
        yield 'a digit' => ['pattern' => '/(?=1)\D?1/', 'witness' => '1'];
        yield 'a newline' => ['pattern' => '/(?=\n)x?\n/', 'witness' => "\n"];
        yield 'an escape' => ['pattern' => '/(?=a)b?\x61/', 'witness' => 'a'];
        yield 'a class of one character in the lookahead' => ['pattern' => '/(?=[a])b?a/', 'witness' => 'a'];
        yield 'a range of one character' => ['pattern' => '/(?=a)b?[a-a]/', 'witness' => 'a'];
        yield 'a repeat in the lookahead' => ['pattern' => '/(?=a+)b?a/', 'witness' => 'a'];
        yield 'a lookahead in a group' => ['pattern' => '/((?=a))b?a/', 'witness' => 'a'];
        yield 'a group in the lookahead' => ['pattern' => '/(?=(?:a))b?a/', 'witness' => 'a'];
        yield 'alternatives of the lookahead that agree' => ['pattern' => '/(?=a|ab)c?a/', 'witness' => 'a'];
        yield 'alternatives of the pattern that agree' => ['pattern' => '/(?:(?=a)b?a|(?=a)c?a)/', 'witness' => 'a'];
        yield 'after a negative lookahead' => ['pattern' => '/(?!x)(?=a)b?a/', 'witness' => 'a'];
        yield 'after a lookbehind' => ['pattern' => '/(?<!x)(?=a)b?a/', 'witness' => 'a'];
        yield 'after a word boundary' => ['pattern' => '/\b(?=a)b?a/', 'witness' => 'a'];
        yield 'after an option setting' => ['pattern' => '/(?i)(?=a)b?a/', 'witness' => 'A'];
        yield 'after a character repeated no time' => ['pattern' => '/x{0}(?=a)b?a/', 'witness' => 'a'];
        yield 'an empty alternative after the lookahead' => ['pattern' => '/(?=a)(?:b|)a/', 'witness' => 'a'];
    }

    /**
     * Where the character the pattern requires is the asserted one in the
     * other case, every release from 10.39 to 10.49 finds nothing in the
     * witness, with the JIT and without, though the pattern matches it:
     * refused whatever the target. Where the compiler takes no character
     * from the lookahead, the start-up study may still find the one every
     * match starts with there, past what may match nothing, and look for
     * the required one past it alike.
     */
    #[Test]
    #[DataProvider('provideCharactersRequiredInTheOtherCase')]
    public function test_a_lookahead_on_a_character_the_pattern_requires_in_the_other_case_is_refused_in_every_release(string $pattern, string $witness): void
    {
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($pattern, 1), $witness));
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $witness));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(0, JitInAFreshProcess::matched($pattern, $witness));
        }

        foreach (['10.44', '10.45', '10.49'] as $release) {
            try {
                (new LanguageSolver(self::parser($release)))->compile($pattern, new SolverOptions(matchMode: MatchMode::Partial));
                $this->fail($pattern.' is read for PCRE2 '.$release.'.');
            } catch (ComplexityException $refusal) {
                $this->assertSame(self::MESSAGE, $refusal->getMessage(), $release);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string}>
     */
    public static function provideCharactersRequiredInTheOtherCase(): iterable
    {
        yield 'both caseless' => ['pattern' => '/(?=a)b?A/i', 'witness' => 'a'];
        yield 'the lookahead in capitals' => ['pattern' => '/(?=A)b?a/i', 'witness' => 'a'];
        yield 'the required character caseless' => ['pattern' => '/(?=a)b?(?i:A)/', 'witness' => 'a'];
        yield 'the lookahead caseless' => ['pattern' => '/(?i:(?=A))b?a/', 'witness' => 'a'];
        yield 'a class of both cases in the lookahead' => ['pattern' => '/(?=[Aa])b?a/', 'witness' => 'a'];
        yield 'a class of both cases required' => ['pattern' => '/(?=A)b?[aA]/i', 'witness' => 'a'];
        yield 'a class that leaves the letter out of the bytes' => ['pattern' => '/(?=[^\x00-\x60\x62-\xFF])b?[Aa]/', 'witness' => 'a'];
        yield 'a class that leaves the letter out of a type' => ['pattern' => '/(?=[^\Wb-zA-Z0-9_])b?[Aa]/', 'witness' => 'a'];
        yield 'a class that leaves the letter, by a POSIX class, under u' => ['pattern' => '/(?=[^\x00-\x60b-\x7F[:^ascii:]])b?[Aa]/u', 'witness' => 'a'];
        yield 'a class that leaves the letter out of a type under (*UTF)' => ['pattern' => '/(*UTF)(?=[^\Wb-zA-Z0-9_])b?[Aa]/', 'witness' => 'a'];
        yield 'a letter, then a class of both its cases, in the lookahead' => ['pattern' => '/(?=A|[Aa])/', 'witness' => 'a'];
        yield 'a letter, then itself caseless, in the lookahead' => ['pattern' => '/(?=A|(?i)A)/', 'witness' => 'a'];
        yield 'alternatives in a group of the lookahead' => ['pattern' => '/(?=(?:A|[Aa]))/', 'witness' => 'a'];
        yield 'alternatives that go on' => ['pattern' => '/(?=AB|[Aa]C)/', 'witness' => 'aC'];
        yield 'a repeat, then a class of both cases' => ['pattern' => '/(?=A+|[Aa])/', 'witness' => 'a'];
        yield 'bytes past ASCII under (*UCP)' => ['pattern' => '/(*UCP)(?=\xE9)b?(?i:\xC9)/', 'witness' => "\xE9"];
        yield 'a character the lookahead may skip first' => ['pattern' => '/(?=(?:a?\x61))A?(?i:A)/', 'witness' => 'a'];
        yield 'a caret before the lookahead' => ['pattern' => '/^(?=a)b?(?i:A)/', 'witness' => 'a'];
        yield 'the character, optional, before the lookahead' => ['pattern' => '/a?(?=a)b?(?i:A)/', 'witness' => 'a'];
        yield 'an empty group before the lookahead' => ['pattern' => '/(?:)(?=a)b?(?i:A)/', 'witness' => 'a'];
        yield 'a class of the character twice' => ['pattern' => '/(?=[aa])b?(?i:A)/', 'witness' => 'a'];
        yield 'a second lookahead that may skip a character' => ['pattern' => '/(?=a)(?=b?a)c?(?i:A)/', 'witness' => 'a'];
        yield 'a dot that may match nothing' => ['pattern' => '/(?=a).?(?i:A)/', 'witness' => 'a'];
        yield 'a lookahead spelled as a verb' => ['pattern' => '/(*pla:a)b?A/i', 'witness' => 'a'];
        yield 'a lookahead spelled as a long verb' => ['pattern' => '/(*positive_lookahead:a)b?A/i', 'witness' => 'a'];
        yield 'a non-atomic lookahead' => ['pattern' => '/(?*a)b?A/i', 'witness' => 'a'];
        yield 'a non-atomic lookahead spelled as a verb' => ['pattern' => '/(*napla:a)b?A/i', 'witness' => 'a'];
    }

    /**
     * PCRE2 passes over the first alternative alone of a group repeated no
     * time, and reads the second as what the lookahead opens on: every
     * release from 10.39 to 10.50 then starts a match only on a character
     * the lookahead never asserts, with the JIT and without. Refused
     * whatever the target.
     */
    #[Test]
    #[DataProvider('provideGroupsRepeatedNoTime')]
    public function test_a_lookahead_read_in_the_second_alternative_of_a_group_repeated_no_time_is_refused(string $pattern): void
    {
        $this->assertSame(0, preg_match('/(*NO_JIT)'.substr($pattern, 1), 'a'));
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), 'a'));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(0, JitInAFreshProcess::matched($pattern, 'a'));
        }

        $solvers = [
            self::MESSAGE => static fn (LanguageSolver $solver): Dfa => $solver->compile($pattern, new SolverOptions(matchMode: MatchMode::Partial)),
            self::MATCH_MESSAGE => static fn (LanguageSolver $solver): bool => $solver->matchEquivalent($pattern, str_replace('.?', '(?:.?)', $pattern))->isEquivalent,
        ];
        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            foreach ($solvers as $message => $ask) {
                $refusal = self::refusal(static fn (): Dfa|bool => $ask(new LanguageSolver(self::parser($release))));
                $this->assertInstanceOf(ComplexityException::class, $refusal, $pattern.' is read for PCRE2 '.$release.'.');
                $this->assertSame($message, $refusal->getMessage(), $release);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideGroupsRepeatedNoTime(): iterable
    {
        yield 'alone in the lookahead' => ['pattern' => '/(?=(?:x|y){0}).?/'];
        yield 'before a character' => ['pattern' => '/(?=(?:x|y){0}a).?/'];
        yield 'a capture' => ['pattern' => '/(?=(x|y){0}a).?/'];
        yield 'three alternatives' => ['pattern' => '/(?=(?:x|y|z){0}a).?/'];
        yield 'a group in the second alternative' => ['pattern' => '/(?=(?:x|(?:y|yz)){0}a).?/'];
        yield 'a class of one character' => ['pattern' => '/(?=(?:x|[y]){0}a).?/'];
        yield 'a character repeated' => ['pattern' => '/(?=(?:x|y+){0}a).?/'];
        yield 'after another repeat of no copies' => ['pattern' => '/(?=(?:b){0}(?:x|y){0}a).?/'];
        yield 'after a negative lookahead' => ['pattern' => '/(?=(?!z)(?:x|y){0}a).?/'];
        yield 'a lookahead in a group' => ['pattern' => '/((?=(?:x|y){0}a)).?/'];
        yield 'another alternative of the lookahead on that character' => ['pattern' => '/(?=(?:x|y){0}a|y).?/'];
        yield 'another alternative of the pattern on that character' => ['pattern' => '/(?:(?=(?:x|y){0}a)|(?=y)).?/'];
        yield 'past ASCII under u' => ['pattern' => '/(?=(?:x|é){0}a).?/u'];
    }

    /**
     * A condition repeated no time is passed over as a group is: PCRE2 lands
     * on its second branch, and looks for the character that branch starts
     * with. "/(?:)(?=(?(R)x|y){0}a).?/" finds "a", and nothing without its
     * empty group: the two are not proven to run alike.
     */
    #[Test]
    #[DataProvider('provideConditionsRepeatedNoTime')]
    public function test_a_lookahead_read_in_the_second_branch_of_a_condition_repeated_no_time_is_refused(string $pattern): void
    {
        $apart = '/(?:)'.substr($pattern, 1);
        $this->assertSame([0, 1], [preg_match('/(*NO_JIT)'.substr($pattern, 1), 'a'), preg_match('/(*NO_JIT)'.substr($apart, 1), 'a')]);
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), 'a'));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame([0, 1], [JitInAFreshProcess::matched($pattern, 'a'), JitInAFreshProcess::matched($apart, 'a')]);
        }

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            $parser = self::parser($release);
            $lookahead = AssertedFirstCharacter::lookahead($parser->parse($pattern), $parser->target());
            $this->assertTrue($lookahead instanceof GroupNode && GroupType::LookaheadPositive === $lookahead->type, $pattern.' is read for PCRE2 '.$release.'.');
            $this->assertFalse((new LanguageSolver($parser))->rewritesAlikeInPlace($apart, $pattern), $release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideConditionsRepeatedNoTime(): iterable
    {
        yield 'on a recursion' => ['pattern' => '/(?=(?(R)x|y){0}a).?/'];
        yield 'on a group' => ['pattern' => '/(?=(?(1)x|y){0}a).?(z)?/'];
        yield 'on a named group' => ['pattern' => '/(?=(?(<n>)x|y){0}a).?(?<n>z)?/'];
        yield 'on a lookahead' => ['pattern' => '/(?=(?(?=z)x|y){0}a).?/'];
        yield 'on a negative lookahead' => ['pattern' => '/(?=(?(?!z)x|y){0}a).?/'];
        yield 'on a lookbehind' => ['pattern' => '/(?=(?(?<=z)x|y){0}a).?/'];
        yield 'on a negative lookbehind' => ['pattern' => '/(?=(?(?<!z)x|y){0}a).?/'];
        yield 'on the version' => ['pattern' => '/(?=(?(VERSION>=10.0)x|y){0}a).?/'];
        yield 'alone in the lookahead' => ['pattern' => '/(?=(?(R)x|y){0}).?/'];
        yield 'a group in the second branch' => ['pattern' => '/(?=(?(R)x|(?:y|yz)){0,0}a).?/'];
        yield 'after a group repeated no time' => ['pattern' => '/(?=(?:x){0}(?(R)x|y){0}a).?/'];
        yield 'another alternative of the lookahead on that character' => ['pattern' => '/(?=(?(R)x|y){0}a|y).?/'];
    }

    /**
     * An item repeated no time leaves the search in place where it has no
     * second branch, or where that branch starts with the character that
     * follows, in the same case; so do alternatives of the lookahead the
     * first of which starts with every character the others do. Whatever
     * else the pattern holds, a class of other letters or an "i", the engine
     * finds what it finds when it tries every start. Read for any target.
     */
    #[Test]
    #[DataProvider('provideLookaheadsReadInTheRightPlace')]
    public function test_a_lookahead_whose_character_pcre2_looks_for_in_the_right_place_is_read(string $pattern): void
    {
        $this->requiresPcre2For($pattern, ['10.45' => ['/(?=A|(?[ [Aa] ]))/']]);

        foreach (self::subjects(['a', 'A', 'b', 'x', 'y', '1', 'i', 'I', "\xE9"], 2) as $subject) {
            $found = preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $subject);
            $this->assertSame($found, preg_match($pattern, $subject), $pattern.' on '.bin2hex($subject));
            $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject), $pattern.' on '.bin2hex($subject).', without the JIT.');
        }

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            $regex = RegexParser::create(['cache' => null])->parse($pattern);
            $this->assertNull(AssertedFirstCharacter::lookahead($regex, new PcreTarget(80400, $release)), $pattern.' is refused for PCRE2 '.$release.'.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaheadsReadInTheRightPlace(): iterable
    {
        yield 'the character that follows' => ['pattern' => '/(?=(?:x|a){0}a).?/'];
        yield 'the character that follows, beside a class of other letters' => ['pattern' => '/(?=(?:x|a){0}a)[bc]?/'];
        yield 'the character that follows, beside a class of both cases of another letter' => ['pattern' => '/(?=(?:x|a){0}a)[bB]?/'];
        yield 'the character that follows, under i' => ['pattern' => '/(?=(?:x|a){0}a)b?/i'];
        yield 'a digit that follows, beside an option' => ['pattern' => '/(?=(?:x|1){0}1)(?i)b?/'];
        yield 'the character that follows, twice' => ['pattern' => '/(?=(?:x|a){0}(?:y|a){0}a).?/'];
        yield 'the character every alternative that follows starts with' => ['pattern' => '/(?=(?:x|a){0}(?:ab|a)).?/'];
        yield 'a condition of one branch' => ['pattern' => '/(?=(?(R)x){0}a).?/'];
        yield 'an atomic script run' => ['pattern' => '/(?=(*asr:x|y){0}a).?/u'];
        yield 'both cases, each in its own alternative, beside a class' => ['pattern' => '/(?=a|A)[bc]?/'];
        yield 'a class of both cases, then the letter' => ['pattern' => '/(?=[Aa]|A)/'];
        yield 'an extended class of both cases beside the letter' => ['pattern' => '/(?=A|(?[ [Aa] ]))/'];
        yield 'after a negative lookahead that may be skipped' => ['pattern' => '/(?!x)?(?=a)b?a/'];
        yield 'a byte past ASCII that follows, under i' => ['pattern' => '/(?=(?:x|\xE9){0}\xE9)[bc]?/i'];
        yield 'an i that follows, under i' => ['pattern' => '/(?=(?:x|i){0}i)[bc]?/i'];
        yield 'after a group of two alternatives repeated no time' => ['pattern' => '/(?:x|y){0}(?=a)b?a/'];
        yield 'past a dot repeated, the other case required' => ['pattern' => '/^(?=.*x)b?X/i'];
        yield 'past a type repeated, the other case required' => ['pattern' => '/(?=\d*x)1?X/i'];
    }

    /**
     * A negated class under u is read by the characters of ASCII it leaves,
     * whatever it leaves past them: refused for every release, where the
     * engine misses the witness from 10.45, for a class that names every
     * character past ASCII, or in none.
     */
    #[Test]
    #[DataProvider('provideClassesReadByTheAsciiTheyLeave')]
    public function test_a_negated_class_under_u_is_read_by_the_ascii_it_leaves(string $class, bool $missedFrom1045): void
    {
        $pattern = '/(?='.$class.')b?[Aa]/u';
        $found = $missedFrom1045 && PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1;
        $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), 'a'));
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), 'a'));
        if (self::runsTheJit()) {
            $this->assertSame($found, JitInAFreshProcess::matched($pattern, 'a'));
        }

        foreach (['10.44', '10.45', '10.49'] as $release) {
            $refusal = self::refusal(static fn (): Dfa => (new LanguageSolver(self::parser($release)))->compile($pattern, new SolverOptions(matchMode: MatchMode::Partial)));
            $this->assertInstanceOf(ComplexityException::class, $refusal, $release);
            $this->assertSame(self::MESSAGE, $refusal->getMessage(), $release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{class: string, missedFrom1045: bool}>
     */
    public static function provideClassesReadByTheAsciiTheyLeave(): iterable
    {
        yield 'a range to the last character' => ['class' => '[^\x00-\x60\x62-\x{10FFFF}]', 'missedFrom1045' => true];
        yield 'a type beside a range to the last character' => ['class' => '[^\Wb-zA-Z0-9_\x80-\x{10FFFF}]', 'missedFrom1045' => true];
        yield 'a POSIX class beside a character past U+00FF' => ['class' => '[^\x00-\x60b-\x7F[:^ascii:]\x{100}]', 'missedFrom1045' => true];
        yield 'a type, which leaves letters past ASCII' => ['class' => '[^\Wb-zA-Z0-9_]', 'missedFrom1045' => false];
        yield 'characters of ASCII alone' => ['class' => '[^\x00-\x60\x62-\x7F]', 'missedFrom1045' => false];
    }

    /**
     * A negated class with a property is taken to leave more than one
     * character, as one that leaves two letters does: read.
     */
    #[Test]
    #[DataProvider('provideNegatedClassesThatLeaveMore')]
    public function test_a_negated_class_that_leaves_more_than_one_character_is_read(string $class): void
    {
        $pattern = '/(?='.$class.')b?[Aa]/u';
        $dfa = (new LanguageSolver(self::parser('10.44')))->compile($pattern, new SolverOptions(matchMode: MatchMode::Partial));

        foreach (self::subjects(['a', 'b', 'A', '.'], 2) as $subject) {
            $found = preg_match($pattern, $subject);
            $this->assertSame($found, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $subject), json_encode($subject).', every start tried.');
            $this->assertSame(1 === $found, self::accepts($dfa, $subject, true), json_encode($subject, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @return iterable<string, array{class: string}>
     */
    public static function provideNegatedClassesThatLeaveMore(): iterable
    {
        yield 'a property' => ['class' => '[^\p{Lu}]'];
        yield 'a type' => ['class' => '[^\W\d]'];
        yield 'a type and a character past ASCII' => ['class' => '[^\d\x{2019}]'];
        yield 'two letters left' => ['class' => '[^\x00-\x60c-\x{10FFFF}]'];
    }

    /**
     * An extended class, from PCRE2 10.45, compiles to a class, from which
     * the start-up study takes the one character it holds as the first one,
     * as it takes the character of "[a]", and looks for the character the
     * pattern requires past it: in the other case, 10.45 to 10.49 miss the
     * witness, with the JIT and without. The class is read as the character
     * it holds, written as a set of classes or not. A class of two
     * characters, one PCRE2 reads past ASCII under UTF, or one the pattern
     * requires in the same case, leaves the engine finding what the pattern
     * says: read.
     */
    #[Test]
    #[DataProvider('provideExtendedClassesInALookahead')]
    public function test_an_extended_class_in_a_lookahead_is_read_as_the_character_it_holds(string $pattern, string $witness, bool $missed): void
    {
        $this->requiresPcre2('10.45', $pattern);
        $this->assertSame($missed ? 0 : 1, preg_match('/(*NO_JIT)'.substr($pattern, 1), $witness), $pattern.', without the JIT.');
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $witness), $pattern.', every start tried.');

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame($missed ? 0 : 1, JitInAFreshProcess::matched($pattern, $witness), $pattern);
        }

        $parser = RegexParser::create(['cache' => null]);
        foreach (['10.45', '10.49'] as $release) {
            $lookahead = AssertedFirstCharacter::lookahead($parser->parse($pattern), new PcreTarget(80400, $release));
            $this->assertSame($missed, $lookahead instanceof GroupNode && GroupType::LookaheadPositive === $lookahead->type, $pattern.' for PCRE2 '.$release);
        }

        $compile = static fn (): Dfa => (new LanguageSolver(self::parser('10.49')))->compile($pattern, new SolverOptions(matchMode: MatchMode::Partial));
        if ($missed) {
            $refusal = self::refusal($compile);
            $this->assertInstanceOf(ComplexityException::class, $refusal, $pattern.' is read for PCRE2 10.49.');
            $this->assertStringContainsString(self::MESSAGE, $refusal->getMessage());
        } else {
            $this->assertTrue(self::accepts($compile(), $witness, str_ends_with($pattern, 'u')), $pattern);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, missed: bool}>
     */
    public static function provideExtendedClassesInALookahead(): iterable
    {
        yield 'a character written as an escape' => ['pattern' => '/(?=(?[\x61]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a class of one character' => ['pattern' => '/(?=(?[ [a] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a class of one character under u' => ['pattern' => '/(?=(?[ [a] ]))b?(?i:A)/u', 'witness' => 'a', 'missed' => true];
        yield 'a union of one character' => ['pattern' => '/(?=(?[ [a] + [a] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'an intersection' => ['pattern' => '/(?=(?[ [a-b] & [a] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a difference' => ['pattern' => '/(?=(?[ [ab] - [b] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a complement' => ['pattern' => '/(?=(?[ ! [^a] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a complement under u' => ['pattern' => '/(?=(?[ ! [^a] ]))b?(?i:A)/u', 'witness' => 'a', 'missed' => true];
        yield 'an intersection with a type' => ['pattern' => '/(?=(?[ [\w] & [a] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'an intersection with a property' => ['pattern' => '/(?=(?[ \p{Ll} & [a] ]))b?(?i:A)/u', 'witness' => 'a', 'missed' => true];
        yield 'one alternative of the lookahead' => ['pattern' => '/(?=(?[ [a] ])|a)b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a repeated class' => ['pattern' => '/(?=(?[ [a] ])+)b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a class before what may match nothing' => ['pattern' => '/(?=(?[ [a] ])x?)b?(?i:A)/', 'witness' => 'a', 'missed' => true];
        yield 'a byte past ASCII under (*UCP)' => ['pattern' => '/(*UCP)(?=(?[\xE9]))b?(?i:\xC9)/', 'witness' => "\xE9", 'missed' => true];
        yield 'a class of two characters' => ['pattern' => '/(?=(?[ [ab] ]))b?(?i:A)/', 'witness' => 'a', 'missed' => false];
        yield 'a class of three bytes past ASCII under (*UCP)' => ['pattern' => '/(*UCP)(?=(?[ [\xE9-\xEB] ]))b?(?i:\xC9)/', 'witness' => "\xE9", 'missed' => false];
        yield 'a character required in the same case' => ['pattern' => '/(?=(?[ [a] ]))b?(?i:a)/', 'witness' => 'a', 'missed' => false];
        yield 'a character past ASCII under u' => ['pattern' => '/(?=(?[\x{E9}]))b?(?i:\x{C9})/u', 'witness' => 'é', 'missed' => false];
        yield 'a character past 0xFF under u' => ['pattern' => '/(?=(?[\x{100}])).?(?i:A)/u', 'witness' => 'Āa', 'missed' => false];
    }

    /**
     * Where PCRE2 looks for no character a lookahead asserts, or for one the
     * pattern requires nowhere else, every release finds what the pattern
     * says, and a target before 10.45 reads the pattern as before: the
     * automaton accepts the subjects the engine finds a match in.
     */
    #[Test]
    #[DataProvider('provideLookaheadsLookedForAlone')]
    public function test_a_lookahead_pcre2_looks_for_alone_is_read_before_pcre2_10_45(string $pattern): void
    {
        $dfa = (new LanguageSolver(self::parser('10.44')))->compile($pattern, new SolverOptions(matchMode: MatchMode::Partial));

        foreach (self::subjects(['a', 'b', 'x'], 3) as $subject) {
            $found = preg_match($pattern, $subject);
            $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject), $pattern.' on '.json_encode($subject).', without the JIT.');
            $this->assertSame($found, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $subject), $pattern.' on '.json_encode($subject).', every start tried.');
            $this->assertSame(1 === $found, self::accepts($dfa, $subject), $pattern.' on '.json_encode($subject));
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideLookaheadsLookedForAlone(): iterable
    {
        yield 'a character the pattern requires nowhere else' => ['pattern' => '/(?=a)b?\w/'];
        yield 'a lookahead on a class' => ['pattern' => '/(?=[abx])b?a/'];
        yield 'a character past ASCII under u' => ['pattern' => '/(?=é)b?é/u'];
        yield 'with no start optimisation' => ['pattern' => '/(*NO_START_OPT)(?=a)b?a/'];
        yield 'a caret before the lookahead' => ['pattern' => '/^(?=a)b?a/'];
        yield 'an empty group before the lookahead' => ['pattern' => '/(?:)(?=a)b?a/'];
        yield 'alternatives of the lookahead that disagree' => ['pattern' => '/(?=a|b)x?a/'];
        yield 'a lookahead that may match nothing first' => ['pattern' => '/(?=b?a)b?a/'];
        yield 'an alternative of the pattern on a character' => ['pattern' => '/(?=a)b?a|xa/'];
        yield 'an optional group of the lookahead' => ['pattern' => '/(?:(?=a))?b?a/'];
    }

    /**
     * The engine finds no match the language of such a pattern does not
     * hold, only fewer: an empty intersection, and a subset of which the
     * pattern is the left side, are answers for the engine too. A common
     * string, a string the left side alone matches, a right side that holds
     * the left one, or an equivalence, may be one of the matches it misses,
     * as "a" here: refused.
     */
    #[Test]
    public function test_an_answer_the_missed_matches_cannot_change_is_given_before_pcre2_10_45(): void
    {
        $found = PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0;
        $this->assertSame($found, preg_match('/(?=a)b?a/', 'a'));
        $this->assertSame($found, preg_match('/(*NO_JIT)(?=a)b?a/', 'a'));
        $this->assertSame(1, preg_match('/(*NO_START_OPT)(?=a)b?a/', 'a'));
        foreach (self::subjects(['a', 'b', 'x'], 3) as $subject) {
            $this->assertFalse(1 === preg_match('/(?=a)b?a/', $subject) && 1 === preg_match('/^b+$/', $subject), json_encode($subject).' matches both.');
            $this->assertFalse(1 === preg_match('/(?=a)b?a/', $subject) && 0 === preg_match('/a/', $subject), json_encode($subject).' matches the left side alone.');
        }

        $solver = new LanguageSolver(self::parser('10.44'));
        $this->assertTrue($solver->intersection('/(?=a)b?a/', '/^b+$/')->isEmpty);
        $this->assertTrue($solver->intersection('/^b+$/', '/(?=a)b?a/')->isEmpty);
        $this->assertTrue($solver->subsetOf('/(?=a)b?a/', '/a/')->isSubset);

        $eager = (new SolverOptions())->withStrategy(SolverStrategy::Eager);
        $this->assertTrue($solver->intersection('/(?=a)b?a/', '/^b+$/', $eager)->isEmpty);
        $this->assertTrue($solver->subsetOf('/(?=a)b?a/', '/a/', $eager)->isSubset);
        $this->assertSame('b', $solver->subsetOf('/b/', '/a/', $eager)->counterExample);

        $questions = [
            'a common string' => static fn (): bool => $solver->intersection('/(?=a)b?a/', '/a/')->isEmpty,
            'a common string, the pattern on the right' => static fn (): bool => $solver->intersection('/a/', '/(?=a)b?a/')->isEmpty,
            'a string the left side alone matches' => static fn (): bool => $solver->subsetOf('/(?=a)b?a/', '/b/')->isSubset,
            'a right side that holds the left one' => static fn (): bool => $solver->subsetOf('/a/', '/(?=a)b?a/')->isSubset,
            'an equivalence' => static fn (): bool => $solver->equivalent('/(?=a)b?a/', '/(?=a)b?[a]/')->isEquivalent,
            'the language' => static fn (): bool => $solver->language('/(?=a)b?a/')->isFinite(),
            'a prefix' => static fn (): bool => $solver->acceptsPrefix('/(?=a)b?a/', 'a'),
            'the automaton' => static fn (): bool => [] !== $solver->nfa('/(?=a)b?a/')->states,
        ];
        foreach ($questions as $question => $ask) {
            try {
                $ask();
                $this->fail($question.' is answered for PCRE2 10.44.');
            } catch (ComplexityException $refusal) {
                $this->assertSame(self::MESSAGE, $refusal->getMessage(), $question);
            }
        }

        $this->assertFalse((new LanguageSolver(self::parser('10.45')))->intersection('/(?=a)b?a/', '/a/')->isEmpty);
    }

    /**
     * The match solver reads the lookahead where it builds one automaton
     * for both patterns; for a target before 10.45 it refuses the pattern
     * first, and for any target one whose required character is the
     * asserted one in the other case.
     */
    #[Test]
    public function test_the_match_solver_refuses_what_the_engine_misreads(): void
    {
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, preg_match('/(?=a)b?a/', 'a'));
        $this->assertSame(0, preg_match('/(?=a)b?A/i', 'a'));
        $this->assertSame(1, preg_match('/(*NO_START_OPT)(?=a)b?A/i', 'a'));

        $this->assertTrue((new LanguageSolver(self::parser('10.45')))->matchEquivalent('/(?=a)b?a/', '/(?=a)b?[a]/')->isEquivalent);

        foreach ([['10.44', '/(?=a)b?a/', '/(?=a)b?[a]/'], ['10.49', '/(?=a)b?A/i', '/(?=a)b?[A]/i']] as [$release, $left, $right]) {
            try {
                (new LanguageSolver(self::parser($release)))->matchEquivalent($left, $right);
                $this->fail($left.' is read for PCRE2 '.$release.'.');
            } catch (ComplexityException $refusal) {
                $this->assertSame(self::MATCH_MESSAGE, $refusal->getMessage(), $release);
            }
        }
    }

    /**
     * An empty group before the lookahead leaves PCRE2 looking for no
     * character the lookahead asserts: before 10.45 "/(?:)(?=a)b?a/" finds
     * "a" in "a", where "/(?=a)b?a/" finds nothing. The two read alike only
     * for a target from 10.45.
     */
    #[Test]
    public function test_a_pattern_the_engine_misreads_reads_like_no_other_before_pcre2_10_45(): void
    {
        $this->assertSame(1, preg_match('/(?:)(?=a)b?a/', 'a'));
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, preg_match('/(?=a)b?a/', 'a'));

        $before = new LanguageSolver(self::parser('10.44'));
        $this->assertFalse($before->readAlike('/(?:)(?=a)b?a/', '/(?=a)b?a/'));
        $this->assertFalse($before->readAlike('/(?=a)b?a/', '/(?:)(?=a)b?a/'));
        $this->assertFalse($before->rewritesAlikeInPlace('/(?:)(?=a)b?a/', '/(?=a)b?a/'));
        $this->assertFalse($before->rewritesAlikeInPlace('/(?=a)b?a/', '/(?:)(?=a)b?a/'));
        $this->assertNotSame([], $before->runsOfEveryCall('/(?:)(?=a)b?a/', '/(?=a)b?a/'));

        $from = new LanguageSolver(self::parser('10.45'));
        $this->assertTrue($from->readAlike('/(?:)(?=a)b?a/', '/(?=a)b?a/'));
        $this->assertTrue($from->rewritesAlikeInPlace('/(?:)(?=a)b?a/', '/(?=a)b?a/'));
    }

    /**
     * A match that starts with a character is looked for from that one,
     * whatever a lookahead before it asserts, unless a repeat from zero of
     * one of three items follows it: a DEFINE group, a reference, or a
     * character compiled as a property of its three cases, as "k" and "s"
     * are under i and u. The compiler, in every release, then takes back the
     * character, and looks for the asserted one. An item of another kind in
     * between keeps the character. The interpreter misses the match, the JIT
     * may find it.
     */
    #[Test]
    #[DataProvider('provideItemsRepeatedFromZeroAfterACharacter')]
    public function test_a_character_an_item_repeated_from_zero_takes_back_is_not_the_one_looked_for(string $pattern, bool $takesBack): void
    {
        $this->assertSame(1, preg_match('/(*NO_START_OPT)(*NO_JIT)'.substr($pattern, 1), 'a'), $pattern.', every start tried.');
        $this->assertSame($takesBack ? 0 : 1, preg_match('/(*NO_JIT)'.substr($pattern, 1), 'a'), $pattern.', without the JIT.');

        foreach (['10.44', '10.45'] as $release) {
            $regex = RegexParser::create(['cache' => null])->parse($pattern);
            $lookahead = AssertedFirstCharacter::lookahead($regex, new PcreTarget(80400, $release));
            $this->assertSame($takesBack ? \strlen((string) strstr($pattern, '(?=', true)) - 1 : null, $lookahead?->getStartPosition(), $pattern.' for PCRE2 '.$release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, takesBack: bool}>
     */
    public static function provideItemsRepeatedFromZeroAfterACharacter(): iterable
    {
        yield 'one that may be there once' => ['pattern' => '/(?=(?:x|y){0})a(?(DEFINE)x)?/', 'takesBack' => true];
        yield 'one repeated from zero' => ['pattern' => '/(?=(?:x|y){0})a(?(DEFINE)x)*/', 'takesBack' => true];
        yield 'one repeated no time after a group' => ['pattern' => '/(?=(?:x|y){0})(a)(?(DEFINE)x){0}/', 'takesBack' => true];
        yield 'one repeated once or more' => ['pattern' => '/(?=(?:x|y){0})a(?(DEFINE)x)+/', 'takesBack' => false];
        yield 'one that is there twice' => ['pattern' => '/(?=(?:x|y){0})a(?(DEFINE)x){2}/', 'takesBack' => false];
        yield 'a condition on the version that does not hold' => ['pattern' => '/(?=(?:x|y){0})a(?(VERSION>=99)x)?/', 'takesBack' => false];
        yield 'one after another character' => ['pattern' => '/(?=(?:x|y){0})ab?(?(DEFINE)x)?/', 'takesBack' => false];
        yield 'a letter of three cases' => ['pattern' => '/(?=(?:x|y){0})ak?/iu', 'takesBack' => true];
        yield 'the long s, repeated no time' => ['pattern' => '/(?=(?:x|y){0})a\x{17F}{0}/iu', 'takesBack' => true];
        yield 'a letter of three cases past ASCII' => ['pattern' => '/(?=(?:x|y){0})aµ*/iu', 'takesBack' => true];
        yield 'a letter of three cases under (*UCP)' => ['pattern' => '/(*UCP)(?=(?:x|y){0})as??/i', 'takesBack' => true];
        yield 'a letter of three cases in a class' => ['pattern' => '/(?=(?:x|y){0})a[k]?+/iu', 'takesBack' => true];
        yield 'a letter of three cases under an option' => ['pattern' => '/(?=(?:x|y){0})a(?i)k?/u', 'takesBack' => true];
        yield 'two letters of three cases, a lookahead that keeps the case of its first alternative' => ['pattern' => '/(?=A|[Aa])a(?i)s?k?/u', 'takesBack' => true];
        yield 'a letter of two cases' => ['pattern' => '/(?=(?:x|y){0})ab?/iu', 'takesBack' => false];
        yield 'both cases of a letter of three in a class' => ['pattern' => '/(?=(?:x|y){0})a[kK]?/iu', 'takesBack' => false];
        yield 'a letter of three cases in a group' => ['pattern' => '/(?=(?:x|y){0})a(?:k)?/iu', 'takesBack' => false];
        yield 'a letter of three cases after another letter' => ['pattern' => '/(?=(?:x|y){0})ab?k?/iu', 'takesBack' => false];
        yield 'a letter of three cases in its own case' => ['pattern' => '/(?=(?:x|y){0})a(?-i)k?/iu', 'takesBack' => false];
        yield 'a letter of three cases, bytes' => ['pattern' => '/(?=(?:x|y){0})ak?/i', 'takesBack' => false];
        yield 'a reference' => ['pattern' => '/(?=(?:x|y){0})a\1?(b)?/', 'takesBack' => true];
        yield 'a reference repeated no time' => ['pattern' => '/(?=(?:x|y){0})a\g{1}{0}(b)?/', 'takesBack' => true];
        yield 'a reference by name' => ['pattern' => '/(?=(?:x|y){0})a(?P=n)*(?<n>b)?/', 'takesBack' => true];
        yield 'a reference to one of two groups of a name' => ['pattern' => '/(?J)(?=(?:x|y){0})a\k<n>?(?<n>b)?(?<n>c)?/', 'takesBack' => true];
        yield 'a reference after a group that reads first' => ['pattern' => '/(?=(?:x|y){0})(?:ab?)\1?(c)?/', 'takesBack' => true];
        yield 'a reference in the group that reads first' => ['pattern' => '/(?=(?:x|y){0})(?:a\1?)(b)?/', 'takesBack' => true];
        yield 'a reference after what keeps nothing' => ['pattern' => '/(?=(?:x|y){0})a(?#c)(?C1)(*:m)(?m)$(?(DEFINE)x)\1?(b)?/', 'takesBack' => true];
        yield 'a reference after another character' => ['pattern' => '/(?=(?:x|y){0})ab?\1?(c)?/', 'takesBack' => false];
        yield 'a reference after another character of the group that reads first' => ['pattern' => '/(?=(?:x|y){0})(?:ab?\1?)(c)?/', 'takesBack' => false];
        yield 'a reference after an empty group' => ['pattern' => '/(?=(?:x|y){0})a(?:)\1?(b)?/', 'takesBack' => false];
        yield 'a reference after an assertion' => ['pattern' => '/(?=(?:x|y){0})a\b\1?(b)?/', 'takesBack' => false];
        yield 'a call' => ['pattern' => '/(?=(?:x|y){0})a(?1)?(b)?/', 'takesBack' => false];
    }

    /**
     * Under UTF PCRE2 looks for a character past ASCII by its first byte
     * alone: "é" and "è" start with one, and where every alternative asks
     * for either, every release looks for that byte, with the JIT and
     * without, and misses what starts with another. The solver refuses the
     * pattern, which is none of what it reads as the same.
     */
    #[Test]
    #[DataProvider('provideCharactersOfOneFirstByte')]
    public function test_characters_of_one_first_byte_are_the_same_to_look_for_under_utf(string $pattern, string $witness, bool $missed): void
    {
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $witness), $pattern.', every start tried.');
        $this->assertSame($missed ? 0 : 1, preg_match($pattern, $witness), $pattern);
        $this->assertSame($missed ? 0 : 1, preg_match('/(*NO_JIT)'.substr($pattern, 1), $witness), $pattern.', without the JIT.');

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            $refusal = self::refusal(static fn (): bool => (new LanguageSolver(self::parser($release)))->equivalent($pattern, $pattern)->isEquivalent);
            $this->assertSame($missed ? self::MESSAGE : null, $refusal?->getMessage(), $pattern.' for PCRE2 '.$release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, missed: bool}>
     */
    public static function provideCharactersOfOneFirstByte(): iterable
    {
        yield 'two groups repeated no time' => ['pattern' => '/(?=(?:x|é){0}|(?:x|è){0})a?/u', 'witness' => 'a', 'missed' => true];
        yield 'a lookahead in each alternative of the pattern' => ['pattern' => '/(?=(?:x|é){0})a?|(?=(?:x|è){0})a/u', 'witness' => 'a', 'missed' => true];
        yield 'a character after each group' => ['pattern' => '/(?=(?:x|é){0}[ab]|(?:x|è){0}b)b?/u', 'witness' => 'b', 'missed' => true];
        yield 'an alternative of its own beside a group' => ['pattern' => '/(?=ж|(?:a|п){0}a)\w/u', 'witness' => 'a', 'missed' => true];
        yield 'both, one read, and another character' => ['pattern' => '/(?=(?:x|é){0}é|(?:x|è){0}[aè])\w/u', 'witness' => 'a', 'missed' => true];
        yield 'one character twice' => ['pattern' => '/(?=(?:x|é){0}|(?:x|é){0})a?/u', 'witness' => 'a', 'missed' => true];
        yield 'two characters of two first bytes' => ['pattern' => '/(?=(?:x|é){0}|(?:x|ж){0})a?/u', 'witness' => 'a', 'missed' => false];
        yield 'two characters of one first byte, one read after each group' => ['pattern' => '/(?=(?:x|é){0}è|(?:x|è){0}é)\w/u', 'witness' => 'è', 'missed' => false];
        yield 'two characters of one first byte alone' => ['pattern' => '/(?=é|è)\w/u', 'witness' => 'è', 'missed' => false];
    }

    /**
     * A letter past ASCII read in either case is no character the compiler
     * takes from a lookahead, from PCRE2 10.34 on: its other case may start
     * with another byte. Whatever stands beside it, the engine finds
     * what it finds when it tries every start, and the solver reads the
     * pattern. So is one beside an option that says which case it is read in.
     */
    #[Test]
    #[DataProvider('provideCaselessLetters')]
    public function test_a_letter_past_ascii_read_in_either_case_is_never_looked_for(string $pattern): void
    {
        foreach (self::subjects(str_ends_with($pattern, 'u') ? ['a', 'A', 'b', 'é', 'É', 'è', 'ж'] : ['a', 'A', 'b', "\xE9", "\xC9", "\xC3"], 2) as $subject) {
            $found = preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $subject);
            $this->assertNotFalse($found, $pattern);
            $this->assertSame($found, preg_match($pattern, $subject), $pattern.' on '.bin2hex($subject));
            $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject), $pattern.' on '.bin2hex($subject).', without the JIT.');
        }

        foreach (['10.39', '10.44', '10.45', '10.50'] as $release) {
            $this->assertNull(self::refusal(static fn (): Dfa => (new LanguageSolver(self::parser($release)))->compile($pattern)), $pattern.' is refused for PCRE2 '.$release.'.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideCaselessLetters(): iterable
    {
        yield 'every alternative, under an option' => ['pattern' => '/(?i)(?=éb|éa)\w+/u'];
        yield 'the second of two alternatives' => ['pattern' => '/(?=é|(?i:é))./u'];
        yield 'the first of two alternatives' => ['pattern' => '/(?=(?i:é)|É)./u'];
        yield 'the second of two alternatives, bytes' => ['pattern' => '/(?=\xE9|(?i:\xE9))./'];
        yield 'after a group repeated no time' => ['pattern' => '/(?i)(?=(?:x|é){0}a)\w?/u'];
        yield 'both cases in a class' => ['pattern' => '/(?=(?:x|[éÉ]){0}a)\w?/u'];
        yield 'both bytes in a class' => ['pattern' => '/(?=(?:x|[\xE9\xC9]){0}a)a?/'];
        yield 'a letter in ASCII, every alternative in either case' => ['pattern' => '/(?i)(?=ab|a)\w+/'];
        yield 'a letter in ASCII, every alternative in its own case' => ['pattern' => '/(?-i)(?=ab|a)\w+/i'];
        yield 'an option in an alternative, read by the next' => ['pattern' => '/(?=(?i)a|(?:x|a){0}a)\w?/'];
    }

    /**
     * Before PCRE2 10.34 the compiler takes the first byte of such a letter,
     * in the case it is written in: a match that starts with another byte is
     * missed. Checked on PHP 7.3.33 (10.32) and 7.4.0 (10.33), which find
     * nothing in the witness, and on 7.4.6 (10.34).
     */
    #[Test]
    #[DataProvider('provideLettersWhoseFirstByteIsTaken')]
    public function test_the_first_byte_of_a_letter_past_ascii_is_looked_for_before_pcre2_10_34(string $pattern, string $without, string $witness): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $witness), preg_match($without, $witness)], 'Oracle, from 10.34.');

        foreach (['10.32', '10.33'] as $release) {
            $solver = new LanguageSolver(self::parser($release));
            $this->assertFalse($solver->readAlike($pattern, $without), $release);
            $this->assertSame(self::MATCH_MESSAGE, self::refusal(static fn () => $solver->matchEquivalent($pattern, $without))?->getMessage(), $release);
            $this->assertSame(self::MESSAGE, self::refusal(static fn (): Dfa => $solver->compile($pattern))?->getMessage(), $release);
            $this->assertSame($pattern, (new Optimizer(self::parser($release)))->optimize($pattern)->optimized, $release);
        }

        foreach (['10.34', '10.39', '10.50'] as $release) {
            $this->assertTrue((new LanguageSolver(self::parser($release)))->matchEquivalent($pattern, $without)->isEquivalent, $release);
        }
    }

    /**
     * An empty group stops the compiler before it takes the letter: without
     * a target the engine may be one that takes it, and the group stays.
     */
    #[Test]
    public function test_the_empty_group_before_such_a_letter_stays_where_the_engine_may_be_any(): void
    {
        $this->assertSame([1, 1], [preg_match('/(?:)(?=ÿ)./iu', 'Ÿ'), preg_match('/(?=ÿ)./iu', 'Ÿ')], 'Oracle, from 10.34: 10.33 finds nothing for the second.');

        $modernized = static fn (?string $release): string => (null === $release ? RegexParser::create(['cache' => null]) : self::parser($release))->parse('/(?:)(?=ÿ)./iu')
            ->accept(new Modernizer(null === $release ? null : self::parser($release)->target()))
            ->accept(PatternPrinter::asWritten());
        foreach ([null, '10.32', '10.33'] as $release) {
            $this->assertSame('/(?:)(?=ÿ)./iu', $modernized($release), (string) $release);
        }
        foreach (['10.34', '10.39', '10.50'] as $release) {
            $this->assertSame('/(?=ÿ)./iu', $modernized($release), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, witness: string}>
     */
    public static function provideLettersWhoseFirstByteIsTaken(): iterable
    {
        yield 'the letter the match starts with' => ['pattern' => '/(?=ÿ)./iu', 'without' => '/ÿ/iu', 'witness' => 'Ÿ'];
        yield 'one of three bytes, its capital of two' => ['pattern' => '/(?=ⱥ)./iu', 'without' => '/ⱥ/iu', 'witness' => 'Ⱥ'];
        yield 'a class of the letter' => ['pattern' => '/(?=[ÿ])./iu', 'without' => '/ÿ/iu', 'witness' => 'Ÿ'];
        yield 'one the pattern never reads' => ['pattern' => '/(?=(?:x|é){0})(?:k)/iu', 'without' => '/k/iu', 'witness' => 'kb'];
    }

    /**
     * The two cases of a letter may start with one byte, and a character may
     * have one case: the first byte taken is then that of every match, on
     * PHP 7.3.33 (10.32) and 7.4.0 (10.33) too.
     */
    #[Test]
    #[DataProvider('provideCasesOfOneFirstByte')]
    public function test_a_character_past_ascii_whose_cases_start_with_one_byte_is_read_on_every_release(string $pattern, string $without, string $witness): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $witness), preg_match($without, $witness)], 'Oracle.');

        foreach (['10.32', '10.33', '10.34', '10.50'] as $release) {
            $this->assertTrue((new LanguageSolver(self::parser($release)))->matchEquivalent($pattern, $without)->isEquivalent, $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, witness: string}>
     */
    public static function provideCasesOfOneFirstByte(): iterable
    {
        yield 'two cases of one first byte' => ['pattern' => '/(?=é)./iu', 'without' => '/[éÉ]/u', 'witness' => 'É'];
        yield 'in another script' => ['pattern' => '/(?=ж)(?:.)+/iu', 'without' => '/[жЖ](?:.)*/u', 'witness' => 'Ж'];
        yield 'a sign' => ['pattern' => '/(?=€)./iu', 'without' => '/€/u', 'witness' => '€'];
        yield 'an ideogram' => ['pattern' => '/(?=中)./iu', 'without' => '/中/u', 'witness' => '中'];
    }

    /**
     * The refusal points at the lookahead whose character PCRE2 looks for.
     * Each row says which releases miss the witness: the engine running
     * here is held to it, and the lookahead is found for each target that
     * runs such a release, and only there.
     */
    #[Test]
    #[DataProvider('provideShapes')]
    public function test_the_lookahead_found_is_the_one_pcre2_looks_for(string $pattern, string $witness, string $missedBy, ?int $at): void
    {
        $running = PcreTarget::runtime()->pcreAtLeast('10.45');
        $missed = 'every release' === $missedBy || ('releases before 10.45' === $missedBy && !$running);
        $this->assertSame($missed ? 0 : 1, preg_match($pattern, $witness), $pattern);
        $this->assertSame($missed ? 0 : 1, preg_match('/(*NO_JIT)'.substr($pattern, 1), $witness), $pattern.', without the JIT.');
        $this->assertSame(1, preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $witness), $pattern.', every start tried.');

        $parser = RegexParser::create(['cache' => null]);
        foreach (['10.44' => 'nothing' !== $missedBy, '10.45' => 'every release' === $missedBy] as $release => $found) {
            $lookahead = AssertedFirstCharacter::lookahead($parser->parse($pattern), new PcreTarget(80400, $release));
            if (!$found) {
                $this->assertNull($lookahead, $pattern.' for PCRE2 '.$release);

                continue;
            }

            $this->assertInstanceOf(GroupNode::class, $lookahead, $pattern.' for PCRE2 '.$release);
            $this->assertSame(GroupType::LookaheadPositive, $lookahead->type);
            $this->assertSame($at, $lookahead->getStartPosition(), $pattern);
        }
    }

    /**
     * Sixteen times the alternatives take about sixteen times as long, where
     * comparing each with every one before it, or each character asserted
     * with every one required, took 256. The limit stands between the two, a
     * factor of four from each.
     */
    #[Test]
    #[DataProvider('provideLongLookaheads')]
    public function test_the_lookahead_is_found_in_time_linear_in_its_alternatives(string $flags, bool $distinct): void
    {
        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 200_000]);
        $find = static function (int $count) use ($parser, $flags, $distinct): \Closure {
            $alternatives = array_map(static fn (int $i): string => $distinct ? mb_chr(0x4E00 + $i, 'UTF-8') : 'ab', range(1, $count));
            $tree = $parser->parse('/(?='.implode('|', $alternatives).')x{0}'.($distinct ? implode('', $alternatives) : 'b').'/'.$flags);

            return static function () use ($tree): void {
                AssertedFirstCharacter::lookahead($tree, new PcreTarget(80500, '10.50'));
            };
        };

        $seconds = CpuClock::leastInTurn(['short' => $find(250), 'long' => $find(4000)]);
        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.2f ms for 250 alternatives, %.2f ms for 4,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
    }

    /**
     * What a group holds is read once, however deep it stands: neither
     * whether the groups can be taken out, nor what follows an item repeated
     * no time, is read again at each level.
     */
    #[Test]
    #[DataProvider('provideNestsOfGroups')]
    public function test_a_nest_of_groups_is_read_in_time_linear_in_its_depth(string $open, int $alternatives): void
    {
        $parser = RegexParser::create(['cache' => null, 'max_pattern_length' => 200_000]);
        $nest = static fn (int $depth): string => '/(?='.implode('|', array_fill(0, $alternatives, str_repeat($open, $depth).'a'.str_repeat(')', $depth))).')b?c/';
        $this->assertSame([0, 0], [preg_match($nest(240), 'ac'), preg_match($nest(15), 'ac')], 'PCRE2 compiles both.');
        $find = static function (int $depth) use ($parser, $nest): \Closure {
            $tree = $parser->parse($nest($depth));

            return static function () use ($tree): void {
                AssertedFirstCharacter::lookahead($tree, new PcreTarget(80500, '10.50'), withRemovals: true);
            };
        };

        $seconds = CpuClock::leastInTurn(['shallow' => $find(15), 'deep' => $find(240)]);
        $this->assertLessThan(64 * $seconds['shallow'], $seconds['deep'], \sprintf('%.2f ms for 15 groups, %.2f ms for 240.', 1e3 * $seconds['shallow'], 1e3 * $seconds['deep']));
    }

    /**
     * @return iterable<string, array{open: string, alternatives: int}>
     */
    public static function provideNestsOfGroups(): iterable
    {
        yield 'groups' => ['open' => '(?:', 'alternatives' => 16];
        yield 'groups, an item repeated no time before each' => ['open' => '(?:x|a){0}(?:', 'alternatives' => 8];
        yield 'empty groups before each' => ['open' => '(?:)(?:', 'alternatives' => 16];
    }

    /**
     * @return iterable<string, array{flags: string, distinct: bool}>
     */
    public static function provideLongLookaheads(): iterable
    {
        yield 'alternatives on one letter, under i' => ['flags' => 'i', 'distinct' => false];
        yield 'alternatives on a character each, required again, under u' => ['flags' => 'u', 'distinct' => true];
    }

    /**
     * A "\K" in the lookahead leaves PCRE2 no character to look for: up to
     * PHP 8.4 the engine finds the witness, and no lookahead is found for
     * a PHP 8.4 target. PHP 8.5 compiles without
     * PCRE2_EXTRA_ALLOW_LOOKAROUND_BSK and refuses the pattern.
     */
    #[Test]
    public function test_a_keep_in_the_lookahead_leaves_pcre2_no_character_to_look_for(): void
    {
        $pattern = '/(?=\Ka)b?a/';
        if (\PHP_VERSION_ID >= PhpVersionGates::NO_KEEP_IN_LOOKAROUND) {
            $this->assertFalse(@preg_match($pattern, 'a'), $pattern.' is refused from PHP 8.5.');
        } else {
            $this->assertSame(1, preg_match($pattern, 'a'), $pattern);
            $this->assertSame(1, preg_match('/(*NO_JIT)'.substr($pattern, 1), 'a'), $pattern.', without the JIT.');
        }

        $parser = RegexParser::create(['cache' => null]);
        foreach (['10.44', '10.45'] as $release) {
            $this->assertNull(AssertedFirstCharacter::lookahead($parser->parse($pattern), new PcreTarget(80400, $release)), $pattern.' for PCRE2 '.$release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, missedBy: string, at: int|null}>
     */
    public static function provideShapes(): iterable
    {
        yield 'a letter' => ['pattern' => '/(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'the other case' => ['pattern' => '/(?=a)b?A/i', 'witness' => 'a', 'missedBy' => 'every release', 'at' => 0];
        yield 'in a capturing group' => ['pattern' => '/((?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 1];
        yield 'in an atomic group' => ['pattern' => '/(?>(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'in a script run' => ['pattern' => '/(*sr:(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 5];
        yield 'in a branch reset group' => ['pattern' => '/(?|(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'in a group counted once' => ['pattern' => '/(?:(?=a)){1}b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'a repeated lookahead' => ['pattern' => '/(?=a){2}b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a lookahead in the lookahead' => ['pattern' => '/(?=(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a non-atomic lookahead' => ['pattern' => '/(*napla:a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a control character' => ['pattern' => '/(?=\cA)b?\cA/', 'witness' => "\x01", 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'after a mark' => ['pattern' => '/(*MARK:m)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 9];
        yield 'after a start option' => ['pattern' => '/(*UTF)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 6];
        yield 'after a callout' => ['pattern' => '/(?C1)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 5];
        yield 'after a comment' => ['pattern' => '/(?#c)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 5];
        yield 'after a DEFINE' => ['pattern' => '/(?(DEFINE)x)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 12];
        yield 'after a version condition' => ['pattern' => '/(?(VERSION>=99)x)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 17];
        yield 'after a group repeated no time' => ['pattern' => '/(?:x){0}(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 8];
        yield 'after a limit' => ['pattern' => '/(*LIMIT_MATCH=100)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 18];
        yield 'after a commitment with a name' => ['pattern' => '/(*COMMIT:c)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 11];
        yield 'after a pruning with a name' => ['pattern' => '/(*PRUNE:p)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 10];
        yield 'after a skip with a name' => ['pattern' => '/(*SKIP:s)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 9];
        yield 'after a then with a name' => ['pattern' => '/(*THEN:t)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 9];
        yield 'after a word boundary not' => ['pattern' => '/\B(?=a)b?a/', 'witness' => 'ba', 'missedBy' => 'releases before 10.45', 'at' => 2];
        yield 'after a lookbehind of nothing' => ['pattern' => '/(?<=)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 5];
        yield 'after a non-atomic lookbehind' => ['pattern' => '/(*naplb:)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 9];
        yield 'after a DEFINE repeated' => ['pattern' => '/(?(DEFINE)x)?(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 13];
        yield 'after a lookahead repeated no time' => ['pattern' => '/(?=x){0}(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 8];
        yield 'after an empty option setting' => ['pattern' => '/(?)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'in an atomic script run' => ['pattern' => '/(*asr:(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 6];
        yield 'in a capturing group repeated' => ['pattern' => '/((?=a))+b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 1];
        yield 'in a group repeated once or twice' => ['pattern' => '/(?:(?=a)){1,2}b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'in alternatives that agree' => ['pattern' => '/(?:(?=a)|(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'in alternatives that agree, one going on' => ['pattern' => '/(?:(?=a)a|(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 3];
        yield 'the first of two lookaheads' => ['pattern' => '/(?=a)(?=b?)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'an option setting in the lookahead' => ['pattern' => '/(?=(?i)a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'alternatives of the lookahead that agree on more' => ['pattern' => '/(?=ab|ac)b?a/', 'witness' => 'ab', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a repeat in the lookahead before more' => ['pattern' => '/(?=a+b)b?a/', 'witness' => 'ab', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a repeat of one or two in the lookahead' => ['pattern' => '/(?=a{1,2})b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a group repeated in the lookahead' => ['pattern' => '/(?=(?:a)+)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a negative lookahead in the lookahead' => ['pattern' => '/(?=(?!b)a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a word boundary in the lookahead' => ['pattern' => '/(?=\ba)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a mark in the lookahead' => ['pattern' => '/(?=(*MARK:m)a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a callout in the lookahead' => ['pattern' => '/(?=(?C1)a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a comment in the lookahead' => ['pattern' => '/(?=(?#c)a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'groups in the lookahead' => ['pattern' => '/(?=(?>a)|(a)|(?|a)|(*sr:a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'an escape in a class in the lookahead' => ['pattern' => '/(?=[\x61])b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'after a word boundary' => ['pattern' => '/\b(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 2];
        yield 'after a negative lookbehind' => ['pattern' => '/(?<!x)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 6];
        yield 'after a limit of depth' => ['pattern' => '/(*LIMIT_DEPTH=10)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 17];
        yield 'in an option group' => ['pattern' => '/(?i:(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 4];
        yield 'in an option group of alternatives that agree' => ['pattern' => '/(?i:(?=a)|(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 4];
        yield 'in a named group' => ['pattern' => '/(?<n>(?=a))b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 5];
        yield 'a group repeated no time in the lookahead' => ['pattern' => '/(?=(?:x){0}a)b?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a group repeated no time in lookaheads past an optional character' => ['pattern' => '/b?(?:(?=(?:x|y){0}a)|(?=(?:x|y){0})).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a group repeated no time the lookahead opens on' => ['pattern' => '/(?=(?:x|y){0}a).?/', 'witness' => 'a', 'missedBy' => 'every release', 'at' => 0];
        yield 'a possessive repeat of no copies the lookahead opens on' => ['pattern' => '/(?=(?:x|y){0,0}+a).?/', 'witness' => 'a', 'missedBy' => 'every release', 'at' => 0];
        yield 'a second alternative on the character asserted, in its case alone' => ['pattern' => '/(?=(?:x|A){0}[aA]).?/', 'witness' => 'a', 'missedBy' => 'every release', 'at' => 0];
        yield 'a group of one alternative repeated no time in the lookahead' => ['pattern' => '/(?=(?:xy){0}a).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an alternation inside one repeated no time in the lookahead' => ['pattern' => '/(?=(?:(?:x|y)z){0}a).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a second alternative that reads nothing' => ['pattern' => '/(?=(?:x||y){0}a).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a second alternative on two characters' => ['pattern' => '/(?=(?:x|[yz]){0}a).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an item before the group repeated no time' => ['pattern' => '/(?=b?(?:x|y){0}a).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a second alternative on the character asserted' => ['pattern' => '/(?=(?:x|a){0}a).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a line start before the lookahead under m' => ['pattern' => '/^(?=(?:x|y){0}a).?/m', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an alternative of the lookahead on another character' => ['pattern' => '/(?=(?:x|y){0}a|z).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a group repeated no time in a negative lookahead' => ['pattern' => '/(?!(?:x|y){0}b).?/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character of the pattern after the lookahead' => ['pattern' => '/(?=(?:x|y){0}a)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'the second character of the lookahead' => ['pattern' => '/(?=ba)b?a/', 'witness' => 'ba', 'missedBy' => 'nothing', 'at' => null];
        yield 'an accepting verb in a DEFINE, the other case' => ['pattern' => '/(?(DEFINE)(*ACCEPT))(?=a)b?A/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an accepting verb repeated no time, the other case' => ['pattern' => '/(?:(*ACCEPT)){0}(?=a)b?A/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a caret before the lookahead' => ['pattern' => '/^(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield '\A before the lookahead' => ['pattern' => '/\A(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield '\G before the lookahead' => ['pattern' => '/\G(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield '\K before the lookahead' => ['pattern' => '/\K(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an empty group before the lookahead' => ['pattern' => '/(?:)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a commitment before the lookahead' => ['pattern' => '/(*COMMIT)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a skip before the lookahead' => ['pattern' => '/(*SKIP)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a conditional before the lookahead' => ['pattern' => '/(?(?=x)x)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an optional lookahead before the lookahead' => ['pattern' => '/(?=x)?(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an optional group of the lookahead' => ['pattern' => '/(?:(?=a))?b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an alternative of the pattern on a character' => ['pattern' => '/(?=a)b?a|xa/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'alternatives of the pattern on other lookaheads' => ['pattern' => '/(?=a)b?a|(?=b)c?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'alternatives of the lookahead that disagree' => ['pattern' => '/(?=a|b)x?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'alternatives of a group in the lookahead that disagree' => ['pattern' => '/(?=(?:a|b))b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a lookahead that may match nothing first' => ['pattern' => '/(?=b?a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a lookahead that may skip its group first' => ['pattern' => '/(?=(?:x)?a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character that may be skipped in the lookahead' => ['pattern' => '/(?=a?)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a caret in the lookahead' => ['pattern' => '/(?=^a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an empty group in the lookahead' => ['pattern' => '/(?=(?:)a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a then without a name in the lookahead' => ['pattern' => '/(?=(*THEN)a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a lookahead first in an alternative of the lookahead' => ['pattern' => '/(?=(?=b)a|a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an alternative of a group on a character' => ['pattern' => '/(?:(?=a)|a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a dot in the lookahead' => ['pattern' => '/(?=.a)b?a/', 'witness' => 'aa', 'missedBy' => 'nothing', 'at' => null];
        yield 'an accepting verb after the character' => ['pattern' => '/(?=a)b?a(*ACCEPT)/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an accepting verb before the character' => ['pattern' => '/(?=a)(*ACCEPT:x)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an accepting verb in the lookahead, the other case' => ['pattern' => '/(?=a(*ACCEPT))b?A/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an accepting verb after the other case' => ['pattern' => '/(?=a)b?A(*ACCEPT)/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a lookahead on a dot' => ['pattern' => '/(?=.)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a lookahead on a negated class' => ['pattern' => '/(?=[^b])b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a lookahead on a class of three' => ['pattern' => '/(?=[a-c])b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character outside a lookahead' => ['pattern' => '/(?:a)(?=a)/', 'witness' => 'aa', 'missedBy' => 'nothing', 'at' => null];
        yield 'another letter in the other case' => ['pattern' => '/(?=a)b?B?a/i', 'witness' => 'ba', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a character past ASCII caseful under u' => ['pattern' => '/(?=é)b?é/u', 'witness' => 'é', 'missedBy' => 'nothing', 'at' => null];
        yield 'the Kelvin sign, "k" required in any case under u' => ['pattern' => '/(?=\x{212A})b?(?i:k)/u', 'witness' => "\u{212A}", 'missedBy' => 'nothing', 'at' => null];
        yield 'the long s, "s" required in any case under u' => ['pattern' => '/(?=\x{17F})b?s/iu', 'witness' => "\u{17F}", 'missedBy' => 'nothing', 'at' => null];
        yield 'no start optimisation' => ['pattern' => '/(*NO_START_OPT)(?=a)b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'the character once' => ['pattern' => '/(?=a)b?\w/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'symbols 0x20 apart' => ['pattern' => '/(?=@)b?`?@/', 'witness' => '@', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a class of two letters required' => ['pattern' => '/(?=a)[ab]/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a class of two letters in the lookahead' => ['pattern' => '/(?=[a-b])b?a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after a caret' => ['pattern' => '/^(?=(?>a+)-)a+-$/', 'witness' => 'aa-', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after a group of lookaheads' => ['pattern' => '/(?:(?=a{99})){100}a{99}/', 'witness' => str_repeat('a', 99), 'missedBy' => 'nothing', 'at' => null];
        yield 'a class of two letters repeated with a lookahead' => ['pattern' => '/^(?:(?=.*b)[ab]){1,40}$/u', 'witness' => 'abab', 'missedBy' => 'nothing', 'at' => null];
        yield 'alternatives that require other characters' => ['pattern' => '/^(?:(?=.*a)x|(?=.*b)y){1,12}[ab]{2}$/su', 'witness' => 'yxab', 'missedBy' => 'nothing', 'at' => null];
        yield 'the character in one alternative only' => ['pattern' => '/(?=a)b?(?:a|b)/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an alternative without a lookahead' => ['pattern' => '/(?:(?=a)b?a|x)/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'the character optional' => ['pattern' => '/(?=a)b?a?c/', 'witness' => 'ac', 'missedBy' => 'nothing', 'at' => null];
        yield 'the character first after a caret' => ['pattern' => '/^(?=a)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after mixed alternatives' => ['pattern' => '/(?=A|[Aa])a/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'mixed alternatives' => ['pattern' => '/(?=A|[Aa])/', 'witness' => 'a', 'missedBy' => 'every release', 'at' => 0];
        yield 'the character in every alternative' => ['pattern' => '/(?=a)b?(?:a|ab)/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'the character in every alternative, later in one' => ['pattern' => '/(?=a)b?(?:ba|a)/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'the character in a repeated group' => ['pattern' => '/(?=a)(?:b?a){1,2}/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'the character in both branches of a conditional' => ['pattern' => '/(?=a)(?(?=x)xa|a)/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a caret under an option setting' => ['pattern' => '/(?m)(?=b)^b/', 'witness' => "a\nb", 'missedBy' => 'releases before 10.45', 'at' => 4];
        yield 'the character a lookahead requires in another alternative' => ['pattern' => '/(?=a)b?(?:(?=xa)|a)/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'the character a lookahead requires in another alternative, after one' => ['pattern' => '/(?=a)b?(?:(?=xa)x|a)/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'the character a lookahead requires in another alternative, by an escape' => ['pattern' => '/(?=a)(?:(?=\na)|\x61)(?<!b)/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a character of its own read first' => ['pattern' => '/(?=A)a/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after \K' => ['pattern' => '/(?=a)\Ka/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after what sets none' => ['pattern' => '/(?=a)(?#c)(?!x)\b(*MARK:m)(?C1)(?i)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after lookbehinds' => ['pattern' => '/(?=a)(?<!x)(?<=)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after a limit' => ['pattern' => '/(*LIMIT_MATCH=9)(?=a)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first after a commitment' => ['pattern' => '/(?=a)(*COMMIT)a/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character repeated read first' => ['pattern' => '/(?=a)a{1,2}/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'an escape read first' => ['pattern' => '/(?=a)\x61/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'the last ASCII character read first' => ['pattern' => '/(?=\x7F)\x7F/', 'witness' => "\x7F", 'missedBy' => 'nothing', 'at' => null];
        yield 'a character that may be skipped first' => ['pattern' => '/(?=a)a?a/', 'witness' => 'a', 'missedBy' => 'releases before 10.45', 'at' => 0];
        yield 'a character read first in a group' => ['pattern' => '/(?i:(?=A)a(?s:.)*)/', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first in a capturing group' => ['pattern' => '/((?=A)a)/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first in an atomic group' => ['pattern' => '/(?>(?=A)a)/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a character read first in a repeated group' => ['pattern' => '/(?:(?=A)a)+/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'a byte past ASCII read first' => ['pattern' => '/(?=\xE9)\xE9/i', 'witness' => "\xE9", 'missedBy' => 'nothing', 'at' => null];
        yield 'k read first, bytes' => ['pattern' => '/(?=K)k/i', 'witness' => 'k', 'missedBy' => 'nothing', 'at' => null];
        yield 'the character twice in the lookahead' => ['pattern' => '/(?=aa)/', 'witness' => 'aa', 'missedBy' => 'nothing', 'at' => null];
        yield 'the other case in a later lookahead' => ['pattern' => '/(?=a)b?(?=A)/i', 'witness' => 'a', 'missedBy' => 'nothing', 'at' => null];
        yield 'characters the lookahead requires' => ['pattern' => '/(?={{!)(.*)(}})/sU', 'witness' => '{{!x}}', 'missedBy' => 'nothing', 'at' => null];
    }

    /**
     * The character required is not read, a class of two characters may be
     * one PCRE2 compiles to a character, and a lookahead counts wherever a
     * match may start, past what may match nothing, whatever the other
     * alternatives start with: a lookahead is found on more than PCRE2
     * looks for amiss. Without UTF a byte past ASCII may be
     * the other case of another, or of "i" and "I" under Turkish tables,
     * which the C tables these rows run under do not pair: the engine finds
     * what it finds once every start is tried, and the lookahead is found
     * all the same.
     */
    #[Test]
    #[DataProvider('provideLookaheadsFoundWider')]
    public function test_a_lookahead_is_found_wider_than_pcre2_looks_for_it_amiss(string $pattern, string $witness, string $release): void
    {
        // Before 10.45 the engine misses this one: it is refused there for
        // what it is, and read wider from 10.45.
        $this->requiresPcre2For($pattern, ['10.45' => ['/(?=a)b?[aA]/', '/(?=(?[ [Aa] ]))b?(?i:A)/', '/(?=(?[ [\w] & [ab] ]))b?(?i:A)/', '/(?=(?[ [[:alpha:]] & [ab] ]))b?(?i:A)/', '/(?=(?[ [aé] ]))b?(?i:A)/u', '/(*UCP)(?=(?[ [\xE9\xEA] ]))b?(?i:\xC9)/', '/(?=A|(?[ [Aa] ]))/']]);

        $found = preg_match('/(*NO_START_OPT)'.substr($pattern, 1), $witness);
        $this->assertSame($found, preg_match($pattern, $witness), $pattern);
        $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), $witness), $pattern.', without the JIT.');

        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $this->assertInstanceOf(GroupNode::class, AssertedFirstCharacter::lookahead($regex, new PcreTarget(80400, $release)), $pattern.' for PCRE2 '.$release);
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, release: string}>
     */
    public static function provideLookaheadsFoundWider(): iterable
    {
        yield 'a class of a character and its other case' => ['pattern' => '/(?=a)b?[aA]/', 'witness' => 'a', 'release' => '10.45'];
        yield 'the letter, then itself caseless in a group' => ['pattern' => '/(?=A|(?i:A))/', 'witness' => 'a', 'release' => '10.45'];
        yield 'two bytes past ASCII' => ['pattern' => '/(?=\xE9)b?\xC9/', 'witness' => "\xE9", 'release' => '10.45'];
        yield 'a byte past ASCII and i' => ['pattern' => '/(?=\xDD)b?i/', 'witness' => "\xDDi", 'release' => '10.45'];
        yield 'I and a byte past ASCII' => ['pattern' => '/(?=I)b?\xFD/', 'witness' => "I\xFD", 'release' => '10.45'];
        yield 'a byte past ASCII read first under (*UCP)' => ['pattern' => '/(*UCP)(?=\xC9)\xE9/i', 'witness' => "\xE9", 'release' => '10.45'];
        yield 'an extended class of a letter in both cases' => ['pattern' => '/(?=(?[ [Aa] ]))b?(?i:A)/', 'witness' => 'a', 'release' => '10.45'];
        yield 'an extended class a type of the tables may fill' => ['pattern' => '/(?=(?[ [\w] & [ab] ]))b?(?i:A)/', 'witness' => 'a', 'release' => '10.45'];
        yield 'an extended class a POSIX class of the tables may fill' => ['pattern' => '/(?=(?[ [[:alpha:]] & [ab] ]))b?(?i:A)/', 'witness' => 'a', 'release' => '10.45'];
        yield 'an extended class of a character past ASCII and one in it, under u' => ['pattern' => '/(?=(?[ [aé] ]))b?(?i:A)/u', 'witness' => 'a', 'release' => '10.45'];
        yield 'an extended class of two bytes past ASCII' => ['pattern' => '/(*UCP)(?=(?[ [\xE9\xEA] ]))b?(?i:\xC9)/', 'witness' => "\xE9", 'release' => '10.45'];
        yield 'k read first under u' => ['pattern' => '/(?=k)k/iu', 'witness' => 'k', 'release' => '10.44'];
        yield 's read first under (*UCP)' => ['pattern' => '/(*UCP)(?=s)s/', 'witness' => 's', 'release' => '10.44'];
        yield 'i read first under u' => ['pattern' => '/(?=i)i/u', 'witness' => 'i', 'release' => '10.44'];
        yield 'alternatives that read a character first' => ['pattern' => '/(?=a)a|(?=a)a/', 'witness' => 'a', 'release' => '10.44'];
        yield 'after a version condition that holds' => ['pattern' => '/(?(VERSION>=10)x)(?=a)b?a/', 'witness' => 'xa', 'release' => '10.44'];
        yield 'after a version condition with two branches' => ['pattern' => '/(?(VERSION>=99)x|)(?=a)b?a/', 'witness' => 'a', 'release' => '10.44'];
        yield 'a lookahead in a group repeated that may match nothing' => ['pattern' => '/(?:(?=a))+b?a/', 'witness' => 'a', 'release' => '10.44'];
        yield 'the character repeated in the lookahead' => ['pattern' => '/(?=a{2})b?a/', 'witness' => 'aa', 'release' => '10.44'];
    }

    private static function parser(string $release): RegexParser
    {
        return RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $release]);
    }

    /**
     * Whether the automaton accepts the subject, read as bytes, or as code
     * points under UTF.
     */
    private static function accepts(Dfa $dfa, string $subject, bool $unicode = false): bool
    {
        $state = $dfa->startState;
        foreach ($unicode ? mb_str_split($subject, 1, 'UTF-8') : ('' === $subject ? [] : str_split($subject)) as $character) {
            $next = $dfa->getState($state)->transitionFor($unicode ? mb_ord($character, 'UTF-8') : \ord($character));
            if (null === $next) {
                return false;
            }
            $state = $next;
        }

        return $dfa->getState($state)->isAccepting;
    }

    /**
     * @param list<string> $letters
     *
     * @return list<string>
     */
    private static function subjects(array $letters, int $length): array
    {
        $subjects = [''];
        $last = [''];
        for ($size = 1; $size <= $length; $size++) {
            $next = [];
            foreach ($last as $prefix) {
                foreach ($letters as $letter) {
                    $next[] = $prefix.$letter;
                }
            }
            $subjects = [...$subjects, ...$next];
            $last = $next;
        }

        return $subjects;
    }

    /**
     * The refusal the call ends on, or null where it ends on none.
     *
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call): ?ComplexityException
    {
        try {
            $call();
        } catch (ComplexityException $refusal) {
            return $refusal;
        }

        return null;
    }
}
