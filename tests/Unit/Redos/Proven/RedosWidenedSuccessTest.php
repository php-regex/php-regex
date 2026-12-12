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

namespace PHPRegex\Tests\Unit\Redos\Proven;

use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The model reads a bounded repeat above the cutoff, or one whose copies
 * read the same input in two ways, as unbounded, and keeps an atomic body
 * other than one run with every way through it. Both widen what the
 * pattern reads, which only adds work to the model, but they also widen
 * what succeeds: "[^x]{0,20}(?:x|\z)" read as "[^x]*(?:x|\z)" accepts
 * whatever follows, where the engine fails once twenty characters are not
 * enough. A loop is set aside when every continuation after it succeeds;
 * read through such a repeat or body, that success is not the engine's,
 * and "^(?:a|a)+[^x]{0,20}(?:x|\z)" was safe (proven) while PHP exhausts
 * its backtrack limit on 20 "a" and 30 "b". A success the model reads
 * exactly still sets the loop aside: "[^x]*", the empty way through
 * ".{0,20}", and the longest run "(?>[^x]*)" commits to. So does a success
 * behind an atomic body the engine cannot fail in: one way through
 * "(?>y|)" reads nothing and asks nothing, and whichever way the engine
 * commits to, the end of the pattern follows.
 *
 * Each row carries its engine fact, measured in the same test: the steps
 * one match attempt needs in the interpreter, auto-possession and start
 * optimizations off (PcreAttemptSteps). PHP 8.4.28, PCRE2 10.49, on 4 then
 * 8 "a" and 30 "b": 1 113 -> 18 873 steps for "^(?:a|a)+[^x]{0,17}(?:x|\z)",
 * 933 -> 15 813 for "^(?:a|a)+(?:[^x]|[^x]){0,3}(?:x|\z)", 631 -> 1 891
 * (3 823 on 12) for "^a*a*[^x]{0,20}(?:x|\z)"; on 4 then 8 "a" and a "!",
 * 46 -> 766 for "^(?:a+)+(?>.+|y)\b", 84 -> 1 404 for "^(?:a+)+(?:.*|y)?+\b", 13 -> 21
 * for "^(?:a|a)+[^x]*(?:x|\z)".
 */
final class RedosWidenedSuccessTest extends TestCase
{
    #[Test]
    #[DataProvider('provideSuccessesTheModelWidens')]
    public function test_a_success_read_through_a_widened_part_does_not_set_a_loop_aside(string $pattern, string $tail, int $short, int $long): void
    {
        $counted = PcreAttemptSteps::pinned(self::withoutStartOptimizations($pattern));
        $shortSteps = PcreAttemptSteps::steps($counted, str_repeat('a', $short).$tail);
        $longSteps = PcreAttemptSteps::steps($counted, str_repeat('a', $long).$tail);
        $this->assertGreaterThanOrEqual(5 * $shortSteps, 2 * $longSteps, \sprintf('Oracle: %s takes %d then %d steps on %d then %d "a" and %s: linear.', $pattern, $shortSteps, $longSteps, $short, $long, json_encode($tail)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertFalse($analysis->isProvenSafe(), $pattern.' is "'.$analysis->headline().'".');
        $this->assertNotSame(RedosComplexity::Linear, $analysis->complexity, $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, tail: string, short: int, long: int}>
     */
    public static function provideSuccessesTheModelWidens(): iterable
    {
        $run = str_repeat('b', 30);

        yield 'a bounded repeat past the cutoff' => ['pattern' => '/^(?:a|a)+[^x]{0,20}(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 8];
        yield 'one past the cutoff' => ['pattern' => '/^(?:a|a)+[^x]{0,17}(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 8];
        yield 'a bounded repeat that must read once' => ['pattern' => '/^(?:a|a)+[^x]{1,20}(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 8];
        yield 'a lazy bounded repeat' => ['pattern' => '/^(?:a|a)+[^x]{0,20}?(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 8];
        yield 'a bounded repeat in a group' => ['pattern' => '/^(?:a|a)+(?:[^x]{0,20})(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 8];
        yield 'a bounded repeat of bounded repeats' => ['pattern' => '/^(?:a|a)+(?:[^x]{1,5}){1,5}(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 6];
        yield 'copies that read the same input in two ways' => ['pattern' => '/^(?:a|a)+(?:[^x]|[^x]){0,3}(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 8];
        // A first alternative that may fail: the group may try "y".
        yield 'an atomic body kept with every way through it' => ['pattern' => '/^(?:a+)+(?>.+|y)\b/', 'tail' => '!', 'short' => 4, 'long' => 8];
        // The possessive repeat commits to ".*", after which no word
        // boundary holds before the "!".
        yield 'a possessive repeat kept with every way through it' => ['pattern' => '/^(?:a+)+(?:.*|y)?+\b/', 'tail' => '!', 'short' => 4, 'long' => 8];
        // Two loops over the same "a": a polynomial link, set aside as well
        // when its second loop reads on into the widened repeat.
        yield 'a link into a loop before a bounded repeat' => ['pattern' => '/^a*a*[^x]{0,20}(?:x|\z)/', 'tail' => $run, 'short' => 4, 'long' => 12];
        // Under "(*NOTEMPTY)" the engine refuses the empty match "\K"
        // leaves, and the atomic body does not let it try another way.
        yield 'an atomic body that holds \K' => ['pattern' => '/(*NOTEMPTY)^(?:a|a)+(?>\K|)/', 'tail' => '!', 'short' => 4, 'long' => 8];
        yield 'an atomic body that holds \K before another' => ['pattern' => '/(*NOTEMPTY)^(?:a|a)+(?>\K|)(?:x|)(?>b|)/', 'tail' => '!', 'short' => 4, 'long' => 8];
    }

    /**
     * An atomic body the engine may fail in, or fail after, leaves the loop
     * before it exponential. PHP 8.4.28, PCRE2 10.49, on 4 then 8 "a" and a
     * "!", one match attempt: 123 -> 2 043 steps for "^(?:a|a)+(?>y|)$",
     * 153 -> 2 553 for "^(?:a|a)+(?>(?=b)|c)", 93 -> 1 533 for
     * "^(?:a(?>y|)|a)+$".
     */
    #[Test]
    #[DataProvider('provideSuccessesTheEngineMayMiss')]
    public function test_a_success_the_engine_may_miss_leaves_the_loop_exponential(string $pattern, string $tail): void
    {
        $counted = PcreAttemptSteps::pinned(self::withoutStartOptimizations($pattern));
        $short = PcreAttemptSteps::steps($counted, str_repeat('a', 4).$tail);
        $long = PcreAttemptSteps::steps($counted, str_repeat('a', 8).$tail);
        // Twice the "a" take more than eight times the steps: more than a
        // cube.
        $this->assertGreaterThan(8 * $short, $long, \sprintf('Oracle: %s takes %d then %d steps on 4 then 8 "a" and %s.', $pattern, $short, $long, json_encode($tail)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, tail: string}>
     */
    public static function provideSuccessesTheEngineMayMiss(): iterable
    {
        // No way through the first body reads nothing, the empty way through
        // the second asks for a "b", and "$", "\b" or a further round of the
        // loop may fail after the others.
        yield 'an atomic body no way through which reads nothing' => ['pattern' => '/^(?:a|a)+(?>bc|b)/', 'tail' => '!'];
        yield 'an atomic body whose empty way crosses a lookahead' => ['pattern' => '/^(?:a|a)+(?>(?=b)|c)/', 'tail' => '!'];
        yield 'an atomic body before a check' => ['pattern' => '/^(?:a|a)+(?>y|)$/', 'tail' => '!'];
        yield 'an atomic body before a boundary' => ['pattern' => '/^(?:a|a)+(?>y|)\b/', 'tail' => str_repeat('b', 30)];
        yield 'an atomic body a round of the loop ends with' => ['pattern' => '/^(?:a(?>y|)|a)+$/', 'tail' => '!'];
        yield 'two atomic bodies before a check' => ['pattern' => '/^(?:a|a)+(?>y|)(?:x|)(?>b|)$/', 'tail' => '!'];
        // The check stands before the body: the engine may never enter it.
        yield 'a boundary before an atomic body' => ['pattern' => '/^(?:a|a)+\b(?>y|)/', 'tail' => 'b'];
        // Under "(*NOTEMPTY)" the engine refuses an empty match, which "\K"
        // before or after the body may leave.
        yield '\K before an atomic body' => ['pattern' => '/(*NOTEMPTY)^(?:a|a)+\K(?>y|)/', 'tail' => '!'];
        yield '\K after an atomic body' => ['pattern' => '/(*NOTEMPTY)^(?:a|a)+(?>y|)\K/', 'tail' => '!'];
    }

    #[Test]
    #[DataProvider('provideSuccessesTheModelReadsExactly')]
    public function test_a_success_read_exactly_still_sets_a_loop_aside(string $pattern, string $tail): void
    {
        $counted = PcreAttemptSteps::pinned(self::withoutStartOptimizations($pattern));
        $short = PcreAttemptSteps::steps($counted, str_repeat('a', 8).$tail);
        $long = PcreAttemptSteps::steps($counted, str_repeat('a', 16).$tail);
        $this->assertLessThan(5 * $short, 2 * $long, \sprintf('Oracle: %s takes %d then %d steps on 8 then 16 "a" and %s.', $pattern, $short, $long, json_encode($tail)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, tail: string}>
     */
    public static function provideSuccessesTheModelReadsExactly(): iterable
    {
        $run = str_repeat('b', 30);

        yield 'an unbounded run' => ['pattern' => '/^(?:a|a)+[^x]*(?:x|\z)/', 'tail' => $run];
        // The repeat reads nothing on the way to the success.
        yield 'the empty way through a bounded repeat' => ['pattern' => '/^(?:a|a)+.{0,20}/', 'tail' => $run];
        yield 'the longest run an atomic group commits to' => ['pattern' => '/^(?:a|a)+(?>[^x]*)(?:x|\z)/', 'tail' => $run];
    }

    /**
     * PHP 8.4.28, PCRE2 10.49, on 8 then 16 pumps and the tail, one match
     * attempt: 21 -> 37 steps for "^(?:a|a)+(?>y|)", 22 -> 38 for
     * "^(?:a|a)+(?>b*b?)(?:x|)", 20 -> 36 for "^(?:a|a)+(?:bc)*+y?",
     * 35 -> 67 for "^(?:a(?>y|)|a)+", 22 -> 38 for "^(?:a|a)+[^x]{0,20}."
     * under s. Each matches, auto-possession on or off.
     */
    #[Test]
    #[DataProvider('provideSuccessesNothingCanKeepTheEngineFrom')]
    public function test_a_success_the_engine_cannot_miss_sets_a_loop_aside(string $pattern, string $pump, string $tail): void
    {
        $counted = PcreAttemptSteps::pinned(self::withoutStartOptimizations($pattern));
        $short = PcreAttemptSteps::steps($counted, str_repeat($pump, 8).$tail);
        $long = PcreAttemptSteps::steps($counted, str_repeat($pump, 16).$tail);
        $this->assertLessThan(5 * $short, 2 * $long, \sprintf('Oracle: %s takes %d then %d steps on 8 then 16 %s and %s.', $pattern, $short, $long, json_encode($pump), json_encode($tail)));
        // As PHP runs it, auto-possession on: the attempt matches.
        $this->assertSame(1, preg_match($pattern.'A', str_repeat($pump, 16).$tail), 'Oracle: '.$pattern.' matches.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Linear], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, tail: string}>
     */
    public static function provideSuccessesNothingCanKeepTheEngineFrom(): iterable
    {
        $run = str_repeat('b', 30);

        yield 'an atomic body one way through which reads nothing' => ['pattern' => '/^(?:a|a)+(?>y|)/', 'pump' => 'a', 'tail' => $run];
        yield 'an atomic body that reads what the loop reads' => ['pattern' => '/^(?:a|a)+(?>a|)/', 'pump' => 'a', 'tail' => $run];
        yield 'an atomic body before a group allowed nothing' => ['pattern' => '/^(?:a|a)+(?>b*b?)(?:x|)/', 'pump' => 'a', 'tail' => $run];
        yield 'a possessive repeat of a group' => ['pattern' => '/^(?:a|a)+(?:bc)*+y?/', 'pump' => 'a', 'tail' => $run];
        yield 'a repeat of an empty alternative in an atomic body' => ['pattern' => '/^(?:a|a)+(?>(?:y|)+)/', 'pump' => 'a', 'tail' => $run];
        yield 'two atomic bodies in a row' => ['pattern' => '/^(?:a|a)+(?>y|)(?>b|)/', 'pump' => 'a', 'tail' => $run];
        yield 'an atomic body before another, a group between them' => ['pattern' => '/^(?:a|a)+(?>y|)(?:x|)(?>b|)/', 'pump' => 'a', 'tail' => $run];
        yield 'an atomic body before a loop' => ['pattern' => '/^(?:a|a)+(?>y|)b*/', 'pump' => 'a', 'tail' => $run];
        yield 'an atomic body a round of the loop ends with' => ['pattern' => '/^(?:a(?>y|)|a)+/', 'pump' => 'a', 'tail' => $run];
        yield 'an atomic body after one round of a bounded repeat' => ['pattern' => '/^(?:a|a)+[^x]{0,20}(?>y|)/', 'pump' => 'a', 'tail' => $run];
        // Whatever character follows the loop, the dot reads it at once or
        // after the first round of the bounded repeat: only the end of the
        // subject right after the loop fails, once.
        yield 'a success after any character, the end set apart' => ['pattern' => '/^(?:a|a)+[^x]{0,20}./s', 'pump' => 'a', 'tail' => ''];
    }

    /**
     * The pattern with "(*NO_START_OPT)" after the opening delimiter: PCRE2
     * would otherwise give up at once on a subject without a character the
     * pattern requires.
     */
    private static function withoutStartOptimizations(string $pattern): string
    {
        return $pattern[0].'(*NO_START_OPT)'.substr($pattern, 1);
    }
}
