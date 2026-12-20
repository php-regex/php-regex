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

namespace PHPRegex\Explain;

use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\BackrefNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ConditionalNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DefineNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * Generates a Mermaid.js flowchart to visualize the regex structure.
 *
 * @extends AbstractNodeVisitor<string>
 */
final class MermaidRenderer extends AbstractNodeVisitor
{
    private int $nodeCounter = 0;

    /**
     * @var array<string>
     */
    private array $lines = [];

    #[\Override]
    public function visitRegex(RegexNode $node): string
    {
        $this->nodeCounter = 0;
        $this->lines = [];
        $this->lines[] = 'graph TD;';

        $nodeId = $this->nextNodeId();
        $flags = $node->flags ?: 'none';
        $this->lines[] = \sprintf('    %s["Regex: %s"]', $nodeId, $this->escape($flags));

        $childId = $node->pattern->accept($this);
        $this->lines[] = \sprintf('    %s --> %s', $nodeId, $childId);

        return implode("\n", $this->lines);
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s{"Alternation"}', $nodeId);

        foreach ($node->alternatives as $child) {
            $childId = $child->accept($this);
            $this->lines[] = \sprintf('    %s --> %s', $nodeId, $childId);
        }

        return $nodeId;
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Sequence"]', $nodeId);

        foreach ($node->children as $child) {
            $childId = $child->accept($this);
            $this->lines[] = \sprintf('    %s --> %s', $nodeId, $childId);
        }

        return $nodeId;
    }

    #[\Override]
    public function visitGroup(GroupNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $label = \sprintf('Group: %s', $node->type->value);
        $name = $node->name ? ' ('.$node->name.')' : '';
        $this->lines[] = \sprintf('    %s("%s%s")', $nodeId, $this->escape($label), $this->escape($name));

        $childId = $node->child->accept($this);
        $this->lines[] = \sprintf('    %s --> %s', $nodeId, $childId);

        return $nodeId;
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $label = \sprintf('Quantifier: %s', $node->quantifier);
        $this->lines[] = \sprintf('    %s["%s"]', $nodeId, $this->escape($label));

        $childId = $node->node->accept($this);
        $this->lines[] = \sprintf('    %s --> %s', $nodeId, $childId);

        return $nodeId;
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $value = '' === $node->value ? '(empty)' : $node->value;
        $this->lines[] = \sprintf('    %s["Literal: %s"]', $nodeId, $this->escape($value));

        return $nodeId;
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["CharType: \\%s"]', $nodeId, $this->escape($node->value));

        return $nodeId;
    }

    #[\Override]
    public function visitDot(DotNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Dot: any char"]', $nodeId);

        return $nodeId;
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s(("Anchor: %s"))', $nodeId, $this->escape($node->value));

        return $nodeId;
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Assertion: %s"]', $nodeId, $this->escape($node->value));

        return $nodeId;
    }

    #[\Override]
    public function visitKeep(KeepNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Keep: \\K"]', $nodeId);

        return $nodeId;
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["ExtendedCharClass"]', $nodeId);
        $this->lines[] = \sprintf('    %s --> %s', $nodeId, $node->expression->accept($this));

        return $nodeId;
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["%s"]', $nodeId, $node->operator->value);
        foreach (array_filter([$node->left, $node->right]) as $operand) {
            $this->lines[] = \sprintf('    %s --> %s', $nodeId, $operand->accept($this));
        }

        return $nodeId;
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $label = 'CharClass'.($node->isNegated ? ' [NOT]' : '');
        $this->lines[] = \sprintf('    %s["%s"]', $nodeId, $label);

        $parts = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        foreach ($parts as $child) {
            $childId = $child->accept($this);
            $this->lines[] = \sprintf('    %s --> %s', $nodeId, $childId);
        }

        return $nodeId;
    }

    #[\Override]
    public function visitRange(RangeNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Range"]', $nodeId);

        $startId = $node->start->accept($this);
        $endId = $node->end->accept($this);
        $this->lines[] = \sprintf('    %s -->|from| %s', $nodeId, $startId);
        $this->lines[] = \sprintf('    %s -->|to| %s', $nodeId, $endId);

        return $nodeId;
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Backref: %s"]', $nodeId, $this->escape($node->ref));

        return $nodeId;
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $label = $node->type->label().': '.$node->originalRepresentation;
        $this->lines[] = \sprintf('    %s["%s"]', $nodeId, $this->escape($label));

        return $nodeId;
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["ControlChar: \\c%s"]', $nodeId, $this->escape($node->char));

        return $nodeId;
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): string
    {
        $nodeId = $this->nextNodeId();
        // What the script run holds is written in the label, as the railroad
        // and the ASCII tree draw it.
        $this->lines[] = \sprintf('    %s["ScriptRun: %s"]', $nodeId, $this->escape($node->script));

        return $nodeId;
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $label = $node->operator.' '.$node->version;
        $this->lines[] = \sprintf('    %s["VersionCondition: %s"]', $nodeId, $this->escape($label));

        return $nodeId;
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["UnicodeProp: %s"]', $nodeId, $this->escape($node->prop));

        return $nodeId;
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["PosixClass: %s"]', $nodeId, $this->escape($node->class));

        return $nodeId;
    }

    #[\Override]
    public function visitComment(CommentNode $node): string
    {
        $nodeId = $this->nextNodeId();
        // Cut at 20 bytes on a character boundary: a lone lead byte would
        // leave the label invalid UTF-8, which the escape gives back empty.
        $comment = mb_strcut($node->comment, 0, 20, 'UTF-8');
        $this->lines[] = \sprintf('    %s["Comment: %s"]', $nodeId, $this->escape($comment));

        return $nodeId;
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s{{"Conditional"}}', $nodeId);

        $condId = $node->condition->accept($this);
        $this->lines[] = \sprintf('    %s -->|condition| %s', $nodeId, $condId);

        $yesId = $node->yes->accept($this);
        $this->lines[] = \sprintf('    %s -->|yes| %s', $nodeId, $yesId);

        $noId = $node->no->accept($this);
        $this->lines[] = \sprintf('    %s -->|no| %s', $nodeId, $noId);

        return $nodeId;
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Subroutine: %s"]', $nodeId, $this->escape($node->reference));

        return $nodeId;
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): string
    {
        $nodeId = $this->nextNodeId();

        $this->lines[] = \sprintf('    %s["PcreVerb: %s"]', $nodeId, $this->escape($node->verb));

        return $nodeId;
    }

    #[\Override]
    public function visitDefine(DefineNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["DEFINE Block"]', $nodeId);

        $contentId = $node->content->accept($this);
        $this->lines[] = \sprintf('    %s --> %s', $nodeId, $contentId);

        return $nodeId;
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): string
    {
        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["LimitMatch: %d"]', $nodeId, $node->limit);

        return $nodeId;
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): string
    {
        if (null === $node->identifier) {
            $label = '(?C)';
        } else {
            $label = match (true) {
                \is_int($node->identifier) => '(?C'.$node->identifier.')',
                $node->isStringIdentifier => '(?C"'.$node->identifier.'")',
                default => '(?C'.$node->identifier.')',
            };
        }

        $nodeId = $this->nextNodeId();
        $this->lines[] = \sprintf('    %s["Callout: %s"]', $nodeId, $this->escape($label));

        return $nodeId;
    }

    private function nextNodeId(): string
    {
        return 'node'.($this->nodeCounter++);
    }

    /**
     * The label text, shown inertly: a byte of invalid UTF-8 is drawn as
     * U+FFFD; a control byte, a line break or a character that moves or
     * hides text is spelled as an escape, as the HTML explanation spells
     * it; "#" and "%" are written as entity codes, since Mermaid drops a
     * "%%" comment even inside a quoted label and reads "#name;" as an
     * entity.
     */
    private function escape(string $value): string
    {
        $value = htmlspecialchars_decode(htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'), \ENT_QUOTES);
        $value = strtr(DisplayEscaper::escapeToken($value), ['#' => '#35;', '%' => '#37;']);

        return htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
