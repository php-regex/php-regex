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
use Illuminate\Routing\Router;
use PHPRegex\Laravel\Routing\RouteTableReader;
use PHPRegex\Toolkit\Routing\RouteDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
        $router = $compilesSchemes ? new Router(new Dispatcher($container), $container) : self::routerCompilingNoScheme($container);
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
     * A router whose routes compile as Laravel's did before 13: with no
     * scheme.
     */
    private static function routerCompilingNoScheme(Container $container): Router
    {
        return new class(new Dispatcher($container), $container) extends Router {
            /**
             * @param list<string>|string    $methods
             * @param string                 $uri
             * @param array<mixed>|\Closure $action
             */
            public function newRoute($methods, $uri, $action)
            {
                $route = new class($methods, $uri, $action) extends Route {
                    public function toSymfonyRoute()
                    {
                        return parent::toSymfonyRoute()->setSchemes([]);
                    }
                };

                return $route->setRouter($this)->setContainer($this->container);
            }
        };
    }
}
