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
use PHPRegex\Parser\Engine\LibraryPcre;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A highlight is a display: where a regex of the library gives up under
 * PCRE limits PHP would not raise, the pattern is shown as plain text,
 * never as an invalid one, for every caller of the highlighter.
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
