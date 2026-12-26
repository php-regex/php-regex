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

namespace PHPRegex\Parser\Analysis;

use PHPRegex\Parser\AbstractNodeVisitor;
use PHPRegex\Parser\Engine\LibraryPcre;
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
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Text\Ascii;

/**
 * Extracts literal strings that must appear in any match.
 *
 * @extends AbstractNodeVisitor<LiteralSet>
 */
final class LiteralExtractor extends AbstractNodeVisitor
{
    /**
     * Maximum number of literals generated to prevent explosion (e.g. [a-z]{10}).
     */
    private const MAX_LITERALS_COUNT = 128;

    /**
     * @var list<GroupType>|null
     */
    private static ?array $LOOKAROUNDS = null;

    /**
     * @return list<GroupType>
     */
    private static function LOOKAROUNDS(): array
    {
        return self::$LOOKAROUNDS ??= [
            GroupType::LookaheadPositive(),
            GroupType::LookaheadNegative(),
            GroupType::LookbehindPositive(),
            GroupType::LookbehindNegative(),
            GroupType::ScanSubstring(),
        ];
    }

    private bool $caseInsensitive = false;

    /**
     * Finds a character whose other cases Ascii::lower() does not know, under
     * the options the pattern opens with. Past ASCII, caseless matching folds
     * "ⱥ" and "Ⱥ"; in UTF mode, turned on by "u", "(*UTF)" or "(*UTF8)", it
     * also folds "k" with the Kelvin sign and "s" with the long s, and under
     * "(*TURKISH_CASING)" it folds "i" with the capital dotted I and "I" with
     * the small dotless i.
     */
    private string $unknownCases = '/[\x80-\xff]/';

    #[\Override]
    public function visitRegex(RegexNode $node): LiteralSet
    {
        $this->caseInsensitive = false !== strpos($node->flags, 'i');
        $options = StartOptions::items($node->source ?? '');
        switch (true) {
            case true === \in_array('TURKISH_CASING', $options, true):
                $this->unknownCases = '/[\x80-\xffkKsSiI]/';
                break;
            case true === ($node->isUnicode() || \in_array('UCP', $options, true)):
                $this->unknownCases = '/[\x80-\xffkKsS]/';
                break;
            default:
                $this->unknownCases = '/[\x80-\xff]/';
                break;
        }

        return $node->pattern->accept($this);
    }

    #[\Override]
    public function visitAlternation(AlternationNode $node): LiteralSet
    {
        $result = null;

        foreach ($node->alternatives as $alt) {
            /** @var LiteralSet $altSet */
            $altSet = $alt->accept($this);

            if (null === $result) {
                $result = $altSet;
            } else {
                $result = $result->unite($altSet);
            }

            // Safety valve for memory
            if (\count($result->prefixes) > self::MAX_LITERALS_COUNT) {
                return LiteralSet::empty();
            }
        }

        return $result ?? LiteralSet::empty();
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): LiteralSet
    {
        $result = LiteralSet::fromString(''); // Start with empty complete string
        $accepted = false;

        foreach ($node->children as $child) {
            /** @var LiteralSet $childSet */
            $childSet = $child->accept($this);
            $result = $result->concat($childSet);
            $accepted = $accepted || AcceptVerb::mayEndMatch($child);

            // Safety valve
            if (\count($result->prefixes) > self::MAX_LITERALS_COUNT) {
                return LiteralSet::empty();
            }
        }

        // A "(*ACCEPT)" may end the match before the end of the sequence.
        return $accepted ? new LiteralSet($result->prefixes, [], false) : $result;
    }

    #[\Override]
    public function visitGroup(GroupNode $node): LiteralSet
    {
        // A lookaround looks at the subject without consuming it.
        if (\in_array($node->type, self::LOOKAROUNDS(), true)) {
            return LiteralSet::fromString('');
        }

        $previousState = $this->caseInsensitive;
        $caseInsensitive = $this->caseInsensitiveAfter($node->flags ?? '');

        // "(?i)" holds to the end of the group it stands in, so it is not
        // undone here; "(?i:...)" holds for its own body, empty or not.
        if (self::isBareOption($node)) {
            $this->caseInsensitive = $caseInsensitive;

            return LiteralSet::fromString('');
        }

        $this->caseInsensitive = $caseInsensitive;

        /** @var LiteralSet $result */
        $result = $node->child->accept($this);

        // Restore state
        $this->caseInsensitive = $previousState;

        return $result;
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): LiteralSet
    {
        $bounds = $node->bounds;

        // Case 1: Exact quantifier {n} -> repeat literals n times
        if (null !== $bounds && $bounds->min === $bounds->max) {
            $count = $bounds->min;
            if (0 === $count) {
                return LiteralSet::fromString(''); // Matches empty string
            }

            /** @var LiteralSet $childSet */
            $childSet = $node->node->accept($this);

            // Repeat concatenation. Each set depends on the one before it
            // only: once a set comes back, those after it come back in the
            // same order, and the repetitions left are walked modulo that
            // period, whatever the count.
            $result = $childSet;
            $seen = [];
            for ($i = 1; $i < $count; ++$i) {
                $result = $result->concat($childSet);
                if (\count($result->prefixes) > self::MAX_LITERALS_COUNT) {
                    return LiteralSet::empty();
                }

                $state = hash('md5', serialize([$result->prefixes, $result->suffixes, $result->complete]));
                if (isset($seen[$state])) {
                    $left = ($count - 1 - $i) % ($i - $seen[$state]);
                    for ($j = 0; $j < $left; ++$j) {
                        $result = $result->concat($childSet);
                    }

                    return $result;
                }
                $seen[$state] = $i;
            }

            return $result;
        }

        // Case 2: + or {n,} or {n,m} with n >= 1 (At least 1)
        // We can extract the literal from the node, but it's not complete anymore because of the tail
        if (null !== $bounds && $bounds->min >= 1) {
            /** @var LiteralSet $childSet */
            $childSet = $node->node->accept($this);

            // The literal is present at least once, but followed by unknown quantity.
            // So suffixes are lost, completeness is lost.
            return new LiteralSet($childSet->prefixes, [], false);
        }

        // Case 3: * or ? (Optional)
        // Cannot guarantee presence.
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): LiteralSet
    {
        if ($this->caseInsensitive) {
            return $this->expandCaseInsensitive($node->value);
        }

        return LiteralSet::fromString($node->value);
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node): LiteralSet
    {
        $parts = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        // Optimization: Single character class [a] is literal 'a'
        if (!$node->isNegated && 1 === \count($parts) && $parts[0] instanceof LiteralNode) {
            return $this->visitLiteral($parts[0]);
        }

        // [abc] is effectively an alternation a|b|c
        // We only handle simple literals inside char classes for now to avoid complexity
        if (!$node->isNegated) {
            $literals = [];
            foreach ($parts as $part) {
                if ($part instanceof LiteralNode) {
                    if ($this->caseInsensitive) {
                        // A member whose variants are unknown makes the class unknown.
                        $expanded = $this->expandCaseInsensitive($part->value);
                        if ([] === $expanded->prefixes) {
                            return LiteralSet::empty();
                        }
                        array_push($literals, ...$expanded->prefixes);
                    } else {
                        $literals[] = $part->value;
                    }
                } else {
                    // Range, char type, etc. -> considered non-literal for simplicity
                    return LiteralSet::empty();
                }
            }

            return new LiteralSet($literals, $literals, true); // Complete single char match
        }

        return LiteralSet::empty();
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitDot(DotNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): LiteralSet
    {
        // Anchors match empty strings, so they are "complete" empty matches
        // This allows /^abc/ to return prefix 'abc'
        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): LiteralSet
    {
        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitKeep(KeepNode $node): LiteralSet
    {
        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitRange(RangeNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): LiteralSet
    {
        // A script run matches what it holds, from one script: the same
        // literals. It is a group, to whose end an option in it holds.
        $caseInsensitive = $this->caseInsensitive;
        $result = (($nullsafeVariable1 = $node->content) ? $nullsafeVariable1->accept($this) : null) ?? LiteralSet::empty();
        $this->caseInsensitive = $caseInsensitive;

        return $result;
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitComment(CommentNode $node): LiteralSet
    {
        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): LiteralSet
    {
        return LiteralSet::empty();
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): LiteralSet
    {
        // "(*ACCEPT)" ends the match: what follows it may not be matched.
        if ('ACCEPT' === $node->name) {
            return new LiteralSet([''], [], false);
        }

        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitDefine(DefineNode $node): LiteralSet
    {
        // A (DEFINE) group is never run in place: it matches nothing.
        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): LiteralSet
    {
        return LiteralSet::fromString('');
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): LiteralSet
    {
        // Callouts do not match characters, so they don't contribute to literal extraction.
        return LiteralSet::fromString('');
    }

    /**
     * Whether the group is a bare "(?i)", which spans its flags and three
     * bytes, rather than a scoped "(?i:...)".
     */
    private static function isBareOption(GroupNode $node): bool
    {
        return GroupType::InlineFlags() === $node->type && $node->getEndPosition() - $node->getStartPosition() === \strlen($node->flags ?? '') + 3;
    }

    /**
     * Whether matching is caseless once an option setting such as "i",
     * "-i", "s-mi" or "^i" applies.
     */
    private function caseInsensitiveAfter(string $flags): bool
    {
        if ('' === $flags) {
            return $this->caseInsensitive;
        }

        $caseInsensitive = 0 === strncmp($flags, '^', strlen('^')) ? false : $this->caseInsensitive;
        [$on, $off] = array_pad(explode('-', ltrim($flags, '^'), 2), 2, '');

        if (false !== strpos($off, 'i')) {
            return false;
        }

        return $caseInsensitive || false !== strpos($on, 'i');
    }

    private function expandCaseInsensitive(string $value): LiteralSet
    {
        // Limit expansion length.
        if (\strlen($value) > 8 || 1 === LibraryPcre::match($this->unknownCases, $value)) {
            return LiteralSet::empty();
        }

        $results = [''];
        for ($i = 0; $i < \strlen($value); ++$i) {
            $char = $value[$i];
            $lower = Ascii::lower($char);
            $upper = Ascii::upper($char);

            $nextResults = [];
            foreach ($results as $prefix) {
                if ($lower === $upper) {
                    $nextResults[] = $prefix.$char;
                } else {
                    $nextResults[] = $prefix.$lower;
                    $nextResults[] = $prefix.$upper;
                }
            }
            $results = $nextResults;
        }

        if (\count($results) > self::MAX_LITERALS_COUNT) {
            return LiteralSet::empty();
        }

        return new LiteralSet($results, $results, true);
    }
}
