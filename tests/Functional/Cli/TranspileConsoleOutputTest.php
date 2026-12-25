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

use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Cli\Output;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "regex transpile" on a console: the result names the dialect and the
 * source before the translation; a pattern the parser refuses fails with
 * its message, whichever stage of the parser met the fault; and a valid
 * pattern the dialect cannot carry fails with the message of the dialect
 * and where the construct stands.
 */
final class TranspileConsoleOutputTest extends TestCase
{
    /**
     * The dialect is shown under its display name, in the banner's Dialect
     * row and in the verdict: "Target" is the PHP and the PCRE2 a pattern
     * is checked for, as the other commands print it.
     */
    #[Test]
    #[DataProvider('provideDialects')]
    public function test_the_result_names_the_dialect_and_the_source(string $dialect, string $label, string $constructor): void
    {
        [$code, $output] = $this->runRegex(['transpile', '/\d{4}/', '--dialect='.$dialect]);

        $this->assertSame(0, $code);
        $this->assertStringStartsWith('PASS Transpiled to '.$label.".\n", $output);
        $this->assertStringContainsString('Constructor : '.$constructor."\n", $output);
        $this->assertStringNotContainsString('Target', $output, 'Without visuals, no banner.');

        [$code, $output] = $this->runRegex(['transpile', '/\d{4}/', '--dialect='.$dialect], true);

        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^Dialect *: '.preg_quote($label, '/').'$/m', $output);
        $this->assertMatchesRegularExpression('/^Target *: PHP /m', $output);
        $this->assertStringContainsString("  [1/2] Pattern\n      \u{2192} /\\d{4}/\n", $output);
    }

    /**
     * @return iterable<string, array{dialect: string, label: string, constructor: string}>
     */
    public static function provideDialects(): iterable
    {
        yield 'JavaScript' => ['dialect' => 'js', 'label' => 'JavaScript', 'constructor' => 'new RegExp("\\\\d{4}", "")'];
        yield 'the HTML pattern attribute' => ['dialect' => 'html', 'label' => 'HTML pattern attribute', 'constructor' => 'new RegExp("^(?:[\\\\s\\\\S]*(?:\\\\d{4})[\\\\s\\\\S]*)$", "v")'];
        yield 'Python' => ['dialect' => 'python', 'label' => 'Python', 'constructor' => "re.compile(r'\\d{4}', re.ASCII)"];
    }

    /**
     * The validation's message, where in the pattern, and no translation.
     */
    #[Test]
    #[DataProvider('provideMalformedPatterns')]
    public function test_a_malformed_pattern_fails_with_its_message(string $regex, string $message, string $details): void
    {
        [$code, $output] = $this->runRegex(['transpile', $regex, '--dialect=js']);

        $this->assertSame(1, $code);
        $this->assertSame('FAIL Invalid pattern: '.$message."\n".$details, $output);
    }

    /**
     * @return iterable<string, array{regex: string, message: string, details: string}>
     */
    public static function provideMalformedPatterns(): iterable
    {
        yield 'a group left open, met while reading the grammar' => ['regex' => '/a(/', 'message' => 'Expected ) at end of input (found eof).', 'details' => "Line 1: a(\n          ^\n"];
        yield 'a class left open, met while reading the tokens' => ['regex' => '/[a/', 'message' => 'Unclosed character class "]" at end of input.', 'details' => "Line 1: [a\n          ^\nHint: Close the class with \"]\", or write \"\\[\" to match a literal \"[\".\n"];
    }

    #[Test]
    public function test_a_construct_the_dialect_cannot_carry_fails_with_its_offset(): void
    {
        [$code, $output] = $this->runRegex(['transpile', '/a\Kb/', '--dialect=js']);

        $this->assertSame(1, $code);
        $this->assertSame("FAIL Transpile failed: \\K is not supported in JavaScript. Capture what follows it and read the group, as \"a(b)\" for \"a\\Kb\".\nOffset : 1\n", $output);
    }

    /**
     * A warning and a note quote the pattern, and are spelled as the pattern
     * is shown above them: "\x1B[31m" written raw would colour what follows.
     * The JSON output keeps the text, a control escaped as JSON does.
     */
    #[Test]
    #[DataProvider('provideLinesThatQuoteThePattern')]
    public function test_a_line_that_quotes_the_pattern_writes_no_control_raw(string $regex, string $subject, string $row, string $line, string $json): void
    {
        $this->assertSame(1, preg_match($regex, $subject));

        [$code, $output] = $this->runRegex(['transpile', $regex, '--dialect=js']);

        $this->assertSame(0, $code);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80\xAE/', $output, bin2hex($output));
        $this->assertStringContainsString($line, $output);

        [$code, $output] = $this->runRegex(['transpile', $regex, '--dialect=js', '--format=json']);

        $this->assertSame(0, $code);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $output, bin2hex($output));
        $decoded = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded[$row]);
        $this->assertContains($json, $decoded[$row]);
    }

    /**
     * @return iterable<string, array{regex: string, subject: string, row: string, line: string, json: string}>
     */
    public static function provideLinesThatQuoteThePattern(): iterable
    {
        $note = 'Wrote "%s" with every character past ASCII for its bytes above 0x7F: the two agree on a subject that is valid UTF-8.';
        yield 'a note' => [
            'regex' => "/[<\e[31mx\\x80-\\xFF]+/",
            'subject' => "\e",
            'row' => 'notes',
            'line' => \sprintf($note, '[<\x1B[31mx\x80-\xFF]'),
            'json' => \sprintf($note, "[<\e[31mx\\x80-\\xFF]"),
        ];
        $warning = 'Without the u flag "%s" at offset 0 takes one byte in PCRE and one character in this target, so the two differ on a subject holding a character outside ASCII; under u, for UTF-8 subjects, they agree. Add u.';
        yield 'a warning' => [
            'regex' => "/[^\e[31mx]+/",
            'subject' => '<',
            'row' => 'warnings',
            'line' => \sprintf($warning, '[^\x1B[31mx]'),
            'json' => \sprintf($warning, "[^\e[31mx]"),
        ];
        $folded = 'Under /i and u JavaScript folds the case of what "%s" holds, where PCRE does not: the two may differ on a subject that holds one of U+0345, U+0399, U+03B9 and U+1FBE.';
        yield 'a warning, a hidden character by its code point' => [
            'regex' => "/[\\p{L}\u{202E}\u{9B}]/iu",
            'subject' => "\u{202E}",
            'row' => 'warnings',
            'line' => \sprintf($folded, '[\p{L}\x{202E}\x{9B}]'),
            'json' => \sprintf($folded, "[\\p{L}\u{202E}\u{9B}]"),
        ];
    }

    /**
     * The pattern written for the dialect is there to be copied: a character
     * that moves or hides text is written by the escape the dialect reads as
     * it, where PCRE's own "\x{202E}" would be something else to it.
     *
     * @param array{string, string} $rows the literal and the constructor
     */
    #[Test]
    #[DataProvider('provideHiddenCharacters')]
    public function test_a_hidden_character_is_written_as_the_dialect_reads_it(string $regex, string $subject, string $dialect, array $rows): void
    {
        $this->assertSame(1, preg_match($regex, $subject));

        [$code, $output] = $this->runRegex(['transpile', $regex, '--dialect='.$dialect]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Literal     : '.$rows[0]."\nConstructor : ".$rows[1]."\n", $output);
    }

    /**
     * @return iterable<string, array{regex: string, subject: string, dialect: string, rows: array{string, string}}>
     */
    public static function provideHiddenCharacters(): iterable
    {
        $pattern = ['regex' => "/\u{9B}[\u{202E}\u{E0001}]é/u", 'subject' => "\u{9B}\u{E0001}é"];
        $units = '\u009B[\u202E\uDB40\uDC01]é';
        $braces = '\x{9B}[\x{202E}\x{E0001}]é';
        yield 'JavaScript, by its code units' => [...$pattern, 'dialect' => 'js', 'rows' => ['/'.$units.'/u', 'new RegExp("'.$units.'", "u")']];
        yield 'the HTML pattern attribute' => [...$pattern, 'dialect' => 'html', 'rows' => ['[\s\S]*(?:'.$units.')[\s\S]*', 'new RegExp("^(?:[\\\\s\\\\S]*(?:'.$units.')[\\\\s\\\\S]*)$", "v")']];
        yield 'Python' => [...$pattern, 'dialect' => 'python', 'rows' => ["r'\\u009B[\\u202E\\U000E0001]é'", "re.compile(r'\\u009B[\\u202E\\U000E0001]é', 0)"]];
        yield 'Go' => [...$pattern, 'dialect' => 'go', 'rows' => ['`'.$braces.'`', 'regexp.MustCompile(`'.$braces.'`)']];
        yield 'Go, in a string that reads escapes itself, for a backtick' => ['regex' => "/`\u{202E}\u{E0001}/u", 'subject' => "`\u{202E}\u{E0001}", 'dialect' => 'go', 'rows' => ['"`\u202E\U000E0001"', 'regexp.MustCompile("`\u202E\U000E0001")']];
        yield 'Rust' => [...$pattern, 'dialect' => 'rust', 'rows' => ['r"'.$braces.'"', 'Regex::new(r"'.$braces.'").unwrap()']];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function runRegex(array $arguments, bool $visuals = false): array
    {
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);

        $application = ApplicationFactory::create(new Output(false, false, '#', '-', $errors));

        ob_start();

        try {
            $code = $application->run(['regex', '--no-ansi', ...($visuals ? [] : ['--no-visuals']), ...$arguments]);
        } finally {
            $output = (string) ob_get_clean();
        }

        fclose($errors);

        return [$code, $output];
    }
}
