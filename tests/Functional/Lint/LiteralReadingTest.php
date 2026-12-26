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

use PHPRegex\Linter\Extraction\PatternFunctionRegistry;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A call may read a literal through a name and give no occurrence of it:
 * its modifiers are known at run time only, or the function it calls, or
 * the value is the default of a parameter. The literal is then a reading,
 * which holds back a rewrite the call would not read alike. Every case
 * runs through both strategies.
 */
final class LiteralReadingTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * @param string                     $body     the body of a method of the class that declares the constants
     * @param array<string, string|null> $expected the literals read, each with the pattern read there, null for
     *                                             one read with something known at run time only, '' for texts
     *                                             joined and read so
     */
    #[Test]
    #[DataProvider('provideReadings')]
    public function test_a_literal_read_through_a_name_is_a_reading(string $body, array $expected, string $declarations = ''): void
    {
        foreach ($expected as $pattern) {
            $this->assertNotFalse(null === $pattern || '' === $pattern ? 0 : preg_match($pattern, ''));
        }

        $code = <<<PHP
            <?php

            use Nette\\Utils\\Strings;

            abstract class Up
            {
                const UP = '/up/';
            }

            final class P extends Up
            {
                const A = '/a/';
                const B = '/b/';
                const ALIAS = self::A;
                const LIST = ['one' => '/one/', 'two' => '/two/'];
                const JOINED = '/^' . self::WORD . '$/';
                const WORD = 'word';
                {$declarations}

                function p(\$s, bool \$u, array \$o, \$m, string \$d = self::B)
                {
                    preg_match('/z/', \$s);
                    {$body}
                }
            }
            PHP;

        $wanted = [];
        foreach ($expected as $literal => $pattern) {
            $offset = strpos($code, $literal);
            $this->assertIsInt($offset, $literal.' is not in the code.');
            $wanted[] = [
                'file' => 'subject.php',
                'offset' => $offset,
                'line' => substr_count($code, "\n", 0, $offset) + 1,
                'pattern' => $pattern ?? trim($literal, "'"),
                'sure' => null !== $pattern && '' !== $pattern,
            ];
        }

        sort($wanted);
        $this->assertSame($wanted, $this->readingsGivenByBoth($code, PatternFunctionRegistry::defaults()));
    }

    /**
     * @return iterable<string, array{body: string, expected: array<string, string|null>, declarations?: string}>
     */
    public static function provideReadings(): iterable
    {
        $a = ["'/a/'" => null];
        $b = ["'/b/'" => null];

        // What the occurrences say already is no reading.
        yield 'a call that says what it reads' => ['body' => 'preg_match(self::A, $s); Strings::match($s, self::B, utf8: true);', 'expected' => []];
        yield 'a literal written in the call' => ['body' => "Strings::match(\$s, '/x/', utf8: \$u); \$m('/y/');", 'expected' => []];

        // The modifiers are known at run time only.
        yield 'a flag of a variable' => ['body' => 'Strings::match($s, self::A, utf8: $u);', 'expected' => $a];
        yield 'a spread that may hold the flag' => ['body' => 'Strings::match($s, self::A, ...$o);', 'expected' => $a];
        yield 'a constant that names another' => ['body' => 'Strings::match($s, self::ALIAS, utf8: $u);', 'expected' => $a];
        yield 'a constant the class inherits' => ['body' => 'Strings::match($s, self::UP, utf8: $u);', 'expected' => ["'/up/'" => null]];
        yield 'a constant read through static' => ['body' => 'Strings::match($s, static::A, utf8: $u);', 'expected' => $a];
        yield 'a constant of PHP' => ['body' => 'Strings::match($s, \\DIRECTORY_SEPARATOR, utf8: $u);', 'expected' => []];
        yield 'a constant no file declares' => ['body' => 'Strings::match($s, \\NOWHERE, utf8: $u); Strings::match($s, Nowhere::RE, utf8: $u);', 'expected' => []];
        yield 'two constants of a ternary' => ['body' => 'Strings::match($s, $u ? self::A : self::B, utf8: $u);', 'expected' => $a + $b];
        yield 'two constants of a match' => ['body' => 'Strings::match($s, match ($s) { 1 => self::A, default => self::B }, utf8: $u);', 'expected' => $a + $b];
        yield 'a constant to fall back on' => ['body' => 'Strings::match($s, $o[0] ?? self::B, utf8: $u);', 'expected' => $b];
        yield 'a constant list' => ['body' => "Strings::replace(\$s, self::LIST, '', utf8: \$u);", 'expected' => ["'one'" => null, "'/one/'" => null, "'two'" => null, "'/two/'" => null]];
        yield 'an item of a list a key names' => ['body' => "Strings::match(\$s, self::LIST['two'], utf8: \$u);", 'expected' => ["'/two/'" => null]];
        yield 'an item of a list no key names' => ['body' => 'Strings::match($s, self::LIST[$s], utf8: $u);', 'expected' => ["'/one/'" => null, "'/two/'" => null]];
        yield 'each value of a list' => ['body' => 'foreach (self::LIST as $re) { Strings::match($s, $re, utf8: $u); }', 'expected' => ["'/one/'" => null, "'/two/'" => null]];
        yield 'each key of a list' => ['body' => 'foreach (self::LIST as $re => $x) { Strings::match($s, $re, utf8: $u); }', 'expected' => ["'one'" => null, "'two'" => null]];
        // A loop takes the values of an array or its keys, and an index one
        // item, whatever the code holds the array in.
        $one = "\$x = [self::A => self::B]; if (\$u) { \$x = ['/x/' => '/y/']; } ";
        $read = 'Strings::match($s, $re, utf8: $u);';
        yield 'each key of one of two arrays' => ['body' => $one.'foreach ($x as $re => $_) { '.$read.' }', 'expected' => $a + ["'/x/'" => null]];
        yield 'each value of one of two arrays' => ['body' => $one.'foreach ($x as $re) { '.$read.' }', 'expected' => $b + ["'/y/'" => null]];
        yield 'an item of one of two arrays' => ['body' => $one."Strings::match(\$s, \$x['/x/'], utf8: \$u);", 'expected' => $b + ["'/y/'" => null]];
        yield 'each key of an array of a ternary' => ['body' => "foreach (\$u ? self::LIST : ['/x/' => 1] as \$re => \$_) { ".$read.' }', 'expected' => ["'one'" => null, "'two'" => null, "'/x/'" => null]];
        yield 'each key of an array to fall back on' => ['body' => 'foreach ($o[0] ?? self::LIST as $re => $_) { '.$read.' }', 'expected' => ["'one'" => null, "'two'" => null]];
        yield 'each key of a property' => ['body' => 'foreach ($this->map as $re => $_) { '.$read.' }', 'expected' => ["'/p/'" => null], 'declarations' => "private array \$map = ['/p/' => '/q/'];"];
        yield 'each key of a static variable' => ['body' => "static \$x = ['/x/' => '/y/']; foreach (\$x as \$re => \$_) { ".$read.' }', 'expected' => ["'/x/'" => null]];
        yield 'each key of an array of an array' => ['body' => "\$x = ['/x/' => [self::A => self::B]]; foreach (\$x as \$in) { foreach (\$in as \$re => \$_) { ".$read.' } }', 'expected' => $a];
        yield 'each key of an item no key names' => ['body' => "\$x = ['/x/' => [self::A => self::B]]; foreach (\$x[\$s] as \$re => \$_) { ".$read.' }', 'expected' => $a];
        yield 'each key of a key' => ['body' => 'foreach (self::LIST as $x => $_) { foreach ($x as $re) { '.$read.' } }', 'expected' => []];
        // A key is no array: it holds nothing of what the array it is taken
        // from does, whatever the variable that gives it.
        yield 'each value of a key, beside an array' => ['body' => '$x = [self::A => [self::B]]; foreach ($x as $in => $_) { foreach ($in as $re) { '.$read.' } }', 'expected' => []];
        yield 'each value of a key that may be an array' => ['body' => '$k = self::A; if ($u) { $k = [self::B]; } $x = [$k => [self::B]]; foreach ($x as $in => $_) { foreach ($in as $re) { '.$read.' } }', 'expected' => []];
        yield 'each value of a text, which has none' => ['body' => '$x = self::A; if ($u) { $x = [self::B]; } foreach ($x as $re) { '.$read.' }', 'expected' => $b];
        yield 'a character of a text' => ['body' => '$x = self::A; if ($u) { $x = self::B; } Strings::match($s, $x[1], utf8: $u);', 'expected' => []];
        yield 'an array that holds its own items' => ['body' => '$x = [self::A, [self::B]]; while ($s) { $x = $x[1]; Strings::match($s, $x, utf8: $u); }', 'expected' => $a + $b];
        yield 'each key of an array that holds its own items' => ['body' => '$x = [self::A => [self::B => 1]]; while ($s) { foreach ($x as $re => $x) { '.$read.' } }', 'expected' => $a + $b];

        // A call that reads the keys of an array reads those of the array it
        // is given, not those of the array that one is taken from.
        yield 'each value of a list, keys read' => ['body' => "foreach (self::LIST as \$re) { Strings::replace(\$s, \$re, '', utf8: \$u); }", 'expected' => ["'/one/'" => null, "'/two/'" => null]];
        yield 'an item of a list no key names, keys read' => ['body' => "Strings::replace(\$s, self::LIST[\$s], '', utf8: \$u);", 'expected' => ["'/one/'" => null, "'/two/'" => null]];
        yield 'an array of an array, keys read' => ['body' => "\$x = ['/x/' => [self::A => self::B]]; foreach (\$x as \$re) { Strings::replace(\$s, \$re, '', utf8: \$u); }", 'expected' => $a + $b];
        yield 'the items implode() joins, keys read' => ['body' => "\$x = ['/x/' => self::A]; Strings::replace(\$s, implode('', \$x), '', utf8: \$u);", 'expected' => $a];

        yield 'a constant of texts joined' => ['body' => 'Strings::match($s, self::JOINED, utf8: $u);', 'expected' => ["'/^' . self::WORD" => '', "'word'" => null]];
        yield 'a property' => ['body' => 'Strings::match($s, $this->re, utf8: $u);', 'expected' => ["'/p/'" => null], 'declarations' => "private string \$re = '/p/';"];

        // A variable holds what may reach the read.
        yield 'a variable' => ['body' => '$re = self::A; Strings::match($s, $re, utf8: $u);', 'expected' => $a];
        yield 'a variable of another variable' => ['body' => '$x = self::A; $re = $x; Strings::match($s, $re, utf8: $u);', 'expected' => $a];
        yield 'a variable of a branch' => ['body' => '$re = self::A; if ($u) { $re = self::B; } Strings::match($s, $re, utf8: $u);', 'expected' => $a + $b];
        yield 'a variable assigned again before the read' => ['body' => '$re = self::A; $re = self::B; Strings::match($s, $re, utf8: $u);', 'expected' => $b];
        yield 'a variable assigned after the read' => ['body' => '$re = self::A; Strings::match($s, $re, utf8: $u); $re = self::B;', 'expected' => $a];
        yield 'a variable assigned after the read in a loop' => ['body' => '$re = self::A; while ($s) { Strings::match($s, $re, utf8: $u); $re = self::B; }', 'expected' => $a + $b];
        yield 'a static variable' => ['body' => 'static $re = self::A; Strings::match($s, $re, utf8: $u);', 'expected' => $a];
        yield 'a static variable, its value one among others' => ['body' => "static \$n = 0, \$re = '/x/'; preg_match(\$re, \$s);", 'expected' => ["'/x/'" => '/x/']];
        yield 'a static variable without a value' => ['body' => 'static $re; Strings::match($s, $re, utf8: $u);', 'expected' => []];
        yield 'a variable joined to itself' => ['body' => "\$re = self::A; \$re = \$re . 'i'; Strings::match(\$s, \$re, utf8: \$u);", 'expected' => ["\$re . 'i'" => ''] + $a];

        // The default of a parameter, read as the call reads its patterns.
        yield 'the default of a parameter' => ['body' => 'preg_match($d, $s);', 'expected' => ["'/b/'" => '/b/']];
        yield 'the default of a parameter, read with u' => ['body' => 'Strings::match($s, $d, utf8: true);', 'expected' => ["'/b/'" => '/b/u']];
        yield 'the default of a parameter, with a flag of a variable' => ['body' => 'Strings::match($s, $d, utf8: $u);', 'expected' => $b];
        yield 'the default of a parameter, reported at another call' => ['body' => 'preg_match(self::B, $s); preg_match($d, $s);', 'expected' => []];
        yield 'the default of a parameter assigned before the read' => ['body' => "\$d = '/x/'; preg_match(\$d, \$s);", 'expected' => ["'/x/'" => '/x/']];

        // A constant joined to more text is another pattern.
        yield 'a constant and a modifier' => ['body' => "preg_match(self::A . 'u', \$s);", 'expected' => $a];
        yield 'a constant in a string' => ['body' => '$re = self::A; preg_match("{$re}u", $s);', 'expected' => $a];
        yield 'a constant in sprintf()' => ['body' => "preg_match(sprintf('%su', self::A), \$s);", 'expected' => $a];
        yield 'a constant of a text that is not known' => ['body' => 'preg_match(self::A . $m, $s);', 'expected' => $a];

        // What a closure reads is not followed.
        yield 'a variable a closure is given' => ['body' => '$re = self::A; $f = function () use ($re, $s, $u) { Strings::match($s, $re, utf8: $u); };', 'expected' => []];
        yield 'a variable an arrow function reads' => ['body' => '$re = self::A; $f = fn () => Strings::match($s, $re, utf8: $u);', 'expected' => []];
        yield 'a parameter of a closure' => ['body' => '$f = function ($re) use ($s, $u) { Strings::match($s, $re, utf8: $u); };', 'expected' => []];

        // The function is known at run time only.
        foreach (['$m', '$o[0]', "[Strings::class, 'match']", '($m)', '$this->$m', '$this?->$m', '$this->{$m}', 'self::$m', 'Strings::{$m}', '$m::match', '$o[0]::match', '$this->m::match', "'preg_match'", 'new $m', '(new P)->$m', '$m()', '(function ($re) {})', '"{$m}"'] as $callee) {
            yield 'a call of '.$callee => ['body' => $callee.'($s, self::A, true);', 'expected' => $a];
        }
        yield 'a call of $m, the argument named' => ['body' => '$m(pattern: self::A);', 'expected' => $a];
        yield 'a call of $m, the arguments spread' => ['body' => '$m(...self::LIST);', 'expected' => ["'one'" => null, "'/one/'" => null, "'two'" => null, "'/two/'" => null]];
        yield 'a call of $m given an array' => ['body' => "\$m(['re' => self::A]);", 'expected' => $a];
        yield 'a call of $m given an array, its key a constant named FN' => ['body' => '$m([self::FN => self::A, self::fn() => self::B]);', 'expected' => ["'k'" => null] + $a + $b, 'declarations' => "const FN = 'k';"];
        // An arrow function owns the "=>" of its body, a yield the one of its
        // key while its operand lasts: the next one ends the key of the item.
        foreach (['$s ? fn () => 1 : self::B' => $b, 'fn () => 1' => [], '$s ? 1 : fn () => self::B' => [], '$s ? fn (): ?int => 1 : self::B' => $b, '$s ? fn () => fn () => 1 : self::B' => $b, '$s ? fn ($x = [1 => 2]) => $x : self::B' => $b, '$s ? function (): ?int { yield 1 => 2; } : self::B' => $b,
            '$s ? yield 1 => 2 : self::B' => $b, '$s ? yield 1 : self::B' => $b, '$s ? yield : self::B' => $b, 'yield 1 => 2' => [], 'yield' => [], 'yield from $o' => [], 'yield 1 and 2' => [], 'yield yield => 1' => [], 'yield $u ? 1 : 2 => 3' => [], 'yield function (): ?int { } => 1' => [], 'yield fn () => 1 => 2' => [], 'fn () => yield 1 => 2' => []] as $key => $given) {
            yield 'a call of $m given an array, its key '.$key => ['body' => '$m(['.$key.' => self::A]);', 'expected' => $a + $given];
        }
        foreach (['yield 1', 'yield $u ? 1 : 2', 'yield 1 + 2', 'yield yield', 'yield function (): ?int { }', 'fn () => yield 1', '$s ? 1 : yield 2'] as $value) {
            yield 'a call of $m given an array, its one item '.$value.' => self::A' => ['body' => '$m(['.$value.' => self::A]);', 'expected' => []];
        }
        // The "?" and the ":" of a return type are no ternary's.
        foreach (['fn () => 1', 'fn (): int => 1', 'fn (): ?int => $s ? 1 : 2', 'static fn () => fn (): ?int => 1', 'function (): int { return 1; }', 'function () use ($s): ?int { return 1; }'] as $closure) {
            yield 'a variable that is '.$closure.' or a constant' => ['body' => '$re = $u ? '.$closure.' : self::A; Strings::match($s, $re, utf8: $u);', 'expected' => $a];
            yield 'a variable that is a constant or '.$closure => ['body' => '$re = $u ? self::A : '.$closure.'; Strings::match($s, $re, utf8: $u);', 'expected' => $a];
            yield 'an argument that is '.$closure.' or a constant' => ['body' => '$m($u ? '.$closure.' : self::A);', 'expected' => $a];
        }
        foreach (['$s ? fn () => 1 : self::B' => 'self::A', 'fn () => 1' => 'self::A', '1, $s ? fn () => 1 : self::B, 3' => 'self::A', 'yield 1 => 2' => 'self::A'] as $condition => $value) {
            yield 'a match, a condition of it '.$condition => ['body' => 'Strings::match($s, match ($s) { '.$condition.' => '.$value.', default => 1 }, utf8: $u);', 'expected' => $a];
        }
        yield 'a call of $m given a constant in a string' => ['body' => '$re = self::A; $m("{$re}u");', 'expected' => $a];
        yield 'a call of $m given a string alone' => ['body' => "\$m('/a/', \"/a/\", 1, 1.5);", 'expected' => []];
        yield 'a call of $m around another' => ['body' => '$m($m(self::A), self::B);', 'expected' => $a + $b];

        // An argument that opens on something else may still give one.
        foreach (['new Prefix() . self::A', '(new Prefix()) . self::A', 'new Prefix . self::A', 'new Prefix(self::B) . self::A', 'new $m . self::A', 'new ($m) . self::A', 'new static . self::A', 'new class(self::B) { } . self::A', 'new class { function f() { return P::B; } } . self::A', 'new Prefix ?: self::A', 'new Prefix ?? self::A', 'new Prefix instanceof Q ? self::A : 1',
            'function () { return self::B; } . self::A', 'function () { return self::B; } instanceof Closure ? self::A : 1', 'static function () { return self::B; } instanceof Closure ? self::A : 1',
            'clone $m . self::A', 'clone new Prefix(self::B) . self::A', '(string) $m . self::A', '(int) self::B . self::A', '! $m . self::A', '-1 . self::A', '- $s . self::A', '@$m . self::A', '1 . self::A', '1.5 . self::A', "'/x/' . self::A", "'/x/' ?: self::A", '"{$m}" . self::A', '[self::B] === $o ? self::A : 1', "match (\$s) { 1 => 'x', default => 'y' } . self::A", 'match (self::B) { default => self::A }', '$m[self::B] . self::A', 'foo(self::B) . self::A', 'isset($o[self::B]) ? self::A : 1', '...new Prefix() . self::A', 'pattern: new Prefix() . self::A', '[new Prefix() . self::A]', '[self::A => fn () => self::B]'] as $argument) {
            yield 'the argument '.$argument => ['body' => '$m('.$argument.');', 'expected' => $a];
        }

        // Nor does one that opens on something else always give one.
        foreach (['new Prefix(self::A)', 'new class(self::A) { }', 'new class { function f() { return P::A; } }', 'function () { return self::A; }', 'fn () => self::A', 'fn () => new Prefix() . self::A', 'static fn () => 1 . self::A', 'clone $m', '! self::A', '- self::A', '(bool) self::A', '$m === self::A', 'match (self::A) { default => 1 }', '#[Attribute] fn () => self::A', '[fn () => self::A]', '[static fn () => self::A, 1]'] as $argument) {
            yield 'the argument '.$argument => ['body' => '$m('.$argument.');', 'expected' => []];
        }

        // The function has a name: it is known, or it is none the tool
        // reads a pattern of.
        foreach (['foo', '$this->foo', 'self::foo', 'Strings::length', 'new P', 'new static', 'new class', '$m->foo', '$o[0]->foo'] as $callee) {
            yield 'a call of '.$callee => ['body' => $callee.'($s, self::A)'.('new class' === $callee ? ' {}' : '').';', 'expected' => []];
        }
        yield 'a parenthesis that is no call' => ['body' => 'if ($s) (self::A); while ($s) (self::A); foreach ($o as $x) (self::A); { } (self::A);', 'expected' => []];
        yield 'a function taken, not called' => ['body' => '$m(...); Strings::match(...);', 'expected' => []];
    }

    /**
     * The literal of another file, at its place there.
     */
    #[Test]
    public function test_a_literal_of_another_file_is_a_reading_there(): void
    {
        $this->assertSame(1, preg_match('/a/', 'a'));

        $patterns = "<?php\nfinal class Patterns\n{\n    const RE = '/a/';\n}\n";
        $reader = "<?php\nuse Nette\\Utils\\Strings;\nStrings::match(\$s, Patterns::RE, utf8: \$u);\n";

        $this->assertSame(
            [['file' => 'Patterns.php', 'offset' => strpos($patterns, "'/a/'"), 'line' => 4, 'pattern' => '/a/', 'sure' => false]],
            $this->readingsGivenByBoth(['Patterns.php' => $patterns, 'reader.php' => $reader], PatternFunctionRegistry::defaults()),
        );
    }

    /**
     * The literal is found whatever stands around the call: a constant of
     * the file, a call that opens it, a function of its own that takes the
     * calls of preg_match().
     */
    #[Test]
    #[DataProvider('provideFiles')]
    public function test_a_reading_is_found_in_a_file_of_any_shape(string $code): void
    {
        $this->assertSame(1, preg_match('/a/', 'a'));

        $offset = (int) strpos($code, "'/a/'");

        $this->assertSame(
            [['file' => 'subject.php', 'offset' => $offset, 'line' => substr_count($code, "\n", 0, $offset) + 1, 'pattern' => '/a/', 'sure' => false]],
            $this->readingsGivenByBoth($code, PatternFunctionRegistry::defaults()),
        );
    }

    /**
     * @return iterable<string, array{code: string}>
     */
    public static function provideFiles(): iterable
    {
        $call = "\\Nette\\Utils\\Strings::match(\$s, %s, utf8: \$u);\n";

        yield 'a constant of the file' => ['code' => "<?php\nconst RE = '/a/';\n".\sprintf($call, 'RE')];
        yield 'a constant define() makes' => ['code' => "<?php\ndefine('RE', '/a/');\n".\sprintf($call, 'RE')];
        yield 'a call that opens the file' => ['code' => "<?php (\$m)(\$s, P::RE);\nclass P { const RE = '/a/'; }\npreg_match('/z/', \$s);\n"];
        yield 'a preg_match() of its own' => ['code' => "<?php\nnamespace App;\nfunction preg_match() {}\nclass P { const RE = '/a/'; }\n".\sprintf($call, 'P::RE')];
    }

    /**
     * The calls that loop over every match are told of the pattern, at the
     * place it is reported, and of no reading.
     */
    #[Test]
    public function test_a_reading_carries_no_loop_over_every_match(): void
    {
        $this->assertSame([1, 1], [preg_match('/a/', 'a'), preg_match_all('/a/', 'a')]);

        $directory = $this->makeProject(['subject.php' => "<?php\nconst RE = '/a/';\npreg_match(RE, \$s);\npreg_match_all(RE, \$s);\n\\Nette\\Utils\\Strings::match(\$s, RE, utf8: \$u);\n"]);
        $occurrences = (new TokenBasedExtractionStrategy([], PatternFunctionRegistry::defaults()))->extractWithReadings([$directory.'/subject.php']);

        $loops = [];
        foreach ($occurrences as $occurrence) {
            $loops[] = [$occurrence->pattern, $occurrence->state, $occurrence->everyMatchElsewhere];
        }
        $this->assertContains(['/a/', null, ['preg_match_all']], $loops);
        $this->assertContains(['/a/', PatternOccurrence::READ_UNSURE, []], $loops);
    }

    /**
     * A reading is no pattern of the run and no argument of a call: it
     * says how a literal may be read, and the statistics count none.
     */
    #[Test]
    public function test_a_reading_is_told_from_an_argument(): void
    {
        $this->assertSame(1, preg_match('/a/u', 'a'));

        $sure = PatternOccurrence::read('/a/u', true, 'P.php', 4, 30, 'Strings::match()');
        $unsure = PatternOccurrence::read('/a/', false, 'P.php', 4, 30, 'Strings::match()');

        $this->assertSame([true, true], [$sure->isReading(), $unsure->isReading()]);
        $this->assertSame([PatternOccurrence::READ, PatternOccurrence::READ_UNSURE], [$sure->state, $unsure->state]);
        $this->assertFalse(PatternOccurrence::argument('opaque', 'P.php', 4, 1, 30, 'preg_match()', '$re')->isReading());
        $this->assertFalse((new PatternOccurrence('/a/', 'P.php', 4, 'preg_match()'))->isReading());
    }

    /**
     * Each literal is walked once for the calls that read it alike: many
     * calls reading one long list, and many reads of a variable many
     * assignments give, take no product of the two.
     */
    #[Test]
    #[DataProvider('provideManyReads')]
    public function test_many_reads_are_walked_in_linear_time(string $code, int $readings): void
    {
        $this->assertSame(1, preg_match('/a0/', 'a0'));

        $given = CpuClock::timed(fn (): array => $this->readingsGivenByBoth($code, PatternFunctionRegistry::defaults()), $seconds);

        $this->assertCount($readings, $given);
        $this->assertLessThan(8.0, $seconds);
    }

    /**
     * @return iterable<string, array{code: string, readings: int}>
     */
    public static function provideManyReads(): iterable
    {
        $many = 3000;
        $class = static fn (string $declarations, string $body): string => "<?php\nuse Nette\\Utils\\Strings;\nfinal class P\n{\n".$declarations."\nfunction p(\$s, \$u, \$m) {\n".$body."\n}\n}\n";
        $list = 'const LIST = ['.implode(', ', array_map(static fn (int $i): string => "'/a".$i."/'", range(0, $many - 1))).'];';

        yield 'many calls of one list' => ['code' => $class($list, str_repeat("Strings::replace(\$s, self::LIST, '', utf8: \$u);\n", $many)), 'readings' => $many];
        yield 'many reads of a variable assigned many times' => [
            'code' => $class('', implode("\n", array_map(static fn (int $i): string => "if (\$u) { \$re = '/a".$i."/'; }\nStrings::match(\$s, \$re, utf8: \$u);", range(0, $many - 1)))),
            'readings' => $many,
        ];
        // Enough of them for a walk of every loop at each read to take twice
        // the budget.
        $many = 3800;
        $lists = static fn (string $item): string => implode("\n", array_map(static fn (int $i): string => 'const L'.$i.' = ['.\sprintf($item, $i).'];', range(0, $many - 1)));
        $loops = static fn (string $target): string => implode("\n", array_map(static fn (int $i): string => 'foreach (self::L'.$i.' as '.$target.') { Strings::match($s, $re, utf8: $u); }', range(0, $many - 1)));
        yield 'many loops of one variable over the values of a list' => ['code' => $class($lists("'/a%d/'"), $loops('$re')), 'readings' => $many];
        yield 'many loops of one variable over the keys of a list' => ['code' => $class($lists("'/a%d/' => 1"), $loops('$re => $x')), 'readings' => $many];
        // As deep as a file is read, around a list each call holds.
        yield 'calls one inside another' => [
            'code' => $class("const A = '/a/';", 'preg_match(self::A, $s); $m('.str_repeat('$m([self::A, ', 498).implode(', ', range(1, 50_000)).str_repeat('])', 498).');'),
            'readings' => 1,
        ];
    }
}
