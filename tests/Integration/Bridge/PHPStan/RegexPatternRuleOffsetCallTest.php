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
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The search of preg_match() given an offset other than zero, as a loop
 * that walks the subject through the offset gives it: it starts past the
 * subject's start, where "^" fails, and "\s+$" in "^\s*|\s+$" reads the
 * rest of the run from each of its attempts. preg_match_all() given one
 * runs its loop from there, where "\B" holds between two letters. Reported as
 * regex.lint.redos.search where the offset is not the literal zero, the
 * tip in the words of a call given an offset.
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleOffsetCallTest extends RuleTestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/OffsetCallFixture.php';

    #[Test]
    public function test_search_cost_of_a_call_given_an_offset_is_reported_where_the_offset_may_not_be_zero(): void
    {
        $subject = '!'.str_repeat(' ', 1000).'!';
        $pattern = PcreInterpreter::pattern('/^\s*|\s+$/');
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the search from the start matches the empty string there.');
        $this->assertSame(0, preg_match($pattern, $subject, $matches, 0, 1), 'Oracle: the search from offset 1 finds nothing.');
        $loop = PcreInterpreter::pattern('/\G\B(?:a+\d)?/');
        $run = 'b'.str_repeat('a', 1000);
        $this->assertSame([0, 1000], [preg_match_all($loop, $run), preg_match_all($loop, $run, $matches, 0, 1)], 'Oracle: the loop from the start ends at once, the one from offset 1 matches empty at each position.');
        $attempt = PcreAttemptSteps::pinned('/^\s*|\s+$/');
        $this->assertGreaterThanOrEqual(250, PcreAttemptSteps::steps($attempt, $subject, 251) - PcreAttemptSteps::steps($attempt, $subject, 501), 'Oracle: an attempt past the start does not read the rest of the run.');

        $errors = $this->errorsWithIdentifier(RegexPatternRule::IDENTIFIER_REDOS_SEARCH);
        $this->assertSame(
            [[20, 'Quadratic search (ReDoS): /^\s*|\s+$/'], [23, 'Quadratic search (ReDoS): /^\s*|\s+$/'], [27, 'Quadratic search (ReDoS): /\G\B(?:a+\d)?/'], [29, 'Quadratic search (ReDoS): /^\s*|\s+$/'], [30, 'Quadratic search (ReDoS): /^\s*|\s+$/']],
            array_map(static fn (Error $error): array => [$error->getLine(), $error->getMessage()], $errors),
        );
        $tip = (string) $errors[0]->getTip();
        $this->assertStringContainsString('Quadratic search from an offset', $tip);
        $this->assertStringContainsString('Attack: "!" . " " x n . "!", from offset 1', $tip);
        $this->assertStringContainsString('preg_match_all() given an offset finds an empty match', (string) $errors[2]->getTip());
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'checks' => [
                'lint' => ['enabled' => false],
                'redos' => ['enabled' => true, 'threshold' => 'medium'],
                'optimizations' => ['enabled' => false],
            ],
        ]);
    }

    /**
     * @return list<Error>
     */
    private function errorsWithIdentifier(string $identifier): array
    {
        $errors = array_values(array_filter(
            $this->gatherAnalyserErrors([self::FIXTURE]),
            static fn (Error $error): bool => $identifier === $error->getIdentifier(),
        ));
        usort($errors, static fn (Error $a, Error $b): int => ($a->getLine() ?? 0) <=> ($b->getLine() ?? 0));

        return $errors;
    }
}
