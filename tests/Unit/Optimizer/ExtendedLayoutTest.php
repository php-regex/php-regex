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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Cache\CacheInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Under x the rewrite keeps the pattern as its author laid it out: only the
 * parts it changes are written again, in place, and the newlines, indents
 * and comments around them stay.
 */
final class ExtendedLayoutTest extends TestCase
{
    /**
     * @return iterable<string, array{pattern: string, expected: string, subject: string}>
     */
    public static function provideLaidOutPatterns(): iterable
    {
        yield 'indents and comments' => [
            'pattern' => "/\n\t\tfoo{1}\t# one\n\t\t(?:a|b)  # two\n/x",
            'expected' => "/\n\t\tfoo\t# one\n\t\t[ab]  # two\n/x",
            'subject' => 'foob',
        ];

        yield 'whitespace before the delimiter' => [
            'pattern' => "\n /a{1} # c\n/x",
            'expected' => "\n /a # c\n/x",
            'subject' => 'a',
        ];

        yield 'whitespace after the modifiers' => [
            'pattern' => "/a{1} # c\n/x\n",
            'expected' => "/a # c\n/x\n",
            'subject' => 'a',
        ];

        yield 'a useless flag dropped' => [
            'pattern' => "/[0-9]  # digit\n/xs",
            'expected' => "/\\d  # digit\n/x",
            'subject' => '7',
        ];

        // Read byte by byte: "\xE9 b" is three of them, not one character.
        yield 'a Latin-1 letter' => [
            'pattern' => "/\xE9 b  c{1} # one\n/x",
            'expected' => "/\xE9 b  c # one\n/x",
            'subject' => "\xE9bc",
        ];

        // One such byte anywhere has the whole pattern read so.
        yield 'a UTF-8 letter beside a Latin-1 one' => [
            'pattern' => "/\xE9+ \u{E9} b  c{1} # one\n/x",
            'expected' => "/\xE9+ \u{E9} b  c # one\n/x",
            'subject' => "\xE9\u{E9}bc",
        ];

        yield 'a UTF-8 letter' => [
            'pattern' => "/\u{E9} b  c{1} # one\n/x",
            'expected' => "/\u{E9} b  c # one\n/x",
            'subject' => "\u{E9}bc",
        ];

        // "\\\\E" is a backslash and a letter, and ends no quote.
        yield 'a backslash before the letter that ends a quote' => [
            'pattern' => "/ ^ (?: App\\\\Entity ) # the namespace\n     \\\\ [a-z]+ $/x",
            'expected' => "/ ^ App\\\\Entity # the namespace\n     \\\\ [a-z]+ $/x",
            'subject' => 'App\\Entity\\user',
        ];

        yield 'a backslash before the letter that starts one' => [
            'pattern' => "/ ^ (?: \\\\Query ){1} # the class\n     [a-z]* $/x",
            'expected' => "/ ^ \\\\Query # the class\n     [a-z]* $/x",
            'subject' => '\\Query',
        ];

        yield 'a backslash and that letter in a class' => [
            'pattern' => "/ C:[\\\\E]{1,} # keep\n b/x",
            'expected' => "/ C:[\\\\E]+ # keep\n b/x",
            'subject' => 'C:\\Eb',
        ];

        yield 'a quote that ends with a backslash' => [
            'pattern' => "/ ^ (?: \\Qa b\\\\E ) # quoted\n     [0-9] $/x",
            'expected' => "/ ^ a\\ b\\\\ # quoted\n     \\d $/x",
            'subject' => 'a b\\7',
        ];

        // PCRE reads no quote in a comment.
        yield 'a comment that names a class whose name starts with E' => [
            'pattern' => "/\n\t(?: foo\\d  # App\\Entity\n\t)  # c\n\tbar/x",
            'expected' => "/\n\tfoo\\d  # App\\Entity\n  # c\n\tbar/x",
            'subject' => 'foo1bar',
        ];

        yield 'one whose name starts with Q' => [
            'pattern' => "/\n\t(?: a | b # App\\Query\n\t){1,}  # c\n\tbar/x",
            'expected' => "/\n\t(?: a | b # App\\Query\n\t)+  # c\n\tbar/x",
            'subject' => 'babar',
        ];

        yield 'a comment between brackets that names one' => [
            'pattern' => "/\n\t(?: foo\\d (?# App\\Entity) )  # c\n\tbar/x",
            'expected' => "/\n\tfoo\\d (?# App\\Entity)  # c\n\tbar/x",
            'subject' => 'foo1bar',
        ];

        yield 'a number sign in a class before one' => [
            'pattern' => "/\n\t(?: [#\\d]  # App\\Entity\n\t)  # c\n\tbar/x",
            'expected' => "/\n\t[#\\d]  # App\\Entity\n  # c\n\tbar/x",
            'subject' => '#bar',
        ];

        // "|" stood between "{" and "}" in the class, which PHP counted as a pair.
        yield 'a range that takes in one brace of the delimiter' => [
            'pattern' => "{\n\t[{|}~]b   # c\n\t|d   # e\n}x",
            'expected' => "{\n\t[\\{-~]b   # c\n\t|d   # e\n}x",
            'subject' => '|b',
        ];

        yield 'one that takes in a parenthesis of the delimiter' => [
            'pattern' => "(\n\t[()*+]b   # c\n\t|(?:d{1})e   # e\n)x",
            'expected' => "(\n\t[\\(-+]b   # c\n\t|de   # e\n)x",
            'subject' => '*b',
        ];

        yield 'one that takes in an angle bracket of the delimiter' => [
            'pattern' => "<\n\t[;<=>]b   # c\n\t|d   # e\n>x",
            'expected' => "<\n\t[;-\\>]b   # c\n\t|d   # e\n>x",
            'subject' => '=b',
        ];

        yield 'the last branch held by the one before it' => [
            'pattern' => "/\n\tfoo\\d   # word\n\t| \\s\n\t| [\\r\\n]\n/x",
            'expected' => "/\n\tfoo\\d   # word\n\t| \\s\n/x",
            'subject' => "\r",
        ];

        yield 'the first branch held by the one after it' => [
            'pattern' => "/^(?:\n\t  [\\r\\n]\n\t| \\s\n\t| foo\\d   # word\n)$/x",
            'expected' => "/^(?:\n\t  \\s\n\t| foo\\d   # word\n)$/x",
            'subject' => "\r",
        ];

        yield 'two branches between others, written alike' => [
            'pattern' => "/^(?:\n\t  \\d\\d   # two\n\t| ab\n\t| ab\n\t| ab\n\t| foo\\d   # word\n)$/x",
            'expected' => "/^(?:\n\t  \\d\\d   # two\n\t| ab\n\t| foo\\d   # word\n)$/x",
            'subject' => 'ab',
        ];

        yield 'a group of branches among others' => [
            'pattern' => "/^(?:\n\t  foo\\d   # word\n\t| (?: ab | cd )\n\t| xy      # last\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d   # word\n\t| ab | cd\n\t| xy      # last\n)$/x",
            'subject' => 'cd',
        ];

        yield 'one written over several lines' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| (?:\n\t\twww\\.\n\t  | ftp\\.\n\t)\n\t| xy\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| www\\.\n\t  | ftp\\.\n\t| xy\n)$/x",
            'subject' => 'ftp.',
        ];

        yield 'one beside a comment' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| (?: ab | cd ) # two\n\t| xy\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| (?: ab | cd ) # two\n\t| xy\n)$/x",
            'subject' => 'cd',
        ];

        yield 'one that becomes a class beside another' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| (?: \\+ | - )\n\t| (?: ef | gh )\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| [+-]\n\t| ef | gh\n)$/x",
            'subject' => 'gh',
        ];

        yield 'one that becomes a class after another' => [
            'pattern' => "/^(?:\n\t  (?: ef | gh )\n\t| foo\\d\n\t| (?: \\+ | - )\n)$/x",
            'expected' => "/^(?:\n\t  ef | gh\n\t| foo\\d\n\t| [+-]\n)$/x",
            'subject' => 'gh',
        ];

        yield 'one that becomes a class between two others' => [
            'pattern' => "/^(?:\n\t  (?: ab | cd )\n\t| (?: \\+ | - )\n\t| (?: ef | gh )\n)$/x",
            'expected' => "/^(?:\n\t  ab | cd\n\t| [+-]\n\t| ef | gh\n)$/x",
            'subject' => '-',
        ];

        yield 'two that become classes, words between them' => [
            'pattern' => "/^(?:\n\t  (?: \\+ | - )\n\t| foo\\d\n\t| (?: ef | gh )\n\t| xy\\d\n\t| (?: a | b )x\n)$/x",
            'expected' => "/^(?:\n\t  [+-]\n\t| foo\\d\n\t| ef | gh\n\t| xy\\d\n\t| [ab]x\n)$/x",
            'subject' => 'xy1',
        ];

        yield 'one that writes a branch twice beside another' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| (?: ab | ab )\n\t| (?: ef | gh )\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| ab\n\t| ef | gh\n)$/x",
            'subject' => 'gh',
        ];

        yield 'one read once' => [
            'pattern' => "/^(?:\n\t  (?: ab | cd ){1}\n\t| xy\n)$/x",
            'expected' => "/^(?:\n\t  ab | cd\n\t| xy\n)$/x",
            'subject' => 'cd',
        ];

        yield 'characters that become a class before words' => [
            'pattern' => "/^(?:\n\t  a\n\t| \\.\n\t| [a]d\n\t| xy\\d\n)$/x",
            'expected' => "/^(?:\n\t  [a.]\n\t| ad\n\t| xy\\d\n)$/x",
            'subject' => 'ad',
        ];

        yield 'one that becomes a class after words of its own line' => [
            'pattern' => "/^(?:\n\t  https?\n\t| (?: ftp | ftps )\n\t| (?: a | b )\n)$/x",
            'expected' => "/^(?:\n\t  https?\n\t| ftp | ftps\n\t| [ab]\n)$/x",
            'subject' => 'ftps',
        ];

        yield 'one whose first branch another writes' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| (?: ab | cd )\n\t| (?: ab | ef )\n\t| gh\\d\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| ab | cd\n\t| ef\n\t| gh\\d\n)$/x",
            'subject' => 'ef',
        ];

        yield 'one whose branch a class wrote before it' => [
            'pattern' => "/^(?:\n\t  (?: [e]f | gh )\n\t| foo\\d\n\t| (?: ef | ij )\n)$/x",
            'expected' => "/^(?:\n\t  ef | gh\n\t| foo\\d\n\t| ij\n)$/x",
            'subject' => 'ij',
        ];

        yield 'one first, that another writes later' => [
            'pattern' => "/^(?:\n\t  (?: a | b )\n\t| foo\\d\n\t| [ab]\n\t| (?: ef | gh )\n)$/x",
            'expected' => "/^(?:\n\t  [ab]\n\t| foo\\d\n\t| ef | gh\n)$/x",
            'subject' => 'gh',
        ];

        yield 'one that opens on a space where x is turned off' => [
            'pattern' => "/^\n\t(?-x:foo\\d|(?: ab|cd))   # c\n\ty$/x",
            'expected' => "/^\n\t(?-x:foo\\d| ab|cd)   # c\n\ty$/x",
            'subject' => ' aby',
        ];

        yield 'one that holds the end of a quote nothing opened' => [
            'pattern' => "/ ^ (?: a\\E ) # one\n     [a-z]+ $/x",
            'expected' => "/ ^ a # one\n     [a-z]+ $/x",
            'subject' => 'ab',
        ];

        yield 'digits after a reference' => [
            'pattern' => "/\n\t(['\"])   # quote\n\t\\1(?:0\\d)   # zero\n\tb/x",
            'expected' => "/\n\t(['\"])   # quote\n\t\\1(?:0\\d)   # zero\n\tb/x",
            'subject' => "''01b",
        ];

        yield 'a digit after a reference' => [
            'pattern' => "/\n\t(['\"])   # quote\n\t\\1(?:0)   # zero\n\t(?:b)/x",
            'expected' => "/\n\t(['\"])   # quote\n\t\\1(?:0)   # zero\n\tb/x",
            'subject' => "''0b",
        ];

        yield 'one whose branch another writes' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| ab\n\t| (?: ab )\n\t| xy\\d\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| ab\n\t| xy\\d\n)$/x",
            'subject' => 'ab',
        ];

        yield 'two in a row, first and second' => [
            'pattern' => "/^(\n\t  (?: ab | cd )\n\t| (?: ef | gh )\n\t| xy\\d\n)$/x",
            'expected' => "/^(\n\t  ab | cd\n\t| ef | gh\n\t| xy\\d\n)$/x",
            'subject' => 'gh',
        ];

        yield 'one that is last' => [
            'pattern' => "/^(\n\t  foo\\d\n\t| (?: ab | cd )\n)$/x",
            'expected' => "/^(\n\t  foo\\d\n\t| ab | cd\n)$/x",
            'subject' => 'cd',
        ];

        yield 'a branch that goes before one rewritten' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| ab\n\t| ab\n\t| [a]d\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| ab\n\t| ad\n)$/x",
            'subject' => 'ad',
        ];

        yield 'a group of branches that ends on an escaped space' => [
            'pattern' => "/^(?:\n\t  foo\\d\n\t| (?: ab | cd\\  )\n\t| xy\n)$/x",
            'expected' => "/^(?:\n\t  foo\\d\n\t| ab | cd\\ \n\t| xy\n)$/x",
            'subject' => 'cd ',
        ];

        yield 'a group between a reference and a digit' => [
            'pattern' => "/^\n\t(['\"])   # quote\n\t(?:\\1)0   # zero\n\t[b]$/x",
            'expected' => "/^\n\t(['\"])   # quote\n\t(?:\\1)0   # zero\n\tb$/x",
            'subject' => "''0b",
        ];

        yield 'a branch held by another on the same line' => [
            'pattern' => "/^(?: \\w | [ab] | xy )$ # one\n/x",
            'expected' => "/^(?: \\w | xy )$ # one\n/x",
            'subject' => 'xy',
        ];
    }

    #[Test]
    #[DataProvider('provideLaidOutPatterns')]
    public function test_optimize_keeps_the_layout_under_x(string $pattern, string $expected, string $subject): void
    {
        // Oracle: both compile and agree on the subject.
        $this->assertSame(1, preg_match($pattern, $subject, $before));
        $this->assertSame(1, preg_match($expected, $subject, $after));
        $this->assertSame($before, $after);

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern);

        $this->assertSame($pattern, $result->original);
        $this->assertSame($expected, $result->optimized);
    }

    /**
     * The white space before the first branch of a group stays where the
     * group stood. A NUL is none: PCRE reads it as a character under x too.
     */
    #[Test]
    public function test_a_group_that_opens_on_a_nul_gives_its_branches_in_place(): void
    {
        $pattern = "/^(?: x\\d | (?:\0ab | cd ) | xy )$/x";
        $expected = "/^(?: x\\d | \0ab | cd | xy )$/x";
        if (\PHP_VERSION_ID >= 80200) {
            // PHP 8.1 refuses a pattern that holds one.
            foreach ([$pattern, $expected] as $spelling) {
                $this->assertSame(1, preg_match($spelling, "\0ab"));
                $this->assertSame(0, preg_match($spelling, 'ab'));
            }
        }

        $result = (new Optimizer(RegexParser::create(['cache' => null, 'php_version' => '8.2'])))->optimize($pattern);

        $this->assertSame($expected, $result->optimized);
    }

    #[Test]
    public function test_optimize_factorizes_in_place_under_x(): void
    {
        $pattern = "/x\n\t(?:abc|abd)  # c\n/x";
        $expected = "/x\n\t(?:ab(?:c|d))  # c\n/x";
        $this->assertSame(1, preg_match($expected, 'xabd'));

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(factorize: true));

        $this->assertSame($expected, $result->optimized);
    }

    #[Test]
    public function test_optimize_without_the_text_of_the_tree_compiles_it_again(): void
    {
        // A cache that gives the tree back without the text it was read
        // from: there is no layout to keep, and the tree is compiled again.
        $parsed = RegexParser::create(['cache' => null])->parse("/a{1}  # c\n/x");
        $cache = new class(new RegexNode($parsed->pattern, $parsed->flags, $parsed->delimiter, $parsed->startPosition, $parsed->endPosition)) implements CacheInterface {
            public function __construct(private readonly RegexNode $ast) {}

            public function generateKey(string $seed): string
            {
                return 'key';
            }

            public function write(string $key, RegexNode $ast): void {}

            public function load(string $key): RegexNode
            {
                return $this->ast;
            }
        };

        $result = (new Optimizer(RegexParser::create(['cache' => $cache])))->optimize("/a{1}  # c\n/x");

        $this->assertSame("/\n    a  # c\n/x", $result->optimized);
    }

    #[Test]
    public function test_optimize_leaves_a_laid_out_pattern_it_cannot_shorten_as_written(): void
    {
        $pattern = "/\n\t\\d+\t# digits\n/x";

        $result = (new Optimizer(RegexParser::create(['cache' => null])))->optimize($pattern, new OptimizerOptions(possessive: false));

        $this->assertSame($pattern, $result->optimized);
        $this->assertFalse($result->isChanged());
    }
}
