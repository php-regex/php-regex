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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A yield owns the "=>" after its operand, and the next one ends the key of
 * the item. PHP ends a yield with no operand before a token no expression
 * starts with: the "=>" of "yield ? 1 : 2 => '/a/'" is the item's. Each case
 * runs in PHP, a 2 sent for each yield, then through both strategies.
 */
final class YieldInAKeyTest extends TestCase
{
    use ExtractsWithBothStrategies;

    #[Test]
    #[DataProvider('provideKeys')]
    public function test_the_value_of_an_item_is_read_after_the_key_php_ends(string $key): void
    {
        $list = "['a' => '/a/', ".$key." => '/b/']";
        $values = self::returned('return '.$list.';', 2);
        $this->assertSame(['/a/', '/b/'], \is_array($values) ? array_values($values) : $values);
        foreach (['/a/', '/b/'] as $pattern) {
            $this->assertNotFalse(preg_match($pattern, ''));
        }

        $this->assertSame(['/a/', '/b/'], $this->patternsReadByBoth("<?php\nfunction g(\$n, \$s) { \$l = ".$list."; foreach (\$l as \$re) { preg_match(\$re, \$s); } }\n"));
        $this->assertSame(['/a/', '/b/'], $this->patternsReadByBoth("<?php\nfunction g(\$n, \$s) { preg_replace(".$list.", '', \$s); }\n"));
    }

    /**
     * @return iterable<string, array{key: string}>
     */
    public static function provideKeys(): iterable
    {
        $operators = ["? 'k' : 'l'", "?: 'k'", "?? 'k'", ". 'k'", '* 3', '/ 2', '% 3', '** 2', '< 3', '> 3', '<= 3', '>= 3', '== 3', '!= 3', '<> 3', '=== 3', '!== 3', '<=> 3', '<< 1', '>> 1', '| 1', '^ 1', '& 1', '& $n', '&& 1', '|| 1', 'and 1', 'or 1', 'xor 1', 'instanceof \stdClass'];
        if (\PHP_VERSION_ID >= 80500) {
            $operators[] = '|> strval(...)';
        }
        foreach ($operators as $operator) {
            yield 'a yield alone, then '.$operator => ['key' => 'yield '.$operator];
            yield 'a yield alone and a comment, then '.$operator => ['key' => 'yield /* => */ '.$operator];
        }
        yield 'a yield alone in a ternary' => ['key' => '$n ? yield : 1'];
        yield 'a yield alone in a yield' => ['key' => 'yield yield . 1 => 3'];
        yield 'a yield in parentheses' => ['key' => "(yield) ? 'k' : 'l'"];

        // What starts an expression is the operand of the yield.
        foreach (['1', '-1', '+1', '!1', '~1', '@$n', '(1)', '[1]', '$n', '$n ? 1 : 3', '"a$n"', '\strlen("a")', 'new \stdClass', 'static fn () => 1', 'fn () => 1'] as $operand) {
            yield 'a yield of '.$operand.' with a key' => ['key' => 'yield '.$operand.' => 3'];
        }

        // An "and" ends a yield, unless what the yield gives takes it.
        yield 'a yield of an arrow function that takes an "and"' => ['key' => 'yield fn () => 1 and 2 => 3'];
        yield 'a yield of an arrow function that takes an "or" after a yield' => ['key' => 'yield fn () => yield 1 or 2 => 3'];
        yield 'a yield of a throw that takes an "and"' => ['key' => '$n ? 4 : yield throw new \Exception() and 2 => 3'];
        yield 'an arrow function that takes an "and", in a ternary' => ['key' => '$n ? 4 : fn () => 1 and 2'];
    }

    #[Test]
    #[DataProvider('provideConditions')]
    public function test_the_value_of_an_arm_is_read_after_the_condition_php_ends(string $condition, int|string $subject): void
    {
        $match = 'match ($n) { '.$condition." => '/m/', default => '/n/' }";
        $this->assertSame(['/m/', '/n/'], [self::returned('return '.$match.';', $subject), self::returned('return '.$match.';', 'neither')]);
        foreach (['/m/', '/n/'] as $pattern) {
            $this->assertNotFalse(preg_match($pattern, ''));
        }

        $this->assertSame(['/m/', '/n/'], $this->patternsReadByBoth("<?php\nfunction g(\$n, \$s) { preg_match(".$match.", \$s); }\n"));
    }

    /**
     * @return iterable<string, array{condition: string, subject: int|string}>
     */
    public static function provideConditions(): iterable
    {
        yield 'a ternary' => ['condition' => 'yield ? 1 : 3', 'subject' => 1];
        yield 'a text joined' => ['condition' => "yield . 'b'", 'subject' => '2b'];
        yield 'the second condition' => ['condition' => '5, yield * 3', 'subject' => 6];
        yield 'an operand and a key' => ['condition' => 'yield 1 => 3', 'subject' => 2];
        yield 'an arrow function that takes an "and"' => ['condition' => 'yield fn () => 1 and 2 => 3', 'subject' => 2];
    }

    /**
     * What the body of a generator returns once a 2 was sent for each of its
     * yields, $n being the value given.
     */
    private static function returned(string $body, int|string $n): mixed
    {
        $generator = (static fn (): mixed => eval('return (static function ($n) { if (false) { yield; } '.$body.' })('.var_export($n, true).');'))();
        self::assertInstanceOf(\Generator::class, $generator);
        while ($generator->valid()) {
            $generator->send(2);
        }

        return $generator->getReturn();
    }
}
