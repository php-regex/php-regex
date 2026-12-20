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

use PHPRegex\Linter\Advice\RedosHints;
use PHPRegex\Linter\DiagnosticType;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Linter\RedosVerdict;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\ValidationResult;
use PHPRegex\Redos\RedosAnalysis;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosMode;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosSearchCost;
use PHPRegex\Redos\RedosSeverity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A finding of a lint run, read the same way by every report.
 */
final class LintIssueTest extends TestCase
{
    #[Test]
    public function test_a_finding_at_an_occurrence_takes_its_place(): void
    {
        $occurrence = new PatternOccurrence('/a{1}/', 'src/a.php', 3, 'preg_match()', column: 12, fileOffset: 40);

        $issue = LintIssue::at($occurrence, LintSeverity::Style, 'Quantifier is redundant.', 'regex.lint.quantifier.useless', 1, 4, 'Remove it.');

        $this->assertSame(LintSeverity::Style, $issue->severity);
        $this->assertSame('Quantifier is redundant.', $issue->message);
        $this->assertSame('src/a.php', $issue->file);
        $this->assertSame(3, $issue->line);
        $this->assertSame(12, $issue->column);
        $this->assertSame(40, $issue->fileOffset);
        $this->assertSame(1, $issue->offset);
        $this->assertSame(4, $issue->end);
        $this->assertSame('regex.lint.quantifier.useless', $issue->issueId);
        $this->assertSame('Remove it.', $issue->hint);
        $this->assertNull($issue->tip);
        $this->assertSame('preg_match()', $issue->source);
        $this->assertNull($issue->validation);
        $this->assertNull($issue->analysis);
        $this->assertNull($issue->target);
    }

    #[Test]
    public function test_the_identifier_of_an_invalid_pattern_is_its_error_code(): void
    {
        $validation = RegexParser::create()->validate(self::unclosedGroup());
        $this->assertInstanceOf(ErrorCode::class, $validation->errorCode);

        $issue = new LintIssue(LintSeverity::Error, 'Unclosed.', 'a.php', 1, validation: $validation);

        $this->assertNull($issue->issueId);
        $this->assertSame($validation->errorCode->value, $issue->id());
        $this->assertSame('regex.lint.x', (new LintIssue(LintSeverity::Error, 'X.', 'a.php', 1, issueId: 'regex.lint.x', validation: $validation))->id());
        // A pattern refused with no error code of its own is reported as
        // the engine's refusal, as the language server reports it.
        $this->assertSame('regex.pcre.runtime', (new LintIssue(LintSeverity::Error, 'Refused.', 'a.php', 1, validation: new ValidationResult(false, 'Refused.')))->id());
    }

    #[Test]
    public function test_with_file_and_with_target_change_that_alone(): void
    {
        $issue = new LintIssue(LintSeverity::Warning, 'M.', './a.php', 2, 5, 9, 1, 3, 'regex.lint.x', 'H.', 'T.', 'preg_match()');

        $moved = $issue->withFile('a.php');
        $this->assertSame('a.php', $moved->file);
        $this->assertSame('./a.php', $issue->file);
        $this->assertEquals(new LintIssue(LintSeverity::Warning, 'M.', 'a.php', 2, 5, 9, 1, 3, 'regex.lint.x', 'H.', 'T.', 'preg_match()'), $moved);

        $target = ['php' => '8.4', 'pcre' => '10.44', 'guard' => '>=8.4'];
        $judged = $issue->withTarget($target);
        $this->assertSame($target, $judged->target);
        $this->assertNull($issue->target);
        $this->assertEquals(new LintIssue(LintSeverity::Warning, 'M.', './a.php', 2, 5, 9, 1, 3, 'regex.lint.x', 'H.', 'T.', 'preg_match()', target: $target), $judged);
    }

    /**
     * A finding in a pattern built of a constant whose value depends on
     * the system keeps what the pattern says of it, and its pattern,
     * through each copy: the file renamed, the target named, and the copy
     * that holds on that system alone.
     */
    #[Test]
    public function test_a_finding_of_a_pattern_of_one_system_keeps_its_pattern_and_what_it_holds_for(): void
    {
        $occurrence = new PatternOccurrence('~\~', './a.php', 3, 'preg_match()', column: 12, fileOffset: 18, variant: 'DIRECTORY_SEPARATOR is "\"');
        $issue = LintIssue::at($occurrence, LintSeverity::Error, 'No closing delimiter.', 'regex.delimiter.unclosed');

        $this->assertSame('~\~', $issue->pattern);
        $this->assertSame('DIRECTORY_SEPARATOR is "\"', $issue->variant);

        $target = ['php' => '8.4', 'pcre' => '10.44', 'guard' => '>=8.4'];
        foreach ([$issue->withFile('a.php'), $issue->withTarget($target), $issue->onVariantAlone()] as $copy) {
            $this->assertSame('~\~', $copy->pattern);
            $this->assertSame('DIRECTORY_SEPARATOR is "\"', $copy->variant);
        }

        // An error of one system is a warning that names it; the rest is kept.
        $alone = $issue->onVariantAlone();
        $this->assertSame(LintSeverity::Warning, $alone->severity);
        $this->assertSame('No closing delimiter. Holds when DIRECTORY_SEPARATOR is "\".', $alone->message);
        $this->assertSame(['./a.php', 3, 12, 18, 'regex.delimiter.unclosed', 'preg_match()'], [$alone->file, $alone->line, $alone->column, $alone->fileOffset, $alone->issueId, $alone->source]);

        // An info stays one.
        $info = LintIssue::at($occurrence, LintSeverity::Info, 'Kept.', 'regex.lint.x')->onVariantAlone();
        $this->assertSame(LintSeverity::Info, $info->severity);
        $this->assertSame('Kept. Holds when DIRECTORY_SEPARATOR is "\".', $info->message);
    }

    /**
     * A lint finding keeps its message without its own offset, the words a
     * PHPStan baseline holds, through each copy; the copy that holds on one
     * system alone says so in both.
     */
    #[Test]
    public function test_a_finding_keeps_its_message_without_its_offset_through_each_copy(): void
    {
        $occurrence = new PatternOccurrence('/a{1}/', './a.php', 3, 'preg_match()', column: 12, fileOffset: 18, variant: 'PHP_EOL is "\n"');
        $issue = LintIssue::at($occurrence, LintSeverity::Style, 'Quantifier in "a{1}" at offset 0 is redundant.', 'regex.lint.quantifier.useless', 0, 4, messageWithoutOffset: 'Quantifier in "a{1}" is redundant.');

        $target = ['php' => '8.4', 'pcre' => '10.44', 'guard' => '>=8.4'];
        foreach ([$issue, $issue->withFile('a.php'), $issue->withTarget($target)] as $copy) {
            $this->assertSame('Quantifier in "a{1}" is redundant.', $copy->messageWithoutOffset);
        }

        $alone = $issue->onVariantAlone();
        $this->assertSame('Quantifier in "a{1}" at offset 0 is redundant. Holds when PHP_EOL is "\n".', $alone->message);
        $this->assertSame('Quantifier in "a{1}" is redundant. Holds when PHP_EOL is "\n".', $alone->messageWithoutOffset);

        // A finding whose message names no offset of its own has none.
        $this->assertNull(LintIssue::at($occurrence, LintSeverity::Error, 'Unclosed.', 'regex.group.unclosed')->onVariantAlone()->messageWithoutOffset);
    }

    /**
     * A finding in a pattern built of no such constant holds everywhere:
     * it is returned as it is. The state of an argument is no pattern: a
     * finding placed at one holds none.
     */
    #[Test]
    public function test_a_finding_of_a_pattern_of_every_system_is_left_as_it_is(): void
    {
        $issue = LintIssue::at(new PatternOccurrence('/(a/', 'a.php', 3, 'preg_match()'), LintSeverity::Error, 'Unclosed.', 'regex.group.unclosed');

        $this->assertNull($issue->variant);
        $this->assertSame('/(a/', $issue->pattern);
        $this->assertSame($issue, $issue->onVariantAlone());

        $argument = PatternOccurrence::argument('opaque', 'a.php', 3, 12, 18, 'preg_match()', '$re');
        $this->assertNull(LintIssue::at($argument, LintSeverity::Info, 'Built at run time.', 'regex.lint.source.dynamic')->pattern);
    }

    #[Test]
    public function test_a_lint_finding_is_a_lint_diagnostic_with_its_own_severity(): void
    {
        $diagnostic = (new LintIssue(LintSeverity::Style, 'M.', 'a.php', 1, issueId: 'regex.lint.charclass.single', hint: 'Write a.'))->diagnostic();

        $this->assertSame(DiagnosticType::Lint, $diagnostic->type);
        $this->assertSame(LintSeverity::Style, $diagnostic->severity);
        $this->assertSame('M.', $diagnostic->message);
        $this->assertSame('regex.lint.charclass.single', $diagnostic->code);
        $this->assertNull($diagnostic->snippet);
        $this->assertSame('Write a.', $diagnostic->suggestion);
    }

    #[Test]
    public function test_an_invalid_pattern_is_a_syntax_diagnostic_with_its_snippet_and_fix(): void
    {
        $validation = RegexParser::create()->validate(self::unclosedGroup());

        $diagnostic = (new LintIssue(LintSeverity::Error, 'Unclosed.', 'a.php', 1, hint: 'unused', validation: $validation))->diagnostic();

        $this->assertSame(DiagnosticType::Syntax, $diagnostic->type);
        $this->assertSame(LintSeverity::Error, $diagnostic->severity);
        $this->assertSame('Unclosed.', $diagnostic->message);
        $this->assertSame($validation->errorCode?->value, $diagnostic->code);
        $this->assertSame($validation->caretSnippet, $diagnostic->snippet);
        $this->assertSame($validation->hint, $diagnostic->suggestion);
    }

    #[Test]
    public function test_a_pattern_the_grammar_reads_and_the_rules_refuse_is_a_semantic_diagnostic(): void
    {
        $validation = RegexParser::create()->validate('/a{2,1}/');
        $this->assertFalse($validation->isValid);

        $this->assertSame(DiagnosticType::Semantic, (new LintIssue(LintSeverity::Error, 'Reversed.', 'a.php', 1, validation: $validation))->diagnostic()->type);
    }

    #[Test]
    public function test_a_validation_without_an_error_code_gives_a_diagnostic_without_one(): void
    {
        $diagnostic = (new LintIssue(LintSeverity::Error, 'Refused.', 'a.php', 1, validation: new ValidationResult(false, 'Refused.')))->diagnostic();

        $this->assertSame(DiagnosticType::Syntax, $diagnostic->type);
        $this->assertNull($diagnostic->code);
    }

    /**
     * An analysis that found a search cost still gives the ReDoS verdict
     * its own attack: only the search cost issue shows the search's.
     */
    #[Test]
    public function test_a_redos_verdict_shows_its_own_attack_beside_a_search_cost(): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/\s+$/', new RedosOptions(RedosMode::Theoretical, RedosSeverity::Low));
        $this->assertInstanceOf(RedosSearchCost::class, $analysis->searchCost);
        $evidence = RedosVerdict::evidence($analysis);

        $diagnostic = (new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1, issueId: RedosVerdict::ISSUE_ID, analysis: $analysis))->diagnostic();

        $this->assertSame([] === $evidence ? null : implode("\n", $evidence), $diagnostic->snippet);
        $this->assertNotSame(implode("\n", RedosVerdict::searchEvidence($analysis->searchCost, $analysis->pcreVersion)), $diagnostic->snippet);
    }

    #[Test]
    public function test_a_pattern_past_a_limit_is_a_limit_diagnostic(): void
    {
        $validation = RegexParser::create(['max_pattern_length' => 5])->validate('/abcdefgh/');
        $this->assertFalse($validation->isValid);

        $diagnostic = (new LintIssue(LintSeverity::Warning, 'Not analyzed.', 'a.php', 1, validation: $validation))->diagnostic();

        $this->assertSame(DiagnosticType::Limit, $diagnostic->type);
        $this->assertSame(LintSeverity::Warning, $diagnostic->severity);
    }

    /**
     * A proven risk's diagnostic holds its attack, and its suggestion is the
     * one advice of its class.
     */
    #[Test]
    public function test_a_redos_finding_is_a_security_diagnostic_with_its_attack(): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/(a+)+$/', new RedosOptions(RedosMode::Theoretical, RedosSeverity::Low));
        $this->assertNotSame([], RedosVerdict::evidence($analysis));

        $hints = RedosHints::forAnalysis($analysis, '/(a+)+$/');
        $diagnostic = (new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1, issueId: RedosVerdict::ISSUE_ID, hint: implode(' ', $hints), hints: $hints, analysis: $analysis))->diagnostic();

        $this->assertSame(DiagnosticType::Security, $diagnostic->type);
        $this->assertSame(LintSeverity::Warning, $diagnostic->severity);
        $this->assertSame(RedosVerdict::ISSUE_ID, $diagnostic->code);
        $this->assertSame(implode("\n", RedosVerdict::evidence($analysis)), $diagnostic->snippet);
        $this->assertCount(1, $analysis->recommendations);
        $this->assertSame($analysis->recommendations[0], $diagnostic->suggestion);
        $this->assertStringNotContainsString('Suggested (verify behavior)', (string) $diagnostic->suggestion);
    }

    /**
     * A heuristic risk's diagnostic holds what its findings say, and its
     * suggestion is the first rewrite they carry, without the message.
     */
    #[Test]
    public function test_a_heuristic_redos_finding_is_a_security_diagnostic_with_its_messages(): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/(a+)+\1$/', new RedosOptions(RedosMode::Theoretical, RedosSeverity::Low));
        $this->assertNotSame(RedosProof::Proven, $analysis->proof);

        $hints = RedosHints::forAnalysis($analysis, '/(a+)+\1$/');
        $diagnostic = (new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1, issueId: RedosVerdict::ISSUE_ID, hint: implode(' ', $hints), hints: $hints, analysis: $analysis))->diagnostic();

        $this->assertSame(DiagnosticType::Security, $diagnostic->type);
        $this->assertSame(RedosVerdict::ISSUE_ID, $diagnostic->code);
        $this->assertStringContainsString("\nNested unbounded quantifiers detected.", (string) $diagnostic->snippet);
        $this->assertStringNotContainsString('Suggested (verify behavior)', (string) $diagnostic->snippet);
        $suggestions = array_values(array_filter($hints, static fn (string $line): bool => str_starts_with($line, RedosHints::SUGGESTION)));
        $this->assertNotSame([], $suggestions);
        $this->assertSame(substr($suggestions[0], \strlen(RedosHints::SUGGESTION)), $diagnostic->suggestion);
        $this->assertStringNotContainsString('Suggested (verify behavior)', (string) $diagnostic->suggestion);
        $this->assertNotSame($analysis->recommendations[0] ?? null, $diagnostic->suggestion);
    }

    #[Test]
    public function test_a_redos_issue_without_a_suggestion_entry_falls_back_on_its_analysis(): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/(a+)+$/', new RedosOptions(RedosMode::Theoretical, RedosSeverity::Low));

        $diagnostic = (new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1, issueId: RedosVerdict::ISSUE_ID, hint: 'unused', analysis: $analysis))->diagnostic();

        $this->assertSame(['unused'], (new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1, hint: 'unused'))->hints);
        $this->assertSame([], (new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1))->hints);
        $this->assertSame($analysis->recommendations[0], $diagnostic->suggestion);
        $this->assertNull((new LintIssue(LintSeverity::Warning, 'ReDoS.', 'a.php', 1, issueId: RedosVerdict::ISSUE_ID, analysis: new RedosAnalysis(RedosSeverity::High, 10)))->diagnostic()->suggestion);
    }

    #[Test]
    public function test_with_file_keeps_the_hints(): void
    {
        $issue = new LintIssue(LintSeverity::Warning, 'm', 'a.php', 1, hint: 'one two', hints: ['one', 'two']);

        $this->assertSame(['one', 'two'], $issue->withFile('b.php')->hints);
        $this->assertSame('one two', $issue->withFile('b.php')->hint);
    }

    #[Test]
    public function test_a_search_cost_is_a_security_diagnostic_with_its_own_attack(): void
    {
        $analysis = (new RedosAnalyzer(RegexParser::create()))->analyze('/\s+$/', new RedosOptions(RedosMode::Theoretical, RedosSeverity::Low));
        $searchCost = $analysis->searchCost;
        $this->assertInstanceOf(RedosSearchCost::class, $searchCost);

        $diagnostic = (new LintIssue(LintSeverity::Warning, 'Quadratic.', 'a.php', 1, issueId: RedosVerdict::SEARCH_ISSUE_ID, analysis: $analysis))->diagnostic();

        $this->assertSame(DiagnosticType::Security, $diagnostic->type);
        $this->assertSame(RedosVerdict::SEARCH_ISSUE_ID, $diagnostic->code);
        $this->assertSame(implode("\n", RedosVerdict::searchEvidence($searchCost, $analysis->pcreVersion)), $diagnostic->snippet);
        $this->assertNull($diagnostic->suggestion);
    }

    /**
     * Through a call, so that static analysis does not compile it.
     */
    private static function unclosedGroup(): string
    {
        return '/(a/';
    }
}
