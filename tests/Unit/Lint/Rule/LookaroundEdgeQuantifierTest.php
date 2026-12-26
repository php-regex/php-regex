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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lookahead only checks that its body can match: the last item repeated
 * past its minimum changes nothing, as the first item of a lookbehind.
 * PHP 8.4.26 / PCRE2 10.49: each reported pattern gives the same
 * preg_match_all() result, offsets included, as the rewrite the message
 * names, on every subject below; each silent one differs on one at least.
 */
final class LookaroundEdgeQuantifierTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    private const RULE = 'regex.lint.lookaround.edgeQuantifier';

    private const SUBJECTS = ['', 'a', 'aa', 'aaa', 'aaaa', 'aaaaaaa', 'ab', 'aab', 'abb', 'b', 'ba', 'baa', 'aaab', 'xaaay', 'xa', 'xaa', 'aax', 'aab!', "\r\na"];

    #[Test]
    #[DataProvider('provideEdgeQuantifiers')]
    public function test_a_quantifier_past_its_minimum_at_the_edge_of_a_lookaround_is_reported(string $pattern, string $rewrite, string $message): void
    {
        // A lookbehind may hold branches of different lengths only from
        // PCRE2 10.43: older engines refuse the range the rewrite names.
        if ('/(?<=a{2,6})b/' === $pattern) {
            $this->requiresPcre2('10.43', $pattern);
        }

        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(
                [preg_match_all($rewrite, $subject, $expected, \PREG_OFFSET_CAPTURE), $expected],
                [preg_match_all($pattern, $subject, $actual, \PREG_OFFSET_CAPTURE), $actual],
                $pattern.' on '.$subject,
            );
        }

        $this->assertSame([$message], $this->messages($pattern, true));
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, message: string}>
     */
    public static function provideEdgeQuantifiers(): iterable
    {
        yield 'a range ending a lookahead' => ['pattern' => '/x(?=a{2,6})/', 'rewrite' => '/x(?=a{2})/', 'message' => '"a{2,6}" at offset 4 ends a lookahead: only its minimum is ever checked, "(?=a{2})" asserts the same.'];
        yield 'a star ending a lookahead' => ['pattern' => '/(?=ab*)/', 'rewrite' => '/(?=a)/', 'message' => '"b*" at offset 4 ends a lookahead: only its minimum is ever checked, "(?=a)" asserts the same.'];
        yield 'a lazy plus ending a lookahead' => ['pattern' => '/(?=a+?)a/', 'rewrite' => '/(?=a)a/', 'message' => '"a+?" at offset 3 ends a lookahead: only its minimum is ever checked, "(?=a)" asserts the same.'];
        yield 'a range ending a negative lookahead' => ['pattern' => '/(?!a{2,6})a/', 'rewrite' => '/(?!a{2})a/', 'message' => '"a{2,6}" at offset 3 ends a lookahead: only its minimum is ever checked, "(?!a{2})" asserts the same.'];
        yield 'a range starting a lookbehind' => ['pattern' => '/(?<=a{2,6})b/', 'rewrite' => '/(?<=a{2})b/', 'message' => '"a{2,6}" at offset 4 starts a lookbehind: only its minimum is ever checked, "(?<=a{2})" asserts the same.'];
        yield 'a range ending one alternative' => ['pattern' => '/(?=b|a{2,3})/', 'rewrite' => '/(?=b|a{2})/', 'message' => '"a{2,3}" at offset 5 ends a lookahead: only its minimum is ever checked, "(?=b|a{2})" asserts the same.'];
        // A class that writes neither "\r" nor "\n" moves no start a search tries.
        yield 'a class dropped under CRLF, without the JIT' => ['pattern' => '/(*NO_JIT)(*CRLF)(?=a[bc]*)/', 'rewrite' => '/(*NO_JIT)(*CRLF)(?=a)/', 'message' => '"[bc]*" at offset 20 ends a lookahead: only its minimum is ever checked, "(?=a)" asserts the same.'];
    }

    #[Test]
    #[DataProvider('provideCheckedQuantifiers')]
    public function test_a_quantifier_whose_count_matters_is_not_reported(string $pattern, string $rewrite): void
    {
        // Every lookbehind here has a variable length, which compiles from
        // PCRE2 10.43 on: before, both sides fail alike and prove nothing.
        // Each one tells the pattern from its rewrite under the JIT, which
        // PHP runs by default. PCRE2's interpreter reads the end of the
        // subject in a variable-length lookbehind at the real end, as a
        // fixed-length one does: there /(?<=b{1,2}\z)a/ and /(?<=b\z)a/
        // answer alike (10.44 to 10.49, pcre.jit=0).
        $lookbehind = str_contains($pattern, '(?<');
        if ($lookbehind) {
            $this->requiresPcre2('10.43', $pattern);
        }

        // A pattern another test compiled with the JIT off stays so in PHP's
        // cache, so the patterns run here under a delimiter of their own, and
        // the comparison sets the JIT whatever an earlier test left: the rows
        // read the JIT's answer.
        if (!$lookbehind || self::runsTheJit()) {
            $jit = (string) \ini_get('pcre.jit');
            ini_set('pcre.jit', '1');

            try {
                $differs = false;
                foreach (self::SUBJECTS as $subject) {
                    $original = [preg_match_all(self::keyed($pattern), $subject, $actual, \PREG_OFFSET_CAPTURE), $actual];
                    $differs = $differs || $original !== [preg_match_all(self::keyed($rewrite), $subject, $expected, \PREG_OFFSET_CAPTURE), $expected];
                }
            } finally {
                ini_set('pcre.jit', $jit);
            }

            $this->assertTrue($differs, $pattern.' behaves as '.$rewrite);
        }

        $this->assertSame([], $this->messages($pattern, true));

        if ($lookbehind) {
            // Without the JIT, everything above but the JIT oracle has run.
            $this->requiresJit($pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string}>
     */
    public static function provideCheckedQuantifiers(): iterable
    {
        yield 'a capture keeps the run' => ['pattern' => '/(?=(a{2,6}))/', 'rewrite' => '/(?=(a{2}))/'];
        yield 'an anchor follows the repeat' => ['pattern' => '/(?=a{2,6}$)/', 'rewrite' => '/(?=a{2}$)/'];
        yield 'the repeat starts a lookahead' => ['pattern' => '/(?=a{1,3}b)/', 'rewrite' => '/(?=ab)/'];
        // A lookbehind of variable length reads the end of the subject at
        // its own position, one of fixed length the real one: cutting the
        // repeat may turn the first into the second.
        yield 'an end anchor in a lookbehind' => ['pattern' => '/(?<=b{1,2}\z)a/', 'rewrite' => '/(?<=b\z)a/'];
        yield 'a lookahead in a lookbehind' => ['pattern' => '/(?<=b{1,2}(?=a))a/', 'rewrite' => '/(?<=b(?=a))a/'];
        yield 'an end anchor in another branch of a lookbehind' => ['pattern' => '/(?<!\z|b?c)/', 'rewrite' => '/(?<!\z|c)/'];
        yield 'a word boundary in a lookbehind' => ['pattern' => '/(?<=b{1,2}\b)/', 'rewrite' => '/(?<=b\b)/'];
        // Under "(*CRLF)" a search tries the start between a "\r" and a "\n"
        // only where the pattern writes one of them: dropping the "\r" the
        // lookahead writes moves where a match starts. With the JIT nothing
        // is said under "(*CRLF)", whatever the pattern writes.
        yield 'a carriage return dropped under CRLF' => ['pattern' => '/(*CRLF)(?=\r*)\N*a/', 'rewrite' => '/(*CRLF)(?=)\N*a/'];
        yield 'an escaped carriage return dropped under CRLF' => ['pattern' => '/(*CRLF)(?=\x0d*)\N*a/', 'rewrite' => '/(*CRLF)(?=)\N*a/'];
        yield 'a class of a carriage return dropped under CRLF' => ['pattern' => '/(*CRLF)(?=[\r]?)\N*a/', 'rewrite' => '/(*CRLF)(?=)\N*a/'];
        yield 'a carriage return dropped under CRLF, without the JIT' => ['pattern' => '/(*NO_JIT)(*CRLF)(?=\r*)\N*a/', 'rewrite' => '/(*NO_JIT)(*CRLF)(?=)\N*a/'];
        yield 'an escaped carriage return dropped under CRLF, without the JIT' => ['pattern' => '/(*NO_JIT)(*CRLF)(?=\x0d*)\N*a/', 'rewrite' => '/(*NO_JIT)(*CRLF)(?=)\N*a/'];
        yield 'a class of a carriage return dropped under CRLF, without the JIT' => ['pattern' => '/(*NO_JIT)(*CRLF)(?=[\r]?)\N*a/', 'rewrite' => '/(*NO_JIT)(*CRLF)(?=)\N*a/'];
    }

    /**
     * The JIT of every release up to 10.50 may start a match between a "\r"
     * and the "\n" after it under these newlines: a pattern under one is left as it
     * is, whether that match is possible or not.
     */
    #[Test]
    public function test_a_quantifier_under_a_newline_of_two_characters_is_not_reported(): void
    {
        // Oracle: the interpreter starts no match between the two in this
        // one, and the JIT does; under "(*LF)" both start one there.
        $this->assertSame(0, preg_match(PcreInterpreter::pattern('/(*CRLF)[^a]b?c/'), "a\r\nc"));
        $this->assertSame(1, preg_match(PcreInterpreter::pattern('/(*LF)[^a]b?c/'), "a\r\nc", $matches, \PREG_OFFSET_CAPTURE));
        $this->assertSame([["\nc", 2]], $matches);
        if (self::runsTheJit()) {
            $this->assertSame([["\nc", 2]], JitInAFreshProcess::matches('/(*LF)[^a]b?c/', "a\r\nc"), 'PCRE2 '.\PCRE_VERSION);
            if (self::runsAReleaseRead()) {
                $this->assertSame([["\nc", 2]], JitInAFreshProcess::matches('/(*CRLF)[^a]b?c/', "a\r\nc"), 'PCRE2 '.\PCRE_VERSION);
            }
        }
        foreach (self::SUBJECTS as $subject) {
            foreach (['/(*CRLF)(?=a[bc]*)/' => '/(*CRLF)(?=a)/', '/(*LF)(?=a[bc]*)/' => '/(*LF)(?=a)/'] as $pattern => $rewrite) {
                $this->assertSame(
                    [preg_match_all($rewrite, $subject, $expected, \PREG_OFFSET_CAPTURE), $expected],
                    [preg_match_all($pattern, $subject, $actual, \PREG_OFFSET_CAPTURE), $actual],
                    $pattern.' on '.$subject,
                );
            }
        }

        $this->assertSame([], $this->messages('/(*CRLF)(?=a[bc]*)/', true));
        $this->assertCount(1, $this->messages('/(*LF)(?=a[bc]*)/', true));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit('/(*CRLF)[^a]b?c/');
    }

    #[Test]
    public function test_a_fixed_count_or_a_non_atomic_lookahead_is_not_reported(): void
    {
        $this->assertSame([], $this->messages('/(?=a{2})/', true));
        $this->assertSame([], $this->messages('/(*napla:a{2,6})a/', true));
    }

    /**
     * What the automata cannot answer keeps the rule silent: a possessive
     * repeat, an ASCII option the questions cannot carry; and a body that
     * holds a capture anywhere, or nothing but a comment.
     */
    #[Test]
    public function test_a_body_the_rule_cannot_judge_is_not_reported(): void
    {
        // The ASCII digit option is PCRE2 10.43.
        $this->requiresPcre2('10.43', '/(?aD)x(?=a{2,6})/');

        $this->assertSame([], $this->messages('/(?=a{2,}+)/', true));
        $this->assertSame([], $this->messages('/(?aD)x(?=a{2,6})/', true));
        $this->assertSame([], $this->messages('/(?=x(a)b{2,3})/', true));
        $this->assertSame([], $this->messages('/a(?=(?#c)(?#d))/', true));
    }

    #[Test]
    public function test_the_rule_is_off_by_default(): void
    {
        $this->assertSame([], $this->messages('/x(?=a{2,6})/', false));
    }

    /**
     * The pattern under a delimiter no other test writes, so PHP compiles it
     * here, with the JIT setting of this test.
     */
    private static function keyed(string $pattern): string
    {
        return "\x01".substr($pattern, 1, -1)."\x01";
    }

    /**
     * @return list<string>
     */
    private function messages(string $pattern, bool $enabled): array
    {
        $linter = new PatternLinter(rules: $enabled ? ['lookaround.edgeQuantifier' => true] : []);
        $issues = $linter->analyze(Regex::create(['cache' => null])->parse($pattern));

        $messages = [];
        foreach ($issues as $issue) {
            if (self::RULE === $issue->id) {
                $messages[] = $issue->message;
            }
        }

        return $messages;
    }
}
