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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Routing;

use PHPRegex\Symfony\Routing\RouteConflictAnalyzer;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes the analysis could not compare are kept in its reports: the
 * two routes of a pair with no verdict, and the earlier routes a route was
 * not compared with. The framework's own matcher says which route each
 * request reaches.
 */
final class RoutesNotComparedTest extends TestCase
{
    /**
     * A conditional is outside what the solver reads. The router compiles
     * it.
     */
    private const NOT_READ = '(?(?=b)b[a-z]*|[a-z]+)';

    /**
     * Each pair left without a verdict says why.
     *
     * @param array<string, Route>                              $routes the earlier route, then the later one
     * @param list<array{0: string, 1: string, 2: string|null}> $probes method, path, and the route that answers over http, a redirect included; null when none does
     * @param non-empty-string                                  $reason
     */
    #[Test]
    #[DataProvider('providePairsLeftWithoutAVerdict')]
    public function test_a_pair_left_without_a_verdict_is_kept_with_its_reason(array $routes, array $probes, string $reason): void
    {
        $collection = self::collection($routes);
        foreach ($probes as [$method, $path, $reached]) {
            $this->assertSame($reached, FrameworkMatcher::reached($collection, $method, $path), $method.' '.$path);
        }

        $report = (new RouteConflictAnalyzer(Regex::create()))->analyze($collection, true);

        $this->assertSame([], $report->conflicts);
        $this->assertSame(1, $report->stats['skipped_pairs']);
        $this->assertSame([array_keys($routes)], array_map(static fn (array $pair): array => [$pair['route']['name'], $pair['conflict']['name']], $report->skippedPairs));
        $this->assertStringStartsWith($reason, $report->skippedPairs[0]['reason']);
    }

    /**
     * @return iterable<string, array{routes: array<string, Route>, probes: list<array{0: string, 1: string, 2: string|null}>, reason: non-empty-string}>
     */
    public static function providePairsLeftWithoutAVerdict(): iterable
    {
        // The earlier route stops the request: some releases redirect it to
        // that route, some answer 404.
        $https = FrameworkMatcher::redirectsTheSlashPastARouteOnAnotherScheme() ? 'https' : null;

        yield 'a requirement the solver does not read' => [
            'routes' => ['words' => new Route('/x/{a}', requirements: ['a' => self::NOT_READ]), 'letters' => new Route('/x/{b}', requirements: ['b' => '[a-z]+'])],
            'probes' => [['GET', '/x/a', 'words'], ['GET', '/x/b', 'words']],
            'reason' => 'Conditional groups ',
        ];
        yield 'a redirect on the slash the last variable may take' => [
            'routes' => ['https' => new Route('/files/{path<.+?>}', methods: ['GET'], schemes: ['https']), 'http' => new Route('/files/{name}/', methods: ['GET'], schemes: ['http'])],
            'probes' => [['GET', '/files/a/', $https]],
            'reason' => 'The router redirects the paths of the earlier route for their trailing slash, ',
        ];
        yield 'a redirect of some of the shared paths' => [
            'routes' => ['https' => new Route('/files/{name}/', methods: ['GET'], schemes: ['https']), 'http' => new Route('/files/{p<[^b]/|.+?>}', methods: ['GET'], schemes: ['http'])],
            'probes' => [['GET', '/files/a', 'http'], ['GET', '/files/b', $https]],
            'reason' => 'The router redirects some paths of the later route for their trailing slash, ',
        ];
        // The narrower route first is a carve-out, but it takes from the later
        // one the paths it redirects: which ones is past a limit.
        yield 'a limit is reached on the paths a carve-out redirects' => [
            'routes' => ['narrow' => new Route('/p/{x}/e', requirements: ['x' => '[ab]*a[ab]{14}'], methods: ['GET']), 'any' => new Route('/p/{y}', requirements: ['y' => '.+'], methods: ['GET'])],
            'probes' => [['GET', '/p/'.str_repeat('a', 15).'/e', 'narrow'], ['GET', '/p/'.str_repeat('a', 15).'/e/', 'narrow'], ['GET', '/p/a', 'any']],
            'reason' => 'DFA state limit exceeded (10000).',
        ];
        yield 'a shared path the router passes on' => [
            'routes' => ['file' => new Route('/files/{p<a|a/>}', methods: ['POST']), 'folder' => new Route('/files/{q<a>}/', methods: ['POST'])],
            'probes' => [['POST', '/files/a/', 'folder'], ['POST', '/files/a', 'file']],
            'reason' => 'The router passes on the path both routes match for its trailing slash, ',
        ];
    }

    /**
     * Two hosts that part on letter case alone are one host, which the
     * router may give to the later route first. Where the two routes share
     * a path, which one takes it is not settled; where they share none,
     * nothing is left to say.
     *
     * @param array{0: string, 1: string} $requirements of the earlier and the later route
     * @param list<list<string>>          $pairs
     */
    #[Test]
    #[DataProvider('provideRoutesTheRouterMaySwap')]
    public function test_two_routes_the_router_may_swap_are_kept_where_they_share_a_path(array $requirements, string $path, string $reached, array $pairs): void
    {
        $collection = self::collection([
            'first' => new Route('/other', host: '{sub}.a.com'),
            'earlier' => new Route('/p/{x}', requirements: ['x' => $requirements[0]], host: 'A.COM'),
            'later' => new Route('/p/{y}', requirements: ['y' => $requirements[1]], host: 'a.com'),
        ]);
        $this->assertSame($reached, FrameworkMatcher::reached($collection, 'GET', $path, 'http', 'a.com'));

        $analyzer = new RouteConflictAnalyzer(Regex::create());
        $report = $analyzer->analyze($collection, true);

        $this->assertSame([], $report->conflicts);
        $this->assertSame(1, $report->stats['skipped_pairs']);
        $this->assertSame($pairs, array_map(static fn (array $pair): array => [$pair['route']['name'], $pair['conflict']['name']], $report->skippedPairs));
        foreach ($report->skippedPairs as $pair) {
            $this->assertSame('The router sorts the routes by their host, and may try the later route first.', $pair['reason']);
        }

        $rows = array_column($analyzer->analyzeReachability($collection)->routes, null, 'name');
        $this->assertSame(array_column($pairs, 0), array_column($rows['later']['notCompared'], 'name'));
        $this->assertSame(array_column($pairs, 1), array_column($rows['earlier']['notCompared'], 'name'));
    }

    /**
     * @return iterable<string, array{requirements: array{0: string, 1: string}, path: string, reached: string, pairs: list<list<string>>}>
     */
    public static function provideRoutesTheRouterMaySwap(): iterable
    {
        yield 'some paths shared' => ['requirements' => ['\d+|a', '[a-z]+'], 'path' => '/p/a', 'reached' => 'later', 'pairs' => [['earlier', 'later']]];
        yield 'a path not read' => ['requirements' => [self::NOT_READ, '[a-z]+'], 'path' => '/p/b', 'reached' => 'later', 'pairs' => [['earlier', 'later']]];
        yield 'no path shared' => ['requirements' => ['\d+', '[a-z]+'], 'path' => '/p/a', 'reached' => 'later', 'pairs' => []];
    }

    /**
     * The router tries the routes on "a.com" beside "other", which is on it
     * too, before one on "A.com" declared between them: each of the two
     * names the other, unless the other can take none of its requests,
     * tried first.
     *
     * @param array<string, Route>                                                    $routes      declared after "other"
     * @param list<array{0: string, 1: string, 2: string, 3: string, 4: string|null}> $probes      method, scheme, host, path, and the route they reach, null when none
     * @param array<string, list<string>>                                             $notCompared the routes each one names
     * @param list<string>                                                            $listed      the routes the report says are not settled
     * @param list<list<string>>                                                      $pairs       the pairs left without a verdict
     */
    #[Test]
    #[DataProvider('provideRoutesTriedInEitherOrder')]
    public function test_a_route_names_the_later_ones_the_router_may_try_first(array $routes, array $probes, array $notCompared, array $listed, array $pairs): void
    {
        $collection = self::collection(['other' => new Route('/other/{x}', host: 'a.com')] + $routes);
        foreach ($probes as [$method, $scheme, $host, $path, $reached]) {
            $this->assertSame($reached, FrameworkMatcher::reached($collection, $method, $path, $scheme, $host), $method.' '.$scheme.'://'.$host.$path);
        }

        $analyzer = new RouteConflictAnalyzer(Regex::create());
        $report = $analyzer->analyze($collection, true);
        $this->assertSame([], $report->conflicts);
        $this->assertSame($pairs, array_map(static fn (array $pair): array => [$pair['route']['name'], $pair['conflict']['name']], $report->skippedPairs));

        $reachability = $analyzer->analyzeReachability($collection);
        $rows = array_column($reachability->routes, 'notCompared', 'name');
        $this->assertSame(['other' => []] + $notCompared, array_map(static fn (array $named): array => array_column($named, 'name'), $rows));
        $this->assertSame($listed, array_column($reachability->notCompared(), 'name'));
    }

    /**
     * @return iterable<string, array{routes: array<string, Route>, probes: list<array{0: string, 1: string, 2: string, 3: string, 4: string|null}>, notCompared: array<string, list<string>>, listed: list<string>, pairs: list<list<string>>}>
     */
    public static function provideRoutesTriedInEitherOrder(): iterable
    {
        $redirected = FrameworkMatcher::redirectsTheSlashPastARouteOnAnotherScheme() ? 'later' : null;

        yield 'two later ones take every request' => [
            'routes' => [
                'earlier' => new Route('/p/{x<[ab]>}', host: 'A.com'),
                'one' => new Route('/p/{x<[ac]>}', host: 'a.com'),
                'two' => new Route('/p/{x<[bd]>}', host: 'a.com'),
            ],
            'probes' => [['GET', 'http', 'a.com', '/p/a', 'one'], ['GET', 'http', 'a.com', '/p/b', 'two']],
            'notCompared' => ['earlier' => ['one', 'two'], 'one' => ['earlier'], 'two' => ['earlier']],
            'listed' => ['earlier'],
            'pairs' => [['earlier', 'one'], ['earlier', 'two']],
        ];
        yield 'no host is one of both' => [
            'routes' => ['earlier' => new Route('/p/{x}', host: 'bA.com'), 'later' => new Route('/p/{x}', host: 'ca.com')],
            'probes' => [['GET', 'http', 'ba.com', '/p/a', 'earlier'], ['GET', 'http', 'ca.com', '/p/a', 'later']],
            'notCompared' => ['earlier' => [], 'later' => []],
            'listed' => [],
            'pairs' => [],
        ];
        // No example is drawn on such a host: the matcher settles neither.
        yield 'a host is not read' => [
            'routes' => ['earlier' => new Route('/p/{x<[ab]>}', host: '{a}.{b}.A.com'), 'later' => new Route('/p/{x<[ab]>}', host: '{a}.{b}.a.com')],
            'probes' => [['GET', 'http', 'x.y.a.com', '/p/a', 'later'], ['GET', 'http', 'x.y.a.com', '/p/b', 'later']],
            'notCompared' => ['earlier' => ['later'], 'later' => ['earlier']],
            'listed' => ['earlier', 'later'],
            'pairs' => [['earlier', 'later']],
        ];
        yield 'no method is one of both' => [
            'routes' => ['earlier' => new Route('/p/{x}', host: 'A.com', methods: ['POST']), 'later' => new Route('/p/{x}', host: 'a.com', methods: ['GET'])],
            'probes' => [['POST', 'http', 'a.com', '/p/a', 'earlier'], ['GET', 'http', 'a.com', '/p/a', 'later']],
            'notCompared' => ['earlier' => [], 'later' => []],
            'listed' => [],
            'pairs' => [],
        ];
        yield 'no scheme is one of both, for a method that is not redirected' => [
            'routes' => ['earlier' => new Route('/p/{x}', host: 'A.com', schemes: ['https'], methods: ['POST']), 'later' => new Route('/p/{x}', host: 'a.com', schemes: ['http'], methods: ['POST'])],
            'probes' => [['POST', 'https', 'a.com', '/p/a', 'earlier'], ['POST', 'http', 'a.com', '/p/a', 'later']],
            'notCompared' => ['earlier' => [], 'later' => []],
            'listed' => [],
            'pairs' => [],
        ];
        yield 'no scheme is one of both, and each redirects the other' => [
            'routes' => ['earlier' => new Route('/p/{x}/', host: 'A.com', schemes: ['https'], methods: ['GET']), 'later' => new Route('/p/{x}', host: 'a.com', schemes: ['http'], methods: ['GET'])],
            'probes' => [['GET', 'https', 'a.com', '/p/a/', $redirected], ['GET', 'https', 'a.com', '/p/a', $redirected]],
            'notCompared' => ['earlier' => ['later'], 'later' => ['earlier']],
            'listed' => ['earlier'],
            'pairs' => [['earlier', 'later']],
        ];
        // The router redirects for a route that takes GET alone: "earlier"
        // redirects nothing, and "later" every request of it.
        yield 'no scheme is one of both, and the later one redirects the earlier' => [
            'routes' => ['earlier' => new Route('/p/{x}/', host: 'A.com', schemes: ['https'], methods: ['HEAD']), 'later' => new Route('/p/{x}', host: 'a.com', schemes: ['http'], methods: ['GET'])],
            'probes' => [['HEAD', 'https', 'a.com', '/p/a/', 'later'], ['HEAD', 'https', 'a.com', '/p/a', 'later'], ['GET', 'http', 'a.com', '/p/a', 'later']],
            'notCompared' => ['earlier' => ['later'], 'later' => []],
            'listed' => ['earlier'],
            'pairs' => [['earlier', 'later']],
        ];
        yield 'the earlier one has a condition' => [
            'routes' => ['earlier' => new Route('/p/{x<a>}', host: 'A.com', condition: 'true'), 'later' => new Route('/p/{x<a>}', host: 'a.com')],
            'probes' => [['GET', 'http', 'a.com', '/p/a', 'later']],
            'notCompared' => ['earlier' => ['later'], 'later' => []],
            'listed' => ['earlier'],
            'pairs' => [['earlier', 'later']],
        ];
        yield 'the later one has a condition' => [
            'routes' => ['earlier' => new Route('/p/{x<a>}', host: 'A.com'), 'later' => new Route('/p/{x<a>}', host: 'a.com', condition: 'false')],
            'probes' => [['GET', 'http', 'a.com', '/p/a', 'earlier']],
            'notCompared' => ['earlier' => [], 'later' => ['earlier']],
            'listed' => [],
            'pairs' => [['earlier', 'later']],
        ];
    }

    /**
     * The two hosts share some names, and neither holds the other's. The
     * solver tells the first and reaches a limit on the second: the overlap
     * says that the hosts were not read, as it does where the solver reads
     * neither. Two hosts it compares leave no such note.
     *
     * @param list<string> $notes
     */
    #[Test]
    #[DataProvider('provideHostsALimitIsReachedOn')]
    public function test_an_overlap_on_hosts_a_limit_is_reached_on_says_they_were_not_read(string $earlier, string $later, string $shared, string $own, array $notes): void
    {
        $collection = self::collection([
            'earlier' => new Route('/p', requirements: ['sub' => $earlier], host: '{sub}.example.com'),
            'later' => new Route('/p', requirements: ['sub' => $later], host: '{sub}.example.com'),
        ]);
        $this->assertSame(['earlier', 'later'], [
            FrameworkMatcher::reached($collection, 'GET', '/p', 'http', $shared.'.example.com'),
            FrameworkMatcher::reached($collection, 'GET', '/p', 'http', $own.'.example.com'),
        ]);

        $report = (new RouteConflictAnalyzer(Regex::create()))->analyze($collection, true);

        $this->assertSame([['overlap', $notes]], array_map(static fn (array $conflict): array => [$conflict['type'], $conflict['notes']], $report->conflicts));
        $this->assertSame([], $report->skippedPairs, 'The paths decided the pair.');
    }

    /**
     * @return iterable<string, array{earlier: string, later: string, shared: string, own: string, notes: list<string>}>
     */
    public static function provideHostsALimitIsReachedOn(): iterable
    {
        yield 'a limit is reached' => [
            'earlier' => '[ab]*a[ab]{15}', 'later' => '[ab]*a[ab]{14}', 'shared' => str_repeat('a', 16), 'own' => str_repeat('a', 15),
            'notes' => ['Host requirements were not evaluated.', 'The earlier route wins every path both routes match.'],
        ];
        yield 'no limit is reached' => [
            'earlier' => '[ab]*a[ab]{2}', 'later' => '[ab]*a[ab]', 'shared' => 'aaa', 'own' => 'aa',
            'notes' => ['The earlier route wins every path both routes match.'],
        ];
    }

    /**
     * A route is not called reachable, with nothing else said, while an
     * earlier one it may lose its requests to was not compared with it: the
     * row names each one. The matcher settles it where it serves the route
     * a request, and the report then leaves the route out.
     *
     * @param non-empty-array<string, Route>               $routes      the last one is read
     * @param list<array{0: string, 1: string, 2: string}> $probes      host, path, and the route it reaches
     * @param list<string>                                 $notCompared the earlier routes the row names
     * @param list<string>                                 $listed      the routes the report says are not settled
     */
    #[Test]
    #[DataProvider('provideRoutesWithAnEarlierOneNotCompared')]
    public function test_a_route_names_the_earlier_ones_it_was_not_compared_with(array $routes, array $probes, ?bool $reachable, bool $served, array $notCompared, array $listed): void
    {
        $collection = self::collection($routes);
        foreach ($probes as [$host, $path, $reached]) {
            $this->assertSame($reached, FrameworkMatcher::reached($collection, 'GET', $path, 'http', $host), $host.$path);
        }

        $report = (new RouteConflictAnalyzer(Regex::create()))->analyzeReachability($collection);
        $rows = array_column($report->routes, null, 'name');
        $row = $rows[array_key_last($routes)];

        $this->assertSame($reachable, $row['reachable']);
        $this->assertSame($served, null !== $row['example']);
        if (null !== $row['example']) {
            $this->assertTrue(FrameworkMatcher::serves($collection, $row['name'], $row['example']));
        }
        $this->assertSame($notCompared, array_column($row['notCompared'], 'name'));
        $this->assertSame($listed, array_column($report->notCompared(), 'name'));
        $this->assertSame([], $rows[array_key_first($routes)]['notCompared'], 'No route is before the first.');
    }

    /**
     * A route after 104 others it is not compared with names the first
     * hundred of them, so that the report does not grow with the pairs.
     */
    #[Test]
    public function test_a_route_names_the_first_hundred_it_was_not_compared_with(): void
    {
        $routes = [];
        for ($number = 1; $number <= 105; $number++) {
            $routes['words'.$number] = new Route('/x/{a}', requirements: ['a' => \sprintf('(?(?=b)b[a-z]*|[a-z]{%d,})', $number)]);
        }
        $collection = self::collection($routes);
        $this->assertSame('words1', FrameworkMatcher::reached($collection, 'GET', '/x/'.str_repeat('a', 105), 'http', 'localhost'));

        $rows = array_column((new RouteConflictAnalyzer(Regex::create()))->analyzeReachability($collection)->routes, 'notCompared', 'name');

        $this->assertCount(99, $rows['words100']);
        $this->assertCount(100, $rows['words105']);
        $this->assertSame(['words1', 'words100'], [$rows['words105'][0]['name'], $rows['words105'][99]['name']]);
    }

    /**
     * The entry of a route is one, whatever the number of the later ones
     * that name it: 300 routes name 24,950 earlier ones, and a copy of the
     * entry for each takes nine megabytes.
     */
    #[Test]
    public function test_the_routes_a_report_names_are_held_once_each(): void
    {
        $routes = [];
        for ($number = 1; $number <= 300; $number++) {
            $routes['words'.$number] = new Route('/x/{a}', requirements: ['a' => self::NOT_READ]);
        }
        $collection = self::collection($routes);
        $this->assertSame('words1', FrameworkMatcher::reached($collection, 'GET', '/x/b', 'http', 'localhost'));
        $analyzer = new RouteConflictAnalyzer(Regex::create());
        $analyzer->analyzeReachability(self::collection(\array_slice($routes, 0, 3)));

        gc_collect_cycles();
        $before = memory_get_usage();
        $report = $analyzer->analyzeReachability($collection);
        gc_collect_cycles();
        $held = memory_get_usage() - $before;

        $this->assertSame(24_950, array_sum(array_map(static fn (array $route): int => \count($route['notCompared']), $report->routes)));
        $this->assertLessThan(4_000_000, $held);
    }

    /**
     * @return iterable<string, array{routes: non-empty-array<string, Route>, probes: list<array{0: string, 1: string, 2: string}>, reachable: bool|null, served: bool, notCompared: list<string>, listed: list<string>}>
     */
    public static function provideRoutesWithAnEarlierOneNotCompared(): iterable
    {
        yield 'the earlier one takes every request' => [
            'routes' => ['words' => new Route('/x/{a}', requirements: ['a' => self::NOT_READ]), 'letters' => new Route('/x/{b}', requirements: ['b' => '[a-z]+'])],
            'probes' => [['localhost', '/x/a', 'words'], ['localhost', '/x/b', 'words']],
            'reachable' => true, 'served' => false, 'notCompared' => ['words'], 'listed' => ['letters'],
        ];
        yield 'the matcher serves it a request' => [
            'routes' => ['words' => new Route('/x/{a}', requirements: ['a' => self::NOT_READ]), 'any' => new Route('/x/{b}')],
            'probes' => [['localhost', '/x/a', 'words'], ['localhost', '/x/1', 'any']],
            'reachable' => true, 'served' => true, 'notCompared' => ['words'], 'listed' => [],
        ];
        yield 'it is not read itself' => [
            'routes' => ['letters' => new Route('/x/{b}', requirements: ['b' => '[a-z]+']), 'words' => new Route('/x/{a}', requirements: ['a' => self::NOT_READ])],
            'probes' => [['localhost', '/x/a', 'letters'], ['localhost', '/x/b', 'letters']],
            'reachable' => null, 'served' => false, 'notCompared' => ['letters'], 'listed' => ['words'],
        ];
        // "digits" takes the digits on this host, and "letters" the rest:
        // no request reaches "both". The host with two variables is one the
        // solver gives up on.
        yield 'one of the two that take every request is on a host not read' => [
            'routes' => [
                'digits' => new Route('/n/{x}', requirements: ['x' => '\d+'], host: '{a}.{sub}.example.com'),
                'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
                'both' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+'], host: 'www.x.example.com'),
            ],
            'probes' => [['www.x.example.com', '/n/1', 'digits'], ['www.x.example.com', '/n/a', 'letters']],
            'reachable' => true, 'served' => false, 'notCompared' => ['digits'], 'listed' => ['both'],
        ];
        // Read at once, the first two take more states than the solver
        // allows itself.
        yield 'a limit is reached on two routes that take every request together' => [
            'routes' => [
                'one' => new Route('/{x}', requirements: ['x' => '[abcd]*[ac][abcd]{6}']),
                'two' => new Route('/{x}', requirements: ['x' => '[abcd]*[ab][abcd]{6}']),
                'three' => new Route('/{x}', requirements: ['x' => '[abcd]*[abc][abcd]{6}']),
            ],
            'probes' => [['localhost', '/caaaaaa', 'one'], ['localhost', '/baaaaaa', 'two'], ['localhost', '/aaaaaaa', 'one']],
            'reachable' => null, 'served' => false, 'notCompared' => ['one', 'two'], 'listed' => ['three'],
        ];
        yield 'the earlier one is read as UTF-8' => [
            'routes' => ['utf8' => new Route('/{x}', requirements: ['x' => '[a-z]+'], options: ['utf8' => true]), 'bytes' => new Route('/{x}', requirements: ['x' => '[a-z]+'])],
            'probes' => [['localhost', '/a', 'utf8'], ['localhost', '/zz', 'utf8']],
            'reachable' => true, 'served' => false, 'notCompared' => ['utf8'], 'listed' => ['bytes'],
        ];
        yield 'the earlier one shares no path' => [
            'routes' => ['words' => new Route('/x/{a}/w', requirements: ['a' => self::NOT_READ]), 'letters' => new Route('/x/{b}', requirements: ['b' => '[a-z]+'])],
            'probes' => [['localhost', '/x/a/w', 'words'], ['localhost', '/x/a', 'letters']],
            'reachable' => true, 'served' => true, 'notCompared' => ['words'], 'listed' => [],
        ];
        yield 'every route is read' => [
            'routes' => ['digits' => new Route('/n/{x}', requirements: ['x' => '\d+']), 'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']), 'both' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+'])],
            'probes' => [['localhost', '/n/1', 'digits'], ['localhost', '/n/a', 'letters']],
            'reachable' => false, 'served' => false, 'notCompared' => [], 'listed' => [],
        ];
    }

    /**
     * The router stops a GET or HEAD request on a path that differs by its
     * trailing slash from one of an earlier route for GET, whatever the
     * scheme: a route on "https" loses "/p/a/" to one on "http" for "/p/a".
     * It is named with an earlier route the solver gives up on, or on a host
     * the analysis cannot read, that may stop its requests so, and not with
     * one that stops none.
     *
     * @param array{0: Route, 1: Route}                                        $routes the one not read, then the other
     * @param list<array{0: string, 1: string, 2: string, 3: string, 4: bool}> $probes method, scheme, host, path, and whether the second route is served
     * @param bool                                                             $named  whether the second route names the first
     * @param bool                                                             $listed whether the report says it is not settled
     */
    #[Test]
    #[DataProvider('provideEarlierRoutesNotReadOnAnotherScheme')]
    public function test_an_earlier_route_not_read_may_stop_a_request_on_another_scheme(array $routes, array $probes, bool $named, bool $listed): void
    {
        $collection = self::collection(['unread' => $routes[0], 'other' => $routes[1]]);
        foreach ($probes as [$method, $scheme, $host, $path, $served]) {
            $this->assertSame($served, FrameworkMatcher::serves($collection, 'other', ['method' => $method, 'scheme' => $scheme, 'host' => $host, 'path' => $path]), $method.' '.$scheme.'://'.$host.$path);
        }

        $report = (new RouteConflictAnalyzer(Regex::create()))->analyzeReachability($collection);
        $row = array_column($report->routes, null, 'name')['other'];

        $this->assertTrue($row['reachable']);
        $this->assertSame(!$listed, null !== $row['example']);
        $this->assertSame($named ? ['unread'] : [], array_column($row['notCompared'], 'name'));
        $this->assertSame($listed ? ['other'] : [], array_column($report->notCompared(), 'name'));
    }

    /**
     * @return iterable<string, array{routes: array{0: Route, 1: Route}, probes: list<array{0: string, 1: string, 2: string, 3: string, 4: bool}>, named: bool, listed: bool}>
     */
    public static function provideEarlierRoutesNotReadOnAnotherScheme(): iterable
    {
        $words = static fn (string $path, string $scheme, array $methods = []): Route => new Route($path, requirements: ['x' => self::NOT_READ], schemes: [$scheme], methods: $methods);
        $a = static fn (string $path, string $method = 'GET'): Route => new Route($path, schemes: ['https'], methods: [$method]);
        $refused = static fn (string $method, string $path): array => [$method, 'https', 'localhost', $path, false];

        yield 'on the same scheme' => [
            'routes' => [$words('/p/{x}', 'https'), $a('/p/a/')],
            'probes' => [$refused('GET', '/p/a/'), $refused('HEAD', '/p/a/')], 'named' => true, 'listed' => true,
        ];
        yield 'for the slash the other one ends on' => [
            'routes' => [$words('/p/{x}', 'http'), $a('/p/a/')],
            'probes' => [$refused('GET', '/p/a/'), $refused('HEAD', '/p/a/')], 'named' => true, 'listed' => true,
        ];
        yield 'for the slash the other one lacks' => [
            'routes' => [$words('/p/{x}/', 'http'), $a('/p/a')],
            'probes' => [$refused('GET', '/p/a'), $refused('HEAD', '/p/a')], 'named' => true, 'listed' => true,
        ];
        yield 'for HEAD alone' => [
            'routes' => [$words('/p/{x}', 'http', ['GET']), $a('/p/a/', 'HEAD')],
            'probes' => [$refused('HEAD', '/p/a/')], 'named' => true, 'listed' => true,
        ];
        yield 'and leaves the other one a path' => [
            'routes' => [$words('/p/{x}', 'http'), new Route('/p/{y}/', requirements: ['y' => '[a-z0-9]+'], schemes: ['https'])],
            'probes' => [$refused('GET', '/p/a/'), ['GET', 'https', 'localhost', '/p/1/', true]], 'named' => true, 'listed' => false,
        ];
        yield 'no redirect of a method other than GET and HEAD' => [
            'routes' => [$words('/p/{x}', 'http'), $a('/p/a/', 'POST')],
            'probes' => [['POST', 'https', 'localhost', '/p/a/', true]], 'named' => false, 'listed' => false,
        ];
        yield 'no redirect to a route that does not take GET' => [
            'routes' => [$words('/p/{x}', 'http', ['HEAD']), $a('/p/a/', 'HEAD')],
            'probes' => [['HEAD', 'https', 'localhost', '/p/a/', true]], 'named' => false, 'listed' => false,
        ];

        // The router compiles two variables in a host into two possessive
        // repeats the solver refuses; it reads the path.
        $unreadHost = static fn (Route $route): Route => $route->setHost('{a}.{b}.example.com');
        $onHost = static fn (Route $route): Route => $route->setHost('www.x.example.com');
        yield 'a host the solver gives up on, and a value that may end on the slash' => [
            'routes' => [$unreadHost(new Route('/p/{x<a|a/>}', schemes: ['http'])), $onHost($a('/p/a/'))],
            'probes' => [['GET', 'https', 'www.x.example.com', '/p/a/', false], ['HEAD', 'https', 'www.x.example.com', '/p/a/', false]], 'named' => true, 'listed' => true,
        ];
        yield 'a host the solver gives up on, on another path' => [
            'routes' => [$unreadHost(new Route('/p/{x<b|b/>}', schemes: ['http'])), $onHost($a('/p/a/'))],
            'probes' => [['GET', 'https', 'www.x.example.com', '/p/a/', true]], 'named' => false, 'listed' => false,
        ];

        // A route class of the application compiles the host under a flag
        // the analysis does not read.
        $otherFlags = static fn (string $path, string $regex, string $scheme): Route => (new CompiledAsRoute($path, new CompiledRoute($path, $regex, [], [], '{^ example \.com $}sDix')))->setHost('example.com')->setSchemes([$scheme]);
        yield 'a host under a flag that is not read' => [
            'routes' => [$otherFlags('/p/a', '{^/p/a$}sD', 'https'), $a('/p/a')->setHost('example.com')],
            'probes' => [['GET', 'https', 'example.com', '/p/a', false], ['HEAD', 'https', 'example.com', '/p/a', false]], 'named' => true, 'listed' => true,
        ];
        yield 'a host under a flag that is not read, on another scheme' => [
            'routes' => [$otherFlags('/p/a', '{^/p/a$}sD', 'http'), $a('/p/a/')->setHost('example.com')],
            'probes' => [['GET', 'https', 'example.com', '/p/a/', false], ['HEAD', 'https', 'example.com', '/p/a/', false]], 'named' => true, 'listed' => true,
        ];
        yield 'a host under a flag that is not read, for no method' => [
            'routes' => [$otherFlags('/p/a', '{^/p/a$}sD', 'https')->setMethods(['']), $a('/p/a')->setHost('example.com')],
            'probes' => [['GET', 'https', 'example.com', '/p/a', true], ['HEAD', 'https', 'example.com', '/p/a', true]], 'named' => false, 'listed' => false,
        ];
        yield 'a host under a flag that is not read, on another path' => [
            'routes' => [$otherFlags('/p/b', '{^/p/b$}sD', 'https'), $a('/p/a')->setHost('example.com')],
            'probes' => [['GET', 'https', 'example.com', '/p/a', true]], 'named' => false, 'listed' => false,
        ];
    }

    /**
     * An earlier route ending on a variable that may take the slash is read
     * as redirecting on its own schemes alone, where it may redirect on any,
     * and one with a slash after such a variable, or after one that may be
     * empty, as taking its paths that end on one slash more than the value.
     * A later route it may stop names it, unless the earlier one takes its
     * every request for certain.
     *
     * @param array{0: Route, 1: Route}                             $routes    both are read
     * @param list<array{0: string, 1: string, 2: string, 3: bool}> $probes    method, scheme, path, and whether the second route is served
     * @param bool                                                  $reachable whether the second route keeps a request, as far as the analysis reads
     * @param bool                                                  $named     whether the second route names the first
     * @param bool                                                  $listed    whether the report says it is not settled
     */
    #[Test]
    #[DataProvider('provideEarlierRoutesThatMayStopMore')]
    public function test_an_earlier_route_read_may_stop_more_than_it_takes_for_certain(array $routes, array $probes, bool $reachable, bool $named, bool $listed): void
    {
        $collection = self::collection(['read' => $routes[0], 'other' => $routes[1]]);
        foreach ($probes as [$method, $scheme, $path, $served]) {
            $this->assertSame($served, FrameworkMatcher::serves($collection, 'other', ['method' => $method, 'scheme' => $scheme, 'host' => 'localhost', 'path' => $path]), $method.' '.$scheme.' '.$path);
        }

        $report = (new RouteConflictAnalyzer(Regex::create()))->analyzeReachability($collection);
        $rows = array_column($report->routes, null, 'name');

        $this->assertNull($rows['read']['refused']);
        $this->assertNull($rows['other']['refused']);
        $this->assertSame($reachable, $rows['other']['reachable']);
        $this->assertSame($reachable && !$listed, null !== $rows['other']['example']);
        $this->assertSame($named ? ['read'] : [], array_column($rows['other']['notCompared'], 'name'));
        $this->assertSame($listed ? ['other'] : [], array_column($report->notCompared(), 'name'));
    }

    /**
     * @return iterable<string, array{routes: array{0: Route, 1: Route}, probes: list<array{0: string, 1: string, 2: string, 3: bool}>, reachable: bool, named: bool, listed: bool}>
     */
    public static function provideEarlierRoutesThatMayStopMore(): iterable
    {
        $value = static fn (string $requirement): Route => new Route('/p/{x}', requirements: ['x' => $requirement], schemes: ['http']);
        $a = static fn (array $schemes, string $method = 'GET'): Route => new Route('/p/a/', schemes: $schemes, methods: [$method]);
        $refused = static fn (string $method, string $scheme = 'https'): array => [$method, $scheme, '/p/a/', false];

        yield 'a value that may end on the slash' => [
            'routes' => [$value('a|a/'), $a(['https'])],
            'probes' => [$refused('GET'), $refused('HEAD')], 'reachable' => true, 'named' => true, 'listed' => true,
        ];
        yield 'a value that takes any character, the fewest first' => [
            'routes' => [$value('.+?'), $a(['https'])],
            'probes' => [$refused('GET'), $refused('HEAD')], 'reachable' => true, 'named' => true, 'listed' => true,
        ];
        yield 'and takes the other one on its own scheme' => [
            'routes' => [$value('a|a/'), $a(['http', 'https'])],
            'probes' => [$refused('GET'), $refused('HEAD'), $refused('GET', 'http'), $refused('HEAD', 'http')], 'reachable' => true, 'named' => true, 'listed' => true,
        ];
        yield 'and leaves the other one a path' => [
            'routes' => [$value('a|a/'), new Route('/p/{y}/', requirements: ['y' => 'a|b'], schemes: ['https'])],
            'probes' => [$refused('GET'), ['GET', 'https', '/p/b/', true]], 'reachable' => true, 'named' => true, 'listed' => false,
        ];
        yield 'a value that never ends on the slash' => [
            'routes' => [$value('a|b'), $a(['https'])],
            'probes' => [$refused('GET'), $refused('HEAD')], 'reachable' => false, 'named' => false, 'listed' => false,
        ];
        yield 'no redirect of a method other than GET and HEAD' => [
            'routes' => [$value('a|a/'), $a(['https'], 'POST')],
            'probes' => [['POST', 'https', '/p/a/', true]], 'reachable' => true, 'named' => false, 'listed' => false,
        ];

        // The router makes the slash after the last variable optional: it
        // takes "/p/a/" as is where the value takes the slash itself.
        $slash = static fn (string $requirement): Route => new Route('/p/{x}/', requirements: ['x' => $requirement]);
        yield 'a slash after a value that takes one' => [
            'routes' => [$slash('a/'), $a(['https'], 'POST')],
            'probes' => [$refused('POST')], 'reachable' => true, 'named' => true, 'listed' => true,
        ];
        yield 'a slash after a value that may be empty' => [
            'routes' => [$slash('a?'), new Route('/p/', methods: ['POST'])],
            'probes' => [['POST', 'https', '/p/', false], ['POST', 'http', '/p/', false]], 'reachable' => true, 'named' => true, 'listed' => true,
        ];
        yield 'a slash after a value that is never empty' => [
            'routes' => [$slash('a'), new Route('/p/', methods: ['POST'])],
            'probes' => [['POST', 'https', '/p/', true]], 'reachable' => true, 'named' => false, 'listed' => false,
        ];
    }

    /**
     * @param array<string, Route> $routes
     */
    private static function collection(array $routes): RouteCollection
    {
        $collection = new RouteCollection();
        foreach ($routes as $name => $route) {
            $collection->add($name, $route);
        }

        return $collection;
    }
}
