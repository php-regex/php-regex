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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Analyzer;

use PHPRegex\Symfony\Analyzer\AnalysisContext;
use PHPRegex\Symfony\Analyzer\RoutesAnalyzer;
use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Tests\Unit\Bridge\Symfony\Routing\FrameworkMatcher;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\AnalysisIssue;
use PHPRegex\Toolkit\Report\AnalysisNotice;
use PHPRegex\Toolkit\Report\IssueDetail;
use PHPRegex\Toolkit\Report\ReportSection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * The routes section of regex:analyze, as the analyzer builds it from the
 * conflicts of the router's collection.
 */
final class RoutesAnalyzerTest extends TestCase
{
    #[Test]
    public function test_the_section_warns_when_there_is_no_router(): void
    {
        $analyzer = new RoutesAnalyzer(new RouteConflictAnalyzer(Regex::create()));

        $section = $this->single($analyzer->analyze(new AnalysisContext(null, null)));

        $this->assertSame('routes', $section->id);
        $this->assertSame('Routes', $section->title);
        $this->assertSame([], $section->meta);
        $this->assertSame([['warn', 'Router service is not available.']], self::notices($section->summary));
        $this->assertSame('routes', $analyzer->getId());
        $this->assertSame('Routes', $analyzer->getLabel());
    }

    #[Test]
    public function test_the_section_passes_a_router_without_routes(): void
    {
        $section = $this->analyze(new RouteCollection(), new AnalysisContext(null, null, debug: true));

        $this->assertSame(['Routes' => 0], $section->meta);
        $this->assertSame([['pass', 'No routes found.']], self::notices($section->summary));
        $this->assertSame([], $section->debug);
    }

    #[Test]
    public function test_the_section_passes_routes_without_conflicts(): void
    {
        $collection = new RouteCollection();
        $collection->add('blog', new Route('/blog/{slug}'));
        $collection->add('shop', new Route('/shop/{slug}'));

        $section = $this->analyze($collection, new AnalysisContext(null, null));

        $this->assertSame(['Routes' => 2, 'Mode' => 'Shadowed only', 'Shadowed' => 0, 'Overlaps' => 0], $section->meta);
        $this->assertSame([['pass', 'No route conflicts detected.']], self::notices($section->summary));
        $this->assertSame([], $section->warnings);
        $this->assertSame([], $section->issues);
        $this->assertSame([], $section->suggestions);
        $this->assertSame([], $section->debug);
    }

    /**
     * A shadowed route fails, an overlap warns; the overlaps are listed
     * only when asked for, and counted either way. The matcher sends the
     * paths both ways round as the issues say.
     */
    #[Test]
    #[DataProvider('provideOverlapModes')]
    public function test_shadowed_routes_fail_and_overlaps_warn(bool $includeOverlaps, string $mode, string $overlapNotice, int $issues): void
    {
        $collection = self::conflictingRoutes();
        $matcher = new UrlMatcher($collection, new RequestContext(scheme: 'https'));
        $this->assertSame('user_show', $matcher->match('/users/list')['_route']);
        $this->assertSame('blog_slug', $matcher->match('/blog/new')['_route']);
        $this->assertSame('blog_id', $matcher->match('/blog/7')['_route']);

        $section = $this->analyze($collection, new AnalysisContext(null, null, includeOverlaps: $includeOverlaps));

        $this->assertSame(['Routes' => 4, 'Mode' => $mode, 'Shadowed' => 1, 'Overlaps' => 1], $section->meta);
        $this->assertSame([
            ['fail', '1 shadowed routes detected.'],
            ['warn', '1 overlapping routes detected. '.$overlapNotice],
        ], self::notices($section->summary));
        $this->assertCount($issues, $section->issues);
    }

    /**
     * @return iterable<string, array{includeOverlaps: bool, mode: string, overlapNotice: string, issues: int}>
     */
    public static function provideOverlapModes(): iterable
    {
        yield 'shadowed only' => ['includeOverlaps' => false, 'mode' => 'Shadowed only', 'overlapNotice' => 'Use --show-overlaps to include them.', 'issues' => 1];
        yield 'with the overlaps' => ['includeOverlaps' => true, 'mode' => 'Shadowed + overlaps', 'overlapNotice' => 'Listed below.', 'issues' => 2];
    }

    #[Test]
    public function test_each_conflict_is_an_issue_naming_both_routes(): void
    {
        $section = $this->analyze(self::conflictingRoutes(), new AnalysisContext(null, null, includeOverlaps: true));

        $this->assertSame([
            [
                'kind' => 'overlap',
                'severity' => 'warn',
                'title' => "blog_slug (#1) \u{21B3} blog_id (#2)",
                'details' => [
                    'Route' => ['/blog/{slug}', 'text'],
                    'Conflict' => ['/blog/{id}', 'text'],
                    'Scope' => ['any', 'text'],
                    'Example' => ['/blog/new', 'example'],
                ],
                'notes' => ['The earlier route wins every path both routes match.'],
            ],
            [
                'kind' => 'shadowed',
                'severity' => 'fail',
                'title' => "user_show (#3) \u{21B3} user_list (#4)",
                'details' => [
                    'Route' => ['/users/{id}', 'text'],
                    'Conflict' => ['/users/list', 'text'],
                    'Scope' => ['GET|POST • https', 'text'],
                    'Example' => ['/users/list', 'example'],
                ],
                'notes' => ['Less specific route declared BEFORE more specific route.'],
            ],
        ], array_map(self::issue(...), $section->issues));
        $this->assertSame([
            'Reorder routes: move "blog_id" before "blog_slug".',
            'Reorder routes: move "user_list" before "user_show".',
            'Add a requirement for {id} in "user_show" (e.g. "\d+").',
        ], $section->suggestions);
    }

    /**
     * The scope names the methods, the schemes, both, or "any".
     *
     * @param list<string> $methods
     * @param list<string> $schemes
     */
    #[Test]
    #[DataProvider('provideScopes')]
    public function test_the_scope_names_what_the_conflict_is_limited_to(array $methods, array $schemes, string $scope): void
    {
        $collection = new RouteCollection();
        $collection->add('user_show', (new Route('/users/{id}'))->setMethods($methods)->setSchemes($schemes));
        $collection->add('user_list', (new Route('/users/list'))->setMethods($methods)->setSchemes($schemes));

        $section = $this->analyze($collection, new AnalysisContext(null, null));

        $this->assertSame(['Scope' => [$scope, 'text']], array_intersect_key(self::issue($section->issues[0])['details'], ['Scope' => true]));
    }

    /**
     * @return iterable<string, array{methods: list<string>, schemes: list<string>, scope: string}>
     */
    public static function provideScopes(): iterable
    {
        yield 'no restriction' => ['methods' => [], 'schemes' => [], 'scope' => 'any'];
        yield 'methods only' => ['methods' => ['GET', 'HEAD'], 'schemes' => [], 'scope' => 'GET|HEAD'];
        yield 'schemes only' => ['methods' => [], 'schemes' => ['https'], 'scope' => 'https'];
        yield 'both' => ['methods' => ['PUT'], 'schemes' => ['http', 'https'], 'scope' => 'PUT • http|https'];
    }

    /**
     * What the analysis could not read is a warning each: the routes it
     * left out, those whose condition it did not evaluate, and those whose
     * host it could not read, each route counted once. A pair on a host it
     * could not read is an overlap, never a shadow.
     */
    #[Test]
    public function test_what_the_analysis_could_not_read_is_warned_about(): void
    {
        $collection = new RouteCollection();
        $collection->add('broken', new Route('/x/{a}/{a}'));
        $collection->add('guarded', (new Route('/y'))->setCondition('true'));
        $collection->add('also_guarded', (new Route('/z'))->setCondition('false'));
        // A route of the application compiling its host to a regex under
        // a flag the solver does not read.
        $oddHost = new class('/w') extends Route {
            #[\Override]
            public function compile(): CompiledRoute
            {
                return new CompiledRoute('/w', '{^/w$}sD', [], [], '{^example\.com$}m');
            }
        };
        $collection->add('odd_host', $oddHost->setHost('example.com'));
        $collection->add('plain_host', (new Route('/w'))->setHost('example.com'));

        $section = $this->analyze($collection, new AnalysisContext(null, null, includeOverlaps: true));

        $this->assertSame([
            ['warn', '1 routes skipped due to unsupported regex features.'],
            ['warn', '2 routes use conditions; conditions are not evaluated during analysis.'],
            ['warn', '1 routes use host requirements that could not be analyzed.'],
        ], self::notices($section->warnings));
        $this->assertSame('overlap', $section->issues[0]->kind);
        $this->assertSame(['Host requirements were not evaluated.', 'The earlier route wins every path both routes match.'], $section->issues[0]->notes);
    }

    /**
     * The debug rows: the counts of the analysis, and why each route left
     * out was left out.
     */
    #[Test]
    public function test_the_debug_rows_count_the_comparisons_and_name_the_skipped_routes(): void
    {
        $collection = self::conflictingRoutes();
        $collection->add('broken', new Route('/x/{a}/{a}'));

        $section = $this->analyze($collection, new AnalysisContext(null, null, debug: true));

        $debug = $section->debug;
        $skipped = $debug['Skipped route broken'] ?? null;
        unset($debug['Skipped route broken']);
        $this->assertSame([
            'Pairs total' => 6,
            'Pairs filtered (methods)' => 0,
            'Pairs filtered (schemes)' => 0,
            'Pairs filtered (prefix)' => 4,
            'Host checks' => 0,
            'Host checks skipped' => 0,
            'Host intersections' => 0,
            'Path intersections' => 2,
            'Path subset checks' => 2,
            'Pairs skipped (complexity)' => 0,
        ], $debug);
        $this->assertIsString($skipped);
        $this->assertStringStartsWith('Route compile failed: ', $skipped);
    }

    /**
     * Read against every earlier route at once, the debug rows also count
     * the pairs compared and the routes the matcher refused.
     */
    #[Test]
    public function test_the_debug_rows_count_the_reachability_reading(): void
    {
        $section = $this->analyze(self::conflictingRoutes(), new AnalysisContext(null, null, debug: true, reachability: true));

        $this->assertArrayHasKey('Reachability pairs compared', $section->debug);
        $this->assertArrayHasKey('Reachability routes refused', $section->debug);
        $this->assertSame(0, $section->debug['Reachability routes refused']);
        $this->assertGreaterThan(0, $section->debug['Reachability pairs compared']);
    }

    /**
     * What the analysis could not compare is a warning naming the routes,
     * with or without the debug rows, and the summary never says that no
     * route conflicts with another where some were not compared.
     *
     * @param array<string, Route>              $routes   by name, in the order they are declared
     * @param list<array{0: string, 1: string}> $probes   a path, and the route it reaches
     * @param list<string>                      $refused  the routes the router cannot compile
     * @param list<array{0: string, 1: string}> $warnings
     * @param list<array{0: string, 1: string}> $summary
     */
    #[Test]
    #[DataProvider('provideRoutesNotCompared')]
    public function test_the_routes_not_compared_are_named_and_the_section_does_not_pass(array $routes, bool $reachability, array $probes, array $refused, array $warnings, array $summary): void
    {
        $collection = new RouteCollection();
        foreach ($routes as $name => $route) {
            $collection->add($name, $route);
        }
        $this->assertSame($refused, array_keys(array_filter($routes, static fn (Route $route): bool => !self::compiles($route))));
        foreach ($probes as [$path, $reached]) {
            $this->assertSame($reached, FrameworkMatcher::reached($collection, 'GET', $path), $path);
        }

        $section = $this->analyze($collection, new AnalysisContext(null, null, reachability: $reachability));

        $this->assertSame($warnings, self::notices($section->warnings));
        $this->assertSame($summary, self::notices($section->summary));
        $this->assertSame([], $section->issues);
        $this->assertSame([], $section->debug);
    }

    /**
     * @return iterable<string, array{routes: array<string, Route>, reachability: bool, probes: list<array{0: string, 1: string}>, refused: list<string>, warnings: list<array{0: string, 1: string}>, summary: list<array{0: string, 1: string}>}>
     */
    public static function provideRoutesNotCompared(): iterable
    {
        $notRead = '(?(?=b)b[a-z]*|[a-z]+)';
        $pair = [
            'words' => new Route('/x/{a}', requirements: ['a' => $notRead]),
            'letters' => new Route('/x/{b}', requirements: ['b' => '[a-z]+']),
        ];
        $taken = [['/x/a', 'words'], ['/x/b', 'words']];
        $pairNamed = ['warn', '1 pairs of routes could not be compared: words (#1) with letters (#2).'];
        $incomplete = ['warn', 'No route conflicts detected, but not every route could be compared.'];
        $together = ['pass', 'No route is shadowed by several earlier routes together.'];
        $togetherIncomplete = ['warn', 'No route is shadowed by several earlier routes together, but not every route could be compared.'];

        yield 'a pair' => ['routes' => $pair, 'reachability' => false, 'probes' => $taken, 'refused' => [], 'warnings' => [$pairNamed], 'summary' => [$incomplete]];
        yield 'a pair, read together too' => [
            'routes' => $pair, 'reachability' => true, 'probes' => $taken, 'refused' => [],
            'warnings' => [$pairNamed, ['warn', '1 routes could not be compared with the routes before them all together: letters (#2).']],
            'summary' => [$incomplete, $togetherIncomplete],
        ];
        yield 'a pair, and the router serves the later route' => [
            'routes' => ['words' => $pair['words'], 'any' => new Route('/x/{b}')], 'reachability' => true, 'probes' => [['/x/a', 'words'], ['/x/1', 'any']], 'refused' => [],
            'warnings' => [['warn', '1 pairs of routes could not be compared: words (#1) with any (#2).']],
            'summary' => [$incomplete, $together],
        ];
        yield 'a route left out' => [
            'routes' => ['broken' => new Route('/x/{a}/{a}'), 'letters' => $pair['letters']], 'reachability' => true, 'probes' => [], 'refused' => ['broken'],
            'warnings' => [['warn', '1 routes skipped due to unsupported regex features.']],
            'summary' => [$incomplete, $togetherIncomplete],
        ];
        // Each pair is compared, and shares no request but on the paths the
        // first two both match, which overlap: only the three together are
        // not. No request reaches "three".
        yield 'three routes together' => [
            'routes' => [
                'one' => new Route('/{x}', requirements: ['x' => '[abcd]*[ac][abcd]{6}'], methods: ['GET']),
                'two' => new Route('/{x}', requirements: ['x' => '[abcd]*[ab][abcd]{6}'], methods: ['GET']),
                'three' => new Route('/{x}', requirements: ['x' => '[abcd]*[abc][abcd]{6}'], methods: ['GET']),
            ],
            'reachability' => true,
            'probes' => [['/caaaaaa', 'one'], ['/baaaaaa', 'two'], ['/aaaaaaa', 'one']],
            'refused' => [],
            'warnings' => [['warn', '1 routes could not be compared with the routes before them all together: three (#3).']],
            'summary' => [['warn', '1 overlapping routes detected. Use --show-overlaps to include them.'], $togetherIncomplete],
        ];
        yield 'every route compared' => [
            'routes' => ['digits' => new Route('/x/{a}', requirements: ['a' => '\d+']), 'letters' => $pair['letters']], 'reachability' => true, 'probes' => [['/x/1', 'digits'], ['/x/a', 'letters']], 'refused' => [],
            'warnings' => [],
            'summary' => [['pass', 'No route conflicts detected.'], $together],
        ];
    }

    /**
     * The host of a route is read under no flag but the router's: one the
     * application compiles under "m" is not read, and the summary does not
     * say that no route conflicts beside the warning that counts it.
     */
    #[Test]
    public function test_a_host_not_read_keeps_the_summary_from_passing(): void
    {
        $this->assertSame([1, 0], [preg_match('{^example\.com$}m', "example.com\nx"), preg_match('{^/w$}sD', '/x')]);

        $collection = new RouteCollection();
        $oddHost = new class('/w') extends Route {
            #[\Override]
            public function compile(): CompiledRoute
            {
                return new CompiledRoute('/w', '{^/w$}sD', [], [], '{^example\.com$}m');
            }
        };
        $collection->add('odd_host', $oddHost->setHost('example.com'));
        $collection->add('other_path', new Route('/x'));

        $section = $this->analyze($collection, new AnalysisContext(null, null));

        $this->assertSame([], $section->issues);
        $this->assertSame([['warn', '1 routes use host requirements that could not be analyzed.']], self::notices($section->warnings));
        $this->assertSame([['warn', 'No route conflicts detected, but not every route could be compared.']], self::notices($section->summary));
    }

    /**
     * Forty routes none of which is compared with another make 780 pairs:
     * the warning counts them all, and the report keeps the first hundred,
     * so that what it holds does not grow with the pairs.
     */
    #[Test]
    public function test_the_pairs_not_compared_are_all_counted_and_the_first_hundred_kept(): void
    {
        $collection = new RouteCollection();
        for ($number = 1; $number <= 40; $number++) {
            $collection->add('words'.$number, new Route('/x/{a}', requirements: ['a' => \sprintf('(?(?=b)b[a-z]*|[a-z]{%d,})', $number)]));
        }
        $this->assertSame(['words1', 'words1'], [FrameworkMatcher::reached($collection, 'GET', '/x/a'), FrameworkMatcher::reached($collection, 'GET', '/x/'.str_repeat('a', 40))]);

        $section = $this->analyze($collection, new AnalysisContext(null, null, debug: true));

        $this->assertSame([['warn', '780 pairs of routes could not be compared: words1 (#1) with words2 (#2), words1 (#1) with words3 (#3), words1 (#1) with words4 (#4), words1 (#1) with words5 (#5), words1 (#1) with words6 (#6) and 775 more.']], self::notices($section->warnings));
        $this->assertSame(780, $section->debug['Pairs skipped (complexity)'] ?? null);
        $this->assertCount(100, array_filter(array_keys($section->debug), static fn (string $row): bool => str_starts_with($row, 'Skipped pair ')));
    }

    /**
     * "bytes" and "utf8" take the same requests, read a byte or a character
     * at a time: the pair says that "bytes" is unreachable, and reading the
     * two with other routes at once would say no more. A route no pair
     * settles is still named.
     */
    #[Test]
    public function test_a_route_one_earlier_route_shadows_is_not_said_not_compared(): void
    {
        $collection = new RouteCollection();
        $collection->add('utf8', new Route('/p/{x}', requirements: ['x' => '[a-z]+'], options: ['utf8' => true]));
        $collection->add('bytes', new Route('/p/{x}', requirements: ['x' => '[a-z]+']));
        $this->assertSame(['utf8', 'utf8'], [FrameworkMatcher::reached($collection, 'GET', '/p/a'), FrameworkMatcher::reached($collection, 'GET', '/p/zz')]);

        $section = $this->analyze($collection, new AnalysisContext(null, null, reachability: true));

        $this->assertCount(1, $section->issues);
        $this->assertSame([], self::notices($section->warnings));
        $this->assertSame([['fail', '1 shadowed routes detected.'], ['pass', 'No route is shadowed by several earlier routes together.']], self::notices($section->summary));

        $collection->add('words', new Route('/x/{a}', requirements: ['a' => '(?(?=b)b[a-z]*|[a-z]+)']));
        $collection->add('letters', new Route('/x/{b}', requirements: ['b' => '[a-z]+']));
        $this->assertSame(['words', 'words'], [FrameworkMatcher::reached($collection, 'GET', '/x/a'), FrameworkMatcher::reached($collection, 'GET', '/x/b')]);

        $section = $this->analyze($collection, new AnalysisContext(null, null, reachability: true));

        $this->assertSame([
            ['warn', '1 pairs of routes could not be compared: words (#3) with letters (#4).'],
            ['warn', '1 routes could not be compared with the routes before them all together: letters (#4).'],
        ], self::notices($section->warnings));
        $this->assertSame([['fail', '1 shadowed routes detected.'], ['warn', 'No route is shadowed by several earlier routes together, but not every route could be compared.']], self::notices($section->summary));
    }

    /**
     * A route shadowed by several earlier ones is a conflict: beside it, the
     * summary does not say that none was detected, whether or not every
     * route was compared. The warning still names the pair left out.
     */
    #[Test]
    public function test_a_route_shadowed_together_beside_a_pair_not_compared_is_the_whole_summary(): void
    {
        $collection = new RouteCollection();
        $collection->add('words', new Route('/x/{a}', requirements: ['a' => '(?(?=b)b[a-z]*|[a-z]+)']));
        $collection->add('any', new Route('/x/{b}'));
        $collection->add('digits', new Route('/n/{x}', requirements: ['x' => '\d+']));
        $collection->add('letters', new Route('/n/{x}', requirements: ['x' => '[a-z]+']));
        $collection->add('both', new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']));
        foreach (['/x/b' => 'words', '/x/1' => 'any', '/n/1' => 'digits', '/n/a' => 'letters'] as $path => $reached) {
            $this->assertSame($reached, FrameworkMatcher::reached($collection, 'GET', $path), $path);
        }

        $section = $this->analyze($collection, new AnalysisContext(null, null, reachability: true));

        $this->assertSame([['warn', '1 pairs of routes could not be compared: words (#1) with any (#2).']], self::notices($section->warnings));
        $this->assertSame([['fail', '1 routes shadowed by several earlier routes together.']], self::notices($section->summary));
        $this->assertCount(1, $section->issues);
    }

    /**
     * The debug rows name each pair left out and why, beside the count.
     */
    #[Test]
    public function test_the_debug_rows_say_why_each_pair_was_not_compared(): void
    {
        $collection = new RouteCollection();
        $collection->add('words', new Route('/x/{a}', requirements: ['a' => '(?(?=b)b[a-z]*|[a-z]+)']));
        $collection->add('letters', new Route('/x/{b}', requirements: ['b' => '[a-z]+']));
        $this->assertSame('words', FrameworkMatcher::reached($collection, 'GET', '/x/b'));

        $debug = $this->analyze($collection, new AnalysisContext(null, null, debug: true))->debug;

        $this->assertSame(1, $debug['Pairs skipped (complexity)'] ?? null);
        $this->assertStringStartsWith('Conditional groups ', (string) ($debug['Skipped pair words (#1) with letters (#2)'] ?? ''));
    }

    /**
     * A route several earlier routes shadow together is an issue naming
     * each earlier route the matcher shows taking a request of it first,
     * with that request. Where it shows one route alone, the note keeps
     * the proof apart from that example: no earlier route takes every
     * request of the route as the analysis reads the routes, and the route
     * named may take more of them than it reads.
     *
     * @param array<string, array{0: string, 1: list<string>, 2: list<string>}>                            $routes  path, methods and schemes by name, in the order the routes are declared: the last one is read
     * @param list<array{0: string, 1: array{method: string, scheme: string, host: string, path: string}}> $taken   an earlier route, and a request of the last one it takes first
     * @param list<array{0: string, 1: string}>                                                            $details the label and the value of each detail
     * @param list<string>                                                                                 $notes
     */
    #[Test]
    #[DataProvider('provideRoutesShadowedTogether')]
    public function test_a_route_shadowed_together_tells_the_proof_from_the_routes_named(array $routes, array $taken, string $title, array $details, array $notes): void
    {
        $last = (string) array_key_last($routes);
        $places = array_flip(array_keys($routes));

        // Oracle: the matcher serves each request to the last route with
        // the routes declared before the one given, no longer with that
        // one too, and not with every route declared.
        foreach ($taken as [$earlier, $request]) {
            $before = \array_slice($routes, 0, $places[$earlier], true);
            $this->assertTrue(FrameworkMatcher::serves(self::routes($before + [$last => $routes[$last]]), $last, $request), $last.' gets '.json_encode($request).' before '.$earlier);
            $this->assertFalse(FrameworkMatcher::serves(self::routes($before + [$earlier => $routes[$earlier], $last => $routes[$last]]), $last, $request), $earlier.' takes '.json_encode($request));
            $this->assertFalse(FrameworkMatcher::serves(self::routes($routes), $last, $request), $last.' does not get '.json_encode($request));
        }

        $section = $this->analyze(self::routes($routes), new AnalysisContext(null, null, reachability: true));

        $this->assertSame([[
            'kind' => 'shadowed',
            'severity' => 'fail',
            'title' => $title,
            'details' => $details,
            'notes' => $notes,
        ]], array_map(static fn (AnalysisIssue $issue): array => [
            'kind' => $issue->kind,
            'severity' => $issue->severity->value,
            'title' => $issue->title,
            'details' => array_map(static fn (IssueDetail $detail): array => [$detail->label, $detail->value], $issue->details),
            'notes' => $issue->notes,
        ], $section->issues));
    }

    /**
     * @return iterable<string, array{routes: array<string, array{0: string, 1: list<string>, 2: list<string>}>, taken: list<array{0: string, 1: array{method: string, scheme: string, host: string, path: string}}>, title: string, details: list<array{0: string, 1: string}>, notes: list<string>}>
     */
    public static function provideRoutesShadowedTogether(): iterable
    {
        yield 'several routes named' => [
            'routes' => ['show' => ['/c', ['GET'], []], 'update' => ['/c', ['POST'], []], 'both' => ['/c', ['GET', 'POST'], []]],
            'taken' => [
                ['show', ['method' => 'GET', 'scheme' => 'a', 'host' => '', 'path' => '/c']],
                ['update', ['method' => 'POST', 'scheme' => 'a', 'host' => '', 'path' => '/c']],
            ],
            'title' => "both (#3) \u{21B3} show (#1) + update (#2)",
            'details' => [
                ['Route', '/c'],
                ['Taken by', 'show (#1) /c: GET a://any-host/c'],
                ['Taken by', 'update (#2) /c: POST a://any-host/c'],
            ],
            'notes' => ['No earlier route takes every request of this one, but together they do: it is unreachable.'],
        ];
        // The first route takes "/a/" as is, "a/" captured, which the
        // analysis reads as "/a//" alone: it takes every request of the
        // last route first, and is the one route named.
        yield 'one route named' => [
            'routes' => ['slash_captured' => ['/{x<a/>}/', [], ['http']], 'letters' => ['/{y<[ab]+>}/', ['GET', 'POST'], []], 'optional_slash' => ['/{z<a/?>}/', ['GET', 'POST'], ['http']]],
            'taken' => [
                ['slash_captured', ['method' => 'GET', 'scheme' => 'http', 'host' => '', 'path' => '/a//']],
                ['slash_captured', ['method' => 'GET', 'scheme' => 'http', 'host' => '', 'path' => '/a/']],
                ['slash_captured', ['method' => 'HEAD', 'scheme' => 'http', 'host' => '', 'path' => '/a/']],
                ['slash_captured', ['method' => 'HEAD', 'scheme' => 'http', 'host' => '', 'path' => '/a//']],
                ['slash_captured', ['method' => 'POST', 'scheme' => 'http', 'host' => '', 'path' => '/a/']],
                ['slash_captured', ['method' => 'POST', 'scheme' => 'http', 'host' => '', 'path' => '/a//']],
            ],
            'title' => "optional_slash (#3) \u{21B3} slash_captured (#1)",
            'details' => [
                ['Route', '/{z}/'],
                ['Taken by', 'slash_captured (#1) /{x}/: GET http://any-host/a//'],
            ],
            'notes' => [
                'No earlier route takes every request of this one as the analysis reads the routes, but several together do: it is unreachable.',
                'The matcher shows the route named taking a request of this one first, and it may take more of them than the analysis reads.',
            ],
        ];
    }

    /**
     * An overlap on the blog paths, the slug route first, and a placeholder
     * route shadowing a static one on the user paths, both on GET and POST
     * over https.
     */
    private static function conflictingRoutes(): RouteCollection
    {
        $collection = new RouteCollection();
        $collection->add('blog_slug', new Route('/blog/{slug}', [], ['slug' => '[a-z]+']));
        $collection->add('blog_id', new Route('/blog/{id}', [], ['id' => '\d+|new']));
        $collection->add('user_show', (new Route('/users/{id}'))->setMethods(['GET', 'POST'])->setSchemes(['https']));
        $collection->add('user_list', (new Route('/users/list'))->setMethods(['GET', 'POST'])->setSchemes(['https']));

        return $collection;
    }

    /**
     * @param array<string, array{0: string, 1: list<string>, 2: list<string>}> $routes path, methods and schemes by name, in the order the routes are declared
     */
    private static function routes(array $routes): RouteCollection
    {
        $collection = new RouteCollection();
        foreach ($routes as $name => [$path, $methods, $schemes]) {
            $collection->add($name, new Route($path, methods: $methods, schemes: $schemes));
        }

        return $collection;
    }

    private static function compiles(Route $route): bool
    {
        try {
            $route->compile();
        } catch (\LogicException) {
            return false;
        }

        return true;
    }

    private function analyze(RouteCollection $collection, AnalysisContext $context): ReportSection
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($collection);

        return $this->single((new RoutesAnalyzer(new RouteConflictAnalyzer(Regex::create()), router: $router))->analyze($context));
    }

    /**
     * @param array<ReportSection> $sections
     */
    private function single(array $sections): ReportSection
    {
        $this->assertCount(1, $sections);

        return $sections[0];
    }

    /**
     * @param array<AnalysisNotice> $notices
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function notices(array $notices): array
    {
        return array_values(array_map(
            static fn (AnalysisNotice $notice): array => [$notice->severity->value, $notice->message],
            $notices,
        ));
    }

    /**
     * @return array{kind: string, severity: string, title: string, details: array<string, array{0: string, 1: string}>, notes: array<string>}
     */
    private static function issue(AnalysisIssue $issue): array
    {
        $details = [];
        foreach ($issue->details as $detail) {
            self::assertInstanceOf(IssueDetail::class, $detail);
            $details[$detail->label] = [$detail->value, $detail->kind];
        }

        return [
            'kind' => $issue->kind,
            'severity' => $issue->severity->value,
            'title' => $issue->title,
            'details' => $details,
            'notes' => $issue->notes,
        ];
    }
}
