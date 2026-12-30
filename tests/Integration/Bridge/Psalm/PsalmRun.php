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

namespace PHPRegex\Tests\Integration\Bridge\Psalm;

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use PHPRegex\Parser\Exception\ExceptionInterface;
use PHPRegex\Psalm\Plugin;
use PHPUnit\Framework\Assert;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Progress\VoidProgress;
use Psalm\Report\ReportOptions;

/**
 * Psalm run in this process on fixture files, as `psalm --no-cache
 * --threads=1` would run it, with the plugin registered or not. Each
 * configuration runs once per process: the issues are kept, keyed by the
 * configuration, so the tests that read one run share it whatever their
 * order.
 *
 * Psalm keeps its issues and its project in static state: a run clears the
 * issue buffer before and after, so no run sees another's issues.
 */
final class PsalmRun
{
    public const PLUGIN = Plugin::class;

    public const FIXTURES = __DIR__.'/Fixtures';

    /**
     * @var array<string, list<IssueData>>
     */
    private static array $runs = [];

    /**
     * @param list<string>                      $files            paths relative to the fixture directory
     * @param array<string, string>|null        $pluginOptions    the child elements of the plugin's <pluginClass>, or null to run Psalm without the plugin
     * @param array<string, string>             $attributes       attributes of <psalm>, maxShapedArraySize for one
     * @param 'cli'|'config'|'composer'|'tests' $phpVersionSource where Psalm read its PHP version
     * @param list<string>                      $stubs            the stub files Psalm reads the classes of a library from, relative to the base directory
     *
     * @return list<IssueData>
     */
    public static function issues(array $files, string $phpVersion = '8.4', ?array $pluginOptions = [], array $attributes = [], bool $taint = false, string $baseDir = self::FIXTURES, string $phpVersionSource = 'tests', array $stubs = []): array
    {
        $key = serialize([$files, $phpVersion, $pluginOptions, $attributes, $taint, $baseDir, $phpVersionSource, $stubs]);

        return self::$runs[$key] ??= self::run($files, $phpVersion, $pluginOptions, $attributes, $taint, $baseDir, $phpVersionSource, $stubs);
    }

    /**
     * The fixture files of a directory, relative to the fixture directory.
     *
     * @return list<string>
     */
    public static function filesIn(string $directory): array
    {
        $files = array_map(static fn (string $path): string => $directory.'/'.basename($path), glob(self::FIXTURES.'/'.$directory.'/*.php') ?: []);
        sort($files);

        return $files;
    }

    /**
     * Every type check of the fixture files: a docblock holding one
     * "@psalm-check-type-exact $var = type" and a "@psalm-trace $var" of the
     * same variable, so a run proves it reached the line. Psalm reports both
     * on the statement the docblock belongs to: its first line, or the line
     * that follows it.
     *
     * @param list<string> $files
     *
     * @return iterable<string, array{file: string, from: int, to: int, variable: string, expected: string}>
     */
    public static function typeChecks(array $files): iterable
    {
        foreach ($files as $file) {
            $code = (string) file_get_contents(self::FIXTURES.'/'.$file);
            preg_match_all('~/\*\*(?:(?!\*/).)*?@psalm-check-type-exact\s+(\$\w+)\s*=\s*([^\n]+?)\s*\n(?:(?!\*/).)*\*/~s', $code, $blocks, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
            // Psalm reads a check from a docblock alone: one written in a
            // plain comment is never run, and would pass for ever.
            $written = substr_count($code, '@psalm-check-type-exact');
            if ($written !== \count($blocks)) {
                throw new \LogicException(\sprintf('%s: %d of its %d "@psalm-check-type-exact" stand outside a docblock holding one check, and would not run.', $file, $written - \count($blocks), $written));
            }
            foreach ($blocks as $block) {
                [$text, $offset] = $block[0];
                $variable = $block[1][0];
                if (1 !== preg_match('~@psalm-trace\s+'.preg_quote($variable, '~').'\b~', $text)) {
                    throw new \LogicException(\sprintf('%s: the check of %s at offset %d has no "@psalm-trace %s".', $file, $variable, $offset, $variable));
                }
                $from = substr_count($code, "\n", 0, $offset) + 1;
                $to = $from + substr_count($text, "\n");
                $function = preg_match_all('~function (\w+)~', substr($code, 0, $offset), $functions) > 0 ? end($functions[1]) : '?';

                yield \sprintf('%s:%d %s() %s', $file, $from, $function, $variable) => [
                    'file' => $file,
                    'from' => $from,
                    'to' => $to,
                    'variable' => $variable,
                    'expected' => $block[2][0],
                ];
            }
        }
    }

    /**
     * The issues of one file, ordered by line then column.
     *
     * @param list<IssueData> $issues
     *
     * @return list<IssueData>
     */
    public static function inFile(array $issues, string $file, string $baseDir = self::FIXTURES): array
    {
        $path = realpath($baseDir.'/'.$file);
        $found = array_values(array_filter($issues, static fn (IssueData $issue): bool => realpath($issue->file_path) === $path));
        usort($found, static fn (IssueData $a, IssueData $b): int => [$a->line_from, $a->column_from] <=> [$b->line_from, $b->column_from]);

        return $found;
    }

    /**
     * "Type line:column message", the way a failure prints an issue.
     */
    public static function describe(IssueData $issue): string
    {
        return \sprintf('%s %d:%d %s', $issue->type, $issue->line_from, $issue->column_from, $issue->message);
    }

    /**
     * The message of a Trace, "$var: type", its type written the way every
     * Psalm the plugin supports agrees on: the members of a union sorted,
     * each literal string between single quotes. Up to 7.19 Psalm prints
     * 'no'|'no\n'|'yes'|'yes\n'; from 7.20 it writes a literal holding an
     * escape between double quotes and sorts the members otherwise,
     * "no\n"|"yes\n"|'no'|'yes', the same type. Only the members of the
     * outer union move: one inside a shape or a list stays as printed.
     */
    public static function canonicalTrace(string $message): string
    {
        $separator = strpos($message, ': ');
        if (false === $separator) {
            return $message;
        }

        $members = [];
        $member = '';
        $quote = null;
        $depth = 0;
        $type = substr($message, $separator + 2);
        for ($i = 0, $length = \strlen($type); $i < $length; $i++) {
            $character = $type[$i];
            if (null !== $quote) {
                // An escaped character, the quote included, stays in the literal.
                if ('\\' === $character) {
                    $member .= $character.($type[++$i] ?? '');

                    continue;
                }

                $quote = $character === $quote ? null : $quote;
            } elseif ('"' === $character || "'" === $character) {
                $quote = $character;
            } elseif (str_contains('{[<(', $character)) {
                $depth++;
            } elseif (str_contains('}]>)', $character)) {
                $depth--;
            } elseif ('|' === $character && 0 === $depth) {
                $members[] = $member;
                $member = '';

                continue;
            }

            $member .= $character;
        }
        $members[] = $member;

        foreach ($members as &$literal) {
            if (1 === preg_match('~\A"(.*)"\z~s', $literal, $text)) {
                $literal = "'".str_replace(['\\"', "'"], ['"', "\\'"], $text[1])."'";
            }
        }
        unset($literal);
        sort($members, \SORT_STRING);

        return substr($message, 0, $separator + 2).implode('|', $members);
    }

    /**
     * The InvalidRegexPattern issues by the argument they select, each with
     * its message; a Trace is left out, and any other issue fails the test.
     *
     * @param list<IssueData> $issues
     *
     * @return array<string, string>
     */
    public static function invalidPatterns(array $issues): array
    {
        $reported = [];
        foreach (self::reported($issues) as [, $type, $message, $selected]) {
            Assert::assertSame('InvalidRegexPattern', $type, $type.' '.$message);
            $reported[$selected] = $message;
        }

        return $reported;
    }

    /**
     * Each issue but a Trace: its line, its type, its message and the text
     * it selects, in order.
     *
     * @param list<IssueData> $issues
     *
     * @return list<array{int, string, string, string}>
     */
    public static function reported(array $issues): array
    {
        $reported = [];
        foreach ($issues as $issue) {
            $type = $issue->type;
            if ('Trace' !== $type) {
                $reported[] = [$issue->line_from, $type, $issue->message, $issue->selected_text];
            }
        }

        return $reported;
    }

    /**
     * Whether the PCRE2 running this process compiles the pattern: the
     * plugin narrows only a pattern it compiles.
     */
    public static function runningEngineCompiles(string $pattern): bool
    {
        return false !== @preg_match($pattern, '');
    }

    /**
     * Whether the installed Psalm reads the condition a preg_match() call
     * stands in from its cache of assertions alone, as 7.11 to 7.29 do
     * (vimeo/psalm#14161): the assertions set on the call itself are not
     * read there, and nothing is read where Psalm keeps no such cache, in
     * the body of a switch. From 7.30 on, Psalm reads the call's assertions
     * again (readsTheConditionOfACallFromItsAssertions()). The plugin asks
     * the running Psalm instead of reading its version: a release that
     * reads them otherwise turns the expectations chosen here red, the
     * signal to revisit them.
     */
    public static function readsPregMatchConditionFromCacheOnly(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.11 <7.30');
    }

    /**
     * Whether the installed Psalm's own reading of a preg_match() call
     * holds the assertions the plugin set on it, as 7.10 and earlier do:
     * the plugin asks this of the first call it types, and writes nothing
     * in the cache of assertions where it holds. Psalm 7.11 and later read
     * the pattern themselves there, and 7.30 and later read the call's
     * assertions in its condition instead.
     */
    public static function readsPregMatchAssertionsAsItsOwn(): bool
    {
        return !InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.11');
    }

    /**
     * Whether the installed Psalm reads the condition a call stands in from
     * the call's assertions alone once the call asserts something where it
     * is false, as 7.30 and later do (vimeo/psalm#16061): ahead of its
     * cache of assertions and of its own reading of the call, in the body
     * of a switch too.
     */
    public static function readsTheConditionOfACallFromItsAssertions(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.30');
    }

    /**
     * Whether the installed Psalm's own reading of a preg_match() call
     * types $matches from the groups of a literal pattern, as 7.39 and later
     * do (vimeo/psalm#17085): a list of strings, a non-empty-string for a
     * group that cannot be empty, a key by name making it a shape that is no
     * list. It reads so the call that is the condition or its negation, and
     * the call compared with 1 or loosely with a boolean. The plugin leaves
     * that reading out wherever it writes the condition of a call, so that
     * $matches is the plugin's or the stub's on every release, but for a
     * silenced call (readsTheGroupsOfASilencedCall()).
     */
    public static function readsTheGroupsOfAPatternItself(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.39');
    }

    /**
     * Whether that reading goes through the "@" of a silenced call that is
     * the condition, as 7.58 and later do: earlier releases leave such a
     * call the type of the stub.
     */
    public static function readsTheGroupsOfASilencedCall(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.58');
    }

    /**
     * Whether Psalm's own type of the callback of preg_replace_callback()
     * says that its array holds the whole match, as 7.59.1 and later do:
     * earlier releases give it an array of strings that may be empty.
     */
    public static function givesTheCallbackTheWholeMatch(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.59.1');
    }

    /**
     * [] beside a shape, as the installed Psalm combines them: one shape
     * every key of which is optional up to 7.29; from 7.30 on, the two
     * apart, but a list a key of which is optional already, which takes []
     * in as one list every key of which is optional, as before.
     */
    public static function besideTheEmptyArray(string $shape): string
    {
        if (!self::readsTheConditionOfACallFromItsAssertions() || (str_starts_with($shape, 'list{') && str_contains(self::keyed($shape), '?: '))) {
            return self::everyKeyOptional($shape);
        }

        return 'array<never, never>|'.$shape;
    }

    /**
     * The shape, every key of it optional: "list{'a', 'b'}" reads
     * "list{0?: 'a', 1?: 'b'}". A shape inside it stays as it is.
     */
    public static function everyKeyOptional(string $shape): string
    {
        $entries = array_map(static fn (string $entry): string => (string) preg_replace('/\A(\w+)\??: /', '$1?: ', $entry), self::entries(self::keyed($shape)));

        return substr($shape, 0, (int) strpos($shape, '{') + 1).implode(', ', $entries).'}';
    }

    /**
     * Whether the installed Psalm drops the false branch of a preg_match()
     * condition once the if is behind, as 7.23 to 7.29 do: in the OR group
     * of the else, the negation of the shape the call asserts where it is
     * true reads « not an array », which fails on an array, and the merge
     * keeps the true branch alone.
     */
    public static function dropsTheFalseBranchAfterTheIf(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.23 <7.30');
    }

    /**
     * Whether the installed Psalm's stub types a group under
     * PREG_OFFSET_CAPTURE as list{''|null, -1}|list{string, int<0, max>},
     * the offset -1 kept for a group that did not match, as 7.29 and later
     * do: earlier releases give list{null|string, int<-1, max>}.
     */
    public static function splitsTheOffsetOfAGroupThatDidNotMatch(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.29');
    }

    /**
     * Whether the installed Psalm keeps, in the else of a &&, what the
     * right operand wrote, as 7.7 and later do: where the left operand let
     * it run and it returned false, the else holds its value. Psalm 7.6
     * and earlier keep there what the left operand left, with or without
     * the plugin.
     */
    public static function keepsInTheElseWhatTheRightOperandWrote(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.7');
    }

    /**
     * Whether the installed Psalm keeps, in the else of a ||, what the
     * right operand wrote, as 7.4 and later do: the right operand ran
     * where the else is reached, and the else holds its value. Psalm 7.3
     * and earlier keep there what the left operand left, with or without
     * the plugin.
     */
    public static function keepsInTheElseOfAnOrWhatTheRightOperandWrote(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.4');
    }

    /**
     * Whether the installed Psalm keeps, past a while or a for, a variable
     * first written in the loop's condition, as 7.23 and later do: earlier
     * releases hold it for undefined there, with or without the plugin.
     */
    public static function keepsPastALoopWhatItsConditionWrote(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.23');
    }

    /**
     * Whether the installed Psalm gives a variable a loop's condition
     * writes, past the loop, the type it has once written, as 7.48 and
     * later do (vimeo/psalm#17954): for $matches the type of the stub,
     * which nothing narrows where the call does not decide alone. Earlier
     * releases keep there what held at the end of the body.
     */
    public static function givesPastALoopTheTypeItsConditionWrote(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.48');
    }

    /**
     * Whether the installed Psalm reads, in the body of a while, what a
     * preg_match() call asserts where it is the loop's condition: 7.9 and
     * 7.10 read it as their own reading of the call, and 7.30 and later
     * from the call's assertions. Psalm 6, 7.0 to 7.8 and 7.11 to 7.29
     * leave the body with the type of the stub.
     */
    public static function readsWhatACallAssertsInTheConditionOfALoop(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.9 <7.11 || >=7.30');
    }

    /**
     * Whether the installed Psalm reads, in the body of a while, the []
     * a preg_match() call asserts where it is false and the loop's
     * condition is its negation: 7.9 to 7.28 read it, from their own
     * reading of the call and then from their cache of assertions, and
     * 7.30 and later from the call's assertions. Psalm 6, 7.0 to 7.8 and
     * 7.29 leave the body with the type of the stub.
     */
    public static function readsWhatANegatedCallAssertsInTheConditionOfALoop(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.9 <7.29 || >=7.30');
    }

    /**
     * Whether the installed Psalm gives the scope of a closure, for each
     * variable the closure takes by reference, what the variable held where
     * the closure returned or threw, as 7.35 and later do: earlier releases
     * read it where the body ends alone, past a return or a throw.
     */
    public static function readsWhereAClosureReturnsOrThrows(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.35');
    }

    /**
     * Whether the installed Psalm reports every issue during a taint run:
     * Psalm 6 keeps only the taints there (IssueBuffer::add()), so a type
     * check is never reported.
     */
    public static function reportsTypesInTaintRun(): bool
    {
        return InstalledVersions::satisfies(new VersionParser(), 'vimeo/psalm', '>=7.0');
    }

    /**
     * The entries of a shape, each written "key: type", the keys of a list
     * written out.
     */
    private static function keyed(string $shape): string
    {
        $entries = self::entries($shape);
        if (str_starts_with($shape, 'list{') && 1 !== preg_match('/\A\w+\??: /', $entries[0])) {
            $entries = array_map(static fn (int $key, string $entry): string => $key.': '.$entry, array_keys($entries), $entries);
        }

        return substr($shape, 0, (int) strpos($shape, '{') + 1).implode(', ', $entries).'}';
    }

    /**
     * The entries of the outer shape, as written.
     *
     * @return non-empty-list<string>
     */
    private static function entries(string $shape): array
    {
        $open = strpos($shape, '{');
        if (false === $open || !str_ends_with($shape, '}')) {
            throw new \LogicException(\sprintf('%s is no array shape.', $shape));
        }

        $entries = [];
        $entry = '';
        $depth = 0;
        $quote = null;
        $body = substr($shape, $open + 1, -1);
        for ($i = 0, $length = \strlen($body); $i < $length; $i++) {
            $character = $body[$i];
            if (null !== $quote) {
                if ('\\' === $character) {
                    $entry .= $character.($body[++$i] ?? '');

                    continue;
                }
                $quote = $character === $quote ? null : $quote;
            } elseif ('"' === $character || "'" === $character) {
                $quote = $character;
            } elseif (str_contains('{[<(', $character)) {
                $depth++;
            } elseif (str_contains('}]>)', $character)) {
                $depth--;
            } elseif (',' === $character && 0 === $depth) {
                $entries[] = trim($entry);
                $entry = '';

                continue;
            }
            $entry .= $character;
        }
        $entries[] = trim($entry);

        return $entries;
    }

    /**
     * @param list<string>                      $files
     * @param array<string, string>|null        $pluginOptions
     * @param array<string, string>             $attributes
     * @param 'cli'|'config'|'composer'|'tests' $phpVersionSource
     * @param list<string>                      $stubs
     *
     * @return list<IssueData>
     */
    private static function run(array $files, string $phpVersion, ?array $pluginOptions, array $attributes, bool $taint, string $baseDir, string $phpVersionSource, array $stubs): array
    {
        // Psalm reads the global $argv as the paths of a CLI run: PHPUnit's
        // arguments would become files to analyse, or a path it cannot find
        // would make it exit.
        $argv = $GLOBALS['argv'] ?? null;
        $GLOBALS['argv'] = [];

        try {
            return self::analyse($files, $phpVersion, $pluginOptions, $attributes, $taint, $baseDir, $phpVersionSource, $stubs);
        } catch (\RuntimeException $e) {
            // From Psalm 7.22 an exception the plugin throws while a file is
            // analysed reaches the caller inside a TaskCrashedException that
            // names the file; the tests assert the plugin's own.
            $previous = $e->getPrevious();
            if ('Psalm\Internal\Fork\TaskCrashedException' === $e::class && $previous instanceof ExceptionInterface) {
                throw $previous;
            }

            throw $e;
        } finally {
            $GLOBALS['argv'] = $argv;
        }
    }

    /**
     * @param list<string>                      $files
     * @param array<string, string>|null        $pluginOptions
     * @param array<string, string>             $attributes
     * @param 'cli'|'config'|'composer'|'tests' $phpVersionSource
     * @param list<string>                      $stubs
     *
     * @return list<IssueData>
     */
    private static function analyse(array $files, string $phpVersion, ?array $pluginOptions, array $attributes, bool $taint, string $baseDir, string $phpVersionSource, array $stubs): array
    {
        $config = Config::loadFromXML($baseDir, self::xml($files, $pluginOptions, $attributes, $stubs), $baseDir);
        $config->cache_directory = null;
        $config->setIncludeCollector(new IncludeCollector());

        $project = new ProjectAnalyzer($config, new Providers(new FileProvider()), new ReportOptions(), [], 1, 1, new VoidProgress());
        $project->setPhpVersion($phpVersion, $phpVersionSource);
        if ($taint) {
            $project->trackTaintedInputs();
        }

        IssueBuffer::clear();

        try {
            $project->checkPaths(array_map(static fn (string $file): string => $baseDir.'/'.$file, $files));
            $issues = [];
            foreach (IssueBuffer::getIssuesData() as $fileIssues) {
                array_push($issues, ...$fileIssues);
            }

            return $issues;
        } finally {
            IssueBuffer::clear();
        }
    }

    /**
     * @param list<string>               $files
     * @param array<string, string>|null $pluginOptions
     * @param array<string, string>      $attributes
     * @param list<string>               $stubs
     *
     * @return non-empty-string
     */
    private static function xml(array $files, ?array $pluginOptions, array $attributes, array $stubs): string
    {
        $attributes += [
            'errorLevel' => '1',
            'findUnusedCode' => 'false',
            'findUnusedBaselineEntry' => 'false',
        ];

        $xml = "<?xml version=\"1.0\"?>\n<psalm";
        foreach ($attributes as $name => $value) {
            $xml .= \sprintf(' %s="%s"', $name, htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES));
        }
        $xml .= ">\n    <projectFiles>\n";
        foreach ($files as $file) {
            $xml .= \sprintf("        <file name=\"%s\"/>\n", htmlspecialchars($file, \ENT_XML1 | \ENT_QUOTES));
        }
        $xml .= "    </projectFiles>\n";

        if ([] !== $stubs) {
            $xml .= "    <stubs>\n";
            foreach ($stubs as $stub) {
                $xml .= \sprintf("        <file name=\"%s\"/>\n", htmlspecialchars($stub, \ENT_XML1 | \ENT_QUOTES));
            }
            $xml .= "    </stubs>\n";
        }

        if (null !== $pluginOptions) {
            $xml .= \sprintf('    <plugins><pluginClass class="%s">', self::PLUGIN);
            foreach ($pluginOptions as $name => $value) {
                $xml .= \sprintf('<%1$s>%2$s</%1$s>', $name, htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES));
            }
            $xml .= "</pluginClass></plugins>\n";
        }

        return $xml.'</psalm>';
    }
}
