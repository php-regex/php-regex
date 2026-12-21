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

namespace PHPRegex\LanguageServer\Protocol;

use PHPRegex\LanguageServer\Document\RegexOccurrence;
use PHPRegex\LanguageServer\Exception\InvalidParamsException;

/**
 * The positions and ranges a request's params hold, read as the protocol
 * writes them: a field left out, or null, names none, and the handler
 * answers with nothing; one that is there but is no position or range is
 * refused, naming the field, so that the client is told what it sent
 * wrong rather than what PHP said of it.
 *
 * @phpstan-import-type Position from RegexOccurrence
 * @phpstan-import-type Range from RegexOccurrence
 *
 * @internal
 */
final class Params
{
    /**
     * JSON-RPC's Invalid params.
     */
    public const INVALID_PARAMS = -32602;

    private const POSITION = 'a position, {"line": n, "character": n}';

    private const RANGE = 'a range, {"start": position, "end": position}';

    /**
     * The position the params hold under the key, null when they name none.
     *
     * @throws InvalidParamsException when the value is no position
     *
     * @return Position|null
     */
    public static function position(Message $message, string $key): ?array
    {
        return self::isNamed($message, [$key]) ? self::positionAt($message, [$key]) : null;
    }

    /**
     * The range the params hold under the key, null when they name none.
     *
     * @throws InvalidParamsException when the value is no range
     *
     * @return Range|null
     */
    public static function range(Message $message, string $key): ?array
    {
        return self::isNamed($message, [$key]) ? self::rangeAt($message, [$key]) : null;
    }

    /**
     * Checks the diagnostics of a code action's context, which the action
     * answers as the client sent them: none, or a list of objects, each
     * with a code that is an integer or a string and a range, when they
     * name them.
     *
     * @throws InvalidParamsException when the context, its diagnostics or one of them is malformed
     */
    public static function checkContext(Message $message): void
    {
        $context = $message->params['context'] ?? null;
        if (null === $context) {
            return;
        }
        if (!\is_array($context)) {
            throw InvalidParamsException::field('context', 'an object');
        }

        $diagnostics = $context['diagnostics'] ?? null;
        if (null === $diagnostics) {
            return;
        }
        if (!\is_array($diagnostics) || !array_is_list($diagnostics)) {
            throw InvalidParamsException::field('context.diagnostics', 'an array of diagnostics');
        }

        foreach ($diagnostics as $i => $diagnostic) {
            $field = \sprintf('context.diagnostics[%d]', $i);
            // JSON's {} decodes as an empty array, a list: only a list
            // holding values is an array where an object was expected.
            if (!\is_array($diagnostic) || ([] !== $diagnostic && array_is_list($diagnostic))) {
                throw InvalidParamsException::field($field, 'a diagnostic object');
            }

            $code = $diagnostic['code'] ?? null;
            if (null !== $code && !\is_int($code) && !\is_string($code)) {
                throw InvalidParamsException::field($field.'.code', 'an integer or a string');
            }

            $path = ['context', 'diagnostics', $i, 'range'];
            if (self::isNamed($message, $path)) {
                self::rangeAt($message, $path);
            }
        }
    }

    /**
     * Whether the params hold a value other than null at the path.
     *
     * @param list<int|string> $path
     */
    private static function isNamed(Message $message, array $path): bool
    {
        $value = $message->params;
        foreach ($path as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return null !== $value;
    }

    /**
     * @param list<int|string> $path
     *
     * @return Position
     */
    private static function positionAt(Message $message, array $path): array
    {
        $value = $message->params;
        foreach ($path as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        $field = self::field($path);
        if (!\is_array($value)) {
            throw InvalidParamsException::field($field, self::POSITION);
        }

        $line = $value['line'] ?? null;
        if (!\is_int($line) || $line < 0) {
            throw InvalidParamsException::field($field.'.line', 'a non-negative integer');
        }
        $character = $value['character'] ?? null;
        if (!\is_int($character) || $character < 0) {
            throw InvalidParamsException::field($field.'.character', 'a non-negative integer');
        }

        return ['line' => $line, 'character' => $character];
    }

    /**
     * @param list<int|string> $path
     *
     * @return Range
     */
    private static function rangeAt(Message $message, array $path): array
    {
        if (!self::isObjectAt($message, $path)) {
            throw InvalidParamsException::field(self::field($path), self::RANGE);
        }

        return [
            'start' => self::positionAt($message, [...$path, 'start']),
            'end' => self::positionAt($message, [...$path, 'end']),
        ];
    }

    /**
     * Whether the value at the path is an array, the only thing asked of
     * a range before its positions are read.
     *
     * @param list<int|string> $path
     */
    private static function isObjectAt(Message $message, array $path): bool
    {
        $value = $message->params;
        foreach ($path as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return \is_array($value);
    }

    /**
     * The field a path names, as the protocol spells it: "range.start",
     * "context.diagnostics[1].range".
     *
     * @param list<int|string> $path
     */
    private static function field(array $path): string
    {
        $field = '';
        foreach ($path as $key) {
            $field .= \is_int($key) ? '['.$key.']' : ('' === $field ? '' : '.').$key;
        }

        return $field;
    }
}
