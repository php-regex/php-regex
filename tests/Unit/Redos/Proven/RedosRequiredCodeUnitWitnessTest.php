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
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Redos\WitnessCall;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 looks for the code unit every match needs before it tries an
 * attempt, from where the attempt starts: on a subject without it there,
 * the search ends at once, whatever the loop would cost. The witness the
 * analysis publishes holds that code unit after the start of its attempt,
 * the one PCRE2 requires and not a longer literal that would let the
 * pattern match, followed by a character that makes the attempt fail
 * where every way through it to the end matches.
 *
 * Engine (PHP 8.4.28, PCRE2 10.49, the interpreter, pcre.backtrack_limit
 * 100,000, as the confirmed replay runs it): "/^(?:\n|\n)+x+(?>|y)$/"
 * gives up on 8 "\n\n" and "!x", and on no count up to 64 of "\n\n" and
 * "!y", which it rejects at once for want of an "x".
 */
final class RedosRequiredCodeUnitWitnessTest extends TestCase
{
    private const LIMIT = '100000';

    private const MAX_PUMPS = 64;

    /**
     * @param string $refused the suffix of a subject without the code unit, after the lead and the pumps
     */
    #[Test]
    #[DataProvider('provideLoopsBeforeTheCodeUnitPcreRequires')]
    public function test_a_witness_holds_the_code_unit_pcre_requires(string $pattern, string $witness, string $lead, string $pump, string $refused): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertNull(self::givesUpAt($interpreted, $lead, $pump, $refused), \sprintf('Oracle: %s gives up on %s and a pump %s, then %s.', $pattern, json_encode($lead), json_encode($pump), json_encode($refused)));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
        $this->assertSame($witness, $analysis->witness?->render(), $pattern);
        $this->assertSame(WitnessCall::WithMatches, $analysis->witness->call, $pattern);
        $this->assertNotNull(self::givesUpAt($interpreted, $analysis->witness->prefix, $analysis->witness->pump, $analysis->witness->suffix), \sprintf('Oracle: %s does not give up on its witness %s.', $pattern, $witness));
    }

    /**
     * @return iterable<string, array{pattern: string, witness: string, lead: string, pump: string, refused: string}>
     */
    public static function provideLoopsBeforeTheCodeUnitPcreRequires(): iterable
    {
        // The literal a match may end with is not the one it must hold.
        yield 'an optional letter after the required one, anchored' => ['pattern' => '/^(?:\n|\n)+x+(?>|y)$/', 'witness' => '"\n\n" x n . "!x"', 'lead' => '', 'pump' => "\n\n", 'refused' => '!y'];
        yield 'an optional letter after the required one' => ['pattern' => '/(?:a+)*x+(?:|y)$/', 'witness' => '"a" x n . "!x"', 'lead' => '', 'pump' => 'a', 'refused' => '!y'];
        // The loop reads the code unit, and what follows it ends the match.
        yield 'a code unit the loop reads' => ['pattern' => '/(?:.|a){0,}b?x++y?+\Z/s', 'witness' => '"aa" x n . "x!"', 'lead' => '', 'pump' => 'aa', 'refused' => ''];
        yield 'a code unit the loop reads, before a lookahead' => ['pattern' => '/(?<=!)(?:[^b]|b(?!c)|a)*x(?>|y)$/D', 'witness' => '"!" . "aa" x n . "x!"', 'lead' => '!', 'pump' => 'aa', 'refused' => ''];
        // PCRE2 requires the last code unit of a literal, and the whole
        // literal lets the pattern match.
        yield 'the last code unit of a literal' => ['pattern' => '/(?<=!)(?:[^b]|a){1,}b?xy/', 'witness' => '"!" . "aa" x n . "!y"', 'lead' => '!', 'pump' => 'aa', 'refused' => ''];
        // The lead stands before the attempt, where PCRE2 does not look.
        yield 'a code unit the lead holds' => ['pattern' => '/(?<=!)(?:a|\d|a){0,}b?\d!/', 'witness' => '"!" . "aa" x n . "!!"', 'lead' => '!', 'pump' => 'aa', 'refused' => ''];
        yield 'a code unit the lead holds, the end of the match undecided' => ['pattern' => '/(?<=!)(?:aa|a){0,}\s?x*(?>y|)!/', 'witness' => '"!" . "aaaa" x n . "\"!"', 'lead' => '!', 'pump' => 'aaaa', 'refused' => ''];
    }

    /**
     * A literal every match ends with, written ahead of a witness that holds
     * the code unit PCRE2 requires, lets the attempt at the start read the
     * run on other ways: here a cost that grows as the square of the run,
     * which exhausts the limit at 5,000 bytes and on no count of pumps up
     * to 64. Such a witness is replayed on 64 pumps at most.
     */
    #[Test]
    public function test_a_witness_with_a_literal_written_ahead_is_replayed_on_64_pumps_at_most(): void
    {
        $pattern = '/(?|(?:\s*?(?!x{0,2}b{1,})(?:[[:alpha:]]\d*|\S*\w??\W++)?|(?>\sa{2,})+?x*(?:x)*?){1,}\b|(\W*){0,}[[:xdigit:]]{1,}+|(?:.+(?!\w{1,}+\w)){1,}+((?:[^b]{2,}?|[ab]?+\d{2,}?){2,}(?<=\w)))?x{2,2}+/ux';
        $interpreted = PcreInterpreter::pattern($pattern);
        $this->assertNull(self::givesUpAt($interpreted, 'xx000', '0000', '!x'), 'Oracle: the pattern gives up on "xx000", "0000" up to 64 times and "!x".');
        $this->assertTrue(self::givesUpOn($interpreted, 'xx000'.str_repeat('0000', 1249).'!x'), 'Oracle: the pattern does not give up on "xx000", 1,249 "0000" and "!x".');

        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(RedosMode::Confirmed, RedosSeverity::Low));
        $this->assertNotTrue($analysis->replayed, $pattern.' is replayed on '.($analysis->witness?->render() ?? 'no witness').'.');
    }

    /**
     * The first count of pumps up to 64 on which preg_match() gives up at
     * the backtrack limit the confirmed replay sets; null when none does.
     * The ini value is restored whatever happens.
     */
    private static function givesUpAt(string $pattern, string $prefix, string $pump, string $suffix): ?int
    {
        for ($pumps = 1; $pumps <= self::MAX_PUMPS; $pumps++) {
            if (self::givesUpOn($pattern, $prefix.str_repeat($pump, $pumps).$suffix)) {
                return $pumps;
            }
        }

        return null;
    }

    /**
     * Whether preg_match() gives up on the subject at the backtrack limit
     * the confirmed replay sets. The ini value is restored whatever happens.
     */
    private static function givesUpOn(string $pattern, string $subject): bool
    {
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', self::LIMIT);

        try {
            return false === @preg_match($pattern, $subject, $matches) && \PREG_BACKTRACK_LIMIT_ERROR === preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $previous ? '1000000' : $previous);
        }
    }
}
