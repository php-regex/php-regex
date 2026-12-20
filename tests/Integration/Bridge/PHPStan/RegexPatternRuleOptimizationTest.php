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
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleOptimizationTest extends RuleTestCase
{
    #[Test]
    public function test_rule(): void
    {
        $this->analyse([__DIR__.'/Fixtures/MyClass.php'], [
            [
                'Exponential backtracking (ReDoS): /(a+)+$/',
                23,
                RedosTip::expected(
                    '/(a+)+$/',
                    'critical, exponential (proven)',
                    true,
                    "Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give back what it read: its rounds then read the attack one way.\n".
                    "\n".
                    "Read more about possessive quantifiers: https://php-regex.com/tutorial/04-quantifiers/#6-a-note-on-possessive-quantifiers\n".
                    "Read more about atomic groups: https://php-regex.com/tutorial/08-performance-redos/#use-atomic-groups-\n".
                    'Read more about catastrophic backtracking: https://php-regex.com/reference/rules/catastrophic-backtracking/',
                ),
            ],
            [
                'Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.',
                23,
                "Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.\nRead more: https://php-regex.com/reference/rules/nested-quantifiers-redos-risk/",
            ],
            [
                'Quantified capturing group 1 "(a+)" with "+": only the last iteration\'s capture is retained.',
                23,
                "Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.\nRead more: https://php-regex.com/reference/rules/quantified-capturing-group/",
            ],
            [
                'Polynomial backtracking (ReDoS): /a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a*a...',
                24,
                RedosTip::expected(
                    '/'.str_repeat('a*', 60).'b/',
                    'high, polynomial degree 60 (proven)',
                    true,
                    "Make the risky part possessive, or wrap it in an atomic group (?>...), where no match needs it to give back what it read: the loops after it then read the attack once.\n\nRead more about possessive quantifiers: https://php-regex.com/tutorial/04-quantifiers/#6-a-note-on-possessive-quantifiers\nRead more about atomic groups: https://php-regex.com/tutorial/08-performance-redos/#use-atomic-groups-\nRead more about catastrophic backtracking: https://php-regex.com/reference/rules/catastrophic-backtracking/",
                ),
            ],
            [
                'Concatenated quantifiers "a*" and "a*" at offset 2 can be optimized: one character set is a subset of the other.',
                24,
                "At offset 0 of the pattern.\nThe first quantifier can match zero times already: consider dropping the whole quantified term.\nRead more: https://php-regex.com/reference/rules/optimal-quantifier-concatenation/",
            ],
            [
                'Regex pattern can be optimized: "/[0-9]+/"',
                28,
                'Consider using: /\d+/',
            ],
        ]);
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'checks' => [
                'lint' => ['enabled' => true],
                'redos' => ['enabled' => true, 'threshold' => 'low'],
                'optimizations' => ['enabled' => true],
            ],
        ]);
    }
}
