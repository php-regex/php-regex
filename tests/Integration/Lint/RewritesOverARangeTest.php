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
 * 10.43 on, the PCRE2 PHP 8.4 bundles: PHP 8.2 reads "[\p{L}\p{N}\p{Pc}\w]"
 * without its "\w", PHP 8.4 does not.
 */
final class RewritesOverARangeTest extends TestCase
{
    use JitReadings;

    private const WORDS = '/^[\p{L}\p{N}\p{Pc}\w]+$/u';

    private const DECOMPOSED = "cafe\u{301}";

    /**
     * @return iterable<string, array{releases: non-empty-list<string>, pattern: string, offered: string|null}>
     */
    public static function provideRanges(): iterable
    {
        yield 'the lowest version alone' => ['releases' => ['10.40'], 'pattern' => self::WORDS, 'offered' => '/^[\p{L}\p{N}\p{Pc}]+$/u'];
        yield 'a later one that reads the marks' => ['releases' => ['10.40', '10.44'], 'pattern' => self::WORDS, 'offered' => null];
        yield 'one of them, not the last asked' => ['releases' => ['10.40', '10.44', '10.42'], 'pattern' => self::WORDS, 'offered' => null];
        yield 'later ones that read the class alike' => ['releases' => ['10.40', '10.42'], 'pattern' => self::WORDS, 'offered' => '/^[\p{L}\p{N}\p{Pc}]+$/u'];
        yield 'a rewrite every version proves' => ['releases' => ['10.40', '10.44', '10.50'], 'pattern' => '/^(?:a|b)+x$/u', 'offered' => '/^[ab]+x$/u'];
        yield 'a flag nothing reads beside it' => ['releases' => ['10.40', '10.44'], 'pattern' => '/(?:1|2)+x/s', 'offered' => '/[12]+x/'];
    }

    /**
     * @param non-empty-list<string> $releases
     */
    #[Test]
    #[DataProvider('provideRanges')]
    public function test_lint_suggests_a_rewrite_every_version_of_the_range_proves(array $releases, string $pattern, ?string $offered): void
    {
        $this->assertTheEngineReadsTheRewriteAsTheReleaseDoes();

        [$floor, $later] = self::parsers($releases);
        $suggested = (new AnalysisService($floor, range: $later))->suggestOptimizations([PatternOccurrence::found($pattern, 'a.php', 1)], -10);

        $this->assertSame(null === $offered ? [] : [$offered], array_map(static fn (array $entry): string => $entry['optimization']->optimized, $suggested));
    }

    /**
     * @param non-empty-list<string> $releases
     */
    #[Test]
    #[DataProvider('provideRanges')]
    public function test_the_editor_offers_a_rewrite_every_version_of_the_range_proves(array $releases, string $pattern, ?string $offered): void
    {
        $this->assertTheEngineReadsTheRewriteAsTheReleaseDoes();

        [$floor, $later] = self::parsers($releases);
        $range = new JudgedRange(array_map(static fn (RegexParser $parser): PcreTarget => $parser->target(), [$floor, ...$later]), [[80200, null]], null, $floor);
        $regex = Regex::create(['cache' => null, 'php_version' => $floor->target()->phpVersionId, 'pcre_version' => $releases[0]]);
        $documents = new DocumentManager(new RegexFinder());
        $documents->open('file:///a.php', "<?php\npreg_match('".$pattern."', \$s);\n");

        $answers = self::answers(static function (Transport $transport) use ($documents, $regex, $range): void {
            $at = ['line' => 1, 'character' => 14];
            (new CodeActionHandler($transport, $documents, $regex, judged: $range))->handle(new Message(jsonrpc: '2.0', method: 'textDocument/codeAction', id: 1, params: ['textDocument' => ['uri' => 'file:///a.php'], 'range' => ['start' => $at, 'end' => $at], 'context' => ['diagnostics' => []]]));
        });

        $this->assertIsArray($answers[0]['result'] ?? null);
        $this->assertSame(null !== $offered, \in_array('Apply regex optimization', array_column($answers[0]['result'], 'title'), true));
    }

    private function assertTheEngineReadsTheRewriteAsTheReleaseDoes(): void
    {
        $this->assertSame(PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0, preg_match(self::WORDS, self::DECOMPOSED), 'Oracle: "\w" holds the marks from PCRE2 10.43 on.');
        $this->assertSame(0, preg_match('/^[\p{L}\p{N}\p{Pc}]+$/u', self::DECOMPOSED), 'Oracle: the three properties hold none.');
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
