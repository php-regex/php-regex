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
 * What a visitor takes away from the sandbox: its address, and the code
 * that runs what is on screen in their own PHP. The code is a script, not
 * a sketch: a literal PHP reads back into the very bytes of the fields,
 * and a failed match says why instead of returning false into the void.
 */
#[Group('documentation')]
final class PlaygroundTakeAwayTest extends TestCase
{
    private const INCLUDE = PlaygroundDriver::ROOT.'/docs/_includes/playground.html';
    private const SCRIPT = PlaygroundDriver::ROOT.'/docs/assets/js/playground.js';
    private const STYLESHEET = PlaygroundDriver::ROOT.'/docs/assets/css/main.scss';

    #[Test]
    public function test_the_sandbox_offers_its_link_and_its_php_side_by_side(): void
    {
        $xpath = new \DOMXPath(self::document());
        $cluster = '//*[contains(concat(" ", normalize-space(@class), " "), " pg-share-actions ")]';

        $this->assertSame(1, self::matching($xpath, $cluster.'/button[contains(@class, "pg-link-copy")]'));
        $this->assertSame(1, self::matching($xpath, $cluster.'/button[contains(@class, "pg-php-copy")][normalize-space(.)="Copy as PHP"]'));
        $this->assertSame(1, self::matching($xpath, $cluster.'/button[contains(@class, "pg-php-copy")]/svg[@aria-hidden="true"]'), 'The chip carries its icon, as its sibling does.');
    }

    #[Test]
    public function test_the_php_runs_what_is_on_screen_and_says_why_it_failed(): void
    {
        $script = self::source(self::SCRIPT);
        $snippet = self::between($script, 'function phpSnippet() {', "\n  }\n");

        $this->assertStringContainsString('phpString(el.subject.value)', $snippet, 'The text is the one in the field.');
        $this->assertStringContainsString('phpString(el.pattern.value)', $snippet, 'The pattern is the one in the field.');
        $this->assertStringContainsString('preg_match_all(', $snippet, 'The default branch keeps preg_match_all(): every match, as the field underlines them.');
        $this->assertStringContainsString('preg_last_error_msg()', $snippet, 'A failed match says why.');
        $this->assertStringContainsString("copyText(phpSnippet(), 'the PHP code', el.textField);", $script);
    }

    /**
     * The snippet follows the function chosen in the pattern row, and is
     * a script for each: what PHP returns is compared as PHP documents it
     * — false for the four functions that return it, null for
     * preg_replace() — the flags are written by their names, and the limit
     * only when the field holds one.
     */
    #[Test]
    public function test_the_php_runs_the_function_chosen_with_its_flags_and_its_limit(): void
    {
        $snippet = self::between(self::source(self::SCRIPT), 'function phpSnippet() {', "\n  }\n");

        $this->assertMatchesRegularExpression('/callState\(\)|\.function\b|\x27function\x27/', $snippet, 'The snippet follows the function chosen in the pattern row.');
        // preg_match() and preg_match_all() fill $matches on the way: their
        // call stands inside the comparison.
        foreach (['preg_match', 'preg_match_all'] as $function) {
            $this->assertStringContainsString("'if (false === ".$function."('", $snippet, $function.'() returns false: the snippet compares it.');
        }
        // The three others return their answer: the call is kept in a
        // variable first, and the variable is what is compared.
        $this->assertStringContainsString('\'$result = preg_replace(\'', $snippet);
        $this->assertStringContainsString('\'if (null === $result) {\'', $snippet, 'preg_replace() returns null: the snippet compares it.');
        $this->assertStringContainsString('\'$pieces = preg_split(\'', $snippet);
        $this->assertStringContainsString('\'if (false === $pieces) {\'', $snippet, 'preg_split() returns false: the snippet compares it.');
        $this->assertStringContainsString('\'$kept = preg_grep(\'', $snippet);
        // preg_grep() returns the lines it kept before the engine gave up,
        // with a PCRE error: the script reads it right after the call, or
        // would print a partial list as a whole one.
        $this->assertStringContainsString('\'if (false === $kept || PREG_NO_ERROR !== preg_last_error()) {\'', $snippet, 'preg_grep() is compared with its return and with the error read right after it.');
        // The snippet writes PHP: `explode("\n", $subject)`, the backslash
        // escaped once more or not, as the string of the script spells it.
        $this->assertMatchesRegularExpression('/explode\(([["\x27])\\\\{1,2}n\1, \$subject\)/', $snippet, 'preg_grep() reads the lines of the text, as the page does.');
        // The flags by their names, joined for the call — how is PHP's.
        $this->assertMatchesRegularExpression('/\bflags\b[^;\n]{0,24}\.join\(/', $snippet, 'The flags are written by their names.');
        $this->assertStringContainsString('replacement', $snippet, 'And the replacement where it has its place.');
        // The limit only when the field holds one: an `if` of the script —
        // at the start of a line, never the PHP it writes — or a
        // conditional on it; no quote between the two.
        $this->assertMatchesRegularExpression('/^(?:[ ]*)(?:\} else )?if \([^\n]*\blimit\b[^\n]*\) \{$|\blimit\b[^\n;\x27"]*\?/m', $snippet, 'The limit only when the field holds one.');
        // Where each has its place is the driver's table: the replacement
        // is preg_replace()'s alone, the limit preg_replace()'s and
        // preg_split()'s.
        foreach (explode("\n", $snippet) as $line) {
            $code = trim($line);
            if ('' === $code || str_starts_with($code, '//')) {
                continue;
            }
            if (preg_match('/\breplacement\b/', $code)) {
                $this->assertDoesNotMatchRegularExpression('/preg_(?:match|match_all|split|grep)\(/', $code, 'The replacement is written for preg_replace() alone.');
            }
            if (preg_match('/\blimit\b/', $code)) {
                $this->assertDoesNotMatchRegularExpression('/preg_(?:match|match_all|grep)\(/', $code, 'The limit is written for preg_replace() and preg_split() alone.');
            }
        }
    }

    /**
     * The check the copied script makes of a grep, played as PHP runs it.
     * The engine keeps the lines it read before it gave up and returns
     * them with an error (measured on it, under a backtrack limit): the
     * script must report that list, and must accept an empty one when
     * nothing went wrong.
     */
    #[Test]
    public function test_the_php_copied_for_a_grep_reports_a_partial_list_and_keeps_an_empty_one(): void
    {
        $snippet = self::between(self::source(self::SCRIPT), 'function phpSnippet() {', "\n  }\n");
        $this->assertSame(1, preg_match('/if \((false === \$kept[^{]*)\) \{/', $snippet, $guard), 'The check the script makes of the grep.');
        $condition = $guard[1];

        $reported = static function (string $regex, string ...$lines) use ($condition): bool {
            $before = \ini_set('pcre.backtrack_limit', '1000');

            try {
                $kept = preg_grep($regex, $lines);

                return (bool) eval('return ('.$condition.');');
            } finally {
                \ini_set('pcre.backtrack_limit', (string) $before);
            }
        };

        // The engine first: a partial list with an error, an empty list without one.
        $lines = ['ok', \str_repeat('a', 40).'!', 'ok'];
        $limit = \ini_set('pcre.backtrack_limit', '1000');

        try {
            $kept = preg_grep('/\A(?:ok|(a+)+)\z/', $lines);
            $error = preg_last_error();
        } finally {
            \ini_set('pcre.backtrack_limit', (string) $limit);
        }
        // Before PHP 8.6, the lines read before the engine gave up; from 8.6 on, false: the check reports both.
        $this->assertSame(\PHP_VERSION_ID >= 80600 ? false : [0 => 'ok'], $kept);
        $this->assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $error);

        $this->assertTrue($reported('/\A(?:ok|(a+)+)\z/', ...$lines), 'A list the engine gave up on the way is reported, not printed as a whole one.');
        $this->assertFalse($reported('/nothing/', 'a', 'b'), 'An empty list with no error is a result.');
        $this->assertFalse($reported('/^a/', 'a', 'b'), 'A list with no error is a result.');
    }

    /**
     * The literal's rules, held to PHP itself: a single-quoted string
     * reads `\'` as a quote and `\\` as one backslash, and every other
     * backslash as itself. Doubling only the backslashes those two rules
     * would eat keeps the pattern as its author wrote it.
     */
    #[Test]
    #[DataProvider('provideLiterals')]
    public function test_the_literal_reads_back_into_the_same_bytes(string $value): void
    {
        $this->assertStringContainsString("if (character === \"'\") {", self::between(self::source(self::SCRIPT), 'function phpString(value) {', "\n  }\n"));

        $literal = self::literal($value);
        $this->assertSame($value, eval('return '.$literal.';'), $literal);
    }

    /**
     * @return iterable<string, array{value: string}>
     */
    public static function provideLiterals(): iterable
    {
        yield 'plain' => ['value' => '/^(?<date>\d{4})-(\d{2})$/m'];
        yield 'a quote' => ['value' => "/it's/"];
        yield 'an escaped quote' => ['value' => "/\\'/"];
        yield 'an escaped backslash' => ['value' => '/a\\\\d/'];
        yield 'three backslashes' => ['value' => '/\\\\\\d/'];
        yield 'a trailing backslash' => ['value' => 'text\\'];
        yield 'a backslash before the closer' => ['value' => '/a\\\\/'];
        yield 'a newline' => ['value' => "line one\nline two"];
        yield 'unicode' => ['value' => '/\p{Lu}\p{Ll}+/u Ünïcode'];
        yield 'empty' => ['value' => ''];
    }

    #[Test]
    public function test_the_text_editor_fill_outranks_the_narrow_cap(): void
    {
        $stylesheet = self::source(self::STYLESHEET);

        // The narrow layouts cap the input at 30rem with a rule written
        // after the wide one: at equal weight the later rule won, and the
        // mirror, which has no cap, painted a slab under the field.
        $this->assertSame(1, preg_match('/@media \(min-width: 1024px\) \{(?:[^{}]*\{[^{}]*\})*?[^{}]*\.pg-field-text \.pg-editor-subject \.pg-input \{([^}]*)\}/', $stylesheet, $fill));
        $this->assertStringContainsString('max-height: none;', $fill[1]);
    }

    /**
     * The script's rules, said in PHP, so the table above holds both.
     */
    private static function literal(string $value): string
    {
        $out = '';
        $length = \strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $character = $value[$i];
            if ("'" === $character) {
                $out .= "\\'";
            } elseif ('\\' === $character) {
                $next = $value[$i + 1] ?? '';
                $out .= ('' === $next || '\\' === $next || "'" === $next) ? '\\\\' : '\\';
            } else {
                $out .= $character;
            }
        }

        return "'".$out."'";
    }

    private static function document(): \DOMDocument
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"?><body>'.self::source(self::INCLUDE).'</body>', \LIBXML_NOERROR | \LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    private static function matching(\DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes, $query);

        return $nodes->length;
    }

    private static function between(string $haystack, string $from, string $to): string
    {
        $start = strpos($haystack, $from);
        self::assertNotFalse($start, $from);
        $end = strpos($haystack, $to, $start + \strlen($from));

        return substr($haystack, $start, false === $end ? null : $end - $start);
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents($path);
    }
}
