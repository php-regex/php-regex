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

namespace PHPRegex\Linter\Advice;

use PHPRegex\Linter\RedosFinding;
use PHPRegex\Parser\Analysis\GroupNumbering;
use PHPRegex\Parser\Engine\LibraryPcre;

/**
 * The group references of a preg_replace() replacement, read as PHP reads
 * it: "$n", "${n}" and "\n" with one or two digits ("$10" is group 10, never
 * group 1 then "0"); a "\" or "$" right after a backslash written as is
 * ("\\$1" is a backslash then group 1, "\$1" the text "$1"). "${name}" and
 * "$name" are no reference, PHP leaves them in the result as written.
 *
 * @internal
 */
final class ReplacementReferences
{
    /**
     * The highest group a reference names, of two digits at most: PHP
     * leaves "${100}" in the result as written.
     */
    private const LAST_NUMBER = 99;

    /**
     * Each map is flat: a linter keeps those of many texts, and an array for
     * each reference would weigh ten times what is said of it.
     *
     * @param array<int, string> $groups  offset => a reference as it is written
     * @param int                $highest the highest of their groups, 0 without any
     * @param array<string, int> $names   name => the offset of "$name"
     * @param array<string, int> $braced  name => the offset of "${name}"
     */
    private function __construct(
        private readonly array $groups,
        private readonly int $highest,
        private readonly array $names,
        private readonly array $braced,
    ) {}

    /**
     * What is wrong with the references of a replacement, by the reference
     * as it is written, in their order: for each pattern it is wrong with,
     * a message and the tip that goes with it. A reference to a group the
     * pattern does not have, and "${name}" and "$name" where a group of a
     * pattern bears the name: any other text after a "$" is meant.
     *
     * @param list<array{string, GroupNumbering|null}> $patterns the patterns the call may read, each with its groups;
     *                                                           null for one that cannot be read, which may define any
     * @param bool                                     $together whether the replacement varies with the pattern, which
     *                                                           one goes with which unknown: a reference is then wrong
     *                                                           only when no pattern defines its group
     * @param string                                   $call     the call as a report names it, "preg_replace()"
     *
     * @return array<string, non-empty-list<array{string, string|null}>>
     */
    public static function mistakes(string $replacement, array $patterns, bool $together, string $call): array
    {
        $shown = array_map(static fn (array $pattern): array => [RedosFinding::displayPattern($pattern[0]), $pattern[1]], $patterns);

        return self::of($replacement)->mistakesWith($shown, $together, $call);
    }

    /**
     * The same for references read already, and patterns given as a report
     * shows them.
     *
     * @param list<array{string, GroupNumbering|null}> $patterns
     *
     * @return array<string, non-empty-list<array{string, string|null}>>
     */
    public function mistakesWith(array $patterns, bool $together, string $call): array
    {
        $mistakes = [];
        foreach ($this->groups as $offset => $raw) {
            $group = self::groupOf($raw);
            $found = [];
            foreach ($patterns as [$shown, $numbering]) {
                if (null !== $numbering && $group > $numbering->maxGroupNumber) {
                    $found[] = self::undefined($raw, $group, $numbering->maxGroupNumber, $shown, $call);
                } elseif ($together) {
                    // One of the patterns defines it.
                    continue 2;
                }
            }

            if ([] !== $found) {
                $mistakes[$offset] = [$raw, $found];
            }
        }

        foreach ($this->numbersOfNames($patterns) as $name => $numbers) {
            foreach (['$'.$name => $this->names[$name] ?? null, '${'.$name.'}' => $this->braced[$name] ?? null] as $raw => $offset) {
                if (null !== $offset) {
                    $mistakes[$offset] = [$raw, [self::named($raw, $name, $numbers, $call)]];
                }
            }
        }

        ksort($mistakes);

        return array_column($mistakes, 1, 0);
    }

    /**
     * Whether something is wrong with them when which of the patterns goes
     * with them is unknown: what is wrong is not written, a text given to
     * many calls is asked for each.
     *
     * @param list<array{string, GroupNumbering|null}> $patterns
     */
    public function areWrongWith(array $patterns): bool
    {
        $defined = 0;
        foreach ($patterns as [, $numbering]) {
            $defined = max($defined, $numbering->maxGroupNumber ?? $this->highest);
        }

        return $this->highest > $defined || [] !== $this->numbersOfNames($patterns);
    }

    /**
     * How many references and names it holds, each once.
     */
    public function size(): int
    {
        return \count($this->groups) + \count($this->names) + \count($this->braced);
    }

    /**
     * Reads the references of a replacement, each once, where it is first
     * written.
     */
    public static function of(string $replacement): self
    {
        $groups = $names = $braced = $read = [];
        $highest = 0;
        $previous = '';
        $offset = 0;
        $length = \strlen($replacement);
        while ($offset < $length) {
            $char = $replacement[$offset];
            if ('\\' === $char || '$' === $char) {
                // The backslash before it is dropped, the character kept.
                if ('\\' === $previous) {
                    $previous = '';
                    $offset++;

                    continue;
                }

                if (1 === LibraryPcre::match('/\G(?:\$\{([0-9]{1,2})\}|[\\\\$]([0-9]{1,2}))/', $replacement, $match, 0, $offset)) {
                    if (!isset($read[$match[0]])) {
                        $read[$match[0]] = true;
                        $groups[$offset] = $match[0];
                        $highest = max($highest, self::groupOf($match[0]));
                    }

                    $offset += \strlen($match[0]);

                    continue;
                }

                if ('$' === $char && 1 === LibraryPcre::match('/\G\$(?:\{([_A-Za-z\x80-\xFF][_A-Za-z0-9\x80-\xFF]*)\}|([_A-Za-z\x80-\xFF][_A-Za-z0-9\x80-\xFF]*))/', $replacement, $match, 0, $offset)) {
                    if ('' !== ($match[1] ?? '')) {
                        $braced[$match[1]] ??= $offset;
                    } else {
                        $names[$match[2] ?? ''] ??= $offset;
                    }
                }
            }

            $previous = $char;
            $offset++;
        }

        return new self($groups, $highest, $names, $braced);
    }

    /**
     * The group a reference names: "$1", "${1}" and "\1" have no other
     * digits.
     */
    private static function groupOf(string $raw): int
    {
        return (int) trim($raw, '\\${}');
    }

    /**
     * The numbers of the groups that bear a name the replacement writes, by
     * that name: the names of a pattern are looked for in the replacement,
     * or the other way round, whichever has fewer.
     *
     * @param list<array{string, GroupNumbering|null}> $patterns
     *
     * @return array<string, non-empty-array<int, true>>
     */
    private function numbersOfNames(array $patterns): array
    {
        $found = [];
        foreach ($patterns as [, $numbering]) {
            $named = $numbering->namedGroups ?? [];
            foreach ([$this->names, $this->braced] as $names) {
                foreach (\count($named) < \count($names) ? array_intersect_key($named, $names) : array_intersect_key($names, $named) as $name => $_) {
                    foreach ($named[$name] as $number) {
                        $found[$name][$number] = true;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * What is wrong with "${name}" or "$name": PHP leaves it in the result
     * whatever the pattern, so one that names a group so is enough. The
     * number to write is told when all the groups named so have the same,
     * and PHP reads it.
     *
     * @param non-empty-array<int, true> $numbers those of the groups that bear the name
     *
     * @return array{string, string|null}
     */
    private static function named(string $raw, string $name, array $numbers, string $call): array
    {
        $number = array_key_first($numbers);

        return [
            \sprintf('Replacement text %s is not a group reference: %s reads group numbers only and leaves it in the result as written.', $raw, $call),
            1 === \count($numbers) && $number <= self::LAST_NUMBER ? \sprintf('Write ${%d}, the number of the group "%s".', $number, $name) : null,
        ];
    }

    /**
     * What is wrong with a reference past the last of the $count groups of
     * a pattern.
     *
     * @return array{string, string|null}
     */
    private static function undefined(string $raw, int $group, int $count, string $shown, string $call): array
    {
        $message = \sprintf(
            'Replacement reference %s names group %d, but %s has %s: %s substitutes an empty string.',
            $raw,
            $group,
            $shown,
            match ($count) {
                0 => 'no capturing group',
                1 => '1 capturing group',
                default => $count.' capturing groups',
            },
            $call,
        );

        // "$10" is group 10: group 1 followed by a "0" is written "${1}0".
        if ($group >= 10 && intdiv($group, 10) <= $count && !str_starts_with($raw, '${')) {
            return [$message, \sprintf('Two digits are read after "%1$s": write ${%2$d}%3$d for group %2$d followed by "%3$d".', $raw[0], intdiv($group, 10), $group % 10)];
        }

        return [$message, null];
    }
}
