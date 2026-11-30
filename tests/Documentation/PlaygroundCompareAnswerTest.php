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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Compare from PlaygroundDriver
 *
 * The Compare tab: whether two patterns find the same strings, compared
 * the way preg_match() searches a text — a match may start anywhere — and
 * not the way `regex compare` judges the whole text. Every verdict and
 * every example below was measured with LanguageSolver::equivalent() under
 * MatchMode::Partial on 2026-11-28, and each example is checked against
 * the engine once more: its own side finds it, the other does not.
 * Captures and the alternative that wins are not compared. Every row runs
 * on the tree's driver over src/ and on the bundled driver.
 */
#[Group('documentation')]
final class PlaygroundCompareAnswerTest extends TestCase
{
    private const PATTERN_CAP = 2000;

    private const TWO_DIGITS = '/^[a-z]+\d{2}$/';

    /**
     * @return iterable<string, array{driver: string, root: string}>
     */
    public static function provideDrivers(): iterable
    {
        yield from PlaygroundDriver::drivers();
    }

    // --- equivalent, different ------------------------------------------------

    /**
     * Two writings of one language, then two languages that differ by a
     * digit: each string one pattern finds and the other does not comes on
     * its own side, spelled as the page shows it.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_compare_says_equivalent_and_different_with_a_string_on_the_side_that_matches_more(string $driver, string $root): void
    {
        $same = self::compare($driver, $root, self::TWO_DIGITS, '/^[a-z][a-z]*[0-9][0-9]$/');
        $this->assertSame(3, $same['protocol']);
        $this->assertNull($same['error']);
        $this->assertNull($same['refusal']);
        $this->assertIsArray($same['compare']);
        $this->assertSame('equivalent', $same['compare']['verdict']);
        $this->assertNull($same['compare']['leftOnly'], 'Equivalent: no string on either side.');
        $this->assertNull($same['compare']['rightOnly']);
        $this->assertNull($same['compare']['leftOnlyEscaped']);
        $this->assertNull($same['compare']['rightOnlyEscaped']);
        $this->assertIsFloat($same['timing']['compareMs']);

        // The engine first, on a sample — agreement there is no proof of
        // equivalence, but a disagreement would end it.
        $other = '/^[a-z][a-z]*[0-9][0-9]$/';
        foreach (['a00', 'zz99', 'ab12', 'x0', '', 'a123', 'A00', 'a0'] as $text) {
            $this->assertSame(1 === preg_match(self::TWO_DIGITS, $text), 1 === preg_match($other, $text), 'On '.json_encode($text).', the two writings agree.');
        }

        $threeDigits = '/^[a-z]+\d{3}$/';
        self::assertTheEngineSeparates(self::TWO_DIGITS, $threeDigits, 'a00', 'left', 'two digits against three');
        self::assertTheEngineSeparates(self::TWO_DIGITS, $threeDigits, 'a000', 'right', 'two digits against three');
        $differ = self::compare($driver, $root, self::TWO_DIGITS, $threeDigits);
        $this->assertNull($differ['error']);
        $this->assertNull($differ['refusal']);
        $this->assertIsArray($differ['compare']);
        $this->assertSame([
            'verdict' => 'different',
            'leftOnly' => 'a00',
            'rightOnly' => 'a000',
            'leftOnlyEscaped' => '"a00"',
            'rightOnlyEscaped' => '"a000"',
            'leftOnlyPrintable' => true,
            'rightOnlyPrintable' => true,
        ], $differ['compare']);
        $this->assertIsFloat($differ['timing']['compareMs']);
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_compare_reads_the_patterns_the_way_preg_match_does(string $driver, string $root): void
    {
        // Equivalent is not "same matches": of "ab", each of the two orders
        // of the alternatives wins a different text.
        $this->assertSame(1, preg_match('/a|ab/', 'ab', $first));
        $this->assertSame(1, preg_match('/ab|a/', 'ab', $second));
        $this->assertSame('a', $first[0]);
        $this->assertSame('ab', $second[0]);

        foreach (self::comparedPairs() as $label => $row) {
            // The engine first: each string the row expects on a side separates the pair there.
            foreach (['left', 'right'] as $side) {
                $example = $row['compared'][$side.'Only'] ?? null;
                if (\is_string($example)) {
                    self::assertTheEngineSeparates($row['left'], $row['right'], $example, $side, $label);
                }
            }

            $payload = self::compare($driver, $root, $row['left'], $row['right']);
            $this->assertNull($payload['error'], $label);
            $this->assertNull($payload['refusal'], $label);
            $this->assertIsArray($payload['compare'], $label);
            $this->assertSame($row['compared'], array_intersect_key($payload['compare'], $row['compared']), $label);
            $this->assertIsFloat($payload['timing']['compareMs'], $label);

        }
    }

    // --- a refused pattern ----------------------------------------------------

    /**
     * @return iterable<string, array{driver: string, root: string, left: string, right: string, side: string, source: string|null}>
     */
    public static function provideRefusedPatternsOnDrivers(): iterable
    {
        foreach (self::provideDrivers() as $driverLabel => $driver) {
            foreach (self::refusedPatterns() as $label => $row) {
                yield $label.' on the '.$driverLabel => $driver + $row;
            }
        }
    }

    /**
     * A comparison is judged with the character tables of the engine that
     * runs it. Asked for another engine, it is refused: measured, \w under u
     * read on a PCRE2 10.44 engine gives a string that the 10.35 of PHP 8.0
     * matches with neither pattern.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_comparison_is_refused_when_the_engine_that_runs_it_is_not_the_one_shown(string $driver, string $root): void
    {
        $running = \substr(\PCRE_VERSION, 0, (int) \strpos(\PCRE_VERSION, ' '));
        $other = '10.35' === $running ? ['php' => '8.4.1', 'pcre' => '10.44'] : ['php' => '8.0.30', 'pcre' => '10.35'];

        $payload = PlaygroundDriver::compare($driver, $root, '/^\w$/u', '/^[\p{L}\p{N}_]+$/u', $other);

        $this->assertNull($payload['error']);
        $this->assertNull($payload['compare']);
        $refusal = $payload['refusal'];
        $this->assertIsArray($refusal);
        $this->assertSame('engine', $refusal['kind']);
        $this->assertNull($refusal['side']);
        $this->assertStringContainsString($other['pcre'], (string) $refusal['message'], 'The refusal names the release asked for.');
        $this->assertStringContainsString($running, (string) $refusal['message'], 'And the one that runs.');

        // The engine that runs is the one shown: the comparison is answered.
        $shown = PlaygroundDriver::compare($driver, $root, '/^a+$/', '/^a*a$/', ['php' => \PHP_VERSION, 'pcre' => $running]);
        $this->assertIsArray($shown['compare']);
        $this->assertSame('equivalent', $shown['compare']['verdict']);
    }

    /**
     * A refused pattern is named by its side and nothing of the pair is
     * compared: no verdict, no refusal of the solver. Past the cap, how the
     * driver words its own fault is left to it.
     */
    #[Test]
    #[DataProvider('provideRefusedPatternsOnDrivers')]
    public function test_compare_names_the_side_of_an_invalid_pattern(string $driver, string $root, string $left, string $right, string $side, ?string $source): void
    {
        $refused = 'left' === $side ? $left : $right;
        if (self::PATTERN_CAP >= \strlen($refused)) {
            $this->assertFalse(@preg_match($refused, 'a'), 'The engine refuses the pattern too.');
        }

        $payload = self::compare($driver, $root, $left, $right);
        $this->assertNull($payload['compare'], 'No verdict on a pair the engine refuses a pattern of.');
        $this->assertNull($payload['refusal']);
        $this->assertIsFloat($payload['timing']['compareMs']);

        $error = $payload['error'];
        $this->assertIsArray($error);
        $this->assertSame($side, $error['side']);
        $this->assertNotSame('', $error['message']);
        if (null !== $source) {
            $this->assertSame($source, $error['source']);
        }
    }

    // --- a refusal of the solver ----------------------------------------------

    /**
     * Two pairs the engine compiles and the solver refuses: a construction
     * the automata do not read, named in the message, and a reading that
     * spends a budget — here the 5 000 states of the NFA, by the unfolding
     * of a repeat of 2 000.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_compare_refuses_a_feature_outside_the_model_and_a_budget_spent(string $driver, string $root): void
    {
        foreach (['/^(a)\1$/', '/^aa$/', '/^(a|b){2000}a$/', '/^(a|b)*$/'] as $pattern) {
            $this->assertNotFalse(@preg_match($pattern, 'aa'), $pattern.' compiles: the refusal is the solver\'s, not the engine\'s.');
        }

        $backreference = self::compare($driver, $root, '/^(a)\1$/', '/^aa$/');
        $this->assertSame(3, $backreference['protocol']);
        $this->assertNull($backreference['compare']);
        $this->assertNull($backreference['error'], 'A refusal of the solver is no invalid pattern.');
        $this->assertSame([
            'side' => null,
            'kind' => 'unsupported',
            'message' => 'Backreferences, subroutines, callouts and control verbs carry match state the automata solver cannot read as a pure language.',
            'phase' => null,
            'limit' => null,
        ], $backreference['refusal']);
        $this->assertIsFloat($backreference['timing']['compareMs']);

        // A budget spent is a refusal, never a fatal.
        $budget = self::compare($driver, $root, '/^(a|b){2000}a$/', '/^(a|b)*$/');
        $this->assertNull($budget['compare']);
        $this->assertNull($budget['error']);
        $this->assertIsFloat($budget['timing']['compareMs']);
        $refusal = $budget['refusal'];
        $this->assertIsArray($refusal);
        $this->assertNull($refusal['side']);
        $this->assertSame('limit', $refusal['kind']);
        $this->assertSame('nfa construction', $refusal['phase']);
        $this->assertSame(5000, $refusal['limit']);
        $this->assertNotSame('', $refusal['message']);
    }

    // --- the rows the tests walk ----------------------------------------------

    /**
     * What the comparison reads of two patterns: an anchor, the multiline
     * flag and a lookbehind, which a whole-text comparison judges
     * otherwise; another delimiter, read as the same pattern; the empty
     * pattern; the alternative that wins, left out. An example is between
     * double quotes, a byte outside 0x20-0x7E as \xHH: a letter outside
     * ASCII is spelled by its bytes and stays printable. A row carries the
     * fields of the answer it has a say on: a side without an example has
     * no escaped form, and whether nothing is printable is no question, so
     * that flag of a side without an example is left to the driver.
     *
     * @return iterable<string, array{left: string, right: string, compared: array<string, string|bool|null>}>
     */
    private static function comparedPairs(): iterable
    {
        yield 'anchored against searching' => [
            'left' => '/^\d+$/',
            'right' => '/\d+/',
            'compared' => ['verdict' => 'different', 'leftOnly' => null, 'rightOnly' => "\x000", 'leftOnlyEscaped' => null, 'rightOnlyEscaped' => '"\x000"', 'rightOnlyPrintable' => false],
        ];
        yield 'multiline against not' => [
            'left' => '/^a$/m',
            'right' => '/^a$/',
            'compared' => ['verdict' => 'different', 'leftOnly' => "\na", 'rightOnly' => null, 'leftOnlyEscaped' => '"\x0Aa"', 'rightOnlyEscaped' => null, 'leftOnlyPrintable' => true],
        ];
        yield 'two lookbehinds' => [
            'left' => '/(?<=a)b/',
            'right' => '/(?<=x)b/',
            'compared' => ['verdict' => 'different', 'leftOnly' => 'ab', 'rightOnly' => 'xb', 'leftOnlyEscaped' => '"ab"', 'rightOnlyEscaped' => '"xb"', 'leftOnlyPrintable' => true, 'rightOnlyPrintable' => true],
        ];
        yield 'a letter outside ASCII' => [
            'left' => '/é/',
            'right' => '/e/',
            'compared' => ['verdict' => 'different', 'leftOnly' => 'é', 'rightOnly' => 'e', 'leftOnlyEscaped' => '"\xC3\xA9"', 'rightOnlyEscaped' => '"e"', 'leftOnlyPrintable' => true, 'rightOnlyPrintable' => true],
        ];
        yield 'another delimiter' => [
            'left' => '#a#',
            'right' => '/a/',
            'compared' => ['verdict' => 'equivalent', 'leftOnly' => null, 'rightOnly' => null, 'leftOnlyEscaped' => null, 'rightOnlyEscaped' => null],
        ];
        yield 'the alternative that wins is not compared' => [
            'left' => '/a|ab/',
            'right' => '/ab|a/',
            'compared' => ['verdict' => 'equivalent', 'leftOnly' => null, 'rightOnly' => null, 'leftOnlyEscaped' => null, 'rightOnlyEscaped' => null],
        ];
        yield 'empty against empty' => [
            'left' => '//',
            'right' => '//',
            'compared' => ['verdict' => 'equivalent', 'leftOnly' => null, 'rightOnly' => null, 'leftOnlyEscaped' => null, 'rightOnlyEscaped' => null],
        ];
        yield 'empty against a letter' => [
            'left' => '//',
            'right' => '/a/',
            'compared' => ['verdict' => 'different', 'leftOnly' => '', 'rightOnly' => null, 'leftOnlyEscaped' => '""', 'rightOnlyEscaped' => null, 'leftOnlyPrintable' => true],
        ];
    }

    /**
     * A pattern the engine refuses, on one side or both, and one past the
     * cap.
     *
     * @return iterable<string, array{left: string, right: string, side: string, source: string|null}>
     */
    private static function refusedPatterns(): iterable
    {
        $overTheCap = '/'.str_repeat('a', self::PATTERN_CAP).'/';

        yield 'an unparsable first pattern' => ['left' => '/a(/', 'right' => '/a/', 'side' => 'left', 'source' => 'parse'];
        yield 'an unparsable second pattern' => ['left' => '/a/', 'right' => '/a(/', 'side' => 'right', 'source' => 'parse'];
        yield 'a first pattern the engine does not compile' => ['left' => '/a{2,1}/', 'right' => '/a/', 'side' => 'left', 'source' => 'validate'];
        yield 'a second pattern the engine does not compile' => ['left' => '/a/', 'right' => '/a{2,1}/', 'side' => 'right', 'source' => 'validate'];
        yield 'both refused: the first is named' => ['left' => '/a(/', 'right' => '/(/', 'side' => 'left', 'source' => 'parse'];
        yield 'a first pattern over the cap' => ['left' => $overTheCap, 'right' => '/a/', 'side' => 'left', 'source' => null];
        yield 'a second pattern over the cap' => ['left' => '/a/', 'right' => $overTheCap, 'side' => 'right', 'source' => null];
    }

    // --- helpers --------------------------------------------------------------

    /**
     * The engine separates the two patterns on the example: the side it
     * comes from finds it, the other does not.
     */
    private static function assertTheEngineSeparates(string $left, string $right, string $example, string $side, string $label): void
    {
        [$own, $other] = 'left' === $side ? [$left, $right] : [$right, $left];
        self::assertSame(1, preg_match($own, $example), $label.': the '.$side.' pattern finds '.bin2hex($example).'.');
        self::assertSame(0, preg_match($other, $example), $label.': the other pattern does not find '.bin2hex($example).'.');
    }

    /**
     * The answer to a comparison; a fatal one fails with its own sentence.
     *
     * @return Compare
     */
    private static function compare(string $driver, string $root, string $left, string $right): array
    {
        $answer = PlaygroundDriver::compare($driver, $root, $left, $right);
        self::assertArrayNotHasKey('fatal', $answer, (string) ($answer['fatal'] ?? 'The driver answered a fatal.'));

        return $answer;
    }
}
