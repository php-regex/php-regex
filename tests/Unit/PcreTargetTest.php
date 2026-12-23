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

namespace PHPRegex\Tests\Unit;

use PHPRegex\Linter\Config\ProjectTarget;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\LastByteWords;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PcreTargetTest extends TestCase
{
    use InstalledLocales;
    use PhpUnitForwardCompat;

    #[Test]
    public function test_the_runtime_target_is_the_running_php_and_the_pcre2_it_links(): void
    {
        $target = PcreTarget::runtime();

        $this->assertSame(\PHP_VERSION_ID, $target->phpVersionId);
        $this->assertSame(explode(' ', \PCRE_VERSION)[0], $target->pcreVersion);
        $this->assertTrue($target->isRunningEngine());
    }

    /**
     * The target as the JSON documents name it: the PHP version as the lint
     * report writes it, major.minor, with its patch when that is not 0, the
     * PCRE2 release and the locale.
     *
     * @param array{php: string, pcre: string, locale: string} $expected
     */
    #[Test]
    #[DataProvider('provideTargetsAsArrays')]
    public function test_a_target_is_written_as_its_php_its_pcre2_and_its_locale(int $phpVersionId, string $pcreVersion, array $expected): void
    {
        $target = new PcreTarget($phpVersionId, $pcreVersion, 'C');

        $this->assertSame($expected, $target->toArray());
        $this->assertSame(ProjectTarget::phpLabel($phpVersionId), $target->toArray()['php'], 'The PHP is spelled as the lint report spells it.');
    }

    /**
     * @return iterable<string, array{phpVersionId: int, pcreVersion: string, expected: array{php: string, pcre: string, locale: string}}>
     */
    public static function provideTargetsAsArrays(): iterable
    {
        yield 'a minor version' => ['phpVersionId' => 80400, 'pcreVersion' => '10.44', 'expected' => ['php' => '8.4', 'pcre' => '10.44', 'locale' => 'C']];
        yield 'a patch release' => ['phpVersionId' => 80425, 'pcreVersion' => '10.44', 'expected' => ['php' => '8.4.25', 'pcre' => '10.44', 'locale' => 'C']];
        yield 'the first patch release' => ['phpVersionId' => 80401, 'pcreVersion' => '10.44', 'expected' => ['php' => '8.4.1', 'pcre' => '10.44', 'locale' => 'C']];
        yield 'the last patch release' => ['phpVersionId' => 80099, 'pcreVersion' => '10.36', 'expected' => ['php' => '8.0.99', 'pcre' => '10.36', 'locale' => 'C']];
        yield 'a minor version of two digits' => ['phpVersionId' => 81000, 'pcreVersion' => '10.49', 'expected' => ['php' => '8.10', 'pcre' => '10.49', 'locale' => 'C']];
        yield 'a minor and a patch of two digits' => ['phpVersionId' => 71133, 'pcreVersion' => '10.32', 'expected' => ['php' => '7.11.33', 'pcre' => '10.32', 'locale' => 'C']];
        yield 'another major, a release as PCRE_VERSION spells it' => ['phpVersionId' => 70300, 'pcreVersion' => '10.32 2018-09-10', 'expected' => ['php' => '7.3', 'pcre' => '10.32', 'locale' => 'C']];
    }

    #[Test]
    public function test_a_target_written_as_an_array_names_its_locale(): void
    {
        $this->assertSame(['php', 'pcre', 'locale'], array_keys(PcreTarget::runtime()->toArray()));
        $this->assertSame(PcreTarget::runtime()->locale, PcreTarget::runtime()->toArray()['locale']);

        LastByteWords::give();
        $this->assertSame(LastByteWords::LATIN1, (new PcreTarget(80400, '10.44', LastByteWords::LATIN1))->toArray()['locale']);
    }

    /**
     * json_encode() writes a target as toArray() does, not as a dump of its
     * properties: a document that holds a target needs no call of its own.
     */
    #[Test]
    public function test_json_encode_writes_a_target_as_its_array(): void
    {
        LastByteWords::give();
        $target = new PcreTarget(80425, '10.44', LastByteWords::LATIN1);

        $this->assertSame($target->toArray(), $target->jsonSerialize());
        $this->assertSame('{"php":"8.4.25","pcre":"10.44","locale":"'.LastByteWords::LATIN1.'"}', json_encode($target, \JSON_THROW_ON_ERROR));
        $this->assertSame(json_encode(['target' => $target->toArray()], \JSON_THROW_ON_ERROR), json_encode(['target' => $target], \JSON_THROW_ON_ERROR));
        $this->assertSame(json_encode(PcreTarget::runtime()->toArray(), \JSON_THROW_ON_ERROR), json_encode(PcreTarget::runtime(), \JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('provideBundledReleases')]
    public function test_a_php_version_alone_gets_the_pcre2_it_bundles(int $phpVersionId, string $release): void
    {
        $target = PcreTarget::bundledWith($phpVersionId);

        $this->assertSame($phpVersionId, $target->phpVersionId);
        $this->assertSame($release, $target->pcreVersion);
    }

    /**
     * @return iterable<string, array{phpVersionId: int, release: string}>
     */
    public static function provideBundledReleases(): iterable
    {
        yield 'PHP 8.2' => ['phpVersionId' => 80200, 'release' => '10.40'];
        yield 'PHP 8.2 patch' => ['phpVersionId' => 80227, 'release' => '10.40'];
        yield 'PHP 8.3' => ['phpVersionId' => 80300, 'release' => '10.42'];
        // PHP 8.4.0 shipped PCRE2 10.44.
        yield 'PHP 8.4' => ['phpVersionId' => 80400, 'release' => '10.44'];
        // PHP 8.5.0 shipped 10.44 too: its release candidates carried 10.46
        // until php-src brought them back to 10.44 for the release.
        yield 'PHP 8.5' => ['phpVersionId' => 80500, 'release' => '10.44'];
        // php-src reverted to 10.44 after its 10.45/10.46 upgrades, and GA
        // 8.6 keeps that bundle.
        yield 'PHP 8.6' => ['phpVersionId' => 80600, 'release' => '10.44'];
        yield 'PHP 8.6 RC' => ['phpVersionId' => 80603, 'release' => '10.44'];
        // PHP 8.1.1 to 8.1.34 bundle 10.39; 8.1.0 bundled 10.37, judged as
        // 10.39.
        yield 'PHP 8.1' => ['phpVersionId' => 80100, 'release' => '10.39'];
        yield 'PHP 8.1 patch' => ['phpVersionId' => 80134, 'release' => '10.39'];
        // The release each series bundled at x.y.0, read from pcre2.h at the
        // php-src tags: the whole 7.3 series kept 10.32 and 8.0 kept 10.35;
        // 7.4.6 moved to 10.34 and 7.4.12 to 10.35, judged as 7.4.0's 10.33.
        yield 'PHP 8.0' => ['phpVersionId' => 80000, 'release' => '10.35'];
        yield 'PHP 8.0 patch' => ['phpVersionId' => 80030, 'release' => '10.35'];
        yield 'PHP 7.4' => ['phpVersionId' => 70400, 'release' => '10.33'];
        yield 'PHP 7.4 patch' => ['phpVersionId' => 70433, 'release' => '10.33'];
        yield 'PHP 7.3' => ['phpVersionId' => 70300, 'release' => '10.32'];
        yield 'PHP 7.3 patch' => ['phpVersionId' => 70333, 'release' => '10.32'];
    }

    /**
     * The library knows the rules of PCRE2 10.39 and later in full: an
     * older release is judged with the 10.39 rules but for the few older
     * changes the library names.
     */
    #[Test]
    #[DataProvider('provideJudgedReleases')]
    public function test_a_release_older_than_the_library_knows_in_full_is_judged_with_the_oldest_it_does(string $release, string $judgedWith): void
    {
        $this->assertSame($judgedWith, (new PcreTarget(70300, $release))->judgedWith());
    }

    /**
     * @return iterable<string, array{release: string, judgedWith: string}>
     */
    public static function provideJudgedReleases(): iterable
    {
        yield 'PHP 7.3\'s' => ['release' => '10.32', 'judgedWith' => '10.39'];
        yield 'PHP 8.1.0\'s' => ['release' => '10.37', 'judgedWith' => '10.39'];
        yield 'the oldest known in full' => ['release' => '10.39', 'judgedWith' => '10.39'];
        yield 'a newer one' => ['release' => '10.44', 'judgedWith' => '10.44'];
        yield 'one newer than any rule' => ['release' => '10.49', 'judgedWith' => '10.49'];
    }

    #[Test]
    #[DataProvider('provideReleaseSpellings')]
    public function test_a_release_is_read_as_pcre_version_spells_it(string $written, string $release): void
    {
        $this->assertSame($release, (new PcreTarget(80400, $written))->pcreVersion);
    }

    /**
     * @return iterable<string, array{written: string, release: string}>
     */
    public static function provideReleaseSpellings(): iterable
    {
        yield 'plain' => ['written' => '10.42', 'release' => '10.42'];
        yield 'with its date' => ['written' => '10.44 2024-06-07', 'release' => '10.44'];
        yield 'padded' => ['written' => ' 10.48 ', 'release' => '10.48'];
        yield 'three-digit minor' => ['written' => '10.100', 'release' => '10.100'];
        // PCRE_VERSION spells a pre-release build "10.45-RC1 2024-12-01".
        yield 'release candidate' => ['written' => '10.45-RC1 2024-12-01', 'release' => '10.45'];
        yield 'development build' => ['written' => '10.48-DEV 2025-10-01', 'release' => '10.48'];
        yield 'leading zero kept' => ['written' => '10.05', 'release' => '10.05'];
        yield 'tab before the date' => ['written' => "10.44\t2024-06-07", 'release' => '10.44'];
    }

    /**
     * The host's backtrack limit is no reason to refuse a release, nor to
     * blame the option for it.
     */
    #[Test]
    #[DataProvider('provideReleaseSpellings')]
    public function test_a_release_is_read_under_any_backtrack_limit(string $written, string $release): void
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '1');

        try {
            $read = (new PcreTarget(80400, $written))->pcreVersion;
            $running = PcreTarget::runtime()->pcreVersion;
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
        }

        // Read with the limit back: an assertion may run a regex of its own.
        $this->assertSame($release, $read);
        $this->assertSame(explode(' ', \PCRE_VERSION)[0], $running);
    }

    #[Test]
    #[DataProvider('provideUnreadableReleases')]
    public function test_a_release_that_names_none_is_refused(string $written): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('"pcre_version" must be a PCRE2 release like "10.44", not "%s".', $written));

        new PcreTarget(80400, $written);
    }

    /**
     * @return iterable<string, array{written: string}>
     */
    public static function provideUnreadableReleases(): iterable
    {
        yield 'empty' => ['written' => ''];
        yield 'word' => ['written' => 'latest'];
        yield 'major only' => ['written' => '10'];
        yield 'no minor' => ['written' => '10.'];
        yield 'no major' => ['written' => '.44'];
        yield 'letter after the minor' => ['written' => '10.44x'];
        yield 'bare hyphen' => ['written' => '10.44-'];
        yield 'symbol in the suffix' => ['written' => '10.44-RC!'];
        yield 'prefixed' => ['written' => 'v10.44'];
        // PCRE2 writes a minor with two digits: "10.4" would read as 10.04,
        // a release that never was, and judge "\p{greek}" invalid.
        yield 'one-digit minor' => ['written' => '10.4'];
        yield 'one-digit minor with a date' => ['written' => '10.4 2022-04-14'];
    }

    #[Test]
    public function test_releases_compare_as_numbers(): void
    {
        $target = new PcreTarget(80400, '10.44');

        $this->assertTrue($target->pcreAtLeast('10.43'));
        $this->assertTrue($target->pcreAtLeast('10.44'));
        $this->assertFalse($target->pcreAtLeast('10.45'));
        $this->assertTrue((new PcreTarget(80400, '10.100'))->pcreAtLeast('10.48'));
        $this->assertFalse((new PcreTarget(80400, '10.32'))->pcreAtLeast('10.40'));
    }

    #[Test]
    #[DataProvider('provideFaultOffsets')]
    public function test_fault_offset_is_past_the_fault_from_pcre2_10_47(string $release, int $offset, int $shift, int $expected): void
    {
        $this->assertSame($expected, (new PcreTarget(80400, $release))->faultOffset($offset, $shift));
    }

    /**
     * @return iterable<string, array{release: string, offset: int, shift: int, expected: int}>
     */
    public static function provideFaultOffsets(): iterable
    {
        // "(?C" then a character that opens no string: PCRE2 10.49 reports
        // "/(?Cab)/" at offset 4, past the "a"; the releases PHP bundles at 3.
        yield 'from 10.47, past the fault' => ['release' => '10.47', 'offset' => 4, 'shift' => 1, 'expected' => 4];
        yield 'the newest release' => ['release' => '10.49', 'offset' => 4, 'shift' => 1, 'expected' => 4];
        yield 'before 10.47, on the fault' => ['release' => '10.46', 'offset' => 4, 'shift' => 1, 'expected' => 3];
        yield 'the release PHP 8.4 bundles' => ['release' => '10.44', 'offset' => 4, 'shift' => 1, 'expected' => 3];
        // A character of several bytes in UTF mode moves back whole.
        yield 'a two-byte character' => ['release' => '10.44', 'offset' => 7, 'shift' => 2, 'expected' => 5];
        yield 'a two-byte character from 10.47' => ['release' => '10.47', 'offset' => 7, 'shift' => 2, 'expected' => 7];
        yield 'no shift' => ['release' => '10.40', 'offset' => 7, 'shift' => 0, 'expected' => 7];
    }

    #[Test]
    public function test_fault_offset_moves_back_one_byte_by_default(): void
    {
        $this->assertSame(8, (new PcreTarget(80400, '10.44'))->faultOffset(9));
        $this->assertSame(9, (new PcreTarget(80400, '10.47'))->faultOffset(9));
    }

    /**
     * PCRE2 checks each item of a pattern against the size limit with its
     * own branch from 10.48; PHP 8.2 bundles a 10.40 that does from 8.2.35.
     */
    #[Test]
    #[DataProvider('provideBranchMeasures')]
    public function test_branches_are_measured_apart_from_pcre2_10_48_and_in_the_10_40_php_bundles_from_8_2_35(int $phpVersionId, string $release, bool $apart): void
    {
        $this->assertSame($apart, (new PcreTarget($phpVersionId, $release))->measuresBranchesApart());
    }

    /**
     * @return iterable<string, array{phpVersionId: int, release: string, apart: bool}>
     */
    public static function provideBranchMeasures(): iterable
    {
        yield '10.47' => ['phpVersionId' => 80500, 'release' => '10.47', 'apart' => false];
        yield '10.48' => ['phpVersionId' => 80500, 'release' => '10.48', 'apart' => true];
        yield '10.49 on PHP 8.2' => ['phpVersionId' => 80200, 'release' => '10.49', 'apart' => true];
        yield '10.40 on PHP 8.2.0' => ['phpVersionId' => 80200, 'release' => '10.40', 'apart' => false];
        yield '10.40 on PHP 8.2.34' => ['phpVersionId' => 80234, 'release' => '10.40', 'apart' => false];
        yield '10.40 on PHP 8.2.35' => ['phpVersionId' => 80235, 'release' => '10.40', 'apart' => true];
        yield '10.40 on PHP 8.2.99' => ['phpVersionId' => 80299, 'release' => '10.40', 'apart' => true];
        yield '10.40 as PCRE_VERSION spells it on PHP 8.2.35' => ['phpVersionId' => 80235, 'release' => '10.40 2022-04-14', 'apart' => true];
        // PHP 8.3 bundles 10.42: a 10.40 beside it is the release PCRE2 tagged.
        yield '10.40 on PHP 8.3.0' => ['phpVersionId' => 80300, 'release' => '10.40', 'apart' => false];
        yield '10.40 on PHP 8.1' => ['phpVersionId' => 80100, 'release' => '10.40', 'apart' => false];
        // Only the 10.40 it bundles: another release beside PHP 8.2.35 is
        // not the bundled one.
        yield '10.39 on PHP 8.2.35' => ['phpVersionId' => 80235, 'release' => '10.39', 'apart' => false];
        yield '10.41 on PHP 8.2.35' => ['phpVersionId' => 80235, 'release' => '10.41', 'apart' => false];
        yield '10.42 on PHP 8.2.35' => ['phpVersionId' => 80235, 'release' => '10.42', 'apart' => false];
    }

    #[Test]
    public function test_the_php_a_version_names_alone_bundles_the_10_40_measured_so_from_8_2_35(): void
    {
        $this->assertFalse(PcreTarget::bundledWith(80234)->measuresBranchesApart());
        $this->assertTrue(PcreTarget::bundledWith(80235)->measuresBranchesApart());
        $this->assertFalse(PcreTarget::bundledWith(80300)->measuresBranchesApart());
    }

    #[Test]
    public function test_the_running_engine_is_the_running_php_minor_and_pcre2_release(): void
    {
        $running = explode(' ', \PCRE_VERSION)[0];
        $minor = intdiv(\PHP_VERSION_ID, 100) * 100;

        $this->assertTrue((new PcreTarget($minor, $running))->isRunningEngine());
        $this->assertFalse((new PcreTarget($minor, '10.100'))->isRunningEngine());
        $this->assertFalse((new PcreTarget($minor - 100, $running))->isRunningEngine());
    }

    #[Test]
    public function test_the_cache_key_names_both_versions(): void
    {
        $this->assertSame('php8.4/pcre10.44', (new PcreTarget(80400, '10.44', 'C'))->cacheKey());
        $this->assertNotSame((new PcreTarget(80400, '10.42'))->cacheKey(), (new PcreTarget(80400, '10.44'))->cacheKey());
        // No parse rule depends on a PHP patch release; a minor is read as
        // its two digits ("10.4" names no release and is refused).
        $this->assertSame((new PcreTarget(80400, '10.44'))->cacheKey(), (new PcreTarget(80426, '10.44 2024-06-07'))->cacheKey());
        $this->assertNotSame((new PcreTarget(80400, '10.04'))->cacheKey(), (new PcreTarget(80400, '10.40'))->cacheKey());
    }

    #[Test]
    public function test_php_version_boundaries_list_every_version_a_verdict_may_change_at(): void
    {
        // The floor, 7.3, the first PHP on PCRE2; the PHP versions that
        // bundle a newer PCRE2 (7.4, 8.0, 8.1, 8.2, 8.3, 8.4); and the ones
        // where a rule starts: \C under u refused from 8.4.25 and 8.5.10, \K
        // in a lookaround refused from 8.5. PHP 8.2.35, whose bundled PCRE2
        // only reports another error for some refused patterns, is none.
        $this->assertSame([70300, 70400, 80000, 80100, 80200, 80300, 80400, 80425, 80500, 80510], PcreTarget::phpVersionBoundaries());
    }

    /**
     * The LC_CTYPE locale the patterns run under: the runtime's by default,
     * "C" for PHP's own start, where PCRE2's built-in tables are used.
     */
    #[Test]
    public function test_the_locale_is_the_runtimes_unless_one_is_named(): void
    {
        $this->assertSame(PcreTarget::runtime()->locale, (new PcreTarget(80400, '10.44'))->locale);
        $this->assertSame('C', (new PcreTarget(80400, '10.44', 'C'))->locale);
        $this->assertSame('C', (new PcreTarget(80400, '10.44'))->withLocale('C')->locale);
        $this->assertSame(80400, (new PcreTarget(80400, '10.44'))->withLocale('C')->phpVersionId);
        $this->assertSame('10.44', (new PcreTarget(80400, '10.44'))->withLocale('C')->pcreVersion);
        $this->assertSame(PcreTarget::runtime()->locale, (new PcreTarget(80400, '10.44', 'C'))->withLocale(null)->locale);
    }

    #[Test]
    public function test_a_locale_the_machine_cannot_set_is_refused(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"locale" names "xx_YY.NOWHERE", which this machine cannot set');

        new PcreTarget(80400, '10.44', 'xx_YY.NOWHERE');
    }

    #[Test]
    public function test_two_locales_never_share_a_cache_key(): void
    {
        $this->requiresLocale('tr_TR.ISO8859-9', 'The cache key of a Turkish target');
        $turkish = new PcreTarget(80400, '10.44', 'tr_TR.ISO8859-9');

        $this->assertSame('tr_TR.ISO8859-9', $turkish->locale);
        $this->assertSame('php8.4/pcre10.44/tr_TR.ISO8859-9', $turkish->cacheKey());
        $this->assertNotSame((new PcreTarget(80400, '10.44', 'C'))->cacheKey(), $turkish->cacheKey());
    }

    /**
     * The running engine compiles under the runtime's locale: a target of
     * another locale is not it.
     */
    #[Test]
    public function test_the_running_engine_runs_under_the_runtimes_locale(): void
    {
        $this->requiresLocale('tr_TR.ISO8859-9', 'The running engine under another locale');
        $running = PcreTarget::runtime();

        $this->assertTrue($running->withLocale($running->locale)->isRunningEngine());
        $this->assertFalse($running->withLocale('C' === $running->locale ? 'tr_TR.ISO8859-9' : 'C')->isRunningEngine());
    }

    /**
     * What tells two targets apart, the PHP patch release and the locale
     * included.
     */
    #[Test]
    public function test_the_key_names_the_php_the_release_and_the_locale(): void
    {
        $this->assertSame('80426/10.44/C', (new PcreTarget(80426, '10.44 2024-06-07', 'C'))->key());
        $this->assertNotSame((new PcreTarget(80400, '10.44', 'C'))->key(), (new PcreTarget(80425, '10.44', 'C'))->key());
        $this->requiresLocale('tr_TR.ISO8859-9', 'The key of a Turkish target');
        $this->assertSame('80400/10.44/tr_TR.ISO8859-9', (new PcreTarget(80400, '10.44', 'tr_TR.ISO8859-9'))->key());
    }
}
