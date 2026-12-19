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
 * The matcher a framework runs on its routes, asked for the route it
 * answers a request with: the reachability analysis checks on it the
 * example it gives of a route, and the earlier route it names as taking a
 * request first.
 *
 * @internal
 */
interface RouteMatcher
{
    /**
     * The route the matcher answers the request with, null when it takes
     * it for none, and whether it redirects the request to that route
     * rather than take it as is.
     *
     * @param array{method: string, scheme: string, host: string, path: string} $request
     *
     * @return array{string|null, bool}
     */
    public function answer(array $request): array;

    /**
     * The matcher of the same routes, the named route's condition read as
     * holding and every other one as not; null when the framework refuses
     * the routes.
     */
    public function holding(string $name): ?self;

    /**
     * The matcher of the routes but the ones named, the condition of the
     * route given read as holding; null when the framework refuses them.
     *
     * @param list<string> $names
     */
    public function without(array $names, string $holding): ?self;
}
