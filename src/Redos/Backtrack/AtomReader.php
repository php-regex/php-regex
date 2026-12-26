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

namespace PHPRegex\Redos\Backtrack;

use PHPRegex\Parser\Engine\CharacterTables;
use PHPRegex\Parser\Hir\CharSet;
use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Parser\Hir\Utf8;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\CommentNode;
use PHPRegex\Parser\Node\ControlCharNode;
use PHPRegex\Parser\Node\DotNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\GroupNode;
use PHPRegex\Parser\Node\GroupType;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\QuantifierType;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\StartOptions;
use PHPRegex\Redos\Exception\ModelLimitException;

/**
 * Reads the atoms of a pattern: which characters each one matches, and which
 * options are in force where it stands.
 *
 * Inline options hold where PCRE reads them: one set inside an alternative
 * also holds in the alternatives after it, up to the end of the group around
 * them. The caseless restriction r and the ASCII options are read per scope,
 * like the others, and the engine is asked for each set under the options in
 * force where its atom stands, and under those the pattern opens with that
 * change what an atom matches: "(*UCP)", whose case of a byte is the
 * target's release's, and the newline convention, which the dot and "\N"
 * read.
 *
 * Under another locale's tables, a set whose atom the engine's paths read
 * apart is not known, and under u a caseless letter of ASCII written alone,
 * "i", "[i]" or "[^i]", has the case those tables give it, as PCRE2 compares
 * it, where a class of several characters has Unicode's.
 *
 * @internal
 */
final class AtomReader
{
    public const CASELESS = 1;

    public const DOT_ALL = 2;

    public const MULTILINE = 4;

    public const RESTRICT = 32;

    /**
     * What a lone "a" sets and "-a" takes off: every ASCII option.
     */
    public const ASCII_ALL = self::ASCII_DIGIT | self::ASCII_SPACE | self::ASCII_WORD | self::ASCII_POSIX | self::ASCII_POSIX_DIGIT;

    /**
     * The characters PCRE2 takes "$", "\Z" and "\R" to read beside a
     * repeat: the vertical spaces.
     */
    public const NEWLINES = [0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0x2028, 0x2029];

    private const EXTENDED = 8;

    private const UNGREEDY = 16;

    private const ASCII_DIGIT = 64;

    private const ASCII_SPACE = 128;

    private const ASCII_WORD = 256;

    private const ASCII_POSIX = 512;

    private const ASCII_POSIX_DIGIT = 1024;

    /**
     * "xx": a class skips its unescaped spaces and tabs.
     */
    private const EXTENDED_MORE = 2048;

    /**
     * The ASCII options by the letter after "a": "(?aD)" for "\d", "(?aS)"
     * for "\s", "(?aW)" for "\w" and "\b", "(?aP)" for the POSIX classes,
     * the digit ones with them, "(?aT)" for the POSIX digit classes only.
     * "-aP" also takes the digit ones off.
     */
    private const ASCII_OPTIONS = [
        'D' => self::ASCII_DIGIT,
        'S' => self::ASCII_SPACE,
        'W' => self::ASCII_WORD,
        'P' => self::ASCII_POSIX | self::ASCII_POSIX_DIGIT,
        'T' => self::ASCII_POSIX_DIGIT,
    ];

    private const OUT_OF_MODEL_TYPES = ['R', 'X', 'C'];

    /**
     * What a class query costs in steps: a scan of every code point under
     * /u, of 256 bytes without it.
     */
    private const UNICODE_SCAN_STEPS = 12_000;

    private const BYTE_SCAN_STEPS = 16;

    /**
     * The options in force at the start of the pattern.
     */
    public readonly int $startFlags;

    public readonly bool $unicode;

    /**
     * Whether "\d", "\s" and "\w" are Unicode properties: under u, or
     * "(*UCP)".
     */
    public readonly bool $readsProperties;

    /**
     * The newline convention the pattern opens with, "(*CR)" say; empty for
     * LF, the one the model reads.
     */
    public readonly string $newline;

    /**
     * Whether the case of a letter may be another than PCRE2's own tables
     * give it.
     */
    public readonly bool $readsCaseByLocale;

    private readonly string $source;

    /**
     * The options the pattern opens with that change what an atom matches,
     * every set read under them: its newline convention but LF, which the
     * dot and "\N" read, and "(*UCP)"; empty for most patterns. No probe is
     * ever written under "(*UTF)" without u, which would read bytes that are
     * not UTF-8: such a pattern is outside the model.
     */
    private readonly string $startOptions;

    /**
     * Whether "\R" reads "\r\n", "\r" and "\n" only.
     */
    private readonly bool $anyCrlfBreaks;

    /**
     * The locale whose character tables the sets without /u are read
     * under, the target's; the one PHP compiles under when null.
     */
    private readonly ?string $locale;

    /**
     * Whether the bytes are read under another locale's tables than
     * PCRE2's own: without u, under a locale other than "C".
     */
    private readonly bool $localeTables;

    /**
     * The letters of ASCII a caseless letter written alone under u matches
     * alone, as keys: those the tables of the target's locale give no case
     * of their own (see CharacterTables::lettersOfOneCase()). None without
     * u, where every set is read under those tables, nor under C.
     *
     * @var array<int, true>
     */
    private readonly array $lettersOfOneCase;

    /**
     * @var array<int, CharSet> the alternations read as one character of the
     *                          union of their branches, by node
     */
    private array $unions = [];

    /**
     * @var array<int, CharSet|null> the set of each class directClass() read,
     *                               by object id
     */
    private array $directClasses = [];

    /**
     * @var array<int, CharSet>
     */
    private array $singles = [];

    /**
     * @var array<string, true> the atoms already charged to the budget
     */
    private array $queried = [];

    /**
     * The set an atom PCRE refused on its own is read as: every character.
     */
    private ?CharSet $anyCharacter = null;

    /**
     * @var list<string>
     */
    private array $readAsAnyCharacter = [];

    /**
     * @param list<string>    $options those the pattern opens with, as StartOptions::items()
     * @param PcreTarget|null $target  the PHP, PCRE2 and locale the sets are
     *                                 read for, each property spelled as the
     *                                 running engine reads it; the running
     *                                 engine's reading when null
     */
    public function __construct(
        RegexNode $regex,
        private readonly Budget $budget,
        array $options,
        private readonly ?PcreTarget $target = null,
    ) {
        $this->locale = $target?->locale;
        $this->unicode = str_contains($regex->flags, 'u');
        $locale = $this->locale ?? CharacterTables::current();
        $this->localeTables = !$this->unicode && CharacterTables::BUILT_IN !== $locale;
        $this->lettersOfOneCase = $this->unicode && CharacterTables::BUILT_IN !== $locale ? CharacterTables::forLocale($locale)->lettersOfOneCase() : [];
        $this->readsCaseByLocale = $this->localeTables || [] !== $this->lettersOfOneCase;
        $this->source = $regex->source ?? '';
        $newline = [] === $options ? 'LF' : StartOptions::newline($this->source);
        $this->newline = 'LF' === $newline ? '' : '(*'.$newline.')';
        $ucp = \in_array('UCP', $options, true);
        $this->startOptions = $this->newline.($ucp ? '(*UCP)' : '');
        $this->readsProperties = $this->unicode || $ucp;
        $breaks = array_values(array_intersect($options, ['BSR_ANYCRLF', 'BSR_UNICODE']));
        $this->anyCrlfBreaks = [] !== $breaks && 'BSR_ANYCRLF' === $breaks[\count($breaks) - 1];

        // "(*CASELESS_RESTRICT)" is a pattern-wide r: "(?-r)" takes it off.
        $flags = \in_array('CASELESS_RESTRICT', $options, true) ? self::RESTRICT : 0;
        foreach ([['i', self::CASELESS], ['s', self::DOT_ALL], ['m', self::MULTILINE], ['x', self::EXTENDED], ['U', self::UNGREEDY], ['r', self::RESTRICT]] as [$letter, $bit]) {
            if (str_contains($regex->flags, $letter)) {
                $flags |= $bit;
            }
        }

        $this->startFlags = $flags;
    }

    /**
     * The atoms read as any character, as the abstractions of the model name
     * them, in the order met: no safe verdict then.
     *
     * @return list<string>
     */
    public function readAsAnyCharacter(): array
    {
        return $this->readAsAnyCharacter;
    }

    /**
     * Whether the set stands for an atom read as any character.
     */
    public function isAnyCharacter(CharSet $set): bool
    {
        return $set === $this->anyCharacter;
    }

    /**
     * Whether the node reads one character, every time.
     */
    public static function isCharacter(NodeInterface $node): bool
    {
        return $node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof CharClassNode
            || $node instanceof CharTypeNode || $node instanceof DotNode || $node instanceof UnicodePropNode
            || $node instanceof ExtendedCharClassNode || ($node instanceof LiteralNode && '' !== $node->value);
    }

    public static function isLookaround(GroupNode $node): bool
    {
        return \in_array($node->type, [GroupType::LookaheadPositive, GroupType::LookaheadNegative, GroupType::LookbehindPositive, GroupType::LookbehindNegative], true);
    }

    /**
     * The node without the groups and sequences around it that change
     * nothing of what it reads.
     */
    public static function unwrap(NodeInterface $node): NodeInterface
    {
        while ($node instanceof GroupNode
            && \in_array($node->type, [GroupType::Capturing, GroupType::NonCapturing, GroupType::Named, GroupType::BranchReset], true)) {
            $node = $node->child;
        }

        while ($node instanceof SequenceNode && 1 === \count($node->children)) {
            $node = self::unwrap($node->children[0]);
        }

        return $node;
    }

    /**
     * Whether PCRE2 compiles nothing for the node: a comment, an empty
     * alternative, an option setting.
     */
    public function compilesToNothing(NodeInterface $node): bool
    {
        return $node instanceof CommentNode
            || ($node instanceof LiteralNode && '' === $node->value)
            || ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && $this->isBareOptionSetting($node));
    }

    public function isBareOptionSetting(GroupNode $node): bool
    {
        $text = $this->text($node);
        $length = \strlen($text);

        return $length >= 3 && str_starts_with($text, '(?') && str_ends_with($text, ')')
            && $length - 3 === strspn($text, '^-abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', 2, $length - 3);
    }

    /**
     * The node as the pattern writes it.
     */
    public function text(NodeInterface $node): string
    {
        return substr($this->source, $node->getStartPosition(), $node->getEndPosition() - $node->getStartPosition());
    }

    public function isLazy(QuantifierNode $node, int $flags): bool
    {
        if (QuantifierType::Possessive === $node->type) {
            return false;
        }

        return (QuantifierType::Lazy === $node->type) !== (0 !== ($flags & self::UNGREEDY));
    }

    /**
     * The options in force inside the group.
     */
    public function innerFlags(GroupNode $group, int $flags): int
    {
        return GroupType::InlineFlags === $group->type ? self::applyOptions($flags, $group->flags ?? '') : $flags;
    }

    /**
     * The options in force after the node: those an option setting changes,
     * or one written anywhere in a sequence, up to the end of the group
     * around it. A group's own end restores what was set inside it.
     */
    public function flagsAfter(NodeInterface $node, int $flags): int
    {
        if ($node instanceof GroupNode && GroupType::InlineFlags === $node->type && $this->isBareOptionSetting($node)) {
            return self::applyOptions($flags, $node->flags ?? '');
        }

        // "(?i)" inside a branch also holds in the branches after it.
        if ($node instanceof SequenceNode) {
            foreach ($node->children as $child) {
                $flags = $this->flagsAfter($child, $flags);
            }
        }

        return $flags;
    }

    /**
     * The set one character-matching node stands for.
     *
     * @throws ModelLimitException
     */
    public function charSet(NodeInterface $node, int $flags): CharSet
    {
        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return $this->characterSet($node->codePoint, $flags);
        }

        if ($node instanceof CharTypeNode && \in_array($node->value, self::OUT_OF_MODEL_TYPES, true)) {
            throw ModelLimitException::outOfModel('\\'.$node->value);
        }

        if ($node instanceof CharClassNode) {
            // Under xx "[a b]" is "[ab]": the engine reads such a class. So
            // it does a class of a byte and the other case another locale's
            // tables give it, which PCRE2 reads as the byte, caseless, and
            // its paths apart (see ClassSetProvider).
            $readsItsSpaces = 0 === ($flags & self::EXTENDED_MORE) || false === strpbrk($this->text($node), " \t");
            $direct = 0 === ($flags & self::CASELESS) && $readsItsSpaces && !$this->localeTables ? $this->directClass($node) : null;
            if (null !== $direct) {
                return $direct;
            }

            // A class of a letter alone, "[i]" or "[^i]", is read as the
            // letter alone (see characterSet()).
            $letter = 0 !== ($flags & self::CASELESS) ? $this->letterOfOneCase($node) : null;
            if (null !== $letter) {
                return $node->isNegated ? CharSet::universe($this->unicode)->subtract($letter) : $letter;
            }

            return $this->query($this->text($node), $flags);
        }

        // A type is read by its letter: the look of "[[:<:]]" and "[[:>:]]",
        // a "\w" PCRE2 writes for them, stands on the edge's own text.
        if ($node instanceof CharTypeNode) {
            return $this->query('\\'.$node->value, $flags);
        }

        if ($node instanceof DotNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode) {
            return $this->query($this->text($node), $flags);
        }

        throw ModelLimitException::outOfModel('The node '.(new \ReflectionClass($node))->getShortName());
    }

    /**
     * Whether the node is the dot without s, or "\N", under "(*CRLF)": one
     * character, but not a carriage return a line feed follows, which starts
     * a newline. No set of characters is that.
     */
    public function readsLineCharacter(NodeInterface $node, int $flags): bool
    {
        return '(*CRLF)' === $this->newline
            && (($node instanceof DotNode && 0 === ($flags & self::DOT_ALL)) || ($node instanceof CharTypeNode && 'N' === $node->value));
    }

    /**
     * The characters "\R" reads: the line feed and the carriage return
     * only under "(*BSR_ANYCRLF)", the last of its kind to stand.
     */
    public function newlines(): CharSet
    {
        $newlines = $this->anyCrlfBreaks ? [0x0A, 0x0D] : self::NEWLINES;

        return CharSet::fromRanges(array_map(static fn (int $newline): array => [$newline, $newline], $newlines))->intersect(CharSet::universe($this->unicode));
    }

    /**
     * What a character written alone matches.
     *
     * @throws ModelLimitException
     */
    public function characterSet(int $codePoint, int $flags): CharSet
    {
        if ($codePoint > ($this->unicode ? 0x10FFFF : 0xFF)) {
            throw ModelLimitException::outOfModel('A character beyond the alphabet');
        }

        // Under u PCRE2 compares a letter of ASCII written alone by the
        // tables of the locale: one they give no other case matches alone,
        // "/^I$/iu" no "i" under glibc's tr_TR.UTF-8.
        if (0 === ($flags & self::CASELESS) || isset($this->lettersOfOneCase[$codePoint])) {
            // One shared set per character: the states reading it share a label.
            return $this->singles[$codePoint] ??= CharSet::single($codePoint);
        }

        return $this->query(\sprintf('\\x{%X}', $codePoint), $flags);
    }

    /**
     * The set of a class made of characters and ranges only, without asking
     * the engine; null when it holds anything else. The scan and the states
     * read a class more than once: its set is made once, and so is a null.
     */
    public function directClass(CharClassNode $node): ?CharSet
    {
        $id = spl_object_id($node);
        if (!\array_key_exists($id, $this->directClasses)) {
            $this->directClasses[$id] = $this->membersOf($node);
        }

        return $this->directClasses[$id];
    }

    /**
     * The one character set a possessive run reads, when the repeated node
     * is one atom matching one character of a set (an alternation is not:
     * PCRE commits to the first alternative that matches).
     *
     * @throws ModelLimitException
     */
    public function runSet(NodeInterface $node, int $flags): ?CharSet
    {
        $node = self::unwrap($node);
        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->unicode);

            return null !== $characters && 1 === \count($characters) ? $this->characterSet($characters[0], $flags) : null;
        }

        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode || $node instanceof CharClassNode
            || $node instanceof DotNode || $node instanceof UnicodePropNode || $node instanceof ExtendedCharClassNode
            || ($node instanceof CharTypeNode && !\in_array($node->value, self::OUT_OF_MODEL_TYPES, true))) {
            return $this->readsLineCharacter($node, $flags) ? null : $this->charSet($node, $flags);
        }

        return null;
    }

    /**
     * The run a repeat of greedy runs reads where it gives nothing back, as
     * "(?:a+)+" or "((a*)+)+" inside an atomic group or a possessive repeat:
     * the set, the atom that reads one character of it, and the least
     * number of characters, 0 or 1. Each repeat is unbounded and taken at
     * most once at least, so the first way out of the body reads the
     * longest run, and the body fails only on a character outside the set,
     * at once: a repeat that must split the run into copies, "(?:a+){30,}",
     * tries every way to split it before it fails, and is no run. Null for
     * any other node.
     *
     * @throws ModelLimitException
     *
     * @return array{CharSet, NodeInterface, int}|null
     */
    public function nestedRun(QuantifierNode $node, int $flags): ?array
    {
        $bounds = $node->bounds;
        if (null === $bounds || null !== $bounds->max || $bounds->min > 1 || $this->isLazy($node, $flags)) {
            return null;
        }

        $inner = self::unwrap($node->node);
        $set = $this->runSet($inner, $flags) ?? $this->unionOf($inner, $flags);
        if (null !== $set) {
            return [$set, $inner, $bounds->min];
        }

        $nested = $inner instanceof QuantifierNode ? $this->nestedRun($inner, $flags) : null;

        return null === $nested ? null : [$nested[0], $nested[1], $bounds->min * $nested[2]];
    }

    /**
     * The one character set an alternation of one-character branches reads
     * where it gives nothing back, inside an atomic group or a possessive
     * repeat: one character of the union of the branches, the options an
     * earlier branch sets holding in the later ones. The alternation is
     * then read as that one set (readAsUnion()). Null for any other node.
     *
     * @throws ModelLimitException
     */
    public function unionOf(NodeInterface $node, int $flags): ?CharSet
    {
        $node = self::unwrap($node);
        if (!$node instanceof AlternationNode) {
            return null;
        }

        $union = null;
        foreach ($node->alternatives as $alternative) {
            $atom = null;
            $atomFlags = $flags;
            foreach ($alternative instanceof SequenceNode ? $alternative->children : [$alternative] as $child) {
                if ($child instanceof GroupNode && GroupType::InlineFlags === $child->type && $this->isBareOptionSetting($child)) {
                    $atomFlags = null === $atom ? self::applyOptions($atomFlags, $child->flags ?? '') : $atomFlags;

                    continue;
                }

                if ($child instanceof CommentNode || ($child instanceof LiteralNode && '' === $child->value)) {
                    continue;
                }

                if (null !== $atom) {
                    return null;
                }

                $atom = $child;
            }

            $set = null === $atom ? null : $this->runSet($atom, $atomFlags);
            if (null === $set) {
                return null;
            }

            $union = $union?->union($set) ?? $set;
            $flags = $this->flagsAfter($alternative, $flags);
        }

        if (null !== $union) {
            $this->unions[spl_object_id($node)] = $union;
        }

        return $union;
    }

    /**
     * The set unionOf() found the alternation to read; null for any other.
     */
    public function readAsUnion(AlternationNode $node): ?CharSet
    {
        return $this->unions[spl_object_id($node)] ?? null;
    }

    /**
     * The characters the atom, as written, matches under the options.
     *
     * @throws ModelLimitException
     */
    public function query(string $atom, int $flags): CharSet
    {
        $modifiers = self::modifiers($flags);
        $written = $atom;
        $atom = ClassSetProvider::spelledFor($atom, $this->target);

        // A scan of the Unicode range costs the engine tens of milliseconds:
        // each distinct atom is charged before it runs, the same whether the
        // set is cached or not, so that the verdict does not depend on what
        // ran before.
        if (!isset($this->queried[$modifiers.':'.$written])) {
            $this->queried[$modifiers.':'.$written] = true;
            $this->budget->step($this->unicode ? self::UNICODE_SCAN_STEPS : self::BYTE_SCAN_STEPS);
        }

        // The options are the whole scope: a pattern-wide /r is a bit of
        // them already, and "(?-r)" takes it off. The start options change
        // what a class matches, "(*UCP)" without u the bytes past ASCII, and
        // so do the tables of the locale without u; the newline convention
        // what the dot and "\N" leave out.
        $set = null === $atom ? null : ClassSetProvider::query($atom, $this->unicode, $modifiers, $this->startOptions, true, $this->locale, $this->target?->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf), $this->target);
        if (null !== $set) {
            return $set;
        }

        // PCRE refused the atom on its own, or gave up scanning it under its
        // limits, or the running engine has no name for a property of it as
        // the target reads it: every character stands for it.
        // A larger set can hide the continuation that rejects: the states
        // reading it are marked, so that only an exponential pump through
        // exact sets is proven.
        $entry = \sprintf('%s read as any character', $written);
        if (!\in_array($entry, $this->readAsAnyCharacter, true)) {
            $this->readAsAnyCharacter[] = $entry;
        }

        return $this->anyCharacter ??= CharSet::universe($this->unicode);
    }

    /**
     * The letter a class holds alone, as a set, where it matches alone
     * read caselessly: "[i]", "[i-i]" and "[^i]" under u where the tables
     * of the locale give "i" no other case. Null for any other class.
     */
    private function letterOfOneCase(CharClassNode $node): ?CharSet
    {
        $expression = $node->expression;
        if ($expression instanceof RangeNode) {
            $codePoint = $this->singleCodePoint($expression->start);
            $codePoint = $codePoint === $this->singleCodePoint($expression->end) ? $codePoint : null;
        } else {
            $codePoint = $expression instanceof AlternationNode ? null : $this->singleCodePoint($expression);
        }

        return null !== $codePoint && isset($this->lettersOfOneCase[$codePoint]) ? $this->singles[$codePoint] ??= CharSet::single($codePoint) : null;
    }

    private function membersOf(CharClassNode $node): ?CharSet
    {
        $members = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];
        $ranges = [];
        foreach ($members as $member) {
            if ($member instanceof RangeNode) {
                $from = $this->singleCodePoint($member->start);
                $to = $this->singleCodePoint($member->end);
                if (null === $from || null === $to) {
                    return null;
                }

                $ranges[] = [$from, $to];

                continue;
            }

            $codePoint = $this->singleCodePoint($member);
            if (null === $codePoint) {
                return null;
            }

            $ranges[] = [$codePoint, $codePoint];
        }

        // Joined once: a class may write thousands of members.
        $set = CharSet::fromRanges($ranges);

        return $node->isNegated ? CharSet::universe($this->unicode)->subtract($set) : $set;
    }

    private function singleCodePoint(NodeInterface $node): ?int
    {
        if ($node instanceof CharLiteralNode || $node instanceof ControlCharNode) {
            return $node->codePoint <= ($this->unicode ? 0x10FFFF : 0xFF) ? $node->codePoint : null;
        }

        if ($node instanceof LiteralNode) {
            $characters = Utf8::decode($node->value, $this->unicode);

            return null !== $characters && 1 === \count($characters) ? $characters[0] : null;
        }

        return null;
    }

    /**
     * The options in force that change what an atom matches, as an inline
     * group writes them: the letters set only.
     */
    private static function modifiers(int $flags): string
    {
        $modifiers = (0 !== ($flags & self::CASELESS) ? 'i' : '')
            .(0 !== ($flags & self::DOT_ALL) ? 's' : '')
            .(0 !== ($flags & self::EXTENDED_MORE) ? 'xx' : (0 !== ($flags & self::EXTENDED) ? 'x' : ''))
            .(0 !== ($flags & self::RESTRICT) ? 'r' : '');
        foreach (['D' => self::ASCII_DIGIT, 'S' => self::ASCII_SPACE, 'W' => self::ASCII_WORD, 'P' => self::ASCII_POSIX] as $letter => $bit) {
            if (0 !== ($flags & $bit)) {
                $modifiers .= 'a'.$letter;
            }
        }

        // "aP" holds the digit classes already.
        if (self::ASCII_POSIX_DIGIT === ($flags & (self::ASCII_POSIX | self::ASCII_POSIX_DIGIT))) {
            $modifiers .= 'aT';
        }

        return $modifiers;
    }

    private static function applyOptions(int $flags, string $options): int
    {
        $bits = ['i' => self::CASELESS, 's' => self::DOT_ALL, 'm' => self::MULTILINE, 'U' => self::UNGREEDY, 'r' => self::RESTRICT];
        if (str_starts_with($options, '^')) {
            // "(?^" takes i, m, n, s, x, xx and r back off; U and the ASCII
            // options stay.
            $flags &= ~(self::CASELESS | self::DOT_ALL | self::MULTILINE | self::EXTENDED | self::EXTENDED_MORE | self::RESTRICT);
            $options = substr($options, 1);
        }

        // The group's letters are gathered first and applied together, as
        // PCRE does: "x" alone takes xx off, so "(?xx)(?x)" leaves a class's
        // spaces in, while "(?xxix)" keeps xx. "-x" takes both off.
        $set = 0;
        $unset = 0;
        $on = true;
        $previous = '';
        $length = \strlen($options);
        for ($index = 0; $index < $length; $index++) {
            $letter = $options[$index];
            $bit = 0;
            if ('-' === $letter) {
                $on = false;
            } elseif ('x' === $letter) {
                $bit = $on && 'x' !== $previous ? self::EXTENDED : self::EXTENDED | self::EXTENDED_MORE;
            } elseif ('a' === $letter) {
                // "a" alone, or "a" and the one letter naming its option.
                $ascii = self::ASCII_OPTIONS[$options[$index + 1] ?? ''] ?? null;
                if (null !== $ascii) {
                    $index++;
                }

                $bit = $ascii ?? self::ASCII_ALL;
            } elseif (isset($bits[$letter])) {
                $bit = $bits[$letter];
            }

            if ($on) {
                $set |= $bit;
            } else {
                $unset |= $bit;
            }

            $previous = $letter;
        }

        if (self::EXTENDED === ($set & (self::EXTENDED | self::EXTENDED_MORE))) {
            $unset |= self::EXTENDED_MORE;
        }

        return ($flags | $set) & ~$unset;
    }
}
