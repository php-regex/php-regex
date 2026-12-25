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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a rule says to write, or to take out, keeps the match with the JIT of
 * the target: before PCRE2 10.43 "/(?:19|1)(?:\d)+99/" finds "1999", and
 * "/(?:19|1)\d+99/" nothing (see JitEarlyFail). Each row names the releases
 * that lose the match (JitReadings).
 */
final class EditsTheJitBefore1043MissesTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * The findings of the shorter pattern a reading is timed on.
     */
    private const FEW = 25;

    private const BEFORE_10_38 = ['10.35', '10.37'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.49'];

    /**
     * @param string       $item    where the finding stands
     * @param string       $edited  the pattern as the finding says to write it
     * @param string       $subject one the JIT of the releases named tells the two apart on
     * @param list<string> $lost    the releases (JitReadings)
     * @param bool         $on1035  whether the JIT of 10.35 is one of them; else it reads the two alike, right or wrong
     */
    #[Test]
    #[DataProvider('provideEditsThatLoseAMatch')]
    public function test_an_edit_the_jit_of_the_target_loses_a_match_of_is_not_given(string $pattern, string $id, string $item, string $edited, string $subject, array $lost = self::BEFORE_10_43, bool $on1035 = true): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost, $on1035);

        foreach (self::targets() as $release => $php) {
            $given = \in_array((int) strpos($pattern, $item) - 1, self::reported($pattern, $id, $php, $release), true);
            $this->assertSame(!self::countsFor($release, $lost), $given, 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, item: string, edited: string, subject: string, lost?: list<string>, on1035?: bool}>
     */
    public static function provideEditsThatLoseAMatch(): iterable
    {
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a repeated group in an atomic one' => ['pattern' => '/(?>(?:9)+1|9)91/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>9+1|9)91/', 'subject' => '9991'];
        yield 'a group repeated lazily in an atomic one' => ['pattern' => '/(?>(?:9)+?)1/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>9+?)1/', 'subject' => '991'];
        yield 'a group nested five deep' => ['pattern' => '/(?:19|1)(((((?:9)))))\d+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?:19|1)((((9))))\d+99/', 'subject' => '19999', 'lost' => self::BEFORE_10_43, 'on1035' => false];
        yield 'an empty group nested five deep' => ['pattern' => '/(?:19|1)(((((?:)))))\d+99/', 'id' => 'regex.lint.group.empty', 'item' => '(?:)', 'edited' => '/(?:19|1)(((())))\d+99/', 'subject' => '1999', 'lost' => self::BEFORE_10_43, 'on1035' => false];
        yield 'an item repeated no time in an alternative' => ['pattern' => '/(b(?:x){0}|)b*b/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(b|)b*b/', 'subject' => 'b'];
        yield 'an item repeated no time before the repeat' => ['pattern' => '/(?:19|1)(?:x){0}\d+99/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'an assertion the match may skip' => ['pattern' => '/(?:b|^)(?=x)?y*b/', 'id' => 'regex.lint.quantifier.assertion', 'item' => '(?=x)', 'edited' => '/(?:b|^)y*b/', 'subject' => 'b'];
        yield 'an optional digit before digits' => ['pattern' => '/(?:19|1)\d?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d?', 'edited' => '/(?:19|1)\d*99/', 'subject' => '199'];
        yield 'one digit or two before digits' => ['pattern' => '/(?:19|1)\d{1,2}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d{1,2}', 'edited' => '/(?:19|1)\d\d*99/', 'subject' => '1999'];
        yield 'an optional group before digits' => ['pattern' => '/(?:19|1)(?:\d)?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:\d)?', 'edited' => '/(?:19|1)\d*99/', 'subject' => '199'];
        yield 'a group counted from two before digits' => ['pattern' => '/(?:19|1)(?:\d){2,3}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:\d){', 'edited' => '/(?:19|1)(?:\d){2}\d*99/', 'subject' => '19199'];
        yield 'an optional group after its character, before an atomic group' => ['pattern' => '/x*(?:x)?(?>9+1|9)91/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:x)?', 'edited' => '/x*(?>9+1|9)91/', 'subject' => '9991', 'lost' => self::BEFORE_10_43, 'on1035' => false];
        yield 'a lazy repeat before another in an atomic group' => ['pattern' => '/(?>9*?9+?)1/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '9*?', 'edited' => '/(?>9+?)1/', 'subject' => '991'];
        yield 'a reference to an empty group' => ['pattern' => '/()(?:19|1)\1\d+99/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/()(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a reference after the repeat' => ['pattern' => '/(\b)(?:19|1)\d+99\1/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/(\b)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'any character or a newline' => ['pattern' => '/(?:19|1)(?:.|\n)+99/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)[\s\S]+99/', 'subject' => '1999'];
        yield 'any character or a newline, captured' => ['pattern' => '/(?:19|1)(.|\n)*99/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)[\s\S]*99/', 'subject' => '199'];
        yield 'any character or a newline, captured five groups deep' => ['pattern' => '/(?:19|1)(((((.|\n)))))\d+99/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)(((([\s\S]))))\d+99/', 'subject' => '19199', 'lost' => self::BEFORE_10_43, 'on1035' => false];
        yield 'a repeated group in an atomic one an atomic one holds' => ['pattern' => '/(?>(?>(?:9)+)1|9)91/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>(?>9+)1|9)91/', 'subject' => '9991'];
        yield 'a group repeated lazily in one repeated possessively' => ['pattern' => '/(?:(?:a)+?a){2,}+b/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:a)', 'edited' => '/(?:a+?a){2,}+b/', 'subject' => 'aaaaab'];
        yield 'a repeated group after a start of line set in the alternative before' => ['pattern' => '/^(?m)x|^(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/^(?m)x|^(?:19|1)\d+99/', 'subject' => "\n1999"];
        yield 'a group counted from two in an atomic one' => ['pattern' => '/(?>(?:a){2,}|a)a/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:a)', 'edited' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'lost' => ['10.42']];
        yield 'an optional group before a repeat in an atomic one' => ['pattern' => '/(?>(?:.)??b*)aa/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:.)', 'edited' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'lost' => ['10.42']];
        yield 'a repeated group five groups deep' => ['pattern' => '/(((((?:19|1)(?:\d)+))))99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(((((?:19|1)\d+))))99/', 'subject' => '1999', 'lost' => ['10.35']];
        yield 'a repeated group after an optional character' => ['pattern' => '/x?(?:[^b])+a/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:[^b])', 'edited' => '/x?[^b]+a/', 'subject' => 'abaa', 'lost' => self::BEFORE_10_38];
        yield 'a group after a run' => ['pattern' => '/x?[^b]+(?:a)/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:a)', 'edited' => '/x?[^b]+a/', 'subject' => 'abaa', 'lost' => self::BEFORE_10_38];
        yield 'a repeated group before a prune' => ['pattern' => '/(?:b)+?(*PRUNE)ab/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'lost' => self::BEFORE_10_50];
        yield 'a group counted possessively before a lazy repeat and a prune' => ['pattern' => '/[xb]{2}(?:b){2}+b+?(*PRUNE)ab/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/[xb]{2}b{2}+b+?(*PRUNE)ab/', 'subject' => 'bbbbbbab', 'lost' => ['10.49']];
        yield 'a repeated group before a named then' => ['pattern' => '/(?:b)+?(*THEN:n)ab/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'lost' => self::BEFORE_10_50];
        yield 'an optional group before a repeat a prune gives up' => ['pattern' => '/(?:.)??b*(*PRUNE)aa/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:.)', 'edited' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'lost' => ['10.42', '10.49']];
    }

    /**
     * A repeat of an item that may match nothing is reported for every
     * target; what to write instead is given where it keeps the match.
     *
     * @param list<string> $lost   the releases whose JIT loses a match on what to write instead (JitReadings)
     * @param bool         $on1035 whether the JIT of 10.35 is one of them; else it reads the two alike
     */
    #[Test]
    #[DataProvider('provideRepeatsOfAnItemThatMayMatchNothing')]
    public function test_a_repeat_to_write_instead_is_given_where_the_jit_reads_it_alike(string $pattern, string $edited, string $hint, string $subject, array $lost, bool $on1035 = true): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost, $on1035);

        foreach (self::targets() as $release => $php) {
            $this->assertSame([self::countsFor($release, $lost) ? null : $hint], self::hints($pattern, $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, edited: string, hint: string, subject: string, lost: list<string>, on1035?: bool}>
     */
    public static function provideRepeatsOfAnItemThatMayMatchNothing(): iterable
    {
        yield 'after a longer alternative, then an anchor' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'edited' => '/(?:b|^)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => self::BEFORE_10_43];
        yield 'an optional character, twice or more' => ['pattern' => '/(?:b|^)(?:x?){2,}b/', 'edited' => '/(?:b|^)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => self::BEFORE_10_43];
        yield 'before an atomic group the JIT enters again' => ['pattern' => '/(?:x*)+(?>9+1|9)91/', 'edited' => '/x*(?>9+1|9)91/', 'hint' => 'Write "x*" instead.', 'subject' => '9991', 'lost' => self::BEFORE_10_43, 'on1035' => false];
        yield 'after the shorter alternative' => ['pattern' => '/(?:^|b)(?:x*)+b/', 'edited' => '/(?:^|b)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => []];
    }

    /**
     * A group that captures nothing is reported for every target; taking it
     * out is advised where it keeps the match, of two groups for the first.
     *
     * @param list<bool>   $removed for each group reported, whether taking it out is advised where a match is lost without them
     * @param list<string> $lost    the releases that lose it (JitReadings)
     */
    #[Test]
    #[DataProvider('provideGroupsThatCaptureNothing')]
    public function test_a_group_that_captures_nothing_is_said_to_go_where_the_jit_reads_the_pattern_alike(string $pattern, string $edited, string $subject, array $removed, array $lost = self::BEFORE_10_43): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost);

        $advice = static fn (bool $removed): string => $removed
            ? 'Remove the group, or check what precedes it: a greedy repeat may take everything the group could read.'
            : 'Check what precedes the group: a greedy repeat may take everything it could read.';
        $id = 'regex.lint.group.alwaysEmptyCapture';
        foreach (self::targets() as $release => $php) {
            $loses = self::countsFor($release, $lost);
            $this->assertSame(array_map(static fn (bool $goes): string => $advice($goes || !$loses), $removed), self::hints($pattern, $php, $release, $id), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, edited: string, subject: string, removed: list<bool>, lost?: list<string>}>
     */
    public static function provideGroupsThatCaptureNothing(): iterable
    {
        yield 'after the longer alternative' => ['pattern' => '/(?:19|1)(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [false]];
        yield 'two of them' => ['pattern' => '/(?:19|1)(9??)(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [true, false]];
        yield 'in brackets of its own' => ['pattern' => '/(?:19|1)(?:(9??))\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [false]];
        yield 'beside an item repeated no time' => ['pattern' => '/(?:19|1)(?:x){0}(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [false]];
        yield 'after the shorter alternative' => ['pattern' => '/(?:1|19)(9??)\d+99/', 'edited' => '/(?:1|19)\d+99/', 'subject' => '1999', 'removed' => [true], 'lost' => []];
        yield 'one repeat that loses a match for another' => ['pattern' => '/(?:19|1)([0-9]*?)\d{2,}99|(?:b|^)(y??)y*b/', 'edited' => '/(?:19|1)\d{2,}99|(?:b|^)y*b/', 'subject' => 'b', 'removed' => [true, false]];
    }

    /**
     * What keeps the match with the JIT of every release is said for every
     * target, in a pattern that holds an item to keep too.
     */
    #[Test]
    #[DataProvider('provideEditsThatKeepTheMatch')]
    public function test_an_edit_every_jit_reads_alike_is_given(string $pattern, string $id, string $item, string $edited, string $subject): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, []);

        foreach (self::targets() as $release => $php) {
            $this->assertContains((int) strpos($pattern, $item) - 1, self::reported($pattern, $id, $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, item: string, edited: string, subject: string}>
     */
    public static function provideEditsThatKeepTheMatch(): iterable
    {
        yield 'a group after the shorter alternative' => ['pattern' => '/(?:1|19)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:1|19)\d+99/', 'subject' => '1999'];
        yield 'a group beside the one to keep' => ['pattern' => '/(?:19|1)(?:\d)+9(?:9)/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?:19|1)(?:\d)+99/', 'subject' => '1999'];
        yield 'an item repeated no time beside a group to keep' => ['pattern' => '/(?:19|1)(?:x){0}(?:\d)+99/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(?:19|1)(?:\d)+99/', 'subject' => '1999'];
        yield 'two digits or three before digits' => ['pattern' => '/(?:19|1)\d{2,3}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d{2,3}', 'edited' => '/(?:19|1)\d{2}\d*99/', 'subject' => '19999'];
        yield 'an empty group before the repeat' => ['pattern' => '/(?:1|19)(?:)\d+99/', 'id' => 'regex.lint.group.empty', 'item' => '(?:)', 'edited' => '/(?:1|19)\d+99/', 'subject' => '1999'];
        yield 'one reference of two' => ['pattern' => '/()(?:19|1)\1\1\d+99/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/()(?:19|1)\1\d+99/', 'subject' => '1999'];
        yield 'any character or a newline, once' => ['pattern' => '/(?:19|1)(?:.|\n)9/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)[\s\S]9/', 'subject' => '1999'];
    }

    /**
     * The pattern is read once for each set of flags it is linted under:
     * under "A" every match starts at the start of the subject, and the JIT
     * loses none.
     */
    #[Test]
    public function test_one_tree_under_two_sets_of_flags_is_read_for_each(): void
    {
        // Oracle: the interpreter finds "1999" four times, and the JIT
        // before 10.43 loses it once, without the brackets and without "A".
        foreach (['/(?:19|1)(?:\d)+99/' => [], '/(?:19|1)(?:\d)+99/A' => [], '/(?:19|1)\d+99/' => self::BEFORE_10_43, '/(?:19|1)\d+99/A' => []] as $read => $lost) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($read), '1999'), $read);
            if (self::runsTheJit()) {
                $this->assertSame(self::runsOneOf($lost) ? [] : [['1999', 0]], JitInAFreshProcess::matches($read, '1999'), $read.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => '10.42']);
        $linter = new PatternLinter($parser->target());
        $tree = $parser->parse('/(?:19|1)(?:\d)+99/');
        $anchored = new RegexNode($tree->pattern, 'A', $tree->delimiter, $tree->getStartPosition(), $tree->getEndPosition());
        $offsets = [];
        foreach ([$tree, $anchored, $tree] as $read) {
            $offsets[] = array_values(array_map(
                static fn (RuleViolation $violation): ?int => $violation->offset,
                array_filter($linter->analyze($read), static fn (RuleViolation $violation): bool => 'regex.lint.group.redundant' === $violation->id),
            ));
        }
        $this->assertSame([[], [8], []], $offsets);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)(?:\d)+99/');
    }

    /**
     * Every finding of a wide pattern asks, and the pattern is read once for
     * them all: sixteen times the findings take about sixteen times as long,
     * where reading it for each took more than 128. The pattern is parsed in
     * what is timed, since a tree keeps its reading.
     */
    #[Test]
    #[DataProvider('provideWidePatterns')]
    public function test_linting_a_wide_pattern_takes_time_in_line_with_its_findings(string $unit, string $id): void
    {
        // Each unit holds an item the rule reports for a later target.
        $this->assertCount(self::FEW, self::reported('/x'.str_repeat($unit, self::FEW).'/', $id, '8.4', '10.44'));

        $regex = Regex::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => '10.42']);
        $lint = static fn (int $units): \Closure => static function () use ($regex, $unit, $units, $id): void {
            $violations = $regex->lint('/x'.str_repeat($unit, $units).'/');
            self::assertNotContains($id, array_map(static fn (RuleViolation $violation): string => $violation->id, $violations));
        };
        $seconds = CpuClock::leastInTurn(['short' => $lint(self::FEW), 'long' => $lint(16 * self::FEW)]);

        $this->assertGreaterThan(3e-4, $seconds['short']);
        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.1f ms for %d findings, %.1f ms for %d.', 1e3 * $seconds['short'], self::FEW, 1e3 * $seconds['long'], 16 * self::FEW));
    }

    /**
     * @return iterable<string, array{unit: string, id: string}>
     */
    public static function provideWidePatterns(): iterable
    {
        yield 'groups to keep' => ['unit' => '|(?:19|1)(?:\d)+99', 'id' => 'regex.lint.group.redundant'];
        yield 'items repeated no time to keep' => ['unit' => '|(?:19|1)(?:x){0}\d+99', 'id' => 'regex.lint.quantifier.zero'];
    }

    /**
     * Oracle: the interpreter reads the two alike, and the JIT reads the
     * pattern as written right, and the edited one otherwise on the releases
     * named alone. Two edits take a capture out: what the whole pattern
     * matches is compared.
     *
     * @param list<string> $lost   the releases (JitReadings)
     * @param bool         $on1035 whether the JIT of 10.35 is asked
     */
    private function assertTheTwoReadAlike(string $pattern, string $edited, string $subject, array $lost, bool $on1035 = true): void
    {
        $matches = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($matches);
        $read = $matches[0] ?? null;
        $matches = self::matchesOf(PcreInterpreter::pattern($edited), $subject);
        $this->assertIsArray($matches);
        $this->assertSame($read, $matches[0] ?? null);

        if (self::runsTheJit() && ($on1035 || !self::runsOneOf(['10.35']))) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject)[0] ?? null);
            $this->assertSame(!self::runsOneOf($lost), $read === (JitInAFreshProcess::matches($edited, $subject)[0] ?? null), 'PCRE2 '.\PCRE_VERSION);
        }
    }

    /**
     * The offsets the rule reports in the pattern, for the PHP and the PCRE2
     * named.
     *
     * @return list<int|null>
     */
    private static function reported(string $pattern, string $id, string $php, string $release): array
    {
        $offsets = [];
        foreach (Regex::create(['cache' => null, 'php_version' => $php, 'pcre_version' => $release])->lint($pattern) as $violation) {
            if ($id === $violation->id) {
                $offsets[] = $violation->offset;
            }
        }

        return $offsets;
    }

    /**
     * What the rule says to do, quantifier.nested turned off, which reports
     * a repeat of a repeat in its place.
     *
     * @return list<string|null>
     */
    private static function hints(string $pattern, string $php, string $release, string $id = 'regex.lint.quantifier.emptyRepeat'): array
    {
        $parser = RegexParser::create(['cache' => null, 'php_version' => $php, 'pcre_version' => $release]);
        $hints = [];
        foreach ((new PatternLinter($parser->target(), rules: ['quantifier.nested' => false]))->analyze($parser->parse($pattern)) as $violation) {
            if ($id === $violation->id) {
                $hints[] = $violation->hint;
            }
        }

        return $hints;
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, mixed>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
