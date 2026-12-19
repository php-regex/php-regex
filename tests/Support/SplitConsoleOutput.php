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

namespace PHPRegex\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * A console output whose standard and error streams are kept in memory,
 * each decorated or not on its own, as a terminal and a redirected file
 * are: `command 2>errors.log`.
 */
final class SplitConsoleOutput extends StreamOutput implements ConsoleOutputInterface
{
    private OutputInterface $errorOutput;

    public function __construct(bool $decorated, bool $errorsDecorated)
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        Assert::assertIsResource($stdout);
        Assert::assertIsResource($stderr);

        parent::__construct($stdout, self::VERBOSITY_NORMAL, $decorated);
        $this->errorOutput = new StreamOutput($stderr, self::VERBOSITY_NORMAL, $errorsDecorated);
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->errorOutput;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        $this->errorOutput = $error;
    }

    public function section(): ConsoleSectionOutput
    {
        throw new \LogicException('No command under test writes a section.');
    }

    /**
     * What was written to the standard output.
     */
    public function display(): string
    {
        return self::contents($this);
    }

    /**
     * What was written to the error output.
     */
    public function errors(): string
    {
        Assert::assertInstanceOf(StreamOutput::class, $this->errorOutput);

        return self::contents($this->errorOutput);
    }

    private static function contents(StreamOutput $output): string
    {
        $stream = $output->getStream();
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
