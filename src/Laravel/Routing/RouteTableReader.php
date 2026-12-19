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

namespace PHPRegex\Laravel\Routing;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\RouteCollectionInterface;
use PHPRegex\Toolkit\Routing\RouteDefinition;
use PHPRegex\Toolkit\Routing\RouteTable;

/**
 * The routes of the application as the conflict analysis reads them, in
 * the order Laravel's router tries them, the fallback routes last. The
 * router compiles each route with symfony/routing's compiler, its where()
 * constraints as requirements, and matches the path with its trailing
 * slashes trimmed off; it takes a request on the route's methods, on HTTP
 * alone for an http route and on HTTPS alone for a secure one, and on its
 * domain.
 *
 * The router keeps one route for each method, domain and path: a later
 * route on the same three replaces the earlier one for that method, and
 * is tried in the place the first route of that method, domain and path
 * held. A route is read for the methods it keeps, once for each place it
 * is tried in, and a route that kept none is left out: the router tries it
 * for no request. The compiled matcher of route:cache replaces none: it
 * tries every route the collection lists, in that order, on the schemes
 * the compiled route holds.
 *
 * @internal
 */
final class RouteTableReader
{
    public static function read(RouteCollectionInterface $collection): RouteTable
    {
        $routes = array_values($collection->getRoutes());
        $pieces = [];
        $cached = !$collection instanceof RouteCollection;
        if ($cached) {
            foreach ($routes as $index => $route) {
                $pieces[] = [$route->isFallback, $index, $index, $route, self::methodsOf($route)];
            }
        } else {
            // The router tries each method in the order of its table.
            // Laravel 10 keys the list by the last method and the path: a
            // later route with that key takes the slot of the earlier one,
            // which the tables of its other methods may still hold.
            $tables = [];
            foreach ($collection->getRoutesByMethod() as $method => $table) {
                foreach (\is_array($table) ? $table : [] as $key => $route) {
                    if ($route instanceof Route) {
                        $tables[(string) $method][(string) $key] = $route;
                        if (!\in_array($route, $routes, true)) {
                            $routes[] = $route;
                        }
                    }
                }
            }
            // The place of each method, domain and path: the first route
            // the collection lists with them, which holds the place of the
            // first route declared with them.
            $places = [];
            foreach ($routes as $index => $route) {
                foreach (self::methodsOf($route) as $method) {
                    $places[$method][self::keyOf($route)] ??= [$index, 0];
                }
            }
            // A place that does not move on along the table of its method
            // goes right after the one before.
            $placed = [];
            foreach ($tables as $method => $table) {
                $last = [];
                foreach ($table as $key => $route) {
                    $place = $places[$method][$key] ?? [(int) array_search($route, $routes, true), 0];
                    $before = $last[(int) $route->isFallback] ?? null;
                    if (null !== $before && $place <= $before) {
                        $place = [$before[0], $before[1] + 1];
                    }
                    $last[(int) $route->isFallback] = $place;
                    $placed[spl_object_id($route)][$method] = $place;
                }
            }

            foreach ($routes as $index => $route) {
                $methodsByPlace = [];
                foreach (self::methodsOf($route) as $method) {
                    $place = $placed[spl_object_id($route)][$method] ?? null;
                    if (null !== $place) {
                        $methodsByPlace[$place[0].'.'.$place[1]] ??= [$place, []];
                        $methodsByPlace[$place[0].'.'.$place[1]][1][] = $method;
                    }
                }
                foreach ($methodsByPlace as [$place, $methods]) {
                    $pieces[] = [$route->isFallback, $place, $index, $route, $methods];
                }
            }
        }

        // The fallback routes last, then each route in its place; two
        // routes in one place share no method, and keep the order listed.
        usort($pieces, static fn (array $left, array $right): int => [$left[0], $left[1], $left[2]] <=> [$right[0], $right[1], $right[2]]);

        return RouteTable::trimmingTheSlash(array_map(static fn (array $piece): RouteDefinition => self::definition($piece[3], $piece[4], $cached), $pieces));
    }

    /**
     * @return list<string>
     */
    private static function methodsOf(Route $route): array
    {
        return array_values(array_filter($route->methods(), \is_string(...)));
    }

    /**
     * What the router keys a route by, beside its method.
     */
    private static function keyOf(Route $route): string
    {
        return ($route->getDomain() ?? '').$route->uri();
    }

    /**
     * @param list<string> $methods the methods the router tries the route for
     * @param bool         $cached  whether the compiled matcher of route:cache tries it
     */
    private static function definition(Route $route, array $methods, bool $cached): RouteDefinition
    {
        $name = $route->getName() ?? $route->uri();
        $path = '/'.ltrim($route->uri(), '/');

        try {
            $symfonyRoute = $route->toSymfonyRoute();
            $compiled = $symfonyRoute->compile();
        } catch (\Throwable $exception) {
            // A boundary: the route and its compiler belong to the
            // application, and whatever they throw only skips that route.
            return RouteDefinition::uncompiled($name, $path, $exception->getMessage());
        }

        // The compiled route lists its tokens last first: a variable token
        // holds its requirement, then its name.
        $tokens = $compiled->getTokens();
        $last = $tokens[0] ?? null;
        $endVariable = \is_array($last) && \is_string($last[2] ?? null) && \is_string($last[3] ?? null) ? [$last[3], $last[2]] : null;
        $lastRequirement = null;
        foreach ($tokens as $token) {
            if (\is_array($token) && 'variable' === ($token[0] ?? null) && \is_string($token[2] ?? null)) {
                $lastRequirement = $token[2];

                break;
            }
        }
        $requirements = [];
        foreach ($symfonyRoute->getRequirements() as $variable => $requirement) {
            if (\is_string($requirement)) {
                $requirements[(string) $variable] = $requirement;
            }
        }

        return new RouteDefinition(
            $name,
            $path,
            $compiled->getRegex(),
            $compiled->getStaticPrefix(),
            $lastRequirement,
            $endVariable,
            null !== $endVariable && $symfonyRoute->hasDefault($endVariable[0]),
            $route->getDomain() ?? '',
            $compiled->getHostRegex(),
            $requirements,
            $methods,
            // The router checks the scheme itself; the compiled matcher
            // checks the schemes the compiled route holds, none before
            // Laravel 13.
            $cached ? array_values($symfonyRoute->getSchemes()) : match (true) {
                $route->httpOnly() => ['http'],
                $route->secure() => ['https'],
                default => [],
            },
        );
    }
}
