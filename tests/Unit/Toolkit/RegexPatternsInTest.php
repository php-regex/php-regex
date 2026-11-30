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

namespace PHPRegex\Tests\Unit\Toolkit;

use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The regex patterns a PHP source hands to the functions the library reads,
 * as the facade hands them back: each expected list below is the one
 * TokenBasedExtractionStrategy::extractSource() reads from the same source.
 */
final class RegexPatternsInTest extends TestCase
{
    #[Test]
    public function test_the_patterns_of_a_file_come_with_their_delimiters_and_modifiers(): void
    {
        $regex = Regex::create();

        $this->assertSame(['/^\d+$/'], $regex->patternsIn('<?php preg_match("/^\\\\d+$/", $s);'));
        $this->assertSame(['/^a-b+/'], $regex->patternsIn("<?php preg_match('/^a-b+/', \$x);"));
        $this->assertSame(['/a/', '/b/i'], $regex->patternsIn('<?php preg_match("/a/", $x); preg_replace("/b/i", "c", $y);'));
    }

    #[Test]
    public function test_a_snippet_may_omit_its_opening_tag(): void
    {
        $this->assertSame(['/^a-b+/'], Regex::create()->patternsIn("preg_match('/^a-b+/', \$x);"));
    }

    #[Test]
    public function test_the_patterns_keep_the_order_of_the_source_and_its_duplicates(): void
    {
        $regex = Regex::create();

        $this->assertSame(['/a/', '/a/'], $regex->patternsIn("<?php preg_replace(['/a/', '/a/'], ['1', '2'], \$s);"));
        // The same pattern on both sides of another one: the list is neither sorted nor deduplicated.
        $this->assertSame(['/b/', '/a/', '/b/'], $regex->patternsIn("<?php preg_replace(['/b/', '/a/', '/b/'], ['1', '2', '3'], \$s);"));
    }

    #[Test]
    public function test_an_attribute_is_read_only_with_its_import(): void
    {
        $regex = Regex::create();

        $this->assertSame([], $regex->patternsIn("<?php #[Assert\\Regex('/x/')]"));
        $this->assertSame([], $regex->patternsIn("#[Assert\\Regex('/x/')]"));
        $this->assertSame(['/x/'], $regex->patternsIn("<?php use Symfony\\Component\\Validator\\Constraints as Assert;\n#[Assert\\Regex('/x/')]"));
        $this->assertSame(['/x/'], $regex->patternsIn("<?php #[\\Symfony\\Component\\Validator\\Constraints\\Regex('/x/')]"));
    }

    #[Test]
    public function test_a_bare_literal_and_an_interpolated_string_are_not_patterns(): void
    {
        $regex = Regex::create();

        $this->assertSame([], $regex->patternsIn("<?php \$re = '/^a-b+/';"));
        $this->assertSame([], $regex->patternsIn('<?php preg_match("/^a{$v}b$/", $s);'));
    }

    /**
     * @return iterable<string, array{source: string}>
     */
    public static function provideSourcesWithoutPattern(): iterable
    {
        yield 'an empty text' => ['source' => ''];
        yield 'HTML only' => ['source' => '<p>hello</p>'];
        yield 'PHP without any regex' => ['source' => '<?php $x = 1 + 2;'];
        yield 'a call named in a comment only' => ['source' => "<?php // preg_match('/a/', \$x)"];
    }

    #[Test]
    #[DataProvider('provideSourcesWithoutPattern')]
    public function test_a_source_with_no_pattern_is_an_empty_list(string $source): void
    {
        $this->assertSame([], Regex::create()->patternsIn($source));
    }

    /**
     * A source too large for memory_limit comes back from the extraction as
     * one occurrence that carries no pattern, only the reason it was not
     * read: it is no pattern, and nothing is thrown.
     */
    #[Test]
    public function test_a_source_the_memory_budget_refuses_is_an_empty_list(): void
    {
        // A megabyte of source needs some 60 MB of tokens.
        $source = "<?php\npreg_match('/a+/', \$s);\n".str_repeat("// padding\n", 100_000);
        $regex = Regex::create();
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));

        try {
            $this->assertSame([], $regex->patternsIn($source));
        } finally {
            ini_set('memory_limit', \is_string($limit) ? $limit : '-1');
        }
    }
}
