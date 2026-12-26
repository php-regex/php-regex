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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Tests\Support\RunsRegexCli;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "regex transpile" on the console: the warnings and the notes of the
 * translation under their own headings, and a construct the dialect lacks
 * refused with its offset.
 */
final class TranspileConsoleTest extends TestCase
{
    use RunsRegexCli;

    #[Test]
    public function test_transpile_lists_the_warnings_then_the_notes(): void
    {
        // Oracle: "\77" is the octal escape of "?", "\h" a horizontal space.
        $this->assertSame(1, preg_match('/\77\h/m', 'a? b'));
        // Without u "\h" takes the byte 0xA0, where the dialect takes U+00A0, two bytes.
        $this->assertSame(1, preg_match('/\77\h/m', "?\xA0"));
        $this->assertSame(0, preg_match('/\77\h/m', "?\u{A0}"));
        $this->assertSame(1, preg_match('/\77\h/mu', "?\u{A0}"));

        [$code, $stdout] = $this->runRegex(['transpile', '/\77\h/m']);

        $this->assertSame(0, $code);
        $this->assertSame(
            "WARN Transpiled to JavaScript with 2 warnings.\n"
            ."Literal     : /\\x3F[\\x09\\x20\\xA0]/\n"
            ."Constructor : new RegExp(\"\\\\x3F[\\\\x09\\\\x20\\\\xA0]\", \"\")\n"
            ."Warning     : Converted octal escape to hex/Unicode escape for JavaScript.\n"
            ."Warning     : Without the u flag \"\h\" at offset 3 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.\n"
            ."Note        : Converted \\h (horizontal whitespace) to character class.\n"
            ."Note        : Applied /m: \"^\" and \"$\" are written for lines ended by \"\\n\" alone, as PCRE reads them.\n",
            $stdout,
        );
    }

    /**
     * Without u a set that reaches past ASCII takes one byte in PCRE and
     * one character in the dialect: the JSON document says so once, for the
     * first such set, and not at all under u.
     */
    #[Test]
    public function test_transpile_json_warns_once_of_a_set_that_takes_a_byte_without_u(): void
    {
        // Oracle: "é" is two bytes to the dot, and one character under u.
        $this->assertSame(0, preg_match('/^.[^a]$/D', 'éb'));
        $this->assertSame(1, preg_match('/^.[^a]$/Du', 'éb'));

        [$code, $stdout] = $this->runRegex(['transpile', '/^.[^a]$/D', '--dialect=python', '--json']);

        $this->assertSame(0, $code);
        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame("r'(?a)^.[^a]\\Z'", $document['literal'] ?? null);
        $this->assertSame(['Without the u flag "." at offset 1 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.'], $document['warnings'] ?? null);

        [$code, $stdout] = $this->runRegex(['transpile', '/^.[^a]$/Du', '--dialect=python', '--json']);

        $this->assertSame(0, $code);
        $document = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame("r'^.[^a]\\Z'", $document['literal'] ?? null);
        $this->assertSame([], $document['warnings'] ?? null);
    }

    #[Test]
    public function test_transpile_prints_neither_warning_nor_note_for_a_plain_translation(): void
    {
        [$code, $stdout] = $this->runRegex(['transpile', '/ab/']);

        $this->assertSame(0, $code);
        $this->assertSame("PASS Transpiled to JavaScript.\nLiteral     : /ab/\nConstructor : new RegExp(\"ab\", \"\")\n", $stdout);
        $this->assertStringNotContainsString('Warning', $stdout);
        $this->assertStringNotContainsString('Note', $stdout);
    }

    #[Test]
    public function test_transpile_refuses_a_construct_the_dialect_lacks_with_its_offset(): void
    {
        // Oracle: PCRE reads "\K" as a reset of the match start.
        $this->assertSame(1, preg_match('/a\Kb/', 'ab', $matches));
        $this->assertSame(['b'], $matches);

        [$code, $stdout] = $this->runRegex(['transpile', '/a\Kb/']);

        $this->assertSame(1, $code);
        $this->assertSame("FAIL Transpile failed: \\K is not supported in JavaScript. Capture what follows it and read the group, as \"a(b)\" for \"a\\Kb\".\nOffset : 1\n", $stdout);
    }

    #[Test]
    public function test_transpile_refuses_a_flag_the_dialect_lacks_without_an_offset(): void
    {
        $this->assertSame([1, 0], [preg_match('/a/J', 'a'), preg_match('/a/J', 'b')]);

        [$code, $stdout] = $this->runRegex(['transpile', '/a/J']);

        $this->assertSame(1, $code);
        $this->assertSame("FAIL Transpile failed: Unsupported PCRE flag(s) for JavaScript: J.\n", $stdout);
    }
}
