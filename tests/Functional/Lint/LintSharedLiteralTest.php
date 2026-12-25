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

use PHPRegex\Linter\Parallel\ForkedWorkerPool;
use PHPRegex\Tests\Support\JsonContract;
use PHPRegex\Tests\Support\RunsRegexCli;
use PHPRegex\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A literal several calls read, each with its own modifiers, is one text to
 * edit: an optimization is suggested only when each call the run reads
 * would read the same new literal. A text of the source two patterns are
 * made of is one such text. Under u, \d matches every decimal digit
 * where [0-9] matches ten, so the rewrite of what preg_match() reads would
 * change what a call adding u matches.
 */
final class LintSharedLiteralTest extends TestCase
{
    use RunsRegexCli;
    use TemporaryProject;

    /**
     * @return iterable<string, array{files: array<string, string>, suggested: list<array{string, string}>}>
     */
    public static function provideCallsReadingOneLiteral(): iterable
    {
        $strings = "<?php\nuse Nette\\Utils\\Strings;\n";
        $class = static fn (string $pattern, string $body): string => $strings."final class P {\n    const RE = '".$pattern."';\n    function p(\$s) { ".$body." }\n}\n";
        $digits = ['/^[0-9]+$/', '/^\d+$/'];

        yield 'one call' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s);')],
            'suggested' => [$digits],
        ];
        yield 'two calls of one file, one adding u' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s); Strings::match($s, self::RE, utf8: true);')],
            'suggested' => [],
        ];
        yield 'two calls of one file, the first adding u' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'Strings::match($s, self::RE, utf8: true); preg_match(self::RE, $s);')],
            'suggested' => [],
        ];
        yield 'two calls of two files, one adding u' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s);'), 'app/Q.php' => $strings.'Strings::match($s, P::RE, utf8: true);'],
            'suggested' => [],
        ];
        yield 'two calls, one refusing the pattern' => [
            'files' => ['app/P.php' => str_replace("'/^[0-9]+\\xFF$/'", '"/^[0-9]+\xFF$/"', $class('/^[0-9]+\xFF$/', 'preg_match(self::RE, $s); Strings::match($s, self::RE, utf8: true);'))],
            'suggested' => [],
        ];
        yield 'two calls that read the same new literal' => [
            'files' => ['app/P.php' => $class('/^a{1}b$/', 'preg_match(self::RE, $s); Strings::match($s, self::RE, utf8: true);')],
            'suggested' => [['/^a{1}b$/u', '/^ab$/u'], ['/^a{1}b$/', '/^ab$/']],
        ];
        yield 'two calls that read the same literal' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s);'), 'app/Q.php' => $strings.'preg_split(P::RE, $s);'],
            'suggested' => [$digits],
        ];
        yield 'two literals, one read with u' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', "preg_match(self::RE, \$s); Strings::match(\$s, '/^[0-9]+\$/', utf8: true);")],
            'suggested' => [$digits],
        ];
        // One literal of the source, two patterns made of it.
        $two = static fn (string $argument): array => ['app/P.php' => "<?php\nfunction p(\$s, bool \$u) { preg_match(".$argument.", \$s); }\n"];
        yield 'an argument of two ends, one adding u' => [
            'files' => $two("'/^[0-9]+' . (\$u ? '\\p{L}\$/u' : '\$/')"),
            'suggested' => [],
        ];
        yield 'an argument of two ends, each with a rewrite of its own' => [
            'files' => $two("'/^' . (\$u ? 'a{1}b\$/u' : '[0-9]+\$/')"),
            'suggested' => [$digits, ['/^a{1}b$/u', '/^ab$/u']],
        ];
        yield 'an argument of two ends, the rewrite in what they share' => [
            'files' => $two("'/^a{1}b' . (\$u ? 'c\$/u' : '\$/')"),
            'suggested' => [['/^a{1}b$/', '/^ab$/'], ['/^a{1}bc$/u', '/^abc$/u']],
        ];
        yield 'an argument of two starts, the rewrite in what they share' => [
            'files' => $two("(\$u ? '/^c' : '/^') . 'a{1}b\$/'"),
            'suggested' => [['/^a{1}b$/', '/^ab$/'], ['/^ca{1}b$/', '/^cab$/']],
        ];
        yield 'a call that adds u to the literal or not' => [
            'files' => ['app/P.php' => "<?php\nfunction p(\$s, bool \$u) { preg_match('/^[0-9]+\$/' . (\$u ? 'u' : ''), \$s); }\n"],
            'suggested' => [],
        ];
    }

    /**
     * @param array<string, string>       $files
     * @param list<array{string, string}> $suggested each pattern and its rewrite, in the order of the report
     */
    #[Test]
    #[DataProvider('provideCallsReadingOneLiteral')]
    public function test_an_optimization_is_suggested_only_when_each_call_reads_the_same_new_literal(array $files, array $suggested): void
    {
        $this->assertSame([0, 0], [preg_match('/^[0-9]+$/', '٣'), preg_match('/^\d+$/', '٣')]);
        $this->assertSame([0, 1], [preg_match('/^[0-9]+$/u', '٣'), preg_match('/^\d+$/u', '٣')]);
        $this->assertSame([0, 1], [preg_match('/^[0-9]+\p{L}$/u', '٣a'), preg_match('/^\d+\p{L}$/u', '٣a')]);
        $this->assertSame([true, false], [self::compiles("/^[0-9]+\xFF$/"), self::compiles("/^[0-9]+\xFF$/u")]);
        foreach ($suggested as [$pattern, $rewrite]) {
            foreach (['ab', 'aab', 'abc', 'cab', 'b', '12', '٣', ''] as $subject) {
                $this->assertSame(preg_match($pattern, $subject), preg_match($rewrite, $subject), $rewrite.' on "'.$subject.'"');
            }
        }

        $this->enterProject($files);
        $this->assertSame($suggested, $this->suggestions($this->runRegex(['lint', 'app', '--format=json', '--jobs=1', '--min-savings=0'])));

        // The calls of two files may be read by two workers.
        if (\count($files) > 1 && ForkedWorkerPool::canFork()) {
            $this->assertSame($suggested, $this->suggestions($this->runRegexProcess(['lint', 'app', '--format=json', '--jobs=2', '--min-savings=0'])));
        }
    }

    private static function compiles(string $pattern): bool
    {
        return false !== @preg_match($pattern, '');
    }

    /**
     * Each optimization of the report: the pattern and its rewrite.
     *
     * @param array{int, string, string} $run
     *
     * @return list<array{string, string}>
     */
    private function suggestions(array $run): array
    {
        [, $stdout, $stderr] = $run;
        $document = JsonContract::decodeDocument($stdout);
        $this->assertIsArray($document['results'] ?? null, $stdout.$stderr);
        $this->assertIsArray($document['stats'] ?? null);
        $this->assertIsInt($document['stats']['arguments_constant'] ?? null);
        $this->assertIsInt($document['stats']['arguments_finite_set'] ?? null);
        $this->assertGreaterThan(0, $document['stats']['arguments_constant'] + $document['stats']['arguments_finite_set'], 'The calls are read.');

        $suggestions = [];
        foreach ($document['results'] as $result) {
            $this->assertIsArray($result);
            $this->assertIsArray($result['optimizations'] ?? null);
            foreach ($result['optimizations'] as $entry) {
                $this->assertIsArray($entry);
                $optimization = $entry['optimization'] ?? null;
                $this->assertIsArray($optimization);
                $this->assertIsString($optimization['original'] ?? null);
                $this->assertIsString($optimization['optimized'] ?? null);
                $suggestions[] = [$optimization['original'], $optimization['optimized']];
            }
        }

        return $suggestions;
    }
}
