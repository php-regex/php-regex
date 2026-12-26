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

namespace PHPRegex\Tests\Unit\Cache;

use PHPRegex\Parser\Cache\ArrayCache;
use PHPRegex\Parser\Cache\AstSerializer;
use PHPRegex\Parser\Cache\FilesystemCache;
use PHPRegex\Parser\Node\ClassSetOperationNode;
use PHPRegex\Parser\Node\ExtendedCharClassNode;
use PHPRegex\Parser\Node\LiteralNode;
use PHPRegex\Parser\Node\NodeInterface;
use PHPRegex\Parser\Node\QuantifierBounds;
use PHPRegex\Parser\Node\QuantifierNode;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Tests\Support\AstFingerprint;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AstSerializerTest extends TestCase
{
    use PcreGates;

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/regex-parser-ast-cache-'.uniqid('', true);
        SerializerProbe::$woken = false;
    }

    protected function tearDown(): void
    {
        (new FilesystemCache($this->cacheDir))->clear();
    }

    #[Test]
    #[DataProvider('providePatterns')]
    public function test_a_tree_survives_a_round_trip(string $pattern): void
    {
        $this->requiresPhpReading($pattern);

        $tree = Regex::create(['cache' => null])->parse($pattern);

        $data = AstSerializer::serialize($tree);
        $restored = AstSerializer::unserialize($data);

        $this->assertStringStartsNotWith('<?php', $data);
        $this->assertInstanceOf(RegexNode::class, $restored);
        $this->assertEquals($tree, $restored);
        $this->assertSame($data, AstSerializer::serialize($restored));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providePatterns(): iterable
    {
        yield 'a quantifier holding a comma' => ['/a{2,3}/'];
        yield 'a named group with flags' => ['/(?<year>\d{4})-\d{2}/u'];
        yield 'a class with an escaped range endpoint' => ['/[a\-z]]/'];
        yield 'a POSIX class and a trailing caret' => ['/[[:alpha:]^]/'];
        yield 'a branch reset and a backreference' => ['/(?|(a)|(b))\1/'];
        yield 'a define block with a comma and a subroutine' => ['/(?(DEFINE)(?<x>a,b))(?&x)/'];
        yield 'a unicode property and a multibyte literal' => ['/^\p{Lu}+é$/iu'];
        yield 'a keep' => ['/a\Kb/'];
        yield 'an inline flag and its cancellation' => ['/(?i)a(?-i)b/'];
        yield 'a quote and a NUL byte' => ["/'\0\"/"];
    }

    #[Test]
    public function test_the_cache_file_holds_serialized_data_that_restores_the_tree(): void
    {
        $pattern = '/(?<year>\d{4})-\d{2}/u';
        Regex::create(['cache' => new FilesystemCache($this->cacheDir)])->parse($pattern);

        $payload = (string) file_get_contents($this->onlyCacheFile());

        $this->assertSame(AstSerializer::serialize(Regex::create(['cache' => null])->parse($pattern)), $payload);

        $restored = AstSerializer::unserialize($payload);

        $this->assertInstanceOf(RegexNode::class, $restored);
        $this->assertSame('u', $restored->flags);
        $this->assertSame('(?<year>\d{4})-\d{2}', $restored->source);
    }

    #[Test]
    public function test_second_parse_reads_the_ast_back_from_disk(): void
    {
        $pattern = '/^a(b|c)+$/';

        $cache = new FilesystemCache($this->cacheDir);
        Regex::create(['cache' => $cache])->parse($pattern);

        $reader = new FilesystemCache($this->cacheDir);
        Regex::create(['cache' => $reader])->parse($pattern);

        $this->assertSame(['hits' => 1, 'misses' => 0], $reader->getStats());
    }

    /**
     * The bounds a quantifier carries are part of the tree: a cached tree
     * holding one is served, not dropped as a tree someone altered.
     */
    #[Test]
    public function test_a_cached_quantifier_comes_back_with_its_bounds(): void
    {
        $pattern = '/a{2,5}b+/';
        Regex::create(['cache' => new FilesystemCache($this->cacheDir)])->parse($pattern);

        $reader = new FilesystemCache($this->cacheDir);
        $tree = Regex::create(['cache' => $reader])->parse($pattern);

        $this->assertSame(['hits' => 1, 'misses' => 0], $reader->getStats());
        $this->assertContains(QuantifierBounds::class, AstSerializer::NODE_CLASSES);
        $children = $tree->pattern->getChildren();
        $this->assertCount(2, $children);
        [$range, $plus] = $children;
        $this->assertInstanceOf(QuantifierNode::class, $range);
        $this->assertInstanceOf(QuantifierNode::class, $plus);
        $this->assertInstanceOf(QuantifierBounds::class, $range->bounds);
        $this->assertSame([2, 5], [$range->bounds->min, $range->bounds->max]);
        $this->assertInstanceOf(QuantifierBounds::class, $plus->bounds);
        $this->assertSame([1, null], [$plus->bounds->min, $plus->bounds->max]);
    }

    #[Test]
    public function test_an_extended_class_is_read_back_from_a_decoded_payload(): void
    {
        $cache = new ArrayCache();
        $pattern = '/(?[ \\d - [3] ])/';
        Regex::create(['cache' => $cache, 'pcre_version' => '10.45'])->parse($pattern);

        $ast = Regex::create(['cache' => $cache, 'pcre_version' => '10.45'])->parse($pattern);

        $this->assertInstanceOf(ExtendedCharClassNode::class, $ast->pattern);
        $this->assertInstanceOf(ClassSetOperationNode::class, $ast->pattern->expression);
        $this->assertSame(['hits' => 1, 'misses' => 1], $cache->getStats());

        Regex::create(['cache' => new FilesystemCache($this->cacheDir), 'pcre_version' => '10.45'])->parse($pattern);
        $reader = new FilesystemCache($this->cacheDir);
        $fromDisk = Regex::create(['cache' => $reader, 'pcre_version' => '10.45'])->parse($pattern);

        $this->assertInstanceOf(ExtendedCharClassNode::class, $fromDisk->pattern);
        $this->assertSame(['hits' => 1, 'misses' => 0], $reader->getStats());
    }

    #[Test]
    public function test_a_payload_is_decoded_into_the_tree(): void
    {
        $cache = new FilesystemCache($this->cacheDir);
        Regex::create(['cache' => $cache, 'pcre_version' => '10.45'])->parse('/(?[ \\d - [3] ])/');

        $tree = AstSerializer::unserialize((string) file_get_contents($this->onlyCacheFile()));

        $this->assertInstanceOf(RegexNode::class, $tree);
        $this->assertInstanceOf(ExtendedCharClassNode::class, $tree->pattern);
    }

    #[Test]
    public function test_every_node_class_may_be_read_back(): void
    {
        foreach ((array) glob(\dirname(__DIR__, 3).'/src/Parser/Node/*.php') as $file) {
            $class = 'PHPRegex\\Parser\\Node\\'.basename((string) $file, '.php');
            if (class_exists($class) && is_subclass_of($class, NodeInterface::class)
                && !(new \ReflectionClass($class))->isAbstract()) {
                $this->assertContains($class, AstSerializer::NODE_CLASSES, $class);
            }
        }
    }

    /**
     * Only a tree comes back: whatever else the data holds, even a
     * well-formed value of an allowed class, reads as nothing.
     */
    #[Test]
    #[DataProvider('provideDataThatIsNotATree')]
    public function test_data_that_is_not_a_tree_is_rejected(string $data): void
    {
        $this->assertNull(AstSerializer::unserialize($data));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDataThatIsNotATree(): iterable
    {
        $tree = new RegexNode(new LiteralNode('a', 0, 1), '', '/', 0, 1);

        yield 'a serialized object that is not a node' => [serialize(new \ArrayObject([1]))];
        yield 'a serialized stdClass' => [serialize(new \stdClass())];
        yield 'a serialized array' => [serialize(['pattern' => 'a'])];
        yield 'a serialized array holding a tree' => [serialize([$tree])];
        yield 'a serialized node that is not a root' => [serialize(new LiteralNode('a', 0, 1))];
        yield 'a serialized string' => [serialize('a')];
        yield 'a serialized false' => [serialize(false)];
        yield 'a truncated tree' => [substr(serialize($tree), 0, 40)];
        yield 'garbage' => ['not serialized at all'];
        yield 'a PHP script' => ["<?php return unserialize('".serialize($tree)."');"];
        yield 'an empty string' => [''];
    }

    /**
     * A node swapped for a class outside the allowlist comes back as an
     * incomplete object no node property accepts: a miss, not an error.
     */
    #[Test]
    public function test_a_tree_holding_a_foreign_object_is_rejected(): void
    {
        $data = AstSerializer::serialize(Regex::create(['cache' => null])->parse('/a{2,3}/'));
        $planted = preg_replace('/O:\\d++:"PHPRegex\\\\Parser\\\\Node\\\\QuantifierNode"/', 'O:8:"stdClass"', $data, 1, $count);
        $this->assertSame(1, $count);

        $this->assertNull(AstSerializer::unserialize((string) $planted));
    }

    /**
     * Data that went wrong on disk or in a pool still reads as serialized
     * data more often than not: a node missing a property, a node of a list
     * swapped for another object, a letter changed. Each reads as nothing,
     * where it came back as a tree every call then failed on.
     */
    #[Test]
    #[DataProvider('provideCorruptions')]
    public function test_a_corrupt_tree_is_rejected(string $search, string $replace): void
    {
        $this->assertSame([1, 1, 0], [preg_match('/a|bc/', 'a'), preg_match('/a|bc/', 'bc'), preg_match('/a|bc/', 'b')]);

        $data = AstSerializer::serialize(Regex::create(['cache' => null])->parse('/a|bc/'));
        $corrupt = str_replace($search, $replace, $data, $count);
        $this->assertSame(1, $count);

        $this->assertNull(AstSerializer::unserialize($corrupt));
    }

    /**
     * @return iterable<string, array{search: string, replace: string}>
     */
    public static function provideCorruptions(): iterable
    {
        yield 'a node missing a property' => [
            'search' => 'O:32:"PHPRegex\Parser\Node\LiteralNode":4:{s:13:"startPosition";i:0;s:11:"endPosition";i:1;s:5:"value";s:1:"a";',
            'replace' => 'O:32:"PHPRegex\Parser\Node\LiteralNode":3:{s:13:"startPosition";i:0;s:11:"endPosition";i:1;',
        ];
        yield 'a node of a list swapped for another object' => [
            'search' => 'O:33:"PHPRegex\Parser\Node\SequenceNode"',
            'replace' => 'O:8:"stdClass"',
        ];
        yield 'a letter changed' => ['search' => 's:1:"b"', 'replace' => 's:1:"x"'];
        yield 'a position changed' => ['search' => 's:11:"endPosition";i:3;', 'replace' => 's:11:"endPosition";i:9;'];
    }

    /**
     * A cache file that went wrong is a miss: the pattern is read again,
     * every call answers as with no cache, and the file is written anew.
     */
    #[Test]
    public function test_a_corrupt_cache_file_is_read_as_a_miss(): void
    {
        $pattern = '/a|bc/';
        $this->assertSame([1, 1, 0], [preg_match($pattern, 'a'), preg_match($pattern, 'bc'), preg_match($pattern, 'b')]);

        Regex::create(['cache' => new FilesystemCache($this->cacheDir)])->parse($pattern);
        $file = $this->onlyCacheFile();
        $written = (string) file_get_contents($file);
        // A literal without its value: still serialized data.
        $corrupt = preg_replace('/LiteralNode":4:\{(s:13:"startPosition";i:\d++;s:11:"endPosition";i:\d++;)s:5:"value";s:1:"[a-z]";/', 'LiteralNode":3:{$1', $written, 1, $count);
        $this->assertSame(1, $count);
        file_put_contents($file, (string) $corrupt);

        $cold = Regex::create(['cache' => null]);
        $reader = new FilesystemCache($this->cacheDir);
        $regex = Regex::create(['cache' => $reader]);

        $this->assertSame(serialize($cold->validate($pattern)), serialize($regex->validate($pattern)));
        $this->assertSame($cold->explain($pattern), $regex->explain($pattern));
        $this->assertSame(['hits' => 0, 'misses' => 1], $reader->getStats());
        $this->assertSame($written, file_get_contents($file));
    }

    #[Test]
    public function test_a_serialized_object_of_another_class_is_never_built(): void
    {
        $this->assertNull(AstSerializer::unserialize(serialize(new SerializerProbe())));
        $this->assertFalse(SerializerProbe::$woken);
    }

    #[Test]
    public function test_a_tree_cached_by_another_ast_version_is_not_served(): void
    {
        $pattern = '/abc/';
        $regex = Regex::create(['cache' => new FilesystemCache($this->cacheDir)]);
        $seed = RegexParser::cacheSeed($pattern, $regex->target(), Regex::DEFAULT_MAX_NESTING_DEPTH);

        // A tree for another pattern, planted where an older version of the
        // code would have stored the tree for this one.
        $planted = Regex::create(['cache' => null])->parse('/planted/');
        $writer = new FilesystemCache($this->cacheDir);
        $writer->write($writer->generateKey(str_replace(Regex::CACHE_VERSION, 'ast-0.0.0-other', $seed)), $planted);

        $reader = new FilesystemCache($this->cacheDir);
        $ast = Regex::create(['cache' => $reader])->parse($pattern);

        $this->assertSame('abc', $ast->source);
        $this->assertSame(['hits' => 0, 'misses' => 1], $reader->getStats());
    }

    #[Test]
    public function test_the_cache_version_is_the_fingerprint_of_the_code_that_builds_a_tree(): void
    {
        $this->assertSame(
            Regex::CACHE_VERSION,
            AstFingerprint::compute(),
            'The code that builds the AST changed, so trees cached before it are no longer the ones this '
            .'code would build. Run "task cache-version" and commit src/Parser/RegexParser.php.',
        );
    }

    private function onlyCacheFile(): string
    {
        $files = [];
        foreach ((array) glob($this->cacheDir.'/*/*.cache') as $file) {
            $files[] = (string) $file;
        }

        if (1 !== \count($files)) {
            self::fail(\sprintf('Expected exactly one cache file, found %d.', \count($files)));
        }

        return $files[0];
    }
}

/**
 * An object whose rebuilding would be seen: unserialize() calls
 * __unserialize() only when it builds the object for real.
 */
final class SerializerProbe
{
    public static bool $woken = false;

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        self::$woken = true;
    }
}
