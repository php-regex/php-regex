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

namespace PHPRegex\Tests\Unit\Lint\Extraction;

use PHPRegex\Linter\Extraction\SourcePatterns;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SourcePatterns is the door the Linter package opens on the patterns of a
 * PHP source: public and narrow, so that the facade reads a source without
 * touching the package's internals. Each expected list below is the one
 * TokenBasedExtractionStrategy::extractSource() reads from the same source.
 */
final class SourcePatternsTest extends TestCase
{
    #[Test]
    public function test_the_door_is_a_public_final_class_with_one_static_reader(): void
    {
        $class = new \ReflectionClass(SourcePatterns::class);

        $this->assertStringNotContainsString('@internal', (string) $class->getDocComment(), 'The class is the public surface of its package: it promises something.');
        $this->assertTrue($class->isFinal());
        $read = $class->getMethod('read');

        $this->assertTrue($read->isPublic());
        $this->assertTrue($read->isStatic());
        $this->assertSame(1, $read->getNumberOfParameters());
        // Named arguments make the name public: the method reads a source.
        $this->assertSame('source', $read->getParameters()[0]->getName());
        $this->assertSame('string', (string) $read->getParameters()[0]->getType());
        $this->assertSame('array', (string) $read->getReturnType());
    }

    /**
     * @return iterable<string, array{source: string, expected: list<string>}>
     */
    public static function provideSources(): iterable
    {
        yield 'a file, its patterns with their delimiters and modifiers' => ['source' => '<?php preg_match("/^\\\\d+$/", $s); preg_replace("/b/i", "c", $y);', 'expected' => ['/^\d+$/', '/b/i']];
        yield 'a snippet without its opening tag' => ['source' => "preg_match('/^a-b+/', \$x);", 'expected' => ['/^a-b+/']];
        yield 'the order and the duplicates are kept' => ['source' => "<?php preg_replace(['/b/', '/a/', '/b/'], ['1', '2', '3'], \$s);", 'expected' => ['/b/', '/a/', '/b/']];
        yield 'an attribute without its import is not read' => ['source' => "<?php #[Assert\\Regex('/x/')]", 'expected' => []];
        yield 'an attribute with its import is read' => ['source' => "<?php use Symfony\\Component\\Validator\\Constraints as Assert;\n#[Assert\\Regex('/x/')]", 'expected' => ['/x/']];
        yield 'a bare literal is not a pattern' => ['source' => "<?php \$re = '/^a-b+/';", 'expected' => []];
        yield 'a text without PHP' => ['source' => '<p>hello</p>', 'expected' => []];
        yield 'an empty text' => ['source' => '', 'expected' => []];
        yield 'a tag that opens nothing: "<?php;" is HTML, so the text is a snippet' => ['source' => "<?php;preg_match('/a/', \$s);", 'expected' => ['/a/']];
        yield 'a variable of the top level of the file, read once another call came between its two: not read, the rule of the linter' => ['source' => "<?php \$date = '/^\d+\$/';\n\$email = '/^a\$/';\nif (!preg_match(\$date, \$a)) {\n}\nif (!preg_match(\$email, \$b)) {\n}\n", 'expected' => ['/^\d+$/']];
        yield 'the same two variables inside a function: both are read' => ['source' => "<?php function f(\$a, \$b) {\n    \$date = '/^\d+\$/';\n    \$email = '/^a\$/';\n    if (!preg_match(\$date, \$a)) {\n    }\n    if (!preg_match(\$email, \$b)) {\n    }\n}\n", 'expected' => ['/^\d+$/', '/^a$/']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideSources')]
    public function test_a_source_is_read_as_the_extraction_layer_reads_it(string $source, array $expected): void
    {
        $this->assertSame($expected, SourcePatterns::read($source));
    }

    /**
     * Whether `<?` opens PHP is short_open_tag's to say. Off, the setting of
     * php.ini-development and -production, a `<?` inside a pattern is text,
     * and the snippet is read with `<?php` assumed. On, the default of a PHP
     * without a php.ini (the Docker images, the PHP of the playground's
     * page), it is a tag, as PHP itself would read the file: the code
     * stands after it, and holds no pattern. Each setting is asked of a PHP
     * of its own, the tokenizer first.
     */
    #[Test]
    public function test_a_short_tag_inside_a_pattern_is_read_as_short_open_tag_reads_it(): void
    {
        $code = \sprintf(
            'require %s; echo json_encode([\T_OPEN_TAG === (token_get_all("<?/")[0][0] ?? null), %s::read(%s)]);',
            \var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true),
            SourcePatterns::class,
            \var_export("preg_match('/^<?/', \$x);", true),
        );

        [, $off] = self::inPhp(['-d', 'short_open_tag=0'], $code);
        $this->assertSame('[false,["\/^<?\/"]]', $off, 'Off: the <? is text, and the snippet gets the tag.');

        [, $on] = self::inPhp(['-d', 'short_open_tag=1'], $code);
        $this->assertSame('[true,[]]', $on, 'On: the <? is the tag, and what follows holds no pattern.');
    }

    /**
     * The source opens PHP where it opens it: what stands before the tag is
     * HTML, and the short echo tag is a tag.
     *
     * @return iterable<string, array{source: string, expected: list<string>}>
     */
    public static function provideSourcesThatOpenPhpLater(): iterable
    {
        yield 'HTML before the tag' => ['source' => "<p>preg_match('/a/', \$s)</p><?php preg_match('/b/', \$s);", 'expected' => ['/b/']];
        yield 'the short echo tag' => ['source' => "<p>preg_match('/a/', \$s)</p><?= preg_match('/b/', \$s) ?>", 'expected' => ['/b/']];
        yield 'text before the tag' => ['source' => "hello <?php preg_match('/c/', \$s);", 'expected' => ['/c/']];
        yield 'a <? that opens nothing, then the tag' => ['source' => "<p>preg_match('/a/', \$s)</p><?<?php preg_match('/b/', \$s);", 'expected' => ['/b/']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideSourcesThatOpenPhpLater')]
    public function test_a_source_that_opens_php_is_read_as_it_stands(string $source, array $expected): void
    {
        $this->assertSame($expected, SourcePatterns::read($source));
    }

    #[Test]
    public function test_the_facade_hands_back_what_the_door_reads(): void
    {
        foreach ([...self::provideSources(), ...self::provideSourcesThatOpenPhpLater()] as $source) {
            $this->assertSame(SourcePatterns::read($source['source']), Regex::create()->patternsIn($source['source']), $source['source']);
        }
    }

    /**
     * A source too large for memory_limit is refused by the extraction's
     * budget, never read: read() answers no pattern. The opening tag the
     * door adds to a snippet is not added first, as a copy of the whole
     * source: a fatal error cannot be caught, and it would take the worker
     * down with every result of its run. Asked in a PHP of its own, under a
     * memory_limit the source alone nearly fills: 20 MB under 32M, where
     * the copy is the second 20 MB.
     */
    #[Test]
    public function test_a_source_too_large_for_memory_is_refused_not_fatal(): void
    {
        [$exit, $out, $err] = self::readsUnder('32M', 'str_repeat("x", 20 * 1024 * 1024)');

        $this->assertSame(0, $exit, 'No fatal error: '.$err);
        $this->assertSame('', $err);
        $this->assertSame('[]', $out, 'A source the budget refuses reads as no pattern.');
    }

    /**
     * A source the budget refuses is one the tag would have fit: the refusal
     * is the extraction's, told by its budget, not a size of the door's own.
     */
    #[Test]
    public function test_a_source_the_memory_budget_refuses_reads_as_no_pattern(): void
    {
        [$exit, $out] = self::readsUnder('16M', 'str_repeat("x", 1024 * 1024)');

        $this->assertSame(0, $exit);
        $this->assertSame('[]', $out);
    }

    /**
     * A source whose brackets nest more than a thousand deep is not read,
     * whatever memory_limit is.
     */
    #[Test]
    public function test_a_source_whose_brackets_nest_too_deep_reads_as_no_pattern(): void
    {
        $this->assertSame(1, preg_match('/a/', 'a'));

        foreach ([1000 => ['/a/'], 1001 => []] as $levels => $expected) {
            $source = "preg_match('/a/', 'a'); \$x = ".str_repeat('[', $levels).str_repeat(']', $levels).';';

            $this->assertSame($expected, SourcePatterns::read($source), $levels.' deep');
        }
    }

    /**
     * The budget of the extraction judges a source by its size — 60 bytes of
     * memory a byte —, and the tokenizer builds an array per token: a dense
     * source that budget lets through exhausts memory_limit, a fatal error
     * no caller catches (measured on PHP 8.4: 500 KB of " a" under 128M,
     * 266 bytes of memory a byte). The door asks first for what the
     * tokenizer will build, and answers no pattern where memory_limit does
     * not afford it; the same source is read where it does.
     */
    #[Test]
    public function test_a_dense_source_the_tokenizer_could_not_afford_is_refused_not_fatal(): void
    {
        $dense = '"<?php ".str_repeat(" a", 250000)." preg_match(\'/a/\', \$s);"';

        [$exit, $out, $err] = self::readsUnder('128M', $dense);
        $this->assertSame(0, $exit, 'No fatal error: '.$err);
        $this->assertSame('[]', $out, 'Not read where memory_limit does not afford its tokens.');

        [$exit, $out] = self::readsUnder('2G', $dense);
        $this->assertSame(0, $exit);
        $this->assertSame('["\/a\/"]', $out, 'And read where it does.');
    }

    /**
     * The count of the tokens refuses a dense source in the process that
     * reads it: under a memory_limit that leaves room for the bytes of the
     * source, the extraction's own budget, and not for 600 bytes a token,
     * no pattern is read. The tokens chosen cost the engine and the
     * extraction 144 bytes each (measured), under half the room left, so a
     * reading that went on would read the pattern, never take the process
     * down. Where memory_limit affords the tokens, the same source is read.
     */
    #[Test]
    public function test_a_source_too_dense_for_its_tokens_is_refused_in_the_process_that_reads_it(): void
    {
        $source = '<?php '.str_repeat('f(1);', 20000)." preg_match('/a/', \$s);";
        $this->assertGreaterThanOrEqual(100000, \count(token_get_all($source)), 'The engine reads a hundred thousand tokens at least.');

        $limit = (string) ini_get('memory_limit');
        // 300 bytes a token: the bytes of the source fit (60 a byte), the count of its tokens does not.
        ini_set('memory_limit', (string) (memory_get_usage(true) + 100000 * 300));

        try {
            $refused = SourcePatterns::read($source);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertSame([], $refused, 'Too dense for memory_limit: no pattern.');
        $this->assertSame(['/a/'], SourcePatterns::read($source), 'Read where memory_limit affords it.');
    }

    /**
     * The tokens are counted by a regex of the library's own, which runs
     * under PHP's default limits whatever the caller set: under a
     * backtrack limit of 1 the count gave up at once, read no token, and
     * let through the dense source the budget refuses.
     */
    #[Test]
    public function test_the_tokens_are_counted_whatever_backtrack_limit_the_caller_set(): void
    {
        // The engine first: under that limit the scan of the tokens gives up before the first.
        $scan = \sprintf('$n = 0; $r = preg_replace_callback(%s, static function (array $m) use (&$n): string { ++$n; return $m[0]; }, " a a"); echo json_encode([null === $r, $n, preg_last_error_msg()]);', \var_export('/\w+|\s+|[^\w\s]/', true));
        [, $engine] = self::inPhp(['-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1'], $scan);
        $this->assertSame('[true,0,"Backtrack limit exhausted"]', $engine);

        [$exit, $out, $err] = self::readsUnder('128M', '"<?php ".str_repeat(" a", 250000)." preg_match(\'/a/\', \$s);"', ['pcre.jit=0', 'pcre.backtrack_limit=1']);
        $this->assertSame(0, $exit, 'No fatal error: '.$err);
        $this->assertSame('[]', $out, 'The dense source is refused under the caller\'s limit too.');
    }

    /**
     * read() on a source, in a PHP of its own under the given memory_limit
     * and settings.
     *
     * @param string       $source a PHP expression: the source
     * @param list<string> $ini    extra settings, as "name=value"
     *
     * @return array{int, string, string} the exit code, the standard output, the standard error
     */
    private static function readsUnder(string $memory, string $source, array $ini = []): array
    {
        $code = \sprintf(
            'require %s; echo json_encode(%s::read(%s));',
            \var_export(\dirname(__DIR__, 4).'/vendor/autoload.php', true),
            SourcePatterns::class,
            $source,
        );
        $settings = ['-d', 'memory_limit='.$memory];
        foreach ($ini as $setting) {
            $settings[] = '-d';
            $settings[] = $setting;
        }

        return self::inPhp($settings, $code);
    }

    /**
     * PHP code in a PHP of its own, under the given settings.
     *
     * @param list<string> $settings the arguments before -r: "-d", "name=value", …
     *
     * @return array{int, string, string} the exit code, the standard output, the standard error
     */
    private static function inPhp(array $settings, string $code): array
    {
        $process = \proc_open([\PHP_BINARY, ...$settings, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        $exit = \proc_close($process);

        return [$exit, $out, $err];
    }
}
