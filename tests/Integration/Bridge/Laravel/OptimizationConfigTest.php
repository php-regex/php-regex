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

namespace PHPRegex\Tests\Integration\Bridge\Laravel;

use PHPRegex\Laravel\Command\LintCommand;
use PHPRegex\Laravel\PHPRegexServiceProvider;
use PHPRegex\Optimizer\OptimizerOptions;
use PHPRegex\Parser\Exception\InvalidRegexOptionException;
use PHPUnit\Framework\Attributes\Test;

/**
 * The optimizer options of config/php-regex.php, optimizations.options,
 * reach the optimizer under the names the config gives them: in 1.x only
 * digits, word and ranges did, the snake_case ones were dropped on the way.
 */
final class OptimizationConfigTest extends LaravelTestCase
{
    #[Test]
    public function test_every_config_key_reaches_the_optimizer(): void
    {
        $options = $this->optionsFrom([
            'digits' => false,
            'ranges' => false,
            'canonicalize_char_classes' => false,
            'possessive' => true,
            'factorize' => true,
            'min_quantifier_count' => 3,
        ]);

        $this->assertEquals(new OptimizerOptions(digits: false, ranges: false, canonicalizeCharClasses: false, possessive: true, factorize: true, minQuantifierCount: 3), $options);
    }

    #[Test]
    public function test_lint_checks_a_rewrite_with_the_automata_unless_told_otherwise(): void
    {
        $this->assertTrue($this->optionsFrom([])->verifyWithAutomata);
        $this->assertFalse($this->optionsFrom(['verify_with_automata' => false])->verifyWithAutomata);
        $this->assertFalse($this->optionsFrom(['simplify' => false])->simplify);
    }

    #[Test]
    public function test_an_unknown_config_key_is_refused(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('Unknown optimizer option "canonicalizeCharClasses"');

        $this->optionsFrom(['canonicalizeCharClasses' => false]);
    }

    #[Test]
    public function test_word_is_refused_as_an_unknown_key(): void
    {
        $this->expectException(InvalidRegexOptionException::class);
        $this->expectExceptionMessageIsOrContains('Unknown optimizer option "word"');

        $this->optionsFrom(['word' => true]);
    }

    protected function getPackageProviders($app): array
    {
        return [
            PHPRegexServiceProvider::class,
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function optionsFrom(array $config): OptimizerOptions
    {
        $command = $this->application()->make(LintCommand::class);
        $this->assertInstanceOf(LintCommand::class, $command);

        $options = (new \ReflectionClass($command))->getMethod('normalizeOptimizations')->invoke($command, $config);
        $this->assertInstanceOf(OptimizerOptions::class, $options);

        return $options;
    }
}
