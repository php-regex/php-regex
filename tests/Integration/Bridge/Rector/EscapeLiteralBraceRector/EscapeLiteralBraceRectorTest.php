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

namespace PHPRegex\Tests\Integration\Bridge\Rector\EscapeLiteralBraceRector;

use PHPRegex\Tests\Support\PcreRule;
use PHPRegex\Tests\Support\ReplaySubjects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Rector\Testing\PHPUnit\AbstractRectorTestCase;

/**
 * Configured for PHP 8.2 (PCRE2 10.40): "{,3}" and "{ 2 }" are text there
 * and quantifiers from PCRE2 10.43 (PHP 8.4). The brace is escaped, which
 * reads as text in every release.
 */
final class EscapeLiteralBraceRectorTest extends AbstractRectorTestCase
{
    use PcreRule;

    #[Test]
    #[DataProvider('provideFixtures')]
    public function test_fixture_is_rewritten_or_left_alone(string $filePath): void
    {
        $this->requiresBundledPcre2Within(80200, 80700, __FUNCTION__);

        $this->doTestFile($filePath);
    }

    /**
     * The running PCRE2 reads "\{" as the text PCRE2 before 10.43 read
     * "{,3}" as.
     */
    #[Test]
    public function test_the_rewrite_matches_the_text_the_old_release_matched(): void
    {
        $this->assertSame(1, preg_match('/a\{,3}/', 'a{,3}'));
        $this->assertSame(0, preg_match('/a\{,3}/', 'aaa'));
        $this->assertSame(1, preg_match('/x\{ 2 }/', 'x{ 2 }'));
    }

    /**
     * @return iterable<string, array{filePath: string}>
     */
    public static function provideFixtures(): iterable
    {
        foreach (glob(__DIR__.'/Fixture/*.php.inc') ?: [] as $file) {
            yield basename($file, '.php.inc') => ['filePath' => $file];
        }
    }

    /**
     * A pattern after the whitespace PHP skips, or between brackets, is
     * rewritten as between slashes, the whitespace kept.
     *
     * Each side matches what its spelling between slashes matches: the
     * rewrite keeps the text PCRE2 before 10.43 read, where the running
     * engine reads a quantifier.
     */
    #[Test]
    #[DataProvider('provideDelimiters')]
    public function test_pattern_after_spaces_or_between_brackets_is_rewritten_as_between_slashes(string $filePath, string $slashed, string $slashedRewritten, string $subject): void
    {
        $this->requiresBundledPcre2Within(80200, 80700, __FUNCTION__);

        $this->doTestFile($filePath);

        [$before, $after] = explode("\n-----\n", (string) file_get_contents($filePath));
        [$pattern] = ReplaySubjects::literals($before);
        [$rewritten] = ReplaySubjects::literals($after);

        $this->assertSame(preg_match($slashed, $subject, $slashedMatch), preg_match($pattern, $subject, $match), $pattern);
        $this->assertSame($slashedMatch, $match, $pattern.' matches what '.$slashed.' matches.');
        $this->assertSame(preg_match($slashedRewritten, $subject, $slashedMatch), preg_match($rewritten, $subject, $rewrittenMatch), $rewritten);
        $this->assertSame($slashedMatch, $rewrittenMatch, $rewritten.' matches what '.$slashedRewritten.' matches.');
    }

    /**
     * @return iterable<string, array{filePath: string, slashed: string, slashedRewritten: string, subject: string}>
     */
    public static function provideDelimiters(): iterable
    {
        yield 'after spaces' => ['filePath' => __DIR__.'/FixtureDelimiters/after_spaces.php.inc', 'slashed' => '/a{,3}/', 'slashedRewritten' => '/a\{,3}/', 'subject' => 'a{,3}'];
        yield 'between brackets' => ['filePath' => __DIR__.'/FixtureDelimiters/between_brackets.php.inc', 'slashed' => '/a{,3}/', 'slashedRewritten' => '/a\{,3}/', 'subject' => 'a{,3}'];
    }

    public function provideConfigFilePath(): string
    {
        return __DIR__.'/config/php82.php';
    }
}
