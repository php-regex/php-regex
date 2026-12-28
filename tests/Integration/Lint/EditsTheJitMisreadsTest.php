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

namespace PHPRegex\Tests\Integration\Lint;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\RangeFindings;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\UselessIFlagRule;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreTarget;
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
 * A rule says to write another thing, or to take one out, where the JIT of
 * the target reads the pattern right, edited or not: from PCRE2 10.35 to
 * 10.42 "/(?:19|1)(?:\d)+99/" finds "1999", and "/(?:19|1)\d+99/" nothing
 * (see JitMisreading). Each row names the releases that lose the match, and those
 * no edit is given for where they are more (JitReadings).
 */
final class EditsTheJitMisreadsTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * The rules asked that are off by default; and quantifier.nested turned
     * off, which reports a repeat of a repeat in the place of another rule.
     */
    private const RULES = [
        'alternation.redundant' => true,
        'charclass.single' => true,
        'literal.multipleSpaces' => true,
        'lookaround.edgeQuantifier' => true,
        'lookaround.redundant' => true,
        'quantifier.lazyToClass' => true,
        'quantifier.nested' => false,
        'quantifier.uselessLazy' => true,
    ];

    /**
     * The findings of the shorter pattern a reading is timed on.
     */
    private const FEW = 25;

    private const BEFORE_10_41 = ['10.35', '10.37'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    /**
     * An atomic group that repeats a character is left alone for 10.43 too
     * (see JitBefore1044Test).
     */
    private const BEFORE_10_44 = ['10.35', '10.37', '10.42', '10.43'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.44', '10.49'];

    private const EVERY_RELEASE = ['10.35', '10.37', '10.42', '10.44', '10.49', '10.50'];

    /**
     * A finding that is nothing but the edit goes with it.
     *
     * @param string            $item    where the finding stands
     * @param string            $edited  the pattern as the finding says to write it
     * @param string            $subject one the JIT of the releases that lose tells the two apart on
     * @param list<string>      $lost    the releases that lose the match (JitReadings)
     * @param list<string>      $misread those whose JIT misreads the pattern as written too
     * @param list<string>|null $told    those the finding goes for, more than those that lose the match where it is named
     */
    #[Test]
    #[DataProvider('provideEditsThatLoseAMatch')]
    public function test_an_edit_the_jit_of_the_target_may_misread_is_not_given(string $pattern, string $id, string $item, string $edited, string $subject, array $lost, array $misread, ?array $told): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost, $misread);

        foreach (self::targets() as $release => $php) {
            $given = \in_array((int) strpos($pattern, $item) - 1, self::reported($pattern, $id, $php, $release), true);
            $this->assertSame(!self::countsFor($release, $told ?? $lost), $given, 'PCRE2 '.$release);
        }
        if (self::EVERY_RELEASE === ($told ?? $lost)) {
            $interpreted = PcreInterpreter::pattern($pattern);
            $this->assertContains((int) strpos($interpreted, $item) - 1, self::reported($interpreted, $id, '8.4', '10.50'), 'Only the JIT keeps it from being given.');
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, item: string, edited: string, subject: string, lost: list<string>, misread: list<string>, told: list<string>|null}>
     */
    public static function provideEditsThatLoseAMatch(): iterable
    {
        foreach (self::editsThatLoseAMatch() as $name => $row) {
            // Every argument named, in its place: PHPUnit 10.5 passes them by position.
            yield $name => ['pattern' => $row['pattern'], 'id' => $row['id'], 'item' => $row['item'], 'edited' => $row['edited'], 'subject' => $row['subject'], 'lost' => $row['lost'] ?? self::BEFORE_10_43, 'misread' => $row['misread'] ?? [], 'told' => $row['told'] ?? null];
        }
    }

    /**
     * A finding that says more than the edit is reported for every target,
     * and another rule that stays quiet beside it stays quiet.
     *
     * @param list<string> $lost    the releases whose JIT loses a match on what the finding says to write (JitReadings)
     * @param list<string> $misread those whose JIT misreads the pattern as written too
     */
    #[Test]
    #[DataProvider('provideFindingsAnotherRuleLeavesAlone')]
    public function test_a_finding_that_says_more_than_the_edit_stays_the_only_one(string $pattern, string $id, string $edited, string $subject, array $lost, array $misread): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost, $misread);

        foreach (self::targets() as $release => $php) {
            $given = array_map(static fn (RuleViolation $violation): string => $violation->id, self::analyzed($pattern, $php, $release));
            $this->assertSame([$id], $given, 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, edited: string, subject: string, lost: list<string>, misread: list<string>}>
     */
    public static function provideFindingsAnotherRuleLeavesAlone(): iterable
    {
        yield 'an assertion repeated from zero' => ['pattern' => '/(?:b|^)(?=x)*y*b/', 'id' => 'regex.lint.quantifier.assertion', 'edited' => '/(?:b|^)y*b/', 'subject' => 'b', 'lost' => self::BEFORE_10_43, 'misread' => []];
        yield 'an assertion repeated once or more' => ['pattern' => '/(?:19|1)\d+(?=9)+99/', 'id' => 'regex.lint.quantifier.assertion', 'edited' => '/(?:19|1)\d+(?=9)99/', 'subject' => '1999', 'lost' => [], 'misread' => self::BEFORE_10_43];
        yield 'any character or a newline, where the dot takes one' => ['pattern' => '/(?:19|1)(?:.|\n)+99/s', 'id' => 'regex.lint.alternation.dotNewline', 'edited' => '/(?:19|1)[\s\S]+99/s', 'subject' => '1999', 'lost' => self::BEFORE_10_43, 'misread' => []];
    }

    /**
     * With the rule of the finding turned off, the other rule answers.
     */
    #[Test]
    public function test_another_rule_answers_where_the_rule_of_the_finding_is_off(): void
    {
        // Oracle: "(?=x)*" matches the empty string, and under s both the dot
        // and "\n" take a newline.
        $this->assertSame(1, preg_match('/^(?=x)*$/', ''));
        $this->assertSame(1, preg_match('/^.$/sD', "\n"));
        foreach (['/(?:b|^)(?=x)*y*b/' => ['regex.lint.quantifier.assertion', 'regex.lint.quantifier.emptyRepeat'], '/(?:19|1)(?:.|\n)+99/s' => ['regex.lint.alternation.dotNewline', 'regex.lint.overlap.charset']] as $pattern => [$off, $other]) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), str_contains($pattern, 'y*') ? 'yb' : "1\n99"), $pattern);

            foreach (['10.42', '10.44'] as $release) {
                $given = array_map(static fn (RuleViolation $violation): string => $violation->id, self::analyzed($pattern, self::targets()[$release], $release, [substr($off, \strlen('regex.lint.')) => false]));
                $this->assertSame([$other], $given, $pattern.', PCRE2 '.$release);
            }
        }
    }

    /**
     * A finding that says more than the edit is reported for every target;
     * what to write instead is given where the JIT reads the pattern right,
     * and what $safe says, or nothing, where it may not.
     *
     * @param list<string>      $lost    the releases whose JIT loses a match on what to write instead (JitReadings)
     * @param list<string>      $misread those whose JIT misreads the pattern as written too
     * @param list<string>|null $told    those nothing is said to write for, more than those that lose the match where it is named
     */
    #[Test]
    #[DataProvider('provideFindingsWithAnEdit')]
    public function test_what_to_write_instead_is_given_where_the_jit_reads_the_pattern_right(string $id, string $pattern, string $edited, string $hint, string $subject, array $lost, array $misread, ?array $told, ?string $safe): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost, $misread);

        foreach (self::targets() as $release => $php) {
            $this->assertSame([self::countsFor($release, $told ?? $lost) ? $safe : $hint], self::hints($pattern, $php, $release, $id), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{id: string, pattern: string, edited: string, hint: string, subject: string, lost: list<string>, misread: list<string>, told: list<string>|null, safe: string|null}>
     */
    public static function provideFindingsWithAnEdit(): iterable
    {
        foreach (self::findingsWithAnEdit() as $name => $row) {
            yield $name => ['id' => $row['id'], 'pattern' => $row['pattern'], 'edited' => $row['edited'], 'hint' => $row['hint'], 'subject' => $row['subject'], 'lost' => $row['lost'] ?? self::BEFORE_10_43, 'misread' => $row['misread'] ?? [], 'told' => $row['told'] ?? null, 'safe' => $row['safe'] ?? null];
        }
    }

    /**
     * A group that captures nothing is reported for every target; taking it
     * out is advised where the JIT reads the pattern right.
     *
     * @param int               $groups how many groups are reported
     * @param list<string>      $lost   the releases that lose a match without them (JitReadings)
     * @param list<string>|null $told   those no group is said to go for, more than those that lose the match where it is named
     * @param bool              $ended  whether the group stands after an end anchor, before which it may be moved for every target
     */
    #[Test]
    #[DataProvider('provideGroupsThatCaptureNothing')]
    public function test_a_group_that_captures_nothing_is_said_to_go_where_the_jit_reads_the_pattern_alike(string $pattern, string $edited, string $subject, int $groups, array $lost = self::BEFORE_10_43, ?array $told = null, bool $ended = false): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, $lost);

        foreach (self::targets() as $release => $php) {
            $advice = match (true) {
                self::countsFor($release, $told ?? $lost) => $ended
                    ? 'Move the group before the end anchor: nothing is left to read after it.'
                    : 'Check what precedes the group: a greedy repeat may take everything it could read.',
                $ended => 'Remove the group, or move it before the end anchor: nothing is left to read after it.',
                default => 'Remove the group, or check what precedes it: a greedy repeat may take everything the group could read.',
            };
            $this->assertSame(array_fill(0, $groups, $advice), self::hints($pattern, $php, $release, 'regex.lint.group.alwaysEmptyCapture'), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, edited: string, subject: string, groups: int, lost?: list<string>, told?: list<string>, ended?: bool}>
     */
    public static function provideGroupsThatCaptureNothing(): iterable
    {
        yield 'after the longer alternative' => ['pattern' => '/(?:19|1)(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'groups' => 1];
        yield 'two of them' => ['pattern' => '/(?:19|1)(9??)(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'groups' => 2];
        yield 'in brackets of its own' => ['pattern' => '/(?:19|1)(?:(9??))\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'groups' => 1];
        yield 'beside an item repeated no time' => ['pattern' => '/(?:19|1)(?:x){0}(9??)\d+99/', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999', 'groups' => 1];
        yield 'after the shorter alternative' => ['pattern' => '/(?:1|19)(9??)\d+99/', 'edited' => '/(?:1|19)\d+99/', 'subject' => '1999', 'groups' => 1, 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'after alternatives of one length' => ['pattern' => '/(?:19|99)(9??)\d+99/', 'edited' => '/(?:19|99)\d+99/', 'subject' => '19999', 'groups' => 1, 'lost' => [], 'told' => self::BEFORE_10_41];
        yield 'after the end anchor' => ['pattern' => '/(?:19|1)\d+$(9*)/', 'edited' => '/(?:19|1)\d+$/', 'subject' => '1999', 'groups' => 1, 'lost' => [], 'told' => self::BEFORE_10_43, 'ended' => true];
    }

    /**
     * What keeps the match with the JIT of every release is said for every
     * target.
     *
     * @param list<string> $misread the releases whose JIT misreads the pattern and the edited one alike (JitReadings)
     */
    #[Test]
    #[DataProvider('provideEditsThatKeepTheMatch')]
    public function test_an_edit_every_jit_reads_alike_is_given(string $pattern, string $id, string $item, string $edited, string $subject, array $misread = []): void
    {
        $this->assertTheTwoReadAlike($pattern, $edited, $subject, [], $misread);

        foreach (self::targets() as $release => $php) {
            $this->assertContains((int) strpos($pattern, $item) - 1, self::reported($pattern, $id, $php, $release), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($edited);
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, item: string, edited: string, subject: string, misread?: list<string>}>
     */
    public static function provideEditsThatKeepTheMatch(): iterable
    {
        yield 'a repeated group after alternatives of one length' => ['pattern' => '/(?:19|99)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:19|99)\d+99/', 'subject' => '19999'];
        yield 'a group that nothing repeats' => ['pattern' => '/(?:19|1)(?:\d)99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:19|1)\d99/', 'subject' => '1999'];
        yield 'an item repeated no time' => ['pattern' => '/(?:19|1)(?:x){0}99/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(?:19|1)99/', 'subject' => '1999'];
        yield 'an item repeated no time, after a character and an atomic group' => ['pattern' => '/a(?>\d+)(?:x){0}b/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/a(?>\d+)b/', 'subject' => 'a11b'];
        yield 'an empty group' => ['pattern' => '/(?:1|19)(?:)99/', 'id' => 'regex.lint.group.empty', 'item' => '(?:)', 'edited' => '/(?:1|19)99/', 'subject' => '1999'];
        yield 'a run at the start of the subject' => ['pattern' => '/^(?:19|1)\d?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d?', 'edited' => '/^(?:19|1)\d*99/', 'subject' => '1999'];
        yield 'a repeated group after an option and the start of the subject' => ['pattern' => '/(?i)^(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?i)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a count of one, which compiles to nothing' => ['pattern' => '/(?:19|1)\d{1}\d+99/', 'id' => 'regex.lint.quantifier.useless', 'item' => '\d{1}', 'edited' => '/(?:19|1)\d\d+99/', 'subject' => '19999', 'misread' => self::BEFORE_10_43];
        yield 'a class of one character, which compiles to it' => ['pattern' => '/(?:19|1)\d+[9]9/', 'id' => 'regex.lint.charclass.single', 'item' => '[9]', 'edited' => '/(?:19|1)\d+99/', 'subject' => '19199'];
        yield 'any character or a newline, once' => ['pattern' => '/(?:19|1)(?:.|\n)9/', 'id' => 'regex.lint.alternation.dotNewline', 'item' => '.|\n', 'edited' => '/(?:19|1)[\s\S]9/', 'subject' => '1999'];
    }

    /**
     * No release reads the pattern as edited right: up to 10.50 the JIT asks
     * for one character more than the pattern does, where a class it may
     * skip holds a property.
     */
    #[Test]
    public function test_an_edit_no_jit_reads_right_is_never_given(): void
    {
        // Oracle, PCRE2 10.35 to 10.50, on arm64 and x86_64. Repeated once at
        // least, the class is not skipped, and the JIT reads the two alike.
        $this->assertTheTwoReadAlike('/aaaa(?:[\pL])+/', '/aaaa[\pL]+/', 'aaaab', []);
        foreach (['/aaaa(?:[\pL])*/', '/aaaa[\pL]*/'] as $pattern) {
            $this->assertSame([['aaaa', 0]], self::matchesOf(PcreInterpreter::pattern($pattern), 'aaaa'), $pattern);
        }
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame([['aaaa', 0]], JitInAFreshProcess::matches('/aaaa(?:[\pL])*/', 'aaaa'));
            $this->assertSame([], JitInAFreshProcess::matches('/aaaa[\pL]*/', 'aaaa'));
        }

        foreach (self::targets() as $release => $php) {
            $this->assertSame([], self::reported('/aaaa(?:[\pL])*/', 'regex.lint.group.redundant', $php, $release), 'PCRE2 '.$release);
            $this->assertSame([4], self::reported('/aaaa(?:[\pL])+/', 'regex.lint.group.redundant', $php, $release), 'PCRE2 '.$release);
        }
        $this->assertCount(1, self::reported(PcreInterpreter::pattern('/aaaa(?:[\pL])*/'), 'regex.lint.group.redundant', '8.4', '10.50'), 'Only the JIT keeps it from being given.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/aaaa[\pL]*/');
    }

    /**
     * PCRE2 compiles a character otherwise under "i", one without a case
     * included: the flag nothing reads may keep the match.
     */
    #[Test]
    public function test_an_i_nothing_reads_is_reported_where_the_jit_reads_the_pattern_right(): void
    {
        $this->assertTheTwoReadAlike('/2{2}2+?(*PRUNE)12/i', '/2{2}2+?(*PRUNE)12/', '222212', ['10.44'], ['10.49']);
        $this->assertTheTwoReadAlike('/2{2}[13]/i', '/2{2}[13]/', '221', []);

        foreach (self::targets() as $release => $php) {
            $this->assertSame(self::countsFor($release, self::BEFORE_10_50) ? [] : [null], self::hints('/2{2}2+?(*PRUNE)12/i', $php, $release, 'regex.lint.flag.useless.i'), 'PCRE2 '.$release);
            $this->assertSame([null], self::hints('/2{2}[13]/i', $php, $release, 'regex.lint.flag.useless.i'), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/2{2}2+?(*PRUNE)12/');
    }

    /**
     * Without its "i", which only the inline group reads, the pattern is
     * compiled otherwise: the finding stands and the advice to drop the
     * modifier is not given.
     */
    #[Test]
    public function test_an_i_turned_off_inline_is_reported_without_advice_where_the_jit_may_misread_the_pattern(): void
    {
        $this->assertTheTwoReadAlike('/2{2}2+?(*PRUNE)12(?-i:a)/i', '/2{2}2+?(*PRUNE)12(?-i:a)/', '222212a', ['10.44'], ['10.49']);
        $this->assertTheTwoReadAlike('/2{2}[13](?-i:a)/i', '/2{2}[13](?-i:a)/', '221a', []);

        foreach (self::targets() as $release => $php) {
            $hints = self::hints('/2{2}2+?(*PRUNE)12(?-i:a)/i', $php, $release, 'regex.lint.flag.override');
            $this->assertCount(1, $hints);
            $this->assertSame(self::countsFor($release, self::BEFORE_10_50), null === $hints[0], 'PCRE2 '.$release);

            $hints = self::hints('/2{2}[13](?-i:a)/i', $php, $release, 'regex.lint.flag.override');
            $this->assertCount(1, $hints);
            $this->assertStringContainsString('drop the modifier', (string) $hints[0], 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/2{2}2+?(*PRUNE)12(?-i:a)/');
    }

    /**
     * The JIT of every release up to 10.50 may start a match between a "\r"
     * and the "\n" after it under these newlines: a pattern under one is left as it
     * is, whether that match is possible or not.
     */
    #[Test]
    public function test_a_quantifier_at_the_edge_of_a_lookaround_is_not_reported_under_a_newline_of_two_characters(): void
    {
        // Oracle: the interpreter starts no match between the two in this
        // one, and the JIT does; under "(*LF)" both start one there.
        $this->assertSame(0, preg_match(PcreInterpreter::pattern('/(*CRLF)[^a]b?c/'), "a\r\nc"));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(*LF)[^a]b?c/'), "a\r\nc", $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([["\nc", 2]], $matches);
        if (self::runsTheJit()) {
            $this->assertSame([["\nc", 2]], JitInAFreshProcess::matches('/(*LF)[^a]b?c/', "a\r\nc"), 'PCRE2 '.\PCRE_VERSION);
            if (self::runsAReleaseRead()) {
                $this->assertSame([["\nc", 2]], JitInAFreshProcess::matches('/(*CRLF)[^a]b?c/', "a\r\nc"), 'PCRE2 '.\PCRE_VERSION);
            }
        }
        foreach (['abc', 'acbbd', "a\r\nabcc", "ab\nac", 'b'] as $subject) {
            foreach (['/(*CRLF)(?=a[bc]*)/' => '/(*CRLF)(?=a)/', '/(*LF)(?=a[bc]*)/' => '/(*LF)(?=a)/'] as $pattern => $rewrite) {
                $this->assertSame(
                    [preg_match_all($rewrite, $subject, $expected, \PREG_OFFSET_CAPTURE), $expected],
                    [preg_match_all($pattern, $subject, $actual, \PREG_OFFSET_CAPTURE), $actual],
                    $pattern.' on '.$subject,
                );
            }
        }

        foreach (self::targets() as $release => $php) {
            $this->assertSame([], self::hints('/(*CRLF)(?=a[bc]*)/', $php, $release, 'regex.lint.lookaround.edgeQuantifier'), 'PCRE2 '.$release);
            $this->assertCount(1, self::hints('/(*LF)(?=a[bc]*)/', $php, $release, 'regex.lint.lookaround.edgeQuantifier'), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(*CRLF)[^a]b?c/');
    }

    /**
     * The flag stays in a pattern the JIT of a later version may misread,
     * though no letter of it has a case: the pattern compiles otherwise
     * without it. The rule reads its shape alone: that JIT reads these with
     * and without the flag alike.
     */
    #[Test]
    #[DataProvider('provideFlagsBesideACount')]
    public function test_a_flag_the_jit_of_a_later_version_may_read_is_read_later(string $pattern, string $subject, bool $misread): void
    {
        // Oracle: the JIT of 10.45 to 10.49 misreads the pattern that counts
        // two characters.
        foreach ([$pattern, str_replace('/iu', '/u', $pattern)] as $read) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($read), $subject), $read);
            if (self::runsTheJit()) {
                $release = PcreTarget::runtime();
                $this->assertSame(!$misread || !$release->pcreAtLeast('10.45') || $release->pcreAtLeast('10.50'), 1 === JitInAFreshProcess::matched($read, $subject), $read.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        $floor = RegexParser::create(['pcre_version' => '10.44']);
        $later = RegexParser::create(['pcre_version' => '10.46']);
        $violations = (new PatternLinter($floor->target()))->analyze($floor->parse($pattern));
        $this->assertContains(UselessIFlagRule::ID, array_column($violations, 'id'));
        $this->assertSame($misread ? [UselessIFlagRule::ID] : [], RangeFindings::flagsReadLater($violations, $floor, [$later], $pattern));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, misread: bool}>
     */
    public static function provideFlagsBesideACount(): iterable
    {
        yield 'two digits after alternatives of two lengths, under u' => ['pattern' => '/(?:12|2)\d{2}/iu', 'subject' => '212', 'misread' => true];
        yield 'one digit after them' => ['pattern' => '/(?:12|2)\d/iu', 'subject' => '21', 'misread' => false];
    }

    /**
     * What the rule of the "i" flag reads of the release judged changes
     * where the JIT starts to read the pattern right, and there alone.
     */
    #[Test]
    public function test_the_i_rule_reads_the_release_whose_jit_starts_to_read_the_pattern_right(): void
    {
        $this->assertTheTwoReadAlike('/(?:19|1)\d+99/i', '/(?:19|1)\d+99/', '1999', self::BEFORE_10_43, self::BEFORE_10_43);

        $reads = static function (string $release): string {
            $parser = RegexParser::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => $release]);

            return UselessIFlagRule::readsOf($parser->parse('/(?:19|1)\d+99/i'), '/(?:19|1)\d+99/i', $parser->target());
        };
        $this->assertSame($reads('10.35'), $reads('10.42'));
        $this->assertNotSame($reads('10.42'), $reads('10.43'));
        $this->assertSame($reads('10.43'), $reads('10.50'));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)\d+99/i');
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
    public function test_linting_a_wide_pattern_takes_time_in_line_with_its_findings(string $unit, string $id, string $edited): void
    {
        // Oracle: an alternative finds "1999", edited or not.
        foreach ([$unit, $edited] as $alternative) {
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern('/x'.str_repeat($alternative, self::FEW).'/'), '1999'), $alternative);
        }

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
     * @return iterable<string, array{unit: string, id: string, edited: string}>
     */
    public static function provideWidePatterns(): iterable
    {
        yield 'groups to keep' => ['unit' => '|(?:19|1)(?:\d)+99', 'id' => 'regex.lint.group.redundant', 'edited' => '|(?:19|1)\d+99'];
        yield 'items repeated no time to keep' => ['unit' => '|(?:19|1)(?:x){0}\d+99', 'id' => 'regex.lint.quantifier.zero', 'edited' => '|(?:19|1)\d+99'];
        yield 'runs to keep' => ['unit' => '|(?:19|1)\d?\d*99', 'id' => 'regex.lint.quantifier.concatenation', 'edited' => '|(?:19|1)\d*99'];
    }

    /**
     * @return iterable<string, array{pattern: string, id: string, item: string, edited: string, subject: string, lost?: list<string>, misread?: list<string>, told?: list<string>}>
     */
    private static function editsThatLoseAMatch(): iterable
    {
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a repeated group in an atomic one' => ['pattern' => '/(?>(?:9)+1|9)91/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>9+1|9)91/', 'subject' => '9991', 'told' => self::BEFORE_10_44];
        yield 'an item repeated no time after an atomic group' => ['pattern' => '/(?>a+|b)c{0}a/', 'id' => 'regex.lint.quantifier.zero', 'item' => 'c{0}', 'edited' => '/(?>a+|b)a/', 'subject' => 'ba', 'lost' => [], 'told' => self::BEFORE_10_44];
        yield 'a group repeated lazily in an atomic one' => ['pattern' => '/(?>(?:9)+?)1/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>9+?)1/', 'subject' => '991', 'told' => self::BEFORE_10_44];
        yield 'a group nested five deep' => ['pattern' => '/(?:19|1)(((((?:9)))))\d+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?:19|1)((((9))))\d+99/', 'subject' => '19999', 'lost' => ['10.37', '10.42'], 'misread' => ['10.35'], 'told' => self::BEFORE_10_43];
        yield 'an empty group nested five deep' => ['pattern' => '/(?:19|1)(((((?:)))))\d+99/', 'id' => 'regex.lint.group.empty', 'item' => '(?:)', 'edited' => '/(?:19|1)(((())))\d+99/', 'subject' => '1999', 'lost' => ['10.37', '10.42'], 'misread' => ['10.35'], 'told' => self::BEFORE_10_43];
        yield 'an item repeated no time in an alternative' => ['pattern' => '/(b(?:x){0}|)b*b/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(b|)b*b/', 'subject' => 'b'];
        yield 'an item repeated no time before the repeat' => ['pattern' => '/(?:19|1)(?:x){0}\d+99/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'an optional digit before digits' => ['pattern' => '/(?:19|1)\d?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d?', 'edited' => '/(?:19|1)\d*99/', 'subject' => '199'];
        yield 'one digit or two before digits' => ['pattern' => '/(?:19|1)\d{1,2}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d{1,2}', 'edited' => '/(?:19|1)\d\d*99/', 'subject' => '1999'];
        yield 'an optional group before digits' => ['pattern' => '/(?:19|1)(?:\d)?\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:\d)?', 'edited' => '/(?:19|1)\d*99/', 'subject' => '199'];
        yield 'a group counted from two before digits' => ['pattern' => '/(?:19|1)(?:\d){2,3}\d*99/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:\d){', 'edited' => '/(?:19|1)(?:\d){2}\d*99/', 'subject' => '19199'];
        yield 'an optional group after its character, before an atomic group' => ['pattern' => '/x*(?:x)?(?>9+1|9)91/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '(?:x)?', 'edited' => '/x*(?>9+1|9)91/', 'subject' => '9991', 'lost' => ['10.37', '10.42'], 'told' => self::BEFORE_10_44];
        yield 'a lazy repeat before another in an atomic group' => ['pattern' => '/(?>9*?9+?)1/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '9*?', 'edited' => '/(?>9+?)1/', 'subject' => '991', 'told' => self::BEFORE_10_44];
        yield 'a repeated group, a verb before the anchor of another alternative' => ['pattern' => '/^(?:19|1)(?:\d)+99|(*COMMIT)^b/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/^(?:19|1)\d+99|(*COMMIT)^b/', 'subject' => '1999'];
        yield 'an optional digit before digits, a verb before the anchor of another alternative' => ['pattern' => '/^(?:19|1)\d?\d*99|(*F)^b/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => '\d?', 'edited' => '/^(?:19|1)\d*99|(*F)^b/', 'subject' => '199'];
        yield 'an alternative of a capture counted possessively from two' => ['pattern' => '/^(1|^19$|\d){2,}+$/', 'id' => 'regex.lint.alternation.redundant', 'item' => '1|^19', 'edited' => '/^(^19$|\d){2,}+$/', 'subject' => '19', 'lost' => self::BEFORE_10_50];
        yield 'an alternative of a capture counted possessively from two that holds another' => ['pattern' => '/^(1|(^19)$|\d){2,}+$/', 'id' => 'regex.lint.alternation.redundant', 'item' => '1|(^19', 'edited' => '/^((^19)$|\d){2,}+$/', 'subject' => '19', 'lost' => self::EVERY_RELEASE];
        yield 'a reference to an empty group' => ['pattern' => '/()(?:19|1)\1\d+99/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/()(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a reference after the repeat' => ['pattern' => '/(\b)(?:19|1)\d+99\1/', 'id' => 'regex.lint.backref.useless', 'item' => '\1', 'edited' => '/(\b)(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a repeated group in an atomic one an atomic one holds' => ['pattern' => '/(?>(?>(?:9)+)1|9)91/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?>(?>9+)1|9)91/', 'subject' => '9991', 'told' => self::BEFORE_10_44];
        yield 'a group repeated lazily in one repeated possessively' => ['pattern' => '/(?:(?:a)+?a){2,}+b/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:a)', 'edited' => '/(?:a+?a){2,}+b/', 'subject' => 'aaaaab', 'told' => self::BEFORE_10_44];
        yield 'a repeated group after a start of line set in the alternative before' => ['pattern' => '/^(?m)x|^(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/^(?m)x|^(?:19|1)\d+99/', 'subject' => "\n1999"];
        yield 'a group counted from two in an atomic one' => ['pattern' => '/(?>(?:a){2,}|a)a/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:a)', 'edited' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'lost' => ['10.42'], 'told' => self::BEFORE_10_44];
        yield 'an optional group before a repeat in an atomic one' => ['pattern' => '/(?>(?:.)??b*)aa/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:.)', 'edited' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'lost' => ['10.42'], 'told' => self::BEFORE_10_44];
        yield 'a repeated group five groups deep' => ['pattern' => '/(((((?:19|1)(?:\d)+))))99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(((((?:19|1)\d+))))99/', 'subject' => '1999', 'lost' => ['10.35'], 'told' => self::BEFORE_10_43];
        yield 'a repeated group after an optional character' => ['pattern' => '/x?(?:[^b])+a/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:[^b])', 'edited' => '/x?[^b]+a/', 'subject' => 'abaa', 'lost' => self::BEFORE_10_41];
        yield 'a group after a run' => ['pattern' => '/x?[^b]+(?:a)/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:a)', 'edited' => '/x?[^b]+a/', 'subject' => 'abaa', 'lost' => self::BEFORE_10_41];
        yield 'a repeated group before a prune' => ['pattern' => '/(?:b)+?(*PRUNE)ab/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'lost' => self::BEFORE_10_50];
        yield 'a group counted possessively before a lazy repeat and a prune' => ['pattern' => '/[xb]{2}(?:b){2}+b+?(*PRUNE)ab/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/[xb]{2}b{2}+b+?(*PRUNE)ab/', 'subject' => 'bbbbbbab', 'lost' => ['10.44', '10.49'], 'told' => self::BEFORE_10_50];
        yield 'a repeated group before a named then' => ['pattern' => '/(?:b)+?(*THEN:n)ab/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'lost' => self::BEFORE_10_50];
        yield 'an optional group before a repeat a prune gives up' => ['pattern' => '/(?:.)??b*(*PRUNE)aa/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:.)', 'edited' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'lost' => ['10.42', '10.44', '10.49'], 'told' => self::BEFORE_10_50];
        yield 'a character counted in an atomic group' => ['pattern' => '/(?>(?:.){2}.+?b|b)b/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:.)', 'edited' => '/(?>.{2}.+?b|b)b/', 'subject' => 'aabbab', 'told' => self::BEFORE_10_44];
        yield 'a type counted under u after alternatives' => ['pattern' => '/(?:ab|b)(?:\w){2}/u', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\w)', 'edited' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'lost' => ['10.49']];
        yield 'a class counted from none, before an alternative' => ['pattern' => '/abcd(?:[ef]){0,2}|wxyz/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:[ef])', 'edited' => '/abcd[ef]{0,2}|wxyz/', 'subject' => 'wxyz', 'lost' => ['10.47']];
        yield 'horizontal spaces counted in bytes' => ['pattern' => '/x?a(?:\h){2}/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\h)', 'edited' => '/x?a\h{2}/', 'subject' => 'a  ', 'lost' => ['10.49']];
        yield 'a repeated group after an option group that holds nothing' => ['pattern' => '/(?i:)^(?:19|1)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?i:)^(?:19|1)\d+99/', 'subject' => '1999'];
        yield 'a group repeated lazily in one counted once possessively' => ['pattern' => '/(?:(?:9)+?){1}+1/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:9)', 'edited' => '/(?:9+?){1}+1/', 'subject' => '991', 'told' => self::BEFORE_10_44];
        yield 'an optional group under a newline of two characters' => ['pattern' => '/(*ANYCRLF)[^a](?:b)?c/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:b)', 'edited' => '/(*ANYCRLF)[^a]b?c/', 'subject' => "a\r\nc", 'lost' => self::EVERY_RELEASE];
        yield 'an item repeated no time under a newline of two characters' => ['pattern' => '/(*ANYCRLF)[^a](?:x){0}b/', 'id' => 'regex.lint.quantifier.zero', 'item' => '(?:x)', 'edited' => '/(*ANYCRLF)[^a]b/', 'subject' => "a\r\nb", 'lost' => self::EVERY_RELEASE];

        // A run to drop, or to write as its fewest characters.
        yield 'a run before another in an atomic group' => ['pattern' => '/(?>a*\w*b|a)a/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => 'a*', 'edited' => '/(?>\w*b|a)a/', 'subject' => 'baab', 'lost' => self::BEFORE_10_41, 'misread' => ['10.42'], 'told' => self::BEFORE_10_44];
        yield 'a run in a group counted possessively' => ['pattern' => '/(?:b*[ab]+aa|[ab]){2}+b/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => 'b*', 'edited' => '/(?:[ab]+aa|[ab]){2}+b/', 'subject' => 'aabbaa', 'lost' => ['10.37', '10.42'], 'told' => self::BEFORE_10_44];
        yield 'a run before two others' => ['pattern' => '/x*x*y*\w+a/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => 'x*', 'edited' => '/x*y*\w+a/', 'subject' => 'b ba', 'lost' => ['10.37'], 'told' => self::BEFORE_10_41];
        yield 'a lazy run before another and a prune' => ['pattern' => '/(?:ab|a)b*?[ab]+?(*PRUNE)ab/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => 'b*?', 'edited' => '/(?:ab|a)[ab]+?(*PRUNE)ab/', 'subject' => 'aaaab', 'misread' => ['10.49'], 'told' => self::BEFORE_10_50];
        yield 'a run counted lazily before another and a prune' => ['pattern' => '/b{2,3}?b+?(*PRUNE)ab/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => 'b{2,3}?', 'edited' => '/b{2}b+?(*PRUNE)ab/', 'subject' => 'bbbbab', 'lost' => ['10.44'], 'misread' => ['10.49'], 'told' => self::BEFORE_10_50];
        yield 'a run from two before another and a then' => ['pattern' => '/b{2,}?[ab]+?(*THEN)ba/', 'id' => 'regex.lint.quantifier.concatenation', 'item' => 'b{2,}?', 'edited' => '/b{2}[ab]+?(*THEN)ba/', 'subject' => 'bbbaba', 'lost' => ['10.44'], 'misread' => ['10.49'], 'told' => self::BEFORE_10_50];

        yield 'an alternative a later one repeats' => ['pattern' => '/(?:1|19|\d)\d+99/', 'id' => 'regex.lint.alternation.redundant', 'item' => '1|19', 'edited' => '/(?:19|\d)\d+99/', 'subject' => '1999'];

        // Every release reads these right.
        yield 'a group after the shorter alternative' => ['pattern' => '/(?:1|19)(?:\d)+99/', 'id' => 'regex.lint.group.redundant', 'item' => '(?:\d)', 'edited' => '/(?:1|19)\d+99/', 'subject' => '1999', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a lazy repeat a class follows' => ['pattern' => '/(?:19|1)\d+?[a-z]/', 'id' => 'regex.lint.quantifier.uselessLazy', 'item' => '\d+?', 'edited' => '/(?:19|1)\d+[a-z]/', 'subject' => '1999a', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a repeat that ends a lookahead' => ['pattern' => '/(?:ab|a)(?=\w+)b*c/', 'id' => 'regex.lint.lookaround.edgeQuantifier', 'item' => '\w+', 'edited' => '/(?:ab|a)(?=\w)b*c/', 'subject' => 'abbc', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a lookahead that ends another' => ['pattern' => '/(?:ab|a)b*(?=c(?=b))/', 'id' => 'regex.lint.lookaround.redundant', 'item' => '(?=b)', 'edited' => '/(?:ab|a)b*(?=cb)/', 'subject' => 'abcb', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'an alternative a later one repeats, all of one length' => ['pattern' => '/(?:1|[12])\d+99/', 'id' => 'regex.lint.alternation.redundant', 'item' => '1|', 'edited' => '/(?:[12])\d+99/', 'subject' => '1999', 'lost' => []];
        yield 'a lazy dot before the closing character' => ['pattern' => '/(?:ab|a)<.*?>/', 'id' => 'regex.lint.quantifier.lazyToClass', 'item' => '.*?', 'edited' => '/(?:ab|a)<[^>\n]*>/', 'subject' => 'a<b>', 'lost' => [], 'told' => self::BEFORE_10_43];
    }

    /**
     * @return iterable<string, array{id: string, pattern: string, edited: string, hint: string, subject: string, lost?: list<string>, misread?: list<string>, told?: list<string>, safe?: string}>
     */
    private static function findingsWithAnEdit(): iterable
    {
        $repeat = 'regex.lint.quantifier.emptyRepeat';
        $assertion = 'regex.lint.quantifier.assertion';
        $dotNewline = 'regex.lint.alternation.dotNewline';
        $anyCharacter = 'Use the "s" (PCRE_DOTALL) flag to make "." match newlines, or use [\s\S] instead of (.|\n).';
        $oneBranch = 'Let one branch take each character, as "[a-d]" for "[a-c]|[b-d]" and "\s" for "\s|\t". An atomic group (?>...) also stops the backtracking, but keeps the first branch that matches: put the longer one first there.';
        yield 'a repeat of a repeat, after a longer alternative, then an anchor' => ['id' => $repeat, 'pattern' => '/(?:b|^)(?:x*)+b/', 'edited' => '/(?:b|^)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b'];
        yield 'an optional character, twice or more' => ['id' => $repeat, 'pattern' => '/(?:b|^)(?:x?){2,}b/', 'edited' => '/(?:b|^)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b'];
        yield 'a repeat of a repeat, before an atomic group the JIT enters again' => ['id' => $repeat, 'pattern' => '/(?:x*)+(?>9+1|9)91/', 'edited' => '/x*(?>9+1|9)91/', 'hint' => 'Write "x*" instead.', 'subject' => '9991', 'lost' => ['10.37', '10.42'], 'told' => self::BEFORE_10_44];
        yield 'a repeat of a repeat, after the shorter alternative' => ['id' => $repeat, 'pattern' => '/(?:^|b)(?:x*)+b/', 'edited' => '/(?:^|b)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'b', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a repeat of a repeat, after alternatives of one length' => ['id' => $repeat, 'pattern' => '/(?:a|b)(?:x*)+b/', 'edited' => '/(?:a|b)x*b/', 'hint' => 'Write "x*" instead.', 'subject' => 'bb', 'lost' => []];
        yield 'an empty alternative' => ['id' => 'regex.lint.alternation.empty', 'pattern' => '/(-|)\w+a/', 'edited' => '/(-?)\w+a/', 'hint' => 'Write "?" inside the group if the empty string should be allowed, as in "(a?)" for "(a|)": outside, as in "(a)?", it leaves the group unset where it now captures "".', 'subject' => 'a-aa', 'lost' => self::BEFORE_10_41, 'told' => self::BEFORE_10_43];
        yield 'an alternative written twice, before a prune' => ['id' => 'regex.lint.alternation.duplicateDisjunction', 'pattern' => '/(?:b|b)b+?(*PRUNE)ab/', 'edited' => '/(?:b)b+?(*PRUNE)ab/', 'hint' => 'Remove the redundant alternative.', 'subject' => 'bbbab', 'lost' => ['10.44'], 'misread' => ['10.35', '10.37', '10.42', '10.49'], 'told' => self::BEFORE_10_50];
        yield 'an alternative never taken, before a prune' => ['id' => 'regex.lint.alternation.unreachable', 'pattern' => '/(?:.|9)b+?(*PRUNE)ab/', 'edited' => '/(?:.)b+?(*PRUNE)ab/', 'hint' => 'Remove it.', 'subject' => '1bbab', 'lost' => ['10.44'], 'misread' => ['10.35', '10.37', '10.42', '10.49'], 'told' => self::BEFORE_10_50];
        yield 'an alternative never taken, before an optional item' => ['id' => 'regex.lint.alternation.unreachable', 'pattern' => '/x(?:a|ab)y*/', 'edited' => '/x(?:a)y*/', 'hint' => 'Put "ab" before "a", or remove it.', 'subject' => 'xaby', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'spaces in a row' => ['id' => 'regex.lint.literal.multipleSpaces', 'pattern' => '/(?:ab|a)  \w+b/', 'edited' => '/(?:ab|a) {2}\w+b/', 'hint' => 'Write " {2}" instead.', 'subject' => ' a  a  bb', 'lost' => self::BEFORE_10_41, 'told' => self::BEFORE_10_43];
        yield 'spaces in a row before a run' => ['id' => 'regex.lint.literal.multipleSpaces', 'pattern' => '/  \w+a/', 'edited' => '/ {2}\w+a/', 'hint' => 'Write " {2}" instead.', 'subject' => '  a  aa', 'lost' => self::BEFORE_10_41];
        yield 'spaces in a row that end the pattern' => ['id' => 'regex.lint.literal.multipleSpaces', 'pattern' => '/(?:ab|a)\w+  /', 'edited' => '/(?:ab|a)\w+ {2}/', 'hint' => 'Write " {2}" instead.', 'subject' => 'abc  ', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a lazy repeat at the end' => ['id' => 'regex.lint.quantifier.lazyEnd', 'pattern' => '/(?:ab|a)\w+?/', 'edited' => '/(?:ab|a)\w/', 'hint' => 'Write the minimum count, make the quantifier greedy, or anchor what must follow it.', 'subject' => 'abc', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a group repeated lazily at the end, whose body is lost once written alone' => ['id' => 'regex.lint.quantifier.lazyEnd', 'pattern' => '/(?:(?:19|1)\d+99)+?/', 'edited' => '/(?:(?:19|1)\d+99)/', 'hint' => 'Write the minimum count, make the quantifier greedy, or anchor what must follow it.', 'subject' => '1999'];
        yield 'a group repeated lazily at the end, a run after an optional character in it' => ['id' => 'regex.lint.quantifier.lazyEnd', 'pattern' => '/(?:-?\w+a)+?/', 'edited' => '/(?:-?\w+a)/', 'hint' => 'Write the minimum count, make the quantifier greedy, or anchor what must follow it.', 'subject' => 'b ba', 'lost' => self::BEFORE_10_41];
        yield 'an assertion the match may skip' => ['id' => $assertion, 'pattern' => '/(?:b|^)(?=x)?y*b/', 'edited' => '/(?:b|^)y*b/', 'hint' => 'Remove the quantifier to require the assertion, or remove the assertion.', 'subject' => 'b', 'safe' => 'Remove the quantifier to require the assertion.'];
        yield 'an assertion the match may skip, after the scheme of a link' => ['id' => $assertion, 'pattern' => '/(?:https?|ftp):\S+(?=x)*y/', 'edited' => '/(?:https?|ftp):\S+y/', 'hint' => 'Remove the quantifier to require the assertion, or remove the assertion.', 'subject' => 'https:ay', 'lost' => [], 'told' => self::BEFORE_10_43, 'safe' => 'Remove the quantifier to require the assertion.'];
        yield 'an assertion repeated once or more' => ['id' => $assertion, 'pattern' => '/(?:19|1)\d+(?=9)+99/', 'edited' => '/(?:19|1)\d+(?=9)99/', 'hint' => 'Remove the quantifier.', 'subject' => '1999', 'lost' => [], 'misread' => self::BEFORE_10_43, 'told' => self::BEFORE_10_43];
        yield 'the start of a word the match may skip' => ['id' => $assertion, 'pattern' => '/(?:b|^)[[:<:]]*x*b/', 'edited' => '/(?:b|^)\bx*b/', 'hint' => 'The pattern matches as with "\b" here: write "\b", or remove the quantifier to require the start of a word.', 'subject' => 'b', 'safe' => 'Remove the quantifier to require the start of a word.'];
        yield 'any character or a newline' => ['id' => $dotNewline, 'pattern' => '/(?:19|1)(?:.|\n)+99/', 'edited' => '/(?:19|1)[\s\S]+99/', 'hint' => $anyCharacter, 'subject' => '1999'];
        yield 'any character or a newline, where the dot takes one' => ['id' => $dotNewline, 'pattern' => '/(?:19|1)(?:.|\n)+99/s', 'edited' => '/(?:19|1)[\s\S]+99/s', 'hint' => 'Replace (.|\n) with [\s\S] for clarity, or remove the surrounding group if the "s" flag is already active.', 'subject' => '1999'];
        yield 'any character or a newline, captured' => ['id' => $dotNewline, 'pattern' => '/(?:19|1)(.|\n)*99/', 'edited' => '/(?:19|1)[\s\S]*99/', 'hint' => $anyCharacter, 'subject' => '199'];
        yield 'any character or a newline, captured five groups deep' => ['id' => $dotNewline, 'pattern' => '/(?:19|1)(((((.|\n)))))\d+99/', 'edited' => '/(?:19|1)(((([\s\S]))))\d+99/', 'hint' => $anyCharacter, 'subject' => '19199', 'lost' => ['10.37', '10.42'], 'misread' => ['10.35'], 'told' => self::BEFORE_10_43];
        yield 'any character or a newline after an atomic group' => ['id' => $dotNewline, 'pattern' => '/(?>a+|b)(?:.|\n)a/', 'edited' => '/(?>a+|b)[\s\S]a/', 'hint' => $anyCharacter, 'subject' => 'aaxa', 'lost' => [], 'told' => self::BEFORE_10_44];
        yield 'a character twice in a class' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:ab|a)[xx]+b/', 'edited' => '/(?:ab|a)[x]+b/', 'hint' => "Redundant elements: 'x' (duplicate)", 'subject' => 'axxb', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a letter twice in a class, before a count under ui' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:ab|b)[aa]\w{2}/ui', 'edited' => '/(?:ab|b)[a]\w{2}/ui', 'hint' => "Redundant elements: 'a' (duplicate)", 'subject' => 'baaa', 'lost' => ['10.49']];
        // A class that stays one compiles alike with a member taken out,
        // and one letter or its two cases as that letter.
        yield 'a digit twice in a class of two' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[99_]+99/', 'edited' => '/(?:19|1)[9_]+99/', 'hint' => "Redundant elements: '9' (duplicate)", 'subject' => '1999', 'lost' => [], 'misread' => self::BEFORE_10_43, 'told' => []];
        yield 'a digit twice in a class that holds a type' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[99\s]+99/', 'edited' => '/(?:19|1)[9\s]+99/', 'hint' => "Redundant elements: '9' (duplicate)", 'subject' => '1999', 'lost' => [], 'misread' => self::BEFORE_10_43, 'told' => []];
        yield 'a digit a range takes in' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[7-9_9]+99/', 'edited' => '/(?:19|1)[7-9_]+99/', 'hint' => "Redundant elements: '9' (covered by range '7'-'9')", 'subject' => '1999', 'lost' => [], 'misread' => self::BEFORE_10_43, 'told' => []];
        yield 'a letter twice beside its other case' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[xXx]?\d+99/', 'edited' => '/(?:19|1)[xX]?\d+99/', 'hint' => "Redundant elements: 'x' (duplicate)", 'subject' => '1999', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a letter past ASCII twice beside its other case' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[äÄä]?\d+99/u', 'edited' => '/(?:19|1)[äÄ]?\d+99/u', 'hint' => "Redundant elements: '\\x{E4}' (duplicate)", 'subject' => '1999', 'lost' => [], 'told' => self::BEFORE_10_43];
        // A locale may pair a byte past ASCII with another one, or with a
        // letter, as tr_TR.ISO8859-9 pairs "\xDD" with "i".
        yield 'a byte past ASCII twice beside another' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[\xA5\xB5\xA5]?\d+99/', 'edited' => '/(?:19|1)[\xA5\xB5]?\d+99/', 'hint' => "Redundant elements: '\\x{A5}' (duplicate)", 'subject' => '1999', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'a character past ASCII twice beside one of another letter' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[\xA5\xB5\xA5]?\d+99/u', 'edited' => '/(?:19|1)[\xA5\xB5]?\d+99/u', 'hint' => "Redundant elements: '\\x{A5}' (duplicate)", 'subject' => '1999', 'lost' => [], 'told' => []];
        yield 'a letter twice beside a byte past ASCII' => ['id' => 'regex.lint.charclass.redundant', 'pattern' => '/(?:19|1)[a\xB5a]?\d+99/', 'edited' => '/(?:19|1)[a\xB5]?\d+99/', 'hint' => "Redundant elements: 'a' (duplicate)", 'subject' => '1999', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'an element another covers' => ['id' => 'regex.lint.charclass.duplicateChars', 'pattern' => '/(?:ab|a)[\d5]+b/', 'edited' => '/(?:ab|a)[\d]+b/', 'hint' => 'Remove "5": the class matches the same characters without it.', 'subject' => 'a55b', 'lost' => [], 'told' => self::BEFORE_10_43];
        yield 'an element written twice' => ['id' => 'regex.lint.charclass.duplicateChars', 'pattern' => '/(?:ab|a)[\d\d]+5/', 'edited' => '/(?:ab|a)[\d]+5/', 'hint' => 'Remove one of the two.', 'subject' => 'a15', 'lost' => [], 'told' => self::BEFORE_10_43];
        // PCRE2 reads the two ends as one character before it compiles them.
        yield 'a range of one character' => ['id' => 'regex.lint.range.useless', 'pattern' => '/(?:19|1)[9-9]+99/', 'edited' => '/(?:19|1)[9]+99/', 'hint' => "Use '9' directly instead of a range.", 'subject' => '1999', 'lost' => [], 'misread' => self::BEFORE_10_43, 'told' => []];
        yield 'alternatives that take one character, repeated' => ['id' => 'regex.lint.overlap.charset', 'pattern' => '/(?:19|1)(?:\d|9)+99/', 'edited' => '/(?:19|1)\d+99/', 'hint' => $oneBranch, 'subject' => '1999'];
        yield 'two classes that share characters, repeated' => ['id' => 'regex.lint.overlap.charset', 'pattern' => '/(?:ba|b)(?:[a-c]|[b-d])+aa/', 'edited' => '/(?:ba|b)[a-d]+aa/', 'hint' => $oneBranch, 'subject' => 'baaa'];
    }

    /**
     * Oracle: the interpreter reads the two alike, and the JIT misreads the
     * pattern as written on some releases, and the edited one on those and
     * on the ones that lose or invent a match. An edit that takes a capture out is
     * compared by what the whole pattern matches.
     *
     * @param list<string> $lost    the releases whose JIT answers otherwise once edited (JitReadings)
     * @param list<string> $misread those that misread both
     */
    private function assertTheTwoReadAlike(string $pattern, string $edited, string $subject, array $lost, array $misread = []): void
    {
        $compared = self::captures($pattern) === self::captures($edited) ? null : 1;
        $matches = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($matches);
        // The JIT finds a match where the interpreter finds none, or the
        // subject holds one.
        $this->assertTrue([] !== $matches || [] !== [...$lost, ...$misread], $subject);
        $read = \array_slice($matches, 0, $compared);
        $matches = self::matchesOf(PcreInterpreter::pattern($edited), $subject);
        $this->assertIsArray($matches);
        $this->assertSame($read, \array_slice($matches, 0, $compared));

        if (self::runsTheJit() && self::isKnownFor([...$lost, ...$misread])) {
            foreach ([[$pattern, $misread], [$edited, [...$lost, ...$misread]]] as [$run, $releases]) {
                $matches = JitInAFreshProcess::matches($run, $subject);
                $this->assertIsArray($matches, $run);
                $this->assertSame(self::runsOneOf($releases), $read !== \array_slice($matches, 0, $compared), $run.' on PCRE2 '.\PCRE_VERSION);
            }
        }
    }

    /**
     * How many groups the pattern captures: each "(" but "\(", "(?:" and
     * "(*PRUNE)".
     */
    private static function captures(string $pattern): int
    {
        return (int) preg_match_all('/(?<!\\\\)\((?![?*])/', $pattern);
    }

    /**
     * The offsets the rule reports in the pattern, for the PHP and the PCRE2
     * named.
     *
     * @return list<int|null>
     */
    private static function reported(string $pattern, string $id, string $php, string $release): array
    {
        return array_map(static fn (RuleViolation $violation): ?int => $violation->offset, self::violations($pattern, $php, $release, $id));
    }

    /**
     * What the rule says to do.
     *
     * @return list<string|null>
     */
    private static function hints(string $pattern, string $php, string $release, string $id): array
    {
        return array_map(static fn (RuleViolation $violation): ?string => $violation->hint, self::violations($pattern, $php, $release, $id));
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern, string $php, string $release, string $id): array
    {
        return array_values(array_filter(
            self::analyzed($pattern, $php, $release),
            static fn (RuleViolation $violation): bool => $id === $violation->id,
        ));
    }

    /**
     * @param array<string, bool> $rules those turned on or off, over RULES
     *
     * @return list<RuleViolation>
     */
    private static function analyzed(string $pattern, string $php, string $release, array $rules = []): array
    {
        $parser = RegexParser::create(['cache' => null, 'php_version' => $php, 'pcre_version' => $release]);

        return array_values((new PatternLinter($parser->target(), rules: [...self::RULES, ...$rules]))->analyze($parser->parse($pattern)));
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
