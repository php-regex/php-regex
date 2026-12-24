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
     * recursion: each "{}" is read with one empty round or none, so sixteen
     * "!{}" after a "{" are read in 2^16 ways before the attempt fails.
     */
    #[Test]
    public function test_redos_recursion_over_possessive_runs_is_exponential(): void
    {
        $pattern = '{(\\s++|\\((?:[^()]*+|(?R))*\\)(?: *: *[^ ]++)?|<(?:[^<>]*+|(?R))*>|\\{(?:[^{}]*+|(?R))*\\})}';
        $this->assertSame(1, preg_match($pattern, '{'.str_repeat('!{}', 4)), 'Oracle: a short subject matches past its first brace.');
        $this->assertFalse(@preg_match($pattern, '{'.str_repeat('!{}', 32)), 'Oracle: 97 bytes are past the default limit.');
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());

        $result = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosSeverity::Critical, $result->severity);
        $this->assertSame('Exponential backtracking (proven)', $result->headline());
        $this->assertSame('"{" . "!{}" x n', $result->witness?->render());
    }

    /**
     * Test ReDoS analysis on standard patterns.
     */
    #[Test]
    public function test_redos_nested_quantifiers_critical(): void
    {
        $analyzer = new RedosAnalyzer();
        $result = $analyzer->analyze('/(\\D+)*[12]/');

        $this->assertSame(RedosSeverity::Critical, $result->severity);
    }
}
