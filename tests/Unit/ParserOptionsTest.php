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

use PHPRegex\Parser\Cache\ArrayCache;
use PHPRegex\Parser\Cache\FilesystemCache;
use PHPRegex\Parser\Cache\NullCache;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPRegex\Parser\ParserOptions;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\EngineProbe;
use PHPRegex\Tests\Support\InstalledLocales;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ParserOptionsTest extends TestCase
{
    use InstalledLocales;
    use PhpUnitForwardCompat;

    #[Test]
    public function test_create_with_unknown_option_throws(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        Regex::fromOptions(ParserOptions::fromArray(['unknown_option' => true]));
    }

    /**
     * The limit names how deep groups nest: "recursion" names "(?R)" and
     * pcre.recursion_limit. The former key is refused as any unknown one.
     */
    #[Test]
    public function test_the_former_name_of_the_nesting_limit_is_refused(): void
    {
        $this->assertSame(7, ParserOptions::fromArray(['max_nesting_depth' => 7])->maxNestingDepth);

        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('max_recursion_depth');
        ParserOptions::fromArray(['max_recursion_depth' => 7]);
    }

    #[Test]
    public function test_create_with_valid_options(): void
    {
        $regex = Regex::create([
            'max_pattern_length' => 50_000,
            'max_lookbehind_length' => 512,
            'cache' => new NullCache(),
            'redos_ignored_patterns' => ['/safe/'],
            'runtime_pcre_validation' => false,
            'max_nesting_depth' => 2048,
            'php_version' => '8.3',
        ]);
        $this->assertSame(50_000, (new \ReflectionProperty($regex->parser(), 'maxPatternLength'))->getValue($regex->parser()));
        $this->assertSame(512, (new \ReflectionProperty($regex->parser(), 'maxLookbehindLength'))->getValue($regex->parser()));
        $this->assertFalse((new \ReflectionProperty($regex->parser(), 'runtimePcreValidation'))->getValue($regex->parser()));
        $this->assertSame(2048, (new \ReflectionProperty($regex->parser(), 'maxNestingDepth'))->getValue($regex->parser()));
        $this->assertSame(80300, $regex->target()->phpVersionId);
    }

    #[Test]
    public function test_from_array_with_empty_array(): void
    {
        $options = ParserOptions::fromArray([]);
        $this->assertSame(Regex::DEFAULT_MAX_PATTERN_LENGTH, $options->maxPatternLength);
        $this->assertSame(Regex::DEFAULT_MAX_LOOKBEHIND_LENGTH, $options->maxLookbehindLength);
        $this->assertInstanceOf(ArrayCache::class, $options->cache);
        $this->assertFalse($options->runtimePcreValidation);
        $this->assertSame(512, $options->maxNestingDepth);
        $this->assertSame(\PHP_VERSION_ID, $options->target->phpVersionId);
    }

    #[Test]
    public function test_from_array_with_null_cache_disables_cache(): void
    {
        $options = ParserOptions::fromArray(['cache' => null]);

        $this->assertInstanceOf(NullCache::class, $options->cache);
    }

    #[Test]
    public function test_from_array_parses_php_version_string(): void
    {
        $options = ParserOptions::fromArray(['php_version' => '8.1']);

        $this->assertSame(80100, $options->target->phpVersionId);
    }

    #[Test]
    public function test_from_array_parses_php_version_id(): void
    {
        $options = ParserOptions::fromArray(['php_version' => 80401]);

        $this->assertSame(80401, $options->target->phpVersionId);
    }

    #[Test]
    public function test_from_array_invalid_php_version(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".');
        ParserOptions::fromArray(['php_version' => 'invalid']);
    }

    #[Test]
    public function test_from_array_invalid_php_version_int_zero(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".');
        ParserOptions::fromArray(['php_version' => 0]);
    }

    #[Test]
    public function test_from_array_invalid_php_version_empty_string(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".');
        ParserOptions::fromArray(['php_version' => '   ']);
    }

    #[Test]
    public function test_from_array_invalid_php_version_leading_form_feed(): void
    {
        // PHP 8.6 trim() also strips \f: a form feed stays an invalid
        // version spelling there, exactly as through 8.5.
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".');
        ParserOptions::fromArray(['php_version' => "\f8.2"]);
    }

    #[Test]
    public function test_from_array_invalid_php_version_form_feed_before_runtime(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".');
        ParserOptions::fromArray(['php_version' => "\fruntime"]);
    }

    #[Test]
    public function test_from_array_invalid_php_version_digits_low(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" 8000 is below 70000, the PHP_VERSION_ID of PHP 7.0: write a version as "8.2", or as its PHP_VERSION_ID, 80200.');
        ParserOptions::fromArray(['php_version' => '8000']);
    }

    #[Test]
    public function test_from_array_parses_php_version_digits(): void
    {
        $options = ParserOptions::fromArray(['php_version' => '80100']);

        $this->assertSame(80100, $options->target->phpVersionId);
    }

    #[Test]
    public function test_from_array_parses_php_version_patch(): void
    {
        $options = ParserOptions::fromArray(['php_version' => '8.1.2']);

        $this->assertSame(80102, $options->target->phpVersionId);
    }

    #[Test]
    public function test_a_php_version_alone_gets_the_pcre2_it_bundles(): void
    {
        $options = ParserOptions::fromArray(['php_version' => '8.3']);

        $this->assertSame('10.42', $options->target->pcreVersion);
    }

    #[Test]
    public function test_the_running_php_named_as_a_target_still_gets_its_bundled_pcre2(): void
    {
        $options = ParserOptions::fromArray(['php_version' => \PHP_VERSION_ID]);

        $this->assertEquals(PcreTarget::bundledWith(\PHP_VERSION_ID), $options->target);
    }

    #[Test]
    public function test_a_pcre_version_alone_keeps_the_running_php(): void
    {
        $options = ParserOptions::fromArray(['pcre_version' => '10.42']);

        $this->assertSame(\PHP_VERSION_ID, $options->target->phpVersionId);
        $this->assertSame('10.42', $options->target->pcreVersion);
    }

    #[Test]
    public function test_a_php_and_a_pcre_version_name_the_target(): void
    {
        $options = ParserOptions::fromArray(['php_version' => '8.4', 'pcre_version' => '10.42']);

        $this->assertSame(80400, $options->target->phpVersionId);
        $this->assertSame('10.42', $options->target->pcreVersion);
    }

    #[Test]
    public function test_no_version_targets_the_running_engine(): void
    {
        $this->assertEquals(PcreTarget::runtime(), ParserOptions::fromArray(['cache' => null])->target);
        $this->assertEquals(PcreTarget::runtime(), ParserOptions::fromArray([])->target);
    }

    #[Test]
    public function test_the_pcre_version_must_name_a_release(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"pcre_version" must be a PCRE2 release like "10.44", not a float.');
        ParserOptions::fromArray(['pcre_version' => 10.42]);
    }

    #[Test]
    public function test_runtime_validation_needs_the_running_engine_as_target(): void
    {
        $this->assertTrue(ParserOptions::fromArray(['runtime_pcre_validation' => true])->runtimePcreValidation);

        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"runtime_pcre_validation" compiles with the running PHP, which does not judge the target (PHP 8.4, PCRE2 10.100)');
        ParserOptions::fromArray(['runtime_pcre_validation' => true, 'php_version' => '8.4', 'pcre_version' => '10.100']);
    }

    /**
     * The message names the major and the minor of the PHP judged.
     */
    #[Test]
    public function test_runtime_validation_names_the_php_it_does_not_judge(): void
    {
        foreach (['8.0.7' => 'PHP 8.0, PCRE2 10.100', 89991 => 'PHP 8.99, PCRE2 10.100'] as $phpVersion => $named) {
            try {
                ParserOptions::fromArray(['runtime_pcre_validation' => true, 'php_version' => $phpVersion, 'pcre_version' => '10.100']);
                $this->fail('Runtime validation was taken for another engine.');
            } catch (InvalidRegexOptionException $e) {
                $this->assertStringContainsString('does not judge the target ('.$named.')', $e->getMessage());
            }
        }
    }

    /**
     * Another patch release of the running PHP, with the PCRE2 it links, is
     * the engine that runs: PHP compiles only a pattern the library accepted
     * for the target, and what moves at a patch release is the library's to
     * judge first. "\C" under "u", which PHP 8.4.25 and 8.5.10 refuse, is
     * refused for every PHP, and the size-limit fix of 8.2.35 moves the
     * error a pattern too large is refused with, not whether it compiles.
     */
    #[Test]
    public function test_runtime_validation_takes_another_patch_release_of_the_running_php(): void
    {
        $other = 0 === \PHP_RELEASE_VERSION ? \PHP_VERSION_ID + 1 : \PHP_VERSION_ID - 1;
        $options = ParserOptions::fromArray(['runtime_pcre_validation' => true, 'php_version' => $other, 'pcre_version' => PcreTarget::runtime()->pcreVersion]);

        $this->assertTrue($options->runtimePcreValidation);
        $this->assertSame($other, $options->target->phpVersionId);

        // What PHP itself does: the reference matches "abb", and "\C" under
        // "u" compiles before PHP 8.4.25 and from 8.5.0 to 8.5.9 (GH-21134).
        $this->assertSame(1, preg_match('/a(?<n>b)\k<n>/', 'abb'));
        $compiles = EngineProbe::compiles('/a\Cb/u');
        $this->assertSame(\PHP_VERSION_ID < 80425 || (\PHP_VERSION_ID >= 80500 && \PHP_VERSION_ID < 80510), $compiles);

        $regex = Regex::create(['runtime_pcre_validation' => true, 'php_version' => $other, 'pcre_version' => PcreTarget::runtime()->pcreVersion]);
        $this->assertTrue($regex->validate('/a(?<n>b)\k<n>/')->isValid);
        $this->assertFalse($regex->validate('/a\Cb/u')->isValid, $compiles ? 'Refused where this PHP compiles it.' : 'Refused, as this PHP refuses it.');
    }

    #[Test]
    public function test_from_array_invalid_max_pattern_length(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"max_pattern_length" must be a positive integer.');
        ParserOptions::fromArray(['max_pattern_length' => 0]);
    }

    #[Test]
    public function test_from_array_invalid_max_pattern_length_type(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"max_pattern_length" must be a positive integer.');
        ParserOptions::fromArray(['max_pattern_length' => 'invalid']);
    }

    #[Test]
    public function test_from_array_invalid_max_lookbehind_length(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"max_lookbehind_length" must be a non-negative integer.');
        ParserOptions::fromArray(['max_lookbehind_length' => -1]);
    }

    #[Test]
    public function test_from_array_invalid_max_lookbehind_length_type(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"max_lookbehind_length" must be a non-negative integer.');
        ParserOptions::fromArray(['max_lookbehind_length' => 'invalid']);
    }

    #[Test]
    public function test_from_array_invalid_runtime_pcre_validation(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"runtime_pcre_validation" must be a boolean.');
        ParserOptions::fromArray(['runtime_pcre_validation' => 'invalid']);
    }

    #[Test]
    public function test_from_array_invalid_max_nesting_depth(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"max_nesting_depth" must be a positive integer.');
        ParserOptions::fromArray(['max_nesting_depth' => 0]);
    }

    #[Test]
    public function test_from_array_invalid_max_nesting_depth_type(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"max_nesting_depth" must be a positive integer.');
        ParserOptions::fromArray(['max_nesting_depth' => 'invalid']);
    }

    #[Test]
    public function test_from_array_invalid_cache(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('The "cache" option must be null, a cache path, or a CacheInterface implementation.');
        ParserOptions::fromArray(['cache' => 123]);
    }

    #[Test]
    public function test_from_array_empty_cache_path(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('The "cache" option cannot be an empty string.');
        ParserOptions::fromArray(['cache' => '']);
    }

    /**
     * No filesystem call takes a path holding a NUL byte: refused where the
     * option is read, as an empty one is, not at the first write.
     */
    #[Test]
    public function test_from_array_cache_path_holding_a_nul_byte(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('The "cache" option cannot hold a NUL byte.');
        ParserOptions::fromArray(['cache' => sys_get_temp_dir()."/a\0b"]);
    }

    #[Test]
    public function test_from_array_valid_cache_path(): void
    {
        $options = ParserOptions::fromArray(['cache' => sys_get_temp_dir()]);
        $this->assertInstanceOf(FilesystemCache::class, $options->cache);
    }

    /**
     * The patterns the ReDoS analysis skips are no parser option: the
     * parser never read them, and RegexParser::create() dropped them.
     */
    #[Test]
    public function test_from_array_refuses_the_redos_ignored_patterns(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"redos_ignored_patterns" is no parser option: pass the patterns to RedosAnalyzer\'s $ignoredPatterns argument, or to Regex::create().');
        ParserOptions::fromArray(['redos_ignored_patterns' => ['/(a+)+$/']]);
    }

    #[Test]
    public function test_from_array_lists_the_parser_options_it_takes(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('Unknown option(s): unknown_option. Allowed options are: max_pattern_length, max_lookbehind_length, cache, runtime_pcre_validation, max_nesting_depth, php_version, pcre_version, locale.');
        ParserOptions::fromArray(['unknown_option' => true]);
    }

    #[Test]
    public function test_from_array_invalid_php_version_type(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"php_version" must be a version string like "8.2", a PHP_VERSION_ID integer, or "runtime".');
        ParserOptions::fromArray(['php_version' => []]);
    }

    #[Test]
    public function test_php_version_runtime_names_the_running_engine(): void
    {
        // As PHPStan's phpVersion: the running PHP, with the PCRE2 it links.
        $this->assertEquals(PcreTarget::runtime(), ParserOptions::fromArray(['php_version' => 'runtime'])->target);
        $this->assertEquals(PcreTarget::runtime(), ParserOptions::fromArray(['php_version' => ' Runtime '])->target);
        $this->assertSame('10.42', ParserOptions::fromArray(['php_version' => 'runtime', 'pcre_version' => '10.42'])->target->pcreVersion);
    }

    #[Test]
    public function test_the_locale_is_part_of_the_target(): void
    {
        $this->assertSame('C', ParserOptions::fromArray(['locale' => 'C'])->target->locale);
        $this->assertSame('C', ParserOptions::fromArray(['php_version' => '8.2', 'locale' => 'C'])->target->locale);
        $this->assertSame(80200, ParserOptions::fromArray(['php_version' => '8.2', 'locale' => 'C'])->target->phpVersionId);
        $this->assertSame('10.40', ParserOptions::fromArray(['php_version' => '8.2', 'locale' => 'C'])->target->pcreVersion);
        $this->assertSame(PcreTarget::runtime()->locale, ParserOptions::fromArray(['locale' => null])->target->locale);
        $this->assertSame(PcreTarget::runtime()->locale, ParserOptions::fromArray(['php_version' => '8.2'])->target->locale);
        $this->assertSame('C', Regex::create(['locale' => 'C'])->target()->locale);
    }

    #[Test]
    public function test_the_locale_must_be_a_name(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"locale" must be a locale name like "tr_TR.UTF-8", not a int.');
        ParserOptions::fromArray(['locale' => 1]);
    }

    #[Test]
    public function test_a_locale_the_machine_cannot_set_is_refused(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('"locale" names "xx_YY.NOWHERE", which this machine cannot set');
        ParserOptions::fromArray(['locale' => 'xx_YY.NOWHERE']);
    }

    /**
     * PHP compiles under the runtime's locale: it judges a target of
     * another locale no more than one of another release.
     */
    #[Test]
    public function test_runtime_validation_needs_the_runtimes_locale(): void
    {
        $this->requiresLocale('tr_TR.ISO8859-9', 'Runtime validation under another locale');
        $other = 'C' === PcreTarget::runtime()->locale ? 'tr_TR.ISO8859-9' : 'C';

        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains(\sprintf('"runtime_pcre_validation" compiles with the running PHP, which does not judge the target (locale "%s"); drop one of them.', $other));
        ParserOptions::fromArray(['runtime_pcre_validation' => true, 'locale' => $other]);
    }

    /**
     * The exception names the option at fault, as fromArray() reads its
     * keys: an entry point that names the option otherwise reads which one
     * it is from there, never from the message. Unknown keys name none.
     *
     * @param array<string, mixed> $options
     */
    #[Test]
    #[DataProvider('provideRefusedOptions')]
    public function test_a_refused_option_is_named_by_its_key(array $options, ?string $option): void
    {
        try {
            ParserOptions::fromArray($options);
            $this->fail('The options were not refused.');
        } catch (InvalidRegexOptionException $e) {
            $this->assertSame($option, $e->option, $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{options: array<string, mixed>, option: string|null}>
     */
    public static function provideRefusedOptions(): iterable
    {
        yield 'an unknown key' => ['options' => ['max_length' => 1], 'option' => null];
        yield 'a length of another type' => ['options' => ['max_pattern_length' => '1'], 'option' => 'max_pattern_length'];
        yield 'a length of zero' => ['options' => ['max_pattern_length' => 0], 'option' => 'max_pattern_length'];
        yield 'a lookbehind length of another type' => ['options' => ['max_lookbehind_length' => '1'], 'option' => 'max_lookbehind_length'];
        yield 'a negative lookbehind length' => ['options' => ['max_lookbehind_length' => -1], 'option' => 'max_lookbehind_length'];
        yield 'a depth of another type' => ['options' => ['max_nesting_depth' => '1'], 'option' => 'max_nesting_depth'];
        yield 'a depth of zero' => ['options' => ['max_nesting_depth' => 0], 'option' => 'max_nesting_depth'];
        yield 'a runtime validation of another type' => ['options' => ['runtime_pcre_validation' => 'yes'], 'option' => 'runtime_pcre_validation'];
        yield 'a runtime validation of another engine' => ['options' => ['runtime_pcre_validation' => true, 'pcre_version' => '10.30'], 'option' => 'runtime_pcre_validation'];
        yield 'a cache of another type' => ['options' => ['cache' => 1], 'option' => 'cache'];
        yield 'an empty cache path' => ['options' => ['cache' => ' '], 'option' => 'cache'];
        yield 'ignored patterns of another type' => ['options' => ['redos_ignored_patterns' => '/a/'], 'option' => 'redos_ignored_patterns'];
        yield 'an ignored pattern of another type' => ['options' => ['redos_ignored_patterns' => [1]], 'option' => 'redos_ignored_patterns'];
        yield 'a PHP version of another type' => ['options' => ['php_version' => 8.2], 'option' => 'php_version'];
        yield 'a PHP version that names none' => ['options' => ['php_version' => 'eight'], 'option' => 'php_version'];
        yield 'a PHP version of zero' => ['options' => ['php_version' => '0.0'], 'option' => 'php_version'];
        yield 'a PHP version integer of zero' => ['options' => ['php_version' => 0], 'option' => 'php_version'];
        yield 'a PHP version written as a number' => ['options' => ['php_version' => 82], 'option' => 'php_version'];
        yield 'a PHP version id below PHP 7' => ['options' => ['php_version' => 8000], 'option' => 'php_version'];
        yield 'a PHP version below PHP 7' => ['options' => ['php_version' => '6.0'], 'option' => 'php_version'];
        yield 'a PHP version past PHP 9.99' => ['options' => ['php_version' => '10.0'], 'option' => 'php_version'];
        yield 'a PCRE2 release of another type' => ['options' => ['pcre_version' => 10.44], 'option' => 'pcre_version'];
        yield 'a PCRE2 release that names none' => ['options' => ['pcre_version' => 'ten'], 'option' => 'pcre_version'];
        yield 'a PCRE2 release before 10.00' => ['options' => ['pcre_version' => '8.45'], 'option' => 'pcre_version'];
        yield 'a locale of another type' => ['options' => ['locale' => 1], 'option' => 'locale'];
        yield 'a locale the machine cannot set' => ['options' => ['locale' => 'xx_NOWHERE.UTF-8'], 'option' => 'locale'];
    }
}
