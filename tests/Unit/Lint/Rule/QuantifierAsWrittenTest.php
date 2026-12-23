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

namespace PHPRegex\Tests\Unit\Lint\Rule;

use PHPRegex\Linter\PatternLinter;
use PHPRegex\Linter\Rule\RuleViolation;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Tests\Support\PcreGateLimits;
use PHPRegex\Tests\Support\PcreGates;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A message that quotes a quantifier on its own quotes it as written: the
 * lazy "?" or the possessive "+" after it is part of it, as "+?" and "++"
 * repeat otherwise than "+". A hint that writes the quantifier again keeps
 * it whole, so the rewrite it offers matches what the pattern matched.
 */
final class QuantifierAsWrittenTest extends TestCase
{
    use PcreGates;

    /**
     * @param value-of<PcreGateLimits::KNOWN_RELEASES>|null $pcre    the PCRE2 the pattern is judged for, where the running one may not read it
     * @param array{0: string, 1: string}|null              $rewrite the pattern under /u and the rewrite the hint offers, which match alike
     */
    #[Test]
    #[DataProvider('provideQuantifiersAsWritten')]
    public function test_a_message_quotes_the_quantifier_as_written(string $pattern, string $ruleId, string $message, ?string $hint = null, ?array $rewrite = null, ?string $pcre = null): void
    {
        $compiles = null === $pcre || PcreTarget::runtime()->pcreAtLeast($pcre);
        if ($compiles) {
            $this->assertNotFalse(@preg_match($pattern, ''), 'Oracle: PCRE2 compiles '.json_encode($pattern).'.');
        }

        if (null !== $rewrite) {
            foreach (['xé', 'xéé', 'xééé', 'xé!', 'x'] as $subject) {
                $this->assertSame(
                    self::found($rewrite[0], $subject),
                    self::found($rewrite[1], $subject),
                    'Oracle: '.$rewrite[1].' matches as '.$rewrite[0].' on '.json_encode($subject).'.',
                );
            }
        }

        $violations = self::violations($pattern, $ruleId, $pcre);

        $this->assertCount(1, $violations, $pattern);
        $this->assertSame($message, $violations[0]->message);
        if (null !== $hint) {
            $this->assertSame($hint, $violations[0]->hint);
        }

        // The oracle needs the PCRE2 the row is judged for.
        if (null !== $pcre) {
            $this->requiresPcre2($pcre, $pattern);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, ruleId: string, message: string, hint?: string|null, rewrite?: array{0: string, 1: string}|null, pcre?: value-of<PcreGateLimits::KNOWN_RELEASES>|null}>
     */
    public static function provideQuantifiersAsWritten(): iterable
    {
        yield 'a possessive repeat of a capture' => [
            'pattern' => '/(a)++/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'message' => 'Quantified capturing group 1 "(a)" with "++": only the last iteration\'s capture is retained.',
        ];

        yield 'a lazy repeat of a capture' => [
            'pattern' => '/(a)+?b/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'message' => 'Quantified capturing group 1 "(a)" with "+?": only the last iteration\'s capture is retained.',
        ];

        yield 'a possessive count of a capture' => [
            'pattern' => '/(a){2,}+/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'message' => 'Quantified capturing group 1 "(a)" with "{2,}+": only the last iteration\'s capture is retained.',
        ];

        // Calls with arguments are read from PCRE2 10.47.
        yield 'a possessive repeat of a capture a call returns' => [
            'pattern' => '/(a(?R(1)))*+b/',
            'ruleId' => 'regex.lint.group.quantifiedCapture',
            'message' => 'Quantified capturing group 1 "(a(?R(1)))" with "*+": only the last iteration\'s capture is retained.',
            'hint' => null,
            'rewrite' => null,
            'pcre' => '10.47',
        ];

        yield 'a possessive repeat of an assertion' => [
            'pattern' => '/x(?=a)*+b/',
            'ruleId' => 'regex.lint.quantifier.assertion',
            'message' => 'Quantifier "*+" in "(?=a)*+" at offset 1 lets the match skip the assertion, so it constrains nothing.',
        ];

        yield 'a lazy repeat of an assertion' => [
            'pattern' => '/x(?=a)*?b/',
            'ruleId' => 'regex.lint.quantifier.assertion',
            'message' => 'Quantifier "*?" in "(?=a)*?" at offset 1 lets the match skip the assertion, so it constrains nothing.',
        ];

        yield 'a possessive repeat of an item that may match nothing' => [
            'pattern' => '/x(?:a?)*+b/',
            'ruleId' => 'regex.lint.quantifier.emptyRepeat',
            'message' => 'Quantifier "*+" in "(?:a?)*+" at offset 1 repeats an item that can match the empty string: an empty iteration matches nothing more.',
        ];

        // The hint groups the character and keeps the quantifier whole: a
        // possessive or lazy repeat stays one.
        yield 'a possessive repeat of the last byte of a character' => [
            'pattern' => '/xé++/',
            'ruleId' => 'regex.lint.unicode.quantifiedMultibyteWithoutU',
            'message' => 'Quantifier "++" repeats only the last byte of "é" at offset 2 without /u.',
            'hint' => 'Add the /u flag, or group the character: (?:é)++.',
            'rewrite' => ['/xé++/u', '/x(?:é)++/'],
        ];

        yield 'a lazy repeat of the last byte of a character' => [
            'pattern' => '/xé+?/',
            'ruleId' => 'regex.lint.unicode.quantifiedMultibyteWithoutU',
            'message' => 'Quantifier "+?" repeats only the last byte of "é" at offset 2 without /u.',
            'hint' => 'Add the /u flag, or group the character: (?:é)+?.',
            'rewrite' => ['/xé+?/u', '/x(?:é)+?/'],
        ];
    }

    /**
     * What preg_match_all() finds, or false when the pattern fails.
     *
     * @return list<string>|false
     */
    private static function found(string $pattern, string $subject): array|false
    {
        if (false === @preg_match_all($pattern, $subject, $found)) {
            return false;
        }

        return $found[0];
    }

    /**
     * @param string|null $pcre the PCRE2 the pattern is judged for; the running one when null
     *
     * @return list<RuleViolation>
     */
    private static function violations(string $pattern, string $ruleId, ?string $pcre): array
    {
        $target = null === $pcre ? null : new PcreTarget(\PHP_VERSION_ID, $pcre);

        return array_values(array_filter(
            (new PatternLinter($target))->analyze(Regex::create(null === $pcre ? ['cache' => null] : ['cache' => null, 'pcre_version' => $pcre])->parse($pattern)),
            static fn (RuleViolation $violation): bool => $ruleId === $violation->id,
        ));
    }
}
