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

namespace PHPRegex\Tests\Unit\Lsp\Converter;

use PHPRegex\LanguageServer\Converter\PositionConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PositionConverterTest extends TestCase
{
    #[Test]
    public function test_offset_to_position_first_line(): void
    {
        $converter = new PositionConverter('hello world');

        $position = $converter->offsetToPosition(0);
        $this->assertSame(['line' => 0, 'character' => 0], $position);

        $position = $converter->offsetToPosition(5);
        $this->assertSame(['line' => 0, 'character' => 5], $position);
    }

    #[Test]
    public function test_offset_to_position_second_line(): void
    {
        $converter = new PositionConverter("hello\nworld");

        $position = $converter->offsetToPosition(6);
        $this->assertSame(['line' => 1, 'character' => 0], $position);

        $position = $converter->offsetToPosition(10);
        $this->assertSame(['line' => 1, 'character' => 4], $position);
    }

    #[Test]
    public function test_offset_to_position_multiple_lines(): void
    {
        $converter = new PositionConverter("line1\nline2\nline3");

        $position = $converter->offsetToPosition(0);
        $this->assertSame(['line' => 0, 'character' => 0], $position);

        $position = $converter->offsetToPosition(6);
        $this->assertSame(['line' => 1, 'character' => 0], $position);

        $position = $converter->offsetToPosition(12);
        $this->assertSame(['line' => 2, 'character' => 0], $position);
    }

    #[Test]
    public function test_position_to_offset(): void
    {
        $converter = new PositionConverter("hello\nworld");

        $this->assertSame(0, $converter->positionToOffset(0, 0));
        $this->assertSame(5, $converter->positionToOffset(0, 5));
        $this->assertSame(6, $converter->positionToOffset(1, 0));
        $this->assertSame(10, $converter->positionToOffset(1, 4));
    }

    #[Test]
    public function test_roundtrip_conversion(): void
    {
        $content = "<?php\npreg_match('/test/', \$t);\n";
        $converter = new PositionConverter($content);

        // Test several offsets
        for ($offset = 0; $offset < \strlen($content); $offset++) {
            $position = $converter->offsetToPosition($offset);
            $backToOffset = $converter->positionToOffset($position['line'], $position['character']);
            $this->assertSame($offset, $backToOffset, "Roundtrip failed for offset $offset");
        }
    }

    #[Test]
    public function test_get_line_content(): void
    {
        $converter = new PositionConverter("line1\nline2\nline3");

        $this->assertSame("line1\n", $converter->getLineContent(0));
        $this->assertSame("line2\n", $converter->getLineContent(1));
        $this->assertSame('line3', $converter->getLineContent(2));
    }

    #[Test]
    public function test_is_offset_in_range(): void
    {
        $converter = new PositionConverter("hello\nworld");

        $start = ['line' => 0, 'character' => 2];
        $end = ['line' => 0, 'character' => 5];

        $this->assertFalse($converter->isOffsetInRange(0, $start, $end));
        $this->assertFalse($converter->isOffsetInRange(1, $start, $end));
        $this->assertTrue($converter->isOffsetInRange(2, $start, $end));
        $this->assertTrue($converter->isOffsetInRange(3, $start, $end));
        $this->assertTrue($converter->isOffsetInRange(5, $start, $end));
        $this->assertFalse($converter->isOffsetInRange(6, $start, $end));
    }

    #[Test]
    public function test_is_position_in_byte_range(): void
    {
        $converter = new PositionConverter("hello\nworld");

        // Range from offset 2 to 5 (characters 'llo')
        $this->assertFalse($converter->isPositionInByteRange(0, 0, 2, 5));
        $this->assertFalse($converter->isPositionInByteRange(0, 1, 2, 5));
        $this->assertTrue($converter->isPositionInByteRange(0, 2, 2, 5));
        $this->assertTrue($converter->isPositionInByteRange(0, 3, 2, 5));
        $this->assertTrue($converter->isPositionInByteRange(0, 5, 2, 5));
        $this->assertFalse($converter->isPositionInByteRange(1, 0, 2, 5));
    }

    #[Test]
    public function test_empty_content(): void
    {
        $converter = new PositionConverter('');

        $position = $converter->offsetToPosition(0);
        $this->assertSame(['line' => 0, 'character' => 0], $position);
    }

    #[Test]
    public function test_single_newline(): void
    {
        $converter = new PositionConverter("\n");

        $position = $converter->offsetToPosition(0);
        $this->assertSame(['line' => 0, 'character' => 0], $position);

        $position = $converter->offsetToPosition(1);
        $this->assertSame(['line' => 1, 'character' => 0], $position);
    }

    #[Test]
    public function test_offset_to_position_counts_utf16_units(): void
    {
        // "héllo " is 7 bytes but 6 UTF-16 code units.
        $converter = new PositionConverter('héllo world');

        $this->assertSame(['line' => 0, 'character' => 6], $converter->offsetToPosition(7));
    }

    #[Test]
    public function test_offset_to_position_counts_a_surrogate_pair_twice(): void
    {
        // U+1F600 is one code point, two UTF-16 code units, four bytes.
        $converter = new PositionConverter("\u{1F600}x");

        $this->assertSame(['line' => 0, 'character' => 2], $converter->offsetToPosition(4));
        $this->assertSame(['line' => 0, 'character' => 3], $converter->offsetToPosition(5));
    }

    #[Test]
    public function test_position_to_offset_round_trips_through_utf16(): void
    {
        $converter = new PositionConverter("héllo\n\u{1F600}monde");

        $this->assertSame(6, $converter->positionToOffset(0, 5));
        $this->assertSame(6, $converter->positionToOffset(0, 6), 'One past the line end is its end, before the line break.');
        $this->assertSame(11, $converter->positionToOffset(1, 2));
        $this->assertSame(['line' => 1, 'character' => 2], $converter->offsetToPosition(11));
    }

    #[Test]
    public function test_a_line_that_is_not_utf8_falls_back_to_bytes(): void
    {
        $converter = new PositionConverter("caf\xE9 bar");

        $this->assertSame(['line' => 0, 'character' => 4], $converter->offsetToPosition(4));
        $this->assertSame(4, $converter->positionToOffset(0, 4));
    }

    /**
     * LSP counts "\n", "\r\n" and a lone "\r" as a line break alike.
     */
    #[Test]
    public function test_every_line_break_the_protocol_names_ends_a_line(): void
    {
        foreach (["\n", "\r\n", "\r"] as $break) {
            $content = 'ab'.$break.'cd'.$break.'ef';
            $converter = new PositionConverter($content);
            $offset = (int) strpos($content, 'e');

            $this->assertSame(['line' => 2, 'character' => 0], $converter->offsetToPosition($offset), json_encode($break) ?: '');
            $this->assertSame(['line' => 2, 'character' => 0], PositionConverter::positionIn($content, $offset), json_encode($break) ?: '');
            $this->assertSame($offset, $converter->positionToOffset(2, 0), json_encode($break) ?: '');
        }

        // "\r\n" is one break, not two.
        $this->assertSame(['line' => 1, 'character' => 0], (new PositionConverter("a\r\nb"))->offsetToPosition(3));
    }

    /**
     * A position past the last line stands at the end of the document, as
     * the protocol reads a character past a line's end.
     */
    #[Test]
    public function test_a_position_past_the_document_is_its_end(): void
    {
        $this->assertSame(5, (new PositionConverter("ab\ncd"))->positionToOffset(9, 0));
    }

    /**
     * A character past the end of a line stands at that line's end, before
     * its line break, as the protocol reads it: never on the next line.
     *
     * @param array{int, int} $position
     */
    #[Test]
    #[DataProvider('providePositionsPastALineEnd')]
    public function test_a_character_past_a_line_end_is_that_line_end(string $content, array $position, int $offset): void
    {
        $this->assertSame($offset, (new PositionConverter($content))->positionToOffset(...$position));
    }

    /**
     * @return iterable<string, array{content: string, position: array{int, int}, offset: int}>
     */
    public static function providePositionsPastALineEnd(): iterable
    {
        yield 'past "\n"' => ['content' => "ab\ncd", 'position' => [0, 100], 'offset' => 2];
        yield 'past "\r\n"' => ['content' => "ab\r\ncd", 'position' => [0, 100], 'offset' => 2];
        yield 'past a lone "\r"' => ['content' => "ab\rcd", 'position' => [0, 100], 'offset' => 2];
        yield 'one past the end' => ['content' => "ab\ncd", 'position' => [0, 3], 'offset' => 2];
        yield 'at the end' => ['content' => "ab\ncd", 'position' => [0, 2], 'offset' => 2];
        yield 'past the last line, which has no break' => ['content' => "ab\ncd", 'position' => [1, 100], 'offset' => 5];
        yield 'past a line holding a character of two units' => ['content' => "a\u{1F600}\nb", 'position' => [0, 9], 'offset' => 5];
        yield 'past an empty line' => ['content' => "\n\nx", 'position' => [1, 4], 'offset' => 1];
        yield 'past a line of bytes that are no UTF-8' => ['content' => "a\xFF\nb", 'position' => [0, 9], 'offset' => 2];
    }

    #[Test]
    public function test_checkpoint_boundaries_preserve_every_prefix_position(): void
    {
        // Exercise split code points, malformed sequences and prefixes before
        // a malformed byte, including lookups in reverse order.
        foreach (['é', '€', "\u{1F600}", "\xFF", "\xC0\xAF", "\xED\xA0\x80", "\xF4\x90\x80\x80", str_repeat("\x80", 8)] as $middle) {
            $content = str_repeat('é', 127).$middle.str_repeat('z', 520)."\n".str_repeat('€', 180);
            $converter = new PositionConverter($content);
            for ($offset = \strlen($content) + 2; $offset >= -1; $offset--) {
                $this->assertSame(PositionConverter::positionIn($content, $offset), $converter->offsetToPosition($offset), "Offset $offset");
            }
        }
    }

    /**
     * A block boundary that splits a code point moves back to its first
     * byte, a continuation byte being 0x80 to 0xBF: here the boundary falls
     * on the last byte of "\u{FF}" (C3 BF), then on the last byte of "€"
     * (E2 82 AC), on a line that ends in ASCII so that every offset past
     * the boundary reads valid text.
     */
    #[Test]
    #[DataProvider('provideSplitCodePoints')]
    public function test_a_block_boundary_inside_a_code_point_moves_to_its_start(string $content): void
    {
        $converter = new PositionConverter($content);
        for ($offset = 0; $offset <= \strlen($content); $offset++) {
            $this->assertSame(PositionConverter::positionIn($content, $offset), $converter->offsetToPosition($offset), "Offset $offset");
        }
    }

    /**
     * @return iterable<string, array{content: string}>
     */
    public static function provideSplitCodePoints(): iterable
    {
        yield 'a two-byte code point ending in 0xBF' => ['content' => str_repeat('é', 127)."z\u{FF}".str_repeat('z', 300)];
        yield 'a three-byte code point' => ['content' => str_repeat('é', 127).'€'.str_repeat('z', 300)];
    }

    #[Test]
    public function test_many_boundaries_on_one_long_line(): void
    {
        $converter = new PositionConverter(str_repeat("é\u{1F600}x", 20000));
        for ($i = 0; $i <= 20000; $i++) {
            $this->assertSame(['line' => 0, 'character' => 4 * $i], $converter->offsetToPosition(7 * $i));
        }
    }
}
