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

namespace PHPRegex\Tests\Unit\Automata;

use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Transform\RepeatedCasePair;
use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RedundantGroupRule;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Optimizer\Modernizer;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PCRE2 10.34 to 10.39 compile a class of the two cases of a letter to the
 * letter written first, read in either case, and look for it in that case
 * alone where the class is repeated twice or more: "/[aA]{2}/" finds nothing
 * in "AA". Each pattern was run, with the JIT and without, on PHP 7.4.5
 * (10.33), 7.4.6 (10.34), 8.0 (10.35), 8.1 (10.39) and 8.2 (10.40).
 */
final class RepeatedCasePairTest extends TestCase
{
    private const MISREAD = ['10.34', '10.35', '10.39'];

    private const READ = ['10.32', '10.33', '10.40', '10.42', '10.50'];

    #[Test]
    #[DataProvider('provideMisreadPatterns')]
    public function test_a_repeated_pair_of_cases_is_read_like_no_other_where_the_engine_misreads_it(string $pattern, string $apart, string $subject): void
    {
        $this->assertSame(1, preg_match($apart, $subject), 'Oracle.');
        $this->assertSame(self::runningEngineMisreads() ? 0 : 1, preg_match($pattern, $subject), 'Oracle.');

        foreach (self::READ as $release) {
            $solver = self::solverFor($release);
            $this->assertTrue($solver->equivalent($pattern, $apart)->isEquivalent, $release);
            $this->assertTrue($solver->matchEquivalent($pattern, $apart)->isEquivalent, $release);
        }

        foreach (self::MISREAD as $release) {
            $this->assertReadLikeNoOther($pattern, $apart, $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, apart: string, subject: string}>
     */
    public static function provideMisreadPatterns(): iterable
    {
        yield 'twice' => ['pattern' => '/[aA]{2}/', 'apart' => '/[aA][aA]/', 'subject' => 'AA'];
        yield 'the capital written first' => ['pattern' => '/[Aa]{2}/', 'apart' => '/[Aa][Aa]/', 'subject' => 'aa'];
        yield 'twice or more' => ['pattern' => '/[aA]{2,}/', 'apart' => '/[aA][aA]+/', 'subject' => 'AA'];
        yield 'under u' => ['pattern' => '/[aA]{2}/u', 'apart' => '/[aA][aA]/u', 'subject' => 'AA'];
        yield 'past another item' => ['pattern' => '/b[aA]{2}/', 'apart' => '/b(?:[aA]){2}/', 'subject' => 'bAA'];
        yield 'in a repeated group' => ['pattern' => '/(?:[aA]{2}){2}/', 'apart' => '/(?:[aA][aA]){2}/', 'subject' => 'AAAA'];
        yield 'one case quoted' => ['pattern' => '/[a\QA\E]{2}/', 'apart' => '/[aA][aA]/', 'subject' => 'AA'];
        yield 'one case as an escape' => ['pattern' => '/[\x61A]{2}/', 'apart' => '/[aA][aA]/', 'subject' => 'AA'];
        yield 'one case as a range' => ['pattern' => '/[a-aA]{2}/', 'apart' => '/(?:a|A){2}/', 'subject' => 'AA'];
    }

    /**
     * Two bytes past ASCII are cases of one letter by Unicode, which
     * "(*UCP)" reads them by from 10.35.
     */
    #[Test]
    public function test_a_repeated_pair_of_bytes_is_misread_under_ucp_from_pcre2_10_35(): void
    {
        [$pattern, $apart] = ['/(*UCP)[\xE9\xC9]{2}/', '/(*UCP)[\xE9\xC9][\xE9\xC9]/'];
        $misreads = self::runningEngineMisreads() && PcreTarget::runtime()->pcreAtLeast('10.35');
        $this->assertSame([$misreads ? 0 : 1, 1], [preg_match($pattern, "\xC9\xC9"), preg_match($apart, "\xC9\xC9")], 'Oracle.');

        foreach (['10.33', '10.34', '10.40', '10.50'] as $release) {
            $this->assertTrue(self::solverFor($release)->matchEquivalent($pattern, $apart)->isEquivalent, $release);
        }
        foreach (['10.35', '10.39'] as $release) {
            $this->assertReadLikeNoOther($pattern, $apart, $release);
        }
    }

    #[Test]
    #[DataProvider('providePatternsReadRight')]
    public function test_what_the_engine_reads_right_is_still_proven(string $pattern, string $apart, string $subject): void
    {
        $this->assertSame([1, 1], [preg_match($pattern, $subject), preg_match($apart, $subject)], 'Oracle.');

        foreach ([...self::MISREAD, ...self::READ] as $release) {
            $solver = self::solverFor($release);
            $this->assertTrue($solver->equivalent($pattern, $apart)->isEquivalent, $release);
            $this->assertTrue($solver->matchEquivalent($pattern, $apart)->isEquivalent, $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, apart: string, subject: string}>
     */
    public static function providePatternsReadRight(): iterable
    {
        yield 'once or twice' => ['pattern' => '/[aA]{1,2}/', 'apart' => '/[aA][aA]?/', 'subject' => 'AA'];
        yield 'once or more' => ['pattern' => '/[aA]+/', 'apart' => '/(?:a|A)+/', 'subject' => 'AA'];
        yield 'the class in a group' => ['pattern' => '/(?:[aA]){2}/', 'apart' => '/[aA][aA]/', 'subject' => 'AA'];
        yield 'one letter' => ['pattern' => '/a{2}/', 'apart' => '/aa/', 'subject' => 'aa'];
        yield 'two letters' => ['pattern' => '/[aB]{2}/', 'apart' => '/[aB][aB]/', 'subject' => 'Ba'];
        yield 'another character beside the two cases' => ['pattern' => '/[aA_]{2}/', 'apart' => '/[aA_][aA_]/', 'subject' => 'AA'];
        yield 'all but the two cases' => ['pattern' => '/[^aA]{2}/', 'apart' => '/[^aA][^aA]/', 'subject' => 'bb'];
        yield 'past ASCII under u' => ['pattern' => '/[éÉ]{2}/u', 'apart' => '/[éÉ][éÉ]/u', 'subject' => 'ÉÉ'];
        yield 'a letter of three cases' => ['pattern' => '/[kK]{2}/', 'apart' => '/[kK][kK]/', 'subject' => 'KK'];
        yield 'another one, under u' => ['pattern' => '/[sS]{2}/u', 'apart' => '/[sS][sS]/u', 'subject' => 'SS'];
        yield 'one case written twice' => ['pattern' => '/[aAa]{2}/', 'apart' => '/[aAa][aAa]/', 'subject' => 'AA'];
        yield 'the two bytes of a letter' => ['pattern' => '/[é]{2}/', 'apart' => '/[é][é]/', 'subject' => "\xA9\xA9"];
        yield 'two bytes as a range' => ['pattern' => '/[\x80-\x81]{2}/', 'apart' => '/[\x80-\x81][\x80-\x81]/', 'subject' => "\x81\x81"];
    }

    #[Test]
    #[DataProvider('provideRewrites')]
    public function test_no_rewrite_writes_a_repeated_pair_of_cases_for_such_an_engine(string $pattern, string $rewritten, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle.');
        $this->assertSame(self::runningEngineMisreads() ? 0 : 1, preg_match($rewritten, $subject), 'Oracle.');

        foreach (self::READ as $release) {
            $this->assertSame($rewritten, (new Optimizer(self::parserFor($release)))->optimize($pattern)->optimized, $release);
        }

        foreach (self::MISREAD as $release) {
            $this->assertSame($pattern, (new Optimizer(self::parserFor($release)))->optimize($pattern)->optimized, $release);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, rewritten: string, subject: string}>
     */
    public static function provideRewrites(): iterable
    {
        yield 'four classes' => ['pattern' => '/[aA][aA][aA][aA]/', 'rewritten' => '/[aA]{4}/', 'subject' => 'AAAA'];
        yield 'two letters as branches' => ['pattern' => '/(?:a|A){2}/', 'rewritten' => '/[aA]{2}/', 'subject' => 'AA'];
    }

    #[Test]
    #[DataProvider('provideGroups')]
    public function test_the_group_around_a_repeated_pair_of_cases_stays_for_such_an_engine(string $pattern, string $bare, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle.');
        $this->assertSame(self::runningEngineMisreads() ? 0 : 1, preg_match($bare, $subject), 'Oracle.');

        foreach (self::READ as $release) {
            $this->assertSame($bare, self::modernized($pattern, $release), $release);
            $this->assertCount(1, self::redundantGroups($pattern, $release), $release);
        }

        foreach (self::MISREAD as $release) {
            $this->assertSame($pattern, self::modernized($pattern, $release), $release);
            $this->assertSame([], self::redundantGroups($pattern, $release), $release);
        }

        // With no target, the engine may be any.
        $this->assertSame($pattern, self::modernized($pattern, null));
    }

    /**
     * @return iterable<string, array{pattern: string, bare: string, subject: string}>
     */
    public static function provideGroups(): iterable
    {
        yield 'twice' => ['pattern' => '/b(?:[aA]){2}/', 'bare' => '/b[aA]{2}/', 'subject' => 'bAA'];
        yield 'twice or more' => ['pattern' => '/(?:[Aa]){2,}/', 'bare' => '/[Aa]{2,}/', 'subject' => 'aa'];
    }

    #[Test]
    public function test_the_group_around_a_pair_of_cases_repeated_from_one_goes(): void
    {
        $this->assertSame([1, 1], [preg_match('/b(?:[aA])+/', 'bAA'), preg_match('/b[aA]+/', 'bAA')], 'Oracle.');

        $this->assertSame('/b[aA]+/', self::modernized('/b(?:[aA])+/', '10.39'));
        $this->assertCount(1, self::redundantGroups('/b(?:[aA])+/', '10.39'));
    }

    private static function runningEngineMisreads(): bool
    {
        $target = PcreTarget::runtime();

        return $target->pcreAtLeast('10.34') && !$target->pcreAtLeast('10.40');
    }

    private static function parserFor(string $pcre): RegexParser
    {
        return RegexParser::create(['cache' => null, 'pcre_version' => $pcre]);
    }

    private function assertReadLikeNoOther(string $pattern, string $apart, string $release): void
    {
        $solver = self::solverFor($release);
        foreach ([[$pattern, $apart], [$apart, $pattern]] as [$one, $other]) {
            $this->assertSame(RepeatedCasePair::MESSAGE, self::refusalOf(static fn () => $solver->equivalent($one, $other)), $release);
            $this->assertSame(RepeatedCasePair::MESSAGE, self::refusalOf(static fn () => $solver->matchEquivalent($one, $other)), $release);
            $this->assertFalse($solver->readAlike($one, $other), $release);
            $this->assertFalse($solver->rewritesAlikeInPlace($one, $other), $release);
        }
    }

    private static function solverFor(string $pcre): LanguageSolver
    {
        return new LanguageSolver(self::parserFor($pcre));
    }

    private static function modernized(string $pattern, ?string $pcre): string
    {
        $parser = null === $pcre ? RegexParser::create(['cache' => null]) : self::parserFor($pcre);

        return $parser->parse($pattern)->accept(new Modernizer(null === $pcre ? null : $parser->target()))->accept(PatternPrinter::asWritten());
    }

    /**
     * @return list<string>
     */
    private static function redundantGroups(string $pattern, string $pcre): array
    {
        $parser = self::parserFor($pcre);
        $ids = array_map(static fn (RuleViolation $issue): string => $issue->id, (new PatternLinter($parser->target()))->analyze($parser->parse($pattern)));

        return array_values(array_filter($ids, static fn (string $id): bool => RedundantGroupRule::ID === $id));
    }

    private static function refusalOf(\Closure $question): ?string
    {
        try {
            $question();
        } catch (ComplexityException $refusal) {
            return $refusal->getMessage();
        }

        return null;
    }
}
