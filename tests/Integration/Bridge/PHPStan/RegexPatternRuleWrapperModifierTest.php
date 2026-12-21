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

use PHPRegex\PHPStan\RegexPatternArgumentRule;
use PHPRegex\PHPStan\RegexPatternRule;
use PHPRegex\Tests\Support\EngineProbe;
use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Nette's utf8: true appends "u" to the pattern, as `regex lint` reads it:
 * the pattern is judged with it, a pattern the engine then refuses is
 * reported here, where no other rule sees the "u", and a utf8 argument
 * that is neither true nor false leaves the pattern unjudged.
 *
 * @extends RuleTestCase<RegexPatternRule>
 */
final class RegexPatternRuleWrapperModifierTest extends RuleTestCase
{
    private const FIXTURE = __DIR__.'/Fixtures/WrapperModifierFixture.php';

    #[Test]
    public function test_the_modifier_a_wrapper_call_appends_is_read(): void
    {
        // The oracle: the running engine refuses the bytes under u alone, and
        // the code point without it alone.
        $this->assertNotNull(self::refusal("/a\xff/u"));
        $this->assertNull(self::refusal("/a\xff/"));
        $this->assertNull(self::refusal('/\x{100}/u'));
        $this->assertNotNull(self::refusal('/\x{100}/'));

        $this->assertSame([
            [26, RegexPatternArgumentRule::IDENTIFIER_INVALID],
            [29, RegexPatternArgumentRule::IDENTIFIER_INVALID],
            [31, RegexPatternArgumentRule::IDENTIFIER_INVALID],
            [32, RegexPatternRule::IDENTIFIER_REDOS],
            [33, RegexPatternArgumentRule::IDENTIFIER_INVALID],
            [36, RegexPatternRule::IDENTIFIER_REDOS],
        ], $this->reported());
    }

    #[Test]
    public function test_a_pattern_refused_under_the_appended_modifier_names_the_engine_error(): void
    {
        // The oracle: the engine's own words for the pattern with its u.
        $refusal = (string) self::refusal("/a\xff/u");
        $this->assertStringStartsWith('UTF-8 error: ', $refusal);

        $messages = array_map(
            static fn (Error $error): string => $error->getMessage(),
            array_values(array_filter($this->gatherAnalyserErrors([self::FIXTURE]), static fn (Error $error): bool => 26 === $error->getLine())),
        );

        $this->assertSame(['Regex pattern is invalid: '.$refusal.'.'], $messages);
    }

    protected function getRule(): Rule
    {
        return new RegexPatternRule(config: [
            'checks' => [
                'lint' => ['enabled' => false],
                'redos' => ['enabled' => true, 'threshold' => 'low'],
                'optimizations' => ['enabled' => false],
            ],
        ]);
    }

    /**
     * The oracle: the running engine's own words when it refuses the
     * pattern, null when it compiles it.
     */
    private static function refusal(string $pattern): ?string
    {
        // Through a handler: PHPUnit 10.5 leaves error_get_last() empty
        // after a suppressed warning.
        $warning = EngineProbe::warning($pattern);

        return null === $warning ? null : str_replace('preg_match(): Compilation failed: ', '', $warning);
    }

    /**
     * @return list<array{int, string|null}>
     */
    private function reported(): array
    {
        $errors = array_map(
            static fn (Error $error): array => [(int) $error->getLine(), $error->getIdentifier()],
            $this->gatherAnalyserErrors([self::FIXTURE]),
        );
        sort($errors);

        return $errors;
    }
}
