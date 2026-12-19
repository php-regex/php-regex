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
use PHPRegex\Toolkit\Routing\RouteDefinition;
use PHPRegex\Toolkit\Routing\RouteTable;

/**
 * The routes of the application as the conflict analysis reads them, in
 * the order Laravel's router tries them: the order the collection lists
 * them, the order they were declared (the routes on a domain first, on the
 * releases that try them first), the fallback routes last; the compiled
 * matcher of route:cache keeps that order. The router compiles each route with
 * symfony/routing's compiler, its where() constraints as requirements, and
 * matches the path with its trailing slashes trimmed off; it takes a
 * request on the route's methods, on HTTP alone for an http route and on
 * HTTPS alone for a secure one, and on its domain.
 *
 * @internal
 */
final class RouteTableReader
{
    /**
     * @param iterable<Route> $routes
     */
    public static function read(iterable $routes): RouteTable
    {
        $tried = $fallbacks = [];
        foreach ($routes as $route) {
            if ($route->isFallback) {
                $fallbacks[] = self::definition($route);
            } else {
                $tried[] = self::definition($route);
            }
        }

        return RouteTable::trimmingTheSlash([...$tried, ...$fallbacks]);
    }

    private static function definition(Route $route): RouteDefinition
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
            array_values(array_filter($route->methods(), \is_string(...))),
            match (true) {
                $route->httpOnly() => ['http'],
                $route->secure() => ['https'],
                default => [],
            },
        );
    }
}
