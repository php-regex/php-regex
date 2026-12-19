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

namespace PHPRegex\Symfony\Routing;

use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Routing\RouteConflictAnalyzer as RouteTableAnalyzer;
use PHPRegex\Toolkit\Routing\RouteConflictReport;
use PHPRegex\Toolkit\Routing\RouteDefinition;
use PHPRegex\Toolkit\Routing\RouteReachabilityReport;
use PHPRegex\Toolkit\Routing\RouteTable;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Detects Symfony route conflicts: the routes of a collection, as the
 * compiled matcher of the symfony/routing release installed reads them,
 * given to the conflict analysis Laravel's regex:routes runs too.
 *
 * @internal
 */
final class RouteConflictAnalyzer
{
    private static ?bool $trimsEveryTrailingSlash = null;

    private static ?bool $groupsHostsOnAnyVariable = null;

    private static ?bool $readsTwoSlashesForTheSlash = null;

    private readonly RouteTableAnalyzer $analyzer;

    public function __construct(
        Regex $regex,
        string $minimizationAlgorithm = 'hopcroft',
        ?LanguageSolver $solver = null,
        string $determinizationAlgorithm = 'subset_indexed',
    ) {
        $this->analyzer = new RouteTableAnalyzer($regex, $minimizationAlgorithm, $solver, $determinizationAlgorithm);
    }

    public function analyze(RouteCollection $collection, bool $includeOverlaps = true): RouteConflictReport
    {
        return $this->analyzer->analyze(self::table($collection), $includeOverlaps);
    }

    /**
     * The requests each route keeps once the routes the matcher tries
     * before it have taken theirs (see RouteTableAnalyzer::analyzeReachability()).
     */
    public function analyzeReachability(RouteCollection $collection): RouteReachabilityReport
    {
        return $this->analyzer->analyzeReachability(self::table($collection));
    }

    /**
     * The routes in their order, each as its compiler gives it, and the
     * matcher the framework runs on them.
     */
    private static function table(RouteCollection $collection): RouteTable
    {
        [$matcher, $lookedUpByPath] = CompiledRouteMatcher::compile($collection);

        $routes = [];
        foreach ($collection as $name => $route) {
            $routes[] = self::definition((string) $name, $route, isset($lookedUpByPath[(string) $name]));
        }

        return new RouteTable(
            $routes,
            trimsEveryTrailingSlash: self::trimsEveryTrailingSlash(),
            readsTwoSlashesForTheSlash: self::readsTwoSlashesForTheSlash(),
            groupsHostsOnAnyVariable: self::groupsHostsOnAnyVariable(),
            matcher: $matcher,
        );
    }

    private static function definition(string $name, Route $route, bool $lookedUpByPath): RouteDefinition
    {
        try {
            $compiled = $route->compile();
        } catch (\Throwable $exception) {
            // A boundary: the route and its compiler belong to the
            // application, and whatever they throw only skips that route.
            return RouteDefinition::uncompiled($name, $route->getPath(), $exception->getMessage());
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
        foreach ($route->getRequirements() as $variable => $requirement) {
            if (\is_string($requirement)) {
                $requirements[(string) $variable] = $requirement;
            }
        }

        return new RouteDefinition(
            $name,
            $route->getPath(),
            $compiled->getRegex(),
            $compiled->getStaticPrefix(),
            $lastRequirement,
            $endVariable,
            null !== $endVariable && $route->hasDefault($endVariable[0]),
            $route->getHost(),
            $compiled->getHostRegex(),
            $requirements,
            array_values($route->getMethods()),
            array_values($route->getSchemes()),
            '' !== trim($route->getCondition(), " \t\n\r\0\x0B"),
            $lookedUpByPath,
        );
    }

    /**
     * Whether the compiled matcher trims every trailing slash of a request
     * off before it looks a route up by its path, as symfony/routing does
     * before 6.4.51, 7.4.24 and 8.1.12, and on 8.0, and reads "//" for the
     * slash of "/". Since those releases, it looks a route up for a request
     * with one trailing slash at most, tries the routes with a regex on any
     * other, and reads no trailing slash on "/". Read on the matcher
     * installed: whether "/a/" takes "/a//" before a catch-all declared
     * after it.
     */
    private static function trimsEveryTrailingSlash(): bool
    {
        if (null === self::$trimsEveryTrailingSlash) {
            $routes = new RouteCollection();
            $routes->add('a', new Route('/a/'));
            $routes->add('any', new Route('/{p<.*>}'));
            self::$trimsEveryTrailingSlash = 'a' === (new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), new RequestContext()))->match('/a//')['_route'];
        }

        return self::$trimsEveryTrailingSlash;
    }

    /**
     * Whether the compiled matcher reads a path ending on two slashes for
     * the slash of a route ending on a variable with no slash after it, as
     * symfony/routing does before 7.4.26, 8.1.14 and 8.2.1, on 6.4 through
     * 6.4.51, and on 8.0. Read on the matcher installed: whether
     * "/{x<[^/]+>?}" passes "//" on to a catch-all declared after it.
     */
    private static function readsTwoSlashesForTheSlash(): bool
    {
        if (null === self::$readsTwoSlashesForTheSlash) {
            $routes = new RouteCollection();
            $routes->add('x', new Route('/{x<[^/]+>?}'));
            $routes->add('any', new Route('/{p<.*>}'));
            self::$readsTwoSlashesForTheSlash = 'any' === (new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), new RequestContext()))->match('//')['_route'];
        }

        return self::$readsTwoSlashesForTheSlash;
    }

    /**
     * Whether the dumper groups the routes on any variable of their host,
     * as symfony/routing does before 6.4.51, 7.4.24 and 8.1.12, and on 8.0.
     * Read on the dumper installed: whether a route on "a-{x}.b" declared
     * after one on "{x}.b" answers first, a route before both naming its
     * host.
     */
    private static function groupsHostsOnAnyVariable(): bool
    {
        if (null === self::$groupsHostsOnAnyVariable) {
            $routes = new RouteCollection();
            $routes->add('first', (new Route('/first'))->setHost('a-{x}.b'));
            $routes->add('earlier', (new Route('/p'))->setHost('{x}.b'));
            $routes->add('later', (new Route('/p'))->setHost('a-{x}.b'));
            self::$groupsHostsOnAnyVariable = 'later' === (new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), new RequestContext('', 'GET', 'a-c.b')))->match('/p')['_route'];
        }

        return self::$groupsHostsOnAnyVariable;
    }
}
