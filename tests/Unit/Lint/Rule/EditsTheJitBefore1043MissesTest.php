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
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a rule says to write, or to take out, keeps the match with the JIT of
 * the target: before PCRE2 10.43 "/(?:19|1)(?:\d)+99/" finds "1999", and
 * "/(?:19|1)\d+99/" nothing (see JitEarlyFail).
 */
final class EditsTheJitBefore1043MissesTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    private const BEFORE = [['8.0', '10.35'], ['8.1', '10.39'], ['8.2', '10.40'], ['8.3', '10.42']];

    private const FROM = [['8.3', '10.43'], ['8.4', '10.44'], ['8.5', '10.50']];

    /**
     * @param string $item    where the finding stands
     * @param string $edited  the pattern as the finding says to write it
     * @param string $subject one the JIT of 10.35 to 10.42 tells the two apart on
     */
    #[Test]
    #[DataProvider('provideEditsThatLoseAMatch')]
    public function test_an_edit_the_jit_before_10_43_loses_a_match_of_is_not_given(string $pattern, string $id, string $item, string $edited, string $subject): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace));

        foreach (self::BEFORE as [$php, $release]) {
            $this->assertNotContains((int) strpos($pattern, $item) - 1, self::reported($pattern, $id, $php, $release), 'PCRE2 '.$release);
        }
        foreach (self::FROM as [$php, $release]) {
            $this->assertContains((int) strpos($pattern, $item) - 1, self::reported($pattern, $id, $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, item: string, edited: string, subject: string}>
     */
    public static function provideEditsThatLoseAMatch(): iterable
    {
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a repeated group in an atomic one' => ['pattern' => '/(?>(?:9)+1|9)91/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>9+1|9)91/', 'subject' => '9991'];
        yield 'a group repeated lazily in an atomic one' => ['pattern' => '/(?>(?:9)+?)1/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>9+?)1/', 'subject' => '991'];
        yield 'a group nested five deep' => ['pattern' => '/(?:19|1)(((((?:9)))))\d+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?:19|1)((((9))))\d+99/', 'subject' => '19999'];
        yield 'an empty group nested five deep' => ['pattern' => '/(?:19|1)(((((?:)))))\d+99/', 'id' => 'regex.lint.group.empty', 'item' => '(?:)', 'edited' => '/(?:19|1)(((())))\d+99/', 'subject' => '1999'];
        yield 'an item repeated no time in an alternative' => ['pattern' => '/(b(?:x){0}|)b*b/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(b|)b*b/', 'subject' => 'b'];
        yield 'an item repeated no time before the repeat' => ['pattern' => '/(?:19|1)(?:x){0}\d+99/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'an assertion the match may skip' => ['pattern' => '/(?:b|^)(?=x)?y*b/', 'id' => 'regex.lint.quantifier.assertion', 'item' => '(?=x)', 'edited' => '/(?:b|^)y*b/', 'subject' => 'b'];
        yield 'an optional digit before digits' => ['pattern' => '/(?:19|1)\d?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d?', 'edited' => '/(?:19|1)\d*99/', 'subject' => '199'];
        yield 'one digit or two before digits' => ['pattern' => '/(?:19|1)\d{1,2}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d{1,2}', 'edited' => '/(?:19|1)\d\d*99/', 'subject' => '1999'];
        yield 'an optional group before digits' => ['pattern' => '/(?:19|1)(?:\d)?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:\d)?', 'edited' => '/(?:19|1)\d*99/', 'subject' => '199'];
        yield 'a group counted from two before digits' => ['pattern' => '/(?:19|1)(?:\d){2,3}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:\d){', 'edited' => '/(?:19|1)(?:\d){2}\d*99/', 'subject' => '19199'];
        yield 'an optional group after its character, before an atomic group' => ['pattern' => '/x*(?:x)?(?>9+1|9)91/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:x)?', 'edited' => '/x*(?>9+1|9)91/', 'subject' => '9991'];
        yield 'a lazy repeat before another in an atomic group' => ['pattern' => '/(?>9*?9+?)1/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '9*?', 'edited' => '/(?>9+?)1/', 'subject' => '991'];
        yield 'a reference to an empty group' => ['pattern' => '/()(?:19|1)\1\d+99/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/()(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a reference after the repeat' => ['pattern' => '/(\b)(?:19|1)\d+99\1/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/(\b)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'any character or a newline' => ['pattern' => '/(?:19|1)(?:.|\n)+99/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)[\s\S]+99/', 'subject' => '1999'];
        yield 'any character or a newline, captured' => ['pattern' => '/(?:19|1)(.|\n)*99/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)[\s\S]*99/', 'subject' => '199'];
        yield 'any character or a newline, captured five groups deep' => ['pattern' => '/(?:19|1)(((((.|\n)))))\d+99/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)(((([\s\S]))))\d+99/', 'subject' => '19199'];
    }

    /**
     * A repeat of an item that may match nothing is reported for every
     * target; what to write instead is given where it keeps the match.
     */
    #[Test]
    #[DataProvider('provideRepeatsOfAnItemThatMayMatchNothing')]
    public function test_a_repeat_to_write_instead_is_given_where_the_jit_reads_it_alike(string $pattern, string $edited, string $hint, string $subject, bool $lost): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, !$lost || PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace));

        foreach (self::BEFORE as [$php, $release]) {
            $this->assertSame([$lost ? null : $hint], self::hints($pattern, $php, $release), 'PCRE2 '.$release);
        }
        foreach (self::FROM as [$php, $release]) {
            $this->assertSame([$hint], self::hints($pattern, $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, edited: string, hint: string, subject: string, lost: bool}>
     */
    public static function provideRepeatsOfAnItemThatMayMatchNothing(): iterable
    {
        yield 'after a longer alternative, then an anchor' => ['pattern' => '/(?:b|^)(?:x*)+b/', 'edited' => '/(?:b|^)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => true];
        yield 'an optional character, twice or more' => ['pattern' => '/(?:b|^)(?:x?){2,}b/', 'edited' => '/(?:b|^)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => true];
        yield 'before an atomic group the JIT enters again' => ['pattern' => '/(?:x*)+(?>9+1|9)91/', 'edited' => '/x*(?>9+1|9)91/', 'hint' => 'Write "x*" instead.', 'subject' => '9991', 'lost' => true];
        yield 'after the shorter alternative' => ['pattern' => '/(?:^|b)(?:x*)+b/', 'edited' => '/(?:^|b)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => false];
    }

    /**
     * A group that captures nothing is reported for every target; taking it
     * out is advised where it keeps the match, of two groups for the first.
     *
     * @param list<bool> $removed for each group reported, whether taking it out is advised before 10.43
     */
    #[Test]
    #[DataProvider('provideGroupsThatCaptureNothing')]
    public function test_a_group_that_captures_nothing_is_said_to_go_where_the_jit_reads_the_pattern_alike(string $pattern, string $edited, string $subject, array $removed): void
    {
        $lost = \in_array(false, $removed, true);
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, !$lost || PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace));

        $advice = static fn (bool $removed): string => $removed
            ? 'Remove the group, or check what precedes it: a greedy repeat may take everything the group could read.'
            : 'Check what precedes the group: a greedy repeat may take everything it could read.';
        $id = 'regex.lint.group.alwaysEmptyCapture';
        foreach (self::BEFORE as [$php, $release]) {
            $this->assertSame(array_map($advice, $removed), self::hints($pattern, $php, $release, $id), 'PCRE2 '.$release);
        }
        foreach (self::FROM as [$php, $release]) {
            $this->assertSame(array_map(static fn (): string => $advice(true), $removed), self::hints($pattern, $php, $release, $id), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, edited: string, subject: string, removed: list<bool>}>
     */
    public static function provideGroupsThatCaptureNothing(): iterable
    {
        yield 'after the longer alternative' => ['pattern' => '/(?:19|1)(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [false]];
        yield 'two of them' => ['pattern' => '/(?:19|1)(9??)(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [true, false]];
        yield 'in brackets of its own' => ['pattern' => '/(?:19|1)(?:(9??))\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [false]];
        yield 'beside an item repeated no time' => ['pattern' => '/(?:19|1)(?:x){0}(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'removed' => [false]];
        yield 'after the shorter alternative' => ['pattern' => '/(?:1|19)(9??)\d+99/', 'edited' => '/(?:1|19)\d+99/', 'subject' => '1999', 'removed' => [true]];
    }

    /**
     * What keeps the match with the JIT before 10.43 is said for every
     * target, in a pattern that holds an item to keep too.
     */
    #[Test]
    #[DataProvider('provideEditsThatKeepTheMatch')]
    public function test_an_edit_the_jit_before_10_43_reads_alike_is_given(string $pattern, string $id, string $item, string $edited, string $subject): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, true);

        foreach ([...self::BEFORE, ...self::FROM] as [$php, $release]) {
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
     * Every finding of a wide pattern asks, and the pattern is read once.
     */
    #[Test]
    #[DataProvider('provideWidePatterns')]
    public function test_linting_a_wide_pattern_takes_linear_time(string $unit, string $id): void
    {
        // Each unit holds an item the rule reports for a later target.
        $this->assertCount(100, self::reported('/x'.str_repeat($unit, 100).'/', $id, '8.4', '10.44'));

        $regex = Regex::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => '10.42', 'max_pattern_length' => 1_000_000]);
        $this->assertLinearTime(function (int $units) use ($regex, $unit, $id): void {
            $ids = array_map(static fn (RuleViolation $violation): string => $violation->id, $regex->lint('/x'.str_repeat($unit, $units).'/'));
            $this->assertNotContains($id, $ids);
        }, 100, $unit);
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
     * Oracle: the interpreter reads the two alike, and so does the JIT where
     * it is said to; elsewhere it reads the pattern as written right, and
     * the edited one otherwise. Two edits take a capture out: what the whole
     * pattern matches is compared.
     */
    private function assertTheTwoReadAlike(string $pattern, string $edited, string $subject, bool $withTheJit): void
    {
        $matches = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($matches);
        $read = $matches[0] ?? null;
        $matches = self::matchesOf(PcreInterpreter::pattern($edited), $subject);
        $this->assertIsArray($matches);
        $this->assertSame($read, $matches[0] ?? null);

        if (self::runsTheJit()) {
            $this->assertSame($read, JitInAFreshProcess::matches($pattern, $subject)[0] ?? null);
            $this->assertSame($withTheJit, $read === (JitInAFreshProcess::matches($edited, $subject)[0] ?? null), 'PCRE2 '.\PCRE_VERSION);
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
