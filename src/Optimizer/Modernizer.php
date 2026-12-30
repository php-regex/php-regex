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

namespace PHPRegex\Optimizer;

use PHPRegex\Automata\Transform\AssertedFirstCharacter;
use PHPRegex\Automata\Transform\AutoPossession;
use PHPRegex\Automata\Transform\JitMisreading;
use PHPRegex\Automata\Transform\RepeatedCasePair;
use PHPRegex\Automata\Transform\RunInAtomicGroup;
use PHPRegex\Automata\Transform\ZeroRepeatReading;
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
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\WordEdge;

/**
 * Modernizes legacy or messy regular expressions into clean, concise PCRE2-compliant patterns.
 *
 * @extends AbstractNodeVisitor<NodeInterface>
 */
final class Modernizer extends AbstractNodeVisitor
{
    /**
     * The code points "\s" matches without Unicode properties.
     */
    private const SPACES = [9, 10, 11, 12, 13, 32];

    /**
     * Whether "\s" and "\d" read Unicode properties: "/u", or "(*UCP)".
     */
    private bool $unicodeProperties = false;

    /**
     * Whether the pattern reads UTF-8 characters, under "/u".
     */
    private bool $utf = false;

    /**
     * The tree of the pattern being modernized, as written, when it holds an
     * atomic group or a possessive repeat of a group that may match
     * nothing: only there do the brackets decide which repeats PCRE2 makes
     * possessive, and taking a group out never makes such a group.
     */
    private ?NodeInterface $pattern = null;

    /**
     * The flags of the pattern being modernized: under "U" the repeats
     * written lazy are the ones PCRE2 may make possessive.
     */
    private string $flags = '';

    /**
     * The delimiter of the pattern being modernized: a modern spelling
     * that holds it, "\g{1}" under "}", would end the pattern there.
     */
    private string $delimiter = '/';

    /**
     * Whether the brackets of a group of the pattern being modernized may
     * decide which repeats PCRE2 makes possessive as if the byte 0xFF were
     * no word character, read under the tables of any locale, whichever one
     * is known.
     */
    private bool $bracketsDecideBesideLastByte = false;

    /**
     * Whether the brackets of a group of the pattern being modernized may
     * decide which repeats PCRE2 makes possessive as if "\S" shared no
     * character with "\h" or "\v", read under the tables of any locale,
     * whichever one is known.
     */
    private bool $bracketsDecideBesideNonSpace = false;

    /**
     * Whether the brackets of a group of the pattern being modernized may
     * decide which repeats PCRE2 makes possessive as if a property shared
     * no character with another, read on the target's release, or on any
     * where none is given.
     */
    private bool $bracketsDecideBesideProperty = false;

    /**
     * The LC_CTYPE locale the pattern runs under, when it is known: "\s"
     * stands for "[\t\n\x0B\f\r ]" under "C" and "POSIX" only.
     */
    private readonly ?string $locale;

    /**
     * Whether the pattern may run under a JIT that may go on through a
     * branch an atomic group never tried, as that of PCRE2 10.35 to 10.42,
     * which PHP 7.4.12 to 8.3 bundle, does: the target names such a release, or
     * none.
     */
    private readonly bool $runInAtomicGroupMisread;

    /**
     * Whether the pattern may run under a JIT that keeps what the groups of
     * a possessive repeat took at an earlier start, as that of PCRE2 10.32
     * to 10.42 does: the target names such a release, or none.
     */
    private readonly bool $possessiveGroupsKept;

    /**
     * The PHP, the PCRE2 and the locale the pattern runs under, when known.
     */
    private readonly ?PcreTarget $target;

    /**
     * @param PcreTarget|null $target the PHP, the PCRE2 and the locale the pattern runs under; null, the release
     *                                and the locale unknown, writes no "\s" and leaves as written what the JIT
     *                                of any release may misread, but for another spelling of it
     */
    public function __construct(?PcreTarget $target = null)
    {
        $this->target = $target;
        $this->locale = $target?->locale;
        $this->runInAtomicGroupMisread = null === $target || !$target->supports(PcreFeature::AtomicGroupLeftOnceABranchMatched);
        $this->possessiveGroupsKept = null === $target || !$target->supports(PcreFeature::PossessiveRepeatGroupsClearedEachStart);
    }

    #[\Override]
    public function visitRegex(RegexNode $node)
    {
        // Inside a part a call runs that repeats something (see
        // AutoPossession::repeatingPartsACallRuns()), PCRE2's JIT misses
        // matches of a repeat it makes possessive, and how the whole pattern
        // is written decides which: "/(a+b)c(?1)d/" finds nothing in
        // "abcabcabd" with the JIT, where "/((?:a)+b)c(?1)d/" and
        // "/(?:x){0}(a+b)c(?1)d/" find "abcabd", and "/(\d+b)c(?1)d/" nothing
        // in "1bc1bc1bd", where "/([0-9]+b)c(?1)d/" finds "1bc1bd"; so, up to
        // 10.49, does a pattern that calls itself whole. So,
        // before PCRE2 10.44, does an atomic group, or a group repeated
        // possessively, that holds a character repeated without an upper
        // bound (see RunInAtomicGroup): the JIT of 10.35 to 10.42 may go on
        // through a branch the group never tried, unless the character is
        // written as a group. So, with the JIT and without,
        // does a group repeated no time that moves where a match may start
        // (see ZeroRepeatReading::movesTheStart()): "/(?:)(?:x|.*){0}a/"
        // finds "a" in "ba", where "/(?:x|.*){0}a/" finds nothing. So, with
        // the JIT and without, does a "(*COMMIT)" that runs before the first
        // character read (see AssertedFirstCharacter::startShows()):
        // "/(*COMMIT:c)(?=a)\w/" finds "a" in "ba", where
        // "/(?:)(*COMMIT:c)(?=a)\w/" finds nothing. Such a
        // pattern is left as written. So is one under a ")" delimiter: its
        // only groups are word edges written "[[:<:]]" or "[[:>:]]", which
        // spelled "\b(?=\w)" would end the pattern. So is one with word edges
        // under "=" or "?", which "\b(*pla:\w)" spells from PCRE2 10.33, and
        // under an option that keeps "\w" to ASCII: "/(?aW)é[[:>:]]/u" finds
        // "é" in "éa", where "/(?aW)é\b(?<=\w)/u" finds nothing.
        if (')' === $node->delimiter
            || (null !== WordEdge::sourceOf($node) && (RewriteHazards::keepsWordsToAscii($node)
                || (\in_array($node->delimiter, ['=', '?'], true) && true !== $this->target?->supports(PcreFeature::AlphabeticAssertionNames))))
            || [] !== AutoPossession::repeatingPartsACallRuns($node->pattern, $this->target)
            || ZeroRepeatReading::movesTheStart($node->pattern)
            || AssertedFirstCharacter::startShows($node)
            || $this->mayMissAnAssertedCharacter($node, $node->pattern)
            || ($this->runInAtomicGroupMisread && null !== RunInAtomicGroup::misread($node->pattern, $node->flags, groupsTaken: true))) {
            return $node;
        }

        $this->unicodeProperties = UnicodeProperties::on($node);
        $this->utf = str_contains($node->flags, 'u');
        $this->pattern = [] !== AutoPossession::shape($node->pattern, false) ? $node->pattern : null;
        $this->flags = $node->flags;
        $this->delimiter = $node->delimiter;
        $this->bracketsDecideBesideLastByte = AutoPossession::bracketsDecideBesideLastByte($node->pattern, $node->flags, null);
        $this->bracketsDecideBesideNonSpace = AutoPossession::bracketsDecideBesideNonSpace($node->pattern, $node->flags, $node->source ?? '', null);
        $this->bracketsDecideBesideProperty = AutoPossession::bracketsDecideBesideProperty($node->pattern, $node->flags, $node->source ?? '', $this->target);

        $modern = $node->pattern->accept($this);
        if ($this->mayMissAnAssertedCharacter($node, $modern)) {
            return $node;
        }

        $modern = new RegexNode(
            $modern,
            $node->flags,
            $node->delimiter,
            $node->getStartPosition(),
            $node->getEndPosition(),
        );

        // Without the brackets of "(?:\d)+" the JIT of the target may lose a
        // match: from PCRE2 10.35 to 10.42 "/(?:19|1)(?:\d)+99/" finds
        // "1999", and "/(?:19|1)\d+99/" nothing.
        return JitMisreading::mayLoseAMatch($node, static fn (): RegexNode => $modern, $this->target) ? $node : $modern;
    }

    #[\Override]
    public function visitCharClass(CharClassNode $node)
    {
        $parts = $node->expression instanceof AlternationNode
            ? $node->expression->alternatives
            : [$node->expression];
        $shorthand = !$node->isNegated && !$this->unicodeProperties;

        // "\d" matches the ten ASCII digits under every locale, as C's
        // isdigit() does; with Unicode properties it matches every decimal
        // digit, as U+0663.
        if ($shorthand && 1 === \count($parts) && $parts[0] instanceof RangeNode) {
            $range = $parts[0];
            if ($range->start instanceof LiteralNode && $range->end instanceof LiteralNode
                && '0' === $range->start->value && '9' === $range->end->value) {
                return new CharTypeNode('d', $node->getStartPosition(), $node->getEndPosition());
            }
        }

        // "\s" matches HT, LF, VT, FF, CR and the space, and nothing else, on
        // every PCRE2 release under the C locale. Without Unicode properties
        // PHP builds its table from LC_CTYPE once a program calls
        // setlocale(), where most locales give it the no-break space, byte
        // 0xA0; with them, under "/u" or "(*UCP)", it matches U+00A0 too.
        if ($shorthand && \in_array($this->locale, ['C', 'POSIX'], true) && self::SPACES === $this->codePoints($parts)) {
            return new CharTypeNode('s', $node->getStartPosition(), $node->getEndPosition());
        }

        // For other cases, keep as is but modernize parts
        $modernizedParts = array_map(fn (NodeInterface $part): NodeInterface => $part->accept($this), $parts);
        $expression = 1 === \count($modernizedParts)
            ? $modernizedParts[0]
            : new AlternationNode($modernizedParts, $node->getStartPosition(), $node->getEndPosition());

        return new CharClassNode($expression, $node->isNegated, $node->getStartPosition(), $node->getEndPosition());
    }

    #[\Override]
    public function visitLiteral(LiteralNode $node): NodeInterface
    {
        // Literal values are already decoded; the printer handles escaping.
        return $node;
    }

    #[\Override]
    public function visitGroup(GroupNode $node): NodeInterface
    {
        $child = $node->child->accept($this);

        // Alternations need their group to keep surrounding sequence items
        // (including anchors) bound to every alternative when printed, and
        // an option set with no colon, "(?i)", holds to the end of the group
        // it stands in: unwrapped, "(?:(?i)a)b" would read "b" without case.
        // PCRE2 makes a character repeated before a possessive or atomic
        // group that may match nothing possessive, as if the group could
        // not be skipped, and the brackets decide which: "/a+(?:b)?+a/"
        // finds nothing in "aa", where "/a+b?+a/" finds it. It reads them on
        // its way from the repeat to that group, no further than the first
        // character that must be there: "(?:b)" in "/a+x(?:b)?+a/" goes, as
        // does "(?:)" in "/a+(?:)(?:b|c)?+a/", outside that group. So do the
        // brackets beside a repeat it makes possessive as if the byte 0xFF
        // were no word character: under fr_FR.ISO8859-1 "/(?:\xFF)+\w/"
        // finds "\xFF\xFF", "/\xFF+\w/" nothing. And those beside a repeat
        // it makes possessive as if "\S" shared no character with "\h" or
        // "\v": under C's tables "/^(?:\v)+\S\z/" finds "\x85\x85",
        // "/^\v+\S\z/" nothing. And those beside a repeat it makes
        // possessive as if a property shared no character with another:
        // "/^(?:\w)+\p{Pc}$/u" finds "a_", "/^\w+\p{Pc}$/u" nothing.
        if (self::isPlain($node) && !$child instanceof AlternationNode && !FlagRewrites::setsOption($child)
            && (null === $this->pattern || !AutoPossession::groupDecides($this->pattern, $node, $this->flags) || !AutoPossession::groupDecidesBesideARepeat($this->pattern, $node, $this->flags))
            && !$this->bracketsDecideBesideLastByte && !$this->bracketsDecideBesideNonSpace && !$this->bracketsDecideBesideProperty) {
            return $child;
        }

        return new GroupNode(
            $child,
            $node->type,
            $node->name,
            $node->flags,
            $node->getStartPosition(),
            $node->getEndPosition(),
            false,
            $node->scannedGroups,
        );
    }

    #[\Override]
    public function visitBackref(BackrefNode $node): NodeInterface
    {
        // "\1" becomes "\g{1}": the braces end the number, so no digit after
        // it can turn it into another reference or an octal escape.
        // Under a "}" delimiter the braces would end the pattern.
        $digits = ltrim($node->ref, '\\');
        if ('}' !== $this->delimiter && \strlen($node->ref) - \strlen($digits) <= 1 && '' !== $digits && \strlen($digits) === strspn($digits, '0123456789')) {
            return new BackrefNode('\g{'.$digits.'}', $node->getStartPosition(), $node->getEndPosition());
        }

        return $node;
    }

    // For other nodes, just recurse or return as is
    #[\Override]
    public function visitAlternation(AlternationNode $node): NodeInterface
    {
        $alternatives = array_map(fn (NodeInterface $alt): NodeInterface => $alt->accept($this), $node->alternatives);

        return new AlternationNode($alternatives, $node->getStartPosition(), $node->getEndPosition());
    }

    #[\Override]
    public function visitSequence(SequenceNode $node): NodeInterface
    {
        $children = array_map(fn (NodeInterface $n): NodeInterface => $n->accept($this), $node->children);

        return new SequenceNode($children, $node->getStartPosition(), $node->getEndPosition());
    }

    #[\Override]
    public function visitQuantifier(QuantifierNode $node): NodeInterface
    {
        $quantified = $node->node->accept($this);

        // A quantifier repeats the one item written before it: unwrapped,
        // "(?:a+)?" would read "a+?", which is lazy, "(?:ab)+" "ab+", and
        // "(?:){3}" or "(?:a*)*" would not compile as "{3}" or "a**". Groups
        // around one character each go alone, a repeat of a group left, and
        // all gone they make a repeat of that character, which PCRE2 may
        // make possessive before a group it may skip: one of them stays in
        // a pattern that holds such a group, "/(?:(?:a))+(?:b|c)?+a/" finding
        // "aa" where "/a+(?:b|c)?+a/" finds nothing. Before PCRE2 10.44 one
        // stays around a capture repeated possessively: the JIT of 10.32 to
        // 10.42 keeps what "(a)*+" captured at an earlier start, "/a(a)*+b/"
        // leaving "a" in group 1 on "aacab", where "/a(?:(a))*+b/" leaves it
        // unset. From 10.34 to 10.39 one stays around a class of the two
        // cases of a letter repeated twice or more: "/(?:[aA]){2}/" finds
        // "AA", "/[aA]{2}/" nothing (see RepeatedCasePair).
        if ($node->node instanceof GroupNode && self::isPlain($node->node)
            && (!$this->isOneItem($quantified) || ($node->node->child instanceof GroupNode && !$quantified instanceof GroupNode && null !== $this->pattern)
                || RepeatedCasePair::isMisread($node, $quantified, $this->utf, $this->target)
                || ($this->possessiveGroupsKept && QuantifierType::Possessive === $node->type && self::captures($quantified)))) {
            $quantified = new GroupNode($quantified, GroupType::NonCapturing, null, null, $node->node->getStartPosition(), $node->node->getEndPosition());
        }

        return new QuantifierNode(
            $quantified,
            $node->quantifier,
            $node->type,
            $node->getStartPosition(),
            $node->getEndPosition(),
        );
    }

    #[\Override]
    public function visitAnchor(AnchorNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitAssertion(AssertionNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitDot(DotNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitCharType(CharTypeNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitRange(RangeNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitUnicodeProp(UnicodePropNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitCharLiteral(CharLiteralNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitPosixClass(PosixClassNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitComment(CommentNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitConditional(ConditionalNode $node)
    {
        // The reference of a condition is no back reference: "(?(\g{1})…)"
        // is refused, so it keeps the spelling it was written with.
        $condition = $node->condition instanceof BackrefNode ? $node->condition : $node->condition->accept($this);
        $yes = $node->yes->accept($this);

        // With no "|" written, the "no" branch stays empty where the "yes"
        // branch ends: in a lookbehind, "(?(c)X|)" may be empty where
        // "(?(c)X)" may not.
        $no = PatternPrinter::writesNoBranch($node) ? $node->no->accept($this) : new LiteralNode('', $yes->getEndPosition(), $yes->getEndPosition());

        return new ConditionalNode($condition, $yes, $no, $node->getStartPosition(), $node->getEndPosition());
    }

    #[\Override]
    public function visitSubroutine(SubroutineNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitPcreVerb(PcreVerbNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitDefine(DefineNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitLimitMatch(LimitMatchNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitCallout(CalloutNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitScriptRun(ScriptRunNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitVersionCondition(VersionConditionNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitKeep(KeepNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitControlChar(ControlCharNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitExtendedCharClass(ExtendedCharClassNode $node): NodeInterface
    {
        return $node;
    }

    #[\Override]
    public function visitClassSetOperation(ClassSetOperationNode $node): NodeInterface
    {
        return $node;
    }

    /**
     * Whether PCRE2 may look for the character a lookahead asserts in the
     * wrong place in the pattern, its body written as $body (see
     * AssertedFirstCharacter): the brackets and the empty groups of the body
     * decide where, so both the body as written and the modern one are
     * asked. "/(?=(?:(?:x|y)){0}a)b?/" finds "a", where
     * "/(?=(?:x|y){0}a)b?/" finds nothing. Without a target the pattern is
     * judged for 10.32: what is refused for a later release is refused for
     * it, and a letter past ASCII read in either case besides.
     */
    private function mayMissAnAssertedCharacter(RegexNode $node, NodeInterface $body): bool
    {
        $written = new RegexNode($body, $node->flags, $node->delimiter, $node->getStartPosition(), $node->getEndPosition(), $node->source);

        return null !== AssertedFirstCharacter::lookahead($written, $this->target ?? PcreTarget::bundledWith(70300));
    }

    /**
     * The code points a class's members match, sorted, each once; null when
     * a member is not a single character or a range of them.
     *
     * @param array<NodeInterface> $parts
     *
     * @return list<int>|null
     */
    private function codePoints(array $parts): ?array
    {
        $codePoints = [];
        foreach ($parts as $part) {
            if ($part instanceof RangeNode) {
                $start = $this->codePoint($part->start);
                $end = $this->codePoint($part->end);
                // A member above 255 is no member of "\s", which is read without
                // Unicode properties here.
                if (null === $start || null === $end || $start > $end || $end > 0xFF) {
                    return null;
                }

                array_push($codePoints, ...range($start, $end));

                continue;
            }

            $codePoint = $this->codePoint($part);
            if (null === $codePoint) {
                return null;
            }

            $codePoints[] = $codePoint;
        }

        $codePoints = array_values(array_unique($codePoints));
        sort($codePoints);

        return $codePoints;
    }

    /**
     * Whether a non-capturing group with neither name nor options, which
     * changes nothing on what it holds.
     */
    private static function isPlain(GroupNode $node): bool
    {
        return GroupType::NonCapturing === $node->type && null === $node->name && null === $node->flags;
    }

    /**
     * Whether the node is a capture, numbered or named.
     */
    private static function captures(NodeInterface $node): bool
    {
        return $node instanceof GroupNode && \in_array($node->type, [GroupType::Capturing, GroupType::Named], true);
    }

    /**
     * Whether a quantifier written right after the node repeats all of it:
     * one character, a class, a reference, a call or a group.
     */
    private function isOneItem(NodeInterface $node): bool
    {
        return match (true) {
            // Without "/u" a character is a byte: "é" is two.
            $node instanceof LiteralNode => 1 === ($this->utf ? mb_strlen($node->value, 'UTF-8') : \strlen($node->value)),
            // "(?i)" sets an option for what follows it and repeats nothing.
            $node instanceof GroupNode => !FlagRewrites::setsOption($node),
            default => $node instanceof CharLiteralNode || $node instanceof CharTypeNode || $node instanceof DotNode
                || $node instanceof CharClassNode || $node instanceof ExtendedCharClassNode || $node instanceof UnicodePropNode
                || $node instanceof ControlCharNode || $node instanceof BackrefNode || $node instanceof SubroutineNode
                || $node instanceof ConditionalNode || $node instanceof DefineNode || $node instanceof ScriptRunNode,
        };
    }

    private function codePoint(NodeInterface $node): ?int
    {
        if ($node instanceof CharLiteralNode) {
            return $node->codePoint;
        }

        return $node instanceof LiteralNode && 1 === \strlen($node->value) ? \ord($node->value) : null;
    }
}
