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

use PHPRegex\Linter\LintSeverity;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\UselessBranchRule;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A branch PCRE never takes: wherever it could match, a branch before it
 * matches first, and nothing after the alternation sends the engine on. And
 * a branch the pattern matches alike without, a later one matching all it
 * matches.
 */
final class UselessBranchRuleTest extends TestCase
{
    /**
     * @param list<string> $subjects subjects the branch alone matches
     */
    #[Test]
    #[DataProvider('provideBranchesNeverTaken')]
    public function test_a_branch_never_taken_is_reported(string $pattern, string $without, array $subjects, string $branch, int $offset, string $winner, string $hint): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the pattern writes the same matches without the branch.');
        }

        $violations = $this->violationsFor($pattern);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Alternation branch "%s" at offset %d is never taken: %s.', $branch, $offset, $winner), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($branch), $violations[0]->end);
        $this->assertSame($hint, $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string, int, string, string}>
     */
    public static function provideBranchesNeverTaken(): iterable
    {
        yield 'a word that starts with the one before it' => [
            '/(temp|templates|tmp)/', '/(temp|tmp)/', ['templates', 'my templates', 'template'],
            'templates', 6, '"temp" before it always matches first', 'Put "templates" before "temp", or remove it.',
        ];
        yield 'at the top of the pattern' => [
            '/temp|templates/', '/temp/', ['templates'],
            'templates', 5, '"temp" before it always matches first', 'Put "templates" before "temp", or remove it.',
        ];
        yield 'read caselessly' => [
            '/T|true/i', '/T/i', ['true', 'TRUE'],
            'true', 2, '"T" before it always matches first', 'Put "true" before "T", or remove it.',
        ];
        yield 'past ASCII' => [
            '/(é|éa)/u', '/(é)/u', ['éa'],
            'éa', 4, '"é" before it always matches first', 'Put "éa" before "é", or remove it.',
        ];
        yield 'only an optional item after it' => [
            '/x(?:a|ab)y*/', '/x(?:a)y*/', ['xab', 'xaby', 'xay'],
            'ab', 6, '"a" before it always matches first', 'Put "ab" before "a", or remove it.',
        ];
        yield 'two groups, the longer number last' => [
            '/(\d+)|(\d+\.\d+)/', '/(\d+)|(x\d+\.\d+)/', ['1.5', 'a 10.25'],
            '(\d+\.\d+)', 6, '"(\d+)" before it always matches first', 'Put "(\d+\.\d+)" before "(\d+)", or remove it.',
        ];
        yield 'a keyword after any word' => [
            '/[a-z]+|if/', '/[a-z]+/', ['if', 'iffy'],
            'if', 7, '"[a-z]+" before it matches all it matches', 'Remove it.',
        ];
        yield 'at the end of an atomic group' => [
            '/(?>temp|templates)s/', '/(?>temp)s/', ['templatess', 'temps', 'templates'],
            'templates', 8, '"temp" before it always matches first', 'Put "templates" before "temp", or remove it.',
        ];
        yield 'a character of a shorthand, whatever follows' => [
            '/(?:\s|\t)+x/', '/(?:\s)+x/', ["\tx", " \t x", "\t"],
            '\t', 6, '"\s" before it matches all it matches', 'Remove it.',
        ];
        yield 'a repeat that reads less, last' => [
            '/\w+|\w+ \d/', '/\w+/', ['a 1', 'b'],
            '\w+ \d', 4, '"\w+" before it always matches first', 'Put "\w+ \d" before "\w+", or remove it.',
        ];
        yield 'a longer word after a word and a class' => [
            '/x(?:\d|ab|ab\d)/', '/x(?:\d|ab)/', ['xab1', 'x1'],
            'ab\d', 10, '"ab" before it always matches first', 'Put "ab\d" before "ab", or remove it.',
        ];
        yield 'the same character, escaped' => [
            '#/|\/#', '#/#', ['a/b'],
            '\/', 2, '"/" before it matches all it matches', 'Remove it.',
        ];
        yield 'the same group, twice' => [
            '/(a)|(a)/', '/(a)|(xa)/', ['a', 'ba', 'aa'],
            '(a)', 4, '"(a)" before it matches all it matches', 'Remove it.',
        ];
        yield 'the same word in the other case' => [
            '/^(?:foo|FOO)$/i', '/^(?:foo)$/i', ['FOO', 'foo', 'Foo'],
            'FOO', 8, '"foo" before it matches all it matches', 'Remove it.',
        ];
        yield 'a word of a class of words' => [
            '/^(?:\w+|foo)-/', '/^(?:\w+)-/', ['foo-', 'foox-'],
            'foo', 8, '"\w+" before it matches all it matches', 'Remove it.',
        ];
        yield 'a group of its own, whatever follows' => [
            '/^(?:\w+|(foo))-/', '/^(?:\w+|(!foo))-/', ['foo-', 'foox-'],
            '(foo)', 8, '"\w+" before it matches all it matches', 'Put "(foo)" before "\w+", or remove it.',
        ];
        yield 'under an option of its own group' => [
            '/(?i:t)|TRUE/', '/(?i:t)/', ['TRUE', 'true'],
            'TRUE', 7, '"(?i:t)" before it always matches first', 'Put "TRUE" before "(?i:t)", or remove it.',
        ];
    }

    #[Test]
    #[DataProvider('provideBranchesTaken')]
    public function test_a_branch_the_engine_takes_is_not_reported(string $pattern, string $without, string $subject): void
    {
        $this->assertNotSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the branch changes the matches.');

        $this->assertSame([], $this->violationsFor($pattern));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideBranchesTaken(): iterable
    {
        yield 'an end anchor after it' => ['/^(temp|templates)$/', '/^(temp)$/', 'templates'];
        yield 'a boundary after it' => ['/(temp|templates)\b/', '/(temp)\b/', 'templates'];
        yield 'a lookahead after it' => ['/(temp|templates)(?!l)/', '/(temp)(?!l)/', 'templates'];
        yield 'a character after it' => ['/(temp|templates)\//', '/(temp)\//', 'templates/'];
        yield 'a repeat around it' => ['/(?:a|ab)+c/', '/(?:a)+c/', 'abc'];
        yield 'a call that goes on' => ['/(temp|templates)|x(?1)s/', '/(temp)|x(?1)s/', 'xtemplatess'];
        yield 'the longer one first' => ['/(templates|temp)/', '/(templates)/', 'temp'];
        yield 'another case' => ['/t|TRUE/', '/t/', 'TRUE'];
        yield 'an empty match before it, refused once found' => ['/(x*|ab)/', '/(x*)/', 'ab'];
        yield 'a repeat that gives nothing back' => ['/(?:a++|aa)a/', '/(?:a++)a/', 'aaa'];
        yield 'an atomic group that gives nothing back' => ['/(?:(?>a+)|aa)a/', '/(?:(?>a+))a/', 'aaa'];
        yield 'a repeat PCRE2 makes possessive' => ['/(?:a+|a)(?:b)?+a/', '/(?:a+)(?:b)?+a/', 'aa'];
        yield 'a line break read as one' => ['/(?:\R|\r)\n/', '/(?:\R)\n/', "\r\n"];
        yield 'an anchor in the branch before it' => ['/(?:foo$|foo)/', '/(?:foo$)/', 'foobar'];
        yield 'a lookahead in the branch before it' => ['/(?:foo(?=x)|foo)/', '/(?:foo(?=x))/', 'foobar'];
        yield 'a group a condition reads' => ['/(?:(a)|a)(?(1)b|c)/', '/(?:(a))(?(1)b|c)/', 'ac'];
        yield 'a group a reference reads' => ['/^(?:(a)|a)(?!\1)/', '/^(?:(a))(?!\1)/', 'aa'];
        yield 'only a part of what it matches' => ['/(\d|\w)+x/', '/(\d)+x/', 'ax'];
        yield 'a dot that refuses the line break of two characters' => ['/(*CRLF)(?:.|\r)\n/', '/(*CRLF)(?:.)\n/', "\r\n"];
        yield 'any character but that line break' => ['/(*CRLF)(?:\N|\r)\n/', '/(*CRLF)(?:\N)\n/', "\r\n"];
        yield 'the only line break written, under ANYCRLF' => ['/(*NO_JIT)(*ANYCRLF)(?:\s|\n)a/', '/(*NO_JIT)(*ANYCRLF)(?:\s)a/', "\r\na"];
        yield 'the only line break written, under ANY' => ['/(*NO_JIT)(*ANY)(?:\s|\n)a/', '/(*NO_JIT)(*ANY)(?:\s)a/', "\r\na"];
        yield 'the only line break written, under CRLF' => ['/(*CRLF)(?:\s|\r)\z/', '/(*CRLF)(?:\s)\z/', "\r\n"];
    }

    #[Test]
    #[DataProvider('provideScansOfAGroup')]
    public function test_a_group_a_scan_reads_is_not_reported(string $pattern, string $without): void
    {
        $target = new PcreTarget(80400, '10.50');
        if (PcreTarget::runtime()->supports(PcreFeature::ScanSubstring)) {
            $this->assertSame([1, 0], [preg_match($pattern, 'ba'), preg_match($without, 'ba')], 'Oracle: the scan reads what the group kept from the round before, which the branch leaves as it was.');
        }

        $violations = (new PatternLinter($target))->analyze(RegexParser::fromOptions(new ParserOptions(target: $target))->parse($pattern));

        $this->assertNotContains(UselessBranchRule::ID_UNREACHABLE, array_map(static fn (RuleViolation $violation): string => $violation->id, $violations));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideScansOfAGroup(): iterable
    {
        yield 'by its number' => ['pattern' => '/^(?:(\w)|a)+(*scs:(1)b)$/', 'without' => '/^(?:(\w))+(*scs:(1)b)$/'];
        yield 'by its name' => ['pattern' => '/^(?:(?<n>\w)|a)+(*scan_substring:(<n>)b)$/', 'without' => '/^(?:(?<n>\w))+(*scan_substring:(<n>)b)$/'];
    }

    #[Test]
    public function test_a_branch_written_twice_is_left_to_the_rule_on_duplicates(): void
    {
        $ids = array_map(static fn (RuleViolation $violation): string => $violation->id, (new PatternLinter())->analyze(Regex::create()->parse('/(foo|foo)/')));

        $this->assertSame(['regex.lint.alternation.duplicateDisjunction'], $ids);
    }

    #[Test]
    public function test_a_branch_whose_option_reaches_the_next_one_is_not_reported(): void
    {
        $this->assertNotSame(self::everyMatch('/a|(?i)ab|c/', 'C'), self::everyMatch('/a|c/', 'C'), 'Oracle: the option of the second branch holds in the third.');

        $this->assertSame([], $this->violationsFor('/a|(?i)ab|c/'));
    }

    #[Test]
    public function test_a_group_called_elsewhere_is_not_reported(): void
    {
        $this->assertSame(1, preg_match('/(?:a|(ab))|x(?1)/', 'xab'), 'Oracle: the call runs the group of the branch.');

        $this->assertSame([], $this->violationsFor('/(?:a|(ab))|x(?1)/'));
    }

    #[Test]
    public function test_each_branch_never_taken_is_reported_where_it_stands(): void
    {
        $this->assertSame([4, 13], array_map(static fn (RuleViolation $violation): ?int => $violation->offset, $this->violationsFor('/(up|up\.b|do|down)/')));
    }

    #[Test]
    public function test_two_long_branches_are_quoted_from_where_they_part(): void
    {
        $long = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $this->assertSame(1, preg_match('/'.$long.'|'.$long.'xyz/', $long.'xyz', $matches));
        $this->assertSame($long, $matches[0], 'Oracle: the first branch wins.');

        $violations = $this->violationsFor('/'.$long.'|'.$long.'xyz/');

        $this->assertCount(1, $violations);
        $this->assertSame('Alternation branch "…23456789xyz" at offset 37 is never taken: "…23456789" before it always matches first.', $violations[0]->message);
        $this->assertSame('Put "…23456789xyz" before "…23456789", or remove it.', $violations[0]->hint);
    }

    /**
     * What the whole pattern says is read once, not again at each word: four
     * times the words take four times the time at most, and took sixteen.
     */
    #[Test]
    public function test_a_long_list_of_words_is_read_in_a_time_that_grows_with_it(): void
    {
        $works = array_map(static function (int $words): \Closure {
            $list = implode('|', array_map(static fn (int $word): string => substr(md5((string) $word), 0, 8), range(1, $words)));
            $tree = Regex::create(['cache' => null])->parse('/^(?:\w+|'.$list.')$/');

            return static function () use ($tree): void {
                (new PatternLinter())->analyze($tree);
            };
        }, ['short' => 250, 'long' => 1_000]);

        $seconds = CpuClock::leastInTurn($works);

        $this->assertLessThan(8 * $seconds['short'], $seconds['long'], \sprintf('%.0f ms for 250 words, %.0f ms for 1,000.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
    }

    #[Test]
    #[DataProvider('provideBranchesALaterOneMakesUseless')]
    public function test_a_branch_a_later_one_makes_useless_is_reported(string $pattern, string $without, string $branch, int $offset): void
    {
        foreach (['core', 'corex', 'x', 'ac', 'bc', 'aac', '1', '12', 'foobar', 'fooxbar'] as $subject) {
            $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the pattern writes the same matches without the branch.');
        }

        $violations = $this->violationsFor($pattern, UselessBranchRule::ID_REDUNDANT);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Alternation branch "%s" at offset %d changes nothing: without it the pattern gives the same matches.', $branch, $offset), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($branch), $violations[0]->end);
        $this->assertSame('Remove it, unless it is there for the reader.', $violations[0]->hint);
        $this->assertSame(LintSeverity::Style, $violations[0]->severity);
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function provideBranchesALaterOneMakesUseless(): iterable
    {
        yield 'a word a class of words holds' => ['/^(core|[a-z][a-z0-9_]+)$/', '/^([a-z][a-z0-9_]+)$/', 'core', 2];
        yield 'a character a class holds' => ['/(?:a|[ab])c/', '/(?:[ab])c/', 'a', 3];
        yield 'a repeat a longer one holds' => ['/^(?:\d|\d+)$/', '/^(?:\d+)$/', '\d', 4];
        yield 'before an optional character' => ['/foo(?:x|x?)bar/', '/foo(?:x?)bar/', 'x', 6];
    }

    #[Test]
    #[DataProvider('provideBranchesThatChangeTheMatches')]
    public function test_a_branch_that_changes_the_matches_is_not_reported_as_useless(string $pattern, string $without, string $subject): void
    {
        $this->assertNotSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the branch changes the matches.');

        $this->assertSame([], $this->violationsFor($pattern, UselessBranchRule::ID_REDUNDANT));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideBranchesThatChangeTheMatches(): iterable
    {
        yield 'a word that wins first' => ['/(core|[a-z]+)/', '/([a-z]+)/', 'corex'];
        yield 'a word with a group of its own' => ['/^(?:(core)|[a-z]+)$/', '/^(?:[a-z]+)$/', 'core'];
        yield 'a word no other branch matches' => ['/^(core|\d+)$/', '/^(\d+)$/', 'core'];
        yield 'an empty match found once more' => ['/(?:|a?)/', '/(?:a?)/', 'a'];
    }

    #[Test]
    public function test_a_branch_later_ones_make_useless_is_not_reported_beside_one_never_taken(): void
    {
        $this->assertSame([], $this->violationsFor('/^(?:foo|FOO)$/i', UselessBranchRule::ID_REDUNDANT));
        $this->assertSame([], $this->violationsFor('/^(?:foo|foo)$/', UselessBranchRule::ID_REDUNDANT));
    }

    #[Test]
    public function test_a_branch_a_later_one_makes_useless_is_not_reported_by_default(): void
    {
        $this->assertSame([], (new PatternLinter())->analyze(Regex::create()->parse('/^(core|[a-z][a-z0-9_]+)$/')));
    }

    /**
     * @return array{int|false, array<mixed>}
     */
    private static function everyMatch(string $pattern, string $subject): array
    {
        return [preg_match_all($pattern, $subject, $matches, \PREG_SET_ORDER), $matches];
    }

    /**
     * @return list<RuleViolation>
     */
    private function violationsFor(string $pattern, string $id = UselessBranchRule::ID_UNREACHABLE): array
    {
        return array_values(array_filter(
            (new PatternLinter(rules: [UselessBranchRule::ID_REDUNDANT => true]))->analyze(Regex::create()->parse($pattern)),
            static fn (RuleViolation $violation): bool => $id === $violation->id,
        ));
    }
}
