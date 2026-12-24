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

use PHPRegex\Tests\Support\PhpUnitCompat\PhpUnitForwardCompat;
use PHPRegex\Toolkit\Regex;
use PHPRegex\Transpiler\Exception\TranspileException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Go and Rust have no possessive quantifier, no atomic group and no "\R",
 * and no lookahead to write them with. They are printed plain where the
 * pattern finds the same match and the same groups without them, though
 * what follows could take characters back. The oracle is PCRE itself: the
 * pattern and its plain spelling, read by preg_match() on every subject of
 * up to four characters the pattern tells apart.
 */
final class LinearTimeCommitmentTest extends TestCase
{
    use PhpUnitForwardCompat;

    #[Test]
    #[DataProvider('provideCommitmentsThatChangeNothing')]
    public function test_a_commitment_that_changes_no_match_is_printed_plain(string $pattern, string $plain, string $alphabet, string $printed, string $what): void
    {
        foreach (self::subjects($alphabet) as $subject) {
            $this->assertSame(self::spans($plain, $subject), self::spans($pattern, $subject), $pattern.' on '.bin2hex($subject));
        }

        foreach (['go', 'rust'] as $dialect) {
            $result = Regex::create(['cache' => null])->transpile($pattern, $dialect);

            $this->assertSame($printed, str_replace('[0-9]', '\d', $result->pattern), $dialect);
            $this->assertContains('Printed '.$what.' without its commitment: the pattern finds the same match without it.', $result->notes, $dialect);
        }
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, alphabet: string, printed: string, what: string}>
     */
    public static function provideCommitmentsThatChangeNothing(): iterable
    {
        $possessive = 'the possessive quantifier';
        $atomic = 'the atomic group';

        yield 'digits, then digits or none' => ['pattern' => '/^\d++x?\d*/', 'plain' => '/^\d+x?\d*/', 'alphabet' => '12x', 'printed' => '^\d+x?\d*', 'what' => $possessive];
        yield 'digits to the end, in three runs' => ['pattern' => '/^\d*+x?+(\d*+)$/D', 'plain' => '/^\d*x?(\d*)$/D', 'alphabet' => "12x\n", 'printed' => '^\d*x?(\d*)$', 'what' => $possessive];
        yield 'a run inside a run' => ['pattern' => '/^a(?:[^ax]++|x.)*+a/', 'plain' => '/^a(?:[^ax]+|x.)*a/', 'alphabet' => 'abx', 'printed' => '^a(?:[^ax]+|x.)*a', 'what' => $possessive];
        yield 'segments parted by a dash' => ['pattern' => '/^b(?:-?b++)*+\/b/', 'plain' => '/^b(?:-?b+)*\/b/', 'alphabet' => 'b-/', 'printed' => '^b(?:-?b+)*/b', 'what' => $possessive];
        yield 'an optional prefix' => ['pattern' => '/^(?:(a++)\/)?+(b|a)#/', 'plain' => '/^(?:(a+)\/)?(b|a)#/', 'alphabet' => 'ab/#', 'printed' => '^(?:(a+)/)?(b|a)#', 'what' => $possessive];
        yield 'a count' => ['pattern' => '/a{1,2}+(?:x|$)/D', 'plain' => '/a{1,2}(?:x|$)/D', 'alphabet' => 'ax', 'printed' => 'a{1,2}(?:x|$)', 'what' => $possessive];
        yield 'under i in a group' => ['pattern' => '/^(?i:a++)b?a*/', 'plain' => '/^(?i:a+)b?a*/', 'alphabet' => 'aAb', 'printed' => '^(?:[aA]+)b?a*', 'what' => $possessive];
        yield 'alternatives that part' => ['pattern' => '/^(?>a|b+)b*c/', 'plain' => '/^(?:a|b+)b*c/', 'alphabet' => 'abc', 'printed' => '^(?:a|b+)b*c', 'what' => $atomic];
        yield 'a run that gives back inside its group' => ['pattern' => '/(?>a*ab)c/', 'plain' => '/(?:a*ab)c/', 'alphabet' => 'abc', 'printed' => '(?:a*ab)c', 'what' => $atomic];
        yield 'an atomic group to the end' => ['pattern' => '/b(?>a|ab)/', 'plain' => '/b(?:a|ab)/', 'alphabet' => 'abc', 'printed' => 'b(?:a|ab)', 'what' => $atomic];
        yield 'line breaks' => ['pattern' => '/a\R+/', 'plain' => '/a(?:\r\n|\v)+/', 'alphabet' => "a\r\n", 'printed' => 'a(?:\r\n|[\n-\r\x85])+', 'what' => '\R'];
        yield 'a line break before newlines' => ['pattern' => '/\R(\n*)/', 'plain' => '/(?:\r\n|\v)(\n*)/', 'alphabet' => "a\r\n", 'printed' => '(?:\r\n|[\n-\r\x85])(\n*)', 'what' => '\R'];
    }

    /**
     * On the witness the pattern and its plain spelling differ.
     */
    #[Test]
    #[DataProvider('provideCommitmentsThatChangeAMatch')]
    public function test_a_commitment_that_changes_a_match_is_refused(string $pattern, string $plain, string $witness, string $what): void
    {
        $this->assertNotSame(self::spans($plain, $witness), self::spans($pattern, $witness));

        foreach (['go' => 'Go regexp', 'rust' => 'Rust regex'] as $dialect => $label) {
            try {
                Regex::create(['cache' => null])->transpile($pattern, $dialect);
                $this->fail($pattern.' is written for '.$label.'.');
            } catch (TranspileException $refusal) {
                $this->assertStringContainsString($what.' not supported in '.$label, $refusal->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{pattern: string, plain: string, witness: string, what: string}>
     */
    public static function provideCommitmentsThatChangeAMatch(): iterable
    {
        $possessive = 'Possessive quantifiers are';
        $atomic = 'Atomic groups are';

        yield 'a run before its own letter' => ['pattern' => '/a++a/', 'plain' => '/a+a/', 'witness' => 'aa', 'what' => $possessive];
        yield 'a run before a letter it may hold' => ['pattern' => '/^[a-z]++c/', 'plain' => '/^[a-z]+c/', 'witness' => 'ac', 'what' => $possessive];
        yield 'an optional prefix that holds what follows' => ['pattern' => '/^(?:[^x]*@)?+[^x]*%/', 'plain' => '/^(?:[^x]*@)?[^x]*%/', 'witness' => '%@', 'what' => $possessive];
        yield 'a count before one more' => ['pattern' => '/^a{1,2}+a$/', 'plain' => '/^a{1,2}a$/', 'witness' => 'aa', 'what' => $possessive];
        yield 'an alternative that starts another' => ['pattern' => '/(?>a|ab)c/', 'plain' => '/(?:a|ab)c/', 'witness' => 'abc', 'what' => $atomic];
        yield 'a run at the end of an atomic group' => ['pattern' => '/^(?>ba*)a/', 'plain' => '/^(?:ba*)a/', 'witness' => 'ba', 'what' => $atomic];
        yield 'a lazy run in an atomic group' => ['pattern' => '/^(?>a+?)b/', 'plain' => '/^(?:a+?)b/', 'witness' => 'aab', 'what' => $atomic];
        yield 'a lazy option inside a run' => ['pattern' => '/^(?:(?>a??)c)++/', 'plain' => '/^(?:(?:a??)c)+/', 'witness' => 'ac', 'what' => $possessive];
        yield 'an empty branch inside an atomic group' => ['pattern' => '/^(?>(?>a?|b)c)c?/', 'plain' => '/^(?:(?:a?|b)c)c?/', 'witness' => 'bc', 'what' => $atomic];
        yield 'a line break before a newline' => ['pattern' => '/^\R\n/', 'plain' => '/^(?:\r\n|\v)\n/', 'witness' => "\r\n", 'what' => '\R is'];
    }

    /**
     * What follows reads the text before it, which the proof does not know.
     */
    #[Test]
    public function test_a_run_before_a_word_boundary_is_refused(): void
    {
        $this->assertSame([0, 0], [preg_match('/a++\B/', 'a'), preg_match('/a+\B/', 'a')]);
        $this->assertSame([0, 1], [preg_match('/a++\B/', 'aa'), preg_match('/a+\B/', 'aa')]);

        $this->expectException(TranspileException::class);

        Regex::create(['cache' => null])->transpile('/a++\B/', 'go');
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function spans(string $pattern, string $subject): ?array
    {
        return 1 === preg_match($pattern, $subject, $groups, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL) ? $groups : null;
    }

    /**
     * @return iterable<string>
     */
    private static function subjects(string $alphabet): iterable
    {
        $subjects = [''];
        for ($length = 0; $length < 4; $length++) {
            $longer = [];
            foreach ($subjects as $subject) {
                yield $subject;
                foreach (str_split($alphabet) as $letter) {
                    $longer[] = $subject.$letter;
                }
            }

            $subjects = $longer;
        }

        yield from $subjects;
    }
}
