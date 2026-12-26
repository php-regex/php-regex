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
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How a pattern that opens on a lookahead is written decides which
 * character PCRE2 looks for: "/(?=a)x{0}A/i" finds nothing in "a", where
 * "/(?=a)A/i" finds it, and "/(?=a|A)x{0}A/" finds "A", where
 * "/(?=[aA])x{0}A/" finds nothing. The optimizer leaves such a pattern as
 * written, whether or not the options ask the automata to check the
 * rewrite, which refuse to read the pattern. So it does where a
 * "(*COMMIT)" runs before the first character read: "/(*COMMIT)x{0}a/"
 * finds nothing in "ba", where "/(*COMMIT)a/" finds the "a".
 */
final class ZeroRepeatSearchTest extends TestCase
{
    /**
     * @param string|null $before the first PCRE2 that finds the same with either spelling, null where none does
     */
    #[Test]
    #[DataProvider('provideSpellingsThatDecideTheSearch')]
    public function test_a_spelling_that_decides_the_search_stays(string $pattern, string $rewritten, string $subject, int $found, ?string $before): void
    {
        $decides = null === $before || !PcreTarget::runtime()->pcreAtLeast($before);
        foreach (['JIT' => [$pattern, $rewritten], 'interpreter' => [PcreInterpreter::pattern($pattern), PcreInterpreter::pattern($rewritten)]] as $run => [$written, $other]) {
            $this->assertSame($decides, preg_match($written, $subject) !== preg_match($other, $subject), \sprintf('Oracle: %s and %s with the %s.', $pattern, $rewritten, $run));
            if ($decides) {
                $this->assertSame($found, preg_match($written, $subject), \sprintf('Oracle: %s with the %s.', $pattern, $run));
            }
        }

        foreach (null === $before ? ['10.44', '10.45', '10.50'] : ['10.42', '10.44'] as $release) {
            $this->assertSame($pattern, self::optimized($pattern, $release, false), $release);
            $this->assertSame($pattern, self::optimized($pattern, $release, true), $release.', checked');
        }

        if (null !== $before) {
            $this->assertSame($rewritten, self::optimized($pattern, $before, false), $before);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, rewritten: string, subject: string, found: int, before: string|null}>
     */
    public static function provideSpellingsThatDecideTheSearch(): iterable
    {
        yield 'the other case' => ['pattern' => '/(?=a)x{0}A/i', 'rewritten' => '/(?=a)A/i', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'the other case, a group' => ['pattern' => '/(?=a)(?:xy){0,0}A/i', 'rewritten' => '/(?=a)A/i', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'the other case, the item written as what follows' => ['pattern' => '/(?=a)A{0}A/i', 'rewritten' => '/(?=a)A/i', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'the other case, the rest rewritten' => ['pattern' => '/(?=a)x{0}A[0-9]?/i', 'rewritten' => '/(?=a)A\d?/i', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'the other case, an alternation written as a class' => ['pattern' => '/(?:a|b){0}(?=a)A/i', 'rewritten' => '/[ab]{0}(?=a)A/i', 'subject' => 'a', 'found' => 1, 'before' => null];
        yield 'the other case, a capture written as a class' => ['pattern' => '/(a|b){0}(?=a)A/i', 'rewritten' => '/([ab]){0}(?=a)A/i', 'subject' => 'a', 'found' => 1, 'before' => null];
        yield 'both cases in the lookahead, before a repeat of no copies' => ['pattern' => '/(?=a|A)x{0}A/', 'rewritten' => '/(?=[aA])x{0}A/', 'subject' => 'A', 'found' => 1, 'before' => null];
        yield 'both cases in the lookahead, before an optional character' => ['pattern' => '/(?=a|A)b?A/', 'rewritten' => '/(?=[aA])b?A/', 'subject' => 'A', 'found' => 1, 'before' => null];
        yield 'both cases in the lookahead, after a repeat of no copies' => ['pattern' => '/x{0}(?=a|A)b?A/', 'rewritten' => '/x{0}(?=[aA])b?A/', 'subject' => 'A', 'found' => 1, 'before' => null];
        yield 'an empty group before the lookahead' => ['pattern' => '/(?:)(?=a)b?A/i', 'rewritten' => '/(?=a)b?A/i', 'subject' => 'a', 'found' => 1, 'before' => null];
        yield 'a group repeated no time in the lookahead' => ['pattern' => '/(?=(?:x|y){0})a?/', 'rewritten' => '/(?=)a?/', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'a capture repeated no time in the lookahead' => ['pattern' => '/(?=(x|y){0})a?/', 'rewritten' => '/(?=([xy]){0})a?/', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'a group repeated no time, alone in a group' => ['pattern' => '/(?=(?:(?:x|y){0})a).?/', 'rewritten' => '/(?=a).?/', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'an empty group before a condition repeated no time' => ['pattern' => '/(?:)(?=(?(R)x|y){0}a).?/', 'rewritten' => '/(?=(?(R)x|y){0}a).?/', 'subject' => 'a', 'found' => 1, 'before' => null];
        yield 'an empty group before a condition on the version' => ['pattern' => '/(?:)(?=(?(VERSION>=10.0)x|y){0}a).?/', 'rewritten' => '/(?=(?(VERSION>=10.0)x|y){0}a).?/', 'subject' => 'a', 'found' => 1, 'before' => null];
        yield 'an empty group before a condition on a lookahead' => ['pattern' => '/(?:)(?=(?(?!z)x|y){0}a).?/', 'rewritten' => '/(?=(?(?!z)x|y){0}a).?/', 'subject' => 'a', 'found' => 1, 'before' => null];
        yield 'an empty group before a condition whose second branch is anchored' => ['pattern' => '/(?:)(?(R)x|^){0}a/', 'rewritten' => '/(?(R)x|^){0}a/', 'subject' => 'ba', 'found' => 1, 'before' => null];
        yield 'a character past ASCII of the same first byte in each alternative' => ['pattern' => '/(?=(?:x|é){0}|(?:x|è){0})a?/u', 'rewritten' => '/(?=)a?/u', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'a letter of three cases after the first character and a mark' => ['pattern' => '/(?=(?:x|y){0})(*MARK:m)ak?/iu', 'rewritten' => '/(?=)(*MARK:m)ak?/iu', 'subject' => 'a', 'found' => 0, 'before' => null];
        yield 'an empty group before a commitment with a name' => ['pattern' => '/(?:)(*COMMIT:c)(?=a)\w/', 'rewritten' => '/(*COMMIT:c)(?=a)\w/', 'subject' => 'ba', 'found' => 0, 'before' => null];
        yield 'a group repeated no time before a commitment with a name' => ['pattern' => '/(?:x|y){0}(*COMMIT:c)(?=a)\w/', 'rewritten' => '/(*COMMIT:c)(?=a)\w/', 'subject' => 'ba', 'found' => 0, 'before' => null];
        yield 'an empty group before a commitment in the lookahead' => ['pattern' => '/(?:)(?=(*COMMIT:c)a)\w/', 'rewritten' => '/(?=(*COMMIT:c)a)\w/', 'subject' => 'ba', 'found' => 0, 'before' => null];
        yield 'an item repeated no time after a commitment' => ['pattern' => '/(*COMMIT)x{0}a/', 'rewritten' => '/(*COMMIT)a/', 'subject' => 'ba', 'found' => 0, 'before' => null];
        yield 'a DEFINE repeated no time after a commitment' => ['pattern' => '/(*COMMIT)a(?(DEFINE)x){0}/', 'rewritten' => '/(*COMMIT)a/', 'subject' => 'ba', 'found' => 0, 'before' => null];
        yield 'both cases as alternatives after a commitment' => ['pattern' => '/(*COMMIT:c)(?:a|A)/', 'rewritten' => '/(*COMMIT:c)[aA]/', 'subject' => 'ba', 'found' => 0, 'before' => null];
        yield 'the same character' => ['pattern' => '/(?=a)x{0}a/', 'rewritten' => '/(?=a)a/', 'subject' => 'a', 'found' => 0, 'before' => '10.45'];
        yield 'the only accept of the pattern' => ['pattern' => '/(?=a)b?a(?:(*ACCEPT)){0}/', 'rewritten' => '/(?=a)b?a/', 'subject' => 'a', 'found' => 1, 'before' => '10.45'];
        yield 'an empty group before the same character' => ['pattern' => '/(?:)(?=a)b?a[0-9]?/', 'rewritten' => '/(?=a)b?a\d?/', 'subject' => 'a', 'found' => 1, 'before' => '10.45'];
    }

    /**
     * A flag nothing in the pattern reads goes alone: PCRE2 looks for the
     * same character without it.
     */
    #[Test]
    public function test_a_flag_nothing_reads_goes_beside_a_spelling_that_stays(): void
    {
        foreach (['a', 'A', 'xa', ''] as $subject) {
            $this->assertSame(preg_match('/(?=a)x{0}A/is', $subject), preg_match('/(?=a)x{0}A/i', $subject), \sprintf('Oracle: "%s".', $subject));
        }

        foreach ([false, true] as $verify) {
            $this->assertSame('/(?=a)x{0}A/i', self::optimized('/(?=a)x{0}A/is', '10.50', $verify));
        }
    }

    /**
     * Where the item decides nothing, it goes as before.
     */
    #[Test]
    #[DataProvider('provideItemsThatDecideNothing')]
    public function test_an_item_repeated_zero_times_that_decides_nothing_goes(string $pattern, string $without): void
    {
        foreach (['', 'a', 'A', 'b', 'ab', 'ba', 'bab', 'xa'] as $subject) {
            $this->assertSame(preg_match($without, $subject), preg_match($pattern, $subject), \sprintf('Oracle: %s on "%s".', $pattern, $subject));
        }

        foreach (['10.44', '10.45', '10.50'] as $release) {
            $this->assertSame($without, self::optimized($pattern, $release, false), $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideItemsThatDecideNothing(): iterable
    {
        yield 'no lookahead' => ['pattern' => '/bx{0}a/i', 'without' => '/ba/i'];
        yield 'another character' => ['pattern' => '/(?=a)x{0}[ab]/', 'without' => '/(?=a)[ab]/'];
        yield 'a character before the lookahead' => ['pattern' => '/b(?=a)x{0}a/', 'without' => '/b(?=a)a/'];
        yield 'a lookahead that asserts none' => ['pattern' => '/(?=[ab])x{0}a/', 'without' => '/(?=[ab])a/'];
        yield 'two groups, the second alternative of the first starting with what follows both' => ['pattern' => '/(?=(?:x|a){0}(?:x|y){0}a).?/', 'without' => '/(?=a).?/'];
        yield 'a group whose second alternative starts with what follows' => ['pattern' => '/(?=(?:x|a){0}a)[bc]?/', 'without' => '/(?=a)[bc]?/'];
        yield 'a commitment after a character' => ['pattern' => '/b(*COMMIT)x{0}a/', 'without' => '/b(*COMMIT)a/'];
        yield 'a commitment after a caret' => ['pattern' => '/^(*COMMIT)x{0}a/', 'without' => '/^(*COMMIT)a/'];
        yield 'a pruning' => ['pattern' => '/(*PRUNE)x{0}a/', 'without' => '/(*PRUNE)a/'];
        yield 'no start optimization' => ['pattern' => '/(*NO_START_OPT)(?=a)x{0}A/i', 'without' => '/(*NO_START_OPT)(?=a)A/i'];
    }

    private static function optimized(string $pattern, string $release, bool $verify): string
    {
        $optimizer = new Optimizer(RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => $release, 'runtime_pcre_validation' => false]));

        return $optimizer->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $verify))->optimized;
    }
}
