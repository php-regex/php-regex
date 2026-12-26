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

namespace PHPRegex\Tests\Unit\Bridge\Symfony\DependencyInjection;

use PHPRegex\Linter\Extraction\ExtractorInterface;
use PHPRegex\Linter\Extraction\TokenBasedExtractionStrategy;
use PHPRegex\Parser\Cache\PsrCacheAdapter;
use PHPRegex\Symfony\Command\ApplicationTarget;
use PHPRegex\Symfony\Command\CompareCommand;
use PHPRegex\Symfony\Command\ExplainCommand;
use PHPRegex\Symfony\Command\TranspileCommand;
use PHPRegex\Symfony\PHPRegexSymfonyBundle;
use PHPRegex\Symfony\Validator\Constraints\ValidRegexValidator;
use PHPRegex\Tests\Support\BundleContainer;
use PHPRegex\Tests\Support\DependencyInjectionFunctionOverrides;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class BundleExtensionTest extends TestCase
{
    protected function tearDown(): void
    {
        DependencyInjectionFunctionOverrides::reset();
    }

    #[Test]
    public function test_load_sets_parameters_and_services(): void
    {
        $container = BundleContainer::builder();

        $extension = BundleContainer::extension();
        $extension->load([[
            'max_pattern_length' => 42,
            'cache' => [
                'directory' => '/tmp/cache',
            ],
            'complexity' => [
                'threshold' => 1,
            ],
            'redos' => [
                'ignored_patterns' => ['foo'],
            ],
        ]], $container);

        $this->assertEquals([
            'max_pattern_length' => 42,
            'max_lookbehind_length' => 255,
            'cache' => new Reference('php_regex.cache'),
            'redos_ignored_patterns' => ['foo'],
            'runtime_pcre_validation' => false,
        ], $container->getDefinition('php_regex.regex')->getArgument('$options'));
        $this->assertSame(['/tmp/cache'], $container->getDefinition('php_regex.cache')->getArguments());
        $analysis = $container->getDefinition('php_regex.service.regex_analysis');
        $this->assertSame(1, $analysis->getArgument('$warningThreshold'));
        $this->assertSame(['foo'], $analysis->getArgument('$redosIgnoredPatterns'));
        $this->assertSame('high', $analysis->getArgument('$redosThreshold'));
        $this->assertFalse($analysis->getArgument('$redosEnabled'));
        $lint = $container->getDefinition('php_regex.command.lint');
        $this->assertFalse($lint->getArgument('$checkComplexity'));
        $this->assertSame([
            'digits' => true,
            'ranges' => true,
            'canonicalize_char_classes' => true,
            'possessive' => false,
            'factorize' => false,
            'min_quantifier_count' => 4,
            'verify_with_automata' => true,
            'simplify' => true,
        ], $lint->getArgument('$defaultOptimizations'));
        $compare = $container->getDefinition('php_regex.command.compare');
        $this->assertSame('hopcroft', $compare->getArgument('$defaultMinimizer'));
        $this->assertSame('subset_indexed', $compare->getArgument('$defaultDeterminizer'));

        $this->assertTrue($container->hasDefinition('php_regex.regex'));
        $this->assertTrue($container->hasDefinition('php_regex.extractor'));
        $this->assertTrue($container->hasDefinition('php_regex.command.lint'));
        $this->assertTrue($container->hasDefinition('php_regex.pattern_source.twig'));
        $this->assertTrue($container->getDefinition('php_regex.pattern_source.twig')->hasTag('php_regex.pattern_source'));
    }

    /**
     * regex:lint reads patterns with the bundle's settings, never with its
     * target or its runtime validation: the target is the project's, and
     * only the running PHP can validate at run time. The patterns the
     * ReDoS analysis skips go to the analysis, never to the parser.
     */
    #[Test]
    public function test_the_lint_command_takes_the_settings_patterns_are_read_with(): void
    {
        $container = BundleContainer::builder();

        BundleContainer::extension()->load([[]], $container);

        $regexOptions = $container->getDefinition('php_regex.command.lint')->getArgument('$regexOptions');
        $this->assertIsArray($regexOptions);
        $this->assertSame(['max_pattern_length', 'max_lookbehind_length', 'cache'], array_keys($regexOptions));
    }

    /**
     * regex:explain, regex:compare and regex:transpile are console commands
     * of the bundle, each judging for the target lint judges for.
     */
    #[Test]
    public function test_load_registers_the_explain_compare_and_transpile_commands(): void
    {
        $container = BundleContainer::builder();

        BundleContainer::extension()->load([[]], $container);

        foreach (['explain' => ExplainCommand::class, 'compare' => CompareCommand::class, 'transpile' => TranspileCommand::class] as $name => $class) {
            $definition = $container->getDefinition('php_regex.command.'.$name);
            $this->assertSame($class, $definition->getClass());
            $this->assertTrue($definition->hasTag('console.command'));
            $target = $definition->getArgument('$target');
            $this->assertInstanceOf(Reference::class, $target);
            $this->assertSame('php_regex.console.target', (string) $target);
        }
    }

    /**
     * The target of explain, compare and transpile is lint's: the same
     * settings, read from the same place.
     */
    #[Test]
    public function test_the_console_target_takes_the_settings_lint_takes(): void
    {
        $container = BundleContainer::builder();

        // "C", which every machine sets: the bundle refuses a locale the
        // machine lacks before the target is declared.
        BundleContainer::extension()->load([['php_version' => '>=8.2', 'pcre_version' => '10.42', 'locale' => 'C']], $container);

        $target = $container->getDefinition('php_regex.console.target');
        $lint = $container->getDefinition('php_regex.command.lint');
        $this->assertSame(ApplicationTarget::class, $target->getClass());
        foreach (['$regexOptions', '$phpVersion', '$pcreVersion', '$locale', '$projectDir'] as $argument) {
            $this->assertSame($lint->getArgument($argument), $target->getArgument($argument), $argument);
        }
        $this->assertSame('>=8.2', $target->getArgument('$phpVersion'));
        $this->assertSame('C', $target->getArgument('$locale'));
    }

    /**
     * The ValidRegex constraint is judged with the bundle's Regex service,
     * found by the validator under the validator's class name.
     */
    #[Test]
    public function test_load_registers_the_valid_regex_validator(): void
    {
        $container = BundleContainer::builder();

        BundleContainer::extension()->load([[]], $container);

        $definition = $container->getDefinition(ValidRegexValidator::class);
        $this->assertTrue($definition->hasTag('validator.constraint_validator'));
        $regex = $definition->getArgument('$regex');
        $this->assertInstanceOf(Reference::class, $regex);
        $this->assertSame('php_regex.regex', (string) $regex);
    }

    #[Test]
    public function test_load_sets_custom_extractor_alias(): void
    {
        $container = BundleContainer::builder();

        $extension = BundleContainer::extension();
        $extension->load([[
            'extractor_service' => 'my_custom_extractor',
        ]], $container);

        $this->assertSame('my_custom_extractor', (string) $container->getAlias('php_regex.extractor.instance'));
        // The interface is internal: the application autowires no extractor.
        $this->assertFalse($container->hasAlias(ExtractorInterface::class));
    }

    #[Test]
    public function test_build_cache_definition_uses_pool(): void
    {
        $extension = new PHPRegexSymfonyBundle();
        $reflection = new \ReflectionClass($extension);
        $method = $reflection->getMethod('buildCacheDefinition');

        /** @var Definition $definition */
        $definition = $method->invoke($extension, [
            'cache' => [
                'pool' => 'cache.pool',
                'directory' => null,
                'prefix' => 'regex_',
            ],
        ]);

        $this->assertSame(PsrCacheAdapter::class, $definition->getClass());
        $argument = $definition->getArgument(0);
        $this->assertInstanceOf(Reference::class, $argument);
        $this->assertSame('cache.pool', $argument->__toString());
    }

    #[Test]
    public function test_create_extractor_definition_falls_back_when_php_parser_missing(): void
    {
        DependencyInjectionFunctionOverrides::$classExistsResult = false;

        $extension = new PHPRegexSymfonyBundle();
        $reflection = new \ReflectionClass($extension);
        $method = $reflection->getMethod('createExtractorDefinition');

        /** @var Definition $definition */
        $definition = $method->invoke($extension, ['interop' => [], 'functions' => []]);

        $this->assertSame(TokenBasedExtractionStrategy::class, $definition->getClass());
    }
}
