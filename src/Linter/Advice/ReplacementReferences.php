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
 * @phpstan-type GroupReference array{raw: string, group: int|null, name: string|null}
 *
 * @internal
 */
final class ReplacementReferences
{
    private function __construct() {}

    /**
     * What is wrong with the references of a replacement, in the order they
     * are written, each once: a message, and the tip that goes with it. A
     * reference to a group the pattern does not have, "${name}", and
     * "$name" where a group of the pattern bears the name: any other text
     * after a "$" is meant.
     *
     * @param list<array{string, GroupNumbering|null}> $patterns the patterns the call may read, each with its groups;
     *                                                           null for one that cannot be read, which may define any
     * @param bool                                     $together whether the replacement varies with the pattern, which
     *                                                           one goes with which unknown: a reference is then wrong
     *                                                           only when no pattern defines its group
     * @param string                                   $call     the call as a report names it, "preg_replace()"
     *
     * @return list<array{string, string|null}>
     */
    public static function mistakes(string $replacement, array $patterns, bool $together, string $call): array
    {
        $mistakes = [];
        foreach (self::of($replacement) as $reference) {
            $found = [];
            foreach ($patterns as [$pattern, $numbering]) {
                $mistake = null === $numbering ? null : self::mistake($reference, $numbering, $pattern, $call);
                if (null !== $mistake) {
                    $found[$mistake[0]] = $mistake;
                } elseif ($together) {
                    // One of the patterns defines it.
                    continue 2;
                }
            }

            $mistakes += $found;
        }

        return array_values($mistakes);
    }

    /**
     * @param GroupReference $reference
     *
     * @return array{string, string|null}|null
     */
    private static function mistake(array $reference, GroupNumbering $numbering, string $pattern, string $call): ?array
    {
        $name = $reference['name'];
        if (null !== $name) {
            $numbers = $numbering->getNamedGroupNumbers($name);
            if ([] === $numbers && !str_starts_with($reference['raw'], '${')) {
                return null;
            }

            return [
                \sprintf('Replacement text %s is not a group reference: %s reads group numbers only and leaves it in the result as written.', $reference['raw'], $call),
                [] === $numbers
                    ? \sprintf('%s has no group named "%s" either; refer to a group by its number, as in ${1}.', RedosFinding::displayPattern($pattern), $name)
                    : \sprintf('Write ${%d}, the number of the group "%s".', $numbers[0], $name),
            ];
        }

        $group = (int) $reference['group'];
        $count = $numbering->maxGroupNumber;
        if ($group <= $count) {
            return null;
        }

        $message = \sprintf(
            'Replacement reference %s names group %d, but %s has %s: %s substitutes an empty string.',
            $reference['raw'],
            $group,
            RedosFinding::displayPattern($pattern),
            match ($count) {
                0 => 'no capturing group',
                1 => '1 capturing group',
                default => $count.' capturing groups',
            },
            $call,
        );

        // "$10" is group 10: group 1 followed by a "0" is written "${1}0".
        if ($group >= 10 && intdiv($group, 10) <= $count && !str_starts_with($reference['raw'], '${')) {
            return [$message, \sprintf('Two digits are read after "%1$s": write ${%2$d}%3$d for group %2$d followed by "%3$d".', $reference['raw'][0], intdiv($group, 10), $group % 10)];
        }

        return [$message, null];
    }

    /**
     * @return list<GroupReference> in the order they are written
     */
    private static function of(string $replacement): array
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
                    $references[] = ['raw' => $match[0], 'group' => (int) (($match[1] ?? '').($match[2] ?? '')), 'name' => null];
                    $offset += \strlen($match[0]);

                    continue;
                }

                if ('$' === $char && 1 === LibraryPcre::match('/\G\$(?:\{([_A-Za-z\x80-\xFF][_A-Za-z0-9\x80-\xFF]*)\}|([_A-Za-z\x80-\xFF][_A-Za-z0-9\x80-\xFF]*))/', $replacement, $match, 0, $offset)) {
                    $references[] = ['raw' => $match[0], 'group' => null, 'name' => ($match[1] ?? '').($match[2] ?? '')];
                }
            }

            $previous = $char;
            $offset++;
        }

        return $references;
    }
}
