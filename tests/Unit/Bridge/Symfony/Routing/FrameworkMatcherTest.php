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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Routing;

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class FrameworkMatcherTest extends TestCase
{
    /**
     * A path is the one a route reads, as the analyzer gives its examples:
     * the matcher decodes the path of a request, so a "%" of the route's
     * path reaches it encoded, never as the start of an escape.
     */
    #[Test]
    public function test_a_path_holding_a_percent_sign_reaches_the_route_that_reads_it(): void
    {
        $routes = new RouteCollection();
        $routes->add('literal', new Route('/literal%41'));
        $routes->add('decoded', new Route('/literalA'));

        $this->assertSame('literal', FrameworkMatcher::reached($routes, 'GET', '/literal%41'));
        $this->assertTrue(FrameworkMatcher::serves($routes, 'literal', ['method' => 'GET', 'scheme' => 'http', 'host' => 'localhost', 'path' => '/literal%41']));
        $this->assertSame('decoded', FrameworkMatcher::reached($routes, 'GET', '/literalA'));
        $this->assertSame('404', FrameworkMatcher::answer(new RouteCollection(), 'GET', '/literal%41'));
    }

    /**
     * The matcher's answer to a request: a redirect, a match, a path no
     * route matches, or a path a route matches for other methods alone.
     */
    #[Test]
    #[DataProvider('provideAnswers')]
    public function test_the_answer_tells_a_method_mismatch_from_a_missing_path(string $method, string $path, string $answer, ?string $reached): void
    {
        $collection = new RouteCollection();
        $collection->add('foo', (new Route('/foo/'))->setMethods(['GET']));

        $this->assertSame($answer, FrameworkMatcher::answer($collection, $method, $path));
        $this->assertSame($reached, FrameworkMatcher::reached($collection, $method, $path));
    }

    /**
     * @return iterable<string, array{method: string, path: string, answer: string, reached: string|null}>
     */
    public static function provideAnswers(): iterable
    {
        yield 'a redirect' => ['method' => 'GET', 'path' => '/foo', 'answer' => 'redirect', 'reached' => 'foo'];
        yield 'a match' => ['method' => 'GET', 'path' => '/foo/', 'answer' => 'match', 'reached' => 'foo'];
        yield 'a path no route matches' => ['method' => 'GET', 'path' => '/bar', 'answer' => '404', 'reached' => null];
        yield 'a path matched for another method' => ['method' => 'POST', 'path' => '/foo/', 'answer' => '405', 'reached' => null];
    }

    /**
     * symfony/routing looks a route with no variable up for a request with
     * one trailing slash at most since 6.4.51, 7.4.24 and 8.1.12, never on
     * 8.0, and tries the routes with a regex on a request with more: before,
     * it trims every trailing slash off the request first. A request no
     * route takes is still redirected with its slashes trimmed off.
     */
    #[Test]
    public function test_the_matcher_trims_every_trailing_slash_before_symfony_routing_6_4_51_7_4_24_and_8_1_12(): void
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo'));
        $collection->add('slashes', new Route('/{p<foo//>}'));
        $trims = !InstalledVersions::satisfies(new VersionParser(), 'symfony/routing', '~6.4.51 || ~7.4.24 || >=8.1.12');

        $this->assertSame($trims, FrameworkMatcher::trimsEveryTrailingSlash());
        $this->assertSame($trims ? 'foo' : 'slashes', FrameworkMatcher::reached($collection, 'GET', '/foo//'));
        $this->assertSame('foo', FrameworkMatcher::reached($collection, 'GET', '/foo/'));
        $this->assertSame('foo', FrameworkMatcher::reached($collection, 'GET', '/foo////'));
        $this->assertSame('redirect', FrameworkMatcher::answer($collection, 'GET', '/foo////'));
    }

    /**
     * symfony/routing takes as is a path ending on two slashes for a route
     * ending on a variable since 7.4.26, 8.1.14 and 8.2.1, the fix sitting
     * on the 6.4 branch past 6.4.51, never on 8.0: before, it reads such a
     * path for the slash where PCRE left the variable out and the path its
     * slashes trimmed off is one of the route, redirecting a GET request and
     * passing any other on, as it still does with one slash.
     */
    #[Test]
    public function test_the_matcher_reads_two_slashes_for_the_slash_before_symfony_routing_7_4_26_8_1_14_and_8_2_1(): void
    {
        $collection = new RouteCollection();
        $collection->add('optional', new Route('/{a<.+>}/{b?}'));
        $collection->add('any', new Route('/{p<.*>}'));
        $reads = !InstalledVersions::satisfies(new VersionParser(), 'symfony/routing', '~6.4.52 || ~7.4.26 || ~8.1.14 || >=8.2.1');

        $this->assertSame($reads, FrameworkMatcher::readsTwoSlashesForTheSlash());
        $this->assertSame($reads ? 'redirect' : 'match', FrameworkMatcher::answer($collection, 'GET', '/x//'));
        $this->assertSame($reads ? 'any' : 'optional', FrameworkMatcher::reached($collection, 'POST', '/x//'));
        $this->assertSame('redirect', FrameworkMatcher::answer($collection, 'GET', '/x/'));
        $this->assertSame('any', FrameworkMatcher::reached($collection, 'POST', '/x/'));
        // "/" is no path of the route: it takes "//" as is on every release.
        $this->assertSame('optional', FrameworkMatcher::reached($collection, 'POST', '//'));
    }

    /**
     * symfony/routing redirects a request for its trailing slash to a route
     * on another scheme since 6.4.49, 7.4.22 and 8.1.10, never on 8.0, where
     * a route after it reads the new path for its own slash: before, that
     * route makes it forget the scheme, and it answers 404. Without that
     * route, it redirects the request on every release.
     */
    #[Test]
    public function test_the_matcher_redirects_the_slash_past_a_route_on_another_scheme_since_symfony_routing_6_4_49_7_4_22_and_8_1_10(): void
    {
        $collection = new RouteCollection();
        $collection->add('https', new Route('/x/{a}/', schemes: ['https']));
        $this->assertSame('https', FrameworkMatcher::reached($collection, 'GET', '/x/b'));

        $collection->add('http', new Route('/x/{a}', schemes: ['http']));
        $redirects = InstalledVersions::satisfies(new VersionParser(), 'symfony/routing', '~6.4.49 || ~7.4.22 || >=8.1.10');

        $this->assertSame($redirects, FrameworkMatcher::redirectsTheSlashPastARouteOnAnotherScheme());
        $this->assertSame($redirects ? 'https' : null, FrameworkMatcher::reached($collection, 'GET', '/x/b'));
        $this->assertSame($redirects ? 'redirect' : '404', FrameworkMatcher::answer($collection, 'GET', '/x/b'));
    }

    /**
     * symfony/routing groups the routes on a variable of their host only
     * when it takes a whole label and cannot match a dot since 6.4.51,
     * 7.4.24 and 8.1.12, never on 8.0: before, it grouped them on any
     * variable, and tried a route declared after one taking the same host
     * first. A variable alone in its label, matching no dot, is grouped on
     * every release: no host reaches both routes.
     */
    #[Test]
    public function test_the_dumper_groups_the_hosts_on_any_variable_before_symfony_routing_6_4_51_7_4_24_and_8_1_12(): void
    {
        $groups = !InstalledVersions::satisfies(new VersionParser(), 'symfony/routing', '~6.4.51 || ~7.4.24 || >=8.1.12');

        $this->assertSame($groups, FrameworkMatcher::groupsHostsOnAnyVariable());

        $dot = new RouteCollection();
        $dot->add('first', (new Route('/first'))->setHost('www.{sub}.example.com'));
        $dot->add('earlier', (new Route('/p', [], ['sub' => '.+']))->setHost('{sub}.example.com'));
        $dot->add('later', (new Route('/p'))->setHost('www.{sub}.example.com'));
        $this->assertSame($groups ? 'later' : 'earlier', FrameworkMatcher::reached($dot, 'GET', '/p', 'http', 'www.x.example.com'));

        $label = new RouteCollection();
        $label->add('first', (new Route('/first'))->setHost('www.{sub}.example.com'));
        $label->add('earlier', (new Route('/p'))->setHost('{sub}.example.com'));
        $label->add('later', (new Route('/p'))->setHost('www.{sub}.example.com'));
        $this->assertSame('later', FrameworkMatcher::reached($label, 'GET', '/p', 'http', 'www.x.example.com'));
        $this->assertSame('earlier', FrameworkMatcher::reached($label, 'GET', '/p', 'http', 'x.example.com'));
    }
}
