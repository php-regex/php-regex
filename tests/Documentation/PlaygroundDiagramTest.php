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

namespace PHPRegex\Tests\Documentation;

use PHPRegex\Tests\Support\PlaygroundDriver;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Diagram tab: the pattern drawn as a railroad, the drawing to take
 * away as SVG or PNG, and the Mermaid source of the same drawing. The
 * drawing is a document of its own, shown through an image: its styles
 * never reach the page. The tests read the include and the script as the
 * page ships them.
 */
#[Group('documentation')]
final class PlaygroundDiagramTest extends TestCase
{
    private const INCLUDE = PlaygroundDriver::ROOT.'/docs/_includes/playground.html';
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';

    #[Test]
    public function test_the_diagram_tab_stands_between_format_and_compare(): void
    {
        $xpath = self::include();
        $tab = '//*[@role="tab"][@id="pg-tab-diagram"]';

        $this->assertSame(1, self::nodes($xpath, $tab), 'One Diagram tab.');
        $this->assertSame(1, self::nodes($xpath, $tab.'[@data-tool="diagram"][@aria-controls="pg-tool-diagram"][@title="Diagram"]'), 'It names its panel, and itself in its tip.');
        $label = $xpath->evaluate('string('.$tab.')');
        $this->assertIsString($label);
        $this->assertSame('Diagram', trim($label), 'The strip says Diagram.');
        $this->assertSame(1, self::nodes($xpath, $tab.'/*[1][self::svg][contains(@class, "pg-tab-icon")][@aria-hidden="true"]'), 'It leads with its icon, as every tab does.');
        $this->assertSame(1, self::nodes($xpath, '//*[@role="tabpanel"][@id="pg-tool-diagram"][@aria-labelledby="pg-tab-diagram"]'), 'Its panel is named by the tab.');

        $order = [];
        $tools = $xpath->query('//*[@role="tab"]/@data-tool');
        $this->assertNotFalse($tools);
        foreach ($tools as $tool) {
            $this->assertInstanceOf(\DOMAttr::class, $tool);
            $order[] = $tool->value;
        }
        $this->assertSame(['format', 'diagram', 'compare', 'trace'], array_values(array_intersect($order, ['format', 'diagram', 'compare', 'trace'])), 'After Format, before Compare.');
    }

    #[Test]
    public function test_the_diagram_is_an_image_loaded_from_a_blob(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::between($script, 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n");

        $this->assertStringContainsString("'pg-diagram'", $render, 'The drawing is shown in an image of its own class.');
        $this->assertStringContainsString("'img'", $render, 'An image, created by the script.');
        $this->assertSame(0, self::nodes(self::include(), '//img'.self::has('pg-diagram')), 'The include holds no such image: nothing is fetched for it.');
        $this->assertStringContainsString("'Diagram of the pattern'", $render, 'Its alternative says what it shows.');
        $this->assertSame(1, preg_match('/new Blob\(\[[^\]]*\], \{ type: \x27image\/svg\+xml\x27 \}\)/', $render), 'Loaded from a Blob of SVG: the drawing is a document of its own, its <style> never touches the page.');
        $this->assertStringContainsString('URL.createObjectURL(', $render);
        $this->assertStringContainsString('URL.revokeObjectURL(', $render, 'And the address of the drawing it replaces is revoked.');
    }

    #[Test]
    public function test_no_markup_is_ever_parsed_into_the_page(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertStringNotContainsString('innerHTML', $script, 'Every string reaches the page through textContent, the drawing included.');
        $render = self::between($script, 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n");
        foreach (['insertAdjacentHTML', 'outerHTML', 'document.write'] as $write) {
            $this->assertStringNotContainsString($write, $render, 'The SVG is not written into the page as markup.');
        }
    }

    #[Test]
    public function test_the_svg_the_png_and_the_mermaid_each_have_their_button(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::between($script, 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n");

        $svg = self::actions($render, "'Download SVG',");
        $png = self::actions($render, "'Download PNG',");
        $mermaid = self::actions($render, "'Copy Mermaid',");
        $this->assertNotSame([], $svg, 'Download SVG is a button of its own.');
        $this->assertNotSame([], $png, 'Download PNG is a button of its own.');
        $this->assertNotSame([], $mermaid, 'Copy Mermaid is a button of its own.');

        $this->assertStringContainsString("'pattern.svg'", self::flow($script, $svg[0]), 'The SVG downloads under its name.');
        $this->assertStringContainsString("'pattern.png'", self::flow($script, $png[0]), 'The PNG under its own.');
        // The Mermaid source is what is copied: the value the driver
        // answered, whatever the words said of it are.
        $this->assertMatchesRegularExpression('/copyText\(\s*(?:String\()?[\w.$]*\bmermaid\b/i', self::flow($script, $mermaid[0]), 'Copy Mermaid copies the Mermaid source.');
        // Each download carries its format on it, for the click to read.
        $flow = self::flow($script, $render);
        foreach (['svg', 'png'] as $format) {
            $this->assertSame(1, preg_match('/[\x27"]data-download[\x27"], [\x27]'.$format.'[\x27"]|dataset\.download = [\x27]'.$format.'[\x27"]/', $flow), 'The '.$format.' download carries data-download="'.$format.'".');
        }
    }

    #[Test]
    public function test_the_png_is_drawn_at_a_bounded_scale(): void
    {
        $script = self::source(self::SCRIPT);
        $scale = self::withoutComments(self::between($script, 'function diagramScale(width, height) {', "\n  }\n"));

        // Twice the size at most, and a canvas of 16 777 216 pixels (Safari
        // on iOS) at most; a small drawing is never shrunk.
        $this->assertMatchesRegularExpression('/Math\.min\(\s*2\s*,\s*Math\.sqrt\(\s*16777216\s*\/\s*\(\s*width\s*\*\s*height\s*\)\s*\)/', $scale, 'The scale: twice, or the size that keeps the canvas under its ceiling.');
        // Each side is bounded too — 32 767 pixels, the ceiling of a canvas
        // in Firefox —, for a tall drawing has an area under the first
        // ceiling and a side past the second. The ceiling is divided by
        // each side, or by the larger of the two, inside the bound.
        preg_match_all('/32767\s*\/\s*([\w$]+(?:\.[\w$]+)*)(?:\(([^;)]*)\))?/', $scale, $sides, \PREG_SET_ORDER);
        $this->assertNotSame([], $sides, 'Each side is bounded: 32 767 pixels.');
        $bounded = [];
        foreach ($sides as $side) {
            // A name, or what a function of the two sides is given.
            $given = '' === trim($side[2] ?? '') ? [$side[1]] : preg_split('/\s*,\s*/', trim($side[2]));
            Assert::assertNotFalse($given);
            foreach ($given as $name) {
                if (\in_array($name, ['width', 'height'], true)) {
                    $bounded[] = $name;

                    continue;
                }
                $this->assertMatchesRegularExpression('/\b'.preg_quote($name, '/').'\s*=\s*[^\n;]*(?:\bwidth\b[^\n;]*\bheight\b|\bheight\b[^\n;]*\bwidth\b)/', $scale, 'What the ceiling is divided by is a side of the drawing, the larger when one is named: '.$name.'.');
                $bounded = ['width', 'height'];
            }
        }
        $this->assertSame(['width', 'height'], array_values(array_unique($bounded)), 'Each of the two sides is bounded.');
        $inside = false;
        foreach (self::statements($scale, '32767') as $statement) {
            $inside = $inside || str_contains($statement, 'Math.min(');
        }
        $this->assertTrue($inside, 'And the bound of a side is one of the bounds of the scale.');
        // …and under one when a side asks for it. The heaviest drawing a
        // pattern under the cap makes is 85 986 pixels wide (measured): at
        // the scale of one its PNG is a canvas no browser draws, and the
        // visitor was left with the SVG alone. The drawing shrinks to its
        // ceiling; the SVG download keeps it whole.
        $this->assertStringNotContainsString('Math.max(1', $scale, 'No floor of one: a drawing wider than a side shrinks to it.');

        $png = self::actions(self::between($script, 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n"), "'Download PNG',");
        $this->assertNotSame([], $png, 'Download PNG is a button of its own.');
        $drawing = self::flow($script, $png[0]);
        $this->assertStringContainsString('diagramScale(', $drawing, 'The PNG is drawn at that scale.');
        // The canvas is sized by the floor of each side, a pixel at least:
        // rounding up made 5 288 × 3 173 of a 5 000 × 3 000 drawing —
        // 16 778 824 pixels, over the ceiling —, and a browser that
        // enforces it returns no image.
        foreach (['width', 'height'] as $side) {
            $this->assertSame(1, preg_match('/canvas\.'.$side.' = Math\.max\(1, Math\.floor\('.$side.' \* ([\w$]+)\)\);/', $drawing), 'The '.$side.' of the canvas is rounded down, a pixel at least.');
        }
    }

    /**
     * The drawing sits in a box that scrolls sideways, and the box is
     * walked with a keyboard — a scrollbar says nothing to whoever has no
     * trackpad —: it is a stop of the keyboard, named for a voice.
     */
    #[Test]
    public function test_the_drawing_s_box_is_a_stop_of_the_keyboard_and_named(): void
    {
        $render = self::withoutComments(self::between(self::source(self::SCRIPT), 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n"));

        $this->assertSame(1, preg_match('/(\w+)\s*=\s*text\(\x27div\x27,\s*\x27pg-diagram-box\x27\)/', $render, $box), 'The box is made by the script, as the drawing is.');
        $box = preg_quote($box[1], '/');
        $this->assertMatchesRegularExpression('/\b'.$box.'\.tabIndex\s*=\s*0\b|\b'.$box.'\.setAttribute\(\s*\x27tabindex\x27\s*,\s*\x270\x27\s*\)/', $render, 'The box is a stop of the keyboard.');
        $this->assertMatchesRegularExpression('/\b'.$box.'\.(?:setAttribute\(\s*\x27aria-label\x27|setAttribute\(\s*\x27aria-labelledby\x27|ariaLabel\s*=|title\s*=)/', $render, 'And named for a voice.');
    }

    #[Test]
    public function test_the_mermaid_source_folds_away_with_its_code(): void
    {
        $render = self::between(self::source(self::SCRIPT), 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n");

        $this->assertStringContainsString("'details'", $render, 'The source waits in a folded disclosure.');
        $this->assertStringContainsString("'pg-tool-code'", $render, 'In the code block every tool uses.');
        $this->assertMatchesRegularExpression('/\.mermaid\b/', $render, 'And it is the Mermaid source the driver answered.');
    }

    #[Test]
    public function test_a_refused_pattern_has_nothing_to_draw(): void
    {
        $render = self::between(self::source(self::SCRIPT), 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n");

        $this->assertStringContainsString("faultLine(panel, payload.error, 'Nothing to draw: ')", $render, 'The engine\'s own sentence follows, as on the Format tab.');
    }

    #[Test]
    public function test_the_diagram_is_asked_with_the_other_tools_and_drawn_by_its_panel(): void
    {
        $script = self::source(self::SCRIPT);

        $this->assertStringContainsString("case 'diagram': renderDiagram(panel, answer.payload, announceResult); break;", $script, 'The panel draws what the engine answers, as the other tools do.');
        $this->assertMatchesRegularExpression('/case \x27diagram\x27:/', self::between($script, 'function toolRequest(tool) {', "\n  }\n"), 'A diagram is asked for at every run, on the main engine, with the other tools.');
    }

    #[Test]
    public function test_a_download_is_measured_by_its_format(): void
    {
        $script = self::source(self::SCRIPT);
        $render = self::between($script, 'function renderDiagram(panel, payload, announceResult) {', "\n  }\n");

        foreach (['Download SVG' => 'svg', 'Download PNG' => 'png'] as $label => $format) {
            $actions = self::actions($render, "'".$label."',");
            $this->assertNotSame([], $actions, $label.' is a button of its own.');
            // The gesture says the format — written in it, or read from
            // the button that carries it — and nothing of the pattern: the
            // click's own action, or the panel's, measures it.
            $gesture = '/track\(\x27diagram_downloaded\x27, \{\s*format: (?:\x27'.$format.'\x27|[^{};,]*data-download[^{};,]*)\s*\}\);/';
            $this->assertSame(1, preg_match($gesture, $render."\n".self::flow($script, $actions[0])), $label.' is measured by its format, and nothing of the pattern.');
        }
    }

    /**
     * The actions of the buttons a panel writes with a label: the
     * functions handed to them, whatever the helper is called.
     *
     * @return list<string>
     */
    private static function actions(string $code, string $label): array
    {
        $bodies = [];
        foreach (self::closures($code) as $closure) {
            if (str_contains($closure['line'], $label)) {
                $bodies[] = $closure['body'];
            }
        }

        return $bodies;
    }

    /**
     * The statements of a text a word stands in: each from where the
     * previous one ended to its own ";".
     *
     * @return list<string>
     */
    private static function statements(string $text, string $needle): array
    {
        $found = [];
        $offset = 0;
        while (false !== ($at = strpos($text, $needle, $offset))) {
            $start = $at;
            for ($back = $at; $back > 0 && $at - $back < 300; $back--) {
                if (str_contains(';{}', $text[$back - 1])) {
                    break;
                }
                $start = $back - 1;
            }
            $stop = strpos($text, ';', $at);
            $statement = substr($text, $start, (false === $stop ? $at + 300 : $stop + 1) - $start);
            Assert::assertIsString($statement);
            $found[] = $statement;
            $offset = $at + \strlen($needle);
        }

        return $found;
    }

    private static function include(): \DOMXPath
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?><body>'.self::markup(self::source(self::INCLUDE)).'</body>', \LIBXML_NOERROR | \LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    /**
     * The include without its Liquid comments: what the page shows, not
     * what its author noted.
     */
    private static function markup(string $include): string
    {
        return (string) preg_replace('/\{%-?\s*comment\s*-?%\}.*?\{%-?\s*endcomment\s*-?%\}/s', '', $include);
    }

    private static function nodes(\DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        Assert::assertNotFalse($nodes, $query);

        return $nodes->length;
    }

    private static function has(string $class): string
    {
        return '[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]';
    }

    /**
     * A text of the script without its comments: what a reader is told in
     * a comment is not what the page does. Strings and literals of
     * expressions are left as they are — a quote inside a literal is no
     * string —, and so are the lines: a text reads the same without its
     * comments.
     */
    private static function withoutComments(string $code): string
    {
        $out = '';
        $length = \strlen($code);
        $last = '';
        for ($i = 0; $i < $length; $i++) {
            $character = $code[$i];
            $next = $i + 1 < $length ? $code[$i + 1] : '';
            if ("'" === $character || '"' === $character || '`' === $character) {
                $end = self::pastString($code, $i, $character);
            } elseif ('/' === $character && '/' === $next) {
                $end = strpos($code, "\n", $i);
                if (false === $end) {
                    break;
                }
                $i = $end - 1;

                continue;
            } elseif ('/' === $character && '*' === $next) {
                $end = strpos($code, '*/', $i + 2);
                if (false === $end) {
                    break;
                }
                $out .= str_repeat("\n", substr_count($code, "\n", $i, $end + 2 - $i));
                $i = $end + 1;

                continue;
            } elseif ('/' === $character && self::opensLiteral($last, $out)) {
                $end = self::pastLiteral($code, $i);
            } else {
                $out .= $character;
                if (' ' !== $character && "\t" !== $character && "\n" !== $character && "\r" !== $character) {
                    $last = $character;
                }

                continue;
            }
            // A string or a literal, copied whole.
            $out .= substr($code, $i, $end - $i);
            $i = $end - 1;
            $last = $character;
        }

        return $out;
    }

    /**
     * Where a string that opens at a position ends: after its closing
     * quote — an escaped one is no close.
     */
    private static function pastString(string $code, int $at, string $quote): int
    {
        $length = \strlen($code);
        for ($i = $at + 1; $i < $length; $i++) {
            if ('\\' === $code[$i]) {
                $i++;
            } elseif ($quote === $code[$i]) {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * Where a literal of an expression that opens at a position ends:
     * after its closing slash — one inside a class of characters, or an
     * escaped one, is no close.
     */
    private static function pastLiteral(string $code, int $at): int
    {
        $length = \strlen($code);
        $class = false;
        for ($i = $at + 1; $i < $length; $i++) {
            if ('\\' === $code[$i]) {
                $i++;
            } elseif ('[' === $code[$i]) {
                $class = true;
            } elseif (']' === $code[$i]) {
                $class = false;
            } elseif ('/' === $code[$i] && !$class) {
                return $i + 1;
            }
        }

        return $length;
    }

    /**
     * Whether a slash after what was written opens a literal of an
     * expression rather than a division: after what an operand follows, or
     * after a word an operand follows.
     */
    private static function opensLiteral(string $last, string $written): bool
    {
        if ('' === $last || str_contains('([{:;,=!?&|+-*%^~<>', $last)) {
            return true;
        }

        return 1 === preg_match('/\b(?:return|typeof|case|in|of|instanceof|new|delete|void|do|else|yield)\s*$/', substr($written, -24));
    }

    private static function between(string $haystack, string $from, string $to): string
    {
        $start = strpos($haystack, $from);
        Assert::assertNotFalse($start, $from);
        $end = strpos($haystack, $to, $start + \strlen($from));

        return substr($haystack, $start, false === $end ? null : $end - $start);
    }

    /**
     * Every function the script hands to a call — a listener, a button's
     * action — with the line it stands on: a handler is found by what it
     * is written on, whatever it is called. The outermost first, then
     * those it holds.
     *
     * @return list<array{line: string, body: string}>
     */
    private static function closures(string $code): array
    {
        $found = [];
        // A body may be empty: the closing line then follows the head at
        // once, and swallows nothing of what comes next.
        Assert::assertNotFalse(preg_match_all('/^([ ]+)([^\n]*?\bfunction \([^)]*\) \{)\n((?:(.*?)\n)??)\1\}/ms', $code, $matches, \PREG_SET_ORDER));

        foreach ($matches as $match) {
            $found[] = ['line' => $match[2], 'body' => $match[3]];
            foreach (self::closures($match[3]) as $inner) {
                $found[] = $inner;
            }
        }

        return $found;
    }

    /**
     * A handler's body, with the functions it calls by name: the handlers
     * of this page delegate.
     */
    private static function flow(string $script, string $code): string
    {
        preg_match_all('/\b([A-Za-z_$][\w$]*)\(/', $code, $calls);
        foreach (array_unique($calls[1]) as $name) {
            if (1 === preg_match('/^  (?:async )?function '.preg_quote($name, '/').'\([^)]*\) \{\n((?:(.*?)\n)??)  \}\n/ms', $script, $function)) {
                $code .= "\n".($function[1]);
            }
        }

        return $code;
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents($path);
    }
}
