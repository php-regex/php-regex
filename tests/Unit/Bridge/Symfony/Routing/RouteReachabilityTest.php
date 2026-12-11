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
use PHPRegex\Symfony\Routing\RouteReachabilityReport;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The requests each route keeps once the routes the matcher tries before
 * it have taken theirs, read on the method, the scheme, the host and the
 * path at once, and checked against the framework's own matcher.
 *
 * @phpstan-import-type RouteReach from RouteReachabilityReport
 */
final class RouteReachabilityTest extends TestCase
{
    #[Test]
    public function test_two_routes_shadow_a_third_on_its_requirements(): void
    {
        $routes = self::collection([
            'digits' => new Route('/n/{x}', requirements: ['x' => '\d+']),
            'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
            'either' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);
        $either = self::route($report->routes, 'either');

        $this->assertFalse($either['reachable']);
        $this->assertTrue($either['cumulative']);
        $this->assertSame(['digits', 'letters'], array_column($either['takenBy'], 'name'));
        $this->assertSame(1, $report->stats['cumulative']);
        foreach (['/n/1', '/n/a', '/n/123', '/n/zz'] as $path) {
            $this->assertNotSame('either', FrameworkMatcher::reached($routes, 'GET', $path));
        }

        $this->assertSame([], self::analyzer()->analyze($routes, true)->conflicts, 'No pair alone tells it.');
    }

    #[Test]
    public function test_two_routes_shadow_a_third_on_its_methods(): void
    {
        $routes = self::collection([
            'show' => new Route('/c/{id}', methods: ['GET']),
            'update' => new Route('/c/{id}', methods: ['POST']),
            'both' => new Route('/c/{id}', methods: ['GET', 'POST']),
            'put' => new Route('/c/{id}', methods: ['GET', 'PUT']),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);

        $this->assertTrue(self::route($report->routes, 'both')['cumulative']);
        $put = self::route($report->routes, 'put');
        $this->assertTrue($put['reachable']);
        $this->assertNotNull($put['example']);
        $this->assertSame('PUT', $put['example']['method']);
        $this->assertSame('put', FrameworkMatcher::reached($routes, 'PUT', $put['example']['path']));
        foreach (['GET', 'POST', 'HEAD'] as $method) {
            $this->assertNotSame('both', FrameworkMatcher::reached($routes, $method, '/c/1'));
        }
    }

    #[Test]
    public function test_the_example_of_a_reachable_route_reaches_it(): void
    {
        $routes = self::collection([
            'digits' => new Route('/a/{x}', requirements: ['x' => '\d+']),
            'letters' => new Route('/a/{x}', requirements: ['x' => '[a-z]+']),
            'mixed' => new Route('/a/{x}', requirements: ['x' => '[a-z0-9]+']),
            'secure' => new Route('/s', schemes: ['https']),
            'plain' => new Route('/s', schemes: ['http']),
        ]);

        foreach (self::analyzer()->analyzeReachability($routes)->routes as $route) {
            $this->assertTrue($route['reachable'], $route['name']);
            $this->assertNotNull($route['example']);
            $example = $route['example'];
            $this->assertSame($route['name'], FrameworkMatcher::reached($routes, $example['method'], $example['path'], 'a' === $example['scheme'] ? 'http' : $example['scheme']), $route['name'].' takes '.json_encode($example));
        }
    }

    #[Test]
    public function test_a_route_the_redirect_and_a_route_shadow_together(): void
    {
        // "/b" redirects GET "/b/", and "/b/" for POST takes the rest.
        $routes = self::collection([
            'b' => new Route('/b'),
            'b_post' => new Route('/b/', methods: ['POST']),
            'b_slash' => new Route('/b/', methods: ['GET', 'POST']),
        ]);

        $both = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'b_slash');

        $this->assertFalse($both['reachable']);
        $this->assertSame(['b', 'b_post'], array_column($both['takenBy'], 'name'));
        foreach (['GET', 'POST', 'HEAD'] as $method) {
            $this->assertNotSame('b_slash', FrameworkMatcher::reached($routes, $method, '/b/'));
        }
    }

    /**
     * A route ending on a variable whose value may end on the slash takes
     * its path with one more slash too, the "/?" the dumper writes after
     * it: "/{p<admin/>}" keeps "/admin//" after a route that takes "/admin"
     * and redirects "/admin/".
     */
    #[Test]
    public function test_a_route_keeps_the_path_the_matcher_takes_with_one_more_slash(): void
    {
        $routes = self::collection([
            'admin' => new Route('/{x}', requirements: ['x' => 'admin'], methods: ['GET']),
            'slash' => new Route('/{p}', requirements: ['p' => 'admin/'], methods: ['GET']),
        ]);

        $this->assertSame('admin', FrameworkMatcher::reached($routes, 'GET', '/admin/'));
        $this->assertSame('slash', FrameworkMatcher::reached($routes, 'GET', '/admin//'));

        $report = self::analyzer()->analyzeReachability($routes);
        $slash = self::route($report->routes, 'slash');

        $this->assertTrue($slash['reachable']);
        $this->assertSame('/admin//', $slash['example']['path'] ?? null);
        $this->assertSame(['admin'], array_column($slash['takenBy'], 'name'));
        $this->assertSame([], $report->unreachable());
    }

    /**
     * Two routes that take the paths of a third together still leave it the
     * path the matcher takes with one more slash.
     */
    #[Test]
    public function test_two_routes_leave_a_third_the_path_the_matcher_takes_with_one_more_slash(): void
    {
        $routes = self::collection([
            'a' => new Route('/{x}', requirements: ['x' => 'a'], methods: ['GET']),
            'b' => new Route('/{x}', requirements: ['x' => 'b'], methods: ['GET']),
            'either' => new Route('/{p}', requirements: ['p' => 'a/|b/'], methods: ['GET']),
        ]);

        foreach (['/a/' => 'a', '/b/' => 'b', '/a//' => 'either', '/b//' => 'either'] as $path => $winner) {
            $this->assertSame($winner, FrameworkMatcher::reached($routes, 'GET', $path), $path);
        }

        $report = self::analyzer()->analyzeReachability($routes);
        $either = self::route($report->routes, 'either');

        $this->assertTrue($either['reachable']);
        $this->assertFalse($either['cumulative']);
        $this->assertSame('/a//', $either['example']['path'] ?? null);
        $this->assertSame(0, $report->stats['cumulative']);
    }

    /**
     * An earlier route that takes the path with one more slash too leaves
     * the later one nothing.
     */
    #[Test]
    public function test_a_route_loses_the_path_with_one_more_slash_to_a_route_that_takes_it(): void
    {
        $routes = self::collection([
            'both' => new Route('/{x}', requirements: ['x' => 'a|a/'], methods: ['GET']),
            'slash' => new Route('/{y}', requirements: ['y' => 'a/'], methods: ['GET']),
        ]);

        foreach (['/a', '/a/', '/a//'] as $path) {
            $this->assertSame('both', FrameworkMatcher::reached($routes, 'GET', $path), $path);
        }

        $slash = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'slash');

        $this->assertFalse($slash['reachable']);
        $this->assertSame(['both'], array_column($slash['takenBy'], 'name'));
    }

    /**
     * A route ending on a variable that may end on the slash reads a path
     * of its own ending on the slash for the slash when PCRE captured the
     * value without it: it redirects a GET or HEAD request, when it takes
     * GET, and passes any other on to the routes after it. A later route
     * keeps the requests it may pass on.
     *
     * @param array{0: string, 1: list<string>}                 $earlier path, methods
     * @param array{0: string, 1: list<string>}                 $later   path, methods
     * @param list<array{0: string, 1: string, 2: string|null}> $probes  method, path, and the route the request reaches
     */
    #[Test]
    #[DataProvider('provideRoutesReadingAPathForTheSlash')]
    public function test_a_route_keeps_the_requests_an_earlier_one_may_pass_on_for_the_slash(array $earlier, array $later, array $probes, bool $reachable): void
    {
        $routes = self::collection([
            'earlier' => new Route($earlier[0], methods: $earlier[1]),
            'later' => new Route($later[0], methods: $later[1]),
        ]);

        $reached = [];
        foreach ($probes as [$method, $path, $winner]) {
            $reached[] = FrameworkMatcher::reached($routes, $method, $path);
            $this->assertSame($winner, end($reached), $method.' '.$path);
        }
        $this->assertSame($reachable, \in_array('later', $reached, true));

        $route = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'later');

        $this->assertSame($reachable, $route['reachable']);
        if ($reachable) {
            $this->assertNotNull($route['example']);
            $this->assertTrue(FrameworkMatcher::serves($routes, 'later', $route['example']), 'later takes '.json_encode($route['example']));
        }
    }

    /**
     * @return iterable<string, array{earlier: array{0: string, 1: list<string>}, later: array{0: string, 1: list<string>}, probes: list<array{0: string, 1: string, 2: string|null}>, reachable: bool}>
     */
    public static function provideRoutesReadingAPathForTheSlash(): iterable
    {
        $trims = FrameworkMatcher::trimsEveryTrailingSlash();
        $readsTwoSlashes = FrameworkMatcher::readsTwoSlashesForTheSlash();

        yield 'a lazy catch-all for any method before a route for any method ending on a slash' => [
            'earlier' => ['/{x<.+?>}', []],
            'later' => ['/a/', []],
            'probes' => [['GET', '/a/', 'earlier'], ['HEAD', '/a/', 'earlier'], ['POST', '/a/', 'later']],
            'reachable' => true,
        ];
        // A greedy catch-all captures the trailing slash, and takes every
        // path it matches as is.
        yield 'a greedy catch-all for any method before a route for POST ending on a slash' => [
            'earlier' => ['/{any<.+>}', []],
            'later' => ['/items/{id}/', ['POST']],
            'probes' => [['POST', '/items/1/', 'earlier'], ['POST', '/items/1', 'earlier'], ['POST', '/items/1//', 'earlier']],
            'reachable' => false,
        ];
        // Its optional variable left out, the later route takes "/x//" as
        // is: "/x" is no path of it.
        yield 'a route for GET before a route for GET ending on an optional variable after a value ending on the slash' => [
            'earlier' => ['/x/{b<\\d+>?1}', ['GET']],
            'later' => ['/{a<x/>}{b<\\d+>?1}', ['GET']],
            'probes' => [['GET', '/x/', 'earlier'], ['GET', '/x/1', 'earlier'], ['GET', '/x//', 'later']],
            'reachable' => true,
        ];
        // From symfony/routing 6.4.51, 7.4.24 and 8.1.12, the earlier route
        // passes "//" on rather than answer it with a 404, and since 7.4.26,
        // 8.1.14 and 8.2.1, it takes it as is.
        yield 'a route for GET reading the root with one more slash for its slash, before a route for GET taking it as is' => [
            'earlier' => ['/{x<[^/]+>?}', ['GET']],
            'later' => ['/{y<a?>}', ['GET']],
            'probes' => [['GET', '/', 'earlier'], ['GET', '/a/', 'earlier'], ['GET', '//', $trims ? null : ($readsTwoSlashes ? 'later' : 'earlier')], ['HEAD', '//', $trims ? null : ($readsTwoSlashes ? 'later' : 'earlier')]],
            'reachable' => !$trims && $readsTwoSlashes,
        ];
        // The earlier route passes on a request of any other method it
        // reads for its slash: "//" goes to the later route, which takes it
        // with its empty value, but since symfony/routing 7.4.26, 8.1.14
        // and 8.2.1, which take it as is for the earlier one.
        yield 'a route for any method reading the root with one more slash for its slash, before a route for POST taking it as is' => [
            'earlier' => ['/{x<[^/]+>?}', []],
            'later' => ['/{y<(?:)>}', ['POST']],
            'probes' => [['POST', '/', 'earlier'], ['POST', '//', $readsTwoSlashes ? 'later' : 'earlier']],
            'reachable' => $readsTwoSlashes,
        ];
        // Its optional variable left out, the earlier route reads a path
        // ending on two slashes for its slash where the path its slashes
        // trimmed off is one of its own, and passes it on for any method
        // but GET and HEAD, which it redirects: since symfony/routing
        // 7.4.26, 8.1.14 and 8.2.1, it takes it as is.
        yield 'a route for any method ending on an optional variable, before a route for POST whose values end on two slashes' => [
            'earlier' => ['/{a<.+>}/{b?}', []],
            'later' => ['/{p<[^/]+//>}', ['POST']],
            'probes' => [['GET', '/x//', 'earlier'], ['POST', '/x/', null], ['POST', '/x//', $readsTwoSlashes ? 'later' : 'earlier'], ['POST', '/x///', $readsTwoSlashes ? 'later' : 'earlier']],
            'reachable' => $readsTwoSlashes,
        ];
        // Its optional variable left out after a value that may be empty,
        // the earlier route reads every path made only of slashes for its
        // slash, "/" being a path of its own. The matcher redirects nothing
        // to "/": from symfony/routing 6.4.51, 7.4.24 and 8.1.12, it passes
        // the GET request on as any other, until 7.4.26, 8.1.14 and 8.2.1,
        // which take it as is. Earlier releases answer it with a 404.
        $slashesTakenBy = $trims ? null : ($readsTwoSlashes ? 'later' : 'earlier');
        yield 'a route for GET ending on an optional variable after a catch-all, before a route for GET ending on a slash' => [
            'earlier' => ['/{a<.*>}/{b?}', ['GET']],
            'later' => ['/{x<.*>}/', ['GET']],
            'probes' => [['GET', '/a/', 'earlier'], ['GET', '//', $slashesTakenBy], ['HEAD', '///', $slashesTakenBy]],
            'reachable' => !$trims && $readsTwoSlashes,
        ];
        yield 'a route for GET ending on an optional variable after a catch-all, before a route for GET whose paths are made only of slashes' => [
            'earlier' => ['/{a<.*>}{b<1>?}', ['GET']],
            'later' => ['/{p</>}', ['GET']],
            'probes' => [['GET', '/', 'earlier'], ['GET', '//', $slashesTakenBy], ['GET', '///', $slashesTakenBy]],
            'reachable' => !$trims && $readsTwoSlashes,
        ];
        // No value of the variable is made of slashes: the later route,
        // the same, passes those paths on as the earlier one does.
        $slashesKeptBy = $trims || $readsTwoSlashes ? null : 'earlier';
        yield 'a route for GET ending on an optional variable after a catch-all, before the same route' => [
            'earlier' => ['/{a<.*>}/{b?}', ['GET']],
            'later' => ['/{a<.*>}/{b?}', ['GET']],
            'probes' => [['GET', '/a', 'earlier'], ['GET', '/a/', 'earlier'], ['GET', '//', $slashesKeptBy], ['GET', '///', $slashesKeptBy]],
            'reachable' => false,
        ];
        yield 'a route for GET reading the root with one more slash for its slash, before the same route' => [
            'earlier' => ['/{x<[^/]+>?}', ['GET']],
            'later' => ['/{x<[^/]+>?}', ['GET']],
            'probes' => [['GET', '/', 'earlier'], ['GET', '/a/', 'earlier'], ['GET', '//', $slashesKeptBy]],
            'reachable' => false,
        ];
        // "/" is no path of the earlier route: it takes as is every path
        // made only of slashes that it matches, its variable left out.
        yield 'a route for GET ending on an optional variable after a value of slashes, before a route for GET whose paths are made only of slashes' => [
            'earlier' => ['/{a<//?>}{b<1>?}', ['GET']],
            'later' => ['/{p</>}', ['GET']],
            'probes' => [['GET', '/', null], ['GET', '//', 'earlier'], ['GET', '///', 'earlier']],
            'reachable' => false,
        ];
        // A value of the variable is made of slashes: the earlier route
        // passes on only the paths it reads with the variable left out,
        // and takes as is "////", which it reads with a value alone.
        yield 'a route for GET ending on an optional variable made of slashes, before a route for GET whose path is made only of slashes' => [
            'earlier' => ['/{a</?>}{b<//>?}', ['GET']],
            'later' => ['/{p<///>}', ['GET']],
            'probes' => [['GET', '////', 'earlier'], ['GET', '/////', 'earlier']],
            'reachable' => false,
        ];
        // The earlier route matches no path of six slashes.
        yield 'a route for GET ending on an optional variable made of slashes, before a route for GET keeping a path made only of slashes' => [
            'earlier' => ['/{a</?>}{b<//>?}', ['GET']],
            'later' => ['/{p<////>}', ['GET']],
            'probes' => [['GET', '/////', 'earlier'], ['GET', '//////', 'later']],
            'reachable' => true,
        ];
        // A value of the variable may hold any number of slashes.
        yield 'a route for GET ending on an optional variable of slashes with no end, before a route for GET whose path is made only of slashes' => [
            'earlier' => ['/{a</?>}{b</+>?}', ['GET']],
            'later' => ['/{p<////>}', ['GET']],
            'probes' => [['GET', '/////', 'earlier'], ['GET', '//////', 'earlier']],
            'reachable' => false,
        ];
        // The later route takes "/x/" as is: the dumper trims one of its
        // two slashes off before the "/?" it writes.
        yield 'a route for GET before a route for GET ending on two slashes after a variable' => [
            'earlier' => ['/{a<[^/]+//>}', ['GET']],
            'later' => ['/{p}//', ['GET']],
            'probes' => [['GET', '/x//', 'earlier'], ['GET', '/x/', 'later'], ['HEAD', '/x/', 'later']],
            'reachable' => true,
        ];
        yield 'a route for HEAD alone before a route for HEAD ending on a slash' => [
            'earlier' => ['/files/{p<a|a/>}', ['HEAD']],
            'later' => ['/files/{q<a>}/', ['HEAD']],
            'probes' => [['HEAD', '/files/a', 'earlier'], ['HEAD', '/files/a/', 'later']],
            'reachable' => true,
        ];
        yield 'a lazy catch-all for GET before a route for GET ending on a slash' => [
            'earlier' => ['/{x<.+?>}', ['GET']],
            'later' => ['/a/', ['GET']],
            'probes' => [['GET', '/a/', 'earlier'], ['HEAD', '/a/', 'earlier'], ['GET', '/a', 'earlier']],
            'reachable' => false,
        ];
        // PCRE captures "a" first in "/a/": the later route reads the path
        // for its slash, and passes the POST request on, which no route
        // takes. It takes "/a//" as is, "a/" captured.
        yield 'a route for POST before a route for POST whose values may end on the slash' => [
            'earlier' => ['/a', ['POST']],
            'later' => ['/{y<a|a/>}', ['POST']],
            'probes' => [['POST', '/a', 'earlier'], ['POST', '/a/', null], ['POST', '/a//', 'later']],
            'reachable' => true,
        ];
        yield 'a route whose values end on no slash, for any method, before the same paths' => [
            'earlier' => ['/n/{x<\\d+>}', []],
            'later' => ['/n/{y<\\d+>}', []],
            'probes' => [['GET', '/n/1', 'earlier'], ['POST', '/n/1', 'earlier'], ['GET', '/n/1/', 'earlier'], ['POST', '/n/1/', null]],
            'reachable' => false,
        ];
    }

    /**
     * A route takes as is, on its own schemes alone, a path ending on the
     * slash that its regex matches with the "/?" of the dumper, and
     * redirects on every scheme only the paths it reads for the slash:
     * which one it reads so, after a variable a value of which may end on
     * the slash, is PCRE's ordered choice. A later route keeps on other
     * schemes the paths the earlier one takes as is.
     *
     * @param array{0: string, 1: list<string>, 2: list<string>}    $earlier path, methods, schemes
     * @param array{0: string, 1: list<string>, 2: list<string>}    $later   path, methods, schemes
     * @param list<array{0: string, 1: string, 2: string, 3: bool}> $probes  method, scheme, path, and whether the later route takes the request
     */
    #[Test]
    #[DataProvider('provideRoutesTakingAPathAsIsOnTheirSchemes')]
    public function test_a_route_keeps_on_other_schemes_the_paths_an_earlier_one_takes_as_is(array $earlier, array $later, array $probes, bool $reachable): void
    {
        $routes = self::collection([
            'earlier' => new Route($earlier[0], methods: $earlier[1], schemes: $earlier[2]),
            'later' => new Route($later[0], methods: $later[1], schemes: $later[2]),
        ]);

        $taken = [];
        foreach ($probes as [$method, $scheme, $path, $laterTakesIt]) {
            $taken[] = 'later' === FrameworkMatcher::reached($routes, $method, $path, $scheme);
            $this->assertSame($laterTakesIt, end($taken), $method.' '.$scheme.' '.$path);
        }
        $this->assertSame($reachable, \in_array(true, $taken, true));

        $route = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'later');

        $this->assertSame($reachable, $route['reachable']);
        if ($reachable) {
            // The example is a request the matcher takes as is for the
            // route, never one the earlier route redirects on any scheme.
            $this->assertNotNull($route['example']);
            $this->assertTrue(FrameworkMatcher::serves($routes, 'later', $route['example']), 'later takes '.json_encode($route['example']));
        }
    }

    /**
     * @return iterable<string, array{earlier: array{0: string, 1: list<string>, 2: list<string>}, later: array{0: string, 1: list<string>, 2: list<string>}, probes: list<array{0: string, 1: string, 2: string, 3: bool}>, reachable: bool}>
     */
    public static function provideRoutesTakingAPathAsIsOnTheirSchemes(): iterable
    {
        yield 'a catch-all with a slash after it on https, before a route for any scheme ending on a value ending on the slash' => [
            'earlier' => ['/{x<.+>}/', ['GET'], ['https']],
            'later' => ['/{y<a/>}', ['GET'], []],
            'probes' => [['GET', 'https', '/a/', false], ['GET', 'http', '/a/', true], ['GET', 'http', '/a//', true]],
            'reachable' => true,
        ];
        // The lazy requirement captures "a/" in "/files/a//": the earlier
        // route takes the path as is, on https alone.
        yield 'a lazy catch-all on https, before a route for any scheme ending on a value ending on the slash' => [
            'earlier' => ['/files/{p<.+?>}', ['GET'], ['https']],
            'later' => ['/files/{q<a/>}', ['GET'], []],
            'probes' => [['GET', 'https', '/files/a//', false], ['GET', 'http', '/files/a//', true]],
            'reachable' => true,
        ];
        yield 'a route ending on two slashes on https, before a route for any scheme ending on a value ending on the slash' => [
            'earlier' => ['/{p}//', ['GET'], ['https']],
            'later' => ['/{q<[^/]+/>}', ['GET'], []],
            'probes' => [['GET', 'https', '/x/', false], ['GET', 'http', '/x/', true]],
            'reachable' => true,
        ];
        // The earlier route redirects "/a" on every scheme.
        yield 'a route with a slash after its variable on https, before a route for any scheme it redirects' => [
            'earlier' => ['/{x<a>}/', ['GET'], ['https']],
            'later' => ['/{y<a>}', ['GET'], []],
            'probes' => [['GET', 'http', '/a', false], ['HEAD', 'http', '/a', false], ['GET', 'https', '/a', false]],
            'reachable' => false,
        ];
    }

    /**
     * The request first drawn for a reachable route may be one the matcher
     * does not take for it, where the analysis reads an earlier route as
     * taking less than it does: a route that reads a path of its own for
     * the slash redirects GET and HEAD on any scheme, and a route takes as
     * is, on its own methods and schemes, a path whose slash PCRE captured.
     * The example is then the same path under another method or scheme of
     * the route, or another path: one the route the matcher answered with
     * does not match with as many trailing slashes, or, when it answered
     * with none, one that does not end on the path drawn.
     *
     * @param list<array{0: string, 1: list<string>, 2: list<string>}>          $routes  path, methods and schemes, in the order the routes are declared: the last one is read
     * @param array{method: string, scheme: string, host: string, path: string} $refused the request first drawn for the last route, which the matcher does not take for it
     * @param array{method: string, scheme: string, host: string, path: string} $example the request the matcher takes as is for the last route
     */
    #[Test]
    #[DataProvider('provideReachableRoutesWhoseFirstRequestGoesElsewhere')]
    public function test_a_reachable_route_gets_an_example_the_matcher_serves_where_the_first_drawn_goes_elsewhere(array $routes, array $refused, array $example): void
    {
        $collection = new RouteCollection();
        foreach ($routes as $i => [$path, $methods, $schemes]) {
            $collection->add('r'.$i, new Route($path, methods: $methods, schemes: $schemes));
        }
        $name = 'r'.(\count($routes) - 1);

        // Oracle: the matcher does not take the first request for the
        // route, and takes the other one as is for it.
        $this->assertFalse(FrameworkMatcher::serves($collection, $name, $refused), $name.' does not take '.json_encode($refused));
        $this->assertTrue(FrameworkMatcher::serves($collection, $name, $example), $name.' takes '.json_encode($example));

        $route = self::route(self::analyzer()->analyzeReachability($collection)->routes, $name);

        $this->assertTrue($route['reachable']);
        $this->assertSame($example, $route['example']);
    }

    /**
     * @return iterable<string, array{routes: list<array{0: string, 1: list<string>, 2: list<string>}>, refused: array{method: string, scheme: string, host: string, path: string}, example: array{method: string, scheme: string, host: string, path: string}}>
     */
    public static function provideReachableRoutesWhoseFirstRequestGoesElsewhere(): iterable
    {
        // The lazy route reads "/x/" for its slash: it redirects GET and
        // HEAD on any scheme, and passes POST on.
        yield 'another method: after a lazy catch-all for GET on https, which redirects GET on any scheme' => [
            'routes' => [['/{x<.+?>}', ['GET'], ['https']], ['/{y}/', ['GET', 'POST'], []]],
            'refused' => ['method' => 'GET', 'scheme' => 'a', 'host' => '', 'path' => "/\0/"],
            'example' => ['method' => 'POST', 'scheme' => 'a', 'host' => '', 'path' => "/\0/"],
        ];
        // The earlier route takes "/a/" as is, "a/" captured and the slash
        // after its variable left to the one the dumper writes.
        yield 'another method: after a route for GET that takes the path as is' => [
            'routes' => [['/{x<a/|b/>}/', ['GET'], []], ['/a/', ['GET', 'POST'], []]],
            'refused' => ['method' => 'GET', 'scheme' => 'a', 'host' => '', 'path' => '/a/'],
            'example' => ['method' => 'POST', 'scheme' => 'a', 'host' => '', 'path' => '/a/'],
        ];
        yield 'another scheme: after a route on http that takes the path as is' => [
            'routes' => [['/{x<a/|b/>}/', ['GET'], ['http']], ['/a/', ['GET'], ['http', 'https']]],
            'refused' => ['method' => 'GET', 'scheme' => 'http', 'host' => '', 'path' => '/a/'],
            'example' => ['method' => 'GET', 'scheme' => 'https', 'host' => '', 'path' => '/a/'],
        ];
        // The lazy route captures "a/" in "/a//", and takes the path as is,
        // as it does every path ending on two slashes: it reads "/a/a/"
        // for its slash, and passes on a request it does not redirect.
        yield 'another path: after a lazy catch-all, which takes as is every path ending on two slashes' => [
            'routes' => [['/{x<.+?>}', [], []], ['/{y<[ab]+>}/{z<[ab/]+>}', [], ['https']]],
            'refused' => ['method' => 'A', 'scheme' => 'https', 'host' => '', 'path' => '/a//'],
            'example' => ['method' => 'A', 'scheme' => 'https', 'host' => '', 'path' => '/a/a/'],
        ];
        // The earlier route takes "/" with an empty value: the path drawn
        // next is none of those it matches with one trailing slash.
        yield 'another path: after a route that takes the root with an empty value' => [
            'routes' => [['/{x<b?>}/', [], []], ['/{y<.*>}/', [], []]],
            'refused' => ['method' => 'A', 'scheme' => 'a', 'host' => '', 'path' => '/'],
            'example' => ['method' => 'A', 'scheme' => 'a', 'host' => '', 'path' => "/\0/"],
        ];
        yield 'another path: after a route with a slash after its variable that takes the path with one slash as is' => [
            'routes' => [['/{x<[^/]+/>}/', [], ['https']], ['/{y<.+>}/{z<b?>}/', ['GET', 'POST'], ['https']]],
            'refused' => ['method' => 'GET', 'scheme' => 'https', 'host' => '', 'path' => "/\0/"],
            'example' => ['method' => 'GET', 'scheme' => 'https', 'host' => '', 'path' => '///'],
        ];
        // No route answers POST "/a/": both read it for its slash, and
        // pass it on. The route takes "/b/", the slash captured, which is
        // one of its paths with as many slashes.
        yield 'another path: after no route answers a path the route reads for its slash' => [
            'routes' => [['/{x<.+?>}', ['POST'], ['https']], ['/{y<a|b/>}', ['POST'], ['https']]],
            'refused' => ['method' => 'POST', 'scheme' => 'https', 'host' => '', 'path' => '/a/'],
            'example' => ['method' => 'POST', 'scheme' => 'https', 'host' => '', 'path' => '/b/'],
        ];
    }

    /**
     * Each earlier route named for a route they shadow together comes with
     * a request it is the first to take from that route, as is or by
     * redirecting it for its slash: the matcher serves the request to the
     * route with the routes declared before the one named, and no longer
     * once that one is declared. The analysis draws a request for each
     * earlier route alone, blind to the routes the matcher tries before
     * it, and reads some routes as taking less than they do: a request
     * another route takes first names that route, and a route that takes
     * none first is left out. The matcher alone tells first, over a set of
     * requests, that none reaches the route and which routes take one of
     * them first.
     *
     * @param list<array{0: string, 1: list<string>, 2: list<string>}> $routes path, methods and schemes, in the order the routes are declared: the last one is read
     * @param list<string>                                             $takers the routes named, in the order the matcher tries them
     */
    #[Test]
    #[DataProvider('provideRoutesShadowedTogether')]
    public function test_a_route_shadowed_together_names_the_routes_that_take_a_request_from_it_first(array $routes, array $takers): void
    {
        $declared = [];
        foreach ($routes as $i => [$path, $methods, $schemes]) {
            $declared['r'.$i] = new Route($path, methods: $methods, schemes: $schemes);
        }
        $name = 'r'.(\count($routes) - 1);
        $last = [$name => $declared[$name]];

        // Oracle: the matcher serves the route none of the requests tried,
        // and the earlier routes that take one of them first are those
        // named (see firstTakersOnTheMatcher()).
        [$firstTakers, $served] = self::firstTakersOnTheMatcher($declared, $name);
        $this->assertSame([], $served, $name.' gets '.json_encode($served[0] ?? null));
        $this->assertSame($takers, $firstTakers);

        $route = self::route(self::analyzer()->analyzeReachability(self::collection($declared))->routes, $name);

        $this->assertFalse($route['reachable']);
        $this->assertTrue($route['cumulative']);
        $this->assertSame($takers, array_column($route['takenBy'], 'name'));
        foreach ($route['takenBy'] as $earlier) {
            // Oracle: the matcher serves the request to the route with the
            // routes declared before the one named, and no longer with it.
            $before = \array_slice($declared, 0, (int) substr($earlier['name'], 1), true);
            $this->assertTrue(FrameworkMatcher::serves(self::collection($before + $last), $name, $earlier['example']), $name.' gets '.json_encode($earlier['example']).' before '.$earlier['name']);
            $this->assertFalse(FrameworkMatcher::serves(self::collection($before + [$earlier['name'] => $declared[$earlier['name']]] + $last), $name, $earlier['example']), $earlier['name'].' takes '.json_encode($earlier['example']));
        }
    }

    /**
     * @return iterable<string, array{routes: list<array{0: string, 1: list<string>, 2: list<string>}>, takers: list<string>}>
     */
    public static function provideRoutesShadowedTogether(): iterable
    {
        yield 'two routes, each drawn a request it takes' => [
            'routes' => [['/n/{x<\d+>}', [], []], ['/n/{x<[a-z]+>}', [], []], ['/n/{x<\d+|[a-z]+>}', [], []]],
            'takers' => ['r0', 'r1'],
        ];
        yield 'a route that redirects and one that takes the rest' => [
            'routes' => [['/b', [], []], ['/b/', ['POST'], []], ['/b/', ['GET', 'POST'], []]],
            'takers' => ['r0', 'r1'],
        ];
        // The route that stops GET "/a/" for its slash is the one named,
        // not the one on https the matcher then redirects to: it does so
        // since symfony/routing 6.4.51, 7.4.24 and 8.1.12, and answers
        // with no route before.
        yield 'a route that redirects to a route on another scheme' => [
            'routes' => [['/a/', [], ['https']], ['/a', [], []], ['/a/', ['POST'], []], ['/a/', ['GET', 'POST'], ['http']]],
            'takers' => ['r1', 'r2'],
        ];
        // The route for GET takes HEAD too: the one for HEAD takes nothing.
        yield 'a route for HEAD after one for GET is left out' => [
            'routes' => [['/c', ['GET'], []], ['/c', ['POST'], []], ['/c', ['HEAD'], []], ['/c', ['GET', 'POST'], []]],
            'takers' => ['r0', 'r1'],
        ];
        yield 'a route after one that takes the same requests is left out' => [
            'routes' => [['/c/{id}', ['GET'], []], ['/c/{id}', ['GET'], []], ['/c/{id}', ['POST'], []], ['/c/{id}', ['GET', 'POST'], []]],
            'takers' => ['r0', 'r2'],
        ];
        // The first route reads "/a/" for its slash and redirects it: the
        // second one takes "/a//" from the route first, not "/a/".
        yield 'a route drawn a path an earlier one redirects gets another' => [
            'routes' => [['/{x<a|b/>}', [], []], ['/{y<a/?>}', [], []], ['/{z<a/|b/>}', ['HEAD'], ['http']]],
            'takers' => ['r0', 'r1'],
        ];
        // The first route takes "/a/" as is, "a/" captured, which the
        // analysis reads as "/a//" alone: the second one takes nothing.
        yield 'a route drawn a path an earlier one takes as is is left out' => [
            'routes' => [['/{x<a/>}/', [], ['http']], ['/{y<[ab]+>}/', ['GET', 'POST'], []], ['/{z<a/?>}/', ['GET', 'POST'], ['http']]],
            'takers' => ['r0'],
        ];
        // The route reads "/a/" for its slash, "a" captured, and would not
        // get it alone: the first route takes "/a//" from it, and the
        // second one HEAD "/a", which it redirects.
        yield 'a route drawn a path the route does not get alone gets another' => [
            'routes' => [['/{x<a/|b/>}', ['GET', 'POST'], []], ['/{y<a>}/', ['GET', 'POST'], []], ['/{z<a|a/>}', ['HEAD'], ['http']]],
            'takers' => ['r0', 'r1'],
        ];
        // The route gets neither "/a/", which it reads for its slash, nor
        // a request of the third route, which the first one takes.
        yield 'the routes drawn a path the route does not get alone, or one taken before, are left out' => [
            'routes' => [['/{x<a|b/>}', ['HEAD'], []], ['/{y<a/|b/>}', ['GET'], ['https']], ['/{w<a|a/>}', [], ['https']], ['/{z<a|b/>}', ['HEAD'], ['https']]],
            'takers' => ['r0'],
        ];
        // The first route takes GET "/a/" as is, which the analysis does
        // not read: it is named, and the second one with PUT "/a/".
        yield 'a route read as taking nothing is named, and the one drawn its request gets another method' => [
            'routes' => [['/{x<a/>}/', ['GET'], []], ['/{y<a>}/', ['GET', 'PUT'], []], ['/{w<a>}/', ['POST'], []], ['/{z<a>}/', ['GET', 'POST', 'PUT'], []]],
            'takers' => ['r0', 'r1', 'r2'],
        ];
    }

    /**
     * No matcher answers where the dumper refuses the routes, as the router
     * then does: the requests are those the analysis drew.
     */
    #[Test]
    public function test_a_route_shadowed_together_keeps_the_requests_drawn_where_the_dumper_refuses_the_routes(): void
    {
        $routes = self::collection([
            'broken' => new Route('/x/{a}/{a}'),
            'digits' => new Route('/n/{x}', requirements: ['x' => '\d+']),
            'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
            'either' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']),
        ]);

        $refused = null;

        try {
            (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        } catch (\LogicException $exception) {
            $refused = $exception;
        }
        $this->assertInstanceOf(\LogicException::class, $refused, 'The dumper refuses the routes.');

        $either = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'either');

        $paths = [];
        foreach ($either['takenBy'] as $earlier) {
            $paths[$earlier['name']] = $earlier['example']['path'];
        }

        $this->assertTrue($either['cumulative']);
        $this->assertSame(['digits' => '/n/0', 'letters' => '/n/a'], $paths);
    }

    #[Test]
    public function test_a_route_with_a_condition_shadows_nothing(): void
    {
        $routes = self::collection([
            'digits' => new Route('/n/{x}', requirements: ['x' => '\d+'], condition: 'request.isXmlHttpRequest()'),
            'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
            'either' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);
        $either = self::route($report->routes, 'either');

        $this->assertTrue($either['reachable']);
        $this->assertSame('/n/0', $either['example']['path'] ?? null);

        // Each example is a request the matcher takes as is for its route
        // when no condition holds but the route's own.
        $withoutDigits = self::collection([
            'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
            'either' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']),
        ]);
        $this->assertNotNull($either['example']);
        $this->assertTrue(FrameworkMatcher::serves($withoutDigits, 'either', $either['example']), 'either takes '.json_encode($either['example']));
        $digits = self::route($report->routes, 'digits');
        $withDigits = self::collection([
            'digits' => new Route('/n/{x}', requirements: ['x' => '\d+']),
            'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
            'either' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']),
        ]);
        $this->assertNotNull($digits['example']);
        $this->assertTrue(FrameworkMatcher::serves($withDigits, 'digits', $digits['example']), 'digits takes '.json_encode($digits['example']));
    }

    /**
     * The matcher answers a localized route with the name of its canonical
     * route, which its variants share: each variant still gets an example,
     * one the matcher takes for that variant and not for another.
     */
    #[Test]
    public function test_each_localized_route_gets_an_example_the_matcher_takes_for_it(): void
    {
        $routes = self::collection([
            'product.en' => new Route('/en/{id}', ['_locale' => 'en', '_canonical_route' => 'product'], ['id' => '\\d+']),
            'product.fr' => new Route('/fr/{id}', ['_locale' => 'fr', '_canonical_route' => 'product'], ['id' => '\\d+']),
        ]);
        $this->assertSame('product', FrameworkMatcher::reached($routes, 'GET', '/en/0'));

        $report = self::analyzer()->analyzeReachability($routes);
        foreach (['en', 'fr'] as $locale) {
            $route = self::route($report->routes, 'product.'.$locale);

            $this->assertTrue($route['reachable']);
            $this->assertNotNull($route['example'], 'product.'.$locale.' gets an example');
            $this->assertStringStartsWith('/'.$locale.'/', $route['example']['path']);
            $this->assertTrue(FrameworkMatcher::serves($routes, 'product', $route['example']), 'product.'.$locale.' takes '.json_encode($route['example']));
        }
    }

    /**
     * The router stops on routes its dumper refuses: no request reaches any
     * of them, and none is given as an example, whatever the verdict.
     */
    #[Test]
    public function test_no_example_is_given_where_the_dumper_refuses_the_routes(): void
    {
        $routes = self::collection([
            'broken' => new Route('/x/{a}/{a}'),
            'fine' => new Route('/y'),
        ]);

        $refused = null;

        try {
            (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        } catch (\LogicException $exception) {
            $refused = $exception;
        }
        $this->assertInstanceOf(\LogicException::class, $refused, 'The dumper refuses the routes.');

        $fine = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'fine');

        $this->assertTrue($fine['reachable']);
        $this->assertNull($fine['example']);
    }

    /**
     * The compiled matcher tries the routes sharing a prefix with one regex,
     * a mark for each, and writes a mark off once its route has refused the
     * request, at an offset that holds while it reaches the marks in the
     * order of the regex. "/a//" reaches the mark of "nested" first, "a"
     * being tried before "a/", then the one of "secure": the matcher leaves
     * PCRE2 a regex it refuses, PHP warns, and no route of that regex
     * answers. The warning is the router's: the analysis, which asks the
     * matcher such a request, lets none out.
     */
    #[Test]
    public function test_a_warning_of_the_matcher_stays_out_of_the_analysis(): void
    {
        $routes = self::collection([
            'secure' => new Route('/{x}', requirements: ['x' => 'a|a/'], methods: ['GET', 'POST'], schemes: ['https']),
            'nested' => new Route('/{x}/{y}/', requirements: ['x' => 'a|a/', 'y' => '[ab/]*?'], methods: ['POST'], schemes: ['https']),
            'plain' => new Route('/{x}/', requirements: ['x' => 'a|b'], schemes: ['http']),
            'slashes' => new Route('/{w}', requirements: ['w' => 'a//'], schemes: ['http']),
        ]);

        /** @var \ArrayObject<int, string> $warnings */
        $warnings = new \ArrayObject();
        set_error_handler(static function (int $level, string $message) use ($warnings): bool {
            $warnings->append($message);

            return true;
        }, \E_WARNING);

        try {
            // Oracle: the matcher warns on that request, and answers it
            // with no route, where "slashes" takes it.
            $reached = FrameworkMatcher::reached($routes, 'A', '/a//', 'http');
            $ofTheMatcher = \count($warnings);

            $slashes = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'slashes');
        } finally {
            restore_error_handler();
        }

        $this->assertSame(0 === $ofTheMatcher ? 'slashes' : null, $reached);
        $this->assertCount($ofTheMatcher, $warnings, 'The analysis lets out '.implode(', ', $warnings->getArrayCopy()));
        $this->assertTrue($slashes['reachable']);
        $this->assertNotNull($slashes['example']);
        $this->assertTrue(FrameworkMatcher::serves($routes, 'slashes', $slashes['example']), 'slashes takes '.json_encode($slashes['example']));
    }

    #[Test]
    public function test_routes_looked_up_by_their_path_come_first(): void
    {
        $routes = self::collection([
            'any' => new Route('/{x}', requirements: ['x' => '\d+']),
            'about' => new Route('/about'),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);

        $this->assertSame(['about', 'any'], array_column($report->routes, 'name'));
        $this->assertSame('about', FrameworkMatcher::reached($routes, 'GET', '/about'));
        $this->assertSame([], $report->unreachable());
    }

    #[Test]
    public function test_hosts_are_read_with_the_request(): void
    {
        $routes = self::collection([
            'api' => new Route('/u/{id}', host: 'api.example.com'),
            'www' => new Route('/u/{id}', host: 'www.example.com'),
            'any' => new Route('/u/{id}', host: '{sub}.example.com', requirements: ['sub' => 'api|www']),
            'other' => new Route('/u/{id}', host: '{sub}.example.com'),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);

        $this->assertTrue(self::route($report->routes, 'any')['cumulative']);
        $other = self::route($report->routes, 'other');
        $this->assertTrue($other['reachable']);
        $this->assertNotNull($other['example']);
        $this->assertSame('other', FrameworkMatcher::reached($routes, 'GET', $other['example']['path'], 'http', $other['example']['host']));
    }

    /**
     * Before symfony/routing 6.4.51, 7.4.24 and 8.1.12, and on 8.0, the
     * dumper may try "app-{sub}.example.com" before an earlier
     * "{sub}.example.com": the earlier route takes nothing from it there,
     * and every request of it since.
     */
    #[Test]
    public function test_a_route_the_dumper_may_try_first_on_a_host_variable_loses_nothing_to_the_earlier_one(): void
    {
        $routes = self::collection([
            'first' => new Route('/other/{id}', host: 'app-{sub}.example.com'),
            'sub' => new Route('/report/{id}', host: '{sub}.example.com'),
            'app' => new Route('/report/{id}', host: 'app-{sub}.example.com'),
        ]);
        $groups = FrameworkMatcher::groupsHostsOnAnyVariable();

        $this->assertSame($groups ? 'app' : 'sub', FrameworkMatcher::reached($routes, 'GET', '/report/1', 'http', 'app-x.example.com'));

        $app = self::route(self::analyzer()->analyzeReachability($routes)->routes, 'app');

        $this->assertSame($groups, $app['reachable']);
        $this->assertSame($groups ? [] : ['sub'], array_column($app['takenBy'], 'name'));
    }

    /**
     * Two hosts that part on letter case alone before a variable they
     * share take the same names, and the dumper may try the later route
     * first: the earlier one takes nothing from it.
     */
    #[Test]
    public function test_a_route_on_a_host_parting_on_letter_case_before_a_variable_loses_nothing_to_the_earlier_one(): void
    {
        $routes = self::collection([
            'first' => new Route('/other', host: 'a.{sub}.example.com'),
            'upper' => new Route('/p', host: 'A.{sub}.example.com'),
            'lower' => new Route('/p', host: 'a.{sub}.example.com'),
        ]);

        $this->assertSame('lower', FrameworkMatcher::reached($routes, 'GET', '/p', 'http', 'a.x.example.com'));
        $this->assertSame('lower', FrameworkMatcher::reached($routes, 'GET', '/p', 'http', 'A.x.example.com'));

        $report = self::analyzer()->analyzeReachability($routes);
        $lower = self::route($report->routes, 'lower');

        $this->assertTrue($lower['reachable']);
        $this->assertSame([], $lower['takenBy']);
        $this->assertNotNull($lower['example']);
        $this->assertTrue(FrameworkMatcher::serves($routes, 'lower', $lower['example']), 'lower takes '.json_encode($lower['example']));

        // The earlier route is not said unreachable, but the matcher tries
        // the later one first on every host of it: no request is given as
        // one it takes.
        $upper = self::route($report->routes, 'upper');
        $this->assertTrue($upper['reachable']);
        $this->assertNull($upper['example']);
    }

    #[Test]
    public function test_a_route_taking_no_method_is_left_out(): void
    {
        $routes = self::collection([
            'none' => (new Route('/x'))->setMethods(['']),
            'x' => new Route('/x'),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);

        $this->assertSame(['x'], array_column($report->routes, 'name'));
        $this->assertTrue(self::route($report->routes, 'x')['reachable']);
    }

    #[Test]
    public function test_a_static_route_redirects_the_slash_of_a_catch_all_path(): void
    {
        // TODO.md: "/admin" before a catch-all takes GET "/admin/", which the
        // pairwise analysis read as a carve-out.
        $routes = self::collection([
            'admin' => new Route('/admin'),
            'catch_all' => new Route('/{all}', requirements: ['all' => '.*']),
        ]);

        $conflicts = self::analyzer()->analyze($routes, true)->conflicts;

        $this->assertCount(1, $conflicts);
        $this->assertSame('overlap', $conflicts[0]['type']);
        $this->assertSame('/admin/', $conflicts[0]['example']);
        $this->assertTrue($conflicts[0]['redirected']);
        $this->assertSame('redirect', FrameworkMatcher::answer($routes, 'GET', '/admin/'));
        $this->assertSame('admin', FrameworkMatcher::reached($routes, 'GET', '/admin/'));
        $this->assertSame('catch_all', FrameworkMatcher::reached($routes, 'POST', '/admin/'), 'Only GET and HEAD are redirected.');
    }

    #[Test]
    public function test_a_redirect_on_other_schemes_loses_a_path_past_the_shortest(): void
    {
        // TODO.md: the shortest path the earlier route redirects, "/a/",
        // lands on "/a", which the later route serves: the one it loses is
        // "/long/", read as (L ∩ swapped(E)) \ E \ swapped(L).
        $routes = self::collection([
            'early' => new Route('/{x}', requirements: ['x' => 'a|long'], schemes: ['https']),
            'late' => new Route('/{y}', requirements: ['y' => 'a|a/|long/'], schemes: ['http']),
        ]);

        $report = self::analyzer()->analyze($routes, true);

        $this->assertCount(1, $report->conflicts);
        $this->assertSame('/long/', $report->conflicts[0]['example']);
        $this->assertSame(0, $report->stats['skipped_pairs']);
        $this->assertSame('early', FrameworkMatcher::reached($routes, 'GET', '/long/'));
        $this->assertSame('late', FrameworkMatcher::reached($routes, 'GET', '/a'));
    }

    /**
     * A route the solver gives up on has no verdict: it is neither
     * reachable nor unreachable, shadows nothing, and is counted refused.
     */
    #[Test]
    public function test_a_route_the_solver_gives_up_on_has_no_verdict(): void
    {
        $report = self::analyzer()->analyzeReachability(self::collection([
            'long' => new Route('/a/{x}', requirements: ['x' => '[a-z]{6000}']),
            'any' => new Route('/a/{y}'),
        ]));

        $long = self::route($report->routes, 'long');
        $this->assertNull($long['reachable']);
        $this->assertNotNull($long['refused']);
        $this->assertFalse($long['cumulative']);
        $this->assertTrue(self::route($report->routes, 'any')['reachable']);
        $this->assertSame([], $report->unreachable());
        $this->assertSame(0, $report->stats['unreachable']);
        $this->assertSame(1, $report->stats['refused']);
    }

    /**
     * A route ending on an optional variable whose requirement the solver
     * gives up on has no verdict either, where the router reads "//" for
     * its slash: "\K" reads where a match starts. Its pairs are skipped.
     */
    #[Test]
    public function test_a_route_ending_on_an_optional_variable_the_solver_gives_up_on_has_no_verdict(): void
    {
        $routes = self::collection([
            'refused' => new Route('/{a</?>}{b<\K/>?}'),
            'any' => new Route('/{p<.*>}'),
        ]);

        $report = self::analyzer()->analyzeReachability($routes);

        $this->assertSame('refused', FrameworkMatcher::reached($routes, 'GET', '///'));
        $this->assertNull(self::route($report->routes, 'refused')['reachable']);
        $this->assertNotNull(self::route($report->routes, 'refused')['refused']);
        $this->assertTrue(self::route($report->routes, 'any')['reachable']);
        $this->assertSame(1, self::analyzer()->analyze($routes, true)->stats['skipped_pairs']);
    }

    /**
     * No route is unreachable on a host the analysis did not read: the
     * router compiles a host with two variables into two possessive
     * repeats the solver refuses. A route on such a host has no verdict,
     * though "any_host" takes no request "either" does not, and takes
     * nothing from the routes after it, alone or with another: "either"
     * keeps "/n/1" on any host but those "digits" takes.
     */
    #[Test]
    public function test_a_route_on_a_host_the_solver_gives_up_on_shadows_nothing_and_has_no_verdict(): void
    {
        $routes = self::collection([
            'digits' => new Route('/n/{x}', requirements: ['x' => '\d+'], host: '{a}.{sub}.example.com'),
            'letters' => new Route('/n/{x}', requirements: ['x' => '[a-z]+']),
            'either' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+']),
            'any_host' => new Route('/n/{x}', requirements: ['x' => '\d+|[a-z]+'], host: '{a}.{sub}.example.com'),
        ]);

        $this->assertSame('digits', FrameworkMatcher::reached($routes, 'GET', '/n/1', 'http', 'www.x.example.com'));
        $this->assertSame('either', FrameworkMatcher::reached($routes, 'GET', '/n/1', 'http', 'example.com'));

        $report = self::analyzer()->analyzeReachability($routes);

        foreach (['digits', 'any_host'] as $name) {
            $route = self::route($report->routes, $name);
            $this->assertNull($route['reachable'], $name);
            $this->assertNotNull($route['refused'], $name);
        }

        $either = self::route($report->routes, 'either');
        $this->assertTrue($either['reachable']);
        $this->assertFalse($either['cumulative']);
        $this->assertSame(['letters'], array_column($either['takenBy'], 'name'));
        $this->assertNotNull($either['example']);
        $this->assertSame('either', FrameworkMatcher::reached($routes, $either['example']['method'], $either['example']['path'], 'http', $either['example']['host']));
        $this->assertSame([], $report->unreachable());
        $this->assertSame(0, $report->stats['cumulative']);
        $this->assertSame(2, $report->stats['refused']);
    }

    #[Test]
    public function test_a_hundred_routes_are_read_in_time(): void
    {
        $routes = [];
        for ($i = 0; $i < 100; $i++) {
            $routes['r'.$i] = new Route('/r'.$i.'/{id}', requirements: ['id' => '\d+']);
            $routes['s'.$i] = new Route('/r'.$i.'/{slug}', requirements: ['slug' => '[a-z-]+']);
        }

        $routes['both'] = new Route('/r7/{any}', requirements: ['any' => '\d+|[a-z-]+']);

        $start = hrtime(true);
        $report = self::analyzer()->analyzeReachability(self::collection($routes));
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertSame(['both'], array_column($report->cumulativelyShadowed(), 'name'));
        $this->assertLessThan(30.0, $elapsed);
    }

    /**
     * A requirement is read as the router writes it, between the brackets
     * of its variable: "a)(b" closes the group of the variable and opens
     * one more, and the route matches "/x/ab". The route is read, and so
     * is the one after it.
     */
    #[Test]
    public function test_a_requirement_closing_the_group_of_its_variable_is_read_as_the_router_writes_it(): void
    {
        $routes = self::collection([
            'closing' => new Route('/x/{a}', requirements: ['a' => 'a)(b']),
            'later' => new Route('/x/ab'),
        ]);

        // Oracle: the regex the router compiles matches "/x/ab", and the
        // router hands the path to the earlier route.
        $this->assertSame(1, preg_match($routes->get('closing')?->compile()->getRegex() ?? '', '/x/ab'));
        $this->assertSame('closing', FrameworkMatcher::reached($routes, 'GET', '/x/ab'));

        $report = self::analyzer()->analyzeReachability($routes);

        $this->assertTrue(self::route($report->routes, 'closing')['reachable']);
        $this->assertFalse(self::route($report->routes, 'later')['reachable']);
    }

    /**
     * The earlier routes that take a request first from a route, as the
     * framework's matcher alone answers, in the order they are declared,
     * and the requests the route still gets with every route declared:
     * over every GET, HEAD, POST and PUT request on http and https whose
     * path is the slash and up to three characters among "a", "b", "c",
     * "n", "0" and the slash. An earlier route takes a request first when
     * the matcher serves it to the route with the routes declared before
     * that one, and no longer with that one too.
     *
     * @param array<string, Route> $declared the routes in the order they are declared
     * @param string               $name     the route read, declared after the others
     *
     * @return array{list<string>, list<array{method: string, scheme: string, host: string, path: string}>}
     */
    private static function firstTakersOnTheMatcher(array $declared, string $name): array
    {
        $last = [$name => $declared[$name]];
        $earlier = array_keys(array_diff_key($declared, $last));
        $compiled = [];
        for ($count = 0; $count <= \count($earlier); $count++) {
            $compiled[] = (new CompiledUrlMatcherDumper(self::collection(\array_slice($declared, 0, $count, true) + $last)))->getCompiledRoutes();
        }

        $paths = ['/'];
        $tails = [''];
        for ($length = 1; $length <= 3; $length++) {
            $longer = [];
            foreach ($tails as $tail) {
                foreach (str_split('abcn0/') as $character) {
                    $longer[] = $tail.$character;
                    $paths[] = '/'.$tail.$character;
                }
            }
            $tails = $longer;
        }

        $takers = $served = [];
        foreach (['GET', 'HEAD', 'POST', 'PUT'] as $method) {
            foreach (['http', 'https'] as $scheme) {
                foreach ($paths as $path) {
                    $request = ['method' => $method, 'scheme' => $scheme, 'host' => '', 'path' => $path];
                    $before = 0;
                    while ($before < \count($compiled) && FrameworkMatcher::serves($compiled[$before], $name, $request)) {
                        $before++;
                    }

                    if (\count($compiled) === $before) {
                        $served[] = $request;
                    } elseif (0 < $before) {
                        $takers[$before - 1] = $earlier[$before - 1];
                    }
                }
            }
        }

        ksort($takers);

        return [array_values($takers), $served];
    }

    private static function analyzer(): RouteConflictAnalyzer
    {
        return new RouteConflictAnalyzer(Regex::create());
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

    /**
     * @param list<RouteReach> $routes
     *
     * @return RouteReach
     */
    private static function route(array $routes, string $name): array
    {
        foreach ($routes as $route) {
            if ($name === $route['name']) {
                return $route;
            }
        }

        throw new \LogicException('No route '.$name.'.');
    }
}
