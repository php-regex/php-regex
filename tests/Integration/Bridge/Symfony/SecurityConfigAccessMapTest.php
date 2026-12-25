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

namespace PHPRegex\Tests\Integration\Bridge\Symfony;

use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Tests\Support\SecurityConfigKernel;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Http\AccessMap;
use Symfony\Component\Security\Http\Firewall\AccessListener;
use Symfony\Component\Yaml\Yaml;

/**
 * An access rule is read as the security bundle installed gives it to the
 * access map, whatever the keys it is written with: "role" for one item of
 * "roles", "allow-if" for "allow_if". Each row is given to the extension of
 * the bundle, and what it hands to the access map is what the file is read
 * as, in YAML and through the kernel, from a YAML and from a PHP file.
 *
 * @phpstan-import-type AccessControlRule from SecurityConfigExtractor
 *
 * @phpstan-type RuleRead array{path: ?string, host: ?string, port: ?int, methods: list<string>, ips: list<string>, attributes: array<string, string>, roles: list<string>, channel: ?string}
 */
final class SecurityConfigAccessMapTest extends TestCase
{
    use TemporaryProject;

    /**
     * @param string      $rule    the rule, as YAML writes it
     * @param int         $applied the place of the rule that applies to "GET /admin/users", the second one being "^/admin/users"
     * @param string|null $found   the severity of what is said of the two
     */
    #[Test]
    #[DataProvider('provideRules')]
    public function test_a_rule_is_read_as_the_access_map_gets_it(string $rule, int $applied, ?string $found): void
    {
        $this->assertSame(1, preg_match('{^/admin}', '/admin/users'));
        $body = "    firewalls: { main: { security: false } }\n    access_control:\n        - ".$rule."\n        - { path: '^/admin/users', roles: ROLE_ADMIN }\n";
        [$map, $matchers] = self::accessMap($body);
        $request = Request::create('http://admin.io/admin/users', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $this->assertSame($applied, array_key_first(array_filter(
            $matchers,
            static fn (array $chain): bool => [] === array_filter($chain, static fn (RequestMatcherInterface $matcher): bool => !$matcher->matches($request)),
        )));

        $this->assertReadAs($map, $body);

        $report = (new SecurityAccessControlAnalyzer(Regex::create(['cache' => null])))->analyze($this->fromFile($body));
        $this->assertSame(null === $found ? [] : [$found], array_column($report->conflicts, 'severity'));
    }

    /**
     * @return iterable<string, array{rule: string, applied: int, found: string|null}>
     */
    public static function provideRules(): iterable
    {
        yield 'the lists' => ['rule' => '{ path: ^/admin, roles: ROLE_USER, methods: GET }', 'applied' => 0, 'found' => null];
        yield 'one role' => ['rule' => '{ path: ^/admin, role: ROLE_USER }', 'applied' => 0, 'found' => 'warning'];
        yield 'one role that is open' => ['rule' => '{ path: ^/admin, role: PUBLIC_ACCESS }', 'applied' => 0, 'found' => 'critical'];
        yield 'one role with a comma' => ['rule' => "{ path: ^/admin, role: 'PUBLIC_ACCESS, ROLE_USER' }", 'applied' => 0, 'found' => 'warning'];
        yield 'one role that lists two' => ['rule' => '{ path: ^/admin, role: [ROLE_USER, ROLE_GUEST] }', 'applied' => 0, 'found' => 'warning'];
        yield 'one role beside a list' => ['rule' => '{ path: ^/admin, roles: [PUBLIC_ACCESS], role: ROLE_USER }', 'applied' => 0, 'found' => 'critical'];
        yield 'one role beside an empty list' => ['rule' => '{ path: ^/admin, roles: [], role: ROLE_USER }', 'applied' => 0, 'found' => 'critical'];
        yield 'one role beside no list' => ['rule' => '{ path: ^/admin, role: ROLE_USER, roles: ~ }', 'applied' => 0, 'found' => 'warning'];
        yield 'one method' => ['rule' => '{ path: ^/admin, method: POST, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'one method with a comma' => ['rule' => "{ path: ^/admin, method: 'post, get', roles: PUBLIC_ACCESS }", 'applied' => 0, 'found' => null];
        yield 'one method beside a list' => ['rule' => '{ path: ^/admin, methods: [GET], method: POST, roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => null];
        yield 'a null method' => ['rule' => '{ path: ^/admin, methods: [~], roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'a null method beside one' => ['rule' => '{ path: ^/admin, methods: [~, GET], roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => null];
        yield 'boolean methods' => ['rule' => '{ path: ^/admin, methods: [true, false], roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'no method' => ['rule' => '{ path: ^/admin, methods: ~, roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => 'critical'];
        yield 'one address' => ['rule' => '{ path: ^/admin, ip: 10.0.0.1, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'one address that lists two' => ['rule' => '{ path: ^/admin, ip: [10.0.0.1, 127.0.0.1], roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => null];
        yield 'one address beside a list' => ['rule' => '{ path: ^/admin, ips: [10.0.0.1], ip: 127.0.0.1, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'one attribute' => ['rule' => '{ path: ^/admin, attribute: { key: _format, value: json }, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'one attribute that lists two' => ['rule' => '{ path: ^/admin, attribute: [{ key: _format, value: json }, { value: en, key: _locale }], roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'one attribute beside a list' => ['rule' => '{ path: ^/admin, attributes: { _format: json }, attribute: { key: _locale, value: en }, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'attributes that write their names' => ['rule' => '{ path: ^/admin, attributes: [{ key: _format, value: json }], roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'an attribute under another name' => ['rule' => '{ path: ^/admin, attributes: { _format: { key: _locale, value: en } }, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'a null attribute' => ['rule' => '{ path: ^/admin, attributes: { _format: ~ }, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'boolean attributes' => ['rule' => '{ path: ^/admin, attributes: { _format: true, _locale: false }, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'keys with a dash' => ['rule' => "{ path: ^/admin, allow-if: 'true', requires-channel: https, roles: PUBLIC_ACCESS }", 'applied' => 0, 'found' => 'warning'];
        yield 'a boolean path' => ['rule' => '{ path: true, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'a path of false' => ['rule' => '{ path: false, roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => 'critical'];
        yield 'a boolean host' => ['rule' => '{ path: ^/admin, host: true, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'a boolean route' => ['rule' => '{ path: ^/admin, route: true, roles: PUBLIC_ACCESS }', 'applied' => 1, 'found' => null];
        yield 'a route of false' => ['rule' => '{ path: ^/admin, route: false, roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => 'critical'];
        yield 'port zero' => ['rule' => '{ path: ^/admin, port: 0, roles: PUBLIC_ACCESS }', 'applied' => 0, 'found' => 'critical'];
    }

    /**
     * The rules themselves, and the firewalls, may stand under the name of
     * one: the bundle reads "rule" and "firewall" where no list is written.
     *
     * @param array<string, string|null> $firewalls the pattern of each, by name
     */
    #[Test]
    #[DataProvider('provideRoots')]
    public function test_the_rules_and_the_firewalls_are_read_under_each_name_the_bundle_takes(string $body, array $firewalls): void
    {
        $this->assertSame(1, preg_match('{^/admin}', '/admin/users'));
        $configuration = (new SecurityExtension())->getConfiguration([], new ContainerBuilder());
        $this->assertNotNull($configuration);
        /** @var array{firewalls: array<string, array{pattern?: string}>} $processed */
        $processed = (new Processor())->processConfiguration($configuration, [self::parsed($body)]);
        $this->assertSame($firewalls, array_map(static fn (array $firewall): ?string => $firewall['pattern'] ?? null, $processed['firewalls']));

        $this->assertReadAs(self::accessMap($body)[0], $body);
        $project = $this->project($body);
        $this->assertSame($firewalls, array_column((new SecurityConfigExtractor())->extract($project.'/config/packages/security.yaml')['firewalls'], 'pattern', 'name'));
        $this->assertSame($firewalls, array_column((new SecurityConfigExtractor())->extractFromKernel(new SecurityConfigKernel($project))['firewalls'] ?? [], 'pattern', 'name'));
    }

    /**
     * @return iterable<string, array{body: string, firewalls: array<string, string|null>}>
     */
    public static function provideRoots(): iterable
    {
        $firewalls = '    firewalls: { main: { pattern: ^/, security: false } }';

        yield 'the lists' => ['body' => $firewalls."\n    access_control: [{ path: ^/admin, roles: ROLE_USER }]\n", 'firewalls' => ['main' => '^/']];
        yield 'one rule' => ['body' => $firewalls."\n    rule: { path: ^/admin, role: ROLE_USER }\n", 'firewalls' => ['main' => '^/']];
        yield 'one rule that lists two' => ['body' => $firewalls."\n    rule: [{ path: ^/admin, role: ROLE_USER }, { path: ^/shop, method: POST }]\n", 'firewalls' => ['main' => '^/']];
        yield 'one rule beside a list' => ['body' => $firewalls."\n    access_control: [{ path: ^/admin, roles: ROLE_USER }]\n    rule: { path: ^/shop }\n", 'firewalls' => ['main' => '^/']];
        yield 'rules under a dash' => ['body' => $firewalls."\n    access-control: [{ path: ^/admin, roles: ROLE_USER }]\n", 'firewalls' => ['main' => '^/']];
        yield 'one firewall' => ['body' => '    firewall: { name: main, pattern: ^/a, security: false }', 'firewalls' => ['main' => '^/a']];
        yield 'one firewall that lists two' => ['body' => '    firewall: [{ name: main, pattern: ^/a, security: false }, { name: api, security: false }]', 'firewalls' => ['main' => '^/a', 'api' => null]];
        yield 'firewalls that write their names' => ['body' => '    firewalls: [{ name: main, pattern: ^/a, security: false }]', 'firewalls' => ['main' => '^/a']];
        yield 'a firewall under another name' => ['body' => '    firewalls: { main: { name: api, pattern: ^/a, security: false } }', 'firewalls' => ['api' => '^/a']];
        yield 'a list of patterns with a null one' => ['body' => '    firewalls: { main: { pattern: [~, ^/a], security: false } }', 'firewalls' => ['main' => '(?:|^/a)']];
        yield 'one firewall beside a list' => ['body' => $firewalls."\n    firewall: { name: api, pattern: ^/a }\n", 'firewalls' => ['main' => '^/']];
    }

    /**
     * An entry written with the name of one item is located at its line.
     */
    #[Test]
    public function test_an_entry_under_the_name_of_one_is_located_at_its_line(): void
    {
        $body = "    firewall:\n        - { name: main, security: false }\n        - { name: api, security: false }\n    rule:\n"
            ."        - { role: ROLE_USER }\n        - { method: POST }\n        - { ip: 10.0.0.1 }\n        - { requires-channel: https }\n";
        $this->assertCount(4, self::accessMap($body)[0]);
        $project = $this->project($body);

        foreach ([(new SecurityConfigExtractor())->extract($project.'/config/packages/security.yaml'), (new SecurityConfigExtractor())->extractFromKernel(new SecurityConfigKernel($project))] as $config) {
            $this->assertNotNull($config);
            $this->assertSame([6, 7, 8, 9], array_column($config['accessControl'], 'line'));
            $this->assertSame(['main' => 3, 'api' => 4], array_column($config['firewalls'], 'line', 'name'));
        }
    }

    /**
     * The bundle refuses an address that is null or a boolean once the
     * container is compiled. Read from the file, the rule stays one for
     * some addresses, not one for all.
     */
    #[Test]
    #[DataProvider('provideAddressesTheBundleRefuses')]
    public function test_an_address_that_is_no_text_keeps_the_rule_for_some(string $written, string $read): void
    {
        $this->assertSame(1, preg_match('{^/admin}', '/admin/users'));
        $body = "    firewalls: { main: { security: false } }\n    access_control: [{ path: ^/admin, ips: [".$written."], roles: PUBLIC_ACCESS }, { path: ^/admin/users, roles: ROLE_ADMIN }]\n";
        $refused = false;

        try {
            self::accessMap($body);
        } catch (\LogicException|\TypeError) {
            $refused = true;
        }
        $this->assertTrue($refused);

        $rules = $this->fromFile($body);
        $this->assertSame([$read], $rules[0]['ips']);
        $this->assertSame([], (new SecurityAccessControlAnalyzer(Regex::create(['cache' => null])))->analyze($rules)->conflicts);
    }

    /**
     * @return iterable<string, array{written: string, read: string}>
     */
    public static function provideAddressesTheBundleRefuses(): iterable
    {
        yield 'null' => ['written' => '~', 'read' => ''];
        yield 'true' => ['written' => 'true', 'read' => '1'];
        yield 'false' => ['written' => 'false', 'read' => ''];
    }

    /**
     * A role written as null or a boolean, "- ~", stays in the list the
     * bundle gives the access map, and no voter grants it: the rule is not
     * the one with no roles, which lets everyone in.
     *
     * @param list<mixed>  $given what the bundle gives the access map
     * @param list<string> $read
     */
    #[Test]
    #[DataProvider('provideListsOfNoRole')]
    public function test_a_role_that_is_no_text_keeps_the_rule_restricted(string $written, array $given, array $read, bool $restricted): void
    {
        $this->assertSame(1, preg_match('{^/c}', '/c/a/a'));
        $yaml = "security:\n    access_control:\n        - { path: '^/c', roles: ".$written." }\n        - { path: '^/c/a', roles: ROLE_ADMIN }\n";
        $this->assertSame([] === $given && '~' === $written ? null : $given, Yaml::parse($written));
        $this->assertSame($restricted, self::asksForAccess($given));

        $rules = (new SecurityConfigExtractor())->extract($this->makeProject(['security.yaml' => $yaml]).'/security.yaml')['accessControl'];
        $this->assertSame($read, $rules[0]['roles']);
        $this->assertSame([$restricted ? 'warning' : 'critical'], array_column((new SecurityAccessControlAnalyzer(Regex::create(['cache' => null])))->analyze($rules)->conflicts, 'severity'));
    }

    /**
     * @return iterable<string, array{written: string, given: list<mixed>, read: list<string>, restricted: bool}>
     */
    public static function provideListsOfNoRole(): iterable
    {
        yield 'null' => ['written' => '[~]', 'given' => [null], 'read' => ['null'], 'restricted' => true];
        yield 'true' => ['written' => '[true]', 'given' => [true], 'read' => ['true'], 'restricted' => true];
        yield 'false' => ['written' => '[false]', 'given' => [false], 'read' => ['false'], 'restricted' => true];
        yield 'null beside a role' => ['written' => '[ROLE_USER, ~]', 'given' => ['ROLE_USER', null], 'read' => ['ROLE_USER', 'null'], 'restricted' => true];
        yield 'an empty list' => ['written' => '[]', 'given' => [], 'read' => [], 'restricted' => false];
        yield 'no list' => ['written' => '~', 'given' => [], 'read' => [], 'restricted' => false];
    }

    /**
     * The kernel resolves a parameter before the bundle reads it: a string
     * under "role" is one role, commas included, where one under "roles" is
     * split, and a list is taken as it is, a null of it included.
     */
    #[Test]
    public function test_a_parameter_is_split_where_the_bundle_splits_the_text_it_holds(): void
    {
        $parameters = ['text' => 'ROLE_A, ROLE_B', 'list' => ['ROLE_A', 'ROLE_B'], 'none' => [null], 'name' => '_format'];
        $body = "    firewall: { name: '%name%', pattern: '^/%name%', security: false }\n    access_control:\n"
            ."        - { path: ^/a, role: '%text%', method: '%text%' }\n"
            ."        - { path: ^/b, roles: '%text%', methods: '%text%' }\n"
            ."        - { path: ^/c, role: '%list%', method: '%list%' }\n"
            ."        - { path: ^/d, roles: '%none%', methods: '%none%' }\n"
            ."        - { path: ^/e, attribute: { key: '%name%', value: '%name%' } }\n";
        $resolved = strtr($body, array_combine(
            array_map(static fn (string $name): string => "'%".$name."%'", array_keys($parameters)),
            array_map(static fn (array|string $value): string => Yaml::dump($value, 0), array_values($parameters)),
        ) + ['%name%' => '_format']);

        $config = (new SecurityConfigExtractor())->extractFromKernel(new SecurityConfigKernel($this->project($body, ['config/services.yaml' => Yaml::dump(['parameters' => $parameters])])));

        $this->assertNotNull($config);
        $this->assertSame(self::accessMap($resolved)[0], array_map(self::read(...), $config['accessControl']));
        $this->assertSame([4, 5, 6, 7, 8], array_column($config['accessControl'], 'line'));
        $this->assertSame([['_format', '^/_format', 2]], array_map(static fn (array $firewall): array => [$firewall['name'], $firewall['pattern'], $firewall['line']], $config['firewalls']));
    }

    /**
     * Whether AccessListener asks the voters about a request the rule takes.
     *
     * @param list<mixed> $roles what the bundle gives the access map
     */
    private static function asksForAccess(array $roles): bool
    {
        $map = new AccessMap();
        $map->add(new PathRequestMatcher('^/'), $roles);

        return true === (new AccessListener(new TokenStorage(), new AccessDecisionManager(), $map))->supports(Request::create('/c/a/a'));
    }

    /**
     * @param list<RuleRead> $map
     */
    private function assertReadAs(array $map, string $body): void
    {
        $this->assertSame($map, array_map(self::read(...), $this->fromFile($body)), 'The file.');

        $yaml = (new SecurityConfigExtractor())->extractFromKernel(new SecurityConfigKernel($this->project($body)));
        $this->assertSame($map, array_map(self::read(...), $yaml['accessControl'] ?? []), 'The kernel, from YAML.');

        $configurator = "<?php\n\nreturn static function (Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\ContainerConfigurator \$container): void {\n    \$container->extension('security', ".var_export(self::parsed($body), true).");\n};\n";
        $php = (new SecurityConfigExtractor())->extractFromKernel(new SecurityConfigKernel($this->makeProject(['config/packages/security.php' => $configurator])));
        $this->assertSame($map, array_map(self::read(...), $php['accessControl'] ?? []), 'The kernel, from PHP.');
    }

    /**
     * @return list<AccessControlRule>
     */
    private function fromFile(string $body): array
    {
        return (new SecurityConfigExtractor())->extract($this->project($body).'/config/packages/security.yaml')['accessControl'];
    }

    /**
     * @param array<string, string> $files
     */
    private function project(string $body, array $files = []): string
    {
        return $this->makeProject(['config/packages/security.yaml' => "security:\n".$body] + $files);
    }

    /**
     * @return array<string, mixed>
     */
    private static function parsed(string $body): array
    {
        /** @var array{security: array<string, mixed>} $file */
        $file = Yaml::parse("security:\n".$body);

        return $file['security'];
    }

    /**
     * What the extension of the bundle gives the access map for each rule,
     * and the request matchers it chains.
     *
     * @return array{0: list<RuleRead>, 1: list<list<RequestMatcherInterface>>}
     */
    private static function accessMap(string $body): array
    {
        $container = new ContainerBuilder();
        foreach (['debug' => false, 'environment' => 'test', 'project_dir' => __DIR__, 'build_dir' => __DIR__, 'cache_dir' => __DIR__, 'bundles' => [], 'bundles_metadata' => [], 'secret' => '', 'charset' => 'UTF-8', 'container_class' => 'TestContainer'] as $name => $value) {
            $container->setParameter('kernel.'.$name, $value);
        }
        // The bundle gives strtoupper() a method that is null, which PHP
        // deprecates.
        @(new SecurityExtension())->load([self::parsed($body)], $container);

        $rules = [];
        $chains = [];
        /** @var list<array{0: string, 1: array{0: Reference, 1: list<mixed>, 2: ?string}}> $calls */
        $calls = $container->getDefinition('security.access_map')->getMethodCalls();
        foreach ($calls as [, [$matcher, $roles, $channel]]) {
            $arguments = [];
            $chain = [];
            /** @var list<Reference> $chained */
            $chained = $container->getDefinition((string) $matcher)->getArgument(0);
            foreach ($chained as $reference) {
                $definition = $container->getDefinition((string) $reference);
                $class = $definition->getClass();
                \assert(null !== $class && is_subclass_of($class, RequestMatcherInterface::class));
                $arguments[(new \ReflectionClass($class))->getShortName()] = $definition->getArgument(0);
                $chain[] = new $class(...$definition->getArguments());
            }

            /** @var array{PathRequestMatcher?: string, HostRequestMatcher?: string, PortRequestMatcher?: int, MethodRequestMatcher?: list<string>, IpsRequestMatcher?: list<string>, AttributesRequestMatcher?: array<string, scalar|null>} $given */
            $given = $arguments;
            $rules[] = [
                'path' => $given['PathRequestMatcher'] ?? null,
                'host' => $given['HostRequestMatcher'] ?? null,
                'port' => $given['PortRequestMatcher'] ?? null,
                'methods' => $given['MethodRequestMatcher'] ?? [],
                'ips' => $given['IpsRequestMatcher'] ?? [],
                'attributes' => array_map(strval(...), $given['AttributesRequestMatcher'] ?? []),
                'roles' => array_map(static function (mixed $role) use ($container): string {
                    $role = $role instanceof Reference ? $container->getDefinition((string) $role)->getArgument(0) : $role;

                    return \is_string($role) ? $role : strtolower(var_export($role, true));
                }, $roles),
                'channel' => $channel,
            ];
            $chains[] = $chain;
        }

        return [$rules, $chains];
    }

    /**
     * A rule read, as the bundle would give it: a path, a host or a route
     * PHP reads as false chains no matcher, a route is the attribute
     * "_route", and an expression goes with the roles.
     *
     * @param AccessControlRule $rule
     *
     * @return RuleRead
     */
    private static function read(array $rule): array
    {
        $route = $rule['route'] ?? null;

        return [
            'path' => \in_array($rule['path'], ['', '0'], true) ? null : $rule['path'],
            'host' => \in_array($rule['host'], ['', '0'], true) ? null : $rule['host'],
            'port' => $rule['port'] ?? null,
            'methods' => array_map(strtoupper(...), array_values($rule['methods'])),
            'ips' => array_values($rule['ips']),
            'attributes' => ($rule['attributes'] ?? []) + (\in_array($route, [null, '', '0'], true) ? [] : ['_route' => $route]),
            'roles' => [...array_values($rule['roles']), ...(null === $rule['allowIf'] ? [] : [$rule['allowIf']])],
            'channel' => $rule['requiresChannel'],
        ];
    }
}
