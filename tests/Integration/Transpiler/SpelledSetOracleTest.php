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
use PHPRegex\Parser\PcreTarget;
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
     * and the versions from Unicode 16 agree on those up to it, but for
     * U+0295, a letter without case from Unicode 17, and U+0320, a mark of
     * Latin in Unicode 16 only.
     */
    private const LAST_OF_EVERY_UNICODE = 0x052F;

    private const MOVED = [0x0295, 0x0320];

    /**
     * Characters every set is asked about: letters past ASCII, those that
     * fold to an ASCII one or that JavaScript folds and PCRE does not, and
     * a fullwidth letter.
     */
    private const TELLING = [0xAA, 0xB5, 0xE9, 0x130, 0x131, 0x17F, 0x345, 0x3B9, 0x4E2D, 0x212A, 0xFF21, 0x10400];

    private const POSIX_CLASSES = ['alnum', 'alpha', 'ascii', 'blank', 'cntrl', 'digit', 'graph', 'lower', 'print', 'punct', 'space', 'upper', 'word', 'xdigit'];

    private const PATTERNS_OF_BYTES = [
        '/[\x80-\xFF]+/',
        '/[\x80-\xFF]*/',
        '/[a\x80-\xFF]+?a/',
        '/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/D',
        '/\$([a-z_\x80-\xff][\w\x80-\xff]*)/i',
        '/\b([\w\x80-\xff]+)\b/',
        '/"(?:\\\\.|[^"\\\\]|[\x80-\xFF])*"/',
        '/(?:\\\\[a-z\x80-\xFF]+)+/i',
        '/[k\x80-\xFF]+/i',
        '/^[^k\x80-\xFF]+/i',
        '/^[^"\x80-\xFF]*[\x80-\xFF]+[^"\x80-\xFF]/',
        '/(a|[\x80-\xFF]+)?[^\x00-\xFF]?a/',
        '/^\xEF\xBB\xBF/',
        '/\xC3\xA9[\x80-\xFF]*|\xF0\x9F\x98\x80/',
        '/[\x00-\xFF]+a/',
        '/[\x80-\xFF]+\p{Nd}/',
        '/\p{Nd}*[\x80-\xFF]++/',
        '/\p{Pd}[\x80-\xFF]+/',
        '/[\x80-\xFF]+\p{Ps}|\p{Pc}a/',
        '/[\x80-\xFF]+\P{Nd}*a/',
        '/^\P{Nd}*1[\x80-\xFF]*/i',
        '/[\p{Nd}\x80-\xFF]+\p{Nd}/',
        '/([^\p{Nd}\x80-\xFF]+)[\x80-\xFF]+[\p{Nd}_]?/',
        '/[\x80-\xFF]+[^\p{Nd}k]*/i',
        '/^[^\p{Pc}\x80-\xFF]+\P{Pc}*$/',
    ];

    /**
     * Those that name a binary property, which PCRE2 10.39 does not know.
     */
    private const PATTERNS_OF_BYTES_FROM_PCRE2_10_40 = [
        '/[\x80-\xFF]+a\p{ASCII}/',
        '/\p{ASCII}+[\x80-\xFF]+/i',
    ];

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
        // PCRE2 10.39 has no name for the script alone beside its extensions.
        $script = PcreTarget::runtime()->pcreAtLeast('10.40') ? ['\p{sc:Han}'] : [];
        foreach (['\p{Zs}', '\P{Zs}', '\p{Cc}', '\p{Co}', '\p{Pd}', '\p{Nd}', '\p{Any}', '\p{Han}', '\P{Han}', ...$script, '\p{Cyrillic}', '\p{Greek}', '[\p{Latin}\p{Greek}\p{Cyrillic}]', '[^\p{Hiragana}\p{Katakana}_]', '[\p{Hebrew}\w]', '[\p{Zs}[:alpha:]-]', '[^\p{Zs}\S]', '[\p{Cc}k]'] as $set) {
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
     * JavaScript folds what a property holds under iu, and PCRE does not: a
     * set that reads otherwise for it is refused, or named in a warning with
     * the characters.
     */
    #[Test]
    public function test_a_property_takes_what_pcre_takes_in_javascript(): void
    {
        $sets = [];
        // PCRE2 10.39 has no name for a binary property.
        $binary = PcreTarget::runtime()->pcreAtLeast('10.40') ? ['\p{ID_Start}', '\p{ID_Continue}', '\p{Uppercase}'] : [];
        foreach (['\p{L}', '\P{L}', '[^\p{L}_]', '\p{N}', '\p{P}', '\p{Mn}', '\p{Greek}', '\P{Greek}', '\p{Latin}', '\p{Cyrillic}', '\p{Cherokee}', '[\p{Han}k]', ...$binary, '\w', '\W', '[^\W\d]', '[\W\x{B5}]'] as $set) {
            foreach (['u', 'iu'] as $flags) {
                $sets[] = [$set, $flags];
            }
        }

        [$asked, $refused] = $this->compare('javascript', $sets, self::LAST_OF_EVERY_UNICODE);

        $this->assertGreaterThan(5000, $asked);
        $this->assertSame([] === $binary ? [] : [['\p{Uppercase}', 'iu']], $refused);
    }

    /**
     * Without u a class with bytes above 0x7F in it is written where PCRE
     * takes the characters of a UTF-8 text whole: the match and its groups
     * are the same, counted in characters.
     */
    #[Test]
    #[DataProvider('provideTargets')]
    public function test_a_class_of_bytes_takes_the_characters_pcre_takes(string $target): void
    {
        $engine = self::engine($target);
        $this->assertTrue($engine->isAvailable(), 'The '.$engine->name.' oracle needs its engine.');
        $this->assertNull($engine->buildError());

        $characters = ['a', 'k', '1', '_', '\\', '"', ' ', 'é', 'ж', '漢', '😀', "\u{212A}", "\u{663}", "\u{2014}", "\u{300C}"];
        $subjects = ['', 'café', '$été_1', 'un "é\\"漢" !', 'é😀é', "\u{FEFF}a", '1ж', '\\Å\\b1'];
        foreach ($characters as $first) {
            foreach ($characters as $second) {
                array_push($subjects, $first, $first.$second, $first.$second.'a', 'é'.$first.$second, $first.'漢'.$second);
            }
        }

        $subjects = array_values(array_unique($subjects));
        $whole = 'html_pattern' === $target;
        $cases = [];
        $patterns = [...self::PATTERNS_OF_BYTES, ...(PcreTarget::runtime()->pcreAtLeast('10.40') ? self::PATTERNS_OF_BYTES_FROM_PCRE2_10_40 : [])];
        foreach ($patterns as $pattern) {
            $result = Regex::create()->transpile($pattern, $target);
            $cases[] = ['pattern' => $result->pattern, 'flags' => $whole ? 'v' : $result->flags, 'whole' => $whole, 'subjects' => array_map(static fn (string $subject): array => [$subject, 0], $subjects)];
        }

        $differing = [];
        foreach ($engine->run($cases) as $index => $outcome) {
            $pattern = $patterns[$index];
            $this->assertNull($outcome['error'], $pattern.' for '.$target);
            foreach ($subjects as $at => $subject) {
                $expected = 1 === preg_match($pattern, $subject, $matches, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL)
                    ? array_map(static fn (array $group): ?array => null === $group[0] ? null : [self::length($target, substr($subject, 0, $group[1])), self::length($target, substr($subject, 0, $group[1] + \strlen($group[0])))], $matches)
                    : null;
                $found = $outcome['results'][$at];
                if ($whole ? (null === $expected) !== (null === $found) : $expected !== $found) {
                    $differing[] = $pattern.' as '.$cases[$index]['pattern'].' on '.$subject.': '.json_encode([$expected, $found]);
                }
            }
        }

        $this->assertSame([], \array_slice($differing, 0, 20), \count($differing).' differ');
    }

    /**
     * @return iterable<string, array{target: string}>
     */
    public static function provideTargets(): iterable
    {
        yield 'javascript' => ['target' => 'javascript'];
        yield 'html_pattern' => ['target' => 'html_pattern'];
        yield 'python' => ['target' => 'python'];
        yield 'go' => ['target' => 'go'];
        yield 'rust' => ['target' => 'rust'];
    }

    /**
     * How long a text is to the target: JavaScript counts the units of
     * UTF-16 without a flag, the others characters.
     */
    private static function length(string $target, string $text): int
    {
        return 'javascript' === $target ? intdiv(\strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) : mb_strlen($text, 'UTF-8');
    }

    private static function engine(string $target): TargetEngine
    {
        return match ($target) {
            'python' => TargetEngine::python(),
            'go' => TargetEngine::go(),
            'rust' => TargetEngine::rust(),
            default => TargetEngine::node(),
        };
    }

    /**
     * @param list<array{string, string}> $sets
     *
     * @return array{int, list<array{string, string}>} how many characters were asked about, and the sets refused
     */
    private function compare(string $target, array $sets, int $last): array
    {
        $engine = self::engine($target);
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
            $folded = array_filter($result->warnings, static fn (string $warning): bool => str_contains($warning, 'JavaScript folds the case of what'));
            $patterns[] = [$pattern, $subjects, implode("\n", $folded)];
            $cases[] = ['pattern' => $result->pattern, 'flags' => $whole ? 'v' : $result->flags, 'whole' => $whole, 'subjects' => $subjects];
        }

        $differing = [];
        foreach ($engine->run($cases) as $index => $outcome) {
            [$pattern, $subjects, $named] = $patterns[$index];
            $this->assertNull($outcome['error'], $pattern.' for '.$target);
            foreach ($subjects as $at => [$subject]) {
                if ((1 === preg_match($pattern, $subject)) !== (null !== $outcome['results'][$at]) && !str_contains($named, \sprintf('U+%04X', mb_ord($subject, 'UTF-8')))) {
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
                if ($edge <= $last && !\in_array($edge, self::MOVED, true) && ($edge < 0xD800 || $edge > 0xDFFF)) {
                    $characters[] = $edge;
                }
            }
        }

        return array_values(array_unique($characters));
    }
}
