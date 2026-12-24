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

namespace PHPRegex\Tests\Integration\Transpiler;

use PHPRegex\Parser\Hir\ClassSetProvider;
use PHPRegex\Tests\Integration\Transpiler\Oracle\TargetEngine;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A set the target has no name for is written out: every character at the
 * edge of a range PCRE takes, and the one on each side of it, is asked of
 * preg_match() and of the engine, and both must give the same answer.
 *
 * The engines are those of the transpiler oracle, and the test runs with
 * it:
 *
 *     tools/phpunit/vendor/bin/phpunit --group transpiler-oracle
 */
#[Group('transpiler-oracle')]
final class SpelledSetOracleTest extends TestCase
{
    /**
     * A set written with the properties of the target follows its version
     * of Unicode, not PCRE's: no edge past this character is asked about,
     * and the versions agree on those up to it, but for U+0295, a letter
     * without case from Unicode 17.
     */
    private const LAST_OF_EVERY_UNICODE = 0x052F;

    private const MOVED = 0x0295;

    /**
     * Characters every set is asked about: letters past ASCII, those that
     * fold to an ASCII one or that JavaScript folds and PCRE does not, and
     * a fullwidth letter.
     */
    private const TELLING = [0xAA, 0xB5, 0xE9, 0x130, 0x131, 0x17F, 0x345, 0x3B9, 0x4E2D, 0x212A, 0xFF21, 0x10400];

    private const POSIX_CLASSES = ['alnum', 'alpha', 'ascii', 'blank', 'cntrl', 'digit', 'graph', 'lower', 'print', 'punct', 'space', 'upper', 'word', 'xdigit'];

    /**
     * @param list<string> $refusedUnderU the classes the target has no way to write under u
     */
    #[Test]
    #[DataProvider('providePosixTargets')]
    public function test_a_posix_class_takes_what_pcre_takes(string $target, array $refusedUnderU): void
    {
        $sets = [];
        foreach (self::POSIX_CLASSES as $name) {
            foreach (['[[:'.$name.':]]', '[[:^'.$name.':]]', '[^[:'.$name.':]]', '[a[:^'.$name.':]]', '[^[:'.$name.':]a]'] as $set) {
                foreach (['', 'i', 'u', 'iu'] as $flags) {
                    $sets[] = [$set, $flags];
                }
            }
        }

        [$asked, $refused] = $this->compare($target, $sets, self::LAST_OF_EVERY_UNICODE);

        $this->assertGreaterThan(20000, $asked);
        $this->assertSame([], array_values(array_filter($refused, static fn (array $set): bool => !str_contains($set[1], 'u'))), 'refused without u');
        $this->assertSame($refusedUnderU, array_values(array_filter(self::POSIX_CLASSES, static fn (string $name): bool => \in_array(['[[:'.$name.':]]', 'u'], $refused, true))));
    }

    /**
     * @return iterable<string, array{target: string, refusedUnderU: list<string>}>
     */
    public static function providePosixTargets(): iterable
    {
        yield 'javascript' => ['target' => 'javascript', 'refusedUnderU' => ['graph', 'print', 'xdigit']];
        yield 'html_pattern' => ['target' => 'html_pattern', 'refusedUnderU' => ['graph', 'print', 'xdigit']];
        yield 'python' => ['target' => 'python', 'refusedUnderU' => ['alnum', 'alpha', 'graph', 'lower', 'print', 'punct', 'upper', 'word', 'xdigit']];
        yield 'go' => ['target' => 'go', 'refusedUnderU' => ['graph', 'print', 'xdigit']];
        yield 'rust' => ['target' => 'rust', 'refusedUnderU' => ['graph', 'print', 'xdigit']];
    }

    /**
     * The ranges are PCRE's own: every edge of theirs is asked about.
     */
    #[Test]
    public function test_a_property_takes_what_pcre_takes_in_python(): void
    {
        $sets = [];
        foreach (['\p{Zs}', '\P{Zs}', '\p{Cc}', '\p{Co}', '\p{Pd}', '\p{Nd}', '\p{Any}', '\p{Han}', '\P{Han}', '\p{sc:Han}', '\p{Cyrillic}', '\p{Greek}', '[\p{Latin}\p{Greek}\p{Cyrillic}]', '[^\p{Hiragana}\p{Katakana}_]', '[\p{Hebrew}\w]', '[\p{Zs}[:alpha:]-]', '[^\p{Zs}\S]', '[\p{Cc}k]'] as $set) {
            foreach (['', 'u', 'iu'] as $flags) {
                $sets[] = [$set, $flags];
            }
        }

        [$asked, $refused] = $this->compare('python', $sets, 0x10FFFF);

        $this->assertGreaterThan(8000, $asked);
        $this->assertNotContains(['[\p{Latin}\p{Greek}\p{Cyrillic}]', 'u'], $refused);
        // Without u the bytes of a character are not the character.
        $this->assertContains(['\P{Zs}', ''], $refused);
    }

    /**
     * @param list<array{string, string}> $sets
     *
     * @return array{int, list<array{string, string}>} how many characters were asked about, and the sets refused
     */
    private function compare(string $target, array $sets, int $last): array
    {
        $engine = match ($target) {
            'python' => TargetEngine::python(),
            'go' => TargetEngine::go(),
            'rust' => TargetEngine::rust(),
            default => TargetEngine::node(),
        };
        $this->assertTrue($engine->isAvailable(), 'The '.$engine->name.' oracle needs its engine: TRANSPILER_ORACLE_NODE, TRANSPILER_ORACLE_PYTHON, TRANSPILER_ORACLE_GO and TRANSPILER_ORACLE_CARGO name other binaries.');
        $this->assertNull($engine->buildError());

        $regex = Regex::create();
        $whole = 'html_pattern' === $target;
        $asked = 0;
        $refused = [];
        $cases = [];
        $patterns = [];
        foreach ($sets as [$set, $flags]) {
            $pattern = '/^'.$set.'$/D'.$flags;

            try {
                $result = $regex->transpile($pattern, $target);
            } catch (TranspileException) {
                $refused[] = [$set, $flags];

                continue;
            }

            $unicode = str_contains($flags, 'u');
            // Without u a set past ASCII takes a byte in PCRE and a character
            // in the target, which the warning says.
            $warned = [] !== array_filter($result->warnings, static fn (string $warning): bool => str_contains($warning, 'takes one byte in PCRE and one character in this target'));
            $subjects = [];
            foreach ($warned ? range(0, 0x7F) : self::characters($set, $unicode, str_contains($flags, 'i') ? 'i' : '', $last) as $codePoint) {
                // The value of a field holds no line break.
                if ($whole && (0x0A === $codePoint || 0x0D === $codePoint)) {
                    continue;
                }

                $subjects[] = [mb_chr($codePoint, 'UTF-8'), 0];
            }

            $asked += \count($subjects);
            $patterns[] = [$pattern, $subjects];
            $cases[] = ['pattern' => $result->pattern, 'flags' => $whole ? 'v' : $result->flags, 'whole' => $whole, 'subjects' => $subjects];
        }

        $differing = [];
        foreach ($engine->run($cases) as $index => $outcome) {
            [$pattern, $subjects] = $patterns[$index];
            $this->assertNull($outcome['error'], $pattern.' for '.$target);
            foreach ($subjects as $at => [$subject]) {
                if ((1 === preg_match($pattern, $subject)) !== (null !== $outcome['results'][$at])) {
                    $differing[] = $pattern.' as '.$cases[$index]['pattern'].' on U+'.dechex(mb_ord($subject, 'UTF-8'));
                }
            }
        }

        $this->assertSame([], \array_slice($differing, 0, 20), \count($differing).' differ');

        return [$asked, $refused];
    }

    /**
     * ASCII, the telling characters, and the edges of the ranges PCRE
     * takes with their neighbours, up to the last one asked about.
     *
     * @return list<int>
     */
    private static function characters(string $set, bool $unicode, string $modifiers, int $last): array
    {
        $characters = [...range(0, 0x7F), ...self::TELLING];
        foreach (ClassSetProvider::query($set, $unicode, $modifiers)->ranges ?? [] as [$from, $to]) {
            foreach ([max(0, $from - 1), $from, $to, min(0x10FFFF, $to + 1)] as $edge) {
                if ($edge <= $last && self::MOVED !== $edge && ($edge < 0xD800 || $edge > 0xDFFF)) {
                    $characters[] = $edge;
                }
            }
        }

        return array_values(array_unique($characters));
    }
}
