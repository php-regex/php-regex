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
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleTest extends RuleTestCase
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
                    "Unbounded quantifier detected. May cause backtracking on non-matching input. Consider making it possessive (*+) or using atomic groups (?>...). Suggested (verify behavior): Consider using possessive quantifiers or atomic groups to limit backtracking.\n".
                    "Nested unbounded quantifiers detected. This allows exponential backtracking. Consider using atomic groups (?>...) or possessive quantifiers (*+, ++). Suggested (verify behavior): Replace inner quantifiers with possessive variants or wrap them in (?>...).\n".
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
                    "Adjacent quantified tokens with overlapping character sets can cause ambiguous backtracking (e.g., a+a+ or a*a*). Suggested (verify behavior): Merge repetitions, add a delimiter, or make one quantifier possessive to remove ambiguity.\n".
                    "Unbounded quantifier detected. May cause backtracking on non-matching input. Consider making it possessive (*+) or using atomic groups (?>...). Suggested (verify behavior): Consider using possessive quantifiers or atomic groups to limit backtracking.\n\nRead more about possessive quantifiers: https://php-regex.com/tutorial/04-quantifiers/#6-a-note-on-possessive-quantifiers\nRead more about atomic groups: https://php-regex.com/tutorial/08-performance-redos/#use-atomic-groups-\nRead more about catastrophic backtracking: https://php-regex.com/reference/rules/catastrophic-backtracking/",
                ),
            ],
            [
                'Concatenated quantifiers "a*" and "a*" can be optimized: one character set is a subset of the other.',
                24,
                "At offset 0 of the pattern.\nThe first quantifier can match zero times already: consider dropping the whole quantified term.\nRead more: https://php-regex.com/reference/rules/optimal-quantifier-concatenation/",
            ],
        ]);
    }

    #[Test]
    public function test_preg_replace_callback_array(): void
    {
        $this->analyse([__DIR__.'/Fixtures/PregReplaceCallbackArray.php'], [
            [
                'Exponential backtracking (ReDoS): /(a+)+$/',
                20,
                RedosTip::expected(
                    '/(a+)+$/',
                    'critical, exponential (proven)',
                    true,
                    "Unbounded quantifier detected. May cause backtracking on non-matching input. Consider making it possessive (*+) or using atomic groups (?>...). Suggested (verify behavior): Consider using possessive quantifiers or atomic groups to limit backtracking.\n".
                    "Nested unbounded quantifiers detected. This allows exponential backtracking. Consider using atomic groups (?>...) or possessive quantifiers (*+, ++). Suggested (verify behavior): Replace inner quantifiers with possessive variants or wrap them in (?>...).\n".
                    "\n".
                    "Read more about possessive quantifiers: https://php-regex.com/tutorial/04-quantifiers/#6-a-note-on-possessive-quantifiers\n".
                    "Read more about atomic groups: https://php-regex.com/tutorial/08-performance-redos/#use-atomic-groups-\n".
                    'Read more about catastrophic backtracking: https://php-regex.com/reference/rules/catastrophic-backtracking/',
                ),
            ],
            [
                'Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.',
                20,
                "Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.\nRead more: https://php-regex.com/reference/rules/nested-quantifiers-redos-risk/",
            ],
            [
                'Quantified capturing group 1 "(a+)" with "+": only the last iteration\'s capture is retained.',
                20,
                "Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.\nRead more: https://php-regex.com/reference/rules/quantified-capturing-group/",
            ],
        ]);
    }

    #[Test]
    public function test_useless_flag_linter(): void
    {
        $this->analyse([__DIR__.'/Fixtures/UselessFlagFixture.php'], [
            [
                'Flag \'s\' is useless: the pattern contains no unescaped dot outside a character class.',
                20,
                'Read more: https://php-regex.com/reference/rules/useless-flag-s-dotall/',
            ],
        ]);
    }

    #[Test]
    public function test_redos_with_links(): void
    {
        $this->analyse([__DIR__.'/Fixtures/RedosFixture.php'], [
            [
                'Exponential backtracking (ReDoS): /(a+)+$/',
                20,
                RedosTip::expected(
                    '/(a+)+$/',
                    'critical, exponential (proven)',
                    true,
                    "Unbounded quantifier detected. May cause backtracking on non-matching input. Consider making it possessive (*+) or using atomic groups (?>...). Suggested (verify behavior): Consider using possessive quantifiers or atomic groups to limit backtracking.\n".
                    "Nested unbounded quantifiers detected. This allows exponential backtracking. Consider using atomic groups (?>...) or possessive quantifiers (*+, ++). Suggested (verify behavior): Replace inner quantifiers with possessive variants or wrap them in (?>...).\n".
                    "\n".
                    "Read more about possessive quantifiers: https://php-regex.com/tutorial/04-quantifiers/#6-a-note-on-possessive-quantifiers\n".
                    "Read more about atomic groups: https://php-regex.com/tutorial/08-performance-redos/#use-atomic-groups-\n".
                    'Read more about catastrophic backtracking: https://php-regex.com/reference/rules/catastrophic-backtracking/',
                ),
            ],
            [
                'Nested quantifiers in capturing group 1 "(a+)" can cause catastrophic backtracking.',
                20,
                "Consider atomic groups (?>...) or possessive quantifiers — verify the rewrite still matches everything you need.\nRead more: https://php-regex.com/reference/rules/nested-quantifiers-redos-risk/",
            ],
            [
                'Quantified capturing group 1 "(a+)" with "+": only the last iteration\'s capture is retained.',
                20,
                "Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.\nRead more: https://php-regex.com/reference/rules/quantified-capturing-group/",
            ],
        ]);
    }

    /**
     * Two findings of one rule on one line: each message keeps the piece it
     * quotes, the place goes to the tip, so a baseline keeps its entries
     * when the pattern changes before them.
     */
    #[Test]
    public function test_a_lint_finding_says_its_offset_in_the_tip(): void
    {
        $this->analyse([__DIR__.'/Fixtures/FindingsNameTheirPlaceFixture.php'], [
            [
                'Quantifier in "a{1}" is redundant; it matches exactly once.',
                20,
                "At offset 0 of the pattern.\nRemove the {1} quantifier; it does not change the match.\nRead more: https://php-regex.com/reference/rules/useless-quantifier/",
            ],
            [
                'Quantifier in "b{1}" is redundant; it matches exactly once.',
                20,
                "At offset 4 of the pattern.\nRemove the {1} quantifier; it does not change the match.\nRead more: https://php-regex.com/reference/rules/useless-quantifier/",
            ],
            // The label of a group whose number another group shares says
            // where the group starts, and stays in the message: the two
            // findings read apart by it, the tip names no other offset.
            [
                'Quantified capturing group 1 "(a)" at offset 3 with "*": only the last iteration\'s capture is retained.',
                21,
                "Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.\nRead more: https://php-regex.com/reference/rules/quantified-capturing-group/",
            ],
            [
                'Quantified capturing group 1 "(a)" at offset 8 with "*": only the last iteration\'s capture is retained.',
                21,
                "Use a non-capturing group (?:...) for the repetition and capture the whole match, or restructure the pattern.\nRead more: https://php-regex.com/reference/rules/quantified-capturing-group/",
            ],
        ]);
    }

    #[Test]
    public function test_redos_is_reported_under_one_identifier_whatever_the_severity(): void
    {
        // The class lives in the message ("Exponential …", "Polynomial …"), not in the identifier.
        // Line 28, /[0-9]+/, is proven linear and no longer reported.
        $this->assertSame(
            [[23, 'regex.lint.redos'], [24, 'regex.lint.redos']],
            [
                ...$this->identifiersOf(__DIR__.'/Fixtures/MyClass.php', 'Exponential backtracking (ReDoS): '),
                ...$this->identifiersOf(__DIR__.'/Fixtures/MyClass.php', 'Polynomial backtracking (ReDoS): '),
            ],
        );
    }

    #[Test]
    public function test_lint_keeps_its_identifiers(): void
    {
        $this->assertSame(
            [[20, 'regex.lint.flag.useless.s']],
            $this->identifiersOf(__DIR__.'/Fixtures/UselessFlagFixture.php', ''),
        );
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'checks' => [
                'lint' => ['enabled' => true],
                'redos' => ['enabled' => true, 'threshold' => 'low'], // Report all ReDoS issues for testing
                'optimizations' => ['enabled' => false],
            ],
        ]);
    }

    /**
     * @return list<array{int|null, string|null}>
     */
    private function identifiersOf(string $file, string $messagePrefix): array
    {
        $errors = array_values(array_filter(
            $this->gatherAnalyserErrors([$file]),
            static fn (Error $error): bool => str_starts_with($error->getMessage(), $messagePrefix),
        ));
        usort($errors, static fn (Error $a, Error $b): int => ($a->getLine() ?? 0) <=> ($b->getLine() ?? 0));

        return array_map(static fn (Error $error): array => [$error->getLine(), $error->getIdentifier()], $errors);
    }
}
