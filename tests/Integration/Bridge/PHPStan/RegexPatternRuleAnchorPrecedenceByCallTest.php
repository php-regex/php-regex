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
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Two alternatives anchored on one side each, "^<|>$", are reported where
 * the call matches, as `regex lint` reports them, and not where it replaces
 * or splits, which strips, or cuts at, either end as meant. An alternative
 * anchored on neither side is reported in every call.
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleAnchorPrecedenceByCallTest extends RuleTestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/AnchorPrecedenceByCallFixture.php';

    #[Test]
    public function test_the_finding_speaks_where_the_call_matches(): void
    {
        // Oracle, PHP 8.4 / PCRE2 10.49: a test matches a subject opening
        // with "<" alone, a replacement strips both ends, a split cuts there.
        $this->assertSame(1, preg_match('/^<|>$/', '<abc'));
        $this->assertSame('a', preg_replace('/^<|>$/', '', '<a>'));
        $this->assertSame(['', 'a>'], preg_split('/^<|>$/', '<a>', 2));
        $this->assertSame('xx', preg_replace('/^a|b/', '', 'xbx'));

        $lines = array_map(
            static fn (Error $error): string => ($error->getLine() ?? '').' '.$error->getMessage(),
            array_values(array_filter(
                $this->gatherAnalyserErrors([self::FIXTURE]),
                static fn (Error $error): bool => 'regex.lint.anchor.alternationPrecedence' === $error->getIdentifier(),
            )),
        );
        sort($lines);

        $both = 'An anchor holds for its own alternative only: "^<" matches whatever follows it, and ">$" whatever precedes it.';
        $this->assertSame([
            '22 '.$both,
            '23 '.$both,
            '24 '.$both,
            '31 '.$both,
            '32 An anchor holds for its own alternative only: "b" matches anywhere in the subject.',
        ], $lines);
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'checks' => [
                'lint' => ['enabled' => true],
                'redos' => ['enabled' => false],
                'optimizations' => ['enabled' => false],
            ],
        ]);
    }
}
