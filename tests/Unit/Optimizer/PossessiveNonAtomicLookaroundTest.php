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

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\PossessiveRewrites;
use PHPRegex\Optimizer\RepeatRewrites;
use PHPRegex\Optimizer\Rewriter;
use PHPRegex\Optimizer\RewriteState;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What follows a non-atomic lookaround backtracks into it, as it does into
 * a scan substring: "^(*napla:(a+b?))\1\1" gives an "a" of group 1 back to
 * the references after it on "aa", where "(a++b?)" gives none. And the
 * engine reads what follows from where the lookaround stands, not from
 * where the repetition ends: past the end of a non-atomic lookahead, what
 * follows fails again on every way its body ends, unless it reads what a
 * group of the body captured, as a reference or a scan substring does. A
 * repetition that may end one is made possessive where nothing reads such
 * a group, and stays greedy elsewhere, unless the lookahead itself ends an
 * atomic group or lookaround, which nothing after it backtracks into.
 *
 * A repetition whose follower is read where the repetition ends is made
 * possessive as anywhere else: outside the lookaround, or inside it before
 * a character it never gives back.
 */
final class PossessiveNonAtomicLookaroundTest extends TestCase
{
    use PcreGates;

    /**
     * The rows that hold from a PCRE2 newer than the floor: the scan
     * substring assertion comes with 10.45.
     */
    private const NEWER_RELEASES = ['10.45' => ['/^(*napla:x(a+b?))(*scs:(1)a$)x/']];

    /**
     * The characters of the subjects each pair is run on, every string of
     * them up to five long.
     */
    private const ALPHABET = ['a', 'b', 'c', 'x'];

    /**
     * Past a non-atomic lookahead the engine reads from where the
     * lookahead starts: the "x" after "(*napla:x(a+b?))" is no character
     * the repetition gives back, yet the reference after it reads the "a"
     * group 1 gave back on "xaaba", and so does a scan substring of that
     * group on "xaa".
     */
    #[Test]
    #[DataProvider('provideNonAtomicLookaroundsBeforeWhatReadsTheirGroups')]
    public function test_a_repetition_ending_a_non_atomic_lookaround_is_left_as_written_before_what_reads_its_group(string $pattern, string $possessive, string $subject): void
    {
        $this->requiresPcre2For($pattern, self::NEWER_RELEASES);

        $this->assertNotSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s match alike on "%s".', $pattern, $possessive, $subject));

        $ast = Regex::create(['cache' => null])->parse($pattern);
        $this->assertSame($ast, $ast->accept(new Rewriter(possessive: true)), 'The rewriter leaves the pattern as written.');
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string, subject: string}>
     */
    public static function provideNonAtomicLookaroundsBeforeWhatReadsTheirGroups(): iterable
    {
        yield 'a non-atomic lookahead' => ['pattern' => '/^(*napla:x(a+b?))x[ab-]*\1$/', 'possessive' => '/^(*napla:x(a++b?))x[ab-]*\1$/', 'subject' => 'xaaba'];
        yield 'a non-atomic lookahead, its short form' => ['pattern' => '/^(?*x(a+b?))x[ab-]*\1$/', 'possessive' => '/^(?*x(a++b?))x[ab-]*\1$/', 'subject' => 'xaaba'];
        yield 'a non-atomic lookahead in a lookahead, before more of it' => ['pattern' => '/^(?=(?*x(a+b?))x[ab-]*\1$)/', 'possessive' => '/^(?=(?*x(a++b?))x[ab-]*\1$)/', 'subject' => 'xaaba'];
        yield 'a scan substring of its group' => ['pattern' => '/^(*napla:x(a+b?))(*scs:(1)a$)x/', 'possessive' => '/^(*napla:x(a++b?))(*scs:(1)a$)x/', 'subject' => 'xaa'];
    }

    /**
     * Where nothing reads a group of its body, what follows the end of a
     * non-atomic lookahead fails again on every way the body ends: a
     * repetition that may end the lookahead is made possessive where it
     * gives nothing back before that end.
     */
    #[Test]
    #[DataProvider('provideRepetitionsThatMayEndANonAtomicLookahead')]
    public function test_a_repetition_that_may_end_a_non_atomic_lookahead_is_made_possessive(string $pattern, string $optimized): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
            $this->assertSame(self::matched(self::interpreted($pattern), $subject), self::matched(self::interpreted($optimized), $subject), \sprintf('Oracle: %s and %s differ on "%s" without the JIT.', $pattern, $optimized, $subject));
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(possessive: true));
        $this->assertSame($optimized, $result->optimized);
        $this->assertTrue($result->proven);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string}>
     */
    public static function provideRepetitionsThatMayEndANonAtomicLookahead(): iterable
    {
        yield 'no reference after the lookahead' => ['pattern' => '/(*napla:xa+)x/', 'optimized' => '/(*napla:xa++)x/'];
        yield 'an item that may match nothing before its end' => ['pattern' => '/(*napla:x(a+b?))x[ab]/', 'optimized' => '/(*napla:x(a++b?))x[ab]/'];
        yield 'a non-atomic lookahead ending the pattern' => ['pattern' => '/x(?*a+)/', 'optimized' => '/x(?*a++)/'];
        yield 'a group around it in a lookahead' => ['pattern' => '/^(?=((?*x(a+b?))))x[ab]/', 'optimized' => '/^(?=((?*x(a++b?))))x[ab]/'];
        yield 'an item after it in a lookahead' => ['pattern' => '/^(?=(?*x(a+b?))x)x[ab]/', 'optimized' => '/^(?=(?*x(a++b?))x)x[ab]/'];
        yield 'a lookahead that is the whole pattern' => ['pattern' => '/(?=(?*a+))/', 'optimized' => '/(?=(?*a++))/'];
        yield 'after an item of a lookahead' => ['pattern' => '/(?=x(?*a+))x/', 'optimized' => '/(?=x(?*a++))x/'];
        yield 'a negative lookahead' => ['pattern' => '/(?!x(?*a+b?))x/', 'optimized' => '/(?!x(?*a++b?))x/'];
    }

    /**
     * A condition on a group reads only whether the group is set, which
     * the engine matches alike, but the rewrite reads it as a reference;
     * and a tree visited without its pattern does not know what the rest
     * of the pattern reads. The repetition stays greedy in both.
     */
    #[Test]
    public function test_a_repetition_ending_a_non_atomic_lookahead_stays_greedy_where_a_group_may_be_read(): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::matched('/(?*x(a+b?))x(?(1)a|b)/', $subject), self::matched('/(?*x(a++b?))x(?(1)a|b)/', $subject), \sprintf('Oracle: the condition reads the group alike on "%s".', $subject));
            $this->assertSame(self::matched('/(?*xa+)x/', $subject), self::matched('/(?*xa++)x/', $subject), \sprintf('Oracle: the two match alike on "%s".', $subject));
        }

        $ast = Regex::create(['cache' => null])->parse('/(?*x(a+b?))x(?(1)a|b)/');
        $this->assertSame($ast, $ast->accept(new Rewriter(possessive: true)), 'The rewriter leaves the pattern as written.');

        $ast = Regex::create(['cache' => null])->parse('/(?*xa+)x/');
        $this->assertSame($ast->pattern, $ast->pattern->accept(new Rewriter(possessive: true)), 'The rewriter leaves the tree as written.');
        $this->assertSame('/(?*xa++)x/', $ast->accept(new Rewriter(possessive: true))->accept(new PatternPrinter()));
    }

    /**
     * The body of a lookbehind must end where the lookbehind stands, which
     * PCRE2's interpreter and its JIT read apart for a possessive
     * quantifier that ends it: without the JIT the possessive one finds the
     * "a" at offset 4 of "xaaaa", where the greedy one finds the one at
     * offset 2. A repetition that may end a non-atomic lookbehind stays
     * greedy.
     */
    #[Test]
    public function test_a_repetition_ending_a_non_atomic_lookbehind_stays_greedy(): void
    {
        $this->requiresCompile('/(*naplb:xa{1,3})a/');

        $this->assertSame([1, [['a', 2]]], self::matched(self::interpreted('/(*naplb:xa{1,3})a/'), 'xaaaa'));
        $this->assertSame([1, [['a', 4]]], self::matched(self::interpreted('/(*naplb:xa{1,3}+)a/'), 'xaaaa'));

        $ast = Regex::create(['cache' => null])->parse('/(*naplb:xa{1,3})a/');
        $this->assertSame($ast, $ast->accept(new Rewriter(possessive: true)), 'The rewriter leaves the pattern as written.');
    }

    /**
     * One rewriter visits pattern after pattern: whether the pattern
     * before read a group tells nothing of the next one.
     */
    #[Test]
    public function test_a_rewriter_reads_whether_each_pattern_it_visits_reads_a_group(): void
    {
        $this->assertSame(1, preg_match('/^(*napla:x(a+b?))x[ab-]*\1$/', 'xaaba'));
        $this->assertSame(0, preg_match('/^(*napla:x(a++b?))x[ab-]*\1$/', 'xaaba'), 'The possessive rewrite misses what the pattern matches.');
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::matched('/(?*xa+)x/', $subject), self::matched('/(?*xa++)x/', $subject), \sprintf('Oracle: the two match alike on "%s".', $subject));
        }

        $regex = Regex::create(['cache' => null]);
        $reference = $regex->parse('/^(*napla:x(a+b?))x[ab-]*\1$/');

        $rewriter = new Rewriter(possessive: true);
        $this->assertSame('/(?*xa++)x/', $regex->parse('/(*napla:xa+)x/')->accept($rewriter)->accept(new PatternPrinter()));
        $this->assertSame($reference, $reference->accept($rewriter), 'The rewriter leaves the pattern with a reference as written.');

        $rewriter = new Rewriter(possessive: true);
        $this->assertSame($reference, $reference->accept($rewriter), 'The rewriter leaves the pattern with a reference as written.');
        $this->assertSame('/(?*xa++)x/', $regex->parse('/(*napla:xa+)x/')->accept($rewriter)->accept(new PatternPrinter()));
    }

    /**
     * A negative lookahead may hold where the repetition gave back and
     * fail where it ended: before the end of a non-atomic lookahead the
     * repetition stays greedy.
     */
    #[Test]
    public function test_a_repetition_before_a_negative_lookahead_ending_a_non_atomic_one_stays_greedy(): void
    {
        $this->assertSame(1, preg_match('/(?*xa+(?!b))x/', 'xaab'), 'Oracle: the repetition gives an "a" back.');
        $this->assertSame(0, preg_match('/(?*xa++(?!b))x/', 'xaab'), 'Oracle: the possessive one does not.');

        $ast = Regex::create(['cache' => null])->parse('/(?*xa+(?!b))x/');
        $this->assertSame($ast, $ast->accept(new Rewriter(possessive: true)), 'The rewriter leaves the pattern as written.');
    }

    /**
     * The rewriter offers the possessive where the check of the result
     * does not prove it: a non-atomic lookahead repeated, a body that may
     * match nothing, which the match solver does not read, or a pattern
     * that holds "\K". The pattern stays as written.
     */
    #[Test]
    #[DataProvider('provideNonAtomicLookaheadsOfferedAndNotProven')]
    public function test_a_repetition_ending_a_non_atomic_lookahead_is_offered_and_not_proven(string $pattern, string $possessive): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $possessive, $subject));
        }

        $rewriter = new Rewriter(possessive: true);
        $this->assertSame($possessive, Regex::create(['cache' => null])->parse($pattern)->accept($rewriter)->accept(new PatternPrinter()));
        $this->assertSame([Rewriter::POSSESSIVE], $rewriter->changes());

        $this->assertSame($pattern, (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(possessive: true))->optimized);
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string}>
     */
    public static function provideNonAtomicLookaheadsOfferedAndNotProven(): iterable
    {
        yield 'a repeat around it in a lookahead' => ['pattern' => '/^(?=(?:(?*x(a+b?))){2})x[ab]/', 'possessive' => '/^(?=(?:(?*x(a++b?))){2})x[ab]/'];
        yield 'a match start reset before it' => ['pattern' => '/b?\K(?*xa+)x/', 'possessive' => '/b?\K(?*xa++)x/'];
    }

    /**
     * The rewrite keeps a non-atomic lookaround in the form the author
     * wrote, its name or the short one.
     *
     * @param list<string> $changes
     */
    #[Test]
    #[DataProvider('provideRepetitionsReadWhereTheyEnd')]
    public function test_a_repetition_beside_a_non_atomic_lookaround_is_made_possessive(string $pattern, string $optimized, array $changes): void
    {
        foreach (self::subjects() as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($optimized, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $optimized, $subject));
            $this->assertSame(self::matched(self::interpreted($pattern), $subject), self::matched(self::interpreted($optimized), $subject), \sprintf('Oracle: %s and %s differ on "%s" without the JIT.', $pattern, $optimized, $subject));
        }

        // Up to PCRE2 10.40 the JIT may misread a repeat past a short run.
        $result = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern, new OptimizerOptions(possessive: true));

        $this->assertSame($optimized, $result->optimized);
        $this->assertSame($changes, $result->changes);
    }

    /**
     * @return iterable<string, array{pattern: string, optimized: string, changes: list<string>}>
     */
    public static function provideRepetitionsReadWhereTheyEnd(): iterable
    {
        yield 'after a non-atomic lookahead' => ['pattern' => '/(*napla:x)xa+b/', 'optimized' => '/(*napla:x)xa++b/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'after a non-atomic lookahead, its short form' => ['pattern' => '/(?*x)xa+b/', 'optimized' => '/(?*x)xa++b/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'ending a non-atomic lookahead, after a word boundary' => ['pattern' => '/\b(?*xa+)x/', 'optimized' => '/\b(?*xa++)x/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'after a non-atomic lookbehind' => ['pattern' => '/(*naplb:x)a+b/', 'optimized' => '/(*naplb:x)a++b/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'before a character and a non-atomic lookahead' => ['pattern' => '/xa+b(*napla:c)/', 'optimized' => '/xa++b(*napla:c)/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'in a non-atomic lookahead, before a character' => ['pattern' => '/(*napla:xa+b)x/', 'optimized' => '/(*napla:xa++b)x/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'in a group of a non-atomic lookahead, before a character' => ['pattern' => '/(*napla:x(a+)b)x/', 'optimized' => '/(*napla:x(a++)b)x/', 'changes' => [Rewriter::POSSESSIVE]];
        yield 'in a non-atomic lookahead and after it' => ['pattern' => '/(*napla:xa+b)xa+b/s', 'optimized' => '/(*napla:xa++b)xa++b/', 'changes' => [Rewriter::POSSESSIVE, Rewriter::UNUSED_FLAG]];
        // Fewer "a" in the lookahead would change nothing of what follows it:
        // both are made possessive.
        yield 'after a non-atomic lookahead a repetition ends' => ['pattern' => '/(*napla:xa+)xa+b/', 'optimized' => '/(*napla:xa++)xa++b/', 'changes' => [Rewriter::POSSESSIVE]];
    }

    #[Test]
    #[DataProvider('provideNonAtomicLookarounds')]
    public function test_a_repetition_ending_a_non_atomic_lookaround_stays_greedy(string $pattern, string $possessive, string $subject): void
    {
        $this->assertNotSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s match alike on "%s".', $pattern, $possessive, $subject));

        $this->assertSame(QuantifierType::Greedy, self::firstRepetition($pattern)->type);
        $ast = Regex::create(['cache' => null])->parse($pattern);
        $this->assertSame($ast, $ast->accept(new Rewriter(possessive: true)), 'The rewriter leaves the pattern as written.');
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string, subject: string}>
     */
    public static function provideNonAtomicLookarounds(): iterable
    {
        yield 'a non-atomic lookahead' => ['pattern' => '/^(*napla:(a+b?))\1\1/', 'possessive' => '/^(*napla:(a++b?))\1\1/', 'subject' => 'aa'];
        yield 'a non-atomic lookahead, its long name' => ['pattern' => '/^(*non_atomic_positive_lookahead:(a+b?))\1\1/', 'possessive' => '/^(*non_atomic_positive_lookahead:(a++b?))\1\1/', 'subject' => 'aa'];
        yield 'a non-atomic lookahead, its short form' => ['pattern' => '/^(?*(a+b?))\1\1/', 'possessive' => '/^(?*(a++b?))\1\1/', 'subject' => 'aa'];
        yield 'a non-atomic lookahead in a non-atomic lookbehind' => ['pattern' => '/^(*naplb:(*napla:(a+b?)))\1\1/', 'possessive' => '/^(*naplb:(*napla:(a++b?)))\1\1/', 'subject' => 'aa'];
        yield 'a non-atomic lookahead in a non-atomic lookbehind, short forms' => ['pattern' => '/^(?<*(?*(a+b?)))\1\1/', 'possessive' => '/^(?<*(?*(a++b?)))\1\1/', 'subject' => 'aa'];
    }

    #[Test]
    #[DataProvider('provideAtomicLookarounds')]
    public function test_a_repetition_ending_an_atomic_lookaround_is_made_possessive(string $pattern, string $possessive): void
    {
        foreach (['', 'a', 'aa', 'ab', 'aab', 'aaaa', 'aaab', 'abab', 'aabaab', 'baa'] as $subject) {
            $this->assertSame(self::matched($pattern, $subject), self::matched($possessive, $subject), \sprintf('Oracle: %s and %s differ on "%s".', $pattern, $possessive, $subject));
        }

        $this->assertSame(QuantifierType::Possessive, self::firstRepetition($pattern)->type);
    }

    /**
     * @return iterable<string, array{pattern: string, possessive: string}>
     */
    public static function provideAtomicLookarounds(): iterable
    {
        yield 'a lookahead' => ['pattern' => '/^(?=(a+b?))\1\1/', 'possessive' => '/^(?=(a++b?))\1\1/'];
        yield 'a lookahead, its name' => ['pattern' => '/^(*pla:(a+b?))\1\1/', 'possessive' => '/^(*pla:(a++b?))\1\1/'];
        yield 'a non-atomic lookahead in a lookbehind' => ['pattern' => '/^(?<=(?*(a+b?)))\1\1/', 'possessive' => '/^(?<=(?*(a++b?)))\1\1/'];
        yield 'a non-atomic lookahead ending a lookahead' => ['pattern' => '/^(?=a(?*(a+b?)))\1\1/', 'possessive' => '/^(?=a(?*(a++b?)))\1\1/'];
        yield 'a lookahead in a non-atomic lookbehind' => ['pattern' => '/^(*naplb:(?=(a+b?)))\1\1/', 'possessive' => '/^(*naplb:(?=(a++b?)))\1\1/'];
    }

    /**
     * The first repetition of the pattern as the possessive rewrite returns
     * the items of its sequence.
     */
    private static function firstRepetition(string $pattern): QuantifierNode
    {
        $ast = Regex::create(['cache' => null])->parse($pattern);
        $state = new RewriteState();
        $state->start($ast, false);
        $items = self::possessified($ast->pattern, new PossessiveRewrites($state, new RepeatRewrites($state, 4), true));
        $repetition = $items[0] ?? null;
        self::assertInstanceOf(QuantifierNode::class, $repetition);

        return $repetition;
    }

    /**
     * The items of the first sequence that starts with a repetition, as the
     * possessive rewrite returns them, the way down recorded as the
     * rewriter records it.
     *
     * @return list<NodeInterface>|null
     */
    private static function possessified(NodeInterface $node, PossessiveRewrites $rewrites): ?array
    {
        if ($node instanceof SequenceNode && $node->children[0] instanceof QuantifierNode) {
            return $rewrites->possessify($node->children, $node);
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $index => $child) {
                $rewrites->enter($node->children, $index + 1);
                $items = self::possessified($child, $rewrites);
                $rewrites->leave();
                if (null !== $items) {
                    return $items;
                }
            }

            return null;
        }

        if (!$node instanceof GroupNode) {
            return null;
        }

        $rewrites->enterGroup($node);
        $items = self::possessified($node->child, $rewrites);
        $rewrites->leaveGroup($node);

        return $items;
    }

    /**
     * The pattern as PCRE2's interpreter runs it, whatever pcre.jit says.
     */
    private static function interpreted(string $pattern): string
    {
        return $pattern[0].'(*NO_JIT)'.substr($pattern, 1);
    }

    /**
     * @return list<string>
     */
    private static function subjects(): array
    {
        $subjects = [''];
        for ($from = 0, $length = 1; $length <= 5; $length++) {
            $to = \count($subjects);
            for ($i = $from; $i < $to; $i++) {
                foreach (self::ALPHABET as $character) {
                    $subjects[] = $subjects[$i].$character;
                }
            }
            $from = $to;
        }

        return $subjects;
    }

    /**
     * What preg_match() answers, with the text and the offset of the match
     * and of each group.
     *
     * @return array{int|false, array<array-key, mixed>}
     */
    private static function matched(string $pattern, string $subject): array
    {
        $result = preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE);

        return [$result, $matches];
    }
}
