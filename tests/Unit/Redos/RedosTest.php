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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosSeverity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RedosTest extends TestCase
{
    /**
     * Test ReDoS analysis reduces severity for recursion with possessives.
     */
    #[Test]
    public function test_redos_recursion_with_possessives_reduced_severity(): void
    {
        $analyzer = new RedosAnalyzer();
        // Pattern with recursion and possessives: \{args\.((?:[^\{\}\}]++|(?R))*)\}
        $result = $analyzer->analyze('/\{args\.((?:[^\{\}\}]++|(?R))*)\}/');

        // Should be MEDIUM, not CRITICAL, due to possessives and recursion handling
        $this->assertSame(RedosSeverity::Medium, $result->severity);
    }

    /**
     * The lexer of a type, whose possessive runs stand in a loop beside the
     * recursion. PCRE2 10.44 and 10.50 read each "{}" with one empty round
     * or none, so sixteen "!{}" after a "{" are read in 2^16 ways before the
     * attempt fails; 10.39 to 10.42 read them once.
     */
    #[Test]
    public function test_redos_recursion_over_possessive_runs_follows_the_release(): void
    {
        $pattern = '{(\\s++|\\((?:[^()]*+|(?R))*\\)(?: *: *[^ ]++)?|<(?:[^<>]*+|(?R))*>|\\{(?:[^{}]*+|(?R))*\\})}';
        $this->assertSame(1, preg_match($pattern, '{'.str_repeat('!{}', 4)), 'Oracle: a short subject matches past its first brace.');
        $doubles = PcreTarget::runtime()->pcreAtLeast('10.43');
        $matched = @preg_match('{(*NO_JIT)'.substr($pattern, 1), '{'.str_repeat('!{}', 32));
        $error = preg_last_error();
        $this->assertSame($doubles ? [false, \PREG_BACKTRACK_LIMIT_ERROR] : [1, \PREG_NO_ERROR], [$matched, $error], 'Oracle: 97 bytes are past the default limit, or not.');

        $result = (new RedosAnalyzer())->analyze($pattern);

        if ($doubles) {
            $this->assertSame(RedosSeverity::Critical, $result->severity);
            $this->assertSame('Exponential backtracking (proven)', $result->headline());
            $this->assertSame('"{" . "!{}" x n', $result->witness?->render());
        } else {
            $this->assertContains($result->severity, [RedosSeverity::Safe, RedosSeverity::Low, RedosSeverity::Medium], 'Expected ReDoS severity to be SAFE, LOW, or MEDIUM for Symfony route requirements.');
        }
    }

    #[Test]
    public function test_redos_nested_quantifiers_critical(): void
    {
        $analyzer = new RedosAnalyzer();
        $result = $analyzer->analyze('/(\\D+)*[12]/');

        $this->assertSame(RedosSeverity::Critical, $result->severity);
    }
}
