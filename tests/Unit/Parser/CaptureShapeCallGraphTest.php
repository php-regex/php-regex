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

namespace PHPRegex\Tests\Unit\Parser;

use PHPRegex\Parser\Analysis\CaptureFacts;
use PHPRegex\Parser\Analysis\CaptureShape;
use PHPRegex\Parser\Analysis\CaptureShapeAnalyzer;
use PHPRegex\Parser\Analysis\GroupIndex;
use PHPRegex\Parser\Analysis\Participation;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Groups that call one another, "(?&name)" or "(?1)": the body several
 * calls share is read once for each fact, and the shape says what the calls
 * read.
 */
final class CaptureShapeCallGraphTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * The facts a call asks of the body it runs: its values and whether it
     * starts off zero, each for a match and for a scan; whether it may be
     * "0"; whether it holds digits only; whether it holds no letter, of
     * each case.
     */
    private const FACTS = 8;

    /**
     * Each level calls the level below twice: entering every call reads
     * 2^depth bodies, and twenty levels a million of them. A fact is read
     * once per body, so the bodies read grow with the depth alone. The
     * pattern is marked first, as the analysis marks it before it reads.
     */
    #[Test]
    #[DataProvider('provideDoublingGraphs')]
    public function test_a_shared_body_is_read_once_per_fact(string $leaf, string $level): void
    {
        foreach ([10, 20] as $depth) {
            $ast = RegexParser::create()->parse('/(?(DEFINE)'.self::levels($depth, $leaf, $level).')(?&g'.$depth.')/');
            $facts = new CaptureFacts(groups: GroupIndex::of($ast->pattern));
            $facts->markAtStart($ast->pattern);
            $facts->markAtEnd($ast->pattern);
            $facts->of($ast->pattern);
            $facts->of($ast->pattern, true);

            // every level is read, and none more than once for a fact
            $this->assertGreaterThanOrEqual($depth + 1, $facts->bodiesRead());
            $this->assertLessThanOrEqual(self::FACTS * ($depth + 1), $facts->bodiesRead());
        }
    }

    /**
     * A body is read when a call asks: none is before, and a fact asked
     * again of the same node reads no body again.
     */
    #[Test]
    public function test_bodies_are_counted_as_calls_read_them(): void
    {
        $ast = RegexParser::create()->parse('/(?(DEFINE)(?<d>\d))(?&d)(?&d)/');
        $facts = new CaptureFacts(groups: GroupIndex::of($ast->pattern));

        // Each count is read into a variable: the count moves with every
        // fact asked, and an assertion on the call itself would freeze it.
        $before = $facts->bodiesRead();
        $facts->of($ast->pattern);
        $read = $facts->bodiesRead();
        $facts->of($ast->pattern);
        $again = $facts->bodiesRead();

        $this->assertSame(0, $before);
        $this->assertGreaterThan(0, $read);
        $this->assertSame($read, $again);
    }

    /**
     * A first branch of "^" wins where the alternation starts the pattern
     * and nothing follows it. The analysis marks the nodes of each case it
     * reads, so a call reads the body as it is marked by then, not as the
     * call before it read it.
     */
    #[Test]
    public function test_a_body_is_read_again_once_a_node_is_marked_at_the_start(): void
    {
        [$facts, $call, $next, $body] = self::twoCallsOfAnAlternation();

        $facts->markAtEnd($body);
        $this->assertSame(['', 'a'], $facts->of($call)['values']);

        $facts->markAtStart($body);
        $this->assertSame([''], $facts->of($next)['values']);
    }

    #[Test]
    public function test_a_body_is_read_again_once_a_node_is_marked_at_the_end(): void
    {
        [$facts, $call, $next, $body] = self::twoCallsOfAnAlternation();

        $facts->markAtStart($body);
        $this->assertSame(['', 'a'], $facts->of($call)['values']);

        $facts->markAtEnd($body);
        $this->assertSame([''], $facts->of($next)['values']);
    }

    /**
     * What the group around the top call holds at twenty levels, as the
     * calls entered one by one read it. Three levels are few enough to ask
     * the engine.
     *
     * @param list<string>|null                                                                           $values
     * @param array{nonFalsy: bool, digitsOnly: bool, decimalInt: bool, lowercase: bool, uppercase: bool} $facts
     */
    #[Test]
    #[DataProvider('provideTwentyLevels')]
    public function test_twenty_levels_read_what_their_calls_read(string $leaf, string $level, string $subject, int $min, int $max, ?array $values, array $facts): void
    {
        $this->assertSame(1, preg_match('/^(?(DEFINE)'.self::levels(3, $leaf, $level).')((?&g3))$/', $subject, $written));
        $this->assertSame($subject, $written[5]);

        $shape = self::analyze('/(?(DEFINE)'.self::levels(20, $leaf, $level).')((?&g20))/');
        $group = $shape->groups[22];

        $this->assertSame([$min, $max], [$shape->whole->minLength, $shape->whole->maxLength]);
        $this->assertSame([$min, $max], [$group->minLength, $group->maxLength]);
        $this->assertSame($values, $group->values);
        $this->assertSame($facts, [
            'nonFalsy' => $group->nonFalsy,
            'digitsOnly' => $group->digitsOnly,
            'decimalInt' => $group->decimalInt,
            'lowercase' => $group->lowercase,
            'uppercase' => $group->uppercase,
        ]);
    }

    /**
     * Whether a called group runs itself again is read once for the whole
     * call graph: a chain of levels, each calling the one below, is read in
     * a time that grows with the levels, where following the calls of each
     * level to the end of the chain took a time that grows with their
     * square.
     */
    #[Test]
    public function test_a_chain_of_calls_is_read_in_linear_time(): void
    {
        $this->assertSame(1, preg_match('/^(?(DEFINE)'.self::levels(3, 'a', '%s').')(?&g3)$/', 'a'));

        $this->assertSame('array{0: \'a\'}', self::analyze('/(?(DEFINE)'.self::levels(400, 'a', '%s').')(?&g400)/')->matchShape());
        $this->assertLinearTime(static function (int $levels): void {
            self::analyze('/(?(DEFINE)'.self::levels($levels, 'a', '%s').')(?&g'.$levels.')/');
        }, 250, 'A chain of calls');
    }

    /**
     * The interpreter of a release PCRE2 tagged before 10.43 keeps what a
     * call captured in the groups inside the called one, where the copies
     * PHP bundles and the later releases give them back: on 1234 those
     * write "2: 3" and "3: 4" without the JIT, these leave both unset. For
     * a target that keeps them, each of those groups may hold what its body
     * reads, or nothing, as the JIT ran the pattern or not; the called group
     * itself is set by no call.
     */
    #[Test]
    public function test_a_target_whose_interpreter_keeps_call_captures_lets_the_groups_inside_the_called_one_hold_a_value(): void
    {
        $pattern = '/(?(DEFINE)(?<pair>(\d)(\d)))((?&pair)(?&pair))/';
        $this->assertSame(1, preg_match($pattern, '1234'));

        $kept = (new CaptureShapeAnalyzer(new PcreTarget(80400, '10.42')))->analyze(RegexParser::create()->parse($pattern));
        $givenBack = (new CaptureShapeAnalyzer(PcreTarget::bundledWith(80300)))->analyze(RegexParser::create()->parse($pattern));

        foreach ([2, 3] as $number) {
            $this->assertSame(Participation::MayBeUnset, $kept->groups[$number]->participation, (string) $number);
            $this->assertTrue($kept->groups[$number]->digitsOnly, (string) $number);
            $this->assertSame(Participation::Never, $givenBack->groups[$number]->participation, (string) $number);
        }
        $this->assertSame(Participation::Never, $kept->groups[1]->participation, 'A call sets not the group it runs.');
        $this->assertSame("array{0: non-falsy-string&numeric-string, pair: '', 1: '', 2: ''|numeric-string, 3: ''|numeric-string, 4: non-falsy-string&numeric-string}", $kept->matchShape());
        $this->assertSame("array{0: non-falsy-string&numeric-string, pair: '', 1: '', 2: '', 3: '', 4: non-falsy-string&numeric-string}", $givenBack->matchShape());
    }

    /**
     * A group that runs itself again, through one call or through a ring of
     * calls, reads no value; one that calls a ring without being in it does.
     */
    #[Test]
    public function test_a_group_in_a_ring_of_calls_reads_no_value(): void
    {
        $this->assertSame(1, preg_match('/^(?(DEFINE)(?<a>x(?&b)?)(?<b>y(?&a)?)(?<c>z(?&a)))(?&c)$/', 'zxyx'));
        $this->assertSame(1, preg_match('/^(?(DEFINE)(?<a>x(?&b)?)(?<b>y(?&a)?)(?<c>z(?&a)))(?&c)$/', 'zx'));
        $this->assertSame(1, preg_match('/^(?(DEFINE)(?<a>x(?&b)?)(?<b>y)(?<c>z(?&a)))(?&c)$/', 'zxy'));
        $this->assertSame(1, preg_match('/^(?(DEFINE)(?<a>x(?&a)?))(?&a)$/', 'xxx'));

        $this->assertSame('array{0: non-falsy-string}', self::analyze('/(?(DEFINE)(?<a>x(?&b)?)(?<b>y(?&a)?)(?<c>z(?&a)))(?&c)/')->matchShape());
        $this->assertSame('array{0: \'zx\'|\'zy\'}', self::analyze('/(?(DEFINE)(?<a>x)(?<b>y)(?<c>z(?:(?&a)|(?&b))))(?&c)/')->matchShape());
        $this->assertSame('array{0: \'zx\'|\'zxy\'}', self::analyze('/(?(DEFINE)(?<a>x(?&b)?)(?<b>y)(?<c>z(?&a)))(?&c)/')->matchShape());
        $this->assertSame('array{0: string}', self::analyze('/(?(DEFINE)(?<a>x(?&a)?))(?&a)/')->matchShape());
    }

    /**
     * The pattern whose shape took seconds: twenty levels, each calling the
     * one below twice, and one call of the last.
     */
    #[Test]
    public function test_twenty_levels_called_once_read_a_million_letters(): void
    {
        $this->assertSame(1, preg_match('/^(?(DEFINE)'.self::levels(4, 'a', '%1$s%1$s').')(?&g4)$/', str_repeat('a', 16), $written));
        $this->assertSame([str_repeat('a', 16)], $written);

        $shape = self::analyze('/(?(DEFINE)'.self::levels(20, 'a', '%1$s%1$s').')(?&g20)/');

        $this->assertSame([1_048_576, 1_048_576], [$shape->whole->minLength, $shape->whole->maxLength]);
        $this->assertSame('array{0: lowercase-string&non-falsy-string}', $shape->matchShape());
        $this->assertCount(21, $shape->groups);
    }

    /**
     * @param array<int|string, string> $matches what the engine writes for the subject
     */
    #[Test]
    #[DataProvider('provideCallGraphs')]
    public function test_the_shape_reads_calls_as_the_engine_runs_them(string $pattern, string $subject, array $matches, string $expected): void
    {
        // The interpreter is asked: PHP runs a pattern through the JIT or
        // not as the process stands, and one packaged engine answers the
        // two differently for the groups inside a called one.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $written));
        if ($matches !== $written) {
            $this->requiresCallCapturesGivenBack($pattern);
        }
        $this->assertSame($matches, $written);

        $this->assertSame($expected, self::analyze($pattern)->matchShape());
    }

    /**
     * A call that returns groups, "(?&r(2))", gives back a group the body it
     * runs left unset, and the interpreter of PCRE2 10.47 to 10.49 counts
     * that group once the call set a later one: PHP writes it '' where no
     * later group is set. The JIT leaves it out, as does the interpreter of
     * PCRE2's development branch since PCRE2#1048 (pcre2test of 10.47, 10.48
     * and 10.49 write it "<unset>", of main nothing). The shape admits both.
     *
     * @param array<int|string, string> $counted what the interpreter of PCRE2 10.47 to 10.49 writes
     * @param array<int|string, string> $trimmed what the JIT writes
     */
    #[Test]
    #[DataProvider('provideReturnedGroups')]
    public function test_a_group_a_call_returns_may_be_written_unset(string $pattern, string $subject, array $counted, array $trimmed, string $expected): void
    {
        $this->requiresCompile($pattern);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted));
        $this->assertContains($interpreted, [$counted, $trimmed]);
        $this->assertSame(1, preg_match($pattern, $subject, $written));
        $this->assertContains($written, [$counted, $trimmed]);

        $this->assertSame($expected, self::analyze($pattern)->matchShape());
    }

    /**
     * Under PREG_OFFSET_CAPTURE the group the interpreter counts unset is a
     * pair at offset -1.
     */
    #[Test]
    public function test_a_group_a_call_returns_may_be_written_unset_with_its_offset(): void
    {
        $pattern = '/(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/';
        $this->requiresCompile($pattern);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), 'a', $interpreted, \PREG_OFFSET_CAPTURE));
        $this->assertContains($interpreted, [[0 => ['a', 0], 1 => ['', -1], 'r' => ['', -1], 2 => ['', -1]], [['a', 0]]]);

        $this->assertSame("array{0: array{'a'|'ax', int<0, max>}, 1?: array{''|'x', int<-1, max>}, r?: array{''|'a', int<-1, max>}, 2?: array{''|'a', int<-1, max>}}", self::analyze($pattern)->matchShape(\PREG_OFFSET_CAPTURE));
    }

    /**
     * From PCRE2 10.50 the interpreter counts a group a call returns only
     * where it is set (PCRE2#1048), as the JIT does: judged for 10.50, the
     * group is never written unset, and its key holds what the group read.
     * Judged for 10.49, or for no release, the shape still admits ''.
     *
     * @param array<int|string, string> $counted what the interpreter of PCRE2 10.47 to 10.49 writes
     * @param array<int|string, string> $trimmed what the JIT writes, and the interpreter from 10.50
     */
    #[Test]
    #[DataProvider('provideReturnedGroupsCountedWhereSet')]
    public function test_a_group_a_call_returns_is_written_unset_only_where_the_target_counts_it(string $pattern, string $subject, array $counted, array $trimmed, string $counting, string $setOnly): void
    {
        $this->requiresCompile($pattern);
        $countsWhereSet = PcreTarget::runtime()->supports(PcreFeature::ReturnedGroupsCountedWhereSet);
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject, $interpreted));
        $this->assertSame($countsWhereSet ? $trimmed : $counted, $interpreted, 'Oracle: the interpreter of the running PCRE2.');
        $this->assertSame(1, preg_match($pattern, $subject, $written));
        $this->assertContains($written, [$counted, $trimmed]);

        $this->assertSame($counting, (new CaptureShapeAnalyzer(new PcreTarget(80400, '10.49')))->analyze(RegexParser::create()->parse($pattern))->matchShape());
        $this->assertSame($counting, self::analyze($pattern)->matchShape());
        $this->assertSame($setOnly, (new CaptureShapeAnalyzer(new PcreTarget(80400, '10.50')))->analyze(RegexParser::create()->parse($pattern))->matchShape());
    }

    /**
     * @return \Iterator<string, array{pattern: string, subject: string, counted: array<int|string, string>, trimmed: array<int|string, string>, counting: string, setOnly: string}>
     */
    public static function provideReturnedGroupsCountedWhereSet(): \Iterator
    {
        yield 'the group the call runs' => [
            'pattern' => '/(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/', 'subject' => 'a',
            'counted' => [0 => 'a', 1 => '', 'r' => '', 2 => ''], 'trimmed' => ['a'],
            'counting' => "array{0: 'a'|'ax', 1?: ''|'x', r?: ''|'a', 2?: ''|'a'}",
            'setOnly' => "array{0: 'a'|'ax', 1?: ''|'x', r?: 'a', 2?: 'a'}",
        ];
        yield 'a group inside the group the call runs' => [
            'pattern' => '/^(?&r(2))(?(DEFINE)(?<r>(x)?(a)))/', 'subject' => 'a',
            'counted' => [0 => 'a', 'r' => '', 1 => '', 2 => ''], 'trimmed' => ['a'],
            'counting' => "array{0: 'a'|'xa', r?: '', 1?: '', 2?: ''|'x'}",
            'setOnly' => "array{0: 'a'|'xa', r?: '', 1?: '', 2?: 'x'}",
        ];
        yield 'a group set before the call' => [
            'pattern' => '/^(b)(?&r(3))(?(DEFINE)(?<r>(x)?(a)))/', 'subject' => 'ba',
            'counted' => [0 => 'ba', 1 => 'b', 'r' => '', 2 => '', 3 => ''], 'trimmed' => ['ba', 'b'],
            'counting' => "array{0: 'ba'|'bxa', 1: 'b', r?: '', 2?: '', 3?: ''|'x'}",
            'setOnly' => "array{0: 'ba'|'bxa', 1: 'b', r?: '', 2?: '', 3?: 'x'}",
        ];
    }

    /**
     * An analyzer read again forgets the groups a call of the pattern before
     * returned.
     */
    #[Test]
    public function test_an_analyzer_read_again_forgets_the_groups_a_call_returned(): void
    {
        $returning = '/^(?&r(2))(?(DEFINE)(?<r>(x)?(a)))/';
        $this->requiresCompile($returning);
        $this->assertSame(1, preg_match('/(a)(b)?/', 'a', $written));
        $this->assertSame(['a', 'a'], $written);

        $analyzer = CaptureShapeAnalyzer::forEveryRelease();
        $analyzer->analyze(RegexParser::create()->parse($returning));

        $this->assertSame("array{0: 'a'|'ab', 1: 'a', 2?: 'b'}", $analyzer->analyze(RegexParser::create()->parse('/(a)(b)?/'))->matchShape());
    }

    /**
     * @return \Iterator<string, array{leaf: string, level: string}>
     */
    public static function provideDoublingGraphs(): \Iterator
    {
        // each row doubles another reading when every call is entered
        yield 'a letter twice: its values, then its letters' => ['leaf' => 'a', 'level' => '%1$s%1$s'];
        yield 'a digit in either branch: its values' => ['leaf' => '1', 'level' => '(?:%1$s|%1$s)'];
        yield 'any digit twice: its digits and its letters' => ['leaf' => '\d', 'level' => '%1$s%1$s'];
        yield 'anything but zero in either branch: whether it may be "0"' => ['leaf' => '[^0]', 'level' => '(?:%1$s|%1$s)'];
        yield 'a number in either branch: whether it starts off zero' => ['leaf' => '[1-9]\d?', 'level' => '(?:%1$s|%1$s)'];
    }

    /**
     * @return \Iterator<string, array{leaf: string, level: string, subject: string, min: int, max: int, values: list<string>|null, facts: array{nonFalsy: bool, digitsOnly: bool, decimalInt: bool, lowercase: bool, uppercase: bool}}>
     */
    public static function provideTwentyLevels(): \Iterator
    {
        yield 'a letter twice' => [
            'leaf' => 'a', 'level' => '%1$s%1$s', 'subject' => 'aaaaaaaa', 'min' => 1_048_576, 'max' => 1_048_576, 'values' => null,
            'facts' => ['nonFalsy' => true, 'digitsOnly' => false, 'decimalInt' => false, 'lowercase' => true, 'uppercase' => false],
        ];
        yield 'a digit in either branch' => [
            'leaf' => '1', 'level' => '(?:%1$s|%1$s)', 'subject' => '1', 'min' => 1, 'max' => 1, 'values' => ['1'],
            'facts' => ['nonFalsy' => true, 'digitsOnly' => true, 'decimalInt' => true, 'lowercase' => true, 'uppercase' => true],
        ];
        yield 'any digit twice' => [
            'leaf' => '\d', 'level' => '%1$s%1$s', 'subject' => '01234567', 'min' => 1_048_576, 'max' => 1_048_576, 'values' => null,
            'facts' => ['nonFalsy' => true, 'digitsOnly' => true, 'decimalInt' => false, 'lowercase' => true, 'uppercase' => true],
        ];
        yield 'anything but zero in either branch' => [
            'leaf' => '[^0]', 'level' => '(?:%1$s|%1$s)', 'subject' => 'A', 'min' => 1, 'max' => 1, 'values' => null,
            'facts' => ['nonFalsy' => true, 'digitsOnly' => false, 'decimalInt' => false, 'lowercase' => false, 'uppercase' => false],
        ];
        yield 'a number in either branch' => [
            'leaf' => '[1-9]\d?', 'level' => '(?:%1$s|%1$s)', 'subject' => '42', 'min' => 1, 'max' => 2, 'values' => null,
            'facts' => ['nonFalsy' => true, 'digitsOnly' => true, 'decimalInt' => true, 'lowercase' => true, 'uppercase' => true],
        ];
    }

    /**
     * @return \Iterator<string, array{pattern: string, subject: string, matches: array<int|string, string>, expected: string}>
     */
    public static function provideCallGraphs(): \Iterator
    {
        // What a recursion reads is unknown, whoever calls it.
        yield 'a group that calls itself' => [
            'pattern' => '/(?(DEFINE)(?<r>a(?&r)?b))x((?&r))/', 'subject' => 'xaabb',
            'matches' => ['xaabb', 'r' => '', 1 => '', 2 => 'aabb'],
            'expected' => "array{0: non-falsy-string, r: '', 1: '', 2: string}",
        ];
        yield 'two groups that call each other' => [
            'pattern' => '/(?(DEFINE)(?<p>a(?&q)?)(?<q>b(?&p)?))((?&p))/', 'subject' => 'abab',
            'matches' => ['abab', 'p' => '', 1 => '', 'q' => '', 2 => '', 3 => 'abab'],
            'expected' => "array{0: string, p: '', 1: '', q: '', 2: '', 3: string}",
        ];
        yield 'a group called before it is defined' => [
            'pattern' => '/((?&d)-(?&d))(?(DEFINE)(?<d>\d\d))/', 'subject' => '12-34',
            'matches' => ['12-34', '12-34'],
            'expected' => 'array{0: non-falsy-string, 1: non-falsy-string}',
        ];
        yield 'a call of a group that holds captures' => [
            'pattern' => '/(?(DEFINE)(?<pair>(\d)(\d)))((?&pair)(?&pair))/', 'subject' => '1234',
            'matches' => ['1234', 'pair' => '', 1 => '', 2 => '', 3 => '', 4 => '1234'],
            'expected' => "array{0: non-falsy-string&numeric-string, pair: '', 1: '', 2: '', 3: '', 4: non-falsy-string&numeric-string}",
        ];
        yield 'two levels of digits off zero' => [
            'pattern' => '/(?(DEFINE)(?<d>[1-9])(?<dd>(?&d)(?&d)))((?&dd)(?&dd))/', 'subject' => '1234',
            'matches' => ['1234', 'd' => '', 1 => '', 'dd' => '', 2 => '', 3 => '1234'],
            'expected' => "array{0: decimal-int-string&non-falsy-string, d: '', 1: '', dd: '', 2: '', 3: decimal-int-string&non-falsy-string}",
        ];
        yield 'a sign from one group, a digit after it' => [
            'pattern' => '/(?(DEFINE)(?<s>-?)(?<n>(?&s)[1-9]))((?&n))/', 'subject' => '-5',
            'matches' => ['-5', 's' => '', 1 => '', 'n' => '', 2 => '', 3 => '-5'],
            'expected' => "array{0: decimal-int-string&non-falsy-string, s: '', 1: '', n: '', 2: '', 3: decimal-int-string&non-falsy-string}",
        ];
        yield 'zero in either branch' => [
            'pattern' => '/(?(DEFINE)(?<z>0)(?<o>(?:(?&z)|(?&z))))((?&o))/', 'subject' => '0',
            'matches' => ['0', 'z' => '', 1 => '', 'o' => '', 2 => '', 3 => '0'],
            'expected' => "array{0: '0', z: '', 1: '', o: '', 2: '', 3: '0'}",
        ];
        yield 'two levels of an uppercase letter' => [
            'pattern' => '/(?(DEFINE)(?<u>A)(?<v>(?&u)(?&u)))((?&v)(?&v))/', 'subject' => 'AAAA',
            'matches' => ['AAAA', 'u' => '', 1 => '', 'v' => '', 2 => '', 3 => 'AAAA'],
            'expected' => "array{0: 'AAAA', u: '', 1: '', v: '', 2: '', 3: 'AAAA'}",
        ];
        yield 'a body read caselessly' => [
            'pattern' => '/(?(DEFINE)(?<w>(?i)ab))((?&w)(?&w))/', 'subject' => 'aBAb',
            'matches' => ['aBAb', 'w' => '', 1 => '', 2 => 'aBAb'],
            'expected' => "array{0: non-falsy-string, w: '', 1: '', 2: non-falsy-string}",
        ];
        yield 'levels that are set themselves' => [
            'pattern' => '/(?<a>x)(?<b>(?&a)(?&a))(?<c>(?&b)(?&b))/', 'subject' => 'xxxxxxx',
            'matches' => ['xxxxxxx', 'a' => 'x', 1 => 'x', 'b' => 'xx', 2 => 'xx', 'c' => 'xxxx', 3 => 'xxxx'],
            'expected' => "array{0: 'xxxxxxx', a: 'x', 1: 'x', b: 'xx', 2: 'xx', c: 'xxxx', 3: 'xxxx'}",
        ];

        // The case that skips the optional group reads group 3 at the start
        // of the pattern, where its "^" wins: the call reads the same body
        // again there, and no longer what it read behind "xy".
        yield 'a called body the skipped group leaves at the start' => [
            'pattern' => '/(?:(x)(y))?(?:(?3)){0}(^|\d)/', 'subject' => '5',
            'matches' => ['', '', '', ''],
            'expected' => "array{0: lowercase-string&non-falsy-string, 1: 'x', 2: 'y', 3: ''|numeric-string}|array{0: '', 1: '', 2: '', 3: ''|numeric-string}",
        ];
        yield 'a called body behind the group that runs' => [
            'pattern' => '/(?:(x)(y))?(?:(?3)){0}(^|\d)/', 'subject' => 'xy5',
            'matches' => ['xy5', 'x', 'y', '5'],
            'expected' => "array{0: lowercase-string&non-falsy-string, 1: 'x', 2: 'y', 3: ''|numeric-string}|array{0: '', 1: '', 2: '', 3: ''|numeric-string}",
        ];
        // And at the end of the pattern, where nothing sends the engine back.
        yield 'a called body the skipped group leaves at the end' => [
            'pattern' => '/(?:(?1)){0}(^|\d)(?:(x)(y))?/', 'subject' => '5',
            'matches' => ['', ''],
            'expected' => "array{0: lowercase-string&non-falsy-string, 1: ''|numeric-string, 2: 'x', 3: 'y'}|array{0: '', 1: ''|numeric-string}",
        ];
    }

    /**
     * @return \Iterator<string, array{pattern: string, subject: string, counted: array<int|string, string>, trimmed: array<int|string, string>, expected: string}>
     */
    public static function provideReturnedGroups(): \Iterator
    {
        yield 'the group the call runs' => [
            'pattern' => '/(?&r(2))(x)?(?(DEFINE)(?<r>(a)))/', 'subject' => 'a',
            'counted' => [0 => 'a', 1 => '', 'r' => '', 2 => ''], 'trimmed' => ['a'],
            'expected' => "array{0: 'a'|'ax', 1?: ''|'x', r?: ''|'a', 2?: ''|'a'}",
        ];
        yield 'a group inside the group the call runs' => [
            'pattern' => '/^(?&r(2))(?(DEFINE)(?<r>(x)?(a)))/', 'subject' => 'a',
            'counted' => [0 => 'a', 'r' => '', 1 => '', 2 => ''], 'trimmed' => ['a'],
            'expected' => "array{0: 'a'|'xa', r?: '', 1?: '', 2?: ''|'x'}",
        ];
        yield 'the last of two groups returned' => [
            'pattern' => '/^(?&r(2,3))(?(DEFINE)(?<r>(x)?(y)?(a)))/', 'subject' => 'xa',
            'counted' => [0 => 'xa', 'r' => '', 1 => '', 2 => 'x', 3 => ''], 'trimmed' => [0 => 'xa', 'r' => '', 1 => '', 2 => 'x'],
            'expected' => "array{0: 'a'|'ya'|'xa'|'xya', r?: '', 1?: '', 2?: ''|'x', 3?: ''|'y'}",
        ];
        yield 'a group set before the call' => [
            'pattern' => '/^(b)(?&r(3))(?(DEFINE)(?<r>(x)?(a)))/', 'subject' => 'ba',
            'counted' => [0 => 'ba', 1 => 'b', 'r' => '', 2 => '', 3 => ''], 'trimmed' => ['ba', 'b'],
            'expected' => "array{0: 'ba'|'bxa', 1: 'b', r?: '', 2?: '', 3?: ''|'x'}",
        ];
        yield 'a recursion that returns a group' => [
            'pattern' => '/^(?(R)(x)?(a)|(?R(1))!)/', 'subject' => 'a!',
            'counted' => ['a!', ''], 'trimmed' => ['a!'],
            'expected' => "array{0: 'a'|'xa', 1: ''|'x', 2: 'a'}|array{0: non-falsy-string, 1?: ''|'x'}",
        ];
        yield 'a call in a lookahead' => [
            'pattern' => '/(?=(?&r(2)))a(?(DEFINE)(?<r>(x)?(a)))/', 'subject' => 'a',
            'counted' => [0 => 'a', 'r' => '', 1 => '', 2 => ''], 'trimmed' => ['a'],
            'expected' => "array{0: 'a', r?: '', 1?: '', 2?: ''|'x'}",
        ];
        // A negative lookahead keeps nothing, the count included.
        yield 'a call in a negative lookahead' => [
            'pattern' => '/(?!(?1(2))z)(a)(b)?/', 'subject' => 'a',
            'counted' => ['a', 'a'], 'trimmed' => ['a', 'a'],
            'expected' => "array{0: 'a'|'ab', 1: 'a', 2?: 'b'}",
        ];
    }

    /**
     * The groups g0 to g<depth>: g0 reads the leaf, and each one after it
     * calls the one before where the level says "%1$s".
     */
    private static function levels(int $depth, string $leaf, string $level): string
    {
        $groups = '(?<g0>'.$leaf.')';
        for ($number = 1; $number <= $depth; $number++) {
            $groups .= '(?<g'.$number.'>'.\sprintf($level, '(?&g'.($number - 1).')').')';
        }

        return $groups;
    }

    /**
     * The facts of /(?1)(?1)(^|a)/, its two calls, and the alternation
     * they run.
     *
     * @return array{0: CaptureFacts, 1: NodeInterface, 2: NodeInterface, 3: NodeInterface}
     */
    private static function twoCallsOfAnAlternation(): array
    {
        $pattern = RegexParser::create()->parse('/(?1)(?1)(^|a)/')->pattern;
        self::assertInstanceOf(SequenceNode::class, $pattern);
        [$call, $next, $group] = $pattern->children;
        self::assertInstanceOf(SubroutineNode::class, $call);
        self::assertInstanceOf(SubroutineNode::class, $next);
        self::assertInstanceOf(GroupNode::class, $group);
        self::assertInstanceOf(AlternationNode::class, $group->child);

        return [new CaptureFacts(groups: GroupIndex::of($pattern)), $call, $next, $group->child];
    }

    private static function analyze(string $pattern): CaptureShape
    {
        return CaptureShapeAnalyzer::forEveryRelease()->analyze(RegexParser::create()->parse($pattern));
    }
}
