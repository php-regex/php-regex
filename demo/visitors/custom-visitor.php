<?php

declare(strict_types=1);

use PHPRegex\Parser\AbstractTraversingVisitor;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Toolkit\Regex;

/**
 * Example: Walk the AST with a custom visitor
 *
 * This example demonstrates:
 * - Extending AbstractTraversingVisitor: traversal of the children is free
 * - Overriding one visit method to observe the nodes you care about
 * - Calling the parent method to keep descending below a node that has children
 * - Driving the walk with RegexNode::accept()
 */

require_once __DIR__ . '/../../vendor/autoload.php';

$pattern = '/^(?:https?:\/\/)?[a-z0-9.-]+\/?\d*$/';

/**
 * Counts the literal characters and the quantifiers of a pattern.
 */
final class NodeCounter extends AbstractTraversingVisitor
{
    public int $literals = 0;
    public int $quantifiers = 0;

    // A literal is a leaf: one node per character, those of a class included.
    public function visitLiteral(LiteralNode $node): void
    {
        $this->literals++;
    }

    // A quantifier holds what it repeats: without the parent call the walk
    // would stop here, and "s?" inside "(?:https?:\/\/)?" would go uncounted.
    public function visitQuantifier(QuantifierNode $node): void
    {
        $this->quantifiers++;

        parent::visitQuantifier($node);
    }
}

echo "=== Custom Visitor ===\n";
echo "Pattern: {$pattern}\n\n";

$counter = new NodeCounter();
Regex::create()->parse($pattern)->accept($counter);

echo "✓ Literal characters: {$counter->literals}\n";
echo "✓ Quantifiers:        {$counter->quantifiers}\n";

echo "\nThe traversing base visits every child; override only the node types\n";
echo "you need, and call the parent method where the node has children of its\n";
echo "own: an override that does not call it skips the subtree.\n";
