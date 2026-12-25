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
 * @phpstan-type GroupReference array{group: int, name: string|null}
 *
 * @internal
 */
final class ReplacementReferences
{
    private function __construct() {}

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

        return self::among(self::of($replacement), $shown, $together, $call);
    }

    /**
     * The same for references read already, and patterns given as a report
     * shows them.
     *
     * @param array<string, GroupReference>            $references as of() reads them
     * @param list<array{string, GroupNumbering|null}> $patterns
     *
     * @return array<string, non-empty-list<array{string, string|null}>>
     */
    public static function among(array $references, array $patterns, bool $together, string $call): array
    {
        $mistakes = [];
        foreach ($references as $raw => ['group' => $group, 'name' => $name]) {
            if (null !== $name) {
                $found = self::named($raw, $name, $patterns, $call);
            } else {
                $found = [];
                foreach ($patterns as [$shown, $numbering]) {
                    if (null !== $numbering && $group > $numbering->maxGroupNumber) {
                        $found[] = self::undefined($raw, $group, $numbering->maxGroupNumber, $shown, $call);
                    } elseif ($together) {
                        // One of the patterns defines it.
                        continue 2;
                    }
                }
            }

            if ([] !== $found) {
                $mistakes[$raw] = $found;
            }
        }

        return $mistakes;
    }

    /**
     * The references of a replacement, each once, by the text it is written
     * as, in the order they are first written.
     *
     * @return array<string, GroupReference>
     */
    public static function of(string $replacement): array
    {
        $references = [];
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
                    $references[$match[0]] = ['group' => (int) (($match[1] ?? '').($match[2] ?? '')), 'name' => null];
                    $offset += \strlen($match[0]);

                    continue;
                }

                if ('$' === $char && 1 === LibraryPcre::match('/\G\$(?:\{([_A-Za-z\x80-\xFF][_A-Za-z0-9\x80-\xFF]*)\}|([_A-Za-z\x80-\xFF][_A-Za-z0-9\x80-\xFF]*))/', $replacement, $match, 0, $offset)) {
                    $references[$match[0]] = ['group' => 0, 'name' => ($match[1] ?? '').($match[2] ?? '')];
                }
            }

            $previous = $char;
            $offset++;
        }

        return $references;
    }

    /**
     * What is wrong with "${name}" or "$name": PHP leaves it in the result
     * whatever the pattern, so one that names a group so is enough. The
     * number to write is told when all the groups named so have the same.
     *
     * @param list<array{string, GroupNumbering|null}> $patterns
     *
     * @return list<array{string, string|null}>
     */
    private static function named(string $raw, string $name, array $patterns, string $call): array
    {
        $numbers = [];
        foreach ($patterns as [, $numbering]) {
            foreach ($numbering?->getNamedGroupNumbers($name) ?? [] as $number) {
                $numbers[$number] = $number;
            }
        }

        if ([] === $numbers) {
            return [];
        }

        return [[
            \sprintf('Replacement text %s is not a group reference: %s reads group numbers only and leaves it in the result as written.', $raw, $call),
            1 === \count($numbers) ? \sprintf('Write ${%d}, the number of the group "%s".', array_key_first($numbers), $name) : null,
        ]];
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
