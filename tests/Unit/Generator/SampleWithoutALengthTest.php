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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\PreparedPattern;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Engine\PcreMatch;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sample asked for no length is searched in a time of the order of one
 * asked for a most. The strings checked past the first draws, and every
 * draw with text around it, are given a share of the backtrack limit
 * spread over the starts of the string: one the engine needs more on is
 * one it gave up on, and is not checked again with text around it.
 */
final class SampleWithoutALengthTest extends TestCase
{
    use PcreGates;

    use PhpUnitForwardCompat;

    /**
     * A pattern built by a fuzzer, of nested possessive repeats, a
     * reference in the group it names and a condition, which the engine
     * searches long: at the seed of the first row, a draw of 480,944
     * bytes took two seconds to refuse, and as long again for each of the
     * nine times it was given with text around it, 18.7 s in all, before
     * its starts past the first were counted; at the seed of the second,
     * one of 2,310 bytes took a second and a half. Asked for two to eight
     * characters, either is refused in a few hundredths of a second.
     */
    private const SLOW_TO_REFUSE = '/(?>[a-zA-Z]{1,40}((?=a-{2}?a_{1,40}?)+\s\Za|\g1{1,40}?|(?(1)aa++\ba|[^a]{3,5}\B)*+\g1(?<!a|bc)){2,}?)/ixuU';

    #[Test]
    #[DataProvider('provideSeedsOfASlowRefusal')]
    public function test_a_refusal_without_a_length_costs_what_one_under_a_most_costs(int $seed, string $why): void
    {
        // The engine reads the pattern, and refuses a short subject of the
        // letters it starts with without an error.
        $this->requiresCompile(self::SLOW_TO_REFUSE);
        $this->assertSame(0, preg_match(self::SLOW_TO_REFUSE, str_repeat('ab', 50)));
        $this->assertSame(\PREG_NO_ERROR, preg_last_error());

        $generator = new SampleGenerator(seed: $seed);
        $refusal = static function (int $minLength, ?int $maxLength) use ($generator): string {
            try {
                return 'A sample was given: '.$generator->generate(self::SLOW_TO_REFUSE, $minLength, $maxLength);
            } catch (SampleGenerationException $exception) {
                return $exception->errorCode->value.' '.$exception->getMessage();
            }
        };

        $this->assertMatchesRegularExpression('/^'.preg_quote(ErrorCode::GenerateNoMatch->value.' No sample matching '.self::SLOW_TO_REFUSE.' was found: ', '/').$why.'$/', $refusal(0, null));

        $seconds = CpuClock::leastInTurn([
            'most' => static function () use ($refusal): void {
                $refusal(2, 8);
            },
            'none' => static function () use ($refusal): void {
                $refusal(0, null);
            },
        ]);

        $this->assertLessThan(40 * $seconds['most'], $seconds['none'], \sprintf('%.3f s for a refusal of two to eight characters, %.3f s for one of no length', $seconds['most'], $seconds['none']));
    }

    /**
     * @return iterable<string, array{seed: int, why: string}>
     */
    public static function provideSeedsOfASlowRefusal(): iterable
    {
        yield 'a long draw' => [
            'seed' => 3,
            'why' => 'the pattern may match nothing, or its assertions ask for more than the samples give\. The other starts of [1-9] of the strings tried were not searched, as they may read more than 1073741824 bytes\.',
        ];
        yield 'a short draw the engine searches long' => [
            'seed' => 15,
            'why' => 'the engine gave up checking [1-8] of the samples \(Backtrack limit exhausted\)\.',
        ];
    }

    /**
     * The draws a sample is owed are checked under the caller's limits:
     * the only sample of 5,000 characters takes the engine a step for
     * each, past the share of a string that long, and is still given.
     */
    #[Test]
    public function test_a_first_draw_past_its_share_is_checked_under_the_callers_limits(): void
    {
        $pattern = '/^(?:a|b){5000}$/';
        $sample = str_repeat('a', 5000);
        $this->assertSame(1, preg_match($pattern, $sample));
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) intdiv(1048576, 5001));

        try {
            $gaveUp = @preg_match($pattern, $sample);
            $error = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertFalse($gaveUp);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);

        for ($seed = 1; $seed <= 4; $seed++) {
            $drawn = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $drawn), \sprintf('Seed %d drew %s.', $seed, $drawn));
        }
    }

    /**
     * A string past the draws a sample is owed is checked first where the
     * sample starts, under the caller's limits, and at every start under
     * a share only where it is refused there: the 300 turns of this
     * pattern take the engine more steps than a share of 150,000 bytes,
     * and the draws of the seeds below that end in "x" match. Seeds 1 and
     * 6 find theirs past the first two draws.
     */
    #[Test]
    public function test_a_later_draw_the_engine_matches_where_it_starts_is_given(): void
    {
        $pattern = '/^(?:[ab]{1000}|x){300}(?<![ab])/';
        $matched = str_repeat(str_repeat('a', 1000), 299).'x';
        $this->assertSame(1, preg_match($pattern, $matched));
        $this->assertSame(0, preg_match($pattern, str_repeat(str_repeat('a', 1000), 300)));
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) intdiv(1048576, \strlen($matched) + 1));

        try {
            $gaveUp = @preg_match($pattern, $matched);
            $error = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertFalse($gaveUp);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);

        foreach ([1, 6] as $seed) {
            $drawn = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $drawn), \sprintf('Seed %d drew %d bytes.', $seed, \strlen($drawn)));
        }
    }

    /**
     * The two draws owed are checked under the caller's limits, and their
     * 900,000 bytes or so end the draws; each of them given with text
     * around it is checked under a share, of two steps a start, which the
     * 300 turns of the pattern pass: the engine gives up on eight of them,
     * where checked under the caller's limits each would have been refused
     * after as many steps as a start of the draw took.
     */
    #[Test]
    #[DataProvider('provideLongDrawsTheEngineRefuses')]
    public function test_the_owed_draws_given_with_text_around_them_are_checked_under_a_share(string $pattern, string $refused): void
    {
        $this->assertSame(0, preg_match($pattern, $refused));
        $this->assertSame(0, preg_match($pattern, ' '.$refused.' '));
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) intdiv(1048576, \strlen($refused) + 2));

        try {
            $gaveUp = @preg_match($pattern, $refused.' ');
            $error = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertFalse($gaveUp);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);

        try {
            (new SampleGenerator(seed: 1))->generate($pattern);
            self::fail('A sample was given for a pattern nothing matches.');
        } catch (SampleGenerationException $exception) {
            $this->assertSame('No sample matching '.$pattern.' was found: the engine gave up checking 8 of the samples (Backtrack limit exhausted).', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{pattern: string, refused: string}>
     */
    public static function provideLongDrawsTheEngineRefuses(): iterable
    {
        yield 'turns of a set or a letter, then a lookbehind none of them passes' => [
            'pattern' => '/^(?:[ab]{3000}|x){300}(?<![abx])/',
            'refused' => str_repeat(str_repeat('a', 3000), 150).str_repeat('x', 150),
        ];
    }

    /**
     * A draw given with text around it is checked under its share, as the
     * later draws are, the call without $matches included: where "\K"
     * moves the start of the match past its end, PHP fails the call given
     * $matches, and the one given none answers. "ab" is refused, as "(?!^)"
     * reads its start, and "aab" is the sample.
     */
    #[Test]
    #[DataProvider('provideKeepsPastTheEnd')]
    public function test_a_draw_with_text_before_it_whose_keep_passes_its_end_is_given(string $pattern, string $refused, string $sample): void
    {
        // PHP 8.5 and later compile without the flag that lets "\K" stand
        // in a lookaround: the pattern runs on PHP 8.4 and earlier only.
        $this->requiresCompile($pattern, 'a keep in a lookahead');

        $this->assertSame(0, preg_match($pattern, $refused));
        if (false === @preg_match($pattern, $sample) && \PREG_INTERNAL_ERROR === preg_last_error()) {
            // An engine that answers no call of such a match, as PCRE2 10.46
            // linked to PHP 8.6 on Ubuntu 26.04 does, checks no sample.
            $this->expectException(SampleGenerationException::class);

            (new SampleGenerator(seed: 1))->generate($pattern);
        }

        $this->assertSame(1, preg_match($pattern, $sample));
        $this->assertFalse(@preg_match($pattern, $sample, $groups));

        $this->assertSame($sample, (new SampleGenerator(seed: 1))->generate($pattern));
    }

    /**
     * "\G" holds where the search starts, which preg_match() puts at the
     * start of the subject: the check where the sample starts asks the
     * engine at another offset, where "\G" holds too, so a pattern that
     * reads it is searched from the start, as preg_match() searches it.
     * Nothing matches "\G(?!^)a": no sample is given.
     */
    #[Test]
    public function test_a_pattern_that_reads_where_the_search_starts_is_checked_from_the_start(): void
    {
        $pattern = '/\G(?!^)a/';
        $this->assertSame(0, preg_match($pattern, 'aa'));
        $this->assertSame(0, preg_match($pattern, 'a a'));
        $this->assertSame(1, preg_match($pattern, 'aa', $groups, 0, 1));

        for ($seed = 1; $seed <= 4; $seed++) {
            try {
                $drawn = (new SampleGenerator(seed: $seed))->generate($pattern);
                self::fail(\sprintf('Seed %d drew %s, which the pattern does not match.', $seed, json_encode($drawn)));
            } catch (SampleGenerationException $exception) {
                $this->assertStringStartsWith('No sample matching '.$pattern, $exception->getMessage());
            }
        }
    }

    /**
     * A search that passes "(*COMMIT)" at one start and fails ends there,
     * one that passes "(*SKIP)" goes on from where it stood, and the "A"
     * modifier tries the first start alone: the start a sample with text
     * before it has may never be tried. A pattern that holds either is
     * searched from the start, as preg_match() searches it: each sample
     * given is one the engine matches.
     */
    #[Test]
    #[DataProvider('provideSearchesEndedBeforeTheSample')]
    public function test_a_pattern_that_may_end_the_search_before_the_sample_is_checked_from_the_start(string $pattern, string $refused): void
    {
        $this->assertSame(1, preg_match($pattern.'A', $refused, $groups, 0, 1));
        $this->assertSame(0, preg_match($pattern, $refused));

        for ($seed = 1; $seed <= 8; $seed++) {
            try {
                $drawn = (new SampleGenerator(seed: $seed))->generate($pattern);
            } catch (SampleGenerationException $exception) {
                $this->assertStringStartsWith('No sample matching '.$pattern, $exception->getMessage());

                continue;
            }

            $this->assertSame(1, preg_match($pattern, $drawn), \sprintf('Seed %d drew %s.', $seed, json_encode($drawn)));
        }
    }

    /**
     * @return iterable<string, array{pattern: string, refused: string}>
     */
    public static function provideSearchesEndedBeforeTheSample(): iterable
    {
        yield 'a commit met at the first start' => ['pattern' => '/(?:\b(*COMMIT)\Z)*\w/', 'refused' => 'aZ'];
        yield 'a skip past the start of the sample' => ['pattern' => '/(?:\b\w+(*SKIP)z)?\Bb/', 'refused' => 'ab'];
        yield 'the anchored modifier' => ['pattern' => '/(?!^)b/A', 'refused' => 'ab'];
    }

    /**
     * A match that starts where the sample does is found under the
     * caller's limits, where "\K" moves its start past its end too: PHP
     * fails the call given $matches there, and the match stands. The
     * search at every start under a share of 3 steps a start, for 300,002
     * bytes, gives up on it.
     */
    #[Test]
    public function test_a_keep_past_the_end_where_the_sample_starts_matches_under_the_callers_limits(): void
    {
        $pattern = '/(?!^)(?:[ab]{1000}){300}(?=b\K)/';
        $this->requiresCompile($pattern, 'a keep in a lookahead');

        $subject = 'a'.str_repeat('a', 300000).'b';
        $this->assertSame(1, preg_match($pattern, $subject));
        $this->assertFalse(@preg_match($pattern, $subject, $groups));

        $checked = new \ReflectionMethod(SampleGenerator::class, 'checked');
        $match = $checked->invoke(new SampleGenerator(seed: 1), $pattern, $subject, 0, 1);

        $this->assertInstanceOf(PcreMatch::class, $match);
        $this->assertTrue($match->matched, (string) $match->error);
    }

    /**
     * Only a verb the pattern runs may end the search before the sample:
     * one a comment or a quoted run spells is text, and the start of the
     * sample is still asked about under the caller's limits. The search at
     * every start under a share of 3 steps a start, for 300,002 bytes,
     * gives up on it.
     */
    #[Test]
    #[DataProvider('provideVerbsSpelledAsText')]
    public function test_a_verb_spelled_as_text_leaves_the_check_where_the_sample_starts(string $pattern): void
    {
        $subject = 'ac'.str_repeat('a', 300000);
        $this->assertSame(1, preg_match($pattern, $subject));

        $generator = new SampleGenerator(seed: 1);
        $prepared = (new \ReflectionMethod(SampleGenerator::class, 'prepared'))->invoke($generator, $pattern);
        $this->assertInstanceOf(PreparedPattern::class, $prepared);
        $this->assertNotNull($prepared->checked);
        $match = (new \ReflectionMethod(SampleGenerator::class, 'checked'))->invoke($generator, $prepared->checked, $subject, 0, 1);

        $this->assertInstanceOf(PcreMatch::class, $match);
        $this->assertTrue($match->matched, (string) $match->error);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideVerbsSpelledAsText(): iterable
    {
        yield 'a commit in a comment' => ['pattern' => '/(?!^)(?#(*COMMIT)c(?>[ab]{1000}){300}/'];
        yield 'a skip in a quoted run' => ['pattern' => '/(?!^)(?:\Q(*SKIP)\E)?c(?>[ab]{1000}){300}/'];
    }

    /**
     * @return iterable<string, array{pattern: string, refused: string, sample: string}>
     */
    public static function provideKeepsPastTheEnd(): iterable
    {
        yield 'a keep in a lookahead after a match not at the start' => ['pattern' => '/(?!^)a(?=b\K)/', 'refused' => 'ab', 'sample' => 'aab'];
    }

    /**
     * A share is never more than the caller's backtrack limit lets a start
     * take: under a limit of 100, below what the 300 characters of the
     * sample take, every check is given up on, the shared ones too, where
     * a share of 3,483 steps would have matched.
     */
    #[Test]
    public function test_a_share_never_raises_the_callers_limit(): void
    {
        $pattern = '/^(?:a|b){300}$/';
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100');
        $sample = null;
        $refused = null;

        try {
            $gaveUp = @preg_match($pattern, str_repeat('a', 300));
            $error = preg_last_error();

            $sample = (new SampleGenerator(seed: 1))->generate($pattern);
        } catch (SampleGenerationException $exception) {
            $refused = $exception;
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertFalse($gaveUp);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);
        $this->assertNull($sample, 'A sample was given past the caller\'s limit.');
        $this->assertInstanceOf(SampleGenerationException::class, $refused);
        $this->assertSame('No sample matching '.$pattern.' was found: the engine gave up checking 8 of the samples (Backtrack limit exhausted).', $refused->getMessage());
        $this->assertSame(1, preg_match($pattern, str_repeat('a', 300)));
    }

    /**
     * The engine counts the steps a start takes, not the characters each
     * step reads: every start of a run of 40,000 letters reads the rest of
     * the run in two or three steps, under any share, and one search of
     * such a string reads 800 million characters. The bytes the starts of
     * the strings tried may read are counted over the search for one
     * sample, and a string past them is checked where the sample starts
     * alone: the message says how many were not searched further.
     */
    #[Test]
    #[DataProvider('provideLengthsReadAgainFromEveryStart')]
    public function test_the_starts_that_read_a_long_string_again_are_counted(int $minLength, ?int $maxLength, string $asked): void
    {
        $pattern = '/a++c(*FAIL)/';
        $subject = str_repeat('a', 2000).'c';
        $this->assertSame(0, preg_match(PcreInterpreter::pattern($pattern), $subject));
        $this->assertSame(\PREG_NO_ERROR, preg_last_error());

        try {
            $drawn = (new SampleGenerator(seed: 1))->generate($pattern, $minLength, $maxLength);
            self::fail(\sprintf('A sample of %d bytes was given for a pattern nothing matches.', \strlen($drawn)));
        } catch (SampleGenerationException $exception) {
            $this->assertMatchesRegularExpression('/^'.preg_quote('No sample matching '.$pattern.' and holding '.$asked.' was found: ', '/').'.* The search ended once (\d+) strings were tried, \d+ bytes in all\. The other starts of \1 of the strings tried were not searched, as they may read more than 1073741824 bytes\.$/', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{minLength: int, maxLength: int|null, asked: string}>
     */
    public static function provideLengthsReadAgainFromEveryStart(): iterable
    {
        yield 'a fewest and no most' => ['minLength' => 40000, 'maxLength' => null, 'asked' => '40000 bytes or more'];
        yield 'a length' => ['minLength' => 40000, 'maxLength' => 40000, 'asked' => '40000 bytes'];
    }

    /**
     * The first two draws are counted with the others: a sample that
     * matches away from its start alone is given while the starts may be
     * searched, and refused past them with the reason. Searching the two at
     * every start took 20 s to refuse 200,000 bytes of "a++c(*FAIL)", four
     * times more for twice as many.
     */
    #[Test]
    public function test_a_long_sample_that_matches_past_its_start_is_refused_with_the_reason(): void
    {
        $this->assertSame(1, preg_match('/(?:a++a|(?<=a)a{30000})/', str_repeat('a', 30001)));
        $this->assertSame(1, preg_match('/(?:a++a|(?<=a)a{40000})/', str_repeat('a', 40001)));

        $this->assertSame(30001, \strlen((new SampleGenerator(seed: 1))->generate('/(?:a++a|(?<=a)a{30000})/', 30001, 30001)));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('of the strings tried were not searched, as they may read more than 1073741824 bytes.');
        (new SampleGenerator(seed: 1))->generate('/(?:a++a|(?<=a)a{40000})/', 40001, 40001);
    }

    /**
     * A string whose other starts are not searched is still given with
     * text around it: the run of 40,000 letters matches where a character
     * follows it, which the first draw has not.
     */
    #[Test]
    public function test_a_long_string_searched_where_it_starts_alone_is_still_given_with_text_around_it(): void
    {
        $pattern = '/a++(?!$)/';
        $this->assertSame(0, preg_match($pattern, str_repeat('a', 40000)));

        $drawn = (new SampleGenerator(seed: 1))->generate($pattern, 40000);

        $this->assertSame(1, preg_match($pattern, $drawn));
        $this->assertGreaterThanOrEqual(40000, \strlen($drawn));
    }

    /**
     * One start may cost as much: each of the 65,000 steps the doubled
     * choices of this pattern take reads 6,000 letters again. A string past
     * the draws a sample is owed is checked where it starts under a limit
     * counted in the bytes its steps may read, 134,217,728, and once for
     * one sample under the caller's limits where it needs more: the first
     * such string is matched, the second given up on.
     */
    #[Test]
    public function test_the_steps_that_read_a_long_run_each_are_counted_for_the_later_strings(): void
    {
        $pattern = '/^(?:(?:[ab]|[ab]){16}[ab]{5000,}+d|[ab]{6000,}+c)/';
        $subject = str_repeat('a', 6016).'c';
        $this->assertSame(1, preg_match(PcreInterpreter::pattern($pattern), $subject));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], self::interpreted($pattern, $subject, intdiv(134217728, \strlen($subject) + 1)));

        $generator = new SampleGenerator(seed: 1);
        $checked = new \ReflectionMethod(SampleGenerator::class, 'checked');
        $answers = [];
        foreach ([1, 2] as $string) {
            $match = $checked->invoke($generator, $pattern, $subject, 0, 0);
            $this->assertInstanceOf(PcreMatch::class, $match);
            $answers[$string] = [$match->matched, $match->pcreError];
        }

        $this->assertSame([1 => [true, \PREG_NO_ERROR], 2 => [null, \PREG_BACKTRACK_LIMIT_ERROR]], $answers);
    }

    /**
     * Asked for a most, the strings past those a sample is owed are given
     * as many steps as with no length, where they start and at the other
     * starts. Each of the million steps the doubled choices of the first
     * pattern take reads 1,000 letters again, and each draw the engine gave
     * up on was checked for a million steps, five times what the same
     * refusal costs with no most. Each start of the second takes a step for
     * each letter "a+" gives back, and "[a-z]*+" reads the rest again: the
     * engine never gives up, and each of thirty-two draws was searched whole.
     *
     * @param array{0: int|false, 1: int} $answer
     */
    #[Test]
    #[DataProvider('provideStepsThatReadALongRunEach')]
    public function test_a_refusal_under_a_most_costs_what_one_with_no_most_costs(string $pattern, int $minLength, int $maxLength, string $subject, array $answer): void
    {
        $this->assertSame($answer, self::interpreted($pattern, $subject, 1_000_000));

        $generator = new SampleGenerator(seed: 1);
        $refusal = static function (?int $maxLength) use ($generator, $pattern, $minLength): string {
            try {
                return 'A sample was given: '.$generator->generate($pattern, $minLength, $maxLength);
            } catch (SampleGenerationException $exception) {
                return $exception->getMessage();
            }
        };
        $this->assertStringContainsString(': the engine gave up checking ', $refusal(null));
        $this->assertSame($refusal(null), $refusal($maxLength));

        $seconds = CpuClock::leastInTurn([
            'most' => static function () use ($refusal, $maxLength): void {
                $refusal($maxLength);
            },
            'none' => static function () use ($refusal): void {
                $refusal(null);
            },
        ]);

        $this->assertLessThan(2.5 * $seconds['none'], $seconds['most']);
    }

    /**
     * @return iterable<string, array{pattern: string, minLength: int, maxLength: int, subject: string, answer: array{0: int|false, 1: int}}>
     */
    public static function provideStepsThatReadALongRunEach(): iterable
    {
        yield 'at the start of the sample' => [
            'pattern' => '/^(?:\w|\w){1000}\w{1000}+(?=b)c/',
            'minLength' => 2,
            'maxLength' => 2500,
            'subject' => str_repeat('a', 2000).'c',
            'answer' => [false, \PREG_BACKTRACK_LIMIT_ERROR],
        ];
        yield 'at every start' => [
            'pattern' => '/a+[a-z]*+xz/',
            'minLength' => 1200,
            'maxLength' => 1200,
            'subject' => str_repeat('a', 1198).'xz',
            'answer' => [0, \PREG_NO_ERROR],
        ];
    }

    /**
     * The interpreter starts an attempt again for each "(*SKIP:NAME)" it
     * meets whose mark it does not find, and counts the steps of each start
     * alone: ten choices of two branches start it again 1,024 times, up to
     * a thousand steps each, and no limit stops it. A refusal took 20 s.
     * Past the first eight searches of such a pattern, each is given the
     * steps whose square, for every start of the string, stays under
     * 1,048,576. Oracle: the interpreter gives up under that limit, and
     * answers under the default one.
     */
    #[Test]
    #[DataProvider('provideLengthsOfADrawStartedAgain')]
    public function test_the_attempts_a_skip_to_a_name_starts_again_are_counted(int $minLength, ?int $maxLength, string $asked): void
    {
        $pattern = '/(?:\w|\w){10}(*SKIP:n)c(*FAIL)/';
        $subject = 'abcdefghijc';
        $this->assertSame([0, \PREG_NO_ERROR], self::interpreted($pattern, $subject, 1_000_000));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], self::interpreted($pattern, $subject, (int) sqrt(intdiv(1048576, \strlen($subject) + 1))));

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageMatches('/^'.preg_quote('No sample matching '.$pattern.$asked.' was found: the engine gave up checking ', '/').'[1-8] of the samples \(Backtrack limit exhausted\)\.$/');

        (new SampleGenerator(seed: 1))->generate($pattern, $minLength, $maxLength);
    }

    /**
     * @return iterable<string, array{minLength: int, maxLength: int|null, asked: string}>
     */
    public static function provideLengthsOfADrawStartedAgain(): iterable
    {
        yield 'no length' => ['minLength' => 0, 'maxLength' => null, 'asked' => ''];
        yield 'a most' => ['minLength' => 2, 'maxLength' => 40, 'asked' => ''];
    }

    /**
     * A long sample of such a pattern takes more steps than that limit: it
     * is checked first where it starts, under the caller's limits, where a
     * skip starts nothing again.
     */
    #[Test]
    public function test_a_long_sample_of_a_pattern_that_skips_to_a_name_is_given(): void
    {
        $pattern = '/(?:ab|cd){1000}(*SKIP:n)e/';
        $subject = str_repeat('ab', 1000).'e';
        $this->assertSame([1, \PREG_NO_ERROR], self::interpreted($pattern, $subject, 1_000_000));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], self::interpreted($pattern, $subject, (int) sqrt(intdiv(1048576, \strlen($subject) + 1))));

        $this->assertSame(1, preg_match($pattern, (new SampleGenerator(seed: 1))->generate($pattern)));
        $this->assertSame(1, preg_match($pattern, (new SampleGenerator(seed: 1))->generate($pattern, 2, 2001)));
    }

    /**
     * A long sample may match only where the skip is ignored, once the
     * attempt is started again: the sample ends with "ac" here, after 150
     * pairs, and the steps each start shares for one string are too few to
     * read them. The first searches of such a pattern are given more.
     * Oracle: the first start alone, where a skip starts nothing again,
     * does not match.
     */
    #[Test]
    public function test_a_long_sample_that_matches_past_an_ignored_skip_is_given(): void
    {
        $pattern = '/(?:ab|cd){150}(?:a(*SKIP:n)b(*FAIL)|ac)/';
        $subject = str_repeat('ab', 150).'ac';
        $this->assertSame([1, \PREG_NO_ERROR], self::interpreted($pattern, $subject, 1_000_000));
        $this->assertSame([0, \PREG_NO_ERROR], self::interpreted($pattern.'A', $subject, 1_000_000));
        $this->assertSame([false, \PREG_BACKTRACK_LIMIT_ERROR], self::interpreted($pattern, $subject, (int) sqrt(intdiv(1048576, \strlen($subject) + 1))));

        foreach (range(1, 10) as $seed) {
            $this->assertStringEndsWith('ac', (new SampleGenerator(seed: $seed))->generate($pattern), 'Seed '.$seed);
        }
    }

    /**
     * What the interpreter answers under a backtrack limit, put back
     * before anything is asserted.
     *
     * @return array{0: int|false, 1: int}
     */
    private static function interpreted(string $pattern, string $subject, int $backtrackLimit): array
    {
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) $backtrackLimit);

        try {
            return [@preg_match(PcreInterpreter::pattern($pattern), $subject), preg_last_error()];
        } finally {
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }
    }
}
