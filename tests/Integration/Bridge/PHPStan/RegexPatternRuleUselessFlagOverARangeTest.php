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

namespace PHPRegex\Tests\Integration\Bridge\PHPStan;

use PHPRegex\PHPStan\RegexPatternRule;
use PHPStan\Analyser\Error;
use PHPStan\Php\PhpVersion;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A flag is reported as useless only when each PHP version the call is judged
 * for finds it useless, as `regex lint` reports it: the lowest version alone
 * does not tell.
 *
 * @extends RuleTestCase<RegexPatternRule>
 *
 * @phpstan-import-type ConfigArray from RegexPatternRule
 */
final class RegexPatternRuleUselessFlagOverARangeTest extends RuleTestCase
{
    /**
     * A digit, then "\xE9", which i folds with "\xC9" from PCRE2 10.35.
     */
    private const FOLDS_LATER = '/(*UCP)[0-9]\xE9/i';

    /**
     * @var ConfigArray
     */
    private array $config = [];

    /**
     * @param list<string> $expected each finding, after its line
     */
    #[Test]
    #[DataProvider('provideNamedVersions')]
    public function test_a_flag_is_useless_only_when_no_version_judged_reads_it(string $phpVersion, array $expected): void
    {
        // The engine that runs the tests is past 10.35: it reads the i of
        // the first pattern, and nothing in the other one.
        $this->assertSame([1, 0], [preg_match(self::FOLDS_LATER, "1\xC9"), preg_match('/(*UCP)[0-9]\xE9/', "1\xC9")]);
        foreach (['1_', '_', '11', "\n1_", ''] as $subject) {
            $this->assertSame(preg_match('/[0-9]_/', $subject), preg_match('/[0-9]_/i', $subject), $subject);
        }

        $this->config = ['phpVersion' => $phpVersion, 'checks' => ['lint' => ['enabled' => true]]];

        $found = array_map(
            static fn (Error $error): string => \sprintf('%d %s', $error->getLine(), $error->getIdentifier()),
            $this->gatherAnalyserErrors([__DIR__.'/Fixtures/UselessFlagOverARangeFixture.php']),
        );

        $this->assertSame($expected, $found);
    }

    /**
     * @return iterable<string, array{phpVersion: string, expected: list<string>}>
     */
    public static function provideNamedVersions(): iterable
    {
        yield 'a range whose later versions read the flag' => ['phpVersion' => '>=7.4', 'expected' => ['25 regex.lint.flag.useless.i', '27 regex.lint.flag.useless.i']];
        yield 'the series judged with the PCRE2 that does not read it' => ['phpVersion' => '~7.4.0', 'expected' => ['24 regex.lint.flag.useless.i', '25 regex.lint.flag.useless.i', '27 regex.lint.flag.useless.i']];
        yield 'versions that all read it' => ['phpVersion' => '>=8.0', 'expected' => ['25 regex.lint.flag.useless.i']];
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: $this->config, phpVersion: new PhpVersion(70400), phpVersionRange: null, reflectionProvider: $this->createReflectionProvider());
    }
}
