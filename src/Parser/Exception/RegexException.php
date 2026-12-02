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

namespace PHPRegex\Parser\Exception;

use PHPRegex\Parser\ErrorCode;

/**
 * Base exception for all regex-related errors.
 */
class RegexException extends \Exception implements ExceptionInterface
{
    /**
     * @internal the library throws its exceptions; catch them, read them
     */
    public function __construct(
        string $message,
        public readonly ErrorCode $errorCode,
        public readonly ?int $offset = null,
        public readonly ?string $caretSnippet = null,
        ?\Throwable $previous = null,
        /**
         * The pattern the caret snippet is drawn from, as written; null
         * when the exception was built without one.
         */
        public readonly ?string $pattern = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
