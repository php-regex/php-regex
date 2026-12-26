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

namespace PHPRegex\Tests\Unit\Generator;

use PHPRegex\Generator\Exception\SampleGenerationException;
use PHPRegex\Generator\SampleGenerator;
use PHPRegex\Parser\RegexParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A seed gives the strings it gave: a project that seeds its data keeps it
 * across the changes of the generator's code. Each pattern has a digest of
 * what each kind of call gives for it, the message of a failure included: a
 * change to what lists give leaves the digests of the other calls.
 *
 * A digest that moves on purpose is written again from the failure, which
 * shows what the calls of that kind give now.
 */
final class SeededOutputsTest extends TestCase
{
    /**
     * What a pattern that gives no sample is run on: its letters, with and
     * without a space, a line or a sign between them.
     */
    private const SUBJECTS = ['', 'a', 'b', 'ab', 'a b', 'ba', "a\nb", 'a-b', '1', ' ', ' a', '-', 'foo', 'foobar', 'foo bar', 'foo bars', 'foo xbars', "foo\nbar", 'foo-bar', 'foobars'];

    /**
     * @param array<string, string> $digests by the kind of call
     */
    #[Test]
    #[DataProvider('provideDigests')]
    public function test_a_seed_gives_the_strings_it_gave(string $pattern, array $digests): void
    {
        $given = self::given($pattern);
        if (\is_array($given['sample']['seed 1'])) {
            foreach (self::SUBJECTS as $subject) {
                $this->assertSame(0, preg_match($pattern, $subject), 'Oracle: no match to draw, '.$pattern.' on '.json_encode($subject));
            }
        }

        $now = array_map(static fn (array $answers): string => substr(md5(serialize($answers)), 0, 8), $given);

        $this->assertSame($digests, $now, $pattern.' gives now '.json_encode(array_intersect_key($given, array_diff_assoc($now, $digests)), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @return iterable<string, array{pattern: string, digests: array<string, string>}>
     */
    public static function provideDigests(): iterable
    {
        yield 'fixed text' => ['pattern' => '/^cat$/', 'digests' => ['sample' => 'a05e3ae4', 'wider' => 'a05e3ae4', 'tree' => 'a05e3ae4', 'length' => '4e8bb437', 'list' => '8525d587', 'near miss' => 'fde81aa3']];
        yield 'types and counts' => ['pattern' => '/[a-z]{3}-\d+\s\w*/', 'digests' => ['sample' => '608aa86c', 'wider' => '2776de9d', 'tree' => '608aa86c', 'length' => 'd842ec18', 'list' => '567bd68d', 'near miss' => '6d3b1778']];
        yield 'a date with names' => ['pattern' => '/^(?<year>\d{4})-(?<month>0[1-9]|1[0-2])$/', 'digests' => ['sample' => '0b31774f', 'wider' => '4f78afe9', 'tree' => '0b31774f', 'length' => '7bbe4771', 'list' => '467a203e', 'near miss' => '6b2b21ea']];
        yield 'branches of several lengths' => ['pattern' => '/^(?:a|bcd|(?:ef|g(?:h|ij)))+$/', 'digests' => ['sample' => 'a8e8d3a7', 'wider' => 'ebcd5bee', 'tree' => 'a8e8d3a7', 'length' => '413fa65e', 'list' => 'f101da14', 'near miss' => '1651f961']];
        yield 'a negated class' => ['pattern' => '/^[^a-e"\/]{2,5}$/', 'digests' => ['sample' => '8fc8bdc7', 'wider' => '8b59541c', 'tree' => '8fc8bdc7', 'length' => 'd1bf6d00', 'list' => 'ab4d5292', 'near miss' => '21b17fe1']];
        yield 'a negated class at a boundary' => ['pattern' => '/^[^a]\B$/', 'digests' => ['sample' => '2ca641ed', 'wider' => '2ca641ed', 'tree' => '90cf181f', 'length' => 'c784b622', 'list' => 'eafa69c5', 'near miss' => '4f1bfe29']];
        yield 'a class of control characters' => ['pattern' => '/^[^\x07-\xFF]+$/', 'digests' => ['sample' => '87737439', 'wider' => '87737439', 'tree' => '87737439', 'length' => 'af4f00b1', 'list' => 'e86a07ca', 'near miss' => '9f6ac7f1']];
        yield 'case ignored' => ['pattern' => '/^Ab[c-f]\d(?-i)Z$/i', 'digests' => ['sample' => 'd598ca2b', 'wider' => '9749b030', 'tree' => 'd598ca2b', 'length' => '0266f9bb', 'list' => '7bf3811a', 'near miss' => '339aab44']];
        yield 'every option set inside' => ['pattern' => '/^(?i)a(?s:.)(?-i:b)(?m)$\n^c/', 'digests' => ['sample' => '45236fdc', 'wider' => '55dc9854', 'tree' => '45236fdc', 'length' => 'e52db15c', 'list' => '3c57e389', 'near miss' => '07a2bdfc']];
        yield 'properties under u' => ['pattern' => '/^\p{Lu}\p{Ll}\p{Nd}[é-ü]$/u', 'digests' => ['sample' => 'f088c9e6', 'wider' => '194b93e9', 'tree' => 'f088c9e6', 'length' => '3ba50e59', 'list' => '35d1b509', 'near miss' => '643a6039']];
        yield 'POSIX classes' => ['pattern' => '/^[[:alpha:]][[:^digit:]][[:punct:]]+$/', 'digests' => ['sample' => '2fb90d34', 'wider' => 'a38d9b45', 'tree' => '2fb90d34', 'length' => '47d1e4fa', 'list' => '47155e58', 'near miss' => 'a190c785']];
        yield 'a cluster and marks' => ['pattern' => '/^\X{2}\R\h\v?$/u', 'digests' => ['sample' => '2a9c8477', 'wider' => '0b0fb9f7', 'tree' => '2a9c8477', 'length' => '4c3057e4', 'list' => '1c4e00f5', 'near miss' => '5f03aa86']];
        yield 'escapes of one character' => ['pattern' => '/^\x41\101\cA\t\x{e9}\e$/u', 'digests' => ['sample' => '3c05891b', 'wider' => '3c05891b', 'tree' => '3c05891b', 'length' => '86b356e6', 'list' => '4ad294c7', 'near miss' => '8e43b04b']];
        yield 'a possessive repeat before another set' => ['pattern' => '/^\d++\w[a-c]*+[a-z]$/', 'digests' => ['sample' => '19058566', 'wider' => '2cc10938', 'tree' => '19058566', 'length' => '0d415c72', 'list' => '5997cc35', 'near miss' => '935a7692']];
        yield 'an atomic repeat before another set' => ['pattern' => '/^(?>[a-z]+)(?>a|ab|\W)$/', 'digests' => ['sample' => 'ef9b760c', 'wider' => '784b8eb4', 'tree' => 'aa1d96c1', 'length' => 'eb7a17c7', 'list' => '7bb7dddc', 'near miss' => 'f9e31107']];
        yield 'a possessive group' => ['pattern' => '/^(?:\W)++.$/s', 'digests' => ['sample' => '38d7ab21', 'wider' => '4cce1674', 'tree' => '38d7ab21', 'length' => '6e98eab1', 'list' => 'b6cab8cc', 'near miss' => '4de999fc']];
        yield 'word boundaries' => ['pattern' => '/\bfoo\b.\Bbar\B/', 'digests' => ['sample' => '789b9578', 'wider' => '789b9578', 'tree' => 'de88c35f', 'length' => '68115f74', 'list' => 'c3bfaffe', 'near miss' => 'cba2514a']];
        yield 'a boundary between two sets' => ['pattern' => '/^.*\b[^,]+\b!?$/', 'digests' => ['sample' => 'cbcee90b', 'wider' => 'c86130f4', 'tree' => 'cbcee90b', 'length' => '9d97c26e', 'list' => '0dcb85de', 'near miss' => 'b196f8ce']];
        yield 'a reference by number' => ['pattern' => '/^(["\'])[a-z]*\1$/', 'digests' => ['sample' => '33c102cc', 'wider' => '655202ed', 'tree' => '33c102cc', 'length' => '674a4f0d', 'list' => '241cff8f', 'near miss' => 'cf2de15b']];
        yield 'references by name and place' => ['pattern' => '/^(?<a>x|yz)(b)\k<a>\g{-1}\g1$/', 'digests' => ['sample' => '2d745ee2', 'wider' => '2d745ee2', 'tree' => '2d745ee2', 'length' => '0d5bbecb', 'list' => 'a30b8a17', 'near miss' => '4934081d']];
        yield 'a reference inside a repeat' => ['pattern' => '/^(?:(a|bc)\1){2,3}$/', 'digests' => ['sample' => '8f6b5563', 'wider' => '8f6b5563', 'tree' => '8f6b5563', 'length' => '988e33d4', 'list' => '7c747e78', 'near miss' => 'c1afb56b']];
        yield 'an optional part that repeats its own quote' => ['pattern' => '/^[a-z]+(?:=(["\'])[^"\']*\1)?$/', 'digests' => ['sample' => 'fd5829e8', 'wider' => 'e82c4bda', 'tree' => 'fd5829e8', 'length' => '14fda7f8', 'list' => '5d800aed', 'near miss' => 'b70cb286']];
        yield 'a call and a recursion' => ['pattern' => '/^(\((?:[a-z]|(?1))*\))$/', 'digests' => ['sample' => '54bf8eaa', 'wider' => '3c7e4ee5', 'tree' => '54bf8eaa', 'length' => 'f2e80ea6', 'list' => 'a09f058f', 'near miss' => '7a6529bd']];
        yield 'the whole pattern called' => ['pattern' => '/a(?R)?b/', 'digests' => ['sample' => '36205d26', 'wider' => '36205d26', 'tree' => '36205d26', 'length' => '5764575e', 'list' => '2db60a0a', 'near miss' => '90914ebe']];
        yield 'a call ahead and a call by name' => ['pattern' => '/^(?+1)(?<n>[xy]{2})(?&n)$/', 'digests' => ['sample' => 'b501c0e3', 'wider' => 'b501c0e3', 'tree' => 'b501c0e3', 'length' => 'bd5912d8', 'list' => '60c74fca', 'near miss' => '335cd63e']];
        yield 'a branch reset' => ['pattern' => '/^(?|(a)|(b))(c)\1\2$/', 'digests' => ['sample' => '9c255a6b', 'wider' => '9c255a6b', 'tree' => '9c255a6b', 'length' => '8854cdad', 'list' => '71e346a0', 'near miss' => '24709606']];
        yield 'a conditional on a group' => ['pattern' => '/^(<)?[a-z]+(?(1)>|;)$/', 'digests' => ['sample' => 'd5dba2a6', 'wider' => '62cedef4', 'tree' => 'd5dba2a6', 'length' => 'b960610b', 'list' => '9cdb9c3b', 'near miss' => '41866c48']];
        yield 'a conditional on a lookahead' => ['pattern' => '/^(?(?=\d)\d{3}|[a-z]{2})$/', 'digests' => ['sample' => 'ad690e40', 'wider' => 'aac8e739', 'tree' => 'ad690e40', 'length' => '6cac60cb', 'list' => '911f0790', 'near miss' => '1a0de31c']];
        yield 'a definition' => ['pattern' => '/^(?(DEFINE)(?<octet>25[0-5]|1?\d?\d))(?&octet)(?:\.(?&octet)){3}$/', 'digests' => ['sample' => 'b6cb7e6c', 'wider' => '90f0a4e1', 'tree' => 'b6cb7e6c', 'length' => 'eec4a538', 'list' => '47e2be34', 'near miss' => '84bad6db']];
        yield 'a recursion condition' => ['pattern' => '/^(a(?(R1)b|c(?1)))$/', 'digests' => ['sample' => 'c6a95c39', 'wider' => 'c6a95c39', 'tree' => 'c6a95c39', 'length' => '4738585c', 'list' => '9114fe28', 'near miss' => '4d0a55e4']];
        yield 'a lookahead over what follows' => ['pattern' => '/^(?=.*\d)(?=.*[A-Z])[\w!]{4,8}$/', 'digests' => ['sample' => '6cbe4fa4', 'wider' => 'dc1cbc38', 'tree' => '6cbe4fa4', 'length' => '7e1a1f4f', 'list' => '2133e411', 'near miss' => '0244d8cb']];
        yield 'a negative lookahead' => ['pattern' => '/^(?!.*admin)[a-z]{3,8}$/', 'digests' => ['sample' => 'f838b5f2', 'wider' => 'c7b3de60', 'tree' => 'f838b5f2', 'length' => '8bf9b995', 'list' => 'a7f308bf', 'near miss' => 'aac32cd3']];
        yield 'a lookahead at the end' => ['pattern' => '/\d+(?=px|em)/', 'digests' => ['sample' => '93247f7c', 'wider' => '93247f7c', 'tree' => '93247f7c', 'length' => 'accb805e', 'list' => 'f0066958', 'near miss' => '8eaf5430']];
        yield 'a lookbehind' => ['pattern' => '/(?<=\$)\d{2}(?<!0)/', 'digests' => ['sample' => 'aee374d3', 'wider' => 'aee374d3', 'tree' => 'aee374d3', 'length' => 'ff2500b6', 'list' => '32ec7b55', 'near miss' => '932de3e3']];
        yield 'a lookbehind inside' => ['pattern' => '/^[a-z]+(?<=ing)\s(?<!x)y/', 'digests' => ['sample' => '7b6aaf19', 'wider' => '8661ede7', 'tree' => '7b6aaf19', 'length' => '69a422af', 'list' => 'cacfdcc2', 'near miss' => 'f78049db']];
        yield 'a lookbehind past the text' => ['pattern' => '/(?<=abc)(?<=c)d/', 'digests' => ['sample' => 'bd5d9c74', 'wider' => 'bd5d9c74', 'tree' => 'bd5d9c74', 'length' => '822f7a13', 'list' => 'aef1a5fc', 'near miss' => 'a6b305c8']];
        yield 'an assertion on what stands before' => ['pattern' => '/(?!^)a(?!$)/', 'digests' => ['sample' => '3044176a', 'wider' => '3044176a', 'tree' => '56e01887', 'length' => 'c2f786b9', 'list' => 'a64c3ef7', 'near miss' => '953e3a30']];
        yield 'a keep' => ['pattern' => '/ab\Kc(?=d)/', 'digests' => ['sample' => 'bd5d9c74', 'wider' => 'bd5d9c74', 'tree' => 'bd5d9c74', 'length' => '72eda0e2', 'list' => '0d1d4990', 'near miss' => 'a6b305c8']];
        yield 'verbs' => ['pattern' => '/^(?:a(*PRUNE)b|c(*THEN)d|e(*ACCEPT)f)/', 'digests' => ['sample' => 'edc6c506', 'wider' => 'edc6c506', 'tree' => 'edc6c506', 'length' => 'c50f700f', 'list' => 'a471505f', 'near miss' => '2731110a']];
        yield 'a skip to a name' => ['pattern' => '/^(?:a(*MARK:m)b(*SKIP:m)c|abd)/', 'digests' => ['sample' => 'dfc79638', 'wider' => 'dfc79638', 'tree' => '8b39bb23', 'length' => '02574d65', 'list' => '6e6475d7', 'near miss' => '26d8da29']];
        yield 'a skip under A' => ['pattern' => '/(?:ab(*SKIP)c|b+)/A', 'digests' => ['sample' => '569d9ed1', 'wider' => '569d9ed1', 'tree' => '569d9ed1', 'length' => 'ec87c63a', 'list' => '9f8dc161', 'near miss' => '96ac18f0']];
        yield 'a commit past the start' => ['pattern' => '/(?:\b(*COMMIT)\Z)*\w/', 'digests' => ['sample' => 'c2f0b497', 'wider' => 'c2f0b497', 'tree' => '064698ac', 'length' => '573094bb', 'list' => 'b418f739', 'near miss' => '018bb712']];
        yield 'a newline of its own' => ['pattern' => '/(*ANYCRLF)^a$.b\Z/ms', 'digests' => ['sample' => '39f32d66', 'wider' => '39f32d66', 'tree' => '39f32d66', 'length' => 'a4337f84', 'list' => '0b21338b', 'near miss' => '4ab28f94']];
        yield 'lines' => ['pattern' => '/^\w+$\n^\d+$/m', 'digests' => ['sample' => '05a3618e', 'wider' => '7e5d0841', 'tree' => '05a3618e', 'length' => 'a63ea963', 'list' => 'e30be305', 'near miss' => '27159667']];
        yield 'the end and what follows' => ['pattern' => '/a$\nb|c\Z./s', 'digests' => ['sample' => '4a83cf0e', 'wider' => '4a83cf0e', 'tree' => '46110479', 'length' => 'cfac1467', 'list' => '42713918', 'near miss' => '7220e509']];
        yield 'the start of the search' => ['pattern' => '/\Ga|b\G/', 'digests' => ['sample' => '56e01887', 'wider' => '56e01887', 'tree' => '0e74a7c8', 'length' => 'f3bd135a', 'list' => '956ca23e', 'near miss' => 'a213f347']];
        yield 'nested repeats' => ['pattern' => '/^(?:(?:a+b?)*c){2}$/', 'digests' => ['sample' => 'e8c43f74', 'wider' => 'e8c43f74', 'tree' => 'e8c43f74', 'length' => '9854efce', 'list' => '34374283', 'near miss' => '94f6ee9f']];
        yield 'an empty repeat' => ['pattern' => '/^(?:|a)*(b?)\1$/', 'digests' => ['sample' => 'b436ad4f', 'wider' => 'b436ad4f', 'tree' => 'b436ad4f', 'length' => '226ea254', 'list' => '4ae70b50', 'near miss' => 'bcd1d8b9']];
        yield 'a long count' => ['pattern' => '/^(?:ab){40}c{3,60}$/', 'digests' => ['sample' => '234636d6', 'wider' => '234636d6', 'tree' => '234636d6', 'length' => '87fb92da', 'list' => 'be06aebf', 'near miss' => '3f8582e9']];
        yield 'spaces and comments' => ['pattern' => "/^ a \\ b # a comment\n [ x] \$/x", 'digests' => ['sample' => 'b5e0ad13', 'wider' => 'b5e0ad13', 'tree' => 'b5e0ad13', 'length' => '54de033c', 'list' => '52b1f1ec', 'near miss' => '6aec45fd']];
        yield 'no match at all' => ['pattern' => '/a\bb/', 'digests' => ['sample' => 'e982ecde', 'wider' => 'e982ecde', 'tree' => '0d3d0c15', 'length' => 'ff01ebbb', 'list' => '79d486b0', 'near miss' => '30f71b2b']];
        yield 'nothing may follow' => ['pattern' => '/^a\zb/', 'digests' => ['sample' => 'e6798857', 'wider' => 'e6798857', 'tree' => '0d3d0c15', 'length' => '119efcee', 'list' => '666ab971', 'near miss' => '25098ae1']];
        yield 'anything' => ['pattern' => '/.*/s', 'digests' => ['sample' => '023418a1', 'wider' => '85b3d061', 'tree' => '023418a1', 'length' => '36b644d3', 'list' => 'b3ece824', 'near miss' => '14bb521b']];
        yield 'nothing' => ['pattern' => '/(?:)/', 'digests' => ['sample' => '13fc6148', 'wider' => '13fc6148', 'tree' => '13fc6148', 'length' => '4ccf2f7f', 'list' => 'e6a7fd58', 'near miss' => 'c60f370e']];
        yield 'every text' => ['pattern' => '/^.{0,5}$/su', 'digests' => ['sample' => 'c5758b96', 'wider' => '37a38424', 'tree' => 'c5758b96', 'length' => '31096335', 'list' => '3260074c', 'near miss' => '0f66cfea']];
        yield 'a rule on what a text holds' => ['pattern' => '/^[^\x00-\x1F]*$/', 'digests' => ['sample' => 'e10de390', 'wider' => '85b3d061', 'tree' => 'e10de390', 'length' => 'ad2eea5a', 'list' => '10550d0c', 'near miss' => '330a5de2']];
        yield 'words of the rule' => ['pattern' => '/^(?:select|insert)\s(?!into)[a-z]+$/i', 'digests' => ['sample' => '8d8de56e', 'wider' => 'cd3642b7', 'tree' => '8d8de56e', 'length' => '16c20813', 'list' => 'ca3b1549', 'near miss' => 'e5a4c296']];
        yield 'fewer characters than bytes' => ['pattern' => '/^(?:é|☃){2,4}$/u', 'digests' => ['sample' => '731fed7e', 'wider' => '731fed7e', 'tree' => '731fed7e', 'length' => '41ffc350', 'list' => 'cc5d628a', 'near miss' => 'ea4e5226']];
        yield 'an address' => ['pattern' => '/^[\w.+-]+@[a-z\d-]+(?:\.[a-z]{2,})+$/iD', 'digests' => ['sample' => '40419914', 'wider' => '01756ce3', 'tree' => '40419914', 'length' => 'c17d84ff', 'list' => '131a7917', 'near miss' => '7fc52e57']];
        yield 'a script tag' => ['pattern' => '/<([a-z]\w*)\b[^>]*>(.*?)<\/\1>/is', 'digests' => ['sample' => '88cf4005', 'wider' => '772c0356', 'tree' => '88cf4005', 'length' => 'c2fe0f70', 'list' => '9150ba4c', 'near miss' => '30e205ba']];
    }

    /**
     * @return array<string, array<array-key, string|list<string>>> what each call gives, by its kind and what it asks
     */
    private static function given(string $pattern): array
    {
        $parser = RegexParser::create();
        $given = ['sample' => [], 'wider' => [], 'tree' => [], 'length' => [], 'list' => [], 'near miss' => []];
        foreach ([1, 2, 3, 4, 5, 6] as $seed) {
            $generator = new SampleGenerator($parser, seed: $seed);
            $given['sample']['seed '.$seed] = self::answer($pattern, 1, static fn (): string => $generator->generate($pattern));
            $given['wider']['seed '.$seed] = self::answer($pattern, 1, static fn (): string => $generator->seededWith($seed, true)->generate($pattern));
            $given['tree']['seed '.$seed] = self::answer($pattern, null, static fn (): string => $parser->parse($pattern)->accept(new SampleGenerator(seed: $seed)));
        }

        $generator = new SampleGenerator($parser, seed: 7);
        foreach (['4 at most' => [0, 4], '6 to 14' => [6, 14], '23 or more' => [23, null], '9' => [9, 9], 'a most below the fewest' => [3, 1]] as $length => [$fewest, $most]) {
            $given['length'][$length] = self::answer($pattern, 1, static fn (): string => $generator->generate($pattern, $fewest, $most));
        }
        $given['list']['of 12'] = self::answer($pattern, 1, static fn (): array => $generator->generateDistinct($pattern, 12));
        $given['list']['of 3, 3 to 9 long'] = self::answer($pattern, 1, static fn (): array => $generator->generateDistinct($pattern, 3, 3, 9));
        $given['near miss']['one'] = self::answer($pattern, 0, static fn (): string => $generator->generateNearMiss($pattern));
        $given['near miss']['of 12'] = self::answer($pattern, 0, static fn (): array => $generator->generateNearMisses($pattern, 12));
        $given['near miss']['of 2, 2 to 7 long'] = self::answer($pattern, 0, static fn (): array => $generator->generateNearMisses($pattern, 2, 2, 7));

        return $given;
    }

    /**
     * What the call gives, each string of it first run against the pattern;
     * the tree alone promises no match.
     *
     * @param int|null                          $matches what preg_match() returns on each string
     * @param \Closure(): (string|list<string>) $call
     *
     * @return string|list<string>
     */
    private static function answer(string $pattern, ?int $matches, \Closure $call): string|array
    {
        try {
            $given = $call();
        } catch (SampleGenerationException $exception) {
            return [$exception->errorCode->value, $exception->getMessage(), (string) $exception->getPrevious()?->getMessage()];
        }

        foreach (null === $matches ? [] : (array) $given as $string) {
            self::assertSame($matches, preg_match($pattern, $string), $pattern.' on '.json_encode($string, \JSON_INVALID_UTF8_SUBSTITUTE));
        }

        return $given;
    }
}
