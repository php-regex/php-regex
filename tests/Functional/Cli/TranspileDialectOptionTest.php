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

namespace PHPRegex\Tests\Functional\Cli;

use PHPRegex\Cli\ApplicationFactory;
use PHPRegex\Cli\Output;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * "regex transpile" names the dialect it writes with --dialect or -d: the
 * PHP target is --php-version and friends, so --target is no option of
 * the command.
 */
final class TranspileDialectOptionTest extends TestCase
{
    /**
     * @param list<string> $option
     */
    #[Test]
    #[DataProvider('provideDialectSpellings')]
    public function test_transpile_reads_the_dialect_in_each_spelling(array $option): void
    {
        [$code, $output] = $this->runRegex(['transpile', '/^a+$/', ...$option, '--format=json']);

        $this->assertSame(0, $code, $output);
        $document = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($document);
        $this->assertSame('python', $document['dialect'] ?? null);
    }

    /**
     * @return iterable<string, array{option: list<string>}>
     */
    public static function provideDialectSpellings(): iterable
    {
        yield '--dialect=' => ['option' => ['--dialect=python']];
        yield '--dialect, then a space' => ['option' => ['--dialect', 'python']];
        yield '-d, then a space' => ['option' => ['-d', 'python']];
    }

    /**
     * @param list<string> $option
     */
    #[Test]
    #[DataProvider('provideTargetSpellings')]
    public function test_transpile_refuses_the_target_option(array $option): void
    {
        [$code, , $errors] = $this->runRegex(['transpile', '/a/', ...$option]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('Unknown option: '.$option[0], $errors);
        $this->assertStringContainsString('[--dialect=js|html|python|go|rust]', $errors);
    }

    /**
     * @return iterable<string, array{option: list<string>}>
     */
    public static function provideTargetSpellings(): iterable
    {
        yield '--target=' => ['option' => ['--target=python']];
        yield '-t' => ['option' => ['-t', 'python']];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function runRegex(array $arguments): array
    {
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);

        $application = ApplicationFactory::create(new Output(false, false, '#', '-', $errors));

        ob_start();

        try {
            $code = $application->run(['regex', '--no-ansi', '--no-visuals', ...$arguments]);
        } finally {
            $output = (string) ob_get_clean();
        }

        rewind($errors);
        $written = (string) stream_get_contents($errors);
        fclose($errors);

        return [$code, $output, $written.$output];
    }
}
