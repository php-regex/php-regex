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

namespace PHPRegex\Tests\Unit\Parser;

use PHPRegex\Parser\ErrorCode;
use PHPRegex\Parser\Exception\SemanticErrorException;
use PHPRegex\Parser\Node\CharTypeNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\NodeFinder;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Parser\Validation\Validator;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\TestUtils\PcreMessageCodes;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "(*UTF)" turns UTF-8 mode on without the "u" flag. PCRE refuses "\C" in a
 * lookbehind there, where the lookbehind is measured ("\C is not allowed in
 * a lookbehind assertion in UTF-8 mode at offset 6"); elsewhere PHP refuses
 * it from 8.4.29, 8.5.14 and 8.6.1, and the library for every PHP.
 */
final class LookbehindBackslashCUnderUtfTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLookbehinds')]
    public function test_backslash_c_in_a_lookbehind_under_utf_is_refused(string $pattern, int $offset): void
    {
        $this->assertFalse(@preg_match($pattern, ''));
        $this->assertSame(
            ['message' => '\C is not allowed in a lookbehind assertion in UTF-8 mode', 'offset' => $offset],
            PcreMessageCodes::read((string) PcreMessageCodes::warningOf($pattern)),
        );

        $result = Regex::create(['cache' => null])->validate($pattern);

        $this->assertFalse($result->isValid);
        $this->assertSame($offset, $result->offset);
        $this->assertSame(ErrorCode::EscapeSingleByteInUtf, $result->errorCode, (string) $result->error);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideLookbehinds(): iterable
    {
        yield 'utf verb' => ['pattern' => '/(*UTF)(?<=b\C)/', 'offset' => 6];
        // The measure follows a call into the group it names, wherever the
        // group stands.
        yield 'in a group a lookbehind calls, after it' => ['pattern' => '/(*UTF)(?<=(?1))(\C)/', 'offset' => 6];
        yield 'in a group a lookbehind calls, before it' => ['pattern' => '/(*UTF)(\C)(?<=(?1))/', 'offset' => 10];
    }

    /**
     * PCRE reads the whole pattern, then measures its lookbehinds, then
     * compiles it, and only then does PHP look for a "\C" in UTF-8 mode: an
     * error PCRE meets on the way comes first, wherever it stands. In a
     * lookbehind, "\C" is refused where the measure meets it, so an item
     * before it the measure cannot bound is refused instead.
     */
    #[Test]
    #[DataProvider('provideEarlierErrors')]
    public function test_an_error_pcre_meets_comes_before_backslash_c_under_utf(string $pattern, int $offset): void
    {
        $warning = PcreMessageCodes::read((string) PcreMessageCodes::warningOf($pattern));
        $this->assertSame($offset, $warning['offset'], $warning['message']);
        $this->assertStringNotContainsString('\C', $warning['message']);

        $result = Regex::create(['cache' => null])->validate($pattern);

        $this->assertFalse($result->isValid);
        $this->assertSame($offset, $result->offset, (string) $result->error);
        $this->assertContains($result->errorCode?->value, PcreMessageCodes::codesFor($warning['message'], PcreTarget::runtime()->pcreVersion), (string) $result->error);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideEarlierErrors(): iterable
    {
        yield 'a group left open after it' => ['pattern' => '/(*UTF)\C(/', 'offset' => 9];
        yield 'a group left open after it and another type' => ['pattern' => '/(*UTF)\d\C(/', 'offset' => 11];
        yield 'a reversed count after it' => ['pattern' => '/(*UTF)\Ca{2,1}/', 'offset' => 13];
        yield 'a code point too large after it' => ['pattern' => '/(*UTF)\C\x{110000}/', 'offset' => 17];
        yield 'a lookbehind of no bound after it' => ['pattern' => '/(*UTF)\C(?<=a+)/', 'offset' => 8];
        yield 'in a lookbehind, a group left open after it' => ['pattern' => '/(*UTF)(?<=\C)(/', 'offset' => 14];
        yield 'in a lookbehind, a code point too large after it' => ['pattern' => '/(*UTF)(?<=\C)\x{110000}/', 'offset' => 22];
        yield 'in a lookbehind, after a repeat of no bound' => ['pattern' => '/(*UTF)(?<=a+\C)/', 'offset' => 6];
        yield 'in a lookbehind, after a lookbehind of no bound' => ['pattern' => '/(*UTF)(?<=a+)(?<=\C)/', 'offset' => 6];
    }

    /**
     * With a branch reset anywhere in the pattern, PCRE2 measures no back
     * reference in a lookbehind: "length of lookbehind assertion is not
     * limited", where the lookbehind starts.
     */
    #[Test]
    #[DataProvider('provideReferencesBesideABranchReset')]
    public function test_a_back_reference_in_a_lookbehind_beside_a_branch_reset_is_not_limited(string $pattern, int $offset): void
    {
        $this->assertFalse(@preg_match($pattern, ''));

        $result = Regex::create(['cache' => null])->validate($pattern);

        $this->assertFalse($result->isValid, $pattern);
        $this->assertSame($offset, $result->offset, $pattern);
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideReferencesBesideABranchReset(): iterable
    {
        yield 'number' => ['pattern' => '/(a)(?|b|c)(?<=\1)/', 'offset' => 10];
        yield 'name' => ['pattern' => '/(?<n>a)(?|b|c)(?<=\k<n>)/', 'offset' => 14];
        yield 'g number' => ['pattern' => '/(a)(?|b|c)(?<=\g1)/', 'offset' => 10];
        yield 'branch reset after the lookbehind' => ['pattern' => '/(a)(?<=\1)(?|b|c)/', 'offset' => 3];
    }

    /**
     * The refusal waits for the walk of the whole pattern to end; a "\C"
     * the validator visits on its own, off a walk, is refused at once.
     */
    #[Test]
    public function test_backslash_c_under_utf_visited_off_a_walk_is_refused_at_once(): void
    {
        $pattern = '/(*UTF)a\C/';
        $tree = RegexParser::create(['cache' => null])->parse($pattern);
        $validator = new Validator(pattern: $pattern);

        try {
            $tree->accept($validator);
            $this->fail('The walk of the whole pattern refuses the "\C".');
        } catch (SemanticErrorException $error) {
            $this->assertSame([ErrorCode::EscapeSingleByteInUtf, 9], [$error->errorCode, $error->offset]);
        }

        $type = NodeFinder::findFirst($tree, static fn (NodeInterface $node): bool => $node instanceof CharTypeNode && 'C' === $node->value);
        $this->assertInstanceOf(CharTypeNode::class, $type);

        $this->expectException(SemanticErrorException::class);
        $type->accept($validator);
    }

    /**
     * Outside a lookbehind, PHP 8.4.29, 8.5.14 and 8.6.1 refuse it after
     * compiling ("using \C is incompatible with UTF-8 mode", GH-25452), as
     * they refuse it under "u"; earlier releases compile it, and matching it
     * can crash them. Like "\C" under "u", it is refused for every PHP, at
     * the "\C".
     */
    #[Test]
    #[DataProvider('provideUtfVerbs')]
    public function test_backslash_c_outside_a_lookbehind_under_utf_is_refused_for_every_php(string $pattern, int $offset): void
    {
        // What this PHP does with it. A development build carries the change
        // from the day it was merged (2026-11-14), which its version does not
        // tell: the 8.7.0-dev of 2026-11-10 compiles it. A release or a
        // candidate does as its version says.
        $compiles = EngineProbe::compiles($pattern);
        if (!str_ends_with(\PHP_VERSION, '-dev')) {
            $refuses = \PHP_VERSION_ID >= 80601 || (\PHP_VERSION_ID >= 80514 && \PHP_VERSION_ID < 80600) || (\PHP_VERSION_ID >= 80429 && \PHP_VERSION_ID < 80500);
            $this->assertSame(!$refuses, $compiles, 'What this PHP does with it.');
        }

        foreach ([['php_version' => '8.2'], ['php_version' => '8.4', 'pcre_version' => '10.42'], ['php_version' => '8.5'], ['php_version' => '8.6'], []] as $target) {
            $result = Regex::create(['cache' => null] + $target)->validate($pattern);

            $this->assertFalse($result->isValid, json_encode($target).($compiles ? ', where this PHP compiles it' : ', as this PHP refuses it'));
            $this->assertSame(ErrorCode::EscapeSingleByteInUtf, $result->errorCode);
            $this->assertSame($offset, $result->offset);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, offset: int}>
     */
    public static function provideUtfVerbs(): iterable
    {
        yield 'utf verb' => ['pattern' => '/(*UTF)b\C/', 'offset' => 9];
        yield 'utf8 verb' => ['pattern' => '/(*UTF8)a\Cb/', 'offset' => 10];
        yield 'after another start option' => ['pattern' => '/(*CR)(*UTF)a\C/', 'offset' => 14];
        // The measure of a lookbehind skips what a lookahead in it holds.
        yield 'in a lookahead inside a lookbehind' => ['pattern' => '/(*UTF)(?<=a(?=\C))/', 'offset' => 16];
        yield 'before a lookbehind' => ['pattern' => '/(*UTF)\C(?<=\1)(a)/', 'offset' => 8];
    }
}
