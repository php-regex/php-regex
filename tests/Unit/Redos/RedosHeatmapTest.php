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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Redos\Heatmap;
use PHPRegex\Redos\Hotspot;
use PHPRegex\Redos\RedosSeverity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RedosHeatmapTest extends TestCase
{
    #[Test]
    public function test_highlight_returns_green_body_for_empty_hotspots(): void
    {
        $heatmap = new Heatmap();

        $output = $heatmap->highlight('abc', [], true);

        $this->assertStringContainsString('abc', $output);
    }

    #[Test]
    public function test_highlight_skips_invalid_and_empty_hotspots(): void
    {
        $heatmap = new Heatmap();
        $hotspots = [
            new Hotspot(2, 2, RedosSeverity::Low, 'a', null),
        ];

        $output = $heatmap->highlight('abc', $hotspots, true);

        $this->assertStringContainsString('abc', $output);
    }

    #[Test]
    public function test_highlight_returns_empty_body_when_hotspots_present(): void
    {
        $heatmap = new Heatmap();
        $hotspots = [
            new Hotspot(0, 1, RedosSeverity::Low, 'a', null),
        ];

        $output = $heatmap->highlight('', $hotspots, true);

        $this->assertSame('', $output);
    }

    /**
     * The caller's spelling is applied to each run of one colour, and to
     * the whole body without colours: the colours stay where they were.
     */
    #[Test]
    public function test_highlight_spells_each_run_of_one_colour(): void
    {
        $heatmap = new Heatmap();
        $spell = static fn (string $text): string => strtoupper($text);
        $hotspots = [new Hotspot(1, 3, RedosSeverity::High, 'bc', null)];

        $this->assertSame("\033[32mA\033[0m\033[31mBC\033[0m\033[32mD\033[0m", $heatmap->highlight('abcd', $hotspots, true, $spell));
        $this->assertSame("\033[32mABCD\033[0m", $heatmap->highlight('abcd', [], true, $spell));
        $this->assertSame('ABCD', $heatmap->highlight('abcd', $hotspots, false, $spell));
        $this->assertSame("\033[32ma\033[0m\033[31mbc\033[0m\033[32md\033[0m", $heatmap->highlight('abcd', $hotspots, true));
    }

    #[Test]
    public function test_highlight_uses_red_for_high_severity(): void
    {
        $heatmap = new Heatmap();
        $hotspots = [
            new Hotspot(0, 1, RedosSeverity::High, 'a', null),
        ];

        $output = $heatmap->highlight('abc', $hotspots, true);

        $this->assertStringContainsString("\033[31m", $output);
    }

    #[Test]
    public function test_color_for_level_default(): void
    {
        $heatmap = new Heatmap();
        $ref = new \ReflectionClass($heatmap);
        $method = $ref->getMethod('colorForLevel');
        $color = $method->invoke($heatmap, 5);

        $this->assertSame("\033[90m", $color);
    }
}
