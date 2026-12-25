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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Security;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityAccessControlReport;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Http\AccessMap;
use Symfony\Component\Security\Http\Firewall\AccessListener;
use Symfony\Component\Yaml\Yaml;

/**
 * The rules the solver gave up on are kept in the report: the two rules of
 * a pair it did not compare, the hosts it did not read, and a rule it did
 * not compare with several earlier ones together.
 *
 * Symfony tries the rules in order, a path as preg_match('{'.$path.'}') and
 * a host as preg_match('{'.$host.'}i'): the engine says which rule takes
 * each request below.
 *
 * @phpstan-import-type AccessControlRule from SecurityConfigExtractor
 */
final class AccessControlNotComparedTest extends TestCase
{
    use PcreGates;
    use TemporaryProject;

    /**
     * A path with a backreference is compared with no other: "/a/a" is
     * public, and the rule for ROLE_ADMIN never sees it. The pair is kept,
     * its two rules and the reason with it. One whose paths start apart
     * shares none, whatever the solver reads of them.
     */
    #[Test]
    public function test_a_pair_the_solver_gives_up_on_is_kept_with_its_two_rules(): void
    {
        $this->assertSame(1, preg_match('{^/(a|b)/\1}', '/a/a'));
        $this->assertSame(1, preg_match('{^/a/a}', '/a/a'));
        $this->assertSame(0, preg_match('{^/shop}', '/a/a'));

        $report = self::analyze([
            self::rule('^/(a|b)/\1', roles: ['PUBLIC_ACCESS'], line: 3),
            self::rule('^/a/a', line: 4),
            self::rule('^/shop', line: 5),
        ]);

        $this->assertSame([], $report->conflicts);
        $this->assertSame([[1, 2]], self::pairs($report));
        $this->assertSame([3, 4], [$report->skippedPairs[0]['rule']['line'], $report->skippedPairs[0]['conflict']['line']]);
        $this->assertStringStartsWith('Backreferences, ', $report->skippedPairs[0]['reason']);
        $this->assertSame(1, $report->stats['skipped_pairs']);
        $this->assertSame([], $report->notComparedTogether, 'The pairs say it.');
    }

    /**
     * Two paths that each start with a text of their own, "/api" and
     * "/login", share none: the pair is settled without the solver. A path
     * searched for anywhere, or starting with a text the other may start
     * with, leaves the pair open.
     *
     * @param list<array{0: string, 1: bool, 2: bool}> $probes a path, and whether the earlier and the later rule take it
     */
    #[Test]
    #[DataProvider('providePathsTheSolverGivesUpOn')]
    public function test_a_pair_whose_paths_start_apart_is_not_left_out(string $earlier, ?string $later, array $probes, bool $left): void
    {
        $this->requiresPcre2For($earlier, ['10.45' => ['(*TURKISH_CASING)(*UTF)(?i)^/info/(a|b)\1']]);
        foreach ($probes as [$path, $first, $second]) {
            $this->assertSame([$first, $second], [
                1 === preg_match('{'.$earlier.'}', $path),
                null === $later || 1 === preg_match('{'.$later.'}', $path),
            ], $path);
        }
        $this->assertSame($left, [] !== array_filter($probes, static fn (array $probe): bool => $probe[1] && $probe[2]), 'A pair left open has a path both rules take.');

        $report = self::analyze([self::rule($earlier), self::rule($later, line: 4)]);

        $this->assertSame($left ? [[1, 2]] : [], self::pairs($report));
        $this->assertSame(!$left, $report->comparesEveryRule());

        $swapped = self::analyze([self::rule($later), self::rule($earlier, line: 4)]);
        $this->assertSame($left ? [[1, 2]] : [], self::pairs($swapped), 'In the other order.');
    }

    /**
     * @return iterable<string, array{earlier: string, later: string|null, probes: list<array{0: string, 1: bool, 2: bool}>, left: bool}>
     */
    public static function providePathsTheSolverGivesUpOn(): iterable
    {
        yield 'two texts apart' => ['earlier' => '^/api/(a|b)/\1', 'later' => '^/login', 'probes' => [['/api/a/a', true, false], ['/login', false, true]], 'left' => false];
        yield 'one text starting with the other' => ['earlier' => '^/api/(a|b)/\1', 'later' => '^/api', 'probes' => [['/api/a/a', true, true], ['/api', false, true]], 'left' => true];
        yield 'each branch apart' => ['earlier' => '^/(?:en|fr)/(a|b)/\1', 'later' => '^/de', 'probes' => [['/en/a/a', true, false], ['/de', false, true]], 'left' => false];
        yield 'one branch shared' => ['earlier' => '^/(?:en|fr)/(a|b)/\1', 'later' => '^/fr', 'probes' => [['/fr/a/a', true, true], ['/en/a/a', true, false]], 'left' => true];
        yield 'searched for anywhere' => ['earlier' => '/(a|b)/\1', 'later' => '^/login', 'probes' => [['/login/a/a', true, true]], 'left' => true];
        yield 'one branch searched for anywhere' => ['earlier' => '^/x|/(a|b)/\1', 'later' => '^/login', 'probes' => [['/login/a/a', true, true], ['/x', true, false]], 'left' => true];
        yield 'at the start of any line' => ['earlier' => '(?m)^/(a|b)/\1', 'later' => '^/login', 'probes' => [["/login\n/a/a", true, true]], 'left' => true];
        yield 'in any letter case' => ['earlier' => '(?i)^/api/(a|b)/\1', 'later' => '^/API', 'probes' => [['/API/a/a', true, true]], 'left' => true];
        yield 'in any letter case, apart' => ['earlier' => '(?i)^/api/(a|b)/\1', 'later' => '^/login', 'probes' => [['/API/a/a', true, false], ['/login', false, true]], 'left' => false];
        yield 'in any letter case of UTF' => ['earlier' => '(*UTF)(?i)^/stats/(a|b)\1', 'later' => '^/ſtats', 'probes' => [['/ſtats/aa', true, true]], 'left' => true];
        yield 'in any letter case of UTF8, the long s' => ['earlier' => '(*UTF8)(?i)^/stats/(a|b)\1', 'later' => '^/ſtats', 'probes' => [['/ſtats/aa', true, true]], 'left' => true];
        yield 'in any letter case of UTF8, the Kelvin sign' => ['earlier' => '(*UTF8)(?i)^/kelvin/(a|b)\1', 'later' => "^/\u{212A}elvin", 'probes' => [["/\u{212A}elvin/aa", true, true]], 'left' => true];
        yield 'in any letter case of the Turkish rules' => ['earlier' => '(*TURKISH_CASING)(*UTF)(?i)^/info/(a|b)\1', 'later' => '^/İnfo', 'probes' => [['/İnfo/aa', true, true]], 'left' => true];
        yield 'a text that may be left out' => ['earlier' => '^/x?(a|b)\1', 'later' => '^/a', 'probes' => [['/aa', true, true], ['/xaa', true, false]], 'left' => true];
        yield 'a group not read' => ['earlier' => '^/(?(?=a)a|b)', 'later' => '^/a', 'probes' => [['/a', true, true]], 'left' => true];
        yield 'a match a verb ends' => ['earlier' => '^/a(*ACCEPT)b(c)\1', 'later' => '^/ax', 'probes' => [['/ax', true, true]], 'left' => true];
        yield 'no path' => ['earlier' => '^/api/(a|b)/\1', 'later' => null, 'probes' => [['/api/a/a', true, true]], 'left' => true];
    }

    /**
     * What the environment gives is known at run time only: "^/x%env(V)%"
     * is "^/x|^/a" for V holding "|^/a", which takes "/a/a" with the other
     * rule.
     */
    #[Test]
    public function test_a_path_read_from_the_environment_starts_with_no_text_that_is_known(): void
    {
        $this->assertSame([1, 1], [preg_match('{^/x|^/a}', '/a/a'), preg_match('{^/(a|b)/\1}', '/a/a')]);

        $report = self::analyze([['fromEnvironment' => ['path']] + self::rule('^/x%env(V)%'), self::rule('^/(a|b)/\1', line: 4)]);

        $this->assertSame([[1, 2]], self::pairs($report));
    }

    /**
     * The pairs that may leave a restricted path open come first: a public
     * rule before a restricted one, wherever the two stand in the list.
     */
    #[Test]
    public function test_a_public_rule_before_a_restricted_one_comes_first(): void
    {
        $paths = ['^/(a|b)/\1', '^/a/a', '^/a/(a|b)/\1', '^/a/a/a'];
        $this->assertSame([1, 1, 1, 1], array_map(static fn (string $path): int|false => preg_match('{'.$path.'}', '/a/a/a'), $paths));

        $report = self::analyze([
            self::rule($paths[0], roles: ['ROLE_USER']),
            self::rule($paths[1], roles: ['PUBLIC_ACCESS'], line: 4),
            self::rule($paths[2], roles: ['PUBLIC_ACCESS'], line: 5),
            self::rule($paths[3], line: 6),
        ]);

        $this->assertSame([[3, 4], [1, 2], [1, 3], [1, 4], [2, 3]], self::pairs($report));
    }

    /**
     * AccessListener lets everyone through a rule with neither roles nor an
     * allow_if, as through one for "PUBLIC_ACCESS" alone, and asks the voters
     * about an allow_if: the pair of the last two rules, which leaves "/c/a/a"
     * open, comes before the five that do not.
     *
     * @param list<string>                           $open
     * @param array{0: list<string>, 1: string|null} $restricted roles, allow_if
     */
    #[Test]
    #[DataProvider('provideRulesThatOpenAPath')]
    public function test_an_open_rule_before_a_restricted_one_comes_first(array $open, array $restricted): void
    {
        $this->assertSame([1, 1, 0], array_map(static fn (string $path): int|false => preg_match('{'.$path.'}', '/c/a/a'), ['^/c/(a|b)/\1', '^/c/a/a', '^/(a|b)/\1']));
        $this->assertSame([false, true], [self::asksForAccess($open, null), self::asksForAccess(...$restricted)]);

        $rules = [self::rule('^/(a|b)/\1', roles: ['ROLE_USER'])];
        foreach (['c', 'd', 'e', 'f', 'g'] as $i => $letter) {
            $rules[] = self::rule('^/a/'.$letter, line: 4 + $i);
        }
        $rules[] = self::rule('^/c/(a|b)/\1', roles: $open, line: 9);
        $rules[] = ['allowIf' => $restricted[1]] + self::rule('^/c/a/a', roles: $restricted[0], line: 10);

        $this->assertSame([7, 8], self::pairs(self::analyze($rules))[0] ?? null);
    }

    /**
     * @return iterable<string, array{open: list<string>, restricted: array{0: list<string>, 1: string|null}}>
     */
    public static function provideRulesThatOpenAPath(): iterable
    {
        yield 'PUBLIC_ACCESS, then a role' => ['open' => ['PUBLIC_ACCESS'], 'restricted' => [['ROLE_ADMIN'], null]];
        yield 'no roles, then a role' => ['open' => [], 'restricted' => [['ROLE_ADMIN'], null]];
        yield 'PUBLIC_ACCESS, then allow_if' => ['open' => ['PUBLIC_ACCESS'], 'restricted' => [[], "is_granted('ROLE_ADMIN')"]];
        yield 'PUBLIC_ACCESS, then a role and allow_if' => ['open' => ['PUBLIC_ACCESS'], 'restricted' => [['ROLE_ADMIN'], 'request.isSecure()']];
        yield 'no roles, then PUBLIC_ACCESS and allow_if' => ['open' => [], 'restricted' => [['PUBLIC_ACCESS'], 'request.isSecure()']];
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
        $this->assertSame($restricted, self::asksForAccess($given, null));

        $rules = (new SecurityConfigExtractor())->extract($this->makeProject(['security.yaml' => $yaml]).'/security.yaml')['accessControl'];
        $this->assertSame($read, $rules[0]['roles']);
        $this->assertSame([$restricted ? 'warning' : 'critical'], array_column(self::analyze($rules)->conflicts, 'severity'));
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
     * Two rules that share no method, or no host the solver reads, share no
     * request: they are no pair left out, whatever their paths.
     *
     * @param array{0: string, 1: string|null, 2: list<string>} $earlier path, host, methods
     * @param array{0: string, 1: string|null, 2: list<string>} $later
     * @param array{0: string, 1: string}|null                  $hosts   one the earlier rule takes, then one the later rule takes
     */
    #[Test]
    #[DataProvider('provideRulesThatShareNoRequest')]
    public function test_rules_that_share_no_request_are_not_said_left_out(array $earlier, array $later, ?array $hosts): void
    {
        $this->assertSame(1, preg_match('{'.$earlier[0].'}', '/a/a'));
        $this->assertSame(1, preg_match('{'.$later[0].'}', '/a/a'));
        if (null === $hosts) {
            $this->assertSame([null, null], [$earlier[1], $later[1]]);
        } else {
            $this->assertNotNull($earlier[1]);
            $this->assertNotNull($later[1]);
            $this->assertSame([1, 0], array_map(static fn (string $host): int|false => preg_match('{'.$earlier[1].'}i', $host), $hosts));
            $this->assertSame([0, 1], array_map(static fn (string $host): int|false => preg_match('{'.$later[1].'}i', $host), $hosts));
        }

        $report = self::analyze([
            self::rule($earlier[0], $earlier[1], methods: $earlier[2]),
            self::rule($later[0], $later[1], methods: $later[2], line: 4),
        ]);

        $this->assertSame([], $report->conflicts);
        $this->assertSame([], $report->skippedPairs);
        $this->assertSame([], $report->notComparedTogether);
    }

    /**
     * @return iterable<string, array{earlier: array{0: string, 1: string|null, 2: list<string>}, later: array{0: string, 1: string|null, 2: list<string>}, hosts: array{0: string, 1: string}|null}>
     */
    public static function provideRulesThatShareNoRequest(): iterable
    {
        yield 'no method, the earlier path not read' => ['earlier' => ['^/(a|b)/\1', null, ['POST']], 'later' => ['^/a/a', null, ['PUT']], 'hosts' => null];
        yield 'no method, the later path not read' => ['earlier' => ['^/a/a', null, ['POST']], 'later' => ['^/(a|b)/\1', null, ['PUT']], 'hosts' => null];
        yield 'no host, the earlier path not read' => ['earlier' => ['^/(a|b)/\1', '^a\.example\.com$', []], 'later' => ['^/a/a', '^b\.example\.com$', []], 'hosts' => ['a.example.com', 'b.example.com']];
        yield 'no host, the later path not read' => ['earlier' => ['^/a/a', '^a\.example\.com$', []], 'later' => ['^/(a|b)/\1', '^b\.example\.com$', []], 'hosts' => ['a.example.com', 'b.example.com']];
    }

    /**
     * A host the solver gives up on leaves the paths to decide, as one that
     * does not compile does, and says so the same way: the finding notes
     * it, and the rule is counted among those whose host was not read, a
     * finding or not: the rule for every host after it is read as one it
     * carves its host out of, which a host that takes them all would shadow.
     *
     * @param list<array{0: string, 1: bool, 2: bool}> $probes a host, and whether the earlier and the later rule take it
     * @param list<string>|null                        $notes  null where the pair is no finding
     * @param list<int>                                $unread
     */
    #[Test]
    #[DataProvider('provideHostsTheSolverGivesUpOn')]
    public function test_a_host_the_solver_gives_up_on_is_noted_as_one_it_cannot_read(?string $earlier, ?string $later, array $probes, ?array $notes, array $unread): void
    {
        foreach ($probes as [$host, $first, $second]) {
            $this->assertSame([$first, $second], [
                null === $earlier || 1 === preg_match('{'.$earlier.'}i', $host),
                null === $later || 1 === preg_match('{'.$later.'}i', $host),
            ], $host);
        }

        $report = self::analyze([
            self::rule('^/admin', $earlier, ['PUBLIC_ACCESS']),
            self::rule('^/admin', $later, line: 4),
        ]);

        $this->assertSame(null === $notes ? [] : [['shadowed', 'critical', $notes]], array_map(
            static fn (array $conflict): array => [$conflict['type'], $conflict['severity'], $conflict['notes']],
            $report->conflicts,
        ));
        $this->assertSame($unread, $report->rulesWithUnsupportedHosts);
        $this->assertSame([], $report->skippedPairs, 'The paths decided the pair.');
        $this->assertSame([], $report->notComparedTogether, 'The hosts say it.');
    }

    /**
     * @return iterable<string, array{earlier: string|null, later: string|null, probes: list<array{0: string, 1: bool, 2: bool}>, notes: list<string>|null, unread: list<int>}>
     */
    public static function provideHostsTheSolverGivesUpOn(): iterable
    {
        $noted = ['Host restrictions are not evaluated.', 'Equivalent path patterns.'];

        yield 'both hosts' => [
            'earlier' => '^(?:a|(x)\1)\.example\.com$', 'later' => '^(?:b|(x)\1)\.example\.com$',
            'probes' => [['xx.example.com', true, true], ['b.example.com', false, true]],
            'notes' => $noted, 'unread' => [1, 2],
        ];
        yield 'the earlier host' => [
            'earlier' => '^(?:a|(x)\1)\.example\.com$', 'later' => '^[ab]\.example\.com$',
            'probes' => [['a.example.com', true, true], ['b.example.com', false, true]],
            'notes' => $noted, 'unread' => [1],
        ];
        yield 'the later host' => [
            'earlier' => '^[ab]\.example\.com$', 'later' => '^(?:b|(x)\1)\.example\.com$',
            'probes' => [['b.example.com', true, true], ['xx.example.com', false, true]],
            'notes' => $noted, 'unread' => [2],
        ];
        yield 'the later host, the earlier rule on every host' => [
            'earlier' => null, 'later' => '^(?:b|(x)\1)\.example\.com$',
            'probes' => [['b.example.com', true, true], ['xx.example.com', true, true]],
            'notes' => $noted, 'unread' => [2],
        ];
        yield 'the earlier host, the later rule on every host' => [
            'earlier' => '^(?:a|(x)\1)\.example\.com$', 'later' => null,
            'probes' => [['a.example.com', true, true], ['b.example.com', false, true]],
            'notes' => null, 'unread' => [1],
        ];
        // More states than the 5,000 the solver allows one pattern: a limit
        // stops the comparison, and counts for the two.
        yield 'the earlier host, a limit reached on it alone' => [
            'earlier' => '^a{6000}\.example\.com$', 'later' => '^a+\.example\.com$',
            'probes' => [[str_repeat('a', 6_000).'.example.com', true, true], ['aa.example.com', false, true]],
            'notes' => $noted, 'unread' => [1, 2],
        ];
        // Each host is read alone; comparing the two takes more than the
        // 10,000 states the solver allows itself.
        yield 'two hosts read alone and not together' => [
            'earlier' => '^[ab]*a[ab]{15}\.example\.com$', 'later' => '^[ab]*a[ab]{14}\.example\.com$',
            'probes' => [[str_repeat('a', 16).'.example.com', true, true], [str_repeat('a', 15).'.example.com', false, true]],
            'notes' => $noted, 'unread' => [1, 2],
        ];
        yield 'two hosts read' => [
            'earlier' => '^[ab]\.example\.com$', 'later' => '^a\.example\.com$',
            'probes' => [['a.example.com', true, true], ['b.example.com', true, false]],
            'notes' => ['Equivalent path patterns.'], 'unread' => [],
        ];
    }

    /**
     * Two rules take every path of the third together, neither alone, and
     * each pair is compared. The three at once are not: the third rule is
     * named, never passed over. A rule one earlier rule takes whole, or
     * that shares a path with one rule only, has its answer from the pairs.
     *
     * @param list<string>                           $paths    the rules' paths, in order
     * @param list<array{0: string, 1: list<int>}>   $probes   a path, and the rules that take it, from 1
     * @param list<array{0: string, 1: int, 2: int}> $pairs
     * @param list<int>                              $together
     */
    #[Test]
    #[DataProvider('provideRulesNotComparedTogether')]
    public function test_a_rule_not_compared_with_the_earlier_ones_together_is_named(array $paths, array $probes, array $pairs, array $together): void
    {
        foreach ($probes as [$path, $taking]) {
            $this->assertSame($taking, array_keys(array_filter(
                array_combine(range(1, \count($paths)), $paths),
                static fn (string $rule): bool => 1 === preg_match('{'.$rule.'}', $path),
            )), $path);
        }

        $rules = [];
        foreach ($paths as $i => $path) {
            $rules[] = self::rule($path, line: 3 + $i);
        }
        $report = self::analyze($rules);

        $this->assertSame($pairs, array_map(static fn (array $conflict): array => [$conflict['type'], $conflict['rule']['index'], $conflict['conflict']['index']], $report->conflicts));
        $this->assertSame([], $report->cumulative);
        $this->assertSame([], $report->skippedPairs);
        $this->assertSame($together, array_column($report->notComparedTogether, 'index'));
        $this->assertSame([] === $together, $report->comparesEveryRule());
    }

    /**
     * @return iterable<string, array{paths: list<string>, probes: list<array{0: string, 1: list<int>}>, pairs: list<array{0: string, 1: int, 2: int}>, together: list<int>}>
     */
    public static function provideRulesNotComparedTogether(): iterable
    {
        // Read at once, the first two take more states than the solver
        // allows itself.
        [$one, $two] = ['^/[abcd]*[ac][abcd]{6}$', '^/[abcd]*[ab][abcd]{6}$'];

        yield 'a limit is reached' => [
            'paths' => [$one, $two, '^/[abcd]*[abc][abcd]{6}$'],
            'probes' => [['/caaaaaa', [1, 3]], ['/baaaaaa', [2, 3]], ['/aaaaaaa', [1, 2, 3]], ['/daaaaaa', []]],
            'pairs' => [['overlap', 1, 2]],
            'together' => [3],
        ];
        yield 'a limit is reached, and one rule takes them all' => [
            'paths' => [$one, $two, '^/[abcd]*a[abcd]{6}$'],
            'probes' => [['/aaaaaaa', [1, 2, 3]], ['/caaaaaa', [1]], ['/baaaaaa', [2]]],
            'pairs' => [['overlap', 1, 2], ['shadowed', 1, 3], ['shadowed', 2, 3]],
            'together' => [],
        ];
        yield 'one is read as UTF-8 and the others are not' => [
            'paths' => ['(*UTF)^/[a-m]$', '^/[n-z]$', '^/[a-z]$'],
            'probes' => [['/a', [1, 3]], ['/z', [2, 3]], ['/A', []]],
            'pairs' => [],
            'together' => [3],
        ];
        yield 'one is read as UTF-8, and the other shares no path' => [
            'paths' => ['(*UTF)^/[a-m]$', '^/[0-9]$', '^/[a-z]$'],
            'probes' => [['/a', [1, 3]], ['/z', [3]], ['/0', [2]]],
            'pairs' => [],
            'together' => [],
        ];
        yield 'one is read as UTF-8 and shares no path' => [
            'paths' => ['(*UTF)^/[0-9]$', '^/[a-m]$', '^/[a-z]$'],
            'probes' => [['/a', [2, 3]], ['/z', [3]], ['/0', [1]]],
            'pairs' => [],
            'together' => [],
        ];
    }

    /**
     * PCRE2 before 10.45 finds nothing of "(?=/[a-m]).*\/" in "/a": read as
     * written, that rule and the second one take every path of the third
     * together, and before 10.45 which of them the first one takes is not
     * known. The third rule is then named, as no pair says it: each path the
     * first one may take is one of the third.
     *
     * @param list<array{0: int, 1: int}> $pairs
     * @param list<int>                   $cumulative
     * @param list<int>                   $together
     */
    #[Test]
    #[DataProvider('provideReleasesAroundTheMissedLookahead')]
    public function test_a_rule_that_may_miss_a_path_shadows_none_with_the_others(string $pcre, array $pairs, array $cumulative, array $together): void
    {
        $paths = ['(?=/[a-m]).*/', '/[n-z]', '/[a-z]'];
        $first = PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0;
        $this->assertSame([[$first, 0, 1], [0, 1, 1]], array_map(
            static fn (string $path): array => array_map(static fn (string $rule): int|false => preg_match('{'.$rule.'}', $path), $paths),
            ['/a', '/z'],
        ));

        $report = (new SecurityAccessControlAnalyzer(Regex::create(['cache' => null, 'pcre_version' => $pcre])))
            ->analyze(array_map(static fn (string $path): array => self::rule($path), $paths), true);

        $this->assertSame([], array_filter($report->conflicts, static fn (array $conflict): bool => 'overlap' !== $conflict['type']));
        $this->assertSame($pairs, self::pairs($report));
        $this->assertSame($cumulative, array_map(static fn (array $shadow): int => $shadow['rule']['index'], $report->cumulative));
        $this->assertSame($together, array_column($report->notComparedTogether, 'index'));
    }

    /**
     * @return iterable<string, array{pcre: string, pairs: list<array{0: int, 1: int}>, cumulative: list<int>, together: list<int>}>
     */
    public static function provideReleasesAroundTheMissedLookahead(): iterable
    {
        yield 'the last one that misses it' => ['pcre' => '10.44', 'pairs' => [[1, 2]], 'cumulative' => [], 'together' => [3]];
        yield 'the first one that finds it' => ['pcre' => '10.45', 'pairs' => [], 'cumulative' => [3], 'together' => []];
    }

    /**
     * Whether AccessListener asks the voters about a request the rule takes:
     * SecurityExtension gives the access map the roles of the rule, then the
     * expression of its allow_if.
     *
     * @param list<mixed> $roles
     */
    private static function asksForAccess(array $roles, ?string $allowIf): bool
    {
        $map = new AccessMap();
        $map->add(new PathRequestMatcher('^/'), null === $allowIf ? $roles : [...$roles, new Expression($allowIf)]);

        return true === (new AccessListener(new TokenStorage(), new AccessDecisionManager(), $map))->supports(Request::create('/c/a/a'));
    }

    /**
     * @param list<AccessControlRule> $rules
     */
    private static function analyze(array $rules): SecurityAccessControlReport
    {
        return (new SecurityAccessControlAnalyzer(Regex::create()))->analyze($rules, true);
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private static function pairs(SecurityAccessControlReport $report): array
    {
        return array_map(static fn (array $pair): array => [$pair['rule']['index'], $pair['conflict']['index']], $report->skippedPairs);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $methods
     *
     * @return AccessControlRule
     */
    private static function rule(?string $path, ?string $host = null, array $roles = ['ROLE_ADMIN'], array $methods = [], int $line = 3): array
    {
        return [
            'file' => 'security.yaml',
            'line' => $line,
            'path' => $path,
            'host' => $host,
            'roles' => $roles,
            'methods' => $methods,
            'ips' => [],
            'allowIf' => null,
            'requestMatcher' => null,
            'requiresChannel' => null,
        ];
    }
}
