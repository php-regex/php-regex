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
 * @internal
 *
 * @phpstan-type RouteDescriptor array{name: string, path: string, static: bool, pathPattern: string, slashPattern: string, getPattern: string, redirectPattern: string, slashesPassedOn: string|null, lastRequirement: string|null, lastVariableOptional: bool, capturesTheSlash: bool, staticPrefix: string, staticSegments: array<int, string>, methods: array<int, string>, schemes: array<int, string>, host: string, hostPattern: string, hasHostRequirement: bool, hostUnsupported: bool, looseHostVariables: list<int>, hasCondition: bool, index: int}
 * @phpstan-type RouteConflict array{
 *     route: RouteDescriptor,
 *     conflict: RouteDescriptor,
 *     type: string,
 *     example: ?string,
 *     equivalent: bool,
 *     methods: array<int, string>,
 *     schemes: array<int, string>,
 *     notes: array<int, string>,
 *     redirected: bool,
 *     laterFirstTakesEarlier: bool,
 * }
 * @phpstan-type RouteSkip array{route: string, reason: string}
 * @phpstan-type RoutePairSkip array{route: RouteDescriptor, conflict: RouteDescriptor, reason: string}
 */
final class RouteConflictReport
{
    /**
     * @param array<RouteConflict> $conflicts
     * @param array<RouteSkip>     $skippedRoutes
     * @param array<string, int>   $stats
     * @param array<int, string>   $routesWithConditions
     * @param array<int, string>   $routesWithUnsupportedHosts
     * @param list<RoutePairSkip>  $skippedPairs               the first hundred pairs left without a verdict, the route tried first before the
     *                                                         other, and why. $stats['pairs_not_compared'] counts them all, and $stats['skipped_pairs']
     *                                                         more: also the pairs on hosts the solver gave up on, decided on their paths, and those
     *                                                         that share no path
     */
    public function __construct(
        public readonly array $conflicts,
        public readonly array $skippedRoutes,
        public readonly array $stats,
        public readonly array $routesWithConditions,
        public readonly array $routesWithUnsupportedHosts,
        public readonly array $skippedPairs = [],
    ) {}
}
