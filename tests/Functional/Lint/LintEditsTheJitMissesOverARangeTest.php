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

namespace PHPRegex\Tests\Functional\Lint;

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\JitInAFreshProcess;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Tests\Support\PcreInterpreter;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Over a range of PHP versions, an edit is given when it keeps the match in
 * each: the JIT of the PCRE2 that PHP 7.4.12 to 8.3 bundle finds "1999" with
 * "/(?:19|1)(?:\d)+99/", and nothing with "/(?:19|1)\d+99/".
 */
final class LintEditsTheJitMissesOverARangeTest extends TestCase
{
    use PcreGates;
    use RunsRegexCli;
    use TemporaryProject;

    private const PATTERN = '/(?:19|1)(?:\d)+99/';

    private const REWRITE = '/(?:19|1)\d+99/';

    /**
     * @return iterable<string, array{constraint: string, code: string, given: bool}>
     */
    public static function provideRanges(): iterable
    {
        $call = "preg_match('".self::PATTERN."', \$s);";

        yield 'a range that starts at a version whose JIT misses the match' => ['constraint' => '>=8.2', 'code' => $call, 'given' => false];
        yield 'a branch of an or that misses it' => ['constraint' => '~8.3.0 || ~8.5.0', 'code' => $call, 'given' => false];
        yield 'one version that misses it' => ['constraint' => '~8.3.0', 'code' => $call, 'given' => false];
        yield 'a call the versions that miss it run alone' => ['constraint' => '>=8.2', 'code' => 'if (\PHP_VERSION_ID < 80400) { '.$call.' }', 'given' => false];
        yield 'versions that all find it' => ['constraint' => '>=8.4', 'code' => $call, 'given' => true];
        yield 'a call the versions that find it run alone' => ['constraint' => '>=8.2', 'code' => 'if (\PHP_VERSION_ID >= 80400) { '.$call.' }', 'given' => true];
    }

    #[Test]
    #[DataProvider('provideRanges')]
    public function test_an_edit_is_given_when_no_version_of_the_range_loses_a_match_of_it(string $constraint, string $code, bool $given): void
    {
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern(self::PATTERN), '1999'), preg_match(PcreInterpreter::pattern(self::REWRITE), '1999')]);
        if (self::runsTheJit()) {
            $this->assertSame([['1999', 0]], JitInAFreshProcess::matches(self::PATTERN, '1999'));
            $this->assertSame(
                PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace) ? [['1999', 0]] : [],
                JitInAFreshProcess::matches(self::REWRITE, '1999'),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $this->enterProject(['app/a.php' => "<?php\n".$code."\n"]);
        [, $stdout, $stderr] = $this->runRegex(['lint', 'app', '--format=json', '--jobs=1', '--min-savings=0', '--php-version='.$constraint]);
        $document = JsonContract::decodeDocument($stdout);
        $this->assertIsArray($document['results'] ?? null, $stdout.$stderr);

        $issues = [];
        $rewrites = [];
        foreach ($document['results'] as $result) {
            $this->assertIsArray($result);
            $this->assertSame(self::PATTERN, $result['pattern'] ?? null);
            $this->assertIsArray($result['issues'] ?? null);
            foreach ($result['issues'] as $issue) {
                $this->assertIsArray($issue);
                $issues[] = $issue['issue_id'] ?? null;
            }
            $this->assertIsArray($result['optimizations'] ?? null);
            foreach ($result['optimizations'] as $entry) {
                $this->assertIsArray($entry);
                $this->assertIsArray($entry['optimization'] ?? null);
                $rewrites[] = $entry['optimization']['optimized'] ?? null;
            }
        }

        $this->assertSame($given ? [['regex.lint.group.redundant'], [self::REWRITE]] : [[], []], [$issues, $rewrites], $stdout.$stderr);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit(self::REWRITE);
    }
}
