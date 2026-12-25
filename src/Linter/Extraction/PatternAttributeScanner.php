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

use PHPRegex\Parser\Attribute\RegexPattern;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Text\Ascii;

/**
 * Finds the functions and methods that declare a parameter with the
 * PHPRegex\Parser\Attribute\RegexPattern attribute, or with PhpStorm's
 * JetBrains\PhpStorm\Language('RegExp'), as pattern function specs
 * ("App\grep#0", "App\Support\Str::matches#1"): the extractors then read
 * their calls as if the project had configured them.
 *
 * Token based, so it needs no parser: the attribute is resolved through the
 * file's namespace and "use" imports; a closure, an arrow function and a
 * method of an anonymous class are passed over; a function marking several
 * parameters is read at each of them.
 *
 * @internal
 */
final class PatternAttributeScanner
{
    private const PHPSTORM_LANGUAGE = 'jetbrains\phpstorm\language';

    private const IDENTIFIER = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/';

    /**
     * The statements whose body may be written between ":" and an "end"
     * word, and those words.
     */
    private const BLOCK_STATEMENTS = [\T_IF, \T_FOR, \T_FOREACH, \T_WHILE, \T_SWITCH, \T_DECLARE];

    private const BLOCK_ENDS = [\T_ENDIF, \T_ENDFOR, \T_ENDFOREACH, \T_ENDWHILE, \T_ENDSWITCH, \T_ENDDECLARE];

    /**
     * What stands before a name that calls no function by it: a method, a
     * class, a declaration.
     */
    private const BEFORE_NO_CALL = [\T_FUNCTION, \T_NEW, \T_DOUBLE_COLON, \T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR];

    /**
     * Whether an attribute marks its parameter as a pattern: #[RegexPattern],
     * or PhpStorm's #[Language] given the string "RegExp". The strings are
     * read for the latter only, the names compared without case.
     *
     * @param string           $name      the attribute's fully qualified name, with or without its leading backslash
     * @param iterable<string> $arguments the strings passed to the attribute
     */
    public static function marks(string $name, iterable $arguments): bool
    {
        $name = Ascii::lower(ltrim($name, '\\'));
        if (Ascii::lower(RegexPattern::class) === $name) {
            return true;
        }

        if (self::PHPSTORM_LANGUAGE !== $name) {
            return false;
        }

        foreach ($arguments as $argument) {
            if ('regexp' === Ascii::lower($argument)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pattern function specs the files declare, each naming the
     * parameter it marks, "App\grep#1$expression", for a call that passes
     * the pattern by name.
     *
     * @param array<string> $files
     *
     * @return list<string>
     */
    public static function specs(array $files): array
    {
        $specs = [];
        foreach ($files as $file) {
            array_push($specs, ...array_merge(...self::marked($file)));
        }

        return array_values(array_unique($specs));
    }

    /**
     * The specs one file declares, those of no condition apart from those
     * of a condition: see markedIn().
     *
     * @return array{list<string>, list<string>}
     */
    public static function marked(string $file): array
    {
        return self::markedIn(self::read($file) ?? '');
    }

    /**
     * The specs a PHP source declares, first those of the functions and of
     * the classes PHP declares as it reads the file, then those written
     * under a condition or in the body of a function, which are declared
     * where the code goes there.
     *
     * @return array{list<string>, list<string>}
     */
    public static function markedIn(string $content): array
    {
        // The attribute is named RegexPattern, and PhpStorm's names its
        // language "RegExp": a text holding neither word, whatever its
        // imports (a group, a parent namespace), declares none, nor does one
        // without an attribute. A library's dictionary of function names may
        // say "regexp" a thousand times.
        if (!str_contains($content, '#[') || !str_contains(Ascii::lower($content), 'regexp')) {
            return [[], []];
        }

        return array_map(static fn (array $specs): array => array_values(array_unique($specs)), self::declarations($content)['specs']);
    }

    /**
     * The namespaced functions the files declare under one of the given
     * short names, marked or not ("App\grep"): an unqualified call in their
     * namespace reaches them before a global function of that name. One
     * declared where the code may not go, under a condition or in the body
     * of another function, is left out: the call may reach the global one.
     *
     * @param array<string> $files
     * @param array<string> $names short function names
     *
     * @return list<string>
     */
    public static function namespacedFunctions(array $files, array $names): array
    {
        $functions = [];
        foreach ($files as $file) {
            $content = self::read($file);
            if (null !== $content) {
                array_push($functions, ...self::namespacedFunctionsIn($content, $names));
            }
        }

        return array_values(array_unique($functions));
    }

    /**
     * The functions a file declares under one of the given short names, as
     * namespacedFunctions() reads it, in lower case, the global ones among
     * them.
     *
     * @param array<string> $names short function names
     *
     * @return list<string>
     */
    public static function functions(string $file, array $names): array
    {
        $content = self::read($file);

        return null === $content ? [] : array_map(Ascii::lower(...), self::functionsIn($content, $names));
    }

    /**
     * The namespaced functions a PHP source declares under one of the given
     * short names, as namespacedFunctions() reads a file.
     *
     * @param array<string> $names short function names
     *
     * @return list<string>
     */
    public static function namespacedFunctionsIn(string $content, array $names): array
    {
        if (!str_contains(Ascii::lower($content), 'namespace')) {
            return [];
        }

        return array_values(array_filter(self::functionsIn($content, $names), static fn (string $function): bool => str_contains($function, '\\')));
    }

    /**
     * What a file declares under the short names of others, marked or not:
     * see declaredIn().
     *
     * @param array<string> $names functions and classes, as DeclarationOrder names them
     *
     * @return array{names: array{list<string>, list<string>}, sure: list<string>}
     */
    public static function declared(string $file, array $names): array
    {
        return self::declaredIn([] === $names ? '' : self::read($file) ?? '', $names);
    }

    /**
     * What a PHP source declares under the short names of others, marked or
     * not, in lower case: the functions and the classes, interfaces, traits
     * and enumerations, as DeclarationOrder names them, those of no
     * condition apart from those of a condition, as markedIn() has it; and
     * the functions it is sure to declare, as namespacedFunctions() reads
     * them.
     *
     * @param array<string> $names functions and classes, as DeclarationOrder names them
     *
     * @return array{names: array{list<string>, list<string>}, sure: list<string>}
     */
    public static function declaredIn(string $content, array $names): array
    {
        $functions = [];
        $classes = [];
        foreach ($names as $name) {
            $short = substr($name, (int) strrpos('\\'.$name, '\\'));
            if (str_ends_with($short, '::')) {
                $classes[] = substr($short, 0, -2);
            } else {
                $functions[] = $short;
            }
        }

        $functions = self::declaring($content, $functions);
        $classes = self::declaring($content, $classes, '(?:class|interface|trait|enum)');
        if ([] === $functions && [] === $classes) {
            return ['names' => [[], []], 'sure' => []];
        }

        $wanted = $functions + array_fill_keys(array_map(static fn (string $class): string => $class.'::', array_keys($classes)), true);
        $declared = self::declarations($content);

        return [
            'names' => array_map(static fn (array $names): array => self::named($names, $wanted), $declared['names']),
            'sure' => array_map(Ascii::lower(...), self::named($declared['sure'], $functions)),
        ];
    }

    /**
     * The classes, the interfaces, the traits and the enumerations a file
     * declares, each by its whole name.
     *
     * @return list<string>
     */
    public static function classes(string $file): array
    {
        return self::declarations(self::read($file) ?? '')['classes'];
    }

    /**
     * The pattern function specs the content declares, each naming the
     * parameter it marks.
     *
     * @return list<string>
     */
    public static function scan(string $content): array
    {
        return array_merge(...self::declarations($content)['specs']);
    }

    /**
     * Matches a source that may declare one of the names: the keyword, then
     * the name, a "(" after that of a function, or a comment in place of
     * either. Only the tokens tell what follows a comment. The search does
     * not pass over it: a run of comments may hold the keyword again and
     * again, and what is left of the run would be read from each.
     *
     * @param string       $keyword what declares them, as a regex
     * @param list<string> $names   identifiers
     */
    public static function declares(string $keyword, array $names): string
    {
        return '~\\b'.$keyword.'(?:[\\s&]++(?:'.implode('|', $names).')'.('function' === $keyword ? '\\s*+[(/#]' : '(?![\\w\\x80-\\xff])').'|[\\s&]*+(?:/[/*]|#))~i';
    }

    /**
     * The functions a PHP source declares under one of the given short
     * names, in a namespace or not, each once.
     *
     * @param array<string> $names short function names
     *
     * @return list<string>
     */
    private static function functionsIn(string $content, array $names): array
    {
        $wanted = self::declaring($content, $names);

        return [] === $wanted ? [] : self::named(self::declarations($content)['sure'], $wanted);
    }

    /**
     * The names looked for in a source, in lower case; none when it cannot
     * declare any of them. A source is tokenized only when it may, which a
     * search tells far more cheaply.
     *
     * @param array<string> $names   short names
     * @param string        $keyword what declares them, as a regex
     *
     * @return array<string, true>
     */
    private static function declaring(string $content, array $names, string $keyword = 'function'): array
    {
        // Only identifiers name a function or a class, and none holds a
        // character a pattern reads apart: they go into the search as
        // written.
        $identifiers = array_filter($names, static fn (string $name): bool => 1 === LibraryPcre::match(self::IDENTIFIER, $name));
        $wanted = array_fill_keys(array_map(Ascii::lower(...), $identifiers), true);
        if ([] === $wanted) {
            return [];
        }

        return 1 === LibraryPcre::match(self::declares($keyword, array_keys($wanted)), $content) ? $wanted : [];
    }

    /**
     * The declarations of one of the short names, each once.
     *
     * @param list<string>        $declarations whole names
     * @param array<string, true> $wanted       short names in lower case, "text::" for a class
     *
     * @return list<string>
     */
    private static function named(array $declarations, array $wanted): array
    {
        return array_values(array_unique(array_filter($declarations, static fn (string $name): bool => isset($wanted[Ascii::lower(substr($name, (int) strrpos('\\'.$name, '\\')))]))));
    }

    /**
     * The file's text, or null when it cannot be read or would exhaust the
     * memory left to tokenize it: then it is not even read. The extraction
     * reports a linted file as unread; vendor/ is not linted.
     */
    private static function read(string $file): ?string
    {
        // One stat for the size; a file that cannot be opened reads as none.
        $size = @filesize($file);
        $content = false !== $size && MemoryBudget::allowsSize($size, MemoryBudget::TOKENIZE_FACTOR) ? @file_get_contents($file) : false;

        return \is_string($content) ? $content : null;
    }

    /**
     * The pattern function specs the content declares, and every function,
     * global or not (not a method), and class that has a name, marked or
     * not, in lower case ("app\grep", "app\text::"): each first out of any
     * block, then in one. Then the functions it is sure to declare, and the
     * classes, as written. PHP declares a function written out of any block
     * before it runs the file, and one under "if (!function_exists(...))" of
     * its own name unless it is there already, which counts where the file
     * calls no function of that name before; one in another block only
     * where the code goes there.
     *
     * @return array{specs: array{list<string>, list<string>}, names: array{list<string>, list<string>}, sure: list<string>, classes: list<string>}
     */
    private static function declarations(string $content): array
    {
        // As the extraction reads the source, a reserved word used as a
        // name among the names.
        $tokens = PhpTokens::significant($content);
        $boundaries = self::delimiterBoundaries($tokens);
        // Bound all parameter and attribute lookaheads together. Malformed
        // attributes can otherwise make helper walks revisit the same suffix.
        $workLeft = 32 * \count($tokens);
        $specs = [[], []];
        $names = [[], []];
        $sure = [];
        $named = [];
        $namespace = '';
        $uses = [];
        $depth = 0;
        /** @var list<array{string|null, bool, int}> $classes the class name (null when anonymous), whether a block declares it, and the depth of its body */
        $classes = [];
        $pendingClass = false;
        // The blocks open around the code of the namespace: those in braces,
        // but for the namespace's own, and those between ":" and "end".
        $namespaceBraces = 0;
        $colonBlocks = 0;
        /** @var string|null $unlessThere the function whose absence the block entered from the namespace's code checks */
        $unlessThere = null;
        /** @var array<string, true> $called the unqualified functions called so far, in lower case */
        $called = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is(\T_NAMESPACE) && 0 === $depth && isset($tokens[$i + 1]) && !$tokens[$i + 1]->is(\T_NS_SEPARATOR)) {
                $namespace = $tokens[$i + 1]->is([\T_STRING, \T_NAME_QUALIFIED]) ? $tokens[$i + 1]->text : '';
                $namespaceBraces = '{' === ($tokens['' === $namespace ? $i + 1 : $i + 2] ?? null)?->text ? 1 : 0;
                $uses = [];
            } elseif ($token->is(\T_USE) && [] === $classes && $depth <= 1 && isset($tokens[$i + 1]) && '(' !== $tokens[$i + 1]->text) {
                $i = self::readUse($tokens, $i + 1, $uses);
            } elseif ($token->is([\T_CLASS, \T_TRAIT, \T_ENUM, \T_INTERFACE])) {
                $anonymous = $i > 0 && $tokens[$i - 1]->is(\T_NEW);
                $name = !$anonymous && isset($tokens[$i + 1]) && $tokens[$i + 1]->is(\T_STRING) ? $tokens[$i + 1]->text : null;
                $pendingClass = [null === $name ? null : ltrim($namespace.'\\'.$name, '\\'), $depth - $namespaceBraces + $colonBlocks > 0];
                if (null !== $pendingClass[0]) {
                    $named[] = $pendingClass[0];
                    $names[$pendingClass[1] ? 1 : 0][] = Ascii::lower($pendingClass[0]).'::';
                }
            } elseif ('{' === $token->text || $token->is([\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
                if (false !== $pendingClass) {
                    $classes[] = [...$pendingClass, $depth];
                    $pendingClass = false;
                }
            } elseif ('}' === $token->text) {
                if ([] !== $classes && $classes[\count($classes) - 1][2] === $depth) {
                    array_pop($classes);
                }
                $depth--;
                if ($depth <= $namespaceBraces && 0 === $colonBlocks) {
                    $unlessThere = null;
                }
            } elseif ($token->is(self::BLOCK_STATEMENTS) && '(' === ($tokens[$i + 1] ?? null)?->text) {
                $opens = ($tokens[$boundaries[$i + 1] + 1] ?? null)?->text;
                if ($depth === $namespaceBraces && 0 === $colonBlocks) {
                    // The check counts for the block it opens, and "else if"
                    // runs where another condition fails.
                    $checks = $token->is(\T_IF) && \in_array($opens, ['{', ':'], true) && true !== ($tokens[$i - 1] ?? null)?->is(\T_ELSE);
                    $unlessThere = $checks ? self::functionCheckedAbsent($tokens, $i + 2, $namespace) : null;
                }
                if (':' === $opens) {
                    $colonBlocks++;
                }
            } elseif ($colonBlocks > 0 && $token->is([...self::BLOCK_ENDS, \T_ELSE, \T_ELSEIF])) {
                // What follows "else:" runs where the function is there.
                $unlessThere = null;
                if ($token->is(self::BLOCK_ENDS)) {
                    $colonBlocks--;
                }
            } elseif ($token->is(\T_FUNCTION)) {
                $next = $i + 1;
                if (isset($tokens[$next]) && '&' === $tokens[$next]->text) {
                    $next++;
                }
                // A method may be named with a reserved word: match, list.
                if (!isset($tokens[$next]) || 1 !== LibraryPcre::match(self::IDENTIFIER, $tokens[$next]->text)) {
                    continue; // a closure
                }

                $class = [] !== $classes ? $classes[\count($classes) - 1] : null;
                if (null !== $class && $class[2] === $depth) {
                    [$of, $nested] = $class;
                    $function = null === $of ? null : $of.'::'.$tokens[$next]->text;
                } else {
                    $blocks = $depth - $namespaceBraces + $colonBlocks;
                    $nested = $blocks > 0;
                    $function = ltrim($namespace.'\\'.$tokens[$next]->text, '\\');
                    $names[$nested ? 1 : 0][] = Ascii::lower($function);
                    if (0 === $blocks || (1 === $blocks && Ascii::lower($function) === $unlessThere && !isset($called[Ascii::lower($tokens[$next]->text)]))) {
                        $sure[] = $function;
                    }
                }

                foreach (self::markedParameters($tokens, $boundaries, $next + 1, $namespace, $uses, $workLeft) as [$position, $name]) {
                    if (null !== $function) {
                        $specs[$nested ? 1 : 0][] = $function.'#'.$position.(null !== $name ? '$'.$name : '');
                    }
                }
            } elseif ($token->is(\T_STRING) && '(' === ($tokens[$i + 1] ?? null)?->text && true !== ($tokens[$i - 1] ?? null)?->is(self::BEFORE_NO_CALL)) {
                $called[Ascii::lower($token->text)] = true;
            }
        }

        return ['specs' => $specs, 'names' => $names, 'sure' => $sure, 'classes' => $named];
    }

    /**
     * Reads "use A\B as C, D;" or "use A\{B, C as D};" into $uses (alias in
     * lower case => name); "use function" and "use const" are passed over.
     *
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $uses
     */
    private static function readUse(array $tokens, int $i, array &$uses): int
    {
        if (isset($tokens[$i]) && $tokens[$i]->is([\T_FUNCTION, \T_CONST])) {
            while (isset($tokens[$i]) && ';' !== $tokens[$i]->text) {
                $i++;
            }

            return $i;
        }

        $prefix = '';
        $name = null;
        $alias = null;
        $count = \count($tokens);
        for (; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($tokens[$i]->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                if (null !== $name && $tokens[$i - 1]->is(\T_AS)) {
                    $alias = $text;
                } else {
                    $name = ltrim($text, '\\');
                }
            } elseif (\in_array($text, [',', ';', '}'], true)) {
                if (null !== $name) {
                    $full = '' === $prefix ? $name : $prefix.'\\'.$name;
                    $uses[Ascii::lower($alias ?? substr($full, (int) strrpos('\\'.$full, '\\')))] = $full;
                }
                $name = null;
                $alias = null;
                if (';' === $text) {
                    return $i;
                }
            } elseif ('{' === $text) {
                $prefix = rtrim((string) $name, '\\');
                $name = null;
            }
        }

        return $i;
    }

    /**
     * The function, in lower case, whose absence a condition checks and
     * nothing else: "!function_exists('App\grep')", the name written out
     * or after __NAMESPACE__. Null for any other condition; it opens at $i.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function functionCheckedAbsent(array $tokens, int $i, string $namespace): ?string
    {
        if ('!' !== ($tokens[$i] ?? null)?->text || 'function_exists' !== Ascii::lower(ltrim($tokens[$i + 1]->text ?? '', '\\')) || '(' !== ($tokens[$i + 2] ?? null)?->text) {
            return null;
        }

        $i += 3;
        $name = '';
        if (true === ($tokens[$i] ?? null)?->is(\T_NS_C) && '.' === ($tokens[$i + 1] ?? null)?->text) {
            $name = $namespace;
            $i += 2;
        }

        if (!($tokens[$i] ?? null)?->is(\T_CONSTANT_ENCAPSED_STRING) || ')' !== ($tokens[$i + 1] ?? null)?->text || ')' !== ($tokens[$i + 2] ?? null)?->text) {
            return null;
        }

        return Ascii::lower(ltrim($name.PhpTokens::stringValue($tokens[$i]->text), '\\'));
    }

    /**
     * Match the delimiters once, including openers left unmatched by an
     * incomplete document. As in the tolerant parameter reader, either
     * closing delimiter ends the innermost group.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array<int, int>
     */
    private static function delimiterBoundaries(array $tokens): array
    {
        $boundaries = [];
        $open = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(\T_ATTRIBUTE) || \in_array($token->text, ['(', '['], true)) {
                $open[] = $i;
            } elseif (\in_array($token->text, [')', ']'], true) && [] !== $open) {
                $boundaries[array_pop($open)] = $i;
            }
        }
        $end = \count($tokens);
        foreach ($open as $i) {
            $boundaries[$i] = $end;
        }

        return $boundaries;
    }

    /**
     * The zero-based position of each parameter that carries the attribute,
     * and its name, reading the parameter list that opens at $i.
     *
     * @param list<\PhpToken>       $tokens
     * @param array<int, int>       $boundaries
     * @param array<string, string> $uses
     *
     * @return list<array{int, string|null}>
     */
    private static function markedParameters(array $tokens, array $boundaries, int $i, string $namespace, array $uses, int &$workLeft): array
    {
        if (!isset($tokens[$i]) || '(' !== $tokens[$i]->text) {
            return [];
        }

        /** @var array<int, array{int, string|null}> $marked */
        $marked = [];
        $index = 0;
        $nesting = 0;
        $inAttribute = 0;
        $count = \count($tokens);
        for ($i++; $i < $count && $workLeft > 0; $i++, $workLeft--) {
            $token = $tokens[$i];
            if ($token->is(\T_ATTRIBUTE)) {
                $inAttribute = $nesting + 1;
                $nesting++;
            } elseif (\in_array($token->text, ['(', '['], true)) {
                // Defaults and attribute arguments cannot mark parameters.
                // Jump even when unmatched, so another declaration cannot
                // make this walk revisit the rest of a malformed document.
                $i = $boundaries[$i];
            } elseif (\in_array($token->text, [')', ']'], true)) {
                if (0 === $nesting) {
                    return array_values($marked);
                }
                if ($inAttribute === $nesting) {
                    $inAttribute = 0;
                }
                $nesting--;
            } elseif (',' === $token->text && 0 === $nesting) {
                $index++;
            } elseif ($inAttribute === $nesting && $inAttribute > 0
                && $token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE])) {
                $name = Ascii::lower(self::resolve($token, $namespace, $uses));
                if (self::marks($name, self::stringArguments($tokens, $i + 1, $workLeft))) {
                    $marked[$index] ??= [$index, self::parameterName($tokens, $i + 1, $workLeft)];
                }
            }
        }

        return array_values($marked);
    }

    /**
     * The name of the parameter whose attribute is read at $i, inside its
     * "#[": the first variable at the parameter list's level.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function parameterName(array $tokens, int $i, int &$workLeft): ?string
    {
        $nesting = 1;
        for ($count = \count($tokens); $i < $count && $workLeft > 0; $i++, $workLeft--) {
            $token = $tokens[$i];
            if ($token->is(\T_ATTRIBUTE) || \in_array($token->text, ['(', '['], true)) {
                $nesting++;
            } elseif (\in_array($token->text, [')', ']'], true)) {
                if (0 === $nesting) {
                    return null;
                }
                $nesting--;
            } elseif (0 === $nesting && $token->is(\T_VARIABLE)) {
                return substr($token->text, 1);
            } elseif (0 === $nesting && ',' === $token->text) {
                return null;
            }
        }

        return null;
    }

    /**
     * The strings written in the argument list that opens at $i, if any,
     * read one at a time: #[Language('RegExp')] gives "RegExp".
     *
     * @param list<\PhpToken> $tokens
     *
     * @return \Generator<int, string>
     */
    private static function stringArguments(array $tokens, int $i, int &$workLeft): \Generator
    {
        if (!isset($tokens[$i]) || '(' !== $tokens[$i]->text) {
            return;
        }

        for ($i++; isset($tokens[$i]) && ')' !== $tokens[$i]->text && $workLeft > 0; $i++, $workLeft--) {
            if ($tokens[$i]->is(\T_CONSTANT_ENCAPSED_STRING)) {
                yield substr($tokens[$i]->text, 1, -1);
            }
        }
    }

    /**
     * @param array<string, string> $uses
     */
    private static function resolve(\PhpToken $name, string $namespace, array $uses): string
    {
        if ($name->is(\T_NAME_FULLY_QUALIFIED)) {
            return ltrim($name->text, '\\');
        }

        if ($name->is(\T_NAME_RELATIVE)) {
            return ltrim($namespace.'\\'.substr($name->text, \strlen('namespace\\')), '\\');
        }

        $first = Ascii::lower(explode('\\', $name->text, 2)[0]);
        if (isset($uses[$first])) {
            return $uses[$first].substr($name->text, \strlen($first));
        }

        return ltrim($namespace.'\\'.$name->text, '\\');
    }
}
