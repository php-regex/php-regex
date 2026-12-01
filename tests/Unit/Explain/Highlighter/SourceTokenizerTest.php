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
    public function test_tokenizer_assigns_each_role(string $regex, string $roles): void
    {
        $this->assertSame($roles, self::roles($regex));
    }

    /**
     * @return iterable<string, array{regex: string, roles: string}>
     */
    public static function provideRoles(): iterable
    {
        yield 'delimiters and flags' => ['regex' => '/foo/iu', 'roles' => 'delimiter[/] literal[foo] delimiter[/] flag[iu]'];
        yield 'paired delimiters' => ['regex' => '{a{2}}x', 'roles' => 'delimiter[{] literal[a] quantifier[{2}] delimiter[}] flag[x]'];
        yield 'white space around the delimiters' => ['regex' => " #a#i \n", 'roles' => "whitespace[ ] delimiter[#] literal[a] delimiter[#] flag[i] whitespace[ \n]"];
        yield 'an escaped dot' => ['regex' => '/a\.b/', 'roles' => 'delimiter[/] literal[a] escape[\.] literal[b] delimiter[/]'];
        yield 'an escaped delimiter' => ['regex' => '#a\#b#', 'roles' => 'delimiter[#] literal[a] escape[\#] literal[b] delimiter[#]'];
        yield 'coded characters' => ['regex' => '/\n\x41\x{263A}\o{101}\N{U+41}\cA\101/', 'roles' => 'delimiter[/] escape[\n\x41\x{263A}\o{101}\N{U+41}\cA\101] delimiter[/]'];
        yield 'a quoted run' => ['regex' => '/\Qa.b\E+/', 'roles' => 'delimiter[/] quote[\Q] literal[a.b] quote[\E] quantifier[+] delimiter[/]'];
        yield 'character types and properties' => ['regex' => '/.\d\w\R\X\pL\p{Lu}/u', 'roles' => 'delimiter[/] class[.\d\w\R\X\pL\p{Lu}] delimiter[/] flag[u]'];
        yield 'a class with a range and a type' => ['regex' => '/[^a-z\d]/', 'roles' => 'delimiter[/] bracket[[^] literal[a] bracket[-] literal[z] class[\d] bracket[]] delimiter[/]'];
        yield 'a POSIX class' => ['regex' => '/[[:alpha:]_]/', 'roles' => 'delimiter[/] bracket[[] class[[:alpha:]] literal[_] bracket[]] delimiter[/]'];
        yield 'a named group' => ['regex' => '/(?<year>\d{4})/', 'roles' => 'delimiter[/] group[(?<] name[year] group[>] class[\d] quantifier[{4}] group[)] delimiter[/]'];
        yield 'a quoted name' => ['regex' => "/(?'y'a)/", 'roles' => "delimiter[/] group[(?'] name[y] group['] literal[a] group[)] delimiter[/]"];
        yield 'inline flags' => ['regex' => '/(?i-m:a)/', 'roles' => 'delimiter[/] group[(?] flag[i] group[-] flag[m] group[:] literal[a] group[)] delimiter[/]'];
        yield 'group types' => ['regex' => '/(?:a)(?=b)(?<!c)(?>d)(?|e)/', 'roles' => 'delimiter[/] group[(?:] literal[a] group[)] group[(?=] literal[b] group[)] group[(?<!] literal[c] group[)] group[(?>] literal[d] group[)] group[(?|] literal[e] group[)] delimiter[/]'];
        yield 'references to a name' => ['regex' => '/(?<y>a)(?P=y)\k<y>\k{y}(?&y)\g<y>/', 'roles' => 'delimiter[/] group[(?<] name[y] group[>] literal[a] group[)] reference[(?P=] name[y] reference[)\k<] name[y] reference[>\k{] name[y] reference[}(?&] name[y] reference[)\g<] name[y] reference[>] delimiter[/]'];
        yield 'references to a number' => ['regex' => '/(a)\1\g{-1}(?1)(?R)/', 'roles' => 'delimiter[/] group[(] literal[a] group[)] reference[\1\g{] name[-1] reference[}(?] name[1] reference[)(?R)] delimiter[/]'];
        yield 'quantifiers' => ['regex' => '/a*b+?c{2,}+d{,3}/', 'roles' => 'delimiter[/] literal[a] quantifier[*] literal[b] quantifier[+?] literal[c] quantifier[{2,}+] literal[d] quantifier[{,3}] delimiter[/]'];
        yield 'anchors and assertions' => ['regex' => '/^\A\b\B\G\K\z\Z$/', 'roles' => 'delimiter[/] anchor[^\A\b\B\G\K\z\Z$] delimiter[/]'];
        yield 'an alternation' => ['regex' => '/a|b/', 'roles' => 'delimiter[/] literal[a] alternation[|] literal[b] delimiter[/]'];
        yield 'verbs' => ['regex' => '/(*UTF)(*SKIP)a/', 'roles' => 'delimiter[/] keyword[(*UTF)(*SKIP)] literal[a] delimiter[/]'];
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
        yield 'an extended class' => ['regex' => '/(?[ [a-z] & [aeiou] ])/', 'roles' => 'delimiter[/] bracket[(?[] whitespace[ ] bracket[[] literal[a] bracket[-] literal[z] bracket[]] whitespace[ ] bracket[&] whitespace[ ] bracket[[] literal[aeiou] bracket[]] whitespace[ ] bracket[])] delimiter[/]'];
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
        $this->assertSame(version_compare($runtime, '10.45', '<') ? false : 1, @preg_match('/(?[ [a-z] ])/', 'a'), 'Oracle: PCRE2 '.$runtime.' and the extended class.');

        $this->assertStringContainsString('group[(?] error[[]', self::roles('/(?[ [a-z] ])/', '10.44'));
        $this->assertStringStartsWith('delimiter[/] bracket[(?[]', self::roles('/(?[ [a-z] ])/', '10.45'));
    }

    /**
     * Past the nesting limit the tree is not read: the lexer's roles stay,
     * and nothing is marked, as the pattern is no invalid one.
     */
    #[Test]
    public function test_a_pattern_past_the_nesting_limit_keeps_the_lexer_roles(): void
    {
        $regex = '/'.str_repeat('(', 5).'a'.str_repeat(')', 5).'/';
        $tokens = (new SourceTokenizer(RegexParser::create(['cache' => null, 'max_recursion_depth' => 3])))->tokenize($regex);

        $this->assertSame([], array_values(array_filter($tokens, static fn (HighlightToken $token): bool => HighlightRole::Error === $token->role)));
        $this->assertSame(HighlightRole::Group, $tokens[1]->role);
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
