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
 * A short page that says what the site measures and what it never sees,
 * linked from every footer beside the license.
 */
#[Group('documentation')]
final class PrivacyPageTest extends TestCase
{
    private const PAGE = PlaygroundDriver::ROOT.'/docs/privacy.md';
    private const FOOTER = PlaygroundDriver::ROOT.'/docs/_includes/footer.html';

    #[Test]
    public function test_privacy_is_linked_next_to_the_license_in_the_footer(): void
    {
        $footer = (string) file_get_contents(self::FOOTER);

        $this->assertSame(1, preg_match('/<span>MIT license<\/span>\s*<span class="footer-baseline-sep" aria-hidden="true">·<\/span>\s*<a href="\/privacy\/">Privacy<\/a>/', $footer));
    }

    #[Test]
    public function test_privacy_states_the_cookies_and_an_address_without_what_is_typed(): void
    {
        $this->assertFileExists(self::PAGE);
        $page = (string) file_get_contents(self::PAGE);

        $this->assertStringContainsString("permalink: /privacy/\n", $page);
        $this->assertStringContainsString('Google Analytics, with its cookies', $page);
        $this->assertStringContainsString('`_ga` and `_ga_QSYBM5HXPS`', $page, 'The cookies the tag stores are named.');
        $this->assertStringContainsString('No banner asks first', $page, 'No consent is asked, and the page says so.');
        $this->assertStringContainsString('a request reaches Google with the page address up to the `#`, never what you type', $page);
        $this->assertStringNotContainsStringIgnoringCase('no cookie', $page, 'The tag stores cookies: the page must not say otherwise.');
        $this->assertStringNotContainsStringIgnoringCase('cookieless', $page);
        $this->assertStringNotContainsString('consent setting denied', $page);
        $this->assertStringContainsString('14 months', $page);
        $this->assertStringContainsString('event-level data', $page, 'The retention setting covers event-level data, not the aggregated reports.');
        $this->assertStringContainsString('the first time you ask it for an answer', $page, 'Typing asks for an answer as Run does: the engine may download then.');
        $this->assertStringContainsString('Google Signals', $page);
        $this->assertStringContainsString('Nothing you type leaves your browser', $page, 'The chip in the playground and the page say one thing.');
        $this->assertStringNotContainsString('by name only', $page, 'The events carry details: the page says which.');
        $this->assertStringNotContainsString('one detail at most', $page);
        foreach (['trigger', 'example_name', 'finding_id', 'method', 'voice', 'php_version', 'package', 'kind', 'search_term'] as $detail) {
            $this->assertStringContainsString('`'.$detail.'`', $page);
        }
        foreach (['run', 'example_loaded', 'finding_opened', 'share_clicked', 'voice_toggled', 'version_changed', 'install_copied', 'github_clicked', 'view_search_results'] as $event) {
            $this->assertStringContainsString('`'.$event.'`', $page, 'Every gesture measured is named.');
        }

        $search = self::between($page, '## What the search sends', '**Retention and the rest.**');
        $this->assertStringContainsString('the words you search for in the documentation', $search, 'What leaves the browser for the search is said in so many words.');
        $this->assertStringContainsString('`search_term`', $search);
        $this->assertStringNotContainsString('page_location', $search);
        $this->assertStringContainsString('An automated browser is not measured', $page, 'The page says who is not measured.');
    }

    #[Test]
    public function test_the_four_gestures_of_the_new_tools_are_named_with_their_details(): void
    {
        $page = (string) file_get_contents(self::PAGE);

        foreach (['function_changed' => 'function', 'code_pasted' => 'shape', 'diagram_downloaded' => 'format', 'compare_run' => 'verdict'] as $event => $detail) {
            $this->assertSame(1, preg_match('/\x60'.$event.'\x60[^\n]*\x60'.$detail.'\x60/', $page), $event.' is named, with its '.$detail.' on the same line.');
        }
    }

    #[Test]
    public function test_the_page_says_what_a_paste_downloads_and_what_a_compressed_link_carries(): void
    {
        $page = (string) file_get_contents(self::PAGE);

        // The paragraph of the downloads: a PHP call pasted into the
        // pattern field loads the engine as a run does.
        $downloads = strpos($page, 'The playground downloads PHP');
        $this->assertNotFalse($downloads, 'The page still says what the engine costs.');
        $this->assertTrue(self::says(substr($page, $downloads), ['/\bpast(?:e|es|ed|ing)\b/i', '/pattern field/']), 'The downloads say that a paste of PHP code into the pattern field loads the engine too.');

        // And a sentence on the links: a compressed one carries what a
        // readable one does.
        $this->assertTrue(self::says($page, ['/\bcompressed\b/i', '/\bsame\b/i', '/\blink\b/']), 'A sentence says that a compressed link carries what a readable one does.');
    }

    /**
     * What the page says of a gesture is what the page does. A comparison
     * is measured by a gesture alone — one that runs the pattern (Run, a
     * setting changed, an example, a pasted call, a link opened) or swaps
     * the two patterns —, while a second pattern is written: never by a
     * keystroke, and never by « Use in the field », which empties the
     * second pattern. And a long link is compressed where the address bar
     * writes it: one copied before any run, or as a keystroke waits for
     * its own, is written readable, whatever its length.
     */
    #[Test]
    public function test_the_page_says_when_a_comparison_is_measured_and_where_a_link_is_compressed(): void
    {
        $page = (string) file_get_contents(self::PAGE);

        $this->assertSame(1, preg_match('/\x60compare_run\x60[^\n]*\bRun\b/', $page), 'The line of the comparison names the gesture that measures it.');
        $this->assertSame(1, preg_match('/\x60compare_run\x60[^\n]*\bkeystroke\b/', $page), 'And says that a keystroke asks none of the measure.');
        $this->assertDoesNotMatchRegularExpression('/\x60compare_run\x60[^\n]*(?:Use in the field|moved by a button)/', $page, 'And names no gesture the page never counts: « Use in the field » empties the second pattern, and nothing is compared.');
        $this->assertTrue(self::says($page, ['/\bcompressed\b/i', '/address bar/i']), 'A sentence says where a long link is compressed.');
    }

    /**
     * Whether one sentence of a text matches every pattern: the words are
     * said together, in one sentence.
     *
     * @param list<string> $patterns
     */
    private static function says(string $text, array $patterns): bool
    {
        $sentences = preg_split('/(?<=[.!?])\s+/', $text);
        self::assertNotFalse($sentences);
        foreach ($sentences as $sentence) {
            $all = true;
            foreach ($patterns as $pattern) {
                $all = $all && 1 === preg_match($pattern, $sentence);
            }
            if ($all) {
                return true;
            }
        }

        return false;
    }

    private static function between(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        self::assertNotFalse($start, $from);
        $end = strpos($text, $to, $start + \strlen($from));
        self::assertNotFalse($end, $to);

        return substr($text, $start, $end - $start);
    }
}
