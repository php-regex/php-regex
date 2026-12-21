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

namespace PHPRegex\Tests\Unit\Cli;

use PHPRegex\Cli\Output;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OutputTest extends TestCase
{
    #[Test]
    public function test_color_respects_ansi_setting(): void
    {
        $output = new Output(false, false);

        $this->assertSame('text', $output->color('text', Output::RED));

        $output->setAnsi(true);

        $this->assertSame(Output::RED.'text'.Output::RESET, $output->color('text', Output::RED));
    }

    #[Test]
    public function test_badge_pads_plain_text_without_ansi(): void
    {
        $output = new Output(false, false);

        $this->assertSame('PASS', $output->badge('PASS', Output::WHITE, Output::BG_GREEN));
        $this->assertSame('OK  ', $output->badge('OK', Output::WHITE, Output::BG_GREEN));
    }

    #[Test]
    public function test_write_error_goes_to_the_error_stream_even_when_quiet(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $output = new Output(false, true, errorStream: $stream);

        ob_start();
        $output->write('report');
        $output->writeError('failure');
        $stdout = (string) ob_get_clean();

        rewind($stream);
        $this->assertSame('', $stdout);
        $this->assertSame('failure', stream_get_contents($stream));
    }

    /**
     * A quiet output writes the document and the errors; a silent one
     * writes nothing at all, past the buffers included, and still knows a
     * document was asked for.
     */
    #[Test]
    public function test_a_silent_output_writes_nothing_where_a_quiet_one_writes_the_document_and_the_errors(): void
    {
        foreach ([[false, 'document', 'failure'], [true, '', '']] as [$silent, $document, $errors]) {
            $stream = fopen('php://memory', 'w+');
            $this->assertIsResource($stream);
            $output = new Output(false, true, errorStream: $stream);
            $output->setSilent($silent);

            ob_start();
            $output->write('report');
            $output->writeDocument('document');
            $output->writeError('failure');
            $stdout = (string) ob_get_clean();

            rewind($stream);
            $this->assertSame($document, $stdout);
            $this->assertSame($errors, stream_get_contents($stream));
            $this->assertTrue($output->isQuiet());
            $this->assertTrue($output->hasWrittenDocument());
        }

        $silent = new Output(false, false);
        $silent->setSilent(true);
        $silent->writeDocumentPastBuffers('document');
        $this->assertTrue($silent->isQuiet());
        $this->assertTrue($silent->hasWrittenDocument());
    }

    /**
     * The error stream takes colour on its own: an error line is coloured
     * by it, and a line coloured for the standard output loses its colours
     * on an error stream that takes none. Unset, it follows the standard
     * output.
     */
    #[Test]
    public function test_the_error_stream_takes_colour_on_its_own(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $output = new Output(true, false, errorStream: $stream);
        $this->assertTrue($output->isErrorAnsi());

        $output->setErrorAnsi(false);
        $output->writeError($output->errorText('Error: x')."\n");
        $output->writeError($output->error('Error: y')."\n");

        rewind($stream);
        $this->assertSame("Error: x\nError: y\n", stream_get_contents($stream));
        $this->assertSame(Output::RED.'Error: y'.Output::RESET, $output->error('Error: y'));

        $output = new Output(false, false);
        $output->setErrorAnsi(true);
        $this->assertSame(Output::RED.'Error: x'.Output::RESET, $output->errorText('Error: x'));
        $this->assertSame(Output::YELLOW.'Warning: x'.Output::RESET, $output->warningText('Warning: x'));
        $this->assertSame('Error: x', $output->error('Error: x'));
    }

    /**
     * Without a terminal, a CI log for one, the bar is not drawn: a plain
     * line says where the run stands every 30 seconds, so a long step does
     * not look stuck, and nothing else is written.
     */
    #[Test]
    public function test_without_ansi_the_progress_writes_a_line_every_thirty_seconds(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $now = 1000.0;
        $output = new Output(false, false, errorStream: $stream, clock: static function () use (&$now): float {
            return $now;
        });

        $output->progressStart(200);
        $output->progressAdvance(10);
        $now += 29;
        $output->progressAdvance(10);
        $now += 2;
        $output->progressAdvance(40);
        $now += 10;
        $output->progressTick();
        $now += 25;
        $output->progressTick();
        $output->progressFinish();

        $output->progressLabel('Declarations');
        $output->progressStart(null);
        $now += 31;
        $output->progressAdvance(7);
        $output->progressFinish();

        rewind($stream);
        $this->assertSame(
            "   60/200 (30%) 00:31\n   60/200 (30%) 01:06\n   Declarations: 7 found 00:31\n",
            stream_get_contents($stream),
        );
    }

    #[Test]
    public function test_without_ansi_and_quiet_the_progress_writes_nothing(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $now = 0.0;
        $output = new Output(false, true, errorStream: $stream, clock: static function () use (&$now): float {
            return $now;
        });

        $output->progressStart(10);
        $now += 60;
        $output->progressAdvance(5);
        $output->progressFinish();

        rewind($stream);
        $this->assertSame('', stream_get_contents($stream));
    }

    #[Test]
    public function test_without_ansi_an_abandoned_progress_writes_no_more_lines(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $now = 0.0;
        $output = new Output(false, false, errorStream: $stream, clock: static function () use (&$now): float {
            return $now;
        });

        $output->progressStart(10);
        $output->progressAbandon();
        $now += 60;
        $output->progressAdvance(5);
        $output->progressTick();

        rewind($stream);
        $this->assertSame('', stream_get_contents($stream));
    }
}
