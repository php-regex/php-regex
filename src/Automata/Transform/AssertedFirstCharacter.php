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

namespace PHPRegex\Automata\Transform;

use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\AnchorNode;
use PHPRegex\Parser\Node\AssertionNode;
use PHPRegex\Parser\Node\CalloutNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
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
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\NodeWalker;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\TraversalAction;

/**
 * A lookahead whose character PCRE2 may look for in the wrong place.
 *
 * Where a pattern sets no first character of its own, PCRE2 may take the
 * one a lookahead it opens on asserts: the compiler takes "a" from
 * "(?=a)", and the start-up study a character every match starts with,
 * from "(?=a?a)" too. PCRE2 then starts an attempt only on that character,
 * and looks for the character the pattern requires from past it. Where the
 * two are one, a match that holds it once is missed, with the JIT and
 * without: "/(?=a)b?a/" finds nothing in "a" before PCRE2 10.45, which
 * leaves the asserted character out when the required one has the same
 * value (ChangeLog 10.45, item 16). The same letter in the other case has
 * another value: "/(?=a)b?A/i" and "/(?=a?a)b?(?i:A)/" still find nothing
 * in "a" in 10.49. "(*NO_START_OPT)" turns the search off.
 *
 * The characters are read wider than PCRE2 reads them: every one a
 * lookahead may start with where a match may start, past what may match
 * nothing, whatever the alternatives of the pattern start with; a class
 * counts only where it holds one character or a letter and its other
 * case, which PCRE2 compiles to one, and so does an extended class, from
 * which the study takes the one it holds. A pattern of one alternative that
 * reads a character first, past what sets none ("^" but under m, "$",
 * the lookarounds, a group of nothing else), sets that one, and PCRE2
 * looks for no other. Under UTF a character past ASCII is never the one
 * looked for. The same character, which the study never looks for past
 * itself, is read as the compiler takes it: from a lookahead every
 * alternative of the pattern opens on, whose alternatives all open on it.
 *
 * The character required is read wider too: any character every match
 * holds as a literal outside the lookarounds and outside what may match
 * nothing, in every alternative of a group, may be the one, the same or
 * the other case of a letter, and without UTF any byte past ASCII may be
 * the other case of another under the tables of a locale. One inside a
 * lookaround is left out: PCRE2 requires none from a negative lookahead
 * or a lookbehind, and one a lookahead requires comes after where the
 * lookahead stands, where the search from past the first character finds
 * it, on a path that runs the lookahead: in an alternative, one counts. A
 * pattern that holds "(*ACCEPT)" anywhere requires none.
 *
 * Nor is the character always one the lookahead asserts: of a group
 * repeated no time it opens on, the compiler passes over the first
 * alternative alone and takes the character the second one starts with.
 * "/(?=(?:x|y){0})a?/" matches at a "y" only, in every release.
 *
 * @internal
 */
final class AssertedFirstCharacter
{
    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * A lookahead of which two alternatives may start with one letter.
     */
    private ?NodeInterface $mixedCases = null;

    /**
     * The characters the compiler takes from the second alternative of a
     * group repeated no time, each with the outermost lookahead that opens
     * on the group.
     *
     * @var array<int, NodeInterface>
     */
    private array $readInAGroupRepeatedNoTime = [];

    /**
     * @param bool $caseSets  whether a character may match caselessly as a property of more than two, under UTF or "(*UCP)"
     * @param bool $multiline whether "^" may stand under m, which sets no first character
     * @param bool $caseless  whether a letter may match in either case: under i, or in a class of both
     * @param bool $emptyGone whether an empty group and a repeat of no copies are read as taken out
     */
    private function __construct(
        private readonly bool $unicode,
        private readonly bool $caseSets,
        private readonly bool $multiline,
        private readonly bool $caseless,
        private readonly bool $emptyGone
    ) {}

    /**
     * The lookahead whose character the target's PCRE2 may look for in the
     * wrong place, or null.
     *
     * @param bool $emptyGone whether the pattern is read as it would be with an empty group, or a repeat of
     *                        no copies, taken out too: before 10.45 "/(?:)(?=a)b?a/" and
     *                        "/(?=a)b?a(?:(*ACCEPT)){0}/" find "a", where "/(?=a)b?a/" finds nothing, the
     *                        group standing before the lookahead, and "(*ACCEPT)" leaving the pattern to
     *                        require no character
     */
    public static function lookahead(RegexNode $regex, PcreTarget $target, bool $emptyGone = false): ?NodeInterface
    {
        [$multiline, $caseless] = self::options($regex);
        $reader = new self($regex->isUnicode(), $regex->isUnicode() || str_contains(StartOptions::of($regex->source ?? ''), '(*UCP)'), $multiline, $caseless, $emptyGone);
        $asserted = $reader->starts($regex->pattern, null)[0];
        if ([] === $asserted || \in_array('NO_START_OPT', StartOptions::items($regex->source ?? ''), true) || true === $reader->opensOnACharacter($regex->pattern)) {
            return null;
        }

        // The alternatives of a lookahead give the character the case of
        // the first one in every release: "/(?=A|[Aa])/" finds nothing in
        // "a".
        if (null !== $reader->mixedCases) {
            return $reader->mixedCases;
        }

        // Every release starts a match only on the character the second
        // alternative of a group repeated no time starts with, where the
        // compiler takes it from there.
        $compiled = $reader->compiledStarts($regex->pattern, null);
        $misread = array_intersect_key($reader->readInAGroupRepeatedNoTime, $compiled);
        if ([] !== $misread) {
            return reset($misread);
        }

        // Before 10.45 the character the compiler takes is looked for past
        // itself where the pattern requires the same one. Under UTF one past
        // ASCII asserts its first byte only, which ends no character, and is
        // no other case of an ASCII letter. A pattern that holds "(*ACCEPT)"
        // requires none.
        $lookedForAgain = !$target->supports(PcreFeature::AssertedFirstCharacterCheckedAgainstRequired);
        $read = static fn (int $character): bool => $character < 0x80 || !$reader->unicode;
        $asserted = array_filter($asserted, $read, \ARRAY_FILTER_USE_KEY);
        foreach ($reader->accepts($regex->pattern) ? [] : array_filter($reader->required($regex->pattern), $read) as $other) {
            if ($lookedForAgain && isset($compiled[$other])) {
                return $compiled[$other];
            }

            foreach ($asserted as $character => $lookahead) {
                if ($other !== $character && $reader->mayBeOtherCase($character, $other)) {
                    return $lookahead;
                }
            }
        }

        return null;
    }

    /**
     * The characters a lookahead may start with where a match of the items
     * may start, each with the outermost such lookahead, and whether the
     * items may match nothing.
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function starts(NodeInterface $node, ?NodeInterface $lookahead): array
    {
        $characters = [];
        $letters = [];
        $empty = false;
        foreach ($node instanceof AlternationNode ? $node->alternatives : [$node] as $alternative) {
            [$found, $alternativeEmpty] = $this->sequenceStarts(self::items($alternative), $lookahead);
            $characters += $found;
            $empty = $empty || $alternativeEmpty;

            // PCRE2 compares the value alone of what the alternatives of a
            // lookahead start with: a later one that takes a letter in
            // either case keeps the case of the first.
            $folded = [];
            foreach (array_keys($found) as $character) {
                $letter = $character | 0x20;
                if ($letter >= 0x61 && $letter <= 0x7A) {
                    $folded[$letter] = true;
                }
            }

            if ($this->caseless && [] !== array_intersect_key($folded, $letters)) {
                $this->mixedCases ??= $lookahead;
            }

            $letters += $folded;
        }

        return [$characters, $empty];
    }

    /**
     * @param list<NodeInterface> $items
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function sequenceStarts(array $items, ?NodeInterface $lookahead): array
    {
        $characters = [];
        foreach ($items as $item) {
            [$found, $empty] = $this->itemStarts($item, $lookahead);
            $characters += $found;
            if (!$empty) {
                return [$characters, false];
            }
        }

        return [$characters, true];
    }

    /**
     * What may stand first in an item, and whether it may match nothing:
     * any item but one that reads a character may, as far as this reading
     * goes.
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function itemStarts(NodeInterface $node, ?NodeInterface $lookahead): array
    {
        if ($node instanceof QuantifierNode) {
            [$characters, $empty] = $this->itemStarts($node->node, $lookahead);

            return [$characters, $empty || 0 === ($node->bounds->min ?? 0)];
        }

        if ($node instanceof GroupNode && \in_array($node->type, self::LOOKAROUNDS, true)) {
            return [GroupType::LookaheadPositive === $node->type ? $this->starts($node->child, $lookahead ?? $node)[0] : [], true];
        }

        if ($node instanceof GroupNode || $node instanceof SequenceNode || $node instanceof AlternationNode) {
            return $this->starts($node instanceof GroupNode ? $node->child : $node, $lookahead);
        }

        if ($node instanceof ScriptRunNode && null !== $node->content) {
            return $this->starts($node->content, $lookahead);
        }

        $characters = match (true) {
            $node instanceof CharClassNode => $this->classCharacters($node),
            $node instanceof ExtendedCharClassNode => $this->extendedClassCharacters($node),
            default => \array_slice($this->literal($node), 0, 1),
        };
        $reads = [] !== $characters || $node instanceof CharClassNode || $node instanceof DotNode || $node instanceof CharTypeNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode;

        return [null === $lookahead ? [] : array_fill_keys($characters, $lookahead), !$reads];
    }

    /**
     * The characters the compiler takes from a lookahead the pattern opens
     * on, each with the outermost such lookahead: every alternative opens
     * on the lookahead, or on a group whose alternatives all do, and every
     * alternative of the lookahead on the character, past what the
     * compiler writes nothing for or passes over: an option setting, a
     * comment, a callout, "\b", "\B", a negative lookahead, a lookbehind,
     * a verb with a name, a DEFINE, a condition on the version, which it
     * may pass over, an item repeated no time. Anything else that stands
     * first takes none: "^", "\A", "\G", "\K", a verb without a name, a
     * condition, an empty group, what may be repeated no time, a character
     * outside a lookahead, a class of more than one. PCRE2 passes over the
     * first alternative alone of a group repeated no time, and reads on in
     * the second, whose character it takes in a lookahead: a lookaround
     * there is refused for any target, as one in a group repeated no time.
     *
     * @return array<int, NodeInterface>
     */
    private function compiledStarts(NodeInterface $node, ?NodeInterface $lookahead): array
    {
        $common = null;
        foreach ($node instanceof AlternationNode ? $node->alternatives : [$node] as $alternative) {
            $found = [];
            $skippedInto = [];
            foreach (self::items($alternative) as $item) {
                if (!$this->compiledPast($item)) {
                    $found = $this->compiledItemStarts($item, $lookahead);

                    break;
                }

                $second = null !== $lookahead && [] === $skippedInto ? self::secondAlternativeRepeatedNoTime($item) : null;
                if (null !== $second) {
                    $skippedInto = $this->compiledStarts($second, $lookahead);
                }
            }

            // Where what follows the group starts with that character too,
            // in the same case, the compiler takes the right one. With the
            // group taken out it takes what follows, so either counts.
            if ([] !== $skippedInto && ($this->caseless || [] !== array_diff_key($skippedInto, $found))) {
                $this->readInAGroupRepeatedNoTime += $skippedInto;
                $found += $skippedInto;
            }

            $common = null === $common ? $found : array_intersect_key($common, $found);
        }

        return $common ?? [];
    }

    /**
     * The second alternative of a group repeated no time, or null: that of
     * the group itself, one deeper is passed over with the first
     * alternative that holds it.
     */
    private static function secondAlternativeRepeatedNoTime(NodeInterface $item): ?NodeInterface
    {
        if (!$item instanceof QuantifierNode || 0 !== $item->bounds?->max) {
            return null;
        }

        $body = match (true) {
            $item->node instanceof GroupNode => $item->node->child,
            $item->node instanceof ScriptRunNode => $item->node->content,
            default => null,
        };

        return $body instanceof AlternationNode ? $body->alternatives[1] ?? null : null;
    }

    /**
     * @return array<int, NodeInterface>
     */
    private function compiledItemStarts(NodeInterface $item, ?NodeInterface $lookahead): array
    {
        return match (true) {
            $item instanceof QuantifierNode => ($item->bounds->min ?? 0) > 0 ? $this->compiledItemStarts($item->node, $lookahead) : [],
            $item instanceof GroupNode => $this->compiledStarts($item->child, $lookahead ?? (GroupType::LookaheadPositive === $item->type ? $item : null)),
            $item instanceof ScriptRunNode && null !== $item->content => $this->compiledStarts($item->content, $lookahead),
            null === $lookahead => [],
            $item instanceof CharClassNode => array_fill_keys($this->classCharacters($item), $lookahead),
            default => array_fill_keys(\array_slice($this->literal($item), 0, 1), $lookahead),
        };
    }

    /**
     * Whether the compiler writes nothing for the item, or passes over it
     * looking for the first character.
     */
    private function compiledPast(NodeInterface $item): bool
    {
        return match (true) {
            $item instanceof QuantifierNode => 0 === $item->bounds?->max || $this->compiledPast($item->node),
            $item instanceof GroupNode => \in_array($item->type, [GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)
                || (GroupType::InlineFlags === $item->type && $item->child instanceof LiteralNode && '' === $item->child->value)
                || ($this->emptyGone && \in_array($item->type, [GroupType::NonCapturing, GroupType::Atomic], true) && $this->compiledPast($item->child)),
            $item instanceof PcreVerbNode => null !== $item->argument || isset(StartOptions::NAMES[$item->name]),
            $item instanceof AssertionNode => \in_array($item->value, ['b', 'B'], true),
            $item instanceof ConditionalNode => $item->condition instanceof VersionConditionNode,
            // What an empty group or an empty alternative holds.
            $item instanceof LiteralNode => '' === $item->value,
            default => $item instanceof CommentNode || $item instanceof CalloutNode || $item instanceof LimitMatchNode || $item instanceof DefineNode,
        };
    }

    /**
     * Whether the pattern holds "(*ACCEPT)", anywhere, or anywhere but in a
     * repeat of no copies where that is read as taken out.
     */
    private function accepts(NodeInterface $node): bool
    {
        if ($node instanceof PcreVerbNode && 'ACCEPT' === $node->name) {
            return true;
        }

        if ($this->emptyGone && $node instanceof QuantifierNode && 0 === $node->bounds?->max) {
            return false;
        }

        foreach ($node->getChildren() as $child) {
            if ($this->accepts($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the pattern, of one alternative, reads a character first,
     * which PCRE2 then looks for instead of any a lookahead asserts:
     * "/(?=A)a/i" finds "a" in every release. True when it sets one, false
     * when it sets none, null when the items read nothing PCRE2 takes a
     * first character from: a lookaround, an assertion, "\K", "$", "^"
     * but under m, an option setting, a callout, a comment, a verb but
     * "(*ACCEPT)", a group of nothing else. A group of one alternative
     * that reads one first, repeated at least once, reads it too. Under
     * UTF or "(*UCP)" a character past ASCII, and "i", "k" and "s", which
     * may be properties under i, are left out.
     */
    private function opensOnACharacter(NodeInterface $pattern): ?bool
    {
        if ($pattern instanceof AlternationNode) {
            return false;
        }

        foreach (self::items($pattern) as $item) {
            $opens = $this->itemOpensOnACharacter($item);
            if (null !== $opens) {
                return $opens;
            }
        }

        return null;
    }

    private function itemOpensOnACharacter(NodeInterface $item): ?bool
    {
        if (self::setsNoFirstCharacter($item) || ($item instanceof LiteralNode && '' === $item->value)) {
            return null;
        }

        if ($item instanceof AnchorNode) {
            return '^' === $item->value && $this->multiline ? false : null;
        }

        if ($item instanceof QuantifierNode) {
            $opens = $this->itemOpensOnACharacter($item->node);

            return null === $opens || ($item->bounds->min ?? 0) > 0 ? $opens : false;
        }

        if ($item instanceof GroupNode && \in_array($item->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::Atomic, GroupType::InlineFlags], true)) {
            return $this->opensOnACharacter($item->child);
        }

        $first = $this->literal($item)[0] ?? null;

        return null !== $first && ($first < 0x80 ? !$this->caseSets || !\in_array($first | 0x20, [0x69, 0x6B, 0x73], true) : !$this->caseSets);
    }

    /**
     * Whether m may hold anywhere, and whether a letter may match in either
     * case: from the flags, an option setting, or a class of a letter and
     * its other case.
     *
     * @return array{bool, bool}
     */
    private static function options(RegexNode $regex): array
    {
        $multiline = str_contains($regex->flags, 'm');
        $caseless = str_contains($regex->flags, 'i');
        NodeWalker::walk($regex->pattern, static function (NodeInterface $node) use (&$multiline, &$caseless): ?TraversalAction {
            if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type) {
                $multiline = $multiline || str_contains((string) $node->flags, 'm');
                $caseless = $caseless || str_contains((string) $node->flags, 'i');
            }

            $caseless = $caseless || ($node instanceof CharClassNode && !$node->isNegated);

            return null;
        });

        return [$multiline, $caseless];
    }

    private static function setsNoFirstCharacter(NodeInterface $node): bool
    {
        return match (true) {
            $node instanceof GroupNode => GroupType::InlineFlags === $node->type
                ? $node->child instanceof LiteralNode && '' === $node->child->value
                : \in_array($node->type, self::LOOKAROUNDS, true),
            $node instanceof PcreVerbNode => !str_starts_with($node->verb, 'ACCEPT'),
            default => $node instanceof AssertionNode || $node instanceof KeepNode || $node instanceof CalloutNode || $node instanceof CommentNode || $node instanceof LimitMatchNode,
        };
    }

    /**
     * The items of an alternative, a sequence inside it read in line.
     *
     * @return list<NodeInterface>
     */
    private static function items(NodeInterface $node): array
    {
        if (!$node instanceof SequenceNode) {
            return [$node];
        }

        $items = [];
        foreach ($node->children as $child) {
            array_push($items, ...self::items($child));
        }

        return $items;
    }

    /**
     * The characters PCRE2 may require of every match: a literal, or a
     * class of one character or of a letter and its other case, outside
     * what may match nothing, in each alternative of a group. PCRE2
     * requires one of them at most, the last. One a lookahead requires
     * comes after where the lookahead stands, where the search from past
     * the first character finds it, but only on a path that runs the
     * lookahead: in an alternative, the character another one requires may
     * stand first, and "/(?=a)b?(?:(?=xa)|a)/" finds nothing in "a" before
     * 10.45. A lookahead counts there, a negative one or a lookbehind,
     * which PCRE2 requires nothing of, nowhere.
     *
     * @return list<int>
     */
    private function required(NodeInterface $node, bool $inAlternative = false): array
    {
        $alternatives = match (true) {
            $node instanceof AlternationNode => $node->alternatives,
            $node instanceof ConditionalNode => [$node->yes, $node->no],
            default => null,
        };
        if (null !== $alternatives) {
            $common = null;
            foreach ($alternatives as $alternative) {
                $characters = $this->required($alternative, true);
                $common = null === $common ? $characters : array_values(array_intersect($common, $characters));
            }

            return $common ?? [];
        }

        return match (true) {
            $node instanceof SequenceNode => array_values(array_unique(array_merge(...array_map(fn (NodeInterface $child): array => $this->required($child, $inAlternative), $node->children)))),
            $node instanceof QuantifierNode => ($node->bounds->min ?? 0) > 0 && 0 !== $node->bounds?->max ? $this->required($node->node, $inAlternative) : [],
            $node instanceof GroupNode => \in_array($node->type, self::LOOKAROUNDS, true) && (!$inAlternative || GroupType::LookaheadPositive !== $node->type) ? [] : $this->required($node->child, $inAlternative),
            $node instanceof ScriptRunNode => null === $node->content ? [] : $this->required($node->content, $inAlternative),
            $node instanceof CharClassNode => $this->classCharacters($node),
            default => array_values(array_unique($this->literal($node))),
        };
    }

    /**
     * The characters of a literal or of an escape of one.
     *
     * @return list<int>
     */
    private function literal(NodeInterface $node): array
    {
        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return [$node->codePoint];
        }

        return $node instanceof LiteralNode ? Utf8::decode($node->value, $this->unicode) ?? [] : [];
    }

    /**
     * The characters of a positive class that holds one, or two that may
     * be cases of one, written as characters or ranges: PCRE2 compiles one
     * to that character, and two cases of a letter to it caseless. None for
     * any other class, "[ab]" included, which PCRE2 neither looks for first
     * nor requires.
     *
     * @return list<int>
     */
    private function classCharacters(CharClassNode $node): array
    {
        if ($node->isNegated) {
            return [];
        }

        $characters = [];
        foreach ($node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression] as $member) {
            [$from, $to] = $member instanceof RangeNode ? [$this->single($member->start), $this->single($member->end)] : array_fill(0, 2, $this->single($member));
            if (null === $from || null === $to || $to - $from > 1) {
                return [];
            }

            $characters = array_values(array_unique([...$characters, $from, $to]));
            if (\count($characters) > 2) {
                return [];
            }
        }

        // Two characters make one only as cases of a letter.
        return 2 === \count($characters) && !$this->mayBeOtherCase($characters[0], $characters[1]) ? [] : $characters;
    }

    /**
     * The characters of an extended class that holds one, or two that may
     * be cases of one: PCRE2 compiles it to a class, from which the
     * start-up study takes the one character it holds, as from "[a]".
     * Under UTF a character past ASCII ends the study, and its bytes count
     * for nothing. The class is read without the other case of a letter:
     * under i it holds both, which the study takes as one. A class whose
     * characters are not known may hold any: one with a property, or a
     * type or a POSIX class, which the tables of the locale may fill.
     *
     * @return list<int>
     */
    private function extendedClassCharacters(ExtendedCharClassNode $node): array
    {
        $set = self::readsTables($node) ? ByteCharSet::unknown() : (new CharSetAnalyzer($this->unicode ? 'u' : '', readsAboveAscii: true))->firstChars($node);
        if ($set->isUnknown()) {
            return range(0, 0xFF);
        }

        // Three characters of a range are as many as all of them.
        $characters = [];
        foreach ($set->intersect(ByteCharSet::fromBytes(0, $this->unicode ? 0x7F : 0xFF))->ranges() as [$from, $to]) {
            array_push($characters, ...range($from, min($to, $from + 2)));
        }

        return \count($characters) > 2 || (2 === \count($characters) && !$this->mayBeOtherCase($characters[0], $characters[1])) ? [] : $characters;
    }

    private static function readsTables(NodeInterface $node): bool
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof CharTypeNode || $child instanceof PosixClassNode || self::readsTables($child)) {
                return true;
            }
        }

        return false;
    }

    private function single(NodeInterface $node): ?int
    {
        $characters = $this->literal($node);

        return 1 === \count($characters) ? $characters[0] : null;
    }

    /**
     * Whether two characters may be cases of one: two ASCII letters that
     * differ in case alone, or, without UTF, a byte past ASCII and another,
     * or "i" or "I", which the tables of a locale may pair: Turkish ones
     * pair "i" with "\xDD" and "I" with "\xFD".
     */
    private function mayBeOtherCase(int $character, int $other): bool
    {
        if ($character < 0x80 && $other < 0x80) {
            $lower = $character | 0x20;

            return $lower === ($other | 0x20) && $lower >= 0x61 && $lower <= 0x7A;
        }

        $lesser = min($character, $other);

        return !$this->unicode && ($lesser > 0x7F || 0x69 === ($lesser | 0x20));
    }
}
