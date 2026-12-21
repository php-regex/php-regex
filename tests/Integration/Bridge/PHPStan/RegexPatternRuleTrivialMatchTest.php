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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan;

use PHPRegex\PHPStan\RegexPatternRule;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * A preg_match() a string function answers alike is reported with the
 * function, once the automata prove they agree on every subject: never for
 * "/^foo$/", which also takes "foo\n", nor for a call that fills $matches,
 * nor for a pattern whose answer moves with the locale (shorthand and POSIX
 * classes, caseless matching, a raw high byte in extended mode), that sets
 * how PCRE runs it (a leading verb), or that reaches one string along two
 * paths (the engine may fail on its backtrack limit).
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleTrivialMatchTest extends RuleTestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/TrivialMatchFixture.php';

    private const LOOSE_FIXTURE = __DIR__.'/Fixtures/TrivialMatchLooseFixture.php';

    /**
     * The PHP the patterns are judged for, null for PHPStan's.
     */
    private ?string $phpVersion = null;

    #[Test]
    public function test_a_string_function_in_disguise_is_reported(): void
    {
        $errors = array_values(array_filter(
            $this->gatherAnalyserErrors([self::FIXTURE]),
            static fn (Error $error): bool => RegexPatternRule::IDENTIFIER_TRIVIAL_MATCH === $error->getIdentifier(),
        ));
        usort($errors, static fn (Error $a, Error $b): int => ($a->getLine() ?? 0) <=> ($b->getLine() ?? 0));

        $this->assertSame([
            [23, "preg_match() with /^https:/ is str_starts_with(\$subject, 'https:')."],
            [24, "preg_match() with /^(?:GET|POST)\\z/ is in_array(\$this->method(), ['GET', 'POST'], true)."],
            [25, "preg_match() with /^foo$/ is in_array(\$subject, ['foo', \"foo\\n\"], true)."],
        ], array_map(static fn (Error $error): array => [$error->getLine(), $error->getMessage()], $errors));

        $this->assertStringContainsString('preg_match() returns 1 or 0', (string) $errors[0]->getTip());
    }

    /**
     * Without strict_types, preg_match() reads an int subject as its
     * digits, where in_array() and === compare without converting: only a
     * subject PHPStan knows to be a string is named a function. The string
     * functions would convert it, but are left to a string subject alike.
     */
    #[Test]
    public function test_a_subject_that_may_be_no_string_is_not_reported(): void
    {
        // Without strict_types the engine is given 1 as "1"; the strict
        // comparisons, in_array(..., true) and ===, do not convert it.
        $this->assertSame(1, preg_match('/^(?:1|2)\z/', (string) 1));
        $this->assertNotContains(1, ['1', '2']);

        $errors = array_values(array_filter(
            $this->gatherAnalyserErrors([self::LOOSE_FIXTURE]),
            static fn (Error $error): bool => RegexPatternRule::IDENTIFIER_TRIVIAL_MATCH === $error->getIdentifier(),
        ));

        $this->assertSame([
            [24, "preg_match() with /^(?:1|2)\\z/ is in_array(\$subject, ['1', '2'], true)."],
        ], array_map(static fn (Error $error): array => [$error->getLine(), $error->getMessage()], $errors));
    }

    /**
     * str_contains(), str_starts_with() and str_ends_with() arrived in PHP
     * 8.0: for an older PHP only a comparison is named.
     */
    #[Test]
    public function test_a_string_function_php_does_not_have_is_not_named(): void
    {
        $this->phpVersion = '7.4';

        $errors = array_values(array_filter(
            $this->gatherAnalyserErrors([self::FIXTURE]),
            static fn (Error $error): bool => RegexPatternRule::IDENTIFIER_TRIVIAL_MATCH === $error->getIdentifier(),
        ));
        usort($errors, static fn (Error $a, Error $b): int => ($a->getLine() ?? 0) <=> ($b->getLine() ?? 0));

        $this->assertSame([
            [24, "preg_match() with /^(?:GET|POST)\\z/ is in_array(\$this->method(), ['GET', 'POST'], true)."],
            [25, "preg_match() with /^foo$/ is in_array(\$subject, ['foo', \"foo\\n\"], true)."],
        ], array_map(static fn (Error $error): array => [$error->getLine(), $error->getMessage()], $errors));
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'phpVersion' => $this->phpVersion,
            'checks' => [
                'lint' => ['enabled' => false],
                'redos' => ['enabled' => false],
                'optimizations' => ['enabled' => true],
            ],
        ]);
    }
}
