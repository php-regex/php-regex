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

use PHPRegex\Symfony\Security\SecurityAccessControlAnalyzer;
use PHPRegex\Symfony\Security\SecurityAccessControlReport;
use PHPRegex\Symfony\Security\SecurityConfigExtractor;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;

/**
 * A rule whose path no request matches never applies, and protects nothing:
 * "^admin" leaves "/admin" to the rules after it, or to everyone. It is
 * named with the reason.
 *
 * Every path starts with "/" since symfony/http-foundation 6.4.29. Before,
 * the path of "/index.phpadmin" is "admin", which "^admin" takes.
 *
 * @phpstan-import-type AccessControlRule from SecurityConfigExtractor
 */
final class AccessControlNoPathTest extends TestCase
{
    private const SLASH = 'Every path starts with "/", and none matches this one: the rule never applies.';

    private const NONE = 'No path matches this one: the rule never applies.';

    /**
     * @param list<string> $urls          no one of which matches a rule named, one of which does the others
     * @param string|null  $intoTheScript the path a rule named takes where a path may start with another character; null when it takes none either
     */
    #[Test]
    #[DataProvider('provideRules')]
    public function test_a_rule_whose_path_no_request_matches_is_named(string $path, array $urls, bool $named, ?string $intoTheScript): void
    {
        $matcher = new PathRequestMatcher($path);
        $taken = array_filter($urls, static fn (string $url): bool => $matcher->matches(Request::create($url)));
        $this->assertSame($named, [] === $taken, implode(' ', $taken));
        $named = $named && (null === $intoTheScript || !$matcher->matches(self::requestRunningIntoTheScript($intoTheScript)));

        $report = self::analyze([$path, '^/shop']);

        $this->assertSame(
            $named ? [[1, (new PathRequestMatcher('^/'))->matches(self::requestRunningIntoTheScript('admin')) ? self::SLASH : self::NONE]] : [],
            array_map(static fn (array $unmatched): array => [$unmatched['rule']['index'], $unmatched['reason']], $report->rulesMatchingNoPath),
        );
        $this->assertSame(0, $report->stats['shadowed'], 'By an earlier rule: none is.');
    }

    /**
     * @return iterable<string, array{path: string, urls: list<string>, named: bool, intoTheScript: string|null}>
     */
    public static function provideRules(): iterable
    {
        $admin = ['/', '/admin', '/admin/1/1', '/shop'];

        yield 'anchored without the slash' => ['path' => '^admin', 'urls' => $admin, 'named' => true, 'intoTheScript' => 'admin'];
        yield 'the start of the subject without the slash' => ['path' => '\Aadmin', 'urls' => $admin, 'named' => true, 'intoTheScript' => 'admin'];
        yield 'each branch without the slash' => ['path' => '^(?:admin|back)', 'urls' => [...$admin, '/back'], 'named' => true, 'intoTheScript' => 'back'];
        yield 'given up on, anchored without the slash' => ['path' => '^admin/(\d+)/\1', 'urls' => $admin, 'named' => true, 'intoTheScript' => 'admin/1/1'];
        yield 'nothing after the slash' => ['path' => '^/(?!)', 'urls' => $admin, 'named' => true, 'intoTheScript' => null];
        yield 'a space before the anchor' => ['path' => ' ^/admin', 'urls' => [...$admin, '/%20/admin'], 'named' => true, 'intoTheScript' => null];
        yield 'searched for anywhere' => ['path' => 'admin', 'urls' => $admin, 'named' => false, 'intoTheScript' => null];
        yield 'anchored with the slash' => ['path' => '^/admin', 'urls' => $admin, 'named' => false, 'intoTheScript' => null];
        yield 'one branch with the slash' => ['path' => '^(?:admin|/back)', 'urls' => ['/admin', '/back'], 'named' => false, 'intoTheScript' => null];
        yield 'one branch searched for anywhere' => ['path' => '^admin|back', 'urls' => ['/admin', '/back'], 'named' => false, 'intoTheScript' => null];
        yield 'at the start of any line' => ['path' => '(?m)^admin', 'urls' => ['/admin', '/%0Aadmin'], 'named' => false, 'intoTheScript' => null];
        yield 'any character first' => ['path' => '^.admin', 'urls' => $admin, 'named' => false, 'intoTheScript' => null];
        yield 'given up on, with the slash' => ['path' => '^/admin/(\d+)/\1', 'urls' => $admin, 'named' => false, 'intoTheScript' => null];
        yield 'given up on, one branch with the slash' => ['path' => '^(?:admin|/admin)/(\d+)/\1', 'urls' => $admin, 'named' => false, 'intoTheScript' => null];
    }

    /**
     * A rule no path matches shares none with another: no pair of it is
     * said left out, whatever the solver reads of the two.
     */
    #[Test]
    public function test_a_rule_no_path_matches_is_in_no_pair_left_out(): void
    {
        $this->assertSame([0, 1], [preg_match('{^admin/(\d+)/\1}', '/admin/1/1'), preg_match('{/(\d+)/\1}', '/admin/1/1')]);
        $slash = (new PathRequestMatcher('^/'))->matches(self::requestRunningIntoTheScript('admin'));

        $report = self::analyze(['^admin/(\d+)/\1', '/(\d+)/\1']);

        $this->assertSame($slash ? 0 : 1, $report->stats['skipped_pairs']);
        $this->assertSame($slash, $report->comparesEveryRule());
    }

    #[Test]
    public function test_a_rule_with_no_path_and_one_the_environment_gives_are_not_named(): void
    {
        $this->assertTrue((new PathRequestMatcher('^admin'.'|^/admin'))->matches(Request::create('/admin')), 'What the environment may give.');

        $fromEnvironment = self::rule('^admin%env(PATHS)%');
        $fromEnvironment['fromEnvironment'] = ['path'];
        $report = (new SecurityAccessControlAnalyzer(Regex::create()))->analyze([$fromEnvironment, self::rule(null)]);

        $this->assertSame([], $report->rulesMatchingNoPath);
    }

    /**
     * The request a front controller gets for "/index.php" with the text
     * right after it.
     */
    private static function requestRunningIntoTheScript(string $text): Request
    {
        return new Request(server: ['REQUEST_URI' => '/index.php'.$text, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => 'index.php']);
    }

    /**
     * @param list<string> $paths
     */
    private static function analyze(array $paths): SecurityAccessControlReport
    {
        return (new SecurityAccessControlAnalyzer(Regex::create()))->analyze(array_map(self::rule(...), $paths), true);
    }

    /**
     * @return AccessControlRule
     */
    private static function rule(?string $path): array
    {
        return [
            'file' => 'security.yaml',
            'line' => 3,
            'path' => $path,
            'host' => null,
            'roles' => ['ROLE_ADMIN'],
            'methods' => [],
            'ips' => [],
            'allowIf' => null,
            'requestMatcher' => null,
            'requiresChannel' => null,
        ];
    }
}
