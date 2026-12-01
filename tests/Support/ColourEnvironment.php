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

namespace PHPRegex\Tests\Support;

/**
 * The variables a terminal's colours are read from, cleared for a test and
 * given back as they were: a test that asserts colours runs alike whatever
 * NO_COLOR, COLORTERM, TERM or COLORFGBG the shell that runs the suite sets.
 */
trait ColourEnvironment
{
    /**
     * @var array<string, string|false> each variable as the test found it
     */
    private array $colourEnvironment = [];

    /**
     * Clears the four variables, then sets those given.
     *
     * @param array<string, string> $values
     */
    private function clearColourEnvironment(array $values = []): void
    {
        foreach (['NO_COLOR', 'COLORTERM', 'TERM', 'COLORFGBG'] as $name) {
            if (!\array_key_exists($name, $this->colourEnvironment)) {
                $this->colourEnvironment[$name] = getenv($name);
            }
            putenv($name);
        }

        foreach ($values as $name => $value) {
            putenv($name.'='.$value);
        }
    }

    private function restoreColourEnvironment(): void
    {
        foreach ($this->colourEnvironment as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }

        $this->colourEnvironment = [];
    }
}
