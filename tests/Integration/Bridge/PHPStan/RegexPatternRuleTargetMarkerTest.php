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

use PHPRegex\Parser\RegexParser;
use PHPRegex\PHPStan\RegexPatternRule;
use PHPRegex\Tests\Support\PcreRule;
use PHPStan\Php\PhpVersion;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * "@regex-target" narrows the versions of PHPStan's range a call is
 * judged for, as in `regex lint`, and with a guard on PHP_VERSION_ID the
 * versions both keep: a marker that keeps none leaves its calls unjudged,
 * a malformed one judges them for the whole range, and two over a call
 * leave it the versions both keep. What the engine running
 * the analysis refuses is PHPStan's to report, never the rule's.
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleTargetMarkerTest extends RuleTestCase
{
    use PcreRule;

    #[Test]
    public function test_a_marker_narrows_the_versions_a_call_is_judged_for(): void
    {
        $isRead = false !== @preg_match('/(?a)\d+/', '');
        // From 8.5 on PHP lets no "\K" stand in a lookbehind.
        $this->assertSame(\PHP_VERSION_ID < 80500, false !== @preg_match('/(?<=a\Kb)c/', 'abc'));
        $this->requiresBundledPcre2Within(80200, 80700, __FUNCTION__);
        $refused = [];
        foreach ([[25, '/(?a)\d+/', '8.2', '10.40'], [29, '/(?a)\d+/', '8.2', '10.40'], [48, '/(?a)\d+/', '8.2', '10.40'], [51, '/(?<=a\Kb)c/', '8.5', '10.44']] as [$line, $pattern, $php, $pcre]) {
            $refusal = RegexParser::create(['php_version' => $php, 'pcre_version' => $pcre, 'runtime_pcre_validation' => false])->validate($pattern);
            $this->assertFalse($refusal->isValid);
            $reason = explode("\n", (string) $refusal->error)[0];
            if (48 < $line ? \PHP_VERSION_ID < 80500 : $isRead) {
                $refused[] = [
                    \sprintf('Regex pattern is invalid for PHP %s with PCRE2 %s: %s', $php, $pcre, $reason.(str_ends_with($reason, '.') ? '' : '.')),
                    $line,
                    ...(null === $refusal->hint || '' === $refusal->hint ? [] : [$refusal->hint]),
                ];
            }
        }

        $this->analyse([__DIR__.'/Fixtures/TargetMarkerFixture.php'], $refused);
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(phpVersion: new PhpVersion(80200), phpVersionRange: ['min' => 80200, 'max' => 80599], reflectionProvider: $this->createReflectionProvider());
    }
}
