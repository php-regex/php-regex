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
use PHPRegex\Linter\Rule\OverlappingAlternationRule;
use PHPRegex\Parser\PcreFeature;
use PHPRegex\Parser\PcreTarget;
use PHPRegex\Toolkit\Regex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two branches of a repeat overlap where the target's release reads a
 * character in both: under UCP "\w" takes "\u{301}" and "[[:xdigit:]]"
 * takes "\u{FF10}" from PCRE2 10.43 alone, and under i "\p{Lu}" takes "a"
 * from 10.45 alone, whatever release runs.
 *
 * Engine: whether each branch matches the character, "/^(?:branch)$/", on
 * PCRE2 10.42 (php:8.3), 10.44 (php:8.4) and 10.50 (PHP 8.4 on macOS); the
 * running engine checks the rows of the releases it reads alike.
 */
final class AlternationOverlapOfTheTargetReleaseTest extends TestCase
{
    private const ID = 'regex.lint.overlap.charset';

    /**
     * @param array{string, string} $branches
     * @param array{int, int}       $taken    whether each branch matches the character, as the
     *                                        engine of the release answers
     */
    #[Test]
    #[DataProvider('provideRows')]
    public function test_two_branches_overlap_where_the_release_of_the_target_reads_a_character_in_both(string $pattern, array $branches, string $flags, string $character, PcreFeature $feature, string $pcre, array $taken): void
    {
        $label = $pattern.' on PCRE2 '.$pcre;
        // Oracle: the running engine, where it reads the row's release
        // alike.
        if (PcreTarget::runtime()->supports($feature) === (new PcreTarget(\PHP_VERSION_ID, $pcre))->supports($feature)) {
            $answers = array_map(static fn (string $branch): int|false => preg_match('/^(?:'.$branch.')$/'.$flags, $character), $branches);
            $this->assertSame($taken, $answers, 'Oracle: '.$label);
        }

        $regex = Regex::create(['cache' => null, 'pcre_version' => $pcre]);
        $issues = (new PatternLinter($regex->target()))->analyze($regex->parse($pattern));

        $ids = array_map(static fn ($issue): string => $issue->id, $issues);
        $this->assertSame([1, 1] === $taken ? [self::ID] : [], array_values(array_intersect([OverlappingAlternationRule::ID_OVERLAP, self::ID], $ids)), $label);
    }

    /**
     * @return iterable<string, array{pattern: string, branches: array{string, string}, flags: string, character: string, feature: PcreFeature, pcre: string, taken: array{int, int}}>
     */
    public static function provideRows(): iterable
    {
        foreach ([
            'a word character or a mark' => ['/(?:\w|\x{301})+x/u', ['\w', '\x{301}'], 'u', "\u{301}", PcreFeature::UcpWordTakesMarksAndConnectors, '10.42', '10.43'],
            'a POSIX hex digit or a fullwidth zero' => ['/(?:[[:xdigit:]]|\x{FF10})+x/u', ['[[:xdigit:]]', '\x{FF10}'], 'u', "\u{FF10}", PcreFeature::UcpHexDigitTakesFullwidthForms, '10.42', '10.43'],
            'a capital under i or a small letter' => ['/(?:\p{Lu}|(?-i:a))+x/iu', ['\p{Lu}', '(?-i:a)'], 'iu', 'a', PcreFeature::CaselessCasePropertiesMatchCasedLetters, '10.44', '10.45'],
        ] as $name => [$pattern, $branches, $flags, $character, $feature, $before, $from]) {
            yield $name.', on '.$before => ['pattern' => $pattern, 'branches' => $branches, 'flags' => $flags, 'character' => $character, 'feature' => $feature, 'pcre' => $before, 'taken' => [0, 1]];
            yield $name.', on '.$from => ['pattern' => $pattern, 'branches' => $branches, 'flags' => $flags, 'character' => $character, 'feature' => $feature, 'pcre' => $from, 'taken' => [1, 1]];
        }
    }
}
