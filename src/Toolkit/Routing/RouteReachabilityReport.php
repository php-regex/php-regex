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

namespace PHPRegex\Toolkit\Routing;

/**
 * The requests each route keeps once the routes the matcher tries before
 * it have taken theirs: a route no request reaches is unreachable, by one
 * earlier route or only by several together. A route is "reachable" past
 * what the earlier ones it was compared with take for certain:
 * "notCompared" names the others, those that may take more, and the later
 * ones the matcher may try first, which may take its requests too: the
 * first hundred of them.
 *
 * @phpstan-type RouteReach array{
 *     name: string,
 *     index: int,
 *     path: string,
 *     reachable: bool|null,
 *     example: array{method: string, scheme: string, host: string, path: string}|null,
 *     takenBy: list<array{name: string, index: int, path: string, example: array{method: string, scheme: string, host: string, path: string}}>,
 *     cumulative: bool,
 *     refused: string|null,
 *     notCompared: list<array{name: string, index: int, path: string}>,
 * }
 *
 * @internal
 */
final class RouteReachabilityReport
{
    /**
     * @param list<RouteReach>   $routes every route read, in the order the matcher tries them
     * @param array<string, int> $stats
     */
    public function __construct(public readonly array $routes, public readonly array $stats) {}

    /**
     * @return list<RouteReach>
     */
    public function unreachable(): array
    {
        return array_values(array_filter($this->routes, static fn (array $route): bool => false === $route['reachable']));
    }

    /**
     * The routes no earlier route alone shadows, only several together.
     *
     * @return list<RouteReach>
     */
    public function cumulativelyShadowed(): array
    {
        return array_values(array_filter($this->routes, static fn (array $route): bool => $route['cumulative']));
    }

    /**
     * The routes that may be unreachable for another one they were not
     * compared with. The matcher settles it for a route with an example,
     * which it serves, and the other routes do for an unreachable one. The
     * report of the pairs may settle it too, for a route one earlier route
     * shadows alone.
     *
     * @return list<RouteReach>
     */
    public function notCompared(): array
    {
        return array_values(array_filter($this->routes, static fn (array $route): bool => [] !== $route['notCompared'] && false !== $route['reachable'] && null === $route['example']));
    }
}
