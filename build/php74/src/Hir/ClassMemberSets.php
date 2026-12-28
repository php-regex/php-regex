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

namespace PHPRegex\Parser\Hir;

use PHPRegex\Parser\Node\CharLiteralNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RangeNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\PropertyNames;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * What the members of a class match as PCRE reads them where the class
 * stands: under "i", "r" and the options of "a" in force, the pattern's u,
 * its "(*UCP)" and "(*TURKISH_CASING)", the tables of the target's locale.
 * The sets are the library's own; a member that is not one of those it
 * knows, or that the running PCRE refuses, has none.
 *
 * @internal
 */
final class ClassMemberSets
{
    private string $modifiers;

    private string $startVerbs;

    private bool $unicodeFlag;

    private bool $unicodeProperties;
    /**
     * The start options that change what a class matches: the flags in
     * force hold "(*CASELESS_RESTRICT)" as "r".
     */
    private const START_OPTIONS = ['UTF', 'UTF8', 'UCP', 'TURKISH_CASING'];

    /**
     * Whether the pattern starts with "(*NO_JIT)": the interpreter alone
     * reads its classes.
     */
    private bool $jitTurnedOff;

    /**
     * @var array<string, CharSet|null>
     */
    private array $sets = [];
    private string $source;
    private bool $unicodeMode;
    private PcreTarget $target;
    private bool $caseVaries = false;

    /**
     * @param string       $source      the body of the pattern the class stands in
     * @param string       $flags       the modifiers of that pattern
     * @param string       $inForce     the modifiers in force where the class stands, "r" among them where "(*CASELESS_RESTRICT)" sets it
     * @param bool         $unicodeMode whether the pattern is read as UTF-8, by its u or by "(*UTF)"
     * @param PcreTarget   $target      the release and the locale the pattern is read for
     * @param list<string> $ascii       the options of "a" in force where the class stands, "aD" for "(?aD)"
     * @param bool         $caseVaries  whether an option set inside the pattern may turn i or r on or off where the class stands
     */
    public function __construct(
        string $source,
        string $flags,
        string $inForce,
        bool $unicodeMode,
        PcreTarget $target,
        array $ascii = [],
        bool $caseVaries = false
    ) {
        $this->source = $source;
        $this->unicodeMode = $unicodeMode;
        $this->target = $target;
        $this->caseVaries = $caseVaries;
        $verbs = '';
        $options = StartOptions::items($source);
        foreach ($options as $option) {
            $verbs .= \in_array($option, self::START_OPTIONS, true) ? '(*'.$option.')' : '';
        }

        $this->startVerbs = $verbs;
        $this->jitTurnedOff = \in_array('NO_JIT', $options, true);
        $this->unicodeFlag = false !== strpos($flags, 'u');
        $this->unicodeProperties = $this->unicodeFlag || false !== strpos($verbs, '(*UCP)');

        // The options of "a" restrict what Unicode adds to a type or a
        // POSIX class: without its properties they change nothing.
        $ascii = $this->unicodeProperties ? $ascii : [];
        $this->modifiers = (false !== strpos($inForce, 'i') ? 'i' : '').(false !== strpos($inForce, 'r') ? 'r' : '').implode('', $ascii);
    }

    /**
     * Whether a class of the members holds what each of them does, and
     * nothing else. Each pair of two dozen types, POSIX classes and
     * properties and of a dozen characters was read together and apart, with
     * the JIT and without, on 10.40, 10.42, 10.44, 10.45, 10.47, 10.49 and
     * 10.50, and what is said of an older release on 10.32 to 10.50:
     *
     * - beside "\P{Any}", the JIT of 10.43 and 10.44 may lose the others:
     *   "[\P{Any}!]" matches nothing, nor does "[\P{Any}[:alpha:]]" without
     *   u, where "[\P{Any}\d]" is read right under u. Every release up to
     *   10.44 is counted, and any member beside it;
     * - from 10.45 on, "\p{Any}" is dropped without UTF beside properties
     *   alone, "[\p{L}\p{Any}]" not matching "1" where "[\p{L}a\p{Any}]"
     *   does. Under "(*UCP)" a type and a POSIX class are properties, but for
     *   "\h", "\v", "[:ascii:]" and "[:blank:]", which are counted as one;
     * - under UTF up to 10.44, a negated type or POSIX class kept to ASCII may
     *   lose every character past U+00FF beside another member: "(?aS)[\Sk]"
     *   does under i and u, where "(?aS)[\S]" holds them. "[:^ascii:]" and
     *   "[:^xdigit:]" are always kept to ASCII, and lose them beside
     *   "[:ascii:]" or "[:xdigit:]": up to 10.44 for "[[:^ascii:][:ascii:]]",
     *   and for the three other pairs up to 10.42 with Unicode's properties,
     *   up to 10.44 without. Any POSIX class beside them is counted, up to
     *   10.44;
     * - with Unicode's properties up to 10.42, the JIT misreads [:print:]
     *   and [:graph:] beside another class or a character past U+00FF:
     *   "[[:print:]\s]" does not match "\n" under u, and "[[:print:]\s\n]"
     *   does;
     * - under UTF from 10.45 on, the interpreter takes every character below
     *   U+0100 for a class that writes none, holds U+0100 and U+0101 and
     *   stands in six places or more: "[\d\x{100}\x{3F4}-\x{520}]" matches
     *   "a" under i. The JIT reads it right, and such a class is counted for
     *   it too: PHP may run without it (pcre.jit) (see WideClass).
     *
     * "(*NO_JIT)" leaves the class to the interpreter.
     *
     * @param array<int, NodeInterface> $members
     */
    public function areReadApart(array $members): bool
    {
        if (\count($members) < 2) {
            return true;
        }

        $target = $this->target;
        $classes = array_filter($members, static fn (NodeInterface $member): bool => $member instanceof CharTypeNode || $member instanceof PosixClassNode);
        $properties = array_filter($members, static fn (NodeInterface $member): bool => $member instanceof UnicodePropNode);
        foreach ($properties as $property) {
            $name = PropertyNames::loose(strtr($property->prop, ['{' => '', '}' => '']));
            if (!\in_array($name, ['any', '^any'], true)) {
                continue;
            }

            if ('^' === $name[0] ? !$this->jitTurnedOff && !$target->supports(PcreFeature::AnyAddsNothingBesideAProperty())
                : !$this->unicodeMode && $target->supports(PcreFeature::AnyAddsNothingBesideAProperty()) && \count($properties) + ($this->unicodeProperties ? \count($classes) : 0) > 1) {
                return false;
            }
        }

        $posix = array_filter($classes, static fn (NodeInterface $member): bool => $member instanceof PosixClassNode);
        if ($this->unicodeProperties && !$this->jitTurnedOff && !$target->supports(PcreFeature::JitReadsPrintingClassesBesideAnother())
            && [] !== array_filter($posix, static fn (PosixClassNode $member): bool => \in_array(ltrim($member->class, '^'), ['print', 'graph'], true))
            && (\count($classes) + \count($properties) > 1 || [] !== array_filter($members, \Closure::fromCallable([$this, 'mayReachPastLatin1'])))
        ) {
            return false;
        }

        if (!$this->unicodeMode) {
            return true;
        }

        if ($target->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember())) {
            return !$target->supports(PcreFeature::WideClassMayTakeEveryByte()) || !$this->mayTakeEveryByte($this->written($members));
        }

        foreach ($classes as $member) {
            switch (true) {
                case true === ($member instanceof CharTypeNode && \in_array($member->value, ['D', 'S', 'W'], true)):
                    $ascii = 'a'.$member->value;
                    break;
                case true === ($member instanceof PosixClassNode && 0 === strncmp($member->class, '^', strlen('^'))):
                    $ascii = 'aP';
                    break;
                default:
                    $ascii = null;
                    break;
            }
            if (null !== $ascii && (!$this->unicodeProperties || false !== strpos($this->modifiers, $ascii))) {
                return false;
            }

            if ($member instanceof PosixClassNode && \in_array($member->class, ['^ascii', '^xdigit'], true) && \count($posix) > 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The set of a member, null where it is not known.
     *
     * @param array{int, int}|null $written the first and the last code point of a character or a range
     */
    public function of(NodeInterface $member, ?array $written): ?CharSet
    {
        if (null !== $written) {
            return $this->ofWritten(...$written);
        }

        switch (true) {
            case true === $member instanceof CharTypeNode:
                $atom = '\\'.$member->value;
                break;
            case true === $member instanceof PosixClassNode:
                $atom = '[[:'.$member->class.':]]';
                break;
            case true === $member instanceof UnicodePropNode:
                $atom = '['.substr($this->source, $member->getStartPosition(), $member->getEndPosition() - $member->getStartPosition()).']';
                break;
            default:
                $atom = null;
                break;
        }

        // "r" parts what a character folds with, and changes no type, POSIX
        // class or property (PCRE2 10.44 and 10.50, every character below
        // U+20000, with each option of "a" and without).
        return null === $atom ? null : $this->ask($atom, str_replace('r', '', $this->modifiers));
    }

    /**
     * Which of some characters a character or a range matches, asked of
     * each character rather than of the range: under i and u a range past
     * ASCII is a question of its own for the engine, and a class may hold
     * thousands, where the characters asked about are few, and the same
     * for all of them.
     *
     * @param array{int, int} $written
     * @param CharSet         $asked   under u with the other cases of each of its characters
     */
    public function ofWrittenAmong(array $written, CharSet $asked): CharSet
    {
        $held = CharSet::range(...$written)->intersect($asked);
        if (false === strpos($this->modifiers, 'i') || ($held->isEmpty() && $this->unicodeMode)) {
            return $held;
        }

        [$first, $last] = $written;
        foreach ($asked->subtract($held)->ranges as [$from, $to]) {
            for ($character = $from; $character <= $to; ++$character) {
                // A character matches what matches it: its other cases.
                if (false === (($nullsafeVariable1 = $this->ofWritten($character, $character)) ? $nullsafeVariable1->intersect(CharSet::range($first, $last))->isEmpty() : null)) {
                    $held = $held->union(CharSet::single($character));
                }
            }
        }

        return $held;
    }

    /**
     * Whether a character or a range of a class holds one past U+00FF, or,
     * under "i", a letter: the other case of "k" is the Kelvin sign.
     */
    private function mayReachPastLatin1(NodeInterface $member): bool
    {
        $codePoint = $this->codePointOf($member instanceof RangeNode ? $member->end : $member) ?? 0;

        return $codePoint > 0xFF || ($codePoint >= 0x41 && false !== strpos($this->modifiers, 'i'));
    }

    /**
     * Whether the interpreter may take every character below U+0100 for a
     * class of those characters and ranges, under any option i and r may be
     * read by where it stands.
     *
     * @param list<array{int, int}> $written
     */
    private function mayTakeEveryByte(array $written): bool
    {
        foreach ($this->caseVaries ? ['', 'i', 'ir'] : [$this->modifiers] as $modifiers) {
            if (WideClass::mayTakeEveryByte($written, $modifiers, $this->target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first and the last code point of each character and range among the
     * members.
     *
     * @param array<int, NodeInterface> $members
     *
     * @return list<array{int, int}>
     */
    private function written(array $members): array
    {
        $ranges = [];
        foreach ($members as $member) {
            [$start, $end] = $member instanceof RangeNode ? [$member->start, $member->end] : [$member, $member];
            [$first, $last] = [$this->codePointOf($start), $this->codePointOf($end)];
            if (null !== $first && null !== $last) {
                $ranges[] = [$first, $last];
            }
        }

        return $ranges;
    }

    /**
     * The character a member of a class is, null where it is none.
     */
    private function codePointOf(NodeInterface $member): ?int
    {
        if ($member instanceof CharLiteralNode) {
            return $member->codePoint;
        }

        $codePoint = $member instanceof LiteralNode && '' !== $member->value ? mb_ord($member->value, $this->unicodeMode ? 'UTF-8' : '8bit') : false;

        return false === $codePoint ? null : $codePoint;
    }

    private function ofWritten(int $first, int $last): ?CharSet
    {
        if (false === strpos($this->modifiers, 'i')) {
            return CharSet::range($first, $last);
        }

        // Under UTF a letter of ASCII is written twice in a class: alone, the
        // tables of the locale give its other case, as "i" under glibc's
        // tr_TR.UTF-8, and among other members Unicode does.
        return $this->ask((function () use ($first, $last) {
            switch (true) {
                case true === ($first !== $last):
                    return \sprintf('[\\x{%X}-\\x{%X}]', $first, $last);
                case true === ($first <= 0x7F && $this->unicodeMode):
                    return \sprintf('[\\x{%1$X}\\x{%1$X}]', $first);
                default:
                    return \sprintf('\\x{%X}', $first);
            }
        })(), $this->modifiers);
    }

    private function ask(string $atom, string $modifiers): ?CharSet
    {
        if (\array_key_exists($atom, $this->sets)) {
            return $this->sets[$atom];
        }

        $target = $this->target;
        $spelled = ClassSetProvider::spelledFor($atom, $target);

        return $this->sets[$atom] = null === $spelled ? null : ClassSetProvider::query(
            $spelled,
            $this->unicodeMode,
            $modifiers,
            $this->startVerbs,
            $this->unicodeFlag,
            $target->locale,
            $target->supports(PcreFeature::UcpFoldsPastAsciiWithoutUtf()),
            $target,
        );
    }
}
