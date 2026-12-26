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

/**
 * The texts a function gives preg_quote() as they are, its parameters and
 * the items of the request, and what else it names: whatever else is done
 * with a text may say what it holds, and is not read. The code of a file
 * out of any function is read as one more, with no parameter.
 *
 * @internal
 */
final class FunctionTexts
{
    /**
     * What tells every parameter: it may read or write a variable it does
     * not name.
     */
    private const TELLING = [
        '$' => true,
        '${' => true,
        'eval' => true,
        'extract' => true,
        'parse_str' => true,
        'compact' => true,
        'func_get_arg' => true,
        'func_get_args' => true,
        'get_defined_vars' => true,
        'include' => true,
        'include_once' => true,
        'require' => true,
        'require_once' => true,
    ];

    /**
     * @var array<int, array<string, true>> offset of a text => the names that tell it
     */
    private array $quoted = [];

    /**
     * @var array<string, true>
     */
    private array $named = [];

    /**
     * Whether something tells every parameter.
     */
    private bool $tellsParameters = false;

    /**
     * @param int                 $end        the token the function ends at
     * @param array<string, true> $parameters those that can hold any text
     */
    public function __construct(public readonly int $end, public readonly array $parameters = []) {}

    /**
     * Notes a text given to preg_quote().
     *
     * @param array<string, true> $names what names it, "$_GET" and "$_GET[q]" for an item of the request
     */
    public function quote(int $offset, array $names): void
    {
        $this->quoted[$offset] = $names;
    }

    /**
     * Notes a variable, or an item of the request, the function names. One
     * under a key the code does not write, "$_GET[]", may be any other.
     */
    public function name(string $name): void
    {
        $this->named[$name] = true;
        $array = strstr($name, '[', true);
        if (false !== $array) {
            $this->named[$name === $array.'[]' ? $array : $array.'[]'] = true;
        }
    }

    /**
     * Notes what any other token tells.
     */
    public function read(string $written): void
    {
        if (isset(self::TELLING[Ascii::lower(ltrim($written, '\\'))])) {
            $this->tellsParameters = true;
        } else {
            $this->named += self::variablesOf($written);
        }
    }

    /**
     * Notes what a token before the function tells, of its comment, its
     * attributes and its modifiers: only the file calls a private method.
     * The path of a route names a parameter in braces, "/blog/{slug}": what
     * it holds has no "/", or is checked.
     */
    public function readBefore(string $written): void
    {
        if ('private' === Ascii::lower($written)) {
            $this->tellsParameters = true;
        }

        $this->named += self::variablesOf($written);
        if (str_contains($written, '{') && LibraryPcre::matchAll('/\{!?+([\w\x80-\xff]++)/', $written, $found)) {
            foreach ($found[1] as $name) {
                $this->named['$'.$name] = true;
            }
        }
    }

    /**
     * The texts nothing tells.
     *
     * @return array<int, true> by their offset
     */
    public function free(): array
    {
        $free = [];
        $told = $this->tellsParameters ? $this->named + $this->parameters : $this->named;
        foreach ($this->quoted as $offset => $names) {
            if ([] === array_intersect_key($names, $told)) {
                $free[$offset] = true;
            }
        }

        return $free;
    }

    /**
     * The variables a comment or a string names, but the one a "@param"
     * gives a string type and no value: from one tag to the next, a quote or
     * a "::" writes one.
     *
     * @return array<string, true>
     */
    private static function variablesOf(string $text): array
    {
        if (!str_contains($text, '$')) {
            return [];
        }

        $variables = [];
        foreach (LibraryPcre::split('/@(?<![{\w]@)(?=[a-z\\\\])/i', $text) ?: [] as $tag => $block) {
            LibraryPcre::matchAll('/\$[\w\x80-\xff]++/', $block, $found);
            $isAnyString = $tag > 0 && 1 === LibraryPcre::match('/^param\h++(?:\??string|string\|null|null\|string)\h++\$/i', $block)
                && false === strpbrk($block, '\'"`') && !str_contains($block, '::');
            $variables += array_fill_keys(\array_slice($found[0], (int) $isAnyString), true);
        }

        return $variables;
    }
}
