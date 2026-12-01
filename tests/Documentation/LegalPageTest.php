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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The legal notice says who publishes the site and who hosts it, linked
 * from every footer beside the privacy page; the two pages share a layout
 * that names the day each last changed and leads from one to the other.
 */
#[Group('documentation')]
final class LegalPageTest extends TestCase
{
    private const DOCS = PlaygroundDriver::ROOT.'/docs';

    #[Test]
    public function test_the_legal_notice_follows_privacy_in_the_footer(): void
    {
        $footer = self::source(self::DOCS.'/_includes/footer.html');

        $this->assertSame(1, preg_match('/<a href="\/privacy\/">Privacy<\/a>\s*<span class="footer-baseline-sep" aria-hidden="true">·<\/span>\s*<a href="\/legal\/">Legal<\/a>/', $footer));
    }

    #[Test]
    public function test_the_legal_notice_names_the_publisher_and_the_host(): void
    {
        $page = self::source(self::DOCS.'/legal.md');

        $this->assertStringContainsString("permalink: /legal/\n", $page);
        $this->assertStringContainsString('Younes ENNAJI', $page, 'A publisher a reader can name.');
        $this->assertStringContainsString('(mailto:younes.ennaji.pro@gmail.com)', $page, 'And reach.');
        $this->assertStringContainsString('GitHub Pages', $page);
        $this->assertStringContainsString('88 Colin P. Kelly Jr. Street, San Francisco, CA 94107, United States', $page, 'The host, with its address.');
        $this->assertStringContainsString('MIT license', $page);
        $this->assertStringContainsString('](/privacy/)', $page, 'What the services receive is told once, on the privacy page.');
        $this->assertStringContainsString('/security/policy', $page, 'A vulnerability goes to the security policy, not to an issue.');
    }

    #[Test]
    public function test_the_two_legal_pages_share_a_layout_that_links_them(): void
    {
        $layout = self::source(self::DOCS.'/_layouts/legal.html');
        $this->assertStringContainsString('site.data.legal', $layout, 'The switch reads the list of the legal pages.');
        $this->assertStringContainsString('aria-current="page"', $layout, 'And says which one is open.');
        $this->assertStringContainsString('page.updated', $layout, 'Each page says the day it last changed.');
        $this->assertStringNotContainsString('{% include pager.html %}', $layout, 'No pager: the pages are in no reading order.');
        $this->assertStringNotContainsString('{% include sponsor.html %}', $layout, 'No sponsor frame.');
        $this->assertStringNotContainsString('{% include breadcrumb.html %}', $layout, 'No breadcrumb: the pages belong to no section of the docs.');

        $data = self::source(self::DOCS.'/_data/legal.yml');
        $this->assertSame(1, preg_match('/url: \/privacy\/.*url: \/legal\//s', $data), 'Privacy first, then the legal notice.');

        foreach (['privacy.md', 'legal.md'] as $file) {
            $page = self::source(self::DOCS.'/'.$file);
            $this->assertStringContainsString("layout: legal\n", $page, $file.' wears the legal layout.');
            $this->assertMatchesRegularExpression('/^updated: \d{4}-\d{2}-\d{2}$/m', $page, $file.' says when it last changed.');
            $this->assertStringContainsString("sponsor: false\n", $page, $file.' pitches no sponsor spot in its rail.');
        }
    }

    #[Test]
    public function test_no_section_of_the_header_is_current_on_a_legal_page(): void
    {
        $header = self::source(self::DOCS.'/_includes/header.html');

        $this->assertStringContainsString("{%- if page.layout == 'legal' -%}{%- assign nav_place = '' -%}{%- endif -%}", $header, 'A legal page is not a page of the docs.');
    }

    private static function source(string $path): string
    {
        $source = file_get_contents($path);
        self::assertIsString($source, $path);

        return $source;
    }
}
