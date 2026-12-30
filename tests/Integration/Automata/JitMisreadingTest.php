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

use PHPRegex\Automata\Transform\JitMisreading;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The patterns the JIT of a release may misread. Every pattern of the shapes
 * JitMisreading names that it does misread is told, but for those it names as
 * left out, which no rewrite was seen to bring about; so are others beside
 * them, which it reads right: the answer refuses a rewrite, and one refused
 * costs less than a match lost.
 */
final class JitMisreadingTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    private const BEFORE_10_41 = ['10.35', '10.37'];

    private const BEFORE_10_43 = ['10.35', '10.37', '10.42'];

    /**
     * An atomic group, and a group counted possessively, are told for 10.43
     * too, which no PHP bundles and which was not run.
     */
    private const BEFORE_10_44 = ['10.35', '10.37', '10.42', '10.43'];

    private const BEFORE_10_50 = ['10.35', '10.37', '10.42', '10.44', '10.49'];

    private const EVERY_RELEASE = [...self::BEFORE_10_50, '10.50'];

    /**
     * @param string       $subject one the JIT of the releases misread reads otherwise than the interpreter
     * @param list<string> $told    the releases the pattern is told for (JitReadings)
     * @param list<string> $misread those whose JIT does misread it, among them
     */
    #[Test]
    #[DataProvider('providePatternsTheJitMayMisread')]
    public function test_a_pattern_the_jit_may_misread_is_told(string $pattern, string $subject, array $told, array $misread): void
    {
        // Oracle: the JIT parts from the interpreter on those releases only.
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($read);
        // The JIT finds a match where the interpreter finds none, or the
        // subject holds one.
        $this->assertTrue([] !== $read || [] !== $misread, $subject);
        if (self::runsTheJit() && self::isKnownFor($misread)) {
            $matches = JitInAFreshProcess::matches($pattern, $subject);
            $this->assertIsArray($matches);
            $this->assertSame(self::runsOneOf($misread), $read !== $matches, 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertSame(self::countsFor($release, $told), self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, told: list<string>, misread: list<string>}>
     */
    public static function providePatternsTheJitMayMisread(): iterable
    {
        // A repeat after a choice of several lengths.
        $rows = [
            'after a longer alternative, then a shorter one' => ['/(?:19|1)\d+99/', '1999'],
            'the group captures' => ['/(19|1)\d+99/', '1999'],
            'the group is named' => ['/(?<year>19|1)\d+99/', '1999'],
            'the group resets its numbers' => ['/(?|19|1)\d+99/', '1999'],
            'the group is counted once' => ['/(?:19|1){1}\d+99/', '1999'],
            'the group a group holds' => ['/((?:19|1))\d+99/', '1999'],
            'the repeat stands in a group' => ['/(?:19|1)(\d+)99/', '1999'],
            'an alternative is empty' => ['/(b|)b*b/', 'b'],
            'an alternative is an anchor' => ['/(?:b|^)x*b/', 'b'],
            'the shorter alternative starts further on' => ['/(?:abac|b)a*c.d/', 'abaccd'],
            'the repeat is lazy' => ['/(?:19|1)\d+?99/', '1999'],
            'the repeat is possessive' => ['/(a|)b*+a/', 'a'],
            'any character' => ['/(?:19|1)[\s\S]+99/', '1999'],
            'under u' => ['/(?:é|^)x*é/u', 'é'],
            'in bytes' => ['/(?:é|^)x*é/', 'é'],
            'in bytes, a character of two and its first byte' => ['/(?:é|\xC3)[^a]+99/', 'é99'],
            'a start of line' => ['/^(?:19|1)\d+99/m', '1999'],
            'a start of line, an option set before it' => ['/(?i)^(?:19|1)\d+99/m', '1999'],
            'a start of line in a group that sets an option' => ['/(?i:^(?:19|1)\d+99)/m', '1999'],
            'a start of line set inside' => ['/(?m)^(?:19|1)\d+99/', '1999'],
            'a start of line set in the group that holds it' => ['/(?m:^(?:19|1)\d+99)/', '1999'],
            'the choice stands in a group that sets an option' => ['/(?i:19|1)\d+99/', '1999'],
            'a start of line set in the alternative before' => ['/^(?m)x|^(?:19|1)\d+99/', "\n1999"],
            'an empty group before the anchor' => ['/(?:)^(?:19|1)\d+99/', '1999'],
            'no auto-possession' => ['/(*NO_AUTO_POSSESS)(?:19|1)\d+99/', '1999'],
            'a character read once between' => ['/(?:19|1)\d{1}\d+99/', '19199'],
            'a group counted from one that holds the choice and the repeat' => ['/(?:(?:19|1)\d+){1,2}99/', '1999'],
            'an alternative that is the end anchor' => ['/^(?:19|1)\d+99|$/', '1999'],
            'a verb before the anchor of another alternative' => ['/^(?:19|1)\d+99|(*COMMIT)^b/', '1999'],
            'a repeat that comes round after the one beside it' => ['/(?:b|^)(?:b*?a?){3}b+/', 'b'],
            'a group that sets no option before the anchor' => ['/(?i:)^(?:19|1)\d+99/', '1999'],
            'a group that holds nothing without m before the anchor' => ['/(?-m:)^(?:19|1)\d+99/m', '1999'],
            'a run after a group that holds an option and a comment alone' => ['/(?:(?i)(?#c))(?:19|1)\d+99/', '1999'],
        ];
        foreach ($rows as $name => [$pattern, $subject]) {
            yield $name => ['pattern' => $pattern, 'subject' => $subject, 'told' => self::BEFORE_10_43, 'misread' => self::BEFORE_10_43];
        }

        // In what is atomic, told for 10.43 too.
        $rows = [
            'an alternative of an atomic group left once it matched' => ['/(?>9+1|9)91/', '9991'],
            'a lazy repeat in an atomic group' => ['/(?>9+?)1/', '991'],
            'a repeat U makes lazy in an atomic group' => ['/(?>9+)1/U', '991'],
            'a repeat an option makes lazy in an atomic group' => ['/(?U)(?>9+)1/', '991'],
            'a lazy repeat in a group counted possessively' => ['/(?:9+?){2}+1/', '9991'],
            'a lazy repeat in a group counted once possessively' => ['/(?:9+?){1}+1/', '991'],
            'an alternative of a group counted once possessively' => ['/(?:9+1|9){1}+91/', '9991'],
            'a lazy repeat in a group repeated possessively, twice or more' => ['/(?:a+?a){2,}+b/', 'aaaaab'],
            'an alternative of an atomic group an atomic group holds' => ['/(?>(?>9+)1|9)91/', '9991'],
        ];
        foreach ($rows as $name => [$pattern, $subject]) {
            yield $name => ['pattern' => $pattern, 'subject' => $subject, 'told' => self::BEFORE_10_44, 'misread' => self::BEFORE_10_43];
        }

        // Some of those releases read these right.
        yield 'five groups deep' => ['pattern' => '/(((((?:19|1)\d+))))99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => ['10.35']];
        yield 'an optional character between' => ['pattern' => '/(?:19|1)a?\d+99/', 'subject' => '11 1199', 'told' => self::BEFORE_10_43, 'misread' => self::BEFORE_10_41];
        yield 'a count from two that starts an atomic group again' => ['pattern' => '/(?>a{2,}|a)a/', 'subject' => 'aaa', 'told' => self::BEFORE_10_44, 'misread' => ['10.42']];
        yield 'an item before the repeat of an atomic group' => ['pattern' => '/(?>.??b*)aa/', 'subject' => 'bxaa', 'told' => self::BEFORE_10_44, 'misread' => ['10.42']];
        yield 'an item before the repeat of a group counted possessively' => ['pattern' => '/(?:.??b*){2}+a/', 'subject' => 'bxa', 'told' => self::BEFORE_10_44, 'misread' => ['10.42']];

        // Every release reads these right.
        yield 'the shorter alternative comes first' => ['pattern' => '/(?:1|19)\d+99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a repeated group' => ['pattern' => '/(?:19|1)(?:\d)+99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a group repeated lazily, whose brackets a rewrite takes out' => ['pattern' => '/(?:19|1)(?:\d)+?99/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a group repeated lazily that holds the choice and the repeat' => ['pattern' => '/(?:(?:19|1)\d+99)+?/', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a group U makes lazy that holds the choice and the repeat' => ['pattern' => '/(?:(?:19|1)\d+99)+/U', 'subject' => '1999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a choice after itself, in a group counted from two' => ['pattern' => '/(?:19|1){2,}9/', 'subject' => '1199', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a count from two' => ['pattern' => '/(?:19|1)\d{2,}99/', 'subject' => '19999', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'an item repeated no time between' => ['pattern' => '/(b(?:x){0}|)b*b/', 'subject' => 'b', 'told' => self::BEFORE_10_43, 'misread' => []];
        yield 'a repeat of a choice of characters before the last alternative of an atomic group' => ['pattern' => '/(?>(?:9|8)+1|9+)91/', 'subject' => '9191', 'told' => self::BEFORE_10_44, 'misread' => []];

        // Up to 10.40, a repeat after an item of any length.
        yield 'digits after a grapheme cluster' => ['pattern' => '/\X\d+99/', 'subject' => '99a999', 'told' => self::BEFORE_10_41, 'misread' => self::BEFORE_10_41];
        yield 'a run after two spaces, which may be written as a count' => ['pattern' => '/  \w+a/', 'subject' => '  a  aa', 'told' => self::BEFORE_10_41, 'misread' => []];
        yield 'a run after an optional character' => ['pattern' => '/x?[^b]+a/', 'subject' => 'abaa', 'told' => self::BEFORE_10_41, 'misread' => self::BEFORE_10_41];
        yield 'word characters after a sign' => ['pattern' => '/-?\w+a/', 'subject' => 'b ba', 'told' => self::BEFORE_10_41, 'misread' => self::BEFORE_10_41];
        yield 'a run after a possessive one in an atomic group' => ['pattern' => '/(?>a*+\w+b)/', 'subject' => 'b bb', 'told' => self::BEFORE_10_41, 'misread' => ['10.37']];
        yield 'a run after an atomic group' => ['pattern' => '/(?>x)\w+a/', 'subject' => 'xb xba', 'told' => self::BEFORE_10_41, 'misread' => []];
        yield 'a run after a group counted once possessively' => ['pattern' => '/(?:x){1}+\w+a/', 'subject' => 'xb xba', 'told' => self::BEFORE_10_41, 'misread' => []];
        yield 'a run after another' => ['pattern' => '/x*y*\w+a/', 'subject' => 'b ba', 'told' => self::BEFORE_10_41, 'misread' => ['10.37']];
        yield 'a run after a count' => ['pattern' => '/c{3}[^b]+a/', 'subject' => 'cccabcccaa', 'told' => self::BEFORE_10_41, 'misread' => self::BEFORE_10_41];
        yield 'a greedy repeat alone in an atomic group, after another repeat' => ['pattern' => '/a+(?>9+)1/', 'subject' => 'a991', 'told' => self::BEFORE_10_41, 'misread' => []];
        yield 'a greedy repeat alone in an atomic group, after a lookahead' => ['pattern' => '/(?=9)(?>9+)1/', 'subject' => '991', 'told' => self::BEFORE_10_41, 'misread' => []];
        yield 'a greedy repeat alone in an atomic group, in a group that comes round' => ['pattern' => '/(?:[13](?>9+)){2}1/', 'subject' => '199391', 'told' => self::BEFORE_10_41, 'misread' => []];
        yield 'a repeated group after an optional character' => ['pattern' => '/x?(?:[^b])*a/', 'subject' => 'abaa', 'told' => self::BEFORE_10_41, 'misread' => []];

        // A verb gives up the start of the match, and the run with it.
        yield 'a prune after a lazy repeat' => ['pattern' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a named then after a lazy repeat' => ['pattern' => '/b+?(*THEN:n)ab/', 'subject' => 'bbab', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a skip after a lazy repeat, before an alternative' => ['pattern' => '/b+?(*SKIP)ba|/', 'subject' => 'bb', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'an item before a repeat a prune gives up' => ['pattern' => '/.??b*(*PRUNE)aa/', 'subject' => 'bxaa', 'told' => self::BEFORE_10_50, 'misread' => ['10.42', '10.44', '10.49']];
        yield 'a prune after a count and a lazy repeat' => ['pattern' => '/[xb]{2}b+?(*PRUNE)ab/', 'subject' => 'bbbbab', 'told' => self::BEFORE_10_50, 'misread' => ['10.44', '10.49']];
        yield 'a then after a possessive repeat and a lazy one' => ['pattern' => '/[^b]*+b+?(*THEN)a/', 'subject' => 'bba', 'told' => self::BEFORE_10_50, 'misread' => ['10.49']];
        yield 'a prune in a group of one repeat' => ['pattern' => '/(?:b+?(*PRUNE)ab)*c/', 'subject' => 'bbabc', 'told' => self::BEFORE_10_50, 'misread' => []];

        // Up to 10.49, a choice captured twice or more, possessively, one
        // match to try included: the first copy is not entered again. Nor is
        // it on 10.50 where the capture holds another, "\K" or a mark.
        yield 'a choice captured twice or more, possessively' => ['pattern' => '/(aa|a){2,}+/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a choice captured by name three times or more, possessively' => ['pattern' => '/(?<n>aa|a){3,}+/', 'subject' => 'aaa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a choice captured twice or more, possessively, at the start' => ['pattern' => '/^(^19$|\d){2,}+$/', 'subject' => '19', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a choice captured twice or more, possessively, without the start optimizations' => ['pattern' => '/(*NO_START_OPT)(aa|a){2,}+/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a capture in a choice captured twice or more, possessively' => ['pattern' => '/(aa|(a)){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a named capture deep in a choice captured three times or more, possessively' => ['pattern' => '/^(aa|(?=(?<n>a))a){3,}+/', 'subject' => 'aaa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a start of the match set in a choice captured twice or more, possessively' => ['pattern' => '/(aa|a\K){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a mark in a choice captured twice or more, possessively' => ['pattern' => '/(aa|a(*:m)){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a prune that names a mark there' => ['pattern' => '/(aa|a(*PRUNE:m)){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a then that names a mark there' => ['pattern' => '/(aa|a(*THEN:m)){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a commit that names a mark there' => ['pattern' => '/(aa|a(*COMMIT:m)){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a failure that names a mark there' => ['pattern' => '/(aa|a(*FAIL:m)|a){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a failure that names a mark there, in its short form' => ['pattern' => '/(aa|a(*F:m)|a){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'an end of the match that names a mark there' => ['pattern' => '/(aa|(?:b(*ACCEPT:m))?a){2,}+/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a skip that names a mark there' => ['pattern' => '/(aa|a(*SKIP:m)|a){2,}+/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a prune that names none there' => ['pattern' => '/(aa|a(*PRUNE)){2,}+/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a call there of a group that sets the start of the match' => ['pattern' => '/(aa|(?2)){2,}+(?(DEFINE)(a\K))/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a call there of a group that sets a mark' => ['pattern' => '/(aa|(?2)){2,}+(?(DEFINE)(a(*:m)))/', 'subject' => 'aa', 'told' => self::EVERY_RELEASE, 'misread' => self::EVERY_RELEASE];
        yield 'a call there of a group that captures' => ['pattern' => '/(aa|(?2)){2,}+(?(DEFINE)((a)))/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a capture beside a choice captured twice or more, possessively' => ['pattern' => '/(x)?(aa|a){2,}+/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => self::BEFORE_10_50];
        yield 'a choice in brackets captured twice or more, possessively' => ['pattern' => '/((?:aa|a)){2,}+/', 'subject' => 'aa', 'told' => self::BEFORE_10_50, 'misread' => []];

        // From 10.45 to 10.49, under UTF, a count beside a choice.
        yield 'a type counted after a longer alternative, then a shorter one' => ['pattern' => '/(?:ab|b)\w{2}/u', 'subject' => 'baa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a type counted after a character of two bytes, then one of one' => ['pattern' => '/(?:é|b)\w{2}/u', 'subject' => 'baa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a letter of three cases counted after an optional one' => ['pattern' => '/x?ak{2}/iu', 'subject' => 'akk', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a letter whose two cases differ in bytes, counted there' => ['pattern' => '/x?aß{2}/iu', 'subject' => 'aßß', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a class of such a letter, counted there' => ['pattern' => '/x?a[ß]{2}/iu', 'subject' => 'aßß', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'any character counted after an optional one' => ['pattern' => '/x?a.{2}/u', 'subject' => 'abc', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a type counted after a character repeated two or three times' => ['pattern' => '/b{2,3}b\w{2}/u', 'subject' => 'bbbaa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'any character counted after one repeated lazily, two or three times' => ['pattern' => '/b{2,3}?b.{2}/u', 'subject' => 'bbbaa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a type counted after alternatives, UTF set in the pattern' => ['pattern' => '/(*UTF)(*UCP)(?:ab|b)\w{2,}+/', 'subject' => 'baa', 'told' => ['10.35', '10.37', '10.42', '10.49'], 'misread' => ['10.49']];
        yield 'a type counted after alternatives, UTF set by its other name' => ['pattern' => '/(*UTF8)(*UCP)(?:ab|b)\w{2}/', 'subject' => 'baa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'a type counted before the choice' => ['pattern' => '/\w{2}(?:ab|b)/u', 'subject' => 'aab', 'told' => ['10.49'], 'misread' => []];

        // And in bytes, the count of one of six types.
        yield 'horizontal spaces counted after a character repeated two or three times' => ['pattern' => '/b{2,3}b\h{2}/', 'subject' => 'bbb  ', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'horizontal spaces counted after an optional character' => ['pattern' => '/x?a\h{2}/', 'subject' => 'a  ', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'anything but a horizontal space, counted' => ['pattern' => '/x?a\H{2}/', 'subject' => 'abb', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'vertical spaces counted' => ['pattern' => '/x?a\v{2}/', 'subject' => "a\n\n", 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'anything but a vertical space, counted' => ['pattern' => '/x?a\V{2}/', 'subject' => 'abb', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'line breaks counted' => ['pattern' => '/x?a\R{2}/', 'subject' => "a\n\n", 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'grapheme clusters counted after a longer alternative, then a shorter one' => ['pattern' => '/(?:ab|b)\X{2}/', 'subject' => 'baa', 'told' => ['10.49'], 'misread' => ['10.49']];
        yield 'horizontal spaces counted in brackets' => ['pattern' => '/x?a(?:\h){2}/', 'subject' => 'a  ', 'told' => ['10.49'], 'misread' => []];
        yield 'horizontal spaces of a class, counted' => ['pattern' => '/x?a[\h]{2}/', 'subject' => 'a  ', 'told' => ['10.49'], 'misread' => []];

        // From 10.45 to 10.47, the count of a class the match may skip.
        // PCRE2 10.45 and 10.47 as released find none of the first six
        // subjects, and find the last three.
        yield 'a class counted from none, before an alternative' => ['pattern' => '/abcd[ef]{0,2}|wxyz/', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => ['10.47']];
        yield 'a class counted from none, before an alternative, under u' => ['pattern' => '/abcd[ef]{0,2}|wxyz/u', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => ['10.47']];
        yield 'a class counted from none, after an optional character' => ['pattern' => '/x?abcd[ef]{0,2}/', 'subject' => 'abcd', 'told' => ['10.47'], 'misread' => ['10.47']];
        yield 'a class counted lazily from none' => ['pattern' => '/abcd[ef]{0,3}?|wxyz/', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => ['10.47']];
        yield 'a class counted possessively from none' => ['pattern' => '/abcd[ef]{0,2}+|wxyz/', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => ['10.47']];
        yield 'a named class counted from none' => ['pattern' => '/abcd[[:digit:]]{0,2}|wxyz/', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => ['10.47']];
        yield 'digits counted from none, which may be written as a class' => ['pattern' => '/abcd\d{0,2}|wxyz/', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => []];
        yield 'a choice of characters counted from none, which may be written as a class' => ['pattern' => '/x?abcd(?:e|f){0,2}/', 'subject' => 'abcd', 'told' => ['10.47'], 'misread' => []];
        yield 'a class in brackets counted from none' => ['pattern' => '/abcd([ef]){0,2}|wxyz/', 'subject' => 'wxyz', 'told' => ['10.47'], 'misread' => []];
    }

    /**
     * A class that holds a property and that the match may skip counts among
     * the first characters the JIT looks for: after one character four
     * times on every release up to 10.50, after any four on some machines.
     */
    #[Test]
    #[DataProvider('providePropertiesInBytes')]
    public function test_a_property_in_bytes_beside_an_item_the_match_may_skip_is_told_for_every_release(string $pattern, string $subject, bool $missed): void
    {
        // Oracle, PCRE2 10.35 to 10.50: the engine finds the subject. The
        // JIT finds "abcd" on most machines: that of 10.40 was seen to miss
        // it on one, and that of 10.44 on one that runs Windows.
        $this->assertSame([[$subject, 0]], self::matchesOf(PcreInterpreter::pattern($pattern), $subject));
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertContains(JitInAFreshProcess::matches($pattern, $subject), $missed ? [[]] : [[], [[$subject, 0]]], 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, missed: bool}>
     */
    public static function providePropertiesInBytes(): iterable
    {
        yield 'a property that may be skipped' => ['pattern' => '/aaaa[\pL]*/', 'subject' => 'aaaa', 'missed' => true];
        yield 'a property refused' => ['pattern' => '/----[^\p{L}]?/', 'subject' => '----', 'missed' => true];
        yield 'a type under UCP' => ['pattern' => '/(*UCP)a{4}[\w-]*/', 'subject' => 'aaaa', 'missed' => true];
        yield 'a type refused, under UCP' => ['pattern' => '/(*UCP)aaaa[\W]?/', 'subject' => 'aaaa', 'missed' => true];
        yield 'any character before the class' => ['pattern' => '/aaaa.[\pL]?/', 'subject' => 'aaaab', 'missed' => true];
        yield 'a property before the class' => ['pattern' => '/aaaa\pL[\pL]?/', 'subject' => 'aaaab', 'missed' => true];
        yield 'a character refused before the class' => ['pattern' => '/aaaa[^a][\pL]?/', 'subject' => 'aaaab', 'missed' => true];
        yield 'a group in brackets of its own' => ['pattern' => '/aaaa(?:[\p{L}\d])*/', 'subject' => 'aaaa', 'missed' => false];
        yield 'a class that holds a property' => ['pattern' => '/abcd[\p{L}\d]*/', 'subject' => 'abcd', 'missed' => false];
        yield 'a class of Unicode under UCP' => ['pattern' => '/(*UCP)abcd[\s\S]?/', 'subject' => 'abcd', 'missed' => false];
        yield 'the class in a group' => ['pattern' => '/abcd(?:[\p{L}\d])*/', 'subject' => 'abcd', 'missed' => false];
        yield 'the class to be written yet' => ['pattern' => '/abcd(?:\p{L}|\d)*/', 'subject' => 'abcd', 'missed' => false];
    }

    /**
     * Where "\r\n" ends a line and the pattern names neither character, or
     * opens on a start of line, no match may start between the two: the JIT finds one there where it goes
     * straight to the characters a match starts with.
     */
    #[Test]
    #[DataProvider('provideNewlinesOfTwoCharacters')]
    public function test_a_pattern_under_a_newline_of_two_characters_is_told_for_every_release(string $pattern, bool $misread): void
    {
        // Oracle, PCRE2 10.35 to 10.50: the interpreter finds nothing.
        $this->assertSame([], self::matchesOf(PcreInterpreter::pattern($pattern), "a\r\nc"));
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame($misread ? [["\nc", 2]] : [], JitInAFreshProcess::matches($pattern, "a\r\nc"), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, misread: bool}>
     */
    public static function provideNewlinesOfTwoCharacters(): iterable
    {
        yield 'any newline of one character, or the two' => ['pattern' => '/(*ANYCRLF)[^a]b?c/', 'misread' => true];
        yield 'a start of subject refused before the character' => ['pattern' => '/(*ANYCRLF)(?<!^)[^a]b?c/', 'misread' => true];
        yield 'the two characters alone' => ['pattern' => '/(*CRLF)[^a]b?c/', 'misread' => true];
        yield 'any newline of Unicode' => ['pattern' => '/(*ANY)[^a]b?c/', 'misread' => true];
        yield 'the last of two options' => ['pattern' => '/(*LF)(*ANYCRLF)[^a]b?c/', 'misread' => true];
        yield 'a start of line' => ['pattern' => '/(*ANYCRLF)^[^a]b?c/m', 'misread' => true];
        yield 'brackets around the character the match may skip' => ['pattern' => '/(*ANYCRLF)[^a](?:b)?c/', 'misread' => false];
        yield 'a character read in UTF' => ['pattern' => '/(*UTF)(*ANYCRLF)[^a]b?c/', 'misread' => false];
        yield 'a character read in UTF, before a skip' => ['pattern' => '/(*UTF)(*ANYCRLF)[^a]b?(*SKIP)c/', 'misread' => true];
        yield 'a line feed at a start of line, in UTF' => ['pattern' => '/(*UTF)(*ANYCRLF)^\nc/m', 'misread' => true];
    }

    /**
     * @param list<string>      $subjects
     * @param list<string|null> $found    what the pattern matches in each, null where it finds nothing
     */
    #[Test]
    #[DataProvider('providePatternsEveryJitReadsRight')]
    public function test_a_pattern_every_jit_reads_right_is_told_so(string $pattern, array $subjects, array $found): void
    {
        // Oracle, PCRE2 10.35, 10.37, 10.39, 10.40, 10.42, 10.44, 10.46 and
        // 10.50: the JIT finds what the interpreter finds.
        $read = array_map(static fn (string $subject): array|false => self::matchesOf(PcreInterpreter::pattern($pattern), $subject), $subjects);
        $this->assertSame($found, array_map(static fn (array|false $matches): ?string => false === $matches || [] === $matches ? null : $matches[0][0], $read));
        if (self::runsTheJit()) {
            foreach ($subjects as $i => $subject) {
                $this->assertSame($read[$i], JitInAFreshProcess::matches($pattern, $subject), $subject);
            }
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertFalse(self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertFalse(self::mayMisread($pattern, null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subjects: list<string>, found: list<string|null>}>
     */
    public static function providePatternsEveryJitReadsRight(): iterable
    {
        yield 'alternatives of one length' => ['pattern' => '/(?:99|19)\d+99/', 'subjects' => ['1999', '19999'], 'found' => [null, '19999']];
        yield 'alternatives of one length in a group that comes round' => ['pattern' => '/(?:a|b){3}\d*9/', 'subjects' => ['aba99', 'ab9'], 'found' => ['aba99', null]];
        yield 'a repeat before the choice' => ['pattern' => '/\d+(?:19|1)9/', 'subjects' => ['1999', '19199'], 'found' => [null, '19199']];
        yield 'a repeat in one alternative' => ['pattern' => '/\d+9|1/', 'subjects' => ['1999', '1'], 'found' => ['1999', '1']];
        yield 'a count with an end' => ['pattern' => '/(?:19|1)\d{1,9}99/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'alternatives of one character under u' => ['pattern' => '/(?:é|b)\d+99/u', 'subjects' => ['é1999', 'b199'], 'found' => ['é1999', 'b199']];
        yield 'an optional character' => ['pattern' => '/(?:19|1)\d?99/', 'subjects' => ['1999', '199'], 'found' => ['1999', '199']];
        yield 'an atomic group that repeats nothing' => ['pattern' => '/(?>19|1)99/', 'subjects' => ['1999', '199'], 'found' => ['1999', null]];
        yield 'an atomic group of an optional character' => ['pattern' => '/(?>19?)99/', 'subjects' => ['1999', '199'], 'found' => ['1999', null]];
        yield 'a run after one space' => ['pattern' => '/ \w+a/', 'subjects' => [' b ba', ' a  aa'], 'found' => [' ba', ' aa']];
        yield 'a run after a group repeated no time' => ['pattern' => '/(?:x){0}\w+a/', 'subjects' => ['b ba', 'ba'], 'found' => ['ba', 'ba']];
        yield 'a lazy repeat in a group counted once, which gives back' => ['pattern' => '/(?:9+?){1}1/', 'subjects' => ['991', '9919'], 'found' => ['991', '991']];
        yield 'a group repeated lazily from none that holds the choice and the repeat' => ['pattern' => '/(?:(?:19|1)\d+99)*?/', 'subjects' => ['1999'], 'found' => ['']];
        yield 'a limit before the start of the subject' => ['pattern' => '/(*LIMIT_MATCH=999)^(?:19|1)\d+99/', 'subjects' => ['1999', '11999'], 'found' => ['1999', '11999']];
        yield 'a group repeated that holds the choice and the repeat' => ['pattern' => '/(?:(?:19|1)\d+99)+/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'a choice of characters before a greedy repeat alone in the last alternative of an atomic group' => ['pattern' => '/(?>[12]|9+)1/', 'subjects' => ['991', '9921'], 'found' => ['991', '21']];
        yield 'a greedy repeat alone in an atomic group' => ['pattern' => '/(?>9+)1/', 'subjects' => ['991', '9919'], 'found' => ['991', '991']];
        yield 'a greedy repeat alone in an atomic group, after an option that turns no repeat lazy' => ['pattern' => '/(?i)(?>9+)1/', 'subjects' => ['991', '9919'], 'found' => ['991', '991']];
        yield 'a greedy repeat alone in an atomic group, after a character' => ['pattern' => '/1(?>9+)1/', 'subjects' => ['1991', '19919', '11991'], 'found' => ['1991', '1991', '1991']];
        yield 'a greedy repeat alone in an atomic group a group captures, after a character' => ['pattern' => '/1((?>9+))1/', 'subjects' => ['1991', '19919'], 'found' => ['1991', '1991']];
        yield 'a greedy repeat in the last alternative of an atomic group, after a boundary' => ['pattern' => '/\b(?>1|9+)1/', 'subjects' => ['8991 991', '911'], 'found' => ['991', '91']];
        yield 'a possessive repeat in a group counted once possessively' => ['pattern' => '/(?:9++){1}+1/', 'subjects' => ['991', '9919'], 'found' => ['991', '991']];
        yield 'a repeat in a lookahead' => ['pattern' => '/(?=(?:19|1)\d+99)1/', 'subjects' => ['1999', '19999'], 'found' => ['1', '1']];
        yield 'a repeat in a repeated group' => ['pattern' => '/(?:(?:19|1)\d+;)*9/', 'subjects' => ['1999;9', '199'], 'found' => ['1999;9', '9']];
        yield 'a match starts at the start of the subject' => ['pattern' => '/^(?:19|1)\d+99/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'the anchor stands in a group' => ['pattern' => '/(?i:^(?:19|1)\d+99)/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'the anchor stands after an option and a comment' => ['pattern' => '/(?i)(?#c)\G(?:19|1)\d+99/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'every alternative is anchored' => ['pattern' => '/\A(?:19|1)\d+99|(^x)/', 'subjects' => ['1999', 'x'], 'found' => ['1999', 'x']];
        yield 'under A' => ['pattern' => '/(?:19|1)\d+99/A', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'm turned off before the anchor' => ['pattern' => '/(?-m)^(?:19|1)\d+99/m', 'subjects' => ['1999', "\n1999"], 'found' => ['1999', null]];
        yield 'without the JIT' => ['pattern' => '/(*NO_JIT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'without the start optimizations' => ['pattern' => '/(*NO_START_OPT)(?:19|1)\d+99/', 'subjects' => ['1999', '19999'], 'found' => ['1999', '19999']];
        yield 'a counted capture, without the JIT' => ['pattern' => '/(*NO_JIT)(aa|a){2,}+/', 'subjects' => ['aa', 'aaa'], 'found' => ['aa', 'aaa']];
        yield 'a commit after a lazy repeat' => ['pattern' => '/b+?(*COMMIT)ab/', 'subjects' => ['bbab', 'bab'], 'found' => [null, 'bab']];
        yield 'a mark after a lazy repeat' => ['pattern' => '/b+?(*:n)ab/', 'subjects' => ['bbab', 'bab'], 'found' => ['bbab', 'bab']];
        yield 'a prune that no repeat stands with' => ['pattern' => '/(?:ab|b)(*PRUNE)a/', 'subjects' => ['bab', 'aba'], 'found' => ['ba', 'aba']];
        yield 'a prune beside an optional character' => ['pattern' => '/a?(*PRUNE)b/', 'subjects' => ['ab', 'aab', 'b'], 'found' => ['ab', 'ab', 'b']];
        yield 'a type counted under u, and no choice' => ['pattern' => '/a\w{2}b/u', 'subjects' => ['aabb', 'aaab'], 'found' => ['aabb', 'aaab']];
        yield 'a type counted after a class under u' => ['pattern' => '/[ab]\w{2}b/u', 'subjects' => ['aabb', 'baab'], 'found' => ['aabb', 'baab']];
        yield 'a property the match reads, in bytes' => ['pattern' => '/aaaa[\p{L}\d]+/', 'subjects' => ['aaaa', 'aaaaa'], 'found' => [null, 'aaaaa']];
        yield 'a property the match may skip, under u' => ['pattern' => '/aaaa[\p{L}\d]*/u', 'subjects' => ['aaaa', 'aaaaé'], 'found' => ['aaaa', 'aaaaé']];
        yield 'a property the match may skip, after the start' => ['pattern' => '/^aaaa[\p{L}\d]*/', 'subjects' => ['aaaa', 'aaaaa'], 'found' => ['aaaa', 'aaaaa']];
        yield 'a type counted after a choice, in bytes' => ['pattern' => '/(?:ab|b)\w{2}/', 'subjects' => ['baa', 'abaa'], 'found' => ['baa', 'abaa']];
        yield 'horizontal spaces counted, and no choice' => ['pattern' => '/a\h{2}b/', 'subjects' => ['a  b', 'a b'], 'found' => ['a  b', null]];
        yield 'a horizontal space after a choice, in bytes' => ['pattern' => '/(?:ab|b)\h/', 'subjects' => ['ab ', 'b  '], 'found' => ['ab ', 'b ']];
        yield 'a newline of one character' => ['pattern' => '/(*CR)[^a]b?c/', 'subjects' => ["a\r\nc", "a\nbc"], 'found' => ["\nc", "\nbc"]];
        yield 'the start of the subject, under a newline of two characters' => ['pattern' => '/(*ANYCRLF)^[^a]b?c/', 'subjects' => ["a\r\nc", "\nc"], 'found' => [null, "\nc"]];
        yield 'a newline of two characters, without the JIT' => ['pattern' => '/(*ANYCRLF)(*NO_JIT)[^a]b?c/', 'subjects' => ["a\r\nc", "\nc"], 'found' => [null, "\nc"]];
        yield 'a group counted possessively from two that repeats the choice of no capture' => ['pattern' => '/^(?:aa|a){2,}+/', 'subjects' => ['aa', 'aaa', 'a'], 'found' => ['aa', 'aaa', null]];
        yield 'a capture counted from two, given back' => ['pattern' => '/^(aa|a){2,}/', 'subjects' => ['aa', 'aaa'], 'found' => ['aa', 'aaa']];
        yield 'a capture repeated possessively from one' => ['pattern' => '/(aa|a)++/', 'subjects' => ['aa', 'aaa'], 'found' => ['aa', 'aaa']];
        yield 'a capture counted possessively twice' => ['pattern' => '/(aa|a){2}+/', 'subjects' => ['aa', 'aaa'], 'found' => ['aa', 'aaa']];
        yield 'a capture of one character counted possessively from two' => ['pattern' => '/^(a){2,}+/', 'subjects' => ['aa', 'a'], 'found' => ['aa', null]];
        yield 'a class counted from none, and no choice' => ['pattern' => '/abcd[ef]{0,2}/', 'subjects' => ['abcd', 'abcdef'], 'found' => ['abcd', 'abcdef']];
        yield 'two classes counted from none, and no choice' => ['pattern' => '/abcd[ef]{0,2}[gh]{0,2}/', 'subjects' => ['abcd', 'abcdeg'], 'found' => ['abcd', 'abcdeg']];
        yield 'a class counted from none, at the start' => ['pattern' => '/^x?abcd[ef]{0,2}/', 'subjects' => ['abcd', 'xabcdef'], 'found' => ['abcd', 'xabcdef']];
        yield 'an optional class before an alternative' => ['pattern' => '/abcd[ef]?|wxyz/', 'subjects' => ['wxyz', 'abcd'], 'found' => ['wxyz', 'abcd']];
        yield 'a class repeated before an alternative' => ['pattern' => '/abcd[ef]*|wxyz/', 'subjects' => ['wxyz', 'abcd'], 'found' => ['wxyz', 'abcd']];
        yield 'a class counted from one before an alternative' => ['pattern' => '/abcd[ef]{1,2}|wxyz/', 'subjects' => ['wxyz', 'abcdef'], 'found' => ['wxyz', 'abcdef']];
        yield 'a character counted from none before an alternative' => ['pattern' => '/abcdj{0,2}|wxyz/', 'subjects' => ['wxyz', 'abcdj'], 'found' => ['wxyz', 'abcdj']];
        yield 'a group counted from none before an alternative' => ['pattern' => '/abcd(?:efg){0,2}|wxyz/', 'subjects' => ['wxyz', 'abcdefg'], 'found' => ['wxyz', 'abcdefg']];
        yield 'a group counted once possessively that repeats nothing' => ['pattern' => '/(?:19|1){1}+99/', 'subjects' => ['1999', '199'], 'found' => ['1999', null]];
    }

    /**
     * Only a tree built by hand has a repeat whose count cannot be read: it
     * is taken for one without bound, told in brackets as without them.
     */
    #[Test]
    public function test_a_repeat_whose_count_cannot_be_read_has_no_bound(): void
    {
        // Oracle: the JIT of 10.35 to 10.42 misreads the repeat without bound
        // where it has no brackets, and every JIT reads the one of two right.
        foreach (['/(?:19|1)9+99/' => ['1999', self::BEFORE_10_43], '/(?:19|1)(?:9)+99/' => ['1999', []], '/(?:19|1)(?:9){2}/' => ['199', []], '/(?:19|1)9{2}/' => ['199', []]] as $pattern => [$subject, $lost]) {
            $this->assertSame([[$subject, 0]], self::matchesOf(PcreInterpreter::pattern($pattern), $subject), $pattern);
            if (self::runsTheJit()) {
                $this->assertSame(self::runsOneOf($lost) ? [] : [[$subject, 0]], JitInAFreshProcess::matches($pattern, $subject), $pattern.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        $sequence = self::tree('/(?:19|1)\d{3}/')->pattern;
        $this->assertInstanceOf(SequenceNode::class, $sequence);
        [$choice] = $sequence->children;
        $digit = new LiteralNode('9', 0, 0);
        foreach (['without brackets' => $digit, 'in brackets' => new GroupNode($digit, GroupType::NonCapturing)] as $where => $item) {
            foreach (['{two}' => true, '{2}' => false] as $count => $told) {
                $built = new SequenceNode([$choice, new QuantifierNode($item, $count, QuantifierType::Greedy, 0, 0)], 0, 0);
                $this->assertSame($told, JitMisreading::mayMisread($built, '', null, self::target('10.42')), $count.' '.$where);
            }
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)9+99/');
    }

    /**
     * One tree for "(?i)" and "(?i:)", which only the source tells apart:
     * the option comes to nothing, and the group is an item before "^".
     */
    #[Test]
    public function test_an_option_before_the_anchor_is_a_group_where_the_source_is_unknown(): void
    {
        // Oracle: a match of either starts at the start of a subject alone,
        // and the JIT of 10.35 to 10.42 loses it with the group.
        foreach (['/(?i)^(?:19|1)\d+99/' => [], '/(?i:)^(?:19|1)\d+99/' => self::BEFORE_10_43] as $pattern => $misread) {
            $this->assertSame([], self::matchesOf(PcreInterpreter::pattern($pattern), ' 1999'), $pattern);
            $this->assertSame([['1999', 0]], self::matchesOf(PcreInterpreter::pattern($pattern), '1999'), $pattern);
            if (self::runsTheJit()) {
                $this->assertSame(self::runsOneOf($misread) ? [] : [['1999', 0]], JitInAFreshProcess::matches($pattern, '1999'), $pattern.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (['/(?i)^(?:19|1)\d+99/' => false, '/(?i:)^(?:19|1)\d+99/' => true] as $pattern => $told) {
            $tree = self::tree($pattern);
            $this->assertSame($told, JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.42')), $pattern);
            $this->assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, null, self::target('10.42')), $pattern);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?i:)^(?:19|1)\d+99/');
    }

    /**
     * "(?m)" after an anchor holds in the next alternative, whose "^" is no
     * anchor then; without the source it may be "(?m:)", which holds there no
     * longer, and the pattern is told. "(?-m)" makes that "^" an anchor, and
     * without the source it may be "(?-m:)", past which "m" still holds.
     */
    #[Test]
    public function test_an_option_after_the_anchor_holds_in_the_next_alternative_where_the_source_is_unknown(): void
    {
        // Oracle: those whose "^" reads "m" start a match at the second line,
        // and the JIT of 10.35 to 10.42 misreads them, there and at the start.
        foreach (['/^(?m)x|^(?:19|1)\d+99/' => [['1999', 1]], '/^(?m:)x|^(?:19|1)\d+99/' => [], '/^(?m:x)|^(?:19|1)\d+99/' => [], '/^x|^(?:19|1)\d+99/' => [], '/^(?i)x|^(?:19|1)\d+99/' => [], '/\A(?-m)x|^(?:19|1)\d+99/m' => [], '/\A(?-m:)x|^(?:19|1)\d+99/m' => [['1999', 1]]] as $pattern => $found) {
            foreach (["\n1999" => $found, '1999' => [['1999', 0]]] as $subject => $matches) {
                $subject = (string) $subject;
                $this->assertSame($matches, self::matchesOf(PcreInterpreter::pattern($pattern), $subject), $pattern);
                if (self::runsTheJit()) {
                    $this->assertSame([] !== $found && self::runsOneOf(self::BEFORE_10_43) ? [] : $matches, JitInAFreshProcess::matches($pattern, $subject), $pattern.' on PCRE2 '.\PCRE_VERSION);
                }
            }
        }

        foreach (['/^(?m)x|^(?:19|1)\d+99/' => [true, true], '/^(?m:)x|^(?:19|1)\d+99/' => [false, true], '/^(?m:x)|^(?:19|1)\d+99/' => [false, false], '/^x|^(?:19|1)\d+99/' => [false, false], '/^(?i)x|^(?:19|1)\d+99/' => [false, false], '/\A(?-m)x|^(?:19|1)\d+99/m' => [false, true], '/\A(?-m:)x|^(?:19|1)\d+99/m' => [true, true]] as $pattern => $told) {
            $tree = self::tree($pattern);
            $this->assertSame($told, [
                JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.42')),
                JitMisreading::mayMisread($tree->pattern, $tree->flags, null, self::target('10.42')),
            ], $pattern);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/^(?m)x|^(?:19|1)\d+99/');
    }

    #[Test]
    public function test_a_rewrite_may_lose_a_match_for_a_target_before_10_43_only(): void
    {
        // Oracle: the interpreter finds "1999" with each, and the JIT with
        // the rewrite before 10.35 and from 10.43 only, with the two named
        // spellings alike. A release before 10.35 is told what 10.35 is.
        foreach (['/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', '/(?P<n>19|1)\d+99/', '/(?<n>19|1)\d+99/', '/(?:19|1)(?:\d)?99/', '/(?:19|1)\d?99/'] as $read) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($read), '1999', $matches), $read);
            $this->assertSame('1999', $matches[0], $read);
        }
        if (self::runsTheJit()) {
            foreach (['/(?:19|1)(?:\d)+99/', '/(?:19|1)(?:\d)?99/', '/(?:19|1)\d?99/'] as $read) {
                $this->assertSame([['1999', 0]], JitInAFreshProcess::matches($read, '1999'), $read);
            }
            foreach (['/(?:19|1)\d+99/', '/(?P<n>19|1)\d+99/', '/(?<n>19|1)\d+99/'] as $read) {
                $this->assertSame(PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace), 1 === JitInAFreshProcess::matched($read, '1999'), $read.' on PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (['10.33', '10.35', '10.37', '10.39', '10.40', '10.42'] as $release) {
            $this->assertTrue(self::mayLoseAMatch('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', self::target($release)), $release);
        }
        foreach (['10.43', '10.44', '10.46', '10.50'] as $release) {
            $this->assertFalse(self::mayLoseAMatch('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', self::target($release)), $release);
        }
        $this->assertTrue(self::mayLoseAMatch('/(?:19|1)(?:\d)+99/', '/(?:19|1)\d+99/', null), 'The release unknown.');

        // Another spelling loses no more, nor a rewrite the JIT reads right.
        $this->assertFalse(self::mayLoseAMatch('/(?P<n>19|1)\d+99/', '/(?<n>19|1)\d+99/', null));
        $this->assertFalse(self::mayLoseAMatch('/(?:19|1)(?:\d)?99/', '/(?:19|1)\d?99/', null));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(?:19|1)(?:\d)+99/');
    }

    /**
     * PCRE2 compiles a class and a type apart, "[0-9]" and "\d": the JIT of
     * 10.46 and 10.50 reads the first alone right, that of the releases up
     * to 10.44 neither.
     */
    #[Test]
    public function test_a_class_written_as_a_type_may_lose_a_match_on_every_release(): void
    {
        // Oracle, PCRE2 10.35 to 10.50.
        foreach (['/a{4}[0-9][\pL]?/', '/a{4}\d[\pL]?/'] as $read) {
            $this->assertSame([['aaaa1', 0]], self::matchesOf(PcreInterpreter::pattern($read), 'aaaa1'), $read);
        }
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame(self::runsOneOf(['10.49', '10.50']) ? [['aaaa1', 0]] : [], JitInAFreshProcess::matches('/a{4}[0-9][\pL]?/', 'aaaa1'), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame([], JitInAFreshProcess::matches('/a{4}\d[\pL]?/', 'aaaa1'), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayLoseAMatch('/a{4}[0-9][\pL]?/', '/a{4}\d[\pL]?/', self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayLoseAMatch('/a{4}[0-9][\pL]?/', '/a{4}\d[\pL]?/', null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/a{4}\d[\pL]?/');
    }

    /**
     * With brackets of its own around the choice, every JIT goes back into a
     * counted capture; without them that of 10.50 does not either, where the
     * capture holds another.
     */
    #[Test]
    public function test_brackets_taken_out_of_a_counted_capture_may_lose_a_match_on_every_release(): void
    {
        // Oracle, PCRE2 10.35 to 10.50.
        foreach (['/((?:aa|(a))){2,}+/', '/(aa|(a)){2,}+/'] as $read) {
            $this->assertSame(['aa', 0], (self::matchesOf(PcreInterpreter::pattern($read), 'aa') ?: [])[0] ?? null, $read);
        }
        if (self::runsTheJit()) {
            $this->assertSame(['aa', 0], (JitInAFreshProcess::matches('/((?:aa|(a))){2,}+/', 'aa') ?: [])[0] ?? null, 'PCRE2 '.\PCRE_VERSION);
            if (self::runsAReleaseRead()) {
                $this->assertSame([], JitInAFreshProcess::matches('/(aa|(a)){2,}+/', 'aa'), 'PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (array_keys(self::targets()) as $release) {
            $this->assertTrue(self::mayLoseAMatch('/((?:aa|(a))){2,}+/', '/(aa|(a)){2,}+/', self::target($release)), 'PCRE2 '.$release);
        }
        $this->assertTrue(self::mayLoseAMatch('/((?:aa|(a))){2,}+/', '/(aa|(a)){2,}+/', null), 'The release unknown.');

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(aa|(a)){2,}+/');
    }

    /**
     * "r", read from 10.43 on, hides no option set beside it: "m" gives "^"
     * more than one start to try, and without "m" it has one.
     *
     * @param bool $told whether the JIT of 10.44 to 10.50 finds nothing in "aaaa"
     */
    #[Test]
    #[DataProvider('provideStartsOfLineSetBesideR')]
    public function test_a_start_of_line_set_beside_r_is_told(string $pattern, bool $told): void
    {
        if (PcreTarget::runtime()->pcreAtLeast('10.43')) {
            $this->assertSame([['aaaa', 0]], self::matchesOf(PcreInterpreter::pattern($pattern), 'aaaa'), 'Oracle: the interpreter reads the four characters.');
            if (self::runsTheJit() && self::runsAReleaseRead()) {
                $this->assertSame($told ? [] : [['aaaa', 0]], JitInAFreshProcess::matches($pattern, 'aaaa'), 'Oracle: PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (['10.44', '10.49', '10.50'] as $release) {
            $tree = RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse($pattern);
            $this->assertSame($told, JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target($release)), 'PCRE2 '.$release);
        }

        // Before 10.43 or without the JIT, everything above but the oracle has run.
        $this->requiresPcre2('10.43', 'the option "r"');
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, told: bool}>
     */
    public static function provideStartsOfLineSetBesideR(): iterable
    {
        yield 'r before m' => ['pattern' => '/(?rm)^aaaa[\pL]*/', 'told' => true];
        yield 'm before r' => ['pattern' => '/(?mr)^aaaa[\pL]*/', 'told' => true];
        yield 'on the group that holds it' => ['pattern' => '/(?rm:^aaaa[\pL]*)/', 'told' => true];
        yield 'r turned off beside m' => ['pattern' => '/(?m-r)^aaaa[\pL]*/', 'told' => true];
        yield 'every option turned off but m and r' => ['pattern' => '/(?^mr)^aaaa[\pL]*/', 'told' => true];
        yield 'digits kept to ASCII before m' => ['pattern' => '/(?aDm)^aaaa[\pL]*/', 'told' => true];
        yield 'r alone' => ['pattern' => '/(?r)^aaaa[\pL]*/', 'told' => false];
        yield 'm turned off beside r' => ['pattern' => '/(?r-m)^aaaa[\pL]*/m', 'told' => false];
        yield 'every option turned off but r' => ['pattern' => '/(?^r)^aaaa[\pL]*/m', 'told' => false];
    }

    /**
     * A call that returns a group sets it, as a capture does.
     */
    #[Test]
    public function test_a_call_that_returns_a_group_in_a_counted_capture_is_told(): void
    {
        $pattern = '/(aa|(?2(3))){2,}+(?(DEFINE)((a)))/';
        if (PcreTarget::runtime()->pcreAtLeast('10.47')) {
            $this->assertSame(['aa', 0], (self::matchesOf(PcreInterpreter::pattern($pattern), 'aa') ?: [])[0] ?? null, 'Oracle: the interpreter reads both characters.');
            if (self::runsTheJit() && self::runsAReleaseRead()) {
                $this->assertSame([], JitInAFreshProcess::matches($pattern, 'aa'), 'Oracle: the JIT finds nothing, PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (['10.49', '10.50'] as $release) {
            $tree = RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse($pattern);
            $this->assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target($release)), 'PCRE2 '.$release);
        }

        // Before 10.47 or without the JIT, everything above but the oracle has run.
        $this->requiresPcre2('10.47', 'a call that returns groups');
        $this->requiresJit($pattern);
    }

    /**
     * An extended class is a class: one that holds a property, and one
     * counted from none up to 10.47.
     */
    #[Test]
    public function test_an_extended_class_the_match_may_skip_is_told(): void
    {
        [$property, $counted] = ['/aaaa(?[ \p{L} + \d ])?/', '/abcd(?[ [ef] + [gz] ]){0,2}|wxyz/'];
        [$propertyInBrackets, $countedInBrackets] = ['/aaaa(?:(?[ \p{L} + \d ]))?/', '/abcd(?:(?[ [ef] + [gz] ])){0,2}|wxyz/'];
        if (PcreTarget::runtime()->pcreAtLeast('10.45')) {
            // Oracle: the interpreter finds the two subjects.
            $this->assertSame([[['aaaa', 0]], [['wxyz', 0]]], [self::matchesOf(PcreInterpreter::pattern($property), 'aaaa'), self::matchesOf(PcreInterpreter::pattern($counted), 'wxyz')]);
            $this->assertSame([[['aaaa', 0]], [['wxyz', 0]]], [self::matchesOf(PcreInterpreter::pattern($propertyInBrackets), 'aaaa'), self::matchesOf(PcreInterpreter::pattern($countedInBrackets), 'wxyz')]);
            if (self::runsTheJit() && self::runsAReleaseRead()) {
                // The JIT finds them too where the class stands in brackets of its own.
                $this->assertSame([[['aaaa', 0]], [['wxyz', 0]]], [JitInAFreshProcess::matches($propertyInBrackets, 'aaaa'), JitInAFreshProcess::matches($countedInBrackets, 'wxyz')], 'PCRE2 '.\PCRE_VERSION);
                $this->assertSame([], JitInAFreshProcess::matches($property, 'aaaa'), 'PCRE2 '.\PCRE_VERSION);
                // PCRE2 10.45 and 10.47 as released find nothing.
                if (self::isKnownFor(['10.47'])) {
                    $this->assertSame([['wxyz', 0]], JitInAFreshProcess::matches($counted, 'wxyz'), 'PCRE2 '.\PCRE_VERSION);
                }
            }
        }

        $told = [];
        foreach (['10.45', '10.46', '10.48', '10.50'] as $release) {
            foreach ([$property, $counted] as $pattern) {
                $tree = RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse($pattern);
                $told[$release][] = JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target($release));
            }
        }
        $this->assertSame(['10.45' => [true, true], '10.46' => [true, true], '10.48' => [true, false], '10.50' => [true, false]], $told);

        // Read as they stand too, beside the class in brackets of its own.
        $apart = [];
        foreach (['10.46', '10.50'] as $release) {
            $parser = RegexParser::create(['cache' => null, 'pcre_version' => $release]);
            foreach ([[$property, $propertyInBrackets], [$counted, $countedInBrackets]] as [$pattern, $inBrackets]) {
                $apart[$release][] = JitMisreading::mayReadApart($parser->parse($pattern), $parser->parse($inBrackets), self::target($release));
            }
        }
        $this->assertSame(['10.46' => [true, true], '10.50' => [true, false]], $apart);

        // Before 10.45 or without the JIT, everything above but the oracle has run.
        $this->requiresPcre2('10.45', 'extended classes');
        $this->requiresJit($property);
    }

    /**
     * From 10.50 on the JIT misreads a counted capture that sets something
     * where it repeats, not one a call that sets something follows.
     */
    #[Test]
    public function test_a_call_past_a_counted_capture_is_not_told_from_10_50(): void
    {
        $pattern = '/(aa|a){2,}+(?2)(?(DEFINE)(b\K))/';
        $read = self::matchesOf(PcreInterpreter::pattern($pattern), 'aab') ?: [];
        $this->assertSame([['', 3], ['a', 1]], \array_slice($read, 0, 2), 'Oracle: the interpreter reads the two characters apart.');
        if (self::runsTheJit() && self::runsAReleaseRead()) {
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.50') ? $read : [], JitInAFreshProcess::matches($pattern, 'aab'), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (['10.42' => true, '10.44' => true, '10.46' => true, '10.50' => false] as $release => $told) {
            $this->assertSame($told, self::mayMisread($pattern, self::target($release)), 'PCRE2 '.$release);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * A pattern in bytes that holds a property has its rewrite read for
     * every release, as one under a newline of two characters, and one with
     * a count that has no upper bound. From 10.50 no other has, nor for 10.44 one without a verb and without a count that
     * has no upper bound, nor from 10.45 to 10.49 one like it in bytes that
     * holds none of the six types whose count it misreads, nor, up to 10.47,
     * a count from none.
     *
     * @param list<string> $misread the releases whose JIT misreads the pattern (JitReadings)
     * @param list<string> $read    those its rewrite is read for, among 10.42, 10.43, 10.44, 10.45, 10.48 and 10.50
     */
    #[Test]
    #[DataProvider('provideWhereARewriteIsRead')]
    public function test_a_rewrite_is_read_where_the_jit_of_the_target_may_misread_it(string $pattern, string $subject, array $misread, array $read): void
    {
        // Oracle: where the rewrite is not read, the JIT reads the pattern
        // as the interpreter does.
        $matches = self::matchesOf(PcreInterpreter::pattern($pattern), $subject);
        $this->assertIsArray($matches);
        if (self::runsTheJit() && self::isKnownFor($misread)) {
            $found = JitInAFreshProcess::matches($pattern, $subject);
            $this->assertIsArray($found);
            $this->assertSame(self::runsOneOf($misread), $matches !== $found, 'PCRE2 '.\PCRE_VERSION);
        }

        $asked = [];
        $tree = self::tree($pattern);
        foreach (['10.42', '10.43', '10.44', '10.45', '10.48', '10.50'] as $release) {
            JitMisreading::mayLoseAMatch($tree, static function () use ($tree, $release, &$asked): RegexNode {
                $asked[] = $release;

                return $tree;
            }, self::target($release));
        }
        $this->assertSame($read, $asked);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, misread: list<string>, read: list<string>}>
     */
    public static function provideWhereARewriteIsRead(): iterable
    {
        $every = ['10.42', '10.43', '10.44', '10.45', '10.48', '10.50'];
        yield 'a repeat after a choice' => ['pattern' => '/(?:19|1)\d+99/', 'subject' => '1999', 'misread' => self::BEFORE_10_43, 'read' => ['10.42', '10.43']];
        yield 'a repeat after a choice, under u' => ['pattern' => '/(?:19|1)\d+99/u', 'subject' => '1999', 'misread' => self::BEFORE_10_43, 'read' => ['10.42', '10.43', '10.45', '10.48']];
        yield 'an atomic group' => ['pattern' => '/(?>9+?)1/', 'subject' => '991', 'misread' => self::BEFORE_10_43, 'read' => ['10.42', '10.43']];
        yield 'a group counted possessively' => ['pattern' => '/(?:9+?){2}+1/', 'subject' => '9991', 'misread' => self::BEFORE_10_43, 'read' => ['10.42', '10.43']];
        yield 'a choice captured twice or more, possessively' => ['pattern' => '/(aa|a){2,}+/', 'subject' => 'aa', 'misread' => self::BEFORE_10_50, 'read' => $every];
        yield 'a repeat from two after a choice' => ['pattern' => '/(?:19|1)\d{2,}99/', 'subject' => '19999', 'misread' => [], 'read' => $every];
        yield 'a prune' => ['pattern' => '/b+?(*PRUNE)ab/', 'subject' => 'bbab', 'misread' => self::BEFORE_10_50, 'read' => ['10.42', '10.43', '10.44', '10.45', '10.48']];
        yield 'horizontal spaces counted in brackets' => ['pattern' => '/x?a(?:\h)(?:\h)/', 'subject' => 'a  ', 'misread' => [], 'read' => ['10.42', '10.43', '10.45', '10.48']];
        yield 'word characters in brackets' => ['pattern' => '/x?a(?:\w)(?:\w)/', 'subject' => 'aaa', 'misread' => [], 'read' => ['10.42', '10.43']];
        yield 'a property' => ['pattern' => '/aaaa\pL*/', 'subject' => 'aaaa', 'misread' => [], 'read' => $every];
        yield 'a property refused' => ['pattern' => '/aaaa\PL*/', 'subject' => 'aaaa', 'misread' => [], 'read' => $every];
        yield 'word characters by their properties' => ['pattern' => '/(*UCP)aaaa\w*/', 'subject' => 'aaaa', 'misread' => [], 'read' => $every];
        yield 'a property under u' => ['pattern' => '/aaaa\pL*/u', 'subject' => 'aaaa', 'misread' => [], 'read' => ['10.42', '10.43', '10.45', '10.48']];
        yield 'a newline of two characters' => ['pattern' => '/(*ANYCRLF)[^a]b?c/', 'subject' => "a\r\nc", 'misread' => self::EVERY_RELEASE, 'read' => $every];
        yield 'a newline of one character' => ['pattern' => '/(*CR)[^a]b?c/', 'subject' => "a\r\nc", 'misread' => [], 'read' => ['10.42', '10.43', '10.44', '10.45', '10.48']];
        yield 'a class counted from none' => ['pattern' => '/x?abcd(?:e|f){0,2}/', 'subject' => 'abcd', 'misread' => [], 'read' => ['10.42', '10.43', '10.45']];
        yield 'a class counted from none, its count padded' => ['pattern' => '/x?abcd[ef]{ 0 , 2 }/', 'subject' => 'abcd', 'misread' => ['10.47'], 'read' => ['10.42', '10.43', '10.45']];
    }

    /**
     * A count padded with spaces, read from 10.43 on, has no upper bound
     * either.
     */
    #[Test]
    public function test_a_rewrite_is_read_beside_a_count_padded_with_spaces(): void
    {
        $pattern = '/(aa|a){2, }+/';
        if (PcreTarget::runtime()->pcreAtLeast('10.43')) {
            $this->assertSame([['aa', 0]], \array_slice(self::matchesOf(PcreInterpreter::pattern($pattern), 'aa') ?: [], 0, 1), 'Oracle: the interpreter reads both characters.');
            if (self::runsTheJit() && self::isKnownFor(self::BEFORE_10_50)) {
                $this->assertSame(!self::runsOneOf(self::BEFORE_10_50), [] !== JitInAFreshProcess::matches($pattern, 'aa'), 'Oracle: PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach (['10.44', '10.49'] as $release) {
            $tree = RegexParser::create(['cache' => null, 'pcre_version' => $release])->parse($pattern);
            $asked = false;
            JitMisreading::mayLoseAMatch($tree, static function () use ($tree, &$asked): RegexNode {
                $asked = true;

                return $tree;
            }, self::target($release));
            $this->assertTrue($asked, 'PCRE2 '.$release);
        }

        // Before 10.43 or without the JIT, everything above but the oracle has run.
        $this->requiresPcre2('10.43', 'a count padded with spaces');
        $this->requiresJit($pattern);
    }

    /**
     * Sixteen times the pattern takes about sixteen times as long, how deep
     * its groups stand included.
     *
     * @param \Closure(int): string $pattern
     */
    #[Test]
    #[DataProvider('provideWidePatterns')]
    public function test_reading_a_wide_pattern_takes_time_in_line_with_its_length(\Closure $pattern, int $units): void
    {
        [$short, $long] = [$pattern($units), $pattern(16 * $units)];
        // Oracle: the engine compiles both.
        $this->assertNotFalse(preg_match(PcreInterpreter::pattern($short), ''));
        $this->assertNotFalse(preg_match(PcreInterpreter::pattern($long), ''));

        // A rewrite that changes nothing is compared to its end. The parser
        // is not timed: how long it takes over deep groups turns on what the
        // process holds.
        $read = static function (string $source): \Closure {
            $tree = self::tree($source);

            return static function () use ($tree): void {
                self::assertFalse(JitMisreading::mayLoseAMatch($tree, static fn (): RegexNode => $tree, self::target('10.35')));
                self::assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.35')));
            };
        };
        $seconds = CpuClock::leastPerRunInTurn(['short' => $read($short), 'long' => $read($long)]);

        $this->assertGreaterThan(5e-5, $seconds['short']);
        $this->assertLessThan(40 * $seconds['short'], $seconds['long'], \sprintf('%.2f ms for %d units, %.2f ms for %d.', 1e3 * $seconds['short'], $units, 1e3 * $seconds['long'], 16 * $units));
    }

    /**
     * An item is not read again for each group it stands in: the same ones
     * take 1.2 to 1.4 times as long under 240 groups in one another as under
     * ten, where a reading of each group's whole body would take 24 times.
     */
    #[Test]
    public function test_an_item_is_read_as_fast_however_deep_it_stands(): void
    {
        $reads = [];
        foreach ([10, 240] as $depth) {
            $pattern = '/'.str_repeat('(?:19|1', $depth).str_repeat('a?b', 3200).str_repeat(')', $depth).'\d+99/';
            // Oracle: the engine compiles both.
            $this->assertNotFalse(preg_match(PcreInterpreter::pattern($pattern), ''));
            $tree = self::tree($pattern);
            $reads[$depth] = static function () use ($tree): void {
                self::assertTrue(JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, self::target('10.35')));
            };
        }

        $seconds = CpuClock::leastPerRunInTurn($reads);

        $this->assertLessThan(5 * $seconds[10], $seconds[240], \sprintf('%.2f ms under 240 groups, %.2f ms under ten.', 1e3 * $seconds[240], 1e3 * $seconds[10]));
    }

    /**
     * @return iterable<string, array{pattern: \Closure(int): string, units: int}>
     */
    public static function provideWidePatterns(): iterable
    {
        yield 'alternatives that each hold a misread repeat' => ['pattern' => static fn (int $units): string => '/x'.str_repeat('|(?:19|1)(?:\d)+99', $units).'/', 'units' => 50];
        yield 'a long word' => ['pattern' => static fn (int $units): string => '/(?:19|1)'.str_repeat('word', $units).'\d+99/', 'units' => 200];
        yield 'copies of a group' => ['pattern' => static fn (int $units): string => '/(?:'.str_repeat('(?:19|1)', $units).'){9}\d+99/', 'units' => 25];
        yield 'choices in one another' => ['pattern' => static fn (int $units): string => '/'.str_repeat('(?:19|1', $units).str_repeat('a?b', 10 * $units).str_repeat(')', $units).'\d+99/', 'units' => 10];
        yield 'references to one name' => ['pattern' => static fn (int $units): string => '/(?<n>19|1)\d+'.str_repeat('\k<n>', $units).'/', 'units' => 200];
    }

    private static function target(string $release): PcreTarget
    {
        return new PcreTarget(80400, $release);
    }

    private static function mayMisread(string $pattern, ?PcreTarget $target): bool
    {
        $tree = self::tree($pattern);

        return JitMisreading::mayMisread($tree->pattern, $tree->flags, $tree->source, $target);
    }

    private static function mayLoseAMatch(string $written, string $rewrite, ?PcreTarget $target): bool
    {
        return JitMisreading::mayLoseAMatch(self::tree($written), static fn (): RegexNode => self::tree($rewrite), $target);
    }

    private static function tree(string $pattern): RegexNode
    {
        return RegexParser::create(['cache' => null])->parse($pattern);
    }

    /**
     * The matches, offsets with them and unset groups as null, or false
     * when the pattern does not compile.
     *
     * @return array<array-key, array{string|null, int}>|false
     */
    private static function matchesOf(string $pattern, string $subject): array|false
    {
        $matches = [];

        return false === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? false : $matches;
    }
}
