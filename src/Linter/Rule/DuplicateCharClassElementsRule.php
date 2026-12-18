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

use PHPRegex\Linter\Rule\Support\CharClassSets;
use PHPRegex\Linter\Rule\Support\SourceQuote;
use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\NodeInterface;

/**
 * Detects character-class elements whose matches are fully covered by the
 * other elements of the same class.
 *
 * @internal
 */
final class DuplicateCharClassElementsRule extends AbstractLintRule
{
    public const ID = 'regex.lint.charclass.duplicateChars';

    public function getRuleIds(): array
    {
        return [self::ID];
    }

    public function getNodeTypes(): array
    {
        return [CharClassNode::class];
    }

    public function check(NodeInterface $node, LintContext $context): array
    {
        if (!$node instanceof CharClassNode) {
            return [];
        }

        $parts = CharClassSets::collectParts($node->expression);
        if (\count($parts) < 2) {
            return [];
        }

        $unicodeMode = $context->pattern->unicodeMode;

        $entries = [];
        foreach ($parts as $part) {
            $set = CharClassSets::partCharSet($part, $unicodeMode);
            $entries[] = [
                'node' => $part,
                'set' => $set,
                'basic' => CharClassSets::isBasicPart($part),
            ];
        }

        foreach ($entries as $index => $entry) {
            if (!$entry['set'] instanceof ByteCharSet || $entry['set']->isUnknown() || $entry['set']->isEmpty()) {
                continue;
            }

            $otherUnion = ByteCharSet::empty();
            $otherBasicUnion = ByteCharSet::empty();
            foreach ($entries as $j => $other) {
                if ($j === $index) {
                    continue;
                }

                if (!$other['set'] instanceof ByteCharSet || $other['set']->isUnknown() || $other['set']->isEmpty()) {
                    continue;
                }

                $otherUnion = $otherUnion->union($other['set']);
                if ($other['basic']) {
                    $otherBasicUnion = $otherBasicUnion->union($other['set']);
                }
            }

            if ($otherUnion->isEmpty()) {
                continue;
            }

            if (CharClassSets::isSubset($entry['set'], $otherUnion)) {
                if ($entry['basic'] && CharClassSets::isSubset($entry['set'], $otherBasicUnion)) {
                    continue;
                }

                return [RuleViolation::at(
                    self::ID,
                    \sprintf('Character class element "%s"', SourceQuote::of($entry['node'], $context)),
                    $entry['node']->getStartPosition(),
                    ' is a duplicate that adds no new match.',
                    'Remove the redundant character class element.',
                    end: $entry['node']->getEndPosition(),
                )];
            }
        }

        return [];
    }
}
