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

use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The matcher the framework runs: the compiled one, which redirects a GET
 * or HEAD request whose path differs from a route's by a trailing slash.
 */
final class FrameworkMatcher
{
    /**
     * Whether the matcher looks a route with no variable up by its path
     * with every trailing slash of the request trimmed off, as
     * symfony/routing does before 6.4.51, 7.4.24 and 8.1.12, and on 8.0:
     * "/a/" then takes "/a//". Since those releases, it looks a route up
     * for a request with one trailing slash at most.
     */
    public static function trimsEveryTrailingSlash(): bool
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a/'));

        return 'a' === self::reached($routes, 'GET', '/a//');
    }

    /**
     * Whether the dumper groups the routes on any variable of their host,
     * as symfony/routing does before 6.4.51, 7.4.24 and 8.1.12, and on 8.0:
     * it then tries "app-{sub}.example.com" before an earlier
     * "{sub}.example.com", which takes the same hosts, once a route before
     * both names that host. Since those releases, it groups them only on a
     * variable that takes a whole label and cannot match a dot.
     */
    public static function groupsHostsOnAnyVariable(): bool
    {
        $routes = new RouteCollection();
        $routes->add('first', (new Route('/first'))->setHost('app-{sub}.example.com'));
        $routes->add('earlier', (new Route('/p'))->setHost('{sub}.example.com'));
        $routes->add('later', (new Route('/p'))->setHost('app-{sub}.example.com'));

        return 'later' === self::reached($routes, 'GET', '/p', 'http', 'app-x.example.com');
    }

    /**
     * Whether the matcher reads a path ending on two slashes for the slash
     * of a route ending on a variable, as symfony/routing does before
     * 7.4.26, 8.1.14 and 8.2.1, on 6.4 through 6.4.51, and on 8.0: where
     * PCRE left the variable out, it tries the route on the path with
     * every trailing slash trimmed off, so "/{x<[^/]+>?}" passes "//" on.
     * Since those releases, the route takes such a path as is.
     */
    public static function readsTwoSlashesForTheSlash(): bool
    {
        $routes = new RouteCollection();
        $routes->add('x', new Route('/{x<[^/]+>?}'));
        $routes->add('any', new Route('/{p<.*>}'));

        return 'any' === self::reached($routes, 'POST', '//');
    }

    /**
     * Whether the matcher redirects a request for its trailing slash to a
     * route on another scheme where a route after it reads the new path for
     * its own slash. symfony/routing does since 6.4.49, 7.4.22 and 8.1.10,
     * never on 8.0: before, it answers 404. The later route takes the
     * request on none.
     */
    public static function redirectsTheSlashPastARouteOnAnotherScheme(): bool
    {
        $routes = new RouteCollection();
        $routes->add('https', new Route('/{x<[^/]+>}/', schemes: ['https']));
        $routes->add('http', new Route('/{x<[^/]+>}', schemes: ['http']));

        return 'https' === self::reached($routes, 'GET', '/a');
    }

    /**
     * The route a request reaches: the route of the redirect when the
     * matcher redirects, null when no route takes the request.
     *
     * @param array<mixed>|RouteCollection $routes the routes, or what the dumper compiled of them
     */
    public static function reached(array|RouteCollection $routes, string $method, string $path, string $scheme = 'http', string $host = 'localhost'): ?string
    {
        try {
            $route = self::match($routes, $method, $path, $scheme, $host)['_route'] ?? null;
        } catch (RoutingException) {
            return null;
        }

        return \is_string($route) ? $route : null;
    }

    /**
     * Whether the matcher takes the request as is for the route: it neither
     * redirects it nor passes it on.
     *
     * @param array<mixed>|RouteCollection                                      $routes  the routes, or what the dumper compiled of them
     * @param array{method: string, scheme: string, host: string, path: string} $request
     */
    public static function serves(array|RouteCollection $routes, string $route, array $request): bool
    {
        try {
            $answer = self::match($routes, $request['method'], $request['path'], $request['scheme'], $request['host']);
        } catch (RoutingException) {
            return false;
        }

        return $route === ($answer['_route'] ?? null) && !isset($answer['_redirect']);
    }

    /**
     * How the matcher answers a request: "redirect" to a route, "match" of
     * one as is, "405" when a route takes the path for other methods alone,
     * or "404" when no route takes it.
     *
     * @param array<mixed>|RouteCollection $routes the routes, or what the dumper compiled of them
     */
    public static function answer(array|RouteCollection $routes, string $method, string $path, string $scheme = 'http'): string
    {
        try {
            return isset(self::match($routes, $method, $path, $scheme, 'localhost')['_redirect']) ? 'redirect' : 'match';
        } catch (MethodNotAllowedException) {
            return '405';
        } catch (RoutingException) {
            return '404';
        }
    }

    /**
     * @param array<mixed>|RouteCollection $routes
     *
     * @throws RoutingException When no route takes the request
     *
     * @return array<mixed>
     */
    private static function match(array|RouteCollection $routes, string $method, string $path, string $scheme, string $host): array
    {
        $compiled = $routes instanceof RouteCollection ? (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes() : $routes;
        $matcher = new class($compiled, new RequestContext(method: $method, host: $host, scheme: $scheme)) extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface {
            /**
             * @return array{_route: string, _redirect: string}
             */
            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                return ['_route' => $route, '_redirect' => $path];
            }
        };

        // The path is the one a route reads, as the analyzer gives it: the
        // matcher decodes the path of a request, so a "%" reaches it encoded.
        return $matcher->match(str_replace('%', '%25', $path));
    }
}
