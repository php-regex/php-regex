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

namespace PHPRegex\Explain\Highlighter;

/**
 * The colours of each role, in a dark and a light theme: one source for the
 * terminal and the stylesheet. The dark theme is the one of the code panels
 * of the documentation; each colour reads at 4.5:1 or more on its
 * background. A literal and white space take no colour.
 *
 * @internal the renderers read it
 */
final class Palette
{
    public const DARK_BACKGROUND = '#0B1020';

    public const LIGHT_BACKGROUND = '#FFFFFF';

    /**
     * Each role's colour, dark then light.
     */
    private const COLORS = [
        'delimiter' => ['#7D8799', '#6B7280'],
        'flag' => ['#FDBA74', '#C2410C'],
        'escape' => ['#A5B4FC', '#4338CA'],
        'quote' => ['#7D8799', '#6B7280'],
        'class' => ['#FDBA74', '#B45309'],
        'bracket' => ['#38BDF8', '#0369A1'],
        'name' => ['#FDE68A', '#92400E'],
        'reference' => ['#F9A8D4', '#9D174D'],
        'quantifier' => ['#5EEAD4', '#0F766E'],
        'anchor' => ['#F472B6', '#BE185D'],
        'alternation' => ['#E5E7EB', '#111827'],
        'keyword' => ['#FDA4AF', '#B91C1C'],
        'number' => ['#FDBA74', '#C2410C'],
        'comment' => ['#7D8799', '#6B7280'],
        'error' => ['#F87171', '#DC2626'],
    ];

    /**
     * A group's colour at each of three depths, dark then light: the
     * fourth level takes the first again.
     */
    private const GROUP_COLORS = [['#C4B5FD', '#6D28D9'], ['#7DD3FC', '#0369A1'], ['#FCD34D', '#A16207']];

    /**
     * The 16 colours, written by hand for each role: SGR codes, dark then
     * light.
     */
    private const ANSI16 = [
        'delimiter' => [90, 90],
        'flag' => [33, 33],
        'escape' => [94, 34],
        'quote' => [90, 90],
        'class' => [33, 33],
        'bracket' => [96, 36],
        'name' => [93, 33],
        'reference' => [95, 35],
        'quantifier' => [36, 36],
        'anchor' => [35, 35],
        'alternation' => [97, 30],
        'keyword' => [91, 31],
        'number' => [33, 33],
        'comment' => [90, 90],
        'error' => [31, 31],
    ];

    private const GROUP_ANSI16 = [[95, 35], [96, 34], [93, 33]];

    // The levels of each channel in the colour cube of the xterm grid.
    private const CUBE = [0, 95, 135, 175, 215, 255];

    /**
     * The colour of a role, a group's at its depth; null for a literal and
     * white space.
     */
    public static function hex(HighlightRole $role, bool $light, ?int $depth = null): ?string
    {
        if (HighlightRole::Group === $role) {
            return self::GROUP_COLORS[self::level($depth)][$light ? 1 : 0];
        }

        $colors = self::COLORS[$role->value] ?? null;

        return null === $colors ? null : $colors[$light ? 1 : 0];
    }

    /**
     * The SGR parameters that set the colour of a role, for a terminal of
     * that depth; null where the role takes none.
     */
    public static function sgr(HighlightRole $role, bool $light, ?int $depth, ColorDepth $colors): ?string
    {
        $hex = self::hex($role, $light, $depth);
        if (null === $hex) {
            return null;
        }

        $ansi16 = HighlightRole::Group === $role ? self::GROUP_ANSI16[self::level($depth)] : (self::ANSI16[$role->value] ?? null);

        return match ($colors) {
            ColorDepth::TrueColor => \sprintf('38;2;%d;%d;%d', ...self::rgb($hex)),
            ColorDepth::Ansi256 => '38;5;'.self::xterm256($hex),
            ColorDepth::Ansi16 => null === $ansi16 ? null : (string) $ansi16[$light ? 1 : 0],
            ColorDepth::None => null,
        };
    }

    /**
     * The colour of the xterm grid nearest to a colour: one of the cube's
     * 216, or one of its 24 greys.
     */
    public static function xterm256(string $hex): int
    {
        [$red, $green, $blue] = self::rgb($hex);
        $cube = array_map(static function (int $channel): int {
            $nearest = 0;
            foreach (self::CUBE as $index => $level) {
                if (abs($level - $channel) < abs(self::CUBE[$nearest] - $channel)) {
                    $nearest = $index;
                }
            }

            return $nearest;
        }, [$red, $green, $blue]);
        $cubeDistance = ($red - self::CUBE[$cube[0]]) ** 2 + ($green - self::CUBE[$cube[1]]) ** 2 + ($blue - self::CUBE[$cube[2]]) ** 2;

        $grey = max(0, min(23, (int) round((($red + $green + $blue) / 3 - 8) / 10)));
        $level = 8 + 10 * $grey;
        $greyDistance = ($red - $level) ** 2 + ($green - $level) ** 2 + ($blue - $level) ** 2;

        return $greyDistance < $cubeDistance ? 232 + $grey : 16 + 36 * $cube[0] + 6 * $cube[1] + $cube[2];
    }

    /**
     * The stylesheet of the HTML the highlighter writes: the colours as
     * custom properties on ".rx", light by default, dark under the dark
     * scheme of the system unless the page says data-theme="light", and
     * under data-theme="dark"; hovering a group or a class marks its two
     * ends.
     */
    public static function css(): string
    {
        $css = ".rx {\n".self::properties(true)."}\n\n";
        $css .= "@media (prefers-color-scheme: dark) {\n    :root:not([data-theme=\"light\"]) .rx {\n".self::properties(false, '    ')."    }\n}\n\n";
        $css .= "[data-theme=\"dark\"] .rx {\n".self::properties(false)."}\n\n";

        foreach (array_keys(self::COLORS) as $role) {
            $css .= \sprintf(".rx-%s { color: var(--rx-%s); }\n", $role, $role);
        }

        $css .= ".rx-group { color: var(--rx-group-1); }\n";
        $css .= ".rx-group.rx-depth-2 { color: var(--rx-group-2); }\n";
        $css .= ".rx-group.rx-depth-3 { color: var(--rx-group-3); }\n";
        $css .= ".rx-anchor, .rx-alternation, .rx-keyword { font-weight: 600; }\n";
        $css .= ".rx-comment { font-style: italic; }\n";
        $css .= ".rx-error { text-decoration: underline wavy; }\n";
        $css .= ".rx-pair:hover:not(:has(.rx-pair:hover)) > [data-pair] { text-decoration: underline; }\n";

        return $css;
    }

    private static function properties(bool $light, string $indent = ''): string
    {
        $lines = '';
        foreach (self::COLORS as $role => $colors) {
            $lines .= \sprintf("%s    --rx-%s: %s;\n", $indent, $role, $colors[$light ? 1 : 0]);
        }
        foreach (self::GROUP_COLORS as $level => $colors) {
            $lines .= \sprintf("%s    --rx-group-%d: %s;\n", $indent, $level + 1, $colors[$light ? 1 : 0]);
        }

        return $lines;
    }

    private static function level(?int $depth): int
    {
        return (max(1, $depth ?? 1) - 1) % 3;
    }

    /**
     * @return array{int, int, int}
     */
    private static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }
}
