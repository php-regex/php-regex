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

namespace PHPRegex\Toolkit\Routing;

/**
 * A route as the conflict analysis reads it, whatever framework declared
 * it: its name, its path, the regexes its router compiled it into, and
 * the methods, schemes and host it takes. Symfony and Laravel both compile
 * a route with symfony/routing's compiler: each bridge copies what that
 * compiler gave into this shape.
 *
 * @internal
 */
final class RouteDefinition
{
    /**
     * @param string                     $name                the route's name, or what names it when it has none
     * @param string                     $path                the path as declared, with its leading slash
     * @param string                     $regex               the regex the router matches the path with
     * @param string                     $staticPrefix        the text every path of the route starts with
     * @param string|null                $lastRequirement     the requirement of the last variable of the path, as the compiler wrote it into the regex; null when the path has none
     * @param array{string, string}|null $endVariable         the name and the requirement of the variable the path ends on, null when it ends on text
     * @param bool                       $endVariableOptional whether the router may leave out the variable the path ends on: it has a default
     * @param string                     $host                the host as declared, empty when the route names none
     * @param string|null                $hostRegex           the regex the router matches the host with, null when it has none
     * @param array<string, string>      $requirements        the requirement of each variable, by its name
     * @param list<string>               $methods             the methods it takes, none for any
     * @param list<string>               $schemes             the schemes it takes, none for any
     * @param bool                       $hasCondition        whether a condition the analysis does not evaluate decides it too
     * @param bool                       $lookedUpByPath      whether the router looks it up by its path before it tries any route with a regex
     * @param string|null                $compileError        why the router could not compile it, null when it could
     */
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly string $regex = '',
        public readonly string $staticPrefix = '',
        public readonly ?string $lastRequirement = null,
        public readonly ?array $endVariable = null,
        public readonly bool $endVariableOptional = false,
        public readonly string $host = '',
        public readonly ?string $hostRegex = null,
        public readonly array $requirements = [],
        public readonly array $methods = [],
        public readonly array $schemes = [],
        public readonly bool $hasCondition = false,
        public readonly bool $lookedUpByPath = false,
        public readonly ?string $compileError = null,
    ) {}

    /**
     * A route its router could not compile: the analysis skips it.
     */
    public static function uncompiled(string $name, string $path, string $error): self
    {
        return new self($name, $path, compileError: $error);
    }
}
