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

use PHPRegex\Linter\Extraction\InFileValueResolver;
use PHPRegex\Linter\Extraction\PatternFunction;
use PHPRegex\Linter\Extraction\QuotedTexts;
use PHPRegex\Linter\Extraction\ValueExpr;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Tests\Support\ExtractsWithBothStrategies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A preg_quote() call that leaves the delimiter of the pattern it stands
 * in as it is: read where the call is written, with that delimiter, by
 * both strategies. PHP escapes the characters of its own list and the
 * delimiter it is given: "/" is on no list, and "#" is.
 */
final class QuotedTextDelimiterTest extends TestCase
{
    use ExtractsWithBothStrategies;

    /**
     * Every ASCII character PHP takes as a delimiter that opens and closes
     * a pattern alike, the control characters included, and what
     * preg_quote() makes of it on its own.
     */
    #[Test]
    public function test_the_delimiters_reported_are_those_php_leaves(): void
    {
        $left = [];
        for ($byte = 0; $byte <= 0x7F; $byte++) {
            $delimiter = \chr($byte);
            if (1 !== @preg_match($delimiter.'a'.$delimiter, 'a')) {
                continue;
            }

            // A text holding the delimiter, quoted without it, ends the
            // pattern early where PHP leaves the character as it is.
            $breaks = false === @preg_match($delimiter.preg_quote('a'.$delimiter.'b').$delimiter, '');
            $this->assertSame($breaks, preg_quote($delimiter) === $delimiter, 'What preg_quote() leaves breaks the pattern, and nothing else does.');
            $this->assertSame(1, @preg_match($delimiter.preg_quote('a'.$delimiter.'b', $delimiter).$delimiter, 'a'.$delimiter.'b'));

            $literal = var_export($delimiter, true);
            $facts = $this->callFactsReadByBoth('<?php function f($q, $s) { return preg_match('.$literal.' . preg_quote($q) . '.$literal.', $s); }');
            $this->assertSame($breaks ? [$delimiter] : [], array_column($facts, 'delimiter'), \sprintf('Around "%s".', $delimiter));
            $left[] = $breaks ? $delimiter : null;
        }

        $controls = array_map(\chr(...), [...range(0x01, 0x08), ...range(0x0E, 0x1F)]);
        $this->assertSame([...$controls, '"', '%', '&', "'", ',', '/', ';', '@', '_', '`', '~', "\x7F"], array_values(array_filter($left, \is_string(...))));
    }

    /**
     * @return iterable<string, array{code: string, calls: list<string>}>
     */
    public static function provideCallsThatLeaveTheDelimiter(): iterable
    {
        yield 'a call in the argument' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/i\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'white space before the delimiter' => ['code' => '<?php function f($q, $s) { return preg_match("\\n /" . preg_quote($q) . \'/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a fully qualified name, in a namespace' => ['code' => '<?php namespace App; function f($q, $s) { return preg_match(\'/\' . \\preg_quote($q) . \'/\', $s); }', 'calls' => ['\\preg_quote($q)']];
        yield 'a name of the namespace nobody declares' => ['code' => '<?php namespace App; function f($q, $s) { return preg_match(\'/\' . PREG_quote( $q ) . \'/\', $s); }', 'calls' => ['PREG_quote( $q )']];
        yield 'a named argument' => ['code' => '<?php function f($s) { return preg_match(\'/\' . preg_quote(str: \'a/b\') . \'/\', $s); }', 'calls' => ['preg_quote(str: \'a/b\')']];
        yield 'another delimiter' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote($q, \'#\') . \'/\', $s); }', 'calls' => ['preg_quote($q, \'#\')']];
        yield 'an empty delimiter' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote($q, \'\') . \'/\', $s); }', 'calls' => ['preg_quote($q, \'\')']];
        yield 'null as the delimiter' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote($q, null) . \'/\', $s); }', 'calls' => ['preg_quote($q, null)']];
        yield 'a pattern held by a variable' => ['code' => '<?php function f($q, $s) { $re = \'~\' . preg_quote($q) . \'~\'; return preg_match($re, $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a quoted text held by a variable' => ['code' => '<?php function f($q, $s) { $word = preg_quote($q); return preg_match("/\\b$word\\b/", $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a format' => ['code' => '<?php function f($q, $s) { return preg_match(sprintf(\'/^%s$/\', preg_quote($q)), $s); }', 'calls' => ['preg_quote($q)']];
        yield 'an item of an array' => ['code' => '<?php function f($a, $b, $s) { return preg_replace([\'/\' . preg_quote($a) . \'/\', \'#\' . preg_quote($b) . \'#\'], \'\', $s); }', 'calls' => ['preg_quote($a)']];
        yield 'beside a part that is not quoted' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . PREFIX . preg_quote($q) . \'/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'each of two calls' => ['code' => '<?php function f($a, $b, $s) { return preg_match(\'/\' . preg_quote($a) . \':\' . preg_quote($b) . \'/\', $s); }', 'calls' => ['preg_quote($a)', 'preg_quote($b)']];
        yield 'the one of two calls that lacks it' => ['code' => '<?php function f($a, $b, $s) { return preg_match(\'/\' . preg_quote($a, \'/\') . \':\' . preg_quote($b) . \'/\', $s); }', 'calls' => ['preg_quote($b)']];
        yield 'an escaped delimiter before the call' => ['code' => '<?php function f($q, $s) { return preg_match(\'/a\\/\' . preg_quote($q) . \'/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a delimiter held by a constant' => ['code' => '<?php const D = \'/\'; function f($q, $s) { return preg_match(D . preg_quote($q) . D, $s); }', 'calls' => ['preg_quote($q)']];
        yield 'one text in two patterns, one delimiter named' => ['code' => '<?php function f($q, $s) { $word = preg_quote($q, \'~\'); return preg_match("~$word~", $s) || preg_match("/$word/", $s); }', 'calls' => ['preg_quote($q, \'~\')']];
    }

    /**
     * What can be anything, and what holds the delimiter: whoever calls the
     * code or the request gives it, and the code says nothing more of it,
     * or writes the delimiter in it.
     *
     * @return iterable<string, array{code: string, calls: list<string>}>
     */
    public static function provideTextsThatMayHoldTheDelimiter(): iterable
    {
        yield 'a parameter with no type' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a parameter the path of a route leaves out' => ['code' => '<?php class A { #[Route("/blog/{slug}")] public function f(#[MapQueryParameter] string $q, #[A, \\B\\C] $r, $s) { return preg_match("/" . preg_quote($q) . preg_quote($r) . "/", $s . "{q}"); } }', 'calls' => ['preg_quote($q)', 'preg_quote($r)']];
        yield 'an item of the request under a key the code does not write, another array read' => ['code' => '<?php function f($k, $s) { return ctype_alnum($_POST["q"]) && preg_match("/" . preg_quote($_GET[$k]) . preg_quote($_GET["q"]) . "/", $s); }', 'calls' => ['preg_quote($_GET[$k])', 'preg_quote($_GET["q"])']];
        yield 'an item of the request under a number, another read' => ['code' => '<?php preg_match("/" . preg_quote($_GET[0]) . "/", $s . $_GET["z"] . $_GET[1]);', 'calls' => ['preg_quote($_GET[0])']];
        yield 'a parameter beside members and classes named as functions that read it' => ['code' => '<?php class A { function f($q, $s) { if ($this->compact || $s?->func_get_args() || Html::compact($s) || Style::COMPACT || Loader::include($s) || new Compact($s) || g(compact: true)) { return 1; } return preg_match("/" . preg_quote($q) . "/", $s); } }', 'calls' => ['preg_quote($q)']];
        yield 'a parameter the page before the code names in braces' => ['code' => '<script>var o = {q: 1};</script><?php function f($q, $s) { return preg_match("/" . preg_quote($q) . "/", $s); } ?><p>{{r}}</p><?php function g($r, $s) { return preg_match("/" . preg_quote($r) . "/", $s); }', 'calls' => ['preg_quote($q)', 'preg_quote($r)']];
        yield 'a parameter whose attributes are given nothing' => ['code' => '<?php function f(#[\\SensitiveParameter()] string $q, #[A( ), B] $r, $s) { return preg_match("/" . preg_quote($q) . preg_quote($r) . "/", $s); }', 'calls' => ['preg_quote($q)', 'preg_quote($r)']];
        yield 'a string' => ['code' => '<?php function f(string $q, string $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a string or null' => ['code' => '<?php function f(?string $q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g(string|null $q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function h(null|string $q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }', 'calls' => ['preg_quote($q)', 'preg_quote($q)', 'preg_quote($q)']];
        yield 'a parameter of a method' => ['code' => '<?php abstract class A { /** @param string $q */ #[Pure] final protected static function f(#[\\SensitiveParameter] string $q, $s): bool { return 1 === preg_match(\'/\' . preg_quote($q) . \'/\', $s); } }', 'calls' => ['preg_quote($q)']];
        yield 'a documented string' => ['code' => '<?php /**
 * @param string      $q what is looked for
 * @param string|null $r see {@see g()}
 * @param int $s
 */
function f($q, $r, $s) { return preg_match(\'/^\' . preg_quote($q) . preg_quote($r) . \'$/\', $s); }', 'calls' => ['preg_quote($q)', 'preg_quote($r)']];
        yield 'in several calls, each quoting it' => ['code' => '<?php function f(string $q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s) || preg_match(\'~\' . \\preg_quote( $q , \'~\') . \'~\', $s) || preg_match(\'#\' . preg_quote($q) . \'#\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'in an arrow function' => ['code' => '<?php function f($q, $s) { return array_filter($s, fn ($line) => preg_match(\'/\' . preg_quote($q) . \'/\', $line)); }', 'calls' => ['preg_quote($q)']];
        yield 'one variable of several functions' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } class A { function g($s) { $q = explode(\'/\', $s)[0]; return $q; } }', 'calls' => ['preg_quote($q)']];
        yield 'an item of the request' => ['code' => '<?php preg_match(\'/\' . preg_quote($_GET[\'q\']) . \'/\', $s); preg_match(\'/\' . preg_quote($_POST[\'a\']) . \'/\', $s); preg_match(\'/\' . preg_quote($_COOKIE["c"]) . \'/\', $s); function f($k, $s) { return preg_match(\'/\' . preg_quote($_REQUEST[$k]) . \'/\', $s); }', 'calls' => ['preg_quote($_GET[\'q\'])', 'preg_quote($_POST[\'a\'])', 'preg_quote($_COOKIE["c"])', 'preg_quote($_REQUEST[$k])']];
        yield 'a parameter given by its name or in parentheses' => ['code' => '<?php function f($q, $r, $t, $s) { return preg_match(\'/\' . preg_quote(str: $q) . preg_quote(($r)) . preg_quote(delimiter: \'#\', str: (( $t ))) . \'/\', $s) + preg_match(\'~\' . preg_quote(($q), \'~\') . preg_quote(str: $r, delimiter: \'~\') . \'~\', $s); }', 'calls' => ['preg_quote(str: $q)', 'preg_quote(($r))', 'preg_quote(delimiter: \'#\', str: (( $t )))']];
        yield 'an item of the request given by its name or in parentheses' => ['code' => '<?php preg_match(\'/\' . preg_quote(str: $_GET[\'q\']) . preg_quote(($_GET[\'r\']), \'#\') . \'/\', $s);', 'calls' => ['preg_quote(str: $_GET[\'q\'])', 'preg_quote(($_GET[\'r\']), \'#\')']];
        yield 'an item of the request, others read beside it' => ['code' => '<?php function f($s) { $page = (int) $_GET[\'page\']; return preg_match(\'/\' . preg_quote($_GET[\'q\']) . \'/\', $s, $m, 0, $page + $_POST[\'q\']) + preg_match(\'~\' . preg_quote($_GET["q"], \'~\') . \'~\', $s); }', 'calls' => ['preg_quote($_GET[\'q\'])']];
        yield 'an item of the request another function reads too' => ['code' => '<?php function f($s) { return preg_match(\'/\' . preg_quote($_GET[\'q\']) . \'/\', $s); } $q = trim($_GET[\'q\']); class A { /** @see $_GET */ function g() { return ctype_alnum($_GET[\'q\']); } }', 'calls' => ['preg_quote($_GET[\'q\'])']];
        yield 'a parameter a function inside names too' => ['code' => '<?php function f($q, $s) { function g($q) { return trim($q); } return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a parameter of a function inside' => ['code' => '<?php function f($q, $s) { $q = trim($q); function g($q, $s) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } return $q; }', 'calls' => ['preg_quote($q)']];
        yield 'a documented string before one whose values are listed' => ['code' => '<?php
/**
 * @param string $q what is looked for,
 *                  in full
 * @param string $r the mode,
 *                  one of \'a\' or \'b\'
 */
function f($q, $r, $s) { return preg_match(\'/\' . preg_quote($q) . preg_quote($r) . \'/\', $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a text that holds the delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote(\'a/b\') . \'/\', $s);', 'calls' => ['preg_quote(\'a/b\')']];
        yield 'a constant that holds the delimiter' => ['code' => '<?php final class A { private const PATH = \'a/b\'; function f($s) { return preg_match(\'/\' . preg_quote(self::PATH) . \'/\', $s); } }', 'calls' => ['preg_quote(self::PATH)']];
        yield 'a text that ends with the delimiter' => ['code' => '<?php preg_match(\'/^\' . preg_quote($dir . \'/\') . \'/\', $s);', 'calls' => ['preg_quote($dir . \'/\')']];
        yield 'one of several texts that holds the delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote($c ? \',\' : \'/\') . \'/\', $s);', 'calls' => ['preg_quote($c ? \',\' : \'/\')']];
    }

    /**
     * @param list<string> $calls
     */
    #[Test]
    #[DataProvider('provideCallsThatLeaveTheDelimiter')]
    #[DataProvider('provideTextsThatMayHoldTheDelimiter')]
    public function test_the_call_is_read_where_it_is_written(string $code, array $calls): void
    {
        $facts = $this->callFactsReadByBoth($code);

        $this->assertSame($calls, array_column($facts, 'expression'));
        foreach ($facts as $fact) {
            $this->assertSame('quoting', $fact['kind']);
            $this->assertSame('preg_quote()', $fact['source']);
        }
    }

    #[Test]
    public function test_the_place_is_that_of_the_call(): void
    {
        $code = "<?php\n\nfunction f(\$q, \$s) { return preg_match(\n    '/^'\n        . preg_quote(\$q)\n        . '$/',\n    \$s,\n); }\n";

        $this->assertSame([[
            'kind' => 'quoting',
            'expression' => 'preg_quote($q)',
            'line' => 5,
            'column' => 11,
            'offset' => strpos($code, 'preg_quote'),
            'source' => 'preg_quote()',
            'delimiter' => '/',
            'patterns' => [],
            'replacement' => '',
        ]], $this->callFactsReadByBoth($code));
    }

    /**
     * Each with the patterns PHP makes of its calls for a text that holds
     * the delimiter, and that text.
     *
     * @return iterable<string, array{code: string, patterns: non-empty-list<array{string, string}>}>
     */
    public static function provideCallsThatAreRight(): iterable
    {
        yield 'the delimiter given' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote($q, \'/\') . \'/\', $s); }', 'patterns' => [['/'.preg_quote('a/b', '/').'/', 'a/b']]];
        yield 'the delimiter given by name' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote($q, delimiter: \'/\') . \'/\', $s) + preg_match(\'/\' . preg_quote(delimiter: \'/\', str: $q) . \'/\', $s); }', 'patterns' => [['/'.preg_quote('a/b', delimiter: '/').'/', 'a/b'], ['/'.preg_quote(delimiter: '/', str: 'a/b').'/', 'a/b']]];
        yield 'the first character of what is given' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote($q, \'/x\') . \'/\', $s); }', 'patterns' => [['/'.preg_quote('a/b', '/x').'/', 'a/b']]];
        yield 'the delimiter given another way' => ['code' => '<?php const D = \'/\'; function f($q, $s) { return preg_match(\'/\' . preg_quote($q, "\\x2f") . preg_quote($q, (\'/\')) . preg_quote($q, \'/\' ?? null) . preg_quote($q, D) . \'/\', $s); }', 'patterns' => [['/'.preg_quote('a/b', "\x2f").'/', 'a/b']]];
        yield 'a delimiter PHP escapes by itself' => ['code' => '<?php function f($q, $s) { return preg_match(\'#\' . preg_quote($q) . \'#\', $s); }', 'patterns' => [['#'.preg_quote('a#b').'#', 'a#b']]];
        yield 'brackets' => ['code' => '<?php function f($q, $s) { return preg_match(\'{\' . preg_quote($q) . \'}\', $s) + preg_match(\'<\' . preg_quote($q) . \'>\', $s) + preg_match(\'(\' . preg_quote($q) . \')\', $s); }', 'patterns' => [['{'.preg_quote('a}b').'}', 'a}b'], ['<'.preg_quote('a>b').'>', 'a>b'], ['('.preg_quote('a)b').')', 'a)b']]];
        yield 'a function of the namespace' => ['code' => '<?php namespace App; function preg_quote($s) { return \\preg_quote($s, \'/\'); } function f($q, $s) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }', 'patterns' => [['/'.preg_quote('a/b', '/').'/', 'a/b']]];
        yield 'the delimiter escaped after the call' => ['code' => '<?php function f($q, $s) { $e = preg_quote($q); $e = str_replace(\'/\', \'\\/\', $e); return preg_match(\'/\' . $e . \'/\', $s) + preg_match(\'/\' . str_replace(\'/\', \'\\/\', preg_quote($q)) . \'/\', $s) + preg_match(\'/\' . addcslashes(preg_quote($q), \'/\') . \'/\', $s) + preg_match(\'/\' . strtr(preg_quote($q), [\'/\' => \'\\/\']) . \'/\', $s); }', 'patterns' => [['/'.str_replace('/', '\\/', preg_quote('a/b')).'/', 'a/b'], ['/'.addcslashes(preg_quote('a/b'), '/').'/', 'a/b'], ['/'.strtr(preg_quote('a/b'), ['/' => '\\/']).'/', 'a/b']]];
    }

    /**
     * What stands before preg_quote('/') in a pattern: as the code writes
     * it, and the text it is.
     *
     * @return iterable<string, array{written: string, before: string, reported: bool}>
     */
    public static function provideTextsBeforeTheCall(): iterable
    {
        yield 'one backslash' => ['written' => "'/\\\\'", 'before' => '/\\', 'reported' => false];
        yield 'two backslashes' => ['written' => "'/\\\\\\\\'", 'before' => '/\\\\', 'reported' => true];
        yield 'three backslashes' => ['written' => "'/\\\\\\\\\\\\'", 'before' => '/\\\\\\', 'reported' => false];
        yield 'a backslash after an escaped delimiter' => ['written' => "'/a\\/\\\\'", 'before' => '/a\\/\\', 'reported' => false];
        yield 'a backslash joined to another' => ['written' => "'/a\\\\' . '\\\\'", 'before' => '/a\\\\', 'reported' => true];
        yield 'a backslash, then an empty quoted text' => ['written' => "'/\\\\' . preg_quote('')", 'before' => '/\\', 'reported' => false];
        yield 'a backslash, then a quoted backslash' => ['written' => "'/\\\\' . preg_quote('\\\\')", 'before' => '/\\\\\\', 'reported' => false];
        yield 'a backslash, then an empty text the code does not know' => ['written' => "'/\\\\' . trim(' ')", 'before' => '/\\', 'reported' => false];
        yield 'a backslash, then two empty texts' => ['written' => "'/\\\\' . preg_quote('') . trim(' ')", 'before' => '/\\', 'reported' => false];
        yield 'a backslash before a quoted letter, then another' => ['written' => "'/\\\\' . preg_quote('b') . '\\\\'", 'before' => '/\\b\\', 'reported' => false];
        yield 'a backslash, then a letter' => ['written' => "'/\\\\' . preg_quote('') . 'b'", 'before' => '/\\b', 'reported' => true];
        yield 'a backslash, then an escaped letter' => ['written' => "'/\\\\' . preg_quote('b') . '\\\\b'", 'before' => '/\\b\\b', 'reported' => true];
        yield 'a quoted backslash' => ['written' => "'/' . preg_quote('\\\\')", 'before' => '/\\\\', 'reported' => true];
        yield 'a backslash in a format' => ['written' => "sprintf('/\\\\%s', '')", 'before' => '/\\', 'reported' => false];
    }

    /**
     * A backslash before the call escapes the first character of the text:
     * the delimiter there does not end the pattern, and given to the call
     * it would, after two backslashes.
     */
    #[Test]
    #[DataProvider('provideTextsBeforeTheCall')]
    public function test_a_text_after_a_backslash_does_not_end_the_pattern(string $written, string $before, bool $reported): void
    {
        $this->assertSame($reported ? false : 1, @preg_match($before.preg_quote('/').'/', 'a// b/ a\\/'));
        $this->assertSame($reported ? 1 : false, @preg_match($before.preg_quote('/', '/').'/', 'a// b/ a\\/'));

        $facts = $this->callFactsReadByBoth('<?php preg_match('.$written.' . preg_quote(\'/\') . \'/\', $s);');
        $this->assertSame($reported ? ['preg_quote(\'/\')'] : [], array_column($facts, 'expression'));
    }

    /**
     * The first character of a text known at run time only may be the
     * delimiter, which the backslash escapes, and naming it would then end
     * the pattern.
     */
    #[Test]
    public function test_a_text_known_at_run_time_only_is_left_alone_after_a_backslash(): void
    {
        $read = static fn (string $pattern): int|false => @preg_match(self::made($pattern), '/ a/b');
        $this->assertSame([1, false], [$read("'/\\\\' . preg_quote('/') . '/'"), $read("'/\\\\' . preg_quote('/', '/') . '/'")]);
        $this->assertSame([false, 1], [$read("'/' . preg_quote('/') . '/'"), $read("'/' . preg_quote('/', '/') . '/'")]);

        $facts = fn (string $before): array => array_column($this->callFactsReadByBoth('<?php function f(string $text) { return preg_match('.$before.' . preg_quote($text) . \'/\', "/"); }'), 'expression');
        $this->assertSame([], $facts("'/\\\\'"));
        $this->assertSame(['preg_quote($text)'], $facts("'/'"));
    }

    /**
     * @return iterable<string, array{head: string, pattern: string, reported: list<string>}>
     */
    public static function provideTextsWrittenAfterABackslash(): iterable
    {
        yield 'a delimiter after a letter' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'b/c\') . \'/\'', 'reported' => ['preg_quote(\'b/c\')']];
        yield 'a delimiter after a dot' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'./\') . \'/\'', 'reported' => ['preg_quote(\'./\')']];
        yield 'a delimiter in the next text' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'b\') . preg_quote(\'/\') . \'/\'', 'reported' => ['preg_quote(\'/\')']];
        yield 'a delimiter after a backslash of the text' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'\\\\/\') . \'/\'', 'reported' => []];
        yield 'a delimiter alone' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'/\') . \'/\'', 'reported' => []];
        yield 'no delimiter' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'b\') . \'/\'', 'reported' => []];
        yield 'a text a constant holds' => ['head' => 'const TEXT = \'b/c\';', 'pattern' => '\'/\\\\\' . preg_quote(TEXT) . \'/\'', 'reported' => ['preg_quote(TEXT)']];
        yield 'a delimiter a constant holds' => ['head' => 'const TEXT = \'/\';', 'pattern' => '\'/\\\\\' . preg_quote(TEXT) . \'/\'', 'reported' => []];
        yield 'a delimiter named, then one that is not' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'a/b\', \'/\') . preg_quote(\'/\') . \'/\'', 'reported' => ['preg_quote(\'/\')']];
        yield 'another delimiter named' => ['head' => '', 'pattern' => '\'/\\\\\' . preg_quote(\'#/\', \'#\') . \'/\'', 'reported' => ['preg_quote(\'#/\', \'#\')']];
    }

    /**
     * The backslash escapes the first character of what preg_quote() writes,
     * and that one only: a delimiter further in the text ends the pattern.
     *
     * @param list<string> $reported
     */
    #[Test]
    #[DataProvider('provideTextsWrittenAfterABackslash')]
    public function test_a_backslash_escapes_one_character_of_a_text_the_code_writes(string $head, string $pattern, array $reported): void
    {
        $this->assertSame([] === $reported, false !== @preg_match(self::made($pattern, $head), ''));
        foreach ($reported as $call) {
            $named = 1 === substr_count($call, '\'#\'') ? str_replace('\'#\'', '\'/\'', $call) : substr($call, 0, -1).', \'/\')';
            $this->assertNotFalse(@preg_match(self::made(str_replace($call, $named, $pattern), $head), ''));
        }

        $facts = $this->callFactsReadByBoth('<?php '.$head.' preg_match('.$pattern.', $s);');
        $this->assertSame($reported, array_column($facts, 'expression'));
    }

    /**
     * PHP refuses the pattern with the delimiter named or not: what is
     * wrong is the backslash, and naming the delimiter is no help.
     */
    #[Test]
    public function test_a_text_that_names_the_delimiter_in_vain_is_left_alone(): void
    {
        foreach (['', ', \'/\''] as $delimiter) {
            $this->assertFalse(@preg_match(self::made('\'/\\\\\' . preg_quote(\'/b/\''.$delimiter.') . \'/\''), ''));
        }

        $this->assertSame([], $this->callFactsReadByBoth('<?php preg_match(\'/\\\\\' . preg_quote(\'/b/\') . \'/\', $s);'));
    }

    /**
     * Every pattern made of one to three of these parts between two
     * slashes, judged by PHP: no call of one it takes is reported, and one
     * is of each it refuses, and takes once every call names the delimiter.
     * Naming it in the calls reported is enough.
     */
    #[Test]
    public function test_the_texts_the_code_writes_are_read_as_php_quotes_them(): void
    {
        $parts = ['\'\\\\\'', '\'a\'', '\'\\\\/\'', 'preg_quote(\'/\')', 'preg_quote(\'b\')', 'preg_quote(\'\')', 'preg_quote(\'\\\\\')', 'preg_quote(\'./\')', 'preg_quote(\'/\', \'/\')'];
        $patterns = $made = [''];
        for ($length = 1; $length <= 3; $length++) {
            $made = array_merge(...array_map(static fn (string $start): array => array_map(static fn (string $part): string => $start.' . '.$part, $parts), $made));
            $patterns = [...$patterns, ...$made];
        }

        $takes = static fn (string $pattern): bool => false !== @preg_match(self::made($pattern), '');
        $code = "<?php\n";
        $repairs = [];
        foreach ($patterns as $rank => $middle) {
            $pattern = $patterns[$rank] = '\'/\''.$middle.' . \'/\'';
            $code .= 'preg_match('.$pattern.", \$s);\n";
            $repairs[] = $takes($pattern) ? false : ($takes((string) preg_replace('~(preg_quote\(\'[^\']*\')\)~', '$1, \'/\')', $pattern)) ? true : null);
        }
        $this->assertGreaterThan(50, \count(array_keys($repairs, true, true)));

        $named = $code;
        $reported = [];
        foreach (array_reverse($this->callFactsReadByBoth($code)) as $fact) {
            $this->assertNotNull($fact['offset']);
            $named = substr_replace($named, ', \'/\'', $fact['offset'] + \strlen($fact['expression']) - 1, 0);
            $reported[$fact['line'] - 2] = true;
        }

        $wrong = $missed = $broken = [];
        foreach (\array_slice(explode("\n", $named), 1, \count($patterns)) as $rank => $line) {
            if (false === $repairs[$rank] && isset($reported[$rank])) {
                $wrong[] = $patterns[$rank];
            } elseif (true === $repairs[$rank] && !isset($reported[$rank])) {
                $missed[] = $patterns[$rank];
            } elseif (true === $repairs[$rank] && !$takes(substr($line, \strlen('preg_match('), -\strlen(', $s);')))) {
                $broken[] = $patterns[$rank];
            }
        }
        $this->assertSame([], $wrong, 'PHP takes these patterns.');
        $this->assertSame([], $missed, 'PHP refuses these patterns, and takes them once the calls name the delimiter.');
        $this->assertSame([], $broken, 'PHP still refuses these patterns once the calls reported name the delimiter.');
    }

    /**
     * @return iterable<string, array{head: string, delimiter: string, quoted: string}>
     */
    public static function provideNullsUnderAnImport(): iterable
    {
        yield 'null, the name of an import' => ['head' => 'namespace App; use const Oracle\SLASH as null;', 'delimiter' => 'null', 'quoted' => 'a\/b'];
        yield 'null, the name of an import of a group' => ['head' => 'namespace App; use const Oracle\{SLASH as null};', 'delimiter' => 'null', 'quoted' => 'a\/b'];
        yield 'null, the name of an import out of any namespace' => ['head' => 'use const Oracle\SLASH as null;', 'delimiter' => 'null', 'quoted' => 'a\/b'];
        yield 'in parentheses' => ['head' => 'namespace App; use const Oracle\SLASH as null;', 'delimiter' => '(null)', 'quoted' => 'a\/b'];
        yield 'by name' => ['head' => 'namespace App; use const Oracle\SLASH as null;', 'delimiter' => 'delimiter: null', 'quoted' => 'a\/b'];
        yield 'in another case than the import' => ['head' => 'namespace App; use const Oracle\SLASH as null;', 'delimiter' => 'NULL', 'quoted' => 'a/b'];
        yield 'qualified beside the import' => ['head' => 'namespace App; use const Oracle\SLASH as null;', 'delimiter' => '\null', 'quoted' => 'a/b'];
        yield 'null under another name' => ['head' => 'namespace App; use const null as none;', 'delimiter' => 'none', 'quoted' => 'a/b'];
        yield 'relative, out of any namespace' => ['head' => '', 'delimiter' => 'namespace\null', 'quoted' => 'a/b'];
    }

    /**
     * "use const Oracle\SLASH as null" gives "null", in the case it is
     * written in, to that constant: the call names a delimiter.
     */
    #[Test]
    #[DataProvider('provideNullsUnderAnImport')]
    public function test_null_is_the_constant_imported_under_its_name(string $head, string $delimiter, string $quoted): void
    {
        \defined('Oracle\SLASH') || \define('Oracle\SLASH', '/');
        $this->assertSame($quoted, eval($head.' return \preg_quote(\'a/b\', '.$delimiter.');'));

        $call = 'preg_quote(\'a/b\', '.$delimiter.')';
        $facts = $this->callFactsReadByBoth('<?php '.$head.' preg_match(\'/\' . '.$call.' . \'/\', $s);');
        $this->assertSame('a/b' === $quoted ? [$call] : [], array_column($facts, 'expression'));
    }

    /**
     * What is quoted, with which delimiter or in which pattern is known at
     * run time only, or no pattern holds the text: whether PHP refuses the
     * pattern is not known, and nothing is said.
     *
     * @return iterable<string, array{code: string}>
     */
    public static function provideCallsNothingIsKnownOf(): iterable
    {
        yield 'a delimiter known at run time' => ['code' => '<?php function f($q, $s, $delimiter) { return preg_match(\'/\' . preg_quote($q, $delimiter) . \'/\', $s); }'];
        yield 'arguments known at run time' => ['code' => '<?php function f($q, $s, $args, $rest) { return preg_match(\'/\' . preg_quote(...$args) . \'/\', $s) + preg_match(\'/\' . preg_quote($q, ...$rest) . \'/\', $s) + preg_match(\'/\' . preg_quote(...[$q]) . \'/\', $s); }'];
        yield 'a pattern whose delimiter is not known' => ['code' => '<?php function f($q, $s, $open) { return preg_match($open . preg_quote($q) . \'/\', $s) + preg_match(preg_quote($q), $s); }'];
        yield 'modifiers, after the pattern' => ['code' => '<?php function f($q, $s) { return preg_match(\'/a/\' . preg_quote($q), $s); }'];
        yield 'a closure of the function' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote(...) . \'/\', $s); }'];
        yield 'a quoted text no pattern holds' => ['code' => '<?php function f($q) { echo \'/\' . preg_quote($q) . \'/\'; }'];
        // The second call frees the delimiter the first escaped: a mistake,
        // but what is quoted there is what a call returns, and that is not
        // followed.
        yield 'a text quoted twice' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote(preg_quote($q, \'/\')) . \'/\', $s); }'];
    }

    /**
     * What the code settles, or says enough of to leave the delimiter out:
     * a value it writes, a number, a name, what is left once the delimiter
     * is named, a text a test let through; what it says nothing of; and a text
     * the reading would have to follow from one place to another.
     *
     * @return iterable<string, array{code: string}>
     */
    public static function provideTextsNotToldFree(): iterable
    {
        yield 'a text without the delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote(\'a::b\') . \'/\', $s);'];
        yield 'a constant without the delimiter' => ['code' => '<?php final class A { private const SEPARATOR = \'::\'; function f($s) { return preg_match(\'/\' . preg_quote(self::SEPARATOR) . preg_quote(static::SEPARATOR) . \'/\', $s); } }'];
        yield 'a constant of another file' => ['code' => '<?php preg_match(\'/\' . preg_quote(Separator::PATH . SEPARATOR) . \'/\', $s);'];
        yield 'constants of another file in a variable' => ['code' => '<?php function f($s) { $both = Separator::ALL . \'|\' . SEPARATOR; return preg_match(\'/^\' . preg_quote($both) . \'$/\', $s); }'];
        yield 'a constant of PHP' => ['code' => '<?php preg_match(\'/\' . preg_quote(PHP_EOL) . preg_quote(PHP_VERSION) . preg_quote(__LINE__) . \'/\', $s);'];
        yield 'one of several texts' => ['code' => '<?php function f($s, $k) { $m = [\'a\' => \',\', \'b\' => \';\']; preg_match(\'/\' . preg_quote($k ? \',\' : \';\') . preg_quote(match ($k) { 1 => \',\', default => \';\' }) . preg_quote([\'a\' => \',\', \'b\' => \';\'][$k]) . preg_quote($m[$k]) . \'/\', $s); }'];
        yield 'the items of a list' => ['code' => '<?php function f($s) { foreach ([\'a\' => \',\', \'b\' => \';\'] as $k => $v) { preg_match(\'/\' . preg_quote($k) . preg_quote($v) . \'/\', $s); } foreach (str_split(\'.,;\') as $c) { preg_match(\'/\' . preg_quote($c) . \'/\', $s); } foreach (range(\'a\', \'z\') as $l) { preg_match(\'/\' . preg_quote($l) . \'/\', $s); } }'];
        yield 'a parameter assigned a text' => ['code' => '<?php function f($q, $s) { $q = \'abc\'; return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'a property' => ['code' => '<?php class A { private string $separator = \',\'; public function __construct(private readonly int $year, private string $name) {} function f($s) { return preg_match(\'/\' . preg_quote($this->separator) . preg_quote((string) $this->year) . preg_quote($this->name) . preg_quote(self::$all) . \'/\', $s); } }'];
        yield 'a value of an enum' => ['code' => '<?php enum Sep: string { case Comma = \',\'; } function f(Sep $sep, $s) { return preg_match(\'/\' . preg_quote(Sep::Comma->value) . preg_quote($sep->value) . \'/\', $s); }'];

        yield 'a number' => ['code' => '<?php function f(int $q, float $r, $s) { return preg_match(\'/\' . preg_quote($q) . preg_quote((string) $q) . preg_quote((string) $r) . preg_quote(1.5) . preg_quote($s + 1) . \'/\', $s); }'];
        yield 'a text made a number' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote((string) (int) $q) . \'$/\', $s); } function g($q, $s) { $n = (int) $q; return preg_match(\'/\' . preg_quote($n) . \'/\', $s); } function h($q, $s) { $q = (int) $q; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'a documented number' => ['code' => '<?php /** @param int $q */ function f($q, $s) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'a documented value of a list' => ['code' => '<?php /**
 * @param \'a\'|\'b\' $q
 * @phpstan-param class-string $r
 */
function f($q, string $r, $s) { return preg_match(\'/\' . preg_quote($q) . preg_quote($r) . \'/\', $s); }'];
        yield 'a variable documented in the body' => ['code' => '<?php function f($q, $s) { /** @var positive-int $q */ $s = trim($s); return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'a count, a date, a digest' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote((string) count($q)) . preg_quote(date(\'Y-m-d\')) . preg_quote(md5($q)) . preg_quote(uniqid()) . preg_quote(dechex($q)) . preg_quote(number_format($q)) . \'/\', $s); }'];
        yield 'a counter' => ['code' => '<?php function f($s) { for ($i = 0; $i < 9; $i++) { preg_match(\'/\' . preg_quote($i) . \'/\', $s); } }'];
        yield 'a parameter of another type' => ['code' => '<?php function f(array|string $q, Stringable $r, bool $t, string|int $u, string ...$v) { return preg_match(\'/\' . preg_quote($q) . preg_quote($r) . preg_quote($t) . preg_quote($u) . preg_quote($v) . \'/\', \'\'); }'];
        yield 'a number a comment or a string of the list names' => ['code' => "<?php function f(\n    int \$n, // instead of (\$q, \$s)\n    int \$q, \$s) { return preg_match('/' . preg_quote(\$q) . '/', \$s); } function g(\$s = '(\$q,', int \$q = 0) { return preg_match('/' . preg_quote(\$q) . '/', \$s); }"];
        yield 'a parameter of a private method' => ['code' => '<?php class A { public function f($s) { return $this->g(\'charset\', $s) || self::h(\'boundary\', $s); } private function g(string $q, $s) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } static private function h($q, $s) { $r = trim($q); return preg_match(\'/\' . preg_quote($r) . \'/\', $s); } }'];
        yield 'a parameter whose comment names what it takes' => ['code' => '<?php
/**
 * @param string|null $q which table: `self::NUMERIC` or
 *                       `self::BLOB`, null for both
 * @param string      $r "blob" or "numeric"
 * @param string $t      one of \'a\', \'b\'
 */
function f($q, string $r, $t, $s) { return preg_match(\'/\' . preg_quote($q) . preg_quote($r) . preg_quote($t) . \'/\', $s); }'];
        yield 'a parameter whose comment names what it takes on the next line' => ['code' => '<?php
class A {
    /**
     * Counts.
     *
     * @param string $q the mode,
     *                  one of \'a\' or \'b\'
     * @param string $r the table, {@see A}
     *
     *                  as {@see A::TABLE}
     *
     * @return int
     */
    function f(string $q, $r, $s) { return preg_match(\'/\' . preg_quote($q) . preg_quote($r) . \'/\', $s); }
}'];
        yield 'a parameter a file read in the function may write' => ['code' => '<?php function f($q, $s) { include $s; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function g($q, $s) { include_once(\'a.php\'); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function h($q, $s) { $a = require $s; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function i($q, $s) { REQUIRE_ONCE $s; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'an item of the request the code asks something of' => ['code' => '<?php function f($s) { if (!ctype_alnum($_GET["q"])) { return false; } return preg_match(\'/^\' . preg_quote($_GET[\'q\']) . \'/\', $s); } function g($s) { if (!in_array($_POST[\'t\'], [\'a\', \'b\'], true)) { return 0; } return preg_match(\'/\' . preg_quote($_POST[\'t\']) . \'/\', $s); } if (isset($_COOKIE[\'c\'])) { preg_match(\'/\' . preg_quote($_COOKIE[\'c\']) . \'/\', $s); }'];
        yield 'an item of the request under a key the code does not write, one of them asked something of' => ['code' => '<?php function f($s) { if (!ctype_alnum($_GET["q"])) { return 0; } $k = "q"; return preg_match("/" . preg_quote($_GET[$k]) . "/", $s); } final class A { const Q = "q"; function g($s) { return ctype_alnum($_POST["q"]) && preg_match("/" . preg_quote($_POST[self::Q]) . "/", $s); } } function h($s) { if (!ctype_alnum($_GET["from"]) || !ctype_alnum($_GET["to"])) { return; } foreach (["from", "to"] as $k) { preg_match("/" . preg_quote($_GET[$k]) . "/", $s); } }'];
        yield 'an item of the request the code writes' => ['code' => '<?php $_GET["q"] = str_replace("/", "", $_GET["q"]); preg_match("/" . preg_quote($_GET["q"]) . "/", $s);'];
        yield 'an item of the request under a number, written two ways' => ['code' => '<?php function f($s) { return ctype_alnum($_GET["0"]) && preg_match("/" . preg_quote($_GET[0]) . "/", $s); } function g($s) { return ctype_alnum($_GET[8]) && preg_match("/" . preg_quote($_GET[010]) . "/", $s); } function h($s) { return ctype_alnum($_GET[-1]) && preg_match("/" . preg_quote($_GET[0]) . "/", $s); }'];
        yield 'a parameter given to a method named as preg_quote()' => ['code' => '<?php class A { function f($q, $s) { return $this->preg_quote($q) && preg_match("/" . preg_quote($q) . "/", $s); } function g($q, $s) { return Text::preg_quote($q) && preg_match("/" . preg_quote($q) . "/", $s); } }'];
        yield 'an item of the request, one added to the others' => ['code' => '<?php $_GET[] = "a"; preg_match("/" . preg_quote($_GET["q"]) . "/", $s);'];
        yield 'an item of the request, the whole of it read' => ['code' => '<?php function f($s) { $_GET = array_map(\'trim\', $_GET); return preg_match(\'/\' . preg_quote($_GET[\'q\']) . \'/\', $s); } function g($s) { foreach ($s as $k) { $_POST[$k] = trim($_POST[$k]); } return preg_match(\'/\' . preg_quote($_POST[\'q\']) . \'/\', $s); } function h($k, $s) { check($_GET[$k]); return preg_match(\'/\' . preg_quote($_GET[$k]) . \'/\', $s); }'];
        yield 'an item of the request a comment or a string names' => ['code' => '<?php function f($s) { // $_GET[\'q\'] is a number
            return preg_match(\'/\' . preg_quote($_GET[\'q\']) . \'/\', $s); } function g($s) { log("asked for $_POST[q]"); return preg_match(\'/\' . preg_quote($_POST[\'q\']) . \'/\', $s); }'];
        yield 'a parameter read without its dollar sign' => ['code' => '<?php function f($q, $s) { foreach (compact("q") as $v) { if (!ctype_alnum($v)) { return 0; } } return preg_match("/" . preg_quote($q) . "/", $s); } function g($q, $s) { return check(\\compact(\'q\')) && preg_match("/" . preg_quote($q) . "/", $s); } function h($q, $s) { return check(...func_get_args()) && preg_match("/" . preg_quote($q) . "/", $s); } function i($q, $s) { return check(FUNC_GET_ARG(0)) && preg_match("/" . preg_quote($q) . "/", $s); } function j($q, $s) { return check(\\get_defined_vars()) && preg_match("/" . preg_quote($q) . "/", $s); }'];
        yield 'a parameter written by a function under its full name' => ['code' => '<?php namespace App; function f($q, $s) { \\extract($s); return preg_match("/" . preg_quote($q) . "/", $s); } function g($q, $s) { \\parse_str($s); return preg_match("/" . preg_quote($q) . "/", $s); }'];
        yield 'a parameter the path of a route names' => ['code' => '<?php class A { #[Route("/blog/{slug}", name: "blog")] public function f(string $slug, $s) { return preg_match("/" . preg_quote($slug) . "/", $s); } /** @Route("/blog/{slug}.{_format?}") */ public function g(string $slug, $s) { return preg_match("/" . preg_quote($slug) . "/", $s); } #[Route("/{!page<\\d+>}/{slug<[a-z]+>}")] public function h(string $page, string $slug, $s) { return preg_match("/" . preg_quote($page) . preg_quote($slug) . "/", $s); } }'];
        yield 'a parameter an attribute asks something of' => ['code' => '<?php class A { public function f(#[MapQueryParameter(filter: \\FILTER_VALIDATE_REGEXP, options: ["regexp" => "/^\\w+$/D"])] string $q, #[\\SensitiveParameter] #[Assert\\Length(max: 3)] ?string $r, $s) { return preg_match("/" . preg_quote($q) . preg_quote($r) . "/", $s); } }'];
        yield 'a parameter that has a value of its own' => ['code' => '<?php function f(string $q = \',\', string $r = self::SEPARATOR, $t = false, $s = \'\') { return preg_match(\'/\' . preg_quote($q) . preg_quote($r) . preg_quote($t) . \'/\', $s); }'];

        yield 'the name of a class' => ['code' => '<?php class A { function f($o, $s) { return preg_match(\'/\' . preg_quote(__CLASS__) . preg_quote(B::class) . preg_quote(static::class) . preg_quote(__NAMESPACE__) . preg_quote(__METHOD__) . preg_quote(__FUNCTION__) . preg_quote($o::class) . preg_quote(get_class($o)) . \'/\', $s); } }'];
        yield 'a name reflection gives' => ['code' => '<?php function f(\\ReflectionParameter $p, \\ReflectionMethod $m, $c, $s) { return preg_match(\'/\' . preg_quote($p->name) . preg_quote($m->getName()) . preg_quote((new \\ReflectionClass($c))->getShortName()) . preg_quote($m->getDeclaringClass()->getNamespaceName()) . \'/\', $s); }'];
        yield 'a namespace' => ['code' => '<?php function f(string $q, $s) { $r = $q; return preg_match(\'/^\' . preg_quote($q . \'\\\\\') . \'/\', $s) + preg_match(\'/^\' . preg_quote(\'\\\\\' . $r) . \'/\', $s) + preg_match(\'/^\' . preg_quote("$r\\\\Tests") . \'/\', $s); }'];
        yield 'a namespace, one step before' => ['code' => '<?php function f(string $q, $s) { $prefix = $q . \'\\\\\'; return preg_match(\'/^\' . preg_quote($prefix) . \'$/\', $s); }'];
        yield 'the name of a file' => ['code' => '<?php function f($p, \\SplFileInfo $i, $s) { return preg_match(\'/\' . preg_quote(basename($p)) . preg_quote(\\pathinfo($p, PATHINFO_FILENAME)) . preg_quote(pathinfo($p)[\'filename\']) . preg_quote($i->getFilename()) . preg_quote($i->getBasename(\'.php\')) . \'/\', $s); }'];
        yield 'the name of a file, in several steps' => ['code' => '<?php function f($p, $s) { $name = basename($p, \'.php\'); $prefix = strtolower($name); $parts = pathinfo($p); $ext = pathinfo($p, PATHINFO_EXTENSION); $ext = ".$ext"; return preg_match(\'/\' . preg_quote($prefix) . preg_quote(strtolower(basename($p))) . preg_quote(basename($p) . \'.bak\') . preg_quote(\'.\' . basename($p) . uniqid()) . preg_quote($parts[\'filename\']) . preg_quote($ext) . \'/\', $s); }'];
        yield 'the name of a file, in another delimiter' => ['code' => '<?php function f($p, $s) { return preg_match(\'~\' . preg_quote(basename($p)) . preg_quote(__DIR__) . \'~\', $s); }'];

        yield 'the delimiter taken from it' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote(str_replace(\'/\', \'.\', $q)) . \'$/\', $s); } function g($q, $s) { $q = str_replace(\'/\', \'-\', $q); $q = trim($q); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function h($q, $s) { $clean = str_replace(\'/\', \'-\', $q); $r = trim($clean); return preg_match(\'/\' . preg_quote($r) . \'/\', $s); }'];
        yield 'the delimiter trimmed' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote(trim($q, \'/\')) . preg_quote(rtrim($q, DIRECTORY_SEPARATOR)) . \'/\', $s); }'];
        yield 'what a pattern leaves of it' => ['code' => '<?php function f($q, $s) { $clean = preg_replace(\'~\\W+~\', \'\', $q); return preg_match(\'/\' . preg_quote($clean) . \'/\', $s); }'];
        yield 'an item of what it separates' => ['code' => '<?php function f($p, $s) { foreach (explode(\'/\', $p) as $part) { preg_match(\'/\' . preg_quote($part) . \'/\', $s); } $parts = explode(\'/\', $p); $last = array_pop($parts); [$vendor, $name] = explode(\'/\', $p); list($first) = explode(\'/\', $p, 2); return preg_match(\'/\' . preg_quote($parts[0]) . preg_quote($last) . preg_quote($vendor) . preg_quote($first) . preg_quote(explode(\'/\', $p)[0]) . preg_quote(strtok($p, \'/\')) . \'/\', $s); }'];
        yield 'what stands before it' => ['code' => '<?php function f($p, $s) { $pos = strpos($p, \'/\'); return preg_match(\'/\' . preg_quote(substr($p, 0, $pos)) . preg_quote(substr($p, 0, strpos($p, \'/\'))) . preg_quote(substr($p, 0, 1)) . \'/\', $s); }'];
        yield 'a text asked for the delimiter' => ['code' => '<?php function f($q, $s) { if (str_contains($q, \'/\')) { return false; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($q, $s) { if (!str_contains($q, \'/\')) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } } function h($q, $s) { $pos = strpos($q, DIRECTORY_SEPARATOR); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];

        yield 'a text of letters and digits' => ['code' => '<?php function f($q, $s) { if (!ctype_alnum($q)) { return false; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'a text a pattern was asked for' => ['code' => '<?php function f($q, $s) { if (preg_match(\'/^\\w+$/\', $q)) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } } function g($q, $s) { if (!preg_match(\'/^\\w+$/D\', $q)) { throw new \\InvalidArgumentException(); } return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'a text of a list' => ['code' => '<?php class A { function f($q, $s) { if (!in_array($q, [\',\', \';\'], true)) { return 0; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($q, $s) { if (!isset(self::ALL[$q])) { return 0; } return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } }'];
        yield 'a text compared with others' => ['code' => '<?php function f($q, $s) { if (\'.\' !== $q && \',\' !== $q) { return 0; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($q, $s) { switch ($q) { case \',\': return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } } function h($q, $s) { return match ($q) { \',\' => preg_match(\'/\' . preg_quote($q) . \'/\', $s) }; } function i($q, $s) { return $s === $q && preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'a number that was tested' => ['code' => '<?php function f($q, $s) { if (!is_numeric($q)) { return 0; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($q, $s) { if ($q > 0) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } }'];
        yield 'a text a function of the project was given' => ['code' => '<?php class A { function f($q, $s) { self::assertName($q); return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($q, $s) { $this->check([\'name\' => $q]); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function h($q, $s) { new Name("x$q"); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function i($q, $s) { check(trim($q)); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } }'];
        yield 'a text whose first character was read' => ['code' => '<?php function f($q, $s) { if (\'/\' === $q[0]) { return 0; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'a text written out of sight' => ['code' => '<?php function f($q, $s) { extract($s); return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($q, $s) { $r = &$q; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function h(&$q, $s) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function i($q, $s) { foreach ($s as $q) {} return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function j($q, $s) { $$s = 1; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function k($s) { global $q; return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];

        yield 'a variable nothing assigns' => ['code' => '<?php preg_match(\'/\' . preg_quote($q) . \'/\', $s);'];
        yield 'the parameter of a closure' => ['code' => '<?php array_map(function ($q) { return preg_match(\'/\' . preg_quote($q) . \'/\', \'\'); }, $s); array_map(fn (string $q) => preg_match(\'/\' . preg_quote($q) . \'/\', \'\'), $s); array_map(fn ($q) => preg_quote($q), $s);'];
        yield 'what an unknown call returns' => ['code' => '<?php function f($q, $s) { return preg_match(\'/\' . preg_quote(slug($q)) . preg_quote($s->name()) . preg_quote(A::name($q)) . preg_quote(trim()) . preg_quote(localeconv()[\'decimal_point\']) . \'/\', $s); }'];
        yield 'a function of the file under a name of PHP' => ['code' => '<?php namespace App; function trim($p) { return \'\'; } function f($q, $s) { return preg_match(\'/\' . preg_quote(trim($q)) . \'/\', $s); }'];
        yield 'one of several functions imported under names of PHP' => ['code' => '<?php namespace App; use function App\\Text\\{words, trim}; use function slug as strtolower; function f($q, $s) { return preg_match(\'/\' . preg_quote(trim($q)) . preg_quote(strtolower($q)) . \'/\', $s); }'];
        yield 'a function of another file under a name of PHP' => ['code' => '<?php namespace App; use function App\\Text\\trim; function f($q, $s) { return preg_match(\'/\' . preg_quote(trim($q)) . \'/\', $s); }'];
        yield 'a variable of another function' => ['code' => '<?php function f($q) { return $q; } function g($s) { return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'what is made of an item of the request' => ['code' => '<?php preg_match(\'/\' . preg_quote($_GET[\'page\'] + 1) . preg_quote($_GET[\'q\']->name) . preg_quote($_GET) . \'/\', $s);'];
        yield 'a variable of the file written by its name' => ['code' => '<?php $q = $_GET[\'q\']; function f() { $GLOBALS[\'q\'] = \',\'; } f(); preg_match(\'/\' . preg_quote($q) . \'/\', $s);'];
        yield 'a parameter left out' => ['code' => '<?php function f($s, $q = \'\') { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function g($s, string $q = "") { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); } function h($s, ?string $q = null) { return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'a text of the request in a variable of the file' => ['code' => '<?php $q = trim($_GET[\'q\'] ?? \'\'); if (\'\' !== $q) { preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'what a file holds' => ['code' => '<?php preg_match(\'/\' . preg_quote(file_get_contents($f)) . \'/\', $s); while (true) { $line = fgets($h); preg_match(\'/\' . preg_quote($line) . \'/\', $s); }'];
        yield 'what a function that keeps the text returns' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote(strtolower(trim($q, \' \'))) . \'$/\', $s); }'];
        yield 'a function of PHP imported by its name' => ['code' => '<?php namespace App; use function trim, strtolower; use function App\\Text\\words as ucwords; function f($q, $s) { return preg_match(\'/\' . preg_quote(strtolower(trim($q))) . preg_quote(ucwords($s)) . \'/\', $s); }'];
        yield 'such a text held by variables' => ['code' => '<?php function f(string $q, $s) { $q = trim($q); $word = mb_strtolower($q); return preg_match(\'/^\' . preg_quote($word) . \'$/\', $s); }'];
        yield 'beside other text' => ['code' => '<?php function f(string $q, $s) { return preg_match(\'/^\' . preg_quote($q . \'.php\') . \'$/\', $s); } function g(string $q, $s) { return preg_match(\'/^\' . preg_quote("v$q-{$q}") . \'$/\', $s); }'];
        yield 'the path of a file' => ['code' => '<?php function f($p, $s) { return preg_match(\'/\' . preg_quote(__DIR__) . preg_quote(dirname($p)) . preg_quote(\\dirname(__FILE__, 2)) . preg_quote(realpath($p)) . preg_quote(getcwd()) . \'/\', $s); }'];
        yield 'after tests that say nothing of the delimiter' => ['code' => '<?php function f(?string $q, $s) { if (null === $q || $q === \'\' || !$q || empty($q)) { return false; } if (strlen($q) > 80 || str_contains($q, \'#\') || !is_string($q)) { return $q; } return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'after it is passed on with others' => ['code' => '<?php function f(string $q, $s): (Countable&Traversable)|array|bool { $a = [\'q\' => $q, $s]; $b = array(\'q\' => $q); return 1 === preg_match(\'/\' . preg_quote($q) . \'/\', $s) ? $a : $b; }'];
        yield 'after a part is added to it' => ['code' => '<?php function f(string $q, $s) { $q .= \'.php\'; return preg_match(\'/^\' . preg_quote($q) . \'$/\', $s); }'];
        yield 'in a closure that uses it' => ['code' => '<?php function f($q, $s) { return array_filter($s, function ($line) use ($q) { return preg_match(\'/\' . preg_quote($q) . \'/\', $line); }) + array_filter($s, fn ($line) => preg_match(\'/\' . preg_quote($q) . \'/\', $line)); }'];
        yield 'an item of the request with another value' => ['code' => '<?php preg_match(\'/\' . preg_quote($_POST[\'a\'] ?? \'\') . preg_quote((int) $_GET[\'b\']) . preg_quote(trim($_GET[\'c\'])) . \'/\', $s);'];
        yield 'a parameter named in a string' => ['code' => '<?php function f($q, $s) { log("asked for ${q}"); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); } function g($q, $s) { log("asked for $q"); return preg_match(\'/\' . preg_quote($q) . \'/\', $s); }'];
        yield 'a parameter of a function with no body' => ['code' => '<?php interface A { public function f(string $q); } preg_match(\'/\' . preg_quote($q) . \'/\', $s);'];
        yield 'an item of a parameter' => ['code' => '<?php function f(array $q, $r, $s) { return preg_match(\'/\' . preg_quote($q[\'a\']) . preg_quote($r[\'b\']) . preg_quote($r->c) . \'/\', $s); }'];
        yield 'a constant beside a variable' => ['code' => '<?php function f($q, $s) { return preg_match(\'/^\' . preg_quote(Separator::PATH . $q) . \'$/\', $s); }'];
    }

    /**
     * @param non-empty-list<array{string, string}> $patterns
     */
    #[Test]
    #[DataProvider('provideCallsThatAreRight')]
    public function test_a_call_that_is_right_is_left_out(string $code, array $patterns): void
    {
        foreach ($patterns as [$pattern, $text]) {
            $this->assertSame(1, preg_match($pattern, $text), $pattern);
        }

        $this->assertSame([], $this->callFactsReadByBoth($code));
    }

    #[Test]
    #[DataProvider('provideCallsNothingIsKnownOf')]
    #[DataProvider('provideTextsNotToldFree')]
    public function test_a_call_nothing_tells_wrong_is_left_out(string $code): void
    {
        $this->assertSame([], $this->callFactsReadByBoth($code));
    }

    /**
     * A source whose tokens do not fit beside its tree is not tokenized:
     * what it says of a parameter is not known then, and only a text the
     * code writes the delimiter in is told.
     */
    #[Test]
    public function test_a_source_over_the_memory_budget_is_not_tokenized(): void
    {
        $quoted = preg_quote('a/b');
        $this->assertFalse(@preg_match('/'.$quoted.'/', 'a/b'));

        // Three megabytes of one comment: few tokens, for a budget that
        // reads the size alone.
        $content = "<?php function f(\$q, \$s) { return preg_match('/' . preg_quote(\$q) . preg_quote('a/b') . '/', \$s); }\n// ".str_repeat('x', 3_000_000);
        $calls = [];
        foreach (['$q' => ValueExpr::variable(0, 'q', (int) strpos($content, '$q)')), "'a/b'" => ValueExpr::literal('a/b', (int) strpos($content, "'a/b'"), 1)] as $written => $text) {
            $offset = (int) strpos($content, 'preg_quote('.$written);
            $calls[] = ValueExpr::quotedText(null, ['preg_quote'], $text, $offset, 1, $offset + \strlen('preg_quote()'.$written));
        }

        $pattern = ValueExpr::concat([ValueExpr::literal('/', 0, 1), ...$calls, ValueExpr::literal('/', 0, 1)], 0, 1);
        $function = new PatternFunction('preg_match', 0);
        $read = static function () use ($pattern, $function, $content): array {
            $quoted = new QuotedTexts(new InFileValueResolver());
            $quoted->read($pattern, $function);

            return array_map(static fn (PatternOccurrence $call): ?string => $call->expression, $quoted->occurrences('a.php', $content));
        };

        $limit = (string) \ini_get('memory_limit');

        try {
            ini_set('memory_limit', '-1');
            $this->assertSame(['preg_quote($q)', "preg_quote('a/b')"], $read());

            ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));
            $this->assertSame(["preg_quote('a/b')"], $read());
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /**
     * Two calls that read one pattern read one preg_quote().
     */
    #[Test]
    public function test_a_pattern_read_twice_gives_its_quoted_text_once(): void
    {
        $facts = $this->callFactsReadByBoth('<?php function f($q, $s) { $re = \'/\' . preg_quote($q) . \'/\'; return preg_match($re, $s) || preg_match($re, $s . $s); }');

        $this->assertSame(['preg_quote($q)'], array_column($facts, 'expression'));
    }

    /**
     * The pattern PHP makes of an expression, after the declarations given.
     */
    private static function made(string $expression, string $head = ''): string
    {
        $made = eval('namespace PHPRegex\Tests\Oracle\Quoted'.md5($head.$expression).'; '.$head.' return '.$expression.';');
        self::assertIsString($made);

        return $made;
    }
}
