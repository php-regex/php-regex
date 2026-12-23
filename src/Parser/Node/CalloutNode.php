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

namespace PHPRegex\Parser\Node;

use PHPRegex\Parser\NodeVisitorInterface;

/**
 * Represents a callout in a regular expression.
 */
final class CalloutNode extends AbstractNode
{
    public function __construct(
        public readonly int|string|null $identifier,
        public readonly bool $isStringIdentifier,
        int $startPosition,
        int $endPosition,
        /**
         * The delimiter a string callout opens with, one of
         * ` ' " ^ % # $ {, which "}" closes; null for a number, for "(?C)"
         * and for a string built without source, spelled with '"'.
         */
        public readonly ?string $delimiter = null,
    ) {
        parent::__construct($startPosition, $endPosition);
    }

    public function accept(NodeVisitorInterface $visitor)
    {
        return $visitor->visitCallout($this);
    }
}
