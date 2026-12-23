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
use PHPRegex\Linter\Rule\InlineFlagsRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 sets the letters of a group, then takes off those after its hyphen:
 * "(?i-i)" turns "i" off. Where it was off, the two letters are redundant
 * together, and neither "-i" nor what it takes off can go alone.
 */
final class InlineFlagSetAndUnsetTest extends TestCase
{
    use PcreGates;

    /**
     * Atoms with a subject each flag changes the match of.
     */
    private const PROBES = [
        ['a', 'A'],
        ['.', "\n"],
        ['^b', "a\nb"],
        ['a b', 'ab'],
        ['[a b]', ' '],
        ['(a)', 'a'],
        ['(?<n>a)|(?<n>b)', 'b'],
        ['a+', 'aaa'],
    ];

    /**
     * Those of the options PCRE2 10.43 added.
     */
    private const LATER_PROBES = [
        ['k', "\u{212A}"],
        ['\d', "\u{663}"],
        ['\w', 'é'],
        ['[[:digit:]]', "\u{663}"],
    ];

    /**
     * @param string|null  $alone the pattern without the unset letters alone, null where it reads as the pattern does
     * @param list<string> $found the findings, each with its hint
     */
    #[Test]
    #[DataProvider('provideGroups')]
    public function test_a_letter_a_group_sets_and_takes_off_is_named_with_what_takes_it_off(string $pattern, string $without, ?string $alone, array $found, bool $later = false): void
    {
        if ($later) {
            $this->requiresPcre2('10.43', 'The options "r" and "a"');
        }

        $readings = self::readings($pattern);
        $this->assertSame(self::readings($without), $readings, 'Oracle: the pattern reads the same without the flags reported.');
        if (null !== $alone) {
            $this->assertNotSame(self::readings($alone), $readings, 'Oracle: the unset letter alone cannot go.');
        }

        $this->assertSame($found, array_map(
            static fn (RuleViolation $violation): string => $violation->message.(null === $violation->hint ? '' : ' | '.$violation->hint),
            self::violations($pattern),
        ));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, alone: string|null, found: list<string>, later?: bool}>
     */
    public static function provideGroups(): iterable
    {
        $together = static fn (string $flags, string $group, int $offset, string $was = 'the flag and turns it off, and it was off before'): string => \sprintf(
            'Inline flags %s in "%s" at offset %d are redundant; the group sets %s. | Remove %1$s from the inline flag group; together they change nothing.',
            $flags,
            $group,
            $offset,
            $was,
        );
        $several = 'the flags and turns them off, and they were off before';

        yield 'i' => ['pattern' => '/(?i-i)%s/', 'without' => '/%s/', 'alone' => '/(?i)%s/', 'found' => [$together("'i' and '-i'", '(?i-i)', 0)]];
        yield 's' => ['pattern' => '/(?s-s)%s/', 'without' => '/%s/', 'alone' => '/(?s)%s/', 'found' => [$together("'s' and '-s'", '(?s-s)', 0)]];
        yield 'm' => ['pattern' => '/(?m-m)%s/', 'without' => '/%s/', 'alone' => '/(?m)%s/', 'found' => [$together("'m' and '-m'", '(?m-m)', 0)]];
        yield 'x' => ['pattern' => '/(?x-x)%s/', 'without' => '/%s/', 'alone' => '/(?x)%s/', 'found' => [$together("'x' and '-x'", '(?x-x)', 0)]];
        yield 'xx taken off by x' => ['pattern' => '/(?xx-x)%s/', 'without' => '/%s/', 'alone' => '/(?xx)%s/', 'found' => [$together("'xx' and '-x'", '(?xx-x)', 0)]];
        yield 'x taken off by xx' => ['pattern' => '/(?x-xx)%s/', 'without' => '/%s/', 'alone' => '/(?x)%s/', 'found' => [$together("'x' and '-x'", '(?x-xx)', 0)]];
        yield 'n' => ['pattern' => '/(?n-n)%s/', 'without' => '/%s/', 'alone' => '/(?n)%s/', 'found' => [$together("'n' and '-n'", '(?n-n)', 0)]];
        yield 'J' => ['pattern' => '/(?J-J)%s/', 'without' => '/%s/', 'alone' => '/(?J)%s/', 'found' => [$together("'J' and '-J'", '(?J-J)', 0)]];
        yield 'U' => ['pattern' => '/(?U-U)%s/', 'without' => '/%s/', 'alone' => '/(?U)%s/', 'found' => [$together("'U' and '-U'", '(?U-U)', 0)]];
        yield 'r' => ['pattern' => '/(?r-r)%s/iu', 'without' => '/%s/iu', 'alone' => '/(?r)%s/iu', 'found' => [$together("'r' and '-r'", '(?r-r)', 0)], 'later' => true];
        yield 'aW' => ['pattern' => '/(?aW-aW)%s/u', 'without' => '/%s/u', 'alone' => '/(?aW)%s/u', 'found' => [$together("'aW' and '-aW'", '(?aW-aW)', 0)], 'later' => true];
        yield 'aW taken off by "a"' => ['pattern' => '/(?aW-a)%s/u', 'without' => '/%s/u', 'alone' => '/(?aW)%s/u', 'found' => [$together("'aW' and '-a'", '(?aW-a)', 0)], 'later' => true];
        yield 'two options taken off by one' => ['pattern' => '/(?aDaW-a)%s/u', 'without' => '/%s/u', 'alone' => '/(?aDaW)%s/u', 'found' => [$together("'aD', 'aW' and '-a'", '(?aDaW-a)', 0, $several)], 'later' => true];
        yield 'a scoped group' => ['pattern' => '/(?i-i:%s)/', 'without' => '/(?:%s)/', 'alone' => '/(?i:%s)/', 'found' => [$together("'i' and '-i'", '(?i-i:%s)', 0)]];
        yield 'a letter written twice on each side' => ['pattern' => '/(?ii-ii)%s/', 'without' => '/%s/', 'alone' => '/(?ii)%s/', 'found' => [$together("'i' and '-i'", '(?ii-ii)', 0)]];
        yield 'beside a letter the group sets' => ['pattern' => '/(?is-i)%s/', 'without' => '/(?s)%s/', 'alone' => '/(?is)%s/', 'found' => [$together("'i' and '-i'", '(?is-i)', 0)]];
        yield 'beside an option of "a" the group sets' => ['pattern' => '/(?aDaW-aW)%s/u', 'without' => '/(?aD)%s/u', 'alone' => '/(?aDaW)%s/u', 'found' => [$together("'aW' and '-aW'", '(?aDaW-aW)', 0)], 'later' => true];
        yield 'two letters' => ['pattern' => '/(?is-is)%s/', 'without' => '/%s/', 'alone' => '/(?is)%s/', 'found' => [$together("'i' and '-i'", '(?is-is)', 0), $together("'s' and '-s'", '(?is-is)', 0)]];
        yield 'after a group that turned it off' => ['pattern' => '/(?-i)(?i-i)%s/i', 'without' => '/(?-i)%s/i', 'alone' => '/(?-i)(?i)%s/i', 'found' => [
            'Inline flag \'-i\' in "(?-i)" at offset 0 overrides a flag set globally. | The \'i\' modifier after the closing delimiter sets the flag for the whole pattern, and \'-i\' turns it off here: drop the modifier and set \'i\' only on the groups that need it, as "(?i:...)".',
            $together("'i' and '-i'", '(?i-i)', 5),
        ]];

        // The flag was on: the hyphen turns it off, the letter before it
        // is what can go.
        yield 'a flag set before' => ['pattern' => '/(?i)(?i-i)%s/', 'without' => '/(?i)(?-i)%s/', 'alone' => '/(?i)(?i)%s/', 'found' => ['Inline flag \'i\' in "(?i-i)" at offset 4 is redundant; it is already set by an earlier inline flag group.']];
        yield 'xx where x was on' => ['pattern' => '/(?x)(?xx-x)%s/', 'without' => '/(?x)(?-x)%s/', 'alone' => '/(?x)(?xx)%s/', 'found' => ['Inline flag \'xx\' in "(?xx-x)" at offset 4 is redundant; \'-x\' in the same group turns it off.']];
        yield 'x where xx was on' => ['pattern' => '/(?xx)(?x-x)%s/', 'without' => '/(?xx)(?-x)%s/', 'alone' => '/(?xx)(?x)%s/', 'found' => ['Inline flag \'x\' in "(?x-x)" at offset 5 is redundant; \'-x\' in the same group turns it off.']];
        yield 'aW where aD was on' => ['pattern' => '/(?aD)(?aW-a)%s/u', 'without' => '/(?aD)(?-a)%s/u', 'alone' => '/(?aD)(?aW)%s/u', 'found' => ['Inline flag \'aW\' in "(?aW-a)" at offset 5 is redundant; \'-a\' in the same group turns it off.'], 'later' => true];
        yield 'aW beside the "a" that sets it' => ['pattern' => '/(?aaW-aW)%s/u', 'without' => '/(?a-aW)%s/u', 'alone' => '/(?aaW)%s/u', 'found' => ['Inline flag \'aW\' in "(?aaW-aW)" at offset 0 is redundant; \'-aW\' in the same group turns it off.'], 'later' => true];

        // Two "x" side by side are an option of their own, "xx": what keeps
        // them apart cannot go, whatever it does itself.
        yield 'i between two x' => ['pattern' => '/(?xix-i)%s/', 'without' => '/(?x)%s/', 'alone' => '/(?xx)%s/', 'found' => []];
        yield 'i between two x, in a scoped group' => ['pattern' => '/(?xix-i:%s)/', 'without' => '/(?x:%s)/', 'alone' => '/(?xx:%s)/', 'found' => []];
        yield 'i between two x, where i was on' => ['pattern' => '/(?xix)%s/i', 'without' => '/(?x)%s/i', 'alone' => '/(?xx)%s/i', 'found' => []];
        yield 'i between two x, where i and xx were on' => ['pattern' => '/(?xx)(?xix)%s/i', 'without' => '/(?xx)(?x)%s/i', 'alone' => '/(?xx)(?xx)%s/i', 'found' => []];
        yield 'two letters between two x, one of which can go' => ['pattern' => '/(?xisx-is)%s/', 'without' => '/(?xsx-s)%s/', 'alone' => '/(?xx)%s/', 'found' => [$together("'i' and '-i'", '(?xisx-is)', 0)]];
        yield 'i between two x that go with it' => ['pattern' => '/(?x)(?xix)%s/i', 'without' => '/(?x)%s/i', 'alone' => '/(?x)(?xx)%s/i', 'found' => [
            'Inline flag \'x\' in "(?xix)" at offset 4 is redundant; it is already set by an earlier inline flag group.',
            'Inline flag \'i\' in "(?xix)" at offset 4 is redundant; it is already set globally.',
        ]];

        // A letter written twice is one flag.
        yield 'x taken off twice where it was not on' => ['pattern' => '/(?-xx)%s/', 'without' => '/%s/', 'alone' => null, 'found' => ['Inline flag \'-x\' in "(?-xx)" at offset 0 is redundant; the flag is not set at this position. | Remove \'-x\' from the inline flag group; it has no effect unless the flag is enabled first.']];
        yield 'a letter set twice where it was on' => ['pattern' => '/(?i)(?ii)%s/', 'without' => '/(?i)%s/', 'alone' => null, 'found' => ['Inline flag \'i\' in "(?ii)" at offset 4 is redundant; it is already set by an earlier inline flag group.']];
    }

    /**
     * Every pair of letters set, with every letter taken off, after a group
     * that sets one: each finding is applied, and all those of a group
     * together, and the engine reads the same each time. A group that
     * changes nothing by a letter it both sets and takes off is reported.
     */
    #[Test]
    public function test_what_a_finding_names_can_go(): void
    {
        $letters = ['i', 's', 'm', 'x', 'xx', 'n', 'J', 'U'];
        if (version_compare(\PCRE_VERSION, '10.43', '>=')) {
            $letters = [...$letters, 'r', 'a', 'aW', 'aP', 'aT'];
        }

        $apart = $silent = [];
        $reported = 0;
        foreach ($letters as $at => $first) {
            $second = $letters[$at + 1] ?? 'i';
            foreach ($letters as $unset) {
                foreach (['', '(?'.$first.')', '(?'.$unset.')'] as $before) {
                    $pattern = static fn (string $group): string => '/'.$before.$group.'%s/iu';
                    $readings = self::readings($pattern('(?'.$first.$second.'-'.$unset.')'));
                    $named = [];
                    foreach (self::violations($pattern('(?'.$first.$second.'-'.$unset.')')) as $violation) {
                        if (InlineFlagsRule::ID_REDUNDANT !== $violation->id || \strlen($before) !== $violation->offset) {
                            continue;
                        }

                        $reported++;
                        $flags = self::named($violation);
                        $named = [...$named, ...$flags];
                        if (self::readings($pattern(self::without([$first, $second], [$unset], $flags))) !== $readings) {
                            $apart[] = $pattern('(?'.$first.$second.'-'.$unset.')').' without '.implode(' ', $flags);
                        }
                    }

                    if (self::readings($pattern(self::without([$first, $second], [$unset], $named))) !== $readings) {
                        $apart[] = $pattern('(?'.$first.$second.'-'.$unset.')').' without all of '.implode(' ', $named);
                    }

                    if ($first === $unset && [] === array_intersect($named, 'x' === $first ? ['x', 'xx'] : [$first])) {
                        $silent[] = $pattern('(?'.$first.$second.'-'.$unset.')');
                    }
                }
            }
        }

        $this->assertSame([], $apart);
        $this->assertSame([], $silent);
        $this->assertGreaterThan(150, $reported);
    }

    /**
     * The flags a finding names, "-i" for one the group takes off.
     *
     * @return list<string>
     */
    private static function named(RuleViolation $violation): array
    {
        preg_match('/^Inline flags? (.+?) in "/', $violation->message, $list);
        preg_match_all("/'([^']+)'/", $list[1] ?? '', $flags);

        return $flags[1];
    }

    /**
     * The group without the flags named, each however many times written.
     *
     * @param list<string> $set
     * @param list<string> $unset
     * @param list<string> $named
     */
    private static function without(array $set, array $unset, array $named): string
    {
        // "x" and "xx" are the letter written once or twice.
        $isOneOf = static fn (string $flag, array $flags): bool => '' === trim($flag, 'x') ? [] !== array_intersect(['x', 'xx'], $flags) : \in_array($flag, $flags, true);
        $off = array_map(static fn (string $flag): string => substr($flag, 1), array_values(array_filter($named, static fn (string $flag): bool => '-' === $flag[0])));
        $set = array_filter($set, static fn (string $flag): bool => !$isOneOf($flag, $named));
        $unset = array_filter($unset, static fn (string $flag): bool => !$isOneOf($flag, $off));

        return '(?'.implode('', $set).([] === $unset ? '' : '-'.implode('', $unset)).')';
    }

    /**
     * What each probe reads in place of the "%s" of the pattern, on the JIT
     * and on the interpreter: false where a name is given twice without J.
     *
     * @return list<array{int|false, array<array-key, string>}>
     */
    private static function readings(string $pattern): array
    {
        $probes = version_compare(\PCRE_VERSION, '10.43', '>=') ? [...self::PROBES, ...self::LATER_PROBES] : self::PROBES;
        $readings = [];
        foreach ($probes as [$atom, $subject]) {
            foreach (['', '(*NO_JIT)'] as $engine) {
                $matches = [];
                $readings[] = [@preg_match('/'.$engine.substr(str_replace('%s', $atom, $pattern), 1), $subject, $matches), $matches];
            }
        }

        return $readings;
    }

    /**
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern): array
    {
        return array_values(array_filter(
            (new PatternLinter())->analyze(Regex::create(['cache' => null])->parse($pattern)),
            static fn (RuleViolation $violation): bool => \in_array($violation->id, [InlineFlagsRule::ID_REDUNDANT, InlineFlagsRule::ID_OVERRIDE], true),
        ));
    }
}
