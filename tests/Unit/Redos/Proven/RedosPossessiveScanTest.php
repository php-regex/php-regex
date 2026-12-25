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

use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Backtrack\Budget;
use PHPRegex\Redos\Backtrack\PnfaBuilder;
use PHPRegex\Redos\Exception\ModelLimitException;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Redos\RedosProof;
use PHPRegex\Redos\RedosWitness;
use PHPRegex\Tests\Support\PcreAttemptSteps;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The scan that decides which repeats PCRE2 makes possessive reads every
 * shape the model builds, under the options in force there: a condition and
 * its two branches, repeated or not, a "(?(DEFINE)", a script run, a class
 * PCRE2 keeps as a class though it holds one character. A repeat read
 * possessive that the engine leaves as written hides a loop the engine pays
 * for, and one read as written that the engine makes possessive lets the
 * model count on a success the engine never finds.
 *
 * Engine: PHP 8.4.29 / PCRE2 10.50, and the PCRE2 10.39, 10.42 and 10.44 of
 * PHP 8.1, 8.3 and 8.4 in Docker.
 */
final class RedosPossessiveScanTest extends TestCase
{
    use PhpUnitForwardCompat;

    /**
     * The step counts are taken with auto-possession on, as preg_match()
     * runs the pattern: it is what the rows are about.
     */
    #[Test]
    #[DataProvider('provideLoopsTheEnginePaysFor')]
    public function test_a_loop_the_engine_pays_for_is_not_hidden_by_the_scan(string $pattern, string $pump, string $after): void
    {
        $interpreted = PcreInterpreter::pattern($pattern);
        $eight = PcreAttemptSteps::steps($interpreted, str_repeat($pump, 8).$after);
        $sixteen = PcreAttemptSteps::steps($interpreted, str_repeat($pump, 16).$after);
        $this->assertGreaterThan(40 * $eight, $sixteen, \sprintf('Oracle: %s takes %d steps on 8 "%s", %d on 16, more than any power below the sixth.', $pattern, $eight, $pump, $sixteen));

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        $this->assertSame([RedosProof::Proven, RedosComplexity::Exponential], [$analysis->proof, $analysis->complexity], $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string, pump: string, after: string}>
     */
    public static function provideLoopsTheEnginePaysFor(): iterable
    {
        yield 'an option of the first branch holds in the second' => ['pattern' => '/^(z)?(?(1)(?i)z|(?:a+(?:A)?+)+$)/', 'pump' => 'a', 'after' => '!'];
        yield 'the same option written in the branch' => ['pattern' => '/^(z)?(?(1)z|(?i:(?:a+(?:A)?+)+$))/', 'pump' => 'a', 'after' => '!'];
        yield 'a condition in a repeated group' => ['pattern' => '/^(z?)(?:a|a)+(?:(?(1)a+(?:b)?+))+a/', 'pump' => 'a', 'after' => ''];
        yield 'a condition repeated once at least' => ['pattern' => '/^(z?)(?:a|a)+(?(1)a+(?:b)?+)+a/', 'pump' => 'a', 'after' => ''];
        yield 'a condition repeated exactly once' => ['pattern' => '/^(z?)(?:a|a)+(?(1)a+(?:b)?+){1}a/', 'pump' => 'a', 'after' => ''];
        yield 'a condition repeated once at least, counted' => ['pattern' => '/^(z?)(?:a|a)+(?(1)a+(?:b)?+){1,}a/', 'pump' => 'a', 'after' => ''];
        yield 'a call allowed no round' => ['pattern' => '/^(?:a+(?1){0}(?:c)?+a)+$|(b)/', 'pump' => 'a', 'after' => '!'];
        yield 'a condition allowed no round' => ['pattern' => '/^(b)?(?:a+(?(1)b){0}(?:c)?+a)+$/', 'pump' => 'a', 'after' => '!'];
        yield 'a definition allowed no round' => ['pattern' => '/^(?:a+(?(DEFINE)x){0}(?:c)?+a)+$/', 'pump' => 'a', 'after' => '!'];
        yield 'a script run allowed no round' => ['pattern' => '/^(?:a+(*sr:b){0}(?:c)?+a)+$/', 'pump' => 'a', 'after' => '!'];
        yield 'a class that holds one character twice' => ['pattern' => '/^(?:[aa]+(?:\h)?+a)+$/', 'pump' => 'a', 'after' => '!'];
        // The second "a?" alone is made possessive: it is no copy of the first.
        yield 'two groups written alike' => ['pattern' => '/^(?:bba|bba)+(?:ba?)(?:ba?)(?:c)?+a/', 'pump' => 'bba', 'after' => ''];
    }

    /**
     * A degree is claimed on a witness the engine pays: two thousand pumps
     * of a pattern of degree two take more than ten thousand steps.
     */
    #[Test]
    #[DataProvider('provideConditionsAfterALoop')]
    public function test_a_degree_proven_past_a_condition_is_paid_by_the_engine(string $pattern): void
    {
        $few = PcreAttemptSteps::steps(PcreInterpreter::pattern($pattern), str_repeat('a', 100).'!');
        $this->assertLessThan(100, $few, 'Oracle: '.$pattern.' matches within a few steps on a run of "a", whatever follows it.');

        $analysis = (new RedosAnalyzer())->analyze($pattern);
        if (null !== $analysis->witness) {
            $this->assertFalse(PcreAttemptSteps::searchUnderLimit(PcreInterpreter::pattern($pattern), $analysis->witness->build(2_000), 10_000), $pattern.' is "'.$analysis->headline().'" on '.$analysis->witness->render().', which takes fewer than 10,000 steps.');
        }

        $this->assertNotInstanceOf(RedosWitness::class, $analysis->witness, $pattern.' is "'.$analysis->headline().'".');
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideConditionsAfterALoop(): iterable
    {
        yield 'an option of the first branch holds in the second' => ['pattern' => '/^(z)?a+(?(1)(?i)|a*(?:A)?+a)/'];
        yield 'the same option written in the branch' => ['pattern' => '/^(z)?a+(?(1)|(?i:a*(?:A)?+a))/'];
    }

    /**
     * Each subject is matched without auto-possession and refused with it:
     * the engine makes the repeat possessive.
     *
     * @param list<string> $possessive the repeats read possessive, as written
     */
    #[Test]
    #[DataProvider('provideRepeatsMadePossessive')]
    public function test_a_repeat_the_engine_makes_possessive_is_read_possessive(string $pattern, string $subject, array $possessive): void
    {
        $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: '.$pattern.' matches nowhere.');
        $this->assertSame(1, preg_match(self::withoutAutoPossession($pattern), $subject), 'Oracle: '.$pattern.' matches without auto-possession.');

        $this->assertSame($possessive, self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, possessive: list<string>}>
     */
    public static function provideRepeatsMadePossessive(): iterable
    {
        yield 'in the first branch of a condition' => ['pattern' => '/^(b)?(?(1)a*(?:b)?+a|c)/', 'subject' => 'baa', 'possessive' => ['a*']];
        yield 'in the second branch' => ['pattern' => '/^(b)?(?(1)c|a*(?:b)?+a)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'at the end of a branch, by what follows the condition' => ['pattern' => '/^(b)?(?(1)c|a*)(?:b)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in a condition in a condition' => ['pattern' => '/^(b)?(?(1)c|(?(1)d|a*(?:b)?+a))/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in the assertion a condition tests' => ['pattern' => '/^(?(?=a*(?:b)?+a)a|c)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in a lookahead repeated without bound' => ['pattern' => '/^(?=a*(?:b)?+a)+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        foreach (['+', '++', '{1}', '{1}+', '{1,}', '{1,2}', '{1,2}+', '{1,}+', '+?'] as $repeat) {
            yield 'in a condition repeated "'.$repeat.'"' => ['pattern' => '/^(b)?(?(1)c|a*(?:b)?+a)'.$repeat.'/', 'subject' => 'aa', 'possessive' => ['a*']];
        }

        yield 'in a condition repeated twice' => ['pattern' => '/^(b)?(?(1)c|a*(?:b)?+a){2}/', 'subject' => 'aaaa', 'possessive' => ['a*']];
        yield 'after an option set in an earlier condition' => ['pattern' => '/^(z)?(?(1)(?i)z|y)?a*(?:A)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'after an option set in a definition' => ['pattern' => '/^(?(DEFINE)(?i))a*(?:A)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'after an option set in the assertion a condition tests' => ['pattern' => '/^(?(?=(?i)b)b|a*(?:A)?+a)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'after an option set in a script run' => ['pattern' => '/^(*sr:(?i)b)?a*(?:A)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'after an option set in a lookbehind' => ['pattern' => '/^(?<!(?i)b)a*(?:A)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'after an option set in a branch reset' => ['pattern' => '/^(?|(?i)(b)|(c))?a*(?:A)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in a script run' => ['pattern' => '/^(*sr:a*(?:b)?+a)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'at the end of a script run, a character' => ['pattern' => '/^(*sr:a*)(?:b)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in a definition the pattern calls' => ['pattern' => '/^(?(DEFINE)(?<x>a*(?:b)?+a))(?&x)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in a definition repeated, which PCRE2 writes once' => ['pattern' => '/^(?(DEFINE)(?<x>a*(?:b)?+a))+(?&x)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'in a definition allowed no round, which PCRE2 writes too' => ['pattern' => '/^(?(DEFINE)(?<x>a*(?:b)?+a)){0}(?&x)/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'past a callout' => ['pattern' => '/^a*(?C1)(?:b)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'past a reference allowed no round' => ['pattern' => '/^(b)?a*\1{0}(?:c)?+a/', 'subject' => 'aa', 'possessive' => ['a*']];
        yield 'a letter and its other case in a class' => ['pattern' => '/^[aA]*(?:\h)?+a/', 'subject' => 'aa', 'possessive' => ['[aA]*']];
        yield 'before a letter and its other case in a class' => ['pattern' => '/^\h*(?:[bB])?+\xA0/', 'subject' => "\xA0\xA0", 'possessive' => ['\h*']];
        yield 'every character but one, written twice' => ['pattern' => '/^[^aa]*(?:[aa])?+b/', 'subject' => 'bb', 'possessive' => ['[^aa]*']];
        yield 'one character of a class whose spaces are skipped' => ['pattern' => '/^(?xx)[ a]*(?:\h)?+a/', 'subject' => 'aa', 'possessive' => ['[ a]*']];
    }

    /**
     * The engine gives a character of the repeat back, as it does without
     * auto-possession, where the repeat made possessive matches nothing.
     */
    #[Test]
    #[DataProvider('provideRepeatsLeftAsWritten')]
    public function test_a_repeat_the_engine_leaves_as_written_is_read_as_written(string $pattern, string $subject, string $repeat): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: '.$pattern.' gives a character back.');
        $this->assertSame(0, preg_match(str_replace($repeat, $repeat.'+', $pattern), $subject), 'Oracle: '.$pattern.' does not once "'.$repeat.'" is possessive.');

        $this->assertSame([], self::readPossessive($pattern), $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, repeat: string}>
     */
    public static function provideRepeatsLeftAsWritten(): iterable
    {
        yield 'an option of the first branch holds in the second' => ['pattern' => '/^(z)?(?(1)(?i)z|a*(?:A)?+a)/', 'subject' => 'aaa', 'repeat' => 'a*'];
        yield 'an option of the first branch, in a condition of the second' => ['pattern' => '/^(z)?(?(1)(?i)z|(?(1)y|a*(?:A)?+a))/', 'subject' => 'aaa', 'repeat' => 'a*'];
        yield 'an option of the first branch lets the dot read a newline' => ['pattern' => '/^(z)?(?(1)(?s)z|\R*(?:.)?+\n)/', 'subject' => "\n\n\n", 'repeat' => '\R*'];
        yield 'an option of an alternative holds in the next' => ['pattern' => '/^(?:(?i)z|a*(?:A)?+a)/', 'subject' => 'aaa', 'repeat' => 'a*'];
        yield 'an option of a branch of a branch reset holds in the next' => ['pattern' => '/^(?|(?i)(z)|a*(?:A)?+(a))/', 'subject' => 'aaa', 'repeat' => 'a*'];
        yield 'before a condition' => ['pattern' => '/^(b)?a*(?(1)b)(?:c)?+a/', 'subject' => 'aa', 'repeat' => 'a*'];
        yield 'before a condition allowed no round' => ['pattern' => '/^(b)?a*(?(1)b){0}(?:c)?+a/', 'subject' => 'aa', 'repeat' => 'a*'];
        yield 'before a call allowed no round' => ['pattern' => '/^a*(?1){0}(?:c)?+a(b)?/', 'subject' => 'aa', 'repeat' => 'a*'];
        yield 'before a definition allowed no round' => ['pattern' => '/^a*(?(DEFINE)x){0}(?:c)?+a/', 'subject' => 'aa', 'repeat' => 'a*'];
        yield 'before a script run allowed no round' => ['pattern' => '/^a*(*sr:b){0}(?:c)?+a/', 'subject' => 'aa', 'repeat' => 'a*'];
        yield 'at the end of a script run, not a character' => ['pattern' => '/^(*sr:\d*)(?:\s)?+1/', 'subject' => '11', 'repeat' => '\d*'];
        yield 'at the end of a condition repeated without bound' => ['pattern' => '/^(b)?(?(1)c|a*)+(?:b)?+a/', 'subject' => 'aa', 'repeat' => 'a*'];
        yield 'one character written twice in a class' => ['pattern' => '/^[aa]*(?:\h)?+a/', 'subject' => 'aa', 'repeat' => '[aa]*'];
        yield 'one character written twice in a class, as a range' => ['pattern' => '/^[a-aa]*(?:\h)?+a/', 'subject' => 'aa', 'repeat' => '[a-aa]*'];
        yield 'a letter of three cases in a class' => ['pattern' => '/^[kK]*(?:\h)?+k/', 'subject' => 'kk', 'repeat' => '[kK]*'];
        yield 'before one character written twice in a class' => ['pattern' => '/^\h*(?:[aa])?+\xA0/', 'subject' => "\xA0\xA0", 'repeat' => '\h*'];
    }

    /**
     * PCRE2 compares a class repeated an exact number of times with what
     * follows it, though the count gives nothing back: it is one of the
     * 1,000 comparisons of the pattern. Before "a*(?:b)?+a", which takes
     * two, 997 of them leave "a*" possessive, 998 as written; one fewer
     * where the last of them is compared on into "(?:b)?+", and fewer after
     * the copies of a condition or a script run, whose repeats take some.
     */
    #[Test]
    #[DataProvider('provideClassesOfAnExactCount')]
    public function test_a_class_of_an_exact_count_is_one_of_the_comparisons(string $before, string $between, int $possessiveAfter): void
    {
        $pattern = static fn (int $classes): string => '/'.$before.str_repeat('[xy]{3}', $classes).$between.'a*(?:b)?+a/';
        $this->assertSame([0, 1], [preg_match($pattern($possessiveAfter), 'aa'), preg_match($pattern($possessiveAfter + 1), 'aa')], \sprintf('Oracle: "a*" is possessive after %d classes, as written after one more.', $possessiveAfter));

        $this->assertSame(['a*'], self::readPossessive($pattern($possessiveAfter)));

        // Where the classes are read by no match, the scan does not ask what
        // they hold, and does not tell the count of the comparisons.
        try {
            $possessive = self::readPossessive($pattern($possessiveAfter + 1));
        } catch (ModelLimitException $limit) {
            $this->assertFalse($limit->budgetExceeded);
            $possessive = [];
        }

        $this->assertSame([], $possessive);
    }

    /**
     * @return iterable<string, array{before: string, between: string, possessiveAfter: int}>
     */
    public static function provideClassesOfAnExactCount(): iterable
    {
        yield 'in an alternative of their own' => ['before' => '', 'between' => '|', 'possessiveAfter' => 997];
        yield 'in a group allowed no round' => ['before' => '(?:', 'between' => '){0}', 'possessiveAfter' => 996];
        yield 'before the copies of a condition' => ['before' => '', 'between' => '|^(b)?(?(1)c*){0,3}c|', 'possessiveAfter' => 993];
        yield 'before the copies of a script run' => ['before' => '', 'between' => '|^(*sr:c*){0,3}c|', 'possessiveAfter' => 993];
    }

    /**
     * A class PCRE2 compiles as the one character it holds is not one of
     * them at an exact count: more than a thousand leave "a*" possessive.
     */
    #[Test]
    public function test_a_class_of_one_character_at_an_exact_count_is_none_of_the_comparisons(): void
    {
        $pattern = '/'.str_repeat('[x]{3}', 1_100).'|a*(?:b)?+a/';
        $this->assertSame(0, preg_match($pattern, 'aa'), 'Oracle: "a*" is possessive.');

        $this->assertSame(['a*'], self::readPossessive($pattern));
    }

    /**
     * Whether PCRE2 makes a character of a class that holds two letters past
     * ASCII, one the other case of the other, is not told: where it matters,
     * the pattern is outside the model, whatever the engine answers.
     */
    #[Test]
    #[DataProvider('provideClassesOfTwoLettersPastAscii')]
    public function test_a_class_of_two_letters_past_ascii_is_outside_the_model_where_it_matters(string $pattern, string $subject): void
    {
        $this->assertSame([0, 1], [preg_match($pattern, $subject), preg_match(self::withoutAutoPossession($pattern), $subject)], 'Oracle: a repeat is possessive, and the match depends on it.');

        $this->expectException(ModelLimitException::class);
        $this->expectExceptionMessageIsOrContains('Whether PCRE2 makes the repeat at offset');
        self::readPossessive($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string}>
     */
    public static function provideClassesOfTwoLettersPastAscii(): iterable
    {
        yield 'before what a character alone is apart from' => ['pattern' => '/^[\x{E9}\x{C9}]*(?:\h)?+\x{E9}/u', 'subject' => 'éé'];
        yield 'at the end of a script run, which a character alone passes' => ['pattern' => '/^(*sr:[\x{E9}\x{C9}]*)(?:b)?+\x{E9}/u', 'subject' => 'éé'];
        yield 'at an exact count, one of the comparisons or not' => ['pattern' => '/'.str_repeat('[\x{E9}\x{C9}]{3}', 1_100).'|a*(?:b)?+a/u', 'subject' => 'aa'];
    }

    /**
     * A tree built by hand may repeat a sequence with no group around it,
     * which PCRE2 has no code for: what the scan has not read is not taken
     * for a repeat left as written.
     */
    #[Test]
    public function test_a_repeat_the_scan_has_not_read_is_outside_the_model(): void
    {
        $this->assertSame([0, 1], [preg_match('/^(?:a*(?:b)?+a)+/', 'aa'), preg_match('/(*NO_AUTO_POSSESS)^(?:a*(?:b)?+a)+/', 'aa')], 'Oracle: "a*" is possessive in the group.');

        $parsed = RegexParser::create(['cache' => null])->parse('/a*(?:b)?+a/');
        $this->assertInstanceOf(SequenceNode::class, $parsed->pattern);
        $length = $parsed->pattern->getEndPosition();
        $repeated = new QuantifierNode($parsed->pattern, '+', QuantifierType::Greedy, 0, $length);
        $regex = new RegexNode($repeated, $parsed->flags, $parsed->delimiter, 0, $length, $parsed->source);

        $this->expectException(ModelLimitException::class);
        $this->expectExceptionMessageIsOrContains('Whether PCRE2 makes the repeat at offset 0 possessive is outside the backtracking model');
        (new PnfaBuilder($regex, new Budget(250_000, 2_000), 16))->build();
    }

    private static function withoutAutoPossession(string $pattern): string
    {
        return $pattern[0].'(*NO_AUTO_POSSESS)'.substr($pattern, 1);
    }

    /**
     * The repeats the model reads possessive where the pattern writes them
     * greedy, as written. The build ends at what it does not read: the scan
     * reads the whole pattern whichever the build.
     *
     * @throws ModelLimitException
     *
     * @return list<string>
     */
    private static function readPossessive(string $pattern): array
    {
        $regex = RegexParser::create(['cache' => null])->parse($pattern);
        $pnfa = (new PnfaBuilder($regex, new Budget(2_500_000, 20_000), 16, endsAtTheUnread: true))->build()[0];
        $repeats = [];
        foreach ($pnfa->madePossessive as $start => $end) {
            $repeats[] = substr((string) $regex->source, $start, $end - $start);
        }

        return $repeats;
    }
}
