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

namespace PHPRegex\Tests\Unit\Explain\Highlighter;

use PHPRegex\Explain\Highlighter\ColorDepth;
use PHPRegex\Explain\Highlighter\Highlighter;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Formatter\ConsoleFormatter;
use PHPRegex\Linter\Formatter\ConsoleTagFormatter;
use PHPRegex\Linter\Formatter\LinkFormatter;
use PHPRegex\Linter\Formatter\OutputConfiguration;
use PHPRegex\Linter\Formatter\RelativePathHelper;
use PHPRegex\Linter\LintIssue;
use PHPRegex\Linter\LintReport;
use PHPRegex\Linter\LintSeverity;
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A highlight is a display: where a regex of the library gives up under
 * PCRE limits PHP would not raise, the pattern is shown as plain text,
 * never as an invalid one, for every caller of the highlighter. A byte
 * outside printable ASCII is then spelled "\xHH" without a regex, and a
 * lint report still shows each pattern.
 *
 * The parse runs under a backtrack limit of 1, the JIT off, every raise
 * refused.
 */
final class HighlighterLibraryFailureTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function test_the_pattern_is_shown_as_plain_text_when_the_library_gives_up(): void
    {
        $regex = '/(a|b)+c/';
        $highlighter = new Highlighter(RegexParser::create(['cache' => null]));

        $this->underLimitsThatGiveUp(function () use ($regex, $highlighter): void {
            $this->assertSame($regex, $highlighter->console($regex, false, ColorDepth::TrueColor));
            $this->assertSame('<span class="rx">'.$regex.'</span>', $highlighter->html($regex));
        });
    }

    /**
     * A character outside printable ASCII, a control byte, a hidden
     * character: each byte spelled, so that nothing reaches the terminal
     * that moves the cursor or hides; a tab and a newline, which x reads as
     * white space, stay as they are.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_byte_outside_printable_ascii_is_spelled_when_the_library_gives_up(): void
    {
        $regex = "/é\x01\u{202E}\t(a|b)+\nc/x";
        $spelled = "/\\xC3\\xA9\\x01\\xE2\\x80\\xAE\t(a|b)+\nc/x";
        $highlighter = new Highlighter(RegexParser::create(['cache' => null]));

        $this->underLimitsThatGiveUp(function () use ($regex, $spelled, $highlighter): void {
            $this->assertSame($spelled, $highlighter->console($regex, false, ColorDepth::TrueColor));
            $this->assertSame($spelled, $highlighter->plain($regex));
            $this->assertSame('<span class="rx">'.$spelled.'</span>', $highlighter->html($regex));
        });
    }

    /**
     * Under u, where PCRE reads code points, a character outside ASCII is
     * spelled as its code point: "\xC3\xA9" would be two characters there.
     * The modifiers are read without the library's regexes.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_character_under_u_is_spelled_as_its_code_point_when_the_library_gives_up(): void
    {
        $this->assertSame(1, preg_match('/^\x{E9}\x01\x{202E}a$/u', "é\x01\u{202E}a"), 'Oracle: PCRE reads "\x{E9}" under u as "é".');
        $this->assertSame(0, preg_match('/^\xC3\xA9$/u', 'é'), 'Oracle: PCRE reads "\xC3\xA9" under u as two characters.');

        $highlighter = new Highlighter(RegexParser::create(['cache' => null]));
        $spelled = '/\x{E9}\x01\x{202E}a/u';

        $this->underLimitsThatGiveUp(function () use ($spelled, $highlighter): void {
            foreach (["/é\x01\u{202E}a/u", "/(*UTF)é\x01\u{202E}a/"] as $regex) {
                $expected = str_starts_with($regex, '/(*UTF)') ? '/(*UTF)\x{E9}\x01\x{202E}a/' : $spelled;
                $this->assertSame($expected, $highlighter->console($regex, false, ColorDepth::TrueColor), $regex);
                $this->assertSame($expected, $highlighter->plain($regex), $regex);
                $this->assertSame('<span class="rx">'.$expected.'</span>', $highlighter->html($regex), $regex);
            }
        });
    }

    /**
     * The pattern of a lint report is shown on one line, a tab and a
     * newline spelled too, whichever console formatter writes it.
     */
    #[Test]
    #[RunInSeparateProcess]
    public function test_a_lint_report_shows_its_pattern_when_the_library_gives_up(): void
    {
        $parser = RegexParser::create(['cache' => null]);
        $console = new ConsoleFormatter(new AnalysisService($parser), new OutputConfiguration(ansi: true));
        $tags = new ConsoleTagFormatter(new AnalysisService($parser), new LinkFormatter(null, new RelativePathHelper('/project')));

        $report = new LintReport([[
            'file' => '/project/src/Foo.php',
            'line' => 1,
            'pattern' => "/é\x01\ta/",
            'issues' => [new LintIssue(LintSeverity::Warning, 'A finding.', '/project/src/Foo.php', 1)],
            'optimizations' => [],
        ]], ['errors' => 0, 'warnings' => 1, 'optimizations' => 0]);

        $this->underLimitsThatGiveUp(function () use ($console, $tags, $report): void {
            foreach ([$console, $tags] as $formatter) {
                $display = (new \ReflectionMethod($formatter, $formatter instanceof ConsoleFormatter ? 'formatPatternForDisplay' : 'safelyHighlightPattern'))->invoke($formatter, "/é\x01\ta/");
                $this->assertSame('/\xC3\xA9\x01\x09a/', $display, $formatter::class);

                $written = $formatter->format($report);
                $this->assertStringContainsString('/\xC3\xA9\x01\x09a/', $written, $formatter::class);
                $this->assertStringContainsString('A finding.', $written, $formatter::class);
            }
        });
    }

    private function underLimitsThatGiveUp(\Closure $check): void
    {
        ini_set('pcre.jit', '0');
        $saved = (string) ini_get('pcre.backtrack_limit');
        LibraryPcre::useIniSetter(static fn (): bool => false);
        ini_set('pcre.backtrack_limit', '1');

        try {
            $check();
        } finally {
            ini_set('pcre.backtrack_limit', $saved);
            LibraryPcre::useIniSetter(null);
        }
    }
}
