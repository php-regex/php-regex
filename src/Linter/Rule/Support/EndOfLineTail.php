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

namespace PHPRegex\Linter\Rule\Support;

use PHPRegex\Parser\Analysis\ByteCharSet;
use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Analysis\GroupIndex;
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
use PHPRegex\Parser\Node\ScriptRunNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\SubroutineNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\Node\VersionConditionNode;
use PHPRegex\Parser\Text\Bytes;

/**
 * What the items written after an end anchor can match, read generously:
 * each question is answered no only when every way through the items is
 * known to fail. An assertion, a lookaround or a verb that may hold lets
 * the match go on, and so do a reference, a call, an "(*ACCEPT)" and a
 * character set nothing here can read. A rule built on these answers then
 * stays silent rather than call impossible a pattern the engine matches.
 *
 * @internal
 */
final class EndOfLineTail
{
    /**
     * At the anchor, wherever it holds: before a newline or at the end.
     */
    private const HERE = 0;

    /**
     * At the anchor, before the subject's last newline: "\z" fails there.
     */
    private const BEFORE_THE_LAST_NEWLINE = 1;

    /**
     * At the end of the subject, after its last newline: "^", "\A", "\G"
     * and "\b" fail there, a newline being no word character.
     */
    private const AFTER_THE_LAST_NEWLINE = 2;

    /**
     * At the end of the subject, where "\z" holds, or "$" under the D
     * modifier: a lookahead reads nothing there.
     */
    private const AT_THE_END = 3;

    /**
     * Where a reference or a call reads its group: anywhere in the subject,
     * so every assertion may hold.
     */
    private const ANYWHERE = 4;

    /**
     * The ASCII word characters, which are word characters in every mode.
     */
    private const WORD = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz';

    /**
     * The characters a newline of any convention ends with.
     */
    private const NEWLINE_ENDS = "\n\r\0";

    private readonly ByteCharSet $newlineStarts;

    /**
     * The newline finalNewlineStops() reads the items over, and the
     * convention that sets it.
     */
    private string $text = '';

    private string $convention = 'LF';

    /**
     * Whether a reference or a call is being read: its group matched
     * elsewhere, where nothing is known of what stands around it.
     */
    private bool $elsewhere = false;

    /**
     * The groups a reference or a call is being read through, keyed by
     * object id: one inside the group it reads is read no further.
     *
     * @var array<int, true>
     */
    private array $reading = [];

    /**
     * @param string                                        $newline        the newline of the pattern's convention: one character, or
     *                                                                      the characters a newline can start with ("\r\n" under
     *                                                                      "(*ANYCRLF)")
     * @param (\Closure(NodeInterface, string): ?bool)|null $readsCharacter whether an atom whose set the analyzer cannot read reads
     *                                                                      the character; null when that is not known either
     * @param ByteCharSet|null                              $before         the characters the one read just before the anchor can be,
     *                                                                      from lastCharacters(); null when the anchor may stand where
     *                                                                      nothing is known of it
     * @param bool                                          $wordAboveAscii whether a byte above ASCII may be a word character: under u,
     *                                                                      (*UCP) or another locale's tables; PCRE2's own hold none
     * @param ByteCharSet|null                              $words          the bytes that are word characters, every byte read, where
     *                                                                      another locale's tables tell them without UTF nor UCP: under
     *                                                                      glibc's tr_TR.ISO-8859-9, 0xDD is one and 0xD7 is none; null
     *                                                                      where $wordAboveAscii says
     */
    public function __construct(
        private readonly CharSetAnalyzer $analyzer,
        private readonly string $newline,
        private readonly GroupIndex $groups,
        private readonly ?\Closure $readsCharacter = null,
        private readonly ?ByteCharSet $before = null,
        private readonly bool $wordAboveAscii = false,
        private readonly ?ByteCharSet $words = null,
    ) {
        $this->newlineStarts = self::setOf($newline);
    }

    /**
     * The characters the last one the items read can be, read back past
     * the items that read none; an empty set when none reads one, null
     * when that cannot be told: an item that may read nothing, a reference,
     * an alternation.
     *
     * @param array<int, NodeInterface>                              $nodes
     * @param \SplObjectStorage<NodeInterface, CharSetAnalyzer>|null $inForce the analyzer in force at each node, where an
     *                                                                        option setting inside the items changes the
     *                                                                        flags: "(?-i:[^a-z])" reads the class without i
     */
    public static function lastCharacters(array $nodes, CharSetAnalyzer $analyzer, ?\SplObjectStorage $inForce = null): ?ByteCharSet
    {
        foreach (array_reverse($nodes) as $node) {
            if (self::isZeroWidth($node) || ($node instanceof LiteralNode && '' === $node->value)
                || ($node instanceof GroupNode && !NodePredicates::isTransparentGroup($node->type))
            ) {
                continue;
            }

            if ($node instanceof GroupNode) {
                $set = self::lastCharacters([$node->child], $analyzer, $inForce);
                if (null === $set || !$set->isEmpty()) {
                    return $set;
                }

                continue;
            }

            if ($node instanceof SequenceNode) {
                $set = self::lastCharacters($node->children, $analyzer, $inForce);
                if (null === $set || !$set->isEmpty()) {
                    return $set;
                }

                continue;
            }

            if ($node instanceof QuantifierNode) {
                [$min] = QuantifierMath::parseRange($node);

                return 0 === $min ? null : self::lastCharacters([$node->node], $analyzer, $inForce);
            }

            if ($node instanceof DotNode) {
                return ByteCharSet::full();
            }

            if ($node instanceof LiteralNode || (self::readsOneCharacter($node) && !($node instanceof CharTypeNode && \in_array($node->value, ['R', 'X', 'C'], true)))) {
                $set = (null !== $inForce && $inForce->offsetExists($node) ? $inForce[$node] : $analyzer)->lastChars($node);

                return $set->isUnknown() ? null : $set;
            }

            return null;
        }

        return ByteCharSet::empty();
    }

    /**
     * Whether the items may match nothing at the anchor, at the end of the
     * subject when $atTheEnd says the anchor holds there only: a reference
     * to a group that captured nothing, a call of an empty group, or an
     * "(*ACCEPT)" that ends the match before the items that read.
     *
     * @param list<NodeInterface> $nodes
     * @param int                 $from  the place of the first item read: a sequence is given whole, with the
     *                                   place of the item after the anchor, not copied from there for each anchor
     */
    public function canMatchNothingHere(array $nodes, bool $atTheEnd, int $from = 0): bool
    {
        return $this->allMayBeEmpty($nodes, $atTheEnd ? self::AT_THE_END : self::HERE, false, $from);
    }

    /**
     * Whether the node may match nothing wherever it stands: every
     * assertion may hold, a reference or a call may read a group that
     * matched nothing.
     */
    public function canMatchNothingAnywhere(NodeInterface $node): bool
    {
        return $this->mayBeEmpty($node, self::ANYWHERE, true);
    }

    /**
     * Whether the items may match nothing at the end of the subject, after
     * the last newline a "$" or "\Z" before them let through.
     *
     * @param list<NodeInterface> $nodes
     */
    public function canMatchNothingAtTheEnd(array $nodes): bool
    {
        return $this->allMayBeEmpty($nodes, self::AFTER_THE_LAST_NEWLINE, false);
    }

    /**
     * Whether the items may match a string that starts with a newline, or
     * nothing: the continuation a multiline "$" allows before any line end
     * or at the end. Every item before the one that reads the newline may
     * match nothing.
     *
     * @param list<NodeInterface> $nodes
     * @param int                 $from  the place of the first item read
     */
    public function canStartWithNewline(array $nodes, bool $dotAll, int $from = 0): bool
    {
        return $this->sequenceMayStartWithNewline($nodes, $dotAll, true, $from);
    }

    /**
     * Whether the items as a whole may match exactly the newline: the
     * continuation "$" without the m modifier and "\Z" allow before the
     * subject's last newline. The items before the one that reads it may
     * match nothing there, and the items after it at the end.
     *
     * @param array<int, NodeInterface> $nodes
     * @param int                       $from  the place of the first item read
     */
    public function canMatchTheLastNewline(array $nodes, bool $dotAll, int $from = 0): bool
    {
        $nodes = array_values($nodes);
        $count = \count($nodes);

        // Where the items after a candidate stop matching nothing: the first
        // one after it that may not, or one that may end the match there.
        // Found once for the run of candidates before it, so that a tail of
        // thousands of items stays linear.
        $stop = -1;
        $stopEndsIt = false;

        // Every item before the current one matches nothing.
        for ($index = $from; $index < $count; $index++) {
            $node = $nodes[$index];
            if (NodePredicates::holdsAccept($node)) {
                return true;
            }

            if (NodePredicates::isStandaloneInlineFlagsGroup($node)) {
                $dotAll = self::dotAllAfter($node, $dotAll);

                continue;
            }

            if ($this->mayBeTheNewline($node, $dotAll)) {
                if ($index >= $stop) {
                    $stop = $index + 1;
                    while ($stop < $count && !NodePredicates::holdsAccept($nodes[$stop]) && $this->mayBeEmpty($nodes[$stop], self::AFTER_THE_LAST_NEWLINE, $dotAll)) {
                        $stop++;
                    }
                    $stopEndsIt = $stop === $count || NodePredicates::holdsAccept($nodes[$stop]);
                }

                if ($stopEndsIt) {
                    return true;
                }
            }

            if (!$this->mayBeEmpty($node, self::BEFORE_THE_LAST_NEWLINE, $dotAll)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Where the items may stop when they read the newline that ends the
     * subject where a newline may be longer than one character: "\r\n"
     * under "(*CRLF)", "\r\n", "\r" or "\n" under "(*ANYCRLF)", the
     * continuation "$" without the m modifier and "\Z" allow before it.
     * Each item is read over the newline at each place it may start, what
     * stands around that place known: the character read before the
     * anchor, the newline, the end of the subject. An item nothing here
     * reads may stop anywhere after where it starts.
     *
     * @param list<NodeInterface> $nodes
     * @param int                 $from    the place of the first item read
     * @param bool|null           $accepts whether an item read holds an "(*ACCEPT)", where the caller knows
     *                                     it of the sequence; null to look for one
     *
     * @return array{bool, bool} whether they may stop before the end of the subject, and at it
     */
    public function finalNewlineStops(array $nodes, string $convention, bool $dotAll, int $from = 0, ?bool $accepts = null): array
    {
        if ($accepts ?? self::anyHoldsAccept(\array_slice($nodes, $from))) {
            return [true, true];
        }

        $this->convention = $convention;
        $inside = false;
        $atTheEnd = false;
        foreach ('CRLF' === $convention ? ["\r\n"] : ["\r\n", "\r", "\n"] as $newline) {
            $this->text = $newline;
            $stops = $this->stopsOfSequence($nodes, [0 => true], $dotAll, $from);
            $atTheEnd = $atTheEnd || isset($stops[\strlen($newline)]);
            unset($stops[\strlen($newline)]);
            $inside = $inside || [] !== $stops;
        }

        return [$inside, $atTheEnd];
    }

    /**
     * @param list<NodeInterface> $nodes
     */
    private static function anyHoldsAccept(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (NodePredicates::holdsAccept($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The places in the newline the items may stop at, started at each of
     * $starts in turn; the items from $from on, read no further than where
     * no start is left.
     *
     * @param list<NodeInterface> $nodes
     * @param array<int, true>    $starts
     *
     * @return array<int, true>
     */
    private function stopsOfSequence(array $nodes, array $starts, bool $dotAll, int $from = 0): array
    {
        for ($index = $from, $count = \count($nodes); $index < $count && [] !== $starts; $index++) {
            $node = $nodes[$index];
            if (NodePredicates::isStandaloneInlineFlagsGroup($node)) {
                $dotAll = self::dotAllAfter($node, $dotAll);

                continue;
            }

            $stops = [];
            foreach (array_keys($starts) as $start) {
                $stops += $this->stops($node, $start, $dotAll);
            }
            $starts = $stops;
        }

        return $starts;
    }

    /**
     * The places in the newline the node may stop at, started at $at.
     *
     * @return array<int, true>
     */
    private function stops(NodeInterface $node, int $at, bool $dotAll): array
    {
        $length = \strlen($this->text);
        $here = [$at => true];

        if ($node instanceof LiteralNode) {
            return '' === $node->value || substr($this->text, $at, \strlen($node->value)) === $node->value ? [$at + \strlen($node->value) => true] : [];
        }

        if ($node instanceof DotNode || ($node instanceof CharTypeNode && 'N' === $node->value)) {
            return $at < $length && (($node instanceof DotNode && $dotAll) || !$this->lineEndsAfter($at)) ? [$at + 1 => true] : [];
        }

        if ($node instanceof CharTypeNode && 'R' === $node->value) {
            return ("\r\n" === substr($this->text, $at) ? [$at + 2 => true] : []) + ($at < $length ? [$at + 1 => true] : []);
        }

        if (self::readsOneCharacter($node) && !($node instanceof CharTypeNode && 'X' === $node->value)) {
            return $at < $length && $this->atomReadsCharacter($node, $this->text[$at]) ? [$at + 1 => true] : [];
        }

        if ($node instanceof AnchorNode) {
            return ('^' === $node->value ? $at < $length && $this->lineEndsBefore($at) : $at === $length || $this->lineEndsAfter($at)) ? $here : [];
        }

        if ($node instanceof AssertionNode) {
            return match ($node->value) {
                'z' => $at === $length,
                'Z' => $at === $length || $this->lineEndsAfter($at),
                'A', 'G' => 0 === $at && null === $this->before,
                // A newline is no word character, nor is the end.
                'b' => 0 === $at,
                default => true,
            } ? $here : [];
        }

        if ($node instanceof PcreVerbNode) {
            return NodePredicates::alwaysFails($node) ? [] : $here;
        }

        if ($node instanceof QuantifierNode) {
            // Each turn stops no earlier than it starts, so within a few turns
            // over a newline of two characters the places stop moving: every
            // turn after, up to the least count included, stops there too.
            [$min, $max] = QuantifierMath::parseRange($node);
            $stops = 0 === $min ? $here : [];
            $starts = $here;
            for ($count = 1; [] !== $starts && (null === $max || $count <= $max); $count++) {
                $next = $this->stopsOfSequence([$node->node], $starts, $dotAll);
                ksort($next);
                if ($count >= $min || $next === $starts) {
                    $stops += $next;
                }

                if ($next === $starts) {
                    break;
                }
                $starts = $next;
            }

            return $stops;
        }

        if ($node instanceof GroupNode) {
            if (NodePredicates::alwaysFails($node)) {
                return [];
            }

            return NodePredicates::isConsuming($node) ? $this->stops($node->child, $at, self::dotAllInside($node, $dotAll)) : $here;
        }

        if ($node instanceof AlternationNode) {
            $stops = [];
            foreach ($node->alternatives as $alternative) {
                $stops += $this->stops($alternative, $at, $dotAll);
                $dotAll = self::dotAllAfter($alternative, $dotAll);
            }

            return $stops;
        }

        if ($node instanceof SequenceNode) {
            return $this->stopsOfSequence($node->children, $here, $dotAll);
        }

        if ($node instanceof ConditionalNode) {
            return $this->stops($node->yes, $at, $dotAll) + $this->stops($node->no, $at, $dotAll);
        }

        // What reads nothing stops where it starts; a reference, a call, a
        // script run, "\X" anywhere on.
        return self::isZeroWidth($node) ? $here : array_fill_keys(range($at, $length), true);
    }

    /**
     * Whether a line ends just before the place, where "^" under m holds:
     * at the start of the newline, the character read before the anchor
     * says; inside it, a "\r" ends a line under "(*ANYCRLF)" and nothing
     * short of "\r\n" does under "(*CRLF)".
     */
    private function lineEndsBefore(int $at): bool
    {
        if (0 === $at) {
            return null === $this->before || $this->before->intersects(self::setOf("\r\n"));
        }

        return 'CRLF' !== $this->convention;
    }

    /**
     * Whether a newline starts at the place, short of the end: "$" holds
     * there, and a dot reads the character only under s. "\r\n" under
     * "(*CRLF)", either of its characters under "(*ANYCRLF)".
     */
    private function lineEndsAfter(int $at): bool
    {
        return 'CRLF' === $this->convention ? "\r\n" === substr($this->text, $at) : true;
    }

    /**
     * Whether the atom may read the character: from the set the analyzer
     * reads, else as the caller's question answers, else yes.
     */
    private function atomReadsCharacter(NodeInterface $atom, string $character): bool
    {
        $set = $this->analyzer->firstChars($atom);
        if (!$set->isUnknown()) {
            return $set->intersects(ByteCharSet::fromChar($character));
        }

        return null === $this->readsCharacter || false !== ($this->readsCharacter)($atom, $character);
    }

    /**
     * @param list<NodeInterface> $nodes
     * @param int                 $from  the place of the first item read
     */
    private function allMayBeEmpty(array $nodes, int $where, bool $dotAll, int $from = 0): bool
    {
        for ($index = $from, $count = \count($nodes); $index < $count; $index++) {
            $node = $nodes[$index];
            if (NodePredicates::holdsAccept($node)) {
                return true;
            }

            if (!$this->mayBeEmpty($node, $where, $dotAll)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the node may match the empty string where $where says.
     */
    private function mayBeEmpty(NodeInterface $node, int $where, bool $dotAll): bool
    {
        if ($this->elsewhere) {
            $where = self::ANYWHERE;
        }

        if ($node instanceof LiteralNode) {
            return '' === $node->value;
        }

        if ($node instanceof DotNode || self::readsOneCharacter($node)) {
            return false;
        }

        if ($node instanceof AnchorNode) {
            return '^' !== $node->value || $this->circumflexMayHold($where);
        }

        if ($node instanceof AssertionNode) {
            return match ($node->value) {
                'z' => self::BEFORE_THE_LAST_NEWLINE !== $where,
                'A', 'G' => $this->nothingReadBefore($where),
                'b' => $this->boundaryMayHold($where, true),
                'B' => $this->boundaryMayHold($where, false),
                default => true,
            };
        }

        if ($node instanceof PcreVerbNode) {
            return !NodePredicates::alwaysFails($node);
        }

        if ($node instanceof QuantifierNode) {
            [$min] = QuantifierMath::parseRange($node);

            return 0 === $min || $this->mayBeEmpty($node->node, $where, $dotAll);
        }

        if ($node instanceof GroupNode) {
            return $this->groupMayBeEmpty($node, $where, $dotAll);
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if ($this->mayBeEmpty($alternative, $where, $dotAll)) {
                    return true;
                }
                $dotAll = self::dotAllAfter($alternative, $dotAll);
            }

            return false;
        }

        if ($node instanceof SequenceNode) {
            return $this->allMayBeEmpty($node->children, $where, $dotAll);
        }

        if ($node instanceof ConditionalNode) {
            return $this->mayBeEmpty($node->yes, $where, $dotAll) || $this->mayBeEmpty($node->no, $where, $dotAll);
        }

        if ($node instanceof ScriptRunNode) {
            return null === $node->content || $this->mayBeEmpty($node->content, $where, $dotAll);
        }

        if ($node instanceof BackrefNode || $node instanceof SubroutineNode) {
            return $this->anyGroupRead($node, fn (GroupNode $group): bool => $this->mayBeEmpty($group->child, self::ANYWHERE, $dotAll));
        }

        // A keep, a comment, a callout or a DEFINE matches nothing and holds;
        // a node read nowhere else may.
        return true;
    }

    /**
     * "\A" and "\G" hold only where nothing of the match was read: never
     * after the last newline, nor after a character read before the anchor.
     */
    private function nothingReadBefore(int $where): bool
    {
        return self::ANYWHERE === $where || (self::AFTER_THE_LAST_NEWLINE !== $where && null === $this->before);
    }

    /**
     * "^" holds at the start, or after a newline under the m modifier, which
     * this does not follow; never after the subject's last newline.
     */
    private function circumflexMayHold(int $where): bool
    {
        return match ($where) {
            self::ANYWHERE => true,
            self::AFTER_THE_LAST_NEWLINE => false,
            self::AT_THE_END => null === $this->before,
            default => null === $this->before || $this->before->intersects(self::setOf(self::NEWLINE_ENDS)),
        };
    }

    /**
     * "\b" holds between a word character and another kind, "\B" between
     * two of a kind. After the anchor stands a newline or the end, neither
     * a word character, so the character before decides.
     */
    private function boundaryMayHold(int $where, bool $boundary): bool
    {
        if (self::ANYWHERE === $where) {
            return true;
        }

        if (self::AFTER_THE_LAST_NEWLINE === $where) {
            return !$boundary;
        }

        if (null === $this->before) {
            return true;
        }

        // Where another locale's tables tell the word characters, every byte
        // read, a byte is one or not as they say: "\B" holds after a byte
        // they leave out.
        if (null !== $this->words) {
            return $boundary
                ? $this->before->intersects($this->words)
                : $this->before->intersect($this->words)->ranges() !== $this->before->ranges();
        }

        // A byte above ASCII, a literal written as it is, is no word
        // character under PCRE2's own tables, and may be one or not under
        // u, (*UCP) or another locale's.
        $word = self::setOf(self::WORD);
        $aboveAscii = ByteCharSet::fromBytes(0x80, 0xFF);
        $others = $word->complement()->union($aboveAscii);

        return $this->before->intersects(match (true) {
            !$boundary => $others,
            $this->wordAboveAscii => $word->union($aboveAscii),
            default => $word,
        });
    }

    private static function setOf(string $characters): ByteCharSet
    {
        $set = ByteCharSet::empty();
        foreach (Bytes::split($characters) as $character) {
            $set = $set->union(ByteCharSet::fromChar($character));
        }

        return $set;
    }

    /**
     * A lookahead before a newline may hold when what it reads may start
     * with one, or may be empty; at the end of the subject only when it may
     * be empty. A lookbehind there may hold when what it reads may end with
     * the newline, or may be empty; before the newline, as a negative
     * lookaround that is not empty, it may hold.
     */
    private function groupMayBeEmpty(GroupNode $group, int $where, bool $dotAll): bool
    {
        if (NodePredicates::isTransparentGroup($group->type)) {
            return $this->mayBeEmpty($group->child, $where, self::dotAllInside($group, $dotAll));
        }

        if (NodePredicates::alwaysFails($group)) {
            return false;
        }

        if (self::ANYWHERE === $where) {
            return true;
        }

        if (GroupType::LookaheadPositive === $group->type) {
            return $this->mayBeEmpty($group->child, $where, $dotAll)
                || (self::AFTER_THE_LAST_NEWLINE !== $where && self::AT_THE_END !== $where && $this->mayStartWithNewline($group->child, $dotAll));
        }

        if (GroupType::LookbehindPositive === $group->type && self::AFTER_THE_LAST_NEWLINE === $where) {
            return $this->mayBeEmpty($group->child, self::HERE, true) || $this->mayEndWithNewline($group->child);
        }

        return true;
    }

    /**
     * Whether the node may match a string that starts with a newline.
     */
    private function mayStartWithNewline(NodeInterface $node, bool $dotAll): bool
    {
        return $this->edgeMayBeNewline($node, $dotAll, true);
    }

    /**
     * Whether the node may match a string that ends with a newline. The
     * inline flags are not followed backwards: a dot may read one.
     */
    private function mayEndWithNewline(NodeInterface $node): bool
    {
        return $this->edgeMayBeNewline($node, true, false);
    }

    /**
     * Whether the node may match a string whose first character, or last
     * one, is a newline.
     */
    private function edgeMayBeNewline(NodeInterface $node, bool $dotAll, bool $first): bool
    {
        if ($node instanceof LiteralNode) {
            return '' !== $node->value && $this->newlineStarts->intersects(ByteCharSet::fromChar($first ? $node->value[0] : $node->value[-1]));
        }

        if ($node instanceof DotNode) {
            return $dotAll;
        }

        if (self::readsOneCharacter($node)) {
            return $this->atomReads($node);
        }

        if ($node instanceof QuantifierNode) {
            [, $max] = QuantifierMath::parseRange($node);

            return 0 !== $max && $this->edgeMayBeNewline($node->node, $dotAll, $first);
        }

        if ($node instanceof GroupNode) {
            return NodePredicates::isTransparentGroup($node->type)
                && $this->edgeMayBeNewline($node->child, self::dotAllInside($node, $dotAll), $first);
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if ($this->edgeMayBeNewline($alternative, $dotAll, $first)) {
                    return true;
                }
                $dotAll = self::dotAllAfter($alternative, $dotAll);
            }

            return false;
        }

        if ($node instanceof SequenceNode) {
            return $first
                ? $this->sequenceMayStartWithNewline($node->children, $dotAll, false)
                : $this->sequenceMayEndWithNewline($node->children);
        }

        if ($node instanceof ConditionalNode) {
            return $this->edgeMayBeNewline($node->yes, $dotAll, $first) || $this->edgeMayBeNewline($node->no, $dotAll, $first);
        }

        if ($node instanceof ScriptRunNode) {
            return null !== $node->content && $this->edgeMayBeNewline($node->content, $dotAll, $first);
        }

        if ($node instanceof BackrefNode || $node instanceof SubroutineNode) {
            return $this->anyGroupRead($node, fn (GroupNode $group): bool => $this->edgeMayBeNewline($group->child, true, $first));
        }

        return !self::isZeroWidth($node);
    }

    /**
     * Whether the items may match a string that starts with a newline, or
     * nothing when $orNothing says so; an "(*ACCEPT)" ends the match where
     * it stands.
     *
     * @param list<NodeInterface> $nodes
     * @param int                 $from  the place of the first item read
     */
    private function sequenceMayStartWithNewline(array $nodes, bool $dotAll, bool $orNothing, int $from = 0): bool
    {
        for ($index = $from, $count = \count($nodes); $index < $count; $index++) {
            $node = $nodes[$index];
            if (NodePredicates::isStandaloneInlineFlagsGroup($node)) {
                $dotAll = self::dotAllAfter($node, $dotAll);

                continue;
            }

            if (NodePredicates::holdsAccept($node) || $this->mayStartWithNewline($node, $dotAll)) {
                return true;
            }

            if (!$this->mayBeEmpty($node, self::HERE, $dotAll)) {
                return false;
            }
        }

        return $orNothing;
    }

    /**
     * Whether the items may match a string that ends with a newline, read
     * from the last one back.
     *
     * @param array<int, NodeInterface> $nodes
     */
    private function sequenceMayEndWithNewline(array $nodes): bool
    {
        foreach (array_reverse($nodes) as $node) {
            if (NodePredicates::holdsAccept($node) || $this->mayEndWithNewline($node)) {
                return true;
            }

            if (!$this->mayBeEmpty($node, self::HERE, true)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether the node may match exactly the newline.
     */
    private function mayBeTheNewline(NodeInterface $node, bool $dotAll): bool
    {
        if ($node instanceof LiteralNode) {
            return $this->newline === $node->value;
        }

        if ($node instanceof DotNode) {
            return $dotAll;
        }

        if (self::readsOneCharacter($node)) {
            return 1 === \strlen($this->newline) && $this->atomReads($node);
        }

        if ($node instanceof QuantifierNode) {
            [$min, $max] = QuantifierMath::parseRange($node);

            return 0 !== $max
                && $this->mayBeTheNewline($node->node, $dotAll)
                && ($min <= 1
                    || $this->mayBeEmpty($node->node, self::BEFORE_THE_LAST_NEWLINE, $dotAll)
                    || $this->mayBeEmpty($node->node, self::AFTER_THE_LAST_NEWLINE, $dotAll));
        }

        if ($node instanceof GroupNode) {
            return NodePredicates::isTransparentGroup($node->type)
                && $this->mayBeTheNewline($node->child, self::dotAllInside($node, $dotAll));
        }

        if ($node instanceof AlternationNode) {
            foreach ($node->alternatives as $alternative) {
                if ($this->mayBeTheNewline($alternative, $dotAll)) {
                    return true;
                }
                $dotAll = self::dotAllAfter($alternative, $dotAll);
            }

            return false;
        }

        if ($node instanceof SequenceNode) {
            return $this->canMatchTheLastNewline($node->children, $dotAll);
        }

        if ($node instanceof ConditionalNode) {
            return $this->mayBeTheNewline($node->yes, $dotAll) || $this->mayBeTheNewline($node->no, $dotAll);
        }

        if ($node instanceof ScriptRunNode) {
            return null !== $node->content && $this->mayBeTheNewline($node->content, $dotAll);
        }

        if ($node instanceof BackrefNode || $node instanceof SubroutineNode) {
            return $this->anyGroupRead($node, fn (GroupNode $group): bool => $this->mayBeTheNewline($group->child, true));
        }

        return !self::isZeroWidth($node);
    }

    /**
     * Whether the atom may read a newline character: from the set the
     * analyzer reads, else as the caller's question answers, else yes.
     */
    private function atomReads(NodeInterface $atom): bool
    {
        $set = $this->analyzer->firstChars($atom);
        if (!$set->isUnknown()) {
            return $set->intersects($this->newlineStarts);
        }

        if (null === $this->readsCharacter) {
            return true;
        }

        foreach (Bytes::split($this->newline) as $character) {
            if (false !== ($this->readsCharacter)($atom, $character)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether some group the reference may name, or the call may run,
     * passes the test; yes when the index tells no group, or when the
     * group is one being read through already.
     *
     * @param \Closure(GroupNode): bool $test
     */
    private function anyGroupRead(BackrefNode|SubroutineNode $node, \Closure $test): bool
    {
        $groups = $node instanceof BackrefNode ? $this->groups->groupsReferencedBy($node) : $this->groups->groupsCalledBy($node);
        if ([] === $groups) {
            return true;
        }

        foreach ($groups as $group) {
            $id = spl_object_id($group);
            if ($this->reading[$id] ?? false) {
                return true;
            }

            $this->reading[$id] = true;
            $elsewhere = $this->elsewhere;
            $this->elsewhere = true;

            try {
                if ($test($group)) {
                    return true;
                }
            } finally {
                unset($this->reading[$id]);
                $this->elsewhere = $elsewhere;
            }
        }

        return false;
    }

    /**
     * An atom of one character whose set the analyzer may read.
     */
    private static function readsOneCharacter(NodeInterface $node): bool
    {
        return $node instanceof CharLiteralNode
            || $node instanceof ControlCharNode
            || $node instanceof CharClassNode
            || $node instanceof CharTypeNode
            || $node instanceof ExtendedCharClassNode
            || $node instanceof UnicodePropNode
            || $node instanceof PosixClassNode;
    }

    /**
     * Whether the node reads no character wherever it stands.
     */
    private static function isZeroWidth(NodeInterface $node): bool
    {
        return $node instanceof AnchorNode
            || $node instanceof AssertionNode
            || $node instanceof KeepNode
            || $node instanceof CommentNode
            || $node instanceof CalloutNode
            || $node instanceof PcreVerbNode
            || $node instanceof LimitMatchNode
            || $node instanceof DefineNode
            || $node instanceof VersionConditionNode;
    }

    /**
     * Whether a dot reads a newline after the node: a "(?s)" holds for the
     * items after it, and one in an alternative for the alternatives after
     * its own.
     */
    private static function dotAllAfter(NodeInterface $node, bool $dotAll): bool
    {
        return str_contains(FlagScope::flagsAfter($node, $dotAll ? 's' : ''), 's');
    }

    private static function dotAllInside(GroupNode $group, bool $dotAll): bool
    {
        return str_contains(FlagScope::flagsInside($group, $dotAll ? 's' : ''), 's');
    }
}
