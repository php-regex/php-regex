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

namespace PHPRegex\Tests\Unit\Toolkit;

use PHPRegex\Parser\Analysis\CaptureShape;
use PHPRegex\Parser\Node\RegexNode;
use PHPRegex\Parser\RegexParser;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One way to do each thing on the facade: create() builds it, parse() parses,
 * parseTolerant() parses tolerantly, and the cache seed stays the parser's.
 */
final class FacadeSurfaceTest extends TestCase
{
    #[Test]
    public function test_create_is_the_only_constructor(): void
    {
        $this->assertFalse((new \ReflectionClass(Regex::class))->hasMethod('new'));
    }

    #[Test]
    public function test_parse_takes_only_the_pattern(): void
    {
        $parse = new \ReflectionMethod(Regex::class, 'parse');

        $this->assertSame(1, $parse->getNumberOfParameters());
        $this->assertSame(RegexNode::class, (string) $parse->getReturnType());
    }

    #[Test]
    public function test_capture_shape_takes_only_the_pattern(): void
    {
        $captureShape = new \ReflectionMethod(Regex::class, 'captureShape');

        $this->assertTrue($captureShape->isPublic());
        $this->assertFalse($captureShape->isStatic());
        $this->assertSame(1, $captureShape->getNumberOfParameters());
        $this->assertSame('string', (string) $captureShape->getParameters()[0]->getType());
        // Named arguments make the name public: the facade calls a pattern $regex everywhere.
        $this->assertSame('regex', $captureShape->getParameters()[0]->getName());
        $this->assertSame(CaptureShape::class, (string) $captureShape->getReturnType());
    }

    #[Test]
    public function test_patterns_in_takes_only_the_source_and_is_public(): void
    {
        $patternsIn = new \ReflectionMethod(Regex::class, 'patternsIn');

        $this->assertTrue($patternsIn->isPublic());
        $this->assertFalse($patternsIn->isStatic());
        $this->assertSame(1, $patternsIn->getNumberOfParameters());
        $this->assertSame('string', (string) $patternsIn->getParameters()[0]->getType());
        // Named arguments make the name public: the facade calls what is read a PHP source.
        $this->assertSame('source', $patternsIn->getParameters()[0]->getName());
        $this->assertSame('array', (string) $patternsIn->getReturnType());
    }

    /**
     * The cache is read by a noun, as target() and parser() are: cache()
     * and cacheStats(), on the facade and on the parser alike.
     *
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('provideCacheReaders')]
    public function test_the_cache_is_read_by_a_noun(string $class): void
    {
        $reflection = new \ReflectionClass($class);

        $this->assertTrue($reflection->hasMethod('cache'), $class.'::cache()');
        $this->assertTrue($reflection->hasMethod('cacheStats'), $class.'::cacheStats()');
        $this->assertFalse($reflection->hasMethod('getCache'), $class.'::getCache()');
        $this->assertFalse($reflection->hasMethod('getCacheStats'), $class.'::getCacheStats()');
    }

    /**
     * @return iterable<string, array{class: class-string}>
     */
    public static function provideCacheReaders(): iterable
    {
        yield 'the facade' => ['class' => Regex::class];
        yield 'the parser' => ['class' => RegexParser::class];
    }

    #[Test]
    public function test_the_cache_seed_is_internal_to_the_parser(): void
    {
        $this->assertFalse((new \ReflectionClass(Regex::class))->hasMethod('cacheSeed'));
        $this->assertStringContainsString('@internal', (string) (new \ReflectionMethod(RegexParser::class, 'cacheSeed'))->getDocComment());
    }
}
