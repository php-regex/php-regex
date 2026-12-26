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

namespace PHPRegex\Build\Rector;

use PhpParser\Node;
use PhpParser\Node\Arg;
use Rector\Rector\AbstractRector;
use Rector\RuleDoc\CodeSample\CodeSample;
use Rector\RuleDoc\RuleDefinition;

/**
 * Stops the build on a named argument the downgrade leaves: it writes the
 * arguments of a call it can resolve in order, and keeps the names of one
 * it cannot, a closure or a callable held in a variable, which PHP 7.4
 * does not parse.
 */
final class NamedArgumentLeftRector extends AbstractRector
{
    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Refuse a named argument the downgrade leaves', [
            new CodeSample('$callback(subject: $subject)', '$callback(subject: $subject)'),
        ]);
    }

    public function getNodeTypes(): array
    {
        return [Arg::class];
    }

    /**
     * @param Arg $node
     */
    public function refactor(Node $node): ?Node
    {
        if (null === $node->name) {
            return null;
        }

        throw new \LogicException(\sprintf('The named argument "%s:" is left in the twin, which PHP 7.4 does not parse: pass the arguments in order in src/Parser.', $node->name->toString()));
    }
}
