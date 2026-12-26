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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PHPRegex\Linter\Config\TargetConstraint;
use PHPRegex\Linter\Extraction\TargetMarker;
use PHPRegex\Linter\Extraction\TargetMarkers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "@regex-target" names the PHP and PCRE2 versions the code it covers runs
 * on: its own last line, the line after it for "@regex-target-next-line",
 * the statement or declaration a doc comment opening its line stands
 * before.
 */
final class TargetMarkersTest extends TestCase
{
    #[Test]
    public function test_each_placement_covers_its_lines(): void
    {
        $content = <<<'CODE'
            <?php
            preg_match('/a/', $s); // @regex-target php>=8.4
            // @regex-target-next-line pcre>=10.43
            preg_match('/b/', $s);

            /**
             * Runs on 8.4 only.
             *
             * @regex-target php>=8.4 pcre>=10.43
             */
            #[\Deprecated]
            final class Matcher
            {
                /** @regex-target php^8.5 */
                private const RE = '/c/';

                /**
                 * @regex-target php<8.4
                 */
                public function run(string $s): bool
                {
                    return 1 === preg_match(self::RE, $s);
                }
            }
            $x = 1; /** @regex-target php>=8.3 */
            CODE;

        $this->assertSame([
            ['@regex-target', 2, 2, 2, 'php>=8.4'],
            ['@regex-target-next-line', 3, 4, 4, 'pcre>=10.43'],
            ['@regex-target', 9, 11, 24, 'php>=8.4 pcre>=10.43'],
            ['@regex-target', 14, 15, 15, 'php^8.5'],
            ['@regex-target', 18, 20, 23, 'php<8.4'],
            ['@regex-target', 25, 25, 25, 'php>=8.3'],
        ], array_map(static fn (TargetMarker $marker): array => [$marker->marker, $marker->line, $marker->fromLine, $marker->toLine, $marker->text], TargetMarkers::read($content)));
    }

    /**
     * @return iterable<string, array{text: string, php: list<array{int, int|null}>|null, pcre: list<array{int, int|null}>|null}>
     */
    public static function provideConstraints(): iterable
    {
        yield 'a floor' => ['text' => 'php>=8.4', 'php' => [[80400, null]], 'pcre' => null];
        yield 'a ceiling' => ['text' => 'php<8.4', 'php' => [[0, 80400]], 'pcre' => null];
        yield 'both bounds' => ['text' => 'php>=8.2 <8.4', 'php' => [[80200, 80400]], 'pcre' => null];
        yield 'a caret' => ['text' => 'php ^8.4', 'php' => [[80400, 90000]], 'pcre' => null];
        yield 'an or' => ['text' => 'php~8.2.0 || >=8.4', 'php' => [[80200, 80300], [80400, null]], 'pcre' => null];
        yield 'a release' => ['text' => 'pcre>=10.43', 'php' => null, 'pcre' => [[104300, null]]];
        yield 'both' => ['text' => 'php>=8.4 pcre>=10.43', 'php' => [[80400, null]], 'pcre' => [[104300, null]]];
        yield 'a form feed after it' => ['text' => "php>=8.4\f", 'php' => [[80400, null]], 'pcre' => null];
        yield 'a form feed between the two, and after them' => ['text' => "php>=8.4\f pcre>=10.43 \f", 'php' => [[80400, null]], 'pcre' => [[104300, null]]];
        yield 'a vertical tab after it' => ['text' => "php>=8.4\v", 'php' => [[80400, null]], 'pcre' => null];
    }

    /**
     * @param list<array{int, int|null}>|null $php
     * @param list<array{int, int|null}>|null $pcre
     */
    #[Test]
    #[DataProvider('provideConstraints')]
    public function test_the_constraint_is_read_with_the_composer_interval_parser(string $text, ?array $php, ?array $pcre): void
    {
        $markers = TargetMarkers::read("<?php\npreg_match('/a/', \$s); // @regex-target ".$text."\n");

        $this->assertCount(1, $markers);
        $this->assertNull($markers[0]->error);
        $this->assertInstanceOf(TargetConstraint::class, $markers[0]->constraint);
        $this->assertSame($php, $markers[0]->constraint->php);
        $this->assertSame($pcre, $markers[0]->constraint->pcre);
    }

    /**
     * @return iterable<string, array{text: string}>
     */
    public static function provideMalformedConstraints(): iterable
    {
        yield 'nothing' => ['text' => ''];
        yield 'no keyword' => ['text' => '8.4'];
        yield 'a keyword alone' => ['text' => 'php'];
        yield 'no version' => ['text' => 'php>=eight'];
        yield 'a note after it' => ['text' => 'php>=8.4 because of (?a)'];
        yield 'pcre before php' => ['text' => 'pcre>=10.43 php>=8.4'];
        yield 'twice' => ['text' => 'php>=8.4 php<8.6'];
        yield 'no version before pcre' => ['text' => 'php pcre>=10.43'];
        yield 'no version before pcre, no blank' => ['text' => 'phppcre>=10.43'];
        yield 'no version after pcre' => ['text' => 'php>=8.4 pcre'];
    }

    /**
     * A constraint that cannot be read is never a full-range judgement in
     * silence: the marker carries an error, and no constraint.
     */
    #[Test]
    #[DataProvider('provideMalformedConstraints')]
    public function test_a_malformed_constraint_is_an_error_naming_the_marker(string $text): void
    {
        $markers = TargetMarkers::read("<?php\npreg_match('/a/', \$s); // @regex-target ".$text."\n");

        $this->assertCount(1, $markers);
        $this->assertNull($markers[0]->constraint);
        $this->assertSame(\sprintf('The @regex-target marker holds "%s", which names no PHP or PCRE2 version constraint: write "@regex-target php>=8.4", "@regex-target pcre>=10.43" or "@regex-target php>=8.4 pcre>=10.43".', trim($text)), $markers[0]->error);
    }

    /**
     * What follows a constraint makes it no constraint, however long it is:
     * a text of 64,000 characters is an error of its marker, not one of the
     * regexes that read it.
     *
     * @param list<array{int, int|null}>|null $php
     * @param list<array{int, int|null}>|null $pcre
     */
    #[Test]
    #[DataProvider('provideLongTexts')]
    public function test_a_long_text_after_the_marker_is_read(string $text, ?array $php, ?array $pcre): void
    {
        $markers = TargetMarkers::read("<?php\npreg_match('/a/', \$s); // @regex-target ".$text."\n");

        $this->assertCount(1, $markers);
        $this->assertSame([$php, $pcre], [$markers[0]->constraint?->php, $markers[0]->constraint?->pcre]);
        $this->assertSame(null === $php && null === $pcre, null !== $markers[0]->error);
    }

    /**
     * @return iterable<string, array{text: string, php: list<array{int, int|null}>|null, pcre: list<array{int, int|null}>|null}>
     */
    public static function provideLongTexts(): iterable
    {
        $blanks = str_repeat(' ', 64000);

        yield 'one word' => ['text' => 'php>=8.4 '.str_repeat('x', 64000), 'php' => null, 'pcre' => null];
        yield 'many words' => ['text' => 'php>=8.4 '.str_repeat('see ', 16000), 'php' => null, 'pcre' => null];
        yield 'the start of "pcre", many times' => ['text' => 'php>=8.4 '.str_repeat('pcr', 20000), 'php' => null, 'pcre' => null];
        yield 'a word after the PCRE2 release' => ['text' => 'pcre>=10.43 '.str_repeat('x', 64000), 'php' => null, 'pcre' => null];
        yield 'blanks, then a word' => ['text' => 'php>=8.4'.$blanks.'x', 'php' => null, 'pcre' => null];
        yield 'blanks, then a second constraint' => ['text' => 'php>=8.4'.$blanks.'pcre>=10.43', 'php' => [[80400, null]], 'pcre' => [[104300, null]]];
        yield 'blanks, then an upper bound' => ['text' => 'php>=8.4'.$blanks.'<8.6 || >=9.0', 'php' => [[80400, 80600], [90000, null]], 'pcre' => null];
        yield 'many versions' => ['text' => 'php'.str_repeat('>=8.4 || ', 7000).'>=8.4', 'php' => array_fill(0, 7001, [80400, null]), 'pcre' => null];
    }

    /**
     * PHP ends a line at a lone carriage return too, and counts the line of
     * each token so: a marker stands on that line, and starts one there.
     */
    #[Test]
    public function test_a_marker_counts_its_lines_as_php_does(): void
    {
        $content = "<?php\r/*\r\n * note\r * @regex-target-next-line php>=8.4\n */\rpreg_match('/a/', \$s);";
        $lines = array_column(\PhpToken::tokenize($content), 'line', 'text');

        $this->assertSame(6, $lines['preg_match']);
        $this->assertSame([[4, 6, 6, 'php>=8.4']], array_map(static fn (TargetMarker $marker): array => [$marker->line, $marker->fromLine, $marker->toLine, $marker->text], TargetMarkers::read($content)));
    }

    /**
     * A doc comment covers the statement after it, and a constraint stops at
     * the end of its line, whichever of PHP's three newlines ends the lines
     * of the file.
     */
    #[Test]
    #[DataProvider('provideNewlines')]
    public function test_a_doc_comment_covers_its_statement_whatever_ends_the_lines(string $newline): void
    {
        $content = str_replace("\n", $newline, "<?php\n\$x = 1;\n/**\n * @regex-target php>=8.4\n * @regex-target-next-line php<8.6\n * A note.\n */\nfunction f(): void\n{\n}\n");
        $lines = array_column(\PhpToken::tokenize($content), 'line', 'text');

        $this->assertSame([8, 10], [$lines['function'], $lines['}']]);
        $this->assertSame(
            [[4, 8, 10, 'php>=8.4', null], [5, 8, 8, 'php<8.6', null]],
            array_map(static fn (TargetMarker $marker): array => [$marker->line, $marker->fromLine, $marker->toLine, $marker->text, $marker->error], TargetMarkers::read($content)),
        );
    }

    /**
     * @return iterable<string, array{newline: string}>
     */
    public static function provideNewlines(): iterable
    {
        yield 'a line feed' => ['newline' => "\n"];
        yield 'both' => ['newline' => "\r\n"];
        yield 'a carriage return' => ['newline' => "\r"];
    }

    /**
     * Prose about the marker, quoted or in the middle of a sentence, is no
     * marker, as for "@regex-ignore".
     */
    #[Test]
    public function test_a_marker_starts_its_comment_or_a_line_of_it(): void
    {
        $content = "<?php\npreg_match('/a/', \$s); // \"@regex-target php>=8.4\" narrows\npreg_match('/b/', \$s); // see @regex-target php>=8.4\n";

        $this->assertSame([], TargetMarkers::read($content));
    }

    /**
     * A doc comment glued to the code before it covers its own line; one
     * that ends a block covers the closing brace alone; one before a
     * statement the file leaves open covers it to the end of the file.
     */
    #[Test]
    public function test_a_doc_comment_away_from_a_statement_covers_what_it_can(): void
    {
        $content = "<?php\n\$x = 1;/** @regex-target php>=8.3 */\nfunction f(): void\n{\n    preg_match('/a/', \$s);\n    /** @regex-target php>=8.4 */\n}\n/** @regex-target php>=8.5 */\npreg_match('/b/', \$s)\n";

        $this->assertSame([[2, 2, 2], [6, 7, 7], [8, 9, 9]], array_map(static fn (TargetMarker $marker): array => [$marker->line, $marker->fromLine, $marker->toLine], TargetMarkers::read($content)));
    }

    /**
     * A source too large to tokenize under memory_limit keeps no marker,
     * rather than stopping the process, as for the ignore markers.
     */
    #[Test]
    public function test_a_source_over_the_memory_budget_keeps_no_marker(): void
    {
        $content = "<?php\npreg_match('/a/', \$s); // @regex-target php>=8.4\n".str_repeat("// padding\n", 100_000);
        $limit = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '-1');
            $this->assertCount(1, TargetMarkers::read($content), 'Under no limit, the marker counts.');

            ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));
            $this->assertSame([], TargetMarkers::read($content));
        } finally {
            ini_set('memory_limit', (string) $limit);
        }
    }

    /**
     * A doc comment holds as many markers as it has lines; the open tag's
     * line counts as a line the comment opens; prose after the marker's
     * line is no part of its constraint; the text of a string is no marker.
     */
    #[Test]
    public function test_every_marker_of_a_doc_comment_and_none_of_a_string(): void
    {
        $content = "<?php\n/**\n * @regex-target php>=8.3\n * @regex-target-next-line php<8.5\n * Runs on 8.3 and 8.4.\n */\nfunction f(): void\n{\n}\n\$s = <<<'TXT'\n@regex-target php>=8.4\nTXT;\n";

        $this->assertSame(
            [['@regex-target', 3, 7, 9, 'php>=8.3', 4], ['@regex-target-next-line', 4, 7, 7, 'php<8.5', 4]],
            array_map(static fn (TargetMarker $marker): array => [$marker->marker, $marker->line, $marker->fromLine, $marker->toLine, $marker->text, $marker->column], TargetMarkers::read($content)),
        );
        $this->assertSame('>=8.3 <8.5', TargetMarker::constraintAt(TargetMarkers::read($content), 7)?->phpConstraint());
        $this->assertSame('>=8.3', TargetMarker::constraintAt(TargetMarkers::read($content), 8)?->phpConstraint());
        $this->assertNull(TargetMarker::constraintAt(TargetMarkers::read($content), 10));
    }

    /**
     * A doc comment right after the open tag covers the declaration after
     * it; a statement goes on through its "else" and its "catch"; one the
     * file leaves open runs to its last token.
     */
    #[Test]
    public function test_a_statement_runs_through_its_branches(): void
    {
        $content = "<?php /** @regex-target php>=8.4 */\nif (\$x) {\n    f();\n} else {\n    g();\n}\n/** @regex-target php>=8.4 */\ntry {\n    f();\n} catch (\\Exception \$e) {\n}\n/** @regex-target php>=8.4 */\npreg_match(\n    '/a/', \$s)\n";

        $this->assertSame(
            [[1, 2, 6, 11], [7, 8, 11, 5], [12, 13, 14, 5]],
            array_map(static fn (TargetMarker $marker): array => [$marker->line, $marker->fromLine, $marker->toLine, $marker->column], TargetMarkers::read($content)),
        );
    }

    /**
     * Inline HTML and the text of a string are no code: a "}" or a ";" there
     * ends no statement; nor does the "}" of a variable in a string, which
     * closes no body. The marker covers each statement to its own end.
     */
    #[Test]
    public function test_a_delimiter_outside_the_code_ends_no_statement(): void
    {
        $content = <<<'PHP'
            <?php
            /** @regex-target php>=8.4 */
            if (true) { ?>}<?php
                f();
                preg_match('/a/', $s);
            }
            /** @regex-target php>=8.4 */
            $s = "$a;" . f(
            );
            /** @regex-target php>=8.4 */
            $s = "{$a}" . f(
            );
            PHP;

        $this->assertSame(
            [[2, 3, 6], [7, 8, 9], [10, 11, 12]],
            array_map(static fn (TargetMarker $marker): array => [$marker->line, $marker->fromLine, $marker->toLine], TargetMarkers::read($content)),
        );
    }

    /**
     * The tables that find where each statement ends take memory for each
     * token: where memory_limit leaves room to tokenize the source but not
     * for them, the source keeps no marker, as one too large to tokenize.
     */
    #[Test]
    public function test_a_source_whose_statement_tables_overrun_the_memory_budget_keeps_no_marker(): void
    {
        $content = "<?php\n/** @regex-target php>=8.4 */\n".str_repeat(';', 200_000);
        $limit = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '-1');
            $this->assertCount(1, TargetMarkers::read($content), 'Under no limit, the marker counts.');

            gc_collect_cycles();
            // 90 bytes a token: room to tokenize the source, whose tokens take
            // some 18 bytes each from PHP 8.2 and 35 on 8.1, where the token
            // list growing holds twice that for a moment, but not for the 96
            // the tables ask on top of the tokens kept.
            ini_set('memory_limit', (string) (memory_get_usage(true) + 90 * \strlen($content)));
            $this->assertSame([], TargetMarkers::read($content));
        } finally {
            ini_set('memory_limit', (string) $limit);
        }
    }

    #[Test]
    public function test_many_comments_share_a_statement_boundary(): void
    {
        $count = 20_000;
        $content = "<?php\n".str_repeat("/** ordinary comment */\n/** @regex-target php>=8.4 */\n", $count)."f();\n";
        $start = microtime(true);
        $markers = TargetMarkers::read($content);

        $this->assertCount($count, $markers);
        $this->assertSame(2 * $count + 2, $markers[0]->fromLine);
        $this->assertSame($markers[0]->toLine, $markers[$count - 1]->toLine);
        $this->assertLessThan(5.0, microtime(true) - $start, 'Adjacent comments must not repeatedly scan the remaining file.');
    }

    #[Test]
    public function test_nested_marked_bodies_share_statement_boundaries(): void
    {
        $count = 10_000;
        $content = "<?php\n".str_repeat("/** @regex-target php>=8.4 */\nif (true) {\n", $count)."f();\n".str_repeat("}\n", $count);
        $start = microtime(true);
        $markers = TargetMarkers::read($content);

        $this->assertCount($count, $markers);
        $this->assertSame(3, $markers[0]->fromLine);
        $this->assertSame(3 * $count + 2, $markers[0]->toLine);
        $this->assertSame(2 * $count + 3, $markers[$count - 1]->toLine);
        $this->assertLessThan(5.0, microtime(true) - $start, 'Nested bodies must not be rescanned for each marker.');
    }

    #[Test]
    public function test_a_source_without_a_marker_is_not_tokenized(): void
    {
        $this->assertSame([], TargetMarkers::read("<?php\n// @regex-ignore\n"));
        $this->assertSame([], TargetMarkers::read(''));
    }
}
