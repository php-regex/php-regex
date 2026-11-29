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
        yield 'a <? inside a pattern that opens nothing' => ['source' => "preg_match('/^<?/', \$x);", 'expected' => ['/^<?/']];
        yield 'a tag that opens nothing: "<?php;" is HTML, so the text is a snippet' => ['source' => "<?php;preg_match('/a/', \$s);", 'expected' => ['/a/']];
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
}
