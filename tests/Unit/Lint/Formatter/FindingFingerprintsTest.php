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

namespace PHPRegex\Tests\Unit\Lint\Formatter;

use PHPRegex\Linter\Formatter\FindingFingerprints;
use PHPRegex\Linter\LintReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What names a finding in the SARIF and GitLab reports from one run to the
 * next.
 *
 * @phpstan-import-type LintResult from LintReport
 */
final class FindingFingerprintsTest extends TestCase
{
    /**
     * Every 2.x gives an issue the fingerprint an earlier 2.x gave it: these
     * are written out, and a change of one breaks the reports a project
     * stored.
     */
    #[Test]
    #[DataProvider('provideFindings')]
    public function test_a_finding_keeps_its_fingerprint_in_every_release(string $file, ?string $pattern, ?string $expression, string $expected): void
    {
        $this->assertSame($expected, (new FindingFingerprints())->next('regex.lookbehind.unbounded', self::linted($file, 3, $pattern, $expression)));
    }

    /**
     * @return iterable<string, array{file: string, pattern: string|null, expression: string|null, expected: string}>
     */
    public static function provideFindings(): iterable
    {
        yield 'the one of the guide' => ['file' => 'src/Example.php', 'pattern' => '/(?<=a+)b/', 'expression' => null, 'expected' => '31c6dbb22022a758c806384aaa18f900'];
        yield 'a pattern that is no UTF-8' => ['file' => 'src/Example.php', 'pattern' => "/(?<=\xE9+)b/", 'expression' => null, 'expected' => 'c587135bb3c1d6acfc250338c97f71d8'];
        yield 'an argument with no pattern' => ['file' => 'src/Example.php', 'pattern' => null, 'expression' => '$re', 'expected' => '67923ba4432ab2227bd0ba50b6b1de1a'];
        yield 'a finding with neither' => ['file' => 'src/Example.php', 'pattern' => null, 'expression' => null, 'expected' => '81b2fb061e4d06814d3374f218026418'];
    }

    /**
     * Neither the line nor what else is found beside it counts.
     */
    #[Test]
    public function test_a_line_that_moves_keeps_the_fingerprint(): void
    {
        $this->assertSame(
            (new FindingFingerprints())->next('regex.lint.x', self::linted('a.php', 3, '/a/')),
            (new FindingFingerprints())->next('regex.lint.x', self::linted('a.php', 9, '/a/')),
        );
    }

    /**
     * Findings alike in all that names them are told apart by their rank:
     * GitLab shows the findings of one fingerprint as one.
     */
    #[Test]
    public function test_a_fingerprint_is_unique_in_its_report(): void
    {
        $fingerprints = new FindingFingerprints();
        $named = [
            $fingerprints->next('regex.lint.x', self::linted('a.php', 1, '/a/')),
            $fingerprints->next('regex.lint.x', self::linted('a.php', 1, '/a/')),
            $fingerprints->next('regex.lint.x', self::linted('a.php', 2, '/a/')),
            $fingerprints->next('regex.lint.x', self::linted('b.php', 1, '/a/')),
            $fingerprints->next('regex.lint.x', self::linted('a.php', 3, '/b/')),
            $fingerprints->next('regex.lint.y', self::linted('a.php', 3, '/b/')),
            $fingerprints->next('regex.lint.x', self::linted('a.php', 4, null, '$x')),
            $fingerprints->next('regex.lint.x', self::linted('a.php', 5, null, '$y')),
        ];

        $this->assertSame($named, array_values(array_unique($named)));
    }

    /**
     * @return LintResult
     */
    private static function linted(string $file, int $line, ?string $pattern, ?string $expression = null): array
    {
        return ['file' => $file, 'line' => $line, 'pattern' => $pattern, 'issues' => [], 'optimizations' => [], 'expression' => $expression];
    }
}
