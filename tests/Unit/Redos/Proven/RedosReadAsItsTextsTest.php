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
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the model reads as the characters it stands for.
 *
 * A group that reads a few texts only, a quote mostly, makes the pattern the
 * alternation of what follows it after each of them, the reference read as
 * that text: /(['"])(.*?)\1;/ is /(?:"(?:.*?)"|'(?:.*?)');/ for an attempt.
 * "(?(1)a|b)" reads "a" after each of them, and "b" where the group took no
 * part in the match. "\R" reads "\r\n" as one, and never its "\r" alone: a
 * loop over it reads a text in one way, where one over "\r\n", "\r" and
 * "\n" reads each "\r\n" in two.
 */
final class RedosReadAsItsTextsTest extends TestCase
{
    /**
     * The steps of the engine grow as that power of the run on the text of
     * the row, and as much at least on the witness published.
     */
    #[Test]
    #[DataProvider('provideSlowPatterns')]
    public function test_a_reference_to_one_of_a_few_texts_is_read_as_it(string $pattern, string $lead, string $pump, string $after, int $degree): void
    {
        $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 0.3, 'Oracle: '.$pattern.' costs that power of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $message = $pattern.' is "'.$analysis->headline().'"';

        $this->assertSame(RedosProof::Proven, $analysis->proof, $message);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity, $message);
        $this->assertSame($degree, $analysis->degree, $message);
        $this->assertFalse($analysis->isLowerBound, $message);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $message);
        $message .= ' on '.$witness->render();
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $witness->build(40));
        $long = PcreAttemptSteps::steps($counted, $witness->build(80));
        $this->assertGreaterThan(0.85 * 2 ** $degree, $long / $short, \sprintf('Oracle: %s: %d -> %d steps.', $message, $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string, degree: int}>
     */
    public static function provideSlowPatterns(): iterable
    {
        yield 'a quote' => ['pattern' => '/^(["\'])(.*?)\1.*;$/', 'lead' => '\'', 'pump' => '\'\'', 'after' => "\n;", 'degree' => 2];
        yield 'a quote, or none' => ['pattern' => '/^action=\s*(["\']?)([^>\s"\']+)\1[^>]*>$/i', 'lead' => 'action=', 'pump' => '!', 'after' => '>>', 'degree' => 2];
        yield 'a named group' => ['pattern' => '/^(?<quote>["\'`])x*x*\k<quote>$/', 'lead' => '`', 'pump' => 'x', 'after' => '', 'degree' => 2];
        yield 'words, in either case' => ['pattern' => '/^<(script|style)>.*<b>.*<\/\1>$/i', 'lead' => '<style>', 'pump' => '!<b>', 'after' => '!</', 'degree' => 2];
        yield 'a counted run' => ['pattern' => '/^(={1,6})(.+?) *\1#$/', 'lead' => '=', 'pump' => ' ', 'after' => '!#', 'degree' => 2];
        yield 'a group that may read nothing' => ['pattern' => '/^(?:(a)|b)c*c*\1$/', 'lead' => 'b', 'pump' => 'c', 'after' => '', 'degree' => 2];
        yield 'a reference repeated' => ['pattern' => '/^(a|b)\1*\1*$/', 'lead' => 'b', 'pump' => 'b', 'after' => '!', 'degree' => 2];
        yield 'a reference in a lookahead' => ['pattern' => '/^(["\'])(?!\1)x*x*$/', 'lead' => '\'', 'pump' => 'x', 'after' => '!', 'degree' => 2];
        yield 'three groups, what follows read 32 times' => ['pattern' => '/^([a-d])([a-d])([ab])\1\2\3!*!*$/', 'lead' => 'ddbddb', 'pump' => '!', 'after' => '"', 'degree' => 2];
    }

    #[Test]
    #[DataProvider('provideFastPatterns')]
    public function test_a_reference_that_costs_nothing_leaves_the_pattern_safe(string $pattern, string $prefix, string $run, string $tail): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 100).$tail);
        $long = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 200).$tail);
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $this->assertSame('safe (proven)', (new RedosAnalyzer())->analyze($pattern)->headline());
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string, tail: string}>
     */
    public static function provideFastPatterns(): iterable
    {
        yield 'a quoted string' => ['pattern' => '/^(["\'])[^"\']*\1$/', 'prefix' => '"', 'run' => 'a', 'tail' => '!'];
        yield 'an optional quote' => ['pattern' => '/^(\')?\w+\1$/', 'prefix' => "'", 'run' => 'a', 'tail' => '!'];
        // "\1" fails where the group did not match: the loop ends there.
        yield 'a group left out' => ['pattern' => '/^(?:(a)|b)(?:c*\1)+$/', 'prefix' => 'b', 'run' => 'c', 'tail' => '!'];
    }

    /**
     * What the reference reads is not known: a group that reads texts
     * without end, or more than a few; one read after its reference; one
     * another round of the loop may have set; one read in either case where
     * the reference reads one; one of two that share a name. Each pattern
     * costs the square of the run on the text of its row, past the
     * reference, so none is said to be safe.
     */
    #[Test]
    #[DataProvider('provideReferencesLeftUnread')]
    public function test_any_other_reference_is_left_to_the_heuristics(string $pattern, string $lead, string $pump, string $after): void
    {
        $this->assertEqualsWithDelta(2, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 0.3, 'Oracle: '.$pattern.' costs the square of the run.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Heuristic, $analysis->proof, $pattern.' is "'.$analysis->headline().'"');
        $this->assertFalse($analysis->isSafe(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string}>
     */
    public static function provideReferencesLeftUnread(): iterable
    {
        yield 'a run' => ['pattern' => '/^(a+)-\1b*b*$/', 'lead' => 'a-a', 'pump' => 'b', 'after' => '!'];
        yield 'a letter' => ['pattern' => '/^([a-z])-\1b*b*$/', 'lead' => 'a-a', 'pump' => 'b', 'after' => '!'];
        yield 'three groups, what follows read 48 times' => ['pattern' => '/^([a-d])([a-d])([a-c])\1\2\3!*!*$/', 'lead' => 'aaaaaa', 'pump' => '!', 'after' => '"'];
        yield 'a reference before its group' => ['pattern' => '/^(?:\2b*b*|(a)(c))+$/', 'lead' => 'acc', 'pump' => 'b', 'after' => '!'];
        yield 'a group of an earlier round' => ['pattern' => '/^(?:(a)?b*b*\1)+$/', 'lead' => 'a', 'pump' => 'b', 'after' => '!'];
        yield 'a group in either case' => ['pattern' => '/^((?i)a)-\1b*b*$/', 'lead' => 'a-a', 'pump' => 'b', 'after' => '!'];
        yield 'two groups of one name' => ['pattern' => '/^(?J)(?:(?<n>a)|(?<n>b))-\k<n>c*c*$/', 'lead' => 'a-a', 'pump' => 'c', 'after' => '!'];
    }

    /**
     * The reference reads the text its group read, in either case under "i"
     * alone, and fails where the group did not match. The model reads it so:
     * "\1" and "A" are two ways to read a letter under "i", one without, and
     * not known where the group alone is read in either case.
     */
    #[Test]
    public function test_the_texts_are_the_ones_the_engine_reads(): void
    {
        foreach (['aXa' => 1, 'AXa' => 1, 'aXA' => 1, 'bXa' => 0] as $subject => $matches) {
            $this->assertSame($matches, preg_match('/^(a|b)X\1$/i', $subject), 'Oracle: '.$subject);
        }

        $this->assertSame([0, 1], [preg_match('/^((?i)a)X\1$/', 'aXA'), preg_match('/^((?i)a)X\1$/', 'AXA')], 'Oracle: the reference reads the case it was given.');
        $this->assertSame([1, 0], [preg_match('/^(?:(a)|b)\1?$/', 'b'), preg_match('/^(?:(a)|b)\1$/', 'b')], 'Oracle: a reference to a group left out fails.');
        $this->assertSame(1, preg_match('/^(?:(a)?b\1)+$/', 'abaababa'), 'Oracle: each round reads its own group.');
        $this->assertSame(1, preg_match('/^(?:(a)?b\1)+$/', 'ababa'), 'Oracle: a round without the group reads the one of the round before.');

        $this->assertTrue(PcreAttemptSteps::isExponential('/^(a|b)(?:\1|A)+$/i', 'a', 'A', '!'), 'Oracle: under i each "A" is read two ways.');
        $this->assertEqualsWithDelta(1, PcreAttemptSteps::degree('/^(a|b)(?:\1|A)+$/', 'a', 'A', '!'), 0.3, 'Oracle: without it, one way.');
        $this->assertTrue(PcreAttemptSteps::isExponential('/^((?i)a)(?:\1|A)+$/', 'A', 'A', '!'), 'Oracle: two ways again after an "A".');

        $analyzer = new RedosAnalyzer();
        $this->assertSame('Exponential backtracking (proven)', $analyzer->analyze('/^(a|b)(?:\1|A)+$/i')->headline());
        $this->assertSame('safe (proven)', $analyzer->analyze('/^(a|b)(?:\1|A)+$/')->headline());
        $this->assertSame(RedosProof::Heuristic, $analyzer->analyze('/^((?i)a)(?:\1|A)+$/')->proof);
    }

    /**
     * The branch the condition takes on the text of the row costs the engine
     * the square of the run, or twice the steps with each pump.
     */
    #[Test]
    #[DataProvider('provideSlowBranches')]
    public function test_the_branch_of_a_condition_is_read_where_the_group_is_set(string $pattern, string $lead, string $pump, string $after, string $headline): void
    {
        if (str_starts_with($headline, 'Exponential')) {
            $this->assertTrue(PcreAttemptSteps::isExponential($pattern, $lead, $pump, $after), 'Oracle: each pump multiplies the steps of '.$pattern.'.');
        } else {
            $this->assertEqualsWithDelta(2, PcreAttemptSteps::degree($pattern, $lead, $pump, $after), 0.3, 'Oracle: '.$pattern.' costs the square of the run.');
        }

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame($headline, $analysis->headline(), $pattern);
        $this->assertSame([], $analysis->abstractions, $pattern);

        $witness = $analysis->witness;
        $this->assertInstanceOf(RedosWitness::class, $witness, $pattern);
        $counted = PcreAttemptSteps::counted($pattern);
        [$first, $second] = str_starts_with($headline, 'Exponential') ? [8, 10] : [40, 80];
        $short = PcreAttemptSteps::steps($counted, $witness->build($first));
        $long = PcreAttemptSteps::steps($counted, $witness->build($second));
        $this->assertGreaterThan(3.4, $long / $short, \sprintf('Oracle: %s on %s: %d -> %d steps.', $pattern, $witness->render(), $short, $long));
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, after: string, headline: string}>
     */
    public static function provideSlowBranches(): iterable
    {
        yield 'a parenthesis closed where it was opened' => ['pattern' => '/^(\()?(.*?)(?(1)\))(?:::.+)?$/', 'lead' => '', 'pump' => '::', 'after' => "\n!", 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'the branch of the group set' => ['pattern' => '/^(x)?(?(1)a*a*|b)c$/', 'lead' => 'x', 'pump' => 'a', 'after' => '!c', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'the branch of the group left out' => ['pattern' => '/^(x)?(?(1)b|a*a*)c$/', 'lead' => '', 'pump' => 'a', 'after' => '!c', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'a named group' => ['pattern' => '/^(?<quote>["\'])?(?(quote)(?:a|a)+|b)$/', 'lead' => '\'', 'pump' => 'a', 'after' => '!', 'headline' => 'Exponential backtracking (proven)'];
        yield 'a branch that meets the loop where the group is set' => ['pattern' => '/^(x)?(?:(?(1)a|b)|a)+$/', 'lead' => 'x', 'pump' => 'a', 'after' => '!', 'headline' => 'Exponential backtracking (proven)'];
        yield 'no second branch, the group left out' => ['pattern' => '/^(x)?a*(?(1)b)a*$/', 'lead' => '', 'pump' => 'a', 'after' => '!', 'headline' => 'Polynomial backtracking, degree 2 (proven)'];
        yield 'an option of the first branch, in force in the second' => ['pattern' => '/^(x)?(?:(?(1)(?i)c|b)|B)+$/', 'lead' => '', 'pump' => 'B', 'after' => '!', 'headline' => 'Exponential backtracking (proven)'];
    }

    #[Test]
    #[DataProvider('provideFastBranches')]
    public function test_a_branch_the_group_rules_out_costs_nothing(string $pattern, string $prefix, string $run): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 100).'!');
        $long = PcreAttemptSteps::steps($counted, $prefix.str_repeat($run, 200).'!');
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $this->assertSame('safe (proven)', (new RedosAnalyzer())->analyze($pattern)->headline(), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, prefix: string, run: string}>
     */
    public static function provideFastBranches(): iterable
    {
        yield 'one branch at a time' => ['pattern' => '/^(x)?(?:(?(1)a|b)|(?(1)b|a))+$/', 'prefix' => 'x', 'run' => 'a'];
        yield 'one branch at a time, the group left out' => ['pattern' => '/^(x)?(?:(?(1)a|b)|(?(1)b|a))+$/', 'prefix' => '', 'run' => 'a'];
        yield 'a group that read nothing is set' => ['pattern' => '/^(x?)(?:(?(1)a|b)|b)+$/', 'prefix' => '', 'run' => 'b'];
    }

    /**
     * Which branch the condition takes is not known, and the heuristics
     * decide, whatever the engine pays: the cube of the run where the group
     * reads it as the branch does, its square in the branch of the next
     * three, and nothing in the last, whose first branch runs in a recursion
     * alone.
     *
     * @param int<0, max> $degree the power of the run the attempt costs
     */
    #[Test]
    #[DataProvider('provideConditionsLeftUnread')]
    public function test_any_other_condition_is_left_to_the_heuristics(string $pattern, string $lead, string $pump, int $degree): void
    {
        $this->assertEqualsWithDelta($degree, PcreAttemptSteps::degree($pattern, $lead, $pump, '-'), 0.3, 'Oracle: '.$pattern.' costs that power of the run.');

        $this->assertSame(RedosProof::Heuristic, (new RedosAnalyzer())->analyze($pattern)->proof, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, lead: string, pump: string, degree: int<0, max>}>
     */
    public static function provideConditionsLeftUnread(): iterable
    {
        yield 'a group of many texts' => ['pattern' => '/^(\w+)?(?(1)a*a*|b)$/', 'lead' => '0', 'pump' => 'a', 'degree' => 3];
        yield 'a group another round may have set' => ['pattern' => '/^(?:(a)|b(?(1)c*c*|d))+$/', 'lead' => 'ab', 'pump' => 'c', 'degree' => 2];
        yield 'a group after it' => ['pattern' => '/^(?:(?(1)c*c*|d)(a))+$/', 'lead' => 'da', 'pump' => 'c', 'degree' => 2];
        yield 'a lookahead' => ['pattern' => '/^(?(?=a)a*a*|b)$/', 'lead' => '', 'pump' => 'a', 'degree' => 2];
        yield 'a recursion' => ['pattern' => '/^(x)?(?(R)a*a*|b)$/', 'lead' => 'x', 'pump' => 'a', 'degree' => 0];
    }

    #[Test]
    #[DataProvider('provideLinearPatterns')]
    public function test_a_newline_sequence_is_read_one_way(string $pattern, string $run): void
    {
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, str_repeat($run, 100).'!');
        $long = PcreAttemptSteps::steps($counted, str_repeat($run, 200).'!');
        $this->assertLessThan(2.2, $long / $short, \sprintf('Oracle: %s takes %d -> %d steps.', $pattern, $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame('safe (proven)', $analysis->headline(), $pattern);
        $this->assertSame([], $analysis->abstractions);
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideLinearPatterns(): iterable
    {
        yield 'a loop' => ['pattern' => '/^(?:\R)+$/D', 'run' => "\r\n"];
        yield 'a loop, under u' => ['pattern' => '/^\R{2,}$/Du', 'run' => "\r\n"];
        yield 'a bounded repeat' => ['pattern' => '/^(?:\R{1,3}[a-z])+$/D', 'run' => "\r\n\r\na"];
        yield 'a loop of lines' => ['pattern' => '/^(?:[a-z]+\R)+$/D', 'run' => "ab\r\n"];
        yield 'a loop beside a form feed, which \R does not read here' => ['pattern' => '/(*BSR_ANYCRLF)^(?:\R|\f)+$/D', 'run' => "\f"];
        yield 'a loop beside a line separator, a character of three bytes without u' => ['pattern' => '/^(?:\R|\xE2\x80\xA8)+$/D', 'run' => "\u{2028}"];
        yield 'a run that gives one back' => ['pattern' => '/^\s*\R[a-z]$/D', 'run' => "\n"];
    }

    #[Test]
    #[DataProvider('provideExponentialPatterns')]
    public function test_a_loop_over_a_newline_sequence_and_what_it_reads_is_exponential(string $pattern, string $run): void
    {
        $counted = PcreInterpreter::pattern($pattern);
        $this->assertGreaterThan(8 * PcreAttemptSteps::steps($counted, str_repeat($run, 8).'!'), PcreAttemptSteps::steps($counted, str_repeat($run, 12).'!'), 'Oracle: '.$pattern.' doubles its steps with each newline.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame('Exponential backtracking (proven)', $analysis->headline(), $pattern);
        $this->assertInstanceOf(RedosWitness::class, $analysis->witness);
        $this->assertGreaterThan(
            8 * PcreAttemptSteps::steps($counted, $analysis->witness->build(3)),
            PcreAttemptSteps::steps($counted, $analysis->witness->build(6)),
            'Oracle: so it does on '.$analysis->witness->render(),
        );
    }

    /**
     * @return iterable<string, array{pattern: string, run: string}>
     */
    public static function provideExponentialPatterns(): iterable
    {
        yield 'a line feed' => ['pattern' => '/^(?:\R|\n)+$/D', 'run' => "\n"];
        yield 'both characters at once' => ['pattern' => '/^(?:\R|\r\n)+$/D', 'run' => "\r\n"];
        yield 'one after the other' => ['pattern' => '/^(?:\R|\r|\n)+$/D', 'run' => "\r\n"];
        yield 'a form feed' => ['pattern' => '/^(?:\R|\f)+$/D', 'run' => "\f"];
        yield 'a form feed, by the last option' => ['pattern' => '/(*BSR_ANYCRLF)(*BSR_UNICODE)^(?:\R|\f)+$/D', 'run' => "\f"];
        yield 'a line separator, under u' => ['pattern' => '/^(?:\R|\x{2028})+$/Du', 'run' => "\u{2028}"];
    }

    #[Test]
    public function test_two_runs_of_newline_sequences_are_quadratic(): void
    {
        $pattern = '/^#\s*\R+title$/';
        $counted = PcreAttemptSteps::counted($pattern);
        $short = PcreAttemptSteps::steps($counted, '#'.str_repeat("\n", 40).'!title');
        $long = PcreAttemptSteps::steps($counted, '#'.str_repeat("\n", 80).'!title');
        $this->assertGreaterThan(3.4, $long / $short, \sprintf('Oracle: %d -> %d steps.', $short, $long));

        $analysis = (new RedosAnalyzer())->analyze($pattern);

        $this->assertSame(RedosProof::Proven, $analysis->proof);
        $this->assertSame(RedosComplexity::Polynomial, $analysis->complexity);
        $this->assertSame(2, $analysis->degree);
    }
}
