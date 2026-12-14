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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Solver\EquivalenceResult;
use PHPRegex\Automata\Solver\IntersectionResult;
use PHPRegex\Automata\Solver\MatchEquivalenceResult;
use PHPRegex\Automata\Solver\SubsetResult;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LastByteWords;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * json_encode() of a solver result writes it under the keys a compare
 * command writes it under, which that command's document holds among
 * others: the verdict and its examples under snake_case keys, then the
 * target the patterns were read for, as PcreTarget::toArray() names it.
 */
final class SolverResultJsonTest extends TestCase
{
    private const TARGET = ['php' => '8.4', 'pcre' => '10.44', 'locale' => 'C'];

    #[Test]
    public function test_an_equivalence_result_is_written_as_the_compare_document(): void
    {
        // The engine first: [0-9]+ and \d+ take the same strings without u,
        // and "ab" is a whole match of ab? alone.
        $this->assertSame([1, 1], [preg_match('/^(?:[0-9]+)$/D', '42'), preg_match('/^(?:\d+)$/D', '42')]);
        $this->assertSame([1, 0], [preg_match('/^(?:ab?)$/D', 'ab'), preg_match('/^(?:a)$/D', 'ab')]);

        $solver = self::solver();

        $equivalent = $solver->equivalent('/[0-9]+/', '/\d+/');
        $this->assertSame(
            ['equivalent' => true, 'counterexample' => null, 'left_only_example' => null, 'right_only_example' => null, 'target' => self::TARGET],
            self::decoded($equivalent),
        );

        $leftOnly = $solver->equivalent('/ab?/', '/a/');
        $this->assertSame(
            ['equivalent' => false, 'counterexample' => 'ab', 'left_only_example' => 'ab', 'right_only_example' => null, 'target' => self::TARGET],
            self::decoded($leftOnly),
        );

        // The counterexample is the left one when there is one, the right
        // one otherwise.
        $rightOnly = $solver->equivalent('/a/', '/ab?/');
        $this->assertSame(
            ['equivalent' => false, 'counterexample' => 'ab', 'left_only_example' => null, 'right_only_example' => 'ab', 'target' => self::TARGET],
            self::decoded($rightOnly),
        );
        $this->assertSame($rightOnly->jsonSerialize(), self::decoded($rightOnly));
    }

    #[Test]
    public function test_a_subset_result_is_written_as_the_compare_document(): void
    {
        // The engine first: "edit" is a whole match of both, "a" of [a-z]+
        // alone.
        $this->assertSame([1, 1], [preg_match('/^(?:edit)$/D', 'edit'), preg_match('/^(?:[a-z]+)$/D', 'edit')]);
        $this->assertSame([1, 0], [preg_match('/^(?:[a-z]+)$/D', 'a'), preg_match('/^(?:edit)$/D', 'a')]);

        $solver = self::solver();

        $subset = $solver->subsetOf('/edit/', '/[a-z]+/');
        $this->assertSame(['subset' => true, 'counterexample' => null, 'target' => self::TARGET], self::decoded($subset));

        $notSubset = $solver->subsetOf('/[a-z]+/', '/edit/');
        $this->assertSame(['subset' => false, 'counterexample' => 'a', 'target' => self::TARGET], self::decoded($notSubset));
        $this->assertSame($notSubset->jsonSerialize(), self::decoded($notSubset));
    }

    #[Test]
    public function test_an_intersection_result_is_written_as_the_compare_document(): void
    {
        // The engine first: no string of letters is one of digits, and "a"
        // is a whole match of both [ab] and a.
        $this->assertSame([1, 0], [preg_match('/^(?:[a-z]+)$/D', 'a'), preg_match('/^(?:[0-9]+)$/D', 'a')]);
        $this->assertSame([1, 1], [preg_match('/^(?:[ab])$/D', 'a'), preg_match('/^(?:a)$/D', 'a')]);

        $solver = self::solver();

        $disjoint = $solver->intersection('/[a-z]+/', '/[0-9]+/');
        $this->assertSame(['disjoint' => true, 'example' => null, 'target' => self::TARGET], self::decoded($disjoint));

        $sharing = $solver->intersection('/[ab]/', '/a/');
        $this->assertSame(['disjoint' => false, 'example' => 'a', 'target' => self::TARGET], self::decoded($sharing));
        $this->assertSame($sharing->jsonSerialize(), self::decoded($sharing));
    }

    #[Test]
    public function test_a_match_equivalence_result_is_written_under_the_keys_of_an_equivalence(): void
    {
        // The engine first: on "ab" the first branch that matches wins, so
        // the two alternations write different matches.
        $this->assertSame(1, preg_match('/(a|ab)c?/', 'ab', $first));
        $this->assertSame(1, preg_match('/(ab|a)c?/', 'ab', $second));
        $this->assertSame([['a', 'a'], ['ab', 'ab']], [$first, $second]);
        $this->assertSame(1, preg_match('/a++b/', 'aab', $possessive));
        $this->assertSame(1, preg_match('/a+b/', 'aab', $greedy));
        $this->assertSame($greedy, $possessive);

        $solver = self::solver();

        $same = $solver->matchEquivalent('/a+b/', '/a++b/');
        $this->assertSame(['equivalent' => true, 'counterexample' => null, 'target' => self::TARGET], self::decoded($same));

        $different = $solver->matchEquivalent('/(a|ab)c?/', '/(ab|a)c?/');
        $this->assertSame(['equivalent' => false, 'counterexample' => 'ab', 'target' => self::TARGET], self::decoded($different));
        $this->assertSame($different->jsonSerialize(), self::decoded($different));
    }

    /**
     * The target is written as PcreTarget::toArray() names it: a patch
     * release of PHP and a locale other than C included. The engine that
     * ran the solver is not written, the target holds what the patterns
     * were read for.
     */
    #[Test]
    public function test_every_result_writes_the_target_it_was_read_for(): void
    {
        LastByteWords::give();
        $target = new PcreTarget(80425, '10.44', LastByteWords::LATIN1);
        $written = ['php' => '8.4.25', 'pcre' => '10.44', 'locale' => LastByteWords::LATIN1];
        $this->assertSame($written, $target->toArray());

        $results = [
            new IntersectionResult(false, 'ab', '10.49', $target),
            new SubsetResult(false, 'ab', '10.49', $target),
            new EquivalenceResult(false, 'ab', null, '10.49', $target),
            new MatchEquivalenceResult(false, 'ab', '10.49', $target),
        ];

        foreach ($results as $result) {
            $document = self::decoded($result);

            $this->assertSame($written, $document['target'], $result::class);
            $this->assertSame('target', array_key_last($document), $result::class);
            $this->assertArrayNotHasKey('pcre_version', $document, $result::class);
            $this->assertArrayNotHasKey('pcreVersion', $document, $result::class);
        }
    }

    #[Test]
    public function test_an_example_holding_a_multibyte_character_round_trips(): void
    {
        // The engine first: under u, "é" is one character that only the
        // first pattern matches, and "e" one that only the second does.
        $this->assertSame([1, 0], [preg_match('/^(?:é)$/Du', 'é'), preg_match('/^(?:e)$/Du', 'é')]);
        $this->assertSame([0, 1], [preg_match('/^(?:é)$/Du', 'e'), preg_match('/^(?:e)$/Du', 'e')]);

        $result = self::solver()->equivalent('/é/u', '/e/u');

        $this->assertSame(
            ['equivalent' => false, 'counterexample' => 'é', 'left_only_example' => 'é', 'right_only_example' => 'e', 'target' => self::TARGET],
            self::decoded($result),
        );
        $this->assertStringContainsString('"left_only_example":"é"', json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * An example is written as the solver found it: without u a byte that
     * is no UTF-8 is a string of its own, which json_encode() refuses
     * unless it is told what to do with it.
     */
    #[Test]
    public function test_an_example_that_is_not_utf8_is_written_raw(): void
    {
        // The engine first: without u the byte 0xFF is one character.
        $this->assertSame([1, 0], [preg_match("/^(?:\xFF)$/D", "\xFF"), preg_match('/^(?:a)$/D', "\xFF")]);

        $result = self::solver()->equivalent("/\xFF/", '/a/');

        $this->assertSame("\xFF", $result->jsonSerialize()['left_only_example']);
        $this->assertSame("\xFF", $result->jsonSerialize()['counterexample']);
        $this->assertFalse(json_encode($result));
        $this->assertSame(\JSON_ERROR_UTF8, json_last_error());

        $document = json_decode(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame("\u{FFFD}", $document['left_only_example']);
        $this->assertSame('a', $document['right_only_example']);
    }

    /**
     * A solver reading for PHP 8.4 and the PCRE2 it bundles, under C's
     * tables: the target every document of this class names.
     */
    private static function solver(): LanguageSolver
    {
        return new LanguageSolver(RegexParser::create(['php_version' => '8.4', 'locale' => 'C', 'cache' => null]));
    }

    /**
     * @return array<mixed>
     */
    private static function decoded(\JsonSerializable $result): array
    {
        $document = json_decode(json_encode($result, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }
}
