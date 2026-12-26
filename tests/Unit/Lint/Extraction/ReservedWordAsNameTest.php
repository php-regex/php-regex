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

use PHPRegex\Linter\Extraction\PatternAttributeScanner;
use PHPRegex\Linter\Extraction\PhpParserExtractionStrategy;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Linter\PatternExtractor;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A word PHP reserves may name a constant, a method, an enum case or an
 * argument: Tok::FN, Preg::match(), Kind::Default, f(class: 1). The
 * tokenizer gives the keyword all the same, and what stands around such a
 * name is read as around any other, by the reader of the tokens as by
 * nikic/php-parser.
 */
final class ReservedWordAsNameTest extends TestCase
{
    use TemporaryProject;

    /**
     * The keywords the readers of the tokens look for, and a word that is
     * none.
     */
    private const WORDS = [
        'plain', 'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const', 'continue', 'declare',
        'default', 'do', 'echo', 'else', 'elseif', 'empty', 'enum', 'eval', 'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach',
        'function', 'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'interface', 'isset', 'list', 'match',
        'namespace', 'new', 'or', 'print', 'private', 'protected', 'public', 'readonly', 'require', 'require_once', 'return', 'static',
        'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield',
    ];

    /**
     * Each list a loop reads its patterns from, and each expression a call
     * is given, is the one PHP makes of the source.
     *
     * @param list<string> $not the words PHP refuses there
     */
    #[Test]
    #[DataProvider('provideValues')]
    public function test_a_value_that_reads_a_name_is_read_whatever_the_word(string $declares, string $value, array $not = []): void
    {
        foreach (array_diff(self::WORDS, $not) as $word) {
            $class = 'ReservedWord'.md5($declares.$value.$word);
            $declaration = strtr($declares, ['WORD' => strtoupper($word), 'T' => $class]);
            $expression = strtr($value, ['WORD' => strtoupper($word), 'T' => $class]);
            eval($declaration);
            /** @var string|array<string> $held */
            $held = eval('return '.$expression.';');

            $code = $declaration."\n".(\is_string($held) ? 'preg_match('.$expression.', $s);' : 'foreach ('.$expression.' as $k => $re) { preg_match($re, $s); }');
            $expected = \is_string($held) ? [$held] : array_values($held);
            $this->assertStringEndsWith('(/', $expected[0], 'Oracle: what PHP gives the call.');
            $this->assertFalse(@preg_match($expected[0], ''), 'Oracle: a pattern PCRE refuses.');
            $this->assertSameReading($expected, $code);
        }
    }

    /**
     * @return iterable<string, array{declares: string, value: string, not?: list<string>}>
     */
    public static function provideValues(): iterable
    {
        $constant = "final class T { const WORD = 'k'; }";
        $pattern = "final class T { const WORD = '/one(/'; }";
        $method = 'final class T { static function WORD($a = null) { return "k"; } function __get($name) { return "k"; } }';
        $enum = "enum T: string { case WORD = 'k'; case Z = '/other(/'; }";
        $argument = 'final class T { static function call($a = 1, $WORD = 2) { return "k"; } }';

        // PHP keeps T::class for the name of the class.
        yield 'a constant, the key of a list' => ['declares' => $constant, 'value' => "[T::WORD => '/one(/', 'z' => '/two(/']", 'not' => ['class']];
        yield 'a constant, joined to the key of a list' => ['declares' => $constant, 'value' => "['a'.T::WORD => '/one(/', T::WORD.'z' => '/two(/']", 'not' => ['class']];
        yield 'a constant, after a comment' => ['declares' => $constant, 'value' => "array(T:: /* a comment */ WORD => '/one(/')", 'not' => ['class']];
        yield 'a constant, an item of a list' => ['declares' => $pattern, 'value' => "['a' => T::WORD, 'z' => '/two(/']", 'not' => ['class']];
        yield 'a constant, joined to a pattern' => ['declares' => "final class T { const WORD = '/one'; }", 'value' => "T::WORD.'(/'", 'not' => ['class']];
        yield 'a constant, the pattern' => ['declares' => $pattern, 'value' => 'T::WORD', 'not' => ['class']];
        yield 'a constant, a list' => ['declares' => "final class T { const WORD = ['/one(/', '/two(/']; }", 'value' => 'T::WORD', 'not' => ['class']];
        yield 'a constant among others' => ['declares' => "final class T { const A = '/one(/', WORD = '/two(/', Z = '/three(/'; }", 'value' => '[T::A, T::WORD, T::Z]', 'not' => ['class']];
        yield 'a method, the key of a list' => ['declares' => $method, 'value' => "[T::WORD() => '/one(/', 'z' => '/two(/']"];
        // Without a comment before the name: PHP 8.1 reads the keyword there.
        yield 'a method of an object' => ['declares' => $method, 'value' => "[(new T())-> WORD() => '/one(/', 'z' => '/two(/']"];
        yield 'a property of an object' => ['declares' => $method, 'value' => "[(new T())?-> WORD => '/one(/', 'z' => '/two(/']"];
        yield 'a case of an enum, the key of a list' => ['declares' => $enum, 'value' => "[T::WORD->value => '/one(/', T::WORD->name.'z' => '/two(/']", 'not' => ['class']];
        yield 'a case of an enum, the pattern' => ['declares' => "enum T: string { case WORD = '/one(/'; case Z = '/other(/'; }", 'value' => 'T::WORD->value', 'not' => ['class']];
        yield 'an argument, in the key of a list' => ['declares' => $argument, 'value' => "[T::call(WORD: 3) => '/one(/', T::call(1, WORD: 3).'z' => '/two(/']"];
    }

    /**
     * What stands beside a name is read as it is beside any other: the
     * statements after it, the class it is declared in, the call it is an
     * argument of. PHP parses each source.
     *
     * @param list<string> $expected
     * @param list<string> $not      the words PHP refuses there
     */
    #[Test]
    #[DataProvider('provideSurroundings')]
    public function test_what_stands_beside_a_name_is_read_whatever_the_word(string $code, array $expected, array $not = []): void
    {
        foreach ($expected as $pattern) {
            $this->assertFalse(@preg_match($pattern, ''), 'Oracle: a pattern PCRE refuses.');
        }

        foreach (array_diff(self::WORDS, $not) as $word) {
            $source = str_replace('WORD', strtoupper($word), $code);
            $this->assertNotEmpty(token_get_all("<?php\n".$source, \TOKEN_PARSE), 'Oracle: a source PHP takes.');
            $this->assertSameReading($expected, $source);
        }
    }

    /**
     * @return iterable<string, array{code: string, expected: list<string>, not?: list<string>}>
     */
    public static function provideSurroundings(): iterable
    {
        $mark = 'use PHPRegex\Parser\Attribute\RegexPattern; ';

        yield 'a condition on a constant' => ['code' => 'if ($a === T::WORD) { $re = \'/one(/\'; preg_match($re, $s); }', 'expected' => ['/one(/']];
        yield 'a condition that ends on a constant' => ['code' => 'if (T::WORD and $a) { $re = \'/one(/\'; } else { $re = \'/two(/\'; } preg_match($re, $s);', 'expected' => ['/one(/', '/two(/']];
        yield 'a loop over a constant' => ['code' => 'foreach (T::WORD as $x) {} const RE = \'/one(/\'; preg_match(RE, $s);', 'expected' => ['/one(/']];
        yield 'a case of a switch' => ['code' => 'switch ($a) { case T::WORD: preg_match(\'/one(/\', $s); break; default: preg_match(\'/two(/\', $s); }', 'expected' => ['/one(/', '/two(/']];
        yield 'an arm of a match' => ['code' => '$re = match ($a) { T::WORD => \'/one(/\', default => \'/two(/\' }; preg_match($re, $s);', 'expected' => ['/one(/', '/two(/']];
        yield 'a statement of its own' => ['code' => 'T::WORD; const RE = \'/one(/\'; preg_match(RE, $s); preg_match(\'/two(/\', $s);', 'expected' => ['/one(/', '/two(/']];
        yield 'a version checked beside a constant' => ['code' => 'if (\PHP_VERSION_ID >= 80100 && T::WORD) { preg_match(\'/one(/\', $s); } else { preg_match(\'/two(/\', $s); }', 'expected' => ['/one(/', '/two(/']];
        yield 'the key of a map of patterns' => ['code' => 'final class T { const WORD = \'/one(/\'; } preg_replace_callback_array([T::WORD => fn ($m) => \'\', \'/two(/\' => fn ($m) => \'\'], $s);', 'expected' => ['/one(/', '/two(/'], 'not' => ['class']];
        yield 'a method declared' => ['code' => 'class T { const RE = \'/one(/\'; function WORD($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', 'expected' => ['/two(/', '/one(/']];
        yield 'a method declared, that returns a reference' => ['code' => 'class T { const RE = \'/one(/\'; static function &WORD($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', 'expected' => ['/two(/', '/one(/']];
        yield 'a method marked' => ['code' => $mark.'class T { static function WORD(#[RegexPattern] string $p) {} } T::WORD(\'/one(/\');', 'expected' => ['/one(/']];
        yield 'a case declared' => ['code' => 'enum T { case WORD; case Z; const RE = \'/one(/\'; function f($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', 'expected' => ['/two(/', '/one(/']];
        yield 'an argument of a call' => ['code' => 'f(1, WORD: $a); const RE = \'/one(/\'; preg_match(RE, $s); preg_match(WORD: 1, pattern: \'/two(/\', subject: $s);', 'expected' => ['/one(/', '/two(/']];
        yield 'an argument of an attribute' => ['code' => '#[A(WORD: 1)] function f($s) { $re = \'/one(/\'; preg_match($re, $s); }', 'expected' => ['/one(/']];
        yield 'an argument marked' => ['code' => $mark.'function f(#[RegexPattern] string $WORD, $z) {} f(WORD: \'/one(/\', z: 1); f(z: 1, WORD: \'/two(/\');', 'expected' => ['/one(/', '/two(/']];
        yield 'a method a trait gives' => ['code' => 'class T { use A { A::WORD as protected z; b as protected WORD; } const RE = \'/one(/\'; function f($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', 'expected' => ['/two(/', '/one(/']];
    }

    /**
     * A name does not end the file, open a class nor declare a function: a
     * constant and a pattern function another file declares below it are
     * read.
     *
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideWords')]
    public function test_what_another_file_declares_below_a_name_is_read(string $word, array $expected): void
    {
        $statements = ['if (T::WORD and $a) { }', 'foreach (T::WORD as $x) { }', 'if ($a === T::WORD) { }', 'T::WORD(1);', 'T::WORD;', '$a = T::WORD;', 'f(WORD: 1);'];
        $declares = "<?php\nnamespace App;\nuse PHPRegex\\Parser\\Attribute\\RegexPattern;\n".str_replace('WORD', $word, implode("\n", $statements))
            ."\nif (!function_exists('App\\grep')) {\n    function grep(#[RegexPattern] string \$p) {}\n}\nconst RE = '/one(/';\nfinal class P { const RE = '/two(/'; }\n";
        $this->assertNotEmpty(token_get_all($declares, \TOKEN_PARSE), 'Oracle: a source PHP takes.');
        foreach ($expected as $pattern) {
            $this->assertFalse(@preg_match($pattern, ''), 'Oracle: a pattern PCRE refuses.');
        }

        $this->assertSame(['App\grep#0$p'], PatternAttributeScanner::scan($declares));
        $project = $this->makeProject(['app/call.php' => "<?php\nnamespace App;\n\\preg_match(RE, \$s);\n\\preg_match(P::RE, \$s);\ngrep('/three(/');\n", 'lib/declares.php' => $declares]);
        foreach ([new PhpParserExtractionStrategy(), new TokenBasedExtractionStrategy()] as $strategy) {
            $found = (new PatternExtractor($strategy))->extract([$project.'/app'], declarationPaths: [$project.'/lib']);
            $this->assertSame($expected, self::patterns($found), $strategy::class);
        }
    }

    /**
     * @return iterable<string, array{word: string, expected: list<string>}>
     */
    public static function provideWords(): iterable
    {
        foreach (self::WORDS as $word) {
            yield $word => ['word' => strtoupper($word), 'expected' => ['/one(/', '/two(/', '/three(/']];
        }
    }

    /**
     * @param list<string> $expected
     */
    private function assertSameReading(array $expected, string $code): void
    {
        $file = $this->makeProject(['code.php' => "<?php\n".$code."\n"]).'/code.php';
        foreach ([new PhpParserExtractionStrategy(), new TokenBasedExtractionStrategy()] as $strategy) {
            $found = (new PatternExtractor($strategy))->extract([$file]);
            $this->assertEqualsCanonicalizing($expected, self::patterns($found), $strategy::class.' '.$code);
        }
    }

    /**
     * @param array<PatternOccurrence> $occurrences
     *
     * @return list<string>
     */
    private static function patterns(array $occurrences): array
    {
        return array_values(array_map(static fn (PatternOccurrence $occurrence): string => $occurrence->pattern, $occurrences));
    }
}
