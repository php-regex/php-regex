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

namespace PHPRegex\Linter\Extraction;

use PHPRegex\Parser\Text\Ascii;

/**
 * The namespace and imports in effect at a point in a PHP file.
 *
 * The tokenizer sees "Preg::match()" without knowing which class Preg is.
 * Tracking the current namespace and the use statements above the call turns
 * that into a fully qualified name, so a wrapper is recognised only where it
 * was actually imported and a project class of the same name is left alone.
 *
 * @internal
 */
final class NameResolutionContext
{
    private string $namespace = '';

    /**
     * @var array<string, string> lowercase alias => fully qualified class name
     */
    private array $classAliases = [];

    /**
     * @var array<string, string> lowercase alias => fully qualified function name
     */
    private array $functionAliases = [];

    /**
     * @var array<string, string> alias, case kept => fully qualified constant name
     */
    private array $constantAliases = [];

    /**
     * @var array<int, bool> the token of each "use" read so far => whether it uses a trait
     */
    private array $uses = [];

    /**
     * Notes whether the "use" at the index uses a trait, or imports a name.
     */
    public function noteUse(int $index, bool $usesATrait): bool
    {
        return $this->uses[$index] = $usesATrait;
    }

    /**
     * Whether the "use" at the index uses a trait; null for one not read.
     */
    public function usesATrait(int $index): ?bool
    {
        return $this->uses[$index] ?? null;
    }

    /**
     * Enter a namespace, dropping the imports of the previous block.
     */
    public function enterNamespace(string $namespace): void
    {
        $this->namespace = trim($namespace, '\\');
        $this->classAliases = [];
        $this->functionAliases = [];
        $this->constantAliases = [];
    }

    /**
     * The fully qualified name of a class, function or constant the
     * current namespace declares.
     */
    public function declaredName(string $name): string
    {
        return $this->qualify($name);
    }

    public function importClass(string $alias, string $target): void
    {
        $this->classAliases[Ascii::lower($alias)] = ltrim($target, '\\');
    }

    public function importFunction(string $alias, string $target): void
    {
        $this->functionAliases[Ascii::lower($alias)] = ltrim($target, '\\');
    }

    /**
     * "use const A\B as C": the alias of a constant keeps its case, as PHP
     * compares it.
     */
    public function importConstant(string $alias, string $target): void
    {
        $this->constantAliases[$alias] = ltrim($target, '\\');
    }

    /**
     * The fully qualified names a constant written at the call may be, in
     * the order PHP tries them: an unqualified name not imported is the
     * namespace's constant, then the global one.
     *
     * @return non-empty-list<string>
     */
    public function resolveConstant(string $written): array
    {
        // A fully qualified name too: resolveClass() drops its leading "\".
        if (str_contains($written, '\\')) {
            return [$this->resolveClass($written)];
        }

        if (isset($this->constantAliases[$written])) {
            return [$this->constantAliases[$written]];
        }

        return '' === $this->namespace ? [$written] : [$this->namespace.'\\'.$written, $written];
    }

    /**
     * The keyword a name is, true, false or null, whatever its case and
     * qualified or not: no namespace declares one. "namespace\true" is the
     * keyword out of any namespace only, and "use const App\FLAG as true"
     * gives the name, written as it is imported, to that constant. Null
     * for any other name.
     */
    public function keyword(string $written): ?string
    {
        $names = $this->resolveConstant($written);
        $lower = Ascii::lower($names[\count($names) - 1]);

        return \in_array($lower, ['true', 'false', 'null'], true) ? $lower : null;
    }

    /**
     * Fully qualify a class name as written at the call site.
     */
    public function resolveClass(string $written): string
    {
        if (str_starts_with($written, '\\')) {
            return ltrim($written, '\\');
        }

        $segments = explode('\\', $written);
        $first = Ascii::lower($segments[0]);

        if (isset($this->classAliases[$first])) {
            $segments[0] = $this->classAliases[$first];

            return implode('\\', $segments);
        }

        if ('namespace' === $first) {
            array_shift($segments);

            return $this->qualify(implode('\\', $segments));
        }

        return $this->qualify($written);
    }

    /**
     * Fully qualify a function name as written at the call site.
     *
     * An unqualified name is reported as-is, the global function PHP falls
     * back to; namespacedFunction() gives the one it looks up first.
     */
    public function resolveFunction(string $written): string
    {
        if (str_starts_with($written, '\\')) {
            return ltrim($written, '\\');
        }

        if (!str_contains($written, '\\')) {
            return $this->functionAliases[Ascii::lower($written)] ?? $written;
        }

        return $this->resolveClass($written);
    }

    /**
     * The function PHP calls first for an unqualified name: the current
     * namespace's, before the global one. Null when the name is qualified or
     * imported, or the code is in the global namespace.
     */
    public function namespacedFunction(string $written): ?string
    {
        if ('' === $this->namespace || str_contains($written, '\\') || isset($this->functionAliases[Ascii::lower($written)])) {
            return null;
        }

        return $this->namespace.'\\'.$written;
    }

    /**
     * The lowercase functions a call by the name may reach, in the order
     * PHP tries them: the namespace's own, then the global one.
     *
     * @return non-empty-list<string>
     */
    public function functionNames(string $written): array
    {
        $namespaced = $this->namespacedFunction($written);
        $resolved = Ascii::lower($this->resolveFunction($written));

        return null === $namespaced ? [$resolved] : [Ascii::lower($namespaced), $resolved];
    }

    private function qualify(string $name): string
    {
        if ('' === $this->namespace || '' === $name) {
            return $name;
        }

        return $this->namespace.'\\'.$name;
    }
}
