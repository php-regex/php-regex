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

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Minimization\MinimizationAlgorithm;
use PHPRegex\Automata\Model\Dfa;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Ordered\FirstMatchCandidate;
use PHPRegex\Automata\Ordered\FirstMatchCell;
use PHPRegex\Automata\Ordered\FirstMatchPartition;
use PHPRegex\Automata\Solver\InMemoryDfaCache;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Bytes;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\BoundedList;

/**
 * Detects route conflicts with the PHPRegex automata: the routes an
 * earlier route shadows, those it overlaps, and those several earlier
 * routes shadow together, as the router of the table reads a request.
 * Symfony's and Laravel's regex:routes both run it, each on its routes as
 * its bridge maps them (see RouteTable).
 *
 * @internal
 *
 * @phpstan-import-type RouteDescriptor from RouteConflictReport
 * @phpstan-import-type RouteConflict from RouteConflictReport
 * @phpstan-import-type RouteSkip from RouteConflictReport
 * @phpstan-import-type RoutePairSkip from RouteConflictReport
 * @phpstan-import-type RouteReach from RouteReachabilityReport
 */
final class RouteConflictAnalyzer
{
    private const SUPPORTED_FLAGS = ['i', 's', 'u'];

    private const IGNORED_FLAGS = ['D'];

    /**
     * The methods or the schemes of a route that lists some, every one of
     * them empty, as setMethods(['']) does: Symfony's matchers send no
     * request to it, where a route that lists none takes any.
     */
    private const NO_REQUEST = [''];

    /**
     * The requirements of a host variable symfony/routing reads as matching
     * no dot since 6.4.51, 7.4.24 and 8.1.12: word characters, "\d", "\w",
     * classes of them, groups, alternatives and quantifiers.
     */
    private const MATCHES_NO_DOT = '#^(?:[\w|?*+{},:)-]|\((?!\?)|\(\?[:|]|\\\\[dw]|\[(?:\w|\\\\[dw]|(?<=\w)-(?=\w)|(?<=\[)-|-(?=\]))++\])++$#';

    /**
     * How many example requests of a reachable route are drawn at most
     * before none is given: each one the matcher takes elsewhere leaves
     * requests out of the next draw (see requestsLeftOut()). As many draws
     * may name no new route among those that shadow a route together.
     */
    private const EXAMPLE_DRAWS = 3;

    private readonly LanguageSolver $solver;

    /**
     * The routes analyzed, and how their router reads a request.
     */
    private RouteTable $table;

    /**
     * @var array<string, array<string, string>> per pattern, per regex a route reads with its last variable left out, its paths but the paths made only of slashes the route passes on
     */
    private array $slashesKept = [];

    public function __construct(
        private readonly Regex $regex,
        private readonly string $minimizationAlgorithm = 'hopcroft',
        ?LanguageSolver $solver = null,
        private readonly string $determinizationAlgorithm = 'subset_indexed',
    ) {
        $this->solver = $solver ?? new LanguageSolver($this->regex->parser(), new InMemoryDfaCache());
        $this->table = new RouteTable([]);
    }

    public function analyze(RouteTable $table, bool $includeOverlaps = true): RouteConflictReport
    {
        $this->table = $table;
        /** @var array<int, RouteDescriptor> $routes */
        $routes = [];
        $skippedRoutes = [];
        $routesWithConditions = [];
        $routesWithUnsupportedHosts = [];
        $index = 0;

        $options = new SolverOptions(
            matchMode: MatchMode::Full,
            minimizeDfa: false,
            minimizationAlgorithm: $this->resolveMinimizationAlgorithm(),
            determinizationAlgorithm: $this->resolveDeterminizationAlgorithm(),
        );

        foreach ($table->routes as $route) {
            $index++;
            $descriptor = $this->buildDescriptor(
                $route,
                $index,
                $skippedRoutes,
                $routesWithConditions,
                $routesWithUnsupportedHosts,
            );
            if (null !== $descriptor) {
                $routes[] = $descriptor;
            }
        }

        /** @var array<int, RouteConflict> $conflicts */
        $conflicts = [];
        $shadowed = 0;
        $overlaps = 0;
        $equivalent = 0;
        $skippedPairs = 0;
        /** @var BoundedList<RoutePairSkip> $pairsLeft */
        $pairsLeft = new BoundedList();
        $pairsTotal = 0;
        $pairsFilteredMethods = 0;
        $pairsFilteredSchemes = 0;
        $pairsFilteredPrefix = 0;
        $hostChecks = 0;
        $hostSkipped = 0;
        $hostIntersections = 0;
        $pathIntersections = 0;
        $pathSubsets = 0;
        $count = \count($routes);

        // The router tries the routes in the order they were declared and
        // stops at the first match: of two routes sharing a path, the
        // earlier one always wins it. Each pair is therefore read earlier
        // route first, but for a route it looks up by its path, which it
        // reads before any route it tries with a regex, whatever their
        // order: such a pair is read in the matcher's order.
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                [$earlier, $later] = !$routes[$i]['static'] && $routes[$j]['static'] ? [$routes[$j], $routes[$i]] : [$routes[$i], $routes[$j]];
                $pairsTotal++;

                if (!$this->methodsOverlap($earlier['methods'], $later['methods'])) {
                    $pairsFilteredMethods++;

                    continue;
                }

                // The matchers check the trailing slash of a route before
                // its scheme: an earlier route on other schemes still stops
                // the GET and HEAD requests it would redirect, and so does
                // a later one the router may try first.
                $schemesOverlap = $this->schemesOverlap($earlier['schemes'], $later['schemes']);
                if (!$schemesOverlap && !$this->redirects($earlier, $later) && !($this->redirects($later, $earlier) && $this->mayBeTriedFirst($earlier, $later))) {
                    $pairsFilteredSchemes++;

                    continue;
                }

                // A fast reject: two literal prefixes neither of which
                // starts the other cannot begin the same path.
                if (!$this->prefixOverlaps($earlier['staticPrefix'], $later['staticPrefix'])) {
                    $pairsFilteredPrefix++;

                    continue;
                }

                $hostsOverlap = $this->hostsOverlap(
                    $earlier,
                    $later,
                    $options,
                    $skippedPairs,
                    $hostChecks,
                    $hostIntersections,
                    $hostSkipped,
                );
                if (false === $hostsOverlap) {
                    continue;
                }

                if ($this->mayBeTriedFirst($earlier, $later)) {
                    $skippedPairs++;
                    if ($this->mayShareAPath($earlier, $later, $options)) {
                        $pairsLeft->add(['route' => $earlier, 'conflict' => $later, 'reason' => 'The router sorts the routes by their host, and may try the later route first.']);
                    }

                    continue;
                }

                try {
                    $pathIntersections++;
                    // An earlier route that reads "//" for its slash passes
                    // on, for any method, the paths made only of slashes it
                    // reads with its last variable left out: it wins none
                    // of them (see slashForms()).
                    $intersection = $this->solver->intersection($this->withoutTheSlashesPassedOn($earlier['pathPattern'], $earlier['slashesPassedOn']), $later['pathPattern'], $options);
                    // On disjoint schemes, each route keeps the paths both
                    // match for its own scheme: only the redirect is read,
                    // which takes the later route's other paths. The path
                    // the matcher redirects for an earlier route ending on
                    // a variable that may end on the slash is PCRE's
                    // ordered choice, which no language reads: the pair is
                    // left out.
                    if (!$schemesOverlap && self::endsOnAVariable($earlier['path']) && $this->lastVariableMayEndOnTheSlash($earlier, $options)) {
                        $skippedPairs++;
                        if ($this->mayShareAPath($earlier, $later, $options)) {
                            $pairsLeft->add(['route' => $earlier, 'conflict' => $later, 'reason' => 'The router redirects the paths of the earlier route for their trailing slash, and which ones turns on the order PCRE tries its last variable in.']);
                        }

                        continue;
                    }

                    if ($intersection->isEmpty || !$schemesOverlap) {
                        $redirect = $intersection->isEmpty
                            ? $this->redirectConflict($earlier, $later, $options, null === $hostsOverlap)
                            : $this->redirectBesideSharedPaths($earlier, $later, $options, null === $hostsOverlap, $skippedPairs, $pairsLeft);
                        if (null !== $redirect && 'shadowed' === $redirect['type']) {
                            $shadowed++;
                            $conflicts[] = $redirect;
                        } elseif (null !== $redirect) {
                            $overlaps++;
                            if ($includeOverlaps) {
                                $conflicts[] = $redirect;
                            }
                        }

                        continue;
                    }

                    $pathSubsets++;
                    $equivalence = $this->solver->equivalent($earlier['pathPattern'], $later['pathPattern'], $options);
                    $redirectsTheRest = null !== $equivalence->rightOnlyExample && $this->redirectTakesTheRest($earlier, $later, $options);
                    $passesSomeOn = null === $equivalence->rightOnlyExample && $this->passesOnAPathEndingOnTheSlash($earlier, $later, $options);
                    $keepsAPath = null === $equivalence->rightOnlyExample && $this->keepsAPathWithOneMoreSlash($earlier, $later, $options);
                    $laterFirstRedirectsEarlier = null !== $equivalence->leftOnlyExample && $this->redirectsEveryPathOf($later, $earlier, $options);
                } catch (ComplexityException|SemanticErrorException $exception) {
                    $skippedPairs++;
                    $pairsLeft->add(['route' => $earlier, 'conflict' => $later, 'reason' => $exception->getMessage()]);

                    continue;
                }

                // A later route the earlier one matches in part and
                // redirects for the rest is shadowed: a path of it the
                // earlier route does not match is one the redirect takes.
                if ($redirectsTheRest) {
                    $shadowed++;
                    $conflicts[] = $this->redirected($earlier, $later, 'shadowed', $equivalence->rightOnlyExample, null === $hostsOverlap);

                    continue;
                }

                // The later route is shadowed when the earlier one takes
                // every request it takes: every path, and its methods, its
                // schemes and its host. An earlier route whose paths are a
                // strict part of the later one's, or whose requests are all
                // among the later one's, is declared first on purpose, a
                // carve-out: both stay reachable. Any other pair sharing a
                // path overlaps: each route keeps some requests, or may, as
                // PCRE captures the variable the earlier route ends on. So
                // does a later route that keeps a path its regex does not
                // match, the one the "/?" of the dumper ends, and a pair on
                // hosts the analysis did not read, which no verdict calls
                // unreachable or a carve-out.
                $laterPathInEarlier = null === $equivalence->rightOnlyExample;
                $earlierPathInLater = null === $equivalence->leftOnlyExample;
                $laterTakesEarlier = $earlierPathInLater ? $this->takesEveryRequestOf($later, $earlier, $options) : false;
                $earlierTakesLater = $laterPathInEarlier && !$passesSomeOn ? $this->takesEveryRequestOf($earlier, $later, $options) : false;
                $takesEveryRequest = true === $earlierTakesLater;
                // The solver may tell that two hosts share a name, and give
                // up on whether one holds the other.
                $notes = $this->buildNotes($earlier, $later, null === $hostsOverlap || (!$takesEveryRequest && (null === $earlierTakesLater || null === $laterTakesEarlier)));
                if ($takesEveryRequest && !$keepsAPath) {
                    $shadowed++;
                    $conflictType = 'shadowed';
                    if ($equivalence->isEquivalent) {
                        $equivalent++;
                        $notes[] = 'Equivalent route patterns.';
                    }
                    $notes[] = 'Less specific route declared BEFORE more specific route.';
                } elseif (!$takesEveryRequest && (($earlierPathInLater && !$laterPathInEarlier) || true === $laterTakesEarlier)) {
                    // A carve-out, but the earlier route redirects for the
                    // trailing slash a GET or HEAD request of the later one
                    // it does not match: "/admin" before a catch-all takes
                    // "/admin/".
                    try {
                        $lost = $this->redirects($earlier, $later) && !(self::endsOnAVariable($earlier['path']) && $this->lastVariableMayEndOnTheSlash($earlier, $options)) ? $this->lostToTheRedirect($earlier, $later, $options) : null;
                    } catch (ComplexityException $exception) {
                        $skippedPairs++;
                        $pairsLeft->add(['route' => $earlier, 'conflict' => $later, 'reason' => $exception->getMessage()]);
                        $lost = null;
                    }

                    if (null !== $lost) {
                        $overlaps++;
                        if ($includeOverlaps) {
                            $conflicts[] = $this->redirected($earlier, $later, 'overlap', $lost, null === $hostsOverlap);
                        }
                    }

                    continue;
                } elseif (!$takesEveryRequest && $this->passesOnTheExample($earlier, $later, $intersection->example)) {
                    $skippedPairs++;
                    $pairsLeft->add(['route' => $earlier, 'conflict' => $later, 'reason' => 'The router passes on the path both routes match for its trailing slash, and may not pass on every one.']);

                    continue;
                } else {
                    $overlaps++;

                    if (!$includeOverlaps) {
                        continue;
                    }

                    $conflictType = 'overlap';
                    $notes[] = 'The earlier route wins every path both routes match.';
                }

                $conflicts[] = [
                    'route' => $earlier,
                    'conflict' => $later,
                    'type' => $conflictType,
                    'example' => $intersection->example,
                    'equivalent' => $equivalence->isEquivalent,
                    'methods' => $this->intersectMethods($earlier['methods'], $later['methods']),
                    'schemes' => $this->intersectSchemes($earlier['schemes'], $later['schemes']),
                    'notes' => $notes,
                    'redirected' => false,
                    'laterFirstTakesEarlier' => false !== $laterTakesEarlier || $laterFirstRedirectsEarlier,
                ];
            }
        }

        $stats = [
            'routes' => $index,
            'conflicts' => \count($conflicts),
            'shadowed' => $shadowed,
            'overlaps' => $overlaps,
            'equivalent' => $equivalent,
            'skipped_routes' => \count($skippedRoutes),
            'skipped_pairs' => $skippedPairs,
            'pairs_not_compared' => \count($pairsLeft),
            'pairs_total' => $pairsTotal,
            'pairs_filtered_methods' => $pairsFilteredMethods,
            'pairs_filtered_schemes' => $pairsFilteredSchemes,
            'pairs_filtered_prefix' => $pairsFilteredPrefix,
            'host_checks' => $hostChecks,
            'host_skipped' => $hostSkipped,
            'host_intersections' => $hostIntersections,
            'path_intersections' => $pathIntersections,
            'path_subsets' => $pathSubsets,
        ];

        return new RouteConflictReport(
            $conflicts,
            $skippedRoutes,
            $stats,
            array_values(array_unique($routesWithConditions)),
            array_values(array_unique($routesWithUnsupportedHosts)),
            $pairsLeft->items(),
        );
    }

    /**
     * The requests each route keeps once the routes the matcher tries
     * before it have taken theirs. A request is a method, a scheme, a host
     * and a path, joined by a separator past Unicode, never through the
     * text of their patterns; a route keeps the requests its methods
     * (HEAD with GET), schemes, host and path match, and, when it takes
     * GET, takes from the later routes the GET and HEAD requests on any
     * scheme whose path differs from one of its own by the trailing slash,
     * which the matcher redirects to whatever route matches the other. A
     * route several earlier ones shadow together, none of them alone, is
     * one the pairwise analysis cannot see.
     *
     * The routes the matcher looks up by their path come first. A route
     * with a condition, or with a host the analysis cannot read, may take
     * nothing: it shadows no other. An earlier route on a host the matcher
     * may sort after the later one's shadows nothing either, and one the
     * solver gave up on, or read in another encoding, takes nothing: the
     * later routes that may lose a request to one of these name it, as not
     * compared with it, and so do those that may lose one to a route on a
     * host the analysis cannot read, a request it redirects for the slash
     * on any scheme included. So does an earlier route that may lose one to
     * a later route the matcher may try first. A route said reachable also
     * names each earlier one that may take more than it does for certain
     * (see requestsOf()).
     *
     * The example of a reachable route is a request the matcher the
     * framework runs takes as is for it, with no condition holding but the
     * route's own, or none (see servedExample()).
     */
    public function analyzeReachability(RouteTable $table): RouteReachabilityReport
    {
        $this->table = $table;
        $options = new SolverOptions(matchMode: MatchMode::Full, minimizeDfa: false);
        $matcher = $table->matcher;
        $skipped = $conditions = $hosts = [];
        /** @var list<RouteDescriptor> $routes */
        $routes = [];
        $index = 0;
        foreach ($table->routes as $route) {
            $descriptor = $this->buildDescriptor($route, ++$index, $skipped, $conditions, $hosts);
            if (null !== $descriptor) {
                $routes[] = $descriptor;
            }
        }

        usort($routes, static fn (array $left, array $right): int => [!$left['static'], $left['index']] <=> [!$right['static'], $right['index']]);

        $requests = [];
        $candidates = [];
        $kept = [];
        $swapped = [];
        $pairs = 0;
        foreach ($routes as $i => $route) {
            [$requests[$i], $mayTake] = $this->requestsOf($route, $options);
            if (null === $requests[$i]) {
                $candidates[] = null === $mayTake ? null : new FirstMatchCandidate([], rivals: [], mayTake: $mayTake);

                continue;
            }

            $rivals = [];
            for ($j = 0; $j < $i; $j++) {
                $earlier = $routes[$j];
                if (null === $candidates[$j] || !$this->prefixOverlaps($earlier['staticPrefix'], $route['staticPrefix'])) {
                    continue;
                }

                // Either of the two may be the one tried first.
                if ($this->mayBeTriedFirst($earlier, $route)) {
                    $takesFromTheLater = $this->mayTakeFrom($earlier, $route);
                    $takesFromTheEarlier = $this->mayTakeFrom($route, $earlier);
                    if (($takesFromTheLater || $takesFromTheEarlier) && $this->mayShareAHostAndAPath($earlier, $route, $options)) {
                        if ($takesFromTheLater) {
                            $swapped[$i][] = $j;
                        }
                        if ($takesFromTheEarlier) {
                            $swapped[$j][] = $i;
                        }
                    }

                    continue;
                }

                if ($earlier['hasCondition']) {
                    continue;
                }

                $rivals[] = $j;
                $pairs += (int) (null !== $requests[$j]);
            }

            // A path it redirects for the slash is one no later route gets,
            // and one it does not serve either; one the "/?" of the dumper
            // ends after a value ending on the slash is one it may take.
            $kept[$i] = $mayTake[0] ?? [...\array_slice($requests[$i][0], 0, 3), $this->pathsItMayTake($route, $options)];
            $candidates[] = new FirstMatchCandidate($requests[$i], [$kept[$i]], $rivals, $mayTake);
        }

        $partition = new FirstMatchPartition($this->solver, $options);
        $cells = $partition->partition($candidates);

        $reach = [];
        /** @var array<int, array{name: string, index: int, path: string}> $named the entry of each route a later one names, held once */
        $named = [];
        $unreachable = $cumulative = $refused = 0;
        foreach ($routes as $i => $route) {
            $cell = $cells[$i] ?? null;
            if (null === $cell || null === $requests[$i]) {
                continue;
            }

            $takenBy = [];
            foreach ($cell->isShadowedCumulatively() ? $this->requestsTakenTogether($matcher, $i, $cell, $kept[$i] ?? [], $requests, $partition, $routes) : array_map(self::request(...), $cell->takenBy) as $j => $request) {
                $takenBy[] = ['name' => $routes[$j]['name'], 'index' => $routes[$j]['index'], 'path' => $routes[$j]['path'], 'example' => $request];
            }

            $notCompared = [...$cell->notCompared, ...$cell->unread, ...$swapped[$i] ?? []];
            sort($notCompared);
            $notCompared = \array_slice($notCompared, 0, BoundedList::MOST_KEPT);

            $reach[] = [
                'name' => $route['name'],
                'index' => $route['index'],
                'path' => $route['path'],
                'reachable' => $cell->reachable,
                'example' => null === $cell->example ? null : $this->servedExample(
                    $route['hasCondition'] ? $matcher?->holding($route['name']) : $matcher,
                    $route,
                    $cell,
                    $kept[$i] ?? [],
                    $requests,
                    $partition,
                    $routes,
                ),
                'takenBy' => $takenBy,
                'cumulative' => $cell->isShadowedCumulatively(),
                'refused' => $cell->refused,
                'notCompared' => array_map(static function (int $j) use ($routes, &$named): array {
                    return $named[$j] ??= ['name' => $routes[$j]['name'], 'index' => $routes[$j]['index'], 'path' => $routes[$j]['path']];
                }, $notCompared),
            ];
            $unreachable += (int) (false === $cell->reachable);
            $cumulative += (int) $cell->isShadowedCumulatively();
            $refused += (int) (null !== $cell->refused);
        }

        return new RouteReachabilityReport($reach, [
            'routes' => $index,
            'analyzed' => \count($reach),
            'unreachable' => $unreachable,
            'cumulative' => $cumulative,
            'refused' => $refused,
            'skipped_routes' => \count($skipped),
            'pairs_compared' => $pairs,
        ]);
    }

    /**
     * The route as the analysis reads it. Where the router trims the
     * trailing slashes off the path (see RouteTable), a route takes the
     * paths of its regex that end on no slash, and "/": it is read as one
     * whose last variable captures the slash, which takes every path it
     * matches as is and redirects none.
     *
     * @param array<RouteSkip>   $skippedRoutes
     * @param array<int, string> $routesWithConditions
     * @param array<int, string> $routesWithUnsupportedHosts
     *
     * @phpstan-return RouteDescriptor|null
     */
    private function buildDescriptor(
        RouteDefinition $route,
        int $index,
        array &$skippedRoutes,
        array &$routesWithConditions,
        array &$routesWithUnsupportedHosts,
    ): ?array {
        $name = $route->name;
        if (null !== $route->compileError) {
            $skippedRoutes[] = [
                'route' => $name,
                'reason' => 'Route compile failed: '.$route->compileError,
            ];

            return null;
        }

        // A router that trims the written trailing slashes off decodes the
        // path after: an encoded slash, %2F, still ends it, and the route
        // keeps every path its regex matches.
        $pathRegex = $route->regex;

        try {
            $pathNormalization = $this->normalizePattern($pathRegex);
            $lastVariableOptional = $this->table->readsTheSlash && self::lastVariableOptional($route);
            $capturesTheSlash = !$this->table->readsTheSlash || (!$lastVariableOptional && $this->capturesTheSlash($route));
        } catch (ExceptionInterface $exception) {
            $skippedRoutes[] = [
                'route' => $name,
                'reason' => 'Route regex normalization failed: '.$exception->getMessage(),
            ];

            return null;
        }

        if ([] !== $pathNormalization['unsupportedFlags']) {
            $skippedRoutes[] = [
                'route' => $name,
                'reason' => 'Unsupported regex flags: '.implode(', ', $pathNormalization['unsupportedFlags']),
            ];

            return null;
        }

        $hostRegex = '' === $route->hostRegex ? null : $route->hostRegex;
        $hostPattern = '';
        $hostValue = $route->host;
        $hasHostRequirement = '' !== $hostValue;
        $hostUnsupported = false;

        if ($hasHostRequirement && null === $hostRegex) {
            $hostUnsupported = true;
            $routesWithUnsupportedHosts[] = $name;
        } elseif ($hasHostRequirement) {
            try {
                $hostNormalization = $this->normalizePattern($hostRegex);
            } catch (ExceptionInterface) {
                $hostNormalization = null;
                $hostUnsupported = true;
                $routesWithUnsupportedHosts[] = $name;
            }

            if (null !== $hostNormalization && [] !== $hostNormalization['unsupportedFlags']) {
                $hostUnsupported = true;
                $routesWithUnsupportedHosts[] = $name;
            } elseif (null !== $hostNormalization) {
                $hostPattern = $hostNormalization['pattern'];
            }
        }

        $hasCondition = $route->hasCondition;
        if ($hasCondition) {
            $routesWithConditions[] = $name;
        }

        $path = $route->path;
        $static = $route->lookedUpByPath;
        [$takenAsIs, $taken, $redirected, $readsTheRoot] = $this->slashForms($pathRegex, $path, $static, $lastVariableOptional);
        $slashesPassedOn = $readsTheRoot ? $this->normalizePattern(self::readWithoutTheLastVariable($taken, $route))['pattern'] : null;
        $slashPattern = $this->normalizePattern($taken)['pattern'];
        $redirectPattern = $this->normalizePattern($redirected)['pattern'];

        return [
            'name' => $name,
            'path' => $path,
            'static' => $static,
            'pathPattern' => $this->normalizePattern($takenAsIs)['pattern'],
            'slashPattern' => $slashPattern,
            'getPattern' => $this->withoutTheSlashesPassedOn($slashPattern, $slashesPassedOn),
            'redirectPattern' => $this->withoutTheSlashesPassedOn($redirectPattern, $slashesPassedOn),
            'slashesPassedOn' => $slashesPassedOn,
            'lastRequirement' => $route->lastRequirement,
            'lastVariableOptional' => $lastVariableOptional,
            'capturesTheSlash' => $capturesTheSlash,
            'staticPrefix' => $route->staticPrefix,
            'staticSegments' => $this->extractStaticSegments($path),
            'methods' => $this->normalizeMethods($route->methods),
            'schemes' => $this->normalizeSchemes($route->schemes),
            'host' => $hostValue,
            'hostPattern' => $hostPattern,
            'hasHostRequirement' => $hasHostRequirement,
            'hostUnsupported' => $hostUnsupported,
            'looseHostVariables' => self::looseHostVariables($route),
            'hasCondition' => $hasCondition,
            'index' => $index,
        ];
    }

    /**
     * Whether the matcher may try the later of two routes on overlapping
     * hosts first. When a route names a host, the dumper sorts the routes
     * by their host, read as text from its end, letter case included, as
     * StaticPrefixCollection::addRoute() groups them, and may move a route
     * before an earlier one whose host parts from its own: no host matches
     * both, unless they part on letter case alone, which the matcher
     * ignores in a host, at their end, "A.COM" and "a.com", or before a
     * variable they share, "A.{sub}.example.com" and "a.{sub}.example.com".
     *
     * Before symfony/routing 6.4.51, 7.4.24 and 8.1.12, and on 8.0, the
     * dumper also groups the routes on every variable of their host, as if
     * it were the text of one label: once a route before both names
     * "app-{sub}.example.com", it tries a later route on that host before
     * an earlier one on "{sub}.example.com", which takes the same hosts.
     * It moves a route past another only on the end both hosts share,
     * variables included, the rest of each read as text that tells them
     * apart: there, two routes on distinct hosts whose shared end holds a
     * variable that takes less or more than a label, in either host, may
     * be tried in either order. Two routes on the same host keep theirs,
     * as do two routes that share no variable.
     *
     * A router that sorts no route by its host tries them in their order.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     */
    private function mayBeTriedFirst(array $earlier, array $later): bool
    {
        if (!$this->table->sortsByHost) {
            return false;
        }

        $shared = 0;
        $longest = min(\strlen($earlier['host']), \strlen($later['host']));
        while ($shared < $longest && $earlier['host'][-1 - $shared] === $later['host'][-1 - $shared]) {
            $shared++;
        }

        if ($shared < $longest && Ascii::lower($earlier['host'][-1 - $shared]) === Ascii::lower($later['host'][-1 - $shared])) {
            return true;
        }

        $loose = [...$earlier['looseHostVariables'], ...$later['looseHostVariables']];

        return [] !== $loose && $earlier['host'] !== $later['host'] && min($loose) <= $shared && $this->table->groupsHostsOnAnyVariable;
    }

    /**
     * The variables of the host that take less or more than one label, as
     * symfony/routing reads them since 6.4.51, 7.4.24 and 8.1.12, where
     * the dumper no longer groups the routes on them: a variable next to
     * other characters in its label, "app-{sub}", and one whose
     * requirement may match a dot. Each is given as the number of
     * characters from where it starts to the end of the host.
     *
     * @return list<int>
     */
    private static function looseHostVariables(RouteDefinition $route): array
    {
        $host = $route->host;
        LibraryPcre::matchAll('#\{!?([\w\x80-\xFF]++)\}#', $host, $variables, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);

        $loose = [];
        foreach ($variables as $variable) {
            [$token, $start] = $variable[0] ?? ['', 0];
            $before = 0 === $start ? '.' : $host[$start - 1];
            $after = $host[$start + \strlen($token)] ?? '.';
            $requirement = $route->requirements[$variable[1][0] ?? ''] ?? null;
            if ('.' !== $before || '.' !== $after || (null !== $requirement && 1 !== LibraryPcre::match(self::MATCHES_NO_DOT, $requirement))) {
                $loose[] = \strlen($host) - $start;
            }
        }

        return $loose;
    }

    /**
     * Whether the path ends on a variable, its slash aside, as the
     * framework's matcher dumper reads it to match the path with the slash
     * or without it.
     */
    private static function endsOnAVariable(string $path): bool
    {
        return 1 === LibraryPcre::match('#\{[\w\x80-\xFF]+\}/?$#', $path);
    }

    /**
     * Whether the path ends on a variable the compiler made optional, with
     * no slash after it: it has a default, and the matcher may leave it
     * out.
     */
    private static function lastVariableOptional(RouteDefinition $route): bool
    {
        return !str_ends_with($route->path, '/') && self::endsOnAVariable($route->path)
            && null !== $route->endVariable && $route->endVariableOptional;
    }

    /**
     * Whether the variable the path ends on, with no slash after it, takes
     * the trailing slash of every path the route matches: the variable is
     * not optional, and its requirement repeats one character of a set
     * holding the slash, greedily or possessively and with no bound, ".+",
     * "[^?]*" or "[\w/]++". PCRE then tries the value that runs to the end
     * of the path before any that stops short of its slash, whatever the
     * variables before it captured, and the matcher takes the path as is:
     * it reads none for its slash. A lazy repeat stops short first, a
     * bounded one may not reach the slash, a repeat of a group may stop
     * where its branches do, and an optional variable may be left out. The
     * requirement is read between the brackets the router writes around
     * it: "a)(b" ends the group of its variable on "a".
     *
     * @throws ExceptionInterface When the parser refuses the requirement
     */
    private function capturesTheSlash(RouteDefinition $route): bool
    {
        $requirement = $route->endVariable[1] ?? null;
        if (str_ends_with($route->path, '/') || !self::endsOnAVariable($route->path) || null === $requirement) {
            return false;
        }

        $flags = DelimitedPattern::fromDelimited($route->regex)->flags;
        $group = $this->regex->parser()->parse((string) new DelimitedPattern('(?:'.$requirement.')', $flags, '{'))->pattern;
        $repeat = $group instanceof GroupNode && GroupType::NonCapturing === $group->type ? $group->child : null;

        return $repeat instanceof QuantifierNode
            && QuantifierType::Lazy !== $repeat->type
            && null !== $repeat->bounds && $repeat->bounds->isUnbounded()
            && ($repeat->node instanceof DotNode || $repeat->node instanceof CharClassNode || $repeat->node instanceof UnicodePropNode
                || ($repeat->node instanceof CharTypeNode && \in_array($repeat->node->value, ['d', 'D', 'h', 'H', 'N', 's', 'S', 'v', 'V', 'w', 'W'], true))
                || ($repeat->node instanceof LiteralNode && '/' === $repeat->node->value))
            && true === (new PcreEngine())->test((string) new DelimitedPattern('^(?:'.$requirement.')$', $flags, '{'), str_repeat('/', max(1, $repeat->bounds->min)))->matched;
    }

    /**
     * Whether a value of the variable the route ends on may end on the
     * slash, as the framework's matcher reads it, an empty value as ending
     * on it, or the variable may be left out: the matcher redirects a path
     * ending on the slash, or not, as PCRE's ordered choice captured the
     * value. An optional variable left out leaves the value before it,
     * which may end on the slash: the matcher then reads the path for its
     * slash only where the path its trailing slashes trimmed off is one of
     * the route, and takes it as is otherwise.
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @throws ComplexityException When the solver gives up on the requirement
     */
    private function lastVariableMayEndOnTheSlash(array $route, SolverOptions $options): bool
    {
        return $route['lastVariableOptional'] || $this->requirementMayEndOnTheSlash($route, $options);
    }

    /**
     * Whether a value of the requirement of the variable the route ends on
     * may end on the slash, an empty value as ending on it. When none ends
     * on the slash, "[^/]++" or "\d+", the matcher redirects every path
     * that differs from one of the route by its trailing slash, whatever
     * PCRE's order, unless the variable may be left out. A requirement the
     * compiled route does not name may, as may one holding a lookaround, a
     * boundary or an anchor, which reads the route around the variable:
     * "(?<=e)a/" is a value of it after "pre", none of it alone.
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @throws ComplexityException When the solver gives up on the requirement
     */
    private function requirementMayEndOnTheSlash(array $route, SolverOptions $options): bool
    {
        if (null === $route['lastRequirement']) {
            return true;
        }

        $flags = DelimitedPattern::fromDelimited($route['pathPattern'])->flags;
        $readsAround = NodeFinder::findFirst(
            $this->regex->parser()->parse((string) new DelimitedPattern('(?:'.$route['lastRequirement'].')', $flags, '{'))->pattern,
            static fn (NodeInterface $node): bool => $node instanceof AnchorNode || $node instanceof AssertionNode
                || ($node instanceof GroupNode && \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)),
        );

        return null !== $readsAround
            || $this->sharesAString((string) new DelimitedPattern('^(?:'.$route['lastRequirement'].')$', $flags, '{'), '^(?:.*/)?$', $options);
    }

    /**
     * Whether the earlier route may pass a request of the later one on to
     * the routes after it, as PCRE captures the variable it ends on: with
     * no slash after it, and a requirement that may end on the slash, it
     * takes a path ending on the slash as is when the value captured ends
     * on it, and redirects it otherwise, which it does for GET and HEAD
     * alone, and only when it takes GET: a route for HEAD alone passes the
     * HEAD request on. The later route may then keep a request of another
     * method, or any when the earlier route takes no GET, on
     * a path of its own that ends on the slash, "/" aside, which the
     * matcher never reads for its slash: a path of its regex, or one the
     * "/?" of the dumper ends. Where the matcher reads no path ending on
     * two slashes for the slash (see readsTwoSlashesForTheSlash()), the
     * path ends on one slash alone.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     *
     * @throws ComplexityException When the solver gives up on a path or the requirement
     */
    private function passesOnAPathEndingOnTheSlash(array $earlier, array $later, SolverOptions $options): bool
    {
        return !str_ends_with($earlier['path'], '/')
            && self::endsOnAVariable($earlier['path'])
            && (!$this->listHolds(['GET', 'HEAD'], $later['methods']) || !$this->listHolds($earlier['methods'], ['GET']))
            && $this->sharesAString($this->pathsTakenAsIs($later, $options), $this->readsTwoSlashesForTheSlash() ? '^.+/$' : '^.*[^/]/$', $options)
            && $this->readsOwnPathsForTheSlash($earlier, $options);
    }

    /**
     * The paths the matcher may take as is for the route once it comes to
     * it, as a pattern: those of its regex, and, where it ends on a
     * variable a value of which may end on the slash or be empty, those
     * the "/?" the dumper writes after every route ends. The matcher takes
     * such a path as is when the value PCRE captured ends on the slash or
     * is empty: "/{p<admin/>}" takes "/admin//", "/a{y<b?>}" takes "/a/",
     * and "/{p<admin/>}/", whose slash the dumper trims off before that
     * "/?", takes "/admin/". A route with a slash after its variable
     * redirects a path that ends on none: of the paths that "/?" ends, it
     * takes those ending on a slash alone. Which of them it takes is
     * PCRE's ordered choice: the pattern holds them all, and tells what a
     * route may keep, never what it takes from another. An optional
     * variable left out after a value ending on the slash leaves the route
     * the paths that "/?" ends on two slashes: "/{a<x/>}{b<\d+>}", with a
     * default for "b", takes "/x//", "/x" being none of its paths, and
     * reads "/x/1/" for its slash. A route tried with a regex whose path
     * ends on two slashes after other text than a variable takes as is
     * the path with one of them too, which the "/?" leaves after the slash
     * the dumper trims off: "/{p}//" takes "/x/". A route that reads "//"
     * for its slash, its last variable left out, and passes it on (see
     * slashForms()), takes no path made only of slashes but "/" where no
     * value of that variable ends on the slash or is empty: none is made
     * of slashes, and PCRE leaves the variable out of every such path, as
     * "/{a<.*>}/{b?}" does. A regex of the application's own with no "$"
     * is taken as it is.
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @throws ComplexityException    When the solver gives up on the requirement
     * @throws SemanticErrorException When PCRE2 refuses the requirement
     */
    private function pathsTakenAsIs(array $route, SolverOptions $options): string
    {
        if (!self::endsOnAVariable($route['path'])) {
            $end = !$route['static'] && str_ends_with($route['path'], '//') ? strrpos($route['slashPattern'], '$') : false;

            return false === $end ? $route['pathPattern'] : substr_replace($route['slashPattern'], '(?<=/)', $end, 0);
        }

        if (!$this->requirementMayEndOnTheSlash($route, $options)) {
            $end = $route['lastVariableOptional'] ? strrpos($route['pathPattern'], '$') : false;
            $taken = false === $end ? $route['pathPattern'] : substr_replace($route['pathPattern'], '(?:/(?<=//))?', $end, 0);

            return $this->withoutTheSlashesPassedOn($taken, $route['slashesPassedOn']);
        }

        $end = str_ends_with($route['path'], '/') ? strrpos($route['slashPattern'], '$') : false;

        return false === $end ? $route['slashPattern'] : substr_replace($route['slashPattern'], '(?<=/)', $end, 0);
    }

    /**
     * The same paths, those the "/?" of the dumper ends counted in when
     * the solver gives up on the requirement: a route is said unreachable
     * only when it keeps none of them.
     *
     * @phpstan-param RouteDescriptor $route
     */
    private function pathsItMayTake(array $route, SolverOptions $options): string
    {
        try {
            return $this->pathsTakenAsIs($route, $options);
        } catch (ComplexityException|SemanticErrorException) {
            return $route['slashPattern'];
        }
    }

    /**
     * Whether the later route, every path of whose regex the earlier one
     * matches, keeps a request on a path the "/?" of the dumper ends, or
     * on one made only of slashes: the earlier route takes or redirects
     * the GET and HEAD requests of the paths its own "/?" ends, when it
     * takes GET, but the paths made only of slashes it passes on where it
     * reads "//" for its slash (see slashForms()). For another method it
     * takes the paths of its regex, with those its "/?" ends on a slash
     * when it has one after its variable, which it takes as is whatever
     * PCRE captured, and with those its "/?" ends on two slashes when it
     * ends on a variable and the matcher reads no such path for the slash
     * (see pathsWithTwoSlashes()). "/{x<a>}/" before "/{y<a/>}" leaves it
     * "/a//", and "/{x<a|ab>}" before "/a{y<b?>}" the POST requests of
     * "/a/", which it reads for its slash and passes on.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     *
     * @throws ComplexityException When the solver gives up on a path or the requirement
     */
    private function keepsAPathWithOneMoreSlash(array $earlier, array $later, SolverOptions $options): bool
    {
        $taken = $this->pathsTakenAsIs($later, $options);
        if ($taken === $later['pathPattern']) {
            return false;
        }

        if ($this->redirects($earlier, $later) && $this->listHolds(['GET', 'HEAD'], $later['methods'])) {
            $stopped = $earlier['getPattern'];
        } else {
            $stopped = str_ends_with($earlier['path'], '/') ? $this->pathsTakenAsIs($earlier, $options) : $this->pathsWithTwoSlashes($earlier, $options);
        }

        return !$this->solver->subsetOf($taken, $stopped, $options)->isSubset;
    }

    /**
     * The paths of the route's regex, with, where the matcher reads no path
     * ending on two slashes for the slash (see readsTwoSlashesForTheSlash())
     * and the route reads a path of its own for the slash, those the "/?"
     * of the dumper ends on two slashes, which it takes as is for any
     * method: "/{x<[^/]+>?}" takes "//", and "/{a<.+>}/{b?}" "/x//". A
     * route whose last variable captures the slash matches them already.
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @throws ComplexityException    When the solver gives up on the requirement
     * @throws SemanticErrorException When PCRE2 refuses the requirement
     */
    private function pathsWithTwoSlashes(array $route, SolverOptions $options): string
    {
        $end = !$this->readsTwoSlashesForTheSlash() && $this->readsOwnPathsForTheSlash($route, $options) ? strrpos($route['pathPattern'], '$') : false;

        return false === $end ? $route['pathPattern'] : substr_replace($route['pathPattern'], '(?:/(?<=//))?', $end, 0);
    }

    /**
     * Whether one of the two routes passes on to the routes after it every
     * request of the shared path, for the methods both routes take: it
     * reads the path for the slash, and none is GET or HEAD, which it
     * redirects when it takes GET. A route that takes no GET redirects
     * nothing, and passes the HEAD request on too. The earlier
     * route then takes none of them, or the later route would not have:
     * the path tells no request the later route loses. Another shared path
     * may, which the pair is left out rather than judged on.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     */
    private function passesOnTheExample(array $earlier, array $later, ?string $path): bool
    {
        $methods = $this->intersectMethods($earlier['methods'], $later['methods']);
        if (null === $path || [] === $methods) {
            return false;
        }

        $redirected = [] !== array_intersect($methods, ['GET', 'HEAD']);

        return (self::capturesWithoutTheSlash($earlier, $path) && !($redirected && $this->listHolds($earlier['methods'], ['GET'])))
            || (self::capturesWithoutTheSlash($later, $path) && !($redirected && $this->listHolds($later['methods'], ['GET'])));
    }

    /**
     * Whether the route may read a path of its own ending on the slash for
     * the slash, as PCRE captures the variable it ends on: it ends on one
     * with no slash after it, whose requirement may end on the slash, and
     * which does not capture every trailing slash.
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @throws ComplexityException    When the solver gives up on the requirement
     * @throws SemanticErrorException When PCRE2 refuses the requirement
     */
    private function readsOwnPathsForTheSlash(array $route, SolverOptions $options): bool
    {
        return !$route['capturesTheSlash']
            && !str_ends_with($route['path'], '/')
            && self::endsOnAVariable($route['path'])
            && $this->lastVariableMayEndOnTheSlash($route, $options);
    }

    /**
     * Whether the pattern matches a string the regex matches, the regex
     * read under the pattern's flags.
     *
     * @throws ComplexityException When the solver gives up on the pattern
     */
    private function sharesAString(string $pattern, string $regex, SolverOptions $options): bool
    {
        $flags = DelimitedPattern::fromDelimited($pattern)->flags;

        return !$this->solver->intersection($pattern, (string) new DelimitedPattern($regex, $flags, '{'), $options)->isEmpty;
    }

    /**
     * Whether the router may give one path to either route, as is or for
     * its trailing slash. The solver giving up leaves the question open.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     */
    private function mayShareAPath(array $earlier, array $later, SolverOptions $options): bool
    {
        try {
            return !$this->solver->intersection($earlier['slashPattern'], $later['slashPattern'], $options)->isEmpty;
        } catch (ComplexityException|SemanticErrorException) {
            return true;
        }
    }

    /**
     * Whether a route tried first may take a request of the other one, for
     * all their methods, schemes and conditions tell: it is on a method
     * and a scheme of the other, or redirects it on any scheme. A route
     * with a condition may take nothing.
     *
     * @phpstan-param RouteDescriptor $first
     * @phpstan-param RouteDescriptor $other
     */
    private function mayTakeFrom(array $first, array $other): bool
    {
        return !$first['hasCondition']
            && $this->methodsOverlap($first['methods'], $other['methods'])
            && ($this->schemesOverlap($first['schemes'], $other['schemes']) || $this->redirects($first, $other));
    }

    /**
     * Whether one host and one path may be those of both routes. The
     * solver giving up leaves the question open.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     */
    private function mayShareAHostAndAPath(array $earlier, array $later, SolverOptions $options): bool
    {
        $skippedPairs = $hostChecks = $hostIntersections = $hostSkipped = 0;

        return false !== $this->hostsOverlap($earlier, $later, $options, $skippedPairs, $hostChecks, $hostIntersections, $hostSkipped)
            && $this->mayShareAPath($earlier, $later, $options);
    }

    /**
     * The paths the compiled matcher takes for the route as is, may take
     * with the "/?" the dumper writes before "$", as is or redirected, and
     * redirects, as forms of its regex, and whether it reads the paths made
     * only of slashes for its slash. A route tried with a regex takes its
     * path with one trailing slash at most, that "/?", and redirects the
     * path with the slash it lacks, or without the one it has. Where the
     * matcher trims every trailing slash of the request off before it
     * looks a route up by its path, a route it looks up so takes its path
     * with any number of them when it ends on a slash, and redirects it
     * with none; else it redirects it with any number, "/" answering those
     * with a 404, as the root route tried with a regex answers "//". Where
     * it looks a route up for a request with one trailing slash at most,
     * the route reads its slash as a route tried with a regex does, and
     * "/" takes no path but its own. A route with a slash after its last
     * text, tried with a regex, takes as is every path ending on the slash
     * that its regex matches with the "/?" of the dumper, "/{p}//" taking
     * "/x/", and redirects none of them. The slash of "/" is no trailing
     * one: there, the matcher redirects no request to "/", and passes "//"
     * on where a route reads it for its slash, its last variable left out,
     * as "/{x<[^/]+>?}" and "/{a<.*>}/{b?}" do, on the releases that read a
     * path ending on two slashes for the slash: since 7.4.26, 8.1.14 and
     * 8.2.1, the route takes it as is (see readsTwoSlashesForTheSlash()).
     * Such a route is read as passing on the paths made only of slashes,
     * "/" aside, that it reads with its last variable left out, and as
     * taking as is those it reads with a value of it alone:
     * "/{a</?>}{b<//>?}" passes "//" and "///" on, and takes "////". The
     * first are left out of the paths it takes on a GET request and
     * redirects (see withoutTheSlashesPassedOn()), and stay among the ones
     * it may take as is, but where no value of its last variable may end
     * on the slash or be empty (see pathsTakenAsIs()). A regex of the
     * application's own with no "$" is taken as it is.
     *
     * A router that trims the trailing slashes off the path (see
     * RouteTable) takes the paths of the regex as they are, and redirects
     * none.
     *
     * @param bool $lastVariableOptional whether the route ends on a variable it may leave out
     *
     * @return array{string, string, string, bool}
     */
    private function slashForms(string $regex, string $path, bool $static, bool $lastVariableOptional = false): array
    {
        $end = strrpos($regex, '$');
        if (false === $end) {
            return [$regex, $regex, $regex, false];
        }

        if (!$this->table->readsTheSlash) {
            return [$regex, $regex, substr_replace($regex, '(?!)', $end, 0), false];
        }

        $slash = '/' !== $path && $end > 0 && '/' === $regex[$end - 1];
        $head = substr($regex, 0, $end - (int) $slash);
        $tail = substr($regex, $end + 1);
        $trims = $this->table->trimsEveryTrailingSlash;
        if ('/' === $path && !$trims) {
            return [$regex, $regex, $head.'(?!)$'.$tail, false];
        }

        $any = $static && $trims ? '/*$' : '/?$';

        if ($slash) {
            // A path ending on the slash is one such a route takes as is.
            return [$static && $trims ? $head.'/+$'.$tail : $regex, $head.$any.$tail, $head.($static ? '$' : '(?<!/)$').$tail, false];
        }

        if (!$static && !$trims) {
            // "(?<=..)" leaves out the "/" of "//": the head matched it.
            $readsTheRoot = $lastVariableOptional && $this->readsTwoSlashesForTheSlash() && self::readsTheRootForItsSlash($head.$any.$tail);

            return [$regex, $head.$any.$tail, $head.'(?<=..)/$'.$tail, $readsTheRoot];
        }

        return [$regex, $head.$any.$tail, $head.($static && $trims ? '/+$' : '/$').$tail, false];
    }

    /**
     * Whether the route, tried with a regex, reads "//" for its slash: the
     * regex with the "/?" of the dumper matches it with the variable the
     * route ends on left out, and matches "/", the path the matcher tries
     * the route on once it has trimmed the trailing slashes off. Taken
     * with an empty value, or with the slash, the path is taken as is, as
     * it is by a route "/" is no path of: "/{a<//?>}{b<1>?}" takes "//".
     */
    private static function readsTheRootForItsSlash(string $regex): bool
    {
        if (1 !== LibraryPcre::match($regex, '//', $matches, \PREG_UNMATCHED_AS_NULL) || 1 !== LibraryPcre::match($regex, '/')) {
            return false;
        }

        $values = array_filter($matches, static fn (int|string $key): bool => \is_int($key) && 0 < $key, \ARRAY_FILTER_USE_KEY);

        return [] !== $values && null === end($values);
    }

    /**
     * The regex the route reads a path with when it leaves out the variable
     * it ends on: its own, the group of that variable made to match
     * nothing. The paths made only of slashes, "/" aside, that it matches
     * are read as those the route passes on (see slashForms()), even one
     * PCRE reads with a value of that variable: "/{a</?>}{b</+>?}" takes
     * "///" as is, read as passed on, so that the route is never read as
     * winning a path it does not take. Every path made only of slashes
     * where the regex does not write that group once, as the compiler
     * writes it.
     */
    private static function readWithoutTheLastVariable(string $regex, RouteDefinition $route): string
    {
        $group = null === $route->endVariable ? null : '(?P<'.$route->endVariable[0].'>'.$route->endVariable[1].')';

        return null !== $group && 1 === substr_count($regex, $group) ? str_replace($group, '(?:(?!))', $regex) : '{^/+$}';
    }

    /**
     * The paths of the pattern but the paths made only of slashes, "/"
     * aside, that the route passes on: those the regex it reads them with,
     * its last variable left out, matches (see
     * readWithoutTheLastVariable()). A path made only of slashes that it
     * reads with a value of that variable alone stays: "/{a</?>}{b<//>?}"
     * keeps "////" and "/////".
     */
    private function withoutTheSlashesPassedOn(string $pattern, ?string $passedOn): string
    {
        if (null === $passedOn) {
            return $pattern;
        }

        if (isset($this->slashesKept[$pattern][$passedOn])) {
            return $this->slashesKept[$pattern][$passedOn];
        }

        $delimited = DelimitedPattern::fromDelimited($pattern);
        $slashes = $this->slashesOnlyIn($pattern, $passedOn);
        $kept = '(?:(?!//)|(?=.*[^/]))'.('' === $slashes ? $delimited->pattern : '(?:'.$delimited->pattern.')|^(?:'.$slashes.')$');

        return $this->slashesKept[$pattern][$passedOn] = (string) new DelimitedPattern($kept, $delimited->flags, $delimited->delimiter);
    }

    /**
     * The paths made only of slashes, "/" aside, that the first pattern
     * matches and the second does not, as the alternatives of a regex:
     * "/{2,3}|/{5}(?:/{2})*". Empty where there is none, and where the
     * solver gives up on either pattern. The two automata are walked on
     * slashes alone, side by side, until a pair of their states comes
     * back: the paths repeat from there on, a period apart.
     */
    private function slashesOnlyIn(string $pattern, string $other): string
    {
        $options = new SolverOptions(matchMode: MatchMode::Full, minimizeDfa: false);

        try {
            $automata = [$this->solver->compile($pattern, $options), $this->solver->compile($other, $options)];
        } catch (ComplexityException|ExceptionInterface) {
            return '';
        }

        $states = [$automata[0]->startState, $automata[1]->startState];
        $seen = [];
        $matched = [];
        for ($length = 0; !isset($seen[$pair = implode(' ', $states)]); $length++) {
            $seen[$pair] = $length;
            $matched[$length] = $length > 1 && self::accepts($automata[0], $states[0]) && !self::accepts($automata[1], $states[1]);
            $states = [self::afterASlash($automata[0], $states[0]), self::afterASlash($automata[1], $states[1])];
        }

        // PCRE2 counts no repetition past 65535: a walk that long takes
        // automata far larger than a route's, and every path made only of
        // slashes is then left out.
        if ($length > 65535) {
            return '';
        }

        $loop = $seen[$pair];
        $period = $length - $loop;
        $alternatives = [];
        $run = null;
        foreach ($matched as $slashes => $isMatched) {
            if ($slashes >= $loop) {
                if ($isMatched) {
                    $alternatives[] = 1 === $period ? '/{'.$slashes.',}' : '/{'.$slashes.'}(?:/{'.$period.'})*';
                }

                continue;
            }

            if ($isMatched && null === $run) {
                $run = $slashes;
            }

            if (null !== $run && (!$isMatched || $slashes + 1 === $loop)) {
                $last = $isMatched ? $slashes : $slashes - 1;
                $alternatives[] = $run === $last ? '/{'.$run.'}' : '/{'.$run.','.$last.'}';
                $run = null;
            }
        }

        return implode('|', $alternatives);
    }

    private static function accepts(Dfa $automaton, ?int $state): bool
    {
        return null !== $state && $automaton->getState($state)->isAccepting;
    }

    /**
     * The state one slash leads to, null where it leads to none.
     */
    private static function afterASlash(Dfa $automaton, ?int $state): ?int
    {
        return null === $state ? null : $automaton->getState($state)->transitionFor(0x2F);
    }

    /**
     * Whether the compiled matcher reads a path ending on two slashes for
     * the slash of a route ending on a variable with no slash after it, as
     * symfony/routing does before 7.4.26, 8.1.14 and 8.2.1, on 6.4 through
     * 6.4.51, and on 8.0: where PCRE left the variable out, it tries the
     * route on the path with every trailing slash trimmed off, and when
     * that is a path of the route, redirects a GET or HEAD request to it
     * when the route takes GET, unless it is "/", and passes any other on,
     * as it does with a path ending on one slash. Since those releases,
     * the route takes such a path as is. Read on the matcher installed
     * (see RouteTable).
     */
    private function readsTwoSlashesForTheSlash(): bool
    {
        return $this->table->readsTwoSlashesForTheSlash;
    }

    /**
     * The example of a reachable route when the matcher the framework runs
     * takes it as is for the route: it neither redirects it nor takes it
     * for another route. The partition reads some routes the matcher may
     * try first as taking less than they may, so that a request it keeps
     * for the route may not reach it: one the analysis skipped, one on a
     * host the dumper may sort first, one that reads a path of its own for
     * the slash, which it may redirect on any scheme, and one that takes
     * as is a path whose slash PCRE captured. The matcher taking the drawn
     * request elsewhere, its path is tried under each method and scheme
     * the route lists, then another request is drawn with those of
     * requestsLeftOut() left out, a few times at most. Null when the
     * matcher takes none of them for the route, or when the dumper refuses
     * the routes, which stops the router.
     *
     * @param RouteMatcher|null                   $matcher  the matcher of the routes, the route's condition holding
     * @param list<string>                        $kept     the patterns of the requests the route may keep: a method, a scheme, a host and a path
     * @param array<int, list<list<string>>|null> $requests the requests each route takes, by its place
     *
     * @phpstan-param RouteDescriptor       $route
     * @phpstan-param list<RouteDescriptor> $routes the routes the analysis read
     *
     * @return array{method: string, scheme: string, host: string, path: string}|null
     */
    private function servedExample(?RouteMatcher $matcher, array $route, FirstMatchCell $cell, array $kept, array $requests, FirstMatchPartition $partition, array $routes): ?array
    {
        $example = $cell->example;
        $leftOut = [];
        for ($draw = 1; null !== $matcher && null !== $example; $draw++) {
            $drawn = self::request($example);
            foreach (self::underEachMethodAndScheme($route, $drawn) as $request) {
                if ([$route['name'], false] === $matcher->answer($request)) {
                    return $request;
                }
            }

            if (self::EXAMPLE_DRAWS === $draw) {
                return null;
            }

            // Only the routes sharing a request with the route may take
            // one of those it keeps of the next draw, which are fewer.
            $leftOut[] = self::requestsLeftOut($matcher, $route['name'], $kept, $drawn, $routes);
            $rivals = array_map(static fn (int $j): FirstMatchCandidate => new FirstMatchCandidate($requests[$j] ?? [], []), array_keys($cell->takenBy));
            $example = $partition->partition([...$rivals, new FirstMatchCandidate($leftOut, []), new FirstMatchCandidate([$kept])])[\count($rivals) + 1]->example ?? null;
        }

        return null;
    }

    /**
     * The earlier routes that take a request of a route they shadow
     * together, by their place, each with a request it is the first to take
     * from the route (see takesFirst()). The partition draws a request for
     * each of them alone, blind to the routes the matcher tries before it,
     * and reads some routes as taking less than they do, and the route as
     * keeping more than it does: the request drawn for a route may be one
     * another route takes first, which is then the one named, whether or
     * not the partition read it as taking a request of the route, or one
     * the route would not get were it alone. While a route the partition
     * drew a request for has none it takes first, another is drawn among
     * those the route may keep and the routes already named are not read
     * as taking, and asked under each method and scheme the route lists; a
     * draw that names no new route leaves requests out of the next one (see
     * requestsLeftOut()), a few times at most. A route that takes none of
     * those requests first is not named. The requests the partition drew
     * stay when the dumper refuses the routes, which stops the router, or
     * when no earlier route takes any of them first.
     *
     * @param RouteMatcher|null                   $matcher  the matcher of the routes, no condition holding
     * @param int                                 $place    the place of the route among those the analysis read
     * @param list<string>                        $kept     the patterns of the requests the route may keep: a method, a scheme, a host and a path
     * @param array<int, list<list<string>>|null> $requests the requests each route takes, by its place
     *
     * @phpstan-param list<RouteDescriptor> $routes the routes the analysis read, in the order the matcher tries them
     *
     * @return array<int, array{method: string, scheme: string, host: string, path: string}> a request by the place of the route that takes it
     */
    private function requestsTakenTogether(?RouteMatcher $matcher, int $place, FirstMatchCell $cell, array $kept, array $requests, FirstMatchPartition $partition, array $routes): array
    {
        $drawn = array_map(self::request(...), $cell->takenBy);
        $route = $routes[$place] ?? null;
        if (null === $matcher || null === $route) {
            return $drawn;
        }

        $taken = $matchers = [];
        foreach ($drawn as $request) {
            $taker = self::takesFirst($matcher, $routes, $place, $request, array_keys(array_diff_key($drawn, $taken)), $matchers);
            if (null !== $taker) {
                $taken[$taker] ??= $request;
            }
        }

        $leftOut = [];
        $wasted = 0;
        while ($wasted < self::EXAMPLE_DRAWS && [] !== array_diff_key($drawn, $taken)) {
            $rivals = array_map(static fn (int $j): FirstMatchCandidate => new FirstMatchCandidate($requests[$j] ?? [], []), array_keys($taken));
            $example = $partition->partition([...$rivals, new FirstMatchCandidate($leftOut, []), new FirstMatchCandidate([$kept])])[\count($rivals) + 1]->example ?? null;
            if (null === $example) {
                break;
            }

            $named = \count($taken);
            foreach (self::underEachMethodAndScheme($route, self::request($example)) as $request) {
                $taker = self::takesFirst($matcher, $routes, $place, $request, array_keys(array_diff_key($drawn, $taken)), $matchers);
                if (null !== $taker) {
                    $taken[$taker] ??= $request;
                }
            }

            if ($named === \count($taken)) {
                $leftOut[] = self::requestsLeftOut($matcher, $route['name'], $kept, self::request($example), $routes);
                $wasted++;
            }
        }

        ksort($taken);

        return [] === $taken ? $drawn : $taken;
    }

    /**
     * The place of the earlier route that takes a request from a route
     * first, as is or by redirecting it for its trailing slash: the matcher
     * serves the request to the route as is once that earlier route and
     * those tried after it are left out, and no longer once it is back.
     * Null when no earlier route does, or none the analysis read: the
     * route would not get the request were it alone, as its last variable
     * captured without the slash leaves it a path it reads for the slash.
     *
     * The route the matcher serves the request to as is takes it, and
     * before any other. When it redirects the request, or answers with no
     * route, an earlier route stopped the request for its slash, which the
     * answer does not name: it is the first of the given ones the route
     * gets the request without, and not with.
     *
     * @param int                                                               $place    the place of the route among those the analysis read
     * @param array{method: string, scheme: string, host: string, path: string} $request
     * @param list<int>                                                         $stoppers the places of the routes that may stop the request, in their order
     * @param array<int, RouteMatcher|null>                                     $matchers the matchers compiled so far, by the place they leave the routes out from
     *
     * @phpstan-param list<RouteDescriptor> $routes the routes the analysis read, in the order the matcher tries them
     */
    private static function takesFirst(RouteMatcher $matcher, array $routes, int $place, array $request, array $stoppers, array &$matchers): ?int
    {
        $name = $routes[$place]['name'] ?? '';
        $served = static function (int $from) use ($matcher, $routes, $name, $request, &$matchers): bool {
            if (!\array_key_exists($from, $matchers)) {
                $without = array_values(array_diff(array_column(\array_slice($routes, $from), 'name'), [$name]));
                $matchers[$from] = $matcher->without($without, $name);
            }

            return null !== $matchers[$from] && [$name, false] === $matchers[$from]->answer($request);
        };

        [$taker, $redirected] = $matcher->answer($request);
        if (null !== $taker && !$redirected) {
            $taker = array_search($taker, array_column(\array_slice($routes, 0, $place), 'name'), true);

            return false !== $taker && $served($taker) ? $taker : null;
        }

        foreach ($stoppers as $earlier) {
            if ($served($earlier) && !$served($earlier + 1)) {
                return $earlier;
            }
        }

        return null;
    }

    /**
     * The request under each method and each scheme the route lists, its
     * own first: a route that redirects a request, or takes it as is, may
     * pass it on under another method or on another scheme.
     *
     * @param array{method: string, scheme: string, host: string, path: string} $request
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @return list<array{method: string, scheme: string, host: string, path: string}>
     */
    private static function underEachMethodAndScheme(array $route, array $request): array
    {
        $requests = [];
        foreach (array_unique([$request['method'], ...$route['methods']]) as $method) {
            foreach (array_unique([$request['scheme'], ...$route['schemes']]) as $scheme) {
                $requests[] = ['method' => $method, 'scheme' => $scheme] + $request;
            }
        }

        return $requests;
    }

    /**
     * The requests of a route left out of its next draw, the matcher
     * having taken the drawn one elsewhere, as patterns: its methods, its
     * schemes, its hosts and paths. When the matcher answered with another
     * route, as is or by a redirect, the paths are those that route matches
     * with the "/?" of the dumper and as many trailing slashes, none, one,
     * or two and more: the matcher treats the paths of a route alike but
     * for the slashes they end on, which tell whether it takes a path as
     * is, redirects it or passes it on, and for the paths made only of
     * slashes, which a route that reads "//" for its slash passes on (see
     * slashForms()), and which are left out. When it answered with no route, or
     * redirected the request to the route itself, which reads the path for
     * its slash, they are the paths of the route that end on the drawn
     * one: which of its own paths a route reads so is PCRE's ordered
     * choice, "/{p<a|b/>}" reading "/a/" for its slash and taking "/b/".
     *
     * @param string                                                            $name  the route the request was drawn for
     * @param list<string>                                                      $kept  the patterns of the requests the route may keep: a method, a scheme, a host and a path
     * @param array{method: string, scheme: string, host: string, path: string} $drawn
     *
     * @phpstan-param list<RouteDescriptor> $routes the routes the analysis read
     *
     * @return list<string>
     */
    private static function requestsLeftOut(RouteMatcher $matcher, string $name, array $kept, array $drawn, array $routes): array
    {
        $paths = $kept[3] ?? '';
        $ending = '(?<='.preg_quote($drawn['path'], '{').')';
        [$taker] = $matcher->answer($drawn);
        foreach ($routes as $other) {
            if ($other['name'] === $taker && $name !== $taker && 1 === LibraryPcre::match($other['getPattern'], $drawn['path'])) {
                $paths = $other['getPattern'];
                $ending = match (true) {
                    !str_ends_with($drawn['path'], '/') => '(?<!/)',
                    str_ends_with($drawn['path'], '//') => '(?<=//)',
                    default => '(?<=/)(?<!//)',
                };
            }
        }

        $end = strrpos($paths, '$');

        return [$kept[0] ?? '', $kept[1] ?? '', $kept[2] ?? '', false === $end ? $paths : substr_replace($paths, $ending, $end, 0)];
    }

    /**
     * Whether the framework's matcher may send a request of the later route
     * to the earlier one for its trailing slash: it stops a GET or HEAD
     * request whose path differs from the path of an earlier route for GET
     * by the slash alone, before it checks the scheme, and tries no later
     * route. A route given only empty schemes takes no request, and one
     * whose last variable captures the slash reads none for it.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     */
    private function redirects(array $earlier, array $later): bool
    {
        return !$earlier['capturesTheSlash']
            && self::NO_REQUEST !== $earlier['schemes']
            && self::NO_REQUEST !== $later['schemes']
            && $this->listHolds($earlier['methods'], ['GET'])
            && $this->methodsOverlap(['GET', 'HEAD'], $later['methods']);
    }

    /**
     * The conflict of two routes whose paths share none: the framework's
     * matcher redirects a GET or HEAD request whose path differs from an
     * earlier route's by a trailing slash alone to that route, whatever
     * the scheme, and tries no later one. Null when the earlier route takes
     * no GET request, the later one no GET or HEAD request, or none of its
     * paths is redirected: those of its regex, and for a route with a slash
     * after its last variable, those ending on a slash the "/?" of the
     * dumper ends, which it takes as is: "/{p<admin/>}/" takes "/admin/",
     * which "/{x<admin>}" redirects. The later route is shadowed when it takes only
     * GET and HEAD requests, on hosts the earlier one holds, and none on a
     * path the earlier one neither takes nor redirects: after "/{x<admin>}",
     * "/{p<admin/>}" keeps "/admin//", which the "/?" of the dumper ends
     * after a value ending on the slash. A path the earlier route may take
     * as is, rather than redirect, keeps to its schemes, which must then
     * hold the later route's for a shadow: "/{p}//" takes "/x/" as is, and
     * a route ending on a variable that may end on the slash such a path
     * as PCRE captures the value.
     *
     * @param bool $hostsUnread whether the solver gave up on the two hosts
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     *
     * @throws ComplexityException When the solver gives up on the paths
     *
     * @phpstan-return RouteConflict|null
     */
    private function redirectConflict(array $earlier, array $later, SolverOptions $options, bool $hostsUnread): ?array
    {
        if (!$this->redirects($earlier, $later)) {
            return null;
        }

        $takenAsIs = str_ends_with($later['path'], '/') ? $this->pathsTakenAsIs($later, $options) : null;
        $redirected = $this->solver->intersection($earlier['getPattern'], $takenAsIs ?? $later['pathPattern'], $options);
        if ($redirected->isEmpty) {
            return null;
        }

        $takenAsIs ??= $this->pathsTakenAsIs($later, $options);
        $everyPath = $this->solver->subsetOf($takenAsIs, $earlier['getPattern'], $options)->isSubset;
        $schemes = $everyPath && !$this->solver->intersection($takenAsIs, $this->pathsItMayTake($earlier, $options), $options)->isEmpty ? $earlier['schemes'] : [];
        $shadowed = $everyPath && true === $this->takesEveryRequestOf(['methods' => ['GET', 'HEAD'], 'schemes' => $schemes] + $earlier, $later, $options);

        return $this->redirected($earlier, $later, $shadowed ? 'shadowed' : 'overlap', $redirected->example, $hostsUnread);
    }

    /**
     * The conflict of two routes on disjoint schemes that share paths: the
     * later route keeps those on its own schemes, and loses to the redirect
     * a path that differs from one of the earlier route by its trailing
     * slashes alone, unless it serves the path of the earlier route the
     * redirect leads to: it matches it, and takes it as is rather than for
     * its own slash. An overlap where the shortest such path leads to a
     * path the later route does not serve, or to none, as "//" after "/".
     * Null when it has no such path, or when it serves every path one leads
     * to: it matches every path of the earlier one and reads none of them
     * for its slash, or serves the one path every redirect of a route
     * looked up by its path leads to. The pair is counted among the skipped
     * ones when the later route serves the path the shortest leads to and
     * may not serve another: telling which takes a question on three
     * languages, or on PCRE's ordered choice. The earlier route ends on no
     * variable, or on one no value of which ends on the slash: no path of
     * its own differs from another of them by the slash, and the matcher
     * redirects every path that differs from one of them by it. The pair
     * reaches it only where redirects() holds.
     *
     * @param bool                       $hostsUnread whether the solver gave up on the two hosts
     * @param BoundedList<RoutePairSkip> $pairsLeft   the pairs left without a verdict
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     *
     * @throws ComplexityException When the solver gives up on the paths
     *
     * @phpstan-return RouteConflict|null
     */
    private function redirectBesideSharedPaths(array $earlier, array $later, SolverOptions $options, bool $hostsUnread, int &$skippedPairs, BoundedList $pairsLeft): ?array
    {
        $redirected = $this->solver->intersection($earlier['redirectPattern'], $later['pathPattern'], $options);
        if ($redirected->isEmpty || null === $redirected->example) {
            return null;
        }

        // The later route serves the path the redirect leads to when it
        // matches it, and takes it as is rather than for its own slash.
        $landing = self::landing($redirected->example);
        if (null === $landing || !$this->sharesAString($later['pathPattern'], '^'.preg_quote($landing, '{').'$', $options) || self::capturesWithoutTheSlash($later, $landing)) {
            return $this->redirected($earlier, $later, 'overlap', $redirected->example, $hostsUnread);
        }

        // The shortest path redirected is one the later route serves: the
        // least path it loses, if any, is one the earlier route redirects,
        // does not match as is, and whose landing the later route does not
        // serve: (L ∩ swapped(E)) \ E \ swapped(L).
        $lost = $this->lostToTheRedirect($earlier, $later, $options, true);
        if (null === $lost) {
            return null;
        }

        $landing = self::landing($lost);
        if (null === $landing || !$this->sharesAString($later['pathPattern'], '^'.preg_quote($landing, '{').'$', $options) || self::capturesWithoutTheSlash($later, $landing)) {
            return $this->redirected($earlier, $later, 'overlap', $lost, $hostsUnread);
        }

        if (!$earlier['static'] && (!$this->solver->subsetOf($earlier['pathPattern'], $later['pathPattern'], $options)->isSubset || (str_ends_with($landing, '/') && $this->readsOwnPathsForTheSlash($later, $options)))) {
            $skippedPairs++;
            $pairsLeft->add(['route' => $earlier, 'conflict' => $later, 'reason' => 'The router redirects some paths of the later route for their trailing slash, and may redirect one to a path it does not serve.']);
        }

        return null;
    }

    /**
     * The least path of the later route that the earlier one redirects
     * for its trailing slash and does not match as is: (L ∩ swapped(E)) \ E,
     * read on the languages of the two routes, null when there is none or
     * when one path is read as UTF-8 and the other as bytes. Unless served,
     * a path whose landing the later route matches is left out too, as
     * the later route keeps it on schemes of its own: \ swapped(L).
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     *
     * @throws ComplexityException When the solver gives up on the paths
     */
    private function lostToTheRedirect(array $earlier, array $later, SolverOptions $options, bool $unlessServed = false): ?string
    {
        try {
            $lost = $this->solver->language($later['pathPattern'], $options)
                ->intersect($this->solver->language($earlier['redirectPattern'], $options))
                ->minus($this->solver->language($earlier['pathPattern'], $options));

            return ($unlessServed ? $lost->minus($this->solver->language($later['redirectPattern'], $options)) : $lost)->shortestExample();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The path the framework's matcher redirects a request to for its
     * trailing slash: every slash trimmed off its path, or one added. Null
     * where trimming leaves nothing: it answers "//" with a 404.
     */
    private static function landing(string $path): ?string
    {
        $trimmed = rtrim($path, '/');
        if ('' === $trimmed) {
            return null;
        }

        return $trimmed === $path ? $path.'/' : $trimmed;
    }

    /**
     * Whether the earlier route takes every request of a later one whose
     * paths it matches only in part, redirecting the rest: the later route
     * takes only GET and HEAD requests, on schemes and hosts the earlier
     * route takes, and each path it may take, those the "/?" of the dumper
     * ends included, is a path of the earlier route or differs from one by
     * a trailing slash alone. A redirect the solver gives up on, or hosts
     * the analysis did not read, leave the pair to the paths both match.
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     */
    private function redirectTakesTheRest(array $earlier, array $later, SolverOptions $options): bool
    {
        if (!$this->redirects($earlier, $later) || true !== $this->takesEveryRequestOf(['methods' => ['GET', 'HEAD']] + $earlier, $later, $options)) {
            return false;
        }

        try {
            return $this->solver->subsetOf($this->pathsTakenAsIs($later, $options), $earlier['getPattern'], $options)->isSubset;
        } catch (ComplexityException|SemanticErrorException) {
            return false;
        }
    }

    /**
     * A conflict the trailing slash makes, scoped to the GET and HEAD
     * requests of the later route, with a note on what the matcher does
     * with a request of the example.
     *
     * @param bool $hostsUnread whether the solver gave up on the two hosts
     *
     * @phpstan-param RouteDescriptor $earlier
     * @phpstan-param RouteDescriptor $later
     *
     * @phpstan-return RouteConflict
     */
    private function redirected(array $earlier, array $later, string $type, ?string $example, bool $hostsUnread): array
    {
        return [
            'route' => $earlier,
            'conflict' => $later,
            'type' => $type,
            'example' => $example,
            'equivalent' => false,
            'methods' => $this->intersectMethods(['GET', 'HEAD'], $later['methods']),
            'schemes' => $later['schemes'],
            'notes' => [...$this->buildNotes($earlier, $later, $hostsUnread), $this->slashNote($earlier, $example)],
            'redirected' => true,
            'laterFirstTakesEarlier' => false,
        ];
    }

    /**
     * Whether the later route, declared first, would take every request of
     * the earlier one through its trailing slash, or may on hosts the
     * analysis did not read: it takes the earlier route's methods, schemes
     * and host, these are GET and HEAD alone, and each path of the earlier
     * route is one it matches or redirects to one of its own.
     *
     * @phpstan-param RouteDescriptor $later
     * @phpstan-param RouteDescriptor $earlier
     *
     * @throws ComplexityException When the solver gives up on the paths
     */
    private function redirectsEveryPathOf(array $later, array $earlier, SolverOptions $options): bool
    {
        return $this->listHolds(['GET', 'HEAD'], $earlier['methods'])
            && false !== $this->takesEveryRequestOf($later, $earlier, $options)
            && $this->solver->subsetOf($earlier['pathPattern'], $later['getPattern'], $options)->isSubset;
    }

    /**
     * What the matcher does with a GET or HEAD request of the path, which
     * differs from a path of the earlier route by its trailing slashes: it
     * takes as is a path ending on the slash under a variable whose value
     * PCRE captures with the slash, or with a slash after it, and one
     * ending on two slashes under a variable with no slash after it where
     * it reads none for the slash (see readsTwoSlashesForTheSlash()), and
     * reads any other for its slash, answering "/" with more slashes with
     * a 404 and redirecting the rest to the earlier route.
     *
     * @phpstan-param RouteDescriptor $earlier
     */
    private function slashNote(array $earlier, ?string $path): string
    {
        if (null !== $path && str_ends_with($path, '/') && self::endsOnAVariable($earlier['path']) && !self::capturesWithoutTheSlash($earlier, $path)) {
            return 'GET and HEAD requests differing by a trailing slash are matched as is by the earlier route, as PCRE captures its last variable.';
        }

        if (null !== $path && str_ends_with($path, '//') && !str_ends_with($earlier['path'], '/') && self::endsOnAVariable($earlier['path']) && !$this->readsTwoSlashesForTheSlash()) {
            return 'GET and HEAD requests ending on two slashes are matched as is by the earlier route.';
        }

        if (null !== $path && null === self::landing($path)) {
            return 'The earlier route answers GET and HEAD requests for "/" followed by more slashes with a 404.';
        }

        return 'GET and HEAD requests differing by a trailing slash are redirected to the earlier route.';
    }

    /**
     * Whether the matcher reads a path ending on the slash, which the
     * route's regex matches with the slash or without it, for its slash:
     * the route ends on a variable with no slash after it, and the value
     * PCRE captures for it is not set, or set and ending on another
     * character. It then redirects a GET or HEAD request of the path, and
     * passes any other on to the routes after it. A route with a slash
     * after its last variable takes such a path as is.
     *
     * @phpstan-param RouteDescriptor $route
     */
    private static function capturesWithoutTheSlash(array $route, string $path): bool
    {
        if ('/' === $path || !str_ends_with($path, '/') || str_ends_with($route['path'], '/') || !self::endsOnAVariable($route['path'])) {
            return false;
        }

        LibraryPcre::match($route['slashPattern'], $path, $matches, \PREG_UNMATCHED_AS_NULL);
        $values = \is_array($matches) ? array_filter($matches, static fn (int|string $key): bool => \is_int($key) && 0 < $key, \ARRAY_FILTER_USE_KEY) : [];
        $value = [] === $values ? null : end($values);

        return !\is_string($value) || ('' !== $value && !str_ends_with($value, '/'));
    }

    /**
     * The requests a route takes, as tuples of patterns: a method, a
     * scheme, a host and a path. Null when it takes none for certain: no
     * method or no scheme it accepts, or a host that cannot be read. Then
     * those it may take, those it may take as is first, on any host when
     * its own cannot be read: null when it takes none at all, or none but
     * the first ones.
     *
     * A route ending on a variable that may end on the slash, with no
     * slash after it, reads a path of its own ending on the slash for the
     * slash when PCRE captured the value without it, "/" aside: it then
     * redirects a GET or HEAD request, when it takes GET, and passes any
     * other on. Which path it reads so is PCRE's ordered choice: for the
     * methods it does not redirect, such a route is read as taking its
     * paths that end on no slash alone, as it is when the solver gives up
     * on its requirement, and as redirecting on its own schemes alone: a
     * path it may redirect, it may take as is instead, there alone. Where
     * the matcher reads no path ending on two slashes for the slash (see
     * readsTwoSlashesForTheSlash()), it also takes as is, for any method,
     * each such path its regex matches with the "/?" of the dumper:
     * "/{x<[^/]+>?}" takes "//". Where it reads them, a route that reads
     * "//" for its slash, its last variable left out, takes no path made
     * only of slashes but "/", for any method (see slashForms()). A route
     * whose last variable captures the slash takes every path it matches
     * as is, and redirects none. Among those it may take are the ones on a
     * path it may read for its slash, which it then redirects on any
     * scheme, and the ones on a path the "/?" of the dumper ends, where its
     * last variable may end on the slash or be empty (see pathsTakenAsIs()).
     *
     * @phpstan-param RouteDescriptor $route
     *
     * @return array{0: list<list<string>>|null, 1: list<list<string>>|null}
     */
    private function requestsOf(array $route, SolverOptions $options): array
    {
        if (self::NO_REQUEST === $route['methods'] || self::NO_REQUEST === $route['schemes']) {
            return [null, null];
        }

        $unicode = str_contains(DelimitedPattern::fromDelimited($route['pathPattern'])->flags, 'u');
        $host = $route['hasHostRequirement'] && !$route['hostUnsupported'] ? $route['hostPattern'] : '{^.*$}s'.($unicode ? 'u' : '');
        $methods = self::listOf($this->methodsTaken($route['methods']), '[A-Z]+');
        $getAndHead = self::listOf(['GET', 'HEAD'], '');
        $anyScheme = self::listOf([], '[a-z][a-z0-9+.\-]*');
        $schemes = [] === $route['schemes'] ? $anyScheme : self::listOf($route['schemes'], '');
        $redirects = !$route['capturesTheSlash'] && $this->listHolds($route['methods'], ['GET']);

        try {
            $end = $this->readsOwnPathsForTheSlash($route, $options) ? strrpos($route['pathPattern'], '$') : false;
        } catch (ComplexityException|SemanticErrorException) {
            $end = strrpos($route['pathPattern'], '$');
        }

        $requests = [[$methods, $schemes, $host, false === $end ? $route['pathPattern'] : substr_replace($route['pathPattern'], '(?<!./)', $end, 0)]];
        $twoSlashes = false === $end || $this->readsTwoSlashesForTheSlash() ? false : strrpos($route['slashPattern'], '$');
        if (false !== $twoSlashes) {
            $requests[] = [$methods, $schemes, $host, substr_replace($route['slashPattern'], '(?<=//)', $twoSlashes, 0)];
        }

        if ($redirects && false !== $end) {
            $requests[] = [$getAndHead, $schemes, $host, $this->withoutTheSlashesPassedOn($route['pathPattern'], $route['slashesPassedOn'])];
        }

        if ($redirects) {
            $requests[] = [$getAndHead, false === $end ? $anyScheme : $schemes, $host, $route['redirectPattern']];
        }

        $paths = $this->pathsItMayTake($route, $options);
        if (false === $end && !$route['hostUnsupported'] && $paths === $route['pathPattern']) {
            return [$requests, null];
        }

        $mayTake = [[$methods, $schemes, $host, $paths]];
        if ($redirects && false !== $end) {
            $mayTake[] = [$getAndHead, $anyScheme, $host, substr_replace($route['pathPattern'], '(?<=./)', $end, 0)];
        }

        if ($redirects) {
            $mayTake[] = [$getAndHead, $anyScheme, $host, $route['redirectPattern']];
        }

        return [$route['hostUnsupported'] ? null : $requests, $mayTake];
    }

    /**
     * The pattern of one of the words, or of any word when none is listed.
     *
     * @param array<int, string> $words
     */
    private static function listOf(array $words, string $any): string
    {
        if ([] === $words) {
            return '{^'.$any.'$}';
        }

        return '{^(?:'.implode('|', array_map(static fn (string $word): string => preg_quote($word, '{'), array_values(array_unique($words)))).')$}';
    }

    /**
     * @param list<string> $parts
     *
     * @return array{method: string, scheme: string, host: string, path: string}
     */
    private static function request(array $parts): array
    {
        return ['method' => $parts[0] ?? '', 'scheme' => $parts[1] ?? '', 'host' => $parts[2] ?? '', 'path' => $parts[3] ?? ''];
    }

    /**
     * @return array{pattern: string, ignoredFlags: array<int, string>, unsupportedFlags: array<int, string>}
     */
    private function normalizePattern(string $regex): array
    {
        $pattern = DelimitedPattern::fromDelimited($regex);
        $flags = $pattern->flags;
        $normalizedFlags = '';
        $ignored = [];
        $unsupported = [];

        foreach (Bytes::split($flags) as $flag) {
            if (\in_array($flag, self::SUPPORTED_FLAGS, true)) {
                $normalizedFlags .= $flag;

                continue;
            }

            if (\in_array($flag, self::IGNORED_FLAGS, true)) {
                $ignored[] = $flag;

                continue;
            }

            $unsupported[] = $flag;
        }

        $normalized = new DelimitedPattern($pattern->pattern, $normalizedFlags, $pattern->delimiter);

        return [
            'pattern' => (string) $normalized,
            'ignoredFlags' => $ignored,
            'unsupportedFlags' => array_values(array_unique($unsupported)),
        ];
    }

    /**
     * Whether the hosts of the two routes can match the same name: null
     * when the solver gives up on them, which leaves the pair compared on
     * its paths with its hosts unread.
     *
     * @phpstan-param RouteDescriptor $left
     * @phpstan-param RouteDescriptor $right
     */
    private function hostsOverlap(
        array $left,
        array $right,
        SolverOptions $options,
        int &$skippedPairs,
        int &$hostChecks,
        int &$hostIntersections,
        int &$hostSkipped,
    ): ?bool {
        if (!$left['hasHostRequirement'] || !$right['hasHostRequirement']) {
            return true;
        }

        $hostChecks++;

        if ($left['hostUnsupported'] || $right['hostUnsupported']) {
            $hostSkipped++;

            return true;
        }

        try {
            $hostIntersections++;
            $intersection = $this->solver->intersection($left['hostPattern'], $right['hostPattern'], $options);
        } catch (ComplexityException|SemanticErrorException) {
            $skippedPairs++;
            $hostSkipped++;

            return null;
        }

        return !$intersection->isEmpty;
    }

    /**
     * Whether every request the inner route takes, the outer route takes
     * too, but for the path: no method, scheme or host of its own, or one
     * that holds the inner route's. The matchers send a HEAD request to a
     * route for GET. Null when the answer turns on a host the analysis
     * cannot read, or on two hosts the solver gives up on: the outer route
     * may take every request of the inner one, and the inner route is never
     * said unreachable for it.
     *
     * @phpstan-param RouteDescriptor $outer
     * @phpstan-param RouteDescriptor $inner
     */
    private function takesEveryRequestOf(array $outer, array $inner, SolverOptions $options): ?bool
    {
        $methods = $this->methodsTaken($outer['methods']);
        if (!$this->listHolds($methods, $inner['methods']) || !$this->listHolds($outer['schemes'], $inner['schemes'])) {
            return false;
        }

        if (!$outer['hasHostRequirement']) {
            return true;
        }

        if (!$inner['hasHostRequirement']) {
            return false;
        }

        if ($outer['hostUnsupported'] || $inner['hostUnsupported']) {
            return null;
        }

        try {
            return null === $this->solver->equivalent($outer['hostPattern'], $inner['hostPattern'], $options)->rightOnlyExample;
        } catch (ComplexityException|SemanticErrorException) {
            return null;
        }
    }

    /**
     * Whether a list of methods or schemes takes every value the inner one
     * takes: an empty list takes them all.
     *
     * @param array<int, string> $outer
     * @param array<int, string> $inner
     */
    private function listHolds(array $outer, array $inner): bool
    {
        if ([] === $outer) {
            return true;
        }

        return [] !== $inner && [] === array_diff($inner, $outer);
    }

    /**
     * @param bool $hostsUnread whether the solver gave up on the two hosts
     *
     * @phpstan-param RouteDescriptor $left
     * @phpstan-param RouteDescriptor $right
     *
     * @return array<int, string>
     */
    private function buildNotes(array $left, array $right, bool $hostsUnread): array
    {
        $notes = [];

        if ($left['hasCondition'] || $right['hasCondition']) {
            $notes[] = 'Route conditions were not evaluated.';
        }

        if ($hostsUnread || $left['hostUnsupported'] || $right['hostUnsupported']) {
            $notes[] = 'Host requirements were not evaluated.';
        }

        if ($left['index'] > $right['index']) {
            $notes[] = 'The router looks up the route with no variable by its path before it tries the other with a regex, whatever their order.';
        }

        return $notes;
    }

    /**
     * @param array<int|string, string> $methods
     *
     * @return array<int, string>
     */
    private function normalizeMethods(array $methods): array
    {
        if ([] === $methods) {
            return [];
        }

        $normalized = [];
        foreach ($methods as $method) {
            if (!\is_string($method) || '' === $method) {
                continue;
            }
            $normalized[] = Ascii::upper($method);
        }

        return [] === $normalized ? self::NO_REQUEST : array_values(array_unique($normalized));
    }

    /**
     * @param array<int|string, string> $schemes
     *
     * @return array<int, string>
     */
    private function normalizeSchemes(array $schemes): array
    {
        if ([] === $schemes) {
            return [];
        }

        $normalized = [];
        foreach ($schemes as $scheme) {
            if (!\is_string($scheme) || '' === $scheme) {
                continue;
            }
            $normalized[] = Ascii::lower($scheme);
        }

        return [] === $normalized ? self::NO_REQUEST : array_values(array_unique($normalized));
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     *
     * @return array<int, string>
     */
    private function intersectMethods(array $left, array $right): array
    {
        if ([] === $left && [] === $right) {
            return [];
        }

        if ([] === $left) {
            return array_values($right);
        }

        if ([] === $right) {
            return array_values($left);
        }

        return $this->sharedMethods($left, $right);
    }

    /**
     * The methods two routes that list some both take. Symfony's matchers
     * send a HEAD request to a route for GET: a route for HEAD shares its
     * requests with a route for GET there.
     *
     * @param array<int, string> $left
     * @param array<int, string> $right
     *
     * @return list<string>
     */
    private function sharedMethods(array $left, array $right): array
    {
        $methods = array_values(array_intersect($left, $right));
        if ($this->table->takesHeadWithGet && !\in_array('HEAD', $methods, true) && ((\in_array('HEAD', $left, true) && \in_array('GET', $right, true)) || (\in_array('GET', $left, true) && \in_array('HEAD', $right, true)))) {
            $methods[] = 'HEAD';
        }

        return $methods;
    }

    /**
     * The methods a route takes: those it lists, and HEAD with GET where
     * the router sends a HEAD request to a route for GET.
     *
     * @param array<int, string> $methods
     *
     * @return array<int, string>
     */
    private function methodsTaken(array $methods): array
    {
        return $this->table->takesHeadWithGet && \in_array('GET', $methods, true) && !\in_array('HEAD', $methods, true) ? [...$methods, 'HEAD'] : $methods;
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     *
     * @return array<int, string>
     */
    private function intersectSchemes(array $left, array $right): array
    {
        if ([] === $left && [] === $right) {
            return [];
        }

        if ([] === $left) {
            return array_values($right);
        }

        if ([] === $right) {
            return array_values($left);
        }

        return array_values(array_intersect($left, $right));
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     */
    private function methodsOverlap(array $left, array $right): bool
    {
        if (self::NO_REQUEST === $left || self::NO_REQUEST === $right) {
            return false;
        }

        if ([] === $left || [] === $right) {
            return true;
        }

        return [] !== $this->sharedMethods($left, $right);
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     */
    private function schemesOverlap(array $left, array $right): bool
    {
        if (self::NO_REQUEST === $left || self::NO_REQUEST === $right) {
            return false;
        }

        if ([] === $left || [] === $right) {
            return true;
        }

        return [] !== array_intersect($left, $right);
    }

    private function prefixOverlaps(string $left, string $right): bool
    {
        if ('' === $left || '' === $right) {
            return true;
        }

        return str_starts_with($left, $right) || str_starts_with($right, $left);
    }

    /**
     * @return array<int, string>
     */
    private function extractStaticSegments(string $path): array
    {
        $trimmed = trim($path, '/');
        if ('' === $trimmed) {
            return [];
        }

        $segments = explode('/', $trimmed);
        $staticSegments = [];

        foreach ($segments as $segment) {
            if ('' === $segment || str_contains($segment, '{')) {
                continue;
            }
            $staticSegments[] = $segment;
        }

        return $staticSegments;
    }

    private function resolveMinimizationAlgorithm(): MinimizationAlgorithm
    {
        $normalized = Ascii::lower(\trim($this->minimizationAlgorithm, " \t\n\r\0\x0B"));
        $algorithm = MinimizationAlgorithm::tryFrom($normalized);

        return $algorithm ?? MinimizationAlgorithm::Hopcroft;
    }

    private function resolveDeterminizationAlgorithm(): DeterminizationAlgorithm
    {
        return DeterminizationAlgorithm::tryFromName($this->determinizationAlgorithm) ?? DeterminizationAlgorithm::SubsetIndexed;
    }
}
