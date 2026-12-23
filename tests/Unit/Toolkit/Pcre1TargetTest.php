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

namespace PHPRegex\Tests\Unit\Toolkit;

use PHPRegex\Linter\Exception\UnsupportedTargetException;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PHP 7.2 and earlier ship PCRE1, which the library does not judge: the
 * facade refuses them as regex lint, PHPStan and the MCP server do, with
 * the same message, where it judged them as the oldest PCRE2.
 */
final class Pcre1TargetTest extends TestCase
{
    use PhpUnitForwardCompat;

    #[Test]
    #[DataProvider('providePcre1Versions')]
    public function test_create_refuses_a_php_that_ships_pcre1(int|string $version, string $named): void
    {
        $this->expectException(UnsupportedTargetException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" names PHP '.$named.': PHP 7.2 and earlier ship PCRE1, which this library does not judge. Name a PHP version of 7.3 or later to judge for.');

        Regex::create(['php_version' => $version]);
    }

    /**
     * @return iterable<string, array{version: int|string, named: string}>
     */
    public static function providePcre1Versions(): iterable
    {
        yield '7.0' => ['version' => '7.0', 'named' => '7.0'];
        yield '7.1.33' => ['version' => '7.1.33', 'named' => '7.1'];
        yield '7.2, as a PHP_VERSION_ID' => ['version' => 70234, 'named' => '7.2'];
    }

    #[Test]
    public function test_options_read_already_are_refused_too(): void
    {
        $this->expectException(UnsupportedTargetException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" names PHP 7.2: PHP 7.2 and earlier ship PCRE1');

        Regex::fromOptions(ParserOptions::fromArray(['php_version' => '7.2']));
    }

    #[Test]
    public function test_another_target_is_refused_too(): void
    {
        $this->expectException(UnsupportedTargetException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" names PHP 7.1: PHP 7.2 and earlier ship PCRE1');

        Regex::create()->withTarget(new PcreTarget(70100, '10.32'));
    }

    #[Test]
    public function test_php_7_3_is_the_oldest_judged(): void
    {
        $regex = Regex::create(['php_version' => '7.3']);

        $this->assertSame(70300, $regex->target()->phpVersionId);
        $this->assertSame('10.32', $regex->target()->pcreVersion);
        $this->assertSame(70300, Regex::create()->withTarget(new PcreTarget(70300, '10.32'))->target()->phpVersionId);
    }
}
