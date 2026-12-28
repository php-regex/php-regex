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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RewriteCheck;
use PHPRegex\Parser\Exception\ParserException;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rewrite of a pattern under /x is checked as the optimizer checks every
 * other rewrite: on the $matches it writes, or, where the match solver does
 * not read the pattern or gives up, on whether it reads as the pattern does
 * but for parts proven alone. The strings both match prove nothing, and
 * neither does a check that gave up on its budget, so the suggestion is not
 * made. A rewrite that only respells a class, [0-9] as \d, reads as the
 * pattern does and needs no automaton; a run of x's spelled as a repeat is
 * a part proven alone, and "x|xy" spelled "x(?:y)??" is not, as "x" begins
 * "xy".
 */
final class ExtendedRewriteVerificationTest extends TestCase
{
    /**
     * The match check gives up on its budget, and the run of x's spelled as
     * a repeat keeps the rewrite from reading as the pattern does: the run
     * is proven alone, and the rewrite is suggested. The branches spelled as
     * a lazy option are not.
     */
    #[Test]
    public function test_a_rewrite_the_language_check_gives_up_on_is_suggested_only_when_its_parts_are_proven_alone(): void
    {
        $this->assertSame(['/\d*0\d{14}x{6}$/mx'], $this->suggestions('/[0-9]*0[0-9]{14}xxxxxx$/mx', true));

        $this->assertFalse(self::check()->verify('/[0-9]*0[0-9]{14}(?:x|xy)$/mx', '/\d*0\d{14}(?:x(?:y)??)$/mx'));
    }

    /**
     * The match check steps the threads of both patterns side by side, and
     * settles at once a rewrite whose DFA would need 2^15 states.
     */
    #[Test]
    public function test_a_rewrite_the_match_check_proves_is_suggested_though_the_language_check_gives_up(): void
    {
        $this->assertSame(['/^\d*0\d{14}x{6}$/x'], $this->suggestions('/^[0-9]*0[0-9]{14}xxxxxx$/x', true));
    }

    /**
     * Symfony's URL pattern, whose "{0,1}" the rewrite spells "?": its \pL
     * classes split the alphabet into some two thousand ranges, and the
     * language check gives up on its budget before the table of the DFA is
     * built. The match check proves the rewrite, as it does for the
     * optimizer.
     */
    #[Test]
    public function test_a_rewrite_of_a_large_unicode_pattern_the_match_check_proves_is_suggested(): void
    {
        /** @var string $pattern */
        $pattern = require \dirname(__DIR__, 2).'/Fixtures/Automata/url_validator_pattern.php';
        $optimized = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: true))->optimized;
        $this->assertNotSame($pattern, $optimized, 'The optimizer proves the rewrite.');
        $this->assertStringContainsString('{0,1}', $pattern);
        $this->assertStringNotContainsString('{0,1}', $optimized);

        $this->assertSame([$optimized], $this->suggestions($pattern, true));
        $this->assertSame([$optimized], $this->suggestions($pattern, false), 'Unchecked, the same rewrite is suggested.');
    }

    /**
     * Beside "\K" the match check does not read the pattern, and the part
     * the rewrite changed, eleven hundred \pL spelled as a repeat, has a
     * state for each of them: past the states the check of a rewrite may
     * build, it proves nothing, though the solver's default limits would
     * settle it. Asked for PCRE2 10.50: from 10.45 to 10.49 the JIT may
     * misread a count under u, and the rewrite is not written at all.
     */
    #[Test]
    public function test_a_rewrite_whose_check_outgrows_its_work_is_not_suggested(): void
    {
        $pattern = '/[\pL0-9]*0\K'.str_repeat('\pL', 1100).'$/umx';
        $rewrite = '/[\pL0-9]*0\K\pL{1100}$/umx';
        foreach (['0'.str_repeat('a', 1100), '0'.str_repeat('a', 1099), 'x0'.str_repeat('é', 1100)."\nz", str_repeat('a', 1101), '0'.str_repeat('a', 1100).'0'] as $subject) {
            $this->assertSame(self::span($pattern, $subject), self::span($rewrite, $subject), \strlen($subject).' bytes');
        }

        $this->assertTrue((new LanguageSolver(RegexParser::create(['cache' => null])))->rewritesAlikeInPlace($pattern, $rewrite), 'The default budget settles it.');

        $this->assertSame([], $this->suggestions($pattern, true, '10.50'));
        $this->assertSame([$rewrite], $this->suggestions($pattern, false, '10.50'), 'Unchecked, the rewrite is suggested.');
        $this->assertSame([$rewrite], $this->suggestions($pattern, false, '10.44'));
        $this->assertSame([], $this->suggestions($pattern, false, '10.49'));
    }

    /**
     * Without the "\K", the match check proves the same rewrite, under m,
     * where a target's JIT reads it right.
     */
    #[Test]
    public function test_a_long_run_under_m_is_proven_by_the_match_check(): void
    {
        $pattern = '/[\pL0-9]*0'.str_repeat('\pL', 1100).'$/umx';
        $rewrite = '/[\pL0-9]*0\pL{1100}$/umx';
        foreach (['0'.str_repeat('a', 1100), '0'.str_repeat('a', 1099), 'x0'.str_repeat('é', 1100)."\nz", str_repeat('a', 1101), '0'.str_repeat('a', 1100).'0'] as $subject) {
            $this->assertSame(self::span($pattern, $subject), self::span($rewrite, $subject), \strlen($subject).' bytes');
        }

        $this->assertSame([$rewrite], $this->suggestions($pattern, true, '10.50'));
        $this->assertSame([$rewrite], $this->suggestions($pattern, true, '10.44'));
        $this->assertSame([], $this->suggestions($pattern, true, '10.49'));
    }

    /**
     * The two match the same strings, which proves no $matches: under m the
     * match check proves them alike. Beside "\K" it does not read them, and
     * "x" begins "xy", so the part the rewrite changed is not proven alone
     * either: that rewrite is not proven.
     */
    #[Test]
    public function test_a_rewrite_only_the_strings_matched_agree_on_is_not_suggested(): void
    {
        $this->assertTrue((new LanguageSolver())->equivalent('/[0-9]*0[0-9]{3}(?:x|xy)$/mx', '/\d*0\d{3}(?:x(?:y)??)$/mx')->isEquivalent, 'The two match the same strings.');
        foreach (['0000x', '0000xy', "0000xy\n0000x", "0000x\ny", '0000y', '10123xyy', '0000xxxxxx', "0000xxxxxxx\n120123xxxxxx"] as $subject) {
            foreach ([
                '/[0-9]*0[0-9]{3}(?:x|xy)$/mx' => '/\d*0\d{3}(?:x(?:y)??)$/mx',
                '/[0-9]*0[0-9]{3}\K(?:x|xy)$/mx' => '/\d*0\d{3}\K(?:x(?:y)??)$/mx',
                '/[0-9]*0[0-9]{3}\Kxxxxxx$/mx' => '/\d*0\d{3}\Kx{6}$/mx',
            ] as $pattern => $rewrite) {
                $this->assertSame(self::span($pattern, $subject), self::span($rewrite, $subject), 'Oracle: '.$pattern.' on '.json_encode($subject));
            }
        }

        $this->assertTrue(self::check()->verify('/[0-9]*0[0-9]{3}(?:x|xy)$/mx', '/\d*0\d{3}(?:x(?:y)??)$/mx'));
        $this->assertFalse(self::check()->verify('/[0-9]*0[0-9]{3}\K(?:x|xy)$/mx', '/\d*0\d{3}\K(?:x(?:y)??)$/mx'));
        $this->assertSame(['/\d*0\d{3}\Kx{6}$/mx'], $this->suggestions('/[0-9]*0[0-9]{3}\Kxxxxxx$/mx', true), 'A run of x\'s spelled as a repeat is proven alone.');
    }

    /**
     * A rewrite that only respells a class reads as the pattern does: it is
     * suggested where the match check does not read the pattern.
     */
    #[Test]
    public function test_a_rewrite_reading_alike_is_suggested_where_the_match_check_does_not_read(): void
    {
        foreach (['/[0-9]*0[0-9]{3} \K x$/mx' => '/\d*0\d{3} \K x$/mx', '/[0-9]*0[0-9]{3} x$/mx' => '/\d*0\d{3} x$/mx'] as $pattern => $rewrite) {
            foreach (['0000x', '10123x', "0000xy\n0000x", '0000 x', '000x'] as $subject) {
                $this->assertSame(self::span($pattern, $subject), self::span($rewrite, $subject), 'Oracle: '.$pattern.' on '.json_encode($subject));
            }

            $this->assertSame([$rewrite], $this->suggestions($pattern, true));
        }
    }

    /**
     * /(a|ab)/ and /(ab|a)/ match the same strings, yet on "ab" the first
     * captures "a" and the second "ab": the language check alone proved it.
     */
    #[Test]
    public function test_a_rewrite_the_match_check_refuses_is_not_suggested(): void
    {
        $this->assertTrue((new LanguageSolver())->equivalent('/(a|ab)/x', '/(ab|a)/x')->isEquivalent, 'The two match the same strings.');

        $this->assertFalse(self::check()->verify('/(a|ab)/x', '/(ab|a)/x'));
        $this->assertFalse(self::check()->verify('/ab/x', '/ac/x'));
    }

    /**
     * A rewrite the check cannot read is not proven; a side it cannot even
     * parse raises, which the optimizer takes for no proof.
     */
    #[Test]
    public function test_a_rewrite_the_check_cannot_read_is_not_proven(): void
    {
        $this->assertFalse(self::check()->verify('/(a)\1/x', '/(a)a/x'));
        $this->expectException(ParserException::class);
        self::check()->verify('/a/x', '/(a/x');
    }

    private static function check(): RewriteCheck
    {
        return new RewriteCheck(new LanguageSolver(RegexParser::create(['cache' => null])));
    }

    /**
     * @param string|null $release the PCRE2 the pattern is for, the one that runs without it
     *
     * @return list<string>
     */
    private function suggestions(string $pattern, bool $verify, ?string $release = null): array
    {
        $analysis = new AnalysisService(RegexParser::create(['cache' => null] + (null === $release ? [] : ['pcre_version' => $release])));
        $result = $analysis->suggestOptimizations([new PatternOccurrence($pattern, 'test.php', 1, 'preg_match')], 0, new OptimizerOptions(verifyWithAutomata: $verify));

        return array_values(array_map(static fn (array $suggestion): string => $suggestion['optimization']->optimized, $result));
    }

    /**
     * Where preg_match() finds the first match, as offsets into the
     * subject, or null.
     *
     * @return array{int, int}|null
     */
    private static function span(string $pattern, string $subject): ?array
    {
        $result = preg_match($pattern, $subject, $match, \PREG_OFFSET_CAPTURE);
        self::assertNotFalse($result, $pattern);

        return 1 === $result ? [$match[0][1], $match[0][1] + \strlen($match[0][0])] : null;
    }
}
