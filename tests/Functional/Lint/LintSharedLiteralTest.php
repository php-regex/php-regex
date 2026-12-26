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
        // A call that may add u, or not: what it reads is known at run time.
        foreach (['$u', '(bool) $u', '!false', '1 === 1', '$this->utf8'] as $utf8) {
            yield 'a call whose utf8 is '.$utf8 => [
                'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s); Strings::match($s, self::RE, utf8: '.$utf8.');')],
                'suggested' => [],
            ];
        }
        foreach (['...$o', "...['utf8' => true]"] as $spread) {
            yield 'a call given '.$spread => [
                'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s); Strings::match($s, self::RE, '.$spread.');')],
                'suggested' => [],
            ];
        }
        yield 'a call of another file whose utf8 is $u' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s);'), 'app/Q.php' => $strings.'Strings::match($s, P::RE, utf8: $u);'],
            'suggested' => [],
        ];
        yield 'a call whose utf8 is $u, through a variable' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s); $re = self::RE; Strings::match($s, $re, utf8: $u);')],
            'suggested' => [],
        ];
        yield 'a call whose utf8 is $u, of a list' => [
            'files' => ['app/P.php' => $strings."final class P {\n    const LIST = ['/^[0-9]+\$/'];\n    function p(\$s) { preg_replace(self::LIST, '', \$s); Strings::replace(\$s, self::LIST, '', utf8: \$u); }\n}\n"],
            'suggested' => [],
        ];
        yield 'a call whose utf8 is $u, of the keys of one of two arrays' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', "preg_match(self::RE, \$s); \$x = [self::RE => 1]; if (\$o) { \$x = ['/b/' => 2]; } foreach (\$x as \$re => \$_) { Strings::match(\$s, \$re, utf8: \$u); }")],
            'suggested' => [],
        ];
        yield 'a call whose utf8 is $u, of another literal' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', "preg_match(self::RE, \$s); Strings::match(\$s, '/^[0-9]+\$/', utf8: \$u);")],
            'suggested' => [$digits],
        ];
        // A static variable starts with its value, and may be given another.
        yield 'a static variable read with u' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s); static $re = self::RE; Strings::match($s, $re, utf8: true);')],
            'suggested' => [],
        ];
        // The default of a parameter is one of the patterns its call reads.
        yield 'a parameter whose default is read with u' => [
            'files' => ['app/P.php' => $strings."final class P {\n    const RE = '/^[0-9]+\$/';\n    function p(\$s) { preg_match(self::RE, \$s); }\n    function q(\$s, string \$d = self::RE) { Strings::match(\$s, \$d, utf8: true); }\n}\n"],
            'suggested' => [],
        ];
        yield 'a parameter whose default is read as it is' => [
            'files' => ['app/P.php' => $strings."final class P {\n    const RE = '/^[0-9]+\$/';\n    function p(\$s) { preg_match(self::RE, \$s); }\n    function q(\$s, string \$d = self::RE) { preg_match(\$d, \$s); }\n}\n"],
            'suggested' => [$digits],
        ];
        // The function called is known at run time, and what it adds.
        foreach (['$m', "[Strings::class, 'match']", '$this->m[0]', '($this->m)', 'Strings::$m', 'Strings::{$m}', '$this->$m', '$strings::match'] as $callee) {
            yield 'a call of '.$callee => [
                'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s); '.$callee.'($s, self::RE, utf8: true);')],
                'suggested' => [],
            ];
        }
        yield 'a call of $m in another file' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s);'), 'app/Q.php' => "<?php\npreg_match('/a/', \$s);\n\$m(\$s, P::RE, utf8: true);\n"],
            'suggested' => [],
        ];
        // A file that names none of the functions a pattern is read from is
        // not read: the guide says so.
        yield 'a call of $m in a file that names no function read' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', 'preg_match(self::RE, $s);'), 'app/Q.php' => "<?php\n\$m(\$s, P::RE, utf8: true);\n"],
            'suggested' => [$digits],
        ];
        // Joined to more text, the literal is a piece of another pattern.
        yield 'a call that joins u to the literal' => [
            'files' => ['app/P.php' => $class('/^[0-9]+$/', "preg_match(self::RE, \$s); preg_match(self::RE . 'u', \$s);")],
            'suggested' => [],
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

    /**
     * The pattern of preg_replace() is judged with the replacement it is
     * given, which refers to a group it has not, and its literal is read
     * elsewhere: the rewrite asks for every call to read it alike, and the
     * finding on the replacement for nothing of the others.
     *
     * @return iterable<string, array{files: array<string, string>, suggested: list<array{string, string}>}>
     */
    public static function provideCallsReadingAPatternThatIsReplaced(): iterable
    {
        $class = static fn (string $body): string => "<?php\nuse Nette\\Utils\\Strings;\nfinal class P {\n    const RE = '/^([0-9]+)\$/';\n    function p(\$s, \$u, \$m) { ".$body." }\n}\n";
        $replace = "preg_replace(self::RE, '\$2', \$s);";
        $digits = ['/^([0-9]+)$/', '/^(\d+)$/'];

        yield 'read there alone' => ['files' => ['app/P.php' => $class($replace)], 'suggested' => [$digits]];
        yield 'matched as it is' => ['files' => ['app/P.php' => $class($replace.' preg_match(self::RE, $s);')], 'suggested' => [$digits]];
        yield 'matched as it is by another file' => ['files' => ['app/P.php' => $class($replace), 'app/Q.php' => "<?php\npreg_match(P::RE, \$s);"], 'suggested' => [$digits]];
        yield 'matched with u after it' => ['files' => ['app/P.php' => $class($replace.' Strings::match($s, self::RE, utf8: true);')], 'suggested' => []];
        yield 'matched with u before it' => ['files' => ['app/P.php' => $class('Strings::match($s, self::RE, utf8: true); '.$replace)], 'suggested' => []];
        yield 'matched with u by another file' => ['files' => ['app/P.php' => $class($replace), 'app/Q.php' => "<?php\nNette\\Utils\\Strings::match(\$s, P::RE, utf8: true);"], 'suggested' => []];
        yield 'matched with u or not' => ['files' => ['app/P.php' => $class($replace.' Strings::match($s, self::RE, utf8: $u);')], 'suggested' => []];
        yield 'given to a function known at run time' => ['files' => ['app/P.php' => $class($replace.' $m(self::RE);')], 'suggested' => []];
        yield 'replaced with u, matched as it is' => ['files' => ['app/P.php' => $class("Strings::replace(\$s, self::RE, '\$2', utf8: true); preg_match(self::RE, \$s);")], 'suggested' => []];
        yield 'both held by a variable' => ['files' => ['app/P.php' => $class("\$re = self::RE; \$to = '\$2'; preg_replace(\$re, \$to, \$s); Strings::match(\$s, \$re, utf8: \$u);")], 'suggested' => []];
    }

    /**
     * @param array<string, string>       $files
     * @param list<array{string, string}> $suggested each pattern and its rewrite
     */
    #[Test]
    #[DataProvider('provideCallsReadingAPatternThatIsReplaced')]
    public function test_a_replacement_is_judged_whatever_the_other_calls_make_of_its_pattern(array $files, array $suggested): void
    {
        $this->assertSame(['12', ''], [self::replaced('$1'), self::replaced('$2')]);
        $this->assertSame([0, 0], [preg_match('/^([0-9]+)$/', '٣'), preg_match('/^(\d+)$/', '٣')]);
        $this->assertSame([0, 1], [preg_match('/^([0-9]+)$/u', '٣'), preg_match('/^(\d+)$/u', '٣')]);

        $this->enterProject($files);
        $runs = [$this->runRegex(['lint', 'app', '--format=json', '--jobs=1', '--min-savings=0'])];
        if (\count($files) > 1 && ForkedWorkerPool::canFork()) {
            $runs[] = $this->runRegexProcess(['lint', 'app', '--format=json', '--jobs=2', '--min-savings=0']);
        }

        foreach ($runs as $run) {
            $this->assertSame($suggested, $this->suggestions($run));
            $this->assertSame([['app/P.php', 'regex.lint.replacement.undefinedGroup']], $this->warnings($run[1]));
        }
    }

    private static function replaced(string $replacement): ?string
    {
        return preg_replace('/^([0-9]+)$/', $replacement, '12');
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

    /**
     * The file and the identifier of each warning of the report.
     *
     * @return list<array{mixed, mixed}>
     */
    private function warnings(string $stdout): array
    {
        $warnings = [];
        $results = JsonContract::decodeDocument($stdout)['results'] ?? null;
        $this->assertIsArray($results);
        foreach ($results as $result) {
            $this->assertIsArray($result);
            $this->assertIsArray($result['issues'] ?? null);
            foreach ($result['issues'] as $issue) {
                $this->assertIsArray($issue);
                if ('warning' === ($issue['severity'] ?? null)) {
                    $warnings[] = [$issue['file'] ?? null, $issue['issue_id'] ?? null];
                }
            }
        }

        return $warnings;
    }
}
