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
use PHPRegex\Generator\TestCaseGenerator;
use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The running engine checks the strings of a sample, and says nothing of a
 * release that reads the pattern itself otherwise: none is given then.
 *
 * Engine, on PCRE2 10.39 (php:8.1), 10.42 (php:8.3), 10.44 (php:8.4) and
 * 10.50 (PHP 8.4 on macOS): up to 10.42 "/^a{,3}$/" matches "a{,3}" and not
 * "aa", and "/^(?(VERSION>=10.43)a|b)$/" matches "b" and not "a"; from
 * 10.44, the other way round.
 */
final class SampleOfATargetSyntaxTest extends TestCase
{
    /**
     * @param string $before a string the pattern matches up to PCRE2 10.42 alone
     * @param string $after  a string it matches from 10.43 alone
     */
    #[Test]
    #[DataProvider('providePatternsReadOtherwise')]
    public function test_a_pattern_the_running_engine_reads_otherwise_gives_no_string(string $pattern, string $before, string $after): void
    {
        $repeats = PcreTarget::runtime()->supports(PcreFeature::OpenAndPaddedRepeatCounts);
        $this->assertSame($repeats ? [0, 1] : [1, 0], [preg_match($pattern, $before), preg_match($pattern, $after)]);

        $target = $repeats ? '10.42' : '10.43';
        $regex = Regex::create(['cache' => null, 'pcre_version' => $target]);
        $message = \sprintf('No sample matching %s can be drawn: PCRE2 %s, which runs, reads the pattern otherwise than PCRE2 %s, and nothing else tells what that release matches.', $pattern, PcreTarget::runtime()->pcreVersion, $target);
        foreach ([
            static fn (): string => $regex->generate($pattern),
            static fn (): array => $regex->generateDistinct($pattern, 2),
            static fn (): string => $regex->generateNearMiss($pattern),
            static fn (): array => $regex->generateNearMisses($pattern, 2),
        ] as $call) {
            try {
                $given = $call();
                $this->fail('No string can be told for the target: '.json_encode($given, \JSON_THROW_ON_ERROR));
            } catch (SampleGenerationException $exception) {
                $this->assertSame($message, $exception->getMessage());
                $this->assertSame(ErrorCode::GenerateNoMatch, $exception->errorCode);
            }
        }

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => $target]);
        $tree = $parser->parse($pattern);
        $cases = $tree->accept(new TestCaseGenerator($parser));
        $written = $tree->accept(PatternPrinter::asWritten());
        if ($written === $pattern) {
            $this->assertSame(['matching' => [], 'non_matching' => []], $cases);
        } else {
            // The cases are those of the tree, which keeps no padding: a
            // count is written "a{2}", which every release reads alike.
            $this->assertSame('/^a{2}$/', $written);
            $this->assertSame([1, 0], [preg_match($written, $cases['matching'][0] ?? ''), preg_match($written, $cases['non_matching'][0] ?? '')]);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, before: string, after: string}>
     */
    public static function providePatternsReadOtherwise(): iterable
    {
        yield 'a count with no minimum' => ['pattern' => '/^a{,3}$/', 'before' => 'a{,3}', 'after' => 'aa'];
        yield 'a padded count' => ['pattern' => '/^a{ 2 }$/', 'before' => 'a{ 2 }', 'after' => 'aa'];
        yield 'a count in a group called' => ['pattern' => '/^(?(DEFINE)(?<n>a{,3}))(?&n)$/', 'before' => 'a{,3}', 'after' => 'aa'];
        yield 'a condition on the version' => ['pattern' => '/^(?(VERSION>=10.43)a|b)$/', 'before' => 'b', 'after' => 'a'];
        yield 'a condition on the version, inside a group' => ['pattern' => '/^x(?:y(?(VERSION>=10.43)a|b))+$/', 'before' => 'xyb', 'after' => 'xya'];
    }

    /**
     * The same braces where every release reads them alike, and a condition
     * that holds, or fails, on both.
     */
    #[Test]
    #[DataProvider('providePatternsReadAlike')]
    public function test_a_pattern_both_read_alike_gives_its_strings(string $pattern): void
    {
        $regex = Regex::create(['cache' => null, 'pcre_version' => PcreTarget::runtime()->supports(PcreFeature::OpenAndPaddedRepeatCounts) ? '10.42' : '10.43']);

        $this->assertSame(1, preg_match($pattern, $regex->generate($pattern)));
        $this->assertSame(0, preg_match($pattern, $regex->generateNearMiss($pattern)));

        $parser = RegexParser::create(['cache' => null, 'pcre_version' => $regex->target()->pcreVersion]);
        $cases = $parser->parse($pattern)->accept(new TestCaseGenerator($parser));
        $this->assertSame([1, 0], [preg_match($pattern, $cases['matching'][0] ?? ''), preg_match($pattern, $cases['non_matching'][0] ?? '')]);
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function providePatternsReadAlike(): iterable
    {
        yield 'a count with a minimum' => ['pattern' => '/^a{0,3}$/'];
        yield 'an escaped brace' => ['pattern' => '/^a\{,3}$/'];
        yield 'braces in a class' => ['pattern' => '/^[a{,3}]$/'];
        yield 'quoted braces' => ['pattern' => '/^\Qa{,3}\E$/'];
        yield 'a condition both hold' => ['pattern' => '/^(?(VERSION>=10.30)a|b)$/'];
        yield 'a condition neither holds' => ['pattern' => '/^(?(VERSION>=11.0)a|b)$/'];
    }
}
