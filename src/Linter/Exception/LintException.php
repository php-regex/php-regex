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

namespace PHPRegex\Linter\Exception;

use PHPRegex\Parser\Exception\ExceptionInterface;

/**
 * The linter could not do what it was asked: a formatter it does not know,
 * a worker that failed, a report it cannot write out.
 *
 * @internal thrown by the lint commands' own services; catch ExceptionInterface
 */
final class LintException extends \RuntimeException implements ExceptionInterface
{
    /**
     * @param string|null $lintedFile the file or directory the failure stopped on, as the run names it; null when it names none
     * @param bool        $fatalError whether a worker died of a fatal error of PHP, which the message gives in PHP's words
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $lintedFile = null,
        public readonly bool $fatalError = false,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
