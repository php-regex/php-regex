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

namespace PHPRegex\Tests\Unit\Toolkit\Report;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Linter\RangePoints;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Report\Comparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the compare command and the MCP tool share: the note on a check that
 * passes for want of a subject, and the document.
 */
final class ComparisonTest extends TestCase
{
    /**
     * "/a(?=b)/" needs a "b" after the end of the subject it matches whole,
     * so it matches none: the check passes, and says why.
     *
     * @param value-of<Comparison::METHODS> $method
     */
    #[Test]
    #[DataProvider('provideNotes')]
    public function test_a_check_that_passes_for_want_of_a_subject_says_so(string $pattern1, string $pattern2, string $method, ?string $note): void
    {
        foreach (['/^(?:a(?=b))\z/', '/^(?:c(?=d))\z/'] as $whole) {
            foreach (['', 'a', 'ab', 'c', 'cd'] as $subject) {
                $this->assertSame(0, preg_match($whole, $subject), $whole.' on "'.$subject.'"');
            }
        }
        $this->assertSame(1, preg_match('/^(?:c)\z/', 'c'));

        $this->assertSame($note, self::compare($pattern1, $pattern2, $method)->note);
    }

    /**
     * @return iterable<string, array{pattern1: string, pattern2: string, method: value-of<Comparison::METHODS>, note: string|null}>
     */
    public static function provideNotes(): iterable
    {
        $neither = 'Neither pattern matches a subject as a whole: the check passes for that reason alone.';
        yield 'equivalent, both empty' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/c(?=d)/', 'method' => 'equivalence', 'note' => $neither];
        yield 'a subset, both empty' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/c(?=d)/', 'method' => 'subset', 'note' => $neither];
        yield 'disjoint, both empty' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/c(?=d)/', 'method' => 'intersection', 'note' => $neither];
        yield 'a subset, the first empty' => ['pattern1' => '/a(?=b)/', 'pattern2' => '/c/', 'method' => 'subset', 'note' => 'Pattern 1 matches no subject as a whole: the check passes for that reason alone.'];
        yield 'disjoint, the second empty' => ['pattern1' => '/c/', 'pattern2' => '/a(?=b)/', 'method' => 'intersection', 'note' => 'Pattern 2 matches no subject as a whole: the check passes for that reason alone.'];
        yield 'no subset: the subject says it' => ['pattern1' => '/c/', 'pattern2' => '/a(?=b)/', 'method' => 'subset', 'note' => null];
        yield 'different: the subject says it' => ['pattern1' => '/c/', 'pattern2' => '/a(?=b)/', 'method' => 'equivalence', 'note' => null];
        yield 'disjoint, none empty' => ['pattern1' => '/a/', 'pattern2' => '/c/', 'method' => 'intersection', 'note' => null];
        yield 'equivalent, none empty' => ['pattern1' => '/a/', 'pattern2' => '/a/', 'method' => 'equivalence', 'note' => null];
    }

    /**
     * Before PCRE2 10.45 "/(?=a)b?a/" finds nothing in "a": the solver holds
     * more subjects than the engine matches, and says of none that they are
     * matched. That is no empty language.
     */
    #[Test]
    public function test_a_pattern_the_solver_gives_no_subject_of_is_not_called_empty(): void
    {
        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => '10.42']);
        $solver = new LanguageSolver($parser);

        try {
            $solver->intersection('/(?=a)b?a/', '/(?=a)b?a/');
            $this->fail('The solver now answers: the pattern shows nothing here.');
        } catch (ComplexityException) {
        }

        $comparison = Comparison::of($solver, '/(?=a)b?a/', '/c/', 'intersection', new SolverOptions(matchMode: MatchMode::Full));

        $this->assertTrue($comparison->result->jsonSerialize()['disjoint'] ?? null);
        $this->assertNull($comparison->note);
    }

    /**
     * The byte 0xE9 and the four characters "\xE9" are two subjects, which
     * the document tells apart.
     *
     * @param value-of<Comparison::METHODS> $method
     * @param array<string, string|null>    $examples
     */
    #[Test]
    #[DataProvider('provideExamples')]
    public function test_the_examples_read_back_to_their_bytes(string $pattern1, string $pattern2, string $method, array $examples, string $encoding): void
    {
        $this->assertSame(1, preg_match('/^\xE9$/', "\xE9"));
        $this->assertSame(1, preg_match('/^\\\\xE9$/', '\xE9'));

        $document = self::document(self::compare($pattern1, $pattern2, $method));

        $this->assertSame($examples, array_intersect_key($document, $examples));
        $this->assertSame($encoding, $document['encoding'] ?? null);
    }

    /**
     * @return iterable<string, array{pattern1: string, pattern2: string, method: value-of<Comparison::METHODS>, examples: array<string, string|null>, encoding: string}>
     */
    public static function provideExamples(): iterable
    {
        yield 'a byte that is no UTF-8' => ['pattern1' => '/^\xE9$/', 'pattern2' => '/^\xE9$/', 'method' => 'intersection', 'examples' => ['example' => 'e9'], 'encoding' => 'hex'];
        yield 'the text that spells it' => ['pattern1' => '/^\\\\xE9$/', 'pattern2' => '/^\\\\xE9$/', 'method' => 'intersection', 'examples' => ['example' => '\xE9'], 'encoding' => 'utf-8'];
        yield 'one of two that is no UTF-8' => ['pattern1' => '/^\xE9$/', 'pattern2' => '/^b$/', 'method' => 'equivalence', 'examples' => ['counterexample' => 'e9', 'left_only_example' => 'e9', 'right_only_example' => '62'], 'encoding' => 'hex'];
        yield 'none' => ['pattern1' => '/^a$/', 'pattern2' => '/^a$/', 'method' => 'equivalence', 'examples' => ['counterexample' => null, 'left_only_example' => null, 'right_only_example' => null], 'encoding' => 'utf-8'];
    }

    /**
     * Every key whatever the method, null where the method fills none.
     */
    #[Test]
    public function test_the_document_has_the_same_keys_for_every_method(): void
    {
        $keys = [
            'pattern1', 'pattern2', 'method', 'disjoint', 'subset', 'equivalent', 'example', 'counterexample',
            'left_only_example', 'right_only_example', 'encoding', 'notes', 'target', 'pattern1_range', 'pattern2_range', 'algorithms', 'elapsed_ms',
        ];
        foreach (Comparison::METHODS as $method) {
            $document = self::document(self::compare('/a(?=b)/', '/c(?=d)/', $method));

            $this->assertSame($keys, array_keys($document), $method);
            $this->assertSame($method, $document['method']);
            $this->assertSame(['Neither pattern matches a subject as a whole: the check passes for that reason alone.'], $document['notes'], $method);
        }
        $this->assertSame([], self::document(self::compare('/a/', '/b/', 'intersection'))['notes']);
    }

    /**
     * @param value-of<Comparison::METHODS> $method
     */
    private static function compare(string $pattern1, string $pattern2, string $method): Comparison
    {
        return Comparison::of(new LanguageSolver(RegexParser::create(['cache' => null])), $pattern1, $pattern2, $method, new SolverOptions(matchMode: MatchMode::Full));
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(Comparison $comparison): array
    {
        $points = RangePoints::of(RegexParser::create(['cache' => null]), [], '/a/');

        return $comparison->document(ProjectTarget::fromSources([], [], null, []), $points, $points);
    }
}
