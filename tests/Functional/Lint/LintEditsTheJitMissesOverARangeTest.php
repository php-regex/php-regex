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
use PHPRegex\Tests\Support\PcreRule;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Over a range of PHP versions, the lowest one decides whether an edit is
 * given, and it is the one that misses this match where any does: the JIT of
 * the PCRE2 that PHP 7.4.12 to 8.3 bundle finds "1999" with
 * "/(?:19|1)(?:\d)+99/", and nothing with "/(?:19|1)\d+99/".
 */
final class LintEditsTheJitMissesOverARangeTest extends TestCase
{
    use PcreGates;
    use PcreRule;
    use RunsRegexCli;
    use TemporaryProject;

    private const PATTERN = '/(?:19|1)(?:\d)+99/';

    private const REWRITE = '/(?:19|1)\d+99/';

    /**
     * Beside it, a pattern no JIT misreads once its brackets are gone.
     */
    private const READ_RIGHT = '/(?:19|99)(?:\d)+99/';

    private const READ_RIGHT_REWRITE = '/(?:19|99)\d+99/';

    /**
     * The versions whose release the two calls are judged with: the one each
     * bundles, but for the version that runs the test, judged with the PCRE2
     * it links.
     *
     * @return iterable<string, array{constraint: string, code: string, versions: non-empty-list<int>}>
     */
    public static function provideRanges(): iterable
    {
        $call = "preg_match('".self::PATTERN."', \$s); preg_match('".self::READ_RIGHT."', \$s);";

        yield 'a range that starts at a version whose JIT misses the match' => ['constraint' => '>=8.2', 'code' => $call, 'versions' => [80200, 80300, 80400, 80500]];
        yield 'a branch of an or that misses it' => ['constraint' => '~8.3.0 || ~8.5.0', 'code' => $call, 'versions' => [80300, 80500]];
        yield 'one version that misses it' => ['constraint' => '~8.3.0', 'code' => $call, 'versions' => [80300]];
        yield 'a call the versions that miss it run alone' => ['constraint' => '>=8.2', 'code' => 'if (\PHP_VERSION_ID < 80400) { '.$call.' }', 'versions' => [80200, 80300]];
        yield 'versions that all find it' => ['constraint' => '>=8.4', 'code' => $call, 'versions' => [80400, 80500]];
        yield 'a call the versions that find it run alone' => ['constraint' => '>=8.2', 'code' => 'if (\PHP_VERSION_ID >= 80400) { '.$call.' }', 'versions' => [80400, 80500]];
    }

    /**
     * @param non-empty-list<int> $versions
     */
    #[Test]
    #[DataProvider('provideRanges')]
    public function test_an_edit_is_given_when_no_version_of_the_range_loses_a_match_of_it(string $constraint, string $code, array $versions): void
    {
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern(self::PATTERN), '1999'), preg_match(PcreInterpreter::pattern(self::REWRITE), '1999')]);
        $this->assertSame([1, 1], [preg_match(PcreInterpreter::pattern(self::READ_RIGHT), '19999'), preg_match(PcreInterpreter::pattern(self::READ_RIGHT_REWRITE), '19999')]);
        if (self::runsTheJit()) {
            $this->assertSame([['1999', 0]], JitInAFreshProcess::matches(self::PATTERN, '1999'));
            $this->assertSame([[['19999', 0]], [['19999', 0]]], [JitInAFreshProcess::matches(self::READ_RIGHT, '19999'), JitInAFreshProcess::matches(self::READ_RIGHT_REWRITE, '19999')]);
            $this->assertSame(
                PcreTarget::runtime()->supports(PcreFeature::JitTriesARepeatFromAnEarlierPlace) ? [['1999', 0]] : [],
                JitInAFreshProcess::matches(self::REWRITE, '1999'),
                'PCRE2 '.\PCRE_VERSION,
            );
        }

        $this->enterProject(['app/a.php' => "<?php\n".$code."\n"]);
        [$exitCode, $stdout, $stderr] = $this->runRegex(['lint', 'app', '--format=json', '--jobs=1', '--min-savings=0', '--php-version='.$constraint]);
        $document = JsonContract::decodeDocument($stdout);
        $this->assertIsArray($document['results'] ?? null, $stdout.$stderr);

        // A pattern with nothing to say of it has no result: the count shows
        // that both calls are read.
        $this->assertIsArray($document['stats'] ?? null);
        $this->assertSame(2, $document['stats']['arguments_constant'] ?? null, $stdout);
        $found = [];
        foreach ($document['results'] as $result) {
            $this->assertIsArray($result);
            $this->assertIsString($result['pattern'] ?? null);
            $this->assertIsArray($result['issues'] ?? null);
            $issues = [];
            foreach ($result['issues'] as $issue) {
                $this->assertIsArray($issue);
                $issues[] = $issue['issue_id'] ?? null;
            }
            $rewrites = [];
            $this->assertIsArray($result['optimizations'] ?? null);
            foreach ($result['optimizations'] as $entry) {
                $this->assertIsArray($entry);
                $this->assertIsArray($entry['optimization'] ?? null);
                $rewrites[] = $entry['optimization']['optimized'] ?? null;
            }
            $found[$result['pattern']] = [$issues, $rewrites];
        }

        $given = true;
        foreach ($versions as $version) {
            $given = $given && (new PcreTarget($version, self::judgedPcre($version)))->pcreAtLeast('10.43');
        }
        $edits = [self::READ_RIGHT => [['regex.lint.group.redundant'], [self::READ_RIGHT_REWRITE]]];
        if ($given) {
            $edits = [self::PATTERN => [['regex.lint.group.redundant'], [self::REWRITE]]] + $edits;
        }
        $this->assertSame($edits, $found, $stdout.$stderr);
        $this->assertSame(0, $exitCode, $stdout.$stderr);

        // Without the JIT, everything above but the JIT oracle has run.
        $this->requiresJit(self::REWRITE);
    }
}
