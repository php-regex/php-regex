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

namespace PHPRegex\Tests\Integration\Bridge\Rector\PossessiveRepeatOnceRector;

use PHPRegex\Tests\Support\ReplaySubjects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Rector\Testing\PHPUnit\AbstractRectorTestCase;

/**
 * A possessive "{1}+" on a group: PCRE2 10.33 and earlier ignore it, as
 * they ignore "{1}", and 10.34 makes the group atomic. Fixtures in
 * Fixture/, for a project on the PHP of config/php74.php.
 */
final class PossessiveRepeatOnceRectorTest extends AbstractRectorTestCase
{
    #[Test]
    #[DataProvider('provideFixtures')]
    public function test_fixture_is_rewritten_or_left_alone(string $filePath): void
    {
        $this->doTestFile($filePath);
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
     * The rewrite under these delimiters matches what the rewrite between
     * slashes matches, as the pattern it replaces matches what its spelling
     * between slashes matches.
     */
    #[Test]
    #[DataProvider('provideDelimiters')]
    public function test_pattern_after_spaces_or_between_brackets_is_rewritten_as_between_slashes(string $filePath, string $slashed, string $slashedRewritten, string $subject): void
    {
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
        yield 'after spaces' => ['filePath' => __DIR__.'/FixtureDelimiters/after_spaces.php.inc', 'slashed' => '/(a|ab){1}+c/', 'slashedRewritten' => '/(a|ab){1}c/', 'subject' => 'abc'];
        yield 'between brackets' => ['filePath' => __DIR__.'/FixtureDelimiters/between_brackets.php.inc', 'slashed' => '/(a|ab){1}+c/', 'slashedRewritten' => '/(a|ab){1}c/', 'subject' => 'abc'];
    }

    public function provideConfigFilePath(): string
    {
        return __DIR__.'/config/php74.php';
    }
}
