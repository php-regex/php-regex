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

namespace PHPRegex\Tests\Unit\Explain\Highlighter;

use PHPRegex\Explain\Highlighter\ColorDepth;
use PHPRegex\Explain\Highlighter\HighlightRole;
use PHPRegex\Explain\Highlighter\Palette;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The colours of the highlighter: the stylesheet a page links, the 256 and
 * the 16 colours a terminal without 24 bits gets, and a group's colour at
 * each depth.
 */
final class PaletteTest extends TestCase
{
    /**
     * The light theme by default, the dark one under the dark scheme of the
     * system unless the page says light, and under data-theme="dark".
     */
    #[Test]
    public function test_the_stylesheet_is_the_one_pages_link(): void
    {
        $this->assertStringEqualsFile(__DIR__.'/../../../Fixtures/Highlighter/stylesheet.css', Palette::css());
    }

    /**
     * Each colour of the palette, in both themes and at each depth of a
     * group, and some colours around the grid, map to the colour of the
     * xterm grid nearest to them: 216 of the colour cube, 24 greys.
     */
    #[Test]
    #[DataProvider('provideColours')]
    public function test_a_colour_takes_the_nearest_of_the_xterm_grid(string $hex): void
    {
        $this->assertSame(self::nearestOfTheGrid($hex), Palette::xterm256($hex), $hex);
    }

    /**
     * @return iterable<string, array{hex: string}>
     */
    public static function provideColours(): iterable
    {
        $colours = ['#000000', '#FFFFFF', '#808080', '#FF0000', '#00FF00', '#0000FF', '#5F87AF', '#121212', '#EEEEEE', '#303030', '#3A3A3A', '#B2B2B2', '#D0D0D0', '#9E9E9E', '#AF5F00', '#FFAFD7', '#5FD7AF', '#878787', '#626262', '#4E4E4E', '#1C1C1C'];
        foreach (HighlightRole::cases() as $role) {
            foreach ([false, true] as $light) {
                foreach ([1, 2, 3] as $depth) {
                    $colours[] = (string) Palette::hex($role, $light, $depth);
                }
            }
        }

        foreach (array_unique(array_filter($colours, static fn (string $hex): bool => '' !== $hex)) as $hex) {
            yield $hex => ['hex' => $hex];
        }
    }

    /**
     * The 16 colours are written by hand for each role, a darker one for a
     * light background.
     */
    #[Test]
    public function test_the_sixteen_colours_of_each_theme(): void
    {
        $this->assertSame('94', Palette::sgr(HighlightRole::Escape, false, null, ColorDepth::Ansi16));
        $this->assertSame('34', Palette::sgr(HighlightRole::Escape, true, null, ColorDepth::Ansi16));
        $this->assertSame('96', Palette::sgr(HighlightRole::Bracket, false, null, ColorDepth::Ansi16));
        $this->assertSame('36', Palette::sgr(HighlightRole::Bracket, true, null, ColorDepth::Ansi16));
        $this->assertSame('97', Palette::sgr(HighlightRole::Alternation, false, null, ColorDepth::Ansi16));
        $this->assertSame('30', Palette::sgr(HighlightRole::Alternation, true, null, ColorDepth::Ansi16));
        $this->assertNull(Palette::sgr(HighlightRole::Literal, false, null, ColorDepth::Ansi16));
        $this->assertNull(Palette::sgr(HighlightRole::Escape, false, null, ColorDepth::None));
        $this->assertSame('38;2;165;180;252', Palette::sgr(HighlightRole::Escape, false, null, ColorDepth::TrueColor));
        $this->assertSame('38;5;'.self::nearestOfTheGrid('#A5B4FC'), Palette::sgr(HighlightRole::Escape, false, null, ColorDepth::Ansi256));
    }

    /**
     * A group's parentheses take one of three colours by depth; the fourth
     * level takes the first again, and a group read with no depth the
     * first.
     */
    #[Test]
    public function test_a_group_takes_the_colour_of_its_depth(): void
    {
        $this->assertSame(['#C4B5FD', '#C4B5FD', '#7DD3FC', '#FCD34D', '#C4B5FD'], array_map(static fn (?int $depth): ?string => Palette::hex(HighlightRole::Group, false, $depth), [null, 1, 2, 3, 4]));
        $this->assertSame(['#6D28D9', '#0369A1', '#A16207'], array_map(static fn (int $depth): ?string => Palette::hex(HighlightRole::Group, true, $depth), [1, 2, 3]));
        $this->assertSame(['95', '95', '96', '93', '95'], array_map(static fn (?int $depth): ?string => Palette::sgr(HighlightRole::Group, false, $depth, ColorDepth::Ansi16), [null, 1, 2, 3, 4]));
        $this->assertSame(['35', '34', '33'], array_map(static fn (int $depth): ?string => Palette::sgr(HighlightRole::Group, true, $depth, ColorDepth::Ansi16), [1, 2, 3]));
    }

    /**
     * The colour of the xterm grid at the least distance from $hex, read
     * over the whole grid.
     */
    private static function nearestOfTheGrid(string $hex): int
    {
        $levels = [0, 95, 135, 175, 215, 255];
        $grid = [];
        for ($i = 0; $i < 216; $i++) {
            $grid[16 + $i] = [$levels[intdiv($i, 36)], $levels[intdiv($i, 6) % 6], $levels[$i % 6]];
        }
        for ($i = 0; $i < 24; $i++) {
            $grid[232 + $i] = [8 + 10 * $i, 8 + 10 * $i, 8 + 10 * $i];
        }

        $colour = [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
        $nearest = 16;
        $least = \PHP_INT_MAX;
        foreach ($grid as $index => [$red, $green, $blue]) {
            $distance = ($colour[0] - $red) ** 2 + ($colour[1] - $green) ** 2 + ($colour[2] - $blue) ** 2;
            if ($distance < $least) {
                $least = $distance;
                $nearest = $index;
            }
        }

        return $nearest;
    }
}
