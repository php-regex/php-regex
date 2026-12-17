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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\Command;

use PHPRegex\Symfony\Command\ApplicationTarget;
use PHPRegex\Symfony\Command\ExplainCommand;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPRegex\Toolkit\HighlightFormat;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * regex:explain takes what the Laravel command and `regex explain` take:
 * the pattern and --format console|html|json; it prints the explanation
 * alone, the analysis being regex analyze's.
 */
final class ExplainCommandTest extends TestCase
{
    use TemporaryProject;

    /**
     * Beside a document, a note about the target goes to the error output,
     * which --quiet silences; the document stays alone on the standard one.
     */
    #[Test]
    public function test_a_note_goes_to_the_error_output_beside_a_document(): void
    {
        $tester = new CommandTester(new ExplainCommand(new ApplicationTarget(projectDir: $this->makeProject(['composer.json' => '{}']))));

        $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => '/a/', '--format' => 'json'], ['capture_stderr_separately' => true]));
        $this->assertIsArray(json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
        $this->assertStringStartsWith('Note: composer.json has no require.php constraint', $tester->getErrorOutput());

        $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => '/a/', '--format' => 'json'], ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_QUIET]));
        $this->assertIsArray(json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
        $this->assertSame('', $tester->getErrorOutput());
    }

    #[Test]
    public function test_the_pattern_is_explained(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => '/^[a-z]+$/']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString("  [1/2] Pattern\n      \u{2192} /^[a-z]+$/\n", $display);
        $this->assertStringContainsString("\n  [2/2] Explanation\n", $display);
        $this->assertStringContainsString('Anchor: the start of the subject', $display);
    }

    #[Test]
    public function test_the_html_format_writes_the_html_explanation(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => '/^[a-z]+$/', '--format' => 'html']));
        $this->assertStringStartsWith('<div class="regex-explain">', $tester->getDisplay(), 'The fragment alone, without the banner.');
    }

    #[Test]
    public function test_an_unknown_format_is_a_usage_error(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        $this->assertSame(Command::INVALID, $tester->execute(['pattern' => '/a/', '--format' => 'text']));
        $this->assertSame("Error: Invalid value for --format: 'text'. Use console, html or json.\n", $tester->getDisplay());
    }

    #[Test]
    public function test_an_invalid_pattern_fails_with_its_error(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['pattern' => '/^(unclosed/']));
        $this->assertStringContainsString('FAIL Invalid pattern: ', $tester->getDisplay());
    }

    #[Test]
    public function test_a_pattern_over_the_limits_is_not_analyzed(): void
    {
        $tester = new CommandTester(new ExplainCommand(new ApplicationTarget(['max_pattern_length' => 4])));

        $this->assertSame(Command::FAILURE, $tester->execute(['pattern' => '/abcdefgh/']));
        $this->assertStringContainsString('FAIL Pattern not analyzed: ', $tester->getDisplay());
    }

    /**
     * The optimization, the ReDoS verdict and a sample are what
     * `regex analyze` prints: explain explains.
     */
    #[Test]
    public function test_the_explanation_is_printed_alone(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        foreach (['/[0-9]+/', '/(a+)+$/', '/(*FAIL)/'] as $pattern) {
            $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => $pattern]));
            $display = $tester->getDisplay();
            $this->assertStringContainsString('[2/2] Explanation', $display);
            $this->assertStringNotContainsString('Optimization', $display);
            $this->assertStringNotContainsString('ReDoS', $display);
            $this->assertStringNotContainsString('Security', $display);
            $this->assertStringNotContainsString('Sample', $display);
        }
    }

    #[Test]
    public function test_the_pattern_is_highlighted_on_a_decorated_output_only(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        // The banner is coloured too: the pattern line is the highlighter's.
        $tester->execute(['pattern' => '/a+/'], ['decorated' => true]);
        $this->assertStringContainsString(' '.Regex::create()->highlight('/a+/', HighlightFormat::Console)."\n", $tester->getDisplay());
        $this->assertStringNotContainsString("\u{2192}\e[0m /a+/", $tester->getDisplay());

        $tester->execute(['pattern' => '/a+/'], ['decorated' => false]);
        $this->assertStringNotContainsString("\e[", $tester->getDisplay());
        $this->assertStringContainsString("      \u{2192} /a+/\n", $tester->getDisplay());
    }

    /**
     * --highlight is gone: a decorated console highlights the pattern.
     */
    #[Test]
    public function test_the_former_highlight_option_is_unknown(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        $this->expectException(InvalidOptionException::class);
        $tester->execute(['pattern' => '/a+/', '--highlight' => true]);
    }

    #[Test]
    public function test_a_pattern_is_written_as_text_never_read_for_console_tags(): void
    {
        $tester = new CommandTester(new ExplainCommand());

        $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => '/<info>/'], ['decorated' => true]));
        $this->assertStringContainsString('<info>', $tester->getDisplay());

        $this->assertSame(Command::SUCCESS, $tester->execute(['pattern' => '/<info>/'], ['decorated' => false]));
        $this->assertStringContainsString("      \u{2192} /<info>/\n", $tester->getDisplay());
    }
}
