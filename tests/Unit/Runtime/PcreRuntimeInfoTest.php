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

namespace PHPRegex\Tests\Unit\Runtime;

use PHPRegex\Linter\PcreRuntimeInfo;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PcreRuntimeInfoTest extends TestCase
{
    #[Test]
    public function test_from_ini_reflects_current_runtime(): void
    {
        $info = PcreRuntimeInfo::fromIni();

        $this->assertSame(\PHP_VERSION, $info->phpVersion);
        $this->assertSame(explode(' ', \PCRE_VERSION)[0], $info->pcreVersion, 'The release, without its date, as a target names it.');
        $this->assertSame((int) \ini_get('pcre.backtrack_limit'), $info->backtrackLimit);
        $this->assertSame((int) \ini_get('pcre.recursion_limit'), $info->recursionLimit);
    }

    /**
     * The report names the caller's limits, never the floor the library
     * raises around its own regexes: it reads them outside any call.
     */
    #[Test]
    public function test_from_ini_reports_the_callers_limits_after_a_library_call(): void
    {
        $backtrack = \ini_get('pcre.backtrack_limit');
        $recursion = \ini_get('pcre.recursion_limit');
        \ini_set('pcre.backtrack_limit', '19');
        \ini_set('pcre.recursion_limit', '50');

        try {
            RegexParser::create()->validate('/(?:.*\n)+x/');
            $info = PcreRuntimeInfo::fromIni();
        } finally {
            \ini_set('pcre.backtrack_limit', false === $backtrack ? '1000000' : $backtrack);
            \ini_set('pcre.recursion_limit', false === $recursion ? '100000' : $recursion);
        }

        $this->assertSame(19, $info->backtrackLimit);
        $this->assertSame(50, $info->recursionLimit);
    }

    /**
     * A limit PHP holds without a digit names no limit: the report says
     * null, as where ini_get() is disabled, never 0.
     */
    #[Test]
    public function test_from_ini_reads_a_limit_without_digits_as_unknown(): void
    {
        $backtrack = \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '');

        try {
            $held = \ini_get('pcre.backtrack_limit');
            $info = PcreRuntimeInfo::fromIni();
        } finally {
            \ini_set('pcre.backtrack_limit', false === $backtrack ? '1000000' : $backtrack);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertSame('', $held, 'control: PHP holds the empty setting');
        $this->assertNull($info->backtrackLimit);
        $this->assertSame((int) \ini_get('pcre.recursion_limit'), $info->recursionLimit);
    }

    #[Test]
    public function test_json_serialization_shape(): void
    {
        $info = new PcreRuntimeInfo('8.4.28', '10.42', '1', 1000000, 100000);

        $this->assertSame([
            'php' => '8.4.28',
            'pcre' => '10.42',
            'jit' => true,
            'backtrack_limit' => 1000000,
            'recursion_limit' => 100000,
        ], $info->jsonSerialize());
    }

    #[Test]
    public function test_nullable_ini_values_are_preserved(): void
    {
        $info = new PcreRuntimeInfo('8.4.28', '10.42', null, null, null);

        $this->assertNull($info->jitSetting);
        $this->assertNull($info->backtrackLimit);
        $this->assertNull($info->recursionLimit);
        $this->assertSame(['php' => '8.4.28', 'pcre' => '10.42', 'jit' => null, 'backtrack_limit' => null, 'recursion_limit' => null], $info->jsonSerialize());
    }
}
