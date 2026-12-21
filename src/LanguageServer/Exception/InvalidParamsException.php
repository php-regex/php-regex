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

namespace PHPRegex\LanguageServer\Exception;

use PHPRegex\Parser\Exception\ExceptionInterface;

/**
 * A request whose params the protocol does not allow: its message names
 * the field, and is the one the client is answered with.
 *
 * @internal thrown by Params, answered Invalid params by the handlers
 */
final class InvalidParamsException extends \InvalidArgumentException implements ExceptionInterface
{
    public static function field(string $field, string $expected): self
    {
        return new self(\sprintf('Invalid params: "%s" must be %s.', $field, $expected));
    }
}
