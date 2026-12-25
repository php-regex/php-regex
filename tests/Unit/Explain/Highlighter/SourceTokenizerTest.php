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

namespace PHPRegex\Tests\Unit\Explain\Highlighter;

use PHPRegex\Explain\Highlighter\HighlightRole;
use PHPRegex\Explain\Highlighter\HighlightToken;
use PHPRegex\Explain\Highlighter\SourceTokenizer;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The highlighter reads the pattern as it is written: the lexer gives each
 * byte a role, the tree refines it (a group's name, the letters of inline
 * flags, a comment under x), and every byte of the delimited pattern is in
 * exactly one token, the delimiters and the flags included.
 */
final class SourceTokenizerTest extends TestCase
{
    /**
     * Each role, on the forms the role table names. Tokens of one role that
     * follow each other are shown as one, unless one of them opens or
     * closes a pair.
     */
    #[Test]
    #[DataProvider('provideRoles')]
    public function test_tokenizer_assigns_each_role(string $regex, string $roles, string $since = '10.30'): void
    {
        if (version_compare(self::runtime(), $since, '>=')) {
            $this->assertTrue(EngineProbe::compiles($regex), 'Oracle: PCRE2 '.self::runtime().' compiles '.$regex.'.');
        }

        $this->assertSame($roles, self::roles($regex));
    }

    /**
     * Each row reads as PCRE2 10.49 does; a row whose syntax a release
     * before it does not know names the first that does.
     *
     * @return iterable<string, array{regex: string, roles: string, since?: string}>
     */
    public static function provideRoles(): iterable
    {
        yield 'delimiters and flags' => ['regex' => '/foo/iu', 'roles' => 'delimiter[/] literal[foo] delimiter[/] flag[iu]'];
        yield 'paired delimiters' => ['regex' => '{a{2}}x', 'roles' => 'delimiter[{] literal[a] quantifier[{2}] delimiter[}] flag[x]'];
        yield 'white space around the delimiters' => ['regex' => " #a#i \n", 'roles' => "whitespace[ ] delimiter[#] literal[a] delimiter[#] flag[i] whitespace[ \n]"];
        yield 'an escaped dot' => ['regex' => '/a\.b/', 'roles' => 'delimiter[/] literal[a] escape[\.] literal[b] delimiter[/]'];
        yield 'an escaped delimiter' => ['regex' => '#a\#b#', 'roles' => 'delimiter[#] literal[a] escape[\#] literal[b] delimiter[#]'];
        yield 'coded characters' => ['regex' => '/\n\x41\x{263A}\o{101}\N{U+41}\cA\101/u', 'roles' => 'delimiter[/] escape[\n\x41\x{263A}\o{101}\N{U+41}\cA\101] delimiter[/] flag[u]'];
        yield 'a quoted run' => ['regex' => '/\Qa.b\E+/', 'roles' => 'delimiter[/] quote[\Q] literal[a.b] quote[\E] quantifier[+] delimiter[/]'];
        yield 'character types and properties' => ['regex' => '/.\d\w\R\X\pL\p{Lu}/u', 'roles' => 'delimiter[/] class[.\d\w\R\X\pL\p{Lu}] delimiter[/] flag[u]'];
        yield 'a class with a range and a type' => ['regex' => '/[^a-z\d]/', 'roles' => 'delimiter[/] bracket[[^] literal[a] bracket[-] literal[z] class[\d] bracket[]] delimiter[/]'];
        yield 'a POSIX class' => ['regex' => '/[[:alpha:]_]/', 'roles' => 'delimiter[/] bracket[[] class[[:alpha:]] literal[_] bracket[]] delimiter[/]'];
        yield 'a named group' => ['regex' => '/(?<year>\d{4})/', 'roles' => 'delimiter[/] group[(?<] name[year] group[>] class[\d] quantifier[{4}] group[)] delimiter[/]'];
        yield 'a call in the Python form' => ['regex' => '/(?<y>a)(?P>y)/', 'roles' => 'delimiter[/] group[(?<] name[y] group[>] literal[a] group[)] reference[(?P>] name[y] reference[)] delimiter[/]'];
        yield 'numbered references after "\g"' => ['regex' => '/(a)\g1\g-1/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] reference[\g] name[1] reference[\g] name[-1] delimiter[/]'];
        yield 'a call of the whole pattern by its number' => ['regex' => '/(a)(?0)?/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] reference[(?0)] quantifier[?] delimiter[/]'];
        yield 'a capture named P' => ['regex' => '/(?P<P>a)/', 'roles' => 'delimiter[/] group[(?P<] name[P] group[>] literal[a] group[)] delimiter[/]'];
        yield 'a quoted name' => ['regex' => "/(?'y'a)/", 'roles' => "delimiter[/] group[(?'] name[y] group['] literal[a] group[)] delimiter[/]"];
        yield 'inline flags' => ['regex' => '/(?i-m:a)/', 'roles' => 'delimiter[/] group[(?] flag[i] group[-] flag[m] group[:] literal[a] group[)] delimiter[/]'];
        yield 'group types' => ['regex' => '/(?:a)(?=b)(?<!c)(?>d)(?|e)/', 'roles' => 'delimiter[/] group[(?:] literal[a] group[)] group[(?=] literal[b] group[)] group[(?<!] literal[c] group[)] group[(?>] literal[d] group[)] group[(?|] literal[e] group[)] delimiter[/]'];
        yield 'references to a name' => ['regex' => '/(?<y>a)(?P=y)\k<y>\k{y}(?&y)\g<y>/', 'roles' => 'delimiter[/] group[(?<] name[y] group[>] literal[a] group[)] reference[(?P=] name[y] reference[)\k<] name[y] reference[>\k{] name[y] reference[}(?&] name[y] reference[)\g<] name[y] reference[>] delimiter[/]'];
        yield 'calls of a group named R' => ['regex' => '/(?<R>a)(?&R)\g<R>/', 'roles' => 'delimiter[/] group[(?<] name[R] group[>] literal[a] group[)] reference[(?&] name[R] reference[)\g<] name[R] reference[>] delimiter[/]'];
        yield 'a call that returns a group' => ['regex' => '/(a)(b)(?1(2))/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] group[(] literal[b] group[)] reference[(?] name[1] reference[(2))] delimiter[/]', 'since' => '10.47'];
        yield 'references to a number' => ['regex' => '/(a)\1\g{-1}(?1)(?R)/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] reference[\1\g{] name[-1] reference[}(?] name[1] reference[)(?R)] delimiter[/]'];
        yield 'quantifiers' => ['regex' => '/a*b+?c{2,}+d{,3}/', 'roles' => 'delimiter[/] literal[a] quantifier[*] literal[b] quantifier[+?] literal[c] quantifier[{2,}+] literal[d] quantifier[{,3}] delimiter[/]', 'since' => '10.43'];
        yield 'anchors and assertions' => ['regex' => '/^\A\b\B\G\K\z\Z$/', 'roles' => 'delimiter[/] anchor[^\A\b\B\G\K\z\Z$] delimiter[/]'];
        yield 'an alternation' => ['regex' => '/a|b/', 'roles' => 'delimiter[/] literal[a] alternation[|] literal[b] delimiter[/]'];
        yield 'verbs' => ['regex' => '/(*UTF)(*SKIP)a/', 'roles' => 'delimiter[/] keyword[(*UTF)(*SKIP)] literal[a] delimiter[/]'];
        yield 'a verb argument of one character, and a bare mark' => ['regex' => '/(*MARK:t)(*:u)a/', 'roles' => 'delimiter[/] keyword[(*MARK:] name[t] keyword[)(*:] name[u] keyword[)] literal[a] delimiter[/]'];
        yield 'a callout with no argument' => ['regex' => '/(?C)a/', 'roles' => 'delimiter[/] keyword[(?C)] literal[a] delimiter[/]'];
        yield 'an empty script run' => ['regex' => '/(*sr:)a/', 'roles' => 'delimiter[/] keyword[(*sr:)] literal[a] delimiter[/]'];
        yield 'an empty DEFINE group' => ['regex' => '/(?(DEFINE))a/', 'roles' => 'delimiter[/] group[(?] group[(] keyword[DEFINE] group[)] group[)] literal[a] delimiter[/]'];
        yield 'a condition on a group by its name' => ['regex' => '/(?<n>a)(?(<n>)b|c)/', 'roles' => 'delimiter[/] group[(?<] name[n] group[>] literal[a] group[)] group[(?] group[(<] name[n] group[>] group[)] literal[b] alternation[|] literal[c] group[)] delimiter[/]'];
        yield 'a condition on a group by its quoted name' => ['regex' => "/(?<n>a)(?('n')b)/", 'roles' => "delimiter[/] group[(?<] name[n] group[>] literal[a] group[)] group[(?] group[('] name[n] group['] group[)] literal[b] group[)] delimiter[/]"];
        yield 'a condition on any recursion' => ['regex' => '/(a)(?(R)b)/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] group[(?] group[(] reference[R] group[)] literal[b] group[)] delimiter[/]'];
        yield 'what follows a condition on a group' => ['regex' => '/(a)(?(1)b|c)(?#n)d/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] group[(?] group[(] name[1] group[)] literal[b] alternation[|] literal[c] group[)] comment[(?#n)] literal[d] delimiter[/]'];
        yield 'a space in a class under x' => ['regex' => '/[ ]a b/x', 'roles' => 'delimiter[/] bracket[[] literal[ ] bracket[]] literal[a] whitespace[ ] literal[b] delimiter[/] flag[x]'];
        yield 'a verb argument' => ['regex' => '/a(*MARK:tag)/', 'roles' => 'delimiter[/] literal[a] keyword[(*MARK:] name[tag] keyword[)] delimiter[/]'];
        yield 'a match limit' => ['regex' => '/(*LIMIT_MATCH=10)a/', 'roles' => 'delimiter[/] keyword[(*LIMIT_MATCH=] number[10] keyword[)] literal[a] delimiter[/]'];
        yield 'a script run' => ['regex' => '/(*sr:a)/', 'roles' => 'delimiter[/] keyword[(*sr:] literal[a] keyword[)] delimiter[/]'];
        yield 'a numbered callout' => ['regex' => '/a(?C7)/', 'roles' => 'delimiter[/] literal[a] keyword[(?C] number[7] keyword[)] delimiter[/]'];
        yield 'a callout string' => ['regex' => '/a(?C"t")/', 'roles' => 'delimiter[/] literal[a] keyword[(?C] name["t"] keyword[)] delimiter[/]'];
        yield 'a condition on a group' => ['regex' => '/(a)(?(1)b|c)/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] group[(?] group[(] name[1] group[)] literal[b] alternation[|] literal[c] group[)] delimiter[/]'];
        yield 'a condition on the recursion into a group' => ['regex' => '/(a)(?(R1)b)/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] group[(?] group[(] reference[R] name[1] group[)] literal[b] group[)] delimiter[/]'];
        yield 'a condition on the recursion into a named group' => ['regex' => '/(?(R&n)a)(?<n>b)/', 'roles' => 'delimiter[/] group[(?] group[(] reference[R&] name[n] group[)] literal[a] group[)] group[(?<] name[n] group[>] literal[b] group[)] delimiter[/]'];
        yield 'a DEFINE group' => ['regex' => '/(?(DEFINE)(?<n>x))/', 'roles' => 'delimiter[/] group[(?] group[(] keyword[DEFINE] group[)] group[(?<] name[n] group[>] literal[x] group[)] group[)] delimiter[/]'];
        yield 'a version condition' => ['regex' => '/(?(VERSION>=10.4)y)/', 'roles' => 'delimiter[/] group[(?] group[(] keyword[VERSION>=] number[10.4] group[)] literal[y] group[)] delimiter[/]'];
        yield 'a comment' => ['regex' => '/a(?# note)b/', 'roles' => 'delimiter[/] literal[a] comment[(?# note)] literal[b] delimiter[/]'];
        yield 'a comment and white space under x' => ['regex' => "/a # c\n b/x", 'roles' => "delimiter[/] literal[a] whitespace[ ] comment[# c\n] whitespace[ ] literal[b] delimiter[/] flag[x]"];
        yield 'an extended class' => ['regex' => '/(?[ [a-z] & [aeiou] ])/', 'roles' => 'delimiter[/] bracket[(?[] whitespace[ ] bracket[[] literal[a] bracket[-] literal[z] bracket[]] whitespace[ ] bracket[&] whitespace[ ] bracket[[] literal[aeiou] bracket[]] whitespace[ ] bracket[])] delimiter[/]', 'since' => '10.45'];
        yield 'escapes in an extended class' => ['regex' => '/(?[\x41 | \x{42} | \101])/', 'roles' => 'delimiter[/] bracket[(?[] escape[\x41] whitespace[ ] bracket[|] whitespace[ ] escape[\x{42}] whitespace[ ] bracket[|] whitespace[ ] escape[\101] bracket[])] delimiter[/]', 'since' => '10.45'];
        yield 'types and a POSIX class in an extended class' => ['regex' => '/(?[\d + \p{Lu} - [:upper:]])/u', 'roles' => 'delimiter[/] bracket[(?[] class[\d] whitespace[ ] bracket[+] whitespace[ ] class[\p{Lu}] whitespace[ ] bracket[-] whitespace[ ] class[[:upper:]] bracket[])] delimiter[/] flag[u]', 'since' => '10.45'];
        yield 'an ampersand in a class of an extended class' => ['regex' => '/(?[[a&b]&[&]])/', 'roles' => 'delimiter[/] bracket[(?[] bracket[[] literal[a&b] bracket[]] bracket[&] bracket[[] literal[&] bracket[]] bracket[])] delimiter[/]', 'since' => '10.45'];
        yield 'a complement and parentheses in an extended class' => ['regex' => '/(?[ !([a] | [b]) ])/', 'roles' => 'delimiter[/] bracket[(?[] whitespace[ ] bracket[!(] bracket[[] literal[a] bracket[]] whitespace[ ] bracket[|] whitespace[ ] bracket[[] literal[b] bracket[]] bracket[)] whitespace[ ] bracket[])] delimiter[/]', 'since' => '10.45'];
        // A group's opening is its marker alone: the white space x skips and
        // a quote after it keep their role.
        yield 'a named group under x' => ['regex' => '/(?<year> \d{4})/x', 'roles' => 'delimiter[/] group[(?<] name[year] group[>] whitespace[ ] class[\d] quantifier[{4}] group[)] delimiter[/] flag[x]'];
        yield 'a named group on lines of its own' => ['regex' => "/(?P<year>\n  \\d{4}\n)/x", 'roles' => "delimiter[/] group[(?P<] name[year] group[>] whitespace[\n  ] class[\\d] quantifier[{4}] whitespace[\n] group[)] delimiter[/] flag[x]"];
        yield 'a quote in a group' => ['regex' => '/(\Qa\E)/', 'roles' => 'delimiter[/] group[(] quote[\Q] literal[a] quote[\E] group[)] delimiter[/]'];
        yield 'inline flags and white space' => ['regex' => '/(?x: a)/', 'roles' => 'delimiter[/] group[(?] flag[x] group[:] whitespace[ ] literal[a] group[)] delimiter[/]'];
        yield 'an atomic group of letters under x' => ['regex' => '/(*atomic: a )/x', 'roles' => 'delimiter[/] group[(*atomic:] whitespace[ ] literal[a] whitespace[ ] group[)] delimiter[/] flag[x]'];
    }

    /**
     * Without markup the tokens are the pattern: each byte in one token, in
     * order, none left out.
     */
    #[Test]
    #[DataProvider('provideCoveredPatterns')]
    public function test_tokenizer_covers_every_byte_without_overlap(string $regex): void
    {
        $offset = 0;
        foreach (self::tokenizer()->tokenize($regex) as $token) {
            $this->assertSame($offset, $token->offset, $regex);
            $this->assertGreaterThan(0, $token->length, $regex);
            $offset += $token->length;
        }

        $this->assertSame(\strlen($regex), $offset, $regex);
    }

    /**
     * @return iterable<string, array{regex: string}>
     */
    public static function provideCoveredPatterns(): iterable
    {
        foreach (self::provideRoles() as $name => ['regex' => $regex]) {
            yield $name => ['regex' => $regex];
        }

        foreach (self::provideInvalidPatterns() as $name => ['regex' => $regex]) {
            yield 'invalid: '.$name => ['regex' => $regex];
        }

        yield 'the empty pattern' => ['regex' => '//'];
        yield 'a multibyte literal under u' => ['regex' => '/é+/u'];
        yield 'a multibyte literal without u' => ['regex' => '/é+/'];
        yield 'invalid UTF-8 without u' => ['regex' => "/\xFF\xFE/"];
        yield 'a branch reset' => ['regex' => '/(?|(a)|(b))\1/'];
        yield 'a scan substring' => ['regex' => '/(a)(*scs:(1)a)/'];
        yield 'four levels of groups' => ['regex' => '/((((a))))/'];
        yield 'a bracket first in a class' => ['regex' => '/[]a][^]]/'];
        yield 'a quote in a class' => ['regex' => '/[\Q]\E]/'];
        yield 'an inline x in the middle' => ['regex' => "/a(?x) b # c\n/"];
        yield 'xx' => ['regex' => '/[ a ]/xx'];
        yield '# as the delimiter under x' => ['regex' => '#a\\# b#x'];
    }

    /**
     * Each pair of parentheses of a group, and of brackets of a class, shares
     * an id, the opening token carrying it and the closing one too; a group
     * counts the groups around it.
     */
    #[Test]
    public function test_pairs_and_depths(): void
    {
        $tokens = self::tokenizer()->tokenize('/((a)[b])(?:c)/');
        $pairs = [];
        foreach ($tokens as $token) {
            if (null !== $token->pair) {
                $pairs[] = \sprintf('%s@%d:%d/%s', substr('/((a)[b])(?:c)/', $token->offset, $token->length), $token->offset, $token->pair, $token->depth ?? '-');
            }
        }

        $this->assertSame(['(@1:1/1', '(@2:2/2', ')@4:2/2', '[@5:3/-', ']@7:3/-', ')@8:1/1', '(?:@9:4/1', ')@13:4/1'], $pairs);
    }

    /**
     * The parentheses of a reference or of a comment pair with nothing: they
     * are no group.
     */
    #[Test]
    public function test_the_parentheses_of_a_reference_or_a_comment_are_no_pair(): void
    {
        foreach (self::tokenizer()->tokenize('/(?<y>a)(?P=y)(?#c)/') as $token) {
            if (HighlightRole::Group !== $token->role) {
                $this->assertNull($token->pair, $token->role->value);
            }
        }

        $this->assertCount(2, array_filter(self::tokenizer()->tokenize('/(?<y>a)(?P=y)(?#c)/'), static fn (HighlightToken $token): bool => null !== $token->pair));
    }

    /**
     * An invalid pattern is shown whole: the token where it fails is marked,
     * with the message, and the rest keeps its roles.
     */
    #[Test]
    #[DataProvider('provideInvalidPatterns')]
    public function test_the_failing_token_of_an_invalid_pattern_is_marked(string $regex, string $failing): void
    {
        $this->assertFalse(EngineProbe::compiles($regex), 'Oracle: PCRE2 '.self::runtime().' refuses '.$regex.'.');

        $errors = [];
        foreach (self::tokenizer()->tokenize($regex) as $token) {
            if (HighlightRole::Error === $token->role) {
                $errors[] = substr($regex, $token->offset, $token->length);
                $this->assertNotSame('', (string) $token->message);
            } else {
                $this->assertNull($token->message);
            }
        }

        $this->assertSame([$failing], $errors);
    }

    /**
     * @return iterable<string, array{regex: string, failing: string}>
     */
    public static function provideInvalidPatterns(): iterable
    {
        yield 'a group left open' => ['regex' => '/a(b/', 'failing' => '('];
        yield 'a parenthesis closing nothing' => ['regex' => '/a)b/', 'failing' => ')'];
        yield 'a class left open after a group left open' => ['regex' => '/a(b[c/', 'failing' => '[c'];
        yield 'a class left open' => ['regex' => '/a[b/', 'failing' => '[b'];
        yield 'no delimiter' => ['regex' => 'abc', 'failing' => 'abc'];
        yield 'an unknown modifier' => ['regex' => '/a(b)/iZx', 'failing' => 'Z'];
        yield 'a quantifier first, then a group left open' => ['regex' => '/*(a/', 'failing' => '*'];
        yield 'a quantifier on a quantifier, then a group left open' => ['regex' => '/a{2}{3}(/', 'failing' => '{3}'];
        yield 'a group closed twice' => ['regex' => '/(a))(/', 'failing' => ')'];
        yield 'a group left open inside a closed one' => ['regex' => '/(a(b)/', 'failing' => '('];
        yield 'no closing delimiter' => ['regex' => '/abc', 'failing' => '/abc'];
        yield 'an unbounded lookbehind' => ['regex' => '/x(?<=a*)b/', 'failing' => '(?'];
        yield 'a quantifier whose numbers are out of order' => ['regex' => '/a{3,2}/', 'failing' => '{3,2}'];
        yield 'a reference to no group' => ['regex' => '/(a)\2b/', 'failing' => '\2'];
        yield 'a reference to no name' => ['regex' => '/(?<n>a)\k<m>b/', 'failing' => '\k<m>'];
        yield 'a code point named without u' => ['regex' => '/a\N{U+41}b/', 'failing' => '\N{U+41}'];
        // PCRE reports the first fault it meets, before the one the lexer
        // stops on: "numbers out of order in {} quantifier at offset 5".
        yield 'numbers out of order, then a class left open' => ['regex' => '/a{3,2}[/', 'failing' => '{3,2}'];
        yield 'numbers out of order, then a comment left open' => ['regex' => '/a{3,2}(?#/', 'failing' => '{3,2}'];
        yield 'a quantifier first, then a class left open' => ['regex' => '/*a[/', 'failing' => '*'];
        yield 'an unknown property, then a class left open' => ['regex' => '/\p{Foo}[/', 'failing' => '\p{Foo}'];
        // In a construct the lexer reads whole, the fault is marked, not
        // the construct.
        yield 'numbers out of order in an atomic group of letters' => ['regex' => '/(*atomic:a{3,2})/', 'failing' => '{3,2}'];
        yield 'numbers out of order in a script run' => ['regex' => '/(*sr:a{3,2})/', 'failing' => '{3,2}'];
        yield 'numbers out of order in a lookahead of letters' => ['regex' => '/(*pla:a{3,2})/', 'failing' => '{3,2}'];
        yield 'a reference to no name in an atomic group of letters' => ['regex' => '/(*atomic:(?<n>a)\k<m>)/', 'failing' => '\k<m>'];
        yield 'an unknown property in an extended class' => ['regex' => '/(?[ [a] & \p{Foo} ])/', 'failing' => '\p{Foo}'];
        yield 'an atomic group of letters left open' => ['regex' => '/(*atomic:a(b)/', 'failing' => '(*atomic:'];
        yield 'a group left open in an atomic group of letters left open' => ['regex' => '/(*atomic:a(b/', 'failing' => '('];
        yield 'numbers out of order in an atomic group of letters, then a class left open' => ['regex' => '/(*atomic:a{3,2})[/', 'failing' => '{3,2}'];
        // The first and the last token an extended class holds; PCRE names
        // its closing "])" where an operand is missing before it.
        yield 'an operator first in an extended class' => ['regex' => '/(?[&[a]])/', 'failing' => '&'];
        yield 'an unknown property first in an extended class' => ['regex' => '/(?[\p{Foo}&[a]])/', 'failing' => '\p{Foo}'];
        yield 'an unknown property last in an extended class' => ['regex' => '/(?[[a]&\p{Foo}])/', 'failing' => '\p{Foo}'];
        yield 'an operand missing before the end of an extended class' => ['regex' => '/(?[[a]&])/', 'failing' => '(?[[a]&])'];
        // Under the x the modifiers set, the fault in it is marked; under the
        // "(?x)" set before it, its text read alone is no pattern ("#["
        // opens a class), so the construct is marked whole.
        yield 'numbers out of order in an atomic group of letters under x' => ['regex' => "/(*atomic:#[\n a{3,2})/x", 'failing' => '{3,2}'];
        yield 'numbers out of order in an atomic group of letters after (?x)' => ['regex' => "/(?x)(*atomic:#[\n a{3,2})/", 'failing' => "(*atomic:#[\n a{3,2})"];
    }

    /**
     * What stands before a group the fault is in is read as the pattern it
     * would be alone: the groups before it, a comment and white space.
     */
    #[Test]
    public function test_what_stands_before_a_failing_group_keeps_its_roles(): void
    {
        // Oracle: the engine stops on the second star, reported at its
        // offset in PCRE2 10.40, 10.42 and 10.44, and at the offset after it
        // in 10.49.
        $this->assertMatchesRegularExpression('/quantifier does not follow a repeatable item at offset 1[01]$/', (string) EngineProbe::warning('/(?<n>a)(b**)/'));
        $this->assertMatchesRegularExpression('/quantifier does not follow a repeatable item at offset (?:9|10)$/', (string) EngineProbe::warning("/a # c\n(b**)/x"));

        $this->assertSame('delimiter[/] group[(?<] name[n] group[>] literal[a] group[)] group[(] literal[b] quantifier[*] error[*] group[)] delimiter[/]', self::roles('/(?<n>a)(b**)/'));
        $this->assertSame("delimiter[/] literal[a] whitespace[ ] comment[# c\n] group[(] literal[b] quantifier[*] error[*] group[)] delimiter[/] flag[x]", self::roles("/a # c\n(b**)/x"));
        $this->assertStringStartsWith('delimiter[/] group[(?<] name[n] group[>] literal[a] group[)]', self::roles('/(?<n>a)(b[/'));

        // A class closed before the group counts no more than a group
        // closed; where the lexer stops past the fault PCRE reports, on a
        // class left open, what stands before it is read alike.
        $this->assertMatchesRegularExpression('/quantifier does not follow a repeatable item at offset 1[34]$/', (string) EngineProbe::warning('/[a](?<n>b)(c**)/'));
        $this->assertMatchesRegularExpression('/quantifier does not follow a repeatable item at offset 1[01]$/', (string) EngineProbe::warning('/(?<n>a)(b**)[/'));

        $this->assertSame('delimiter[/] bracket[[] literal[a] bracket[]] group[(?<] name[n] group[>] literal[b] group[)] group[(] literal[c] quantifier[*] error[*] group[)] delimiter[/]', self::roles('/[a](?<n>b)(c**)/'));
        $this->assertSame('delimiter[/] group[(?<] name[n] group[>] literal[a] group[)] group[(] literal[b] quantifier[*] error[*] group[)] bracket[[] delimiter[/]', self::roles('/(?<n>a)(b**)[/'));

        // The parentheses that close pair; the class left open pairs with
        // nothing.
        $pairs = [];
        foreach (self::tokenizer()->tokenize('/(?<n>a)(b**)[/') as $token) {
            $pairs[] = substr('/(?<n>a)(b**)[/', $token->offset, $token->length).(null === $token->pair ? '' : '#'.$token->pair);
        }
        $this->assertSame(['/', '(?<#1', 'n', '>', 'a', ')#1', '(#2', 'b', '*', '*', ')#2', '[', '/'], $pairs);
    }

    /**
     * Where PCRE meets a fault before the one the lexer stops on, the
     * marker is on the first, with PCRE's message for it.
     */
    #[Test]
    public function test_the_marker_follows_the_first_fault_pcre_reports(): void
    {
        $this->assertStringContainsString('numbers out of order in {} quantifier at offset 5', (string) EngineProbe::warning('/a{3,2}[/'));

        $errors = array_values(array_filter(self::tokenizer()->tokenize('/a{3,2}[/'), static fn (HighlightToken $token): bool => HighlightRole::Error === $token->role));

        $this->assertCount(1, $errors);
        $this->assertSame([2, 5], [$errors[0]->offset, $errors[0]->length]);
        $this->assertStringContainsString('{3,2}', (string) $errors[0]->message);
        $this->assertSame('delimiter[/] literal[a] error[{3,2}] bracket[[] delimiter[/]', self::roles('/a{3,2}[/'));
    }

    /**
     * The pattern is read as its target engine reads it: before PCRE2 10.43
     * "{,3}" is no quantifier but four characters to match, as the engine
     * that runs the suite shows for its own version.
     */
    #[Test]
    public function test_a_quantifier_with_no_minimum_is_read_as_the_target_engine_reads_it(): void
    {
        $runtime = \PCRE_VERSION_MAJOR.'.'.\PCRE_VERSION_MINOR;
        $literal = version_compare($runtime, '10.43', '<');
        $this->assertSame($literal ? 1 : 0, preg_match('/^d{,3}$/', 'd{,3}'), 'Oracle: PCRE2 '.$runtime.' reads "{,3}" as text before 10.43.');
        $this->assertSame($literal ? 0 : 1, preg_match('/^d{,3}$/', 'dd'), 'Oracle: PCRE2 '.$runtime.' repeats "d" from 10.43.');

        $this->assertSame($literal ? 'delimiter[/] literal[d{,3}] delimiter[/]' : 'delimiter[/] literal[d] quantifier[{,3}] delimiter[/]', self::roles('/d{,3}/', $runtime));
        $this->assertSame('delimiter[/] literal[d{,3}] delimiter[/]', self::roles('/d{,3}/', '10.42'));
        $this->assertSame('delimiter[/] literal[d] quantifier[{,3}] delimiter[/]', self::roles('/d{,3}/', '10.43'));
    }

    /**
     * Before PCRE2 10.45 "(?[" opens no extended class: the pattern is
     * invalid, and its failing character is marked.
     */
    #[Test]
    public function test_an_extended_class_is_marked_where_the_target_engine_refuses_it(): void
    {
        $runtime = \PCRE_VERSION_MAJOR.'.'.\PCRE_VERSION_MINOR;
        $this->assertSame(version_compare($runtime, '10.45', '>='), EngineProbe::compiles('/(?[ [a-z] ])/'), 'Oracle: PCRE2 '.$runtime.' and the extended class.');

        $this->assertStringContainsString('group[(?] error[[]', self::roles('/(?[ [a-z] ])/', '10.44'));
        $this->assertStringStartsWith('delimiter[/] bracket[(?[]', self::roles('/(?[ [a-z] ])/', '10.45'));
    }

    /**
     * A modifier PHP refuses fails alone: the modifiers after it keep
     * their role, and the white space PHP skips among them stays white
     * space.
     */
    #[Test]
    public function test_the_modifiers_after_a_refused_one_keep_their_role(): void
    {
        $this->assertSame("Unknown modifier 'Z'", self::modifierWarning('/a(b)/iZ x'));
        $this->assertNull(self::modifierWarning('/a(b)/i x'), 'Oracle: PHP skips the white space among the modifiers.');

        $this->assertSame('delimiter[/] literal[a] group[(] literal[b] group[)] delimiter[/] flag[i] error[Z] whitespace[ ] flag[x]', self::roles('/a(b)/iZ x'));
    }

    /**
     * After a modifier PHP refuses, each character is a token of its own,
     * two, three or four bytes long: a byte that opens none, or that ends
     * the pattern before its character does, is one alone.
     */
    #[Test]
    public function test_each_modifier_after_a_refused_one_is_a_whole_character(): void
    {
        $regex = "/a/é\u{A0}\u{800}€😀\xC3x\xA9\xE2\x82";
        $this->assertNotNull(self::modifierWarning($regex), 'Oracle: PHP refuses the modifier.');

        $modifiers = [];
        foreach (self::tokenizer()->tokenize($regex) as $token) {
            if ($token->offset >= 3) {
                $modifiers[] = $token->role->value.'['.substr($regex, $token->offset, $token->length).']';
            }
        }

        $this->assertSame(['error[é]', "flag[\u{A0}]", "flag[\u{800}]", 'flag[€]', 'flag[😀]', "flag[\xC3]", 'flag[x]', "flag[\xA9]", "flag[\xE2]", "flag[\x82]"], $modifiers);
    }

    /**
     * A token ends on a character boundary: a modifier PHP refuses is a
     * whole character, and under u the failing token of a body is too.
     * Without u, where PCRE reads bytes, the last byte fails alone.
     */
    #[Test]
    public function test_a_failing_token_is_a_whole_character(): void
    {
        $this->assertStringContainsString('missing ) after (?# comment at offset 7', (string) EngineProbe::warning('/(?#abé/u'));
        $this->assertNotNull(self::modifierWarning('/a/éx'), 'Oracle: PHP refuses the modifier.');

        $this->assertSame('delimiter[/] comment[(?#] literal[ab] error[é] delimiter[/] flag[u]', self::roles('/(?#abé/u'));
        $this->assertSame('delimiter[/] keyword[(*UTF)] comment[(?#] literal[ab] error[é] delimiter[/]', self::roles('/(*UTF)(?#abé/'), 'The leading option reads code points.');
        $this->assertSame('delimiter[/] literal[a] delimiter[/] error[é] flag[x]', self::roles('/a/éx'));
        $this->assertSame("delimiter[/] comment[(?#] literal[ab\xC3] error[\xA9] delimiter[/]", self::roles('/(?#abé/'));
    }

    /**
     * The empty string holds no token.
     */
    #[Test]
    public function test_the_empty_string_holds_no_token(): void
    {
        $this->assertSame([], self::tokenizer()->tokenize(''));
    }

    /**
     * In an extended class, "&" inside a class is a character, and "&"
     * between two classes intersects them: "(?[[a&b]&[&]])" matches "&"
     * alone. Only the operator takes the role of the brackets.
     */
    #[Test]
    public function test_an_ampersand_in_a_class_of_an_extended_class_is_a_character(): void
    {
        $regex = '/(?[[a&b]&[&]])/';
        if (version_compare(self::runtime(), '10.45', '>=')) {
            $this->assertSame([1, 0, 0], array_map(static fn (string $subject): int|false => preg_match($regex, $subject), ['&', 'a', 'b']), 'Oracle: PCRE2 '.self::runtime().' matches "&" and neither "a" nor "b".');
        }

        $this->assertSame('delimiter[/] bracket[(?[] bracket[[] literal[a&b] bracket[]] bracket[&] bracket[[] literal[&] bracket[]] bracket[])] delimiter[/]', self::roles($regex));
    }

    /**
     * An escape of an extended class is one token, a multibyte character
     * it escapes included.
     */
    #[Test]
    public function test_an_escaped_multibyte_character_in_an_extended_class_is_one_token(): void
    {
        if (version_compare(self::runtime(), '10.45', '>=')) {
            $this->assertSame(1, preg_match('/(?[\é])/u', 'é'), 'Oracle: PCRE2 '.self::runtime().' reads the escaped "é" as one character.');
        }

        $escapes = array_values(array_filter(self::tokenizer()->tokenize('/(?[\é])/u'), static fn (HighlightToken $token): bool => HighlightRole::Escape === $token->role));

        $this->assertCount(1, $escapes);
        $this->assertSame([4, 3], [$escapes[0]->offset, $escapes[0]->length]);
    }

    /**
     * What a construct is does not hang on where it stands: read after a
     * comment, each token is the one it is at the start, moved by the
     * comment's length.
     */
    #[Test]
    #[DataProvider('provideShiftedPatterns')]
    public function test_a_construct_reads_alike_wherever_it_stands(string $regex): void
    {
        $shifted = $regex[0].'(?#z)'.substr($regex, 1);
        $this->assertSame(EngineProbe::compiles($regex), EngineProbe::compiles($shifted), 'Oracle: PCRE2 reads '.$shifted.' as it reads '.$regex.'.');

        $tokens = self::tokenizer()->tokenize($regex);
        $moved = self::tokenizer()->tokenize($shifted);

        $this->assertSame(self::shape(\array_slice($tokens, 0, 1), 0), self::shape(\array_slice($moved, 0, 1), 0), 'The opening delimiter.');
        $this->assertSame(['comment@1+5'], self::shape(\array_slice($moved, 1, 1), 0));
        $this->assertSame(self::shape(\array_slice($tokens, 1), 0), self::shape(\array_slice($moved, 2), 5));
    }

    /**
     * @return iterable<string, array{regex: string}>
     */
    public static function provideShiftedPatterns(): iterable
    {
        foreach (self::provideRoles() as $name => $row) {
            // A verb that starts the pattern, white space before the
            // delimiter, or "#" as the delimiter, cannot have a comment
            // before it.
            if (!str_starts_with($row['regex'], '/(*') && !str_starts_with($row['regex'], ' ') && !str_starts_with($row['regex'], '#') && version_compare(self::runtime(), $row['since'] ?? '10.30', '>=')) {
                yield $name => ['regex' => $row['regex']];
            }
        }

        foreach (self::provideInvalidPatterns() as $name => ['regex' => $regex]) {
            if (str_starts_with($regex, '/') && str_ends_with($regex, '/')) {
                yield 'invalid: '.$name => ['regex' => $regex];
            }
        }

        yield 'a DEFINE group after a group' => ['regex' => '/(a)(?(DEFINE)(?<n>x))/'];
        yield 'groups inside an atomic group' => ['regex' => '/b(*atomic:a(c)(?:d))e/'];
        yield 'a script run with a group' => ['regex' => '/b(*sr:(a)c)/'];
        yield 'white space under x inside groups' => ['regex' => '/(a b (c d))/x'];
        yield 'a condition on a named group' => ['regex' => "/(?<n>a)(?(<n>)b|c)(?('n')d)/"];
    }

    /**
     * "(*atomic:...)" is one lexer token: its parentheses still pair, and the
     * groups it holds count it.
     */
    #[Test]
    public function test_an_alpha_group_pairs_and_counts_as_a_group(): void
    {
        $regex = '/b(*atomic:a(c)(*napla:d))e(*atomic:)/';
        $this->assertTrue(EngineProbe::compiles($regex), 'Oracle: PCRE2 compiles '.$regex.'.');

        $this->assertSame(['(*atomic:@2:1/1', '(@12:2/2', ')@14:2/2', '(*napla:@15:3/2', ')@24:3/2', ')@25:1/1', '(*atomic:@27:4/1', ')@36:4/1'], self::pairs($regex));

        // A script run is no group: the groups it holds count from the
        // depth it stands at.
        $this->assertSame(['(@7:1/1', ')@9:1/1'], self::pairs('/b(*sr:(a)c)/'));
        $this->assertSame(['(@1:1/1', '(@7:2/2', ')@9:2/2', ')@12:1/1'], self::pairs('/((*sr:(a)c))/'));
    }

    /**
     * Past the nesting limit the tree is not read: the lexer's roles stay,
     * and nothing is marked, as the pattern is no invalid one.
     */
    #[Test]
    public function test_a_pattern_past_the_nesting_limit_keeps_the_lexer_roles(): void
    {
        $regex = '/'.str_repeat('(', 5).'a(?#c)'.str_repeat(')', 5).'/';
        $this->assertSame(1, preg_match($regex, 'a'), 'Oracle: PCRE2 compiles '.$regex.'.');
        $tokens = (new SourceTokenizer(RegexParser::create(['cache' => null, 'max_nesting_depth' => 3])))->tokenize($regex);

        $this->assertSame([], array_values(array_filter($tokens, static fn (HighlightToken $token): bool => HighlightRole::Error === $token->role)));
        $this->assertSame(HighlightRole::Group, $tokens[1]->role);

        // The lexer pairs the parentheses of the comment: it is a comment
        // whole, which carries no pair.
        $comments = array_values(array_filter($tokens, static fn (HighlightToken $token): bool => HighlightRole::Comment === $token->role));
        $this->assertCount(1, $comments);
        $this->assertSame(['(?#c)', null], [substr($regex, $comments[0]->offset, $comments[0]->length), $comments[0]->pair]);
    }

    private static function modifierWarning(string $regex): ?string
    {
        $warning = EngineProbe::warning($regex);

        return null === $warning ? null : (string) preg_replace('/^preg_match\(\): /', '', $warning);
    }

    private static function runtime(): string
    {
        return \PCRE_VERSION_MAJOR.'.'.\PCRE_VERSION_MINOR;
    }

    /**
     * Each token as its role, its offset less $shift and its length, then
     * its depth, the rank of its pair among the pairs, and whether it
     * carries a message.
     *
     * @param list<HighlightToken> $tokens
     *
     * @return list<string>
     */
    private static function shape(array $tokens, int $shift): array
    {
        $ranks = [];
        $shape = [];
        foreach ($tokens as $token) {
            $line = \sprintf('%s@%d+%d', $token->role->value, $token->offset - $shift, $token->length);
            if (null !== $token->depth) {
                $line .= '/depth '.$token->depth;
            }
            if (null !== $token->pair) {
                $ranks[$token->pair] ??= \count($ranks) + 1;
                $line .= '/pair '.$ranks[$token->pair];
            }
            if (null !== $token->message) {
                $line .= '/message';
            }
            $shape[] = $line;
        }

        return $shape;
    }

    /**
     * Each token that carries a pair: its text, offset, pair and depth.
     *
     * @return list<string>
     */
    private static function pairs(string $regex): array
    {
        $pairs = [];
        foreach (self::tokenizer()->tokenize($regex) as $token) {
            if (null !== $token->pair) {
                $pairs[] = \sprintf('%s@%d:%d/%s', substr($regex, $token->offset, $token->length), $token->offset, $token->pair, $token->depth ?? '-');
            }
        }

        return $pairs;
    }

    /**
     * The rows read the pattern as PCRE2 10.49 does, whatever engine runs
     * the suite: a quantifier with no minimum and an extended class are
     * newer than some of them.
     */
    private static function tokenizer(string $pcreVersion = '10.49'): SourceTokenizer
    {
        return new SourceTokenizer(RegexParser::create(['cache' => null, 'pcre_version' => $pcreVersion]));
    }

    private static function roles(string $regex, string $pcreVersion = '10.49'): string
    {
        $parts = [];
        $last = null;
        foreach (self::tokenizer($pcreVersion)->tokenize($regex) as $token) {
            $text = substr($regex, $token->offset, $token->length);
            if (null !== $last && $last['role'] === $token->role && null === $last['pair'] && null === $token->pair) {
                $last['text'] .= $text;
                $parts[\count($parts) - 1] = $last;

                continue;
            }

            $last = ['role' => $token->role, 'text' => $text, 'pair' => $token->pair];
            $parts[] = $last;
        }

        return implode(' ', array_map(static fn (array $part): string => $part['role']->value.'['.$part['text'].']', $parts));
    }
}
