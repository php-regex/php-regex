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
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use Rector\Rector\AbstractRector;
use Rector\RuleDoc\CodeSample\CodeSample;
use Rector\RuleDoc\RuleDefinition;

/**
 * PHP 8.0 keeps the order of the items a comparator ties; PHP 7.4 does
 * not, in a list of four or five items as in one of seventeen. Each usort()
 * of the twin calls StableSort::usort(), which ties them by their place, as
 * PHP 8 does.
 */
final class StableSortRector extends AbstractRector
{
    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Sort as PHP 8 does, keeping the order of the items a comparator ties', [
            new CodeSample('usort($types, $compare)', '\PHPRegex\Parser\StableSort::usort($types, $compare)'),
        ]);
    }

    public function getNodeTypes(): array
    {
        return [FuncCall::class];
    }

    /**
     * @param FuncCall $node
     */
    public function refactor(Node $node): ?Node
    {
        if (!$node->name instanceof Name) {
            return null;
        }

        $name = strtolower($node->name->toString());
        if (\in_array($name, ['uasort', 'uksort'], true)) {
            throw new \LogicException(\sprintf('%s() is left in the twin, which PHP 7.4 sorts without keeping the order of the items its comparator ties: StableSort has no port of it.', $name));
        }

        if ('usort' !== $name) {
            return null;
        }

        return new StaticCall(new FullyQualified('PHPRegex\\Parser\\StableSort'), new Identifier('usort'), $node->args);
    }
}
