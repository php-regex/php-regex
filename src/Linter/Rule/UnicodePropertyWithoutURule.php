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

namespace PHPRegex\Linter\Rule;

use PHPRegex\Explain\Highlighter\TokenText;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Printer\PatternPrinter;

/**
 * Detects Unicode properties used without the /u flag.
 *
 * @internal
 */
final class UnicodePropertyWithoutURule extends AbstractLintRule
{
    public const ID = 'regex.lint.unicode.propertyWithoutU';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [UnicodePropNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof UnicodePropNode) {
            return [];
        }

        if ($context->pattern->unicodeMode) {
            return [];
        }

        // The property as the pattern spells it, on one line: "\P{L}", "\pL"
        // and "\p{^L}" each stay themselves, with the spaces PCRE2 skips
        // before the "^", which no node keeps. The printer undoes the "^"
        // the parser folds where the pattern does not hold the node.
        $start = $node->getStartPosition();
        $written = substr($context->pattern->source, $start, $node->getEndPosition() - $start);

        return [RuleViolation::at(
            self::ID,
            \sprintf('Without the /u flag, Unicode property "%s"', '' === $written ? $node->accept(PatternPrinter::asWritten()) : TokenText::line($written, false)),
            $node->startPosition,
            ' only covers the first 256 code points.',
            'Add the /u flag to match beyond the first 256 code points.',
            LintSeverity::Error,
            end: $node->getEndPosition(),
        )];
    }
}
