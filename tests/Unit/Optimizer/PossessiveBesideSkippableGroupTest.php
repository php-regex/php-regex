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

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Match\PriorityNfaBuilder;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteCheck;
use PHPRegex\Optimizer\RewriteKind;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a character repeated before a possessive group that may match
 * nothing possessive, as if the group could not be skipped: "/a+(?:b)?+a/"
 * finds nothing in "aa". The check of a rewrite therefore refuses one that
 * makes a group repeated from zero possessive where a repeated character
 * before it gives back, and "/[bc]*(?:aa)*c\d+x/", offered "(?:aa)*+", lost
 * the "\d++" offered with it. Such a rewrite is made again with the groups
 * repeated from zero left greedy, and the other possessive quantifiers ship.
 */
final class PossessiveBesideSkippableGroupTest extends TestCase
{
    use PcreGates;

    /**
     * The characters of the subjects each rewrite is run on, every string
     * of them up to four long.
     */
    private const ALPHABET = ['a', 'b', 'c', 'x', '1'];

    private const SUBJECTS = ['bcaac12x', 'bcc1x', 'aaaac1x', 'bbaaaac11x', 'caac1xc1x', 'c12x', 'bc12x', 'xaacbcddc1y', 'xcc1y', 'xaaccddddc12y', 'xcbddc1y', '1,11;', '11,11,11;x', 'baac1x', 'bbbaac1x', 'xaac', 'xc', 'bcaac1x-', 'c1x1', 'bcaac1xy', 'c1xc1xy', 'bc1xaac1xy'];

    /**
     * @param list<RewriteKind> $kinds
     */
    #[Test]
    #[DataProvider('provideGroupsRefusedPossessive')]
    public function test_a_group_repeated_from_zero_is_left_greedy_where_the_check_refuses_it_possessive(string $pattern, string $shipsWithout, string $refused, string $optimized, array $kinds, string $subject): void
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

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.44']);
        $optimizer = new Optimizer($parser);
        $check = new RewriteCheck(new LanguageSolver($parser));

        $this->assertSame($shipsWithout, $optimizer->optimize($pattern)->optimized, 'Without the possessive option.');
        $this->assertSame($refused, self::rewritten($shipsWithout, new Rewriter(possessive: true)), 'Every quantifier that gives nothing back, the group included.');
        $this->assertFalse($check->verify($shipsWithout, $refused));
        $this->assertSame(PriorityNfaBuilder::SKIPPED_GROUP_MESSAGE, self::refusal($check, $shipsWithout, $refused));
        $this->assertTrue($check->verify($shipsWithout, $optimized), 'With the group left greedy.');

        $result = $optimizer->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($pattern, $result->original);
        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($kinds, $result->kinds);
        $this->assertTrue($result->proven);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, shipsWithout: string, refused: string, optimized: string, kinds: list<RewriteKind>, subject: string}>
     */
    public static function provideGroupsRefusedPossessive(): iterable
    {
        yield 'after a repeated class that gives back' => ['pattern' => '/[bc]*(?:aa)*c\d+x/', 'shipsWithout' => '/[bc]*(?:aa)*c\d+x/', 'refused' => '/[bc]*(?:aa)*+c\d++x/', 'optimized' => '/[bc]*(?:aa)*c\d++x/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'bcaac12x'];
        yield 'after a class repeated once or more' => ['pattern' => '/[bc]+(?:aa)*c\d+x/', 'shipsWithout' => '/[bc]+(?:aa)*c\d+x/', 'refused' => '/[bc]+(?:aa)*+c\d++x/', 'optimized' => '/[bc]+(?:aa)*c\d++x/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'bcaac12x'];
        yield 'after an optional class' => ['pattern' => '/[bc]?(?:aa)*c\d+x/', 'shipsWithout' => '/[bc]?(?:aa)*c\d+x/', 'refused' => '/[bc]?(?:aa)*+c\d++x/', 'optimized' => '/[bc]?(?:aa)*c\d++x/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'caac12x'];
        yield 'before a lookahead' => ['pattern' => '/[bc]*(?:aa)*(?=c*)\d+x/', 'shipsWithout' => '/[bc]*(?:aa)*(?=c*)\d+x/', 'refused' => '/[bc]*(?:aa)*+(?=c*+)\d++x/', 'optimized' => '/[bc]*(?:aa)*(?=c*+)\d++x/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'bcaa12x'];
        yield 'in a repeated group' => ['pattern' => '/(?:[bc]*(?:aa)*c\d+x)+y/', 'shipsWithout' => '/(?:[bc]*(?:aa)*c\d+x)+y/', 'refused' => '/(?:[bc]*(?:aa)*+c\d++x)+y/', 'optimized' => '/(?:[bc]*(?:aa)*c\d++x)+y/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'bc1xaac1xy'];
        // The rewrite made again reads what ships: the other rewrites are
        // made first, and their kinds named first.
        yield 'beside another rewrite' => ['pattern' => '/[bc]*(?:aa)*c[0-9]+x/m', 'shipsWithout' => '/[bc]*(?:aa)*c\d+x/', 'refused' => '/[bc]*(?:aa)*+c\d++x/', 'optimized' => '/[bc]*(?:aa)*c\d++x/', 'kinds' => [RewriteKind::Digits, RewriteKind::UnusedFlag, RewriteKind::Possessive], 'subject' => 'bcaac12x'];
        yield 'a bound written with braces' => ['pattern' => '/[bc]*(?:aa){0,}c\d+x/', 'shipsWithout' => '/[bc]*(?:aa)*c\d+x/', 'refused' => '/[bc]*(?:aa)*+c\d++x/', 'optimized' => '/[bc]*(?:aa)*c\d++x/', 'kinds' => [RewriteKind::ShortQuantifier, RewriteKind::Possessive], 'subject' => 'bcaac12x'];
        // Every group repeated from zero is left greedy, the one no
        // repeated character stands before too.
        yield 'two groups, one of them after nothing repeated' => ['pattern' => '/x(?:aa)*c[bc]*(?:dd)*c\d+y/', 'shipsWithout' => '/x(?:aa)*c[bc]*(?:dd)*c\d+y/', 'refused' => '/x(?:aa)*+c[bc]*(?:dd)*+c\d++y/', 'optimized' => '/x(?:aa)*c[bc]*(?:dd)*c\d++y/', 'kinds' => [RewriteKind::Possessive], 'subject' => 'xaacbcddc1y'];
    }

    /**
     * The first rewrite is the one that ships where the check proves it:
     * a group repeated from zero is made possessive after a repeated
     * character that gives nothing back, or after none.
     */
    #[Test]
    #[DataProvider('provideGroupsProvenPossessive')]
    public function test_a_group_repeated_from_zero_is_made_possessive_where_the_check_proves_it(string $pattern, string $optimized): void
    {
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls($pattern, $read), self::calls($optimized, $read), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($read, true)));
            $this->assertSame(self::calls(PcreInterpreter::pattern($pattern), $read), self::calls(PcreInterpreter::pattern($optimized), $read), \sprintf('Oracle: %s and %s differ on %s without the JIT.', $pattern, $optimized, var_export($read, true)));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertTrue($result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideGroupsProvenPossessive(): iterable
    {
        yield 'after a repeated character that gives nothing back' => ['pattern' => '/b*(?:aa)*c\d+x/', 'optimized' => '/b*+(?:aa)*+c\d++x/'];
        yield 'after nothing repeated' => ['pattern' => '/x(?:aa)*c/', 'optimized' => '/x(?:aa)*+c/'];
        yield 'after a possessive repeat, beside another rewrite' => ['pattern' => '/[0-9]+(?:,\d\d)*;/m', 'optimized' => '/\d++(?:,\d\d)*+;/'];
        yield 'before a word boundary' => ['pattern' => '/[bc]*(?:aa)*c\d+x\b/', 'optimized' => '/[bc]*(?:aa)*c\d++x\b/'];
        // A group repeated from one cannot be skipped.
        yield 'a group repeated from one' => ['pattern' => '/[bc]*(?:aa)+c\d+x/', 'optimized' => '/[bc]*+(?:aa)++c\d++x/'];
    }

    /**
     * The rewrite made again goes through the check the first went
     * through: where it is refused too, what ships is what shipped without
     * a possessive quantifier, though the engine writes the same for the
     * two. The check reads no possessive quantifier beside "\K", and none
     * in a pattern that holds a reference.
     *
     * @param list<RewriteKind> $kinds
     * @param string|null       $refusal why the match solver does not compare the two, null where it compares no run of them
     */
    #[Test]
    #[DataProvider('provideRewritesRefusedAgain')]
    public function test_the_rewrite_made_again_is_checked_as_the_first_was(string $pattern, string $madeAgain, ?string $refusal, string $optimized, array $kinds, bool $proven): void
    {
        foreach (self::subjects() as $read) {
            $this->assertSame(self::calls($pattern, $read), self::calls($optimized, $read), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $optimized, var_export($read, true)));
            $this->assertSame(self::calls($pattern, $read), self::calls($madeAgain, $read), \sprintf('Oracle: %s and %s differ on %s.', $pattern, $madeAgain, var_export($read, true)));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $parser = RegexParser::create(['cache' => null, 'pcre_version' => '10.44']);
        $check = new RewriteCheck(new LanguageSolver($parser));

        $this->assertSame($madeAgain, self::rewritten($optimized, new Rewriter(possessive: true, skippableGroups: false)));
        $this->assertFalse($check->verify($optimized, $madeAgain));
        $this->assertSame($refusal, self::refusal($check, $optimized, $madeAgain));

        $result = (new Optimizer($parser))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($kinds, $result->kinds);
        $this->assertSame($proven, $result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, madeAgain: string, refusal: string|null, optimized: string, kinds: list<RewriteKind>, proven: bool}>
     */
    public static function provideRewritesRefusedAgain(): iterable
    {
        yield 'a match start reset, with nothing else to rewrite' => ['pattern' => '/[bc]*(?:aa)*c\d+x\K/', 'madeAgain' => '/[bc]*(?:aa)*c\d++x\K/', 'refusal' => null, 'optimized' => '/[bc]*(?:aa)*c\d+x\K/', 'kinds' => [], 'proven' => false];
        yield 'a match start reset, beside another rewrite' => ['pattern' => '/[bc]*(?:aa)*c[0-9]+x\K/', 'madeAgain' => '/[bc]*(?:aa)*c\d++x\K/', 'refusal' => null, 'optimized' => '/[bc]*(?:aa)*c\d+x\K/', 'kinds' => [RewriteKind::Digits], 'proven' => true];
        yield 'a match start reset, beside a group that goes' => ['pattern' => '/[bc]*(?:aa)*(?:c)\d+x\K/', 'madeAgain' => '/[bc]*(?:aa)*c\d++x\K/', 'refusal' => null, 'optimized' => '/[bc]*(?:aa)*c\d+x\K/', 'kinds' => [RewriteKind::GroupRemoved], 'proven' => true];
        yield 'a reference' => ['pattern' => '/([bc]*)(?:aa)*c\d+x\1/', 'madeAgain' => '/([bc]*)(?:aa)*c\d++x\1/', 'refusal' => PriorityNfaBuilder::BACKREFERENCE_MESSAGE, 'optimized' => '/([bc]*)(?:aa)*c\d+x\1/', 'kinds' => [], 'proven' => false];
    }

    /**
     * The rewriter leaves a group repeated from zero greedy when asked to,
     * and no other repeat: a group repeated from one cannot be skipped, and
     * a repeated character is no group.
     */
    #[Test]
    #[DataProvider('provideRewritesWithoutSkippableGroups')]
    public function test_the_rewriter_leaves_only_the_groups_repeated_from_zero_greedy(string $pattern, string $every, string $without, bool $madeOne): void
    {
        $rewriter = new Rewriter(possessive: true);
        $this->assertFalse($rewriter->madeSkippableGroup(), 'Before any pattern.');
        $this->assertSame($every, self::rewritten($pattern, $rewriter));
        $this->assertSame($madeOne, $rewriter->madeSkippableGroup());

        $rewriter = new Rewriter(possessive: true, skippableGroups: false);
        $this->assertSame($without, self::rewritten($pattern, $rewriter));
        $this->assertFalse($rewriter->madeSkippableGroup());
    }

    /**
     * @return iterable<string, array{pattern: string, every: string, without: string, madeOne: bool}>
     */
    public static function provideRewritesWithoutSkippableGroups(): iterable
    {
        yield 'a group repeated from zero' => ['pattern' => '/[bc]*(?:aa)*c\d+x/', 'every' => '/[bc]*(?:aa)*+c\d++x/', 'without' => '/[bc]*(?:aa)*c\d++x/', 'madeOne' => true];
        yield 'a group repeated from zero, alone with what follows it' => ['pattern' => '/x(?:aa)*c/', 'every' => '/x(?:aa)*+c/', 'without' => '/x(?:aa)*c/', 'madeOne' => true];
        yield 'a group repeated from one' => ['pattern' => '/x(?:aa)+c/', 'every' => '/x(?:aa)++c/', 'without' => '/x(?:aa)++c/', 'madeOne' => false];
        yield 'a group repeated from two' => ['pattern' => '/x(?:aa){2,}c/', 'every' => '/x(?:aa){2,}+c/', 'without' => '/x(?:aa){2,}+c/', 'madeOne' => false];
        yield 'a character repeated from zero' => ['pattern' => '/xa*c/', 'every' => '/xa*+c/', 'without' => '/xa*+c/', 'madeOne' => false];
        yield 'a group repeated from zero that gives back' => ['pattern' => '/x(?:aa)*a/', 'every' => '/x(?:aa)*a/', 'without' => '/x(?:aa)*a/', 'madeOne' => false];
        yield 'nothing repeated' => ['pattern' => '/xac/', 'every' => '/xac/', 'without' => '/xac/', 'madeOne' => false];
    }

    /**
     * A rewriter reads each pattern afresh: the group it made possessive
     * in one says nothing of the next.
     */
    #[Test]
    public function test_the_rewriter_forgets_the_group_of_the_pattern_before(): void
    {
        $rewriter = new Rewriter(possessive: true);

        $this->assertSame('/x(?:aa)*+c/', self::rewritten('/x(?:aa)*c/', $rewriter));
        $this->assertTrue($rewriter->madeSkippableGroup());

        $this->assertSame('/xa++c/', self::rewritten('/xa+c/', $rewriter));
        $this->assertFalse($rewriter->madeSkippableGroup());
    }

    /**
     * Without the possessive option the rewriter makes no group possessive.
     */
    #[Test]
    public function test_the_rewriter_makes_no_skippable_group_without_the_possessive_option(): void
    {
        $rewriter = new Rewriter();

        $this->assertSame('/x(?:aa)*c/', self::rewritten('/x(?:aa)*c/', $rewriter));
        $this->assertFalse($rewriter->madeSkippableGroup());
    }

    private static function rewritten(string $pattern, Rewriter $rewriter): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept($rewriter)->accept(new PatternPrinter());
    }

    /**
     * Why the match solver does not compare the two patterns.
     */
    private static function refusal(RewriteCheck $check, string $pattern, string $rewrite): ?string
    {
        try {
            $check->matchCheck($pattern, $rewrite);
        } catch (ComplexityException $refusal) {
            return $refusal->getMessage();
        }

        return null;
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
