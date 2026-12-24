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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\ProbeDelimiters;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Dialect;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPRegex\Transpiler\Target\JavaScript\JavaScriptPrinter;
use PHPRegex\Transpiler\Target\TargetRegistry;
use PHPRegex\Transpiler\TranspileContext;
use PHPRegex\Transpiler\TranspileOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A pattern PCRE compiles, holding a construct or a flag the target has no
 * spelling for, is refused with the construct named and its offset in the
 * pattern body: never written as something that matches otherwise.
 */
final class TargetRefusalTest extends TestCase
{
    use PcreGates;

    #[Test]
    #[DataProvider('provideConstructsATargetLacks')]
    public function test_transpile_refuses_a_construct_the_target_lacks(string $target, string $pattern, string $message, ?int $position): void
    {
        // PCRE2 compiles a lookbehind of more than one length from 10.43.
        $this->requiresPcre2For($pattern, ['10.43' => ['/(?<=a{1,3})b/', '/(?<=a??)b/', '/(?<=(?:ab|cd){1,2})x/', '/(?<=ab|c{1,2})x/', '/(a)(?<=(?(1)a))/']]);

        // Oracle: the engine compiles the pattern, so the refusal is the target's alone.
        $this->assertSame(0, preg_match($pattern, ''), 'Oracle: '.$pattern);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $target);
            $this->fail('Transpiled '.$pattern.' to '.$target.'.');
        } catch (TranspileException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($position, $e->offset);
        }
    }

    /**
     * The snippet of a refusal points at the construct refused, as the
     * snippet of a parse error does: the position counts from the start of
     * the body, which the snippet shows without its delimiters.
     */
    #[Test]
    #[DataProvider('provideRefusalsAtAnOffset')]
    public function test_the_snippet_of_a_refusal_points_at_the_construct(string $target, string $pattern, string $body, int $position): void
    {
        // Oracle: the engine compiles the pattern, so the refusal is the target's alone.
        $this->assertSame(0, preg_match($pattern, ''), 'Oracle: '.$pattern);

        try {
            Regex::create(['cache' => null])->transpile($pattern, $target);
            $this->fail('Transpiled '.$pattern.' to '.$target.'.');
        } catch (TranspileException $e) {
            $this->assertSame($position, $e->offset);
            $this->assertSame($body, $e->pattern);
            $this->assertSame('Line 1: '.$body."\n".str_repeat(' ', 8 + $position).'^', $e->caretSnippet);
        }
    }

    /**
     * @return iterable<string, array{target: string, pattern: string, body: string, position: int}>
     */
    public static function provideRefusalsAtAnOffset(): iterable
    {
        yield 'JavaScript: a verb' => ['target' => 'javascript', 'pattern' => '/ab(*COMMIT)c/', 'body' => 'ab(*COMMIT)c', 'position' => 2];
        yield 'JavaScript: a relative backreference' => ['target' => 'javascript', 'pattern' => '#(a)?\g{-1}#', 'body' => '(a)?\g{-1}', 'position' => 4];
        yield 'Python: a match start reset' => ['target' => 'python', 'pattern' => '~ab\Kc~', 'body' => 'ab\Kc', 'position' => 2];
        yield 'Python: a reference to an open group' => ['target' => 'python', 'pattern' => '/(a\1)/', 'body' => '(a\1)', 'position' => 2];
        yield 'HTML: an inline flag the attribute cannot take' => ['target' => 'html_pattern', 'pattern' => '/a(?n)(b)+/', 'body' => 'a(?n)(b)+', 'position' => 1];
        yield 'HTML: an atom the engine cannot probe' => ['target' => 'html_pattern', 'pattern' => ProbeDelimiters::caselessPatternOfEveryOne(), 'body' => substr(ProbeDelimiters::caselessPatternOfEveryOne(), 1, -2), 'position' => 1];
    }

    /**
     * A reference the parser never writes, which no pattern reaches: the
     * refusal still names it and points at it.
     */
    #[Test]
    public function test_a_reference_spelled_otherwise_is_refused_where_it_stands(): void
    {
        $printer = new JavaScriptPrinter(new TranspileContext('/(a)\q/', '', new TranspileOptions(), false, '(a)\q'), false, '/');

        try {
            (new BackrefNode('\q', 3, 5))->accept($printer);
            $this->fail('Printed the reference \q.');
        } catch (TranspileException $e) {
            $this->assertSame('Unsupported backreference syntax for JavaScript: \q.', $e->getMessage());
            $this->assertSame("Line 1: (a)\\q\n".str_repeat(' ', 11).'^', $e->caretSnippet);
        }
    }

    /**
     * @return iterable<string, array{target: string, pattern: string, message: string, position: ?int}>
     */
    public static function provideConstructsATargetLacks(): iterable
    {
        foreach (['javascript' => 'JavaScript', 'python' => 'Python'] as $target => $name) {
            yield $name.': a grapheme' => ['target' => $target, 'pattern' => '/a\X/', 'message' => 'Unsupported character type in '.$name.': \X.', 'position' => 1];
            yield $name.': a subroutine call' => ['target' => $target, 'pattern' => '/(a)(?1)/', 'message' => 'Subroutine calls are not supported in '.('python' === $target ? 'Python re' : $name).'. Write the pattern of the group in place of the call, as "(a|b)(?:a|b)" for "(a|b)(?1)", unless the group calls itself.', 'position' => 3];
            yield $name.': two flags it has no equivalent for' => ['target' => $target, 'pattern' => '/a/JX', 'message' => 'Unsupported PCRE flag(s) for '.$name.': J, X.', 'position' => null];
        }

        yield 'JavaScript: a match start reset' => ['target' => 'javascript', 'pattern' => '/a\Kb/', 'message' => '\K is not supported in JavaScript. Capture what follows it and read the group, as "a(b)" for "a\Kb".', 'position' => 1];
        yield 'JavaScript: a script run' => ['target' => 'javascript', 'pattern' => '/a(*sr:b)/', 'message' => 'Script run annotations are not supported in JavaScript.', 'position' => 1];
        yield 'JavaScript: a POSIX class' => ['target' => 'javascript', 'pattern' => '/a[[:graph:]]/u', 'message' => 'Under u no property holds what PCRE reads [:graph:] as, for JavaScript to name: write the characters to match, as [!-~] for those of ASCII.', 'position' => 2];
        yield 'JavaScript: a DEFINE group' => ['target' => 'javascript', 'pattern' => '/(?(DEFINE)(?<n>a))b/', 'message' => 'DEFINE subpatterns are not supported in JavaScript. Write the pattern of each group it defines where the group is called, unless the group calls itself.', 'position' => 0];
        yield 'JavaScript: a match limit' => ['target' => 'javascript', 'pattern' => '/(*LIMIT_MATCH=5)a/', 'message' => 'LIMIT_MATCH is not supported in JavaScript.', 'position' => 0];
        // A relative reference is numbered, and refused as that number is.
        yield 'JavaScript: a braced relative backreference' => ['target' => 'javascript', 'pattern' => '/(a)?\g{-1}/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript: there it matches the empty string, where PCRE fails.', 'position' => 4];
        yield 'JavaScript: a bare relative backreference' => ['target' => 'javascript', 'pattern' => '/(a)?\g-1/', 'message' => 'A backreference to a group that may not have matched cannot be carried into JavaScript: there it matches the empty string, where PCRE fails.', 'position' => 4];
        // No group capture switch in JavaScript: the group is refused.
        yield 'JavaScript: an inline n' => ['target' => 'javascript', 'pattern' => '/a(?n)(b)+/', 'message' => 'The inline flags (?n) cannot be carried into JavaScript.', 'position' => 1];

        yield 'Python: a match start reset' => ['target' => 'python', 'pattern' => '/a\Kb/', 'message' => '\K is not supported in Python re. Capture what follows it and read the group, as "a(b)" for "a\Kb".', 'position' => 1];
        yield 'Python: a script run' => ['target' => 'python', 'pattern' => '/a(*sr:b)/', 'message' => 'Script runs are not supported in Python re.', 'position' => 1];
        yield 'Python: a POSIX class' => ['target' => 'python', 'pattern' => '/a[[:alpha:]]/u', 'message' => 'Under u PCRE reads [:alpha:] with the Unicode properties, which Python re does not name: write the characters to match, or leave out u where they are ASCII.', 'position' => 2];
        yield 'Python: a DEFINE group' => ['target' => 'python', 'pattern' => '/(?(DEFINE)(?<n>a))b/', 'message' => 'DEFINE subpatterns are not supported in Python re. Write the pattern of each group it defines where the group is called, unless the group calls itself.', 'position' => 0];
        yield 'Python: a match limit' => ['target' => 'python', 'pattern' => '/(*LIMIT_MATCH=5)a/', 'message' => 'LIMIT_MATCH is not supported in Python re.', 'position' => 0];
        yield 'Python: a case property under i' => ['target' => 'python', 'pattern' => '/a\p{Lu}/i', 'message' => 'A case property under /i cannot be carried into Python re: PCRE2 reads \p{Lu}, \p{Ll} and \p{Lt} as any cased letter from 10.45 and as themselves before.', 'position' => 1];
        yield 'Python: an inline n' => ['target' => 'python', 'pattern' => '/a(?n)(b)+/', 'message' => 'The inline flags (?n) cannot be carried into Python re.', 'position' => 1];
        yield 'Python: a relative backreference' => ['target' => 'python', 'pattern' => '/(a\g{-1})/', 'message' => 'A backreference to a group that has not closed before it cannot be carried into Python re.', 'position' => 2];
        // re tests whether a group has matched, and nothing else.
        yield 'Python: a condition on an assertion' => ['target' => 'python', 'pattern' => '/(?(?=a)ab|c)/', 'message' => 'A condition on an assertion cannot be carried into Python re, which tests whether a group has matched alone. Write each case after the assertion or its opposite, as "(?:(?=a)ab|(?!a)c)" for "(?(?=a)ab|c)".', 'position' => 0];
        yield 'Python: a condition on recursion' => ['target' => 'python', 'pattern' => '/(?(R)a|b)/', 'message' => 'A condition on recursion cannot be carried into Python re, which tests whether a group has matched alone.', 'position' => 0];
        yield 'Python: a condition on the recursion of a group' => ['target' => 'python', 'pattern' => '/(a)(?(R1)a|b)/', 'message' => 'A condition on recursion cannot be carried into Python re, which tests whether a group has matched alone.', 'position' => 3];
        yield 'Python: a condition on the recursion of a named group' => ['target' => 'python', 'pattern' => '/(?(R&n)a|b)(?<n>c)/', 'message' => 'A condition on recursion cannot be carried into Python re, which tests whether a group has matched alone.', 'position' => 0];
        yield 'Python: a condition in a lookbehind on a group of the lookbehind' => ['target' => 'python', 'pattern' => '/(?<=(a)(?(1)a|b))/', 'message' => 'A condition inside a lookbehind on a group that has not closed before the lookbehind cannot be carried into Python re.', 'position' => 7];
        yield 'Python: a condition in a lookbehind on a group still open' => ['target' => 'python', 'pattern' => '/(a(?<=(?(1)a|b)))/', 'message' => 'A condition inside a lookbehind on a group that has not closed before the lookbehind cannot be carried into Python re.', 'position' => 6];
        yield 'Python: a condition in a lookbehind on a group after it' => ['target' => 'python', 'pattern' => '/(?<=(?(<n>)a|b))(?<n>c)/', 'message' => 'A condition inside a lookbehind on a group that has not closed before the lookbehind cannot be carried into Python re.', 'position' => 4];
        yield 'Python: a condition of two lengths in a lookbehind' => ['target' => 'python', 'pattern' => '/(a)(?<=(?(1)a))/', 'message' => 'Python re needs a lookbehind of one length: this branch is 0 to 1 characters long.', 'position' => 3];
        yield 'Python: a condition on the version' => ['target' => 'python', 'pattern' => '/(?(VERSION>=10.0)a|b)/', 'message' => 'Version conditions are not supported in Python re.', 'position' => 3];
        // Python re needs every branch of a lookbehind to have one length:
        // re.compile() refuses these (Python 3.10, "look-behind requires
        // fixed-width pattern"), which PCRE2 10.43 and later compile.
        yield 'Python: a lookbehind of a range' => ['target' => 'python', 'pattern' => '/(?<=a{1,3})b/', 'message' => 'Python re needs a lookbehind of one length: this branch is 1 to 3 characters long.', 'position' => 0];
        yield 'Python: a lookbehind of an optional letter' => ['target' => 'python', 'pattern' => '/(?<=a??)b/', 'message' => 'Python re needs a lookbehind of one length: this branch is 0 to 1 characters long.', 'position' => 0];
        yield 'Python: a lookbehind of a repeated alternation' => ['target' => 'python', 'pattern' => '/(?<=(?:ab|cd){1,2})x/', 'message' => 'Python re needs a lookbehind of one length: this branch is 2 to 4 characters long.', 'position' => 0];
        yield 'Python: a lookbehind branch of a range' => ['target' => 'python', 'pattern' => '/(?<=ab|c{1,2})x/', 'message' => 'Python re needs a lookbehind of one length: this branch is 1 to 2 characters long.', 'position' => 7];

        // Under u PCRE names a group with any letter or decimal digit; the
        // targets name one with an identifier. RegExp() refuses U+2E2F in a
        // name (Node 24, "Invalid capture group name") and re.compile() the
        // letters NFKC turns into something else (Python 3.13, "bad
        // character in group name"), some of them first only.
        yield 'JavaScript: a vertical tilde in a group name' => ['target' => 'javascript', 'pattern' => "/a(?<x\u{2E2F}>b)/u", 'message' => "JavaScript names a group with an identifier, which \"x\u{2E2F}\" is not: U+2E2F cannot stand in one.", 'position' => 1];
        yield 'HTML: a vertical tilde in a group name' => ['target' => 'html_pattern', 'pattern' => "/(?<\u{2E2F}>b)/u", 'message' => "JavaScript names a group with an identifier, which \"\u{2E2F}\" is not: U+2E2F cannot stand in one.", 'position' => 0];
        yield 'Python: a vertical tilde in a group name' => ['target' => 'python', 'pattern' => "/(?<\u{2E2F}>b)/u", 'message' => "Python re names a group with an identifier, which \"\u{2E2F}\" is not: U+2E2F cannot stand in one.", 'position' => 0];
        yield 'Python: a Greek ypogegrammeni in a group name' => ['target' => 'python', 'pattern' => "/(?<x\u{37A}>b)/u", 'message' => "Python re names a group with an identifier, which \"x\u{37A}\" is not: U+037A cannot stand in one.", 'position' => 0];
        yield 'Python: an Arabic ligature in a group name' => ['target' => 'python', 'pattern' => "/a(?<x\u{FDFA}y>b)/u", 'message' => "Python re names a group with an identifier, which \"x\u{FDFA}y\" is not: U+FDFA cannot stand in one.", 'position' => 1];
        yield 'Python: a Thai sara am first in a group name' => ['target' => 'python', 'pattern' => "/(?<\u{E33}x>b)/u", 'message' => "Python re names a group with an identifier, which \"\u{E33}x\" is not: U+0E33 cannot start one.", 'position' => 0];
        yield 'Python: a halfwidth sound mark first in a group name' => ['target' => 'python', 'pattern' => "/(?<\u{FF9E}>b)/u", 'message' => "Python re names a group with an identifier, which \"\u{FF9E}\" is not: U+FF9E cannot start one.", 'position' => 0];
    }

    /**
     * The letters Python takes in a group name, but not first, are written
     * as they are where they follow another.
     */
    #[Test]
    public function test_python_takes_a_letter_after_the_first_that_cannot_start_a_name(): void
    {
        $pattern = "/(?<x\u{E33}\u{FF9E}>b)/u";
        $this->assertSame(1, preg_match($pattern, 'b', $matches), 'Oracle: '.$pattern);
        $this->assertArrayHasKey("x\u{E33}\u{FF9E}", $matches);

        $this->assertSame("(?P<x\u{E33}\u{FF9E}>b)", Regex::create(['cache' => null])->transpile($pattern, 'python')->pattern);
    }

    /**
     * Python re reads a backslash and three digits as an octal escape, and
     * has no other numbered spelling: a reference to the group 100 or later
     * is refused, however PCRE writes it, where "\100" matched "@" (Python
     * 3.13, re.compile() of 99 empty groups, "(a)" and "\100" takes "a@"
     * and not "aa"). One to the group 99 is written as it is.
     */
    #[Test]
    #[DataProvider('provideReferencesPastTheGroup99')]
    public function test_python_refuses_a_reference_past_the_group_99(string $reference, int $position): void
    {
        $pattern = '/\A'.str_repeat('()', 99).'(a)'.$reference.'\z/';
        // Oracle: PCRE reads a reference to the group 100, never the octal "@".
        $this->assertSame(1, preg_match($pattern, 'aa'), 'Oracle: '.$pattern);
        $this->assertSame(0, preg_match($pattern, 'a@'), 'Oracle: '.$pattern);

        $regex = Regex::create(['cache' => null]);

        try {
            $regex->transpile($pattern, 'python');
            $this->fail('Transpiled '.$pattern.' to Python.');
        } catch (TranspileException $e) {
            $this->assertSame('Python re has no spelling for a reference to the group 100: it reads "\100" as an octal escape, and numbers a reference up to 99 alone.', $e->getMessage());
            $this->assertSame($position, $e->offset);
        }

        $pattern = '/\A'.str_repeat('()', 98).'(a)\99\z/';
        $this->assertSame(1, preg_match($pattern, 'aa'), 'Oracle: '.$pattern);
        $this->assertSame('\A'.str_repeat('()', 98).'(a)\99\Z', $regex->transpile($pattern, 'python')->pattern);
    }

    /**
     * @return iterable<string, array{reference: string, position: int}>
     */
    public static function provideReferencesPastTheGroup99(): iterable
    {
        yield 'a relative reference' => ['reference' => '\g{-1}', 'position' => 203];
        yield 'a bare number' => ['reference' => '\100', 'position' => 203];
        yield 'a braced number' => ['reference' => '\g{100}', 'position' => 203];
        yield 'a reference in the branch of a condition' => ['reference' => '(?(100)\g{100}|c)', 'position' => 210];
    }

    /**
     * Lookbehind turned off refuses one, the HTML attribute included: an
     * engine older than ES2018 would throw on it.
     */
    #[Test]
    #[DataProvider('provideTargetsReadingTheLookbehindOption')]
    public function test_transpile_refuses_a_lookbehind_turned_off(string $target): void
    {
        $this->assertSame(1, preg_match('/(?<=a)b/', 'ab'));

        try {
            Regex::create(['cache' => null])->transpile('/(?<=a)b/', $target, new TranspileOptions(allowLookbehind: false));
            $this->fail('Transpiled a lookbehind turned off.');
        } catch (TranspileException $e) {
            $this->assertSame('Lookbehind is disabled for JavaScript targets.', $e->getMessage());
            $this->assertSame(0, $e->offset);
        }
    }

    /**
     * @return iterable<string, array{target: string}>
     */
    public static function provideTargetsReadingTheLookbehindOption(): iterable
    {
        yield 'JavaScript' => ['target' => 'javascript'];
        yield 'the HTML pattern attribute' => ['target' => 'html_pattern'];
    }

    #[Test]
    public function test_python_target_names_the_quote_its_literals_open_with(): void
    {
        $target = (new TargetRegistry())->get(Dialect::Python);

        $this->assertSame("'", $target->getDefaultDelimiter());
        $this->assertSame("r'(?a)a'", Regex::create(['cache' => null])->transpile('/a/', 'python')->literal);
    }
}
