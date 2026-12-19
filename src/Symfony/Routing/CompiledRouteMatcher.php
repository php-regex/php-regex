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

use PHPRegex\Toolkit\Routing\RouteMatcher;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * The compiled matcher Symfony runs on the routes, as the reachability
 * analysis asks it.
 *
 * @internal
 */
final class CompiledRouteMatcher implements RouteMatcher
{
    private function __construct(private readonly RouteCollection $collection, private readonly CompiledUrlMatcher $matcher) {}

    /**
     * The matcher the framework runs, as its dumper compiles the routes
     * with no condition holding but the named route's, and the names of the
     * routes it looks up by their path, before any route it tries with a
     * regex: a route with no path variable that no route sorted before it
     * and tried with a regex matches, the routes being sorted by host first
     * when one names a host. Every other route with a condition is given no
     * method, so that the matcher sends it no request, and keeps its place:
     * the dumper sorts the routes on their paths and hosts alone, and
     * compiles a condition only with ExpressionLanguage, of which the copy
     * it reads holds none. The matcher redirects a GET or HEAD request for
     * its trailing slash or its scheme, which it then answers with the
     * route it redirects to, and with itself as "_redirect", a value no
     * route can give. No matcher and no name when the dumper refuses the
     * routes, as for a regex the engine refuses, which stops the router
     * too: every route is then read as tried with a regex.
     *
     * @param string|null $holds the route whose condition is read as holding
     *
     * @return array{self|null, array<string, true>}
     */
    public static function compile(RouteCollection $collection, ?string $holds = null): array
    {
        $routes = new RouteCollection();
        foreach ($collection->all() as $name => $route) {
            // The matcher answers a localized route with the name of its
            // canonical route, which its variants share: each copy answers
            // with its own name.
            $copy = (clone $route)->setCondition('');
            $copy->setDefaults(array_diff_key($copy->getDefaults(), ['_canonical_route' => true]));
            $routes->add((string) $name, (string) $name === $holds || '' === trim($route->getCondition(), " \t\n\r\0\x0B") ? $copy : $copy->setMethods(['']));
        }

        set_error_handler(static fn (): bool => true);

        try {
            $compiled = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
        } catch (\Throwable) {
            // A boundary: the routes belong to the application, and
            // whatever the dumper throws on them stops the router too.
            return [null, []];
        } finally {
            restore_error_handler();
        }

        $names = [];
        foreach (\is_array($compiled[1] ?? null) ? $compiled[1] : [] as $routesOfAPath) {
            foreach (\is_array($routesOfAPath) ? $routesOfAPath : [] as $compiledRoute) {
                $name = \is_array($compiledRoute) && \is_array($compiledRoute[0] ?? null) ? ($compiledRoute[0]['_route'] ?? null) : null;
                if (\is_string($name)) {
                    $names[$name] = true;
                }
            }
        }

        $matcher = new class($compiled, new RequestContext()) extends CompiledUrlMatcher implements RedirectableUrlMatcherInterface {
            /**
             * @return array{_route: string, _redirect: $this}
             */
            public function redirect(string $path, string $route, ?string $scheme = null): array
            {
                return ['_route' => $route, '_redirect' => $this];
            }
        };

        return [new self($collection, $matcher), $names];
    }

    /**
     * The path is given to the matcher encoded, as it decodes the path it
     * reads.
     *
     * The matcher tries the routes sharing a prefix with one regex, a mark
     * for each, and writes a mark off once its route has refused the
     * request, at an offset that holds while it reaches the marks in the
     * order of the regex: reaching a later one first, as PCRE's ordered
     * choice may, it leaves PCRE2 a regex it refuses, of which PHP warns.
     * It then answers with no route of that regex, as the router does: the
     * warning is the router's, and none of the analysis.
     */
    public function answer(array $request): array
    {
        $this->matcher->setContext(new RequestContext('', $request['method'], $request['host'], $request['scheme']));
        set_error_handler(static fn (): bool => true, \E_WARNING);

        try {
            $answer = $this->matcher->match(str_replace('%', '%25', $request['path']));
        } catch (RoutingException) {
            return [null, false];
        } finally {
            restore_error_handler();
        }

        $name = $answer['_route'] ?? null;

        return [\is_string($name) ? $name : null, $this->matcher === ($answer['_redirect'] ?? null)];
    }

    public function holding(string $name): ?self
    {
        return self::compile($this->collection, $name)[0];
    }

    public function without(array $names, string $holding): ?self
    {
        $without = array_flip($names);
        $left = new RouteCollection();
        foreach ($this->collection->all() as $declared => $route) {
            if (!isset($without[$declared])) {
                $left->add((string) $declared, $route);
            }
        }

        return self::compile($left, $holding)[0];
    }
}
