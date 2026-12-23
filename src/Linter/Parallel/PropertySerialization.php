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

namespace PHPRegex\Linter\Parallel;

/**
 * Serializes an object as the values of its properties, read back into
 * them one by one.
 *
 * unserialize() alone gives each object it reads back a table of its
 * properties beside the properties themselves, about four times their
 * memory for a value object of twenty properties. The workers of a lint
 * hand back thousands of them, which their parent reads back all at once:
 * read back this way, they take the memory they took where they were made.
 *
 * @internal
 */
trait PropertySerialization
{
    /**
     * @return array<string, scalar|object|array<array-key, scalar|object|array<array-key, scalar|object|null>|null>|null>
     */
    public function __serialize(): array
    {
        /** @var array<string, scalar|object|array<array-key, scalar|object|array<array-key, scalar|object|null>|null>|null> $properties a value object's properties hold values, lists of them, and lists of those */
        $properties = get_object_vars($this);

        return $properties;
    }

    /**
     * @param array<string, scalar|object|array<array-key, scalar|object|array<array-key, scalar|object|null>|null>|null> $data
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $name => $value) {
            $this->{$name} = $value;
        }
    }
}
