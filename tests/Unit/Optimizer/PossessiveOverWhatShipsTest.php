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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteCheck;
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The check of a rewrite compares two patterns that hold a lookaround that
 * captures as the match solver builds them: a possessive quantifier written
 * beside another rewrite, as a class for an alternation, is refused with it,
 * though each is proven alone. Under the possessive option the rewrite is
 * then made without the possessive step, and the possessive quantifiers are
 * offered again over what ships: there nothing else stands between the two
 * patterns, and each quantifier that gives nothing back is proven.
 *
 * Each asks for PCRE2 10.50: for an older release, a pattern its JIT may
 * misread stays as written.
 */
final class PossessiveOverWhatShipsTest extends TestCase
{
    use PcreGates;

    /**
     * The characters of the subjects each rewrite is run on, every string
     * of them up to four long.
     */
    private const ALPHABET = ['a', 'b', 'c', 'x', '1'];

    private const SUBJECTS = ['xabc', 'xbabac', 'xaabxabc', 'ab', "ab\n", "a\nb", 'aab', 'abab', '1,11;', '11,11,11;x', '1,1;', "12;\n", '1,11', 'xb', 'xxb', 'xxbb', 'abcabc', 'xacxbc', 'aacbcc', 'xc-ab', 'xcd-aab', 'xcd-a', 'c-', 'cd-', 'xcd-', 'cd'];

    /**
     * @param list<RewriteKind> $kinds
     */
    #[Test]
    #[DataProvider('providePossessivesRefusedBesideAnotherRewrite')]
    #[DataProvider('providePossessivesProvenBesideAnotherRewrite')]
    public function test_a_possessive_ships_beside_another_rewrite_or_over_what_ships(string $pattern, string $shipsWithout, string $optimized, array $kinds, string $subject, bool $inOneStep): void
    {
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls($pattern, $read), self::calls($optimized, $read), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($read, true)));
            $this->assertSame(self::calls(PcreInterpreter::pattern($pattern), $read), self::calls(PcreInterpreter::pattern($optimized), $read), \sprintf('Oracle: %s and %s differ on %s without the JIT.', $pattern, $optimized, var_export($read, true)));
        }

        if (self::runsTheJit()) {
            $written = JitInAFreshProcess::matches($pattern, $subject);
            $this->assertIsArray($written);
            $this->assertNotSame([], $written, \sprintf('Oracle: %s finds nothing in "%s" with the JIT.', $pattern, $subject));
            $this->assertSame($written, JitInAFreshProcess::matches($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s" with the JIT.', $pattern, $optimized, $subject));
        }

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.50']);
        $optimizer = new Optimizer($parser);
        $check = new RewriteCheck(new LanguageSolver($parser));

        $this->assertSame($shipsWithout, $optimizer->optimize($pattern)->optimized, 'Without the possessive option.');
        $this->assertSame($inOneStep, $check->verify($pattern, $optimized), 'Whether the possessive quantifier is proven written beside the other rewrite.');
        $this->assertTrue($check->verify($shipsWithout, $optimized), 'Over what ships, it is.');

        $result = $optimizer->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($pattern, $result->original);
        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($kinds, $result->kinds);
        $this->assertSame(array_map(static fn (RewriteKind $kind): string => $kind->message(), $kinds), $result->changes);
        $this->assertTrue($result->proven);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shipsWithout: string, optimized: string, kinds: list<RewriteKind>, subject: string, inOneStep: bool}>
     */
    public static function providePossessivesRefusedBesideAnotherRewrite(): iterable
    {
        $class = [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::Possessive];

        yield 'after a lookahead that captures' => ['pattern' => '/(?=(x))x(?:a|b)+c/', 'shipsWithout' => '/(?=(x))x[ab]+c/', 'optimized' => '/(?=(x))x[ab]++c/', 'kinds' => $class, 'subject' => 'xabc', 'inOneStep' => false];
        yield 'after a lookahead that captures, an m nothing reads' => ['pattern' => '/(?=(x))x(?:a|b)+c/m', 'shipsWithout' => '/(?=(x))x[ab]+c/', 'optimized' => '/(?=(x))x[ab]++c/', 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::UnusedFlag, RewriteKind::Possessive], 'subject' => 'xabc', 'inOneStep' => false];
        yield 'after a lookbehind that captures' => ['pattern' => '/(?<=(x))(?:a|b)+c/', 'shipsWithout' => '/(?<=(x))[ab]+c/', 'optimized' => '/(?<=(x))[ab]++c/', 'kinds' => $class, 'subject' => 'xabc', 'inOneStep' => false];
        // Each step takes a group out, "(?:a|b)" then "(?:de)", and the
        // rewrite names the kind once.
        yield 'a kind made in both steps' => ['pattern' => '/(?=(x))x(?:a|b)+c(?:de){1}/', 'shipsWithout' => '/(?=(x))x[ab]+cde/', 'optimized' => '/(?=(x))x[ab]++cde/', 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::CountOfOne, RewriteKind::Possessive], 'subject' => 'xabcde', 'inOneStep' => false];
    }

    /**
     * @return iterable<string, array{pattern: string, shipsWithout: string, optimized: string, kinds: list<RewriteKind>, subject: string, inOneStep: bool}>
     */
    public static function providePossessivesProvenBesideAnotherRewrite(): iterable
    {
        $class = [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::Possessive];

        yield 'a class for an alternation, after a lookahead' => ['pattern' => '/(?=x)x(?:a|b)+c/', 'shipsWithout' => '/(?=x)x[ab]+c/', 'optimized' => '/(?=x)x[ab]++c/', 'kinds' => $class, 'subject' => 'xabc', 'inOneStep' => true];
        yield 'after a non-atomic lookahead' => ['pattern' => '/(*napla:x)x(?:a|b)+c/', 'shipsWithout' => '/(*napla:x)x[ab]+c/', 'optimized' => '/(*napla:x)x[ab]++c/', 'kinds' => $class, 'subject' => 'xabc', 'inOneStep' => true];
        yield 'after a negative lookahead' => ['pattern' => '/(?!c)(?:a|b)+c/', 'shipsWithout' => '/(?!c)[ab]+c/', 'optimized' => '/(?!c)[ab]++c/', 'kinds' => $class, 'subject' => 'abc', 'inOneStep' => true];
        yield 'after a lookbehind' => ['pattern' => '/(?<=x)(?:a|b)+c/', 'shipsWithout' => '/(?<=x)[ab]+c/', 'optimized' => '/(?<=x)[ab]++c/', 'kinds' => $class, 'subject' => 'xabc', 'inOneStep' => true];
        yield 'after a negative lookbehind' => ['pattern' => '/(?<!x)(?:a|b)+c/', 'shipsWithout' => '/(?<!x)[ab]+c/', 'optimized' => '/(?<!x)[ab]++c/', 'kinds' => $class, 'subject' => 'xabc', 'inOneStep' => true];
        yield 'before a lookahead' => ['pattern' => '/(?:a|b)+(?=c)/', 'shipsWithout' => '/[ab]+(?=c)/', 'optimized' => '/[ab]++(?=c)/', 'kinds' => $class, 'subject' => 'abc', 'inOneStep' => true];
        yield 'in a lookahead' => ['pattern' => '/(?=(?:a|b)+c)[ab]/', 'shipsWithout' => '/(?=[ab]+c)[ab]/', 'optimized' => '/(?=[ab]++c)[ab]/', 'kinds' => $class, 'subject' => 'abc', 'inOneStep' => true];
        yield 'an m nothing reads' => ['pattern' => '/a+b/m', 'shipsWithout' => '/a+b/', 'optimized' => '/a++b/', 'kinds' => [RewriteKind::Possessive, RewriteKind::UnusedFlag], 'subject' => 'aab', 'inOneStep' => true];
        yield 'an m and an s nothing reads' => ['pattern' => '/a+b/ms', 'shipsWithout' => '/a+b/', 'optimized' => '/a++b/', 'kinds' => [RewriteKind::Possessive, RewriteKind::UnusedFlag], 'subject' => 'aab', 'inOneStep' => true];
        yield 'an m nothing reads, after a lookahead' => ['pattern' => '/(?=x)xa+b/m', 'shipsWithout' => '/(?=x)xa+b/', 'optimized' => '/(?=x)xa++b/', 'kinds' => [RewriteKind::Possessive, RewriteKind::UnusedFlag], 'subject' => 'xaab', 'inOneStep' => true];
        yield 'an m nothing reads, a class written as a shorthand and a repeated group' => ['pattern' => '/[0-9]+(?:,\d\d)*;/m', 'shipsWithout' => '/\d+(?:,\d\d)*;/', 'optimized' => '/\d++(?:,\d\d)*+;/', 'kinds' => [RewriteKind::Digits, RewriteKind::Possessive, RewriteKind::UnusedFlag], 'subject' => '1,11;', 'inOneStep' => true];
        yield 'an m an anchor reads' => ['pattern' => '/^[0-9]+x/m', 'shipsWithout' => '/^\d+x/m', 'optimized' => '/^\d++x/m', 'kinds' => [RewriteKind::Digits, RewriteKind::Possessive], 'subject' => '1x', 'inOneStep' => true];
        yield 'an m nothing reads, an alternative written twice' => ['pattern' => '/(?:a?|a?)xb+/m', 'shipsWithout' => '/a?xb+/', 'optimized' => '/a?xb++/', 'kinds' => [RewriteKind::DuplicateAlternative, RewriteKind::GroupRemoved, RewriteKind::Possessive, RewriteKind::UnusedFlag], 'subject' => 'xxbb', 'inOneStep' => true];
        yield 'an s only a dot taken out read, and an m' => ['pattern' => '/.{0}(?:a?|a?)xb+/sm', 'shipsWithout' => '/a?xb+/', 'optimized' => '/a?xb++/', 'kinds' => [RewriteKind::RepeatOfZero, RewriteKind::DuplicateAlternative, RewriteKind::GroupRemoved, RewriteKind::Possessive, RewriteKind::UnusedFlag], 'subject' => 'xxbb', 'inOneStep' => true];
        yield 'after a word boundary' => ['pattern' => '/\b(?:a|b)+c/', 'shipsWithout' => '/\b[ab]+c/', 'optimized' => '/\b[ab]++c/', 'kinds' => $class, 'subject' => 'abc', 'inOneStep' => true];
        yield 'after a word boundary, nothing else rewritten' => ['pattern' => '/\ba+b/', 'shipsWithout' => '/\ba+b/', 'optimized' => '/\ba++b/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'aab', 'inOneStep' => true];
        yield 'two repetitions, the one that gives back left greedy' => ['pattern' => '/(?=x)x+(?:a|b)+b(?:a|c)+x/', 'shipsWithout' => '/(?=x)x+[ab]+b[ac]+x/', 'optimized' => '/(?=x)x++[ab]+b[ac]++x/', 'kinds' => $class, 'subject' => 'xabcx', 'inOneStep' => true];
    }

    /**
     * Offered again over what ships, a possessive quantifier goes through
     * the check it went through beside the other rewrite: one that gives
     * back is not offered, and one the check cannot prove leaves what
     * ships as it is.
     */
    #[Test]
    #[DataProvider('providePossessivesNotMadeOverWhatShips')]
    public function test_a_possessive_that_gives_back_or_is_not_proven_is_not_made_over_what_ships(string $pattern, string $optimized, string $possessive, ?string $witness): void
    {
        if (null !== $witness) {
            $this->assertNotSame(self::calls($pattern, $witness), self::calls($possessive, $witness), \sprintf('Oracle: %s and %s match alike on "%s".', $pattern, $possessive, $witness));
            $this->assertNotSame(self::calls(PcreInterpreter::pattern($pattern), $witness), self::calls(PcreInterpreter::pattern($possessive), $witness), \sprintf('Oracle: %s and %s match alike on "%s" without the JIT.', $pattern, $possessive, $witness));
        }

        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls($pattern, $read), self::calls($optimized, $read), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($read, true)));
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50']));
        $result = $optimizer->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertNotContains(RewriteKind::Possessive, $result->kinds);
        $this->assertSame($optimizer->optimize($pattern)->kinds, $result->kinds, 'The rewrite is the one made without the possessive option.');
        $this->assertTrue($result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, possessive: string, witness: string|null}>
     */
    public static function providePossessivesNotMadeOverWhatShips(): iterable
    {
        yield 'a repetition that gives back to what follows it' => ['pattern' => '/(?=x)x(?:a|b)+b/', 'optimized' => '/(?=x)x[ab]+b/', 'possessive' => '/(?=x)x[ab]++b/', 'witness' => 'xab'];
        yield 'a repetition before a negative lookahead that ends the pattern' => ['pattern' => '/(?:a|b)+(?!c)/m', 'optimized' => '/[ab]+(?!c)/', 'possessive' => '/[ab]++(?!c)/', 'witness' => 'abc'];
        yield 'a repetition before a lookbehind that ends the pattern' => ['pattern' => '/x(?:a|b)+(?<=a)/', 'optimized' => '/x[ab]+(?<=a)/', 'possessive' => '/x[ab]++(?<=a)/', 'witness' => 'xab'];
        // The match solver reads no "\K": the possessive quantifier is
        // offered again, and refused again.
        yield 'a match start reset, which the check does not read' => ['pattern' => '/x\K(?:a|b)+c/', 'optimized' => '/x\K[ab]+c/', 'possessive' => '/x\K[ab]++c/', 'witness' => null];
        yield 'a match start reset, a digit written as a shorthand' => ['pattern' => '/x\K[0-9]+b/', 'optimized' => '/x\K\d+b/', 'possessive' => '/x\K\d++b/', 'witness' => null];
    }

    /**
     * What ships is as proven as its first step: a rewrite made without
     * the check, or a flag dropped where the rest of the rewrite was
     * refused, is not proven by the possessive quantifiers checked over
     * it, and stays as it shipped where none is made.
     *
     * @param list<RewriteKind> $kinds
     */
    #[Test]
    #[DataProvider('provideFirstStepsNotProven')]
    public function test_a_first_step_that_is_not_proven_leaves_the_rewrite_unproven(string $pattern, bool $verifyWithAutomata, string $shipsWithout, string $optimized, array $kinds): void
    {
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls($pattern, $read), self::calls($optimized, $read), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($read, true)));
            $this->assertSame(self::calls(PcreInterpreter::pattern($pattern), $read), self::calls(PcreInterpreter::pattern($optimized), $read), \sprintf('Oracle: %s and %s differ on %s without the JIT.', $pattern, $optimized, var_export($read, true)));
        }

        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50']));

        $first = $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verifyWithAutomata));
        $this->assertSame($shipsWithout, $first->optimized);
        $this->assertFalse($first->proven);

        $result = $optimizer->optimize($pattern, new OptimizerOptions(possessive: true, verifyWithAutomata: $verifyWithAutomata));

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($kinds, $result->kinds);
        $this->assertFalse($result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, verifyWithAutomata: bool, shipsWithout: string, optimized: string, kinds: list<RewriteKind>}>
     */
    public static function provideFirstStepsNotProven(): iterable
    {
        yield 'a class for an alternation made without the check' => ['pattern' => '/(?=(x))x(?:a|b)+c/', 'verifyWithAutomata' => false, 'shipsWithout' => '/(?=(x))x[ab]+c/', 'optimized' => '/(?=(x))x[ab]++c/', 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::Possessive]];
        yield 'a flag dropped without the check' => ['pattern' => '/(?=(x))x(?:a|b)+c/m', 'verifyWithAutomata' => false, 'shipsWithout' => '/(?=(x))x[ab]+c/', 'optimized' => '/(?=(x))x[ab]++c/', 'kinds' => [RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::UnusedFlag, RewriteKind::Possessive]];
        // Beside "\K" the check proves no alternative taken out: the flag
        // goes alone, and nothing is proven over the pattern without it.
        yield 'a flag dropped where the rest of the rewrite was refused' => ['pattern' => '/x\K(?:a?|a?)xb+/m', 'verifyWithAutomata' => true, 'shipsWithout' => '/x\K(?:a?|a?)xb+/', 'optimized' => '/x\K(?:a?|a?)xb+/', 'kinds' => [RewriteKind::UnusedFlag]];
        // The check reads no possessive quantifier beside "\K": what ships
        // is the rewrite made without the check, as unproven as it was.
        yield 'a possessive refused over a rewrite made without the check' => ['pattern' => '/x(?:c|cd|c)\K-a+b/', 'verifyWithAutomata' => false, 'shipsWithout' => '/x(?:c|cd)\K-a+b/', 'optimized' => '/x(?:c|cd)\K-a+b/', 'kinds' => [RewriteKind::DuplicateAlternative]];
        // The one repetition to make possessive stood in the group the
        // first step took out.
        yield 'nothing left to make possessive over what ships' => ['pattern' => '/(?:a+b){0}(?:c|cd|c)\K(?>-)/', 'verifyWithAutomata' => false, 'shipsWithout' => '/(?:c|cd)\K(?>-)/', 'optimized' => '/(?:c|cd)\K(?>-)/', 'kinds' => [RewriteKind::RepeatOfZero, RewriteKind::DuplicateAlternative]];
    }

    /**
     * A rewrite the check proves in one step is made in one step: its
     * kinds come in the order the rewriter made them.
     */
    #[Test]
    public function test_a_possessive_proven_beside_the_other_rewrites_ships_in_one_step(): void
    {
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls('/(?=x)x[0-9]+b/s', $read), self::calls('/(?=x)x\d++b/', $read), \sprintf('Oracle: the two differ on %s.', var_export($read, true)));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50'])))->optimize('/(?=x)x[0-9]+b/s', new OptimizerOptions(possessive: true));

        $this->assertSame('/(?=x)x\d++b/', $result->optimized);
        $this->assertSame([RewriteKind::Digits, RewriteKind::Possessive, RewriteKind::UnusedFlag], $result->kinds);
        $this->assertTrue($result->proven);
    }

    /**
     * Where nothing ships without the possessive quantifier, there is
     * nothing to offer it over again: the rewrite would be the one the
     * check refused, and the pattern stays as written.
     */
    #[Test]
    public function test_a_pattern_nothing_else_rewrites_stays_as_written(): void
    {
        // The engine writes the same for the two, which the check does
        // not read beside "\K".
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls('/x\Ka+b/', $read), self::calls('/x\Ka++b/', $read), \sprintf('Oracle: the two differ on %s.', var_export($read, true)));
        }

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.50']);
        $this->assertFalse((new RewriteCheck(new LanguageSolver($parser)))->verify('/x\Ka+b/', '/x\Ka++b/'));

        $result = (new Optimizer($parser))->optimize('/x\Ka+b/', new OptimizerOptions(possessive: true));

        $this->assertFalse($result->isChanged());
        $this->assertSame('/x\Ka+b/', $result->optimized);
        $this->assertSame([], $result->kinds);
        $this->assertFalse($result->proven);
    }

    /**
     * Without the possessive option nothing is offered over what ships.
     */
    #[Test]
    public function test_no_possessive_is_made_over_what_ships_without_the_option(): void
    {
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls('/(?=x)x(?:a|b)+c/m', $read), self::calls('/(?=x)x[ab]+c/', $read), \sprintf('Oracle: the two differ on %s.', var_export($read, true)));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.50'])))->optimize('/(?=x)x(?:a|b)+c/m');

        $this->assertSame('/(?=x)x[ab]+c/', $result->optimized);
        $this->assertSame([RewriteKind::AlternationToClass, RewriteKind::GroupRemoved, RewriteKind::UnusedFlag], $result->kinds);
    }

    /**
     * What every call writes: preg_match_all(), and preg_match() from each
     * offset, with the text and the offset of each match and of each group.
     *
     * @return list<array{int|false, array<array-key, mixed>}>
     */
    private static function calls(string $pattern, string $subject): array
    {
        $calls = [[preg_match_all($pattern, $subject, $all, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL), $all]];
        for ($offset = 0, $length = \strlen($subject); $offset <= $length; $offset++) {
            $calls[] = [preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $offset), $matches];
        }

        return $calls;
    }

    /**
     * Every string of the alphabet up to four long, and the subjects the
     * rows name.
     *
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = [''];
        for ($from = 0, $length = 1; $length <= 4; $length++) {
            $to = \count($subjects);
            for ($i = $from; $i < $to; $i++) {
                foreach (self::ALPHABET as $character) {
                    $subjects[] = $subjects[$i].$character;
                }
            }
            $from = $to;
        }

        return [...$subjects, ...self::SUBJECTS];
    }
}
