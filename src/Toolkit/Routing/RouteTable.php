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
 * The routes of an application in the order its router tries them, and
 * how that router reads a request: what the conflict analysis needs to
 * tell which route takes it.
 *
 * Symfony's compiled matcher reads the trailing slash of a path as part of
 * it: it takes the path as is, redirects a GET or HEAD request to the path
 * with or without the slash, or passes the request on, as the releases of
 * symfony/routing differ on (the three flags read on the release
 * installed). It sorts the routes by their host, and gives the matcher
 * the reachability analysis checks its examples on. Laravel's router
 * trims every written trailing slash off the path, then decodes it and
 * matches a route, and redirects none: a path ending on an encoded slash,
 * %2F, reaches a route that matches the slash.
 *
 * @internal
 */
final class RouteTable
{
    /**
     * @param list<RouteDefinition> $routes                     in the order they were declared
     * @param bool                  $readsTheSlash              whether the router reads the trailing slash of a path, as Symfony's compiled matcher does, rather than trim it off
     * @param bool                  $trimsEveryTrailingSlash    whether it trims every trailing slash of a request off before it looks a route up by its path
     * @param bool                  $readsTwoSlashesForTheSlash whether it reads a path ending on two slashes for the slash of a route ending on a variable
     * @param bool                  $sortsByHost                whether it sorts the routes by their host, and may try a later one first
     * @param bool                  $groupsHostsOnAnyVariable   whether it groups the routes on any variable of their host
     * @param RouteMatcher|null     $matcher                    the matcher the framework runs, null when there is none to ask
     * @param bool                  $takesHeadWithGet           whether a route for GET takes a HEAD request too, as Symfony's matchers send it; false where a route takes the methods it lists alone
     */
    public function __construct(
        public readonly array $routes,
        public readonly bool $readsTheSlash = true,
        public readonly bool $trimsEveryTrailingSlash = false,
        public readonly bool $readsTwoSlashesForTheSlash = false,
        public readonly bool $sortsByHost = true,
        public readonly bool $groupsHostsOnAnyVariable = false,
        public readonly ?RouteMatcher $matcher = null,
        public readonly bool $takesHeadWithGet = true,
    ) {}

    /**
     * The routes of a router that tries them in their order on the path
     * with its trailing slashes trimmed off, as Laravel's does: a route
     * for GET lists HEAD there, and a route a later one took HEAD from
     * takes no HEAD request.
     *
     * @param list<RouteDefinition> $routes
     */
    public static function trimmingTheSlash(array $routes): self
    {
        return new self($routes, readsTheSlash: false, sortsByHost: false, takesHeadWithGet: false);
    }
}
