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

namespace PHPRegex\Tests\Unit\Bridge\PHPStan;

use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Linter\Extraction\TargetMarkers;
use PHPRegex\PHPStan\ErrorFactory;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSeverity;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\LineRuleError;
use PHPStan\Rules\TipRuleError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The wording of every error the extension reports: PHPStan baselines hold
 * the messages as they are written, so each one stays word for word.
 */
final class ErrorFactoryTest extends TestCase
{
    #[Test]
    public function test_a_pattern_the_target_refuses_reads_the_first_line_of_the_refusal(): void
    {
        $error = ErrorFactory::invalidForTarget('PHP 8.2 with PCRE2 10.40', "Unknown group (?^)\nat offset 2", 'Write it for PCRE2 10.43.', 7);

        $this->assertError('Regex pattern is invalid for PHP 8.2 with PCRE2 10.40: Unknown group (?^).', 'regex.invalidForTarget', 7, 'Write it for PCRE2 10.43.', $error);
        $this->assertError('Regex pattern is invalid for PHP 8.4 with PCRE2 10.44: Done.', 'regex.invalidForTarget', 1, null, ErrorFactory::invalidForTarget('PHP 8.4 with PCRE2 10.44', 'Done.', '', 1));
    }

    #[Test]
    public function test_a_lint_issue_keeps_its_message_and_links_its_rule(): void
    {
        $this->assertError(
            'Quantifier is useless.',
            'regex.lint.quantifier.useless',
            4,
            "Remove it.\nRead more: https://php-regex.com/reference/rules/useless-quantifier/",
            ErrorFactory::lintIssue('regex.lint.quantifier.useless', 'Quantifier is useless.', 'Remove it.', 4),
        );
        $this->assertError('Something.', 'regex.lint.nowhere', 4, null, ErrorFactory::lintIssue('regex.lint.nowhere', 'Something.', null, 4));
    }

    /**
     * A baseline holds the message: the offset of a lint finding goes to
     * the tip, so an edit earlier in the pattern leaves the message alone.
     * The message is the one the rule wrote without its offset, and the
     * quote stays: it tells two findings of one rule apart.
     */
    #[Test]
    public function test_a_lint_issue_moves_its_offset_from_the_message_to_the_tip(): void
    {
        $this->assertError(
            'Quantifier in "b{1}" is redundant; it matches exactly once.',
            'regex.lint.quantifier.useless',
            7,
            "At offset 4 of the pattern.\nRemove it.\nRead more: https://php-regex.com/reference/rules/useless-quantifier/",
            ErrorFactory::lintIssue('regex.lint.quantifier.useless', 'Quantifier in "b{1}" at offset 4 is redundant; it matches exactly once.', 'Remove it.', 7, offset: 4, messageWithoutOffset: 'Quantifier in "b{1}" is redundant; it matches exactly once.'),
        );
        $this->assertError(
            'The pattern has an empty alternative.',
            'regex.lint.alternation.empty',
            7,
            "At offset 0 of the pattern.\nRead more: https://php-regex.com/reference/rules/empty-alternatives/",
            ErrorFactory::lintIssue('regex.lint.alternation.empty', 'The pattern has an empty alternative at offset 0.', null, 7, offset: 0, messageWithoutOffset: 'The pattern has an empty alternative.'),
        );
    }

    /**
     * The message without its offset is the rule's, never read back from
     * the message: a quote that holds the same words as the offset keeps
     * them.
     */
    #[Test]
    public function test_a_lint_issue_keeps_a_quote_that_reads_like_its_offset(): void
    {
        $this->assertError(
            'Concatenated quantifiers "a+" and "[ at offset 0]+" can be optimized: one character set is a subset of the other.',
            'regex.lint.quantifier.concatenation',
            7,
            "At offset 0 of the pattern.\nRead more: https://php-regex.com/reference/rules/optimal-quantifier-concatenation/",
            ErrorFactory::lintIssue(
                'regex.lint.quantifier.concatenation',
                'Concatenated quantifiers "a+" and "[ at offset 0]+" at offset 0 can be optimized: one character set is a subset of the other.',
                null,
                7,
                offset: 0,
                messageWithoutOffset: 'Concatenated quantifiers "a+" and "[ at offset 0]+" can be optimized: one character set is a subset of the other.',
            ),
        );
    }

    /**
     * Only the finding's own place leaves the message: a group whose label
     * says where it starts, as a number two groups share, keeps that offset.
     */
    #[Test]
    public function test_a_lint_issue_keeps_the_offset_of_the_group_it_names(): void
    {
        $this->assertError(
            'Alternation in capturing group 1 "(a|)" at offset 3 has an empty alternative.',
            'regex.lint.alternation.empty',
            7,
            "At offset 6 of the pattern.\nRead more: https://php-regex.com/reference/rules/empty-alternatives/",
            ErrorFactory::lintIssue('regex.lint.alternation.empty', 'Alternation in capturing group 1 "(a|)" at offset 3 has an empty alternative at offset 6.', null, 7, offset: 6, messageWithoutOffset: 'Alternation in capturing group 1 "(a|)" at offset 3 has an empty alternative.'),
        );
    }

    /**
     * A message the rule wrote without its offset, a group named by its
     * number or a finding on the whole pattern, passes as it is, whatever
     * it holds, and the tip says nothing of a place.
     */
    #[Test]
    public function test_a_lint_issue_without_its_offset_in_the_message_passes_unchanged(): void
    {
        $this->assertError(
            'Quantified capturing group 1 "(a)" at offset 3 with "*": only the last iteration\'s capture is retained.',
            'regex.lint.group.quantifiedCapture',
            7,
            "Use a non-capturing group.\nRead more: https://php-regex.com/reference/rules/quantified-capturing-group/",
            ErrorFactory::lintIssue('regex.lint.group.quantifiedCapture', 'Quantified capturing group 1 "(a)" at offset 3 with "*": only the last iteration\'s capture is retained.', 'Use a non-capturing group.', 7, offset: 3),
        );
        $this->assertError(
            "Flag 's' is useless: the pattern contains no unescaped dot outside a character class.",
            'regex.lint.flag.useless.s',
            7,
            'Read more: https://php-regex.com/reference/rules/useless-flag-s-dotall/',
            ErrorFactory::lintIssue('regex.lint.flag.useless.s', "Flag 's' is useless: the pattern contains no unescaped dot outside a character class.", null, 7, offset: null),
        );
    }

    #[Test]
    public function test_an_optimization_quotes_the_pattern_and_its_rewrite(): void
    {
        $this->assertError('Regex pattern can be optimized: "/[0-9]+/"', 'regex.optimization', 9, 'Consider using: /\d+/', ErrorFactory::optimization('/[0-9]+/', '/\d+/', 9));
    }

    #[Test]
    public function test_a_quadratic_search_tip_writes_a_less_than_sign_as_an_escape(): void
    {
        $this->assertError(
            'Quadratic search (ReDoS): /\s+$/',
            'regex.lint.redos.search',
            5,
            "Quadratic search: \\x3C.\nAttack \\x3Cb>.\n\nRead more about catastrophic backtracking: https://php-regex.com/reference/rules/catastrophic-backtracking/",
            ErrorFactory::searchCost('/\s+$/', 'Quadratic search: <.', 'Attack <b>.', 5),
        );
    }

    #[Test]
    public function test_the_markers_that_judge_nothing_say_why(): void
    {
        $unreadable = new TargetMarker('@regex-target', 3, 4, 4, 'php>=banana', null, 'The @regex-target marker "php>=banana" names no version.', 0);
        $this->assertError('The @regex-target marker "php>=banana" names no version.', 'regex.target.invalid', 3, 'Write the versions the code runs on as a Composer constraint after "php", "pcre", or both.', ErrorFactory::unreadableMarker($unreadable));

        $empty = new TargetMarker('@regex-target-next-line', 6, 7, 7, 'php>=9.0', TargetConstraint::phpFrom(90000, null), null, 0);
        $this->assertError('The @regex-target-next-line marker "php>=9.0" keeps no version the project is judged for (PHP 8.2 to 8.4): the patterns it covers are not judged.', 'regex.target.empty', 6, 'Widen the marker to versions of the range, or remove the code it covers if it never runs there.', ErrorFactory::emptyMarker($empty, '8.2 to 8.4'));
    }

    /**
     * A console tag opens on "<" before a letter or "/": that "<" is spelled
     * out, a constraint operator such as "<9" stays as written.
     */
    #[Test]
    public function test_an_empty_marker_keeps_its_constraint_operators_readable(): void
    {
        $empty = new TargetMarker('@regex-target', 4, 1, 1, 'php>=8.1 <9 <b>', TargetConstraint::phpFrom(90000, null), null, 0);

        $this->assertStringContainsString('marker "php>=8.1 <9 \\x3Cb>" keeps no version', ErrorFactory::emptyMarker($empty, '8.2 to 8.4')->getMessage());
    }

    #[Test]
    public function test_malformed_marker_source_is_safe_to_display(): void
    {
        $text = "php>=bad\x1B[2J\x0Bforged\x08\x7F<error>failure</error>\u{202E}";
        $markers = TargetMarkers::read("<?php\n/* @regex-target ".$text." */\n");
        $this->assertCount(1, $markers);
        $this->assertSame($text, $markers[0]->text);
        $this->assertNull($markers[0]->constraint);
        // A marker read from a file ends at a carriage return, as its line
        // does: one made by hand may still hold it.
        $this->assertSame('php>=bad', TargetMarkers::read("<?php\n/* @regex-target php>=bad\rforged */\n")[0]->text);
        $byHand = new TargetMarker('@regex-target', 2, 3, 3, str_replace("\x0B", "\r", $text), null, str_replace("\x0B", "\r", (string) $markers[0]->error), 0);

        foreach (['\\x0B' => $markers[0], '\\r' => $byHand] as $spelled => $marker) {
            $this->assertError(
                'The @regex-target marker holds "php>=bad\\x1B[2J'.$spelled.'forged\\x08\\x7F\\x3Cerror>failure\\x3C/error>\\x{202E}", which names no PHP or PCRE2 version constraint: write "@regex-target php>=8.4", "@regex-target pcre>=10.43" or "@regex-target php>=8.4 pcre>=10.43".',
                'regex.target.invalid',
                2,
                'Write the versions the code runs on as a Composer constraint after "php", "pcre", or both.',
                ErrorFactory::unreadableMarker($marker),
            );
        }
    }

    #[Test]
    public function test_empty_marker_source_is_safe_to_display(): void
    {
        $markers = TargetMarkers::read("<?php\n/* @regex-target php>=9.0\t<10 */\n");
        $this->assertCount(1, $markers);
        $this->assertInstanceOf(TargetConstraint::class, $markers[0]->constraint);

        $this->assertError(
            'The @regex-target marker "php>=9.0\\t<10" keeps no version the project is judged for (PHP 8.2 to 8.4): the patterns it covers are not judged.',
            'regex.target.empty',
            2,
            'Widen the marker to versions of the range, or remove the code it covers if it never runs there.',
            ErrorFactory::emptyMarker($markers[0], '8.2 to 8.4'),
        );
    }

    #[Test]
    public function test_the_verdict_of_an_incomplete_analysis_says_it_was_not_analyzed(): void
    {
        // The oracle: PCRE2 refuses a reversed range; the analysis stops at
        // the library's validation, unfinished, of unknown severity.
        $pattern = '/[z-a]+$/';
        $this->assertFalse(self::runningEngineCompiles($pattern));
        $analysis = (new RedosAnalyzer())->analyze($pattern, new RedosOptions(threshold: RedosSeverity::Low));
        $this->assertSame(RedosProof::NotAnalyzed, $analysis->proof);

        $error = ErrorFactory::redos($pattern, $analysis, null, 1);

        $this->assertInstanceOf(TipRuleError::class, $error);
        $this->assertStringStartsWith("Severity: unknown, not analyzed.\n", $error->getTip());
    }

    private function assertError(string $message, string $identifier, int $line, ?string $tip, IdentifierRuleError $error): void
    {
        $this->assertSame($message, $error->getMessage());
        $this->assertSame($identifier, $error->getIdentifier());
        $this->assertInstanceOf(LineRuleError::class, $error);
        $this->assertSame($line, $error->getLine());
        $this->assertSame($tip, $error instanceof TipRuleError ? $error->getTip() : null);
    }

    private static function runningEngineCompiles(string $pattern): bool
    {
        return false !== @preg_match($pattern, '');
    }
}
