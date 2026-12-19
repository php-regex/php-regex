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

namespace PHPRegex\Tests\Unit\Toolkit\Report;

use PHPRegex\Toolkit\Report\ReportMarkup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * The parts of a line the sectioned reports write alike.
 */
final class ReportMarkupTest extends TestCase
{
    #[Test]
    public function test_meta_line_pads_the_label(): void
    {
        $this->assertSame('<fg=white;options=bold>Mode    </> : <fg=yellow>full</>', ReportMarkup::metaLine('Mode', 'full', 8));
    }

    /**
     * A pattern shows as written, its console tags escaped; an empty one as
     * a pair of quotes.
     */
    #[Test]
    public function test_pattern_escapes_console_tags(): void
    {
        $this->assertSame('<fg=cyan>/\\<b\\>a/</>', ReportMarkup::pattern('/<b>a/'));
        $this->assertSame('<fg=cyan>""</>', ReportMarkup::pattern(''));
    }

    #[Test]
    public function test_example_quotes_a_subject_or_shows_a_dash(): void
    {
        $this->assertSame('<fg=cyan>"a\\"b\\n"</>', ReportMarkup::example("a\"b\n"));
        $this->assertSame('-', ReportMarkup::example(null));
    }

    /**
     * An example is a request path or a subject: a console tag in it is
     * text, printed as written.
     */
    #[Test]
    public function test_example_escapes_console_tags(): void
    {
        $formatter = new OutputFormatter(false);

        $this->assertSame('"/<error>x"', $formatter->format(ReportMarkup::example('/<error>x')));
        $this->assertSame('"/plain"', $formatter->format(ReportMarkup::example('/plain')));
        $this->assertSame('"" (empty string)', $formatter->format(ReportMarkup::example('')));
    }
}
