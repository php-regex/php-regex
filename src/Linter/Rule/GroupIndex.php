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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Parser\Analysis\GroupIndex as PcreGroups;
use PHPRegex\Parser\Node\GroupNode;

/**
 * Immutable capturing-group facts collected in a pre-pass over the pattern.
 *
 * @phpstan-type CapturingGroupInfo array{node: GroupNode, start: int, end: int, alternation: array<string, int>, alwaysEmpty: bool}
 *
 * @internal
 */
final class GroupIndex
{
    /**
     * The numbers two capturing groups bear and the names that stand for
     * two numbers, read once for the pattern, at the first group asked
     * about.
     *
     * @var array{numbers: array<int, true>, names: array<string, true>}|null
     */
    private ?array $shared = null;

    /**
     * @param array<string, bool>                           $definedNamedGroups
     * @param array<int, CapturingGroupInfo>                $capturingGroups
     * @param array<string, array<int, CapturingGroupInfo>> $capturingGroupsByName
     * @param array<int, GroupNode>                         $subroutineTargets     the groups a subroutine call runs again, keyed by object id
     * @param bool                                          $recurses              whether the pattern calls itself whole: (?R), (?0), \g<0>
     * @param PcreGroups|null                               $pcre                  the groups as PCRE numbers them, with the group each
     *                                                                             reference names and each call runs
     */
    public function __construct(
        public readonly int $maxCapturingGroup,
        public readonly array $definedNamedGroups,
        public readonly array $capturingGroups,
        public readonly array $capturingGroupsByName,
        public readonly bool $containsBranchReset,
        public readonly array $subroutineTargets = [],
        public readonly bool $recurses = false,
        public readonly ?PcreGroups $pcre = null,
    ) {}

    /**
     * Whether a subroutine call runs this group again, wherever it stands.
     */
    public function isSubroutineTarget(GroupNode $group): bool
    {
        return isset($this->subroutineTargets[spl_object_id($group)]);
    }

    /**
     * Whether another capturing group bears the group's number, which only
     * a branch reset gives twice, or its name, under (?J) on another number.
     */
    public function sharesItsNumberOrName(GroupNode $group): bool
    {
        if (null === $this->pcre) {
            return false;
        }

        $this->shared ??= self::sharedNumbersAndNames($this->pcre);
        $number = $this->pcre->numberOf($group);

        return (null !== $group->name && isset($this->shared['names'][$group->name]))
            || (null !== $number && isset($this->shared['numbers'][$number]));
    }

    /**
     * @return array{numbers: array<int, true>, names: array<string, true>}
     */
    private static function sharedNumbersAndNames(PcreGroups $pcre): array
    {
        $numbering = $pcre->numbering();
        $numbers = [];
        if ($pcre->hasBranchReset()) {
            foreach (array_count_values($numbering->captureSequence) as $number => $count) {
                if ($count > 1) {
                    $numbers[$number] = true;
                }
            }
        }

        $names = [];
        foreach ($numbering->namedGroups as $name => $numbersOfTheName) {
            if (\count($numbersOfTheName) > 1) {
                $names[$name] = true;
            }
        }

        return ['numbers' => $numbers, 'names' => $names];
    }
}
