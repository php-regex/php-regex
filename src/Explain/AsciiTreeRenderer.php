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
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\KeepNode;
use PHPRegex\Parser\Node\LimitMatchNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PcreVerbNode;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\Printer\DisplayEscaper;

/**
 * Renders an ASCII tree diagram of the regex AST.
 *
 * @extends AbstractNodeVisitor<string>
 */
final class AsciiTreeRenderer extends AbstractNodeVisitor
{
    /**
     * @var array<string>
     */
    private array $lines = [];

    /**
     * @var array<bool>
     */
    private array $branchStack = [];

    private RenderingBudget $budget;

    /**
     * The flags in force where the walk stands, which U reads a
     * quantifier's greed by.
     */
    private MatchSettings $settings;

    public function __construct()
    {
        $this->budget = new RenderingBudget();
        $this->settings = new MatchSettings();
    }

    #[\Override]
    public function visitRegex(RegexNode $node): string
    {
        $this->budget = new RenderingBudget();
        $this->lines = [];
        $this->branchStack = [];
        $this->settings = MatchSettings::of($node);

        $label = 'Regex';
        if ('' !== $node->flags) {
            $label .= ' (flags: '.$node->flags.')';
        }

        $this->addLine($label);
        $this->visitChildren([$node->pattern]);

        return implode("\n", $this->lines);
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): string
    {
        $this->addLine('Alternation');
        $this->visitChildren($node->alternatives);

        return '';
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): string
    {
        $this->addLine('Sequence');
        $this->visitChildren($node->children);

        return '';
    }

    #[\Override]
    public function visitGroup(GroupNode $node): string
    {
        $label = 'Group ('.$this->describeGroupType($node).')';
        if (GroupType::Named === $node->type && null !== $node->name) {
            $label .= ' name="'.$node->name.'"';
        }
        if (GroupType::InlineFlags === $node->type && null !== $node->flags && '' !== $node->flags) {
            $label .= ' flags="'.$node->flags.'"';
        }

        $this->addLine($label);
        // A bare "(?U)" holds to the end of the group around it, the flags
        // of "(?U:...)" to its own end.
        if (InlineSetting::is($node)) {
            $this->settings = $this->settings->with($node->flags ?? '');
            $this->visitChildren([$node->child]);

            return '';
        }

        $this->inScope([$node->child], GroupType::InlineFlags === $node->type ? $node->flags : null);

        return '';
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): string
    {
        // "U" swaps greed: "a+" takes as few as it may, "a+?" as many.
        $type = match ($node->type) {
            QuantifierType::Possessive => $node->type,
            default => $this->settings->ungreedy ? (QuantifierType::Lazy === $node->type ? QuantifierType::Greedy : QuantifierType::Lazy) : $node->type,
        };
        $label = 'Quantifier ('.$node->quantifier.', '.$type->value.')';
        $this->addLine($label);
        $this->visitChildren([$node->node]);

        return '';
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): string
    {
        $value = DisplayEscaper::escapeText($node->value);
        $this->addLine("Literal ('".$value."')");

        return '';
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): string
    {
        $this->addLine('CharLiteral ('.$node->originalRepresentation.')');

        return '';
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): string
    {
        $this->addLine('CharType (\\'.$node->value.')');

        return '';
    }

    #[\Override]
    public function visitDot(DotNode $node): string
    {
        $this->addLine('Dot (.)');

        return '';
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): string
    {
        $this->addLine('Anchor ('.$node->value.')');

        return '';
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): string
    {
        $this->addLine('Assertion (\\'.$node->value.')');

        return '';
    }

    #[\Override]
    public function visitKeep(KeepNode $node): string
    {
        $this->addLine('Keep (\\K)');

        return '';
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): string
    {
        $label = $node->isNegated ? 'CharClass (negated)' : 'CharClass';
        $this->addLine($label);
        $this->visitChildren([$node->expression]);

        return '';
    }

    #[\Override]
    public function visitRange(RangeNode $node): string
    {
        $this->addLine('Range');
        $this->visitChildren([$node->start, $node->end]);

        return '';
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): string
    {
        $ref = $node->ref;
        $display = str_starts_with($ref, '\\') ? $ref : '\\'.$ref;
        $this->addLine('Backref ('.$display.')');

        return '';
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): string
    {
        $this->addLine('ExtendedCharClass');
        $this->visitChildren([$node->expression]);

        return '';
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): string
    {
        $this->addLine('ClassSetOperation ('.$node->operator->value.')');
        $this->visitChildren(array_values(array_filter([$node->left, $node->right])));

        return '';
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): string
    {
        $this->addLine('ControlChar (\\c'.$node->char.')');

        return '';
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): string
    {
        $this->addLine('ScriptRun ('.$node->script.')');

        return '';
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): string
    {
        $this->addLine('VersionCondition ('.$node->operator.' '.$node->version.')');

        return '';
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): string
    {
        $inner = $node->hasBraces ? trim($node->prop, '{}') : $node->prop;
        $display = '{'.$inner.'}';
        $this->addLine('UnicodeProperty (\\p'.$display.')');

        return '';
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): string
    {
        $this->addLine('PosixClass ([:'.$node->class.':])');

        return '';
    }

    #[\Override]
    public function visitComment(CommentNode $node): string
    {
        $this->addLine('Comment');

        return '';
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): string
    {
        $this->addLine('Conditional');
        $this->inScope([$node->condition, $node->yes, $node->no]);

        return '';
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): string
    {
        $this->addLine('Subroutine ('.$node->reference.')');

        return '';
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): string
    {
        // A verb's name is pattern text: a control in it is spelled out.
        $this->addLine('PCREVerb (*'.DisplayEscaper::escapeText($node->verb).')');

        return '';
    }

    #[\Override]
    public function visitDefine(DefineNode $node): string
    {
        $this->addLine('Define');
        $this->inScope([$node->content]);

        return '';
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): string
    {
        $this->addLine('LimitMatch (*LIMIT_MATCH='.$node->limit.')');

        return '';
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): string
    {
        if (null === $node->identifier) {
            $label = 'Callout (?C)';
        } elseif ($node->isStringIdentifier) {
            $label = 'Callout (?C="'.DisplayEscaper::escapeText((string) $node->identifier).'")';
        } else {
            $label = 'Callout (?C'.$node->identifier.')';
        }

        $this->addLine($label);

        return '';
    }

    /**
     * @param array<NodeInterface> $children
     */
    private function visitChildren(array $children): void
    {
        $total = \count($children);
        foreach ($children as $index => $child) {
            $this->branchStack[] = $index === $total - 1;
            $child->accept($this);
            array_pop($this->branchStack);
        }
    }

    /**
     * What a group holds, under the flags it sets: they hold to its end, as
     * does a bare inline setting inside it.
     *
     * @param array<NodeInterface> $children
     */
    private function inScope(array $children, ?string $flags = null): void
    {
        $settings = $this->settings;
        if (null !== $flags) {
            $this->settings = $settings->with($flags);
        }

        try {
            $this->visitChildren($children);
        } finally {
            $this->settings = $settings;
        }
    }

    private function addLine(string $label): void
    {
        $depth = \count($this->branchStack);
        $this->budget->reserve(4 * $depth + \strlen($label) + ([] === $this->lines ? 0 : 1));
        $prefix = '';
        for ($i = 0; $i < $depth - 1; $i++) {
            $prefix .= $this->branchStack[$i] ? '    ' : '|   ';
        }

        if ($depth > 0) {
            $prefix .= $this->branchStack[$depth - 1] ? '\\-- ' : '|-- ';
        }

        $this->lines[] = $prefix.$label;
    }

    private function describeGroupType(GroupNode $node): string
    {
        return match ($node->type) {
            GroupType::Capturing => 'capturing',
            GroupType::NonCapturing => 'non-capturing',
            GroupType::Named => 'named',
            GroupType::LookaheadPositive => 'positive lookahead',
            GroupType::LookaheadNegative => 'negative lookahead',
            GroupType::LookbehindPositive => 'positive lookbehind',
            GroupType::LookbehindNegative => 'negative lookbehind',
            GroupType::InlineFlags => 'inline flags',
            GroupType::Atomic => 'atomic',
            GroupType::BranchReset => 'branch reset',
            GroupType::ScanSubstring => 'scan of groups '.implode(', ', $node->scannedGroups),
        };
    }
}
