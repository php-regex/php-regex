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
use PHPRegex\Linter\Rule\OverlappingAlternationRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Linter\Rule\UnreachableBranchRule;
use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\ProcessPipes;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A branch PCRE never takes: wherever it could match, a branch before it
 * matches first, and nothing after the alternation sends the engine on.
 */
final class UnreachableBranchRuleTest extends TestCase
{
    use InstalledLocales;
    use LinearTimeAssertions;
    use PcreGates;

    /**
     * Asked for PCRE2 10.50: for an older release nothing is said to do where
     * its JIT may misread the pattern (see EditsTheJitMisreadsTest).
     *
     * @param list<string> $subjects subjects the branch matches, or that stand close to one
     */
    #[Test]
    #[DataProvider('provideBranchesNeverTaken')]
    public function test_a_branch_never_taken_is_reported(string $pattern, string $without, array $subjects, string $branch, int $offset, string $winner, string $hint): void
    {
        foreach ($subjects as $subject) {
            $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the pattern writes the same matches without the branch.');
        }

        $violations = $this->violationsFor($pattern, options: ['pcre_version' => '10.50']);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame(\sprintf('Alternation branch "%s" at offset %d is never taken: "%s" before it always matches first.', $branch, $offset, $winner), $violations[0]->message);
        $this->assertSame($offset, $violations[0]->offset);
        $this->assertSame($offset + \strlen($branch), $violations[0]->end);
        $this->assertSame($hint, $violations[0]->hint);
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, subjects: list<string>, branch: string, offset: int, winner: string, hint: string}>
     */
    public static function provideBranchesNeverTaken(): iterable
    {
        yield 'a word that starts with the one before it' => [
            'pattern' => '/(temp|templates|tmp)/', 'without' => '/(temp|tmp)/', 'subjects' => ['templates', 'my templates', 'template'],
            'branch' => 'templates', 'offset' => 6, 'winner' => 'temp', 'hint' => 'Put "templates" before "temp", or remove it.',
        ];
        yield 'at the top of the pattern' => [
            'pattern' => '/temp|templates/', 'without' => '/temp/', 'subjects' => ['templates'],
            'branch' => 'templates', 'offset' => 5, 'winner' => 'temp', 'hint' => 'Put "templates" before "temp", or remove it.',
        ];
        yield 'read caselessly' => [
            'pattern' => '/T|true/i', 'without' => '/T/i', 'subjects' => ['true', 'TRUE'],
            'branch' => 'true', 'offset' => 2, 'winner' => 'T', 'hint' => 'Put "true" before "T", or remove it.',
        ];
        yield 'past ASCII' => [
            'pattern' => '/(é|éa)/u', 'without' => '/(é)/u', 'subjects' => ['éa'],
            'branch' => 'éa', 'offset' => 4, 'winner' => 'é', 'hint' => 'Put "éa" before "é", or remove it.',
        ];
        yield 'only an optional item after it' => [
            'pattern' => '/x(?:a|ab)y*/', 'without' => '/x(?:a)y*/', 'subjects' => ['xab', 'xaby', 'xay'],
            'branch' => 'ab', 'offset' => 6, 'winner' => 'a', 'hint' => 'Put "ab" before "a", or remove it.',
        ];
        yield 'two groups, the longer number last' => [
            'pattern' => '/(\d+)|(\d+\.\d+)/', 'without' => '/(\d+)|(x\d+\.\d+)/', 'subjects' => ['1.5', 'a 10.25'],
            'branch' => '(\d+\.\d+)', 'offset' => 6, 'winner' => '(\d+)', 'hint' => 'Put "(\d+\.\d+)" before "(\d+)", or remove it.',
        ];
        yield 'a keyword after any word' => [
            'pattern' => '/[a-z]+|if/', 'without' => '/[a-z]+/', 'subjects' => ['if', 'iffy'],
            'branch' => 'if', 'offset' => 7, 'winner' => '[a-z]+', 'hint' => 'Remove it.',
        ];
        yield 'at the end of an atomic group' => [
            'pattern' => '/(?>temp|templates)s/', 'without' => '/(?>temp)s/', 'subjects' => ['templatess', 'temps', 'templates'],
            'branch' => 'templates', 'offset' => 8, 'winner' => 'temp', 'hint' => 'Put "templates" before "temp", or remove it.',
        ];
        yield 'a character of a shorthand, whatever follows' => [
            'pattern' => '/(?:\s|\t)x/', 'without' => '/(?:\s)x/', 'subjects' => ["\tx", " \t x", "\t"],
            'branch' => '\t', 'offset' => 6, 'winner' => '\s', 'hint' => 'Remove it.',
        ];
        yield 'a repeat that reads less, last' => [
            'pattern' => '/\w+|\w+ \d/', 'without' => '/\w+/', 'subjects' => ['a 1', 'b'],
            'branch' => '\w+ \d', 'offset' => 4, 'winner' => '\w+', 'hint' => 'Put "\w+ \d" before "\w+", or remove it.',
        ];
        yield 'a longer word after a word and a class' => [
            'pattern' => '/x(?:\d|ab|ab\d)/', 'without' => '/x(?:\d|ab)/', 'subjects' => ['xab1', 'x1'],
            'branch' => 'ab\d', 'offset' => 10, 'winner' => 'ab', 'hint' => 'Put "ab\d" before "ab", or remove it.',
        ];
        yield 'the same group, twice' => [
            'pattern' => '/(a)|(a)/', 'without' => '/(a)|(xa)/', 'subjects' => ['a', 'ba', 'aa'],
            'branch' => '(a)', 'offset' => 4, 'winner' => '(a)', 'hint' => 'Remove it.',
        ];
        yield 'the same word in the other case' => [
            'pattern' => '/^(?:foo|FOO)$/i', 'without' => '/^(?:foo)$/i', 'subjects' => ['FOO', 'foo', 'Foo'],
            'branch' => 'FOO', 'offset' => 8, 'winner' => 'foo', 'hint' => 'Remove it.',
        ];
        yield 'a word of a class of words' => [
            'pattern' => '/^(?:\w+|foo)-/', 'without' => '/^(?:\w+)-/', 'subjects' => ['foo-', 'foox-'],
            'branch' => 'foo', 'offset' => 8, 'winner' => '\w+', 'hint' => 'Remove it.',
        ];
        yield 'a group of its own, whatever follows' => [
            'pattern' => '/^(?:\w+|(foo))-/', 'without' => '/^(?:\w+|(!foo))-/', 'subjects' => ['foo-', 'foox-'],
            'branch' => '(foo)', 'offset' => 8, 'winner' => '\w+', 'hint' => 'Put "(foo)" before "\w+", or remove it.',
        ];
        yield 'under an option of its own group' => [
            'pattern' => '/(?i:t)|TRUE/', 'without' => '/(?i:t)/', 'subjects' => ['TRUE', 'true'],
            'branch' => 'TRUE', 'offset' => 7, 'winner' => '(?i:t)', 'hint' => 'Put "TRUE" before "(?i:t)", or remove it.',
        ];
        yield 'a repeat of what the branch before it reads once' => [
            'pattern' => '/x(?:a|a+)/', 'without' => '/x(?:a)/', 'subjects' => ['xa', 'xaaa'],
            'branch' => 'a+', 'offset' => 6, 'winner' => 'a', 'hint' => 'Remove one of the two: in the other order "a" is never taken.',
        ];
        yield 'a group no reference has to choose between' => [
            'pattern' => '/(x)\1(?:(a)|(ab))/', 'without' => '/(x)\1(?:(a)|(!ab))/', 'subjects' => ['xxab', 'xxa'],
            'branch' => '(ab)', 'offset' => 12, 'winner' => '(a)', 'hint' => 'Put "(ab)" before "(a)", or remove it.',
        ];
        yield 'the same strings, in one more group' => [
            'pattern' => '/(a)|((a))/', 'without' => '/(a)|((xa))/', 'subjects' => ['a', 'ba', 'aa'],
            'branch' => '((a))', 'offset' => 4, 'winner' => '(a)', 'hint' => 'Remove one of the two: in the other order "(a)" is never taken.',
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
     * @return iterable<string, array{pattern: string, without: string, subject: string}>
     */
    public static function provideBranchesTaken(): iterable
    {
        yield 'an end anchor after it' => ['pattern' => '/^(temp|templates)$/', 'without' => '/^(temp)$/', 'subject' => 'templates'];
        yield 'a boundary after it' => ['pattern' => '/(temp|templates)\b/', 'without' => '/(temp)\b/', 'subject' => 'templates'];
        yield 'a lookahead after it' => ['pattern' => '/(temp|templates)(?!l)/', 'without' => '/(temp)(?!l)/', 'subject' => 'templates'];
        yield 'a character after it' => ['pattern' => '/(temp|templates)\//', 'without' => '/(temp)\//', 'subject' => 'templates/'];
        yield 'a repeat around it' => ['pattern' => '/(?:a|ab)+c/', 'without' => '/(?:a)+c/', 'subject' => 'abc'];
        yield 'a call that goes on' => ['pattern' => '/(temp|templates)|x(?1)s/', 'without' => '/(temp)|x(?1)s/', 'subject' => 'xtemplatess'];
        yield 'the longer one first' => ['pattern' => '/(templates|temp)/', 'without' => '/(templates)/', 'subject' => 'temp'];
        yield 'another case' => ['pattern' => '/t|TRUE/', 'without' => '/t/', 'subject' => 'TRUE'];
        yield 'an empty match before it, refused once found' => ['pattern' => '/(x*|ab)/', 'without' => '/(x*)/', 'subject' => 'ab'];
        yield 'a repeat that gives nothing back' => ['pattern' => '/(?:a++|aa)a/', 'without' => '/(?:a++)a/', 'subject' => 'aaa'];
        yield 'an atomic group that gives nothing back' => ['pattern' => '/(?:(?>a+)|aa)a/', 'without' => '/(?:(?>a+))a/', 'subject' => 'aaa'];
        yield 'a repeat PCRE2 makes possessive' => ['pattern' => '/(?:a+|a)(?:b)?+a/', 'without' => '/(?:a+)(?:b)?+a/', 'subject' => 'aa'];
        yield 'a line break read as one' => ['pattern' => '/(?:\R|\r)\n/', 'without' => '/(?:\R)\n/', 'subject' => "\r\n"];
        yield 'an anchor in the branch before it' => ['pattern' => '/(?:foo$|foo)/', 'without' => '/(?:foo$)/', 'subject' => 'foobar'];
        yield 'a boundary in the branch before it' => ['pattern' => '/(?:foo\b|foo)/', 'without' => '/(?:foo\b)/', 'subject' => 'foobar'];
        yield 'a lookahead in the branch before it' => ['pattern' => '/(?:foo(?=x)|foo)/', 'without' => '/(?:foo(?=x))/', 'subject' => 'foobar'];
        yield 'a group a condition reads' => ['pattern' => '/(?:(a)|a)(?(1)b|c)/', 'without' => '/(?:(a))(?(1)b|c)/', 'subject' => 'ac'];
        yield 'a group a reference reads' => ['pattern' => '/^(?:(a)|a)(?!\1)/', 'without' => '/^(?:(a))(?!\1)/', 'subject' => 'aa'];
        yield 'only a part of what it matches' => ['pattern' => '/(\d|\w)+x/', 'without' => '/(\d)+x/', 'subject' => 'ax'];
        yield 'a dot that refuses the line break of two characters' => ['pattern' => '/(*CRLF)(?:.|\r)\n/', 'without' => '/(*CRLF)(?:.)\n/', 'subject' => "\r\n"];
        yield 'any character but that line break' => ['pattern' => '/(*CRLF)(?:\N|\r)\n/', 'without' => '/(*CRLF)(?:\N)\n/', 'subject' => "\r\n"];
        yield 'the only line break written, under ANYCRLF' => ['pattern' => '/(*NO_JIT)(*ANYCRLF)(?:\s|\n)a/', 'without' => '/(*NO_JIT)(*ANYCRLF)(?:\s)a/', 'subject' => "\r\na"];
        yield 'the only line break written, under ANY' => ['pattern' => '/(*NO_JIT)(*ANY)(?:\s|\n)a/', 'without' => '/(*NO_JIT)(*ANY)(?:\s)a/', 'subject' => "\r\na"];
        yield 'the only line break written, under CRLF' => ['pattern' => '/(*CRLF)(?:\s|\r)\z/', 'without' => '/(*CRLF)(?:\s)\z/', 'subject' => "\r\n"];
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

        $this->assertNotContains(UnreachableBranchRule::ID, array_map(static fn (RuleViolation $violation): string => $violation->id, $violations));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string}>
     */
    public static function provideScansOfAGroup(): iterable
    {
        yield 'by its number' => ['pattern' => '/^(?:(\w)|a)+(*scs:(1)b)$/', 'without' => '/^(?:(\w))+(*scs:(1)b)$/'];
        yield 'by its name' => ['pattern' => '/^(?:(?<n>\w)|a)+(*scan_substring:(<n>)b)$/', 'without' => '/^(?:(?<n>\w))+(*scan_substring:(<n>)b)$/'];
    }

    /**
     * The hint names the order to write: nothing is reported there any more.
     */
    #[Test]
    public function test_the_order_the_hint_asks_for_is_not_reported(): void
    {
        $read = 0;
        foreach (self::provideBranchesNeverTaken() as $row) {
            if (!str_starts_with($row['hint'], 'Put ')) {
                continue;
            }

            $read++;
            $ends = $row['offset'] + 1 + \strlen($row['branch']);
            $starts = strrpos(substr($row['pattern'], 0, $row['offset'] + 1), $row['winner'].'|');
            $this->assertIsInt($starts);
            $reordered = substr($row['pattern'], 0, $starts).$row['branch'].'|'.substr($row['pattern'], $starts, $row['offset'] - $starts).substr($row['pattern'], $ends);
            $this->assertNotFalse(@preg_match($reordered, ''), $reordered);

            $this->assertSame([], $this->violationsFor($reordered), $reordered);
        }

        $this->assertGreaterThan(5, $read);
    }

    /**
     * One mistake is reported once, by the rule that says it best.
     */
    #[Test]
    #[DataProvider('provideBranchesAnotherRuleNames')]
    public function test_a_branch_another_rule_names_is_left_to_it(string $pattern, string $without, string $rule): void
    {
        foreach (['foo', 'foofoox', 'a', 'Aa', '/', 'abABx', 'q-', 'aqz-', "\n", 'x'] as $subject) {
            $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the pattern writes the same matches without the branch.');
        }

        $this->assertSame([$rule], array_values(array_unique(array_column((new PatternLinter())->analyze(Regex::create()->parse($pattern)), 'id'))));
    }

    /**
     * @return iterable<string, array{pattern: string, without: string, rule: string}>
     */
    public static function provideBranchesAnotherRuleNames(): iterable
    {
        yield 'written twice' => ['pattern' => '/(foo|foo)/', 'without' => '/(foo)/', 'rule' => 'regex.lint.alternation.duplicateDisjunction'];
        yield 'written twice, the option set before it' => ['pattern' => '/(?:(?i)a|a)/', 'without' => '/(?:(?i)a)/', 'rule' => 'regex.lint.alternation.duplicateDisjunction'];
        yield 'written twice, escaped once' => ['pattern' => '#/|\/#', 'without' => '#/#', 'rule' => 'regex.lint.alternation.duplicateDisjunction'];
        yield 'written twice in a loop' => ['pattern' => '/(?:foo|foo)+x/', 'without' => '/(?:foo)+x/', 'rule' => 'regex.lint.alternation.duplicateDisjunction'];
        yield 'a text a loop reads in two ways' => ['pattern' => '/(?:ab|AB)+x/i', 'without' => '/(?:ab)+x/i', 'rule' => 'regex.lint.alternation.overlap'];
        yield 'a character a loop reads in two ways' => ['pattern' => '/(?:[a-z]|q)+-/', 'without' => '/(?:[a-z])+-/', 'rule' => 'regex.lint.overlap.charset'];
        yield 'a second empty branch' => ['pattern' => '/^(?:a||)$/', 'without' => '/^(?:a|)$/', 'rule' => 'regex.lint.alternation.empty'];
        yield 'a line break beside a dot that reads it' => ['pattern' => '/(.|\n)/s', 'without' => '/(.)/s', 'rule' => 'regex.lint.alternation.dotNewline'];
    }

    #[Test]
    public function test_a_branch_of_a_loop_is_reported_where_the_rules_on_overlaps_are_off(): void
    {
        $linter = new PatternLinter(rules: [OverlappingAlternationRule::ID_OVERLAP => false, OverlappingAlternationRule::ID_CHARSET => false]);

        foreach (['/(?:ab|AB)+x/i' => '/(?:ab)+x/i', '/(?:[a-z]|q)+-/' => '/(?:[a-z])+-/'] as $pattern => $without) {
            foreach (['abABx', 'ABx', 'xabx', 'q-', 'aqz-', 'qq'] as $subject) {
                $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the pattern writes the same matches without the branch.');
            }

            $this->assertSame([UnreachableBranchRule::ID], array_map(static fn (RuleViolation $violation): string => $violation->id, $linter->analyze(Regex::create()->parse($pattern))), $pattern);
        }
    }

    #[Test]
    public function test_a_branch_whose_option_reaches_the_next_one_is_not_reported(): void
    {
        $this->assertNotSame(self::everyMatch('/a|(?i)ab|c/', 'C'), self::everyMatch('/a|c/', 'C'), 'Oracle: the option of the second branch holds in the third.');

        $this->assertSame([], $this->violationsFor('/a|(?i)ab|c/'));
    }

    /**
     * No text can be made for a branch that reads nothing, and "(?xx)" is
     * an option the runs of the rule do not carry.
     */
    #[Test]
    public function test_a_branch_the_rule_cannot_run_is_not_reported(): void
    {
        foreach (['/^(?:\w|[^\s\S])x/' => '/^(?:\w)x/', '/(?xx)^(?:\s|\t)x/' => '/(?xx)^(?:\s)x/'] as $pattern => $without) {
            foreach (['ax', "\tx", ' x'] as $subject) {
                $this->assertSame(self::everyMatch($without, $subject), self::everyMatch($pattern, $subject), 'Oracle: the branch is never taken.');
            }

            $this->assertSame([], $this->violationsFor($pattern));
        }

        $this->assertCount(1, $this->violationsFor('/(?x)^(?:\s|\t)x/'));
    }

    /**
     * glibc's tr_TR.ISO-8859-9 pairs "i" with 0xDD and "I" with 0xFD: "I"
     * is another letter. Its cases are given to the library, as few
     * machines have the locale.
     */
    #[Test]
    public function test_a_branch_the_tables_of_the_target_locale_tell_apart_is_not_reported(): void
    {
        $pattern = '/^(?:i|I)$/i';
        $this->assertSame(self::everyMatch('/^(?:i)$/i', 'I'), self::everyMatch($pattern, 'I'), 'Oracle: under the tables PCRE2 is built with, "i" reads both.');
        $this->assertCount(1, $this->violationsFor($pattern));

        $cases = '';
        for ($byte = 0; $byte < 256; $byte++) {
            $cases .= \chr([0x49 => 0xFD, 0xFD => 0x49, 0x69 => 0xDD, 0xDD => 0x69][$byte] ?? (Ascii::isAlpha(\chr($byte)) ? $byte ^ 0x20 : $byte));
        }
        CharacterTables::useTables('xx_XX.CASES', $cases);
        $this->assertSame([], $this->violationsFor($pattern, 'xx_XX.CASES'));

        $locale = 'tr_TR.ISO-8859-9';
        $this->requiresLocale($locale, $pattern);
        CharacterTables::under($locale, function () use ($pattern): void {
            $this->assertNotSame(self::everyMatch('/^(?:i)$/i', 'I'), self::everyMatch($pattern, 'I'), 'Oracle: "i" does not read "I".');
        });
    }

    #[Test]
    public function test_a_group_called_elsewhere_is_not_reported(): void
    {
        $this->assertSame(1, preg_match('/(?:a|(ab))|x(?1)/', 'xab'), 'Oracle: the call runs the group of the branch.');

        $this->assertSame([], $this->violationsFor('/(?:a|(ab))|x(?1)/'));
    }

    /**
     * PCRE2's JIT reads a call of a repeat by how the whole pattern is
     * written: the branch is never taken, and the pattern misses a match
     * without it.
     */
    #[Test]
    public function test_a_branch_the_jit_needs_beside_a_call_of_a_repeat_is_not_reported(): void
    {
        if (self::runsTheJit()) {
            $this->assertNotSame(self::everyMatch('/(a*b)c(?1)d/', 'abcabcabd'), self::everyMatch('/(a*b|b)c(?1)d/', 'abcabcabd'), 'Oracle: the branch changes the matches.');
        }

        $this->assertSame([], $this->violationsFor('/(a*b|b)c(?1)d/'));

        $this->assertSame(self::everyMatch('/(a*b)cd/', 'abcd'), self::everyMatch('/(a*b|b)cd/', 'abcd'), 'Oracle: without the call, the branch changes nothing.');
        $this->assertCount(1, $this->violationsFor('/(a*b|b)cd/'));

        $this->requiresJit('/(a*b)c(?1)d/');
    }

    #[Test]
    public function test_each_branch_never_taken_is_reported_where_it_stands(): void
    {
        foreach (['up', 'up.b', 'do', 'down', 'updown'] as $subject) {
            $this->assertSame(self::everyMatch('/(up|do)/', $subject), self::everyMatch('/(up|up\.b|do|down)/', $subject), 'Oracle: the pattern writes the same matches without the two branches.');
        }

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
     * What the whole pattern says is read once, not again at each word:
     * sixteen times the words take sixteen times as long, and took 256
     * times; sixty-four are asked.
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
        }, ['short' => 64, 'long' => 1_024]);

        $seconds = CpuClock::leastInTurn($works);

        $this->assertLessThan(64 * $seconds['short'], $seconds['long'], \sprintf('%.0f ms for 64 words, %.0f ms for 1,024.', 1e3 * $seconds['short'], 1e3 * $seconds['long']));
    }

    /**
     * What the engine tries and what the rule reads again are both bounded:
     * each of these took seconds.
     *
     * @param \Closure(int): string $pattern
     */
    #[Test]
    #[DataProvider('provideLongAlternations')]
    public function test_a_long_alternation_is_read_in_a_time_that_grows_with_it(\Closure $pattern, int $size): void
    {
        $this->assertTrue(EngineProbe::compiles($pattern(8)), 'Oracle: PCRE2 compiles the shape.');
        $tree = Regex::create(['cache' => null])->parse($pattern(4 * $size));

        $this->assertLinearTime(static function () use ($tree): void {
            (new PatternLinter())->analyze($tree);
        }, $size, $pattern(1));
    }

    /**
     * @return iterable<string, array{pattern: \Closure(int): string, size: int}>
     */
    public static function provideLongAlternations(): iterable
    {
        $list = static fn (string $prefix, int $size): string => implode('|', array_map(static fn (int $word): string => $prefix.dechex($word), range(1, $size)));

        yield 'words beside a branch that backtracks' => ['pattern' => static fn (int $size): string => '/^(?:(?:\w+\s?)+:|\d|'.$list('the quick brown fox jumps over ', $size).')$/', 'size' => 128];
        yield 'branches that are no literal' => ['pattern' => static fn (int $size): string => '/(?:'.$list('[x]', $size).')z/', 'size' => 1_024];
        yield 'words the first one starts' => ['pattern' => static fn (int $size): string => '/a|'.$list('a', $size).'/', 'size' => 1_024];
        yield 'alternations after many start options' => ['pattern' => static fn (int $size): string => '/'.str_repeat('(*UCP)', 2 * $size).str_repeat('(?:\d|a)', $size).'/', 'size' => 1_024];
        yield 'alternations after many option settings' => ['pattern' => static fn (int $size): string => '/'.str_repeat('(?i)', 4 * $size).str_repeat('(?:\d|a)', $size).'/', 'size' => 1_024];
    }

    /**
     * What a rule adds to the branches it runs holds these delimiters, as
     * "(?-i:" does "-", ":", "?" and ")".
     */
    #[Test]
    #[TestWith(['*^(?:\s|\t)x*'])]
    #[TestWith(['-^(?:\s|\t)x-'])]
    #[TestWith([':^(\s|\t)x:'])]
    #[TestWith(['?^(\s|\t)x?'])]
    #[TestWith([')\s|\t)'])]
    #[TestWith(['=^(?:\s|\t)x='])]
    #[TestWith(['_^(?:\s|\t)x_'])]
    #[TestWith(["-^(?:[\x01#~%!@;,]|\\s|\\t)x-"])]
    #[TestWith(["-^(?:[\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16#~%!@;,]|\\s|\\t)x-"])]
    #[TestWith(["*^(?:[\x01\x02\x03#~%!@;,]|\\s|\\t)x*"])]
    #[TestWith(["/^(?:[\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16#~%!@;,(]|\\s|\\t)x/"])]
    #[TestWith(["=^(?:[\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16#~%!@;,)]|\\s|\\t)x="])]
    #[TestWith(["-^(?:[\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F#~%!@;,\"'&`]|\\s|\\t)x-"])]
    public function test_a_branch_never_taken_is_reported_between_any_delimiters(string $pattern): void
    {
        $this->assertSame(1, preg_match($pattern, "\tx"), 'Oracle: the pattern reads the text.');
        $this->assertSame(1, preg_match('/\s/', "\t"), 'Oracle: "\s" reads a tab.');

        $this->assertCount(1, $this->violationsFor($pattern));
    }

    /**
     * The branches are run under limits, which ini_set() sets: disabled for
     * a process, the pattern sets them itself.
     */
    #[Test]
    public function test_a_branch_never_taken_is_reported_where_ini_set_is_disabled(): void
    {
        $this->assertSame(["\tx"], preg_match('/^(?:\s|\t)x/', "\tx", $match) ? $match : [], 'Oracle: "\s" reads a tab.');

        // "(*LIMIT_MATCH=10000)" would end a pattern written between two "=" or "_".
        foreach (['/^(?:\s|\t)x/', '(^(?:\s|\t)x)', '=^(?:\s|\t)x=', '_^(?:\s|\t)x_', "=^(?:[\x01#~%!@;,]|\\s|\\t)x=", "=^(?:[\x01\x02\x03\x04\x05\x06\x07\x08\x0E\x0F\x10\x11\x12\x13\x14\x15\x16#~%!@;,]|\\s|\\t)x="] as $pattern) {
            $this->assertSame(1, preg_match($pattern, "\tx"), 'Oracle: the pattern reads the text.');
            $this->assertSame([UnreachableBranchRule::ID], $this->findingsWithoutIniSet($pattern), $pattern);
        }
    }

    /**
     * The first branch reads the text of the last one in 16,000 ways before
     * it fails, more than a run may take: what wins there is not known,
     * whatever the process allows.
     */
    #[Test]
    public function test_the_branches_run_under_the_same_limits_where_ini_set_is_disabled(): void
    {
        $pattern = '/^(?:(?:a|a)+b|\w{14}|a{14})c/';
        $text = str_repeat('a', 14).'c';
        $this->assertSame(1, preg_match($pattern, $text), 'Oracle: the pattern reads the text.');
        $this->assertFalse(@preg_match('/(*NO_JIT)(*LIMIT_MATCH=10000)'.substr($pattern, 1), $text), 'Oracle: not in 10,000 steps.');

        $this->assertSame([], $this->violationsFor($pattern));
        $this->assertSame([], $this->findingsWithoutIniSet($pattern));
    }

    /**
     * @return list<string>
     */
    private function findingsWithoutIniSet(string $pattern): array
    {
        $code = 'require '.var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true).';'
            .'echo function_exists("ini_set") ? "ini_set enabled" : "ini_set disabled", "\n";'
            .'foreach (\PHPRegex\Toolkit\Regex::create(["cache" => null])->lint('.var_export($pattern, true).') as $violation) { echo $violation->id, "\n"; }';

        $process = proc_open([\PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'disable_functions=ini_set', '-r', $code], ProcessPipes::descriptors(), $pipes);
        $this->assertIsResource($process);
        [$output, $errors] = ProcessPipes::drain($pipes);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(0, $exitCode, $errors);
        $lines = explode("\n", trim($output));
        $this->assertSame('ini_set disabled', array_shift($lines), $errors);

        return array_values(array_filter($lines, static fn (string $id): bool => UnreachableBranchRule::ID === $id));
    }

    /**
     * @return array{int|false, array<mixed>}
     */
    private static function everyMatch(string $pattern, string $subject): array
    {
        return [preg_match_all($pattern, $subject, $matches, \PREG_SET_ORDER), $matches];
    }

    /**
     * @param array{pcre_version?: string} $options those of the release asked for, the one that runs without them
     *
     * @return list<RuleViolation>
     */
    private function violationsFor(string $pattern, ?string $locale = null, array $options = []): array
    {
        $regex = Regex::create(null === $locale ? $options : ['cache' => null, 'locale' => $locale] + $options);

        return array_values(array_filter(
            (new PatternLinter($regex->target()))->analyze($regex->parse($pattern)),
            static fn (RuleViolation $violation): bool => UnreachableBranchRule::ID === $violation->id,
        ));
    }
}
