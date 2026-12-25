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

namespace PHPRegex\Tests\Unit\Transpiler;

use PHPRegex\Parser\PcreTarget;
use PHPRegex\Parser\Syntax\PropertyNameTables;
use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A POSIX class is written with the characters PCRE reads it as: ASCII
 * without u, the Unicode properties under u, which PHP compiles with UCP.
 */
final class PosixClassTest extends TestCase
{
    use PhpUnitForwardCompat;

    /**
     * The engine is asked for a character one of the two takes and the other
     * leaves out, over all it can read.
     *
     * @param string                $alike   what PCRE reads the class as, written without a POSIX class
     * @param array<string, string> $printed the class each target is given
     */
    #[Test]
    #[DataProvider('provideClasses')]
    public function test_a_posix_class_is_written_with_its_characters(string $class, string $flags, string $alike, array $printed): void
    {
        $apart = '%(?='.$class.')(?!'.$alike.').|(?!'.$class.')(?='.$alike.').%s'.$flags;
        $this->assertSame(0, preg_match($apart, self::everyCharacter(str_contains($flags, 'u'))), $class.' is '.$alike.' to PCRE');

        foreach ($printed as $target => $expected) {
            $result = Regex::create()->transpile('/^'.$class.'+/'.$flags, $target);

            $this->assertSame(('html_pattern' === $target ? '(?:' : '').'^'.$expected.'+'.('html_pattern' === $target ? ')[\s\S]*' : ''), $result->pattern, $target);
        }
    }

    /**
     * @return iterable<string, array{class: string, flags: string, alike: string, printed: array<string, string>}>
     */
    public static function provideClasses(): iterable
    {
        $everywhere = static fn (string $printed): array => ['javascript' => $printed, 'python' => $printed];

        yield 'letters and digits' => ['class' => '[[:alnum:]]', 'flags' => '', 'alike' => '[0-9A-Za-z]', 'printed' => $everywhere('[0-9A-Za-z]')];
        yield 'letters' => ['class' => '[[:alpha:]]', 'flags' => '', 'alike' => '[A-Za-z]', 'printed' => $everywhere('[A-Za-z]')];
        yield 'ASCII' => ['class' => '[[:ascii:]]', 'flags' => '', 'alike' => '[\x00-\x7F]', 'printed' => $everywhere('[\x00-\x7F]')];
        yield 'blanks' => ['class' => '[[:blank:]]', 'flags' => '', 'alike' => '[\t ]', 'printed' => $everywhere('[\x09\x20]')];
        yield 'controls' => ['class' => '[[:cntrl:]]', 'flags' => '', 'alike' => '[\x00-\x1F\x7F]', 'printed' => $everywhere('[\x00-\x1F\x7F]')];
        yield 'digits' => ['class' => '[[:digit:]]', 'flags' => '', 'alike' => '[0-9]', 'printed' => $everywhere('[0-9]')];
        yield 'visible characters' => ['class' => '[[:graph:]]', 'flags' => '', 'alike' => '[\x21-\x7E]', 'printed' => $everywhere('[\x21-\x7E]')];
        yield 'lowercase letters' => ['class' => '[[:lower:]]', 'flags' => '', 'alike' => '[a-z]', 'printed' => $everywhere('[a-z]')];
        yield 'printed characters' => ['class' => '[[:print:]]', 'flags' => '', 'alike' => '[\x20-\x7E]', 'printed' => $everywhere('[\x20-\x7E]')];
        yield 'punctuation' => ['class' => '[[:punct:]]', 'flags' => '', 'alike' => '[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]', 'printed' => $everywhere('[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]')];
        yield 'spaces, the vertical tab one of them' => ['class' => '[[:space:]]', 'flags' => '', 'alike' => '[\t-\r ]', 'printed' => $everywhere('[\x09-\x0D\x20]')];
        yield 'uppercase letters' => ['class' => '[[:upper:]]', 'flags' => '', 'alike' => '[A-Z]', 'printed' => $everywhere('[A-Z]')];
        yield 'word characters' => ['class' => '[[:word:]]', 'flags' => '', 'alike' => '[0-9A-Z_a-z]', 'printed' => $everywhere('[0-9A-Z_a-z]')];
        yield 'hexadecimal digits' => ['class' => '[[:xdigit:]]', 'flags' => '', 'alike' => '[0-9A-Fa-f]', 'printed' => $everywhere('[0-9A-Fa-f]')];
        // Under i "[:upper:]" takes both cases, as "[A-Z]" does.
        yield 'one case under i' => ['class' => '[[:upper:]]', 'flags' => 'i', 'alike' => '[A-Za-z]', 'printed' => $everywhere('[A-Z]')];

        yield 'beside others' => ['class' => '[$[:punct:]&[:digit:]-]', 'flags' => '', 'alike' => '[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E0-9]', 'printed' => ['javascript' => '[$\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E&0-9\-]', 'python' => '[$\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E\&0-9\-]']];
        yield 'in a negated class' => ['class' => '[^[:alnum:]_]', 'flags' => '', 'alike' => '[^0-9A-Za-z_]', 'printed' => $everywhere('[^0-9A-Za-z_]')];
        yield 'negated' => ['class' => '[[:^alnum:]]', 'flags' => '', 'alike' => '[^0-9A-Za-z]', 'printed' => $everywhere('(?:[^0-9A-Za-z])')];
        yield 'negated beside others' => ['class' => '[a[:^alnum:]]', 'flags' => '', 'alike' => '[^0-9A-Zb-z]', 'printed' => $everywhere('(?:[a]|[^0-9A-Za-z])')];
        yield 'negated twice' => ['class' => '[^[:^alnum:]a]', 'flags' => '', 'alike' => '[0-9A-Zb-z]', 'printed' => $everywhere('(?:(?![a])[0-9A-Za-z])')];
        yield 'two negated' => ['class' => '[^[:^alnum:][:^digit:]]', 'flags' => '', 'alike' => '[0-9]', 'printed' => $everywhere('(?:(?=[0-9A-Za-z])[0-9])')];

        $spaces = '\x09-\x0D\x20\x85\xA0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000';
        yield 'spaces under u' => ['class' => '[[:space:]]', 'flags' => 'u', 'alike' => '[\s]', 'printed' => $everywhere('['.$spaces.']')];
        yield 'blanks under u' => ['class' => '[[:blank:]]', 'flags' => 'u', 'alike' => '[\h]', 'printed' => $everywhere('[\x09\x20\xA0\u1680\u180E\u2000-\u200A\u202F\u205F\u3000]')];
        yield 'controls under u' => ['class' => '[[:cntrl:]]', 'flags' => 'u', 'alike' => '[\x{0}-\x{1F}\x{7F}-\x{9F}]', 'printed' => $everywhere('[\x00-\x1F\x7F-\x9F]') + ['go' => '[\x00-\x1F\x7F-\x9F]', 'rust' => '[\x00-\x1F\x7F-\x9F]']];
        yield 'ASCII under u' => ['class' => '[[:ascii:]]', 'flags' => 'u', 'alike' => '[\x00-\x7F]', 'printed' => $everywhere('[\x00-\x7F]')];
        yield 'digits under u' => ['class' => '[[:digit:]]', 'flags' => 'u', 'alike' => '[\p{Nd}]', 'printed' => ['javascript' => '[\p{Nd}]', 'python' => '[\d]', 'go' => '[\p{Nd}]', 'rust' => '[\p{Nd}]']];
        yield 'letters under u' => ['class' => '[[:alpha:]]', 'flags' => 'u', 'alike' => '[\p{L}]', 'printed' => ['javascript' => '[\p{L}]', 'go' => '[\p{L}]', 'rust' => '[\p{L}]']];
        yield 'letters and digits under u' => ['class' => '[^[:alnum:][:space:]_]', 'flags' => 'u', 'alike' => '[^\p{L}\p{N}\s_]', 'printed' => ['javascript' => '[^\p{L}\p{N}'.$spaces.'_]', 'go' => '[^\p{L}\p{N}\t-\r \x85\xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}_]']];
        yield 'one case under u' => ['class' => '[[:lower:][:upper:]]', 'flags' => 'u', 'alike' => '[\p{Ll}\p{Lu}]', 'printed' => ['javascript' => '[\p{Ll}\p{Lu}]', 'go' => '[\p{Ll}\p{Lu}]', 'rust' => '[\p{Ll}\p{Lu}]']];
        yield 'punctuation under u' => ['class' => '[[:punct:]]', 'flags' => 'u', 'alike' => '[\p{P}$+<=>^`|~]', 'printed' => ['javascript' => '[\p{P}\x24\x2B\x3C-\x3E\x5E\x60\x7C\x7E]', 'go' => '[\p{P}$+<->\^`|\~]', 'rust' => '[\p{P}$+<->\^`|\~]']];
        // PCRE2 reads marks and connectors as word characters from 10.43.
        $word = version_compare(explode(' ', \PCRE_VERSION)[0], '10.43', '>=') ? '[\p{L}\p{N}_\p{Mn}\p{Pc}]' : '[\p{L}\p{N}_]';
        yield 'word characters under u' => ['class' => '[[:word:]]', 'flags' => 'u', 'alike' => '[\w]', 'printed' => ['javascript' => $word, 'go' => $word, 'rust' => $word]];
        yield 'negated under u' => ['class' => '[[:^alpha:]]', 'flags' => 'u', 'alike' => '[^\p{L}]', 'printed' => ['javascript' => '(?:[^\p{L}])', 'go' => '[\P{L}]', 'rust' => '[\P{L}]']];
        yield 'two properties negated under u' => ['class' => '[[:^alnum:]-]', 'flags' => 'u', 'alike' => '[^\p{L}\p{N}]', 'printed' => ['javascript' => '(?:[\-]|[^\p{L}\p{N}])', 'rust' => '[[^\p{L}\p{N}]\-]']];
        yield 'spaces under iu beside a letter' => ['class' => '[^[:space:]S]', 'flags' => 'iu', 'alike' => '[^\sSs\x{17F}]', 'printed' => ['javascript' => '[^'.$spaces.'S]', 'python' => '(?-i:[^\x09-\x0D\x20Ss\x85\xA0\u017F\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000])', 'go' => '[^\t-\r \x85\xA0\x{1680}\x{180E}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}S]']];
        // Under iu "[:lower:]" keeps its case, in every release, where "\p{Ll}"
        // takes every cased letter from 10.45.
        yield 'lowercase letters under iu' => ['class' => '[[:lower:]]', 'flags' => 'iu', 'alike' => '(?-i:\p{Ll})', 'printed' => ['html_pattern' => '[\p{Ll}]', 'go' => '(?-i:[\p{Ll}])', 'rust' => '(?-i:[\p{Ll}])']];
        yield 'uppercase letters under iu' => ['class' => '[[:upper:]]', 'flags' => 'iu', 'alike' => '(?-i:\p{Lu})', 'printed' => ['html_pattern' => '[\p{Lu}]', 'go' => '(?-i:[\p{Lu}])', 'rust' => '(?-i:[\p{Lu}])']];
        yield 'all but the uppercase letters under iu' => ['class' => '[^[:upper:]]', 'flags' => 'iu', 'alike' => '(?-i:\P{Lu})', 'printed' => ['html_pattern' => '[^\p{Lu}]', 'go' => '(?-i:[^\p{Lu}])', 'rust' => '(?-i:[^\p{Lu}])']];
        yield 'letters of both cases under iu' => ['class' => '[[:lower:][:upper:]]', 'flags' => 'iu', 'alike' => '(?-i:[\p{Ll}\p{Lu}])', 'printed' => ['javascript' => '[\p{Ll}\p{Lu}]', 'go' => '(?-i:[\p{Ll}\p{Lu}])', 'rust' => '(?-i:[\p{Ll}\p{Lu}])']];
        yield 'letters under iu beside another' => ['class' => '[[:alpha:]!]', 'flags' => 'iu', 'alike' => '[\p{L}!]', 'printed' => ['go' => '(?-i:[\p{L}!])', 'rust' => '(?-i:[\p{L}!])']];
    }

    /**
     * Python has its own digits: those of the Unicode of its release.
     */
    #[Test]
    public function test_the_digits_of_python_are_noted_under_u(): void
    {
        $release = explode(' ', \PCRE_VERSION)[0];
        $unicode = PropertyNameTables::RELEASES[$release] ?? null;

        $this->assertSame(
            ['Wrote [:digit:] as "\d", the digits of the Unicode Python has: PCRE2 '.$release.' reads those of '.(null === $unicode ? 'its own' : 'Unicode '.$unicode).'.'],
            Regex::create()->transpile('/[[:digit:]]/u', 'python')->notes,
        );
    }

    /**
     * @param int $verdict what the engine says of a character no target would read alike
     */
    #[Test]
    #[DataProvider('provideRefusals')]
    public function test_a_posix_class_no_target_reads_alike_is_refused(string $pattern, string $subject, int $verdict, string $target, string $message): void
    {
        $this->assertSame($verdict, preg_match($pattern, $subject));

        $this->expectException(TranspileException::class);
        $this->expectExceptionMessageIsOrContains($message);

        Regex::create()->transpile($pattern, $target);
    }

    /**
     * @return iterable<string, array{pattern: string, subject: string, verdict: int, target: string, message: string}>
     */
    public static function provideRefusals(): iterable
    {
        foreach (['javascript' => 'JavaScript', 'python' => 'Python re', 'go' => 'Go regexp', 'rust' => 'Rust regex'] as $target => $label) {
            // They leave out U+061C, U+180E and the isolates, which PCRE2
            // names one by one.
            yield 'visible characters, '.$target => ['pattern' => '/[[:graph:]]/u', 'subject' => "\u{61C}", 'verdict' => 0, 'target' => $target, 'message' => 'Under u no property holds what PCRE reads [:graph:] as, for '.$label.' to name: write the characters to match, as [!-~] for those of ASCII.'];
            // The fullwidth digits and letters are among them from PCRE2 10.43.
            yield 'hexadecimal digits, '.$target => ['pattern' => '/[[:xdigit:]]/u', 'subject' => "\u{FF21}", 'verdict' => PcreTarget::runtime()->pcreAtLeast('10.43') ? 1 : 0, 'target' => $target, 'message' => 'Under u [:xdigit:] takes the fullwidth digits and letters from PCRE2 10.43, and not before: write [0-9A-Fa-f], or the ranges to match.'];
        }

        // PCRE keeps the case of what they hold, and JavaScript folds it.
        foreach (['lower' => 'A', 'upper' => 'a'] as $name => $subject) {
            yield $name.' under iu, javascript' => ['pattern' => '/[[:'.$name.':]]/iu', 'subject' => $subject, 'verdict' => 0, 'target' => 'javascript', 'message' => 'Under /i and u JavaScript folds the case of what "[[:'.$name.':]]" holds, where PCRE does not: leave out i, and write both cases where they matter.'];
        }

        foreach (['alpha' => 'é', 'alnum' => 'é', 'lower' => 'é', 'upper' => 'É', 'word' => 'é', 'punct' => '«'] as $name => $subject) {
            yield $name.' under u, python' => ['pattern' => '/[[:'.$name.':]]/u', 'subject' => $subject, 'verdict' => 1, 'target' => 'python', 'message' => 'Under u PCRE reads [:'.$name.':] with the Unicode properties, which Python re does not name: write the characters to match, or leave out u where they are ASCII.'];
        }

        yield 'two properties negated, go' => ['pattern' => '/[[:^alnum:]-]/u', 'subject' => 'é', 'verdict' => 0, 'target' => 'go', 'message' => 'Go regexp has no class inside a class to write "[:^alnum:]" under u with.'];
    }

    /**
     * Under u the characters of the planes that hold any, and the 256 bytes
     * without it.
     */
    private static function everyCharacter(bool $unicode): string
    {
        return $unicode
            ? mb_convert_encoding(pack('N*', ...range(0x00, 0xD7FF), ...range(0xE000, 0x3FFFF), ...range(0xE0000, 0xE0FFF)), 'UTF-8', 'UCS-4BE')
            : implode('', array_map(\chr(...), range(0x00, 0xFF)));
    }
}
