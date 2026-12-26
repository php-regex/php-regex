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

use PHPRegex\Linter\Extraction\PhpTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The token helpers both token readers share: a string literal is read as
 * PHP itself reads it, and a name, an identifier, a bracket and the
 * significant tokens around an index as the tokenizer lays them out.
 */
final class PhpTokensTest extends TestCase
{
    /**
     * The words PHP reserves and still takes as the name of a member: those
     * the token readers look for are among them.
     */
    private const RESERVED_WORDS = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const', 'continue', 'declare', 'default',
        'die', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval',
        'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements', 'include',
        'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print', 'private',
        'protected', 'public', 'readonly', 'require', 'require_once', 'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use',
        'var', 'while', 'xor', 'yield', '__CLASS__', '__DIR__', '__FILE__', '__FUNCTION__', '__LINE__', '__METHOD__', '__NAMESPACE__', '__TRAIT__',
    ];

    /**
     * @return iterable<string, array{source: string}>
     */
    public static function provideStringLiterals(): iterable
    {
        yield 'single quotes' => ['source' => "'/a+/'"];
        yield 'single quotes, escaped quote and backslash' => ['source' => "'\\'\\\\\\d'"];
        yield 'single quotes, a lone backslash before a letter' => ['source' => "'\\n\\t'"];
        yield 'double quotes, simple escapes' => ['source' => '"\\n\\t\\r\\v\\e\\f\\\\\\$\\""'];
        yield 'double quotes, octal' => ['source' => '"\\0\\7\\101\\1234\\377"'];
        yield 'double quotes, hexadecimal' => ['source' => '"\\x41\\X41\\xf\\xFFF\\x\\xg"'];
        yield 'double quotes, unicode' => ['source' => '"\\u{41}\\u{7FF}\\u{FFFF}\\u{10FFFF}\\u{D800}\\u"'];
        yield 'double quotes, regex escapes kept' => ['source' => '"/\\d+\\.\\/\\w\\8\\9/"'];
        yield 'double quotes, a single quote inside' => ['source' => '"it\'s"'];
        yield 'binary prefix' => ['source' => "b'/a/'"];
        yield 'binary prefix, upper case, double quotes' => ['source' => 'B"/\\x41/"'];
        yield 'empty' => ['source' => '""'];
        yield 'raw bytes' => ['source' => "'\xC3\xA9\x00'"];
    }

    /**
     * Each literal is one T_CONSTANT_ENCAPSED_STRING whose value is the one
     * PHP evaluates it to.
     */
    #[Test]
    #[DataProvider('provideStringLiterals')]
    public function test_string_value_reads_a_literal_as_php_does(string $source): void
    {
        $tokens = token_get_all('<?php '.$source.';');
        $this->assertIsArray($tokens[1]);
        $this->assertSame(\T_CONSTANT_ENCAPSED_STRING, $tokens[1][0]);
        $this->assertSame($source, $tokens[1][1]);

        $this->assertSame(eval('return '.$source.';'), PhpTokens::stringValue($tokens[1][1]));
    }

    #[Test]
    public function test_string_value_reads_no_quoted_literal_as_empty(): void
    {
        $this->assertSame('', PhpTokens::stringValue('abc'));
        $this->assertSame('', PhpTokens::stringValue(''));
    }

    /**
     * A reserved word that names a constant, a method, an enum case, an
     * argument, a namespace or what a trait gives is a name, as PHP reads it
     * when it parses the source: the tokenizer alone says the keyword. PHP is
     * asked without the comments, which change nothing: it loses the name
     * before one.
     */
    #[Test]
    #[DataProvider('providePlacesOfAName')]
    public function test_a_reserved_word_used_as_a_name_is_a_name(string $source): void
    {
        foreach (self::RESERVED_WORDS as $word) {
            foreach ([$word, ucfirst($word), strtoupper($word)] as $written) {
                $code = "<?php\n".str_replace('WORD', $written, $source)."\n";

                $expected = token_get_all(str_replace(['/* a comment */', '// a comment', '# a comment'], '', $code), \TOKEN_PARSE);
                $tokens = PhpTokens::of($code);
                $this->assertSame(self::significant($expected), self::significant($tokens), $code);
                $this->assertSame(self::significant($expected), self::ofObjects(PhpTokens::significant($code)), $code);
                $this->assertSame($code, self::textOf($tokens));
            }
        }
    }

    /**
     * @return iterable<string, array{source: string}>
     */
    public static function providePlacesOfAName(): iterable
    {
        yield 'a constant read' => ['source' => '[T::WORD => 1, T :: WORD, T:: /* a comment */ WORD, static::WORD[0], $t::WORD . T::WORD]; foreach (T::WORD as $k => $v) {}'];
        yield 'a constant declared' => ['source' => 'class T { const WORD = 1; public const A = 1, WORD = [self::A], B /* a comment */ = 2; final const WORD /* a comment */ = 3; }'];
        yield 'a method called' => ['source' => "T::WORD(); \$t->WORD(1); \$t?->WORD(...); \$t-> /* a comment */ WORD(); \$t?-> // a comment\nWORD; T:: # a comment\nWORD(); [\$t, 1]; \"{\$t->WORD} \$t->WORD\";"];
        yield 'a method declared' => ['source' => 'abstract class T { function WORD() {} static function &WORD(array $a = []): static {} abstract protected function /* a comment */ & /* a comment */ WORD(); }'];
        yield 'an enum case' => ['source' => 'enum E { case WORD; case A; case /* a comment */ WORD /* a comment */ ; }'];
        yield 'an enum case with its value' => ['source' => "enum E: string { case WORD = 'a'; case B = 'b'; } E::WORD->value; E::WORD->name;"];
        yield 'an argument passed by its name' => ['source' => 'f(WORD: 1); f($a, WORD: [2], /* a comment */ WORD /* a comment */ : 3); new T(WORD: static fn (): array => []); #[A(WORD: 1)] function g() {}'];
        yield 'a method a trait gives' => ['source' => 'class T { use A { WORD as b; } use A, B { A::WORD insteadof B; b as list; A::a as protected WORD; WORD as private WORD; } }'];
        yield 'a namespace' => ['source' => "namespace WORD;\nconst A = 1;"];
        yield 'a namespace in braces' => ['source' => 'namespace WORD { const A = 1; } namespace { const B = 2; }'];
    }

    /**
     * A keyword in its own place stays one, and so does every other token.
     */
    #[Test]
    #[DataProvider('provideKeywordsInTheirPlace')]
    public function test_a_keyword_in_its_own_place_stays_one(string $source): void
    {
        $code = "<?php\n".$source."\n";
        $tokens = token_get_all($code);

        $this->assertSame(token_get_all($code, \TOKEN_PARSE), $tokens, 'Oracle: PHP reads each word as the keyword it is.');
        $this->assertSame($tokens, PhpTokens::of($code));
        $this->assertSame(self::significant($tokens), self::ofObjects(PhpTokens::significant($code)));
    }

    /**
     * @return iterable<string, array{source: string}>
     */
    public static function provideKeywordsInTheirPlace(): iterable
    {
        yield 'closures and arrow functions' => ['source' => '$f = static function &($a) use ($b): array { return [static fn & ($x) => $x, fn () => 1, function () {}]; };'];
        yield 'arrays and lists' => ['source' => 'foreach ($a as list($b, list($c))) {} foreach ($a as $k => list("a" => $b)) {} list($a, list(, $b)) = array(1, array(2, 3));'];
        yield 'matches and switches' => ['source' => '$a = match (true) { $b, $c => 1, default => 2 }; switch ($a) { case 1: case f(1, 2): break; case exit(1): default: continue; }'];
        yield 'the alternative syntax' => ['source' => 'if (a()): elseif ($b): else: endif; for (;;): endfor; while (f($a, $b)): endwhile; foreach ($a as $b): endforeach; switch ($a): default: endswitch; declare(ticks=1): enddeclare;'];
        yield 'what a trait gives under another visibility' => ['source' => 'class T { use A { a as protected; b as static; A::c as private d; } }'];
        yield 'values that are iterated' => ['source' => 'function f() { foreach (yield as $a) {} foreach (__LINE__ as $a) {} foreach (exit as $a) {} }'];
        yield 'what follows an ampersand' => ['source' => '$a & match ($b) { default => 1 }; $a & new B; $a & array(1); $a & static::C; f($a & fn () => 1, $b & clone $c);'];
        yield 'ternaries' => ['source' => 'f($a ? static fn () => 1 : array(1), $b ?: new class { }, $c ? exit : die);'];
        yield 'declarations' => ['source' => "namespace A;\nuse function B\\c;\nuse const B\\D as E;\nabstract class T extends U implements V { use W; const A = 1; public static ?self \$a = null; private readonly array \$b; final public static function f(?array \$x = null, callable \$y = new T()): static { static \$z = 1; global \$g; return new static(); } } interface I {} trait X {} enum E: int { case A = 1; }"];
        yield 'statements and operators' => ['source' => 'try { echo 1; print 2; throw new E(); } catch (E $e) {} finally { unset($a); } $a and $b or $c xor $d; $a instanceof static; clone $a; yield $b; yield from $c; include "a"; require_once "b"; isset($a) && empty($b); do { goto end; } while (0); end: exit;'];
    }

    /**
     * A text PHP refuses is read as far as it goes: an editor sends half a
     * line of code.
     */
    #[Test]
    public function test_a_text_php_refuses_gives_its_tokens(): void
    {
        foreach (['', 'const', 'T::', 'T::fn', 'function', 'function &', 'function list', 'fn:', 'f(fn', 'f(fn:', 'case fn', '= ;', ': as =', 'namespace', "'"] as $source) {
            $code = '<?php '.$source;

            $this->assertSame($code, self::textOf(PhpTokens::of($code)), $source);
            $this->assertSame(self::significant(PhpTokens::of($code)), self::ofObjects(PhpTokens::significant($code)), $source);
        }
    }

    #[Test]
    public function test_is_ignorable_holds_whitespace_and_comments_only(): void
    {
        $this->assertTrue(PhpTokens::isIgnorable([\T_WHITESPACE, ' ', 1]));
        $this->assertTrue(PhpTokens::isIgnorable([\T_COMMENT, '// x', 1]));
        $this->assertTrue(PhpTokens::isIgnorable([\T_DOC_COMMENT, '/** x */', 1]));
        $this->assertFalse(PhpTokens::isIgnorable([\T_STRING, 'foo', 1]));
        $this->assertFalse(PhpTokens::isIgnorable(' '));
    }

    #[Test]
    public function test_opens_nesting_holds_every_opening_bracket(): void
    {
        foreach (['(', '[', '{', [\T_CURLY_OPEN, '{', 1], [\T_DOLLAR_OPEN_CURLY_BRACES, '${', 1], [\T_ATTRIBUTE, '#[', 1]] as $token) {
            $this->assertTrue(PhpTokens::opensNesting($token));
        }

        foreach ([')', ']', '}', ',', [\T_STRING, 'foo', 1]] as $token) {
            $this->assertFalse(PhpTokens::opensNesting($token));
        }
    }

    #[Test]
    public function test_name_reads_every_spelling_of_a_name(): void
    {
        $this->assertSame('Foo', PhpTokens::name([\T_STRING, 'Foo', 1]));
        $this->assertSame('Foo\\Bar', PhpTokens::name([\T_NAME_QUALIFIED, 'Foo\\Bar', 1]));
        $this->assertSame('\\Foo', PhpTokens::name([\T_NAME_FULLY_QUALIFIED, '\\Foo', 1]));
        $this->assertSame('namespace\\Foo', PhpTokens::name([\T_NAME_RELATIVE, 'namespace\\Foo', 1]));
        $this->assertNull(PhpTokens::name([\T_MATCH, 'match', 1]));
        $this->assertNull(PhpTokens::name([\T_VARIABLE, '$a', 1]));
        $this->assertNull(PhpTokens::name('foo'));
    }

    #[Test]
    public function test_identifier_reads_reserved_words_and_rejects_the_rest(): void
    {
        $this->assertSame('match', PhpTokens::identifier([\T_MATCH, 'match', 1]));
        $this->assertSame('list', PhpTokens::identifier([\T_LIST, 'list', 1]));
        $this->assertSame('_x9', PhpTokens::identifier([\T_STRING, '_x9', 1]));
        $this->assertSame("caf\xC3\xA9", PhpTokens::identifier([\T_INLINE_HTML, "caf\xC3\xA9", 1]));
        $this->assertSame("\xC3\xA9", PhpTokens::identifier([\T_INLINE_HTML, "\xC3\xA9", 1]));
        $this->assertNull(PhpTokens::identifier([\T_VARIABLE, '$method', 1]));
        $this->assertNull(PhpTokens::identifier([\T_LNUMBER, '1', 1]));
        $this->assertNull(PhpTokens::identifier([\T_INLINE_HTML, 'a b', 1]));
        $this->assertNull(PhpTokens::identifier([\T_INLINE_HTML, '', 1]));
        $this->assertNull(PhpTokens::identifier('('));
    }

    /**
     * A token with no text is answered without a deprecation: PHP 8.5
     * deprecates ord() on a string that is not one byte, and the empty
     * token reaches it.
     */
    #[Test]
    public function test_a_token_with_no_text_raises_no_deprecation(): void
    {
        $captured = [];
        \set_error_handler(static function (int $errno, string $errstr) use (&$captured): bool {
            $captured[] = $errstr;

            return true;
        }, \E_DEPRECATED);

        try {
            PhpTokens::identifier([\T_INLINE_HTML, '', 1]);
        } finally {
            \restore_error_handler();
        }

        $this->assertSame([], $captured);
    }

    #[Test]
    public function test_is_object_or_static_operator_holds_the_three_operators(): void
    {
        $this->assertTrue(PhpTokens::isObjectOrStaticOperator([\T_OBJECT_OPERATOR, '->', 1]));
        $this->assertTrue(PhpTokens::isObjectOrStaticOperator([\T_NULLSAFE_OBJECT_OPERATOR, '?->', 1]));
        $this->assertTrue(PhpTokens::isObjectOrStaticOperator([\T_DOUBLE_COLON, '::', 1]));
        $this->assertFalse(PhpTokens::isObjectOrStaticOperator([\T_DOUBLE_ARROW, '=>', 1]));
        $this->assertFalse(PhpTokens::isObjectOrStaticOperator('.'));
    }

    #[Test]
    public function test_is_double_arrow_and_double_colon_hold_their_operator_only(): void
    {
        $this->assertTrue(PhpTokens::isDoubleArrow([\T_DOUBLE_ARROW, '=>', 1]));
        $this->assertTrue(PhpTokens::isDoubleArrow('=>'));
        $this->assertFalse(PhpTokens::isDoubleArrow([\T_DOUBLE_COLON, '::', 1]));
        $this->assertFalse(PhpTokens::isDoubleArrow('='));

        $this->assertTrue(PhpTokens::isDoubleColon([\T_DOUBLE_COLON, '::', 1]));
        $this->assertFalse(PhpTokens::isDoubleColon([\T_DOUBLE_ARROW, '=>', 1]));
        $this->assertFalse(PhpTokens::isDoubleColon('::'));
    }

    #[Test]
    public function test_next_and_previous_significant_skip_whitespace_and_comments(): void
    {
        $tokens = token_get_all("<?php a /* c */ b // d\n");
        // <?php , a, ' ', /* c */, ' ', b, ' ', // d
        $this->assertSame(1, PhpTokens::nextSignificant($tokens, 1, \count($tokens)));
        $this->assertSame(5, PhpTokens::nextSignificant($tokens, 2, \count($tokens)));
        $this->assertNull(PhpTokens::nextSignificant($tokens, 2, 5));
        $this->assertNull(PhpTokens::nextSignificant($tokens, 6, \count($tokens)));
        // A range a file cut short leaves open stops at the last token.
        $this->assertNull(PhpTokens::nextSignificant($tokens, 6, \PHP_INT_MAX));

        $this->assertSame(5, PhpTokens::previousSignificant($tokens, 7));
        $this->assertSame(5, PhpTokens::previousSignificant($tokens, 100));
        $this->assertSame(1, PhpTokens::previousSignificant($tokens, 4));
        $this->assertNull(PhpTokens::previousSignificant($tokens, 4, 2));
        $this->assertSame(0, PhpTokens::previousSignificant($tokens, 0));
        $this->assertNull(PhpTokens::previousSignificant($tokens, -1));

        // A character token is significant, whatever its text.
        $characters = [[\T_WHITESPACE, ' ', 1], '(', [\T_COMMENT, '#', 1], ' '];
        $this->assertSame(1, PhpTokens::nextSignificant($characters, 0, 4));
        $this->assertSame(3, PhpTokens::nextSignificant($characters, 2, 4));
        $this->assertSame(3, PhpTokens::previousSignificant($characters, 3));
        $this->assertSame(1, PhpTokens::previousSignificant($characters, 2));
    }

    #[Test]
    public function test_closers_pairs_each_bracket_and_leaves_an_open_one_out(): void
    {
        $tokens = token_get_all('<?php f([1], "{$a}", #[A] (2)); g(');
        $closers = PhpTokens::closers($tokens);

        foreach ($closers as $open => $close) {
            $this->assertTrue(PhpTokens::opensNesting($tokens[$open]));
            $this->assertContains($tokens[$close], [')', ']', '}']);
        }

        // f ( [ 1 ] , "{$a}" , #[A] ( 2 ) ) ; g ( : the last stays open.
        $this->assertSame([3 => 5, 9 => 11, 15 => 17, 19 => 21, 2 => 22], $closers);
        $this->assertSame([], PhpTokens::closers(token_get_all('<?php ) ] }')));
    }

    #[Test]
    public function test_offsets_are_the_byte_offset_of_each_token(): void
    {
        $content = "<?php\n\$a = 'é';";
        $tokens = token_get_all($content);
        $offsets = PhpTokens::offsets($tokens);

        $this->assertCount(\count($tokens), $offsets);
        foreach ($tokens as $index => $token) {
            $text = \is_array($token) ? $token[1] : $token;
            $this->assertSame($text, substr($content, $offsets[$index], \strlen($text)));
        }
        $this->assertSame([], PhpTokens::offsets([]));
    }

    #[Test]
    public function test_slice_lists_the_tokens_and_their_indexes(): void
    {
        $tokens = ['a', 'b', 'c', 'd'];

        $this->assertSame([['b', 'c'], [1, 2]], PhpTokens::slice($tokens, 1, 3));
        // An end past the last token stops there.
        $this->assertSame([['c', 'd'], [2, 3]], PhpTokens::slice($tokens, 2, 10));
        $this->assertSame([[], []], PhpTokens::slice($tokens, 2, 2));
        $this->assertSame([[], []], PhpTokens::slice($tokens, 3, 1));
    }

    /**
     * A bracket that ends a source stands where the token before it ends,
     * a comment of several lines here: each of the three newlines ends one.
     */
    #[Test]
    public function test_a_token_past_the_last_line_known_stands_where_the_token_before_it_ends(): void
    {
        foreach (["\n", "\r\n", "\r"] as $newline) {
            $source = '<?php f(/*'.$newline.$newline.'*/)';
            $tokens = token_get_all($source);
            $last = \count($tokens) - 1;

            $this->assertSame(')', $tokens[$last]);
            $this->assertSame(3, \PhpToken::tokenize($source)[$last]->line);
            $this->assertSame(3, PhpTokens::lineOf($tokens, $last), json_encode($newline, \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<array{int, string, int}|string>
     */
    private static function significant(array $tokens): array
    {
        return array_values(array_filter($tokens, static fn (array|string $token): bool => !PhpTokens::isIgnorable($token)));
    }

    /**
     * The tokens as token_get_all() gives them.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return list<array{int, string, int}|string>
     */
    private static function ofObjects(array $tokens): array
    {
        return array_map(static fn (\PhpToken $token): array|string => $token->id < 256 ? $token->text : [$token->id, $token->text, $token->line], $tokens);
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function textOf(array $tokens): string
    {
        return implode('', array_map(static fn (array|string $token): string => \is_array($token) ? $token[1] : $token, $tokens));
    }
}
