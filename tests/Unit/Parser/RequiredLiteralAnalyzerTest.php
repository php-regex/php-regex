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

namespace PHPRegex\Tests\Unit\Parser;

use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Analysis\RequiredLiteralAnalyzer;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The strings every match holds: a subject without one of them cannot
 * match, so str_contains() may turn it away before preg_match() runs.
 */
final class RequiredLiteralAnalyzerTest extends TestCase
{
    use LinearTimeAssertions;

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_strings_every_match_holds(string $pattern, array $expected): void
    {
        $this->assertSame($expected, (new RequiredLiteralAnalyzer())->analyze(RegexParser::create()->parse($pattern)));
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_every_match_the_engine_finds_holds_them(string $pattern, array $expected): void
    {
        $ast = RegexParser::create()->parse($pattern);

        for ($seed = 0; $seed < 20; $seed++) {
            $generator = new SampleGenerator(seed: $seed);
            $subject = $ast->accept($generator);
            $this->assertSame(1, preg_match($pattern, $subject, $matches), \sprintf('%s must match %s.', $pattern, json_encode($subject)));

            foreach ($expected as $literal) {
                $this->assertStringContainsString($literal, $matches[0], \sprintf('%s matched %s.', $pattern, json_encode($matches[0])));
            }
        }
    }

    /**
     * A match may end at a "(*ACCEPT)", before what stands after it: the
     * subject is one it ends on, with the text that follows left out.
     *
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('providePatternsAMatchMayEndInside')]
    public function test_nothing_past_an_accept_is_required(string $pattern, string $subject, string $match, array $expected): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $matches));
        $this->assertSame($match, $matches[0], 'Oracle: '.$pattern);

        $required = (new RequiredLiteralAnalyzer())->analyze(RegexParser::create()->parse($pattern));

        $this->assertSame($expected, $required);
        foreach ($required as $literal) {
            $this->assertStringContainsString($literal, $match);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, match: string, expected: list<string>}>
     */
    public static function providePatternsAMatchMayEndInside(): iterable
    {
        yield 'in the pattern itself' => ['pattern' => '/ab(*ACCEPT)c/', 'subject' => 'ab', 'match' => 'ab', 'expected' => ['ab']];
        yield 'with a name' => ['pattern' => '/a(*ACCEPT:n)b/', 'subject' => 'a', 'match' => 'a', 'expected' => ['a']];
        yield 'in one branch' => ['pattern' => '/foo(?:x(*ACCEPT)|y)bar/', 'subject' => 'foox', 'match' => 'foox', 'expected' => ['foo']];
        yield 'first in a branch' => ['pattern' => '/(?:(*ACCEPT)|a)b/', 'subject' => 'x', 'match' => '', 'expected' => []];
        yield 'in an optional group' => ['pattern' => '/(?:a(*ACCEPT))?b/', 'subject' => 'a', 'match' => 'a', 'expected' => []];
        yield 'in a capture' => ['pattern' => '/(a(*ACCEPT)b)c/', 'subject' => 'a', 'match' => 'a', 'expected' => ['a']];
        yield 'in an atomic group' => ['pattern' => '/(?>a(*ACCEPT)b)c/', 'subject' => 'a', 'match' => 'a', 'expected' => ['a']];
        yield 'in a repeat' => ['pattern' => '/(?:a(*ACCEPT)b)+c/', 'subject' => 'a', 'match' => 'a', 'expected' => ['a']];
        yield 'after a loop round' => ['pattern' => '/ab(?:c(*ACCEPT))*d/', 'subject' => 'abc', 'match' => 'abc', 'expected' => ['ab']];
        yield 'in a branch reset' => ['pattern' => '/(?|a(*ACCEPT)|b)c/', 'subject' => 'a', 'match' => 'a', 'expected' => []];
        yield 'last, with nothing after it' => ['pattern' => '/ab(*ACCEPT)/', 'subject' => 'abc', 'match' => 'ab', 'expected' => ['ab']];
        yield 'repeated no time' => ['pattern' => '/a(?:(*ACCEPT)){0}b/', 'subject' => 'ab', 'match' => 'ab', 'expected' => ['ab']];
        yield 'in a lookahead, which it ends alone' => ['pattern' => '/(?=a(*ACCEPT)b)ac/', 'subject' => 'ac', 'match' => 'ac', 'expected' => ['ac']];
        yield 'in a group called, whose call it ends alone' => ['pattern' => '/(?(DEFINE)(?<n>a(*ACCEPT)b))c(?&n)d/', 'subject' => 'cad', 'match' => 'cad', 'expected' => ['c', 'd']];
    }

    /**
     * A string another one holds is left out, wherever it stands in it: at a
     * byte that is no start of a character under byte mode too, and never
     * across two of them.
     *
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideStringsHeldByAnother')]
    public function test_a_string_another_one_holds_is_left_out(string $pattern, string $match, array $expected): void
    {
        $this->assertSame(1, preg_match($pattern, $match, $matches));
        $this->assertSame($match, $matches[0], 'Oracle: '.$pattern);

        $this->assertSame($expected, (new RequiredLiteralAnalyzer())->analyze(RegexParser::create()->parse($pattern)));
    }

    /**
     * @return iterable<string, array{pattern: string, match: string, expected: list<string>}>
     */
    public static function provideStringsHeldByAnother(): iterable
    {
        yield 'at its start, in it and at its end' => ['pattern' => '/ab\dbc\dabcd\dcd/', 'match' => 'ab1bc2abcd3cd', 'expected' => ['abcd']];
        yield 'before and after the one that holds it' => ['pattern' => '/b\dabc\dc/', 'match' => 'b1abc2c', 'expected' => ['abc']];
        yield 'none, of the same length' => ['pattern' => '/ab\dba\dbb/', 'match' => 'ab1ba2bb', 'expected' => ['ab', 'ba', 'bb']];
        yield 'none, across two longer ones' => ['pattern' => '/abc\ddef\dcd/', 'match' => 'abc1def2cd', 'expected' => ['abc', 'def', 'cd']];
        yield 'digits' => ['pattern' => '/12\D0123\D7/', 'match' => '12a0123b7', 'expected' => ['0123', '7']];
        yield 'characters of two bytes' => ['pattern' => '/é\daé\dè/u', 'match' => 'é1aé2è', 'expected' => ['aé', 'è']];
        yield 'bytes that are no characters' => ['pattern' => "/\xA9\\d\xC3\xA9\\d\xFF/", 'match' => "\xA91\xC3\xA92\xFF", 'expected' => ["\xC3\xA9", "\xFF"]];
        yield 'a byte found in the middle of no other' => ['pattern' => "/\xBF\xC3\\d\x83\\d\xBF/", 'match' => "\xBF\xC31\x832\xBF", 'expected' => ["\xBF\xC3", "\x83"]];
        yield 'every byte beside one another' => ['pattern' => "/\xFF\xFEa\\d\xFEa\\db\xFF/", 'match' => "\xFF\xFEa1\xFEa2b\xFF", 'expected' => ["\xFF\xFEa", "b\xFF"]];
    }

    /**
     * Every string was compared with every other one: 8,000 of them took
     * five seconds.
     */
    #[Test]
    public function test_a_pattern_of_thousands_of_strings_is_read_in_linear_time(): void
    {
        $pattern = static fn (int $times): string => '/'.implode('\d', array_map(static fn (int $i): string => \chr(97 + intdiv($i, 676) % 26).\chr(97 + intdiv($i, 26) % 26).\chr(97 + $i % 26), range(0, $times - 1))).'/';
        $this->assertSame(0, preg_match($pattern(8_000), ''), 'Oracle: PHP compiles it.');

        $trees = array_map(static fn (int $times): RegexNode => RegexParser::create()->parse($pattern($times)), [2_000 => 2_000, 8_000 => 8_000]);
        $this->assertCount(2_000, (new RequiredLiteralAnalyzer())->analyze($trees[2_000]));

        $this->assertLinearTime(static function (int $times) use ($trees): void {
            (new RequiredLiteralAnalyzer())->analyze($trees[$times]);
        }, 2_000, 'strings a pattern requires');
    }

    /**
     * From PCRE2 10.45 on, a property of case takes both cases under "iu" in
     * a negated class too: "a" matches, and a subject without "A" may.
     */
    #[Test]
    public function test_the_strings_follow_the_cases_the_target_reads(): void
    {
        $pattern = '/[^\P{Lu}B-Zb-z\x80-\x{10FFFF}]/iu';
        $this->assertSame(1, preg_match($pattern, 'A'));
        $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::CaselessCasePropertiesMatchCasedLetters) ? 1 : 0, preg_match($pattern, 'a'));

        foreach (['10.44' => ['A'], '10.45' => []] as $release => $expected) {
            $parser = RegexParser::create(['pcre_version' => $release]);

            $this->assertSame($expected, (new RequiredLiteralAnalyzer($parser->target()))->analyze($parser->parse($pattern)), 'PCRE2 '.$release);
        }
    }

    /**
     * A target that reads "r" and the ASCII options is answered for itself:
     * an engine that refuses them, before PCRE2 10.43, gives the same
     * strings as one that reads them.
     *
     * @param list<string> $expected
     * @param list<string> $matches
     * @param list<string> $refuses
     */
    #[Test]
    #[DataProvider('provideOptionsOfTheTarget')]
    public function test_the_strings_follow_the_target_whatever_engine_runs(string $pattern, array $expected, array $matches, array $refuses): void
    {
        if (PcreTarget::runtime()->supports(PcreFeature::CaselessRestrictModifier)) {
            // The inline "(?r)" works on every PHP; the /r flag only from 8.4.
            $oracle = self::withRestrictInline($pattern);
            foreach ($matches as $subject) {
                $this->assertSame(1, preg_match($oracle, $subject), \sprintf('Oracle: %s matches %s.', $oracle, json_encode($subject)));
                foreach ($expected as $literal) {
                    $this->assertStringContainsString($literal, $subject, 'Oracle: the subject holds the string.');
                }
            }

            foreach ($refuses as $subject) {
                $this->assertSame(0, preg_match($oracle, $subject), \sprintf('Oracle: %s refuses %s.', $oracle, json_encode($subject)));
            }
        }

        $parser = RegexParser::create(['php_version' => 80400, 'pcre_version' => '10.44', 'runtime_pcre_validation' => false]);

        $this->assertSame($expected, (new RequiredLiteralAnalyzer())->analyze($parser->parse($pattern)));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: list<string>, matches: list<string>, refuses: list<string>}>
     */
    public static function provideOptionsOfTheTarget(): iterable
    {
        yield 'caseless restrict, ASCII punctuation' => ['pattern' => '/(?i)-:/ur', 'expected' => ['-:'], 'matches' => ['-:'], 'refuses' => []];
        yield 'caseless restrict, a letter and punctuation' => ['pattern' => '/a(?i)-_=/ur', 'expected' => ['a-_='], 'matches' => ['a-_='], 'refuses' => []];
        yield 'caseless restrict keeps the Kelvin sign apart from k' => ['pattern' => '/x(?i)k:/ur', 'expected' => ['x', ':'], 'matches' => ['xk:', 'xK:'], 'refuses' => ["x\u{212A}:"]];
        yield 'caseless restrict keeps s apart from the long s' => ['pattern' => '/x(?i)s:/ur', 'expected' => ['x', ':'], 'matches' => ['xs:', 'xS:'], 'refuses' => ["x\u{17F}:"]];
        yield 'caseless restrict keeps the long s apart from s' => ['pattern' => '/(?i)\x{17F}:/ur', 'expected' => ["\u{17F}:"], 'matches' => ["\u{17F}:"], 'refuses' => ['s:', 'S:']];
        yield 'caseless restrict, a letter with two cases beyond ASCII' => ['pattern' => '/(?i)é:/ur', 'expected' => [':'], 'matches' => ['é:', 'É:'], 'refuses' => []];
        yield 'caseless restrict without UTF' => ['pattern' => '/(?i)-:/r', 'expected' => ['-:'], 'matches' => ['-:'], 'refuses' => []];
        yield 'ASCII options' => ['pattern' => '/(?ia)-:/u', 'expected' => ['-:'], 'matches' => ['-:'], 'refuses' => []];
        yield 'caseless restrict, a class of one character' => ['pattern' => '/(?i)[-]=/ur', 'expected' => ['-='], 'matches' => ['-='], 'refuses' => []];
        yield 'caseless restrict, a class holding the long s' => ['pattern' => '/(?i)[\\x{17F}]=/ur', 'expected' => ["\u{17F}="], 'matches' => ["\u{17F}="], 'refuses' => ['s=', 'S=']];
        yield 'caseless restrict, a range away from k and s' => ['pattern' => '/(?i)[a-c]=/ur', 'expected' => ['='], 'matches' => ['b=', 'B='], 'refuses' => []];
        yield 'caseless restrict, a negated k' => ['pattern' => '/(?i)[^k]=/ur', 'expected' => ['='], 'matches' => ["\u{212A}="], 'refuses' => ['k=', 'K=']];
        yield 'caseless restrict, a negated class of the long s' => ['pattern' => '/(?i)[^\\x{17F}](?-i)s/ur', 'expected' => ['s'], 'matches' => ['ks', 'Ss', 'ss'], 'refuses' => ["\u{17F}s"]];
        yield 'caseless restrict, a class with a type' => ['pattern' => '/(?i)[\\d\\x{17F}]=/ur', 'expected' => ['='], 'matches' => ["\u{17F}=", '1='], 'refuses' => ['s=']];
        yield 'caseless restrict, a class holding the Kelvin sign' => ['pattern' => '/(?i)[\\x{212A}x]=/ur', 'expected' => ['='], 'matches' => ["\u{212A}=", 'x=', 'X='], 'refuses' => ['k=']];
    }

    /**
     * @return iterable<string, array{pattern: string, expected: list<string>}>
     */
    public static function providePatterns(): iterable
    {
        yield 'literal' => ['pattern' => '/foo/', 'expected' => ['foo']];
        yield 'two literals around a class' => ['pattern' => '/foo\d+bar/', 'expected' => ['foo', 'bar']];
        yield 'shared start of branches' => ['pattern' => '/foobar|foobaz/', 'expected' => ['fooba']];
        yield 'no shared text' => ['pattern' => '/ab|cd/', 'expected' => []];
        yield 'optional letter' => ['pattern' => '/a?b/', 'expected' => ['b']];
        yield 'repeat followed by a literal' => ['pattern' => '/(?:abc)+x/', 'expected' => ['abcx']];
        yield 'literal followed by a repeat' => ['pattern' => '/x(?:abc)+/', 'expected' => ['xabc']];
        yield 'class between literals' => ['pattern' => '/x[ab]y/', 'expected' => ['x', 'y']];
        yield 'caseless' => ['pattern' => '/abc/i', 'expected' => []];
        yield 'lookahead' => ['pattern' => '/(?=b)bar/', 'expected' => ['bar']];
        yield 'anchors' => ['pattern' => '/^https?:\/\/(\w+)\.com$/', 'expected' => ['http', '://', '.com']];
        yield 'capture' => ['pattern' => '/(foo)(\d)(bar)/', 'expected' => ['foo', 'bar']];
        yield 'optional group' => ['pattern' => '/a(?:bc)?d/', 'expected' => ['a', 'd']];
        yield 'nothing required' => ['pattern' => '/\w*/', 'expected' => []];
        yield 'utf-8' => ['pattern' => '/é+ü/u', 'expected' => ['éü']];
        yield 'control escape between literals' => ['pattern' => '/a\\cAb/', 'expected' => ["a\x01b"]];
        yield 'callout between literals' => ['pattern' => '/ab(?C1)cd/', 'expected' => ['abcd']];
        yield 'script run' => ['pattern' => '/(*sr:abc)/', 'expected' => ['abc']];
    }

    /**
     * The pattern with its /r flag written "(?r)" at its start, which reads
     * alike: PHP 8.2 and 8.3 on PCRE2 10.43 or later refuse the flag
     * ("Unknown modifier 'r'") but not the inline option.
     */
    private static function withRestrictInline(string $pattern): string
    {
        $end = (int) strrpos($pattern, '/');
        $flags = substr($pattern, $end + 1);

        return str_contains($flags, 'r') ? '/(?r)'.substr($pattern, 1, $end - 1).'/'.str_replace('r', '', $flags) : $pattern;
    }
}
