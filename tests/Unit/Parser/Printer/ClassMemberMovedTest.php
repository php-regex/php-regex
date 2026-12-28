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

namespace PHPRegex\Tests\Unit\Parser\Printer;

use PHPRegex\Parser\Node\AlternationNode;
use PHPRegex\Parser\Node\CharClassNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\Node\SequenceNode;
use PHPRegex\Parser\Printer\PatternPrinter;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A closing bracket, a hyphen and a caret are members written bare at one
 * place of a class alone. A tree whose members were moved prints them with a
 * backslash where they no longer stand there: bare, they would close the
 * class, make a range or negate it.
 */
final class ClassMemberMovedTest extends TestCase
{
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_class_printed_with_its_members_turned_round_matches_the_same(string $pattern, string $asWritten, string $shortened): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($asWritten, \chr($byte)), $asWritten.' on byte '.$byte);
            $this->assertSame(preg_match($pattern, \chr($byte)), preg_match($shortened, \chr($byte)), $shortened.' on byte '.$byte);
        }

        $turned = self::turnedRound(RegexParser::create()->parse($pattern));

        $this->assertSame($asWritten, $turned->accept(PatternPrinter::asWritten()));
        $this->assertSame($shortened, $turned->accept(PatternPrinter::shortened()));
    }

    /**
     * @return iterable<string, array{pattern: string, asWritten: string, shortened: string}>
     */
    public static function provideClasses(): iterable
    {
        yield 'a closing bracket at the front' => ['pattern' => '/[]a]/', 'asWritten' => '/[a\]]/', 'shortened' => '/[a\]]/'];
        yield 'one of a negated class' => ['pattern' => '/[^]a]/', 'asWritten' => '/[^a\]]/', 'shortened' => '/[^a\]]/'];
        yield 'one that opens a range' => ['pattern' => '/[]-a!]/', 'asWritten' => '/[!\]-a]/', 'shortened' => '/[!\]-a]/'];
        yield 'a hyphen after a range' => ['pattern' => '/[a-c-z]/', 'asWritten' => '/[z\-a-c]/', 'shortened' => '/[z\-a-c]/'];
        yield 'a hyphen that opens a range' => ['pattern' => '/[--\/b]/', 'asWritten' => '/[b\--\/]/', 'shortened' => '/[b\--\/]/'];
        yield 'a hyphen from one end to the other' => ['pattern' => '/[-a]/', 'asWritten' => '/[a-]/', 'shortened' => '/[a-]/'];
        yield 'a caret past the front' => ['pattern' => '/[a^]/', 'asWritten' => '/[\^a]/', 'shortened' => '/[\^a]/'];
        yield 'one of a negated class, brought to the front' => ['pattern' => '/[^a^]/', 'asWritten' => '/[^^a]/', 'shortened' => '/[^^a]/'];
        yield 'one with a backslash, moved off the front' => ['pattern' => '/[\^a]/', 'asWritten' => '/[a\^]/', 'shortened' => '/[a^]/'];
        yield 'two dots, the first with a backslash' => ['pattern' => '/[\.a.]/', 'asWritten' => '/[\.a\.]/', 'shortened' => '/[\.a.]/'];
        yield 'two colons' => ['pattern' => '/[\:a:]/', 'asWritten' => '/[\:a\:]/', 'shortened' => '/[\:a:]/'];
        yield 'two equal signs' => ['pattern' => '/[\=a=]/', 'asWritten' => '/[\=a\=]/', 'shortened' => '/[\=a=]/'];
        yield 'two dots of a negated class' => ['pattern' => '/[^.a.]/', 'asWritten' => '/[^.a.]/', 'shortened' => '/[^.a.]/'];
        yield 'a dot and a colon' => ['pattern' => '/[.a:]/', 'asWritten' => '/[:a.]/', 'shortened' => '/[:a.]/'];
        yield 'a caret that is the delimiter' => ['pattern' => '^[a\^]^', 'asWritten' => '^[\^a]^', 'shortened' => '^[\^a]^'];
    }

    /**
     * A hyphen that ends its class is written bare there. Before a member
     * put after it, bare, it would make a range: "[a-]" with a "z" more is
     * "[a\-z]", and not "[a-z]".
     */
    #[Test]
    #[DataProvider('provideClassesEndedByAHyphen')]
    public function test_a_hyphen_takes_a_backslash_before_a_member_put_after_it(string $pattern, string $expected, string $range, string $subject): void
    {
        for ($byte = 0; $byte < 0x80; $byte++) {
            $either = 1 === preg_match($pattern, \chr($byte)) || 'z' === \chr($byte) ? 1 : 0;
            $this->assertSame($either, preg_match($expected, \chr($byte)), $expected.' on byte '.$byte);
        }
        $this->assertSame([0, 1], [preg_match($expected, $subject), preg_match($range, $subject)]);

        $regex = RegexParser::create()->parse($pattern);
        $class = $regex->pattern;
        $this->assertInstanceOf(CharClassNode::class, $class);
        $this->assertInstanceOf(AlternationNode::class, $class->expression);
        $longer = self::withMembers($regex, $class, [...array_values($class->expression->alternatives), RegexParser::create()->parse('/z/')->pattern]);

        $this->assertSame($expected, $longer->accept(PatternPrinter::asWritten()));
        $this->assertSame($expected, $longer->accept(PatternPrinter::shortened()));
    }

    /**
     * @return iterable<string, array{pattern: string, expected: string, range: string, subject: string}>
     */
    public static function provideClassesEndedByAHyphen(): iterable
    {
        yield 'after a letter' => ['pattern' => '/[a-]/', 'expected' => '/[a\-z]/', 'range' => '/[a-z]/', 'subject' => 'm'];
        yield 'after a sign' => ['pattern' => '/[a!-]/', 'expected' => '/[a!\-z]/', 'range' => '/[a!-z]/', 'subject' => '5'];
    }

    /**
     * "[.a.]" is the POSIX element PCRE2 refuses: the first dot keeps its
     * backslash where another ends the class.
     */
    #[Test]
    public function test_a_class_between_two_dots_keeps_the_backslash_of_the_first(): void
    {
        $this->assertStringContainsString('POSIX collating elements are not supported', self::refusal('/[.a.]/'));
        $this->assertSame(1, preg_match('/[\.a.]/', '.'));
        $this->assertSame(1, preg_match('/[\.a\.]/', '.'));

        $regex = RegexParser::create()->parse('/[\.a\.]/');

        $this->assertSame('/[\.a.]/', $regex->accept(PatternPrinter::shortened()));
        $this->assertSame('/[\.a.]/', $regex->accept(PatternPrinter::normalized()));
    }

    /**
     * A node is printed as its pattern writes it: under its delimiter, and
     * under the modifiers the pattern starts with.
     */
    #[Test]
    public function test_a_part_is_printed_as_its_pattern_writes_it(): void
    {
        $this->assertSame(1, preg_match('~\/[\#a] # b~x', '/#'), 'Oracle: neither backslash says anything.');
        $this->assertSame(1, preg_match('~/[#a] # b~x', '/#'));
        $this->assertSame(1, preg_match('~\/[\#a]\ \~~x', '/# ~'));

        $regex = RegexParser::create()->parse('~\/[\#a]\ \~~x');
        $this->assertInstanceOf(SequenceNode::class, $regex->pattern);

        foreach (['asWritten' => ['\/', '[\#a]', '\ ', '\~'], 'shortened' => ['/', '[#a]', '\ ', '\~']] as $kind => $expected) {
            $printer = 'shortened' === $kind ? PatternPrinter::shortened() : PatternPrinter::asWritten();
            $printer->open($regex);
            $this->assertSame($expected, array_map($printer->part(...), $regex->pattern->children), $kind);
        }
    }

    /**
     * An option a part sets ends with that part.
     */
    #[Test]
    public function test_an_option_of_one_part_does_not_reach_the_next(): void
    {
        $this->assertSame(1, preg_match('/(?:(?x)a b) c/', 'ab c'), 'Oracle: the option ends with its group.');

        $printer = PatternPrinter::shortened();
        $printer->open(RegexParser::create()->parse('/(?x)a b/'));
        $space = RegexParser::create()->parse('/ /')->pattern;
        $option = RegexParser::create()->parse('/(?x)/')->pattern;

        $this->assertSame(' ', $printer->part($space));
        $this->assertSame('(?x)', $printer->part($option));
        $this->assertSame(' ', $printer->part($space));
    }

    private static function turnedRound(RegexNode $regex): RegexNode
    {
        $class = $regex->pattern;
        self::assertInstanceOf(CharClassNode::class, $class);
        self::assertInstanceOf(AlternationNode::class, $class->expression);

        return self::withMembers($regex, $class, array_reverse(array_values($class->expression->alternatives)));
    }

    /**
     * The pattern of one class, with these members in it.
     *
     * @param list<NodeInterface> $members
     */
    private static function withMembers(RegexNode $regex, CharClassNode $class, array $members): RegexNode
    {
        return new RegexNode(
            new CharClassNode(new AlternationNode($members, $class->startPosition, $class->endPosition), $class->isNegated, $class->startPosition, $class->endPosition),
            $regex->flags,
            $regex->delimiter,
            $regex->startPosition,
            $regex->endPosition,
            $regex->source,
        );
    }

    /**
     * What PCRE says of a pattern it refuses.
     */
    private static function refusal(string $pattern): string
    {
        error_clear_last();

        return false === @preg_match($pattern, '') ? (string) (error_get_last()['message'] ?? '') : '';
    }
}
