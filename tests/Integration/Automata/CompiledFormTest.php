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

namespace PHPRegex\Tests\Integration\Automata;

use PHPRegex\Automata\Transform\CompiledForm;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rewrite the engine compiles as it compiles the pattern is read alike by
 * its JIT, whatever that JIT misreads. One it compiles otherwise is not, and
 * the JIT of some release may part the two.
 */
final class CompiledFormTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.44', '10.49'];

    private const EVERY_RELEASE = ['10.35', '10.37', '10.42', '10.44', '10.49', '10.50'];

    /**
     * @param string       $subject one both match
     * @param list<string> $misread the releases whose JIT finds nothing with either (JitReadings)
     */
    #[Test]
    #[DataProvider('provideSpellings')]
    public function test_another_spelling_has_the_form_of_the_pattern(string $pattern, string $rewrite, string $subject, array $misread): void
    {
        // Oracle: the interpreter finds the subject with both, and the JIT
        // with both or with neither.
        foreach ([$pattern, $rewrite] as $read) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($read), $subject), $read);
            if (self::runsTheJit() && self::isKnownFor($misread)) {
                $this->assertSame(self::runsOneOf($misread) ? 0 : 1, JitInAFreshProcess::matched($read, $subject), $read.', PCRE2 '.\PCRE_VERSION);
            }
        }

        $this->assertSame(self::form($pattern), self::form($rewrite));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, misread: list<string>}>
     */
    public static function provideSpellings(): iterable
    {
        // Each stands where the JIT of 10.35 to 10.42 loses the match.
        $rows = [
            'a class of one character' => ['/(?:19|1)[9]+99/', '/(?:19|1)9+99/', '1999'],
            'an escaped character' => ['/(?:19|1)\x39+99/', '/(?:19|1)9+99/', '1999'],
            'an escaped character in a class' => ['/(?:19|1)[\x30-9_]+99/', '/(?:19|1)[0-9_]+99/', '1999'],
            'an escaped byte' => ["/(?:1\xE9|1)\xE9+\xE9\xE9/", '/(?:1\xE9|1)\xE9+\xE9\xE9/', "1\xE9\xE9\xE9"],
            'an escaped character past ASCII' => ['/(?:1é|1)é+éé/u', '/(?:1\x{E9}|1)\x{E9}+\x{E9}\x{E9}/u', '1ééé'],
            'a control character' => ['/(?:1\cA|1)\cA+\cA\cA/', '/(?:1\x01|1)\x01+\x01\001/', "1\x01\x01\x01"],
            'an escape a class needs no longer' => ['/(?:19|1)[^\[]+99/', '/(?:19|1)[^[]+99/', '1999'],
            'a property in braces' => ['/(?:19|1)\p{N}+99/u', '/(?:19|1)\pN+99/u', '1999'],
            'a property refused another way' => ['/(?:19|1)\P{L}+99/u', '/(?:19|1)\p{^L}+99/u', '1999'],
            'a property refused twice' => ['/(?:19|1)[\P{^N}_]+99/u', '/(?:19|1)[\pN_]+99/u', '1999'],
            'a group counted once' => ['/(?:19|1){1}\d+99/', '/(?:19|1)\d+99/', '1999'],
            'a comment' => ['/(?:19|1)(?#c)\d+99/', '/(?:19|1)\d+99/', '1999'],
            'the space x drops' => ['/(?:19|1) \d+ 99/x', '/(?:19|1)\d+99/', '1999'],
            'a modifier nothing reads' => ['/(?:19|1)\d+99/m', '/(?:19|1)\d+99/', '1999'],
            'a name written another way' => ['/(?P<n>19|1)\d+99/', '/(?<n>19|1)\d+99/', '1999'],
            'a reference written another way' => ['/(?:19|1)\d+99(?:(x)\1)?/', '/(?:19|1)\d+99(?:(x)\g{1})?/', '1999'],
            'a reference written without braces' => ['/(?:19|1)\d+99(?:(x)\g1)?/', '/(?:19|1)\d+99(?:(x)\1)?/', '1999'],
            'a reference by name written another way' => ['/(?:19|1)\d+99(?:(?<gk>x)\k<gk>)?/', '/(?:19|1)\d+99(?:(?<gk>x)\k{gk})?/', '1999'],
            'a character of a condition and of its branches' => ['/(?:19|1)\d+99(?(?=[x])[x]|\x79?)/', '/(?:19|1)\d+99(?(?=x)x|y?)/', '1999'],
            'a reference by name in quotes' => ["/(?:19|1)\\d+99(?:(?<n>x)\\k'n')?/", '/(?:19|1)\d+99(?:(?<n>x)\g{n})?/', '1999'],
        ];
        foreach ($rows as $name => [$pattern, $rewrite, $subject]) {
            yield $name => ['pattern' => $pattern, 'rewrite' => $rewrite, 'subject' => $subject, 'misread' => self::BEFORE_10_43];
        }

        yield 'a character of a group a call runs' => ['pattern' => '/(?(DEFINE)(?<n>[x]))(?:19|1)\d+99(?&n)?/', 'rewrite' => '/(?(DEFINE)(?<n>x))(?:19|1)\d+99(?&n)?/', 'subject' => '1999', 'misread' => []];
        yield 'a class of one character, before a prune' => ['pattern' => '/b+?(*PRUNE)a[b]/', 'rewrite' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'misread' => self::BEFORE_10_50];
        yield 'a class of one character, before a type counted under UTF' => ['pattern' => '/(?:ab|[b])\w{2}/u', 'rewrite' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'misread' => ['10.49']];
        yield 'a class of one character, before a property' => ['pattern' => '/aaa[a][\pL]?/', 'rewrite' => '/aaaa[\pL]?/', 'subject' => 'aaaa', 'misread' => self::EVERY_RELEASE];
    }

    /**
     * A scan reads what the groups it names matched.
     */
    #[Test]
    public function test_a_scan_of_another_group_has_another_form(): void
    {
        if (PcreTarget::runtime()->pcreAtLeast('10.45')) {
            $this->assertSame([1, 1, 0], [preg_match('/(a)(b)(*scs:(1)a)/', 'ab'), preg_match('/(a)(b)(*scs:(1)[a])/', 'ab'), preg_match('/(a)(b)(*scs:(2)a)/', 'ab')], 'Oracle: the first group matched "a", the second one "b".');
        }

        // An older release reads "(*scs:...)" as a verb it does not know.
        $this->assertNotSame(self::form('/(a)(b)(*scs:(1)a)/', '10.45'), self::form('/(a)(b)(*scs:(2)a)/', '10.45'));
        $this->assertSame(self::form('/(a)(b)(*scs:(1)a)/', '10.45'), self::form('/(a)(b)(*scs:(1)[a])/', '10.45'));

        // Before 10.45, everything above but the oracle has run.
        $this->requiresPcre2('10.45', 'a scan of what a group matched');
    }

    /**
     * @param string       $subject one both match
     * @param list<string> $parted  the releases whose JIT finds the subject with one alone (JitReadings)
     */
    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_a_rewrite_the_engine_compiles_otherwise_has_another_form(string $pattern, string $rewrite, string $subject, array $parted): void
    {
        // Oracle: the interpreter finds the subject with both.
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($rewrite), $subject));
        if (self::runsTheJit() && self::isKnownFor($parted)) {
            $this->assertSame(self::runsOneOf($parted), JitInAFreshProcess::matched($pattern, $subject) !== JitInAFreshProcess::matched($rewrite, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        $this->assertNotSame(self::form($pattern), self::form($rewrite));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, parted: list<string>}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'a class written as a type' => ['pattern' => '/a{4}[0-9][\pL]?/', 'rewrite' => '/a{4}\d[\pL]?/', 'subject' => 'aaaa1', 'parted' => ['10.49', '10.50']];
        yield 'a choice of single characters written as a class' => ['pattern' => '/(?:19|1)(x|(x|(x|(x|(1|9)))))9+9/', 'rewrite' => '/(?:19|1)(x|(x|(x|(x|([19])))))9+9/', 'subject' => '1999', 'parted' => ['10.35']];
        yield 'a choice of single characters written as a class, beside a count' => ['pattern' => '/[^b]aa\X{3}|(a|b)1b/', 'rewrite' => '/[^b]aa\X{3}|([ab])1b/', 'subject' => 'a1b', 'parted' => ['10.49']];
        yield 'brackets taken out of a repeat' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'parted' => self::BEFORE_10_43];
        yield 'brackets taken out of a count' => ['pattern' => '/x?a(?:\h){2}/', 'rewrite' => '/x?a\h{2}/', 'subject' => 'a  ', 'parted' => ['10.49']];
        yield 'an item repeated no time taken out' => ['pattern' => '/(?:19|1)(?:x){0}\d+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'parted' => self::BEFORE_10_43];
        yield 'alternatives in another order' => ['pattern' => '/(?:1|19)\d+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'parted' => self::BEFORE_10_43];
        yield 'a choice between a character and itself' => ['pattern' => '/(?:19|1)(?:9|9)+99/', 'rewrite' => '/(?:19|1)(?:9)+99/', 'subject' => '1999', 'parted' => []];
        yield 'an option on a group' => ['pattern' => '/(?:19|1)(?i:\d)+99/', 'rewrite' => '/(?:19|1)\d+99/', 'subject' => '1999', 'parted' => self::BEFORE_10_43];

        // The engine compiles these otherwise too, and no JIT was seen to
        // part them, 10.35 to 10.50.
        $rows = [
            'a capture taken out' => ['/(19|1)\d+99/', '/(?:19|1)\d+99/', '1999'],
            'an alternative taken out' => ['/(?:19|1|19)\d+99/', '/(?:19|1)\d+99/', '1999'],
            'an alternative that ends further on' => ['/(?:a|b)c/', '/(?:a|bc)/', 'bc'],
            'an alternative that takes the character the other starts with' => ['/(?:a|bc)/', '/(?:ab|c)/', 'abc'],
            'a group a call runs that ends further on' => ['/(?(DEFINE)(?<n>x)y)(?:19|1)\d+99(?&n)?/', '/(?(DEFINE)(?<n>xy))(?:19|1)\d+99(?&n)?/', '1999'],
            'a condition that takes the character after it' => ['/(?:19|1)\d+99(x)?(?(1)y)z?/', '/(?:19|1)\d+99(x)?(?(1)yz?)/', '1999'],
            'an empty branch where a condition fails' => ['/(?:19|1)\d+99(x)?(?(1)y)/', '/(?:19|1)\d+99(x)?(?(1)y|)/', '1999'],
            'another group asked' => ['/(?:19|1)\d+99(x)?(z)?(?(1)y)/', '/(?:19|1)\d+99(x)?(z)?(?(2)y)/', '1999'],
            'another count' => ['/(?:19|1)\d{2,}99/', '/(?:19|1)\d+99/', '19999'],
            'another type repeated' => ['/(?:19|1)\d+99/', '/(?:19|1)\w+99/', '1999'],
            'a group that ends further on' => ['/x?(?:b[^b]+)a/', '/x?(?:b[^b]+a)/', 'bca'],
            'another item repeated' => ['/(?:19|1)[9_]+99/', '/(?:19|1)[9_x]+99/', '1999'],
            'a class counted, written as a type' => ['/(?:19|1)[0-9]{2,}99/', '/(?:19|1)\d{2,}99/', '19999'],
            'a character written twice in a class' => ['/(?:19|1)[99]+99/', '/(?:19|1)[9]+99/', '1999'],
            'a letter written twice in a class, caselessly' => ['/(?:19|1)[aa]?\d+99/i', '/(?:19|1)[a]?\d+99/i', '1999'],
            'a character refused twice' => ['/(?:19|1)[^aa]+99/', '/(?:19|1)[^a]+99/', '1999'],
            'a class written as a choice of its characters' => ['/(?:19|1)([9_])+99/', '/(?:19|1)(9|_)+99/', '1999'],
            'a group under another option' => ['/(?:19|1)(?i:9)+99/', '/(?:19|1)(?s:9)+99/', '1999'],
            'a count that ends further on' => ['/(?:19|1)\d{1,3}99/', '/(?:19|1)\d{1,4}99/', '1999'],
            'a class that takes the character after it' => ['/[ab]c/', '/[abc]/', 'ac'],
            'a character refused' => ['/[^a]/', '/a/', 'ab'],
            'a class refused' => ['/(?:19|1)[ab]*99/', '/(?:19|1)[^ab]*99/', '1999'],
            'a range written as its two ends' => ['/(?:19|1)[0-9]*99/', '/(?:19|1)[09]*99/', '1999'],
            'a range that ends further on' => ['/(?:19|1)[0-8]*99/', '/(?:19|1)[0-9]*99/', '1999'],
            'the other case of a letter, in a class' => ['/(?:19|1)[aA]?\d+99/', '/(?:19|1)[Aa]?\d+99/', '1999'],
        ];
        foreach ($rows as $name => [$pattern, $rewrite, $subject]) {
            yield $name => ['pattern' => $pattern, 'rewrite' => $rewrite, 'subject' => $subject, 'parted' => []];
        }
    }

    /**
     * The form tells apart what the engine compiles alike too: the members
     * of a class go in the order they are written, a possessive count of one
     * is atomic on a group, PCRE2 makes a repeat possessive by itself where
     * nothing after it takes its characters, and the name of a group is no
     * part of its code.
     */
    #[Test]
    #[DataProvider('provideWhatTheEngineCompilesAlike')]
    public function test_the_form_keeps_apart_what_the_engine_compiles_alike(string $pattern, string $rewrite, string $subject): void
    {
        // Oracle: both find the subject, and the JIT reads them alike.
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern($pattern), $subject), preg_match(PcreInterpreter::pattern($rewrite), $subject)]);
        if (self::runsTheJit()) {
            $this->assertSame(JitInAFreshProcess::matched($pattern, $subject), JitInAFreshProcess::matched($rewrite, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        $this->assertNotSame(self::form($pattern), self::form($rewrite));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string}>
     */
    public static function provideWhatTheEngineCompilesAlike(): iterable
    {
        yield 'a class in another order' => ['pattern' => '/(?:19|1)[9_]+99/', 'rewrite' => '/(?:19|1)[_9]+99/', 'subject' => '1999'];
        yield 'a group of another name' => ['pattern' => '/(?<n>a)/', 'rewrite' => '/(?<m>a)/', 'subject' => 'a'];
        yield 'a character counted once, possessively' => ['pattern' => '/(?:19|1)9{1}+\d+9/', 'rewrite' => '/(?:19|1)9\d+9/', 'subject' => '19999'];
        yield 'a repeat made possessive where the pattern ends' => ['pattern' => '/(?:19|1)\d*/', 'rewrite' => '/(?:19|1)\d*+/', 'subject' => '1999'];
    }

    /**
     * With its options, a pattern has another form under a modifier only
     * where something in it reads the modifier, or where PCRE2 compiles a
     * character otherwise under it, as a digit under "i".
     */
    #[Test]
    #[DataProvider('provideModifiers')]
    public function test_a_modifier_counts_where_the_pattern_reads_it(string $pattern, string $modifier, string $subject, bool $alike, bool $counts): void
    {
        $this->assertSame($alike, self::found($pattern, $subject) === self::found($pattern.$modifier, $subject), 'Oracle.');

        $this->assertSame($counts, CompiledForm::withItsOptions(self::tree($pattern)) !== CompiledForm::withItsOptions(self::tree($pattern.$modifier)));
    }

    /**
     * @return iterable<string, array{pattern: string, modifier: string, subject: string, alike: bool, counts: bool}>
     */
    public static function provideModifiers(): iterable
    {
        yield 'm with a start' => ['pattern' => '/^b/', 'modifier' => 'm', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 'm with an end' => ['pattern' => '/a$/', 'modifier' => 'm', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 'm with the start of the subject' => ['pattern' => '/\Ab/', 'modifier' => 'm', 'subject' => "a\nb", 'alike' => true, 'counts' => false];
        yield 's with a dot' => ['pattern' => '/a.b/', 'modifier' => 's', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 's without a dot' => ['pattern' => '/a\sb/', 'modifier' => 's', 'subject' => "a\nb", 'alike' => true, 'counts' => false];
        yield 'm with a start in a group a call runs' => ['pattern' => '/(?(DEFINE)(?<n>^))(?&n)b/', 'modifier' => 'm', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 's with a dot in a group a call runs' => ['pattern' => '/(?(DEFINE)(?<n>.))a(?&n)b/', 'modifier' => 's', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 'D with an end in a group a call runs' => ['pattern' => '/(?(DEFINE)(?<n>$))a(?&n)/', 'modifier' => 'D', 'subject' => "a\n", 'alike' => false, 'counts' => true];
        yield 'm with a start in a condition' => ['pattern' => '/(?(?=^)b|c)/', 'modifier' => 'm', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 's with a dot after a condition' => ['pattern' => '/(a)?(?(1).b|c)/', 'modifier' => 's', 'subject' => "a\nb", 'alike' => false, 'counts' => true];
        yield 'D with an end where a condition fails' => ['pattern' => '/(b)?(?(1)c|a$)/', 'modifier' => 'D', 'subject' => "a\n", 'alike' => false, 'counts' => true];
        yield 's without a dot in a group a call runs' => ['pattern' => '/(?(DEFINE)(?<n>\s))a(?&n)b/', 'modifier' => 's', 'subject' => "a\nb", 'alike' => true, 'counts' => false];
        yield 'D with an end' => ['pattern' => '/a$/', 'modifier' => 'D', 'subject' => "a\n", 'alike' => false, 'counts' => true];
        yield 'D with a start' => ['pattern' => '/^a/', 'modifier' => 'D', 'subject' => "a\n", 'alike' => true, 'counts' => false];
        yield 'i with a letter' => ['pattern' => '/a/', 'modifier' => 'i', 'subject' => 'A', 'alike' => false, 'counts' => true];
        yield 'i with a digit' => ['pattern' => '/1/', 'modifier' => 'i', 'subject' => '1', 'alike' => true, 'counts' => true];
        yield 'U' => ['pattern' => '/a+/', 'modifier' => 'U', 'subject' => 'aa', 'alike' => false, 'counts' => true];
        yield 'A' => ['pattern' => '/a/', 'modifier' => 'A', 'subject' => 'ba', 'alike' => false, 'counts' => true];
        yield 'u' => ['pattern' => '/./', 'modifier' => 'u', 'subject' => "\u{E9}", 'alike' => false, 'counts' => true];
        yield 'x without a space' => ['pattern' => '/ab/', 'modifier' => 'x', 'subject' => 'ab', 'alike' => true, 'counts' => false];
        yield 'J' => ['pattern' => '/(?<n>a)/', 'modifier' => 'J', 'subject' => 'a', 'alike' => true, 'counts' => false];
        yield 'S' => ['pattern' => '/ab/', 'modifier' => 'S', 'subject' => 'ab', 'alike' => true, 'counts' => false];
    }

    /**
     * A group counted once possessively is left once it matched, as an
     * atomic one is: without its count it is another pattern.
     */
    #[Test]
    public function test_a_group_counted_once_possessively_is_no_group_alone(): void
    {
        // Oracle: the engine loses "91x" to the possessive count alone.
        $this->assertSame(0, preg_match('/(?:9|91){1}+x/', '91x'));
        $this->assertSame(1, preg_match('/(?:9|91)x/', '91x'));
        $this->assertSame(1, preg_match('/(?:9|91){1}x/', '91x'));

        $this->assertNotSame(self::form('/(?:9|91){1}+x/'), self::form('/(?:9|91)x/'));
        $this->assertNotSame(self::form('/(?:9|91){1}+x/'), self::form('/(?:9|91){1}x/'));
    }

    /**
     * What stands in a group stands in one sequence with what follows it
     * once the group is gone, however the tree was built.
     */
    #[Test]
    public function test_a_sequence_in_a_sequence_is_read_as_one(): void
    {
        // Oracle: the engine compiles the pattern.
        $this->assertSame(1, preg_match('/ab+a/', 'aba'));

        $tree = self::tree('/ab+a/');
        $this->assertInstanceOf(SequenceNode::class, $tree->pattern);
        [$first, $repeat, $last] = $tree->pattern->children;
        $nested = new RegexNode(new SequenceNode([new SequenceNode([$first, $repeat], 0, 0), $last], 0, 0), '', '/', 0, 0);

        $this->assertSame(CompiledForm::of($tree), CompiledForm::of($nested));
    }

    /**
     * @return array<array{string|null, int}>
     */
    private static function found(string $pattern, string $subject): array
    {
        preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);

        return $matches;
    }

    private static function form(string $pattern, ?string $release = null): string
    {
        return CompiledForm::of(self::tree($pattern, $release));
    }

    /**
     * @param string|null $release the PCRE2 that reads the pattern, the running one where null
     */
    private static function tree(string $pattern, ?string $release = null): RegexNode
    {
        return RegexParser::create(['cache' => null] + (null === $release ? [] : ['pcre_version' => $release]))->parse($pattern);
    }
}
