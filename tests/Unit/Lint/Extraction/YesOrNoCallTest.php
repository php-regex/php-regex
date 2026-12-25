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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PhpParser\ParserFactory;
use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternUse;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A preg_match() whose result alone is read, as a yes or a no: the call
 * stands where PHP reads a boolean, or is compared with the 0 or the 1 it
 * returns, and takes neither the groups nor an offset other than zero.
 */
final class YesOrNoCallTest extends TestCase
{
    use TemporaryProject;

    /**
     * @return iterable<string, array{code: string}>
     */
    public static function provideTests(): iterable
    {
        yield 'if' => ['code' => 'if (preg_match(\'/a*/\', $s)) {}'];
        yield 'if, qualified and spaced' => ['code' => 'if ( /* a */ \preg_match(\'/a*/\', $s) ) {}'];
        yield 'if, in more parentheses' => ['code' => 'if ((( preg_match(\'/a*/\', $s) ))) {}'];
        yield 'if, a trailing comma' => ['code' => 'if (preg_match(\'/a*/\', $s,)) {}'];
        yield 'if, named arguments' => ['code' => 'if (preg_match(subject: $s, pattern: \'/a*/\')) {}'];
        yield 'elseif' => ['code' => 'if ($s) {} elseif (preg_match(\'/a*/\', $s)) {}'];
        yield 'else if' => ['code' => 'if ($s) {} else if (preg_match(\'/a*/\', $s)) {}'];
        yield 'the alternative syntax' => ['code' => 'if (preg_match(\'/a*/\', $s)): endif;'];
        yield 'while' => ['code' => 'while (preg_match(\'/a*/\', $s)) {}'];
        yield 'do while' => ['code' => 'do {} while (preg_match(\'/a*/\', $s));'];
        yield 'a ternary' => ['code' => '$x = preg_match(\'/a*/\', $s) ? 1 : 2;'];
        yield 'a ternary in an argument' => ['code' => 'f(1, preg_match(\'/a*/\', $s) ? 1 : 2);'];
        yield 'a ternary returned' => ['code' => 'function g($s) { return preg_match(\'/a*/\', $s) ? 1 : 2; }'];
        yield 'a ternary in parentheses' => ['code' => '$x = (preg_match(\'/a*/\', $s)) ? 1 : 2;'];
        yield 'not' => ['code' => '$x = !preg_match(\'/a*/\', $s);'];
        yield 'not, in parentheses' => ['code' => 'f(!(preg_match(\'/a*/\', $s)));'];
        yield 'a cast to bool' => ['code' => '$x = (bool) preg_match(\'/a*/\', $s);'];
        yield 'a cast to boolean' => ['code' => '$x = (boolean) preg_match(\'/a*/\', $s);'];
        yield 'the left of &&' => ['code' => '$x = preg_match(\'/a*/\', $s) && $y;'];
        yield 'the right of &&' => ['code' => 'if ($y && preg_match(\'/a*/\', $s)) {}'];
        yield 'the right of &&, as a statement' => ['code' => '$y && preg_match(\'/a*/\', $s);'];
        yield 'the middle of ||' => ['code' => 'if ($y || preg_match(\'/a*/\', $s) || $z) {}'];
        yield 'between && and ||' => ['code' => 'return $y || preg_match(\'/a*/\', $s) && $z;'];
        yield 'an item of an array' => ['code' => '$x = [\'k\' => preg_match(\'/a*/\', $s) && $y];'];
        yield 'an arrow function' => ['code' => '$f = fn ($s) => preg_match(\'/a*/\', $s) && $y;'];
        yield 'and' => ['code' => 'if ($y and preg_match(\'/a*/\', $s)) {}'];
        yield 'or, as a statement' => ['code' => '$x = 1; preg_match(\'/a*/\', $s) or exit();'];
        yield 'xor' => ['code' => 'if ($y xor preg_match(\'/a*/\', $s)) {}'];
        yield 'returns 1' => ['code' => 'function g($s) { return 1 === preg_match(\'/a*/\', $s); }'];
        yield 'compared with 1' => ['code' => '$x = preg_match(\'/a*/\', $s) === 1;'];
        yield 'compared with 1, loosely' => ['code' => 'if (preg_match(\'/a*/\', $s) == 1) {}'];
        yield 'not 1' => ['code' => 'if (1 !== preg_match(\'/a*/\', $s)) {}'];
        yield 'compared with 0' => ['code' => 'if (0 === preg_match(\'/a*/\', $s) && $y) {}'];
        yield 'not 0' => ['code' => 'if ($y || preg_match(\'/a*/\', $s) != 0) {}'];
        yield 'more than 0' => ['code' => 'if (preg_match(\'/a*/\', $s) > 0) {}'];
        yield 'less than 1' => ['code' => 'if (preg_match(\'/a*/\', $s) < 1) {}'];
        yield 'a pattern in a constant' => ['code' => 'const P = \'/a*/\'; if (preg_match(P, $s)) {}'];
        yield 'a pattern in a variable' => ['code' => '$p = \'/a*/\'; if (preg_match($p, $s)) {}'];
        yield 'a pattern another call reads its groups from' => ['code' => 'const P = \'/a*/\'; preg_match(P, $s, $m); if (preg_match(P, $s)) {}'];
        yield 'a variable another call replaces with' => ['code' => 'function g($s) { $p = \'/a*/\'; preg_replace($p, \'\', $s); if (preg_match($p, $s)) {} }'];
        yield 'a variable another call splits with' => ['code' => 'function g($s) { $p = \'/a*/\'; preg_split($p, $s); if (preg_match($p, $s)) {} }'];
        yield 'a constant defined once' => ['code' => 'define(\'P\', \'/a*/\'); if (preg_match(P, $s)) {}'];
        yield 'a constant beside one the project may define' => ['code' => 'if (!defined(\'Q\')) { define(\'Q\', \'/b/\'); } define(\'P\', \'/a*/\'); if (preg_match(P, $s)) {}'];
        yield 'a subject partly written' => ['code' => 'if (preg_match(\'/a*/\', \'b\' . $s)) {}'];
        yield 'a subject a function named by a string returns' => ['code' => 'if (preg_match(\'/a*/\', \'strrev\'(\'a\'))) {}'];
        yield 'a subject a function named in parentheses returns' => ['code' => 'if (preg_match(\'/a*/\', (\'strrev\')(\'a\'))) {}'];
        yield 'a match arm' => ['code' => '$x = match (true) { !preg_match(\'/a*/\', $s) => 1, default => 2 };'];
    }

    /**
     * @return iterable<string, array{code: string}>
     */
    public static function provideOtherCalls(): iterable
    {
        yield 'the groups are read' => ['code' => 'if (preg_match(\'/a*/\', $s, $m)) {}'];
        yield 'the groups are read by name' => ['code' => 'if (preg_match(\'/a*/\', $s, matches: $m)) {}'];
        yield 'an offset is given' => ['code' => 'if (preg_match(\'/a*/\', $s, offset: 2)) {}'];
        yield 'a spread may hold the groups' => ['code' => 'if (preg_match(\'/a*/\', $s, ...$more)) {}'];
        yield 'a statement' => ['code' => 'preg_match(\'/a*/\', $s);'];
        yield 'assigned' => ['code' => '$x = preg_match(\'/a*/\', $s);'];
        yield 'assigned in a condition' => ['code' => 'if ($x = preg_match(\'/a*/\', $s)) {}'];
        yield 'returned' => ['code' => 'function g($s) { return preg_match(\'/a*/\', $s); }'];
        yield 'an argument' => ['code' => 'f(preg_match(\'/a*/\', $s));'];
        yield 'an argument in parentheses' => ['code' => 'f((preg_match(\'/a*/\', $s)));'];
        yield 'an error looked for' => ['code' => 'if (false === preg_match(\'/a*/\', $s)) {} if (preg_match(\'/a*/\', $s) !== false) {}'];
        yield 'an error silenced' => ['code' => 'if (@preg_match(\'/a*/\', $s)) {}'];
        yield 'empty' => ['code' => 'if (empty(preg_match(\'/a*/\', $s))) {}'];
        yield 'a short ternary' => ['code' => '$x = preg_match(\'/a*/\', $s) ?: 2;'];
        yield 'a branch of a ternary' => ['code' => '$x = $y ? preg_match(\'/a*/\', $s) : 2; $x = $y ? 2 : preg_match(\'/a*/\', $s);'];
        yield 'a sum compared' => ['code' => 'if (1 + preg_match(\'/a*/\', $s) === 1) {} if (preg_match(\'/a*/\', $s) + 1 > 1) {}'];
        yield 'compared with a sum' => ['code' => 'if (preg_match(\'/a*/\', $s) === 1 + $y) {}'];
        yield 'compared with 2' => ['code' => 'if (preg_match(\'/a*/\', $s) === 2) {}'];
        yield 'a sum tested' => ['code' => 'if ($y + preg_match(\'/a*/\', $s)) {} $x = 1 + preg_match(\'/a*/\', $s) && $y;'];
        yield 'a text tested' => ['code' => '$x = $y && preg_match(\'/a*/\', $s) . \'b\';'];
        yield 'the default of a value, tested' => ['code' => '$x = $y ?? preg_match(\'/a*/\', $s) ? 1 : 2;'];
        yield 'assigned before and' => ['code' => '$x = preg_match(\'/a*/\', $s) and $y;'];
        yield 'a switch' => ['code' => 'switch (preg_match(\'/a*/\', $s)) {}'];
        yield 'the condition of a for' => ['code' => 'for (; preg_match(\'/a*/\', $s);) {}'];
        yield 'a branch of a match' => ['code' => '$x = match (true) { $y => preg_match(\'/a*/\', $s) };'];
        yield 'one of several patterns' => ['code' => '$p = $y ? \'/a*/\' : \'/b/\'; if (preg_match($p, $s)) {}'];
        yield 'one of several patterns, written in the call' => ['code' => 'if (preg_match($y ? \'/a*/\' : \'/b/\', $s)) {}'];
        yield 'every item of a list' => ['code' => 'foreach ([\'/a*/\', \'/b/\'] as $p) { if (preg_match($p, $s)) {} }'];
        yield 'a constant the project may define first' => ['code' => 'if (!defined(\'P\')) { define(\'P\', \'/a*/\'); } if (preg_match(P, $s)) {}'];
        yield 'a constant the project may define first, a short circuit' => ['code' => '\defined("P") || define(\'P\', \'/a*/\'); if (preg_match(P, $s)) {}'];
        yield 'a constant the project may define first, after a return' => ['code' => 'if (defined(\'P\')) { return; } define(\'P\', \'/a*/\'); if (preg_match(P, $s)) {}'];
        yield 'a part of the pattern the project may define first' => ['code' => 'defined(\'P\') or define(\'P\', \'a\'); if (preg_match(\'/\'.P.\'*/\', $s)) {}'];
        yield 'a constant named from one the project may define first' => ['code' => 'defined(\'P\') or define(\'P\', \'/a*/\'); final class A { const Q = P; function f($s) { if (preg_match(self::Q, $s)) {} } }'];
        yield 'a property of a constant the project may define first' => ['code' => 'defined(\'P\') or define(\'P\', \'/a*/\'); final class A { private $q = P; function f($s) { if (preg_match($this->q, $s)) {} } }'];
        yield 'a variable of a constant the project may define first' => ['code' => 'defined(\'P\') or define(\'P\', \'/a*/\'); function f($s) { $q = P; $p = $q; if (preg_match($p, $s)) {} }'];
        yield 'an item of a list the project may define first' => ['code' => 'defined(\'P\') or define(\'P\', [\'/a*/\']); if (preg_match(P[0], $s)) {}'];
        yield 'a constant defined unless the project did' => ['code' => '@define(\'P\', \'/a*/\'); if (preg_match(P, $s)) {}'];
        yield 'a constant asked for by a name made of two' => ['code' => 'defined(\'P\'.\'Q\') || define(\'PQ\', \'/a*/\'); if (preg_match(PQ, $s)) {}'];
        yield 'a constant asked for by a name in a heredoc' => ['code' => "if (!defined(<<<'E'\nP\nE)) { define('P', '/a*/'); } if (preg_match(P, \$s)) {}"];
        yield 'a constant asked for by a name in a variable' => ['code' => '$n = \'P\'; defined($n) || define(\'P\', \'/a*/\'); if (preg_match(P, $s)) {}'];
        yield 'the subject is a literal' => ['code' => 'if (preg_match(\'/a*/\', \'\') === 1) {} if (!preg_match(\'/a*/\', ("b"))) {} $x = preg_match(subject: \'c\' . \'d\', pattern: \'/a*/\') ? 1 : 2;'];
        yield 'preg_match_all' => ['code' => 'if (preg_match_all(\'/a*/\', $s)) {}'];
        yield 'preg_grep' => ['code' => 'if (preg_grep(\'/a*/\', $s)) {}'];
    }

    #[Test]
    #[DataProvider('provideTests')]
    public function test_a_call_read_as_a_yes_or_a_no_is_a_test(string $code): void
    {
        $this->assertSame([['/a*/', PatternUse::Test]], $this->usesOf('/a*/', $code));
    }

    #[Test]
    #[DataProvider('provideOtherCalls')]
    public function test_a_call_read_otherwise_is_no_test(string $code): void
    {
        $uses = $this->usesOf('/a*/', $code);
        $this->assertNotSame([], $uses, 'The pattern is read.');
        $this->assertNotContains(['/a*/', PatternUse::Test], $uses);
    }

    /**
     * @return iterable<string, array{offset: string, value: int, use: PatternUse}>
     */
    public static function provideOffsets(): iterable
    {
        yield 'zero' => ['offset' => '0', 'value' => 0, 'use' => PatternUse::Test];
        yield 'zero in parentheses' => ['offset' => '(0)', 'value' => 0, 'use' => PatternUse::Test];
        yield 'zero in another base' => ['offset' => '0x0', 'value' => 0, 'use' => PatternUse::Test];
        yield 'zero under a sign' => ['offset' => '-0', 'value' => 0, 'use' => PatternUse::Test];
        yield 'zero in parentheses under a sign' => ['offset' => '-(+0)', 'value' => 0, 'use' => PatternUse::Test];
        yield 'one' => ['offset' => '1', 'value' => 1, 'use' => PatternUse::Match];
        yield 'the last character' => ['offset' => '-1', 'value' => -1, 'use' => PatternUse::Match];
        yield 'the last character, the sign in parentheses' => ['offset' => '(-1)', 'value' => -1, 'use' => PatternUse::Match];
        yield 'the last character, the number in parentheses' => ['offset' => '-(1)', 'value' => -1, 'use' => PatternUse::Match];
        yield 'one, under two signs' => ['offset' => '- -1', 'value' => 1, 'use' => PatternUse::Match];
        yield 'a constant' => ['offset' => 'START', 'value' => -1, 'use' => PatternUse::Match];
    }

    /**
     * "^" matches at the start of every subject, and nowhere else: past it,
     * counted from either end, the answer is not that of the test.
     */
    #[Test]
    #[DataProvider('provideOffsets')]
    public function test_a_call_is_a_test_from_the_start_of_the_subject_only(string $offset, int $value, PatternUse $use): void
    {
        $this->assertSame(PatternUse::Test === $use ? 1 : 0, preg_match('/^/', 'ab', $matches, 0, $value));

        $this->assertSame([['/^/', $use]], $this->usesOf('/^/', 'if (preg_match(\'/^/\', $s, offset: '.$offset.')) {}'));
    }

    /**
     * @return iterable<string, array{written: string, plain: string}>
     */
    public static function provideNumbersInParentheses(): iterable
    {
        yield 'on the right' => ['written' => 'preg_match(\'/a*/\', $s) === (1)', 'plain' => 'preg_match(\'/a*/\', $s) === 1'];
        yield 'on the left' => ['written' => '(1) === preg_match(\'/a*/\', $s)', 'plain' => '1 === preg_match(\'/a*/\', $s)'];
        yield 'in more parentheses, on the right' => ['written' => 'preg_match(\'/a*/\', $s) !== (( /* none */ (0) ))', 'plain' => 'preg_match(\'/a*/\', $s) !== 0'];
        yield 'in more parentheses, on the left' => ['written' => '((( 0 ) )) < preg_match(\'/a*/\', $s)', 'plain' => '0 < preg_match(\'/a*/\', $s)'];
        yield 'both sides' => ['written' => '(1) == (preg_match(\'/a*/\', $s))', 'plain' => '1 == preg_match(\'/a*/\', $s)'];
        yield 'an operand of &&' => ['written' => '$y && (1) === preg_match(\'/a*/\', $s)', 'plain' => '$y && 1 === preg_match(\'/a*/\', $s)'];
        yield 'before ||' => ['written' => 'preg_match(\'/a*/\', $s) >= (1) || !$y', 'plain' => 'preg_match(\'/a*/\', $s) >= 1 || !$y'];
        yield 'a ternary' => ['written' => 'preg_match(\'/a*/\', $s) <> (1) ? 1 : 2', 'plain' => 'preg_match(\'/a*/\', $s) <> 1 ? 1 : 2'];
        yield 'the whole of it in parentheses' => ['written' => '((1) > preg_match(\'/a*/\', $s))', 'plain' => '1 > preg_match(\'/a*/\', $s)'];
        yield 'an item' => ['written' => '[(1) <= preg_match(\'/a*/\', $s)]', 'plain' => '[1 <= preg_match(\'/a*/\', $s)]'];
    }

    /**
     * PHP drops the parentheses around a number: it says the same of a
     * pattern that always matches, and of one that never does.
     */
    #[Test]
    #[DataProvider('provideNumbersInParentheses')]
    public function test_parentheses_around_the_number_compared_change_nothing(string $written, string $plain): void
    {
        foreach (['/a*/', '/b/'] as $pattern) {
            [$first, $second] = array_map(static fn (string $code): mixed => self::ranBy('return '.$code.';', $pattern), [$written, $plain]);
            $this->assertSame($second, $first);
        }
        $this->assertNotSame(self::ranBy('return '.$written.';', '/a*/'), self::ranBy('return '.$written.';', '/b/'));

        $this->assertSame([['/a*/', PatternUse::Test]], $this->usesOf('/a*/', '$x = '.$plain.';'));
        $this->assertSame([['/a*/', PatternUse::Test]], $this->usesOf('/a*/', '$x = '.$written.';'));
    }

    /**
     * @return iterable<string, array{code: string, answers: array{bool, bool}, use: PatternUse}>
     */
    public static function provideParenthesesAfterABracket(): iterable
    {
        yield 'the head of an if, then the call' => ['code' => 'if ($y) (preg_match(\'/a*/\', $s)) && $z = true;', 'answers' => [true, false], 'use' => PatternUse::Test];
        yield 'the head of a loop, then a number' => ['code' => 'foreach ([1] as $i) (1) === preg_match(\'/a*/\', $s) && $z = true;', 'answers' => [true, false], 'use' => PatternUse::Test];
        yield 'a block, then the call' => ['code' => 'if ($y) {} (preg_match(\'/a*/\', $s)) && $z = true;', 'answers' => [true, false], 'use' => PatternUse::Test];
        yield 'a block, then a number' => ['code' => 'if ($y) {} (1) === preg_match(\'/a*/\', $s) && $z = true;', 'answers' => [true, false], 'use' => PatternUse::Test];
        yield 'given to what a call returns' => ['code' => '$f()(preg_match(\'/a*/\', $s)) && $z = true;', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to what a call returns, compared' => ['code' => '$z = $f()(preg_match(\'/a*/\', $s)) == 1;', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to what a call returns, denied' => ['code' => '$z = !$f()((preg_match(\'/a*/\', $s)));', 'answers' => [true, false], 'use' => PatternUse::Match];
        yield 'given to a method an expression names' => ['code' => '$o->{\'not\'}(preg_match(\'/a*/\', $s)) && $z = true;', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to a static method an expression names' => ['code' => '$o::{\'not\'}(preg_match(\'/a*/\', $s)) and $z = true;', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to a variable an expression names' => ['code' => '${\'not\'}(preg_match(\'/a*/\', $s)) ? $z = true : 0;', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'a number given to what a call returns' => ['code' => '$z = $f()(1) == preg_match(\'/a*/\', $s);', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'a number given to a method an expression names' => ['code' => '$z = $o?->{\'not\'}(1) == preg_match(\'/a*/\', $s);', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'a number given to a function in parentheses' => ['code' => '$z = ($not)(0) == preg_match(\'/a*/\', $s);', 'answers' => [true, false], 'use' => PatternUse::Match];
        yield 'a number given to a method named by a keyword' => ['code' => '$z = $o::case(1) == preg_match(\'/a*/\', $s);', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'a number given to what a method named by a head returns' => ['code' => '$z = $o::for($y)(1) == preg_match(\'/a*/\', $s);', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to a method named if' => ['code' => '$z = $o::if(preg_match(\'/a*/\', $s));', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to a method named while' => ['code' => '$z = $o:: /* the loop */ while ((preg_match(\'/a*/\', $s)));', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to a method named or' => ['code' => '$z = $o::or(preg_match(\'/a*/\', $s));', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'given to what a method named by a head returns' => ['code' => '$z = $o::for($y)(preg_match(\'/a*/\', $s)) && $y;', 'answers' => [false, true], 'use' => PatternUse::Match];
        yield 'the head of a loop, then the call' => ['code' => 'for ($i = 0; $i < 1; $i++) (preg_match(\'/a*/\', $s)) && $z = true;', 'answers' => [true, false], 'use' => PatternUse::Test];
    }

    /**
     * Parentheses after a bracket hold the arguments of a call, whose
     * answer is another one, except after the head of a statement and after
     * a block: each function here says no for a yes. A keyword after "::"
     * is the name of a method.
     *
     * @param array{bool, bool} $answers what the code makes of a pattern that always matches, and of one that never does
     */
    #[Test]
    #[DataProvider('provideParenthesesAfterABracket')]
    public function test_parentheses_after_a_bracket_group_an_expression_or_call(string $code, array $answers, PatternUse $use): void
    {
        $this->assertSame($answers, array_map(static fn (string $pattern): mixed => self::ranBy('$z = false; '.$code.' return $z;', $pattern), ['/a*/', '/b/']));

        $this->assertSame([['/a*/', $use]], $this->usesOf('/a*/', $code));
    }

    /**
     * @return iterable<string, array{code: string}>
     */
    public static function provideOperandsAColonOrAQuestionMarkBounds(): iterable
    {
        yield 'the last operand of a case' => ['code' => 'switch (true) { case (!$y) or (preg_match(\'/a*/\', $s)): $z = true; }'];
        yield 'the last operand of the arm of a ternary' => ['code' => '$z = $y ? ($y) and (preg_match(\'/a*/\', $s)) : 0;'];
        yield 'the first operand of the arm of a ternary' => ['code' => '$z = $y ? preg_match(\'/a*/\', $s) and $y : 0;'];
        yield 'the only operands of the arm of a ternary' => ['code' => '$z = $y ? preg_match(\'/a*/\', $s) xor !$y : 0;'];
    }

    /**
     * "and", "or" and "xor" stand between two operands in the first arm of
     * a ternary and in the value of a case too.
     */
    #[Test]
    #[DataProvider('provideOperandsAColonOrAQuestionMarkBounds')]
    public function test_an_operand_ends_where_the_arm_or_the_case_does(string $code): void
    {
        $this->assertSame([true, false], array_map(static fn (string $pattern): mixed => self::ranBy('$z = false; '.$code.' return $z;', $pattern), ['/a*/', '/b/']));

        $this->assertSame([['/a*/', PatternUse::Test]], $this->usesOf('/a*/', $code));
    }

    /**
     * "|>" binds tighter than a comparison: the number, or the answer of
     * the call, is given to a function, and what it returns is compared.
     * PHP before 8.5 reads "|" and ">" there, and runs no such code.
     */
    #[Test]
    public function test_what_stands_before_a_pipe_is_not_compared(): void
    {
        $tokens = new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native());
        foreach (['preg_match(\'/a*/\', $s) == 1 |> $not', 'preg_match(\'/a*/\', $s) == (1) |> $not', '1 == preg_match(\'/a*/\', $s) |> $not'] as $code) {
            if (\PHP_VERSION_ID >= 80500) {
                $this->assertSame([false, true], array_map(static fn (string $pattern): mixed => self::ranBy('return '.$code.';', $pattern), ['/a*/', '/b/']));
            } else {
                $this->assertNull(self::ranIfItCompiles('return '.$code.';'));
            }

            $file = $this->makeProject(['subject.php' => '<?php $z = '.$code.';']).'/subject.php';
            $this->assertSame([['/a*/', PatternUse::Match]], $this->usesWith($tokens, $file, '/a*/'), $code);
        }
    }

    /**
     * Where each closing bracket opens takes as much memory as the brackets
     * themselves: a file no call of which asks for it is read without.
     */
    #[Test]
    public function test_a_file_of_brackets_is_read_in_the_memory_its_tokens_take(): void
    {
        $file = $this->makeProject(['subject.php' => "<?php\nif (preg_match('/a*/', \$s)) {}\n\$a = [".str_repeat('[],', 20_000)."];\n"]).'/subject.php';
        $code = <<<'CODE'
            require $argv[1];
            $read = static fn (): array => PHPRegex\Linter\Extraction\PhpTokens::closers(token_get_all((string) file_get_contents($argv[2])));
            $strategy = new PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy([], PHPRegex\Linter\Extraction\PatternFunctionRegistry::native());
            $strategy->extract([$argv[1]]);
            (static function () use ($argv): void {
                $tokens = token_get_all((string) file_get_contents($argv[2]));
                $offsets = PHPRegex\Linter\Extraction\PhpTokens::offsets($tokens);
                $closers = PHPRegex\Linter\Extraction\PhpTokens::closers($tokens);
            })();
            $tokens = memory_get_peak_usage();
            $uses = array_map(static fn (object $occurrence): string => $occurrence->use->name, $strategy->extract([$argv[2]]));
            $more = memory_get_peak_usage() - $tokens;
            $closers = $read();
            $held = memory_get_usage();
            $openers = array_flip($closers);
            echo json_encode([$uses, $more, memory_get_usage() - $held]);
            CODE;
        $process = \proc_open([\PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'memory_limit=256M', '-r', $code, '--', \dirname(__DIR__, 4).'/vendor/autoload.php', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $this->assertSame('', (string) \stream_get_contents($pipes[2]));
        $this->assertSame(0, \proc_close($process));

        $read = json_decode($out, true);
        $this->assertIsArray($read);
        [$uses, $more, $openers] = $read;
        $this->assertSame(['Test'], $uses);
        $this->assertIsInt($openers);
        $this->assertGreaterThan(1_000_000, $openers);
        $this->assertLessThan($openers / 2, $more);
    }

    /**
     * preg_match() takes no array: of a list written in the call, it reads
     * the item an index names. Only the strategy that reads tokens gives its
     * items.
     */
    #[Test]
    public function test_an_item_of_a_list_written_in_the_call_is_no_test(): void
    {
        $this->assertSame([1, 0], array_map(static fn (int $i): int|false => preg_match(['/a*/', '/b/'][$i], 'a'), [0, 1]), 'Oracle: the answer varies with the item.');

        foreach (['[\'/a*/\', \'/b/\'][$i]', '[\'/a*/\', \'/b/\'][1]', 'array(\'/a*/\', \'/b/\')[$i]', '[\'x\' => \'/a*/\'][$i] ?? \'/b/\''] as $list) {
            $file = $this->makeProject(['subject.php' => '<?php if (preg_match('.$list.', $s)) {}']).'/subject.php';

            $this->assertSame([['/a*/', PatternUse::Match]], $this->usesWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $file, '/a*/'), $list);
        }
    }

    /**
     * The tokens of a source half typed in an editor may end after the
     * call, close a brace nothing opens, or quote nothing.
     */
    #[Test]
    public function test_a_call_of_a_half_typed_source_is_read(): void
    {
        $this->assertSame(1, preg_match('/a*/', 'b'), 'Oracle: a pattern PHP reads.');

        $strategy = new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native());
        foreach ([
            'preg_match(\'/a*/\', $s)' => PatternUse::Match,
            'if (preg_match(\'/a*/\', $s)' => PatternUse::Match,
            '} [$q] = f(); $p = \'/a*/\'; if (preg_match($p, $s)) {}' => PatternUse::Test,
            'if (preg_match(\'/a*/\', $s)) { $s = \'/\' . preg_quote(()) . \'/\'; preg_match($s, $s); }' => PatternUse::Test,
        ] as $code => $use) {
            $file = $this->makeProject(['subject.php' => '<?php '.$code]).'/subject.php';

            $this->assertSame([['/a*/', $use]], $this->usesWith($strategy, $file, '/a*/'), $code);
        }
    }

    #[Test]
    public function test_a_method_of_the_same_name_reads_no_pattern(): void
    {
        $this->assertSame([], $this->usesOf('/a*/', 'if ($s->preg_match(\'/a*/\', $s)) {}'));
    }

    /**
     * What PHP returns running the body of a function, the pattern in the
     * place of the one it writes.
     */
    private static function ranBy(string $body, string $pattern): mixed
    {
        $not = static fn (mixed $given): bool => !$given;
        $object = new class {
            public static function not(mixed $given): bool
            {
                return !$given;
            }

            /**
             * @param array{mixed} $given
             */
            public static function __callStatic(string $keyword, array $given): mixed
            {
                return 'for' === $keyword ? self::not(...) : self::not($given[0]);
            }
        };
        $function = eval('return static function (string $s, bool $y, \Closure $not, \Closure $f, object $o): mixed { '.str_replace('\'/a*/\'', var_export($pattern, true), $body).' };');
        self::assertInstanceOf(\Closure::class, $function);

        return $function('a', true, $not, static fn (): \Closure => $not, $object);
    }

    /**
     * The same, null for a body this PHP does not compile.
     */
    private static function ranIfItCompiles(string $body): mixed
    {
        try {
            return self::ranBy($body, '/a*/');
        } catch (\ParseError) {
            return null;
        }
    }

    /**
     * What each strategy says of the pattern, both saying the same.
     *
     * @return list<array{string, PatternUse}>
     */
    private function usesOf(string $pattern, string $code): array
    {
        $file = $this->makeProject(['subject.php' => '<?php '.$code]).'/subject.php';
        $fromTokens = $this->usesWith(new TokenBasedExtractionStrategy([], PatternFunctionRegistry::native()), $file, $pattern);
        if (class_exists(ParserFactory::class)) {
            $this->assertSame($fromTokens, $this->usesWith(new PhpParserExtractionStrategy([], PatternFunctionRegistry::native()), $file, $pattern));
        }

        return $fromTokens;
    }

    /**
     * @return list<array{string, PatternUse}>
     */
    private function usesWith(ExtractorInterface $strategy, string $file, string $pattern): array
    {
        $uses = [];
        foreach ($strategy->extract([$file]) as $occurrence) {
            $this->assertNull($occurrence->parserFallback, 'The parser refused the file: '.($occurrence->parserFallback ?? ''));
            if ($pattern === $occurrence->pattern) {
                $uses[] = [$occurrence->pattern, $occurrence->use];
            }
        }

        return $uses;
    }
}
