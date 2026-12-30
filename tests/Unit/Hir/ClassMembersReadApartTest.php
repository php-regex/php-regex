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
use PHPRegex\Optimizer\RewriteOverARange;
use PHPRegex\Parser\Hir\ClassMemberSets;
use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "\P{Any}" holds no character. In a class of its own it is read so by every
 * release; beside a character, or beside a type or a POSIX class without u,
 * the JIT of PCRE2 10.43 and 10.44 loses that one with it.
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

    /**
     * What a class of several members is read by, one row for each thing that
     * decides it: the release, "(*NO_JIT)", UTF, the properties of Unicode
     * and an option of "a".
     *
     * @return iterable<string, array{verbs: string, option: string, class: string, flags: string, release: string, apart: bool, subject: string, first: string|null, lost: string}>
     */
    public static function provideClassesOfSeveralMembers(): iterable
    {
        yield 'a printing class the JIT misreads' => ['verbs' => '', 'option' => '', 'class' => '[[:print:]\s]', 'flags' => 'u', 'release' => '10.42', 'apart' => false, 'subject' => "\n", 'first' => null, 'lost' => '10.42 with the JIT'];
        yield 'the same without the JIT' => ['verbs' => '(*NO_JIT)', 'option' => '', 'class' => '[[:print:]\s]', 'flags' => 'u', 'release' => '10.42', 'apart' => true, 'subject' => "\n", 'first' => null, 'lost' => ''];
        yield 'the same without the properties of Unicode' => ['verbs' => '', 'option' => '', 'class' => '[[:print:]\s]', 'flags' => '', 'release' => '10.42', 'apart' => true, 'subject' => "\n", 'first' => null, 'lost' => ''];
        yield 'the same for a release that reads it' => ['verbs' => '', 'option' => '', 'class' => '[[:print:]\s]', 'flags' => 'u', 'release' => '10.43', 'apart' => true, 'subject' => "\n", 'first' => null, 'lost' => '10.42 with the JIT'];
        yield 'any character beside a property, dropped' => ['verbs' => '', 'option' => '', 'class' => '[\p{L}\p{Any}]', 'flags' => '', 'release' => '10.50', 'apart' => false, 'subject' => '1', 'first' => null, 'lost' => 'from 10.45'];
        yield 'the same under UTF' => ['verbs' => '', 'option' => '', 'class' => '[\p{L}\p{Any}]', 'flags' => 'u', 'release' => '10.50', 'apart' => true, 'subject' => '1', 'first' => null, 'lost' => ''];
        yield 'all but a digit of the tables and a POSIX class' => ['verbs' => '(*UTF)', 'option' => '', 'class' => '[\D[:digit:]]', 'flags' => '', 'release' => '10.44', 'apart' => false, 'subject' => "\u{101}", 'first' => null, 'lost' => '10.44'];
        yield 'the same for a release that holds them' => ['verbs' => '(*UTF)', 'option' => '', 'class' => '[\D[:digit:]]', 'flags' => '', 'release' => '10.50', 'apart' => true, 'subject' => "\u{101}", 'first' => null, 'lost' => '10.44'];
        yield 'the same under the properties of Unicode' => ['verbs' => '', 'option' => '', 'class' => '[\D[:digit:]]', 'flags' => 'u', 'release' => '10.44', 'apart' => true, 'subject' => "\u{101}", 'first' => null, 'lost' => ''];
        yield 'all but a letter of the tables and a POSIX class' => ['verbs' => '(*UTF)', 'option' => '', 'class' => '[[:^alpha:][:digit:]]', 'flags' => '', 'release' => '10.44', 'apart' => false, 'subject' => "\u{101}", 'first' => null, 'lost' => '10.44'];
        yield 'all but a space kept to ASCII, and a letter' => ['verbs' => '', 'option' => 'aS', 'class' => '[\Sk]', 'flags' => 'iu', 'release' => '10.44', 'apart' => false, 'subject' => "\u{101}", 'first' => '10.43', 'lost' => '10.44'];
        yield 'the same where another option is set' => ['verbs' => '', 'option' => 'aD', 'class' => '[\Sk]', 'flags' => 'iu', 'release' => '10.44', 'apart' => true, 'subject' => "\u{101}", 'first' => '10.43', 'lost' => ''];
        yield 'all but ASCII, and ASCII' => ['verbs' => '', 'option' => '', 'class' => '[[:^ascii:][:ascii:]]', 'flags' => 'u', 'release' => '10.44', 'apart' => false, 'subject' => "\u{101}", 'first' => null, 'lost' => '10.44'];
    }

    /**
     * @param string|null $first the first release that reads the option
     * @param string      $lost  the engines that find nothing in the subject, which a member of the class takes alone
     */
    #[Test]
    #[DataProvider('provideClassesOfSeveralMembers')]
    public function test_what_decides_whether_the_members_of_a_class_are_read_apart(string $verbs, string $option, string $class, string $flags, string $release, bool $apart, string $subject, ?string $first, string $lost): void
    {
        $body = $verbs.('' === $option ? '' : '(?'.$option.')').'^'.$class.'$';
        $runtime = PcreTarget::runtime();
        if (null === $first || $runtime->pcreAtLeast('10.43')) {
            $isLost = match ($lost) {
                '10.42 with the JIT' => self::runsTheJit() && !$runtime->pcreAtLeast('10.43'),
                '10.44' => !$runtime->pcreAtLeast('10.45'),
                'from 10.45' => $runtime->pcreAtLeast('10.45'),
                default => false,
            };
            if (self::runsAReleaseRead()) {
                $this->assertSame($isLost ? 0 : 1, preg_match('/'.$body.'/'.$flags, $subject), 'PCRE2 '.\PCRE_VERSION);
            }
            $this->assertSame(0, preg_match('/'.$body.'/'.$flags, ''));
        }
        $this->assertSame(null === $first || $runtime->pcreAtLeast('10.43'), EngineProbe::compiles('/'.$body.'/'.$flags));

        $parser = RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]);
        $sequence = $parser->parse('/^'.$class.'$/'.$flags)->pattern;
        $this->assertInstanceOf(SequenceNode::class, $sequence);
        $node = $sequence->children[1];
        $this->assertInstanceOf(CharClassNode::class, $node);
        $this->assertInstanceOf(AlternationNode::class, $node->expression);

        $sets = new ClassMemberSets($body, $flags, $flags, str_contains($flags, 'u') || str_contains($verbs, '(*UTF)'), $parser->target(), '' === $option ? [] : [$option]);
        $this->assertSame($apart, $sets->areReadApart($node->expression->alternatives));
    }

    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_member_alone_is_read_apart_from_the_others(string $class, string $release, bool $apart, int $found): void
    {
        $pattern = '/^'.$class.'$/';
        $this->assertSame($found, preg_match('/(*NO_JIT)'.substr($pattern, 1), '!'));
        if (self::runsTheJit()) {
            $this->assertSame(self::losesWhatStandsBesideNoCharacter() ? 0 : $found, preg_match($pattern, '!'), 'PCRE2 '.\PCRE_VERSION);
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
            $this->assertSame(1, preg_match($any, '1'));
            if (self::runsAReleaseRead()) {
                $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, preg_match($holdsAny, '1'), 'PCRE2 '.\PCRE_VERSION);
            }
            if (self::runsTheJit()) {
                // Compiled again: PHP may have run the first without its JIT.
                $this->assertSame([self::losesWhatStandsBesideNoCharacter() ? 0 : 1, 0], [preg_match(' '.$holdsNone, 'k'), preg_match(' '.$holdsNone, 'a')], 'PCRE2 '.\PCRE_VERSION);
            }
            $this->assertSame([1, 0], [preg_match('/(*NO_JIT)'.substr($holdsNone, 1), 'k'), preg_match('/(*NO_JIT)'.substr($holdsNone, 1), 'a')]);
            $this->assertSame([1, 0], [preg_match($letter, 'k'), preg_match($letter, 'a')]);
        }

        $this->assertSame($holdsAny, self::rewritten($holdsAny, '10.50', false));
        $this->assertSame($holdsNone, self::rewritten($holdsNone, '10.44', true));
        $this->assertSame($letter, self::rewritten($holdsNone, '10.50', true));

        // Without the JIT, everything above but its own oracle has run.
        $this->requiresJit($holdsNone);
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
        yield 'that class in a group read in either case' => ['branches' => '\d|(?i:[\x{100}\x{104}]|[\x{3F4}-\x{520}])', 'class' => '(?:\d|(?i:[\x{100}\x{104}\x{3F4}-\x{520}]))', 'flags' => 'u', 'isMisread' => true];
        yield 'U+0100 alone beside a type, in both cases' => ['branches' => '\s|\x{100}|7', 'class' => '[\s\x{100}7]', 'flags' => 'iu', 'isMisread' => false];
        yield 'letters side by side from U+0100 on, in both cases' => ['branches' => '\d|[\x{100}-\x{17F}]', 'class' => '[\d\x{100}-\x{17F}]', 'flags' => 'iu', 'isMisread' => false];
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
        $this->assertSame(0, preg_match($interpreted, "\0b"));
        if (self::runsAReleaseRead()) {
            $this->assertSame($isMisread && PcreTarget::runtime()->pcreAtLeast('10.45') ? 1 : 0, preg_match($interpretedMerged, "\0b"), 'PCRE2 '.\PCRE_VERSION);
        }
        $this->assertSame([1, 1], [preg_match($interpreted, '7b'), preg_match($interpretedMerged, '7b')]);
        $this->assertSame([0, 1, 1], [preg_match($pattern, "\0b"), preg_match($pattern, '7b'), preg_match($merged, '7b')]);
        if (self::runsTheJit()) {
            // Compiled again: PHP may have run the first without its JIT.
            $this->assertSame(0, preg_match(' '.$merged, "\0b"));
        }

        foreach ([true, false] as $isChecked) {
            $this->assertSame($isMisread ? $pattern : $merged, self::rewritten($pattern, '10.50', $isChecked));
            $this->assertSame($isMisread ? $interpreted : $interpretedMerged, self::rewritten($interpreted, '10.50', $isChecked));
            $this->assertSame($interpretedMerged, self::rewritten($interpreted, '10.44', $isChecked));
        }

        // Without the JIT, everything above but its own oracle has run.
        $this->requiresJit($merged);
    }

    /**
     * The one character below U+0100 a class writes keeps the others of it
     * apart from the list, though another member holds it: without it, the
     * interpreter of PCRE2 10.45 and later takes "a" for the class.
     *
     * @return iterable<string, array{pattern: string, shorter: string, isMisread: bool}>
     */
    public static function provideByteAnotherMemberHolds(): iterable
    {
        $even = '\x{200}\x{202}\x{204}\x{206}\x{208}';
        yield 'a digit' => ['pattern' => '/x[^\d0\x{100}-\x{105}'.$even.']b/u', 'shorter' => '/x[^\d\x{100}-\x{105}'.$even.']b/u', 'isMisread' => true];
        yield 'a line feed beside spaces' => ['pattern' => '/x[^\s\n\x{100}-\x{105}'.$even.']b/u', 'shorter' => '/x[^\s\x{100}-\x{105}'.$even.']b/u', 'isMisread' => true];
        yield 'a line feed beside spaces and a letter' => ['pattern' => '/x[^\s\nc\x{100}-\x{105}'.$even.']b/u', 'shorter' => '/x[^\sc\x{100}-\x{105}'.$even.']b/u', 'isMisread' => false];
        yield 'a digit, in both cases' => ['pattern' => '/x[^\d0\x{100}\x{3F4}-\x{520}]b/iu', 'shorter' => '/x[^\d\x{100}\x{3F4}-\x{520}]b/iu', 'isMisread' => true];
        yield 'a digit, in five places' => ['pattern' => '/x[^\d0\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}]b/u', 'shorter' => '/x[^\d\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}]b/u', 'isMisread' => false];
        yield 'two letters, one of them held' => ['pattern' => '/x[^\d0c\x{100}-\x{105}'.$even.']b/u', 'shorter' => '/x[^\dc\x{100}-\x{105}'.$even.']b/u', 'isMisread' => false];
    }

    #[Test]
    #[DataProvider('provideByteAnotherMemberHolds')]
    public function test_a_member_that_keeps_the_class_read_right_stays(string $pattern, string $shorter, bool $isMisread): void
    {
        [$interpreted, $interpretedShorter] = ['/(*NO_JIT)'.substr($pattern, 1), '/(*NO_JIT)'.substr($shorter, 1)];
        $this->assertSame(1, preg_match($interpreted, 'xab'));
        if (self::runsAReleaseRead()) {
            $this->assertSame($isMisread && PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, preg_match($interpretedShorter, 'xab'), 'PCRE2 '.\PCRE_VERSION);
        }
        $this->assertSame([0, 0], [preg_match($pattern, "x\u{100}b"), preg_match($shorter, "x\u{100}b")]);

        foreach ([true, false] as $isChecked) {
            $this->assertSame($isMisread ? $pattern : $shorter, self::rewritten($pattern, '10.50', $isChecked));
            $this->assertSame($shorter, self::rewritten($pattern, '10.44', $isChecked));
        }
    }

    /**
     * A member that keeps the class read right stays, and what stands beside
     * the class is still rewritten.
     */
    #[Test]
    public function test_a_member_that_stays_leaves_the_other_rewrites(): void
    {
        $wide = '\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}\x{208}';
        [$pattern, $rewritten, $shorter] = ['/x[^\d0'.$wide.'](?:b|c)[^\s]/u', '/x[^\d0'.$wide.'][bc]\S/u', '/x[^\d'.$wide.'][bc]\S/u'];
        $found = array_map(static fn (string $asked): array => [preg_match('/(*NO_JIT)'.substr($asked, 1), 'xabd'), preg_match('/(*NO_JIT)'.substr($asked, 1), 'x0bd')], [$pattern, $rewritten, $shorter]);
        $this->assertSame([[1, 0], [1, 0]], [$found[0], $found[1]]);
        if (self::runsAReleaseRead()) {
            $this->assertSame([PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, 0], $found[2], 'PCRE2 '.\PCRE_VERSION);
        }

        foreach ([true, false] as $isChecked) {
            $this->assertSame($rewritten, self::rewritten($pattern, '10.50', $isChecked));
            $this->assertSame($shorter, self::rewritten($pattern, '10.44', $isChecked));
        }
    }

    /**
     * A pattern that holds a class the interpreter misreads stays as it is:
     * a rewrite that leaves none loses what the class took, and one beside
     * the class may move what PCRE2 looks for before it tries a match.
     *
     * @return iterable<string, array{pattern: string, shorter: string, subject: string, found: int}>
     */
    public static function providePatternsWithAMisreadClass(): iterable
    {
        $wide = '\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}\x{208}';
        yield 'a letter that makes it read right' => ['pattern' => '/x(?:['.$wide.']|a)b/u', 'shorter' => '/x['.$wide.'a]b/u', 'subject' => 'xzb', 'found' => 1];
        yield 'characters another member holds' => ['pattern' => '/x[\w'.$wide.']b/u', 'shorter' => '/x\wb/u', 'subject' => 'x-b', 'found' => 1];
        yield 'characters another member of a class of all but holds' => ['pattern' => '/x[^'.$wide.'[:alpha:]]b/u', 'shorter' => '/x[^[:alpha:]]b/u', 'subject' => 'x-b', 'found' => 0];
        yield 'a member of the class beside it' => ['pattern' => '/[\V\Sé]a|[\x{100}\x{3F4}-\x{520}]/iu', 'shorter' => '/[\Vé]a|[\x{100}\x{3F4}-\x{520}]/iu', 'subject' => "\n", 'found' => 1];
    }

    #[Test]
    #[DataProvider('providePatternsWithAMisreadClass')]
    public function test_a_pattern_that_holds_a_class_the_interpreter_misreads_stays(string $pattern, string $shorter, string $subject, int $found): void
    {
        if (self::runsAReleaseRead()) {
            $isMisread = PcreTarget::runtime()->pcreAtLeast('10.45');
            $this->assertSame([$isMisread ? $found : 1 - $found, 1 - $found], [preg_match('/(*NO_JIT)'.substr($pattern, 1), $subject), preg_match('/(*NO_JIT)'.substr($shorter, 1), $subject)], 'PCRE2 '.\PCRE_VERSION);
        }

        foreach ([true, false] as $isChecked) {
            $this->assertSame($pattern, self::rewritten($pattern, '10.50', $isChecked));
            $this->assertSame($shorter, self::rewritten($pattern, '10.44', $isChecked));
        }

        $rewrite = (new Optimizer(RegexParser::create(['cache' => null, 'pcre_version' => '10.44'])))->optimize($pattern);
        $this->assertFalse(RewriteOverARange::holds($rewrite, [RegexParser::create(['cache' => null, 'pcre_version' => '10.50'])]));
        $this->assertTrue(RewriteOverARange::holds($rewrite, [RegexParser::create(['cache' => null, 'pcre_version' => '10.43'])]));

        // What stays as it is written loses nothing.
        $newer = RegexParser::create(['cache' => null, 'pcre_version' => '10.50']);
        $this->assertTrue(RewriteOverARange::holds((new Optimizer($newer))->optimize($pattern), [$newer]));
    }

    /**
     * Up to PCRE2 10.42 the JIT finds no tab in "[[:print:]\s]", whatever
     * stands around it, and takes nothing the class does not say: a rewrite
     * that keeps the class as it is reads alike.
     *
     * @return iterable<string, array{pattern: string, shorter: string}>
     */
    public static function provideRewritesBesideAPrintingClass(): iterable
    {
        yield 'an alternation behind it' => ['pattern' => '/^[[:print:]\s]+(?:a|b)$/u', 'shorter' => '/^[[:print:]\s]+[ab]$/u'];
        yield 'graphic characters and the POSIX class of the space' => ['pattern' => '/^(?:x)[[:graph:][:space:]]*(?:a|b)$/u', 'shorter' => '/^x[[:graph:][:space:]]*[ab]$/u'];
        yield 'printing characters and the POSIX class of the blank' => ['pattern' => '/^(?:x)[[:print:][:blank:]]*(?:a|b)$/u', 'shorter' => '/^x[[:print:][:blank:]]*[ab]$/u'];
        yield 'graphic characters and horizontal spaces' => ['pattern' => '/^[[:graph:]\h]+(?:a|b)$/u', 'shorter' => '/^[[:graph:]\h]+[ab]$/u'];
        yield 'printing characters and vertical spaces' => ['pattern' => '/^[[:print:]\v]+(?:a|b)$/u', 'shorter' => '/^[[:print:]\v]+[ab]$/u'];
        yield 'all but printing characters and horizontal spaces' => ['pattern' => '/^(?:x)[[:^print:]\h]*(?:a|b)$/u', 'shorter' => '/^x[[:^print:]\h]*[ab]$/u'];
        yield 'a count behind it' => ['pattern' => '/^[[:graph:]\s]*[ab]{1}$/u', 'shorter' => '/^[[:graph:]\s]*[ab]$/u'];
    }

    #[Test]
    #[DataProvider('provideRewritesBesideAPrintingClass')]
    public function test_a_class_the_jit_misreads_leaves_the_rewrites_around_it(string $pattern, string $shorter): void
    {
        $this->assertSame([1, 0], [preg_match($pattern, 'xa'), preg_match($pattern, 'xc')]);
        foreach (['xa', 'xc', "\na", "x\tb", "\u{100}a"] as $subject) {
            $this->assertSame(preg_match($pattern, $subject), preg_match($shorter, $subject), bin2hex($subject));
        }

        foreach (['10.37', '10.42', '10.43', '10.50'] as $release) {
            $this->assertSame($shorter, self::rewritten($pattern, $release, true), $release);
        }
    }

    /**
     * A class of all but others takes more than it says where the JIT loses
     * some of them. PCRE2 makes the repeat beside it possessive by what it
     * says, never a repeated group, and the JIT then finds nothing: up to
     * 10.42, "/\n+[^[:print:]\s]/u" in "\n\n".
     *
     * @return iterable<string, array{pattern: string, shorter: string, later: string, subject: string, last: string, found: int}>
     */
    public static function provideRewritesBesideAClassThatTakesMore(): iterable
    {
        yield 'a line feed before all but printing characters' => ['pattern' => '/(?:\n)+[^[:print:]\s]/u', 'shorter' => '/\n+[^[:print:]\s]/u', 'later' => '/\n+[^[:print:]\s]/u', 'subject' => "\n\n", 'last' => '10.42', 'found' => 0];
        yield 'all but printing characters before a line feed' => ['pattern' => '/^(?:[^[:print:]\s])*\n/u', 'shorter' => '/^[^[:print:]\s]*\n/u', 'later' => '/^[^[:print:]\s]*\n/u', 'subject' => "\n", 'last' => '10.42', 'found' => 1];
        yield 'a tab before printing characters and all but spaces' => ['pattern' => '/(?:\t)+[[:print:]\S]/u', 'shorter' => '/\t+[[:print:]\S]/u', 'later' => '/\t+[[:print:]\S]/u', 'subject' => "\t\t", 'last' => '10.42', 'found' => 0];
        yield 'a tab before printing characters and a POSIX class of all but spaces' => ['pattern' => '/(?:\t)+[[:print:][:^space:]]/u', 'shorter' => '/\t+[[:print:][:^space:]]/u', 'later' => '/\t+[[:print:][:^space:]]/u', 'subject' => "\t\t", 'last' => '10.42', 'found' => 0];
        yield 'a tab before printing characters and a property of all but spaces' => ['pattern' => '/(?:\t)+[[:print:]\P{Xsp}]/u', 'shorter' => '/\t+[[:print:]\P{Xsp}]/u', 'later' => '/\t+[[:print:]\P{Xsp}]/u', 'subject' => "\t\t", 'last' => '10.42', 'found' => 0];
        yield 'a tab before printing characters and all but horizontal spaces' => ['pattern' => '/(?:\t)+[[:print:]\H]/u', 'shorter' => '/\t+[[:print:]\H]/u', 'later' => '/\t+[[:print:]\H]/u', 'subject' => "\t\t", 'last' => '10.42', 'found' => 0];
        yield 'a line feed before printing characters and all but vertical spaces' => ['pattern' => '/(?:\n)+[[:print:]\V]/u', 'shorter' => '/\n+[[:print:]\V]/u', 'later' => '/\n+\V/u', 'subject' => "\n\n", 'last' => '10.42', 'found' => 0];
        yield 'printing characters and a wide range, before a line feed' => ['pattern' => '/^(?:[[:print:]\x{A0}-\x{D7FF}])+\n/u', 'shorter' => '/^[[:print:]\x{A0}-\x{D7FF}]+\n/u', 'later' => '/^[[:print:]\x{A0}-\x{D7FF}]+\n/u', 'subject' => "a\n", 'last' => '10.42', 'found' => 1];
        yield 'printing characters, spaces and a wide range, before no character' => ['pattern' => '/^(?:[[:print:]\s\x{A0}-\x{D7FF}])+\x00/u', 'shorter' => '/^[[:print:]\s\x{A0}-\x{D7FF}]+\x00/u', 'later' => '/^[[:print:]\s\x{A0}-\x{D7FF}]+\x00/u', 'subject' => "a\x00", 'last' => '10.42', 'found' => 1];
        yield 'a sign before all but printing characters and a wide range' => ['pattern' => '/(?:!)+[[:^print:]\x{A0}-\x{D7FF}]/u', 'shorter' => '/!+[[:^print:]\x{A0}-\x{D7FF}]/u', 'later' => '/!+[[:^print:]\x{A0}-\x{D7FF}]/u', 'subject' => '!!', 'last' => '10.42', 'found' => 0];
        yield 'an ideographic space before graphic characters and a wide range' => ['pattern' => '/(?:\x{3000})+[[:graph:]\x{4E00}-\x{D7FF}]/u', 'shorter' => '/\x{3000}+[[:graph:]\x{4E00}-\x{D7FF}]/u', 'later' => '/\x{3000}+[[:graph:]\x{4E00}-\x{D7FF}]/u', 'subject' => "\u{3000}\u{3000}", 'last' => '10.42', 'found' => 0];
        yield 'a control character before printing characters and two kinds of space' => ['pattern' => '/(?:\x1F)+[\h[:print:]\s]/u', 'shorter' => '/\x1F+[\h[:print:]\s]/u', 'later' => '/\x1F+[[:print:]\s]/u', 'subject' => "\x1F\x1F", 'last' => '10.42', 'found' => 0];
        yield 'all but a letter and no character, before that letter' => ['pattern' => '/x(?:[^\P{Any}!])+!/u', 'shorter' => '/x[^\P{Any}!]+!/u', 'later' => '/x[^!]+!/u', 'subject' => 'xa!', 'last' => '10.44', 'found' => 1];
    }

    /**
     * @param string $later what is written for a release that reads the class right
     * @param string $last  the last release whose JIT finds the subject with the pattern alone
     * @param int    $found what every other finds
     */
    #[Test]
    #[DataProvider('provideRewritesBesideAClassThatTakesMore')]
    public function test_a_class_that_takes_more_than_it_says_keeps_the_pattern_as_written(string $pattern, string $shorter, string $later, string $subject, string $last, int $found): void
    {
        $this->assertSame([$found, $found, $found], array_map(static fn (string $written): int|false => preg_match('/(*NO_JIT)'.substr($written, 1), $subject), [$pattern, $shorter, $later]));
        if (self::runsTheJit()) {
            $loses = !PcreTarget::runtime()->pcreAtLeast('10.42' === $last ? '10.43' : '10.45') && ('10.42' === $last || PcreTarget::runtime()->pcreAtLeast('10.43'));
            $this->assertSame($loses ? [1, 0] : [$found, $found], [preg_match($pattern, $subject), preg_match($shorter, $subject)], 'PCRE2 '.\PCRE_VERSION);
            if (!$loses) {
                $this->assertSame($found, preg_match($later, $subject), 'PCRE2 '.\PCRE_VERSION);
            }
        }

        foreach ([true, false] as $isChecked) {
            $this->assertSame([$pattern, $later], [self::rewritten($pattern, $last, $isChecked), self::rewritten($pattern, '10.50', $isChecked)]);
        }

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit($pattern);
    }

    /**
     * Of two classes the interpreter misreads, the one takes what the other
     * refuses: the digit in the second would leave the first alone.
     */
    #[Test]
    public function test_a_class_that_makes_up_for_another_stays_as_it_is_read(): void
    {
        $wide = '\x{100}-\x{105}\x{200}\x{202}\x{204}\x{206}\x{208}';
        [$pattern, $merged] = ['/^x(?:[^'.$wide.']|0|['.$wide.'])b/u', '/^x(?:[^'.$wide.']|[0'.$wide.'])b/u'];
        [$interpreted, $interpretedMerged] = ['/(*NO_JIT)'.substr($pattern, 1), '/(*NO_JIT)'.substr($merged, 1)];
        $this->assertSame([1, 1], [preg_match($interpreted, 'xab'), preg_match($interpreted, "x\u{100}b")]);
        $this->assertSame([0, 0], [preg_match($interpreted, 'xb'), preg_match($interpretedMerged, 'xb')]);
        if (self::runsAReleaseRead()) {
            $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, preg_match($interpretedMerged, 'xab'), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach ([true, false] as $isChecked) {
            $this->assertSame($pattern, self::rewritten($pattern, '10.50', $isChecked));
            $this->assertSame($merged, self::rewritten($pattern, '10.44', $isChecked));
        }
    }

    /**
     * The lint names a line feed the spaces hold; it says nothing of a digit
     * beside "\d" under u.
     *
     * @return iterable<string, array{pattern: string, shorter: string, isMisread: bool}>
     */
    public static function provideLineFeedTheSpacesHold(): iterable
    {
        yield from array_filter([...self::provideByteAnotherMemberHolds()], static fn (array $row): bool => str_contains($row['pattern'], '\n'));
    }

    #[Test]
    #[DataProvider('provideLineFeedTheSpacesHold')]
    public function test_the_lint_does_not_ask_to_remove_that_member(string $pattern, string $shorter, bool $isMisread): void
    {
        [$interpreted, $interpretedShorter] = ['/(*NO_JIT)'.substr($pattern, 1), '/(*NO_JIT)'.substr($shorter, 1)];
        $this->assertSame(1, preg_match($interpreted, 'xab'));
        if (self::runsAReleaseRead()) {
            $this->assertSame($isMisread && PcreTarget::runtime()->pcreAtLeast('10.45') ? 0 : 1, preg_match($interpretedShorter, 'xab'), 'PCRE2 '.\PCRE_VERSION);
        }

        foreach (['10.44' => true, '10.50' => !$isMisread] as $release => $isAsked) {
            $violations = Regex::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release])->lint($pattern);
            $this->assertSame($isAsked ? ['Remove "\n": the class matches the same characters without it.'] : [], array_column($violations, 'hint'), $release);
        }
    }

    /**
     * Whether the JIT that runs the test is that of PCRE2 10.43 or 10.44.
     */
    private static function losesWhatStandsBesideNoCharacter(): bool
    {
        return PcreTarget::runtime()->pcreAtLeast('10.43') && !PcreTarget::runtime()->pcreAtLeast('10.45');
    }

    private static function rewritten(string $pattern, string $release, bool $isChecked): string
    {
        $parser = RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]);

        return (new Optimizer($parser))->optimize($pattern, new OptimizerOptions(verifyWithAutomata: $isChecked))->optimized;
    }
}
