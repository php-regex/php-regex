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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Solver\DfaCacheInterface;
use PHPRegex\Automata\Solver\KeptNfas;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The automata a lint run builds are kept for the whole run: a pattern
 * repeated across files, or asked about by several rules, is built once,
 * its NFA beside the DFA cache of the run, and its DFA in the cache where
 * a question needs one.
 */
final class AnalysisServiceDfaCacheTest extends TestCase
{
    #[Test]
    public function test_a_repeated_pattern_builds_each_automaton_once(): void
    {
        $cache = self::spy();
        $analysis = (new AnalysisService(RegexParser::create(), dfaCache: $cache))->withParser(RegexParser::create());

        $issues = $analysis->lint(self::twice(['/a(?=b)c/', '/\d++\d/', '/[a-z]\b[0-9]/', '/[-a]\b-/']));

        $ids = array_map(static fn (LintIssue $issue): string => (string) $issue->issueId, $issues);
        $this->assertSame(2, array_count_values($ids)['regex.lint.lookaround.impossible'] ?? 0);
        $this->assertSame(2, array_count_values($ids)['regex.lint.quantifier.possessiveImpossible'] ?? 0);
        $this->assertSame(2, array_count_values($ids)['regex.lint.anchor.impossible.boundary'] ?? 0);
        $built = \count(KeptNfas::beside($cache));
        $this->assertGreaterThan(0, $built, 'The rules ask the automata through the cache of the analysis.');
        $this->assertSame(array_fill_keys(array_keys($cache->sets), 1), $cache->sets, 'Every DFA is compiled once.');

        // The same patterns again, in a third file: nothing more is built.
        $analysis->lint([new PatternOccurrence('/a(?=b)c/', 'third.php', 1, 'preg_match'), new PatternOccurrence('/[a-z]\b[0-9]/', 'third.php', 2, 'preg_match')]);
        $this->assertCount($built, KeptNfas::beside($cache), 'Every automaton is built once.');
    }

    /**
     * The check of a rewrite reads and fills no cache of the run: the
     * optimizer has a solver of its own, which keeps nothing. Judged for a
     * release whose JIT reads the rewrite right: that of 10.35 to 10.40 may
     * not.
     */
    #[Test]
    public function test_the_optimizer_checks_ask_nothing_of_the_cache_of_the_run(): void
    {
        foreach (['12x' => ['/(?=1)[0-9]+ x/x', '/(?=1)\d+ x/x'], '12' => ['/(?=1)[0-9]+/', '/(?=1)\d+/']] as $match => $patterns) {
            foreach ($patterns as $pattern) {
                $this->assertSame(1, preg_match($pattern, '312x', $found), $pattern);
                $this->assertSame([(string) $match], $found, $pattern);
                $this->assertSame(0, preg_match($pattern, '32x'), $pattern);
            }
        }

        $this->assertSame([0, 0], [preg_match('/\d++\d/', '123'), preg_match('/a(?=b)c/', 'abc')], 'Oracle: neither can match.');

        $cache = self::spy();
        $analysis = new AnalysisService(RegexParser::create(['pcre_version' => '10.44']), dfaCache: $cache);

        $suggestions = $analysis->suggestOptimizations(self::twice(['/(?=1)[0-9]+ x/x', '/(?=1)[0-9]+/']), 1);

        $this->assertCount(4, $suggestions);
        $this->assertSame(['/(?=1)\d+ x/x', '/(?=1)\d+ x/x', '/(?=1)\d+/', '/(?=1)\d+/'], array_map(static fn (array $suggestion): string => $suggestion['optimization']->optimized, $suggestions));
        $this->assertSame([[], []], [$cache->sets, $cache->asked], 'The check of a rewrite asks nothing of the cache.');
        $this->assertCount(0, KeptNfas::beside($cache));

        // The rules of the same run do.
        $analysis->lint(self::twice(['/\d++\d/', '/a(?=b)c/']));
        $this->assertGreaterThan(0, \count($cache->asked) + \count(KeptNfas::beside($cache)));
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<PatternOccurrence>
     */
    private static function twice(array $patterns): array
    {
        $occurrences = [];
        foreach ($patterns as $pattern) {
            $occurrences[] = new PatternOccurrence($pattern, 'first.php', 1, 'preg_match');
            $occurrences[] = new PatternOccurrence($pattern, 'second.php', 1, 'preg_match');
        }

        return $occurrences;
    }

    /**
     * @return DfaCacheInterface&object{sets: array<string, int>, asked: list<string>}
     */
    private static function spy(): DfaCacheInterface
    {
        return new class implements DfaCacheInterface {
            /**
             * @var array<string, Dfa>
             */
            public array $dfas = [];

            /**
             * @var array<string, int>
             */
            public array $sets = [];

            /**
             * @var list<string>
             */
            public array $asked = [];

            public function load(string $key): ?Dfa
            {
                $this->asked[] = $key;

                return $this->dfas[$key] ?? null;
            }

            public function write(string $key, Dfa $dfa): void
            {
                $this->dfas[$key] = $dfa;
                $this->sets[$key] = ($this->sets[$key] ?? 0) + 1;
            }
        };
    }
}
