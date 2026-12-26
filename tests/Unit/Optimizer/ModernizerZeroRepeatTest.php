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

use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 reads the second alternative of a group repeated no time as the
 * item the pattern opens with, once it has passed over what stands before
 * it: "/(?:x|.*){0}a/" finds nothing in "ba", where "/(?:)(?:x|.*){0}a/"
 * finds "a". The Modernizer leaves a pattern holding such a group as
 * written, whole, and modernizes the others.
 */
final class ModernizerZeroRepeatTest extends TestCase
{
    use PcreGates;

    /**
     * @param string $written what the pattern would be modernized into
     */
    #[Test]
    #[DataProvider('providePatternsWhoseZeroRepeatMovesTheStart')]
    public function test_a_pattern_whose_zero_repeat_moves_the_start_is_left_as_written(string $pattern, string $written): void
    {
        // Oracle, PCRE2 10.39, 10.44 and 10.49, with the JIT and without.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), 'ba'), \sprintf('Oracle, interpreter: %s finds nothing in "ba".', $pattern));
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($written), 'ba'), \sprintf('Oracle, interpreter: %s finds something in "ba".', $written));

        // A PHP of its own runs the JIT whatever the suite compiled before.
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, 'ba'), \sprintf('Oracle, JIT: %s finds nothing in "ba".', $pattern));
            $this->assertSame(0, JitInAFreshProcess::matched($written, 'ba'), \sprintf('Oracle, JIT: %s finds something in "ba".', $written));
        }

        $this->assertSame($pattern, self::modernized($pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, written: string}>
     */
    public static function providePatternsWhoseZeroRepeatMovesTheStart(): iterable
    {
        yield 'an empty group before a dot repeated in a later alternative' => ['pattern' => '/(?:)(?:x|.*){0}a/', 'written' => '/(?:x|.*){0}a/'];
        yield 'an empty group before an anchor in a later alternative' => ['pattern' => '/(?:)(?:x|^){0}a/', 'written' => '/(?:x|^){0}a/'];
        yield 'a group around the alternatives, an anchor in the later' => ['pattern' => '/(?:(?:x|^)){0}a/', 'written' => '/(?:x|^){0}a/'];
        yield 'a group around the alternatives, a dot repeated in the later' => ['pattern' => '/(?:(?:x|.*)){0}a/', 'written' => '/(?:x|.*){0}a/'];
        yield 'an empty group in the later alternative, before its anchor' => ['pattern' => '/(?:x|(?:)^){0}a/', 'written' => '/(?:x|^){0}a/'];
    }

    /**
     * A group repeated no time whose later alternatives move nothing leaves
     * the pattern to be modernized as before: written either way, it
     * matches alike.
     */
    #[Test]
    public function test_a_pattern_whose_zero_repeat_moves_nothing_is_modernized(): void
    {
        foreach (['ba', 'a', 'xa', ''] as $subject) {
            $this->assertSame(preg_match('/(?:)(?:x|.+){0}a/', $subject), preg_match('/(?:x|.+){0}a/', $subject), $subject);
            $this->assertSame(preg_match(PcreInterpreter::pattern('/(?:)(?:x|.+){0}a/'), $subject), preg_match(PcreInterpreter::pattern('/(?:x|.+){0}a/'), $subject), $subject);
        }

        $this->assertSame('/(?:x|.+){0}a/', self::modernized('/(?:)(?:x|.+){0}a/'));
    }

    /**
     * A repeat of no copies beside a lookahead decides which character PCRE2
     * looks for, and how its item is written is part of it: from 10.44, the
     * group around "x" taken off, "A" is found.
     */
    #[Test]
    public function test_a_zero_repeat_beside_an_asserted_character_is_left_as_written(): void
    {
        $pattern = '/(?:a|b){0}(?=A)(?:x){0}[aA]/';
        $written = '/(?:a|b){0}(?=A)x{0}[aA]/';
        $found = PcreTarget::runtime()->pcreAtLeast('10.44') ? 1 : 0;
        $this->assertSame([0, $found], [preg_match($pattern, 'A'), preg_match($written, 'A')]);
        $this->assertSame([0, $found], [preg_match(PcreInterpreter::pattern($pattern), 'A'), preg_match(PcreInterpreter::pattern($written), 'A')], 'without the JIT');

        foreach ([null, PcreTarget::bundledWith(80400), PcreTarget::bundledWith(80500)] as $target) {
            $this->assertSame($pattern, self::modernized($pattern, $target));
        }
    }

    /**
     * An empty group stands between PCRE2 and the lookahead: with it "a" is
     * found, and without it nothing is, in every release where the pattern
     * requires the other case, before 10.45 where it requires the same.
     */
    #[Test]
    public function test_an_empty_group_before_an_asserted_character_is_left_as_written(): void
    {
        $this->assertSame([1, 0], [preg_match('/(?:)(?=a)b?A/i', 'a'), preg_match('/(?=a)b?A/i', 'a')]);
        $this->assertSame([1, 0], [preg_match(PcreInterpreter::pattern('/(?:)(?=a)b?A/i'), 'a'), preg_match(PcreInterpreter::pattern('/(?=a)b?A/i'), 'a')], 'without the JIT');
        $found = PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0;
        $this->assertSame([1, $found], [preg_match('/(?:)(?=a)b?a/', 'a'), preg_match('/(?=a)b?a/', 'a')]);

        foreach ([null, PcreTarget::bundledWith(80400), new PcreTarget(80500, '10.45')] as $target) {
            $this->assertSame('/(?:)(?=a)b?A/i', self::modernized('/(?:)(?=a)b?A/i', $target));
        }
        foreach ([null, PcreTarget::bundledWith(80400)] as $target) {
            $this->assertSame('/(?:)(?=a)b?a/', self::modernized('/(?:)(?=a)b?a/', $target));
            $this->assertSame('/(?=(?:)a)b?a/', self::modernized('/(?=(?:)a)b?a/', $target));
        }
        $this->assertSame('/(?=a)b?a/', self::modernized('/(?:)(?=a)b?a/', new PcreTarget(80500, '10.45')));
    }

    /**
     * PCRE2 reads the second alternative of a group repeated no time as what
     * the lookahead opens on, unless an empty group stands first there.
     */
    #[Test]
    public function test_a_group_repeated_no_time_in_a_lookahead_is_left_as_written(): void
    {
        $this->assertSame([1, 0], [preg_match('/(?=(?:x|(?:)y){0})a?/', 'a'), preg_match('/(?=(?:x|y){0})a?/', 'a')]);

        foreach ([null, PcreTarget::bundledWith(80400), new PcreTarget(80500, '10.45')] as $target) {
            $this->assertSame('/(?=(?:x|(?:)y){0})a?/', self::modernized('/(?=(?:x|(?:)y){0})a?/', $target));
        }
    }

    /**
     * A pattern whose lookahead PCRE2 reads in the right place stays as
     * written where the modern spelling would be one it misreads: what the
     * Modernizer takes out stood between PCRE2 and that spelling. Before
     * 10.45 the same character counts, and without a target the pattern is
     * read for any release.
     *
     * @param string|null $before the first PCRE2 that finds the same with either spelling, null where none does
     */
    #[Test]
    #[DataProvider('provideSpellingsTheModernOneWouldMisread')]
    public function test_a_spelling_the_modern_one_would_misread_is_left_as_written(string $pattern, string $modern, ?string $before): void
    {
        $found = null !== $before && PcreTarget::runtime()->pcreAtLeast($before) ? 1 : 0;
        $this->assertSame([1, $found], [preg_match($pattern, 'a'), preg_match($modern, 'a')]);
        $this->assertSame([1, $found], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern($modern), 'a')], 'without the JIT');

        foreach (['10.39', '10.44', '10.45', '10.50', null] as $release) {
            $reads = null !== $release && null !== $before && version_compare($release, $before, '>=');
            $this->assertSame($reads ? $modern : $pattern, self::modernized($pattern, null === $release ? null : new PcreTarget(80400, $release)), $release ?? 'no target');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, modern: string, before: string|null}>
     */
    public static function provideSpellingsTheModernOneWouldMisread(): iterable
    {
        yield 'brackets around the alternatives of a group repeated no time' => ['pattern' => '/(?=(?:(?:x|y)){0}a).?/', 'modern' => '/(?=(?:x|y){0}a).?/', 'before' => null];
        yield 'two empty groups in one, before a group repeated no time' => ['pattern' => '/(?=(?:(?:)(?:))(?:x|y){0}a).?/', 'modern' => '/(?=(?:x|y){0}a).?/', 'before' => null];
        yield 'two assertions in a group, before the lookahead' => ['pattern' => '/(?:(?!x)\b)(?=(?:x|y){0}a).?/', 'modern' => '/(?!x)\b(?=(?:x|y){0}a).?/', 'before' => null];
        yield 'an empty group before a condition repeated no time' => ['pattern' => '/(?:)(?=(?(R)x|y){0}a).?/', 'modern' => '/(?=(?(R)x|y){0}a).?/', 'before' => null];
        yield 'two empty groups in one, before the lookahead, the other case' => ['pattern' => '/(?:(?:)(?:))(?=a)b?A/i', 'modern' => '/(?=a)b?A/i', 'before' => null];
        yield 'two empty groups in one, before the lookahead' => ['pattern' => '/(?:(?:)(?:))(?=a)b?a/', 'modern' => '/(?=a)b?a/', 'before' => '10.45'];
    }

    /**
     * Where a "(*COMMIT)" runs before the first character read, where the
     * search starts shows in what is found, and what the Modernizer takes
     * out moves it: the pattern stays as written.
     *
     * @param string $modern the pattern without what the Modernizer would take out
     */
    #[Test]
    #[DataProvider('providePatternsACommitmentOpens')]
    public function test_a_pattern_a_commitment_opens_is_left_as_written(string $pattern, string $modern): void
    {
        $this->assertSame([0, 1], [preg_match($pattern, 'ba'), preg_match($modern, 'ba')]);
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), 'ba'), preg_match(PcreInterpreter::pattern($modern), 'ba')], 'without the JIT');

        foreach (['10.39', '10.44', '10.50', null] as $release) {
            $this->assertSame($pattern, self::modernized($pattern, null === $release ? null : new PcreTarget(80400, $release)), $release ?? 'no target');
        }
    }

    /**
     * @return iterable<string, array{pattern: string, modern: string}>
     */
    public static function providePatternsACommitmentOpens(): iterable
    {
        yield 'an empty group before a commitment with a name' => ['pattern' => '/(?:)(*COMMIT:c)(?=a)\w/', 'modern' => '/(*COMMIT:c)(?=a)\w/'];
        yield 'an empty group in the lookahead after it' => ['pattern' => '/(*COMMIT:c)(?=(?:)a)\w/', 'modern' => '/(*COMMIT:c)(?=a)\w/'];
        yield 'an empty group before a commitment in the lookahead' => ['pattern' => '/(?:)(?=(*COMMIT:c)a)\w/', 'modern' => '/(?=(*COMMIT:c)a)\w/'];
    }

    /**
     * After a character of the pattern, a commitment shows no start, and
     * the empty group goes.
     */
    #[Test]
    public function test_a_commitment_after_a_character_is_modernized(): void
    {
        foreach (['', 'a', 'ba', 'bba', 'bcba', 'cba'] as $subject) {
            $this->assertSame(preg_match('/b(*COMMIT:c)(?:)(?=a)\w/', $subject), preg_match('/b(*COMMIT:c)(?=a)\w/', $subject), $subject);
        }

        $this->assertSame('/b(*COMMIT:c)(?=a)\w/', self::modernized('/b(*COMMIT:c)(?:)(?=a)\w/'));
    }

    /**
     * A reference repeated from zero after the first character takes that
     * character back: with the brackets around the alternatives of the group
     * repeated no time taken off, the interpreter looks for a "y".
     */
    #[Test]
    public function test_a_group_repeated_no_time_beside_a_reference_that_may_be_skipped_is_left_as_written(): void
    {
        $pattern = '/(?=(?:(?:x|y)){0})a\1?(b)?/';
        $modern = '/(?=(?:x|y){0})a\1?(b)?/';
        $this->assertSame([1, 0], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern($modern), 'a')]);

        foreach ([null, PcreTarget::bundledWith(80400), new PcreTarget(80500, '10.50')] as $target) {
            $this->assertSame($pattern, self::modernized($pattern, $target));
        }
    }

    /**
     * A group around one repeated no time that PCRE2 misreads leaves the
     * pattern misread, and as written: the engine finds the "a" once the
     * repeat is out.
     */
    #[Test]
    public function test_a_group_repeated_no_time_in_brackets_is_left_as_written(): void
    {
        $pattern = '/(?=(?:(?:x|y){0})a)[0-9]?/';
        $this->assertSame([0, 1], [preg_match($pattern, 'a'), preg_match('/(?=(?:)a)[0-9]?/', 'a')]);
        $this->assertSame([0, 1], [preg_match(PcreInterpreter::pattern($pattern), 'a'), preg_match(PcreInterpreter::pattern('/(?=(?:)a)[0-9]?/'), 'a')], 'without the JIT');

        foreach ([null, PcreTarget::bundledWith(80400), new PcreTarget(80500, '10.50')] as $target) {
            $this->assertSame($pattern, self::modernized($pattern, $target));
        }
    }

    /**
     * The start options of the pattern count in the reading of its modern
     * spelling: with every start tried, PCRE2 misses nothing.
     */
    #[Test]
    public function test_a_pattern_that_tries_every_start_is_modernized(): void
    {
        foreach (['a', 'ba', 'x', ''] as $subject) {
            $this->assertSame(preg_match('/(*NO_START_OPT)(?=(?:(?:x|y)){0}a).?/', $subject), preg_match('/(*NO_START_OPT)(?=(?:x|y){0}a).?/', $subject), $subject);
        }

        $this->assertSame('/(*NO_START_OPT)(?=(?:x|y){0}a).?/', self::modernized('/(*NO_START_OPT)(?=(?:(?:x|y)){0}a).?/'));
    }

    /**
     * Beside a lookahead whose character PCRE2 looks for in the right place,
     * the item goes on being modernized, and so does the rest.
     */
    #[Test]
    public function test_what_decides_nothing_beside_a_lookahead_is_modernized(): void
    {
        foreach (['/(?=[ab])(?:x){0}a/' => '/(?=[ab])x{0}a/', '/(?=a)(?:x){0}b(?:c)/i' => '/(?=a)x{0}bc/i'] as $pattern => $modernized) {
            foreach (['a', 'ab', 'AB', 'bab', 'x', ''] as $subject) {
                $this->assertSame(preg_match($pattern, $subject), preg_match($modernized, $subject), $pattern.' on "'.$subject.'"');
            }

            $this->assertSame($modernized, self::modernized($pattern));
        }
    }

    private static function modernized(string $pattern, ?PcreTarget $target = null): string
    {
        return RegexParser::create(['cache' => null])->parse($pattern)->accept(new Modernizer($target))->accept(PatternPrinter::asWritten());
    }
}
