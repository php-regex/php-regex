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

use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Over a range of PHP versions, a flag is useless when no version reads it:
 * PCRE2 10.33, which PHP 7.4 bundles, folds no byte past ASCII under
 * "(*UCP)" alone, and PCRE2 10.35, which PHP 8.0 bundles, does. The finding
 * and the rewrite that drops the flag wait for every version of the range.
 */
final class LintUselessFlagOverARangeTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    /**
     * A digit, then "\xE9", which i folds with "\xC9" from PCRE2 10.35.
     */
    private const FOLDS_LATER = '/(*UCP)[0-9]\xE9/i';

    /**
     * @return iterable<string, array{code: string, pattern: string, constraint: string, useless: list<string>, rewrite: string|null}>
     */
    public static function provideFlagsOverARange(): iterable
    {
        $call = static fn (string $pattern): string => "preg_match('".$pattern."', \$s);";

        yield 'a flag later versions read' => ['code' => $call(self::FOLDS_LATER), 'pattern' => self::FOLDS_LATER, 'constraint' => '>=7.4', 'useless' => [], 'rewrite' => null];
        yield 'a flag the last version of an or branch reads' => ['code' => $call(self::FOLDS_LATER), 'pattern' => self::FOLDS_LATER, 'constraint' => '~7.4.0 || ~8.4.0', 'useless' => [], 'rewrite' => null];
        yield 'the series judged with the PCRE2 that does not read it' => ['code' => $call(self::FOLDS_LATER), 'pattern' => self::FOLDS_LATER, 'constraint' => '~7.4.0', 'useless' => ['i'], 'rewrite' => '/(*UCP)[0-9]\xE9/'];
        yield 'a call the series that does not read it runs alone' => ['code' => 'if (\PHP_VERSION_ID < 80000) { '.$call(self::FOLDS_LATER).' }', 'pattern' => self::FOLDS_LATER, 'constraint' => '>=7.4', 'useless' => ['i'], 'rewrite' => '/(*UCP)[0-9]\xE9/'];
        yield 'a flag no version reads beside one later versions read' => ['code' => $call('/(*UCP)[0-9]\xE9/im'), 'pattern' => '/(*UCP)[0-9]\xE9/im', 'constraint' => '>=7.4', 'useless' => ['m'], 'rewrite' => self::FOLDS_LATER];
        yield 'a flag no version reads' => ['code' => $call('/[0-9]_/i'), 'pattern' => '/[0-9]_/i', 'constraint' => '>=7.4', 'useless' => ['i'], 'rewrite' => '/\d_/'];
        // PHP 8.5 refuses "\K" in a lookahead, and reads no flag of it.
        yield 'a flag no version that compiles the pattern reads' => ['code' => $call('/(?=_\K)_/i'), 'pattern' => '/(?=_\K)_/i', 'constraint' => '>=7.4', 'useless' => ['i'], 'rewrite' => '/(?=_\K)_/'];
    }

    /**
     * @param list<string> $useless the flags reported
     */
    #[Test]
    #[DataProvider('provideFlagsOverARange')]
    public function test_a_flag_is_useless_only_when_no_version_of_the_range_reads_it(string $code, string $pattern, string $constraint, array $useless, ?string $rewrite): void
    {
        // The engine that runs the tests is past 10.35: it reads the i.
        $withoutTheFold = rtrim(self::FOLDS_LATER, 'i');
        $this->assertSame([1, 0], [preg_match(self::FOLDS_LATER, "1\xC9"), preg_match($withoutTheFold, "1\xC9")]);
        // Any other flag the rewrite drops changes nothing there, on
        // subjects the pattern matches and on others it does not.
        if (null !== $rewrite && $withoutTheFold !== $rewrite) {
            $answers = static fn (string $read): array => array_map(static fn (string $subject): int|false => @preg_match($read, $subject), ['1_', '11_', "1\n_", '_', '1', '', "1\xC9", "\n1\xE9", "\xC9"]);
            $answered = $answers($pattern);
            if (\PHP_VERSION_ID >= 80500 && str_contains($pattern, '\K')) {
                $this->assertSame([false], array_values(array_unique($answered)), 'PHP 8.5 refuses the pattern.');
            } else {
                $this->assertContains(1, $answered);
                $this->assertContains(0, $answered);
            }
            $this->assertSame($answered, $answers($rewrite));
        }

        $this->enterProject(['app/a.php' => "<?php\n".$code."\n"]);
        [, $stdout, $stderr] = $this->runRegex(['lint', 'app', '--format=json', '--jobs=1', '--min-savings=0', '--php-version='.$constraint]);
        $document = JsonContract::decodeDocument($stdout);
        $this->assertIsArray($document['results'] ?? null, $stdout.$stderr);

        $reported = [];
        $rewrites = [];
        foreach ($document['results'] as $result) {
            $this->assertIsArray($result);
            $this->assertSame($pattern, $result['pattern'] ?? null);
            $this->assertIsArray($result['issues'] ?? null);
            foreach ($result['issues'] as $issue) {
                $this->assertIsArray($issue);
                $id = $issue['issue_id'] ?? null;
                if (\is_string($id) && str_starts_with($id, 'regex.lint.flag.useless.')) {
                    $reported[] = substr($id, \strlen('regex.lint.flag.useless.'));
                }
            }
            $this->assertIsArray($result['optimizations'] ?? null);
            foreach ($result['optimizations'] as $entry) {
                $this->assertIsArray($entry);
                $this->assertIsArray($entry['optimization'] ?? null);
                $rewrites[] = $entry['optimization']['optimized'] ?? null;
            }
        }

        $this->assertSame([$useless, null === $rewrite ? [] : [$rewrite]], [$reported, $rewrites], $stdout.$stderr);
    }

    /**
     * The binary turns PHP's cycle collector off, so that what a call
     * leaves behind stays until the end of the run: 4,000 calls on one
     * pattern with a useless flag, each asked of the later versions with
     * linters of its own, took 364 MB where they take 84 MB with one PHP
     * version. PHP's own memory_limit is 128 MB.
     */
    #[Test]
    public function test_calls_with_a_useless_flag_are_linted_over_a_range_within_the_default_memory_limit(): void
    {
        $this->assertSame([1, 1], [preg_match('/^[0-9]{4}_/i', '2026_'), preg_match('/^[0-9]{4}_/', '2026_')]);

        $this->enterProject(['app/a.php' => "<?php\n".str_repeat("preg_match('/^[0-9]{4}_/i', \$s);\n", 4000)]);
        [$exitCode, $stdout, $stderr] = $this->runRegexProcess(['lint', 'app', '--format=json', '--jobs=1', '--no-optimize', '--php-version=>=8.1'], ['memory_limit=128M']);

        $this->assertSame([0, ''], [$exitCode, $stderr], substr($stdout, 0, 400));
        $document = JsonContract::decodeDocument($stdout);
        $this->assertIsArray($document['stats'] ?? null);
        $this->assertSame(4000, $document['stats']['warnings'] ?? null);
    }
}
