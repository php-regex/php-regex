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

namespace PHPRegex\Tests\Unit\Optimizer;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Match\MatchRun;
use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Solver\DfaCacheInterface;
use PHPRegex\Automata\Solver\InMemoryDfaCache;
use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Optimizer\RedosRepair;
use PHPRegex\Optimizer\RedosRepairer;
use PHPRegex\Parser\Cache\ArrayCache;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Redos\Hotspot;
use PHPRegex\Redos\RedosAnalyzer;
use PHPRegex\Redos\RedosComplexity;
use PHPRegex\Tests\Support\CpuClock;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\MatchRunOracle;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A repair of a pattern open to catastrophic backtracking counts only with
 * its proofs: the automata, or the match solver, prove it matches the same
 * subjects, and the backtracking model proves its attempts linear. A rewrite
 * neither can judge is listed, and says so.
 */
final class RedosRepairerTest extends TestCase
{
    use PcreGates;

    private const SUBJECTS = ['', 'a', 'aa', 'aaaa', 'aab', 'b', '1', '12', '12a', 'ab ab', 'ab', 'a a', 'aa!'];

    #[Test]
    #[DataProvider('provideRepairable')]
    public function test_a_nested_repeat_gets_a_proven_repair(string $pattern, string $repair, ?bool $sameMatches): void
    {
        $repairs = (new RedosRepairer())->repair($pattern);

        $this->assertNotSame([], $repairs);
        $best = $repairs[0];
        $this->assertSame($repair, $best->pattern);
        $this->assertTrue($best->sameSubjects);
        $this->assertSame($sameMatches, $best->sameMatches);
        $this->assertSame(RedosComplexity::Linear, (new RedosAnalyzer())->analyze($best->pattern)->complexity);
        $this->assertTrue($best->isCertified());

        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match($pattern, $subject), preg_match($repair, $subject), \sprintf('%s and %s disagree on %s.', $pattern, $repair, json_encode($subject)));
        }
    }

    #[Test]
    public function test_a_rewrite_the_automata_cannot_judge_is_not_certified(): void
    {
        $repairs = (new RedosRepairer())->repair('/(?:x*)*y/');

        $this->assertCount(4, $repairs);
        $this->assertTrue($repairs[0]->isCertified());
        foreach (\array_slice($repairs, 1) as $repair) {
            foreach (self::SUBJECTS as $subject) {
                $this->assertSame(preg_match('/(?:x*)*y/', $subject), preg_match($repair->pattern, $subject), $repair->pattern.' on '.json_encode($subject));
            }
            $this->assertSame(RedosComplexity::Linear, (new RedosAnalyzer())->analyze($repair->pattern)->complexity);
            $this->assertNull($repair->sameSubjects);
            $this->assertNull($repair->sameMatches);
            $this->assertFalse($repair->isCertified());
        }
    }

    /**
     * The automata do not read a possessive, the match solver does: a
     * rewrite that writes the same $matches in every call matches the same
     * subjects, and comes before one that writes others. From 10.39 to 10.42
     * the JIT keeps a group of a possessive repeat from one start of the
     * match to the next, "/a(a)*+b/" writing "a" to group 1 on "aacab": the
     * repeat made possessive is not proven there.
     */
    #[Test]
    public function test_a_rewrite_that_writes_the_same_matches_is_certified(): void
    {
        $pattern = '/href="([^"]+)*"/';
        $possessive = '/href="([^"]+)*+"/';
        foreach (['href=""', 'href="a"', 'href="ab" href=""'] as $subject) {
            $this->assertSame(preg_match_all($pattern, $subject, $before), preg_match_all($possessive, $subject, $after));
            $this->assertSame($before, $after, 'Oracle: the possessive writes the same.');
        }
        $this->assertSame([1, 1], [preg_match($pattern, 'href=""', $before), preg_match('/href="([^"]*)"/', 'href=""', $after)]);
        $this->assertNotSame($before, $after, 'Oracle: the repeat flattened sets the group.');

        $repairs = (new RedosRepairer(RegexParser::create(['pcre_version' => '10.44'])))->repair($pattern);

        $first = $repairs[0];
        $this->assertSame($possessive, $first->pattern);
        $this->assertTrue($first->sameSubjects);
        $this->assertTrue($first->sameMatches);
        $this->assertTrue($first->isCertified());
        $flattened = array_values(array_filter($repairs, static fn (RedosRepair $repair): bool => '/href="([^"]*)"/' === $repair->pattern));
        $this->assertCount(1, $flattened);
        $this->assertTrue($flattened[0]->isCertified());
        $this->assertFalse($flattened[0]->sameMatches);

        $repairs = (new RedosRepairer(RegexParser::create(['pcre_version' => '10.42'])))->repair($pattern);
        $this->assertSame('/href="([^"]++)*"/', $repairs[0]->pattern);
        $this->assertTrue($repairs[0]->sameMatches);
        $unproven = array_values(array_filter($repairs, static fn (RedosRepair $repair): bool => $possessive === $repair->pattern));
        $this->assertCount(1, $unproven);
        $this->assertNull($unproven[0]->sameMatches);
    }

    /**
     * A rewrite the automata cannot judge is still put to the engine: one
     * it tells apart from the pattern on a subject is no repair. On PHP
     * 8.4.27 (PCRE2 10.49), /(x++x+)+y/ refuses "xxy", which /(x+x+)+y/
     * matches: the possessive keeps every x from the second run.
     *
     * @param list<string> $subjects
     */
    #[Test]
    #[DataProvider('provideRewritesTheEngineTellsApart')]
    public function test_a_rewrite_the_engine_tells_apart_is_no_repair(string $pattern, string $refuted, array $subjects): void
    {
        $repairs = (new RedosRepairer())->repair($pattern);

        $this->assertNotContains($refuted, array_map(static fn (RedosRepair $repair): string => $repair->pattern, $repairs));
        foreach ($repairs as $repair) {
            foreach ($subjects as $subject) {
                $this->assertSame(preg_match($pattern, $subject), preg_match($repair->pattern, $subject), \sprintf('%s is offered for %s, which it reads otherwise on %s.', $repair->pattern, $pattern, json_encode($subject)));
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, refuted: string, subjects: list<string>}>
     */
    public static function provideRewritesTheEngineTellsApart(): iterable
    {
        yield 'a possessive run before another' => ['pattern' => '/(x+x+)+y/', 'refuted' => '/(x++x+)+y/', 'subjects' => ['xxy', 'xxxy', 'xxxxy']];
        yield 'a possessive run before the same letter' => ['pattern' => '/^(a*a)+$/', 'refuted' => '/^(a*+a)+$/', 'subjects' => ['a', 'aa', 'aaa']];
    }

    /**
     * Every repair is proven linear, so the result carries no complexity
     * of its own: it would always say linear. Certified means the same
     * subjects.
     */
    #[Test]
    public function test_a_repair_carries_its_proofs_and_no_constant_complexity(): void
    {
        $this->assertFalse(property_exists(RedosRepair::class, 'complexity'));

        $repair = new RedosRepair('/^a+$/', true, null);
        $this->assertTrue($repair->isCertified());
        $this->assertFalse((new RedosRepair('/^a+$/', null, null))->isCertified());
        $this->assertFalse((new RedosRepair('/^a+$/', false, true))->isCertified());
    }

    /**
     * The optimizer's rewrite counts as a repair only once the automata
     * prove it writes the same $matches, as the lint's suggestions are:
     * here the one letter an alternation of the same letter is left with,
     * the group around it gone in the same pass.
     */
    #[Test]
    public function test_the_optimizer_repair_is_the_verified_rewrite(): void
    {
        $repairs = (new RedosRepairer())->repair('/^(?:a|a)+$/');

        $proofs = [];
        foreach ($repairs as $repair) {
            $proofs[$repair->pattern] = [$repair->sameSubjects, $repair->sameMatches];
        }
        foreach (self::SUBJECTS as $subject) {
            $this->assertSame(preg_match('/^(?:a|a)+$/', $subject), preg_match('/^a+$/', $subject), 'Oracle: '.json_encode($subject));
        }
        $this->assertSame([true, true], $proofs['/^a+$/'] ?? null);
        $this->assertSame('/^a+$/', (new Optimizer(RegexParser::create()))->optimize('/^(?:a|a)+$/', new OptimizerOptions(verifyWithAutomata: true))->optimized);
    }

    /**
     * Every repair of a pattern, in the order it is offered, with what is
     * proven of it: the rewrites tried and what each costs may change, these
     * answers may not. /^a*b?a*$/ is proven quadratic, and PHP takes
     * 6, 33 and 120 ms on 5,000, 10,000 and 20,000 "a" and a "!" (PCRE2
     * 10.49, no JIT).
     *
     * Where the match solver judges, it says what the engine does, in every
     * call: on the subjects the letters spell, "before" in front of each.
     * Before PCRE2 10.44 it does not judge a group that captures, repeated
     * possessively, which the JIT may leave set.
     *
     * @param list<array{string, bool|null, bool|null}>      $repairs
     * @param list<array{string, bool|null, bool|null}>|null $before1044 the repairs before 10.44, where others
     */
    #[Test]
    #[DataProvider('provideRepairs')]
    public function test_the_repairs_of_a_pattern_are_kept(string $pattern, array $repairs, string $letters = '', string $before = '', ?array $before1044 = null): void
    {
        if (null !== $before1044 && !PcreTarget::runtime()->pcreAtLeast('10.44')) {
            $repairs = $before1044;
        }

        foreach ($repairs as [$repair, , $sameMatches]) {
            if (null !== $sameMatches) {
                $this->assertSame($sameMatches, self::writesTheSame($pattern, $repair, $letters, $before), \sprintf('Oracle: %s and %s.', $pattern, $repair));
            }
        }

        $this->assertSame($repairs, array_map(
            static fn (RedosRepair $repair): array => [$repair->pattern, $repair->sameSubjects, $repair->sameMatches],
            (new RedosRepairer())->repair($pattern),
        ));
    }

    /**
     * The same $matches are those of every call, not of the first search
     * alone: with "^" as its first branch each pattern finds the empty
     * string at the start of the subject whatever the second one reads, and
     * preg_match_all() goes on.
     */
    #[Test]
    #[DataProvider('provideRepairsAnotherCallTellsApart')]
    public function test_a_repair_another_call_tells_apart_does_not_write_the_same_matches(string $pattern, string $repair, string $subject): void
    {
        $this->assertSame(1, preg_match($pattern, $subject, $before));
        $this->assertSame(1, preg_match($repair, $subject, $after));
        $this->assertSame($before, $after, 'Oracle: the first search writes the same.');
        $this->assertNotSame(preg_match_all($pattern, $subject), preg_match_all($repair, $subject), 'Oracle: the next ones do not.');

        $repairs = array_filter((new RedosRepairer())->repair($pattern), static fn (RedosRepair $offered): bool => $offered->pattern === $repair);
        $this->assertCount(1, $repairs);
        $offered = reset($repairs);
        $this->assertInstanceOf(RedosRepair::class, $offered);
        $this->assertFalse($offered->sameMatches);
    }

    /**
     * @return iterable<string, array{pattern: string, repair: string, subject: string}>
     */
    public static function provideRepairsAnotherCallTellsApart(): iterable
    {
        yield 'the start of a line' => ['pattern' => '/^|(?m:^)(?:b+)+b$/', 'repair' => '/^|(?m:^)(?:b+)++b$/', 'subject' => "\nbb"];
        yield 'a word boundary' => ['pattern' => '/^|\b(?:b+)+b$/', 'repair' => '/^|\b(?:b++)+b$/', 'subject' => '-bb'];
    }

    /**
     * firstRepair() answers what repair() offers first: the same rewrite,
     * with the same proofs, or none.
     *
     * @param list<array{string, bool|null, bool|null}>      $repairs
     * @param list<array{string, bool|null, bool|null}>|null $before1044
     */
    #[Test]
    #[DataProvider('provideRepairs')]
    public function test_the_first_repair_is_the_one_repair_offers_first(string $pattern, array $repairs, string $letters = '', string $before = '', ?array $before1044 = null): void
    {
        if (null !== $before1044 && !PcreTarget::runtime()->pcreAtLeast('10.44')) {
            $repairs = $before1044;
        }

        foreach (\array_slice($repairs, 0, 1) as [$repair, , $sameMatches]) {
            if (null !== $sameMatches) {
                $this->assertSame($sameMatches, self::writesTheSame($pattern, $repair, $letters, $before), \sprintf('Oracle: %s and %s.', $pattern, $repair));
            }
        }

        $first = (new RedosRepairer())->firstRepair($pattern);

        $this->assertSame($repairs[0] ?? null, null === $first ? null : [$first->pattern, $first->sameSubjects, $first->sameMatches]);
    }

    /**
     * Once a rewrite is certified and writes the same $matches, none after
     * it can come before it: firstRepair() proves no rewrite after it, and
     * asks the optimizer for none, where repair() proves them all.
     */
    #[Test]
    public function test_the_first_repair_stops_at_a_certified_rewrite_that_keeps_the_matches(): void
    {
        $asked = static function (\Closure $repair): int {
            $cache = new ArrayCache();
            $repair(new RedosRepairer(RegexParser::create(['cache' => $cache])));

            return array_sum($cache->getStats());
        };

        $first = $asked(static fn (RedosRepairer $repairer): ?RedosRepair => $repairer->firstRepair('/^(?:a+)+$/'));
        $all = $asked(static fn (RedosRepairer $repairer): array => $repairer->repair('/^(?:a+)+$/'));

        $this->assertLessThan($all, $first);
    }

    /**
     * A rewrite the JIT of the target may lose a match of is dropped before
     * it is proven. With the first of them refused, which would have ended
     * the search, every possessive after it was proven in vain, one analysis
     * for each repeat of the pattern.
     */
    #[Test]
    public function test_a_rewrite_the_jit_of_the_target_may_misread_is_dropped_before_it_is_proven(): void
    {
        $repeats = 64;
        $pattern = '/(?:19|1)(?:\d+)+99'.str_repeat('x+y', $repeats).'/';
        $rewrite = '/(?:19|1)\d+99'.str_repeat('x+y', $repeats).'/';
        $subject = '1999'.str_repeat('xy', $repeats);

        // Oracle: the interpreter gives a digit back to "99" either way; the
        // JIT of 10.35 to 10.42 does only in the pattern as written.
        foreach ([$pattern, $rewrite] as $read) {
            $this->assertSame(1, preg_match(PcreInterpreter::pattern($read), $subject), $read);
        }
        if (self::runsTheJit()) {
            $this->assertSame(1, JitInAFreshProcess::matched($pattern, $subject), 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0, JitInAFreshProcess::matched($rewrite, $subject), 'PCRE2 '.\PCRE_VERSION);
        }

        // Where the JIT reads it right, that rewrite is the repair.
        $later = RegexParser::create(['cache' => null, 'php_version' => '8.4', 'pcre_version' => '10.44']);
        $this->assertSame($rewrite, (new RedosRepairer($later))->firstRepair($pattern)?->pattern);

        $parser = RegexParser::create(['cache' => null, 'php_version' => '8.3', 'pcre_version' => '10.42']);
        $repairer = new RedosRepairer($parser);
        $analyzer = new RedosAnalyzer($parser);
        $seconds = CpuClock::leastInTurn([
            'search' => static function () use ($repairer, $pattern): void {
                self::assertNull($repairer->firstRepair($pattern));
            },
            'proof' => static function () use ($analyzer, $pattern): void {
                self::assertFalse($analyzer->provesSafe($pattern));
            },
        ]);

        // The question on the JIT is asked first, at some fiftieth of what a
        // proof takes: the search is two or three proofs, not one a repeat.
        $this->assertGreaterThan(3e-4, $seconds['proof']);
        $this->assertLessThan(0.6 * $repeats * $seconds['proof'], $seconds['search'], \sprintf('%.1f ms for the search, %.1f ms for one proof.', 1e3 * $seconds['search'], 1e3 * $seconds['proof']));

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($rewrite);
    }

    /**
     * A possessive is one byte longer than the pattern: past the length the
     * parser takes, it is no candidate, and those that fit are tried.
     */
    #[Test]
    public function test_a_rewrite_longer_than_the_parser_takes_is_no_repair(): void
    {
        // Oracle: the repair finds what the pattern finds.
        foreach (['a', 'aab', 'aa', 'baa'] as $subject) {
            $this->assertSame(preg_match('/(a+)+$/', $subject), preg_match('/(a+)$/', $subject), $subject);
        }

        $repairer = new RedosRepairer(RegexParser::create(['cache' => null, 'php_version' => '8.3', 'max_pattern_length' => \strlen('/(a+)+$/')]));

        $this->assertSame(['/(a+)$/'], array_column($repairer->repair('/(a+)+$/'), 'pattern'));
        $this->assertSame('/(a+)$/', $repairer->firstRepair('/(a+)+$/')?->pattern);

        // None of the rewrites fits, where one repairs with the room for it.
        foreach (['abb' => 1, 'xabb' => 1, 'abb!' => 0] as $subject => $found) {
            $this->assertSame([$found, $found], [preg_match('/(a|b+)+$/', $subject), preg_match('/(a|b++)+$/', $subject)], $subject);
        }
        $options = ['cache' => null, 'php_version' => '8.3'];
        $this->assertSame('/(a|b++)+$/', (new RedosRepairer(RegexParser::create($options)))->firstRepair('/(a|b+)+$/')?->pattern);
        $none = new RedosRepairer(RegexParser::create($options + ['max_pattern_length' => \strlen('/(a|b+)+$/')]));
        $this->assertNull($none->firstRepair('/(a|b+)+$/'));
    }

    /**
     * The rewrites of the quantifiers the analysis blames come first: those
     * a hotspot covers or lies in, the culprit being one of the hotspots.
     * Then the others in the order they had: the flattenings, the
     * optimizer's rewrite, the possessives, all of the possessives at once.
     * A quantifier that only touches a hotspot is not blamed.
     *
     * @param list<array{int, int}> $hotspots
     * @param list<string>          $candidates
     */
    #[Test]
    #[DataProvider('provideCandidatesInOrder')]
    public function test_the_rewrites_of_the_blamed_quantifiers_are_tried_first(string $pattern, array $hotspots, array $candidates): void
    {
        $parser = RegexParser::create();
        $analysis = (new RedosAnalyzer($parser))->analyze($pattern);
        $this->assertSame($hotspots, array_map(static fn (Hotspot $hotspot): array => [$hotspot->start, $hotspot->end], $analysis->hotspots));

        $tried = new \ReflectionMethod(RedosRepairer::class, 'candidates');

        $generated = $tried->invoke(new RedosRepairer($parser), $parser->parse($pattern), $pattern, $parser, $analysis);
        $this->assertInstanceOf(\Generator::class, $generated);
        $this->assertSame($candidates, iterator_to_array($generated, false));
    }

    /**
     * @return iterable<string, array{pattern: string, hotspots: list<array{int, int}>, candidates: list<string>}>
     */
    public static function provideCandidatesInOrder(): iterable
    {
        yield 'the loop around the hotspot, before the optimizer and the others' => [
            'pattern' => '/^c+(?:a+)+b+(?:[0-9]|\d)$/',
            'hotspots' => [[3, 10]],
            'candidates' => [
                '/^c+a+b+(?:[0-9]|\d)$/',
                '/^c+(?:a+)++b+(?:[0-9]|\d)$/',
                '/^c+(?:a++)+b+(?:[0-9]|\d)$/',
                '/^c+(?:a+)+b+\d$/',
                '/^c++(?:a+)+b+(?:[0-9]|\d)$/',
                '/^c+(?:a+)+b++(?:[0-9]|\d)$/',
                '/^c++(?:a++)++b++(?:[0-9]|\d)$/',
            ],
        ];
        yield 'neighbours that touch the hotspot on each side' => [
            'pattern' => '/^c+(?:a*)*b+$/',
            'hotspots' => [[3, 10]],
            'candidates' => [
                '/^c+a*b+$/',
                '/^c+(?:a*)*+b+$/',
                '/^c+(?:a*+)*b+$/',
                '/^c++(?:a*)*b+$/',
                '/^c+(?:a*)*b++$/',
                '/^c++(?:a*+)*+b++$/',
            ],
        ];
        // Proven quadratic, which PHP confirms (6, 33 and 120 ms on 5,000,
        // 10,000 and 20,000 "a" and a "!"): the two runs meet where "b?"
        // matches nothing, as in "/^a*a*$/". The proof blames the first,
        // whose give-backs the second reads again; the order is the one
        // they had.
        yield 'two runs that meet past an optional item: the order they had' => [
            'pattern' => '/^a*b?a*$/',
            'hotspots' => [[1, 3]],
            'candidates' => [
                '/^a*+b?a*$/',
                '/^a*b?a*+$/',
                '/^a*+b?a*+$/',
            ],
        ];
        // The runs of two iterations meet where "\s*" matches nothing:
        // 385 -> 6 145 -> 98 305 steps on 8 -> 12 -> 16 "a" and a "!". The
        // proof blames the loop whose rounds split the run, and so the
        // quantifiers inside it; the leading "\s*", which the attack
        // "0" x n . "!" never reaches, comes after them.
        yield 'a run that meets the next one past a space that may be empty' => [
            'pattern' => '/^\s*(?:\w+\s*)*$/',
            'hotspots' => [[4, 15]],
            'candidates' => [
                '/^\s*(?:\w+\s*)*+$/',
                '/^\s*(?:\w++\s*)*$/',
                '/^\s*(?:\w+\s*+)*$/',
                '/^\s*+(?:\w+\s*)*$/',
                '/^\s*+(?:\w++\s*+)*+$/',
            ],
        ];
    }

    /**
     * The engine premise of the two runs blamed together above: they share
     * the characters of a subject, the item between them matching nothing,
     * so that the engine may split the same run of characters between them.
     *
     * @param list<string> $matches
     */
    #[Test]
    #[DataProvider('provideRunsThatMeet')]
    public function test_the_runs_blamed_together_meet_where_the_item_between_matches_nothing(string $pattern, string $split, string $subject, array $matches): void
    {
        $this->assertSame(1, preg_match($pattern, $subject), 'Oracle: the pattern matches the subject.');
        $this->assertSame(1, preg_match($split, $subject, $groups), 'Oracle: each run may take a share of it.');
        $this->assertSame($matches, $groups);
    }

    /**
     * @return iterable<string, array{pattern: string, split: string, subject: string, matches: list<string>}>
     */
    public static function provideRunsThatMeet(): iterable
    {
        yield 'two runs past an optional item' => ['pattern' => '/^a*b?a*$/', 'split' => '/^(a+)b?(a+)$/', 'subject' => 'aa', 'matches' => ['aa', 'a', 'a']];
        yield 'two iterations past a space that may be empty' => ['pattern' => '/^\s*(?:\w+\s*)*$/', 'split' => '/^\s*(?:(\w+)\s*)(?:(\w+)\s*)$/', 'subject' => 'ab', 'matches' => ['ab', 'a', 'b']];
    }

    /**
     * A rewrite tried is a pattern nobody wrote: it is proven linear or
     * dropped without the parser keeping a tree of it. The parser is asked
     * for the pattern, the optimizer's rewrite and the rewrites proven
     * linear, as often for twelve quantifiers no subject reaches as for
     * three.
     */
    #[Test]
    public function test_a_rewrite_dropped_asks_the_parser_nothing(): void
    {
        $asked = function (int $quantifiers): int {
            $cache = new ArrayCache();
            $repairs = (new RedosRepairer(RegexParser::create(['cache' => $cache])))->repair('/(?:'.str_repeat('x+', $quantifiers).'){0}^(?:a+)+$/');
            $this->assertCount(4, $repairs);

            return array_sum($cache->getStats());
        };

        $this->assertSame($asked(3), $asked(12));
    }

    /**
     * The rewrites the automata cannot judge are put to the engine on the
     * subjects of the pattern, spelled once for all of them: the automaton
     * of the pattern is asked for once more than the rewrites compared
     * with it, two of them here.
     */
    #[Test]
    public function test_the_subjects_of_the_pattern_are_spelled_once(): void
    {
        $pattern = '/^\s*(?:\w+\s*)*$/';
        $cache = new class implements DfaCacheInterface {
            /**
             * @var list<string>
             */
            public array $asked = [];

            public function load(string $key): ?Dfa
            {
                $this->asked[] = $key;

                return null;
            }

            public function write(string $key, Dfa $dfa): void {}
        };
        $parser = RegexParser::create();

        $repairs = (new RedosRepairer($parser, $cache))->repair($pattern);

        $this->assertCount(2, $repairs);
        $own = LanguageSolver::dfaCacheKey($pattern, $parser->target()->cacheKey(), new SolverOptions(matchMode: MatchMode::Partial), \PCRE_VERSION, $parser->limitsKey());
        $times = array_count_values($cache->asked);
        $this->assertSame(\count($cache->asked) - $times[$own] + 1, $times[$own]);
    }

    /**
     * The analysis and the proofs read the pattern for the repairer's
     * parser, the DFAs of the cache it is given included: for PHP 8.2,
     * whose PCRE2 reads "{,9}" as text, "/^(?:a+){,9}$/" holds one loop and
     * needs no repair.
     */
    #[Test]
    public function test_the_repairer_reads_the_pattern_for_its_parser_with_a_dfa_cache(): void
    {
        $parser = RegexParser::create(['php_version' => '8.2']);
        $this->assertFalse($parser->target()->supports(PcreFeature::OpenAndPaddedRepeatCounts));

        $this->assertSame([], (new RedosRepairer($parser, dfaCache: new InMemoryDfaCache()))->repair('/^(?:a+){,9}$/'));
    }

    /**
     * Where the running PCRE2 reads "{,9}" as a repeat of the loop, the
     * repairer of the runtime makes the inner loop possessive.
     */
    #[Test]
    public function test_the_repairer_of_the_runtime_reads_a_repeat_without_minimum(): void
    {
        $this->requiresPcre2('10.43', '"{,9}"');
        $this->assertSame(1, preg_match('/^(?:a+){,9}$/', 'aaa'), 'Oracle: "{,9}" repeats from PCRE2 10.43.');
        $this->assertSame(0, preg_match('/^(?:a+){,9}$/', 'a{,9}'));

        $this->assertSame(['/^(?:a++){,9}$/'], array_map(static fn (RedosRepair $repair): string => $repair->pattern, (new RedosRepairer(dfaCache: new InMemoryDfaCache()))->repair('/^(?:a+){,9}$/')));
    }

    /**
     * A pattern that does not lex or parse gets no repair, and nothing is
     * thrown.
     */
    #[Test]
    #[DataProvider('provideInvalidPatterns')]
    public function test_an_invalid_pattern_gets_no_repair(string $regex): void
    {
        $this->assertFalse(@preg_match($regex, ''), 'Oracle: PCRE refuses '.$regex);

        $this->assertSame([], (new RedosRepairer())->repair($regex));
        $this->assertNull((new RedosRepairer())->firstRepair($regex));
    }

    /**
     * @return iterable<string, array{regex: string}>
     */
    public static function provideInvalidPatterns(): iterable
    {
        yield 'an unclosed class' => ['regex' => '/[a/'];
        yield 'an unclosed group' => ['regex' => '/(a+)+(/'];
    }

    #[Test]
    #[DataProvider('provideSafePatterns')]
    public function test_a_pattern_without_risk_needs_no_repair(string $pattern): void
    {
        $this->assertSame([], (new RedosRepairer())->repair($pattern));
    }

    /**
     * @return iterable<string, array{pattern: string, repair: string, sameMatches: bool|null}>
     */
    public static function provideRepairable(): iterable
    {
        yield 'nested plus' => ['pattern' => '/^(?:a+)+$/', 'repair' => '/^a+$/', 'sameMatches' => true];
        yield 'nested plus in a group' => ['pattern' => '/^(a+)+$/', 'repair' => '/^(a+)$/', 'sameMatches' => true];
        yield 'star around plus' => ['pattern' => '/^(?:\d+)*$/', 'repair' => '/^\d*$/', 'sameMatches' => true];
        // The match solver does not read a loop over a body that can match empty.
        yield 'star around star' => ['pattern' => '/(?:x*)*y/', 'repair' => '/x*y/', 'sameMatches' => null];
    }

    /**
     * @return iterable<string, array{pattern: string, repairs: list<array{string, bool|null, bool|null}>, letters?: string, before?: string, before1044?: list<array{string, bool|null, bool|null}>}>
     */
    public static function provideRepairs(): iterable
    {
        yield 'nested plus' => ['pattern' => '/^(?:a+)+$/', 'repairs' => [
            ['/^a+$/', true, true],
            ['/^(?:a+)++$/', true, true],
            ['/^(?:a++)+$/', true, true],
            ['/^(?:a++)++$/', true, true],
        ], 'letters' => 'ab'];
        yield 'nested plus in a group' => ['pattern' => '/^(a+)+$/', 'repairs' => [
            ['/^(a+)$/', true, true],
            ['/^(a+)++$/', true, true],
            ['/^(a++)+$/', true, true],
            ['/^(a++)++$/', true, true],
        ], 'letters' => 'ab', 'before' => '', 'before1044' => [
            ['/^(a+)$/', true, true],
            ['/^(a++)+$/', true, true],
            ['/^(a+)++$/', null, null],
            ['/^(a++)++$/', null, null],
        ]];
        yield 'star around plus, group' => ['pattern' => '/^(\\d+)*$/', 'repairs' => [
            ['/^(\\d+)*+$/', true, true],
            ['/^(\\d++)*$/', true, true],
            ['/^(\\d++)*+$/', true, true],
            ['/^(\\d*)$/', true, false],
        ], 'letters' => '1a', 'before' => '', 'before1044' => [
            ['/^(\\d++)*$/', true, true],
            ['/^(\\d*)$/', true, false],
            ['/^(\\d+)*+$/', null, null],
            ['/^(\\d++)*+$/', null, null],
        ]];
        yield 'star around star' => ['pattern' => '/(?:x*)*y/', 'repairs' => [
            ['/x*y/', true, null],
            ['/(?:x*)*+y/', null, null],
            ['/(?:x*+)*y/', null, null],
            ['/(?:x*+)*+y/', null, null],
        ]];
        yield 'a repeat the automata cannot judge once possessive' => ['pattern' => '/^(\\w+\\s?)+$/', 'repairs' => [
            ['/^(\\w++\\s?)+$/', true, true],
            ['/^(\\w++\\s?)++$/', true, true],
        ], 'letters' => 'a -', 'before' => '', 'before1044' => [
            ['/^(\\w++\\s?)+$/', true, true],
            ['/^(\\w++\\s?)++$/', null, null],
        ]];
        yield 'a possessive run before another' => ['pattern' => '/(x+x+)+y/', 'repairs' => []];
        yield 'a possessive run before the same letter' => ['pattern' => '/^(a*a)+$/', 'repairs' => []];
        yield 'an alternation of the same letter' => ['pattern' => '/^(?:a|a)+$/', 'repairs' => [
            ['/^(?:a|a)++$/', true, true],
            ['/^a+$/', true, true],
        ], 'letters' => 'ab'];
        yield 'no culprit and no hotspot named' => ['pattern' => '/^a*b?a*$/', 'repairs' => [
            ['/^a*+b?a*$/', true, true],
            ['/^a*+b?a*+$/', true, true],
        ], 'letters' => 'abc'];
        yield 'a run meeting the next one past a space that may be empty' => ['pattern' => '/^\\s*(?:\\w+\\s*)*$/', 'repairs' => [
            ['/^\\s*(?:\\w++\\s*)*$/', true, true],
            ['/^\\s*+(?:\\w++\\s*+)*+$/', true, true],
        ], 'letters' => 'a -'];
        yield 'a run before an optional separator, a literal after the repeat' => ['pattern' => '/^([a-zA-Z0-9]+[._-]?)*@x$/', 'repairs' => [
            ['/^([a-zA-Z0-9]++[._-]?)*@x$/', true, true],
            ['/^([a-zA-Z0-9]++[._-]?)*+@x$/', true, true],
        ], 'letters' => 'a-@x', 'before' => '', 'before1044' => [
            ['/^([a-zA-Z0-9]++[._-]?)*@x$/', true, true],
            ['/^([a-zA-Z0-9]++[._-]?)*+@x$/', null, null],
        ]];
        yield 'a class repeated inside a repeat' => ['pattern' => '/href="([^"]+)*"/', 'repairs' => [
            ['/href="([^"]+)*+"/', true, true],
            ['/href="([^"]++)*"/', true, true],
            ['/href="([^"]++)*+"/', true, true],
            ['/href="([^"]*)"/', true, false],
        ], 'letters' => '"a', 'before' => 'href="', 'before1044' => [
            ['/href="([^"]++)*"/', true, true],
            ['/href="([^"]*)"/', true, false],
            ['/href="([^"]+)*+"/', null, null],
            ['/href="([^"]++)*+"/', null, null],
        ]];
        yield 'quantifiers before the nested repeat' => ['pattern' => '/^\\d+\\s+\\d+\\s+\\d+\\s+(?:\\w+)+$/', 'repairs' => [
            ['/^\\d+\\s+\\d+\\s+\\d+\\s+\\w+$/', true, true],
            ['/^\\d+\\s+\\d+\\s+\\d+\\s+(?:\\w+)++$/', true, true],
            ['/^\\d+\\s+\\d+\\s+\\d+\\s+(?:\\w++)+$/', true, true],
            ['/^\\d++\\s++\\d++\\s++\\d++\\s++(?:\\w++)++$/', true, true],
        ], 'letters' => '1 a', 'before' => '1 2 3 '];
        yield 'quantifiers no subject reaches' => ['pattern' => '/(?:x+x+x+){0}^(?:a+)+$/', 'repairs' => [
            ['/(?:x+x+x+){0}^a+$/', true, true],
            ['/(?:x+x+x+){0}^(?:a+)++$/', true, true],
            ['/(?:x+x+x+){0}^(?:a++)+$/', true, true],
            ['/(?:x++x++x++){0}^(?:a++)++$/', true, true],
        ], 'letters' => 'ax'];
        // The automata read neither pattern, and there is no subject to put
        // to the engine: the match solver alone certifies each rewrite.
        yield 'a possessive the automata do not read' => ['pattern' => '/^x++(?:a+)+$/', 'repairs' => [
            ['/^x++a+$/', true, true],
            ['/^x++(?:a+)++$/', true, true],
            ['/^x++(?:a++)+$/', true, true],
            ['/^x++(?:a++)++$/', true, true],
        ], 'letters' => 'xa'];
        yield 'an atomic group the automata do not read' => ['pattern' => '/^(?>x+)(?:a+)+$/', 'repairs' => [
            ['/^(?>x+)a+$/', true, true],
            ['/^(?>x+)(?:a+)++$/', true, true],
            ['/^(?>x+)(?:a++)+$/', true, true],
            ['/^(?>x++)(?:a++)++$/', true, true],
        ], 'letters' => 'xa'];
        yield 'linear' => ['pattern' => '/^\\d{3}-\\d{4}$/', 'repairs' => []];
        yield 'one loop' => ['pattern' => '/^a+b$/', 'repairs' => []];
        yield 'invalid' => ['pattern' => '/(a+/', 'repairs' => []];
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideSafePatterns(): iterable
    {
        yield 'linear' => ['pattern' => '/^\d{3}-\d{4}$/'];
        yield 'one loop' => ['pattern' => '/^a+b$/'];
        yield 'invalid' => ['pattern' => '/(a+/'];
    }

    private static function writesTheSame(string $pattern, string $repair, string $letters, string $before): bool
    {
        foreach (MatchRunOracle::subjects($letters, 5) as $subject) {
            foreach (MatchRun::cases() as $run) {
                if (MatchRunOracle::differ($run, $pattern, $repair, $before.$subject)) {
                    return false;
                }
            }
        }

        return true;
    }
}
