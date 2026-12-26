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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\CharactersOfASet;
use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\PreparedPattern;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\Engine\PcreEngine;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\LinearTimeAssertions;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A sample is the match and the text an assertion reads around it. An
 * optional item no text matches, as a set that holds no character, takes no
 * turn: a character drawn for it would stand outside the match.
 */
final class SampleOfWhatMatchesNothingTest extends TestCase
{
    use LinearTimeAssertions;
    use PcreGates;
    use PhpUnitForwardCompat;

    /**
     * Before PCRE2 10.45, "\p{Lt}" holds under "i" what it holds without.
     */
    private const FROM_RELEASE = ['10.45' => ['/^\p{Lt}?x$/i', '/^[\p{Lt}]?x$/i']];

    #[Test]
    #[DataProvider('provideItemsThatMatchNothing')]
    public function test_an_optional_item_that_matches_nothing_adds_no_text(string $pattern): void
    {
        for ($seed = 1; $seed <= 20; $seed++) {
            $sample = (new SampleGenerator(seed: $seed))->generate($pattern);

            $this->assertSame(1, preg_match($pattern, $sample, $matches), 'Oracle: '.$pattern.' matches '.$sample.'.');
            $this->assertSame($matches[0], $sample, 'The match is the whole sample.');
        }
    }

    /**
     * @return iterable<string, array{pattern: string}>
     */
    public static function provideItemsThatMatchNothing(): iterable
    {
        yield 'a class of no character, repeated' => ['pattern' => '/[^\p{Any}]*+x/u'];
        yield 'a class that says so twice' => ['pattern' => '/[^\p{Any}\x34\p{Any}]*cat/u'];
        yield 'a class of bytes, up to three' => ['pattern' => '/[^\D\d]{0,3}x/'];
        yield 'a property of none' => ['pattern' => '/\P{Any}?x/u'];
        yield 'a group of a class of no character' => ['pattern' => '/([^\s\S])?x/'];
        yield 'a sequence that needs one' => ['pattern' => '/(?:a[^\s\S]b)*x/'];
        yield 'a class of properties of none' => ['pattern' => '/[\P{Any}\P{Any}]*x/u'];
        yield 'a repeat of one' => ['pattern' => '/(?:[^\s\S]+)?x/'];
        yield 'a repeat of one, counted' => ['pattern' => '/(?:a[^\s\S]{2})?x/'];
        yield 'a property of none, counted' => ['pattern' => '/(?:\P{Any}{2})?x/u'];
        yield 'branches that each need one' => ['pattern' => '/(?:[^\s\S]|\d[^\d\D])*x/'];
        yield 'branches of a reset that each need one' => ['pattern' => '/(?|a([^\s\S])|b(*FAIL))?x/'];
        yield 'a verb that fails' => ['pattern' => '/(?:a(*F))?x/'];
        yield 'a lookahead that fails, after a letter' => ['pattern' => '/(?:a(?!))?x/'];
        yield 'a lookahead that fails, before a letter' => ['pattern' => '/(?:(?!)a)?x/'];
        yield 'a lookbehind that fails' => ['pattern' => '/(?:a(?<!))?x/'];
        yield 'a lookahead of what fails' => ['pattern' => '/(?:a(?=b(?!)))?x/'];
        yield 'a call of a group that needs one' => ['pattern' => '/(?(DEFINE)([^\s\S]))(?1)?x/'];
        yield 'calls of groups that call one another' => ['pattern' => '/(?(DEFINE)(a(?2)?(?3))(b(?1)?)(c(?2)(?1)[^\s\S]))(?:(?1)|(?1))?x/'];
        yield 'a class of one letter whose other cases it leaves out' => ['pattern' => '/[^\x{0}-\x{2129}\x{212b}-\x{10ffff}]?x/iu'];
        yield 'a class of no character, whatever the case' => ['pattern' => '/(?i)[^\s\S]?x/'];
        yield 'a class of no character, under an option the pattern opens with' => ['pattern' => '/(*UCP)[^\s\S]?x/'];
        yield 'an item that fails past a lookahead that accepts' => ['pattern' => '/(?:a(?=x(*ACCEPT))(*FAIL))?x/'];
        yield 'an item that fails past a definition that accepts' => ['pattern' => '/(?:(?(DEFINE)b(*ACCEPT))a(*FAIL))?x/'];
        yield 'an item that fails past a call of a group that accepts' => ['pattern' => '/(?(DEFINE)(a(*ACCEPT)(*FAIL)))(?:(?1)(*FAIL))?x/'];
        yield 'an item that fails before one that accepts' => ['pattern' => '/(?:a(*FAIL)(*ACCEPT))?x/'];
    }

    /**
     * A branch, a turn or a call that may match has the item drawn: each
     * of the texts below is given.
     */
    #[Test]
    #[DataProvider('provideItemsThatMayMatch')]
    public function test_an_optional_item_that_may_match_is_drawn(string $pattern, string $more): void
    {
        $this->requiresPcre2For($pattern, self::FROM_RELEASE);
        $this->assertSame(1, preg_match($pattern, $more, $matches));
        $this->assertSame($more, $matches[0], 'Oracle: the match is the whole text.');

        $samples = [];
        for ($seed = 1; $seed <= 40; $seed++) {
            $samples[] = (new SampleGenerator(seed: $seed))->generate($pattern);
        }

        $this->assertContains($more, $samples);
    }

    /**
     * @return iterable<string, array{pattern: string, more: string}>
     */
    public static function provideItemsThatMayMatch(): iterable
    {
        yield 'one branch that needs a character no set holds' => ['pattern' => '/(?:b|a[^\s\S])?x/', 'more' => 'bx'];
        yield 'an item left out inside it' => ['pattern' => '/(?:b[^\s\S]*)?x/', 'more' => 'bx'];
        yield 'an item repeated no time inside it' => ['pattern' => '/(?:b(?:a(?!)){0})?x/', 'more' => 'bx'];
        // A letter past the first 256: beside "\P{Any}", the JIT of PCRE2
        // 10.44 finds none of those before it.
        yield 'a class of a property of none and a letter' => ['pattern' => '/[\P{Any}\x{100}]?x/u', 'more' => "\u{100}x"];
        yield 'a lookahead that refuses a letter' => ['pattern' => '/(?:b(?!b))?x/', 'more' => 'bx'];
        yield 'a call of a group that calls itself' => ['pattern' => '/(?(DEFINE)(b(?1)?))(?1)?x/', 'more' => 'bx'];
        yield 'a class that names six delimiters' => ['pattern' => '/^[^\/~#%@;]?$/', 'more' => 'a'];
        yield 'the same under "x"' => ['pattern' => '/^[^ ~\/#%@;]?$/x', 'more' => 'a'];
        yield 'a sequence that starts with it' => ['pattern' => '/^(?:[^\/~#%@;]b)?$/', 'more' => 'ab'];
        yield 'a property of none but in the other case' => ['pattern' => '/^\p{Lt}?x$/i', 'more' => 'ax'];
        yield 'the same in a class' => ['pattern' => '/^[\p{Lt}]?x$/i', 'more' => 'ax'];
        yield 'a class of capitals where "i" is turned off' => ['pattern' => '/^(?-i:[^\x00-\x40\x5b-\xff])?x$/i', 'more' => 'Ax'];
        yield 'an accept before an item that fails' => ['pattern' => '/^(?:a{3}(*ACCEPT)(*FAIL))?b$/', 'more' => 'aaa'];
        yield 'a named one' => ['pattern' => '/^(?:a(*ACCEPT:n)(*FAIL))?b$/', 'more' => 'a'];
        yield 'one in a group' => ['pattern' => '/^(?:((?>a(*ACCEPT)))(*FAIL))?b$/', 'more' => 'a'];
        yield 'one in a branch' => ['pattern' => '/^(?:(?:c|a(*ACCEPT))[^\s\S])?b$/', 'more' => 'a'];
        yield 'an optional one' => ['pattern' => '/^(?:a(?:c(*ACCEPT))?(?!))?b$/', 'more' => 'ac'];
        yield 'one in a group a call runs' => ['pattern' => '/^(?(DEFINE)(a(*ACCEPT)(*FAIL)))(?1)?b$/', 'more' => 'ab'];
        yield 'one in a condition' => ['pattern' => '/^(?:(?(?=a)a(*ACCEPT)|c)(*FAIL))?b$/', 'more' => 'a'];
        yield 'one in a script run' => ['pattern' => '/^(?:(*sr:a(*ACCEPT))(*FAIL))?b$/', 'more' => 'a'];
    }

    /**
     * A set holds other characters under other options: it is told to hold
     * none where that is so under those of its pattern, both with "i" and
     * without where an inline setting is met. Oracle: the engine, given the
     * set as the pattern reads it.
     *
     * @param string      $asRead the set alone, under the options it is read under in the pattern
     * @param string|null $held   a character it holds there, or null where it holds none
     */
    #[Test]
    #[DataProvider('provideSetsUnderTheirOptions')]
    public function test_a_set_is_told_to_hold_nothing_under_the_options_of_its_pattern(string $pattern, string $set, string $asRead, ?string $held): void
    {
        $this->requiresCompile($pattern);
        if (null === $held) {
            $this->assertSame(0, preg_match($asRead, str_contains($asRead, '/u') ? CharactersOfASet::COMMON : implode('', array_map(chr(...), range(0, 255)))), 'Oracle: the set holds nothing.');
        } else {
            $this->assertSame(1, preg_match($asRead, $held, $matches), 'Oracle: the set holds the character.');
            $this->assertSame([$held], $matches);
        }

        $prepared = new PreparedPattern(RegexParser::create()->parse($pattern));

        $this->assertSame(null === $held, $prepared->holdsNothing($set, new CharactersOfASet(new PcreEngine())));
    }

    /**
     * @return iterable<string, array{pattern: string, set: string, asRead: string, held: string|null}>
     */
    public static function provideSetsUnderTheirOptions(): iterable
    {
        $cased = PcreTarget::runtime()->pcreAtLeast('10.45') ? 'a' : null;

        yield 'no option' => ['pattern' => '/[^\D\d]?x/', 'set' => '[^\D\d]', 'asRead' => '/[^\D\d]/', 'held' => null];
        yield '"u"' => ['pattern' => '/\P{Any}?x/u', 'set' => '\P{Any}', 'asRead' => '/\P{Any}/u', 'held' => null];
        yield '"i"' => ['pattern' => '/\p{Lt}?x/i', 'set' => '\p{Lt}', 'asRead' => '/\p{Lt}/i', 'held' => $cased];
        yield 'no "i"' => ['pattern' => '/\p{Lt}?x/', 'set' => '\p{Lt}', 'asRead' => '/\p{Lt}/', 'held' => null];
        yield '"i" set inside' => ['pattern' => '/(?i)\p{Lt}?x/', 'set' => '\p{Lt}', 'asRead' => '/(?i)\p{Lt}/', 'held' => $cased];
        yield '"i" turned off inside' => ['pattern' => '/(?-i:[^\x00-\x40\x5b-\xff])?x/i', 'set' => '[^\x00-\x40\x5b-\xff]', 'asRead' => '/(?-i:[^\x00-\x40\x5b-\xff])/i', 'held' => 'A'];
        yield 'another option set inside' => ['pattern' => '/(?s)[^\s\S]?x/', 'set' => '[^\s\S]', 'asRead' => '/(?s)[^\s\S]/', 'held' => null];
        yield 'the letters of ASCII alone in "\w"' => ['pattern' => '/(*UTF)[^\w\P{L}\x00-\x7f]?x/', 'set' => '[^\w\P{L}\x00-\x7f]', 'asRead' => '/(*UTF)[^\w\P{L}\x00-\x7f]/', 'held' => 'é'];
        yield 'the same under "u"' => ['pattern' => '/[^\w\P{L}\x00-\x7f]?x/u', 'set' => '[^\w\P{L}\x00-\x7f]', 'asRead' => '/[^\w\P{L}\x00-\x7f]/u', 'held' => null];
        yield 'the digits of ASCII alone in "\d"' => ['pattern' => '/(?aD)[^\d\P{Nd}]?x/u', 'set' => '[^\d\P{Nd}]', 'asRead' => '/(?aD)[^\d\P{Nd}]/u', 'held' => '٣'];
        // The Kelvin sign is another case of "k" but under "r".
        yield 'the cases of ASCII apart' => ['pattern' => '/[^\x{0}-\x{2129}k\x{212b}-\x{10ffff}]?x/iur', 'set' => '[^\x{0}-\x{2129}k\x{212b}-\x{10ffff}]', 'asRead' => '/[^\x{0}-\x{2129}k\x{212b}-\x{10ffff}]/iur', 'held' => "\u{212a}"];
    }

    /**
     * Each group called is looked into once, however many calls may run it:
     * asked for at each call, the hundreds of groups behind it cost the
     * square of the pattern. Oracle: a call may take its text.
     */
    #[Test]
    public function test_the_optional_calls_of_a_chain_of_groups_read_each_group_once(): void
    {
        $pattern = static function (int $size): string {
            $groups = '';
            for ($group = 2; $group <= $size; $group++) {
                $groups .= \sprintf('(b(?:(?%d)|))', $group);
            }

            return '/(?(DEFINE)'.$groups.'(b))'.str_repeat('(?1)?', $size).'/';
        };
        $this->assertSame(1, preg_match('/^'.substr($pattern(8), 1, -1).'$/', 'bbb'));

        $this->assertLinearTime(function (int $size) use ($pattern): void {
            $this->assertMatchesRegularExpression('/^b*$/D', (new SampleGenerator(seed: 1))->generate($pattern($size)));
        }, 500, 'groups called');
    }

    /**
     * A call visited with no pattern around it names no group: it is not
     * told to match nothing, and is refused once a turn is drawn.
     */
    #[Test]
    public function test_an_optional_call_visited_on_its_own_is_refused(): void
    {
        $this->assertSame([0, 1], [preg_match('/([^\s\S])(?1){0,3}/', 'aa'), preg_match('/^(?(DEFINE)([^\s\S]))(?1){0,3}$/', '')], 'Oracle: the call takes no turn.');
        $call = RegexParser::create()->parse('/([^\s\S])(?1){0,3}/')->pattern->getChildren()[1];
        $this->assertInstanceOf(QuantifierNode::class, $call);

        $this->expectException(SampleGenerationException::class);
        $this->expectExceptionMessageIsOrContains('Sample generation for subroutines is not supported.');
        for ($seed = 1; $seed <= 20; $seed++) {
            $this->assertSame('', $call->accept(new SampleGenerator(seed: $seed)));
        }
    }

    #[Test]
    public function test_no_turn_of_it_makes_up_a_length(): void
    {
        $this->assertSame(1, preg_match('/[^\s\S]*x/', 'xxx', $matches), 'Oracle: the match is one character long.');
        $this->assertSame('x', $matches[0]);

        $this->expectException(SampleGenerationException::class);
        (new SampleGenerator(seed: 1))->generate('/[^\s\S]*x/', 3);
    }
}
