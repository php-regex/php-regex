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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The A flag holds a match to the place the search starts at: the start of
 * the subject, or the offset preg_match() is given.
 */
final class AnchoredFlagTest extends TestCase
{
    private const NOTE = 'Wrote /A as "\A" before the pattern. The two agree on one search from the start of the subject: A holds a search from an offset, and each further one of preg_match_all(), preg_replace() or preg_split(), to the place it starts at, where "\A" matches nothing.';

    /**
     * @param array<string, string> $printed the literal each target is given
     */
    #[Test]
    #[DataProvider('providePatterns')]
    public function test_the_anchored_flag_is_written_for_each_target(string $pattern, string $alike, string $alphabet, array $printed): void
    {
        // "\A" says to PCRE what A does, on every subject up to three
        // characters: a match elsewhere is no match, whatever the
        // alternative.
        $subjects = [''];
        for ($length = 0; $length < 3; $length++) {
            foreach ($subjects as $subject) {
                foreach (str_split($alphabet) as $character) {
                    $subjects[] = $subject.$character;
                }
            }

            $subjects = array_values(array_unique($subjects));
        }

        foreach ($subjects as $subject) {
            $this->assertSame(preg_match($alike, $subject, $expected), preg_match($pattern, $subject, $matches), $subject);
            $this->assertSame($expected, $matches, $subject);
        }

        foreach ($printed as $target => $literal) {
            $result = Regex::create()->transpile($pattern, $target);
            $this->assertSame($literal, $result->literal, $target);
            if (\in_array($target, ['python', 'go', 'rust'], true)) {
                $this->assertContains(self::NOTE, $result->notes, $target);
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, alike: string, alphabet: string, printed: array<string, string>}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a sequence' => ['pattern' => '/ab?/A', 'alike' => '/\Aab?/', 'alphabet' => 'ab', 'printed' => [
            'javascript' => '/ab?/y',
            'html_pattern' => '(?:ab?)[\s\S]*',
            'python' => "r'(?a)\\Aab?'",
            'go' => '`\Aab?`',
            'rust' => 'r"\Aab?"',
        ]];
        yield 'alternatives, held by it all' => ['pattern' => '/a|b+/A', 'alike' => '/\A(?:a|b+)/', 'alphabet' => 'ab', 'printed' => [
            'javascript' => '/a|b+/y',
            'html_pattern' => '(?:a|b+)[\s\S]*',
            'python' => "r'(?a)\\A(?:a|b+)'",
            'go' => '`\A(?:a|b+)`',
            'rust' => 'r"\A(?:a|b+)"',
        ]];
        yield 'an option before the alternatives' => ['pattern' => '/(?i)a|b/A', 'alike' => '/\A(?:(?i)a|b)/', 'alphabet' => 'aAbB', 'printed' => [
            'html_pattern' => '(?:[aA]|[bB])[\s\S]*',
            'python' => "r'(?a)\\A(?:(?i:a)|(?i:b))'",
            'go' => '`\A(?:[aA]|[bB])`',
            'rust' => 'r"\A(?:[aA]|[bB])"',
        ]];
        yield 'no line under m' => ['pattern' => '/b/mA', 'alike' => '/\Ab/m', 'alphabet' => "ab\n", 'printed' => [
            'javascript' => '/b/y',
            'html_pattern' => '(?:b)[\s\S]*',
            'python' => "r'(?a)\\Ab'",
            'go' => '`(?m)\Ab`',
            'rust' => 'r"(?m)\Ab"',
        ]];
        yield 'with another flag' => ['pattern' => '/é/iuA', 'alike' => '/\Aé/iu', 'alphabet' => 'a', 'printed' => [
            'javascript' => '/é/iuy',
            'python' => "r'(?i)\\Aé'",
            'go' => '`(?i)\Aé`',
            'rust' => 'r"(?i)\Aé"',
        ]];
        yield 'an end' => ['pattern' => '/a$/AD', 'alike' => '/\Aa$/D', 'alphabet' => "ab\n", 'printed' => [
            'javascript' => '/a$/y',
            'html_pattern' => 'a$',
            'python' => "r'(?a)\\Aa\\Z'",
            'go' => '`\Aa$`',
            'rust' => 'r"\Aa$"',
        ]];
        yield 'a commitment no target but Python has' => ['pattern' => '/\d*+\.?+(\d*+)$/AD', 'alike' => '/\A\d*\.?(\d*)$/D', 'alphabet' => '1.a', 'printed' => [
            'go' => '`\A\d*\.?(\d*)$`',
        ]];
    }

    #[Test]
    public function test_a_sticky_search_starts_where_preg_match_does(): void
    {
        // From an offset A holds the match there, and "\A" to the start of
        // the subject: y is the first, at lastIndex.
        $this->assertSame(1, preg_match('/b/A', 'ab', $matches, 0, 1));
        $this->assertSame(0, preg_match('/\Ab/', 'ab', $matches, 0, 1));
        $this->assertSame(0, preg_match('/b/A', 'aab', $matches, 0, 1));

        $result = Regex::create()->transpile('/b/A', 'javascript');

        $this->assertSame('y', $result->flags);
        $this->assertSame('new RegExp("b", "y")', $result->constructor);
        $this->assertSame(['Wrote /A as the y flag, which holds a match to lastIndex as preg_match() holds it to its offset. The RegExp keeps lastIndex from one call to the next: set it before each one. split() leaves y out, and splits at every match.'], $result->notes);
    }

    /**
     * Each search of preg_replace() and preg_split() starts where the last
     * match ended, and A holds it there: JavaScript gives "xxba" for
     * "aaba".replace(/a/gy, "x") as well, and Python "xaba" for
     * re.sub(r"\Aa", "x", "aaba"), while "bab".split(/a/y) is cut in two.
     */
    #[Test]
    public function test_a_repeated_search_holds_each_match_where_the_last_ended(): void
    {
        $this->assertSame(['xxba', 'xaba'], [preg_replace('/a/A', 'x', 'aaba'), preg_replace('/\Aa/', 'x', 'aaba')]);
        $this->assertSame([['bab'], ['b', 'b']], [preg_split('/a/A', 'bab'), preg_split('/a/', 'bab')]);

        $this->assertSame([self::NOTE], Regex::create()->transpile('/a/A', 'go')->notes);
    }
}
