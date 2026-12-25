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

use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Ascii;
use PHPRegex\Parser\Text\Path;

/**
 * The class constants, the enum cases and the global constants of the
 * project's files, read once before the patterns: what a call may name
 * through a class or a constant its own file does not declare,
 * `preg_match(Patterns::EMAIL, $s)`. The functions the files declare in a
 * namespace under the name of one of PHP are read with them: a call of
 * that namespace reaches them first.
 *
 * Each file contributes its classes, each with whether it is final, and
 * their constants whose value the file can prove on its own: a literal, a
 * number, a constant, a concatenation or an array of those, a ternary, a
 * match, "?:" or "??" over those. A value that holds a variable, a
 * property or an expression the file does not follow is left out. A class
 * declared in two files of one rank is ambiguous and gives nothing; of two
 * ranks, the first hides the other, as DeclarationOrder says.
 *
 * A global constant is one a "const" declares at the level of a
 * namespace, or a define() with a literal name standing alone at the top
 * level of its file: one declared in a branch, a loop or a function may
 * not be declared at all when a call runs, nor one declared after a
 * return of the file or an exit that always runs. It is read when one
 * declaration gives it in the first rank that has any, the constants
 * following the same order. A define() written in a namespace by its bare
 * name reaches a function of that name the namespace declares, in any
 * file, before PHP's: it declares its constant when no file does.
 *
 * A class takes the constants of the class it extends that it does not
 * declare: each file says which class each of its classes extends, false
 * for one an interface or a trait may give a constant, and which constants
 * it declares that are not to be read through another class, the private
 * ones and those whose value it does not prove. It says too which of its
 * classes ("app\text::") and of its constants it declares under a
 * condition alone, which the order reads apart.
 *
 * A contribution is a plain array holding ValueExpr trees, so that it
 * travels from a worker process; each literal knows the file, the line and
 * the column it is written at, where the pattern is reported.
 *
 * @phpstan-type Contribution array{classes: array<string, bool|null>, constants: array<string, array{ValueExpr, bool}>, globals?: array<string, ValueExpr|null>, functions?: list<string>, defines?: array<string, array<string, ValueExpr|null>>, parents?: array<string, string|false|null>, withheld?: array<string, bool>, guarded?: array<string, true>}
 *
 * @internal
 */
final class ProjectConstants
{
    /**
     * A text declaring a constant or a backed enum case: "const" followed
     * by a name, or "case" followed by a name and "=" (a switch's case
     * takes none).
     */
    private const DECLARES_CONSTANTS = '/\b(?:const\s+[A-Za-z_\x80-\xff]|case\s+[A-Za-z_\x80-\xff][\w\x80-\xff]*\s*=)/';

    /**
     * A text calling define(), or importing it under another name.
     */
    private const CALLS_DEFINE = '/\bdefine(?:\s*\(|\s+as\b)/i';

    /**
     * The keywords a function or a class body follows: a return written
     * in one ends that body, not the file.
     */
    private const DECLARES_BODY = [\T_FUNCTION => true, \T_CLASS => true, \T_INTERFACE => true, \T_ENUM => true, \T_TRAIT => true];

    /**
     * The keywords that open a block of the alternative syntax, "if
     * (...):", and those that close one, "endif".
     */
    private const ALTERNATIVE_BLOCKS = [
        \T_IF => true, \T_WHILE => true, \T_FOR => true, \T_FOREACH => true, \T_SWITCH => true, \T_DECLARE => true,
        \T_ENDIF => true, \T_ENDWHILE => true, \T_ENDFOR => true, \T_ENDFOREACH => true, \T_ENDSWITCH => true, \T_ENDDECLARE => true,
    ];

    /**
     * The tokens a scan acts on, the name of a call left out: the
     * keywords that declare, those of ALTERNATIVE_BLOCKS, and those that
     * may end the file.
     */
    private const READ = [
        \T_NAMESPACE => true, \T_USE => true, \T_CONST => true, \T_RETURN => true, \T_EXIT => true,
    ] + self::DECLARES_BODY + self::ALTERNATIVE_BLOCKS;

    /**
     * @param array<string, bool|null>              $classes    lowercase class => whether it is final; null when ambiguous
     * @param array<string, array{ValueExpr, bool}> $constants  "class::NAME" => the value and whether the constant is final
     * @param array<string, ValueExpr|null>         $globals    constant key => the value; null when it is declared twice,
     *                                                          out of the top level of its file, or with a value its
     *                                                          file does not prove
     * @param array<string, true>                   $functions  the lowercase functions the files declare in a namespace
     *                                                          under the name of a function of PHP the extraction reads
     * @param array<string, string|false|null>      $parents    lowercase class => the class it extends; null for none;
     *                                                          false when an interface or a trait may give it a constant
     * @param array<string, bool>                   $withheld   "class::NAME" => true for a private constant, false for
     *                                                          one whose value its file does not prove
     * @param array<string, true>                   $passedOver the constants of a namespace a bare name does not read, see
     *                                                          DeclarationOrder
     */
    private function __construct(
        private readonly array $classes,
        private readonly array $constants,
        private readonly array $globals = [],
        private readonly array $functions = [],
        private readonly array $parents = [],
        private readonly array $withheld = [],
        private readonly array $passedOver = [],
    ) {}

    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * The contribution of a file that declares nothing.
     *
     * @return Contribution
     */
    public static function nothing(): array
    {
        return ['classes' => [], 'constants' => []];
    }

    /**
     * The contribution of a file on the disk; one that cannot be read, or
     * is too large to tokenize in the memory left, contributes nothing.
     *
     * @return Contribution
     */
    public static function scanFile(string $file): array
    {
        $size = @filesize($file);
        $content = false !== $size && MemoryBudget::allowsSize($size, MemoryBudget::TOKENIZE_FACTOR) ? @file_get_contents($file) : false;

        return \is_string($content) ? self::scan($content, Path::fromHost($file)) : self::nothing();
    }

    /**
     * The contribution of a PHP source: its classes and the constants they
     * prove, its global constants and the functions of a namespace it
     * declares under the name of one of PHP, each literal placed in $file.
     * The constants of the define() calls that may reach a function of
     * their namespace are kept apart, under the name of that function.
     *
     * @return Contribution
     */
    public static function scan(string $content, string $file): array
    {
        // A text declaring none of these contributes nothing, and is not
        // tokenized.
        $constants = 1 === LibraryPcre::match(self::DECLARES_CONSTANTS, $content);
        $defines = 1 === LibraryPcre::match(self::CALLS_DEFINE, $content);
        $functions = 1 === LibraryPcre::match(self::declaresFunctions(), $content);
        if (!$constants && !$defines && !$functions) {
            return self::nothing();
        }

        if (!MemoryBudget::allows($content, MemoryBudget::TOKENIZE_FACTOR)) {
            return self::nothing();
        }

        // The classes, the interfaces, the enums and the traits are
        // visited: their members declare the constants and the cases, a
        // trait has no class to declare its own under. A "const" out of
        // them declares a global constant. The functions are visited only
        // when one may be named as one of PHP.
        $visited = [\T_CLASS => true, \T_INTERFACE => true, \T_ENUM => true, \T_TRAIT => true];
        if ($constants) {
            $visited[\T_CONST] = true;
        }

        if ($functions) {
            $visited[\T_FUNCTION] = true;
        }

        // Most tokens are none of those the scan acts on; a call is named
        // by a name.
        $read = self::READ;
        if ($defines) {
            $read += [\T_STRING => true, \T_NAME_FULLY_QUALIFIED => true];
        }

        $tokens = PhpTokens::of($content);
        $offsets = PhpTokens::offsets($tokens);
        $closers = PhpTokens::closers($tokens);
        $collector = new TokenValueCollector($tokens, $offsets, $closers, $content, [], false);
        $context = new NameResolutionContext();
        /** @var array<string, ValueExpr|null> $defined */
        $defined = [];
        /** @var array<string, array<string, ValueExpr|null>> $shadowable */
        $shadowable = [];
        /** @var array<string, bool> $guarded whether a condition stands before each declaration of the class, or of the constant */
        $guarded = [];
        // Where the block the token stands in ends, when it is no block
        // of a namespace: out of every such block is the top level.
        $nestedUntil = -1;
        $alternativeBlocks = 0;
        $namespaceBrace = -1;
        // Where the function or the class body the token stands in ends:
        // out of every one, a return ends the file.
        $bodyUntil = -1;
        // The constants declared before the file may have ended; null
        // while it runs to its last statement.
        $beforeTheEnd = null;
        for ($i = 0, $totalTokens = \count($tokens); $i < $totalTokens; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token)) {
                if ('{' === $token && $i > $nestedUntil && $i !== $namespaceBrace) {
                    $nestedUntil = $closers[$i] ?? $totalTokens;
                }

                continue;
            }

            $id = $token[0];
            if (!isset($read[$id])) {
                continue;
            }

            if (\T_NAMESPACE === $id) {
                $i = TokenNameResolver::readNamespace($tokens, $i, $totalTokens, $context);
                $namespaceBrace = '{' === $tokens[$i] ? $i : PhpTokens::nextSignificant($tokens, $i + 1, $totalTokens) ?? -1;

                continue;
            }

            if (\T_USE === $id) {
                // An import moves on past its statement; a trait use, or a
                // closure's, stays where it is and declares nothing here.
                $i = TokenNameResolver::readUse($tokens, $i, $totalTokens, $context);

                continue;
            }

            if (isset(self::DECLARES_BODY[$id]) && $i > $bodyUntil) {
                $bodyUntil = self::bodyEnd($tokens, $i, $closers) ?? $bodyUntil;
            }

            $nested = $i <= $nestedUntil || $alternativeBlocks > 0;
            if (isset($visited[$id])) {
                $collector->visit($i, $context);
                $name = \T_FUNCTION === $id || \T_CONST === $id ? null : PhpTokens::nextSignificant($tokens, $i + 1, $totalTokens);
                if (null !== $name && \is_array($tokens[$name]) && \T_STRING === $tokens[$name][0]) {
                    $class = Ascii::lower($context->declaredName($tokens[$name][1])).'::';
                    $guarded[$class] = $nested && ($guarded[$class] ?? true);
                }

                continue;
            }

            if (isset(self::ALTERNATIVE_BLOCKS[$id])) {
                $alternativeBlocks += $i > $nestedUntil ? self::alternativeBlock($tokens, $i, $closers) : 0;

                continue;
            }

            // A return of the file level, under a condition or not, and an
            // exit nothing guards: what the file declares after one is
            // declared only when it did not run. An exit a condition
            // guards stops the script, and nothing reads a constant then.
            if (\T_RETURN === $id || \T_EXIT === $id) {
                if (null === $beforeTheEnd && $i > $bodyUntil
                    && (\T_RETURN === $id || (!$nested && self::startsStatement($tokens, $i)))) {
                    $beforeTheEnd = $collector->values()->globalConstants();
                }

                continue;
            }

            // What is left is a name, read when the text calls define(),
            // or a keyword the scan does not visit in this text.
            // A function the file imports under the name is not PHP's,
            // and PHP's imported under another name is.
            if ((\T_STRING !== $id && \T_NAME_FULLY_QUALIFIED !== $id) || InFileValueResolver::DEFINING !== Ascii::lower($context->resolveFunction($token[1]))) {
                continue;
            }

            $name = self::definedName($tokens, $i, $closers);
            if (null === $name) {
                continue;
            }

            // "if (!defined('X')) define(...)" and "defined('X') ||
            // define(...)" stand in no block.
            $nested = $nested || !self::startsStatement($tokens, $i);
            $value = !$nested && null === $beforeTheEnd ? self::definedValue($tokens, $i, $closers, $collector, $context) : null;
            $key = ValueExpr::constantKey($name);
            $guarded[$key] = $nested && ($guarded[$key] ?? true);
            // Written by its bare name in a namespace, the call reaches
            // the function of the namespace first.
            $namespaced = $context->namespacedFunction($token[1]);
            if (null === $namespaced) {
                $defined[$key] = \array_key_exists($key, $defined) ? null : $value;
            } else {
                $function = Ascii::lower($namespaced);
                $shadowable[$function][$key] = \array_key_exists($key, $shadowable[$function] ?? []) ? null : $value;
            }
        }

        // A constant declared in a block a version guard keeps, a class
        // for the versions that have it say, is judged for those versions
        // wherever it is read: its literal carries the guards of its file,
        // which are read when a first value is kept.
        $guards = null;
        ['classes' => $classes, 'constants' => $declared, 'private' => $private, 'parents' => $parents] = $collector->values()->declarations();
        $kept = [];
        $withheld = array_fill_keys($private, true);
        foreach ($declared as $key => [$value, $final]) {
            if (self::proves($value)) {
                $guards ??= TokenGuards::regions($tokens, $offsets, $closers, $content);
                $kept[$key] = [$value->inFile($file, $content, $guards), $final];
            } else {
                // Declared all the same: a class that extends this one
                // does not take the name from further up.
                $withheld[$key] ??= false;
            }
        }

        // A "const" written after the file may have ended is declared
        // with a value the file does not prove.
        $constants = $collector->values()->globalConstants();
        if (null !== $beforeTheEnd) {
            foreach ($constants as $key => $_) {
                if (!\array_key_exists($key, $beforeTheEnd)) {
                    $constants[$key] = null;
                }
            }
        }

        // A constant "const" and define() both declare is declared twice.
        $globals = [];
        foreach ([$constants, $defined] as $declarations) {
            foreach ($declarations as $key => $value) {
                if (\array_key_exists($key, $globals) || null === $value || !self::proves($value)) {
                    $globals[$key] = null;

                    continue;
                }

                $guards ??= TokenGuards::regions($tokens, $offsets, $closers, $content);
                $globals[$key] = $value->inFile($file, $content, $guards);
            }
        }

        $named = [];
        foreach ($collector->values()->functions() as $function) {
            $separator = strrpos($function, '\\');
            if (false !== $separator && self::isFollowed(substr($function, $separator + 1))) {
                $named[] = $function;
            }

            // A function named define the file declares itself: its
            // calls declare no constant.
            unset($shadowable[$function]);
        }

        $defines = [];
        foreach ($shadowable as $function => $declarations) {
            foreach ($declarations as $key => $value) {
                if (null !== $value && self::proves($value)) {
                    $guards ??= TokenGuards::regions($tokens, $offsets, $closers, $content);
                    $value = $value->inFile($file, $content, $guards);
                } else {
                    $value = null;
                }

                $defines[$function][$key] = $value;
            }
        }

        $contribution = ['classes' => $classes, 'constants' => $kept];
        if ([] !== $globals) {
            $contribution['globals'] = $globals;
        }

        if ([] !== $named) {
            $contribution['functions'] = $named;
        }

        if ([] !== $defines) {
            $contribution['defines'] = $defines;
        }

        if ([] !== $parents) {
            $contribution['parents'] = $parents;
        }

        if ([] !== $withheld) {
            $contribution['withheld'] = $withheld;
        }

        // A constant "const" declares too stands under no condition.
        $guarded = array_diff_key(array_filter($guarded), $constants);
        if ([] !== $guarded) {
            $contribution['guarded'] = $guarded;
        }

        return $contribution;
    }

    /**
     * The constants of the project: the contributions of its files, of the
     * libraries and of the files nothing loads, a name two of them declare
     * read from the first, as DeclarationOrder says.
     *
     * @param list<Contribution> $project
     * @param list<Contribution> $libraries
     * @param list<Contribution> $notLoaded
     */
    public static function of(array $project, array $libraries = [], array $notLoaded = []): self
    {
        // A function of a namespace is reached by the calls of that
        // namespace, in the project and in its libraries alike; one of a
        // file nothing loads, by those of such files alone.
        $functions = self::functionsOf([...$project, ...$libraries]);
        $everywhere = self::guardedEverywhere($project);
        $ofProject = self::merge(self::guarded($project, $everywhere, false), $functions);
        $ofLibraries = self::merge($libraries, $functions);
        $guarded = self::merge(self::guarded($project, $everywhere, true), $functions);
        $loaded = $ofProject[2] + $ofLibraries[2] + $guarded[2];
        $loadedClasses = $ofProject[0] + $ofLibraries[0] + $guarded[0];
        $functionsThere = $functions + self::functionsOf($notLoaded);
        $declaredThere = array_merge([], ...array_map(static fn (array $contribution): array => self::globalsOf($contribution, $functionsThere), $notLoaded));
        $ofOthers = self::merge(array_map(static fn (array $contribution): array => self::fromItsFile($contribution, $functionsThere, $declaredThere, $loaded, $loadedClasses), $notLoaded), $functionsThere);

        [$classes, $constants, $globals, $parents, $withheld] = $ofProject;
        foreach ([$ofLibraries, $guarded, $ofOthers] as [$otherClasses, $otherConstants, $otherGlobals, $otherParents, $otherWithheld]) {
            $globals += $otherGlobals;

            // The constants grouped by their class once: a library tree
            // declares thousands of classes and of constants, and each class
            // takes its own group, not a pass over every constant.
            $byClass = [];
            foreach ($otherConstants as $key => $constant) {
                $byClass[substr($key, 0, (int) strrpos($key, '::'))][$key] = $constant;
            }

            $withheldByClass = [];
            foreach ($otherWithheld as $key => $private) {
                $withheldByClass[substr($key, 0, (int) strrpos($key, '::'))][$key] = $private;
            }

            foreach ($otherClasses as $class => $final) {
                if (\array_key_exists($class, $classes)) {
                    continue;
                }

                $classes[$class] = $final;
                $constants += $byClass[$class] ?? [];
                $withheld += $withheldByClass[$class] ?? [];
                if (\array_key_exists($class, $otherParents)) {
                    $parents[$class] = $otherParents[$class];
                }
            }
        }

        $last = array_keys(array_diff_key($ofOthers[2], $loaded));
        $passedOver = [] === $last ? [] : DeclarationOrder::passedOver($last, $loaded + DeclarationOrder::constantsOfPhp());

        return new self($classes, $constants, $globals, $functions, $parents, $withheld, $passedOver);
    }

    /**
     * Whether the project declares the class, once or more.
     */
    public function has(string $class): bool
    {
        return \array_key_exists($class, $this->classes);
    }

    /**
     * Whether the class is final; null when the project does not declare
     * it, or declares it twice.
     */
    public function isFinal(string $class): ?bool
    {
        return $this->classes[$class] ?? null;
    }

    /**
     * The value of a constant and whether it is final; null when the
     * project does not prove it, or declares its class twice.
     *
     * @return array{ValueExpr, bool}|null
     */
    public function constant(string $class, string $name): ?array
    {
        return null === ($this->classes[$class] ?? null) ? null : $this->constants[$class.'::'.$name] ?? null;
    }

    /**
     * Whether the class declares the constant, whatever its value: one
     * whose value its file does not prove included.
     */
    public function declares(string $class, string $name): bool
    {
        return isset($this->constants[$class.'::'.$name]) || isset($this->withheld[$class.'::'.$name]);
    }

    /**
     * Whether the constant is private to its class: PHP passes it on to
     * no class that extends it.
     */
    public function isPrivate(string $class, string $name): bool
    {
        return true === ($this->withheld[$class.'::'.$name] ?? false);
    }

    /**
     * The class the class extends; null for none; false when the project
     * does not say, or an interface or a trait may give it a constant.
     */
    public function parentOf(string $class): string|false|null
    {
        return \array_key_exists($class, $this->parents) ? $this->parents[$class] : false;
    }

    /**
     * Whether a project file declares a global constant under the key,
     * once or more, whatever its value.
     */
    public function declaresGlobal(string $key): bool
    {
        return \array_key_exists($key, $this->globals);
    }

    /**
     * The constants a name may read, in the order to look for them: as PHP
     * tries them, the one of the namespace first, unless it is passed over
     * for the global one.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    public function inOrder(array $keys): array
    {
        return isset($keys[1], $this->passedOver[$keys[0]]) ? [$keys[1]] : $keys;
    }

    /**
     * The value of a global constant; null when the project does not
     * prove it: declared twice, out of the top level of its file, or
     * with a value its file does not prove.
     */
    public function globalConstant(string $key): ?ValueExpr
    {
        return $this->globals[$key] ?? null;
    }

    /**
     * Whether a file declares, in a namespace, the function of that
     * lowercase name: one named as a function of PHP the extraction
     * reads, which a call of the namespace reaches before PHP's own.
     */
    public function declaresFunction(string $name): bool
    {
        return isset($this->functions[$name]);
    }

    /**
     * The contribution of a file nothing loads, its values reading what
     * they read in that file, whatever a call of the project would reach
     * under the same name: a global constant is the one PHP finds first,
     * the namespace's, its file's own among them. A value that reads a name
     * a loaded file declares too, a constant or a class, is not proven: PHP
     * keeps one of the two declarations.
     *
     * @param Contribution                  $contribution
     * @param array<string, true>           $functions     the lowercase functions the files declare in a namespace
     * @param array<string, ValueExpr|null> $declaredThere the global constants of the files nothing loads
     * @param array<string, ValueExpr|null> $loaded        those of the files loaded
     * @param array<string, bool|null>      $classes       the classes of the files loaded
     *
     * @return Contribution
     */
    private static function fromItsFile(array $contribution, array $functions, array $declaredThere, array $loaded, array $classes): array
    {
        $own = self::globalsOf($contribution, $functions);
        $ownClasses = $contribution['classes'];
        $read = static function (ValueExpr $name) use ($own, $ownClasses, $declaredThere, $loaded, $classes): ?ValueExpr {
            if (ValueExpr::CLASS_CONSTANT === $name->kind) {
                return null !== $name->class && \array_key_exists($name->class, $ownClasses) && \array_key_exists($name->class, $classes) ? null : $name;
            }

            foreach ($name->names as $key) {
                if (\array_key_exists($key, $own) && \array_key_exists($key, $loaded)) {
                    return null;
                }

                if (\array_key_exists($key, $declaredThere) || \array_key_exists($key, $loaded)) {
                    return ValueExpr::constant([$key], $name->written);
                }
            }

            return $name;
        };

        $reading = static fn (?ValueExpr $value): ?ValueExpr => $value?->withConstants($read);
        if (isset($contribution['globals'])) {
            $contribution['globals'] = array_map($reading, $contribution['globals']);
        }

        if (isset($contribution['defines'])) {
            $contribution['defines'] = array_map(static fn (array $defined): array => array_map($reading, $defined), $contribution['defines']);
        }

        foreach ($contribution['constants'] as $key => [$value, $final]) {
            $value = $reading($value);
            if (null === $value) {
                unset($contribution['constants'][$key]);
                $contribution['withheld'][$key] ??= false;
            } else {
                $contribution['constants'][$key] = [$value, $final];
            }
        }

        return $contribution;
    }

    /**
     * The classes and the constants no contribution declares but under a
     * condition. One that another declares under none is declared twice:
     * the first of the two that runs is the one PHP keeps, and nothing says
     * which that is.
     *
     * @param list<Contribution> $contributions
     *
     * @return array<string, true>
     */
    private static function guardedEverywhere(array $contributions): array
    {
        $guarded = array_merge([], ...array_map(static fn (array $contribution): array => $contribution['guarded'] ?? [], $contributions));
        foreach ([] === $guarded ? [] : $contributions as $contribution) {
            $declared = ($contribution['globals'] ?? []) + array_merge([], ...array_values($contribution['defines'] ?? []));
            foreach ($contribution['classes'] as $class => $_) {
                $declared[$class.'::'] = null;
            }

            $guarded = array_diff_key($guarded, array_diff_key($declared, $contribution['guarded'] ?? []));
        }

        return $guarded;
    }

    /**
     * What the contributions declare of the names given, those guarded
     * everywhere, or all the rest: the classes, with what these declare,
     * and the global constants.
     *
     * @param list<Contribution>  $contributions
     * @param array<string, true> $everywhere
     *
     * @return list<Contribution>
     */
    private static function guarded(array $contributions, array $everywhere, bool $underACondition): array
    {
        $kept = [];
        foreach ($contributions as $contribution) {
            $guarded = array_intersect_key($contribution['guarded'] ?? [], $everywhere);
            if ([] === $guarded) {
                if (!$underACondition) {
                    $kept[] = $contribution;
                }

                continue;
            }

            $ofClass = static fn (string $class): bool => $underACondition === isset($guarded[$class.'::']);
            $named = static fn (string $key): bool => $underACondition === isset($guarded[false === ($class = strstr($key, '::', true)) ? $key : $class.'::']);
            $contribution['classes'] = array_filter($contribution['classes'], $ofClass, \ARRAY_FILTER_USE_KEY);
            $contribution['parents'] = array_filter($contribution['parents'] ?? [], $ofClass, \ARRAY_FILTER_USE_KEY);
            $contribution['constants'] = array_filter($contribution['constants'], $named, \ARRAY_FILTER_USE_KEY);
            $contribution['withheld'] = array_filter($contribution['withheld'] ?? [], $named, \ARRAY_FILTER_USE_KEY);
            $contribution['globals'] = array_filter($contribution['globals'] ?? [], $named, \ARRAY_FILTER_USE_KEY);
            $contribution['defines'] = array_map(static fn (array $defined): array => array_filter($defined, $named, \ARRAY_FILTER_USE_KEY), $contribution['defines'] ?? []);
            $kept[] = $contribution;
        }

        return $kept;
    }

    /**
     * The functions the contributions declare in a namespace under the
     * name of one of PHP, in lower case.
     *
     * @param list<Contribution> $contributions
     *
     * @return array<string, true>
     */
    private static function functionsOf(array $contributions): array
    {
        $functions = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution['functions'] ?? [] as $function) {
                $functions[$function] = true;
            }
        }

        return $functions;
    }

    /**
     * Whether a file proves the value on its own, whatever the names it
     * reads: a name of another file is resolved when the value is.
     */
    private static function proves(ValueExpr $value): bool
    {
        if (\in_array($value->kind, [ValueExpr::LITERAL, ValueExpr::NON_STRING, ValueExpr::CLASS_CONSTANT, ValueExpr::CONSTANT], true)) {
            return true;
        }

        if (!\in_array($value->kind, [ValueExpr::CONCAT, ValueExpr::ARRAY, ValueExpr::SET, ValueExpr::FALLBACK], true)) {
            return false;
        }

        foreach (self::children($value) as $child) {
            if (!self::proves($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The operands of a concatenation, the two sides of a fallback, the
     * arms of a ternary or of a match, or the keys and the values of an
     * array.
     *
     * @return list<ValueExpr>
     */
    private static function children(ValueExpr $value): array
    {
        $children = [...$value->parts, ...$value->alternatives];
        foreach ($value->items as [$key, $item]) {
            if (null !== $key) {
                $children[] = $key;
            }

            $children[] = $item;
        }

        return $children;
    }

    /**
     * The classes, the constants and the global constants of several
     * contributions as one: a class two of them declare is ambiguous, and
     * so is a global constant. A define() that may reach a function of
     * its namespace declares its constant when no file declares that
     * function.
     *
     * @param list<Contribution>  $contributions
     * @param array<string, true> $functions     the lowercase functions the files declare in a namespace
     *
     * @return array{array<string, bool|null>, array<string, array{ValueExpr, bool}>, array<string, ValueExpr|null>, array<string, string|false|null>, array<string, bool>}
     */
    private static function merge(array $contributions, array $functions): array
    {
        $classes = [];
        $constants = [];
        $globals = [];
        $parents = [];
        $withheld = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution['classes'] as $class => $final) {
                $classes[$class] = \array_key_exists($class, $classes) ? null : $final;
            }

            // A class declared twice is ambiguous: what it extends is
            // never asked.
            $constants += $contribution['constants'];
            $parents += $contribution['parents'] ?? [];
            $withheld += $contribution['withheld'] ?? [];
            foreach (self::globalsOf($contribution, $functions) as $key => $value) {
                $globals[$key] = \array_key_exists($key, $globals) ? null : $value;
            }
        }

        return [$classes, $constants, $globals, $parents, $withheld];
    }

    /**
     * The global constants of one contribution, those its define() calls
     * declare among them when no file declares the function they may reach.
     *
     * @param Contribution        $contribution
     * @param array<string, true> $functions    the lowercase functions the files declare in a namespace
     *
     * @return array<string, ValueExpr|null>
     */
    private static function globalsOf(array $contribution, array $functions): array
    {
        $globals = $contribution['globals'] ?? [];
        foreach ($contribution['defines'] ?? [] as $function => $defined) {
            if (isset($functions[$function])) {
                continue;
            }

            foreach ($defined as $key => $value) {
                $globals[$key] = \array_key_exists($key, $globals) ? null : $value;
            }
        }

        return $globals;
    }

    /**
     * Matches a text declaring a function under the name of one of PHP
     * the extraction reads a call of: one that calls a closure and lets
     * it go, that takes its arguments by value, or that declares a
     * constant.
     */
    private static function declaresFunctions(): string
    {
        static $pattern = null;

        return $pattern ??= PatternAttributeScanner::declares('function', [...array_keys(InFileValueResolver::CALLING + InFileValueResolver::BY_VALUE), InFileValueResolver::DEFINING]);
    }

    /**
     * Whether the extraction reads a call of the function of PHP of that
     * lowercase name.
     */
    private static function isFollowed(string $name): bool
    {
        return isset(InFileValueResolver::CALLING[$name]) || isset(InFileValueResolver::BY_VALUE[$name]) || InFileValueResolver::DEFINING === $name;
    }

    /**
     * What the token at $index, one of ALTERNATIVE_BLOCKS, does to the
     * blocks of the alternative syntax it stands in: 1 when it opens one,
     * "if (...):", -1 when it closes one, "endif", 0 for a keyword whose
     * body is no such block.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     */
    private static function alternativeBlock(array $tokens, int $index, array $closers): int
    {
        $token = $tokens[$index];
        $id = \is_array($token) ? $token[0] : null;
        if (\in_array($id, [\T_ENDIF, \T_ENDWHILE, \T_ENDFOR, \T_ENDFOREACH, \T_ENDSWITCH, \T_ENDDECLARE], true)) {
            return -1;
        }

        $count = \count($tokens);
        $open = PhpTokens::nextSignificant($tokens, $index + 1, $count);
        $close = null !== $open && '(' === $tokens[$open] ? $closers[$open] ?? null : null;
        $after = null === $close ? null : PhpTokens::nextSignificant($tokens, $close + 1, $count);

        return null !== $after && ':' === $tokens[$after] ? 1 : 0;
    }

    /**
     * Where the body the keyword at $index declares ends: the brace
     * closing the body of a function, a method, a closure, a class, an
     * interface, an enum or a trait. Null when no body follows it: an
     * abstract method.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     */
    private static function bodyEnd(array $tokens, int $index, array $closers): ?int
    {
        // The name, the parameters, what a class extends, a return type:
        // the first brace after them opens the body.
        for ($i = $index + 1, $count = \count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            if ('{' === $token) {
                return $closers[$i] ?? $count;
            }

            if (\in_array($token, [';', ')', ']', '}'], true)) {
                return null;
            }

            if (PhpTokens::opensNesting($token)) {
                $i = $closers[$i] ?? $count;
            }
        }

        return null;
    }

    /**
     * Whether the token at $index starts a statement: it follows one, or
     * opens the file, a block or a namespace.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private static function startsStatement(array $tokens, int $index): bool
    {
        $before = PhpTokens::previousSignificant($tokens, $index - 1);
        $token = null === $before ? null : $tokens[$before];

        return null === $token || \in_array($token, [';', '{', '}'], true) || (\is_array($token) && \T_OPEN_TAG === $token[0]);
    }

    /**
     * The name the call at $index, one that reaches define(), gives its
     * constant, when a string literal gives it: define('NAME', ...),
     * \define("NAME", ...). Null for a method, a declaration or an
     * instantiation of that name, and for a name the file does not spell.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     */
    private static function definedName(array $tokens, int $index, array $closers): ?string
    {
        $count = \count($tokens);
        $open = PhpTokens::nextSignificant($tokens, $index + 1, $count);
        $before = PhpTokens::previousSignificant($tokens, $index - 1);
        $beforeToken = null === $before ? null : $tokens[$before];
        if (null === $open || '(' !== $tokens[$open] || !isset($closers[$open])
            || (null !== $beforeToken && (PhpTokens::isObjectOrStaticOperator($beforeToken) || (\is_array($beforeToken) && \in_array($beforeToken[0], [\T_FUNCTION, \T_NEW], true))))) {
            return null;
        }

        // "function &define()" declares a function; "$a & define(...)" calls PHP's.
        if (\is_array($beforeToken) && \in_array($beforeToken[0], [\T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true)) {
            $declares = PhpTokens::previousSignificant($tokens, $before - 1);
            if (null !== $declares && \is_array($tokens[$declares]) && \T_FUNCTION === $tokens[$declares][0]) {
                return null;
            }
        }

        $first = PhpTokens::nextSignificant($tokens, $open + 1, $closers[$open]);
        $firstToken = null === $first ? null : $tokens[$first];
        $comma = null === $first ? null : PhpTokens::nextSignificant($tokens, $first + 1, $closers[$open]);
        if (!\is_array($firstToken) || \T_CONSTANT_ENCAPSED_STRING !== $firstToken[0] || null === $comma || ',' !== $tokens[$comma]) {
            return null;
        }

        $constant = PhpTokens::stringValue($firstToken[1]);

        return '' === $constant || str_starts_with($constant, '\\') ? null : $constant;
    }

    /**
     * The value a call to define() at $index gives its constant, when
     * the call stands alone as a statement, one that follows another or
     * opens the file or a namespace, and passes its value as its second
     * and last argument. Null for a call a condition guards, "if
     * (!defined('X')) define(...)" or "defined('X') || define(...)", and
     * for a value a spread or a name passes.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @param array<int, int>                            $closers
     */
    private static function definedValue(array $tokens, int $index, array $closers, TokenValueCollector $collector, NameResolutionContext $context): ?ValueExpr
    {
        $count = \count($tokens);
        $before = PhpTokens::previousSignificant($tokens, $index - 1);
        $beforeToken = null === $before ? null : $tokens[$before];
        if (null !== $beforeToken && !\in_array($beforeToken, [';', '{', '}'], true) && !(\is_array($beforeToken) && \T_OPEN_TAG === $beforeToken[0])) {
            return null;
        }

        // definedName() found the parentheses and the comma after the name.
        $open = PhpTokens::nextSignificant($tokens, $index + 1, $count) ?? $index;
        $close = $closers[$open] ?? $open;
        $after = PhpTokens::nextSignificant($tokens, $close + 1, $count);
        if (null !== $after && ';' !== $tokens[$after] && !(\is_array($tokens[$after]) && \T_CLOSE_TAG === $tokens[$after][0])) {
            return null;
        }

        $comma = null;
        for ($i = $open + 1; $i < $close; $i++) {
            if (',' === $tokens[$i]) {
                // A second comma that ends the list is no third argument.
                if (null !== $comma) {
                    return null === PhpTokens::nextSignificant($tokens, $i + 1, $close) ? $collector->expression($comma + 1, $i, $context) : null;
                }

                $comma = $i;
            } elseif (PhpTokens::opensNesting($tokens[$i])) {
                $i = $closers[$i] ?? $close;
            }
        }

        $value = null === $comma ? null : PhpTokens::nextSignificant($tokens, $comma + 1, $close);
        $valueToken = null === $value ? null : $tokens[$value];
        $named = null === $value ? null : PhpTokens::nextSignificant($tokens, $value + 1, $close);
        if (null === $comma || null === $value || (\is_array($valueToken) && \T_ELLIPSIS === $valueToken[0])
            || (null !== $named && ':' === $tokens[$named] && null !== PhpTokens::identifier($valueToken ?? ''))) {
            return null;
        }

        return $collector->expression($comma + 1, $close, $context);
    }
}
