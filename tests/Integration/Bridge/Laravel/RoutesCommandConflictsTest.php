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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Tests\Support\JsonContract;
use PHPUnit\Framework\Attributes\Test;

/**
 * regex:routes finds the routes an earlier route shadows or overlaps, as
 * Symfony's regex:routes does, from the routes as Laravel matches them:
 * in the order they were declared, the fallback last, on the path with its
 * trailing slashes trimmed off, under their methods, schemes, domains and
 * where() constraints.
 */
// The local disk serves its files through a route of its own from Laravel 11.
#[WithConfig('filesystems.disks.local.serve', false)]
final class RoutesCommandConflictsTest extends LaravelTestCase
{
    #[Test]
    public function test_a_route_an_earlier_one_takes_every_request_of_is_shadowed(): void
    {
        Route::get('/users/{id}', static fn (): string => '')->name('users.show');
        Route::get('/users/create', static fn (): string => '')->name('users.create');

        // Oracle: Laravel's router answers the later route's path with the earlier one.
        $this->assertSame('users.show', $this->matched('GET', '/users/create'));

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString(' Routes ', $output);
        $this->assertStringContainsString('Shadowed : 1', $output);
        $this->assertStringContainsString('FAIL  1 shadowed routes detected.', $output);
        $this->assertStringContainsString('FAIL  users.show (#1) ↳ users.create (#2)', $output);
        $this->assertStringContainsString('↳ Route: /users/{id}', $output);
        $this->assertStringContainsString('↳ Conflict: /users/create', $output);
        $this->assertStringContainsString('↳ Scope: GET|HEAD', $output);
        $this->assertStringContainsString('↳ Example: "/users/create"', $output);
        $this->assertStringContainsString('Less specific route declared BEFORE more specific route.', $output);
    }

    /**
     * Neither route takes every path of the other: the overlap is counted,
     * and listed with --show-overlaps, as Symfony's regex:routes lists it.
     */
    #[Test]
    public function test_two_routes_sharing_some_paths_overlap(): void
    {
        Route::get('/items/{a}', static fn (): string => '')->where('a', '[a-m]+')->name('items.first');
        Route::get('/items/{b}', static fn (): string => '')->where('b', '[h-z]+')->name('items.second');

        // Oracle: each route keeps a path, and the earlier one wins the paths both match.
        $this->assertSame('items.first', $this->matched('GET', '/items/a'));
        $this->assertSame('items.first', $this->matched('GET', '/items/h'));
        $this->assertSame('items.second', $this->matched('GET', '/items/z'));

        [$exitCode, $output] = $this->runCommand('regex:routes');
        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('WARN  1 overlapping routes detected. Use --show-overlaps to include them.', $output);
        $this->assertStringNotContainsString('items.first (#1)', $output);

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--show-overlaps' => true]);
        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('WARN  1 overlapping routes detected. Listed below.', $output);
        $this->assertStringContainsString('WARN  items.first (#1) ↳ items.second (#2)', $output);
        $this->assertStringContainsString('The earlier route wins every path both routes match.', $output);
    }

    /**
     * Methods, where() constraints and whereNumber() keep routes apart, as
     * they do in Laravel's router.
     */
    #[Test]
    public function test_methods_and_constraints_keep_routes_apart(): void
    {
        Route::get('/orders/{id}', static fn (): string => '')->whereNumber('id')->name('orders.show');
        Route::get('/orders/latest', static fn (): string => '')->name('orders.latest');
        Route::post('/orders/{id}', static fn (): string => '')->name('orders.update');
        Route::post('/orders/archive', static fn (): string => '')->name('orders.archive');

        // Oracle: each route keeps the requests the test reads it with.
        $this->assertSame('orders.latest', $this->matched('GET', '/orders/latest'));
        $this->assertSame('orders.show', $this->matched('GET', '/orders/7'));
        // The POST route after the POST one with a variable is the one shadowed.
        $this->assertSame('orders.update', $this->matched('POST', '/orders/archive'));

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('FAIL  1 shadowed routes detected.', $output);
        $this->assertStringContainsString('orders.update (#3) ↳ orders.archive (#4)', $output);
        $this->assertStringContainsString('↳ Scope: POST', $output);
        $this->assertStringNotContainsString('orders.latest (#2)', $output);
    }

    /**
     * A route on a domain takes the requests of that domain alone: an
     * earlier route on any domain shadows it, where the router tries the
     * routes in the order they were declared, and none where it tries the
     * routes on a domain first, as later releases do. The verdict follows
     * the router installed.
     */
    #[Test]
    public function test_a_domain_is_read_as_the_router_reads_it(): void
    {
        Route::domain('api.example.com')->group(static function (): void {
            Route::get('/status', static fn (): string => '')->name('api.status');
        });
        Route::get('/status', static fn (): string => '')->name('status');
        Route::get('/ping', static fn (): string => '')->name('ping');
        Route::domain('api.example.com')->group(static function (): void {
            Route::get('/ping', static fn (): string => '')->name('api.ping');
        });

        // Oracle: each domain route keeps its path on its domain, or not.
        $this->assertSame('api.status', $this->matched('GET', 'http://api.example.com/status'));
        $this->assertSame('status', $this->matched('GET', 'http://www.example.com/status'));
        $domainFirst = 'api.ping' === $this->matched('GET', 'http://api.example.com/ping');

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertStringNotContainsString('↳ api.status', $output);
        $this->assertStringNotContainsString('api.status (#1) ↳ status', $output);
        if ($domainFirst) {
            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('PASS  No route conflicts detected.', $output);
        } else {
            $this->assertSame(1, $exitCode, $output);
            $this->assertStringContainsString('ping (#3) ↳ api.ping (#4)', $output);
        }
    }

    /**
     * Laravel trims the trailing slashes off the path before it decodes it
     * and matches a route: a path ending on a written slash goes to the
     * route of the path it is trimmed to, and one ending on an encoded
     * slash, %2F, reaches a route that matches the slash. The later route
     * keeps that path, and takes every path of the earlier one: no conflict.
     */
    #[Test]
    public function test_a_slash_decoded_after_the_trim_reaches_the_route(): void
    {
        Route::get('/g/{x}', static fn (): string => '')->where('x', '[a-z]+')->name('g.word');
        Route::get('/g/{y}', static fn (): string => '')->where('y', '[a-z]+/?')->name('g.slash');

        // Oracle: the written slash goes to the earlier route, the encoded
        // one to the later.
        $this->assertSame('g.word', $this->matched('GET', '/g/abc/'));
        $this->assertSame('g.word', $this->matched('GET', '/g/abc'));
        $this->assertSame('g.slash', $this->matched('GET', '/g/abc%2F'));

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--show-overlaps' => true]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringNotContainsString('shadowed routes detected', $output);
        $this->assertStringContainsString('PASS  No route conflicts detected.', $output);
    }

    /**
     * The fallback route is tried after every other, wherever it was
     * declared: it shadows none of them.
     */
    #[Test]
    public function test_the_fallback_route_is_read_last(): void
    {
        Route::fallback(static fn (): string => '')->name('fallback');
        Route::get('/about', static fn (): string => '')->name('about');

        // Oracle: the route declared after the fallback answers its path.
        $this->assertSame('about', $this->matched('GET', '/about'));

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('PASS  No route conflicts detected.', $output);
    }

    #[Test]
    public function test_the_debug_rows_come_under_verbose(): void
    {
        Route::get('/users/{id}', static fn (): string => '')->name('users.show');
        Route::get('/users/create', static fn (): string => '')->name('users.create');

        [, $output] = $this->runCommand('regex:routes', ['-v' => true]);

        $this->assertStringContainsString('Debug', $output);
        $this->assertStringContainsString('Pairs total', $output);
    }

    /**
     * A route the compiler refuses is left out of the analysis, and the
     * debug rows say why; the routes beside it are still read.
     */
    #[Test]
    public function test_a_route_the_compiler_refuses_is_left_out_and_named(): void
    {
        Route::get('/x/{v}', static fn (): string => '')->where('v', '')->name('empty');
        Route::get('/users/{id}', static fn (): string => '')->name('users.show');
        Route::get('/users/create', static fn (): string => '')->name('users.create');

        [$exitCode, $output] = $this->runCommand('regex:routes', ['-v' => true]);

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Skipped route empty', $output);
        $this->assertStringContainsString('Route compile failed: Routing requirement for "v" cannot be empty.', $output);
        $this->assertStringContainsString('FAIL  users.show (#2) ↳ users.create (#3)', $output);
    }

    #[Test]
    public function test_an_application_without_routes_has_no_conflict(): void
    {
        [$exitCode, $output] = $this->runCommand('regex:routes', ['--format' => 'json']);

        $this->assertSame(0, $exitCode, $output);
        $document = JsonContract::decodeDocument($output);
        JsonContract::assertShape('laravel_routes', $document);
        $this->assertSame([], $document['routes']);
        $conflicts = JsonContract::asArray($document['conflicts']);
        $this->assertSame([['label' => 'Routes', 'value' => 0]], $conflicts['meta']);
        $this->assertSame([['severity' => 'pass', 'message' => 'No routes found.']], $conflicts['summary']);
    }

    /**
     * The router keeps one route for each method of a path: a later route
     * on the same method and path replaces the earlier one for that method,
     * in the place the earlier one held. The earlier route keeps the other
     * methods, and nothing shadows the later one.
     */
    #[Test]
    public function test_a_route_replaced_for_one_method_keeps_the_others(): void
    {
        Route::match(['GET', 'POST'], '/a', static fn (): string => '')->name('a.both');
        Route::post('/a', static fn (): string => '')->name('a.post');

        // Oracle: the later route answers POST, the earlier one GET.
        $this->assertSame('a.post', $this->matched('POST', '/a'));
        $this->assertSame('a.both', $this->matched('GET', '/a'));

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--show-overlaps' => true]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringNotContainsString('a.both (#', $output);
        $this->assertStringNotContainsString('a.post (#', $output);
    }

    /**
     * The replacing route is tried in the place of the route it replaced:
     * a route declared between them comes after it.
     */
    #[Test]
    public function test_a_route_that_replaces_another_is_tried_in_its_place(): void
    {
        Route::match(['GET', 'POST'], '/b', static fn (): string => '')->name('b.both');
        Route::post('/{x}', static fn (): string => '')->name('any.post');
        Route::post('/b', static fn (): string => '')->name('b.post');

        // Oracle: the replacing route answers its path before the route
        // declared between them.
        $this->assertSame('b.post', $this->matched('POST', '/b'));
        $this->assertSame('any.post', $this->matched('POST', '/c'));
        $this->assertSame('b.both', $this->matched('GET', '/b'));

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringNotContainsString('shadowed routes detected', $output);
        $this->assertStringNotContainsString('↳ b.post', $output);
    }

    /**
     * A route whose every method a later route took is tried for none; the
     * route that took them answers each method in the place the first route
     * of that method and path held, which may differ from one method to the
     * next.
     */
    #[Test]
    public function test_a_route_replaced_for_every_method_is_tried_for_none(): void
    {
        Route::get('/c', static fn (): string => '')->name('c.get');
        Route::post('/{z}', static fn (): string => '')->name('any.post');
        Route::match(['GET', 'POST'], '/c', static fn (): string => '')->name('c.both');

        // Oracle: the later route answers GET in the place of the first
        // one, and POST after the route with a variable, which takes it.
        $this->assertSame('c.both', $this->matched('GET', '/c'));
        $this->assertSame('c.both', $this->matched('HEAD', '/c'));
        $this->assertSame('any.post', $this->matched('POST', '/c'));

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--show-overlaps' => true]);

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('FAIL  1 shadowed routes detected.', $output);
        $this->assertMatchesRegularExpression('/FAIL  any\.post \(#\d\) ↳ c\.both \(#\d\)/', $output);
        $this->assertStringContainsString('↳ Scope: POST', $output);
        $this->assertStringNotContainsString('c.get (#', $output);
    }

    /**
     * The router tries a route for HEAD only while it keeps HEAD: a route
     * for GET a later route took HEAD from no longer takes a HEAD request.
     */
    #[Test]
    public function test_a_route_that_lost_head_takes_no_head_request(): void
    {
        Route::get('/x/{id}', static fn (): string => '')->where('id', 'b')->name('x.get');
        Route::match(['HEAD'], '/x/b', static fn (): string => '')->name('x.head');
        Route::match(['HEAD', 'POST'], '/x/{id}', static fn (): string => '')->where('id', 'c')->name('x.other');

        // Oracle: the first route keeps GET alone, and HEAD of its path goes
        // to the route declared for it.
        $this->assertSame('x.get', $this->matched('GET', '/x/b'));
        $this->assertSame('x.head', $this->matched('HEAD', '/x/b'));
        $this->assertSame('x.other', $this->matched('HEAD', '/x/c'));

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--show-overlaps' => true]);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('PASS  No route conflicts detected.', $output);
    }

    /**
     * Under route:cache the compiled matcher tries every route the
     * collection lists in its order, the replaced one included: the
     * earlier route answers the method the later one replaced.
     */
    #[Test]
    public function test_the_cached_routes_are_read_as_the_compiled_matcher_tries_them(): void
    {
        Route::match(['GET', 'POST'], '/a', static fn (): string => '')->name('a.both');
        Route::post('/a', static fn (): string => '')->name('a.post');
        $router = $this->application()->make(Router::class);
        $this->assertInstanceOf(Router::class, $router);
        $routes = $router->getRoutes();
        $this->assertInstanceOf(RouteCollection::class, $routes);
        $router->setCompiledRoutes($routes->compile());

        // Oracle: the compiled matcher answers POST with the earlier route.
        $this->assertSame('a.both', $this->matched('POST', '/a'));

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('FAIL  a.both (#1) ↳ a.post (#2)', $output);
        $this->assertStringContainsString('↳ Scope: POST', $output);
    }

    /**
     * The example path is printed as written, a console tag in it too.
     */
    #[Test]
    public function test_the_example_path_keeps_a_console_tag_as_text(): void
    {
        Route::get('/{p}', static fn (): string => '')->name('any');
        Route::get('/<error>x', static fn (): string => '')->name('tagged');

        // Oracle: the earlier route takes the later one's path.
        $this->assertSame('any', $this->matched('GET', '/<error>x'));

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('FAIL  any (#1) ↳ tagged (#2)', $output);
        $this->assertStringContainsString('↳ Example: "/<error>x"', $output);
    }

    /**
     * The first route takes every request of the second. Its constraint is
     * one the analysis does not read: the command names the two routes and
     * does not pass, in text and in JSON, and exits 0, as nothing is found.
     */
    #[Test]
    public function test_the_routes_not_compared_are_named(): void
    {
        Route::get('/x/{a}', static fn (): string => '')->where('a', '(?(?=b)b[a-z]*|[a-z]+)')->name('words');
        Route::get('/x/{b}', static fn (): string => '')->where('b', '[a-z]+')->name('letters');
        $this->assertSame(['words', 'words'], [$this->matched('GET', '/x/a'), $this->matched('GET', '/x/b')]);

        [$exitCode, $output] = $this->runCommand('regex:routes');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('WARN  1 pairs of routes could not be compared: words (#1) with letters (#2).', $output);
        $this->assertStringContainsString('WARN  No route conflicts detected, but not every route could be compared.', $output);
        $this->assertStringNotContainsString('PASS  No route conflicts', $output);

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--format' => 'json']);

        $this->assertSame(0, $exitCode, $output);
        $document = JsonContract::decodeDocument($output);
        JsonContract::assertShape('laravel_routes', $document);
        $conflicts = JsonContract::asArray($document['conflicts']);
        $this->assertSame([['severity' => 'warn', 'message' => '1 pairs of routes could not be compared: words (#1) with letters (#2).']], $conflicts['warnings']);
        $this->assertSame([['severity' => 'warn', 'message' => 'No route conflicts detected, but not every route could be compared.']], $conflicts['summary']);
    }

    #[Test]
    public function test_the_json_document_holds_the_conflicts(): void
    {
        Route::get('/users/{id}', static fn (): string => '')->name('users.show');
        Route::get('/users/create', static fn (): string => '')->name('users.create');

        [$exitCode, $output] = $this->runCommand('regex:routes', ['--format' => 'json']);

        $this->assertSame(1, $exitCode, $output);
        $document = JsonContract::decodeDocument($output);
        JsonContract::assertShape('laravel_routes', $document);
        $conflicts = JsonContract::asArray($document['conflicts']);
        $this->assertSame('routes', $conflicts['id']);
        $issues = JsonContract::asArray($conflicts['issues']);
        $this->assertCount(1, $issues);
        $issue = JsonContract::asArray($issues[0]);
        $this->assertSame(['shadowed', 'fail', 'users.show (#1) ↳ users.create (#2)'], [$issue['kind'], $issue['severity'], $issue['title']]);
    }

    protected function getPackageProviders($app): array
    {
        return [PHPRegexServiceProvider::class];
    }

    private function matched(string $method, string $uri): ?string
    {
        $router = $this->application()->make(Router::class);
        $this->assertInstanceOf(Router::class, $router);

        return $router->getRoutes()->match(Request::create($uri, $method))->getName();
    }
}
