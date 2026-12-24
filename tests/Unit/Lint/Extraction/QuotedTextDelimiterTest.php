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
     * a pattern alike, and what preg_quote() makes of it on its own.
     */
    #[Test]
    public function test_the_delimiters_reported_are_those_php_leaves(): void
    {
        $left = [];
        for ($byte = 0x21; $byte < 0x7F; $byte++) {
            $delimiter = \chr($byte);
            if (ctype_alnum($delimiter) || \in_array($delimiter, ['\\', '(', ')', '[', ']', '{', '}', '<', '>'], true)) {
                continue;
            }

            // A text holding the delimiter, quoted without it, ends the
            // pattern early where PHP leaves the character as it is.
            $breaks = false === @preg_match($delimiter.preg_quote('a'.$delimiter.'b').$delimiter, '');
            $this->assertSame($breaks, preg_quote($delimiter) === $delimiter, 'What preg_quote() leaves breaks the pattern, and nothing else does.');
            $this->assertSame(1, @preg_match($delimiter.preg_quote('a'.$delimiter.'b', $delimiter).$delimiter, 'a'.$delimiter.'b'));

            $literal = var_export($delimiter, true);
            $facts = $this->callFactsReadByBoth('<?php preg_match('.$literal.' . preg_quote($q) . '.$literal.', $s);');
            $this->assertSame($breaks ? [$delimiter] : [], array_column($facts, 'delimiter'), \sprintf('Around "%s".', $delimiter));
            $left[] = $breaks ? $delimiter : null;
        }

        $this->assertSame(['"', '%', '&', "'", ',', '/', ';', '@', '_', '`', '~'], array_values(array_filter($left, \is_string(...))));
    }

    /**
     * @return iterable<string, array{code: string, calls: list<string>}>
     */
    public static function provideCallsThatLeaveTheDelimiter(): iterable
    {
        yield 'a call in the argument' => ['code' => '<?php preg_match(\'/^\' . preg_quote($q) . \'$/i\', $s);', 'calls' => ['preg_quote($q)']];
        yield 'white space before the delimiter' => ['code' => '<?php preg_match("\n /" . preg_quote($q) . \'/\', $s);', 'calls' => ['preg_quote($q)']];
        yield 'a fully qualified name, in a namespace' => ['code' => '<?php namespace App; preg_match(\'/\' . \preg_quote($q) . \'/\', $s);', 'calls' => ['\preg_quote($q)']];
        yield 'a name of the namespace nobody declares' => ['code' => '<?php namespace App; preg_match(\'/\' . PREG_quote( $q ) . \'/\', $s);', 'calls' => ['PREG_quote( $q )']];
        yield 'a named argument' => ['code' => '<?php preg_match(\'/\' . preg_quote(str: $q) . \'/\', $s);', 'calls' => ['preg_quote(str: $q)']];
        yield 'another delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, \'#\') . \'/\', $s);', 'calls' => ['preg_quote($q, \'#\')']];
        yield 'an empty delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, \'\') . \'/\', $s);', 'calls' => ['preg_quote($q, \'\')']];
        yield 'null as the delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, null) . \'/\', $s);', 'calls' => ['preg_quote($q, null)']];
        yield 'a pattern held by a variable' => ['code' => '<?php function f($q, $s) { $re = \'~\' . preg_quote($q) . \'~\'; return preg_match($re, $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a quoted text held by a variable' => ['code' => '<?php function f($q, $s) { $word = preg_quote($q); return preg_match("/\b$word\b/", $s); }', 'calls' => ['preg_quote($q)']];
        yield 'a format' => ['code' => '<?php preg_match(sprintf(\'/^%s$/\', preg_quote($q)), $s);', 'calls' => ['preg_quote($q)']];
        yield 'an item of an array' => ['code' => '<?php preg_replace([\'/\' . preg_quote($a) . \'/\', \'#\' . preg_quote($b) . \'#\'], \'\', $s);', 'calls' => ['preg_quote($a)']];
        yield 'beside a part that is not quoted' => ['code' => '<?php preg_match(\'/\' . $prefix . preg_quote($q) . \'/\', $s);', 'calls' => ['preg_quote($q)']];
        yield 'each of two calls' => ['code' => '<?php preg_match(\'/\' . preg_quote($a) . \':\' . preg_quote($b) . \'/\', $s);', 'calls' => ['preg_quote($a)', 'preg_quote($b)']];
        yield 'the one of two calls that lacks it' => ['code' => '<?php preg_match(\'/\' . preg_quote($a, \'/\') . \':\' . preg_quote($b) . \'/\', $s);', 'calls' => ['preg_quote($b)']];
        yield 'an escaped delimiter before the call' => ['code' => '<?php preg_match(\'/a\/\' . preg_quote($q) . \'/\', $s);', 'calls' => ['preg_quote($q)']];
        yield 'a text that holds the delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote(\'a/b\') . \'/\', $s);', 'calls' => ["preg_quote('a/b')"]];
        yield 'a constant that holds the delimiter' => ['code' => '<?php final class A { private const PATH = \'a/b\'; function f($s) { return preg_match(\'/\' . preg_quote(self::PATH) . \'/\', $s); } }', 'calls' => ['preg_quote(self::PATH)']];
        yield 'a text that ends with the delimiter' => ['code' => '<?php preg_match(\'/^\' . preg_quote($dir . \'/\') . \'/\', $s);', 'calls' => ['preg_quote($dir . \'/\')']];
        yield 'what a function returns' => ['code' => '<?php preg_match(\'/\' . preg_quote(trim($q)) . \'/\', $s);', 'calls' => ['preg_quote(trim($q))']];
        yield 'the path of a file' => ['code' => '<?php preg_match(\'/\' . preg_quote(__DIR__) . preg_quote(dirname($p)) . preg_quote(pathinfo($p, PATHINFO_DIRNAME)) . \'/\', $s);', 'calls' => ['preg_quote(__DIR__)', 'preg_quote(dirname($p))', 'preg_quote(pathinfo($p, PATHINFO_DIRNAME))']];
        yield 'the name of a file, in a delimiter it may hold' => ['code' => '<?php preg_match(\'~\' . preg_quote(basename($p)) . \'~\', $s);', 'calls' => ['preg_quote(basename($p))']];
        yield 'a constant beside a variable' => ['code' => '<?php preg_match(\'/\' . preg_quote(Separator::PATH . $q) . \'/\', $s);', 'calls' => ['preg_quote(Separator::PATH . $q)']];
        yield 'a function of the file under a name of PHP' => ['code' => '<?php namespace App; function basename($p) { return $p; } preg_match(\'/\' . preg_quote(basename($p)) . \'/\', $s);', 'calls' => ['preg_quote(basename($p))']];
        yield 'one text in two patterns, one delimiter named' => ['code' => '<?php function f($q, $s) { $word = preg_quote($q, \'~\'); return preg_match("~$word~", $s) || preg_match("/$word/", $s); }', 'calls' => ['preg_quote($q, \'~\')']];
    }

    /**
     * @param list<string> $calls
     */
    #[Test]
    #[DataProvider('provideCallsThatLeaveTheDelimiter')]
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
        $code = "<?php\n\npreg_match(\n    '/^'\n        . preg_quote(\$q)\n        . '$/',\n    \$s,\n);\n";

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
     * @return iterable<string, array{code: string}>
     */
    public static function provideCallsThatAreRight(): iterable
    {
        yield 'the delimiter given' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, \'/\') . \'/\', $s);'];
        yield 'the delimiter given by name' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, delimiter: \'/\') . \'/\', $s);'];
        yield 'the first character of what is given' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, \'/x\') . \'/\', $s);'];
        yield 'a delimiter PHP escapes by itself' => ['code' => '<?php preg_match(\'#\' . preg_quote($q) . \'#\', $s);'];
        yield 'brackets' => ['code' => '<?php preg_match(\'{\' . preg_quote($q) . \'}\', $s); preg_match(\'<\' . preg_quote($q) . \'>\', $s);'];
        yield 'a delimiter known at run time' => ['code' => '<?php preg_match(\'/\' . preg_quote($q, $delimiter) . \'/\', $s);'];
        yield 'arguments known at run time' => ['code' => '<?php preg_match(\'/\' . preg_quote(...$args) . \'/\', $s); preg_match(\'/\' . preg_quote($q, ...$rest) . \'/\', $s);'];
        yield 'a pattern whose delimiter is not known' => ['code' => '<?php preg_match($open . preg_quote($q) . \'/\', $s); preg_match(preg_quote($q), $s);'];
        yield 'a text without the delimiter' => ['code' => '<?php preg_match(\'/\' . preg_quote(\'a::b\') . \'/\', $s);'];
        yield 'a constant without the delimiter' => ['code' => '<?php final class A { private const SEPARATOR = \'::\'; function f($s) { return preg_match(\'/\' . preg_quote(self::SEPARATOR) . \'/\', $s); } }'];
        yield 'a text the delimiter is taken from' => ['code' => '<?php preg_match(\'/\' . preg_quote(str_replace(\'/\', \'\\\\\', $path)) . \'/\', $s);'];
        yield 'the delimiter taken from a variable' => ['code' => '<?php function f($path, $s) { $path = str_replace(\'/\', \'.\', $path); return preg_match(\'/^\' . preg_quote($path) . \'/\', $s); }'];
        yield 'a constant of another file' => ['code' => '<?php preg_match(\'/\' . preg_quote(Separator::PATH . SEPARATOR) . \'/\', $s);'];
        yield 'constants of another file in a variable' => ['code' => '<?php function f($s) { $both = Separator::ALL . \'|\' . SEPARATOR; return preg_match(\'/\' . preg_quote($both) . \'/\', $s); }'];
        yield 'the name of a class' => ['code' => '<?php class A { function f($s) { return preg_match(\'/\' . preg_quote(__CLASS__) . \'/\', $s) + preg_match(\'/\' . preg_quote(B::class) . \'/\', $s) + preg_match(\'/\' . preg_quote(static::class) . \'/\', $s) + preg_match(\'/\' . preg_quote(__NAMESPACE__) . \'/\', $s); } }'];
        yield 'the name of a file' => ['code' => '<?php preg_match(\'/\' . preg_quote(basename($p)) . \'/\', $s); preg_match(\'/\' . preg_quote(\\pathinfo($p, PATHINFO_FILENAME)) . \'/\', $s);'];
        yield 'the extension of a file in a variable' => ['code' => '<?php function f($p, $s) { $ext = pathinfo($p, PATHINFO_EXTENSION); $ext = ".$ext"; return preg_match(\'/\' . preg_quote($ext) . \'$/\', $s); }'];
        yield 'modifiers, after the pattern' => ['code' => '<?php preg_match(\'/a/\' . preg_quote($q), $s);'];
        yield 'a function of the namespace' => ['code' => '<?php namespace App; function preg_quote($s) { return \preg_quote($s, \'/\'); } preg_match(\'/\' . preg_quote($q) . \'/\', $s);'];
        yield 'a closure of the function' => ['code' => '<?php preg_match(\'/\' . preg_quote(...) . \'/\', $s);'];
        yield 'a quoted text no pattern holds' => ['code' => '<?php echo \'/\' . preg_quote($q) . \'/\';'];
    }

    #[Test]
    #[DataProvider('provideCallsThatAreRight')]
    public function test_a_call_that_is_right_is_left_out(string $code): void
    {
        $this->assertSame([], $this->callFactsReadByBoth($code));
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
}
