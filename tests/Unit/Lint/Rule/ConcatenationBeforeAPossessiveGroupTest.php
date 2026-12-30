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
use PHPRegex\Linter\Rule\QuantifierConcatenationRule;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 makes a character repeated before a possessive or atomic group
 * that may match nothing possessive, as if the group could not be skipped,
 * wherever the group stands after it: past the group the run is written
 * in, too. Where either of two runs is made so, the second stays as
 * written, a run written as a group among them, and the runs after them
 * are still read.
 */
final class ConcatenationBeforeAPossessiveGroupTest extends TestCase
{
    /**
     * @param list<int>    $offsets  where each finding of the rule starts
     * @param list<string> $silentOn the releases whose JIT may misread the pattern once a run of it is shorter
     */
    #[Test]
    #[DataProvider('provideRuns')]
    public function test_a_run_before_a_group_pcre2_reads_as_unskippable_stays(string $pattern, string $rewrite, string $subject, array $offsets, array $silentOn = []): void
    {
        // Oracle, PHP 8.4.28 / PCRE2 10.49, with the JIT and without: the
        // rewrite the hint would ask for answers otherwise.
        $answers = [preg_match($pattern, $subject), preg_match($rewrite, $subject)];
        $this->assertNotSame($answers[0], $answers[1], $pattern.' and '.$rewrite.' on '.$subject);
        $this->assertSame($answers, [preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject), preg_match('/(*NO_JIT)'.substr($rewrite, 1), $subject)]);

        foreach (['10.39', '10.40', '10.42', '10.44', '10.46', '10.47', '10.50'] as $release) {
            $parser = RegexParser::create(['cache' => null, 'pcre_version' => $release]);
            $found = [];
            foreach ((new PatternLinter(target: $parser->target()))->analyze($parser->parse($pattern)) as $issue) {
                if (QuantifierConcatenationRule::ID === $issue->id) {
                    $found[] = $issue->offset;
                }
            }

            $this->assertSame(\in_array($release, $silentOn, true) ? [] : $offsets, $found, $pattern.' on PCRE2 '.$release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, rewrite: string, subject: string, offsets: list<int>, silentOn?: list<string>}>
     */
    public static function provideRuns(): iterable
    {
        yield 'an optional letter in a group before the possessive group' => ['pattern' => '/(?:[ab]{2,}a?)(?:b){0,2}+a/', 'rewrite' => '/(?:[ab]{2,})(?:b){0,2}+a/', 'subject' => 'aaa', 'offsets' => []];
        yield 'an optional letter in a capturing group before the possessive group' => ['pattern' => '/([ab]{2,}a?)(?:b){0,2}+a/', 'rewrite' => '/([ab]{2,})(?:b){0,2}+a/', 'subject' => 'aaa', 'offsets' => []];
        yield 'an optional group of a letter after a run made possessive' => ['pattern' => '/[ab]{2,}(?:a)?(?:c){0,2}+a/', 'rewrite' => '/[ab]{2,}(?:c){0,2}+a/', 'subject' => 'aaa', 'offsets' => []];
        // The JIT of 10.35 to 10.40 may misread a run that starts at several
        // places, as in "/-?\w+a/", and that of 10.45 to 10.47 a class counted
        // from none beside a choice, which "(?:c){0,2}+" is counted as.
        yield 'runs after the group, still read' => ['pattern' => '/[ab]{2,}(?:a)?(?:c){0,2}+ax+x?/', 'rewrite' => '/[ab]{2,}(?:c){0,2}+ax+x?/', 'subject' => 'aaax', 'offsets' => [28], 'silentOn' => ['10.39', '10.40', '10.46', '10.47']];
    }
}
