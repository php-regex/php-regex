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

use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Text\Ascii;

/**
 * @internal
 *
 * @phpstan-import-type RouteDescriptor from RouteConflictReport
 * @phpstan-import-type RouteConflict from RouteConflictReport
 */
final class RouteConflictSuggestionBuilder
{
    /**
     * @param PcreEngine $engine Runs a route's pattern on the example that conflicts
     */
    public function __construct(private readonly PcreEngine $engine = new PcreEngine()) {}

    /**
     * @phpstan-param array<RouteConflict> $conflicts
     *
     * @return array<int, string>
     */
    public function collect(array $conflicts): array
    {
        $suggestions = [];

        foreach ($conflicts as $conflict) {
            $route = $conflict['route'];
            $other = $conflict['conflict'];
            $shadowed = 'shadowed' === $conflict['type'];

            // Whichever of two routes differing by a trailing slash comes
            // first takes the GET requests of the other: the order cannot
            // serve both.
            if ($conflict['redirected']) {
                $suggestions[\sprintf(
                    'Give "%s" and "%s" paths that differ by more than a trailing slash: "%s" answers the GET and HEAD requests of "%s" that differ from its paths by the slash.',
                    $route['name'],
                    $other['name'],
                    $route['name'],
                    $other['name'],
                )] = true;

                continue;
            }

            // A route with no variable declared after one tried with a
            // regex is looked up first all the same: a reorder changes
            // nothing.
            if ($route['index'] > $other['index']) {
                $suggestions[\sprintf(
                    'Give "%s" and "%s" paths that do not overlap: "%s" has no variable, and the router looks it up by its path before it tries "%s" with a regex, whatever their order.',
                    $route['name'],
                    $other['name'],
                    $route['name'],
                    $other['name'],
                )] = true;

                continue;
            }

            // Moved first, the later route is reached: the reorder serves
            // both unless it then takes every request of the earlier one,
            // a duplicate, or one whose paths it matches or redirects.
            if (!$conflict['laterFirstTakesEarlier']) {
                $suggestions[\sprintf(
                    'Reorder routes: move "%s" before "%s".',
                    $other['name'],
                    $route['name'],
                )] = true;
            }

            // Two routes on the same paths that each keep some requests
            // are no duplicates.
            if ($shadowed && $conflict['equivalent']) {
                $suggestions[\sprintf(
                    'Merge duplicate routes: "%s" and "%s" match the same paths.',
                    $route['name'],
                    $other['name'],
                )] = true;
            }

            foreach ($this->suggestRequirementFixes($route, $other, $conflict['example']) as $suggestion) {
                $suggestions[$suggestion] = true;
            }
        }

        return array_keys($suggestions);
    }

    /**
     * @phpstan-param RouteDescriptor $route
     * @phpstan-param RouteDescriptor $other
     *
     * @return array<int, string>
     */
    private function suggestRequirementFixes(array $route, array $other, ?string $example): array
    {
        if (null === $example || '' === $example) {
            return [];
        }

        $variables = $this->extractRouteVariables($route['pathPattern'], $example);
        if ([] === $variables || [] === $other['staticSegments']) {
            return [];
        }

        $suggestions = [];
        $staticLookup = array_fill_keys($other['staticSegments'], true);

        foreach ($variables as $name => $value) {
            if ('' === $value || !isset($staticLookup[$value])) {
                continue;
            }

            $patternExample = $this->suggestRequirementPattern($name);
            if (null !== $patternExample) {
                $suggestions[] = \sprintf(
                    'Add a requirement for {%s} in "%s" (e.g. "%s").',
                    $name,
                    $route['name'],
                    $patternExample,
                );

                continue;
            }

            $suggestions[] = \sprintf(
                'Add a requirement for {%s} in "%s" to avoid matching "%s".',
                $name,
                $route['name'],
                $value,
            );
        }

        return $suggestions;
    }

    /**
     * @return array<string, string>
     */
    private function extractRouteVariables(string $pattern, string $example): array
    {
        $match = $this->engine->match($pattern, $example);
        if (true !== $match->matched) {
            return [];
        }

        $variables = [];
        foreach ($match->groups as $key => $value) {
            // The value half guards the capture shapes the engine's match()
            // fills under other flags; this caller passes none, so only the
            // key half ever fires here.
            if (!\is_string($key) || !\is_string($value)) {
                continue;
            }
            $variables[$key] = $value;
        }

        return $variables;
    }

    private function suggestRequirementPattern(string $variable): ?string
    {
        $normalized = Ascii::lower($variable);

        if ('uuid' === $normalized || str_contains($normalized, 'uuid')) {
            return '[0-9a-fA-F-]{36}';
        }

        if ('id' === $normalized || str_ends_with($normalized, 'id')) {
            return '\d+';
        }

        if (str_contains($normalized, 'slug')) {
            return '[a-z0-9-]+';
        }

        if (str_contains($normalized, 'locale')) {
            return '[a-z]{2}';
        }

        return null;
    }
}
