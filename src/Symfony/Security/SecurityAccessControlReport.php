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

namespace PHPRegex\Symfony\Security;

/**
 * @internal
 *
 * @phpstan-type AccessRule array{index: int, file: string, line: int, path: ?string, pattern: string, roles: array<int, string>, methods: array<int, string>, methodsTaken: list<string>|null, host: ?string, hostPattern: ?string, hostUnsupported: bool, ips: array<int, string>, allowIf: ?string, requiresChannel: ?string, port: ?int, attributes: array<string, string>, route: ?string, fromEnvironment: list<string>, accessLevel: string, notes: array<int, string>}
 * @phpstan-type AccessConflict array{
 *     rule: AccessRule,
 *     conflict: AccessRule,
 *     type: string,
 *     severity: string,
 *     example: ?string,
 *     equivalent: bool,
 *     redundant: bool,
 *     notes: array<int, string>,
 * }
 * @phpstan-type AccessSkip array{index: int, file: string, line: int, reason: string}
 * @phpstan-type AccessPairSkip array{rule: AccessRule, conflict: AccessRule, reason: string}
 * @phpstan-type AccessCumulative array{
 *     rule: AccessRule,
 *     takenBy: list<array{rule: AccessRule, example: string}>,
 *     severity: string,
 * }
 * @phpstan-type AccessUnmatched array{rule: AccessRule, reason: string}
 */
final class SecurityAccessControlReport
{
    /**
     * @param array<AccessConflict>  $conflicts
     * @param array<AccessSkip>      $skippedRules
     * @param array<string, int>     $stats
     * @param array<int, int>        $rulesWithAllowIf
     * @param array<int, int>        $rulesWithIps
     * @param array<int, int>        $rulesWithNoPath
     * @param array<int, int>        $rulesWithUnsupportedHosts the rules whose host does not compile, or the solver gave up on
     * @param list<AccessCumulative> $cumulative                the rules several earlier ones shadow together, none alone
     * @param list<AccessPairSkip>   $skippedPairs              the first hundred pairs of rules the solver gave up on that may share a path, and of those of a
     *                                                          rule whose matches PCRE2 may miss, and why, in the order of the rules: those of an open rule
     *                                                          before a restricted one first. $stats['skipped_pairs'] counts them all
     * @param list<AccessRule>       $notComparedTogether       the rules the solver gave up on comparing with several earlier ones together,
     *                                                          where neither a skipped pair nor a host says it
     * @param list<AccessUnmatched>  $rulesMatchingNoPath       the rules whose path no request matches, and why: they are in no pair
     */
    public function __construct(
        public readonly array $conflicts,
        public readonly array $skippedRules,
        public readonly array $stats,
        public readonly array $rulesWithAllowIf,
        public readonly array $rulesWithIps,
        public readonly array $rulesWithNoPath,
        public readonly array $rulesWithUnsupportedHosts,
        public readonly array $cumulative = [],
        public readonly array $skippedPairs = [],
        public readonly array $notComparedTogether = [],
        public readonly array $rulesMatchingNoPath = [],
    ) {}

    /**
     * Whether every rule was compared with every other it may share a
     * request with: a report with no conflict says there is none only then.
     */
    public function comparesEveryRule(): bool
    {
        return [] === $this->skippedRules && [] === $this->skippedPairs && [] === $this->rulesWithUnsupportedHosts && [] === $this->notComparedTogether;
    }
}
