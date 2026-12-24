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
 * what every kind of call gives for it, the message of a failure included.
 *
 * A digest that moves on purpose is written again from the failure, which
 * shows what the pattern gives now.
 */
final class SeededOutputsTest extends TestCase
{
    #[Test]
    #[DataProvider('provideDigests')]
    public function test_a_seed_gives_the_strings_it_gave(string $pattern, string $digest): void
    {
        $given = self::given($pattern);

        $this->assertSame($digest, md5(serialize($given)), $pattern.' gives now '.json_encode($given, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @return iterable<string, array{pattern: string, digest: string}>
     */
    public static function provideDigests(): iterable
    {
        yield 'fixed text' => ['pattern' => '/^cat$/', 'digest' => '4623f9799cd40ee97a350c2713ab0d15'];
        yield 'types and counts' => ['pattern' => '/[a-z]{3}-\d+\s\w*/', 'digest' => 'ea28bb777e45016942f63cbca1a44eb3'];
        yield 'a date with names' => ['pattern' => '/^(?<year>\d{4})-(?<month>0[1-9]|1[0-2])$/', 'digest' => 'db66e7cf20382ed44dd7c5b447c18d36'];
        yield 'branches of several lengths' => ['pattern' => '/^(?:a|bcd|(?:ef|g(?:h|ij)))+$/', 'digest' => 'f6fefc2087e93afe8f4087e5cce1b3a5'];
        yield 'a negated class' => ['pattern' => '/^[^a-e"\/]{2,5}$/', 'digest' => '78fd36b73b5d6424c9db62a752b86f8c'];
        yield 'a negated class at a boundary' => ['pattern' => '/^[^a]\B$/', 'digest' => 'f8a3080fa9dc0aad18b312176340d26d'];
        yield 'a class of control characters' => ['pattern' => '/^[^\x07-\xFF]+$/', 'digest' => 'b249135b657fcd2f6f317ea578d63937'];
        yield 'case ignored' => ['pattern' => '/^Ab[c-f]\d(?-i)Z$/i', 'digest' => '62a62bc785fa27059697f9aec349f351'];
        yield 'every option set inside' => ['pattern' => '/^(?i)a(?s:.)(?-i:b)(?m)$\n^c/', 'digest' => '692796e7bdb2042a158e4371f0cc63c2'];
        yield 'properties under u' => ['pattern' => '/^\p{Lu}\p{Ll}\p{Nd}[é-ü]$/u', 'digest' => '2dce006858fd11cd2cd50fa9ab7210da'];
        yield 'POSIX classes' => ['pattern' => '/^[[:alpha:]][[:^digit:]][[:punct:]]+$/', 'digest' => 'ece255eb1e1452d249f6502ec0db6c83'];
        yield 'a cluster and marks' => ['pattern' => '/^\X{2}\R\h\v?$/u', 'digest' => '98f3029790c763578017a269525ae5a0'];
        yield 'escapes of one character' => ['pattern' => '/^\x41\101\cA\t\x{e9}\e$/u', 'digest' => 'c1b586000538cc3f054771ed0430e79b'];
        yield 'a possessive repeat before another set' => ['pattern' => '/^\d++\w[a-c]*+[a-z]$/', 'digest' => '36c332cdab33176cd307ace3a9ab5c38'];
        yield 'an atomic repeat before another set' => ['pattern' => '/^(?>[a-z]+)(?>a|ab|\W)$/', 'digest' => '6145072d822beeaa947e0d1d9dd18ed9'];
        yield 'a possessive group' => ['pattern' => '/^(?:\W)++.$/s', 'digest' => 'ca89d878c2113c725ea70a9fc3ceb5da'];
        yield 'word boundaries' => ['pattern' => '/\bfoo\b.\Bbar\B/', 'digest' => 'f6a817fa91fa1e4d069c2d2080a49a5c'];
        yield 'a boundary between two sets' => ['pattern' => '/^.*\b[^,]+\b!?$/', 'digest' => '1cdb4dbeaebe8fc37af24218cfaaeef4'];
        yield 'a reference by number' => ['pattern' => '/^(["\'])[a-z]*\1$/', 'digest' => '85b7cbc6f87bcb4ade94f037113420cc'];
        yield 'references by name and place' => ['pattern' => '/^(?<a>x|yz)(b)\k<a>\g{-1}\g1$/', 'digest' => '9d0af5ab66b90caba5c06a3c34a84298'];
        yield 'a reference inside a repeat' => ['pattern' => '/^(?:(a|bc)\1){2,3}$/', 'digest' => 'ab95de8c64753487b5f0cb3114c55da9'];
        yield 'an optional part that repeats its own quote' => ['pattern' => '/^[a-z]+(?:=(["\'])[^"\']*\1)?$/', 'digest' => '359e34c666309991252a3b32d3c78dec'];
        yield 'a call and a recursion' => ['pattern' => '/^(\((?:[a-z]|(?1))*\))$/', 'digest' => '54b7cf98ce3ddc6c3af41a0c6566eb82'];
        yield 'the whole pattern called' => ['pattern' => '/a(?R)?b/', 'digest' => 'd5a7fc6167c8104990c3ff3c92258f9c'];
        yield 'a call ahead and a call by name' => ['pattern' => '/^(?+1)(?<n>[xy]{2})(?&n)$/', 'digest' => 'de546469250a6406eba7ce67789167bf'];
        yield 'a branch reset' => ['pattern' => '/^(?|(a)|(b))(c)\1\2$/', 'digest' => '44deb74694e08cdbaa6caa5276d03a25'];
        yield 'a conditional on a group' => ['pattern' => '/^(<)?[a-z]+(?(1)>|;)$/', 'digest' => '21c7b5ae6f83ce99da181a16dec36f40'];
        yield 'a conditional on a lookahead' => ['pattern' => '/^(?(?=\d)\d{3}|[a-z]{2})$/', 'digest' => '8e2e09eed85a4f042639ba9c9a4d0c45'];
        yield 'a definition' => ['pattern' => '/^(?(DEFINE)(?<octet>25[0-5]|1?\d?\d))(?&octet)(?:\.(?&octet)){3}$/', 'digest' => '91ce2e74a1e6eee2b7e4253e098d4909'];
        yield 'a recursion condition' => ['pattern' => '/^(a(?(R1)b|c(?1)))$/', 'digest' => '9273ec740cc882d133bf6171e39f6bdb'];
        yield 'a lookahead over what follows' => ['pattern' => '/^(?=.*\d)(?=.*[A-Z])[\w!]{4,8}$/', 'digest' => 'bf0c84089ce6d0b9d0a62ac356721a6f'];
        yield 'a negative lookahead' => ['pattern' => '/^(?!.*admin)[a-z]{3,8}$/', 'digest' => 'c9f5ed249f9880d95fa55ae8e157453e'];
        yield 'a lookahead at the end' => ['pattern' => '/\d+(?=px|em)/', 'digest' => '7fbf281d5c1f90f4c7313e27b1630623'];
        yield 'a lookbehind' => ['pattern' => '/(?<=\$)\d{2}(?<!0)/', 'digest' => 'fed49b12fde572c3c4847cb68b664ca2'];
        yield 'a lookbehind inside' => ['pattern' => '/^[a-z]+(?<=ing)\s(?<!x)y/', 'digest' => 'a0dce5e45ea43a40ac6924be73a91d1b'];
        yield 'a lookbehind past the text' => ['pattern' => '/(?<=abc)(?<=c)d/', 'digest' => '91710c4b5bfb478a0c5be6885a10a66c'];
        yield 'an assertion on what stands before' => ['pattern' => '/(?!^)a(?!$)/', 'digest' => 'ce02c598fde44e6d5cf2416fedad3406'];
        yield 'a keep' => ['pattern' => '/ab\Kc(?=d)/', 'digest' => '65a0a618fc18f32e67274615119e0c54'];
        yield 'verbs' => ['pattern' => '/^(?:a(*PRUNE)b|c(*THEN)d|e(*ACCEPT)f)/', 'digest' => '38f697a28736db975321f46114933846'];
        yield 'a skip to a name' => ['pattern' => '/^(?:a(*MARK:m)b(*SKIP:m)c|abd)/', 'digest' => 'd4b3dfafb85fbb2281962e5acb10d95f'];
        yield 'a skip under A' => ['pattern' => '/(?:ab(*SKIP)c|b+)/A', 'digest' => '70861fb4780574fd10961481a0718f41'];
        yield 'a commit past the start' => ['pattern' => '/(?:\b(*COMMIT)\Z)*\w/', 'digest' => '08e54fe5d28ba116101c1ea1d7e5560e'];
        yield 'a newline of its own' => ['pattern' => '/(*ANYCRLF)^a$.b\Z/ms', 'digest' => '8503f10c1996f5ef2042bc3cf92eaa1e'];
        yield 'lines' => ['pattern' => '/^\w+$\n^\d+$/m', 'digest' => '6165256349f0b9fba5b016c318a33443'];
        yield 'the end and what follows' => ['pattern' => '/a$\nb|c\Z./s', 'digest' => '2b6726836dc5e4d3e53efc07867f5436'];
        yield 'the start of the search' => ['pattern' => '/\Ga|b\G/', 'digest' => '7e8171eecfa4885fa062e5be9dde5f06'];
        yield 'nested repeats' => ['pattern' => '/^(?:(?:a+b?)*c){2}$/', 'digest' => '839cd2689fb82ec519c35ca43521d192'];
        yield 'an empty repeat' => ['pattern' => '/^(?:|a)*(b?)\1$/', 'digest' => 'b3ea414e15e0706af5b323d85ea0e854'];
        yield 'a long count' => ['pattern' => '/^(?:ab){40}c{3,60}$/', 'digest' => '4ea12a2bf2e7ccbcc99cae425487ccaa'];
        yield 'spaces and comments' => ['pattern' => "/^ a \\ b # a comment\n [ x] \$/x", 'digest' => '0a42ad1603e41f62da608f1f89270bfa'];
        yield 'no match at all' => ['pattern' => '/a\bb/', 'digest' => '26f16dbdad19024b4b95928f91e7a4f6'];
        yield 'nothing may follow' => ['pattern' => '/^a\zb/', 'digest' => 'aa63b7a2e8019a17767944cb0342ad75'];
        yield 'anything' => ['pattern' => '/.*/s', 'digest' => '6f5ae4987c16c3c1cfcc8b47ca771b5f'];
        yield 'nothing' => ['pattern' => '/(?:)/', 'digest' => 'a82cea13b06be5691c93c40bf170cb75'];
        yield 'every text' => ['pattern' => '/^.{0,5}$/su', 'digest' => '1719e4a0a47b4a3bf7eb353edaf6d5e4'];
        yield 'a rule on what a text holds' => ['pattern' => '/^[^\x00-\x1F]*$/', 'digest' => '9a99b165b231d23bb0e2544f9267471f'];
        yield 'words of the rule' => ['pattern' => '/^(?:select|insert)\s(?!into)[a-z]+$/i', 'digest' => '7442b9b2bc66ec8dcd9ccffd33a4b90c'];
        yield 'fewer characters than bytes' => ['pattern' => '/^(?:é|☃){2,4}$/u', 'digest' => 'e513cfb7820aaee10ebafc6c84ec5089'];
        yield 'an address' => ['pattern' => '/^[\w.+-]+@[a-z\d-]+(?:\.[a-z]{2,})+$/iD', 'digest' => 'b7fd51ad78d9d3c5dfc12ea00ca66b9e'];
        yield 'a script tag' => ['pattern' => '/<([a-z]\w*)\b[^>]*>(.*?)<\/\1>/is', 'digest' => '0751291f8806c3d0b730efac3467b0bb'];
    }

    /**
     * @return array<string, string|list<string>> what each call gives, by what it asks
     */
    private static function given(string $pattern): array
    {
        $parser = RegexParser::create();
        $given = [];
        foreach ([1, 2, 3, 4, 5, 6] as $seed) {
            $generator = new SampleGenerator($parser, seed: $seed);
            $given['sample '.$seed] = self::answer(static fn (): string => $generator->generate($pattern));
            $given['drawn wider '.$seed] = self::answer(static fn (): string => $generator->seededWith($seed, true)->generate($pattern));
            $given['tree '.$seed] = self::answer(static fn (): string => $parser->parse($pattern)->accept(new SampleGenerator(seed: $seed)));
        }

        $generator = new SampleGenerator($parser, seed: 7);
        foreach (['4 at most' => [0, 4], '6 to 14' => [6, 14], '23 or more' => [23, null], '9' => [9, 9], 'a most below the fewest' => [3, 1]] as $length => [$fewest, $most]) {
            $given['of length '.$length] = self::answer(static fn (): string => $generator->generate($pattern, $fewest, $most));
        }
        $given['list'] = self::answer(static fn (): array => $generator->generateDistinct($pattern, 12));
        $given['list, 3 to 9'] = self::answer(static fn (): array => $generator->generateDistinct($pattern, 3, 3, 9));
        $given['near miss'] = self::answer(static fn (): string => $generator->generateNearMiss($pattern));
        $given['near misses'] = self::answer(static fn (): array => $generator->generateNearMisses($pattern, 12));
        $given['near misses, 2 to 7'] = self::answer(static fn (): array => $generator->generateNearMisses($pattern, 2, 2, 7));

        return $given;
    }

    /**
     * @param \Closure(): (string|list<string>) $call
     *
     * @return string|list<string>
     */
    private static function answer(\Closure $call): string|array
    {
        try {
            return $call();
        } catch (SampleGenerationException $exception) {
            return [$exception->errorCode->value, $exception->getMessage(), (string) $exception->getPrevious()?->getMessage()];
        }
    }
}
