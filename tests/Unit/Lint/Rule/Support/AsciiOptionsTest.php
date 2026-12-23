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

namespace PHPRegex\Tests\Unit\Lint\Rule\Support;

use PHPRegex\Linter\Rule\Support\AsciiOptions;
use PHPRegex\Linter\Rule\Support\FlagScope;
use PHPRegex\Linter\Rule\Support\NodePredicates;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The options of "a" PCRE2 10.43 added, as the flags the lint rules read
 * hold them: each by the parts it sets, "(?a)" as "aD", "aS", "aW", "aP"
 * and "aT", so that a letter of one is never read as a letter of another,
 * nor as the modifier of the same letter, "/D" or "/S".
 */
final class AsciiOptionsTest extends TestCase
{
    use PcreGates;

    /**
     * What tells each part of the options from the engine: an atom, a
     * character past ASCII it matches under /u without the part, and
     * refuses with it.
     */
    private const PROBES = [
        'aD' => ['\d', "\u{663}"],
        'aS' => ['\s', "\u{A0}"],
        'aW' => ['\w', 'é'],
        'aP' => ['[[:alpha:]]', 'é'],
        'aT' => ['[[:digit:]]', "\u{663}"],
    ];

    /**
     * The settings combined, two by two: each option alone, set and taken
     * off, together in one group, beside the reset and other letters.
     */
    private const SETTINGS = ['a', '-a', 'aD', '-aD', 'aW', 'aP', '-aP', 'aT', '-aT', 'a-aW', 'aW-a', '^', '^aS', 'aDi-aW', 'xaSi-as', 'aP-aT'];

    /**
     * The shapes the two settings stand in before the atom, "%s" the atom:
     * one after the other, the second scoped to the atom, or lifted by the
     * end of a group, or set in the branch before the atom's.
     */
    private const SHAPES = ['(?%1$s)(?%2$s)%3$s', '(?%1$s)(?%2$s:%3$s)', '(?%1$s:(?%2$s)z|%3$s)', '(?%1$s)(?:(?%2$s)z)?%3$s'];

    /**
     * Every pair of settings in every shape: the flags in force at the atom
     * hold a part exactly where the engine, on the JIT as on the
     * interpreter, keeps the atom of that part to ASCII.
     */
    #[Test]
    #[DataProvider('provideShapes')]
    public function test_the_flags_hold_the_parts_the_engine_keeps_to_ascii(string $shape): void
    {
        $this->requiresPcre2('10.43', 'The options of "a"');

        $regex = Regex::create(['cache' => null]);
        $apart = [];
        $kept = 0;
        foreach (self::SETTINGS as $first) {
            foreach (self::SETTINGS as $second) {
                // The parts are read from one tree: the atom changes none.
                $tree = $regex->parse('/'.\sprintf($shape, $first, $second, '\d').'/u');
                $target = self::atom($tree->pattern);
                $this->assertInstanceOf(CharTypeNode::class, $target);
                $flags = FlagScope::flagsAt($target, $tree->pattern, NodePredicates::modifierFlags($tree->flags));
                foreach (self::PROBES as $part => [$atom, $character]) {
                    $body = '^'.\sprintf($shape, $first, $second, $atom).'$/u';
                    $byEngine = [preg_match('/'.$body, $character), preg_match('/(*NO_JIT)'.$body, $character)];
                    $byFlags = str_contains((string) $flags, $part) ? 0 : 1;
                    $kept += 1 - $byFlags;
                    if ([$byFlags, $byFlags] !== $byEngine) {
                        $apart[] = \sprintf('/%s and "%s": the engine %s, the flags "%s".', $body, $character, implode(' and ', $byEngine), $flags);
                    }
                }
            }
        }

        $this->assertSame([], $apart);
        // Both answers are compared, not one of them alone.
        $this->assertGreaterThan(100, $kept);
        $this->assertLessThan(\count(self::SETTINGS) ** 2 * \count(self::PROBES) - 100, $kept);
    }

    /**
     * @return iterable<string, array{shape: string}>
     */
    public static function provideShapes(): iterable
    {
        foreach (self::SHAPES as $shape) {
            yield $shape => ['shape' => $shape];
        }
    }

    /**
     * The other letters keep their place, the parts of "a" stand after them
     * in one order, whatever the order they are set in.
     */
    #[Test]
    #[DataProvider('provideAppliedOptions')]
    public function test_the_parts_stand_after_the_other_flags(string $base, string $inline, string $expected): void
    {
        $this->assertSame($expected, NodePredicates::applyInlineFlags($base, $inline));
    }

    /**
     * @return iterable<string, array{base: string, inline: string, expected: string}>
     */
    public static function provideAppliedOptions(): iterable
    {
        yield '(?a) sets each part' => ['base' => 'u', 'inline' => 'a', 'expected' => 'uaDaSaWaPaT'];
        yield '(?aP) sets the digit classes with the others' => ['base' => '', 'inline' => 'aP', 'expected' => 'aPaT'];
        yield '(?-aP) takes the digit classes off too' => ['base' => 'aDaT', 'inline' => '-aP', 'expected' => 'aD'];
        yield '(?-aT) changes nothing under (?aP)' => ['base' => 'aPaT', 'inline' => '-aT', 'expected' => 'aPaT'];
        yield 'a later letter stands before the parts' => ['base' => 'aD', 'inline' => 'aSi', 'expected' => 'iaDaS'];
        yield 'the order they are set in does not matter' => ['base' => 'aW', 'inline' => 'aD', 'expected' => 'aDaW'];
        yield '(?-aD) leaves the D modifier' => ['base' => 'DaD', 'inline' => '-aD', 'expected' => 'D'];
        yield '(?-aS) leaves the S modifier' => ['base' => 'S', 'inline' => '-aS', 'expected' => 'S'];
        yield '(?-s) leaves the option of \s' => ['base' => 'saS', 'inline' => '-s', 'expected' => 'aS'];
        yield '(?^) leaves the options of "a"' => ['base' => 'isxxaDaW', 'inline' => '^', 'expected' => 'aDaW'];
        yield '(?^aW) sets its option after the reset' => ['base' => 'iaD', 'inline' => '^aW', 'expected' => 'aDaW'];
        yield 'xx beside an option of "a"' => ['base' => 'aD', 'inline' => 'aWxx', 'expected' => 'xxaDaW'];
        yield 'an "a" before a letter of its own' => ['base' => '', 'inline' => 'ai', 'expected' => 'iaDaSaWaPaT'];
    }

    /**
     * @param list<string> $written
     */
    #[Test]
    #[DataProvider('provideWrittenOptions')]
    public function test_the_options_are_split_as_they_are_written(string $letters, array $written): void
    {
        $this->assertSame($written, AsciiOptions::split($letters));
    }

    /**
     * @return iterable<string, array{letters: string, written: list<string>}>
     */
    public static function provideWrittenOptions(): iterable
    {
        yield 'none' => ['letters' => '', 'written' => []];
        yield 'an option of "a" between others' => ['letters' => 'iaWx', 'written' => ['i', 'aW', 'x']];
        yield 'a bare "a" before another option' => ['letters' => 'aaD', 'written' => ['a', 'aD']];
        yield 'a bare "a" at the end' => ['letters' => 'xxa', 'written' => ['x', 'x', 'a']];
        yield 'a capital that is no part of "a"' => ['letters' => 'aUJ', 'written' => ['a', 'U', 'J']];
        yield 'the modifier of the same letter' => ['letters' => 'DaD', 'written' => ['D', 'aD']];
    }

    /**
     * The "\d" of the tree, the one type it holds.
     */
    private static function atom(NodeInterface $node): ?CharTypeNode
    {
        if ($node instanceof CharTypeNode) {
            return $node;
        }

        foreach ($node->getChildren() as $child) {
            $found = self::atom($child);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }
}
