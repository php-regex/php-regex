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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Routing;

use Symfony\Component\Routing\CompiledRoute;
use Symfony\Component\Routing\Route;

/**
 * A route of the application that compiles to what it is given.
 */
final class CompiledAsRoute extends Route
{
    public function __construct(string $path, private readonly CompiledRoute $compiled)
    {
        parent::__construct($path);
    }

    #[\Override]
    public function compile(): CompiledRoute
    {
        return $this->compiled;
    }
}
