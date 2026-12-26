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

use PHPRegex\Automata\Determinization\DeterminizationAlgorithm;
use PHPRegex\Automata\Exception\ComplexityException;
use PHPRegex\Automata\LanguageSolver;
use PHPRegex\Automata\Minimization\MinimizationAlgorithm;
use PHPRegex\Automata\Options\MatchMode;
use PHPRegex\Automata\Options\SolverOptions;
use PHPRegex\Automata\Ordered\FirstMatchCandidate;
use PHPRegex\Automata\Ordered\FirstMatchCell;
use PHPRegex\Automata\Ordered\FirstMatchPartition;
use PHPRegex\Automata\Solver\InMemoryDfaCache;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Toolkit\Report\BoundedList;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;

/**
 * Analyzes Symfony security access_control ordering with regex automata.
 *
 * @internal
 *
 * @phpstan-import-type AccessRule from SecurityAccessControlReport
 * @phpstan-import-type AccessConflict from SecurityAccessControlReport
 * @phpstan-import-type AccessSkip from SecurityAccessControlReport
 * @phpstan-import-type AccessPairSkip from SecurityAccessControlReport
 * @phpstan-import-type AccessCumulative from SecurityAccessControlReport
 * @phpstan-import-type AccessControlRule from SecurityConfigExtractor
 */
final class SecurityAccessControlAnalyzer
{
    private const LEVEL_OPEN = 'open';
    private const LEVEL_RESTRICTED = 'restricted';
    private const LEVEL_UNKNOWN = 'unknown';

    private const HOSTS_NOT_EVALUATED = 'Host restrictions are not evaluated.';

    private const NO_PATH = 'No path matches this one: the rule never applies.';
    private const NO_PATH_WITH_A_SLASH = 'Every path starts with "/", and none matches this one: the rule never applies.';

    private readonly LanguageSolver $solver;

    public function __construct(
        private readonly Regex $regex,
        private readonly SecurityPatternNormalizer $patternNormalizer = new SecurityPatternNormalizer(),
        private readonly string $minimizationAlgorithm = 'hopcroft',
        ?LanguageSolver $solver = null,
        private readonly string $determinizationAlgorithm = 'subset_indexed',
    ) {
        $this->solver = $solver ?? new LanguageSolver($this->regex->parser(), new InMemoryDfaCache());
    }

    /**
     * @param array<AccessControlRule> $rules
     */
    public function analyze(array $rules, bool $includeOverlaps = false): SecurityAccessControlReport
    {
        $descriptors = [];
        $skippedRules = [];
        $rulesWithAllowIf = [];
        $rulesWithIps = [];
        $rulesWithNoPath = [];
        $rulesWithUnsupportedHosts = [];
        $index = 0;

        $options = new SolverOptions(
            matchMode: MatchMode::Full,
            minimizeDfa: false,
            minimizationAlgorithm: $this->resolveMinimizationAlgorithm(),
            determinizationAlgorithm: $this->resolveDeterminizationAlgorithm(),
        );

        foreach ($rules as $rule) {
            $index++;
            $descriptor = $this->buildDescriptor(
                $rule,
                $index,
                $skippedRules,
                $rulesWithAllowIf,
                $rulesWithIps,
                $rulesWithNoPath,
                $rulesWithUnsupportedHosts,
                $options,
            );

            if (null !== $descriptor) {
                $descriptors[] = $descriptor;
            }
        }

        $everyPathStartsWithASlash = '' !== $this->patternNormalizer->pathStart();
        $matchingNoPath = [];
        foreach ($descriptors as $i => $descriptor) {
            if ($this->matchesNoPath($descriptor, $everyPathStartsWithASlash, $options)) {
                $matchingNoPath[$i] = ['rule' => $descriptor, 'reason' => $everyPathStartsWithASlash ? self::NO_PATH_WITH_A_SLASH : self::NO_PATH];
            }
        }

        $missed = array_map(fn (array $descriptor): ?string => $this->missedMatches($descriptor, $options), $descriptors);

        $hostsNotRead = $rulesWithUnsupportedHosts;
        $conflicts = [];
        $shadowed = 0;
        $overlaps = 0;
        $carveOuts = 0;
        $critical = 0;
        $equivalent = 0;
        $redundant = 0;
        $pairsTotal = 0;
        // An open rule before a restricted one is kept apart, to come first:
        // the order there may leave open what was meant to be closed.
        /** @var BoundedList<AccessPairSkip> $pairsThatMayOpen */
        $pairsThatMayOpen = new BoundedList();
        /** @var BoundedList<AccessPairSkip> $otherPairsSkipped */
        $otherPairsSkipped = new BoundedList();
        $prefixes = [];
        $sharing = [];
        $shadowedAlone = [];
        $pairsFilteredMethods = 0;
        $hostChecks = 0;
        $hostIntersections = 0;
        $pathIntersections = 0;
        $pathSubsets = 0;
        $count = \count($descriptors);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $left = $descriptors[$i];
                $right = $descriptors[$j];
                $pairsTotal++;

                if (isset($matchingNoPath[$i]) || isset($matchingNoPath[$j])) {
                    continue;
                }

                if (!self::methodsOverlap($left, $right)) {
                    $pairsFilteredMethods++;

                    continue;
                }

                // Two ports take no request in common.
                if (null !== $left['port'] && null !== $right['port'] && $left['port'] !== $right['port']) {
                    continue;
                }

                $hostsGivenUpOn = false;
                if (!$this->hostsOverlap($left, $right, $options, $hostChecks, $hostIntersections, $hostsGivenUpOn)) {
                    continue;
                }

                try {
                    $pathIntersections++;
                    $intersection = $this->solver->intersection($left['pattern'], $right['pattern'], $options);
                    if ($intersection->isEmpty) {
                        continue;
                    }

                    $pathSubsets++;
                    $equivalence = $this->solver->equivalent($left['pattern'], $right['pattern'], $options);
                } catch (ComplexityException $exception) {
                    $prefixes[$i] ??= $this->literalPrefixes($left);
                    $prefixes[$j] ??= $this->literalPrefixes($right);
                    if (!$prefixes[$i]->startApartFrom($prefixes[$j])) {
                        ('critical' === $this->resolveSeverity($left, $right, true) ? $pairsThatMayOpen : $otherPairsSkipped)->add(['rule' => $left, 'conflict' => $right, 'reason' => $exception->getMessage()]);
                    }

                    continue;
                }

                // access_control is first match. The later rule is shadowed
                // when the earlier one takes every request it takes. The
                // earlier rule is a carve-out of the later one, the order
                // access_control expects, when it takes only requests the
                // later one takes too, or when its path is strictly
                // narrower. Any other pair sharing a request overlaps: the
                // order decides which rule applies to what both take.
                //
                // A path read from the environment is read as every path,
                // which it may be, but holds no other path, nor is held by
                // any other than every path, unless the same expression
                // gives both: the same value.
                $samePathFromEnvironment = self::sameFromEnvironment($left, $right, 'path');
                $laterPathInEarlier = null === $equivalence->rightOnlyExample && (!\in_array('path', $left['fromEnvironment'], true) || $samePathFromEnvironment);
                $earlierPathInLater = null === $equivalence->leftOnlyExample && (!\in_array('path', $right['fromEnvironment'], true) || $samePathFromEnvironment);
                $isSubset = $laterPathInEarlier && $this->takesEveryRequestOf($left, $right, $options, $hostsGivenUpOn);
                $isCarveOut = !$isSubset && $earlierPathInLater && (!$laterPathInEarlier || $this->takesEveryRequestOf($right, $left, $options, $hostsGivenUpOn));

                // A rule whose matches PCRE2 may miss takes some of the
                // requests read here: one that takes them all takes those,
                // and nothing else is known of the two.
                $reason = $isSubset ? $missed[$i] : ($isCarveOut ? $missed[$j] : $missed[$i] ?? $missed[$j]);
                if (null !== $reason) {
                    ('critical' === $this->resolveSeverity($left, $right, true) ? $pairsThatMayOpen : $otherPairsSkipped)->add(['rule' => $left, 'conflict' => $right, 'reason' => $reason]);

                    continue;
                }

                $sharing[$right['index']][] = $left['index'];
                // Each of the two hosts is read, and a limit was reached on
                // the two together: neither was evaluated for the pair.
                if ($hostsGivenUpOn && [] === array_intersect([$left['index'], $right['index']], $hostsNotRead)) {
                    array_push($rulesWithUnsupportedHosts, $left['index'], $right['index']);
                }

                if ($isCarveOut) {
                    $carveOuts++;

                    continue;
                }

                // A path read from the environment is read as every path:
                // a path both would take is none the rules are known to.
                // Nor is one the later rule may miss.
                $example = null !== $missed[$j] || \in_array('path', $left['fromEnvironment'], true) || \in_array('path', $right['fromEnvironment'], true) ? null : $intersection->example;
                $isEquivalent = null === $missed[$j] && $equivalence->isEquivalent && $laterPathInEarlier && $earlierPathInLater;
                if ($isEquivalent) {
                    $equivalent++;
                }

                if ($isSubset) {
                    $shadowed++;
                    $shadowedAlone[$right['index']] = true;
                } else {
                    $overlaps++;
                }

                if (!$includeOverlaps && !$isSubset) {
                    continue;
                }

                $severity = $this->resolveSeverity($left, $right, $isSubset);
                if ('critical' === $severity) {
                    $critical++;
                }

                $redundantRule = $isSubset && $this->accessRulesEquivalent($left, $right);
                if ($redundantRule) {
                    $redundant++;
                }

                $notes = $this->mergeNotes($left['notes'], $hostsGivenUpOn ? [...$right['notes'], self::HOSTS_NOT_EVALUATED] : $right['notes']);
                if ($isEquivalent) {
                    $notes[] = 'Equivalent path patterns.';
                }
                if ($redundantRule) {
                    $notes[] = 'Redundant rule (same access constraints).';
                }

                $conflicts[] = [
                    'rule' => $left,
                    'conflict' => $right,
                    'type' => $isSubset ? 'shadowed' : 'overlap',
                    'severity' => $severity,
                    'example' => $example,
                    'equivalent' => $isEquivalent,
                    'redundant' => $redundantRule,
                    'notes' => $notes,
                ];
            }
        }

        $cells = $this->requestsKept($descriptors, $missed, $options);
        $cumulative = $this->cumulativeShadows($descriptors, $cells);
        foreach ($cumulative as $shadow) {
            $critical += (int) ('critical' === $shadow['severity']);
        }

        $stats = [
            'rules' => $index,
            'cumulative' => \count($cumulative),
            'conflicts' => \count($conflicts),
            'shadowed' => $shadowed,
            'overlaps' => $overlaps,
            'carve_outs' => $carveOuts,
            'critical' => $critical,
            'equivalent' => $equivalent,
            'redundant' => $redundant,
            'skipped_rules' => \count($skippedRules),
            'skipped_pairs' => \count($pairsThatMayOpen) + \count($otherPairsSkipped),
            'pairs_total' => $pairsTotal,
            'pairs_filtered_methods' => $pairsFilteredMethods,
            'host_checks' => $hostChecks,
            'host_intersections' => $hostIntersections,
            'path_intersections' => $pathIntersections,
            'path_subsets' => $pathSubsets,
        ];

        return new SecurityAccessControlReport(
            $conflicts,
            $skippedRules,
            $stats,
            array_values(array_unique($rulesWithAllowIf)),
            array_values(array_unique($rulesWithIps)),
            array_values(array_unique($rulesWithNoPath)),
            array_values(array_unique($rulesWithUnsupportedHosts)),
            $cumulative,
            \array_slice([...$pairsThatMayOpen->items(), ...$otherPairsSkipped->items()], 0, BoundedList::MOST_KEPT),
            self::notComparedTogether($descriptors, $cells, $sharing, $shadowedAlone, $rulesWithUnsupportedHosts),
            array_values($matchingNoPath),
        );
    }

    /**
     * Whether no request has a path the rule takes, whatever else it asks
     * for: its pattern matches none, or, where the solver gives up on it,
     * starts with no text a path may start with.
     *
     * @phpstan-param AccessRule $rule
     */
    private function matchesNoPath(array $rule, bool $everyPathStartsWithASlash, SolverOptions $options): bool
    {
        try {
            return $this->solver->intersection($rule['pattern'], $rule['pattern'], $options)->isEmpty;
        } catch (ComplexityException) {
            return $everyPathStartsWithASlash && $this->literalPrefixes($rule)->startApartFrom(new PathPrefixes(['/']));
        }
    }

    /**
     * What each rule keeps past the rules before it all together:
     * access_control applies the first rule whose request matcher holds,
     * so a rule keeps the requests (a method, a host and a path, joined by
     * a separator past Unicode) no rule before it takes. A rule matched on
     * addresses, a port, a route, request attributes or a value read from
     * the environment may take none of a request's: it shadows nothing.
     * One whose matches PCRE2 may miss takes none for certain.
     * A path is searched for, as the request matcher does.
     *
     * @param list<AccessRule>  $rules
     * @param list<string|null> $missed by the place of each rule, why PCRE2 may miss one of its matches
     *
     * @return array<int, FirstMatchCell> by the place of each rule in the list
     */
    private function requestsKept(array $rules, array $missed, SolverOptions $options): array
    {
        $candidates = [];
        foreach ($rules as $i => $rule) {
            if ([] === $rule['methodsTaken']) {
                $candidates[] = null;

                continue;
            }

            $rivals = [];
            for ($j = 0; $j < $i; $j++) {
                if (self::takesEveryRequestItMatches($rules[$j]) && self::methodsOverlap($rules[$j], $rule)) {
                    $rivals[] = $j;
                }
            }

            $requests = [[
                self::methodPattern($rule['methodsTaken']),
                $rule['hostPattern'] ?? '{^.*$}s'.(str_contains(DelimitedPattern::fromDelimited($rule['pattern'])->flags, 'u') ? 'u' : ''),
                $rule['pattern'],
            ]];
            $candidates[] = null === $missed[$i]
                ? new FirstMatchCandidate($requests, rivals: $rivals)
                : new FirstMatchCandidate([], $requests, $rivals, $requests);
        }

        try {
            return (new FirstMatchPartition($this->solver, $options))->partition($candidates);
        } catch (ComplexityException|\InvalidArgumentException) {
            return [];
        }
    }

    /**
     * The rules several earlier rules shadow together, none of them alone.
     *
     * @param list<AccessRule>           $rules
     * @param array<int, FirstMatchCell> $cells
     *
     * @return list<AccessCumulative>
     */
    private function cumulativeShadows(array $rules, array $cells): array
    {
        $shadows = [];
        foreach ($cells as $i => $cell) {
            if (!$cell->isShadowedCumulatively()) {
                continue;
            }

            $takenBy = [];
            $severity = 'warning';
            foreach ($cell->takenBy as $j => $example) {
                $takenBy[] = ['rule' => $rules[$j], 'example' => \sprintf('%s %s%s', $example[0] ?? '', '' === ($example[1] ?? '') ? '' : $example[1].' ', $example[2] ?? '')];
                if ('critical' === $this->resolveSeverity($rules[$j], $rules[$i], true)) {
                    $severity = 'critical';
                }
            }

            $shadows[] = ['rule' => $rules[$i], 'takenBy' => $takenBy, 'severity' => $severity];
        }

        return $shadows;
    }

    /**
     * The rules several earlier ones may shadow together, which nothing
     * else says: each pair was compared, and the rules together were not.
     * A pair skipped or a host not read is said already, and a rule with
     * one earlier rule to share a request with has its answer from the
     * pair, as one a single rule shadows has.
     *
     * @param list<AccessRule>           $rules
     * @param array<int, FirstMatchCell> $cells
     * @param array<int, list<int>>      $sharing                   by the index of each rule, those of the earlier ones it was compared with and shares a path with
     * @param array<int, true>           $shadowedAlone             by the index of the rule
     * @param array<int, int>            $rulesWithUnsupportedHosts
     *
     * @return list<AccessRule>
     */
    private static function notComparedTogether(array $rules, array $cells, array $sharing, array $shadowedAlone, array $rulesWithUnsupportedHosts): array
    {
        $notCompared = [];
        foreach ($cells as $i => $cell) {
            $index = $rules[$i]['index'];
            if (false === $cell->reachable || isset($shadowedAlone[$index]) || \in_array($index, $rulesWithUnsupportedHosts, true)) {
                continue;
            }

            $indexes = static fn (array $places): array => array_diff(
                array_intersect(array_map(static fn (int $j): int => $rules[$j]['index'], $places), $sharing[$index] ?? []),
                $rulesWithUnsupportedHosts,
            );
            $left = $indexes([...$cell->unread, ...$cell->notCompared]);
            if ([] !== $left && \count($left) + \count(array_diff($indexes(array_keys($cell->takenBy)), $left)) > 1) {
                $notCompared[] = $rules[$i];
            }
        }

        return $notCompared;
    }

    /**
     * Whether a rule takes every request its methods, host and path match:
     * nothing else it reads may turn one away.
     *
     * @phpstan-param AccessRule $rule
     */
    private static function takesEveryRequestItMatches(array $rule): bool
    {
        return [] === $rule['ips'] && null === $rule['port'] && null === $rule['route'] && [] === $rule['attributes']
            && [] === $rule['fromEnvironment'] && !$rule['hostUnsupported'] && [] !== $rule['methodsTaken'];
    }

    /**
     * @param list<string>|null $methods null for every method
     */
    private static function methodPattern(?array $methods): string
    {
        if (null === $methods) {
            return '{^[A-Z]+$}';
        }

        // Each method as itself: every character a pattern may read as
        // syntax is escaped, the delimiter braces among them.
        return '{^(?:'.implode('|', array_map(static fn (string $method): string => addcslashes($method, '\\.+*?[^]$(){}=!<>|:-#/'), $methods)).')$}';
    }

    /**
     * @param AccessControlRule $rule
     * @param array<AccessSkip> $skippedRules
     * @param array<int, int>   $rulesWithAllowIf
     * @param array<int, int>   $rulesWithIps
     * @param array<int, int>   $rulesWithNoPath
     * @param array<int, int>   $rulesWithUnsupportedHosts
     *
     * @phpstan-return AccessRule|null
     */
    private function buildDescriptor(
        array $rule,
        int $index,
        array &$skippedRules,
        array &$rulesWithAllowIf,
        array &$rulesWithIps,
        array &$rulesWithNoPath,
        array &$rulesWithUnsupportedHosts,
        SolverOptions $options,
    ): ?array {
        if (null !== $rule['requestMatcher']) {
            $skippedRules[] = [
                'index' => $index,
                'file' => $rule['file'],
                'line' => $rule['line'],
                'reason' => 'request_matcher rules cannot be analyzed.',
            ];

            return null;
        }

        $notes = [];
        $path = $rule['path'];
        $route = self::chainsAMatcher($rule['route'] ?? null) ? $rule['route'] : null;
        $attributes = $rule['attributes'] ?? [];
        if (!self::chainsAMatcher($path)) {
            $path = '';
            // A route or request attributes keep the rule to the paths the
            // router gives them; methods, a host, a port or addresses keep
            // it to some requests, on every path.
            if (null === $route && [] === $attributes) {
                $notes[] = 'Rule has no path; it matches every path.';
                $rulesWithNoPath[] = $index;
            }
        }

        if (null !== $rule['allowIf']) {
            $notes[] = 'allow_if conditions are not evaluated.';
            $rulesWithAllowIf[] = $index;
        }

        if ([] !== $rule['ips']) {
            $notes[] = 'IP restrictions are not evaluated.';
            $rulesWithIps[] = $index;
        }

        if (null !== $rule['requiresChannel']) {
            $notes[] = 'requires_channel is not evaluated.';
        }

        if (null !== $route || [] !== $attributes) {
            $notes[] = 'Route and attribute restrictions are not evaluated.';
        }

        // A value read from the environment is known at run time only.
        $fromEnvironment = $rule['fromEnvironment'] ?? [];
        if ([] !== $fromEnvironment) {
            $notes[] = 'Values read from the environment are not evaluated: '.implode(', ', $fromEnvironment).'.';
        }

        $pathPattern = $this->normalizePattern(\in_array('path', $fromEnvironment, true) ? '' : $path);
        if (null === $pathPattern) {
            $skippedRules[] = [
                'index' => $index,
                'file' => $rule['file'],
                'line' => $rule['line'],
                'reason' => 'Invalid path regex.',
            ];

            return null;
        }

        $hostPattern = null;
        $hostUnsupported = false;
        $host = self::chainsAMatcher($rule['host']) ? $rule['host'] : null;
        if (null !== $host && !\in_array('host', $fromEnvironment, true)) {
            $hostPattern = $this->normalizePattern($host, true);
            $hostUnsupported = null === $hostPattern;
            if (null === $hostPattern || !$this->solverReads($hostPattern, $options)) {
                $rulesWithUnsupportedHosts[] = $index;
                $notes[] = self::HOSTS_NOT_EVALUATED;
            }
        }

        $methods = self::distinct($rule['methods']);
        $roles = self::distinct($rule['roles']);
        // IpsRequestMatcher splits each address it is given on its commas.
        $ips = [];
        foreach ($rule['ips'] as $item) {
            foreach (LibraryPcre::split('/\s*,\s*/', $item) ?: [] as $ip) {
                $ips[] = $ip;
            }
        }
        $ips = self::distinct($ips);

        return [
            'index' => $index,
            'file' => $rule['file'],
            'line' => $rule['line'],
            'path' => '' === $path ? null : $path,
            'pattern' => $pathPattern,
            'roles' => $roles,
            'methods' => $methods,
            'methodsTaken' => self::methodsTaken($methods),
            'host' => $host,
            'hostPattern' => $hostPattern,
            'hostUnsupported' => $hostUnsupported,
            'ips' => $ips,
            'allowIf' => $rule['allowIf'],
            'requiresChannel' => $rule['requiresChannel'],
            'port' => $rule['port'] ?? null,
            'attributes' => $attributes,
            'route' => $route,
            'fromEnvironment' => $fromEnvironment,
            'accessLevel' => self::accessLevel(array_values($rule['roles']), $rule['allowIf'], \in_array('roles', $fromEnvironment, true)),
            'notes' => $notes,
        ];
    }

    /**
     * Whether SecurityExtension chains a request matcher for a path or a
     * host: it tests the value as PHP does, so "" and "0" are none, and a
     * value holding only spaces is one, compiled as written.
     *
     * @phpstan-assert-if-true string $value
     */
    private static function chainsAMatcher(?string $value): bool
    {
        return null !== $value && '' !== $value && '0' !== $value;
    }

    /**
     * Whether AccessListener lets everyone through the rule, or asks the
     * voters first. An expression goes to the voters with the roles, so a
     * rule with an allow_if is restricted. Without one, no role at all asks
     * for nothing, as "PUBLIC_ACCESS" as written and alone: the listener
     * compares the whole list of roles with it, as AuthenticatedVoter does.
     *
     * @param array<int, string> $roles
     * @param bool               $fromEnvironment whether the environment gives some of them
     */
    private static function accessLevel(array $roles, ?string $allowIf, bool $fromEnvironment): string
    {
        return match (true) {
            null !== $allowIf => self::LEVEL_RESTRICTED,
            $fromEnvironment => self::LEVEL_UNKNOWN,
            [] === $roles, ['PUBLIC_ACCESS'] === $roles => self::LEVEL_OPEN,
            default => self::LEVEL_RESTRICTED,
        };
    }

    /**
     * @phpstan-param AccessRule $left
     * @phpstan-param AccessRule $right
     */
    private function resolveSeverity(array $left, array $right, bool $isSubset): string
    {
        if (!$isSubset) {
            return 'warning';
        }

        if (self::LEVEL_OPEN === $left['accessLevel'] && self::LEVEL_RESTRICTED === $right['accessLevel']) {
            return 'critical';
        }

        return 'warning';
    }

    /**
     * @phpstan-param AccessRule $left
     * @phpstan-param AccessRule $right
     */
    private function accessRulesEquivalent(array $left, array $right): bool
    {
        // A role written twice changes no vote; "PUBLIC_ACCESS" written once
        // and alone is open and twice is not, which the access level says.
        return $left['fromEnvironment'] === $right['fromEnvironment']
            && $this->sameList($left['roles'], $right['roles'], false)
            && $left['accessLevel'] === $right['accessLevel']
            && $left['methodsTaken'] === $right['methodsTaken']
            && $left['host'] === $right['host']
            && $left['hostPattern'] === $right['hostPattern']
            && $this->sameList($left['ips'], $right['ips'], true)
            && $left['requiresChannel'] === $right['requiresChannel']
            && $left['port'] === $right['port']
            && self::requestAttributes($left) === self::requestAttributes($right)
            && $left['allowIf'] === $right['allowIf'];
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     *
     * @return list<string>
     */
    private function mergeNotes(array $left, array $right): array
    {
        $notes = array_merge($left, $right);

        return array_values(array_unique($notes));
    }

    /**
     * The values of a list, each once and as written: the security bundle
     * trims none.
     *
     * @param array<int, string> $values
     *
     * @return list<string>
     */
    private static function distinct(array $values): array
    {
        return array_values(array_unique($values));
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     */
    private function sameList(array $left, array $right, bool $caseInsensitive): bool
    {
        if ($caseInsensitive) {
            $upperLeft = [];
            foreach ($left as $value) {
                $upperLeft[] = strtoupper($value);
            }
            $upperRight = [];
            foreach ($right as $value) {
                $upperRight[] = strtoupper($value);
            }
            $left = $upperLeft;
            $right = $upperRight;
        }

        sort($left);
        sort($right);

        return $left === $right;
    }

    /**
     * The pattern Symfony matches the path, or the host, of a rule with,
     * read as a whole-subject match: a side left unanchored takes any text
     * there, as a search does. Null when PCRE refuses the pattern Symfony
     * compiles, or the search built from it.
     */
    private function normalizePattern(string $pattern, bool $host = false): ?string
    {
        $delimited = $this->patternNormalizer->normalize($pattern, $host);
        if (!$this->regex->validate($delimited)->isValid) {
            return null;
        }

        $regexPattern = DelimitedPattern::fromDelimited($delimited);
        $search = (string) new DelimitedPattern($this->normalizeSearchPattern($regexPattern->pattern, $host ? '' : $this->patternNormalizer->pathStart()), $regexPattern->flags, $regexPattern->delimiter);

        return $this->regex->validate($search)->isValid ? $search : null;
    }

    /**
     * A search for the pattern, as a whole-subject match: any text before,
     * the pattern grouped, any text after, line feeds included whether or
     * not Symfony compiles the pattern with "s". Grouped, every branch of a
     * top-level alternation is searched for, and an anchor binds only the
     * branch it is written in, as in preg_match(). The options the pattern
     * opens with, "(*UTF)" or "(*LIMIT_MATCH=1000)", stay first: PCRE reads
     * them there only.
     *
     * The pattern was written to end where Symfony's delimiter does, so the
     * group is closed whatever state its end leaves PCRE in: "\E" ends a
     * "\Q" left open, and the newline ends a comment the x flag opened with
     * "#". Out of such a comment, the newline lies in the comment "(?#" opens
     * and "(?#)" closes; in one, it ends it, and "(?#)" is a comment of its
     * own. Either way the group closes on the last ")", and the pattern
     * matches what it matched alone.
     *
     * @param string $start an assertion that holds at the start of every subject Symfony gives the pattern
     * @param string $from  one that holds where a match of the pattern may start, "" for anywhere
     */
    private function normalizeSearchPattern(string $pattern, string $start, string $from = ''): string
    {
        $options = StartOptions::of($pattern);

        return $options.$start.'(?s:.*)'.$from.'(?:'.substr($pattern, \strlen($options))."\\E(?#\n(?#))(?s:.*)";
    }

    /**
     * Why PCRE2 may find no match of the rule's path or host where the
     * search written around it finds one, null where it finds each: the
     * text before the pattern hides from the solver what opens it. A search
     * the solver refuses is refused by each comparison, which says why.
     *
     * @phpstan-param AccessRule $rule
     */
    private function missedMatches(array $rule, SolverOptions $options): ?string
    {
        $path = null === $rule['path'] || \in_array('path', $rule['fromEnvironment'], true) ? null : $this->missedMatchesOf($rule['path'], $rule['pattern'], $options);

        return $path ?? (null === $rule['host'] || null === $rule['hostPattern'] ? null : $this->missedMatchesOf($rule['host'], $rule['hostPattern'], $options, true));
    }

    /**
     * PCRE2 misses a match in two ways the pattern Symfony compiles tells.
     * Before 10.45, it looks for the character a lookahead opening the
     * pattern asserts, then for the one the pattern requires past it:
     * "(?=/admin).*\/" finds nothing in "/admin". The solver then refuses to
     * say what the pattern holds, were it asked for nothing at all. And
     * under (*CRLF), (*ANYCRLF) or (*ANY), a search goes past the start
     * between a "\r" and the "\n" after it: "(*ANYCRLF)\s\z" finds nothing
     * in "/\r\n". The search written without that start takes less then.
     *
     * @param string $search the search written around the pattern
     */
    private function missedMatchesOf(string $pattern, string $search, SolverOptions $options, bool $host = false): ?string
    {
        if (!$this->solverReads($search, $options)) {
            return null;
        }

        $compiled = $this->patternNormalizer->normalize($pattern, $host);
        $nothing = '{'.StartOptions::of($pattern).'(?!)}';

        try {
            $this->solver->intersection($nothing, $compiled, $options);
        } catch (ComplexityException) {
            return null;
        }

        try {
            $this->solver->subsetOf($nothing, $compiled, $options);
            if (!\in_array(StartOptions::newline($pattern), ['CRLF', 'ANYCRLF', 'ANY'], true)) {
                return null;
            }

            $fewerStarts = $this->normalizeSearchPattern($pattern, $host ? '' : $this->patternNormalizer->pathStart(), '(?:(?<!\r)|(?!\n))');

            return $this->solver->equivalent($search, $this->patternNormalizer->normalize($fewerStarts, $host), $options)->isEquivalent ? null : LanguageSolver::START_BETWEEN_CR_AND_LF_MESSAGE;
        } catch (ComplexityException $refusal) {
            return $refusal->getMessage();
        }
    }

    /**
     * The texts a pattern starts with, where it matches from the start of
     * the path alone. None when they are not known.
     *
     * @phpstan-param AccessRule $rule
     */
    private function literalPrefixes(array $rule): PathPrefixes
    {
        if (null === $rule['path'] || \in_array('path', $rule['fromEnvironment'], true)) {
            return new PathPrefixes([]);
        }

        $pattern = $this->patternNormalizer->normalize($rule['path']);

        return new PathPrefixes($this->regex->info($pattern)->anchoredStart ? array_values($this->regex->literals($pattern)->literalSet->prefixes) : []);
    }

    /**
     * Whether the solver reads the pattern, whatever it compares it with. A
     * limit is no answer: it is reached by some comparisons and not by the
     * others.
     */
    private function solverReads(string $pattern, SolverOptions $options): bool
    {
        try {
            $this->solver->intersection($pattern, $pattern, $options);
        } catch (ComplexityException $exception) {
            return $exception->isLimitReached();
        }

        return true;
    }

    /**
     * @param bool $givenUpOn whether the solver gave up on the two hosts
     *
     * @phpstan-param AccessRule $left
     * @phpstan-param AccessRule $right
     */
    private function hostsOverlap(
        array $left,
        array $right,
        SolverOptions $options,
        int &$hostChecks,
        int &$hostIntersections,
        bool &$givenUpOn,
    ): bool {
        if (null === $left['hostPattern'] || null === $right['hostPattern']) {
            return true;
        }

        if ($left['hostUnsupported'] || $right['hostUnsupported']) {
            return true;
        }

        $hostChecks++;
        $hostIntersections++;

        try {
            $intersection = $this->solver->intersection($left['hostPattern'], $right['hostPattern'], $options);
        } catch (ComplexityException) {
            // Hosts the solver cannot compare may share a request: the
            // paths decide, as for a host that could not be read.
            $givenUpOn = true;

            return true;
        }

        return !$intersection->isEmpty;
    }

    /**
     * Whether every request the inner rule takes, the outer rule takes too,
     * but for the path: no method, host, address, port or request attribute
     * of its own, or one that holds the inner rule's. Addresses and
     * attributes are compared as written: an attribute of the outer rule
     * the inner one does not require the same way may refuse some of its
     * requests. A host the parser or the solver cannot read leaves the
     * paths to decide, as it does when the hosts are intersected.
     *
     * @param bool $hostsGivenUpOn set when the solver gives up on the two hosts, left as it is otherwise
     *
     * @phpstan-param AccessRule $outer
     * @phpstan-param AccessRule $inner
     */
    private function takesEveryRequestOf(array $outer, array $inner, SolverOptions $options, bool &$hostsGivenUpOn): bool
    {
        if (null !== $outer['methodsTaken'] && (null === $inner['methodsTaken'] || [] !== array_diff($inner['methodsTaken'], $outer['methodsTaken']))) {
            return false;
        }

        // Addresses read from the environment compare as written, as do a
        // route and attributes: the same expression gives the same value,
        // any other may give any.
        $fromEnvironment = \in_array('ips', $outer['fromEnvironment'], true) || \in_array('ips', $inner['fromEnvironment'], true);
        if ([] !== $outer['ips'] && !$this->listHolds($outer['ips'], $inner['ips'], !$fromEnvironment)) {
            return false;
        }

        if (null !== $outer['port'] && $outer['port'] !== $inner['port']) {
            return false;
        }

        // An attribute read from the environment and one written as the
        // same text, "%%env(FORMAT)%%", are other values.
        $required = self::requestAttributes($inner);
        foreach (self::requestAttributes($outer) as $name => $pattern) {
            if (($required[$name] ?? null) !== $pattern || (str_contains($pattern, '%env(') && self::attributeFromEnvironment($outer, $name) !== self::attributeFromEnvironment($inner, $name))) {
                return false;
            }
        }

        // A host read from the environment holds the one the same
        // expression gives alone.
        if (\in_array('host', $outer['fromEnvironment'], true)) {
            return self::sameFromEnvironment($outer, $inner, 'host');
        }

        if ($outer['hostUnsupported'] || $inner['hostUnsupported'] || null === $outer['hostPattern']) {
            return true;
        }

        if (null === $inner['hostPattern']) {
            return false;
        }

        try {
            return null === $this->solver->equivalent($outer['hostPattern'], $inner['hostPattern'], $options)->rightOnlyExample;
        } catch (ComplexityException) {
            $hostsGivenUpOn = true;

            return true;
        }
    }

    /**
     * The attributes a rule's request matcher requires, its route as
     * "_route", as the security bundle builds the matcher, by name.
     *
     * @phpstan-param AccessRule $rule
     *
     * @return array<string, string>
     */
    private static function requestAttributes(array $rule): array
    {
        $attributes = null === $rule['route'] ? $rule['attributes'] : ['_route' => $rule['route']] + $rule['attributes'];
        ksort($attributes);

        return $attributes;
    }

    /**
     * The methods a rule takes, asked of the application's
     * MethodRequestMatcher: it reads those the rule lists in upper case,
     * split on their commas, and takes HEAD beside GET on the releases
     * that add it (6.4.50, 7.4.23 and 8.1.11 on, never 8.0). A request
     * method is a token, so each method the matcher takes is one the list
     * writes, or HEAD. Null when the rule lists none: the security bundle
     * then chains no method matcher, and every method is taken.
     *
     * @param list<string> $methods
     *
     * @return list<string>|null
     */
    private static function methodsTaken(array $methods): ?array
    {
        if ([] === $methods) {
            return null;
        }

        $matcher = new MethodRequestMatcher($methods);
        $taken = [];
        // Every token of the list, cut at its commas and its spaces.
        $tokens = explode(',', strtr(strtoupper(implode(',', $methods)), " \t\n\v\f\r", ',,,,,,'));
        foreach (array_unique([...array_filter($tokens, static fn (string $token): bool => '' !== $token), 'HEAD']) as $method) {
            // Built as is: Request::create() would call the factory the
            // application may give Request::setFactory().
            if ($matcher->matches(new Request(server: ['REQUEST_METHOD' => $method]))) {
                $taken[] = $method;
            }
        }
        sort($taken);

        return $taken;
    }

    /**
     * Whether a rule reads a request attribute from the environment: its
     * route, given as "_route", or one of its attributes.
     *
     * @phpstan-param AccessRule $rule
     */
    private static function attributeFromEnvironment(array $rule, string $name): bool
    {
        return \in_array('_route' === $name && null !== $rule['route'] ? 'route' : 'attributes', $rule['fromEnvironment'], true);
    }

    /**
     * Whether a list of addresses takes every value the inner one takes:
     * an empty list takes them all. An address is read in any case, an
     * expression read from the environment as written.
     *
     * @param array<int, string> $outer
     * @param array<int, string> $inner
     */
    private function listHolds(array $outer, array $inner, bool $caseInsensitive): bool
    {
        if ([] === $outer) {
            return true;
        }

        if ([] === $inner) {
            return false;
        }

        return $caseInsensitive
            ? [] === array_diff(array_map(strtoupper(...), $inner), array_map(strtoupper(...), $outer))
            : [] === array_diff($inner, $outer);
    }

    /**
     * Whether two rules read a field from the environment through the same
     * expression, the same processors over the same variable: the value
     * is the same at run time.
     *
     * @param 'path'|'host' $field
     *
     * @phpstan-param AccessRule $left
     * @phpstan-param AccessRule $right
     */
    private static function sameFromEnvironment(array $left, array $right, string $field): bool
    {
        return \in_array($field, $left['fromEnvironment'], true)
            && \in_array($field, $right['fromEnvironment'], true)
            && $left[$field] === $right[$field];
    }

    /**
     * Whether two rules take a method in common: a rule that lists none
     * takes them all, one whose list the matcher reads as no request method
     * takes none.
     *
     * @phpstan-param AccessRule $left
     * @phpstan-param AccessRule $right
     */
    private static function methodsOverlap(array $left, array $right): bool
    {
        if ([] === $left['methodsTaken'] || [] === $right['methodsTaken']) {
            return false;
        }

        return null === $left['methodsTaken'] || null === $right['methodsTaken'] || [] !== array_intersect($left['methodsTaken'], $right['methodsTaken']);
    }

    private function resolveMinimizationAlgorithm(): MinimizationAlgorithm
    {
        $normalized = \strtolower(\trim($this->minimizationAlgorithm, " \t\n\r\0\x0B"));
        $algorithm = MinimizationAlgorithm::tryFrom($normalized);

        return $algorithm ?? MinimizationAlgorithm::Hopcroft;
    }

    private function resolveDeterminizationAlgorithm(): DeterminizationAlgorithm
    {
        return DeterminizationAlgorithm::tryFromName($this->determinizationAlgorithm) ?? DeterminizationAlgorithm::SubsetIndexed;
    }
}
