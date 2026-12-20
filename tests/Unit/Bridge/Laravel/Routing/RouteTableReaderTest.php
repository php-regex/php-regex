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

namespace PHPRegex\Tests\Unit\Bridge\Laravel\Routing;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use PHPRegex\Laravel\Routing\RouteTableReader;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Routing\RouteConflictAnalyzer;
use PHPRegex\Toolkit\Routing\RouteDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The router checks the scheme of an http or a secure route before it
 * matches it. The compiled matcher of route:cache checks the schemes the
 * compiled routes hold, and Laravel compiled none before 13: the cached
 * routes take a request on any scheme there.
 */
final class RouteTableReaderTest extends TestCase
{
    /**
     * @param list<string> $httpSchemes   the schemes the cached http route is read with
     * @param list<string> $secureSchemes the schemes the cached secure route is read with
     */
    #[Test]
    #[DataProvider('provideCompilers')]
    public function test_the_cached_routes_take_the_schemes_their_compiled_routes_hold(bool $compilesSchemes, string $cachedMatch, array $httpSchemes, array $secureSchemes): void
    {
        $container = new Container();
        $router = self::routerCompiling($container, $compilesSchemes);
        $router->get('/users/{id}', ['http', 'uses' => static fn (): string => ''])->name('users.show');
        $router->get('/users/create', ['https', 'uses' => static fn (): string => ''])->name('users.create');
        $routes = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);
        $cached = $routes->toCompiledRouteCollection($router, $container);

        // Oracle: the router checks the scheme; the compiled matcher checks
        // the schemes the compiled routes hold.
        $request = Request::create('https://localhost/users/create');
        $this->assertSame('users.create', $routes->match($request)->getName());
        $this->assertSame($cachedMatch, $cached->match($request)->getName());

        $schemes = static fn (RouteDefinition $route): array => $route->schemes;
        $this->assertSame([['http'], ['https']], array_map($schemes, RouteTableReader::read($routes)->routes));
        $this->assertSame([$httpSchemes, $secureSchemes], array_map($schemes, RouteTableReader::read($cached)->routes));
    }

    /**
     * @return iterable<string, array{compilesSchemes: bool, cachedMatch: string, httpSchemes: list<string>, secureSchemes: list<string>}>
     */
    public static function provideCompilers(): iterable
    {
        yield 'a release compiling the schemes' => ['compilesSchemes' => true, 'cachedMatch' => 'users.create', 'httpSchemes' => ['http'], 'secureSchemes' => ['https']];
        yield 'a release compiling none' => ['compilesSchemes' => false, 'cachedMatch' => 'users.show', 'httpSchemes' => [], 'secureSchemes' => []];
    }

    /**
     * route:cache keeps the path and the constraints of each route as
     * written, and the compiled matcher decodes the request as the router
     * does: a slash a variable takes, a "%2F" in a static path or a prefix,
     * a variable kept off the slash, read from the cached routes, give the
     * table and the conflicts read from the routes the router holds.
     */
    #[Test]
    public function test_the_cached_routes_read_a_slash_as_the_router_does(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $action = static fn (): string => '';
        $router->get('/a/{b}', $action)->where('b', '.+')->name('a.any');
        $router->get('/a/x/y', $action)->name('a.static');
        $router->get('/p%2Fq', $action)->name('encoded');
        $router->get('/p/q', $action)->name('decoded');
        $router->get('/s/{slug}', $action)->where('slug', '[^/]++')->name('slug');
        $router->get('/s/x', $action)->name('s.static');
        $router->prefix('pre%2Ffix')->group(static function (Router $router) use ($action): void {
            $router->get('/{x}', $action)->name('pre.x');
        });
        $routes = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);
        $cached = $routes->toCompiledRouteCollection($router, $container);

        // Oracle: the cached routes answer each request as the router does.
        $answers = [
            '/a/x/y' => 'a.any', '/a/x%2Fy' => 'a.any', '/a/x/' => 'a.any', '/a/x%2F' => 'a.any',
            '/p/q' => 'decoded', '/p%2Fq' => 'decoded', '/p%252Fq' => 'encoded',
            '/s/x' => 'slug', '/s/x%2Fy' => null,
            '/pre%252Ffix/z' => 'pre.x', '/pre%2Ffix/z' => null, '/pre/fix/z' => null,
        ];
        foreach ($answers as $path => $name) {
            $this->assertSame([$name, $name], [self::answer($routes, $path), self::answer($cached, $path)], 'Oracle: '.$path.'.');
        }

        $table = RouteTableReader::read($routes);
        $this->assertSame(['/a/{b}', '/a/x/y', '/p%2Fq', '/p/q', '/s/{slug}', '/s/x', '/pre%2Ffix/{x}'], array_map(static fn (RouteDefinition $route): string => $route->path, $table->routes));
        $this->assertEquals($table, RouteTableReader::read($cached));

        $analyzer = new RouteConflictAnalyzer(Regex::create(['cache' => null]));
        $report = $analyzer->analyze($table);
        $this->assertNotSame([], $report->conflicts);
        $this->assertEquals($report, $analyzer->analyze(RouteTableReader::read($cached)));
    }

    /**
     * The route that answers a GET request, null for none.
     */
    private static function answer(RouteCollectionInterface $routes, string $path): ?string
    {
        try {
            return $routes->match(Request::create($path))->getName();
        } catch (NotFoundHttpException) {
            return null;
        }
    }

    /**
     * Laravel 10 keys its list of routes by the last method and the path:
     * a later route with that key takes the slot of the earlier one, which
     * the list no longer holds. The router still tries each method in the
     * order of its own table, where the later route answers GET in the
     * place of the earlier one and POST after the route that takes it.
     */
    #[Test]
    public function test_a_route_taking_the_slot_of_another_keeps_the_place_of_each_method(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $collection = self::collectionKeyedByTheLastMethod();
        $router->setRoutes($collection);
        $router->get('/c', static fn (): string => '')->name('c.get');
        $router->post('/{z}', static fn (): string => '')->name('any.post');
        $router->match(['GET', 'POST'], '/c', static fn (): string => '')->name('c.both');

        // Oracle: the list lost c.get, and the router answers GET in its
        // place and POST after the route with a variable.
        $this->assertSame(['c.both', 'any.post'], array_map(static fn (Route $route): ?string => $route->getName(), $collection->getRoutes()));
        $this->assertSame('c.both', $collection->match(Request::create('/c'))->getName());
        $this->assertSame('any.post', $collection->match(Request::create('/c', 'POST'))->getName());

        $read = array_map(static fn (RouteDefinition $route): array => [$route->name, $route->methods], RouteTableReader::read($collection)->routes);
        $this->assertSame([['c.both', ['GET', 'HEAD']], ['any.post', ['POST']], ['c.both', ['POST']]], $read);
    }

    /**
     * Laravel 10 drops from its list a route whose last method and path a
     * later route shares, though the table of its other methods keeps it:
     * the router answers GET with it.
     */
    #[Test]
    public function test_a_route_the_list_lost_is_read_from_the_table_of_its_methods(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $collection = self::collectionKeyedByTheLastMethod();
        $router->setRoutes($collection);
        $router->get('/a', static fn (): string => '')->name('a.get');
        $router->match(['POST', 'HEAD'], '/a', static fn (): string => '')->name('a.other');

        // Oracle: the list holds a.other alone, and the router answers GET
        // with a.get.
        $this->assertSame(['a.other'], array_map(static fn (Route $route): ?string => $route->getName(), $collection->getRoutes()));
        $this->assertSame('a.get', $collection->match(Request::create('/a'))->getName());
        $this->assertSame('a.other', $collection->match(Request::create('/a', 'HEAD'))->getName());

        $read = array_map(static fn (RouteDefinition $route): array => [$route->name, $route->methods], RouteTableReader::read($collection)->routes);
        $this->assertSame([['a.other', ['POST', 'HEAD']], ['a.get', ['GET']]], $read);
    }

    /**
     * A collection keyed as Laravel 10 keys its list: by the last method
     * of a route and its path.
     */
    private static function collectionKeyedByTheLastMethod(): RouteCollection
    {
        return new class extends RouteCollection {
            /**
             * @param Route $route
             */
            protected function addToCollections($route): void
            {
                $domainAndUri = ($route->getDomain() ?? '').$route->uri();
                $last = '';
                foreach ($route->methods() as $method) {
                    if (\is_string($method)) {
                        $table = $this->routes[$method] ?? [];
                        $table = \is_array($table) ? $table : [];
                        $table[$domainAndUri] = $route;
                        $this->routes[$method] = $table;
                        $last = $method;
                    }
                }
                $this->allRoutes[$last.$domainAndUri] = $route;
            }
        };
    }

    /**
     * A router whose routes compile as Laravel 13 does, with the scheme of
     * an http or a secure route, or as Laravel did before, with none: the
     * test reads both whatever release is installed.
     */
    private static function routerCompiling(Container $container, bool $compilesSchemes): Router
    {
        return new class($compilesSchemes, new Dispatcher($container), $container) extends Router {
            public function __construct(private readonly bool $compilesSchemes, Dispatcher $events, Container $container)
            {
                parent::__construct($events, $container);
            }

            /**
             * @param list<string>|string    $methods
             * @param string                 $uri
             * @param array<mixed>|\Closure $action
             */
            public function newRoute($methods, $uri, $action)
            {
                $route = new class($this->compilesSchemes, $methods, $uri, $action) extends Route {
                    /**
                     * @param list<string>|string    $methods
                     * @param string                 $uri
                     * @param array<mixed>|\Closure $action
                     */
                    public function __construct(private readonly bool $compilesSchemes, $methods, $uri, $action)
                    {
                        parent::__construct($methods, $uri, $action);
                    }

                    public function toSymfonyRoute()
                    {
                        return parent::toSymfonyRoute()->setSchemes($this->compilesSchemes ? match (true) {
                            $this->httpOnly() => ['http'],
                            $this->secure() => ['https'],
                            default => [],
                        } : []);
                    }
                };

                return $route->setRouter($this)->setContainer($this->container);
            }
        };
    }
}
