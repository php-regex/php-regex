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

namespace PHPRegex\Tests\Integration\Lint;

use PHPRegex\LanguageServer\Document\DocumentManager;
use PHPRegex\LanguageServer\Document\RegexFinder;
use PHPRegex\LanguageServer\Handler\CodeActionHandler;
use PHPRegex\LanguageServer\Protocol\Message;
use PHPRegex\LanguageServer\Protocol\Transport;
use PHPRegex\Linter\AnalysisService;
use PHPRegex\Linter\Config\JudgedRange;
use PHPRegex\Linter\PatternOccurrence;
use PHPRegex\Parser\Cache\CacheInterface;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\JitReadings;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rewrite runs on every PHP the project allows: one proven for the lowest
 * version alone is not offered. Under "u", "\w" holds the marks from PCRE2
 * 10.43 on, and PHP 8.4 bundles 10.44: PHP 8.2 reads "[\p{L}\p{N}\p{Pc}\w]"
 * as it does without the "\w", PHP 8.4 does not.
 */
final class RewritesOverARangeTest extends TestCase
{
    use JitReadings;

    private const WORDS = '/^[\p{L}\p{N}\p{Pc}\w]+$/u';

    private const WITHOUT_WORDS = '/^[\p{L}\p{N}\p{Pc}]+$/u';

    private const DECOMPOSED = "cafe\u{301}";

    /**
     * Each with its shorter spelling, what both find in some subjects, and
     * whether each finds the decomposed text where "\w" holds the marks.
     *
     * @return iterable<string, array{releases: non-empty-list<string>, pattern: string, rewrite: string, subjects: non-empty-array<string, int>, marks: array{bool, bool}, isOffered: bool}>
     */
    public static function provideRanges(): iterable
    {
        yield 'the lowest version alone' => ['releases' => ['10.40'], 'pattern' => self::WORDS, 'rewrite' => self::WITHOUT_WORDS, 'subjects' => ['caf1' => 1, '-' => 0], 'marks' => [true, false], 'isOffered' => true];
        yield 'a later one that reads the marks' => ['releases' => ['10.40', '10.44'], 'pattern' => self::WORDS, 'rewrite' => self::WITHOUT_WORDS, 'subjects' => ['caf1' => 1, '-' => 0], 'marks' => [true, false], 'isOffered' => false];
        yield 'one of them, not the last asked' => ['releases' => ['10.40', '10.44', '10.42'], 'pattern' => self::WORDS, 'rewrite' => self::WITHOUT_WORDS, 'subjects' => ['caf1' => 1, '-' => 0], 'marks' => [true, false], 'isOffered' => false];
        yield 'later ones that read the class alike' => ['releases' => ['10.40', '10.42'], 'pattern' => self::WORDS, 'rewrite' => self::WITHOUT_WORDS, 'subjects' => ['caf1' => 1, '-' => 0], 'marks' => [true, false], 'isOffered' => true];
        yield 'a rewrite every version proves' => ['releases' => ['10.40', '10.44', '10.50'], 'pattern' => '/^(?:a|b)+x$/u', 'rewrite' => '/^[ab]+x$/u', 'subjects' => ['abax' => 1, 'acx' => 0], 'marks' => [false, false], 'isOffered' => true];
        yield 'a flag nothing reads beside it' => ['releases' => ['10.40', '10.44'], 'pattern' => '/(?:1|2)+x/s', 'rewrite' => '/[12]+x/', 'subjects' => ['12x' => 1, '13x' => 0], 'marks' => [false, false], 'isOffered' => true];
    }

    /**
     * @param non-empty-list<string>       $releases
     * @param non-empty-array<string, int> $subjects
     * @param array{bool, bool}            $marks
     */
    #[Test]
    #[DataProvider('provideRanges')]
    public function test_lint_suggests_a_rewrite_every_version_of_the_range_proves(array $releases, string $pattern, string $rewrite, array $subjects, array $marks, bool $isOffered): void
    {
        $this->assertTheEngineReadsTheRewriteAsTheReleaseDoes($pattern, $rewrite, $subjects, $marks);

        [$floor, $later] = self::parsers($releases);
        $suggested = (new AnalysisService($floor, range: $later))->suggestOptimizations([PatternOccurrence::found($pattern, 'a.php', 1)], -10);

        $this->assertSame($isOffered ? [$rewrite] : [], array_map(static fn (array $entry): string => $entry['optimization']->optimized, $suggested));
    }

    /**
     * @param non-empty-list<string>       $releases
     * @param non-empty-array<string, int> $subjects
     * @param array{bool, bool}            $marks
     */
    #[Test]
    #[DataProvider('provideRanges')]
    public function test_the_editor_offers_a_rewrite_every_version_of_the_range_proves(array $releases, string $pattern, string $rewrite, array $subjects, array $marks, bool $isOffered): void
    {
        $this->assertTheEngineReadsTheRewriteAsTheReleaseDoes($pattern, $rewrite, $subjects, $marks);

        $this->assertSame($isOffered ? [var_export($rewrite, true)] : [], self::rewritesOffered($releases, "<?php\npreg_match('".$pattern."', \$s);\n"));
    }

    /**
     * A pattern in code some versions alone run, what is written around it
     * and what the versions that run it are offered.
     *
     * @return iterable<string, array{before: string, after: string, pattern: string, rewrite: string, subjects: non-empty-array<string, int>, marks: array{bool, bool}, isOffered: bool}>
     */
    public static function provideVersionsKept(): iterable
    {
        $words = ['pattern' => self::WORDS, 'rewrite' => self::WITHOUT_WORDS, 'subjects' => ['caf1' => 1, '-' => 0], 'marks' => [true, false]];
        $branches = ['pattern' => '/^(?:a|b)+x$/u', 'rewrite' => '/^[ab]+x$/u', 'subjects' => ['abax' => 1, 'acx' => 0], 'marks' => [false, false]];
        yield 'no guard' => ['before' => '', 'after' => '', ...$words, 'isOffered' => false];
        yield 'a guard that keeps the lowest version' => ['before' => 'if (PHP_VERSION_ID < 80400) ', 'after' => '', ...$words, 'isOffered' => true];
        yield 'a marker that keeps it' => ['before' => '', 'after' => ' // @regex-target php<8.4', ...$words, 'isOffered' => true];
        yield 'a guard that keeps the later version' => ['before' => 'if (PHP_VERSION_ID >= 80400) ', 'after' => '', ...$words, 'rewrite' => '/^\w+$/u', 'marks' => [true, true], 'isOffered' => true];
        yield 'a marker that keeps it, for a rewrite it proves' => ['before' => '', 'after' => ' // @regex-target php>=8.4', ...$words, 'rewrite' => '/^\w+$/u', 'marks' => [true, true], 'isOffered' => true];
        yield 'a marker inside a guard, that keep none together' => ['before' => 'if (PHP_VERSION_ID < 80400) ', 'after' => ' // @regex-target php>=8.4', ...$branches, 'isOffered' => false];
    }

    /**
     * @param non-empty-array<string, int> $subjects
     * @param array{bool, bool}            $marks
     */
    #[Test]
    #[DataProvider('provideVersionsKept')]
    public function test_the_editor_judges_a_rewrite_for_the_versions_that_run_the_pattern(string $before, string $after, string $pattern, string $rewrite, array $subjects, array $marks, bool $isOffered): void
    {
        $this->assertTheEngineReadsTheRewriteAsTheReleaseDoes($pattern, $rewrite, $subjects, $marks);

        $offered = self::rewritesOffered(['10.40', '10.44'], "<?php\n".$before."preg_match('".$pattern."', \$s);".$after."\n", \strlen($before));

        $this->assertSame($isOffered ? [var_export($rewrite, true)] : [], $offered);
    }

    /**
     * A rewrite that saves less than asked is not suggested, whatever the
     * later versions say of it: they are not asked.
     */
    #[Test]
    public function test_a_rewrite_that_saves_too_little_is_asked_of_no_later_version(): void
    {
        $this->assertSame([1, 0], [preg_match('/aaaa-/', 'aaaa-'), preg_match('/aaaa-/', 'aaa-')]);
        $this->assertSame([1, 0], [preg_match('/a{4}-/', 'aaaa-'), preg_match('/a{4}-/', 'aaa-')]);

        foreach ([1 => [], 0 => ['/a{4}-/']] as $minSavings => $expected) {
            $cache = new class implements CacheInterface {
                public int $asked = 0;

                public function generateKey(string $seed): string
                {
                    $this->asked++;

                    return hash('xxh128', $seed);
                }

                public function write(string $key, RegexNode $ast): void {}

                public function load(string $key): ?RegexNode
                {
                    return null;
                }
            };
            [$floor] = self::parsers(['10.40']);
            $later = RegexParser::create(['cache' => $cache, 'php_version' => self::targets()['10.44'], 'pcre_version' => '10.44']);
            $suggested = (new AnalysisService($floor, range: [$later]))->suggestOptimizations([PatternOccurrence::found('/aaaa-/', 'a.php', 1)], $minSavings);

            $this->assertSame($expected, array_map(static fn (array $entry): string => $entry['optimization']->optimized, $suggested));
            $this->assertSame([] !== $expected, $cache->asked > 0, 'Whether the later version read a pattern.');
        }
    }

    /**
     * @param array<string, int> $subjects
     * @param array{bool, bool}  $marks    whether the pattern, then the rewrite, finds the decomposed text from PCRE2 10.43 on
     */
    private function assertTheEngineReadsTheRewriteAsTheReleaseDoes(string $pattern, string $rewrite, array $subjects, array $marks): void
    {
        foreach ($subjects as $subject => $found) {
            $this->assertSame([$found, $found], [preg_match($pattern, $subject), preg_match($rewrite, $subject)], 'Oracle: '.$subject);
        }

        $holdsMarks = PcreTarget::runtime()->supports(PcreFeature::UcpWordTakesMarksAndConnectors);
        $this->assertSame([$holdsMarks && $marks[0] ? 1 : 0, $holdsMarks && $marks[1] ? 1 : 0], [preg_match($pattern, self::DECOMPOSED), preg_match($rewrite, self::DECOMPOSED)], 'Oracle: "\w" holds the marks from PCRE2 10.43 on.');
    }

    /**
     * What the editor offers to write in place of the pattern of the second
     * line of a document, for a project the releases run.
     *
     * @param non-empty-list<string> $releases
     * @param int                    $at       the bytes of that line before the call
     *
     * @return list<string>
     */
    private static function rewritesOffered(array $releases, string $document, int $at = 0): array
    {
        [$floor, $later] = self::parsers($releases);
        $range = new JudgedRange(array_map(static fn (RegexParser $parser): PcreTarget => $parser->target(), [$floor, ...$later]), [[80200, null]], null, $floor);
        $regex = Regex::create(['cache' => null, 'php_version' => $floor->target()->phpVersionId, 'pcre_version' => $releases[0]]);
        $documents = new DocumentManager(new RegexFinder());
        $documents->open('file:///a.php', $document);

        $answers = self::answers(static function (Transport $transport) use ($documents, $regex, $range, $at): void {
            $place = ['line' => 1, 'character' => $at + 14];
            (new CodeActionHandler($transport, $documents, $regex, judged: $range))->handle(new Message(jsonrpc: '2.0', method: 'textDocument/codeAction', id: 1, params: ['textDocument' => ['uri' => 'file:///a.php'], 'range' => ['start' => $place, 'end' => $place], 'context' => ['diagnostics' => []]]));
        });

        self::assertIsArray($answers[0]['result'] ?? null);

        return self::textsWrittenBy('Apply regex optimization', $answers[0]['result']);
    }

    /**
     * What each edit of the actions of that title writes.
     *
     * @param array<array-key, mixed> $actions
     *
     * @return list<string>
     */
    private static function textsWrittenBy(string $title, array $actions): array
    {
        $texts = [];
        foreach ($actions as $action) {
            self::assertIsArray($action);
            if ($title !== ($action['title'] ?? null)) {
                continue;
            }

            self::assertIsArray($action['edit'] ?? null);
            self::assertIsArray($action['edit']['changes'] ?? null);
            self::assertIsArray($action['edit']['changes']['file:///a.php'] ?? null);
            foreach ($action['edit']['changes']['file:///a.php'] as $edit) {
                self::assertIsArray($edit);
                self::assertIsString($edit['newText'] ?? null);
                $texts[] = $edit['newText'];
            }
        }

        return $texts;
    }

    /**
     * The parser of the first release, and one for each after it.
     *
     * @param non-empty-list<string> $releases
     *
     * @return array{RegexParser, list<RegexParser>}
     */
    private static function parsers(array $releases): array
    {
        $parsers = array_map(static fn (string $release): RegexParser => RegexParser::create(['cache' => null, 'php_version' => self::targets()[$release], 'pcre_version' => $release]), $releases);

        return [$parsers[0], \array_slice($parsers, 1)];
    }

    /**
     * The messages the work writes to the editor.
     *
     * @param \Closure(Transport): void $work
     *
     * @return list<array<array-key, mixed>>
     */
    private static function answers(\Closure $work): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $work(new Transport($stream));
        rewind($stream);

        $messages = [];
        foreach (\array_slice(preg_split('/Content-Length: \d+\r\n\r\n/', (string) stream_get_contents($stream)) ?: [], 1) as $body) {
            $message = json_decode($body, true);
            self::assertIsArray($message);
            $messages[] = $message;
        }

        return $messages;
    }
}
