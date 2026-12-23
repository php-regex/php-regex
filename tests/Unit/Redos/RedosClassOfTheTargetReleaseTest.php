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

namespace PHPRegex\Tests\Unit\Redos;

use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Redos\RedosSeverity;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two branches of a repeat that share a character backtrack
 * exponentially, and which characters they share is the target's release
 * reading: under UCP "\w" takes "\u{301}" from PCRE2 10.43 alone, and
 * under i "\p{Lu}" takes "a" from 10.45 alone, where a branch read
 * case-sensitively takes it on every release.
 *
 * Engine: the subject on PCRE2 10.42 (php:8.3), 10.44 (php:8.4) and 10.50
 * (PHP 8.4 on macOS); the running engine checks the rows of the releases
 * it reads alike.
 */
final class RedosClassOfTheTargetReleaseTest extends TestCase
{
    #[Test]
    #[DataProvider('provideRows')]
    public function test_the_branches_of_a_repeat_share_what_the_release_of_the_target_reads(string $pattern, string $subject, PcreFeature $feature, string $pcre, bool $exponential): void
    {
        // Oracle: the running engine, where it reads the class as the
        // row's release does, exhausts the backtracking limit on the
        // subject, or fails it at once.
        if (PcreTarget::runtime()->supports($feature) === (new PcreTarget(\PHP_VERSION_ID, $pcre))->supports($feature)) {
            $this->assertSame($exponential ? false : 0, @preg_match($pattern, $subject), 'Oracle: '.$pattern);
            $this->assertSame($exponential ? \PREG_BACKTRACK_LIMIT_ERROR : \PREG_NO_ERROR, preg_last_error(), 'Oracle: '.$pattern);
        }

        $severity = Regex::create(['cache' => null, 'pcre_version' => $pcre])->redos($pattern)->severity;
        $label = $pattern.' on PCRE2 '.$pcre;
        if ($exponential) {
            $this->assertSame(RedosSeverity::Critical, $severity, $label);
        } else {
            $this->assertSame(RedosSeverity::Safe, $severity, $label);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, feature: PcreFeature, pcre: string, exponential: bool}>
     */
    public static function provideRows(): iterable
    {
        $marks = str_repeat("\u{301}", 30).'!';
        yield 'a word character or a mark, on 10.42' => ['pattern' => '/^(?:\w|\x{301})+$/u', 'subject' => $marks, 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'exponential' => false];
        yield 'a word character or a mark, on 10.43' => ['pattern' => '/^(?:\w|\x{301})+$/u', 'subject' => $marks, 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'exponential' => true];
        yield 'a word class or a mark, on 10.42' => ['pattern' => '/^(?:[[:word:]]|\x{301})+$/u', 'subject' => $marks, 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.42', 'exponential' => false];
        yield 'a word class or a mark, on 10.43' => ['pattern' => '/^(?:[[:word:]]|\x{301})+$/u', 'subject' => $marks, 'feature' => PcreFeature::UcpWordTakesMarksAndConnectors, 'pcre' => '10.43', 'exponential' => true];
        $small = str_repeat('a', 30).'!';
        yield 'a capital under i or a small letter, on 10.44' => ['pattern' => '/^(?:\p{Lu}|(?-i:a))+$/iu', 'subject' => $small, 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.44', 'exponential' => false];
        yield 'a capital under i or a small letter, on 10.45' => ['pattern' => '/^(?:\p{Lu}|(?-i:a))+$/iu', 'subject' => $small, 'feature' => PcreFeature::CaselessCasePropertiesMatchCasedLetters, 'pcre' => '10.45', 'exponential' => true];
    }
}
