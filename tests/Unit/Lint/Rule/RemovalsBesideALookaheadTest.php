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
use PHPRegex\Linter\Rule\EmptyGroupRule;
use PHPRegex\Linter\Rule\RedundantGroupRule;
use PHPRegex\Linter\Rule\ZeroQuantifierRule;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Three rules say an item can go without changing what the pattern matches:
 * an empty group, the brackets around one item, an item repeated no time.
 * The advice about one may be followed and not that about another, so every
 * choice of them is held to the engine here, the pattern opening on a
 * lookahead whose character PCRE2 looks for by how all of it is written,
 * or on a "(*COMMIT)", behind which where the search starts shows.
 */
final class RemovalsBesideALookaheadTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'A', 'b', 'x', 'y', 'aa', 'ab', 'ba', 'bA', 'bba', 'xa', 'ya', 'aab', 'abc', 'xabc', 'abx', 'abX'];

    /**
     * @param int<0, max> $findings how many the three rules have for the pattern
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_every_choice_of_the_removals_advised_finds_what_the_pattern_finds(string $pattern, int $findings): void
    {
        $found = $this->found($pattern);

        $removals = $this->removals($pattern);
        $this->assertCount($findings, $removals, $pattern);
        for ($choice = 1; $choice < 2 ** $findings; $choice++) {
            $rest = str_split($pattern);
            foreach ($removals as $index => $removed) {
                if (0 !== ($choice >> $index & 1)) {
                    $rest = array_diff_key($rest, array_flip($removed));
                }
            }

            $this->assertSame($found, $this->found(implode('', $rest)), $pattern.' became '.implode('', $rest));
        }
    }

    /**
     * A choice of what could go that finds something else, for each pattern
     * above none of the rules has a finding for.
     */
    #[Test]
    #[DataProvider('provideChoicesThatFindSomethingElse')]
    public function test_what_no_rule_advises_to_remove_changes_what_is_found(string $pattern, string $rest): void
    {
        $this->assertNotSame($this->found($pattern), $this->found($rest), $pattern.' became '.$rest);
        $this->assertSame([], $this->removals($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, findings: int<0, max>}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a group around a boundary, an empty one and a repeat of none, another character required' => ['pattern' => '/(?:\b)(?:)(?=a)x{0}b?c?/i', 'findings' => 3];
        yield 'the same inside the lookahead' => ['pattern' => '/(?=(?:\b)(?:)x{0}a)b?(?:c)?/', 'findings' => 4];
        yield 'two repeats of none whose second alternatives start with what follows' => ['pattern' => '/(?=(?:x|a){0}(?:y|a){0}a)[bc]?/', 'findings' => 2];
        yield 'an item beside a lookahead past a dot repeated' => ['pattern' => '/^(?=.*x)(?:a)x{0}(?:b)X/i', 'findings' => 3];
        yield 'no lookahead where the pattern opens' => ['pattern' => '/a(?=b)(?:)x{0}(?:b)c?/i', 'findings' => 3];
        yield 'a commitment after a character' => ['pattern' => '/b(*COMMIT:c)(?:)(?=a)x{0}(?:a)/', 'findings' => 3];
        yield 'a commitment after a caret' => ['pattern' => '/^(*COMMIT)(?:)(?=a)x{0}(?:a)/', 'findings' => 3];
        yield 'a pruning with a name' => ['pattern' => '/(?:)(*PRUNE:p)(?=a)x{0}(?:\w)/', 'findings' => 3];
        yield 'a letter of three cases further on' => ['pattern' => '/(?=(?:x|y){0})ab(?:)x{0}k?/iu', 'findings' => 3];
        yield 'a match that starts with a character' => ['pattern' => '/(?=(?:x|y){0})a(?:b)(?:)/', 'findings' => 3];
    }

    /**
     * @return iterable<string, array{pattern: string, rest: string}>
     */
    public static function provideChoicesThatFindSomethingElse(): iterable
    {
        yield 'the first of two repeats of none' => ['pattern' => '/(?=(?:x|a){0}(?:x|y){0}a)b?/', 'rest' => '/(?=(?:x|y){0}a)b?/'];
        yield 'the first repeat of none before a condition' => ['pattern' => '/(?=(?:x|a){0}(?(R)x|y){0}a)b?/', 'rest' => '/(?=(?(R)x|y){0}a)b?/'];
        yield 'an empty group before a repeat of none' => ['pattern' => '/(?=(?:)(?:x|y){0}a)b?/', 'rest' => '/(?=(?:x|y){0}a)b?/'];
        yield 'the brackets around a boundary' => ['pattern' => '/(?:\b)(?=a)b?A/i', 'rest' => '/\b(?=a)b?A/i'];
        yield 'the brackets around a comment in the lookahead' => ['pattern' => '/(?=(?:(?#c))(?:a|[aA]))b?/', 'rest' => '/(?=(?#c)(?:a|[aA]))b?/'];
        yield 'the group repeated no time, a letter of three cases after the first character' => ['pattern' => '/(?=(?:x|y){0})ak?/iu', 'rest' => '/(?=)ak?/iu'];
        yield 'a letter of three cases repeated no time' => ['pattern' => '/(?=(?:x|y){0})ak{0}/iu', 'rest' => '/(?=(?:x|y){0})a/iu'];
        yield 'the brackets around a reference repeated from zero' => ['pattern' => '/(?=(?:x|y){0})a(?:\1)?(b)?/', 'rest' => '/(?=(?:x|y){0})a\1?(b)?/'];
        yield 'an empty group before a reference repeated from zero' => ['pattern' => '/(?=(?:x|y){0})a(?:)\1?(b)?/', 'rest' => '/(?=(?:x|y){0})a\1?(b)?/'];
        yield 'an item repeated no time before a reference repeated from zero' => ['pattern' => '/(?=(?:x|y){0})ac{0}\1?(b)?/', 'rest' => '/(?=(?:x|y){0})a\1?(b)?/'];
        yield 'one of two groups on characters of one first byte' => ['pattern' => '/(?=(?:x|é){0}|(?:x|è){0})a?/u', 'rest' => '/(?=|(?:x|è){0})a?/u'];
        yield 'an empty group before a commitment with a name' => ['pattern' => '/(?:)(*COMMIT:c)(?=a)\w/', 'rest' => '/(*COMMIT:c)(?=a)\w/'];
        yield 'a group repeated no time before a commitment with a name' => ['pattern' => '/(?:x|y){0}(*COMMIT:c)(?=a)\w/', 'rest' => '/(*COMMIT:c)(?=a)\w/'];
        yield 'the brackets around an assertion before a commitment with a name' => ['pattern' => '/(?:\B)(*COMMIT:c)(?=a)\w/', 'rest' => '/\B(*COMMIT:c)(?=a)\w/'];
        yield 'an empty group before a commitment in the lookahead' => ['pattern' => '/(?:)(?=(*COMMIT:c)a)\w/', 'rest' => '/(?=(*COMMIT:c)a)\w/'];
        yield 'an item repeated no time after a reference to a shared name' => ['pattern' => '/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/', 'rest' => '/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>a/'];
        yield 'an item repeated no time after a commitment' => ['pattern' => '/(*COMMIT)x{0}a/', 'rest' => '/(*COMMIT)a/'];
        yield 'a DEFINE repeated no time after a commitment' => ['pattern' => '/(*COMMIT)a(?(DEFINE)x){0}/', 'rest' => '/(*COMMIT)a/'];
        yield 'both empty groups in a group' => ['pattern' => '/(?:(?:)(?:))(?=a)b?A/i', 'rest' => '/(?=a)b?A/i'];
    }

    /**
     * The offsets in the pattern of what each finding of the three rules
     * says can go: the item it names, or the brackets of it.
     *
     * @return list<list<int>>
     */
    private function removals(string $pattern): array
    {
        $parser = RegexParser::create(['cache' => null]);
        $removals = [];
        foreach ((new PatternLinter(target: $parser->target()))->analyze($parser->parse($pattern)) as $finding) {
            if (!\in_array($finding->id, [EmptyGroupRule::ID, RedundantGroupRule::ID, ZeroQuantifierRule::ID], true)) {
                continue;
            }

            $this->assertNotNull($finding->offset);
            $this->assertNotNull($finding->end);
            $from = $finding->offset + 1;
            $removals[] = RedundantGroupRule::ID === $finding->id ? [$from, $from + 1, $from + 2, $finding->end] : range($from, $finding->end);
        }

        return $removals;
    }

    /**
     * What the engine finds in each subject, with the JIT and without.
     *
     * @return list<array<array{string, int}>>
     */
    private function found(string $pattern): array
    {
        $found = [];
        foreach ([$pattern, '/(*NO_JIT)'.substr($pattern, 1)] as $read) {
            foreach (self::SUBJECTS as $subject) {
                $this->assertNotFalse(preg_match($read, $subject, $match, \PREG_OFFSET_CAPTURE), $read);
                $found[] = $match;
            }
        }

        return $found;
    }
}
