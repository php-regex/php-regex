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

use PHPRegex\Parser\Analysis\CharSetAnalyzer;
use PHPRegex\Parser\Hir\ClassMemberSets;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\PosixClassNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\UnicodePropNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\Syntax\StartOptions;

/**
 * The classes of a pattern the PCRE2 of a version may read otherwise than
 * their members each alone (see ClassMemberSets::areReadApart()), which the
 * automata read as they are written.
 *
 * @internal
 */
final class MisreadClasses
{
    /**
     * The options of "a" an option set inside a pattern may be.
     */
    private const ASCII_OPTIONS = ['aD', 'aS', 'aW', 'aP'];

    private function __construct() {}

    /**
     * What says how the version reads the members of the classes of a
     * pattern together. Where the pattern sets an option inside it, any of
     * them may be in force where a class stands.
     *
     * @param string $inForce    the modifiers in force at the start of the pattern
     * @param bool   $setsOption whether an option is set inside the pattern
     */
    public static function reader(RegexNode $pattern, string $inForce, bool $setsOption, PcreTarget $target): ClassMemberSets
    {
        $source = $pattern->source ?? '';

        return new ClassMemberSets($source, $pattern->flags, $inForce, str_contains($pattern->flags, 'u') || StartOptions::turnUtfOn($source), $target, $setsOption ? self::ASCII_OPTIONS : [], $setsOption);
    }

    /**
     * Whether the pattern and the rewrite do not hold the same such classes:
     * "/x(?:\d|\x{100}|[\x{3F4}-\x{520}])b/iu" finds nothing in "xab", and
     * "/x[\d\x{100}\x{3F4}-\x{520}]b/iu" finds it where the interpreter of
     * PCRE2 10.45 and later runs it. The other way round, a rewrite that
     * leaves none loses what the class took. From that release on, the same
     * classes in both prove nothing either: PCRE2 studies the whole pattern
     * for what a match may open with, which hides what the class takes or
     * shows it. An older one misreads its classes wherever they stand, and
     * makes the repeat beside one possessive by what the class says: one that
     * takes more is refused there too, "/\n+[^[:print:]\s]/u" finding nothing
     * in "\n\n" where "/(?:\n)+[^[:print:]\s]/u" finds it with the JIT of
     * 10.42. A class that takes less keeps no repeat from giving back:
     * "[[:print:]\s]" loses the tab there, whatever stands around it.
     */
    public static function areOthers(RegexNode $original, RegexNode $rewritten, PcreTarget $target): bool
    {
        $left = self::in($rewritten, $target);

        if (self::in($original, $target) !== $left) {
            return true;
        }

        return [] !== $left && $original->source !== $rewritten->source
            && ($target->supports(PcreFeature::WideClassMayTakeEveryByte) || \in_array(true, array_column($left, 'takesMore'), true));
    }

    /**
     * How many times each stands in the pattern, by its members in order, and
     * whether it may take a character it does not say.
     *
     * @return array<string, array{times: positive-int, takesMore: bool}> sorted by those members
     */
    private static function in(RegexNode $pattern, PcreTarget $target): array
    {
        if (!str_contains($pattern->source ?? '', '[')) {
            return [];
        }

        $reader = null;
        $printer = null;
        $classes = [];
        $pending = [$pattern->pattern];
        while (null !== $node = array_pop($pending)) {
            if (!$node instanceof CharClassNode || !$node->expression instanceof AlternationNode) {
                array_push($pending, ...$node->getChildren());

                continue;
            }

            $reader ??= self::reader($pattern, CharSetAnalyzer::forRegex($pattern)->flagsAtTheStart($pattern->flags), (new FlagRewrites())->containsInlineFlags($pattern->pattern), $target);
            $members = $node->expression->alternatives;
            if ($reader->areReadApart($members)) {
                continue;
            }

            $printer ??= PatternPrinter::normalized();
            $names = array_map(static fn (NodeInterface $member): string => $member->accept($printer), $members);
            sort($names);
            $class = ($node->isNegated ? '^' : '').implode(' ', $names);
            $classes[$class] = ['times' => ($classes[$class]['times'] ?? 0) + 1, 'takesMore' => $node->isNegated || self::mayTakeMore($members)];
        }
        ksort($classes);

        return $classes;
    }

    /**
     * Whether a class the version misreads may take a character none of its
     * members does. Beside "[:print:]" or "[:graph:]" one kind of space alone
     * is known to lose characters and take none: beside a range as well,
     * "[[:print:]\x{A0}-\x{D7FF}]" takes a line feed on 10.42, and
     * "[\h[:print:]\s]" takes "\x1F".
     *
     * @param array<int, NodeInterface> $members
     */
    private static function mayTakeMore(array $members): bool
    {
        if ([] !== array_filter($members, self::isAllBut(...))) {
            return true;
        }

        $printing = array_filter($members, static fn (NodeInterface $member): bool => $member instanceof PosixClassNode && \in_array($member->class, ['print', 'graph'], true));
        $spaces = array_filter($members, static fn (NodeInterface $member): bool => ($member instanceof CharTypeNode && \in_array($member->value, ['h', 's', 'v'], true))
            || ($member instanceof PosixClassNode && \in_array($member->class, ['space', 'blank'], true)));

        return [] !== $printing && (1 !== \count($spaces) || 2 !== \count($members));
    }

    /**
     * Whether the member is every character but some, "\S" or "[:^space:]":
     * where the engine loses one of those, the member takes it.
     */
    private static function isAllBut(NodeInterface $member): bool
    {
        return match (true) {
            $member instanceof CharTypeNode => \in_array($member->value, ['D', 'H', 'S', 'V', 'W'], true),
            $member instanceof PosixClassNode => str_starts_with($member->class, '^'),
            default => $member instanceof UnicodePropNode && str_contains($member->prop, '^'),
        };
    }
}
