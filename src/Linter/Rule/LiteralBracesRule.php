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

use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Linter\Rule\Support\QuestionBudget;
use PHPRegex\Parser\DelimitedPattern;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;

/**
 * Detects two counts in braces that are no quantifier, "\d{1-3}": without a
 * comma between them PCRE reads the braces as text, and repeats nothing.
 *
 * Read only right after a class, a type, a dot, a property or a group: after
 * a letter, "a{1-3}", the braces may well be the text.
 *
 * @internal
 */
final class LiteralBracesRule extends AbstractLintRule
{
    public const ID = 'regex.lint.quantifier.literalBraces';

    /**
     * The largest count PCRE reads in a quantifier.
     */
    private const MOST_COPIES = 65535;

    /**
     * The patterns PCRE may still be asked to compile.
     */
    private readonly QuestionBudget $compilations;

    public function __construct()
    {
        $this->compilations = new QuestionBudget();
    }

    public function begin(LintContext $context): void
    {
        $this->compilations->reset();
    }

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [SequenceNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        // A tree made without a text to read has no source.
        if (!$node instanceof SequenceNode || '' === $context->pattern->source) {
            return [];
        }

        $issues = [];
        foreach ($node->children as $index => $brace) {
            $repeated = $node->children[$index - 1] ?? null;
            if (!$brace instanceof LiteralNode || '{' !== $brace->value || !self::mayBeRepeated($repeated)) {
                continue;
            }

            // An escaped "\{" starts on its backslash.
            $start = $brace->getStartPosition();
            if (1 !== LibraryPcre::match('/\G\{(\d{1,5})(?:-|\.\.?|;)(\d{1,5})\}/', $context->pattern->source, $braces, 0, $start) || (int) $braces[1] > (int) $braces[2]) {
                continue;
            }

            // A quantifier PCRE refuses there was never meant as one.
            $quantifier = \sprintf('{%s,%s}', $braces[1], (int) $braces[2] > self::MOST_COPIES ? '' : $braces[2]);
            if (!$this->compiles(substr_replace($context->pattern->source, $quantifier, $start, \strlen($braces[0])), $context)) {
                continue;
            }

            $issues[] = RuleViolation::at(
                self::ID,
                \sprintf('Braces "%s"', $braces[0]),
                $start,
                ' are no quantifier: PCRE reads them as text.',
                \sprintf('Write "%s" to repeat, or "\%s" to match the text.', $quantifier, $braces[0]),
                end: $start + \strlen($braces[0]),
            );
        }

        return $issues;
    }

    /**
     * Whether PCRE compiles the pattern with a quantifier written in it: it
     * writes each copy of a group out, and bounds the length of a pattern,
     * and of a lookbehind, which reads a repeat from 10.43 only.
     */
    private function compiles(string $source, LintContext $context): bool
    {
        if (!$context->target->supports(PcreFeature::VariableLengthLookbehind)) {
            foreach ($context->parents() as $parent) {
                if ($parent instanceof GroupNode && \in_array($parent->type, [GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)) {
                    return false;
                }
            }
        }

        return $this->compilations->allows()
            && null === (new PcreEngine())->compile((string) new DelimitedPattern($source, $context->pattern->flags, $context->pattern->delimiter));
    }

    private static function mayBeRepeated(?NodeInterface $node): bool
    {
        return $node instanceof CharClassNode || $node instanceof CharTypeNode || $node instanceof DotNode || $node instanceof UnicodePropNode
            || ($node instanceof GroupNode && !NodePredicates::canBeEmpty($node));
    }
}
