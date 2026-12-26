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

namespace PHPRegex\Tests\Unit\Bridge\Symfony;

use PHPRegex\Tests\Support\BundleContainer;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends TestCase
{
    #[Test]
    public function test_default_configuration(): void
    {
        $processor = new Processor();
        $configuration = BundleContainer::configuration();

        /**
         * @var array{
         *     max_pattern_length: int,
         *     cache: array{
         *         pool: string|null,
         *         directory: string|null,
         *         prefix: string,
         *     },
         *     extractor_service: string|null,
         *     complexity: array{
         *         enabled: bool,
         *         threshold: int,
         *     },
         *     redos: array{
         *         enabled: bool,
         *         threshold: string,
         *         ignored_patterns: array<int, string>
         *     },
         *     automata: array{
         *         minimization_algorithm: string,
         *         determinization_algorithm: string
         *     },
         *     optimizations: array{
         *         enabled: bool,
         *         min_savings: int,
         *         options: array{
         *             digits: bool,
         *             ranges: bool,
         *             canonicalize_char_classes: bool,
         *             possessive: bool,
         *             factorize: bool,
         *             min_quantifier_count: int,
         *             verify_with_automata: bool,
         *             simplify: bool
         *         }
         *     }
         * } $config
         */
        $config = $processor->processConfiguration($configuration, []);

        $this->assertSame(Regex::DEFAULT_MAX_PATTERN_LENGTH, $config['max_pattern_length']);
        $this->assertNull($config['cache']['pool']);
        $this->assertSame('%kernel.cache_dir%/php_regex', $config['cache']['directory']);
        $this->assertSame('regex_', $config['cache']['prefix']);
        $this->assertNull($config['extractor_service']);
        $this->assertFalse($config['complexity']['enabled']);
        $this->assertSame(50, $config['complexity']['threshold']);
        // 2.0: no unread complexity score, one ignore list, under "redos".
        $this->assertArrayNotHasKey('analysis', $config);
        $this->assertSame([], $config['redos']['ignored_patterns']);
        $this->assertSame('hopcroft', $config['automata']['minimization_algorithm']);
        $this->assertSame('subset_indexed', $config['automata']['determinization_algorithm']);
        $this->assertTrue($config['optimizations']['enabled']);
        $this->assertSame(1, $config['optimizations']['min_savings']);
        $this->assertTrue($config['optimizations']['options']['digits']);
        $this->assertArrayNotHasKey('word', $config['optimizations']['options']);
        $this->assertTrue($config['optimizations']['options']['ranges']);
        $this->assertTrue($config['optimizations']['options']['canonicalize_char_classes']);
        $this->assertFalse($config['optimizations']['options']['possessive']);
        $this->assertFalse($config['optimizations']['options']['factorize']);
        $this->assertSame(4, $config['optimizations']['options']['min_quantifier_count']);
        $this->assertTrue($config['optimizations']['options']['verify_with_automata']);
        $this->assertTrue($config['optimizations']['options']['simplify']);
    }

    #[Test]
    public function test_custom_configuration(): void
    {
        $processor = new Processor();
        $configuration = BundleContainer::configuration();

        /**
         * @var array{
         *     max_pattern_length: int,
         *     cache: array{
         *         pool: string|null,
         *         directory: string|null,
         *         prefix: string,
         *     },
         *     extractor_service: string|null,
         *     complexity: array{
         *         enabled: bool,
         *         threshold: int,
         *     },
         *     redos: array{
         *         enabled: bool,
         *         threshold: string,
         *         ignored_patterns: array<int, string>
         *     },
         *     automata: array{
         *         minimization_algorithm: string,
         *         determinization_algorithm: string
         *     },
         *     optimizations: array{
         *         enabled: bool,
         *         min_savings: int,
         *         options: array{
         *             digits: bool,
         *             ranges: bool,
         *             canonicalize_char_classes: bool,
         *             possessive: bool,
         *             factorize: bool,
         *             min_quantifier_count: int,
         *             verify_with_automata: bool,
         *             simplify: bool
         *         }
         *     }
         * } $config
         */
        $config = $processor->processConfiguration($configuration, [[
            'max_pattern_length' => 10,
            'cache' => [
                'directory' => '/tmp/cache',
            ],
            'extractor_service' => 'my_custom_extractor',
            'complexity' => [
                'enabled' => true,
                'threshold' => 1,
            ],
            'redos' => [
                'ignored_patterns' => ['foo', 'bar'],
            ],
            'automata' => [
                'minimization_algorithm' => 'moore',
                'determinization_algorithm' => 'subset',
            ],
            'optimizations' => [
                'enabled' => false,
                'min_savings' => 5,
                'options' => [
                    'digits' => false,
                    'ranges' => false,
                    'canonicalize_char_classes' => false,
                    'possessive' => true,
                    'factorize' => true,
                    'min_quantifier_count' => 6,
                    'verify_with_automata' => false,
                    'simplify' => false,
                ],
            ],
        ]]);

        /*
         * @var array{
         *     max_pattern_length: int,
         *     cache: string|null,
         *     extractor_service: string|null,
         *     complexity: array{
         *         enabled: bool,
         *         threshold: int,
         *     }
         * } $config
         */

        $this->assertSame(10, $config['max_pattern_length']);
        $cacheConfig = $config['cache'];
        $this->assertSame('/tmp/cache', $cacheConfig['directory']);
        $this->assertSame('my_custom_extractor', $config['extractor_service'] ?? 'should_not_exist');
        $this->assertSame(['foo', 'bar'], $config['redos']['ignored_patterns']);
        $this->assertTrue($config['complexity']['enabled']);
        $this->assertSame(1, $config['complexity']['threshold']);
        $this->assertSame('moore', $config['automata']['minimization_algorithm'] ?? '');
        $this->assertSame('subset', $config['automata']['determinization_algorithm'] ?? '');
        $this->assertFalse($config['optimizations']['enabled']);
        $this->assertSame(5, $config['optimizations']['min_savings']);
        $this->assertFalse($config['optimizations']['options']['digits']);
        $this->assertArrayNotHasKey('word', $config['optimizations']['options']);
        $this->assertFalse($config['optimizations']['options']['ranges']);
        $this->assertFalse($config['optimizations']['options']['canonicalize_char_classes']);
        $this->assertTrue($config['optimizations']['options']['possessive']);
        $this->assertTrue($config['optimizations']['options']['factorize']);
        $this->assertSame(6, $config['optimizations']['options']['min_quantifier_count']);
        $this->assertFalse($config['optimizations']['options']['verify_with_automata']);
        $this->assertFalse($config['optimizations']['options']['simplify']);
    }

    /**
     * The algorithm is named as DeterminizationAlgorithm names it, in
     * snake_case; the dashed spelling is still read, and kept as that name.
     */
    #[Test]
    #[DataProvider('provideDeterminizationAlgorithmNames')]
    public function test_the_determinization_algorithm_is_kept_under_its_snake_case_name(string $name, string $expected): void
    {
        /** @var array{automata: array{determinization_algorithm: string}} $config */
        $config = (new Processor())->processConfiguration(BundleContainer::configuration(), [['automata' => ['determinization_algorithm' => $name]]]);

        $this->assertSame($expected, $config['automata']['determinization_algorithm']);
    }

    /**
     * @return iterable<string, array{name: string, expected: string}>
     */
    public static function provideDeterminizationAlgorithmNames(): iterable
    {
        yield 'subset_indexed' => ['name' => 'subset_indexed', 'expected' => 'subset_indexed'];
        yield 'subset-indexed, with a dash' => ['name' => 'subset-indexed', 'expected' => 'subset_indexed'];
        yield 'the dashed name in capitals' => ['name' => 'SUBSET-INDEXED', 'expected' => 'subset_indexed'];
        yield 'subset' => ['name' => 'subset', 'expected' => 'subset'];
    }

    #[Test]
    public function test_an_unknown_determinization_algorithm_is_refused(): void
    {
        try {
            (new Processor())->processConfiguration(BundleContainer::configuration(), [['automata' => ['determinization_algorithm' => 'powerset']]]);
            $this->fail('"powerset" was accepted.');
        } catch (InvalidConfigurationException $e) {
            $this->assertStringContainsString('Invalid "php_regex.automata.determinization_algorithm" value ""powerset"". Allowed: subset, subset_indexed.', $e->getMessage());
        }
    }

    #[Test]
    public function test_word_is_refused_as_an_unrecognized_option(): void
    {
        try {
            (new Processor())->processConfiguration(BundleContainer::configuration(), [['optimizations' => ['options' => ['word' => true]]]]);
            $this->fail('"word" was accepted.');
        } catch (InvalidConfigurationException $e) {
            $this->assertStringContainsString('Unrecognized option "word" under "php_regex.optimizations.options"', $e->getMessage());
        }
    }
}
