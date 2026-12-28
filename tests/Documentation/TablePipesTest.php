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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A row of a table writes the pipe of a pattern "\|", which GitHub prints
 * as a pipe. The site's Markdown keeps the backslash inside a code span:
 * "(a\|b)+c" is another pattern than the one the row is about. The layouts
 * print the text of a page through the include that takes it out.
 */
#[Group('documentation')]
final class TablePipesTest extends TestCase
{
    private const DOCS = __DIR__.'/../../docs/';

    #[Test]
    #[DataProvider('provideLayouts')]
    public function test_a_layout_prints_the_text_of_a_page_without_the_backslash_of_a_table(string $layout, string $read, string $printed): void
    {
        $source = (string) file_get_contents(self::DOCS.'_layouts/'.$layout.'.html');

        $this->assertSame(1, substr_count($source, $read), $layout.' reads the text of the page through the include once.');
        $this->assertStringContainsString($printed, (string) strstr($source, $read), $layout.' prints what the include gives.');
        $this->assertStringNotContainsString('{{ content', $source, $layout.' does not print the text as Markdown leaves it.');
    }

    /**
     * The layouts docs/_config.yml gives to the pages of the documentation.
     *
     * @return iterable<string, array{layout: string, read: string, printed: string}>
     */
    public static function provideLayouts(): iterable
    {
        yield 'a page' => [
            'layout' => 'default',
            'read' => '{% capture page_text %}{% include table-pipes.html html=content %}{% endcapture %}',
            'printed' => '{{ page_text }}',
        ];
        yield 'a page of the tutorial' => [
            'layout' => 'tutorial',
            'read' => '{% capture page_text %}{% include table-pipes.html html=content %}{% endcapture %}',
            'printed' => "{{ page_text | replace: '</h1>', h1_with_banner }}",
        ];
        yield 'an article' => [
            'layout' => 'article',
            'read' => '{% capture article_body %}{% include table-pipes.html html=article_body %}{% endcapture %}',
            'printed' => '<div class="article-content">{{ article_body }}</div>',
        ];
    }

    #[Test]
    public function test_only_the_cells_of_a_table_lose_the_backslash(): void
    {
        $include = (string) file_get_contents(self::DOCS.'_includes/table-pipes.html');

        $this->assertStringContainsString("{%- assign cells = include.html | split: '<td' -%}", $include, 'The text is cut where a cell opens.');
        $this->assertStringContainsString("{%- assign cell_parts = cell | split: '</td>' -%}", $include, 'A cell ends at its closing tag.');
        $this->assertStringContainsString("<td{{ cell_parts[0] | replace: '\\|', '|' }}</td>{{ cell_parts[1] }}", $include, 'What follows the cell is printed as it is.');
        $this->assertSame(1, substr_count($include, "| replace: '\\|', '|'"), 'Nothing else is rewritten.');
    }
}
