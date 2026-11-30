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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Extract from PlaygroundDriver
 *
 * The paste of a PHP call: what the driver reads of the code a visitor
 * pastes into the pattern field — every pattern with its delimiters and
 * its modifiers, in the order of the code — and what it refuses before
 * reading a token of it. Nothing here judges a pattern: a pasted pattern
 * is handed over as written, and the run says whether the engine compiles
 * it. Every row runs on the tree's driver over src/ and on the bundled
 * driver.
 */
#[Group('documentation')]
final class PlaygroundExtractAnswerTest extends TestCase
{
    private const CODE_CAP = 20000;

    private const OVER_THE_CAP = 'The pasted code is over 20000 bytes.';

    /**
     * What the answer says of a pattern whose spelled bytes read as code
     * points under u.
     */
    private const NOTICE_UNDER_U = 'A pattern holds bytes the page writes \\xHH: under u they read as code points, where the bytes of the code do not compile.';

    /**
     * @return iterable<string, array{driver: string, root: string}>
     */
    public static function provideDrivers(): iterable
    {
        yield from PlaygroundDriver::drivers();
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_extract_reads_the_patterns_of_a_call_and_of_an_attribute_without_its_import(string $driver, string $root): void
    {
        // A snippet may come without its opening tag: the paste assumes it.
        $call = self::extract($driver, $root, "preg_match('/^a-b+/', \$x);");
        $this->assertSame(3, $call['protocol']);
        $this->assertSame(['patterns' => ['/^a-b+/']], $call['extract']);
        $this->assertNull($call['error']);

        // Two patterns, in the order of the code, each with what encloses
        // it: the string literal is read decoded, the modifier is kept.
        $file = self::extract($driver, $root, "<?php\npreg_match('/^a-b+/', \$x);\npreg_replace('/^[A-Z]{2}\\d{3}$/i', '', \$s);\n");
        $this->assertSame(['patterns' => ['/^a-b+/', '/^[A-Z]{2}\d{3}$/i']], $file['extract']);
        $this->assertNull($file['error']);

        // An attribute pasted alone brings no import: the paste assumes the
        // one of Symfony's validator.
        $attribute = self::extract($driver, $root, '#[Assert\Regex("/^\\\\d+$/")]');
        $this->assertSame(['patterns' => ['/^\d+$/']], $attribute['extract']);
        $this->assertNull($attribute['error']);

        // The spelling with a leading backslash names a class of the global
        // namespace: PHP itself never reads it as the alias, and neither does
        // the paste.
        $this->assertSame(['patterns' => []], self::extract($driver, $root, '#[\Assert\Regex("/^\\\\d+$/")]')['extract']);

        // A class pasted without its use lines: the assumed import goes where
        // it binds, after the namespace.
        $class = self::extract($driver, $root, "<?php\n\nnamespace App\\Entity;\n\nclass User\n{\n    #[Assert\\Regex('/x/')]\n    private string \$name;\n}\n");
        $this->assertSame(['patterns' => ['/x/']], $class['extract']);

        // HTML before the tag is not PHP: the assumed import follows the
        // first tag, and nothing of the HTML turns into code.
        $html = self::extract($driver, $root, "<p>preg_match('/a/', \$s)</p><?php\n#[Assert\Regex('/x/')]\n");
        $this->assertSame(['patterns' => ['/x/']], $html['extract']);
    }

    /**
     * A pattern read from a double-quoted literal holds the bytes PHP
     * decoded "\x80" to. A byte that is not UTF-8 is handed over spelled
     * \xHH again, so that the pattern put in the field means what the pasted
     * code means: each handed pattern is asked the same texts as the code's.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_pattern_read_from_a_double_quoted_literal_means_what_the_code_means(string $driver, string $root): void
    {
        foreach ([
            // The class of the high bytes.
            ['<?php preg_match("/[\\x80-\\xFF]/", $s);', "/[\x80-\xFF]/", '/[\\x80-\\xFF]/', ["\xA0" => 1, "\x80" => 1, 'a' => 0]],
            // A lead byte of two, then continuation bytes.
            ['<?php preg_match("/[\\xC0-\\xFF][\\x80-\\xBF]+/", $s);', "/[\xC0-\xFF][\x80-\xBF]+/", '/[\\xC0-\\xFF][\\x80-\\xBF]+/', ["\xE9\x80" => 1, "\xC3\xA9" => 1, "\xBF\xBF" => 0]],
            // The byte 0xA0 alone.
            ['<?php preg_match("/\\xA0/", $s);', "/\xA0/", '/\\xA0/', ["\xA0" => 1, 'a' => 0]],
            // Bytes that are UTF-8 once decoded stay as they are.
            ['<?php preg_match("/caf\\xC3\\xA9/", $s);', "/caf\xC3\xA9/", '/café/', ['café' => 1, 'cafe' => 0]],
        ] as [$code, $codePattern, $handedExpected, $probes]) {
            // The engine first: what the code's pattern answers on the probe texts.
            $engine = [];
            foreach ($probes as $text => $expected) {
                $engine[\bin2hex((string) $text)] = preg_match($codePattern, (string) $text);
                $this->assertSame($expected, $engine[\bin2hex((string) $text)], 'The oracle itself, on '.\bin2hex((string) $text).'.');
            }

            $answer = self::extract($driver, $root, $code);
            $this->assertArrayNotHasKey('fatal', $answer, (string) ($answer['fatal'] ?? ''));
            $this->assertIsArray($answer['extract']);
            $this->assertCount(1, $answer['extract']['patterns']);
            $handed = $answer['extract']['patterns'][0];
            $this->assertSame($handedExpected, $handed, 'The pattern handed over, every byte that is not UTF-8 spelled again.');

            // The oracle: on the same texts, the pattern handed over answers as the code's does.
            foreach ($probes as $text => $expected) {
                $text = (string) $text;
                $this->assertSame($engine[\bin2hex($text)], preg_match($handed, $text), 'On the text '.bin2hex($text).', the pattern handed over means something else than the pasted one.');
            }
        }
    }

    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_extract_reads_nothing_from_a_text_without_a_pattern_and_refuses_a_text_over_the_cap(string $driver, string $root): void
    {
        $sentence = self::extract($driver, $root, 'The quick brown fox jumps over the lazy dog.');
        $this->assertSame(['patterns' => []], $sentence['extract'], 'A text that carries no pattern is an empty list, not a refusal.');
        $this->assertNull($sentence['error']);

        // A pattern written through an interpolation is never read: the
        // paste is an ordinary one.
        $interpolated = self::extract($driver, $root, "<?php\npreg_match(\"/a{\$v}b/\", \$x);\n");
        $this->assertSame(['patterns' => []], $interpolated['extract']);
        $this->assertNull($interpolated['error']);

        // The cap itself is read: 20 000 bytes of code, a pattern among them.
        $code = str_pad("<?php preg_match('/a/', \$x); // ", self::CODE_CAP, 'x');
        $this->assertSame(self::CODE_CAP, \strlen($code));
        $this->assertSame(['patterns' => ['/a/']], self::extract($driver, $root, $code)['extract']);

        // One byte more is refused before a token of it is read: a sentence
        // under error, never a fatal.
        $refused = self::extract($driver, $root, $code.'x');
        $this->assertNull($refused['extract']);
        $error = $refused['error'];
        $this->assertIsArray($error);
        $this->assertSame(self::OVER_THE_CAP, $error['message']);
    }

    /**
     * The spelling changes what a pattern means under u: the bare byte of
     * the code does not compile there, where "\xA0" reads as the code
     * point. Such a pattern is handed over all the same, and the answer
     * says it with a notice: the visitor learns that the pattern of the page
     * is not the one of the code. A pattern that needed no spelling, or
     * that carries no u, brings none.
     */
    #[Test]
    #[DataProvider('provideDrivers')]
    public function test_a_pattern_whose_spelled_bytes_read_differently_under_u_brings_a_notice(string $driver, string $root): void
    {
        // The engine first: the bare byte does not compile under u, the code point matches.
        $warnings = [];
        \set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $this->assertFalse(self::engineMatch("/\xA0/u", "\xA0"));
            $this->assertSame(1, \preg_match('/\xA0/u', "\u{00A0}"));
            // The same byte past leading whitespace, and between brackets.
            foreach ([" /\xA0/u", "<\xA0>u"] as $bare) {
                $this->assertFalse(self::engineMatch($bare, "\xA0"), \bin2hex($bare).' does not compile under u.');
            }
        } finally {
            \restore_error_handler();
        }
        $this->assertCount(3, $warnings);

        $underU = self::extract($driver, $root, '<?php preg_match("/\\xA0/u", $s);');
        $this->assertSame(['patterns' => ['/\\xA0/u']], $underU['extract'], 'The pattern is handed over as the code wrote its escapes.');
        $this->assertContains(self::NOTICE_UNDER_U, $underU['notices'], 'And the answer says that it reads differently under u.');

        // u is read where PHP reads it: after leading whitespace, which PHP
        // skips, and after a closing delimiter that pairs with the opening
        // one; both bare forms are refused under u, above.
        foreach (['<?php preg_match(" /\\xA0/u", $s);', '<?php preg_match("<\\xA0>u", $s);'] as $code) {
            $this->assertContains(self::NOTICE_UNDER_U, self::extract($driver, $root, $code)['notices'], $code);
        }

        // A pattern whose bytes are UTF-8 once decoded, one without u, and
        // one whose spelling is the code's own: nothing to say.
        foreach (['<?php preg_match("/caf\\xC3\\xA9/u", $s);', '<?php preg_match("/\\xA0/", $s);', "<?php preg_match('/\\\\xA0/u', \$s);"] as $code) {
            $this->assertSame([], self::extract($driver, $root, $code)['notices'], $code);
        }
    }

    /**
     * The answer to a paste; a fatal one fails with its own sentence.
     *
     * @return Extract
     */
    private static function extract(string $driver, string $root, string $code): array
    {
        $answer = PlaygroundDriver::extract($driver, $root, $code);
        self::assertArrayNotHasKey('fatal', $answer, (string) ($answer['fatal'] ?? 'The driver answered a fatal.'));

        return $answer;
    }

    /**
     * What the engine answers for a pattern written to fail to compile: the
     * pattern reaches preg_match() as a string the analysis does not fold.
     */
    private static function engineMatch(string $regex, string $subject): int|false
    {
        return \preg_match($regex, $subject);
    }
}
