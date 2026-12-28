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

namespace PHPRegex\Tests\Unit\Hir;

use PHPRegex\Optimizer\Optimizer;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Hir\ClassMemberSets;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "\P{Any}" holds no character. In a class of its own it is read so by every
 * release; beside another member, the JIT of PCRE2 10.43 and 10.44 loses
 * that one with it.
 */
final class ClassMembersReadApartTest extends TestCase
{
    use JitReadings;
    use PcreGates;

    /**
     * @return iterable<string, array{class: string, release: string, apart: bool, found: int}>
     */
    public static function provideClasses(): iterable
    {
        yield 'one member, for a release that loses the others' => ['class' => '[\P{Any}]', 'release' => '10.44', 'apart' => true, 'found' => 0];
        yield 'two members, for that release' => ['class' => '[\P{Any}!]', 'release' => '10.44', 'apart' => false, 'found' => 1];
        yield 'two members, for one that reads both' => ['class' => '[\P{Any}!]', 'release' => '10.50', 'apart' => true, 'found' => 1];
    }

    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_member_alone_is_read_apart_from_the_others(string $class, string $release, bool $apart, int $found): void
    {
        $pattern = '/^'.$class.'$/';
        $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), '!'));
        // No PHP bundles 10.43, which was not asked.
        if (self::runsTheJit() && !str_starts_with(\PCRE_VERSION, '10.43')) {
            $this->assertSame(str_starts_with(\PCRE_VERSION, '10.44') ? 0 : $found, preg_match($pattern, '!'), 'PCRE2 '.\PCRE_VERSION);
        }

        $parser = RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]);
        $sequence = $parser->parse($pattern)->pattern;
        $this->assertInstanceOf(SequenceNode::class, $sequence);
        $node = $sequence->children[1];
        $this->assertInstanceOf(CharClassNode::class, $node);
        $members = $node->expression instanceof AlternationNode ? $node->expression->alternatives : [$node->expression];

        $this->assertSame($apart, (new ClassMemberSets('^'.$class.'$', '', '', false, $parser->target()))->areReadApart($members));

        // Without the JIT, everything above but its own oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function provideSpellingsOfAny(): iterable
    {
        yield 'as PCRE2 writes it' => ['name' => 'Any'];
        yield 'in lower case' => ['name' => 'any'];
        yield 'an underscore in it' => ['name' => 'a_ny'];
        yield 'hyphens in it' => ['name' => 'A-n-y'];
        yield 'spaces around it' => ['name' => ' Any '];
        yield 'a tab in it' => ['name' => "A\tny"];
        yield 'a line feed in it' => ['name' => "An\ny"];
    }

    /**
     * From PCRE2 10.40 on, the case of a property's name says nothing, nor
     * do the spaces, the hyphens and the underscores in it. Without UTF,
     * 10.45 and later drop "\p{Any}" from a class of properties, and the JIT of
     * 10.43 and 10.44 finds nothing with a class that holds "\P{Any}" and a
     * character.
     */
    #[Test]
    #[DataProvider('provideSpellingsOfAny')]
    public function test_any_is_known_by_every_spelling_of_its_name(string $name): void
    {
        [$holdsAny, $any] = ['/^[\p{L}\p{'.$name.'}]$/', '/^\p{'.$name.'}$/'];
        [$holdsNone, $letter] = ['/^[k\P{'.$name.'}]$/u', '/^k$/u'];
        $isRead = 'Any' === $name || PcreTarget::runtime()->pcreAtLeast('10.40');
        $this->assertSame([$isRead, $isRead, $isRead], array_map(EngineProbe::compiles(...), [$holdsAny, $any, $holdsNone]));
        if ($isRead) {
            $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, 1], [preg_match($holdsAny, '1'), preg_match($any, '1')], 'PCRE2 '.\PCRE_VERSION);
            $this->assertSame([1, 0], [preg_match('/(*NO_JIT)'.substr($holdsNone, 1), 'k'), preg_match('/(*NO_JIT)'.substr($holdsNone, 1), 'a')]);
            $this->assertSame([1, 0], [preg_match($letter, 'k'), preg_match($letter, 'a')]);
        }

        $this->assertSame($holdsAny, self::rewritten($holdsAny, '10.50', false));
        $this->assertSame($holdsNone, self::rewritten($holdsNone, '10.44', true));
        $this->assertSame($letter, self::rewritten($holdsNone, '10.50', true));
    }

    /**
     * Each of several branches and the class of them all, and whether the
     * interpreter of PCRE2 10.45 and later takes any byte for that class.
     *
     * @return iterable<string, array{branches: string, class: string, flags: string, isMisread: bool}>
     */
    public static function provideWideBranches(): iterable
    {
        $even = '\x{200}\x{202}\x{204}\x{206}\x{208}';
        yield 'from U+0100 and U+0101 on, in five other places' => ['branches' => '\d|[\x{100}-\x{105}]|['.$even.']', 'class' => '[\d\x{100}-\x{105}'.$even.']', 'flags' => 'u', 'isMisread' => true];
        yield 'in four other places' => ['branches' => '\d|[\x{100}-\x{105}]|[\x{200}\x{202}\x{204}\x{206}]', 'class' => '[\d\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}]', 'flags' => 'u', 'isMisread' => false];
        yield 'a letter of ASCII among them' => ['branches' => '\d|[\x{100}-\x{105}]|[a'.$even.']', 'class' => '[\d\x{100}-\x{105}a'.$even.']', 'flags' => 'u', 'isMisread' => false];
        yield 'from U+0102 on' => ['branches' => '\d|[\x{102}-\x{105}]|['.$even.'\x{20A}]', 'class' => '[\d\x{102}-\x{105}'.$even.'\x{20A}]', 'flags' => 'u', 'isMisread' => false];
        yield 'U+0100, whose other case is U+0101' => ['branches' => '\d|\x{100}|[\x{3F4}-\x{520}]', 'class' => '[\d\x{100}\x{3F4}-\x{520}]', 'flags' => 'iu', 'isMisread' => true];
        yield 'U+0100 in one case' => ['branches' => '\d|\x{100}|[\x{3F4}-\x{520}]', 'class' => '[\d\x{100}\x{3F4}-\x{520}]', 'flags' => 'u', 'isMisread' => false];
        yield 'Cyrillic letters in both cases' => ['branches' => '\d|[\x{430}-\x{44F}]|\x{451}', 'class' => '[\d\x{430}-\x{44F}\x{451}]', 'flags' => 'iu', 'isMisread' => false];
    }

    /**
     * From PCRE2 10.45 on, characters in six places or more are looked up in
     * a list. Where the class writes none below U+0100 and holds U+0100 and
     * U+0101, the interpreter takes every byte the class holds in no other
     * way. The JIT reads the class right, and PHP may run without it.
     */
    #[Test]
    #[DataProvider('provideWideBranches')]
    public function test_branches_whose_class_the_interpreter_misreads_stay(string $branches, string $class, string $flags, bool $isMisread): void
    {
        [$pattern, $merged] = ['/(?:'.$branches.')b/'.$flags, '/'.$class.'b/'.$flags];
        [$interpreted, $interpretedMerged] = ['/(*NO_JIT)'.substr($pattern, 1), '/(*NO_JIT)'.substr($merged, 1)];
        $this->assertSame([0, $isMisread && PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0], [preg_match($interpreted, "\0b"), preg_match($interpretedMerged, "\0b")], 'PCRE2 '.\PCRE_VERSION);
        $this->assertSame([1, 1], [preg_match($interpreted, '7b'), preg_match($interpretedMerged, '7b')]);
        $this->assertSame([0, 0, 1, 1], [preg_match($pattern, "\0b"), preg_match($merged, "\0b"), preg_match($pattern, '7b'), preg_match($merged, '7b')]);

        foreach ([true, false] as $isChecked) {
            $this->assertSame($isMisread ? $pattern : $merged, self::rewritten($pattern, '10.50', $isChecked));
            $this->assertSame($isMisread ? $interpreted : $interpretedMerged, self::rewritten($interpreted, '10.50', $isChecked));
            $this->assertSame($interpretedMerged, self::rewritten($interpreted, '10.44', $isChecked));
        }
    }

    private static function rewritten(string $pattern, string $release, bool $isChecked): string
    {
        $parser = RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]);

        return (new Optimizer($parser))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $isChecked))->optimized;
    }
}
