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

use PHPRegex\Linter\Extraction\InteropPresets;
use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The replacement a call gives, with the patterns it goes with: read when
 * both are known, whole, and when it refers to a group or writes a "$" or a
 * backslash that may be meant to.
 */
final class ReplacementReadingTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * @return iterable<string, array{code: string, expected: list<array{string, list<string>}>}>
     */
    public static function provideReplacements(): iterable
    {
        yield 'two literals' => ['code' => '<?php preg_replace(\'/(a)/\', \'$2\', $s);', 'expected' => [['$2', ['/(a)/']]]];
        yield 'preg_filter' => ['code' => '<?php preg_filter(\'/(a)/\', \'\2\', $s);', 'expected' => [['\2', ['/(a)/']]]];
        yield 'named arguments' => ['code' => '<?php preg_replace(replacement: \'$2\', subject: $s, pattern: \'/(a)/\');', 'expected' => [['$2', ['/(a)/']]]];
        yield 'a text PHP interpolates nothing of' => ['code' => '<?php preg_replace("/(a)/", "[\$2 \\\\3]", $s);', 'expected' => [['[$2 \3]', ['/(a)/']]]];
        yield 'an octal escape of double quotes is a character' => ['code' => '<?php preg_replace("/(a)/", "\2", $s);', 'expected' => []];
        yield 'a constant and a variable' => ['code' => '<?php final class A { private const RE = \'/(a)/\'; function f($s) { $to = \'$2\'; return preg_replace(self::RE, $to, $s); } }', 'expected' => [['$2', ['/(a)/']]]];
        yield 'one replacement for each pattern' => ['code' => '<?php preg_replace([\'/(a)/\', \'/(b)/\'], [\'$1\', \'$2\'], $s);', 'expected' => [['$1', ['/(a)/']], ['$2', ['/(b)/']]]];
        yield 'one replacement for every pattern' => ['code' => '<?php preg_replace([\'/(a)/\', \'/b/\'], \'$1\', $s);', 'expected' => [['$1', ['/(a)/']], ['$1', ['/b/']]]];
        yield 'fewer replacements than patterns' => ['code' => '<?php preg_replace([\'/(a)/\', \'/b/\'], [\'$1\'], $s);', 'expected' => [['$1', ['/(a)/']]]];
        yield 'arrays given by their order, not by their keys' => ['code' => '<?php preg_replace([1 => \'/(a)/\', 0 => \'/b/\'], [0 => \'$0\', 1 => \'$1\'], $s);', 'expected' => [['$0', ['/(a)/']], ['$1', ['/b/']]]];
        yield 'one of two patterns' => ['code' => '<?php preg_replace($c ? \'/(a)/\' : \'/b/\', \'$1\', $s);', 'expected' => [['$1', ['/(a)/', '/b/']]]];
        yield 'a pattern and a replacement that vary together' => ['code' => '<?php preg_replace($c ? \'/(a)/\' : \'/b/\', $c ? \'$1\' : \'$0\', $s);', 'expected' => [['$0', ['/(a)/', '/b/']], ['$1', ['/(a)/', '/b/']]]];

        yield 'a replacement that refers to nothing' => ['code' => '<?php preg_replace(\'/(a)/\', \'-\', $s);', 'expected' => []];
        yield 'a pattern known at run time' => ['code' => '<?php preg_replace($re, \'$2\', $s); preg_replace(\'/\' . preg_quote($q, \'/\') . \'/\', \'$2\', $s);', 'expected' => []];
        yield 'one of two patterns known at run time' => ['code' => '<?php preg_replace($c ? \'/(a)/\' : $re, \'$2\', $s);', 'expected' => []];
        yield 'a replacement partly known' => ['code' => '<?php preg_replace(\'/(a)/\', \'$2\' . $x, $s); preg_replace(\'/(a)/\', "\$2$x", $s);', 'expected' => []];
        yield 'a constant defined once' => ['code' => '<?php define(\'P\', \'/(a)/\'); define(\'R\', \'$2\'); preg_replace(P, R, $s);', 'expected' => [['$2', ['/(a)/']]]];
        yield 'a pattern the project may define first' => ['code' => '<?php defined(\'P\') || define(\'P\', \'/(a)/\'); preg_replace(P, \'$2\', $s);', 'expected' => []];
        yield 'a replacement the project may define first' => ['code' => '<?php if (!defined(\'R\')) { define(\'R\', \'$2\'); } preg_replace(\'/(a)/\', R, $s);', 'expected' => []];
        yield 'one of the patterns the project may define first' => ['code' => '<?php defined(\'P\') || define(\'P\', \'/(a)/\'); preg_replace([\'/(b)/\', P], \'$2\', $s);', 'expected' => []];
        yield 'a pattern defined unless the project did' => ['code' => '<?php @define(\'P\', \'/(a)/\'); preg_replace(P, \'$2\', $s);', 'expected' => []];
        yield 'a pattern defined unless the project did, in parentheses' => ['code' => '<?php namespace App; @(\define(\'P\', \'/(a)/\')); preg_replace(P, \'$2\', $s);', 'expected' => []];
        yield 'a constant beside one defined unless the project did' => ['code' => '<?php @define(\'Q\', \'/(b)/\'); define(\'P\', \'/(a)/\'); preg_replace(P, \'$2\', $s);', 'expected' => [['$2', ['/(a)/']]]];
        yield 'a constant asked for by a name in a heredoc' => ['code' => "<?php defined(<<<E\nP\nE) || define('P', '/(a)/'); preg_replace(P, '\$2', \$s);", 'expected' => []];
        yield 'a constant asked for by a name in parentheses' => ['code' => '<?php defined(constant_name: (\'P\')) || define(\'P\', \'/(a)/\'); preg_replace(P, \'$2\', $s);', 'expected' => []];
        yield 'a constant asked for by a name made of two' => ['code' => '<?php defined(\'P\'.\'Q\') || define(\'PQ\', \'/(a)/\'); preg_replace(PQ, \'$2\', $s);', 'expected' => []];
        yield 'a constant asked for by a name in a variable' => ['code' => '<?php $n = \'P\'; defined($n) || define(\'P\', \'/(a)/\'); preg_replace(P, \'$2\', $s);', 'expected' => []];
        yield 'constants asked for by a closure' => ['code' => '<?php define(\'P\', \'/(a)/\'); $known = array_filter($names, defined(...)); preg_replace(P, \'$2\', $s);', 'expected' => []];
        yield 'a constant of the language beside a name in a variable' => ['code' => '<?php const P = \'/(a)/\'; defined($n) || define(\'Q\', \'b\'); preg_replace(P, \'$2\', $s);', 'expected' => [['$2', ['/(a)/']]]];
        yield 'a text that joins a constant' => ['code' => '<?php const R = \'$2\'; preg_replace(\'/(a)/\', \'<\' . R . \'>\', $s); preg_replace(\'/(b)/\', "<" . R . ">", $s);', 'expected' => [['<$2>', ['/(a)/']], ['<$2>', ['/(b)/']]]];
        yield 'a text joined from a list' => ['code' => '<?php function f($s) { $to = implode(\'-\', [\'$2\', \'b\']); preg_replace(implode(\'\', [\'/(a)\', \'/\']), $to, $s); }', 'expected' => [['$2-b', ['/(a)/']]]];
        yield 'one of the texts refers to nothing' => ['code' => '<?php preg_replace(\'/(a)/\', $c ? \'$2\' : \'-\', $s);', 'expected' => []];
        yield 'one of the texts is known at run time' => ['code' => '<?php preg_replace(\'/(a)/\', $c ? \'$2\' : $text, $s);', 'expected' => []];
        yield 'one of the texts made at run time, for one of two patterns' => ['code' => '<?php function f($c, $s) { $r = $c ? sprintf(\'<%s>$1\', $c) : \'$2-$1\'; if (!$c) { return preg_replace(\'/(a)(b)/\', $r, $s); } return preg_replace(\'/(a)/\', $r, $s); }', 'expected' => []];
        yield 'one of the replacements of a list is known at run time' => ['code' => '<?php preg_replace([\'/(a)/\', \'/(b)/\'], [$text, \'$2\'], $s);', 'expected' => [['$2', ['/(b)/']]]];
        yield 'a call that takes no replacement' => ['code' => '<?php preg_replace_callback(\'/(a)/\', \'$2\', $s); preg_split(\'/(a)/\', \'$2\');', 'expected' => []];
        yield 'the pattern of an iterator that replaces' => ['code' => '<?php new RegexIterator($s, \'/^a$2/m\', RegexIterator::REPLACE);', 'expected' => []];
        yield 'arguments known at run time' => ['code' => '<?php preg_replace(\'/(a)/\', ...$rest); preg_replace(...$all);', 'expected' => []];
        yield 'a variable assigned twice' => ['code' => '<?php function f($s) { $to = \'$2\'; $s = preg_replace(\'/(a)(b)/\', $to, $s); $to = \'$1\'; return preg_replace(\'/(a)/\', $to, $s); }', 'expected' => [['$2', ['/(a)(b)/']]]];
        yield 'an array with a spread' => ['code' => '<?php preg_replace([...$more, \'/(a)/\'], [\'$2\', \'$3\'], $s);', 'expected' => []];
        yield 'a partial application' => ['code' => '<?php $f = preg_replace(...);', 'expected' => []];
    }

    /**
     * PHP walks both arrays in their order: the keys say nothing.
     */
    #[Test]
    public function test_the_arrays_pair_by_their_order(): void
    {
        $this->assertSame('<a>[b]', preg_replace([1 => '/(a)/', 0 => '/b/'], [0 => '<$0>', 1 => '[$0]'], 'ab'));

        $facts = $this->callFactsReadByBoth('<?php preg_replace([1 => \'/(a)/\', 0 => \'/b/\'], [0 => \'<$0>\', 1 => \'[$0]\'], $s);');
        $this->assertSame([['<$0>', ['/(a)/']], ['[$0]', ['/b/']]], array_map(static fn (array $fact): array => [$fact['replacement'], $fact['patterns']], $facts));
    }

    /**
     * @param list<array{string, list<string>}> $expected
     */
    #[Test]
    #[DataProvider('provideReplacements')]
    public function test_a_replacement_is_read_with_its_patterns(string $code, array $expected): void
    {
        $read = [];
        foreach ($this->callFactsReadByBoth($code) as $fact) {
            $this->assertSame('replacement', $fact['kind']);
            $read[] = [$fact['replacement'], $fact['patterns']];
        }

        $this->assertSame($expected, $read);
    }

    #[Test]
    public function test_the_place_is_that_of_the_replacement(): void
    {
        $code = "<?php\n\npreg_replace(\n    '/(a)/',\n    ('$2'),\n    \$s,\n);\n";

        $this->assertSame([[
            'kind' => 'replacement',
            'expression' => "'$2'",
            'line' => 5,
            'column' => 6,
            'offset' => strpos($code, "'$2'"),
            'source' => 'preg_replace()',
            'delimiter' => '',
            'patterns' => ['/(a)/'],
            'replacement' => '$2',
        ]], $this->callFactsReadByBoth($code));
    }

    /**
     * @return iterable<string, array{preset: string, code: string, source: string, patterns: list<string>}>
     */
    public static function provideWrappers(): iterable
    {
        yield 'composer/pcre' => ['preset' => InteropPresets::COMPOSER_PCRE, 'code' => '<?php \Composer\Pcre\Preg::replace(\'/(a)/\', \'$2\', $s);', 'source' => 'Preg::replace()', 'patterns' => ['/(a)/']];
        yield 'nette/utils' => ['preset' => InteropPresets::NETTE_UTILS, 'code' => '<?php \Nette\Utils\Strings::replace($s, \'/(a)/\', \'$2\');', 'source' => 'Strings::replace()', 'patterns' => ['/(a)/']];
        yield 'nette/utils under utf8' => ['preset' => InteropPresets::NETTE_UTILS, 'code' => '<?php \Nette\Utils\Strings::replace($s, \'/(a)/\', \'$2\', utf8: true);', 'source' => 'Strings::replace()', 'patterns' => ['/(a)/u']];
        yield 'spatie/regex' => ['preset' => InteropPresets::SPATIE_REGEX, 'code' => '<?php \Spatie\Regex\Regex::replace(\'/(a)/\', \'$2\', $s);', 'source' => 'Regex::replace()', 'patterns' => ['/(a)/']];
        yield 'illuminate/support, by name' => ['preset' => InteropPresets::ILLUMINATE_SUPPORT, 'code' => '<?php \Illuminate\Support\Str::replaceMatches(\'/(a)/\', replace: \'$2\', subject: $s);', 'source' => 'Str::replaceMatches()', 'patterns' => ['/(a)/']];
    }

    /**
     * @param list<string> $patterns
     */
    #[Test]
    #[DataProvider('provideWrappers')]
    public function test_a_wrapper_of_preg_replace_is_read_the_same_way(string $preset, string $code, string $source, array $patterns): void
    {
        $facts = $this->callFactsReadByBoth($code, PatternFunctionRegistry::native()->withPresets([$preset]));

        $this->assertCount(1, $facts);
        $this->assertSame([$source, '$2', $patterns], [$facts[0]['source'], $facts[0]['replacement'], $facts[0]['patterns']]);
    }
}
