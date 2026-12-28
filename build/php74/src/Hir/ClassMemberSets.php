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

use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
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
    /**
     * The start options that change what a class matches: the flags in
     * force hold "(*CASELESS_RESTRICT)" as "r".
     */
    private const START_OPTIONS = ['UTF', 'UTF8', 'UCP', 'TURKISH_CASING'];

    private bool $unicodeProperties;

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

    /**
     * @param string       $source      the body of the pattern the class stands in
     * @param string       $flags       the modifiers of that pattern
     * @param string       $inForce     the modifiers in force where the class stands, "r" among them where "(*CASELESS_RESTRICT)" sets it
     * @param bool         $unicodeMode whether the pattern is read as UTF-8, by its u or by "(*UTF)"
     * @param PcreTarget   $target      the release and the locale the pattern is read for
     * @param list<string> $ascii       the options of "a" in force where the class stands, "aD" for "(?aD)"
     */
    public function __construct(
        string $source,
        string $flags,
        string $inForce,
        bool $unicodeMode,
        PcreTarget $target,
        array $ascii = []
    ) {
        $this->source = $source;
        $this->unicodeMode = $unicodeMode;
        $this->target = $target;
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
     * nothing else. Under UTF before PCRE2 10.45, a negated type or POSIX
     * class kept to ASCII may lose every character past U+00FF beside
     * another member: "(?aS)[\Sk]" does under i and u, where "(?aS)[\S]"
     * holds them (10.44; 10.46 and 10.50 read both alike). With Unicode's
     * properties before 10.43, the JIT misreads [:print:] and [:graph:]
     * beside another class: "[[:print:]\s]" does not match "\n" under u
     * (10.39 to 10.42), and "[[:print:]\s\n]" does. "(*NO_JIT)" leaves the
     * class to the interpreter, which reads both right. And in a class of
     * properties alone "\p{Any}" is dropped without UTF from 10.45 on,
     * "[\p{L}\p{Any}]" not matching "1" where "[\p{L}a\p{Any}]" does (10.46
     * and 10.50).
     *
     * @param array<int, NodeInterface> $members
     */
    public function areReadApart(array $members): bool
    {
        $target = $this->target;
        $properties = array_filter($members, static fn (NodeInterface $member): bool => $member instanceof UnicodePropNode);
        if (!$this->unicodeMode && \count($properties) > 1 && $target->supports(PcreFeature::AnyAddsNothingBesideAProperty())
            && [] !== array_filter($properties, static fn (UnicodePropNode $property): bool => 0 === strcasecmp('any', trim($property->prop, '{}^ ')))
        ) {
            return false;
        }

        if ($this->unicodeProperties && !$this->jitTurnedOff && !$target->supports(PcreFeature::JitReadsPrintingClassesBesideAnother())) {
            $classes = array_filter($members, static fn (NodeInterface $member): bool => $member instanceof CharTypeNode || $member instanceof PosixClassNode || $member instanceof UnicodePropNode);
            $printing = array_filter($classes, static fn (NodeInterface $member): bool => $member instanceof PosixClassNode && \in_array(ltrim($member->class, '^'), ['print', 'graph'], true));
            if ([] !== $printing && \count($classes) > 1) {
                return false;
            }
        }

        if (!$this->unicodeMode || $target->supports(PcreFeature::NegatedAsciiClassHeldBesideAMember())) {
            return true;
        }

        foreach ($members as $member) {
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
