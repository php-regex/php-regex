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

namespace PHPRegex\Tests\Unit\Lint;

use PHPRegex\Linter\IssueKey;
use PHPRegex\Linter\LintReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type LintResult from LintReport
 */
final class IssueKeyTest extends TestCase
{
    /**
     * A baseline file holds the hash, so it is written out.
     *
     * @param LintResult $result
     */
    #[Test]
    #[DataProvider('provideResults')]
    public function test_a_key_names_the_issue_its_file_and_its_pattern(array $result, string $hash): void
    {
        $this->assertSame($hash, IssueKey::patternHash($result));
        $this->assertSame("regex.lint.x\0a.php\0".$hash, IssueKey::of('regex.lint.x', 'a.php', IssueKey::patternHash($result)));
    }

    /**
     * @return iterable<string, array{result: LintResult, hash: string}>
     */
    public static function provideResults(): iterable
    {
        $result = ['file' => 'a.php', 'line' => 3, 'pattern' => '/a/', 'issues' => [], 'optimizations' => []];

        yield 'a pattern' => ['result' => $result, 'hash' => 'ab785281ccad26b85858eacd498fa95b'];
        yield 'a pattern beside the argument that holds it' => ['result' => ['expression' => '$re'] + $result, 'hash' => 'ab785281ccad26b85858eacd498fa95b'];
        yield 'an argument with no pattern' => ['result' => ['pattern' => null, 'expression' => '$re'] + $result, 'hash' => 'a6f7e5c12d20817e5dae22e79beeeb12'];
        yield 'neither' => ['result' => ['pattern' => null] + $result, 'hash' => '99aa06d3014798d86001c324468d497f'];
    }
}
