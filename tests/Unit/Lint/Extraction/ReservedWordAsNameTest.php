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
     * @return iterable<string, array{0: string, 1: string, 2?: list<string>}>
     */
    public static function provideValues(): iterable
    {
        $constant = "final class T { const WORD = 'k'; }";
        $pattern = "final class T { const WORD = '/one(/'; }";
        $method = 'final class T { static function WORD($a = null) { return "k"; } function __get($name) { return "k"; } }';
        $enum = "enum T: string { case WORD = 'k'; case Z = '/other(/'; }";
        $argument = 'final class T { static function call($a = 1, $WORD = 2) { return "k"; } }';

        // PHP keeps T::class for the name of the class.
        yield 'a constant, the key of a list' => [$constant, "[T::WORD => '/one(/', 'z' => '/two(/']", ['class']];
        yield 'a constant, joined to the key of a list' => [$constant, "['a'.T::WORD => '/one(/', T::WORD.'z' => '/two(/']", ['class']];
        yield 'a constant, after a comment' => [$constant, "array(T:: /* a comment */ WORD => '/one(/')", ['class']];
        yield 'a constant, an item of a list' => [$pattern, "['a' => T::WORD, 'z' => '/two(/']", ['class']];
        yield 'a constant, joined to a pattern' => ["final class T { const WORD = '/one'; }", "T::WORD.'(/'", ['class']];
        yield 'a constant, the pattern' => [$pattern, 'T::WORD', ['class']];
        yield 'a constant, a list' => ["final class T { const WORD = ['/one(/', '/two(/']; }", 'T::WORD', ['class']];
        yield 'a constant among others' => ["final class T { const A = '/one(/', WORD = '/two(/', Z = '/three(/'; }", '[T::A, T::WORD, T::Z]', ['class']];
        yield 'a method, the key of a list' => [$method, "[T::WORD() => '/one(/', 'z' => '/two(/']"];
        yield 'a method of an object, after a comment' => [$method, "[(new T())-> /* a comment */ WORD() => '/one(/', 'z' => '/two(/']"];
        yield 'a property of an object, after a comment' => [$method, "[(new T())?-> /* a comment */ WORD => '/one(/', 'z' => '/two(/']"];
        yield 'a case of an enum, the key of a list' => [$enum, "[T::WORD->value => '/one(/', T::WORD->name.'z' => '/two(/']", ['class']];
        yield 'a case of an enum, the pattern' => ["enum T: string { case WORD = '/one(/'; case Z = '/other(/'; }", 'T::WORD->value', ['class']];
        yield 'an argument, in the key of a list' => [$argument, "[T::call(WORD: 3) => '/one(/', T::call(1, WORD: 3).'z' => '/two(/']"];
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
     * @return iterable<string, array{0: string, 1: list<string>, 2?: list<string>}>
     */
    public static function provideSurroundings(): iterable
    {
        $mark = 'use PHPRegex\Parser\Attribute\RegexPattern; ';

        yield 'a condition on a constant' => ['if ($a === T::WORD) { $re = \'/one(/\'; preg_match($re, $s); }', ['/one(/']];
        yield 'a condition that ends on a constant' => ['if (T::WORD and $a) { $re = \'/one(/\'; } else { $re = \'/two(/\'; } preg_match($re, $s);', ['/one(/', '/two(/']];
        yield 'a loop over a constant' => ['foreach (T::WORD as $x) {} const RE = \'/one(/\'; preg_match(RE, $s);', ['/one(/']];
        yield 'a case of a switch' => ['switch ($a) { case T::WORD: preg_match(\'/one(/\', $s); break; default: preg_match(\'/two(/\', $s); }', ['/one(/', '/two(/']];
        yield 'an arm of a match' => ['$re = match ($a) { T::WORD => \'/one(/\', default => \'/two(/\' }; preg_match($re, $s);', ['/one(/', '/two(/']];
        yield 'a statement of its own' => ['T::WORD; const RE = \'/one(/\'; preg_match(RE, $s); preg_match(\'/two(/\', $s);', ['/one(/', '/two(/']];
        yield 'a version checked beside a constant' => ['if (\PHP_VERSION_ID >= 80100 && T::WORD) { preg_match(\'/one(/\', $s); } else { preg_match(\'/two(/\', $s); }', ['/one(/', '/two(/']];
        yield 'the key of a map of patterns' => ['final class T { const WORD = \'/one(/\'; } preg_replace_callback_array([T::WORD => fn ($m) => \'\', \'/two(/\' => fn ($m) => \'\'], $s);', ['/one(/', '/two(/'], ['class']];
        yield 'a method declared' => ['class T { const RE = \'/one(/\'; function WORD($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', ['/two(/', '/one(/']];
        yield 'a method declared, that returns a reference' => ['class T { const RE = \'/one(/\'; static function &WORD($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', ['/two(/', '/one(/']];
        yield 'a method marked' => [$mark.'class T { static function WORD(#[RegexPattern] string $p) {} } T::WORD(\'/one(/\');', ['/one(/']];
        yield 'a case declared' => ['enum T { case WORD; case Z; const RE = \'/one(/\'; function f($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', ['/two(/', '/one(/']];
        yield 'an argument of a call' => ['f(1, WORD: $a); const RE = \'/one(/\'; preg_match(RE, $s); preg_match(WORD: 1, pattern: \'/two(/\', subject: $s);', ['/one(/', '/two(/']];
        yield 'an argument of an attribute' => ['#[A(WORD: 1)] function f($s) { $re = \'/one(/\'; preg_match($re, $s); }', ['/one(/']];
        yield 'an argument marked' => [$mark.'function f(#[RegexPattern] string $WORD, $z) {} f(WORD: \'/one(/\', z: 1); f(z: 1, WORD: \'/two(/\');', ['/one(/', '/two(/']];
        yield 'a method a trait gives' => ['class T { use A { A::WORD as protected z; b as protected WORD; } const RE = \'/one(/\'; function f($s) { $re = \'/two(/\'; preg_match($re, $s); preg_match(self::RE, $s); } }', ['/two(/', '/one(/']];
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
