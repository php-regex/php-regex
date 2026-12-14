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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every page of the site ends on the same pager: the page before and the
 * page after, two cards and nothing else. The docs in the order of the
 * navigation, the tutorial in the order of its track, the rules of a
 * reference section and the articles by date each work out their own
 * neighbours and hand them to one component, so the four read alike; no
 * page adds a position in its track or writes its own way to the next.
 */
#[Group('documentation')]
final class PagerTest extends TestCase
{
    private const DOCS = __DIR__.'/../../docs';

    #[Test]
    public function test_every_pager_is_drawn_by_the_one_component(): void
    {
        foreach (['_includes/pager.html', '_includes/rule-pager.html', '_layouts/article.html'] as $caller) {
            $source = self::source($caller);

            $this->assertStringContainsString('{% include pager-nav.html ', $source, $caller.' hands its neighbours to the shared pager.');
            $this->assertDoesNotMatchRegularExpression('/<nav class="(?:pager|article-nav)"/', $source, $caller.' draws no pager of its own.');
        }
    }

    #[Test]
    public function test_the_pager_offers_the_previous_and_the_next_page_only(): void
    {
        $pager = self::source('_includes/pager-nav.html');

        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $pager);
        $this->assertSame(2, substr_count($pager, '<a '), 'Two cards, one per direction.');
        $this->assertStringContainsString('rel="prev" href="{{ include.prev_url }}"', $pager);
        $this->assertStringContainsString('rel="next" href="{{ include.next_url }}"', $pager);
        $this->assertStringContainsString('Previous</span>', $pager);
        $this->assertStringContainsString('<span class="pager-label">Next<svg', $pager);
        $this->assertStringNotContainsString('pager-position', $pager, 'No place in a track between the two cards.');
    }

    #[Test]
    public function test_the_tutorial_pager_tells_no_chapter_count(): void
    {
        $this->assertStringContainsString('{% include pager.html nav=tutorial_nav %}', self::source('_layouts/tutorial.html'));
        $this->assertStringNotContainsString('numbered', self::source('_includes/pager.html'));
    }

    #[Test]
    public function test_no_page_writes_its_own_way_to_the_next(): void
    {
        $pages = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator(self::DOCS, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => $file->isDir()
                ? !\in_array($file->getFilename(), ['_site', 'assets', 'vendor', 'node_modules', '.jekyll-cache'], true)
                : 'md' === $file->getExtension(),
        ));

        $trailers = [];
        foreach ($pages as $page) {
            $this->assertInstanceOf(\SplFileInfo::class, $page);
            $source = (string) file_get_contents($page->getPathname());
            if (1 === preg_match('/^\*\*(?:Next:\*\*|End of Tutorial\*\*)/m', $source)) {
                $trailers[] = substr($page->getPathname(), \strlen(self::DOCS) + 1);
            }
        }

        sort($trailers);
        $this->assertSame([], $trailers, 'The pager under the page is the way on.');
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::DOCS.'/'.$path);
    }
}
