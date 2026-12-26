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
use PHPRegex\Parser\Node\BackrefNode;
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
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\InlineFlags;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Parser\Validation\OtherCases;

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
 * nothing but a dot, a type or a property repeated from zero, whatever the
 * alternatives of the pattern start with; a class
 * counts only where it holds one character or a letter and its other
 * case, which PCRE2 compiles to one, and so does an extended class, from
 * which the study takes the one it holds. A pattern of one alternative that
 * reads a character first, past what sets none ("^" but under m, "$",
 * the lookarounds, a group of nothing else), sets that one, and PCRE2
 * looks for no other, unless an item repeated from zero right after it
 * takes it back (see opensOnACharacter()). Under UTF the first byte alone
 * of a character past ASCII is looked for, and never past itself. The same
 * character, which the study never looks for past itself, is read as the
 * compiler takes it: from a lookahead every alternative of the pattern
 * opens on, whose alternatives all open on it, a letter past ASCII read in
 * either case being none. Before PCRE2 10.34 such a letter gives its first
 * byte, in the case written: "/(?=ÿ)./iu" finds nothing in "Ÿ", whose first
 * byte is another, and "/(?=é)./iu" finds "É".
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
 * Nor is the character always one the lookahead asserts: of a group or a
 * condition repeated no time it opens on, the compiler passes over the
 * first branch alone and takes the character the second one starts with.
 * "/(?=(?:x|y){0})a?/" matches at a "y" only, in every release. Of the
 * alternatives of a lookahead that start with one letter it keeps the case
 * of the first: "/(?=A|[Aa])/" finds nothing in "a". Such a search misses
 * a match wherever one may start with a character it does not cover, and
 * none elsewhere: "/(?=(?:x|a){0}a)b?/" is read.
 *
 * What is misread is one spelling: brackets, an empty group or an item
 * repeated no time, which match nothing, stand between the compiler and a
 * character or lead it to another. A rewrite keeps the matches where
 * neither the pattern nor the rewrite, each as it is written, is misread.
 * Advice to take such items out, which may be followed for some and not
 * for others, keeps them where no choice of those is.
 *
 * @internal
 */
final class AssertedFirstCharacter
{
    private const LOOKAROUNDS = [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative];

    /**
     * Whether the pattern opens in a mode of UTF, whose characters past
     * ASCII are more than one byte.
     */
    private readonly bool $unicode;

    /**
     * Whether a character may match caselessly as a property of more than
     * two, under UTF or "(*UCP)".
     */
    private readonly bool $caseSets;

    /**
     * Whether "^" may stand under m, which sets no first character.
     */
    private bool $multiline;

    /**
     * Whether two groups may have one name, under J.
     */
    private bool $sharesNames;

    /**
     * The characters and the classes i holds for, by the object id of the
     * node, which the tree holds while it is read.
     *
     * @var array<int, true>
     */
    private array $caseless = [];

    /**
     * The characters the compiler takes where a match may start with
     * another, each with the outermost lookahead it takes it from.
     *
     * @var array<int, NodeInterface>
     */
    private array $misread = [];

    /**
     * What opening() read of each node, by the object id of the node.
     *
     * @var array<int, array{array<int, true>|null, bool}>
     */
    private array $openings = [];

    /**
     * @param bool            $withRemovals whether the pattern is read as any choice of what matches nothing leaves it too
     * @param OtherCases|null $otherCases   the cases of a letter past ASCII where the compiler takes the first byte of
     *                                      one read in either case, null where it takes none
     */
    private function __construct(
        RegexNode $regex,
        private readonly bool $withRemovals,
        private readonly ?OtherCases $otherCases = null,
    ) {
        $this->unicode = $regex->isUnicode();
        $this->caseSets = $this->unicode || str_contains(StartOptions::of($regex->source ?? ''), '(*UCP)');
        $this->multiline = str_contains($regex->flags, 'm');
        $this->sharesNames = str_contains($regex->flags, 'J');
        $this->readOptions($regex->pattern, str_contains($regex->flags, 'i'));
    }

    /**
     * The lookahead whose character the target's PCRE2 may look for in the
     * wrong place, or null.
     *
     * @param bool $withRemovals whether the pattern is read, beside as written, as it would be with any choice of
     *                           what the linter says can go taken out: an empty group, an item repeated no
     *                           time, the brackets of a group. Before 10.45 "/(?:)(?=a)b?a/", "/(?:\b)(?=a)b?a/"
     *                           and "/(?=a)b?a(?:(*ACCEPT)){0}/" find "a", where "/(?=a)b?a/" finds nothing,
     *                           "(*ACCEPT)" leaving the pattern to require no character; and
     *                           "/(?=(?:x|a){0}(?:x|y){0}a)/" finds it in every release, where
     *                           "/(?=(?:x|y){0}a)/" finds nothing
     */
    public static function lookahead(RegexNode $regex, PcreTarget $target, bool $withRemovals = false): ?NodeInterface
    {
        // A lookahead is spelled "(?=", "(?*" or as a verb.
        $source = $regex->source ?? '(?=';
        if ((!str_contains($source, '(?=') && !str_contains($source, '(?*') && !str_contains($source, '(*')) || \in_array('NO_START_OPT', StartOptions::items($source), true)) {
            return null;
        }

        $reader = new self($regex, $withRemovals, $target->supports(PcreFeature::AssertedFirstByteSharedByBothCases) ? null : OtherCases::of($target));
        [$compiled] = $reader->compiledStarts($regex->pattern, null);
        $asserted = $compiled + $reader->starts($regex->pattern, null)[0];
        if ([] === $asserted || true === $reader->opensOnACharacter($regex->pattern)) {
            return null;
        }

        // Every release starts a match only on the character the compiler
        // takes, in the case it takes it.
        $misread = array_intersect_key($reader->misread, $compiled);
        if ([] !== $misread) {
            return reset($misread);
        }

        // Before 10.45 the character the compiler takes is looked for past
        // itself where the pattern requires the same one. Under UTF both are
        // bytes: of a character past ASCII the first one is looked for, and
        // the last one required, which are never the same, nor the byte of an
        // ASCII character. A letter of three cases, as "k" is one with
        // U+212A and "s" with U+017F, requires none under i. A pattern that
        // holds "(*ACCEPT)" requires none.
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
     * Whether where PCRE2 starts to look for a match may show in what it
     * finds: a "(*COMMIT)" that runs before the pattern reads a character
     * ends the search at the first start tried. PCRE2 looks for "a" in
     * "/(*COMMIT)a/", which finds the one of "ba", and for no character in
     * "/(*COMMIT)x{0}a/", nor in "/(*COMMIT)(?:a|A)/", which find nothing
     * there: any other spelling of such a pattern may find something else.
     * So may one that holds "(*ACCEPT)" there, which accepts no match where
     * the search starts nowhere: "/(*ACCEPT)(?(DEFINE)x){0}a/" finds nothing
     * in "b", and "/(*ACCEPT)a/" the empty string. And so may one that opens
     * on a reference to a name two groups may have, which PCRE2 forgets it
     * has read where a DEFINE repeated from zero stands after it:
     * "/(?J)(?=(?<n>b)|(?<n>c)|a)\k<n>(?(DEFINE)x){0}a/" looks for "a", and
     * finds nothing in "ba", where the reference reads the "b".
     */
    public static function startShows(RegexNode $regex): bool
    {
        $source = $regex->source ?? '(*';
        if ((!str_contains($source, '(*') && !str_contains($source.$regex->flags, 'J'))
            || \in_array('NO_START_OPT', StartOptions::items($source), true)
        ) {
            return false;
        }

        $reader = new self($regex, false);

        return true === $reader->endsTheSearch($regex->pattern, false)
            && ($reader->sharesNames || str_contains($source, '(*ACCEPT') || !$reader->hasOneStart($regex->pattern));
    }

    /**
     * Whether every way through the item meets "^", "\A" or "\G", which
     * leaves the match one start to try, and a "(*COMMIT)" no other to end.
     * An accepted match may end before it gets there, and a match that opens
     * on a reference to a shared name is missed at that start too.
     */
    private function hasOneStart(NodeInterface $node): bool
    {
        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            foreach ($node instanceof AlternationNode ? $node->alternatives : [$node->yes, $node->no] as $branch) {
                if (!$this->hasOneStart($branch)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $item) {
                if ($this->hasOneStart($item)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof QuantifierNode) {
            return ($node->bounds->min ?? 0) > 0 && $this->hasOneStart($node->node);
        }

        if ($node instanceof GroupNode) {
            return !\in_array($node->type, [GroupType::LookaheadNegative, GroupType::LookbehindNegative, GroupType::LookbehindPositive, GroupType::ScanSubstring], true)
                && $this->hasOneStart($node->child);
        }

        return ($node instanceof AnchorNode && '^' === $node->value && !$this->multiline)
            || ($node instanceof AssertionNode && \in_array($node->value, ['A', 'G'], true));
    }

    /**
     * Whether a verb that ends the search may run before the item reads a
     * character: true where one may, false where the item reads one first,
     * null where what follows decides. One in a negative lookaround, in the
     * lookaround of a condition or in a call ends nothing outside it. A
     * positive lookaround reads nothing for the pattern, and any verb in it
     * counts, "(*SKIP)" too, which goes on past what the lookahead has read.
     * A reference to a name two groups may have counts as one.
     */
    private function endsTheSearch(NodeInterface $node, bool $inLookaround): ?bool
    {
        if ($node instanceof BackrefNode) {
            return $this->sharesNames && !$inLookaround && str_starts_with($node->ref, '\k') ? true : null;
        }

        if ($node instanceof PcreVerbNode) {
            return 'COMMIT' === $node->name || ($inLookaround ? 'SKIP' : 'ACCEPT') === $node->name ? true : null;
        }

        if ($node instanceof QuantifierNode) {
            return 0 === $node->bounds?->max ? null : $this->endsTheSearch($node->node, $inLookaround);
        }

        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            $ends = false;
            foreach ($node instanceof AlternationNode ? $node->alternatives : [$node->yes, $node->no] as $branch) {
                $found = $this->endsTheSearch($branch, $inLookaround);
                if (true === $found) {
                    return true;
                }

                $ends = null === $found ? null : $ends;
            }

            return $ends;
        }

        if ($node instanceof SequenceNode) {
            foreach ($node->children as $item) {
                $ends = $this->endsTheSearch($item, $inLookaround);
                if (null !== $ends) {
                    return $ends;
                }
            }

            return null;
        }

        if ($node instanceof GroupNode) {
            return match ($node->type) {
                GroupType::LookaheadNegative, GroupType::LookbehindNegative => null,
                GroupType::LookaheadPositive, GroupType::LookbehindPositive, GroupType::ScanSubstring => $this->endsTheSearch($node->child, true),
                default => $this->endsTheSearch($node->child, $inLookaround),
            };
        }

        if ($node instanceof ScriptRunNode && null !== $node->content) {
            return $this->endsTheSearch($node->content, $inLookaround);
        }

        return !$inLookaround && $this->reads($node) ? false : null;
    }

    /**
     * Whether the item, of no other inside it, reads a character.
     */
    private function reads(NodeInterface $node): bool
    {
        return $node instanceof CharClassNode || $node instanceof DotNode || $node instanceof CharTypeNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode
            || [] !== $this->literal($node);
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
        $empty = false;
        foreach ($node instanceof AlternationNode ? $node->alternatives : [$node] as $alternative) {
            [$found, $alternativeEmpty] = $this->sequenceStarts(self::items($alternative), $lookahead);
            $characters += $found;
            $empty = $empty || $alternativeEmpty;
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
     * goes. Past a dot, a type or a property that may match nothing no
     * character is the one every match starts with: the study finds as many
     * as that item reads, or gives up.
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function itemStarts(NodeInterface $node, ?NodeInterface $lookahead): array
    {
        if ($node instanceof QuantifierNode) {
            [$characters, $empty] = $this->itemStarts($node->node, $lookahead);
            $readsMany = 0 !== $node->bounds?->max && ($node->node instanceof DotNode || $node->node instanceof CharTypeNode || $node->node instanceof UnicodePropNode);

            return [$characters, $empty || (!$readsMany && 0 === ($node->bounds->min ?? 0))];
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
            $node instanceof CharClassNode => $node->isNegated ? $this->charactersHeld($node) : $this->classCharacters($node),
            $node instanceof ExtendedCharClassNode => $this->charactersHeld($node),
            default => \array_slice($this->literal($node), 0, 1),
        };

        return [null === $lookahead ? [] : array_fill_keys($characters, $lookahead), !$this->reads($node)];
    }

    /**
     * The characters the compiler takes from a lookahead the pattern opens
     * on, each with the outermost such lookahead, and whether it reads on
     * past the node: every alternative opens on the lookahead, or on a group
     * whose alternatives all do, and every alternative of the lookahead on
     * the character. The case it keeps is that of the first alternative.
     *
     * With the removals, what the compiler takes for any choice of them: a
     * group of one alternative may go where all it holds is passed over.
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function compiledStarts(NodeInterface $node, ?NodeInterface $lookahead): array
    {
        if (!$node instanceof AlternationNode) {
            return $this->compiledSequenceStarts($node, $lookahead);
        }

        $common = null;
        foreach ($node->alternatives as $alternative) {
            [$found] = $this->compiledSequenceStarts($alternative, $lookahead);
            $common = null === $common ? $found : array_intersect_key($common, $found);
        }

        $common ??= [];
        if (null !== $lookahead && [] !== $common && !$this->covers($node->alternatives[0], $node)) {
            $this->misread += $common;
        }

        return [$common, false];
    }

    /**
     * The same, of one alternative, past what the compiler passes over. Of a
     * group or a condition repeated no time it passes over the first branch
     * alone, and reads the second, no further: there it takes the character
     * in a lookahead, a lookaround in that branch being refused for any
     * target, as one in a group repeated no time.
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function compiledSequenceStarts(NodeInterface $alternative, ?NodeInterface $lookahead): array
    {
        $found = [];
        foreach (self::items($alternative) as $item) {
            $second = self::secondBranchRepeatedNoTime($item);
            if (null === $second) {
                [$starts, $past] = $this->compiledItemStarts($item, $lookahead);
            } else {
                $starts = null === $lookahead ? [] : $this->compiledStarts($second, $lookahead)[0];
                $past = $this->withRemovals;
                if ([] !== $starts && !$this->covers($second, $alternative)) {
                    $this->misread += $starts;
                }
            }

            $found += $starts;
            if (!$past) {
                return [$found, false];
            }
        }

        return [$found, true];
    }

    /**
     * The second branch of a group or a condition repeated no time, or null:
     * that of the item itself, one deeper is passed over with the first
     * branch that holds it. "(*asr:x|y)" is a script run of one atomic
     * group. A condition written with an empty second branch is read as one
     * without, which the compiler passes over whole.
     */
    private static function secondBranchRepeatedNoTime(NodeInterface $item): ?NodeInterface
    {
        if (!$item instanceof QuantifierNode || 0 !== $item->bounds?->max) {
            return null;
        }

        if ($item->node instanceof ConditionalNode) {
            return self::isNothing($item->node->no) ? null : $item->node->no;
        }

        $body = match (true) {
            $item->node instanceof GroupNode => $item->node->child,
            $item->node instanceof ScriptRunNode && !$item->node->isAtomic => $item->node->content,
            default => null,
        };

        return $body instanceof AlternationNode ? $body->alternatives[1] ?? null : null;
    }

    /**
     * What the compiler takes from an item, and whether it writes nothing
     * for it or passes over it: an option setting, a comment, a callout,
     * "\b", "\B", a negative lookahead, a lookbehind, a verb with a name, a
     * DEFINE, a condition on the version without a second branch, which it
     * may pass over, an item repeated no time. Anything else stops it: "^",
     * "\A", "\G", "\K", a verb without a name, a condition, an empty group,
     * what may be repeated no time, a character outside a lookahead, a class
     * of more than one.
     *
     * @return array{array<int, NodeInterface>, bool}
     */
    private function compiledItemStarts(NodeInterface $item, ?NodeInterface $lookahead): array
    {
        if ($item instanceof QuantifierNode) {
            // The quantifier of a DEFINE, or of a condition on the version
            // that does not hold, is not compiled.
            $min = $item->bounds->min ?? 0;
            if (0 === $min || self::mayBeFalse($item->node)) {
                return [[], 0 === $item->bounds?->max || self::mayBeFalse($item->node)];
            }

            // Past the copies that must be there, it stops at one that may
            // be: "(?!x)+" is "(?!x)(?!x)?".
            [$starts, $past] = $this->compiledItemStarts($item->node, $lookahead);

            return [$starts, $past && $min === $item->bounds?->max];
        }

        if ($item instanceof GroupNode) {
            if (\in_array($item->type, [GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true)
                || (GroupType::InlineFlags === $item->type && self::isNothing($item->child))) {
                return [[], true];
            }

            [$starts, $past] = $this->compiledStarts($item->child, $lookahead ?? (GroupType::LookaheadPositive === $item->type ? $item : null));

            return [$starts, $past && $this->withRemovals && \in_array($item->type, [GroupType::NonCapturing, GroupType::Atomic], true)];
        }

        if ($item instanceof ScriptRunNode && null !== $item->content) {
            return [$this->compiledStarts($item->content, $lookahead)[0], false];
        }

        $past = match (true) {
            $item instanceof PcreVerbNode => null !== $item->argument || isset(StartOptions::NAMES[$item->name]),
            $item instanceof AssertionNode => \in_array($item->value, ['b', 'B'], true),
            default => self::isNothing($item) || self::mayBeFalse($item) || $item instanceof CommentNode || $item instanceof CalloutNode || $item instanceof LimitMatchNode,
        };
        if ($past || null === $lookahead) {
            return [[], $past];
        }

        // A letter past ASCII read in either case may start with another
        // byte in the other: from PCRE2 10.34 the compiler takes none, and
        // before it the first byte of the case written.
        $characters = $item instanceof CharClassNode ? $this->classCharacters($item) : \array_slice($this->literal($item), 0, 1);
        $caseless = ($characters[0] ?? 0) >= 0x80 && (\count($characters) > 1 || isset($this->caseless[spl_object_id($item)]));
        if ($caseless && (null === $this->otherCases || \count($characters) > 1)) {
            return [[], false];
        }

        $starts = array_fill_keys($this->compared($characters), $lookahead);
        if ($caseless && $this->unicode && !isset($starts[$this->compared([$this->otherCases->otherCase($characters[0])])[0]])) {
            $this->misread += $starts;
        }

        return [$starts, false];
    }

    /**
     * What PCRE2 compares of the characters a match may start with: under
     * UTF the first byte alone of one past ASCII, "é" and "è" having one.
     *
     * @param list<int> $characters
     *
     * @return list<int>
     */
    private function compared(array $characters): array
    {
        return $this->unicode
            ? array_map(static fn (int $character): int => $character < 0x80 ? $character : \ord(Utf8::character($character, true)[0]), $characters)
            : $characters;
    }

    /**
     * A DEFINE, or a condition on the version without a second branch: one
     * the compiler writes as never true, which it passes over. Which version
     * a condition asks for is not read.
     */
    private static function mayBeFalse(NodeInterface $node): bool
    {
        return $node instanceof DefineNode
            || ($node instanceof ConditionalNode && $node->condition instanceof VersionConditionNode && self::isNothing($node->no));
    }

    /**
     * What an empty group or an empty branch holds.
     */
    private static function isNothing(NodeInterface $node): bool
    {
        return $node instanceof LiteralNode && '' === $node->value;
    }

    /**
     * Whether a search for the character a branch opens on, in the case it
     * opens on it, finds every match of what is read instead: "a" finds the
     * matches of "ab|a", and not those of "[aA]", of "[ab]" or of "", past
     * which any character may stand.
     */
    private function covers(NodeInterface $branch, NodeInterface $read): bool
    {
        [$searched] = $this->opening($branch);
        [$starts, $empty] = $this->opening($read);

        return null !== $searched && null !== $starts && !$empty && [] === array_diff_key($starts, $searched);
    }

    /**
     * The characters a match of the node may start with, as PCRE2 compares
     * them, null where they are more than two, or not known, and whether it
     * may match nothing. A character whose other case the tables of a
     * locale or UTF give is read with "another case", its complement.
     *
     * @return array{array<int, true>|null, bool}
     */
    private function opening(NodeInterface $node): array
    {
        return $this->openings[spl_object_id($node)] ??= $this->readOpening($node);
    }

    /**
     * @return array{array<int, true>|null, bool}
     */
    private function readOpening(NodeInterface $node): array
    {
        if ($node instanceof QuantifierNode) {
            [$characters, $empty] = 0 === $node->bounds?->max ? [[], true] : $this->opening($node->node);

            return [$characters, $empty || 0 === ($node->bounds->min ?? 0)];
        }

        if ($node instanceof AlternationNode || $node instanceof ConditionalNode) {
            $characters = [];
            $empty = false;
            foreach ($node instanceof AlternationNode ? $node->alternatives : [$node->yes, $node->no] as $branch) {
                [$found, $branchEmpty] = $this->opening($branch);
                $characters = self::together($characters, $found);
                $empty = $empty || $branchEmpty;
            }

            return [$characters, $empty];
        }

        if ($node instanceof SequenceNode) {
            $characters = [];
            foreach ($node->children as $item) {
                [$found, $empty] = $this->opening($item);
                $characters = self::together($characters, $found);
                if (!$empty) {
                    return [$characters, false];
                }
            }

            return [$characters, true];
        }

        if ($node instanceof AnchorNode || $node instanceof DefineNode || self::isNothing($node)
            || (self::setsNoFirstCharacter($node) && !($node instanceof GroupNode && GroupType::LookaheadPositive === $node->type))) {
            return [[], true];
        }

        if ($node instanceof GroupNode) {
            [$characters, $empty] = $this->opening($node->child);

            // Every match starts as a lookahead there says, where it says.
            return GroupType::LookaheadPositive === $node->type && (null === $characters || $empty) ? [[], true] : [$characters, $empty];
        }

        if ($node instanceof ScriptRunNode && null !== $node->content) {
            return $this->opening($node->content);
        }

        $characters = $this->compared($node instanceof CharClassNode ? $this->classCharacters($node) : \array_slice($this->literal($node), 0, 1));
        if ([] === $characters) {
            return [null, true];
        }

        if (1 === \count($characters) && isset($this->caseless[spl_object_id($node)])) {
            $lower = $characters[0] | 0x20;
            if ($characters[0] >= 0x80 || 0x69 === $lower) {
                $characters[] = ~$characters[0];
            } elseif ($lower >= 0x61 && $lower <= 0x7A) {
                $characters = [$lower, $lower ^ 0x20];
            }
        }

        return [array_fill_keys($characters, true), false];
    }

    /**
     * @param array<int, true>|null $characters
     * @param array<int, true>|null $others
     *
     * @return array<int, true>|null the characters of both, null past two, more than one search covers
     */
    private static function together(?array $characters, ?array $others): ?array
    {
        if (null === $characters || null === $others) {
            return null;
        }

        $characters += $others;

        return \count($characters) > 2 ? null : $characters;
    }

    /**
     * Whether the pattern holds "(*ACCEPT)", anywhere, or anywhere but in an
     * item repeated no time where that may be taken out.
     */
    private function accepts(NodeInterface $node): bool
    {
        if ($node instanceof PcreVerbNode && 'ACCEPT' === $node->name) {
            return true;
        }

        if ($this->withRemovals && $node instanceof QuantifierNode && 0 === $node->bounds?->max) {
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
     *
     * A repeat from zero of what follows the character goes back to the one
     * noted before that item, and leaves none where the item is of those
     * the compiler reads without noting one: "/(?=(?:x|y){0})a\1?(b)?/" and
     * "/(?=(?:x|y){0})ak?/iu" look for "y". With the removals, what stands
     * between the two may go, and the brackets around the item.
     */
    private function opensOnACharacter(NodeInterface $pattern): ?bool
    {
        if ($pattern instanceof AlternationNode) {
            return false;
        }

        $opens = null;
        foreach (self::items($pattern) as $item) {
            if (null === $opens) {
                $opens = $this->itemOpensOnACharacter($item);
                $others = $item instanceof LiteralNode ? \array_slice($this->literal($item), 1) : [];
                if (false === $opens || ([] !== $others && !$this->haveThreeCases($others, $item))) {
                    return $opens;
                }

                continue;
            }

            if ($this->notesNoCharacter($item instanceof QuantifierNode ? $item->node : $item)) {
                if ($item instanceof QuantifierNode && 0 === ($item->bounds->min ?? 0)) {
                    return false;
                }
            } elseif (!$this->withRemovals || !$item instanceof QuantifierNode || 0 !== $item->bounds?->max) {
                return true;
            }
        }

        return $opens;
    }

    /**
     * Whether the compiler reads the item without noting the character set
     * before it: a DEFINE, a reference, a character it may compile as a
     * property of three cases, "$", "^", a verb, a callout, a comment, an
     * option setting; with the removals, a group of nothing else too.
     */
    private function notesNoCharacter(NodeInterface $node): bool
    {
        if ($node instanceof GroupNode) {
            if (GroupType::InlineFlags === $node->type) {
                return self::isNothing($node->child);
            }

            if (!$this->withRemovals || !\in_array($node->type, [GroupType::NonCapturing, GroupType::Atomic], true)) {
                return false;
            }

            foreach (self::items($node->child) as $item) {
                if (!$this->notesNoCharacter($item)) {
                    return false;
                }
            }

            return true;
        }

        $characters = $node instanceof CharClassNode ? $this->classCharacters($node) : $this->literal($node);
        if ([] !== $characters) {
            return (!$node instanceof CharClassNode || 1 === \count($characters)) && $this->haveThreeCases($characters, $node);
        }

        return self::isNothing($node) || $node instanceof DefineNode || $node instanceof BackrefNode || $node instanceof AnchorNode
            || $node instanceof PcreVerbNode || $node instanceof CalloutNode || $node instanceof CommentNode || $node instanceof LimitMatchNode;
    }

    /**
     * Whether each of the characters of the node may compile to a property
     * of three cases or more.
     *
     * @param list<int> $characters
     */
    private function haveThreeCases(array $characters, NodeInterface $node): bool
    {
        return $this->caseSets && isset($this->caseless[spl_object_id($node)]) && [] === array_filter($characters, static fn (int $character): bool => !self::mayHaveThreeCases($character));
    }

    /**
     * Whether the character may be one of three cases or more under UTF or
     * "(*UCP)": "k" and "s" are, some past ASCII, and "i" in Turkish casing.
     */
    private static function mayHaveThreeCases(int $character): bool
    {
        return $character >= 0x80 || \in_array($character | 0x20, [0x69, 0x6B, 0x73], true);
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

        return null !== $first && (!$this->caseSets || !self::mayHaveThreeCases($first));
    }

    /**
     * Notes whether m and J may hold anywhere and which characters and classes
     * i holds for, and returns whether it still holds past the node: an option
     * setting holds to the end of the group it stands in, through the
     * alternatives that follow.
     */
    private function readOptions(NodeInterface $node, bool $caseless): bool
    {
        $children = $node instanceof CharClassNode ? [] : $node->getChildren();
        if ([] === $children) {
            if ($caseless) {
                $this->caseless[spl_object_id($node)] = true;
            }

            return $caseless;
        }

        $within = $caseless;
        if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type) {
            $this->multiline = $this->multiline || str_contains((string) $node->flags, 'm');
            $this->sharesNames = $this->sharesNames || str_contains((string) $node->flags, 'J');
            $flags = InlineFlags::read(InlineFlags::withoutAsciiOptions((string) $node->flags), InlineFlags::LETTERS.'r');
            $within = null === $flags ? $caseless : $flags->inForce('i', $caseless);
            if (self::isNothing($node->child)) {
                return $within;
            }
        }

        foreach ($children as $child) {
            $within = $this->readOptions($child, $within);
        }

        return $node instanceof SequenceNode || $node instanceof AlternationNode ? $within : $caseless;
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
     * be cases of one, or of a negated one that leaves them: PCRE2 compiles
     * it to a class, from which the start-up study takes the one character
     * it holds, as from "[a]".
     * Under UTF a character past ASCII ends the study, and its bytes count
     * for nothing. The class is read without the other case of a letter:
     * under i it holds both, which the study takes as one. An extended
     * class whose characters are not known may hold any: one with a
     * property, or a type or a POSIX class, which the tables of the locale
     * may fill. A negated class is taken to leave more than one with a
     * property, and is read by its characters of ASCII with a type or a
     * POSIX class, which neither UTF nor a locale changes: wider than the
     * study, which reads one that leaves characters past ASCII as none.
     *
     * @return list<int>
     */
    private function charactersHeld(ExtendedCharClassNode|CharClassNode $node): array
    {
        $extended = $node instanceof ExtendedCharClassNode;
        $set = $extended && self::readsTables($node) ? ByteCharSet::unknown() : (new CharSetAnalyzer('', $this->unicode ? '(*UTF)' : '', readsAboveAscii: true))->firstChars($node);
        if ($set->isUnknown()) {
            return $extended ? range(0, 0xFF) : [];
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
