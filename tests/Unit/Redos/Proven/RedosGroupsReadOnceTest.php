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

use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\AtomReader;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\GroupReader;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosOptions;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a reference starts with and the texts of a group are read once for
 * each group and the options in force, those that read nothing the model
 * keeps included: a pattern of a few kilobytes that refers to one group, or
 * to a name many groups bear, a thousand times, or that nests its groups two
 * hundred deep, is analysed in time linear in its length. What is walked is
 * charged to the budget, and a budget spent leaves the answer unknown.
 *
 * Engine: PHP 8.4.29 / PCRE2 10.50.
 */
final class RedosGroupsReadOnceTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param \Closure(int): array{string, string} $write the pattern of a size, and a subject it matches
     */
    #[Test]
    #[DataProvider('provideGroupsReadAgain')]
    public function test_a_group_read_again_many_times_is_read_once(\Closure $write, int $size): void
    {
        [$pattern, $subject] = $write($size);
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the pattern matches what its groups read, read again.');

        $analyzer = new RedosAnalyzer();
        $this->assertLinearTime(static function (int $size) use ($analyzer, $write): void {
            $analyzer->analyze($write($size)[0]);
        }, $size, substr($pattern, 0, 40).'...');
    }

    /**
     * @return iterable<string, array{write: \Closure(int): array{string, string}, size: int}>
     */
    public static function provideGroupsReadAgain(): iterable
    {
        yield 'a name many groups bear' => ['write' => static function (int $size): array {
            [$groups, $references, $read, $again] = ['', '', '', ''];
            for ($index = 0; $index < $size; $index++) {
                $letter = \chr(0x61 + $index % 26);
                $groups .= '(?<n>'.$letter.')';
                $references .= '\k<n>'.$letter;
                $read .= $letter;
                $again .= 'a'.$letter;
            }

            return [
                '/(?J)^'.$groups.$references.'/',
                $read.$again,
            ];
        }, 'size' => 250];
        yield 'a long group' => ['write' => static function (int $size): array {
            [$group, $references, $read] = ['', '', ''];
            for ($index = 0; $index < $size; $index++) {
                $letter = \chr(0x6E + $index % 13);
                $group .= \chr(0x61 + $index % 13).'*';
                $references .= '\1'.$letter;
                $read .= $letter;
            }

            return [
                '/^('.$group.')'.$references.'/i',
                $read,
            ];
        }, 'size' => 500];
        yield 'groups in one another' => ['write' => static function (int $size): array {
            $pattern = '('.str_repeat('ab', 4_000).')';
            $subject = str_repeat('ab', 4_000);
            for ($depth = 1; $depth < $size; $depth++) {
                $pattern = '('.$pattern.'\\'.($size - $depth + 1).'{0}b*)';
            }

            return [
                '/^'.$pattern.'\1/i',
                $subject.$subject,
            ];
        }, 'size' => 50];
    }

    /**
     * @param class-string<NodeInterface> $type
     */
    #[Test]
    #[DataProvider('provideWhatIsReadAgain')]
    public function test_what_is_walked_is_charged_to_the_budget(string $pattern, string $subject, string $type): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the group is read again.');

        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $children = $regex->pattern->getChildren();
        $references = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof BackrefNode));
        $again = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof $type))[0];

        $read = static function (Budget $budget) use ($regex, $references, $again): void {
            $reader = new GroupReader($regex->pattern, new AtomReader($regex, new Budget(\PHP_INT_MAX, 1), []), $references, [], $budget);
            $again instanceof BackrefNode || $again instanceof SubroutineNode ? $reader->first($again, 0) : $reader->texts($again, 0);
        };
        $read(new Budget(100_000, 1));

        try {
            $read(new Budget(500, 1));
            $this->fail('A budget of 500 steps is spent.');
        } catch (ModelLimitException $limit) {
            $this->assertTrue($limit->budgetExceeded, $limit->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, type: class-string<NodeInterface>}>
     */
    public static function provideWhatIsReadAgain(): iterable
    {
        $many = '';
        for ($index = 0; $index < 1_000; $index++) {
            $many .= \chr(0x61 + $index % 26).'?';
        }

        yield 'the text of a long group' => ['pattern' => '/('.str_repeat('a', 1_000).')\1/', 'subject' => str_repeat('a', 2_000), 'type' => GroupNode::class];
        yield 'what a reference starts with' => ['pattern' => '/('.$many.')\1/', 'subject' => 'aa', 'type' => BackrefNode::class];
        yield 'what a call starts with' => ['pattern' => '/('.$many.')(?1)/', 'subject' => 'aa', 'type' => SubroutineNode::class];
    }

    /**
     * The texts of a group, with what the group in it read: those the engine
     * matches, both read again by their references, and no other of two
     * letters.
     *
     * @param list<list<string>>|null $texts what the group read, then what the group in it did, null where they are not told
     */
    #[Test]
    #[DataProvider('provideTextsOfAGroup')]
    public function test_the_texts_of_a_group_are_those_the_engine_reads(string $pattern, ?array $texts): void
    {
        $engine = [];
        foreach (['a', 'b', 'c', 'd'] as $first) {
            foreach (['a', 'b', 'c', 'd'] as $second) {
                if (1 === preg_match($pattern, $first.$second.$first.$second.$second, $match)) {
                    $engine[] = \array_slice($match, 1);
                }
            }
        }

        $this->assertSame($texts ?? [['ac', 'c'], ['bc', 'c']], $engine, 'Oracle: what the engine reads, and reads again.');

        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $children = $regex->pattern->getChildren();
        $references = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof BackrefNode));
        $group = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof GroupNode))[0];
        $read = (new GroupReader($regex->pattern, new AtomReader($regex, new Budget(\PHP_INT_MAX, 1), []), $references, []))->texts($group, 0);

        $write = static fn (array $sets): string => implode('', array_map(static fn (CharSet $set): string => \chr((int) $set->representative()), $sets));
        $this->assertSame($texts, null === $read ? null : array_map(static function (array $text) use ($write): array {
            ksort($text[1]);

            return array_values(array_map($write, $text[1]));
        }, $read), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, texts: list<list<string>>|null}>
     */
    public static function provideTextsOfAGroup(): iterable
    {
        yield 'two choices one after the other' => ['pattern' => '/^((?:a|b)(c|d))\1\2$/', 'texts' => [['ac', 'c'], ['ad', 'd'], ['bc', 'c'], ['bd', 'd']]];
        yield 'a group after a letter' => ['pattern' => '/^(a(b))\1\2$/', 'texts' => [['ab', 'b']]];
        yield 'a group after a choice' => ['pattern' => '/^((?:a|b)(c))\1\2$/', 'texts' => [['ac', 'c'], ['bc', 'c']]];
        yield 'an atomic group is not told' => ['pattern' => '/^((?>a|b)(c))\1\2$/', 'texts' => null];
    }

    /**
     * The reference at the end reads a group that starts with what the model
     * does not tell: neither what it starts with nor its texts are told.
     */
    #[Test]
    #[DataProvider('provideGroupsNotTold')]
    public function test_a_group_that_starts_with_what_is_not_told_is_not_told(string $pattern, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the group is read again.');

        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $children = $regex->pattern->getChildren();
        $references = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof BackrefNode));
        $groups = array_values(array_filter($children, static fn (NodeInterface $child): bool => $child instanceof GroupNode));
        $reader = new GroupReader($regex->pattern, new AtomReader($regex, new Budget(\PHP_INT_MAX, 1), []), $references, []);

        $this->assertSame([null, null], [$reader->first($references[0], 0), $reader->texts($groups[\count($groups) - 1], 0)]);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideGroupsNotTold(): iterable
    {
        yield 'before a letter' => ['pattern' => '/^(\Xa)\1$/', 'subject' => 'baba'];
        yield 'in one of two branches' => ['pattern' => '/^(\X|a)\1$/', 'subject' => 'bb'];
        yield 'a reference to another group' => ['pattern' => '/^(b)(\1a)\2$/', 'subject' => 'bbaba'];
    }

    /**
     * The loops after the reference are quadratic, and the engine pays for
     * them whatever the budget: once what stands before them has spent it,
     * the analysis proves neither that nor that the pattern is safe.
     */
    #[Test]
    #[DataProvider('provideBudgets')]
    public function test_a_budget_spent_on_what_a_group_reads_is_no_verdict(int $maxSteps, RedosProof $proof, ?int $degree): void
    {
        $pattern = '/^('.str_repeat('ab', 1_000).')\1a*a*$/';
        $this->assertSame(1, preg_match($pattern, str_repeat('ab', 2_000).'aaa'), 'Oracle: the reference reads the group again.');
        $this->assertEqualsWithDelta(2.0, PcreAttemptSteps::degree($pattern, str_repeat('ab', 2_000), 'a', '!', 200), 0.2, 'Oracle: the loops take n^2 steps.');

        $analysis = (new RedosAnalyzer(options: new RedosOptions(maxStates: 100_000, maxSteps: $maxSteps)))->analyze($pattern);
        $this->assertSame($proof, $analysis->proof, $analysis->headline());
        $this->assertSame($degree, $analysis->degree, $analysis->headline());
    }

    /**
     * @return iterable<string, array{maxSteps: int, proof: RedosProof, degree: int|null}>
     */
    public static function provideBudgets(): iterable
    {
        yield 'enough' => ['maxSteps' => 5_000_000, 'proof' => RedosProof::Proven, 'degree' => 2];
        yield 'less than the group takes' => ['maxSteps' => 1_500, 'proof' => RedosProof::BudgetExceeded, 'degree' => null];
    }
}
