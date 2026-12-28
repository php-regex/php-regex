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

use PHPRegex\Parser\Hir\ClassMemberSets;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\RegexParser;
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
}
