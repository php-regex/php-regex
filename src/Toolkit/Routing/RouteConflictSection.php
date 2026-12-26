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

use PHPRegex\Toolkit\Report\AnalysisIssue;
use PHPRegex\Toolkit\Report\AnalysisNotice;
use PHPRegex\Toolkit\Report\CheckOutcome;
use PHPRegex\Toolkit\Report\IssueDetail;
use PHPRegex\Toolkit\Report\ReportSection;

/**
 * The "Routes" section the regex:routes of both bridges, and Symfony's
 * regex:analyze, print: the counts, the shadowed routes, the overlaps when
 * asked for, the routes several earlier ones shadow together when asked
 * for, the suggestions, and the debug rows.
 *
 * @internal
 *
 * @phpstan-import-type RouteConflict from RouteConflictReport
 * @phpstan-import-type RouteDescriptor from RouteConflictReport
 * @phpstan-import-type RoutePairSkip from RouteConflictReport
 * @phpstan-import-type RouteReach from RouteReachabilityReport
 */
final class RouteConflictSection
{
    public const ID = 'routes';

    private const ARROW_LABEL = "\u{21B3}";

    public function __construct(private readonly RouteConflictSuggestionBuilder $suggestionBuilder = new RouteConflictSuggestionBuilder()) {}

    /**
     * The section of a router with no route.
     */
    public static function noRoutes(): ReportSection
    {
        return new ReportSection(
            self::ID,
            'Routes',
            meta: ['Routes' => 0],
            summary: [
                new AnalysisNotice(CheckOutcome::Pass, 'No routes found.'),
            ],
        );
    }

    /**
     * @param bool                         $includeOverlaps whether the overlaps are listed, or only counted
     * @param bool                         $debug           whether the debug rows are given
     * @param RouteReachabilityReport|null $reachability    the routes several earlier ones shadow together, when asked for
     */
    public function build(RouteConflictReport $report, bool $includeOverlaps, bool $debug = false, ?RouteReachabilityReport $reachability = null): ReportSection
    {
        $meta = [
            'Routes' => $report->stats['routes'],
            'Mode' => $includeOverlaps ? 'Shadowed + overlaps' : 'Shadowed only',
            'Shadowed' => $report->stats['shadowed'],
            'Overlaps' => $report->stats['overlaps'],
        ];

        $warnings = $this->buildWarnings($report);
        $summary = $this->buildSummary($report, $includeOverlaps);

        $issues = [];
        foreach ($report->conflicts as $conflict) {
            $issues[] = $this->buildIssue($conflict);
        }

        if (null !== $reachability) {
            $meta['Shadowed together'] = $reachability->stats['cumulative'];
            $cumulative = $reachability->cumulativelyShadowed();
            // A route one earlier route shadows alone has its verdict.
            $shadowed = [];
            foreach ($report->conflicts as $conflict) {
                if ('shadowed' === $conflict['type']) {
                    $shadowed[$conflict['conflict']['index']] = true;
                }
            }

            $notCompared = array_values(array_filter($reachability->notCompared(), static fn (array $route): bool => !isset($shadowed[$route['index']])));
            if ([] !== $notCompared) {
                $warnings[] = AnalysisNotice::naming('%d routes could not be compared with the routes before them all together', array_map(self::routeName(...), $notCompared));
            }

            $everyRouteCompared = [] === $notCompared && [] === $report->skippedRoutes && [] === $report->routesWithUnsupportedHosts;
            // A route shadowed together is a conflict: the summary does not
            // say beside it that none was detected.
            $summary = [
                ...([] !== $cumulative && 0 === $report->stats['shadowed'] + $report->stats['overlaps'] ? [] : $summary),
                ...$this->buildReachabilitySummary($reachability, $everyRouteCompared),
            ];
            foreach ($cumulative as $route) {
                $issues[] = $this->buildReachabilityIssue($route);
            }
        }

        $suggestions = [];
        if ([] !== $report->conflicts) {
            $suggestions = $this->suggestionBuilder->collect($report->conflicts);
        }

        $rows = [];
        if ($debug) {
            $rows = [
                'Pairs total' => $report->stats['pairs_total'] ?? 0,
                'Pairs filtered (methods)' => $report->stats['pairs_filtered_methods'] ?? 0,
                'Pairs filtered (schemes)' => $report->stats['pairs_filtered_schemes'] ?? 0,
                'Pairs filtered (prefix)' => $report->stats['pairs_filtered_prefix'] ?? 0,
                'Host checks' => $report->stats['host_checks'] ?? 0,
                'Host checks skipped' => $report->stats['host_skipped'] ?? 0,
                'Host intersections' => $report->stats['host_intersections'] ?? 0,
                'Path intersections' => $report->stats['path_intersections'] ?? 0,
                'Path subset checks' => $report->stats['path_subsets'] ?? 0,
                'Pairs skipped (complexity)' => $report->stats['skipped_pairs'] ?? 0,
            ];
            if (null !== $reachability) {
                $rows['Reachability pairs compared'] = $reachability->stats['pairs_compared'];
                $rows['Reachability routes refused'] = $reachability->stats['refused'];
            }
            foreach ($report->skippedRoutes as $skip) {
                $rows['Skipped route '.$skip['route']] = $skip['reason'];
            }
            foreach ($report->skippedPairs as $pair) {
                $rows['Skipped pair '.self::pairName($pair)] = $pair['reason'];
            }
        }

        return new ReportSection(
            self::ID,
            'Routes',
            $meta,
            $summary,
            $warnings,
            $issues,
            $suggestions,
            $rows,
        );
    }

    /**
     * @return array<int, AnalysisNotice>
     */
    private function buildWarnings(RouteConflictReport $report): array
    {
        $warnings = [];

        if ([] !== $report->skippedRoutes) {
            $warnings[] = new AnalysisNotice(
                CheckOutcome::Warn,
                \sprintf('%d routes skipped due to unsupported regex features.', \count($report->skippedRoutes)),
            );
        }

        if ([] !== $report->skippedPairs) {
            $warnings[] = AnalysisNotice::naming('%d pairs of routes could not be compared', array_map(self::pairName(...), $report->skippedPairs), $report->stats['pairs_not_compared'] ?? null);
        }

        if ([] !== $report->routesWithConditions) {
            $warnings[] = new AnalysisNotice(
                CheckOutcome::Warn,
                \sprintf(
                    '%d routes use conditions; conditions are not evaluated during analysis.',
                    \count(array_unique($report->routesWithConditions)),
                ),
            );
        }

        if ([] !== $report->routesWithUnsupportedHosts) {
            $warnings[] = new AnalysisNotice(
                CheckOutcome::Warn,
                \sprintf(
                    '%d routes use host requirements that could not be analyzed.',
                    \count(array_unique($report->routesWithUnsupportedHosts)),
                ),
            );
        }

        return $warnings;
    }

    /**
     * @return array<int, AnalysisNotice>
     */
    private function buildSummary(RouteConflictReport $report, bool $includeOverlaps): array
    {
        $summary = [];
        $shadowed = $report->stats['shadowed'];
        $overlaps = $report->stats['overlaps'];

        if (0 === $shadowed && 0 === $overlaps) {
            $summary[] = [] === $report->skippedRoutes && [] === $report->skippedPairs && [] === $report->routesWithUnsupportedHosts
                ? new AnalysisNotice(CheckOutcome::Pass, 'No route conflicts detected.')
                : new AnalysisNotice(CheckOutcome::Warn, 'No route conflicts detected, but not every route could be compared.');

            return $summary;
        }

        if ($shadowed > 0) {
            $summary[] = new AnalysisNotice(
                CheckOutcome::Fail,
                \sprintf('%d shadowed routes detected.', $shadowed),
            );
        }

        if ($overlaps > 0) {
            $suffix = $includeOverlaps ? 'Listed below.' : 'Use --show-overlaps to include them.';
            $summary[] = new AnalysisNotice(
                CheckOutcome::Warn,
                \sprintf('%d overlapping routes detected. %s', $overlaps, $suffix),
            );
        }

        return $summary;
    }

    /**
     * @phpstan-param RoutePairSkip $pair
     */
    private static function pairName(array $pair): string
    {
        return self::routeName($pair['route']).' with '.self::routeName($pair['conflict']);
    }

    /**
     * @phpstan-param RouteDescriptor|RouteReach $route
     */
    private static function routeName(array $route): string
    {
        return \sprintf('%s (#%d)', $route['name'], $route['index']);
    }

    /**
     * @param bool $everyRouteCompared whether each route was compared with every earlier one that may take its requests, or proved reachable
     *
     * @return list<AnalysisNotice>
     */
    private function buildReachabilitySummary(RouteReachabilityReport $report, bool $everyRouteCompared): array
    {
        $count = $report->stats['cumulative'];
        if (0 === $count) {
            return [$everyRouteCompared
                ? new AnalysisNotice(CheckOutcome::Pass, 'No route is shadowed by several earlier routes together.')
                : new AnalysisNotice(CheckOutcome::Warn, 'No route is shadowed by several earlier routes together, but not every route could be compared.')];
        }

        return [new AnalysisNotice(CheckOutcome::Fail, \sprintf('%d routes shadowed by several earlier routes together.', $count))];
    }

    /**
     * The analysis proves that the earlier routes take every request of
     * the route together, none of them alone as it reads them. A route the
     * matcher shows alone taking one of them first is named alone, and may
     * take more of them than the analysis reads: one that takes as is a
     * path whose slash PCRE captured.
     *
     * @phpstan-param RouteReach $route
     */
    private function buildReachabilityIssue(array $route): AnalysisIssue
    {
        $names = [];
        $details = [new IssueDetail('Route', $route['path'])];
        foreach ($route['takenBy'] as $earlier) {
            $names[] = \sprintf('%s (#%d)', $earlier['name'], $earlier['index']);
            $request = $earlier['example'];
            $details[] = new IssueDetail('Taken by', \sprintf('%s (#%d) %s: %s %s://%s%s', $earlier['name'], $earlier['index'], $earlier['path'], $request['method'], $request['scheme'], '' === $request['host'] ? 'any-host' : $request['host'], $request['path']));
        }

        return new AnalysisIssue(
            'shadowed',
            CheckOutcome::Fail,
            \sprintf('%s (#%d) %s %s', $route['name'], $route['index'], self::ARROW_LABEL, implode(' + ', $names)),
            $details,
            1 === \count($names) ? [
                'No earlier route takes every request of this one as the analysis reads the routes, but several together do: it is unreachable.',
                'The matcher shows the route named taking a request of this one first, and it may take more of them than the analysis reads.',
            ] : ['No earlier route takes every request of this one, but together they do: it is unreachable.'],
        );
    }

    /**
     * @phpstan-param RouteConflict $conflict
     */
    private function buildIssue(array $conflict): AnalysisIssue
    {
        $route = $conflict['route'];
        $other = $conflict['conflict'];
        $type = $conflict['type'];

        $severity = 'shadowed' === $type ? CheckOutcome::Fail : CheckOutcome::Warn;
        $title = \sprintf(
            '%s (#%d) %s %s (#%d)',
            $route['name'],
            $route['index'],
            self::ARROW_LABEL,
            $other['name'],
            $other['index'],
        );

        $details = [
            new IssueDetail('Route', $route['path']),
            new IssueDetail('Conflict', $other['path']),
            new IssueDetail('Scope', $this->formatScope($conflict['methods'], $conflict['schemes'])),
        ];

        if (null !== $conflict['example']) {
            $details[] = new IssueDetail('Example', $conflict['example'], 'example');
        }

        return new AnalysisIssue(
            $type,
            $severity,
            $title,
            $details,
            $conflict['notes'],
        );
    }

    /**
     * @param array<int, string> $methods
     * @param array<int, string> $schemes
     */
    private function formatScope(array $methods, array $schemes): string
    {
        if ([] === $methods && [] === $schemes) {
            return 'any';
        }

        $parts = [];
        if ([] !== $methods) {
            $parts[] = implode('|', $methods);
        }
        if ([] !== $schemes) {
            $parts[] = implode('|', $schemes);
        }

        return implode(' • ', $parts);
    }
}
